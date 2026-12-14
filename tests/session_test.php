<?php
// tests/session_test.php — mudar a palavra-passe termina as outras sessões da conta.
// Precisa da base de dados e do site a correr. Cria uma conta temporária (@finora.test) e apaga-a no fim.
//   - quem muda a palavra-passe nas Definições continua com sessão; os outros browsers saem
//   - ligar uma conta Google pede a palavra-passe (senão, uma sessão roubada ficava com outra entrada na conta)
//   - uma sessão antiga não consegue ligar uma conta Google, mesmo que já a tivesse confirmado
//   - recuperar a palavra-passe por email termina todas as sessões
//   - as duas formas cancelam uma mudança de email por confirmar
// Uso: php tests/session_test.php http://localhost/Finora/site   (sai com código 1 se algum caso falhar)
// Mudar a palavra-passe envia um email de aviso: corre isto com a chave da Brevo do ficheiro de exemplo.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/browser.php';

$base = rtrim($argv[1] ?? '', '/');
if ($base === '') { fwrite(STDERR, "Uso: php tests/session_test.php <url da pasta site>\n"); exit(2); }

$email = 'sessao-' . bin2hex(random_bytes(5)) . '@finora.test';
$p1 = 'Aa1!' . bin2hex(random_bytes(8)); $p2 = 'Bb2!' . bin2hex(random_bytes(8)); $p3 = 'Cc3!' . bin2hex(random_bytes(8));
$uid = test_account($pdo, $email, $p1);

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
// Uma mudança de email por confirmar, pedida por quem sabia a palavra-passe antiga
$pendingToken = bin2hex(random_bytes(32));
$askEmail = fn() => $pdo->prepare('UPDATE users SET pending_email = :e, pending_email_token = :h, pending_email_expires = NOW() + INTERVAL 1 HOUR WHERE id = :id')
    ->execute([':e' => "novo-$email", ':h' => hash('sha256', $pendingToken), ':id' => $uid]);
$confirmEmail = function () use ($base, $pendingToken, $pdo, $uid): string {
    (new Browser($base))->post("auth/verify_email_change.php?token=$pendingToken", []);
    $st = $pdo->prepare('SELECT email FROM users WHERE id = :id'); $st->execute([':id' => $uid]);
    return (string) $st->fetchColumn();
};
$askEmail();
$me->post('pages/settings.php', ['action' => 'change_password', 'current_password' => $p1, 'new_password' => $p2, 'confirm_password' => $p2]);
$st = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
$st->execute([':id' => $uid]);
check('a palavra-passe mudou', password_verify($p2, (string) $st->fetchColumn()));
check('quem mudou continua com sessão', $me->inside());
check('cancela uma mudança de email por confirmar', $confirmEmail() === $email);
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
$askEmail();
$owner = new Browser($base);
$owner->post("auth/reset_password.php?token=$token", ['password' => $p3, 'password2' => $p3]);
check('as duas sessões abertas terminaram', !$me->inside() && !$other->inside());
check('a palavra-passe antiga deixou de servir', !(new Browser($base))->login($email, $p2));
check('a nova serve', $owner->login($email, $p3) && $owner->inside());
check('cancela uma mudança de email por confirmar', $confirmEmail() === $email);

echo "Mudar o email\n";
$askEmail();
check('abrir o link e confirmar muda o email', $confirmEmail() === "novo-$email");
check('entra-se com o email novo e a mesma palavra-passe', (new Browser($base))->login("novo-$email", $p3));

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
