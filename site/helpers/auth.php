<?php
// site/auth.php
// Inclui no topo de páginas que exigem autenticação.
// Uso: require_once __DIR__ . '/auth.php';

session_start();
require_once __DIR__ . '/paths.php';
require_once __DIR__ . '/session.php';

if (empty($_SESSION['user_id'])) {
    // Volta para o login, lembrando a página pedida (o login valida o ?next=)
    $return = urlencode($_SERVER['REQUEST_URI'] ?? '');
    header('Location: ' . site_base_path() . "/auth/login.php?next={$return}");
    exit;
}

// A conta da sessão tem de continuar a existir. Se foi apagada (ou a base de dados foi
// reposta), a sessão antiga ficava "com login feito" numa conta fantasma e as páginas
// falhavam a meio (ex.: user_settings com chave estrangeira para um utilizador que já não existe).
require_once __DIR__ . '/../../config/db.php';
// Na mesma consulta vêm a moeda e a língua da conta (user_settings pode ainda não ter linha: LEFT JOIN)
// e o estado da subscrição do Finora Pro (sem linha em subscriptions = plano grátis)
$__userCheck = $pdo->prepare('SELECT u.email, u.password_hash, s.currency, s.language, s.onboarded, p.status AS plan_status
                              FROM users u LEFT JOIN user_settings s ON s.user_id = u.id
                              LEFT JOIN subscriptions p ON p.user_id = u.id WHERE u.id = :id');
$__userCheck->execute([':id' => (int) $_SESSION['user_id']]);
$__userRow = $__userCheck->fetch();
if (!$__userRow) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . site_base_path() . '/auth/login.php');
    exit;
}
// A palavra-passe mudou depois de esta sessão começar: a sessão termina (ver session.php)
if (!session_matches((string) $__userRow['password_hash'])) {
    session_expire();
    header('Location: ' . site_base_path() . '/auth/login.php');
    exit;
}
unset($__userCheck, $__userRow['password_hash']);

// Todas as páginas autenticadas ficam protegidas contra CSRF
require_once __DIR__ . '/csrf.php';
csrf_verify();

// Conta de demonstração (helpers/demo.php): só de leitura. O demo_guard() mais abaixo recusa os POST
// antes de a página correr.
require_once __DIR__ . '/demo.php';
define('FINORA_DEMO', $__userRow['email'] === DEMO_EMAIL);

// Verificação de dono dos recursos (IDOR) — ver owned_card_id()
require_once __DIR__ . '/ownership.php';

// Formatação em português (fmt_money na moeda da conta, month_name_pt) disponível em todas as páginas
require_once __DIR__ . '/format.php';
set_user_currency($__userRow['currency'] ?? null);
// Sem linha em user_settings, fica a língua detetada (cookie / browser)
if (!empty($__userRow['language'])) set_lang($__userRow['language']);
// Na demo, a língua escolhida nesta visita (guardada só na sessão)
if (demo_pref('language')) set_lang(demo_pref('language'));
demo_guard($pdo);   // depois da língua, para o aviso sair na língua de quem está a ver
// Conta nova (sem definições ou com onboarded = 0): o dashboard manda-a primeiro para as boas-vindas
define('FINORA_NEEDS_WELCOME', (int) ($__userRow['onboarded'] ?? 0) === 0);
// Plano da conta (ver plan.php): as páginas do Pro chamam require_pro()
require_once __DIR__ . '/plan.php';
define('FINORA_PRO', plan_status_is_pro($__userRow['plan_status'] ?? null));
unset($__userRow);
require_once __DIR__ . '/categories.php';
