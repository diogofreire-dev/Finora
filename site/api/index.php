<?php
// site/api/index.php — API da app para telemóvel. Todos os pedidos a api/v1/… chegam aqui (ver .htaccess).
//
// Regras:
//   - só JSON, só com o cabeçalho "Authorization: Bearer fnr_…". Não usa sessão nem cookies, por isso não há CSRF;
//   - não envia cabeçalhos CORS: uma página noutro site não consegue ler as respostas;
//   - a conta vem sempre do token, nunca do pedido;
//   - o que não é da conta responde 404, igual ao que não existe;
//   - um erro tem sempre a forma {"error": {"code": "…", "message": "…"}}: o código é para a app, a mensagem
//     (na língua da conta) para a pessoa.
// Testes: tests/api_test.php (entrada e tokens), api_read_test.php (leitura) e api_write_test.php (transações)

ini_set('display_errors', '0');   // um aviso do PHP no meio partia o JSON e podia mostrar caminhos do servidor
ini_set('serialize_precision', '-1');   // 82.6 sai como 82.6, e não 82.599999…, seja qual for o php.ini
require_once __DIR__ . '/../helpers/i18n.php';

const API_MAX_BODY = 16 * 1024;

function api_out(int $status, ?array $data = null, array $headers = []): never {
    http_response_code($status);
    header('Cache-Control: no-store');
    foreach ($headers as $h) header($h);
    if ($data !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }
    exit;
}

function api_error(int $status, string $code, string $message, array $headers = []): never {
    api_out($status, ['error' => ['code' => $code, 'message' => $message]], $headers);
}

set_exception_handler(function (Throwable $e): void {
    if ($e instanceof ApiRefusal) api_out($e->status, ['error' => ['code' => $e->reason, 'message' => $e->getMessage()] + $e->extra]);
    error_log('[api] ' . $e->getMessage() . ' em ' . basename($e->getFile()) . ':' . $e->getLine());
    api_error(500, 'server_error', t('Algo correu mal do nosso lado. Tenta outra vez.'));
});

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../helpers/api_tokens.php';
require_once __DIR__ . '/../helpers/throttle.php';
require_once __DIR__ . '/../helpers/format.php';
require_once __DIR__ . '/../helpers/plan.php';
require_once __DIR__ . '/resources.php';
require_once __DIR__ . '/write.php';

// Corpo do pedido: um objeto JSON pequeno
function api_body(): array {
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        api_error(415, 'unsupported_media_type', t('O pedido tem de ser em JSON.'));
    }
    $raw = file_get_contents('php://input', false, null, 0, API_MAX_BODY + 1);
    if (strlen((string) $raw) > API_MAX_BODY) api_error(413, 'too_large', t('O pedido é demasiado grande.'));
    $data = json_decode((string) $raw, true, 8);
    if (!is_array($data) || ($data !== [] && array_is_list($data))) api_error(400, 'invalid_request', t('O pedido não é um objeto JSON válido.'));
    return $data;
}

// A conta do token, ou 401. Prepara a moeda e a língua dela, como o auth.php faz no site.
function api_user(PDO $pdo): array {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
    if ($header === null && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) if (strcasecmp($name, 'Authorization') === 0) $header = $value;
    }
    $user = preg_match('/^Bearer (\S+)$/', (string) $header, $m) ? api_token_use($pdo, $m[1]) : null;
    if (!$user) api_error(401, 'unauthorized', t('A sessão da app terminou. Entra outra vez.'), ['WWW-Authenticate: Bearer']);
    set_user_currency($user['currency'] ?? null);
    if (!empty($user['language'])) set_lang($user['language']);
    if ($user['hits'] > API_RATE_PER_MIN) api_error(429, 'too_many_requests', t('Demasiados pedidos. Espera um minuto.'), ['Retry-After: 60']);
    return $user;
}

// ── Endereços ────────────────────────────────────────────────────────────────
// Leitura: confirma o token e devolve o que a função disser sobre a conta dele
$read = fn(callable $fn) => ['GET' => function () use ($pdo, $fn): never {
    $user = api_user($pdo);
    api_out(200, $fn($pdo, (int) $user['user_id']));
}];

$routes = [
    'overview'     => $read('api_overview'),
    'transactions' => $read('api_transactions') + [
        'POST' => function () use ($pdo): never {
            $uid = (int) api_user($pdo)['user_id'];
            [$status, $tx] = api_transaction_create($pdo, $uid, $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null, api_body());
            api_out($status, ['transaction' => api_transaction($tx)]);
        },
    ],
    'transactions/{id}' => [
        'PUT' => function (int $id) use ($pdo): never {
            $uid = (int) api_user($pdo)['user_id'];
            api_out(200, ['transaction' => api_transaction(api_transaction_update($pdo, $uid, $id, api_body()))]);
        },
        'DELETE' => function (int $id) use ($pdo): never {
            api_transaction_delete($pdo, (int) api_user($pdo)['user_id'], $id);
            api_out(204);
        },
    ],
    'cards'        => $read(fn(PDO $pdo, int $uid) => api_cards($pdo, $uid, $BANKS)),
    'budgets'      => $read('api_budgets'),
    'reminders'    => $read('api_reminders'),
    'savings'      => $read('api_savings'),
    'categories'   => $read(fn() => api_categories()),
    'token' => [
        // Trocar o código da autorização por um token. Não há token ainda: o limite é por IP.
        'POST' => function () use ($pdo): never {
            $in = api_body();
            if (throttle_count($pdo, 'api_token', client_ip(), 10) >= 20) {
                api_error(429, 'too_many_requests', t('Demasiados pedidos. Espera uns minutos e tenta outra vez.'), ['Retry-After: 600']);
            }
            $code = $in['code'] ?? null; $verifier = $in['code_verifier'] ?? null;
            $token = is_string($code) && is_string($verifier) ? api_code_exchange($pdo, $code, $verifier) : null;
            if (!$token) {
                throttle_record($pdo, 'api_token', client_ip());
                api_error(400, 'invalid_grant', t('A autorização já não é válida. Entra outra vez.'));
            }
            api_device_notice($pdo, $token['user_id'], $token['device']);
            api_out(200, ['token' => $token['token'], 'token_type' => 'Bearer', 'expires_at' => $token['expires_at']]);
        },
        // Sair: o token deixa de servir
        'DELETE' => function () use ($pdo): never {
            $user = api_user($pdo);
            api_token_revoke($pdo, (int) $user['user_id'], (int) $user['id']);
            api_out(204);
        },
    ],
    'me' => [
        'GET' => function () use ($pdo): never {
            $user = api_user($pdo);
            api_out(200, [
                'name'     => $user['username'],
                'email'    => $user['email'],
                'currency' => user_currency(),
                'language' => current_lang(),
                'pro'      => plan_status_is_pro($user['plan_status'] ?? null),
                'device'   => $user['device_name'],
            ]);
        },
    ],
];

// Aviso por email ao dono da conta. Uma falha no envio não impede a app de entrar.
function api_device_notice(PDO $pdo, int $uid, string $device): void {
    require_once __DIR__ . '/../../config/EmailService.php';
    $st = $pdo->prepare('SELECT u.email, u.username, s.language FROM users u LEFT JOIN user_settings s ON s.user_id = u.id WHERE u.id = :id');
    $st->execute([':id' => $uid]);
    if (!$u = $st->fetch()) return;
    if (!empty($u['language'])) set_lang($u['language']);
    try { (new EmailService())->sendDeviceLinkedNotification($u['email'], $u['username'], $device); } catch (Exception $e) {}
}

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$at   = strrpos($path, '/api/v1/');
$path = $at === false ? '' : trim(substr($path, $at + 8), '/');
$id   = 0;
if (preg_match('#^transactions/([1-9]\d{0,9})$#D', $path, $m)) { $path = 'transactions/{id}'; $id = (int) $m[1]; }
$methods = $routes[$path] ?? null;
if (!$methods) api_error(404, 'not_found', t('Esse endereço não existe.'));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!isset($methods[$method])) api_error(405, 'method_not_allowed', t('Esse pedido não é permitido aqui.'), ['Allow: ' . implode(', ', array_keys($methods))]);
$methods[$method]($id);
