<?php
session_start();
session_unset();
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();
// Impede cache para garantir que o próximo login é sempre fresco
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
// ?next= (validado): sair para entrar com outra conta e voltar à mesma página (ex.: autorizar a app)
require_once __DIR__ . '/../helpers/paths.php';
$next = safe_next($_GET['next'] ?? null);
header('Location: ' . (($_GET['to'] ?? '') === 'register' ? 'register.php' : 'login.php' . ($next ? '?next=' . urlencode($next) : '')));
exit;
