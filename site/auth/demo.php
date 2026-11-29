<?php
// site/auth/demo.php — "Experimentar sem conta": entra na conta de demonstração (helpers/demo.php).
//
// É um link (GET) para poder estar na página inicial sem formulário. Mesmo assim é seguro:
//   - quem já tem sessão vai para o painel e a sessão NÃO é trocada (um <img src="…/demo.php">
//     noutro site não tira ninguém da sua conta);
//   - a conta demo é só de leitura no servidor, por isso entrar nela à força não expõe nem grava nada;
//   - limite por IP, para ninguém criar sessões sem fim.
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../helpers/paths.php';
require_once __DIR__ . '/../helpers/throttle.php';
require_once __DIR__ . '/../helpers/demo.php';

const DEMO_IP_MAX     = 30;
const DEMO_IP_MINUTES = 60;

header('X-Robots-Tag: noindex, nofollow');

if (!empty($_SESSION['user_id'])) {
    header('Location: ../dashboard.php');
    exit;
}

$fail = function (string $msg): void {
    $_SESSION['login_error'] = $msg;
    header('Location: login.php');
    exit;
};

if (!throttle_allow($pdo, 'demo', client_ip(), DEMO_IP_MAX, DEMO_IP_MINUTES)) {
    $fail(t('Demasiadas entradas na demonstração a partir desta ligação. Tenta mais tarde.'));
}

$st = $pdo->prepare('SELECT id, username FROM users WHERE email = :e LIMIT 1');
$st->execute([':e' => DEMO_EMAIL]);
$demo = $st->fetch();
if (!$demo) {
    $fail(t('A demonstração não está disponível neste momento. Tenta daqui a pouco.'));
}

session_regenerate_id(true);
$_SESSION['user_id']  = (int) $demo['id'];
$_SESSION['username'] = $demo['username'];
header('Location: ../dashboard.php');
exit;
