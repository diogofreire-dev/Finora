<?php
// site/helpers/demo.php — modo demonstração ("Experimentar sem conta").
//
// A conta demo@finora.test (criada por database/seed_demo.php, reposta todas as noites pelo cron)
// é partilhada por todos os visitantes. Por isso é SÓ DE LEITURA, e a regra está no servidor:
//   - o auth.php chama demo_guard() em todos os pedidos de páginas com sessão;
//   - qualquer POST é recusado antes de a página correr (gravar, apagar, mudar a palavra-passe ou o email,
//     apagar a conta, pagar o Pro, pedir à IA…). Esconder botões não chegava: um POST feito à mão passava.
//   - exceções:
//       * tema, fundo e língua ficam guardados só na sessão de quem está a ver (não mudam para os outros);
//       * marcar / apagar notificações (são geradas outra vez e a conta é reposta à noite);
//   - as pesquisas que chamam serviços externos (bolsa, NIF) têm limite por IP, para a demo não gastar as quotas.
// A conta é identificada pelo email (não por um valor da sessão), por isso também fica só de leitura
// para quem entrar nela com a palavra-passe (ex.: o smoke test do deploy).

require_once __DIR__ . '/i18n.php';

const DEMO_EMAIL = 'demo@finora.test';

// Pesquisas com custo externo: [máximo de pedidos, em minutos], por IP
const DEMO_EXTERNAL_LIMITS = [
    'market_search.php'      => [40, 10],
    'get_company_by_nif.php' => [20, 10],
];

function is_demo(): bool {
    return defined('FINORA_DEMO') && FINORA_DEMO;
}

function demo_user_id(PDO $pdo): ?int {
    $st = $pdo->prepare('SELECT id FROM users WHERE email = :e LIMIT 1');
    $st->execute([':e' => DEMO_EMAIL]);
    $id = $st->fetchColumn();
    return $id ? (int) $id : null;
}

// Preferências pessoais da visita (tema, fundo, língua): na demo vivem na sessão, não na base de dados
function demo_pref(string $key): ?string {
    return is_demo() ? ($_SESSION['demo_prefs'][$key] ?? null) : null;
}

// O pedido veio de um fetch() à espera de JSON (assistente IA, notificações, …)?
function demo_wants_json(): bool {
    return stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false
        || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
        || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false;
}

// Volta para a página de onde veio o pedido (só caminhos deste site), senão para a própria página
function demo_back_url(): string {
    $ref  = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $p = $ref !== '' ? parse_url($ref) : false;
    if ($p && ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') === $host
        && isset($p['path']) && str_starts_with($p['path'], '/') && !str_starts_with($p['path'], '//')) {   // nunca "//outro-site"
        return $p['path'] . (isset($p['query']) ? '?' . $p['query'] : '');
    }
    return strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '#');
}

function demo_refuse(): void {
    $msg = t('Isto não está disponível na demonstração: podes ver tudo, mas não gravar nem usar o assistente IA. Cria uma conta grátis para usares a Finora a sério.');
    if (demo_wants_json()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $msg, 'demo' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $_SESSION['demo_notice'] = 1;
    header('Location: ' . demo_back_url(), true, 303);
    exit;
}

function demo_guard(PDO $pdo): void {
    if (!is_demo()) return;
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));

    if (isset(DEMO_EXTERNAL_LIMITS[$script])) {
        require_once __DIR__ . '/throttle.php';
        [$max, $minutes] = DEMO_EXTERNAL_LIMITS[$script];
        if (!throttle_allow($pdo, 'demo:' . $script, client_ip(), $max, $minutes)) {
            http_response_code(429);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => t('Demasiadas pesquisas na demonstração. Espera uns minutos.')], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' || ($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') return;

    if ($script === 'notifications.php') return;

    if ($script === 'settings.php') {
        $action = (string) ($_POST['action'] ?? '');
        $flash = null;
        if ($action === 'update_theme') {
            require_once __DIR__ . '/theme_helper.php';
            $_SESSION['demo_prefs']['theme'] = valid_theme($_POST['theme'] ?? '');
            $flash = t('Tema alterado só nesta visita.');
        } elseif ($action === 'update_background') {
            require_once __DIR__ . '/theme_helper.php';
            $_SESSION['demo_prefs']['background'] = valid_background($_POST['background'] ?? '');
            $flash = t('Fundo alterado só nesta visita.');
        } elseif ($action === 'update_language' && isset(LANGS[$_POST['language'] ?? ''])) {
            $_SESSION['demo_prefs']['language'] = $_POST['language'];
            set_lang($_POST['language']);
            remember_lang($_POST['language']);
            $flash = t('Língua alterada só nesta visita.');
        }
        if ($flash !== null) {
            $_SESSION['flash_settings'] = [['success', $flash], null];
            header('Location: settings.php', true, 303);
            exit;
        }
    }

    demo_refuse();
}

// Faixa no topo das páginas da app (incluída pelo components/sidebar.php, logo a seguir ao cabeçalho).
// Fica fixa por baixo do cabeçalho; o .main-content desce a mesma altura (--fn-demo-h).
function demo_banner(string $prefix): string {
    if (!is_demo()) return '';
    $blocked = !empty($_SESSION['demo_notice']);
    unset($_SESSION['demo_notice']);
    $long = $blocked
        ? t('Isto não foi guardado: na demonstração só se pode ver. Cria uma conta para guardares os teus dados.')
        : t('Estás numa conta de demonstração. Podes ver tudo, mas nada do que mudares fica guardado.');
    $short = $blocked ? t('Não foi guardado: isto é uma demonstração.') : t('Conta de demonstração: nada fica guardado.');
    $css = <<<'CSS'
:root { --fn-demo-h: 44px; }
.demo-bar { position: fixed; z-index: 999; top: var(--fn-header-h); left: 0; right: 0; height: var(--fn-demo-h);
  display: flex; align-items: center; justify-content: center; gap: 12px; padding: 0 16px;
  background: var(--fn-gold-soft); color: var(--fn-text); font-size: 14px;
  border-bottom: 1px solid color-mix(in srgb, var(--fn-gold) 45%, transparent); }
[data-theme="dark"] .demo-bar { background: #2a2414; }
.demo-bar.is-blocked { background: var(--fn-gold); color: #14213d; animation: demo-shake .5s ease 1; }
.demo-bar i { color: var(--fn-gold); font-size: 16px; }
.demo-bar.is-blocked i { color: inherit; }
.demo-bar-short { display: none; }
.demo-bar-btn { flex-shrink: 0; padding: 5px 12px; border-radius: 999px; font-weight: 600; font-size: 13px; text-decoration: none;
  background: #14213d; color: #fff8e6; }
.demo-bar-btn:hover { background: #1f3260; color: #fff8e6; }
[data-theme="dark"] .demo-bar:not(.is-blocked) .demo-bar-btn { background: var(--fn-gold); color: #14213d; }
.demo-bar ~ .main-content { margin-top: calc(var(--fn-header-h) + var(--fn-demo-h)); height: calc(100vh - var(--fn-header-h) - var(--fn-demo-h)); }
@media (max-width: 700px) {
  .demo-bar { font-size: 13px; gap: 8px; justify-content: space-between; }
  .demo-bar-long { display: none; } .demo-bar-short { display: inline; flex: 1; }
}
@keyframes demo-shake { 0%, 100% { transform: none; } 25% { transform: translateX(-4px); } 75% { transform: translateX(4px); } }
@media (prefers-reduced-motion: reduce) { .demo-bar.is-blocked { animation: none; } }
CSS;
    return '<style>' . $css . '</style>'
         . '<div class="demo-bar' . ($blocked ? ' is-blocked' : '') . '" role="' . ($blocked ? 'alert' : 'status') . '">'
         . '<i class="bi ' . ($blocked ? 'bi-lock-fill' : 'bi-eye') . '" aria-hidden="true"></i>'
         . '<span class="demo-bar-long">' . htmlspecialchars($long) . '</span>'
         . '<span class="demo-bar-short" aria-hidden="true">' . htmlspecialchars($short) . '</span>'
         . '<a class="demo-bar-btn" href="' . htmlspecialchars($prefix) . 'auth/logout.php?to=register">' . te('Criar a minha conta') . '</a>'
         . '</div>';
}
