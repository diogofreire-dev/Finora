<?php
// site/auth/google_redirect.php
// Redireciona o utilizador para a página de login do Google
session_start();
require_once __DIR__ . '/../../config/google_oauth.php';

// Ligar uma conta Google (Definições). Esta página não passa pelo auth.php: confirmar aqui que a sessão
// ainda vale e que a palavra-passe foi pedida há pouco (ver session.php).
if (isset($_GET['link'])) {
    require_once __DIR__ . '/../../config/db.php';
    require_once __DIR__ . '/../helpers/demo.php';
    require_once __DIR__ . '/../helpers/session.php';
    if (!session_is_valid($pdo)) {
        session_expire();
        header('Location: login.php');
        exit;
    }
    // A conta de demonstração é partilhada: ligá-la a um Google dava a alguém uma entrada só sua
    if (demo_user_id($pdo) === (int) $_SESSION['user_id']) {
        $_SESSION['demo_notice'] = 1;
        header('Location: ../pages/settings.php');
        exit;
    }
    if (!google_link_allowed((int) $_SESSION['user_id'])) {
        $_SESSION['flash_settings'] = [['info', t('Confirma a tua palavra-passe para ligares uma conta Google.')], 'formGoogle'];
        header('Location: ../pages/settings.php');
        exit;
    }
} else {
    unset($_SESSION['google_link']);   // login normal com Google: um pedido de ligação a meio fica sem efeito
    require_once __DIR__ . '/../helpers/paths.php';
    $_SESSION['google_next'] = safe_next($_GET['next'] ?? null);   // página pedida antes do login (só da Finora)
}

// Gerar state anti-CSRF
$state = bin2hex(random_bytes(16));
$_SESSION['google_oauth_state'] = $state;

$params = http_build_query([
    'client_id'     => GOOGLE_CLIENT_ID,
    'redirect_uri'  => GOOGLE_REDIRECT_URI,
    'response_type' => 'code',
    'scope'         => GOOGLE_SCOPES,
    'state'         => $state,
    'access_type'   => 'online',
    'prompt'        => 'select_account',
]);

header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $params);
exit;