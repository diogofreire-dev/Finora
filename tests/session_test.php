<?php
// tests/session_test.php — mudar a palavra-passe termina as outras sessões da conta.
// Precisa da base de dados e do site a correr. Cria uma conta temporária (@finora.test) e apaga-a no fim.
//   - quem muda a palavra-passe nas Definições continua com sessão; os outros browsers saem
//   - ligar uma conta Google pede a palavra-passe (senão, uma sessão roubada ficava com outra entrada na conta)
//   - uma sessão antiga não consegue ligar uma conta Google, mesmo que já a tivesse confirmado
//   - recuperar a palavra-passe por email termina todas as sessões
// Uso: php tests/session_test.php http://localhost/Finora/site   (sai com código 1 se algum caso falhar)
// Mudar a palavra-passe envia um email de aviso: corre isto com a chave da Brevo do ficheiro de exemplo.
require_once __DIR__ . '/../config/db.php';

$base = rtrim($argv[1] ?? '', '/');
if ($base === '') { fwrite(STDERR, "Uso: php tests/session_test.php <url da pasta site>\n"); exit(2); }

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $fail;
    echo ($ok ? '✓ ' : '✗ ') . $name . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    if (!$ok) $fail = 1;
}

// Um browser: guarda os cookies e não segue redirecionamentos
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
    public function post(string $path, array $fields): array {
        preg_match('/name="csrf_token" value="([a-f0-9]+)"/', $this->req($path)[2], $m);
        return $this->req($path, $fields + ['csrf_token' => $m[1] ?? '']);
    }
    public function login(string $email, string $pass): bool {
        return str_contains($this->post('auth/login.php', ['email' => $email, 'password' => $pass])[1], 'dashboard.php');
    }
    public function inside(): bool { return $this->req('pages/settings.php')[0] === 200; }
}

$email = 'sessao-' . bin2hex(random_bytes(5)) . '@finora.test';
$p1 = 'Aa1!' . bin2hex(random_bytes(8)); $p2 = 'Bb2!' . bin2hex(random_bytes(8)); $p3 = 'Cc3!' . bin2hex(random_bytes(8));
$pdo->prepare('INSERT INTO users (username, email, password_hash, email_verified) VALUES (:u, :e, :p, 1)')
    ->execute([':u' => 'Teste sessão', ':e' => $email, ':p' => password_hash($p1, PASSWORD_DEFAULT)]);
$uid = (int) $pdo->lastInsertId();
register_shutdown_function(fn() => $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $uid]));
$pdo->prepare('INSERT INTO user_settings (user_id, onboarded) VALUES (:id, 1)')->execute([':id' => $uid]);

[$me, $other, $thief] = [new Browser($base), new Browser($base), new Browser($base)];
check('três browsers entram na mesma conta', $me->login($email, $p1) && $other->login($email, $p1) && $thief->login($email, $p1));

echo "Ligar uma conta Google pede a palavra-passe\n";
$google = fn(string $url): bool => str_starts_with($url, 'https://accounts.google.com/');
$to = $thief->req('auth/google_redirect.php?link=1')[1];
check('abrir o endereço diretamente não chega ao Google', !$google($to) && str_contains($to, 'settings.php'), 'foi para ' . strtok($to, '?'));
$thief->post('pages/settings.php', ['action' => 'link_google', 'current_password_google' => 'errada']);
check('com a palavra-passe errada também não', !$google($thief->req('auth/google_redirect.php?link=1')[1]));
$to = $thief->post('pages/settings.php', ['action' => 'link_google', 'current_password_google' => $p1])[1];
check('com a palavra-passe certa segue para o Google', str_contains($to, 'google_redirect.php') && $google($thief->req('auth/google_redirect.php?link=1')[1]), "foi para $to");

echo "Mudar a palavra-passe nas Definições\n";
check('os três veem a conta', $me->inside() && $other->inside() && $thief->inside());
$me->post('pages/settings.php', ['action' => 'change_password', 'current_password' => $p1, 'new_password' => $p2, 'confirm_password' => $p2]);
$st = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
$st->execute([':id' => $uid]);
check('a palavra-passe mudou', password_verify($p2, (string) $st->fetchColumn()));
check('quem mudou continua com sessão', $me->inside());
// Antes de qualquer outra página: este caminho não passava pelo auth.php
$to = $thief->req('auth/google_redirect.php?link=1')[1];
check('sessão antiga não consegue ligar uma conta Google', !str_contains($to, 'accounts.google.com') && str_contains($to, 'login.php'), "foi para " . strtok($to, '?'));
[$code, $to] = $other->req('pages/settings.php');
check('o outro browser saiu', $code === 302 && str_contains($to, 'login.php'), "HTTP $code");
[, , $html] = $other->req('auth/login.php');
check('o login explica porquê', str_contains($html, 'por segurança') || str_contains($html, 'for your security'));
check('o outro browser volta a entrar com a palavra-passe nova', $other->login($email, $p2) && $other->inside());

echo "Recuperar a palavra-passe por email\n";
$token = bin2hex(random_bytes(32));
$pdo->prepare('UPDATE users SET password_reset_token = :h, password_reset_expires = NOW() + INTERVAL 1 HOUR WHERE id = :id')
    ->execute([':h' => hash('sha256', $token), ':id' => $uid]);
$owner = new Browser($base);
$owner->post("auth/reset_password.php?token=$token", ['password' => $p3, 'password2' => $p3]);
check('as duas sessões abertas terminaram', !$me->inside() && !$other->inside());
check('a palavra-passe antiga deixou de servir', !(new Browser($base))->login($email, $p2));
check('a nova serve', $owner->login($email, $p3) && $owner->inside());

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
