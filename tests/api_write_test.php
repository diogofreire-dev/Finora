<?php
// tests/api_write_test.php — registar, editar e apagar transações pela API, sem registos repetidos e só na própria conta.
// Precisa da base de dados e do site a correr. Cria duas contas temporárias (@finora.test) e apaga-as no fim.
// Os casos "ao mesmo tempo" só provam alguma coisa se o servidor tiver vários processos: com php -S, PHP_CLI_SERVER_WORKERS=4.
// Uso: php tests/api_write_test.php http://localhost/Finora/site   (sai com código 1 se algum caso falhar)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/browser.php';

$base = rtrim($argv[1] ?? '', '/');
if ($base === '') { fwrite(STDERR, "Uso: php tests/api_write_test.php <url da pasta site>\n"); exit(2); }

$pw = 'Aa1!' . bin2hex(random_bytes(8));
$uid = test_account($pdo, 'apiw-' . bin2hex(random_bytes(5)) . '@finora.test', $pw); $uidB = test_account($pdo, 'apiw-' . bin2hex(random_bytes(5)) . '@finora.test', $pw);
$token = test_token($pdo, $uid); $tokenB = test_token($pdo, $uidB);
$val   = function (string $sql, array $args = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetchColumn(); };
$card  = function (int $u, string $name, float $limit, float $balance = 0) use ($pdo): int {
    $pdo->prepare('INSERT INTO cards (user_id, name, limit_amount, balance) VALUES (?, ?, ?, ?)')->execute([$u, $name, $limit, $balance]);
    return (int) $pdo->lastInsertId();
};
$today = (string) $val('SELECT CURDATE()');
$visa  = $card($uid, 'Visa', 100); $debit = $card($uid, 'Débito', 0); $cardB = $card($uidB, 'Da outra conta', 0);
$bal   = fn(int $id): string => (string) $val('SELECT balance FROM cards WHERE id = ?', [$id]);
$count = fn(?int $u = null): int => (int) $val('SELECT COUNT(*) FROM transactions WHERE user_id = ?', [$u ?? $uid]);
$key   = fn(): string => bin2hex(random_bytes(16));
$tx    = fn(array $x = []): array => $x + ['amount_cents' => 1250, 'description' => 'Almoço', 'category' => 'Alimentação', 'date' => $today, 'card_id' => null];
$post  = fn(array $body, ?string $k = null, ?string $t = null): array => api('POST', 'transactions', $t ?? $token, $body, ['Idempotency-Key: ' . ($k ?? $key())]);
// Uma folga no limite por minuto: este teste faz muitos pedidos seguidos
$fresh = fn() => $pdo->prepare('UPDATE api_tokens SET hits = 0 WHERE user_id IN (?, ?)')->execute([$uid, $uidB]);
// Vários pedidos ao mesmo tempo. Devolve [[código, json], …]
$together = function (array $requests) use ($base, $token): array {
    $mh = curl_multi_init(); $hs = [];
    foreach ($requests as [$method, $path, $body, $headers]) {
        $ch = curl_init("$base/api/v1/$path");
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
                                CURLOPT_HTTPHEADER => array_merge(["Authorization: Bearer $token", 'Content-Type: application/json'], $headers)]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        curl_multi_add_handle($mh, $ch); $hs[] = $ch;
    }
    do { curl_multi_exec($mh, $on); curl_multi_select($mh, 0.1); } while ($on);
    return array_map(fn($ch) => [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode((string) curl_multi_getcontent($ch), true)], $hs);
};

echo "Registar\n";
[$c, $j] = $post($tx(['card_id' => $visa, 'description' => "  Almoço \n <b>bom</b> "]));
$id = $j['transaction']['id'] ?? 0;
check('201 e a transação completa', $c === 201 && $j['transaction'] === ['id' => $id, 'amount_cents' => 1250, 'description' => 'Almoço   <b>bom</b>', 'category' => 'Alimentação', 'date' => $today, 'card' => ['id' => $visa, 'name' => 'Visa']], json_encode($j, JSON_UNESCAPED_UNICODE));
check('o saldo do cartão subiu', $bal($visa) === '12.50', $bal($visa));
check('aparece na lista da app', in_array($id, array_column(api('GET', 'transactions', $token)[1]['transactions'], 'id'), true));
[$c, $j] = $post($tx(['amount_cents' => 1, 'category' => null]));
check('um cêntimo, sem cartão nem categoria', $c === 201 && $j['transaction']['amount_cents'] === 1 && $j['transaction']['card'] === null && $val('SELECT amount FROM transactions WHERE id = ?', [$j['transaction']['id']]) === '0.01');

echo "Recusas: 422 com o campo, e nada gravado\n";
$n = $count();
$cases = [
    'valor zero' => [['amount_cents' => 0], 'amount_cents'], 'valor negativo' => [['amount_cents' => -500], 'amount_cents'], 'valor com decimais' => [['amount_cents' => 12.5], 'amount_cents'],
    'valor em texto' => [['amount_cents' => '1250'], 'amount_cents'], 'valor enorme' => [['amount_cents' => 99999999999], 'amount_cents'], 'descrição curta' => [['description' => 'ab'], 'description'],
    'descrição enorme' => [['description' => str_repeat('a', 256)], 'description'], 'descrição que não é texto' => [['description' => ['a']], 'description'],
    'categoria inventada' => [['category' => 'Inventada'], 'category'], 'categoria que não é texto' => [['category' => 5], 'category'],
    'data no futuro' => [['date' => date('Y-m-d', strtotime("$today +2 days"))], 'date'], 'data impossível' => [['date' => '2026-02-30'], 'date'], 'data com hora' => [['date' => "$today 10:00"], 'date'],
    'cartão de outra conta' => [['card_id' => $cardB], 'card_id'], 'cartão que não existe' => [['card_id' => 4294967290], 'card_id'], 'cartão em texto' => [['card_id' => "$visa"], 'card_id'],
];
foreach ($cases as $name => [$x, $field]) {
    [$c, $j] = $post($tx($x));
    check($name, $c === 422 && $j['error']['code'] === 'invalid_fields' && isset($j['error']['fields'][$field]) && count($j['error']['fields']) === 1, "HTTP $c " . json_encode($j, JSON_UNESCAPED_UNICODE));
}
$short = $tx(); unset($short['card_id'], $short['date']);
[$c, $j] = $post($short);
check('campos em falta: diz quais', $c === 422 && array_keys($j['error']['fields']) === ['date', 'card_id'], json_encode($j));
check('campo desconhecido (ex.: user_id)', $post($tx(['user_id' => $uidB]))[0] === 400);
[$c, $j] = $post($tx(['card_id' => $visa, 'amount_cents' => 8751]));
check('acima do limite do cartão', $c === 422 && $j['error']['code'] === 'over_limit');
check('nada ficou gravado e o saldo está igual', $count() === $n && $bal($visa) === '12.50' && $count($uidB) === 0 && $bal($cardB) === '0.00');

echo "Pedidos repetidos\n";
$fresh();
$k = $key(); $body = $tx(['card_id' => $visa, 'amount_cents' => 1000]); $n = $count();
[$c1, $a] = $post($body, $k); [$c2, $b] = $post($body, $k); [$c3, $d] = $post(array_reverse($body, true), $k);
check('a mesma chave três vezes: uma só compra', [$c1, $c2, $c3] === [201, 200, 200] && $a === $b && $b === $d && $count() === $n + 1, "$c1 $c2 $c3");
check('  e o saldo só subiu uma vez', $bal($visa) === '22.50', $bal($visa));
[$c, $j] = $post($tx(['amount_cents' => 1001, 'card_id' => $visa]), $k);
check('a mesma chave com outro valor: 422', $c === 422 && $j['error']['code'] === 'idempotency_key_reused');
check('a chave de uma conta não interfere com a de outra', $post($tx(), $k, $tokenB)[0] === 201 && $count($uidB) === 1);
check('outra chave, os mesmos dados: são duas compras', $post($body)[0] === 201 && $count() === $n + 2 && $bal($visa) === '32.50');
api('DELETE', 'transactions/' . $a['transaction']['id'], $token);
[$c, $j] = $post($body, $k);
check('repetir depois de apagada: 410, e não volta a aparecer', $c === 410 && $j['error']['code'] === 'already_deleted' && $count() === $n + 1 && $bal($visa) === '22.50');
$k = $key();
check('um pedido recusado não gasta a chave', $post($tx(['card_id' => $visa, 'amount_cents' => 9000]), $k)[0] === 422 && $post($tx(['amount_cents' => 9000]), $k)[0] === 201);
foreach (['sem chave' => null, 'chave curta' => 'abc', 'chave com espaços' => str_repeat('a b', 8), 'chave enorme' => str_repeat('a', 65)] as $name => $bad) {
    [$c, $j] = api('POST', 'transactions', $token, $tx(), $bad === null ? [] : ["Idempotency-Key: $bad"]);
    check("$name: 400", $c === 400 && $j['error']['code'] === 'idempotency_key_required');
}
check('a base de dados guarda só o hash da chave', (int) $val('SELECT COUNT(*) FROM api_requests WHERE user_id = ? AND key_hash = ?', [$uid, hash('sha256', $k)]) === 1 && (int) $val('SELECT COUNT(*) FROM api_requests WHERE key_hash = ?', [$k]) === 0);

$pdo->prepare('UPDATE api_requests SET created_at = NOW() - INTERVAL 31 DAY WHERE user_id = ? AND key_hash = ?')->execute([$uid, hash('sha256', $k)]);
$post($tx());
check('as chaves com mais de 30 dias são apagadas, as outras ficam', (int) $val('SELECT COUNT(*) FROM api_requests WHERE user_id = ? AND key_hash = ?', [$uid, hash('sha256', $k)]) === 0 && (int) $val('SELECT COUNT(*) FROM api_requests WHERE user_id = ?', [$uid]) > 3);

echo "Ao mesmo tempo\n";
$fresh();
$shared = $card($uid, 'Partilhado', 100); $n = $count(); $k = $key(); $same = $tx(['card_id' => $shared, 'amount_cents' => 1500]);
$codes = array_count_values(array_column($together(array_fill(0, 8, ['POST', 'transactions', $same, ["Idempotency-Key: $k"]])), 0));
check('8 pedidos iguais: uma compra', $codes == [201 => 1, 200 => 7] && $count() === $n + 1 && $bal($shared) === '15.00', json_encode($codes) . ' saldo ' . $bal($shared));
$codes = array_count_values(array_column($together(array_map(fn() => ['POST', 'transactions', $tx(['card_id' => $shared, 'amount_cents' => 2000]), ['Idempotency-Key: ' . $key()]], range(1, 8))), 0));
check('8 compras diferentes de 20 num cartão com 85: só cabem 4', $codes == [201 => 4, 422 => 4] && $bal($shared) === '95.00', json_encode($codes) . ' saldo ' . $bal($shared));
$k = $key(); $n = $count();
$codes = array_count_values(array_column($together(array_fill(0, 8, ['POST', 'transactions', $tx(['card_id' => $shared, 'amount_cents' => 5000]), ["Idempotency-Key: $k"]])), 0));
check('8 pedidos iguais que não cabem no cartão: todos recusados, nenhum erro 500', $codes == [422 => 8] && $count() === $n && $bal($shared) === '95.00', json_encode($codes));
$id4 = (int) $val('SELECT MAX(id) FROM transactions WHERE card_id = ?', [$shared]);
$codes = array_count_values(array_column($together(array_fill(0, 6, ['DELETE', "transactions/$id4", null, []])), 0));
check('apagar a mesma 6 vezes: desconta uma', $codes == [204 => 1, 404 => 5] && $bal($shared) === '75.00', json_encode($codes) . ' saldo ' . $bal($shared));

echo "Editar e apagar\n";
$fresh();
$id = $post($tx(['card_id' => $debit, 'amount_cents' => 3000]))[1]['transaction']['id'];
[$c, $j] = api('PUT', "transactions/$id", $token, $tx(['card_id' => $debit, 'amount_cents' => 2000, 'description' => 'Jantar', 'category' => null]));
check('editar devolve a transação nova', $c === 200 && $j['transaction']['amount_cents'] === 2000 && $j['transaction']['description'] === 'Jantar' && $j['transaction']['category'] === null && $bal($debit) === '20.00', json_encode($j));
check('repetir a edição não muda nada', api('PUT', "transactions/$id", $token, $tx(['card_id' => $debit, 'amount_cents' => 2000, 'description' => 'Jantar', 'category' => null]))[0] === 200 && $bal($debit) === '20.00');
check('passar para outro cartão acerta os dois saldos', api('PUT', "transactions/$id", $token, $tx(['card_id' => $shared, 'amount_cents' => 2000]))[0] === 200 && $bal($debit) === '0.00' && $bal($shared) === '95.00');
$part = $tx(); unset($part['card_id']);
check('editar com um campo em falta é recusado (não tira o cartão)', api('PUT', "transactions/$id", $token, $part)[0] === 422 && (int) $val('SELECT card_id FROM transactions WHERE id = ?', [$id]) === $shared);
$pdo->prepare("UPDATE transactions SET category = 'Antiga' WHERE id = ?")->execute([$id]);
check('uma categoria antiga pode ficar como está', api('PUT', "transactions/$id", $token, $tx(['card_id' => $shared, 'amount_cents' => 2000, 'category' => 'Antiga']))[0] === 200);
foreach (['editar' => ['PUT', $tx()], 'apagar' => ['DELETE', null]] as $name => [$m, $bd]) {
    check("$name a de outra conta: 404, e fica igual", api($m, "transactions/$id", $tokenB, $bd)[0] === 404 && (string) $val('SELECT amount FROM transactions WHERE id = ?', [$id]) === '20.00');
    check("$name sem token: 401", api($m, "transactions/$id", null, $bd)[0] === 401);
}
check('apagar: 204, e o saldo desce', api('DELETE', "transactions/$id", $token)[0] === 204 && $bal($shared) === '75.00');
check('apagar outra vez: 404', api('DELETE', "transactions/$id", $token)[0] === 404 && $bal($shared) === '75.00');
check('identificadores estranhos: 404', api('DELETE', 'transactions/0', $token)[0] === 404 && api('DELETE', 'transactions/1%20OR%201', $token)[0] === 404 && api('DELETE', 'transactions/9999999999', $token)[0] === 404);
check('apagar a lista toda não existe: 405', api('DELETE', 'transactions', $token)[0] === 405);
check('o token tem de ir no cabeçalho, também para gravar', api('POST', "transactions?token=$token", null, $tx(), ['Idempotency-Key: ' . $key()])[0] === 401);

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
