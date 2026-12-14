<?php
// tests/api_test.php — a entrada da app para telemóvel: autorização no browser, código com PKCE e tokens.
// Precisa da base de dados e do site a correr. Cria duas contas temporárias (@finora.test) e apaga-as no fim.
// Uso: php tests/api_test.php http://localhost/Finora/site   (sai com código 1 se algum caso falhar)
// Ligar um telemóvel envia um email de aviso: corre isto com a chave da Brevo do ficheiro de exemplo.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/browser.php';
require_once __DIR__ . '/../site/helpers/api_tokens.php';

$base = rtrim($argv[1] ?? '', '/');
if ($base === '') { fwrite(STDERR, "Uso: php tests/api_test.php <url da pasta site>\n"); exit(2); }

// Um pedido da app: sem cookies, com o token no cabeçalho. Devolve [código, json, cabeçalhos]
function api(string $method, string $path, ?string $token = null, $body = null, array $headers = []): array {
    global $base;
    $ch = curl_init("$base/api/v1/$path");
    if ($token !== null) $headers[] = "Authorization: Bearer $token";
    if (is_array($body)) { $body = json_encode($body); $headers[] = 'Content-Type: application/json'; }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = (string) curl_exec($ch);
    $n = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode(substr($raw, $n), true), substr($raw, 0, $n)];
}
$pkce = function (): array { $v = b64url(random_bytes(48)); return [$v, b64url(hash('sha256', $v, true))]; };
$swap = fn(string $code, string $verifier) => api('POST', 'token', null, ['code' => $code, 'code_verifier' => $verifier]);
// Um token pronto a usar, sem passar pelo browser
$connect = function (int $uid, string $device = 'Telemóvel de teste') use ($pdo, $pkce): string {
    [$v, $c] = $pkce();
    return api_code_exchange($pdo, api_code_create($pdo, $uid, $c, $device), $v)['token'];
};
$row = function (string $sql, array $args = []) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetch(); };
$throttleReset = fn() => $pdo->exec("DELETE FROM auth_throttle WHERE action = 'api_token'");
$throttleReset();
register_shutdown_function($throttleReset);

$pw = 'Aa1!' . bin2hex(random_bytes(8)); $pw2 = 'Bb2!' . bin2hex(random_bytes(8));
$email = 'api-' . bin2hex(random_bytes(5)) . '@finora.test'; $emailB = 'api-' . bin2hex(random_bytes(5)) . '@finora.test';
$uid = test_account($pdo, $email, $pw); $uidB = test_account($pdo, $emailB, $pw);

echo "Autorizar no browser\n";
[$verifier, $challenge] = $pkce(); $state = b64url(random_bytes(24));
$page = 'pages/app_authorize.php?' . http_build_query(['challenge' => $challenge, 'state' => $state, 'device' => 'Pixel <b>8</b>']);
$b = new Browser($base);
[$code, $to] = $b->req($page);
check('sem sessão vai para o login', $code === 302 && str_contains($to, 'auth/login.php?next='));
$login = 'auth/login.php?' . parse_url($to, PHP_URL_QUERY);
[, , $html] = $b->req($login);
check('o botão do Google leva a página pedida', str_contains($html, 'google_redirect.php?next=') && str_contains(html_entity_decode($html), 'app_authorize.php'));
[$code, $to] = $b->post($login, ['email' => $email, 'password' => $pw]);
check('depois do login volta à autorização', str_contains($to, 'app_authorize.php') && str_contains($to, $challenge), $to);
[, , $html] = $b->req($page);
check('mostra a conta e o telemóvel, sem deixar passar HTML', str_contains($html, $email) && str_contains($html, 'Pixel &lt;b&gt;8&lt;/b&gt;') && !str_contains($html, '<b>8</b>'));
check('a página e o login não podem ser metidos num iframe', str_contains($b->headers($page), "frame-ancestors 'none'") && str_contains(api('GET', '../../auth/login.php')[2], "frame-ancestors 'none'"));
preg_match_all('/href="([^"]+)"/', $html, $m);
$hrefs = array_map('html_entity_decode', $m[1]);
check('"Cancelar" volta à app sem código', in_array(API_REDIRECT . '?error=access_denied&state=' . $state, $hrefs, true));
$switch = current(array_filter($hrefs, fn($h) => str_contains($h, 'logout.php?next=')));
$other = new Browser($base); $other->login($email, $pw);
$to = $other->req('auth/' . basename(parse_url((string) $switch, PHP_URL_PATH)) . '?' . parse_url((string) $switch, PHP_URL_QUERY))[1];
check('"Usar outra conta" sai e guarda o pedido', str_contains($to, 'login.php?next=') && str_contains($to, $challenge) && $other->req('dashboard.php')[0] === 302, $to);
check('  e sair não manda para outro site', !str_contains((new Browser($base))->req('auth/logout.php?next=' . urlencode('https://exemplo.pt/'))[1], 'exemplo.pt'));
$codes = fn(int $u) => (int) $row('SELECT COUNT(*) AS n FROM api_codes WHERE user_id = :u', [':u' => $u])['n'];
check('sem o token CSRF: recusado', $b->req($page, [])[0] === 403 && $codes($uid) === 0);
foreach (['challenge curto' => ['challenge' => 'abc'], 'sem state' => ['state' => ''], 'challenge em falta' => ['challenge' => null]] as $name => $bad) {
    $q = 'pages/app_authorize.php?' . http_build_query(array_filter($bad + ['challenge' => $challenge, 'state' => $state], fn($v) => $v !== null));
    check("pedido inválido ($name): não há botão para autorizar", !str_contains($b->req($q)[2], 'name="csrf_token"'));
}
[$code, , $html] = $b->post($page, []);
preg_match('/id="appBack" href="([^"]+)"/', $html, $m);
$link = html_entity_decode($m[1] ?? ''); parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
check('autorizar devolve um código à app, com o mesmo state', str_starts_with($link, API_REDIRECT . '?') && ($q['state'] ?? '') === $state && strlen($q['code'] ?? '') === 43, $link);
check('a base de dados guarda só o hash do código', $row('SELECT 1 AS x FROM api_codes WHERE code_hash = :c', [':c' => hash('sha256', $q['code'] ?? '')]) && !$row('SELECT 1 AS x FROM api_codes WHERE code_hash = :c', [':c' => $q['code'] ?? '']));
$demo = new Browser($base); $demo->req('auth/demo.php');
if ($demoId = (int) ($row("SELECT id FROM users WHERE email = 'demo@finora.test'")['id'] ?? 0)) {
    $demo->req($page, ['csrf_token' => 'x']); $demo->post($page, []);
    check('a conta de demonstração não autoriza telemóveis', $codes($demoId) === 0);
}

echo "Trocar o código por um token\n";
[$code, $json, $head] = $swap($q['code'] ?? '', $verifier);
$token = $json['token'] ?? '';
check('código e verifier certos', $code === 200 && preg_match('/^fnr_[A-Za-z0-9_-]{43}$/', $token) && $json['token_type'] === 'Bearer', json_encode($json));
check('a resposta não fica em cache', stripos($head, 'Cache-Control: no-store') !== false);
check('dura no máximo 90 dias', abs(strtotime($json['expires_at'] ?? '0') - (time() + 90 * 86400)) < 4000, $json['expires_at'] ?? '');
check('a base de dados guarda só o hash do token', $row('SELECT 1 AS x FROM api_tokens WHERE token_hash = :t', [':t' => hash('sha256', $token)]) && !$row('SELECT 1 AS x FROM api_tokens WHERE token_hash = :t', [':t' => substr($token, 0, 64)]));
[$code, $me] = api('GET', 'me', $token);
check('o token abre a conta certa', $code === 200 && $me['email'] === $email && $me['device'] === 'Pixel <b>8</b>', json_encode($me));
check('usar o mesmo código outra vez: recusado', $swap($q['code'] ?? '', $verifier)[0] === 400);
check('  e o token que tinha saído dele é cancelado', api('GET', 'me', $token)[0] === 401);
[$v, $c] = $pkce(); $stolen = api_code_create($pdo, $uid, $c, 'x');
check('código apanhado por outra app, sem o verifier: recusado', $swap($stolen, b64url(random_bytes(48)))[1]['error']['code'] === 'invalid_grant');
check('  e já não serve a ninguém', $swap($stolen, $v)[0] === 400);
[$v, $c] = $pkce(); $late = api_code_create($pdo, $uid, $c, 'x');
$pdo->prepare('UPDATE api_codes SET expires_at = NOW() - INTERVAL 1 SECOND WHERE code_hash = :c')->execute([':c' => hash('sha256', $late)]);
check('código fora do prazo: recusado', $swap($late, $v)[0] === 400);
check('sem JSON: recusado', api('POST', 'token', null, 'code=x&code_verifier=y', ['Content-Type: application/x-www-form-urlencoded'])[0] === 415);
check('JSON partido: recusado', api('POST', 'token', null, '{"code":', ['Content-Type: application/json'])[0] === 400);
check('JSON com tipos errados: recusado', api('POST', 'token', null, ['code' => ['a'], 'code_verifier' => 1])[0] === 400);
check('pedido enorme: recusado', api('POST', 'token', null, ['code' => str_repeat('a', 20000)])[0] === 413);

echo "Usar o token\n";
$token = $connect($uid); $tokenB = $connect($uidB, 'Da outra conta');
$id = fn(string $t) => (int) ($row('SELECT id FROM api_tokens WHERE token_hash = :t', [':t' => hash('sha256', $t)])['id'] ?? 0);
[$code, $json, $head] = api('GET', 'me');
check('sem token: 401', $code === 401 && $json['error']['code'] === 'unauthorized' && stripos($head, 'WWW-Authenticate: Bearer') !== false);
check('token inventado: 401', api('GET', 'me', 'fnr_' . b64url(random_bytes(32)))[0] === 401);
check('o hash guardado na base de dados não serve de token', api('GET', 'me', hash('sha256', $token))[0] === 401);
check('token no endereço não conta', api('GET', "me?token=$token&access_token=$token")[0] === 401);
check('a sessão do site não dá acesso à API', $b->req('api/v1/me')[0] === 401);
check('cada token só vê a sua conta', api('GET', 'me', $token)[1]['email'] === $email && api('GET', 'me', $tokenB)[1]['email'] === $emailB);
[, , $head] = api('GET', 'me', $token, null, ['Origin: https://exemplo.pt']);
check('outros sites não conseguem ler as respostas (sem CORS)', stripos($head, 'Access-Control-Allow') === false);
check('endereço que não existe: 404', api('GET', 'nada', $token)[0] === 404 && api('GET', 'me/../token', $token)[0] !== 200);
[$code, , $head] = api('POST', 'me', $token, []);
check('método errado: 405, com os permitidos', $code === 405 && stripos($head, 'Allow: GET') !== false);
$set = fn(string $t, string $sql) => $pdo->exec("UPDATE api_tokens SET $sql WHERE id = " . $id($t));
$set($token, 'hits = ' . API_RATE_PER_MIN . ', window_at = NOW()');
[$code, , $head] = api('GET', 'me', $token);
check('acima de ' . API_RATE_PER_MIN . ' pedidos por minuto: 429', $code === 429 && stripos($head, 'Retry-After') !== false);
$set($token, 'window_at = NOW() - INTERVAL 2 MINUTE');
check('  e passa no minuto seguinte', api('GET', 'me', $token)[0] === 200);
$set($token, 'last_used_at = NOW() - INTERVAL ' . (API_TOKEN_IDLE + 1) . ' DAY');
check('parado há mais de 30 dias: 401', api('GET', 'me', $token)[0] === 401);
$token = $connect($uid); $set($token, 'expires_at = NOW() - INTERVAL 1 SECOND');
check('com mais de 90 dias: 401', api('GET', 'me', $token)[0] === 401);

echo "Desligar\n";
$token = $connect($uid);
check('sair na app: 204', api('DELETE', 'token', $token)[0] === 204);
check('  e o token deixa de servir', api('GET', 'me', $token)[0] === 401);
$token = $connect($uid, 'Telemóvel da sala');
check('as Definições mostram o telemóvel', str_contains($b->req('pages/settings.php')[2], 'Telemóvel da sala'));
$b->post('pages/settings.php', ['action' => 'revoke_device', 'device_id' => $id($tokenB)]);
check('não se desliga o telemóvel de outra conta', api('GET', 'me', $tokenB)[0] === 200);
$b->post('pages/settings.php', ['action' => 'revoke_device', 'device_id' => $id($token)]);
check('desligar nas Definições corta o acesso', api('GET', 'me', $token)[0] === 401 && !str_contains($b->req('pages/settings.php')[2], 'Telemóvel da sala'));
$token = $connect($uid); [$v, $c] = $pkce(); $waiting = api_code_create($pdo, $uid, $c, 'x');
$b->post('pages/settings.php', ['action' => 'change_password', 'current_password' => $pw, 'new_password' => $pw2, 'confirm_password' => $pw2]);
check('mudar a palavra-passe desliga todos os telemóveis', api('GET', 'me', $token)[0] === 401);
check('  e um código por trocar também deixa de servir', $swap($waiting, $v)[0] === 400);
for ($i = 0; $i <= API_MAX_DEVICES; $i++) { $t = $connect($uidB, "n$i"); $set($t, "last_used_at = NOW() - INTERVAL " . (API_MAX_DEVICES - $i) . ' MINUTE'); }
check('no máximo ' . API_MAX_DEVICES . ' telemóveis por conta', count(api_devices($pdo, $uidB)) === API_MAX_DEVICES, (string) count(api_devices($pdo, $uidB)));

echo "Tentativas a mais\n";
$last = 0; for ($i = 0; $i < 21; $i++) $last = $swap(b64url(random_bytes(32)), b64url(random_bytes(48)))[0];
check('20 códigos errados no mesmo IP: 429', $last === 429, "HTTP $last");

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
