<?php
// site/api/write.php — registar, editar e apagar transações pela API. É a única coisa que a app pode mudar.
//
// As regras (valores, categorias, limite e saldo dos cartões) são as do site: helpers/transactions.php.
//
// Compras registadas duas vezes: no telemóvel é normal a ligação cair depois de o servidor gravar e antes de a
// resposta chegar. A app não sabe se gravou e volta a enviar. Por isso cada compra nova traz uma chave inventada
// pela app (cabeçalho Idempotency-Key), sempre a mesma quando repete o pedido:
//   - a chave e a compra gravam-se na mesma transação da base de dados: ou ficam as duas, ou nenhuma;
//   - a chave é única por conta, por isso dois pedidos iguais ao mesmo tempo também só gravam uma compra;
//   - repetir devolve a compra já registada. Se entretanto foi apagada, responde 410 e não a cria outra vez;
//   - a mesma chave com outros dados é um erro da app: 422, em vez de perder a segunda compra em silêncio;
//   - um pedido recusado (ex.: cartão sem limite) não gasta a chave.
// Editar (PUT) e apagar (DELETE) já se podem repetir sem estragos.
// Testes: tests/api_write_test.php

const API_KEY_DAYS  = 30;   // durante quanto tempo uma repetição é reconhecida (a app pode estar dias sem rede)
const API_TX_FIELDS = ['amount_cents', 'description', 'category', 'date', 'card_id'];

// Recusa a devolver à app. Uma exceção, e não api_error(), para a transação da base de dados ser desfeita.
class ApiRefusal extends RuntimeException {
    public function __construct(public readonly int $status, public readonly string $reason, string $message, public readonly array $extra = []) {
        parent::__construct($message);
    }
}

/**
 * Lê uma transação do corpo do pedido. Devolve [dados para tx_create/tx_update, erros por campo].
 * Os cinco campos são sempre obrigatórios (category e card_id podem ser null): se faltasse um ao editar,
 * não se sabia se era para apagar ou para deixar como estava.
 */
function api_transaction_input(array $in, ?array $current = null): array {
    if ($unknown = array_diff(array_keys($in), API_TX_FIELDS)) {
        throw new ApiRefusal(400, 'invalid_request', t('O campo {name} não existe.', ['name' => mb_substr((string) reset($unknown), 0, 40)]));
    }
    $errors = [];
    foreach (API_TX_FIELDS as $f) if (!array_key_exists($f, $in)) $errors[$f] = t('Falta este campo.');

    $cents  = $in['amount_cents'] ?? null;
    $text   = fn(string $k): string => is_string($in[$k] ?? null) ? preg_replace('/[\x00-\x1F\x7F]+/', ' ', $in[$k]) : '';
    [$tx, $bad] = tx_validate([
        'amount'           => is_int($cents) && $cents > 0 ? intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT) : null,
        'description'      => $text('description'),
        'category'         => $text('category'),
        'transaction_date' => $text('date'),
    ], $current);
    foreach ($bad as $f => $message) $errors += [['amount' => 'amount_cents', 'transaction_date' => 'date'][$f] ?? $f => $message];

    $category = $in['category'] ?? null;
    $card     = $in['card_id'] ?? null;
    if ($category !== null && !is_string($category)) $errors += ['category' => t('Escolhe uma categoria da lista.')];
    if ($card !== null && (!is_int($card) || $card < 1)) $errors += ['card_id' => t('Esse cartão não existe.')];
    if ($errors) throw new ApiRefusal(422, 'invalid_fields', reset($errors), ['fields' => $errors]);
    return $tx + ['card_id' => $card];
}

function api_find_transaction(PDO $pdo, int $uid, int $id): ?array {
    $st = $pdo->prepare('SELECT t.*, c.name AS card_name FROM transactions t LEFT JOIN cards c ON c.id = t.card_id WHERE t.id = :id AND t.user_id = :uid');
    $st->execute([':id' => $id, ':uid' => $uid]);
    return $st->fetch() ?: null;
}

// Corre $fn numa transação e repete-a se a base de dados a tiver desfeito por causa de outro pedido (deadlock)
function api_write(PDO $pdo, callable $fn) {
    for ($try = 1; ; $try++) {
        try {
            return tx_atomic($pdo, $fn);
        } catch (PDOException $e) {
            if ($e->getCode() !== '40001' || $try === 3) throw $e;
            usleep(random_int(5, 40) * 1000);
        } catch (TxError $e) {
            throw match ($e->reason) {
                'not_found'      => new ApiRefusal(404, 'not_found', $e->getMessage()),
                'card_not_found' => new ApiRefusal(422, 'invalid_fields', $e->getMessage(), ['fields' => ['card_id' => $e->getMessage()]]),
                default          => new ApiRefusal(422, $e->reason, $e->getMessage()),
            };
        }
    }
}

/**
 * POST transactions. Devolve [201, transação] quando grava e [200, transação] quando é uma repetição.
 * $key: o cabeçalho Idempotency-Key.
 */
function api_transaction_create(PDO $pdo, int $uid, ?string $key, array $in): array {
    if ($key === null || !preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $key)) {
        throw new ApiRefusal(400, 'idempotency_key_required', t('Falta o identificador do pedido.'));
    }
    $tx   = api_transaction_input($in);
    $hash = hash('sha256', $key);
    $body = hash('sha256', json_encode([tx_cents($tx['amount']), $tx['description'], $tx['category'], $tx['transaction_date'], $tx['card_id']]));

    $result = api_write($pdo, function () use ($pdo, $uid, $tx, $hash, $body): array {
        // Reserva a chave. Se outro pedido com a mesma chave estiver a meio, espera aqui que ele acabe.
        // Não é um INSERT simples com o erro de repetido apanhado: nesse caso os pedidos à espera ficavam todos
        // com a linha partilhada, bloqueavam-se uns aos outros (deadlock) e a app recebia um 500.
        $st = $pdo->prepare('INSERT INTO api_requests (user_id, key_hash, body_hash) VALUES (:u, :k, :b) ON DUPLICATE KEY UPDATE user_id = user_id');
        $st->execute([':u' => $uid, ':k' => $hash, ':b' => $body]);
        if ($st->rowCount() !== 1) {   // já existia
            $st = $pdo->prepare('SELECT body_hash, transaction_id FROM api_requests WHERE user_id = :u AND key_hash = :k FOR UPDATE');
            $st->execute([':u' => $uid, ':k' => $hash]);
            $seen = $st->fetch();
            if (!hash_equals($seen['body_hash'], $body)) throw new ApiRefusal(422, 'idempotency_key_reused', t('Este identificador já foi usado noutro pedido.'));
            $row = api_find_transaction($pdo, $uid, (int) $seen['transaction_id']);
            if (!$row) throw new ApiRefusal(410, 'already_deleted', t('Esta transação já foi registada e depois apagada.'));
            return [200, $row];
        }
        $id = tx_create($pdo, $uid, $tx);
        $pdo->prepare('UPDATE api_requests SET transaction_id = :t WHERE user_id = :u AND key_hash = :k')->execute([':t' => $id, ':u' => $uid, ':k' => $hash]);
        return [201, api_find_transaction($pdo, $uid, $id)];
    });
    try {   // a compra já está gravada: se a limpeza falhar, fica para a próxima
        $pdo->prepare('DELETE FROM api_requests WHERE user_id = :u AND created_at < NOW() - INTERVAL ' . API_KEY_DAYS . ' DAY')->execute([':u' => $uid]);
    } catch (PDOException $e) { error_log('[api] limpeza de chaves: ' . $e->getMessage()); }
    return $result;
}

// PUT transactions/{id}: substitui os cinco campos
function api_transaction_update(PDO $pdo, int $uid, int $id, array $in): array {
    $current = api_find_transaction($pdo, $uid, $id) ?? throw new ApiRefusal(404, 'not_found', t('Transação não encontrada.'));
    $tx = api_transaction_input($in, $current);
    api_write($pdo, fn() => tx_update($pdo, $uid, $id, $tx));
    return api_find_transaction($pdo, $uid, $id) ?? throw new ApiRefusal(404, 'not_found', t('Transação não encontrada.'));
}

function api_transaction_delete(PDO $pdo, int $uid, int $id): void {
    api_write($pdo, fn() => tx_delete($pdo, $uid, $id));
}
