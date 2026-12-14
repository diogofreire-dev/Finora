<?php
// site/helpers/transactions.php — criar, editar e apagar transações, com o saldo dos cartões sempre certo.
//
// É o único sítio que grava transações a contar para o saldo. Antes a regra estava copiada em cinco páginas;
// a API da app seria mais uma cópia, e o site e a app podiam acabar com saldos diferentes.
//
// O saldo de um cartão (cards.balance) é o que está em uso:
//   - criar soma, apagar desconta, editar acerta a diferença;
//   - nunca fica abaixo de zero: a compra pode já ter sido paga com "Pagar extrato";
//   - não passa do limite do cartão (limit_amount = 0 quer dizer sem limite);
//   - as transações importadas (source = 'import') são histórico: não somaram, por isso também não descontam.
//
// Cada operação corre numa transação da base de dados e bloqueia (FOR UPDATE) primeiro a linha da transação e
// depois os cartões, por ordem do id. Sem isto, apagar a mesma transação em dois dispositivos ao mesmo tempo
// descontava duas vezes. A ordem fixa evita que dois pedidos fiquem à espera um do outro.
//
// $uid é sempre a conta de quem pede: nada aqui toca em dados de outra conta.
// Testes: tests/transactions_test.php

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/categories.php';

const TX_MAX_AMOUNT = 99999999.99;   // a coluna é DECIMAL(10,2)

// Recusa com motivo: reason é para o código ('not_found', 'card_not_found', 'over_limit'), a mensagem para a pessoa
class TxError extends RuntimeException {
    public function __construct(public readonly string $reason, string $message, public readonly ?array $card = null) {
        parent::__construct($message);
    }
}

// Contas em cêntimos inteiros: com vírgula flutuante, 0,10 + 0,20 dá mais do que 0,30
function tx_cents($amount): int {
    return (int) round((float) $amount * 100);
}

// "12.50", "12,50" ou ".5" → número com 2 casas; null se não for um valor maior que zero
function tx_amount($raw): ?float {
    if (is_int($raw) || is_float($raw)) $raw = (string) $raw;
    if (!is_string($raw)) return null;
    $s = str_replace(',', '.', trim($raw));
    if (!preg_match('/^(\d+(\.\d{0,2})?|\.\d{1,2})$/', $s)) return null;
    return tx_cents($s) > 0 ? round((float) $s, 2) : null;
}

function tx_categories(): array {
    return array_values(array_diff(array_keys(CATEGORY_STYLES), ['Sem Categoria']));
}

/**
 * Valida o que a pessoa escreveu. Devolve [dados prontos a gravar, erros por campo].
 * $current: a transação que está a ser editada (uma categoria antiga, fora da lista, pode ficar como está).
 * O cartão é verificado ao gravar, com a linha bloqueada.
 */
function tx_validate(array $in, ?array $current = null): array {
    $errors = [];
    $text = fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';

    $amount = tx_amount($in['amount'] ?? null);
    if ($amount === null)            $errors['amount'] = t('O valor deve ser maior que zero.');
    elseif ($amount > TX_MAX_AMOUNT) $errors['amount'] = t('O valor é demasiado alto.');

    $description = $text('description');
    if (mb_strlen($description) < 3)       $errors['description'] = t('A descrição deve ter pelo menos 3 caracteres.');
    elseif (mb_strlen($description) > 255) $errors['description'] = t('A descrição não pode ter mais de 255 caracteres.');

    $category = $text('category');
    if ($category !== '' && $category !== ($current['category'] ?? null) && !in_array($category, tx_categories(), true)) {
        $errors['category'] = t('Escolhe uma categoria da lista.');
    }

    $date = $text('transaction_date');
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if ($date === '')                               $errors['transaction_date'] = t('A data da transação é obrigatória.');
    elseif (!$d || $d->format('Y-m-d') !== $date)   $errors['transaction_date'] = t('Data inválida.');
    elseif ($date > date('Y-m-d'))                  $errors['transaction_date'] = t('A data da transação não pode ser no futuro.');

    return [['amount' => $amount, 'description' => $description, 'category' => $category === '' ? null : $category, 'transaction_date' => $date], $errors];
}

// Corre $fn numa transação da base de dados (ou na que já estiver aberta, ex.: marcar um lembrete como pago)
function tx_atomic(PDO $pdo, callable $fn) {
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try {
        $result = $fn();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Bloqueia os cartões pedidos (por ordem do id) e devolve-os por id. Um cartão de outra conta não existe aqui.
function tx_lock_cards(PDO $pdo, int $uid, array $ids): array {
    $ids = array_unique(array_filter(array_map('intval', $ids)));
    sort($ids);
    $st = $pdo->prepare('SELECT id, name, limit_amount, balance FROM cards WHERE id = :id AND user_id = :uid FOR UPDATE');
    $cards = [];
    foreach ($ids as $id) {
        $st->execute([':id' => $id, ':uid' => $uid]);
        $card = $st->fetch();
        if (!$card) throw new TxError('card_not_found', t('Esse cartão não existe.'));
        $cards[$id] = $card;
    }
    return $cards;
}

function tx_check_limit(array $card, int $usedCents, int $amountCents): void {
    $limit = tx_cents($card['limit_amount']);
    if ($limit > 0 && $usedCents + $amountCents > $limit) {
        throw new TxError('over_limit', t('Esta transação excede o limite disponível do cartão.'), $card);
    }
}

// Soma (ou desconta, se for negativo) ao saldo, sem passar abaixo de zero
function tx_card_add(PDO $pdo, int $uid, int $cardId, int $cents): void {
    if ($cents === 0) return;
    $pdo->prepare('UPDATE cards SET balance = GREATEST(balance + :d, 0) WHERE id = :id AND user_id = :uid')
        ->execute([':d' => number_format($cents / 100, 2, '.', ''), ':id' => $cardId, ':uid' => $uid]);
}

/**
 * Cria uma transação e devolve o id.
 * $tx: amount, description, category, transaction_date e, se houver, card_id, source e source_id.
 * $checkLimit = false: o pagamento já aconteceu (lembrete pago), por isso é registado mesmo acima do limite.
 */
function tx_create(PDO $pdo, int $uid, array $tx, bool $checkLimit = true): int {
    return tx_atomic($pdo, function () use ($pdo, $uid, $tx, $checkLimit): int {
        $cardId = (int) ($tx['card_id'] ?? 0);
        $cents  = tx_cents($tx['amount']);
        if ($cardId) {
            $card = tx_lock_cards($pdo, $uid, [$cardId])[$cardId];
            if ($checkLimit) tx_check_limit($card, tx_cents($card['balance']), $cents);
        }
        $pdo->prepare('INSERT INTO transactions (user_id, card_id, amount, description, category, transaction_date, source, source_id, created_at)
                       VALUES (:uid, :cid, :amt, :desc, :cat, :d, :src, :sid, NOW())')
            ->execute([':uid' => $uid, ':cid' => $cardId ?: null, ':amt' => number_format($cents / 100, 2, '.', ''), ':desc' => $tx['description'],
                       ':cat' => ($tx['category'] ?? null) ?: null, ':d' => $tx['transaction_date'],
                       ':src' => $tx['source'] ?? null, ':sid' => $tx['source_id'] ?? null]);
        $id = (int) $pdo->lastInsertId();
        if ($cardId) tx_card_add($pdo, $uid, $cardId, $cents);
        return $id;
    });
}

// A transação, com a linha bloqueada até ao fim da operação
function tx_lock(PDO $pdo, int $uid, int $id): array {
    $st = $pdo->prepare('SELECT id, card_id, amount, source FROM transactions WHERE id = :id AND user_id = :uid FOR UPDATE');
    $st->execute([':id' => $id, ':uid' => $uid]);
    return $st->fetch() ?: throw new TxError('not_found', t('Transação não encontrada.'));
}

function tx_update(PDO $pdo, int $uid, int $id, array $tx): void {
    tx_atomic($pdo, function () use ($pdo, $uid, $id, $tx): void {
        $old     = tx_lock($pdo, $uid, $id);
        $oldCard = (int) $old['card_id'];
        $newCard = (int) ($tx['card_id'] ?? 0);
        $was     = tx_cents($old['amount']);
        $now     = tx_cents($tx['amount']);
        $cards   = tx_lock_cards($pdo, $uid, [$oldCard, $newCard]);
        $counts  = $old['source'] !== 'import';

        if ($counts && $newCard && ($newCard !== $oldCard || $now !== $was)) {
            $used = tx_cents($cards[$newCard]['balance']) - ($newCard === $oldCard ? $was : 0);
            tx_check_limit($cards[$newCard], $used, $now);
        }
        $pdo->prepare('UPDATE transactions SET amount = :amt, description = :desc, category = :cat, card_id = :cid, transaction_date = :d
                       WHERE id = :id AND user_id = :uid')
            ->execute([':amt' => number_format($now / 100, 2, '.', ''), ':desc' => $tx['description'], ':cat' => ($tx['category'] ?? null) ?: null,
                       ':cid' => $newCard ?: null, ':d' => $tx['transaction_date'], ':id' => $id, ':uid' => $uid]);
        if (!$counts) return;
        if ($oldCard === $newCard) {
            // Mesmo cartão: só a diferença. Tirar o valor antigo e voltar a somar dava outro resultado se parasse no zero.
            if ($newCard) tx_card_add($pdo, $uid, $newCard, $now - $was);
        } else {
            if ($oldCard) tx_card_add($pdo, $uid, $oldCard, -$was);
            if ($newCard) tx_card_add($pdo, $uid, $newCard, $now);
        }
    });
}

function tx_delete(PDO $pdo, int $uid, int $id): void {
    tx_atomic($pdo, function () use ($pdo, $uid, $id): void {
        $old  = tx_lock($pdo, $uid, $id);
        $card = (int) $old['card_id'];
        if ($card && $old['source'] !== 'import') {
            tx_lock_cards($pdo, $uid, [$card]);
            tx_card_add($pdo, $uid, $card, -tx_cents($old['amount']));
        }
        $pdo->prepare('DELETE FROM transactions WHERE id = :id AND user_id = :uid')->execute([':id' => $id, ':uid' => $uid]);
    });
}
