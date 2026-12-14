<?php
// site/helpers/session.php — começar uma sessão e saber se ela ainda vale.
//
// Cada sessão guarda uma marca calculada a partir do hash da palavra-passe. Quando a palavra-passe muda
// (Definições, recuperação por email, ou o Google a tomar conta de uma conta por confirmar), a marca das
// outras sessões deixa de coincidir e elas terminam no pedido seguinte. Antes, quem já tivesse entrado na
// conta continuava lá dentro mesmo depois de o dono mudar a palavra-passe.
//
// A marca fica só no servidor (ficheiro da sessão) e não dá para voltar dela ao hash.

function session_mark(string $passwordHash): string {
    return hash('sha256', 'finora-sessao|' . $passwordHash);
}

// Entrar numa conta. Usada por todos os caminhos de login: palavra-passe, Google, código do email e demo.
function session_login(PDO $pdo, int $uid): void {
    $st = $pdo->prepare('SELECT username, password_hash FROM users WHERE id = :id');
    $st->execute([':id' => $uid]);
    $user = $st->fetch();
    if (!$user) throw new RuntimeException('session_login: a conta não existe');
    session_regenerate_id(true);   // ID novo: um ID fixado antes do login deixa de servir (session fixation)
    $_SESSION['user_id']   = $uid;
    $_SESSION['username']  = $user['username'];
    $_SESSION['auth_mark'] = session_mark($user['password_hash']);
}

// A sessão foi começada com a palavra-passe atual da conta? Sem marca (sessão de antes desta regra), não.
function session_matches(string $passwordHash): bool {
    $mark = $_SESSION['auth_mark'] ?? null;
    return is_string($mark) && hash_equals(session_mark($passwordHash), $mark);
}

// O mesmo, para páginas que usam a sessão sem passar pelo auth.php (ligar uma conta Google)
function session_is_valid(PDO $pdo): bool {
    if (empty($_SESSION['user_id'])) return false;
    $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
    $st->execute([':id' => (int) $_SESSION['user_id']]);
    $hash = $st->fetchColumn();
    return $hash !== false && session_matches((string) $hash);
}

// Termina a sessão e deixa uma explicação para a página de login (que mostra login_error)
function session_expire(): void {
    require_once __DIR__ . '/i18n.php';
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['login_error'] = t('A tua sessão terminou por segurança. Entra outra vez.');
}

// ── Ligar uma conta Google ───────────────────────────────────────────────────
// Só depois de a pessoa confirmar a palavra-passe nas Definições, e durante poucos minutos. Sem isto, quem
// apanhasse uma sessão aberta ligava o Google dele à conta e continuava a entrar depois de o dono mudar a
// palavra-passe (e podia apagar a conta, que com Google ligado só pede o email).
const GOOGLE_LINK_MINUTES = 10;

function google_link_allow(int $uid): void {
    $_SESSION['google_link'] = ['uid' => $uid, 'until' => time() + GOOGLE_LINK_MINUTES * 60];
}

function google_link_allowed(int $uid): bool {
    $link = $_SESSION['google_link'] ?? null;
    return is_array($link) && $uid > 0 && $link['uid'] === $uid && $link['until'] >= time();
}
