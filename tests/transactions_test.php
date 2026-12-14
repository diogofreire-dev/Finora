<?php
// tests/transactions_test.php — as regras das transações e do saldo dos cartões, vistas pelo site.
// Precisa da base de dados e do site a correr. Cria duas contas temporárias (@finora.test) e apaga-as no fim.
// O saldo do cartão é o que está em uso: criar soma, apagar desconta, editar acerta a diferença, e nunca
// fica abaixo de zero (a compra pode já ter sido paga com "Pagar extrato").
// Uso: php tests/transactions_test.php http://localhost/Finora/site   (sai com código 1 se algum caso falhar)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/browser.php';
require_once __DIR__ . '/../site/helpers/transactions.php';
require_once __DIR__ . '/../site/helpers/import_rows.php';

$base = rtrim($argv[1] ?? '', '/');
if ($base === '') { fwrite(STDERR, "Uso: php tests/transactions_test.php <url da pasta site>\n"); exit(2); }

$pw    = 'Aa1!' . bin2hex(random_bytes(8));
$email = 'tx-' . bin2hex(random_bytes(5)) . '@finora.test';
$uid   = test_account($pdo, $email, $pw);
$other = test_account($pdo, 'tx-' . bin2hex(random_bytes(5)) . '@finora.test', $pw);
$pdo->prepare("INSERT INTO subscriptions (user_id, status) VALUES (:u, 'comp')")->execute([':u' => $uid]);   // Ler fatura é do Pro

$today = date('Y-m-d');
$card  = function (int $owner, string $name, float $limit, float $balance = 0) use ($pdo): int {
    $pdo->prepare('INSERT INTO cards (user_id, name, limit_amount, balance) VALUES (:u, :n, :l, :b)')
        ->execute([':u' => $owner, ':n' => $name, ':l' => $limit, ':b' => $balance]);
    return (int) $pdo->lastInsertId();
};
$balance = function (int $id) use ($pdo): string {
    $st = $pdo->prepare('SELECT balance FROM cards WHERE id = :id');
    $st->execute([':id' => $id]);
    return (string) $st->fetchColumn();
};
$last = function () use ($pdo, $uid): array {
    $st = $pdo->prepare('SELECT * FROM transactions WHERE user_id = :u ORDER BY id DESC LIMIT 1');
    $st->execute([':u' => $uid]);
    return $st->fetch() ?: [];
};
$count = function (int $owner) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM transactions WHERE user_id = :u');
    $st->execute([':u' => $owner]);
    return (int) $st->fetchColumn();
};

$b = new Browser($base);
check('entrar', $b->login($email, $pw));
$fields = fn(array $f) => $f + ['amount' => '10.00', 'description' => 'Compra de teste', 'category' => 'Compras', 'card_id' => '', 'transaction_date' => $today];
$create = fn(array $f) => $b->post('pages/create_transaction.php', $fields($f));
$edit   = fn(int $id, array $f) => $b->post("pages/edit_transaction.php?id=$id", $fields($f));
$delete = fn(int $id) => $b->post('pages/transactions.php', ['action' => 'delete', 'transaction_id' => $id]);
$refused = function (string $name, callable $do) use ($count, $uid) {
    $n = $count($uid); $do();
    check($name, $count($uid) === $n);
};

$A = $card($uid, 'Cartão A', 100);
$B = $card($uid, 'Cartão B', 500);
$free = $card($uid, 'Sem limite', 0);
$foreign = $card($other, 'De outra pessoa', 1000);

echo "Criar\n";
$create([]);
check('sem cartão', $last()['amount'] === '10.00' && $last()['card_id'] === null && $last()['category'] === 'Compras');
$create(['amount' => '60.50', 'card_id' => $A]);
check('com cartão: soma ao saldo', $balance($A) === '60.50' && (int) $last()['card_id'] === $A, $balance($A));
$refused('acima do limite: recusada', fn() => $create(['amount' => '39.51', 'card_id' => $A]));
check('  e o saldo não muda', $balance($A) === '60.50', $balance($A));
$create(['amount' => '39.50', 'card_id' => $A]);
check('até ao limite exato: aceite', $balance($A) === '100.00', $balance($A));
$tLimit = (int) $last()['id'];
$create(['amount' => '9000', 'card_id' => $free]);
check('cartão sem limite: aceite', $balance($free) === '9000.00', $balance($free));
$refused('valor zero', fn() => $create(['amount' => '0']));
$refused('valor negativo', fn() => $create(['amount' => '-5']));
$refused('valor que não é um número', fn() => $create(['amount' => 'abc']));
$refused('valor maior do que a base de dados guarda', fn() => $create(['amount' => '123456789012']));
$refused('descrição com menos de 3 caracteres', fn() => $create(['description' => 'ab']));
$refused('descrição com mais de 255 caracteres', fn() => $create(['description' => str_repeat('a', 256)]));
$refused('data no futuro', fn() => $create(['transaction_date' => date('Y-m-d', strtotime('+2 days'))]));
$refused('data que não existe', fn() => $create(['transaction_date' => '2026-02-31']));
$refused('sem data', fn() => $create(['transaction_date' => '']));
$refused('cartão de outra pessoa', fn() => check('  responde 403', $create(['card_id' => $foreign])[0] === 403));
check('  e o saldo dela não muda', $balance($foreign) === '0.00');

echo "Editar\n";
$edit($tLimit, ['amount' => '20.00', 'card_id' => $A]);
check('mesmo cartão, valor menor: acerta a diferença', $balance($A) === '80.50', $balance($A));
$edit($tLimit, ['amount' => '39.50', 'card_id' => $A]);
check('o valor antigo não conta para o limite', $balance($A) === '100.00', $balance($A));
$edit($tLimit, ['amount' => '39.51', 'card_id' => $A]);
check('acima do limite: recusada', $balance($A) === '100.00' && $last()['amount'] !== '39.51', $balance($A));
$edit($tLimit, ['amount' => '50.00', 'card_id' => $B, 'description' => 'Mudou de cartão', 'category' => 'Casa']);
check('mudar de cartão: sai de um e entra no outro', $balance($A) === '60.50' && $balance($B) === '50.00', $balance($A) . ' / ' . $balance($B));
$st = $pdo->prepare('SELECT * FROM transactions WHERE id = :id'); $st->execute([':id' => $tLimit]); $row = $st->fetch();
check('  e os outros campos ficam gravados', $row['description'] === 'Mudou de cartão' && $row['category'] === 'Casa' && $row['amount'] === '50.00');
$edit($tLimit, ['amount' => '50.00', 'card_id' => '']);
check('tirar o cartão: desconta', $balance($B) === '0.00', $balance($B));
$edit($tLimit, ['amount' => '30.00', 'card_id' => $B]);
check('voltar a pôr um cartão: soma', $balance($B) === '30.00', $balance($B));

echo "Depois de pagar o extrato\n";
$b->post('pages/cards.php', ['action' => 'pay', 'card_id' => $B, 'amount' => '25.00', 'paid_on' => $today]);
check('pagar baixa o saldo', $balance($B) === '5.00', $balance($B));
$edit($tLimit, ['amount' => '10.00', 'card_id' => $B]);
check('editar para menos não passa abaixo de zero', $balance($B) === '0.00', $balance($B));

echo "Apagar\n";
$create(['amount' => '15.00', 'card_id' => $A]); $tx = (int) $last()['id'];
check('antes de apagar', $balance($A) === '75.50', $balance($A));
$n = $count($uid); $delete($tx);
check('desconta do saldo', $balance($A) === '60.50' && $count($uid) === $n - 1, $balance($A));
$delete($tx);
check('apagar outra vez não volta a descontar', $balance($A) === '60.50', $balance($A));
$delete($tLimit);
check('apagar uma compra já paga não passa abaixo de zero', $balance($B) === '0.00', $balance($B));

echo "Dados de outra pessoa\n";
$pdo->prepare('INSERT INTO transactions (user_id, card_id, amount, description, transaction_date) VALUES (:u, :c, 40, "Da outra conta", CURDATE())')->execute([':u' => $other, ':c' => $foreign]);
$foreignTx = (int) $pdo->lastInsertId();
$pdo->prepare('UPDATE cards SET balance = 40 WHERE id = :id')->execute([':id' => $foreign]);
$delete($foreignTx);
check('não se apaga', $count($other) === 1 && $balance($foreign) === '40.00');
[$code, $to] = $b->req("pages/edit_transaction.php?id=$foreignTx");
check('não se vê para editar', $code === 302 && str_contains($to, 'transactions.php'));

echo "Ler fatura\n";
$scan = fn(array $f) => $b->post('pages/scan_fatura.php', $f + ['action' => 'save', 'amount' => '12,40', 'transaction_date' => $today, 'description' => 'Loja do QR', 'category' => 'Alimentação', 'card_id' => $A, 'nif' => '501964843']);
$scan([]);
$row = $last();
check('grava com o NIF e soma ao saldo', $row['source'] === 'qr' && (int) $row['source_id'] === 501964843 && $row['amount'] === '12.40' && $balance($A) === '72.90', $balance($A));
$refused('acima do limite: recusada', fn() => $scan(['amount' => '27,11']));
check('  e o saldo não muda', $balance($A) === '72.90', $balance($A));

echo "Lembrete pago\n";
$reminder = function (bool $tx) use ($pdo, $uid, $A, $b, $today) {
    $pdo->prepare("INSERT INTO payment_reminders (user_id, name, amount, category, card_id, due_date, recurrence) VALUES (:u, 'Ginásio', 50, 'Saúde', :c, :d, 'once')")
        ->execute([':u' => $uid, ':c' => $A, ':d' => $today]);
    $id = (int) $pdo->lastInsertId();
    $b->post('pages/reminders.php', ['action' => 'mark_paid', 'reminder_id' => $id, 'paid_date' => $today] + ($tx ? ['create_transaction' => '1'] : []));
    $st = $pdo->prepare('SELECT r.paid, h.transaction_id FROM payment_reminders r LEFT JOIN reminder_history h ON h.reminder_id = r.id WHERE r.id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch();
};
$n = $count($uid); $r = $reminder(false);
check('sem criar transação: só fica pago', (int) $r['paid'] === 1 && $r['transaction_id'] === null && $count($uid) === $n && $balance($A) === '72.90', $balance($A));
$r = $reminder(true);
check('a criar transação: soma ao saldo, mesmo acima do limite (já foi pago)', (int) $r['paid'] === 1 && (int) $r['transaction_id'] === (int) $last()['id'] && $balance($A) === '122.90', $balance($A));

echo "Transações importadas (histórico)\n";
$H = $card($uid, 'Com histórico', 200, 100);
import_save($pdo, $uid, [['date' => $today, 'amount' => 30.0, 'desc' => 'Importada', 'category' => 'Outros', 'card_id' => $H]], false);
$imp = (int) $last()['id'];
check('importar não mexe no saldo', $balance($H) === '100.00' && $last()['source'] === 'import', $balance($H));
$edit($imp, ['amount' => '45.00', 'card_id' => $H]);
check('editar também não', $balance($H) === '100.00' && $last()['amount'] === '45.00', $balance($H));
$delete($imp);
check('apagar também não', $balance($H) === '100.00' && (int) $last()['id'] !== $imp, $balance($H));

echo "Regras (helpers/transactions.php)\n";
foreach (['12.50' => 12.5, '12,5' => 12.5, '.5' => 0.5, '7' => 7.0, '0' => null, '0.00' => null, '-1' => null, '' => null, '1.234' => null, '1e5' => null, '12abc' => null] as $raw => $want) {
    if (tx_amount((string) $raw) !== $want) check("valor \"$raw\"", false, var_export(tx_amount((string) $raw), true));
}
check('valores escritos de várias maneiras', tx_amount(['5']) === null && tx_amount('12,50') === 12.5);
$C = $card($uid, 'Cêntimos', 0.30, 0.10);
tx_create($pdo, $uid, ['amount' => '0.20', 'description' => 'Cêntimos', 'transaction_date' => $today, 'card_id' => $C]);
check('0,10 + 0,20 cabe num limite de 0,30', $balance($C) === '0.30', $balance($C));
[, $err] = tx_validate(['amount' => '5', 'description' => 'Compra', 'category' => 'Inventada', 'transaction_date' => $today]);
check('categoria fora da lista: recusada', array_keys($err) === ['category']);
[, $err] = tx_validate(['amount' => '5', 'description' => 'Compra', 'category' => 'Antiga', 'transaction_date' => $today], ['category' => 'Antiga']);
check('ao editar, uma categoria antiga pode ficar', $err === []);
$reason = function (callable $fn): string { try { $fn(); return 'aceite'; } catch (TxError $e) { return $e->reason; } };
$ok = ['amount' => 5, 'description' => 'Compra', 'transaction_date' => $today];
check('cartão de outra conta: não existe', $reason(fn() => tx_create($pdo, $uid, $ok + ['card_id' => $foreign])) === 'card_not_found');
check('editar uma transação de outra conta: não existe', $reason(fn() => tx_update($pdo, $uid, $foreignTx, $ok)) === 'not_found');
check('apagar uma transação de outra conta: não existe', $reason(fn() => tx_delete($pdo, $uid, $foreignTx)) === 'not_found');
check('  e nada mudou na outra conta', $count($other) === 1 && $balance($foreign) === '40.00');
check('uma recusa não deixa a transação da base de dados aberta', !$pdo->inTransaction());

echo "Dois pedidos ao mesmo tempo\n";
// A segunda ligação espera no máximo 1 s pelo bloqueio: se o tiver de esperar, as linhas estão protegidas
$pdo2 = (function () { require __DIR__ . '/../config/db.php'; return $pdo; })();
$pdo2->exec('SET innodb_lock_wait_timeout = 1');
$waits = function (callable $fn): bool { try { $fn(); return false; } catch (PDOException $e) { return ($e->errorInfo[1] ?? 0) === 1205; } };
$D = $card($uid, 'Corrida', 100);
$tx = tx_create($pdo, $uid, ['amount' => '10', 'description' => 'Corrida', 'transaction_date' => $today, 'card_id' => $D]);
$pdo->beginTransaction();
tx_delete($pdo, $uid, $tx);                                  // o primeiro pedido ainda não acabou…
check('o segundo a apagar espera pelo primeiro', $waits(fn() => tx_delete($pdo2, $uid, $tx)));
check('e criar no mesmo cartão também espera (limite certo)', $waits(fn() => tx_create($pdo2, $uid, ['amount' => '95'] + $ok + ['card_id' => $D])));
$pdo->commit();
check('depois, apagar outra vez não encontra nada', $reason(fn() => tx_delete($pdo2, $uid, $tx)) === 'not_found');
check('o saldo só foi descontado uma vez', $balance($D) === '0.00', $balance($D));

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
