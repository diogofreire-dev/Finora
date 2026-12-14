<?php
// tests/browser.php — peças comuns aos testes que usam o site como uma pessoa (session_test, transactions_test) ou como a app (api_test, api_read_test).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $fail;
    echo ($ok ? '✓ ' : '✗ ') . $name . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    if (!$ok) $fail = 1;
}

// Conta temporária, já confirmada e sem boas-vindas. É apagada no fim (os dados dela vão em cascata).
function test_account(PDO $pdo, string $email, string $password): int {
    if (!str_ends_with($email, '@finora.test')) throw new InvalidArgumentException('só contas @finora.test');
    $pdo->prepare('INSERT INTO users (username, email, password_hash, email_verified) VALUES (:u, :e, :p, 1)')
        ->execute([':u' => 'Conta de teste', ':e' => $email, ':p' => password_hash($password, PASSWORD_DEFAULT)]);
    $uid = (int) $pdo->lastInsertId();
    register_shutdown_function(function () use ($pdo, $uid) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $uid]);
    });
    $pdo->prepare('INSERT INTO user_settings (user_id, onboarded) VALUES (:id, 1)')->execute([':id' => $uid]);
    return $uid;
}

// Um browser: guarda os cookies e não segue redirecionamentos
// Um token pronto a usar, sem passar pelo browser
function test_token(PDO $pdo, int $uid, string $device = 'Telemóvel de teste'): string {
    require_once __DIR__ . '/../site/helpers/api_tokens.php';
    $v = b64url(random_bytes(48));
    return api_code_exchange($pdo, api_code_create($pdo, $uid, b64url(hash('sha256', $v, true)), $device), $v)['token'];
}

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

class Browser {
    private $ch;
    public function __construct(private string $base) { $this->ch = curl_init(); }
    /** @return array{0:int,1:string,2:string} código, destino do redirecionamento, corpo */
    public function req(string $path, ?array $post = null): array {
        curl_setopt_array($this->ch, [
            CURLOPT_URL => "$this->base/$path", CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '',
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
        ]);
        if ($post === null) curl_setopt($this->ch, CURLOPT_HTTPGET, true);
        else curl_setopt_array($this->ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
        $body = (string) curl_exec($this->ch);
        return [curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE), (string) curl_getinfo($this->ch, CURLINFO_REDIRECT_URL), $body];
    }
    public function headers(string $path): string {
        $head = '';
        curl_setopt($this->ch, CURLOPT_HEADERFUNCTION, function ($ch, string $line) use (&$head): int { $head .= $line; return strlen($line); });
        $this->req($path);
        curl_setopt($this->ch, CURLOPT_HEADERFUNCTION, fn($ch, string $line): int => strlen($line));
        return $head;
    }
    public function post(string $path, array $fields): array {
        preg_match('/name="csrf_token" value="([a-f0-9]+)"/', $this->req($path)[2], $m);
        return $this->req($path, $fields + ['csrf_token' => $m[1] ?? '']);
    }
    public function login(string $email, string $pass): bool {
        return str_contains($this->post('auth/login.php', ['email' => $email, 'password' => $pass])[1], 'dashboard.php');
    }
    public function inside(): bool { return $this->req('pages/settings.php')[0] === 200; }
}
