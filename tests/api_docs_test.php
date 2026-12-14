<?php
// tests/api_docs_test.php — o docs/API.md diz a verdade? Compara-o com a API a correr: os endereços e métodos, a forma
// de cada exemplo (campos, ordem e tipos) e os códigos de erro.
// No documento, cada exemplo tem por cima um comentário <!-- exemplo: GET cards --> (ou "pedido:", para o corpo a enviar).
// Precisa da base de dados e do site a correr. Cria uma conta temporária (@finora.test) e apaga-a no fim.
// Uso: php tests/api_docs_test.php http://localhost/Finora/site   (sai com código 1 se algum caso falhar)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/browser.php';
require_once __DIR__ . '/../site/helpers/api_tokens.php';
require_once __DIR__ . '/../site/helpers/account_data.php';

$base = rtrim($argv[1] ?? '', '/');
if ($base === '') { fwrite(STDERR, "Uso: php tests/api_docs_test.php <url da pasta site>\n"); exit(2); }
$doc = (string) file_get_contents(__DIR__ . '/../docs/API.md');
$src = fn(string $f): string => (string) file_get_contents(__DIR__ . "/../site/api/$f");
$same = function (array $a, array $b): bool { sort($a); sort($b); return $a === $b; };

echo "Endereços\n";
preg_match_all('/^\| `([A-Z]+)` \| `([a-z\/{}]+)` \|/m', $doc, $m, PREG_SET_ORDER);
$documented = [];
foreach ($m as [, $method, $path]) $documented[$path][] = $method;
preg_match_all("/^    '([a-z\/{}]+)'\s*=>/m", $src('index.php'), $m);
check('os do documento são os do código', $same(array_keys($documented), $m[1]), json_encode(array_keys($documented)) . ' / ' . json_encode($m[1]));
foreach ($documented as $path => $methods) {
    [$c, , $h] = api('PATCH', str_replace('{id}', '1', $path));   // um método que nenhum aceita: a resposta diz quais aceita
    preg_match('/^Allow: (.+?)\r?$/mi', $h, $allow);
    check("$path: " . implode(', ', $methods), $c === 405 && $same($methods, explode(', ', $allow[1] ?? '')), $allow[1] ?? "HTTP $c");
}

echo "Exemplos\n";
preg_match_all('/<!-- (exemplo|pedido): (.+?) -->\s*```json\n(.*?)\n```/s', $doc, $m, PREG_SET_ORDER);
$examples = [];
foreach ($m as [, $kind, $name, $json]) $examples["$kind $name"] = json_decode($json, true);
check('todos são JSON válido', $examples !== [] && !in_array(null, $examples, true) && count($m) === substr_count($doc, '```json'), count($m) . ' de ' . substr_count($doc, '```json'));

// Uma conta com tudo preenchido, para nenhum campo do documento vir a null
$uid = test_account($pdo, 'apid-' . bin2hex(random_bytes(5)) . '@finora.test', 'Aa1!' . bin2hex(random_bytes(8)));
$v = b64url(random_bytes(48));
$code = api_code_create($pdo, $uid, b64url(hash('sha256', $v, true)), 'Pixel 9');
$today = db_today($pdo); $day = fn(string $mod): string => (new DateTimeImmutable($today))->modify($mod)->format('Y-m-d');
$ins = function (string $table, array $row) use ($pdo, $uid): int {   // $table e colunas escritas aqui no teste
    $row += ['user_id' => $uid];
    $pdo->prepare("INSERT INTO $table (" . implode(',', array_keys($row)) . ') VALUES (' . rtrim(str_repeat('?,', count($row)), ',') . ')')->execute(array_values($row));
    return (int) $pdo->lastInsertId();
};
$card = $ins('cards', ['name' => 'Visa', 'limit_amount' => 1000, 'balance' => 10, 'bank' => 'santander', 'color' => 'red']);
foreach ([1, 2] as $i) $ins('transactions', ['card_id' => $card, 'amount' => 5.5, 'description' => "Compra $i", 'category' => 'Compras', 'transaction_date' => $today]);
$ins('budgets', ['name' => 'Compras', 'amount' => 30, 'period' => 'monthly', 'category' => 'Compras', 'card_id' => $card, 'start_date' => $today]);
$ins('payment_reminders', ['name' => 'Netflix', 'amount' => 13.99, 'category' => 'Entretenimento', 'card_id' => $card, 'due_date' => $day('+1 day'), 'recurrence' => 'monthly']);
$goal = $ins('future_goals', ['name' => 'Viagem', 'target_amount' => 500, 'target_date' => $day('+100 days')]);
$ins('savings', ['goal_id' => $goal, 'amount' => 50, 'note' => 'Sobrou', 'saved_on' => $today]);

// Compara a forma: os mesmos campos, pela mesma ordem, com os mesmos tipos. Devolve a primeira diferença, ou null.
$shape = function ($doc, $real, string $at = '') use (&$shape): ?string {
    $type = fn($v): string => is_int($v) || is_float($v) ? 'número' : get_debug_type($v);
    if ($type($doc) !== $type($real)) return "$at: o documento diz {$type($doc)}, a API {$type($real)}";
    if (is_int($doc) && is_float($real)) return "$at: o documento mostra um inteiro, a API não";
    if (!is_array($doc)) return null;
    if (array_is_list($doc) && array_is_list($real)) return $doc && $real ? $shape($doc[0], $real[0], "{$at}[]") : "$at: lista vazia, não dá para comparar";
    if (array_keys($doc) !== array_keys($real)) return "$at: " . json_encode(array_keys($doc)) . ' / ' . json_encode(array_keys($real));
    foreach ($doc as $k => $x) if ($why = $shape($x, $real[$k], "$at.$k")) return $why;
    return null;
};
$seen = [];
$compare = function (string $name, int $want, array $res) use (&$seen, $examples, $shape): void {
    $seen[] = "exemplo $name";
    $doc = $examples["exemplo $name"] ?? null;
    $why = $doc === null ? 'não está no documento' : ($res[0] !== $want ? "HTTP {$res[0]}" : $shape($doc, $res[1]));
    check($name, $why === null, (string) $why);
};
$res = api('POST', 'token', null, ['code' => $code, 'code_verifier' => $v]);
$compare('POST token', 200, $res);
$token = $res[1]['token'] ?? '';
foreach (['me', 'overview', 'transactions', 'cards', 'budgets', 'reminders', 'savings', 'categories'] as $r)
    $compare("GET $r", 200, api('GET', $r . ($r === 'transactions' ? '?limit=1' : ''), $token));   // limit=1: para haver next_cursor
$key  = fn(): string => 'Idempotency-Key: ' . bin2hex(random_bytes(16));
$body = ['date' => $today, 'card_id' => $card] + ($examples['pedido POST transactions'] ?? []);   // o corpo do documento, com a data e o cartão desta conta
$seen[] = 'pedido POST transactions';
$res  = api('POST', 'transactions', $token, $body, [$key()]);
$compare('POST transactions', 201, $res);
$id   = $res[1]['transaction']['id'] ?? 0;
$compare('PUT transactions/{id}', 200, api('PUT', "transactions/$id", $token, ['amount_cents' => 1400] + $body));
$compare('erro 422', 422, api('POST', 'transactions', $token, ['amount_cents' => 0] + $body, [$key()]));
check('nenhum exemplo ficou por comparar', $same($seen, array_keys($examples)), json_encode(array_values(array_diff(array_keys($examples), $seen))));

echo "Códigos de erro\n";
preg_match_all('/^\| (\d{3}) \| `([a-z_]+)` \|/m', $doc, $m, PREG_SET_ORDER);
$docErrors = array_map(fn($x) => "$x[1] $x[2]", $m);
$code = '';
foreach (['index.php', 'resources.php', 'write.php'] as $f) $code .= $src($f);
preg_match_all("/(?:api_error|new ApiRefusal)\((\d{3}), '([a-z_]+)'/", $code, $m, PREG_SET_ORDER);
$realErrors = array_values(array_unique(array_map(fn($x) => "$x[1] $x[2]", $m)));
$realErrors[] = '422 over_limit';   // vem do TxError (helpers/transactions.php)
check('a tabela tem todos, e só esses', $same($docErrors, $realErrors), 'faltam ' . json_encode(array_values(array_diff($realErrors, $docErrors))) . ', a mais ' . json_encode(array_values(array_diff($docErrors, $realErrors))));

echo "Limites e prazos escritos no documento\n";
foreach ([
    API_REDIRECT, 'dura ' . API_CODE_MINUTES . ' minutos', '- ' . API_TOKEN_IDLE . ' dias sem uso, ou ' . API_TOKEN_DAYS . ' dias desde o login',
    'mais de ' . API_MAX_DEVICES . ' telemóveis', API_RATE_PER_MIN . ' pedidos por minuto', 'uma repetição durante ' . API_KEY_DAYS . ' dias',
] as $text) check($text, str_contains($doc, $text));
preg_match_all('/\]\((?!https?:|#)([^)#]+)/', $doc, $m);
check('as ligações para ficheiros existem', $m[1] !== [] && !array_filter($m[1], fn($f) => !file_exists(__DIR__ . "/../docs/$f")), json_encode($m[1]));

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
