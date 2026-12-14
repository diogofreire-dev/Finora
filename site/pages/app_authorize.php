<?php
// site/pages/app_authorize.php — "Autorizar este telemóvel": a app abre esta página no browser para entrar numa conta.
// O caminho completo está em helpers/api_tokens.php.
//
// Endereço: pages/app_authorize.php?challenge=…&state=…&device=…
//   challenge  SHA-256 (base64url) do segredo que a app guardou (PKCE)
//   state      valor da app, devolvido igual, para ela saber que a resposta é ao pedido que fez
//   device     nome do telemóvel, para a pessoa o reconhecer em "Dispositivos ligados"
//
// O auth.php trata do resto: sem sessão manda para o login e volta aqui, e verifica o CSRF no POST.
// O destino do código é fixo (API_REDIRECT): um destino vindo do pedido deixava alguém desviar o código.
// Não está em auth/ porque o safe_next() não deixa voltar a essas páginas depois do login.
require_once __DIR__ . '/../helpers/auth.php';
require_once __DIR__ . '/../helpers/auth_layout.php';
require_once __DIR__ . '/../helpers/api_tokens.php';
require_once __DIR__ . '/../helpers/throttle.php';

$uid       = (int) $_SESSION['user_id'];
$challenge = $_GET['challenge'] ?? null;
$state     = $_GET['state'] ?? null;
$device    = api_device_name($_GET['device'] ?? null);
$valid     = api_valid_challenge($challenge) && is_string($state) && preg_match('/^[A-Za-z0-9_-]{16,128}$/', $state);

$st = $pdo->prepare('SELECT username, email FROM users WHERE id = :id');
$st->execute([':id' => $uid]);
$me = $st->fetch();

$back  = fn(array $q) => API_REDIRECT . '?' . http_build_query($q + ['state' => $state]);
$link  = null;
$error = null;
if ($valid && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (throttle_allow($pdo, 'api_code', 'u:' . $uid, 10, 10)) {
        $link = $back(['code' => api_code_create($pdo, $uid, $challenge, $device)]);
    } else {
        $error = t('Demasiados pedidos. Espera uns minutos e tenta outra vez.');
    }
}
$switch = '../auth/logout.php?next=' . urlencode($_SERVER['REQUEST_URI'] ?? '');

auth_page_start(t('Autorizar telemóvel'));
?>
      <div class="au-card">
<?php if (!$valid): ?>
        <div class="au-head au-head-center">
          <div class="au-status bad"><i class="bi bi-phone" aria-hidden="true"></i></div>
          <h2><?= te('Este pedido não é válido') ?></h2>
          <p><?= te('Abre a app da Finora no telemóvel e carrega em "Entrar" outra vez.') ?></p>
        </div>
        <a class="au-btn" href="../dashboard.php"><?= te('Ir para o painel') ?></a>
<?php elseif (is_demo()): ?>
        <div class="au-head au-head-center">
          <div class="au-status"><i class="bi bi-eye" aria-hidden="true"></i></div>
          <h2><?= te('Estás na conta de demonstração') ?></h2>
          <p><?= te('Para usares a app no telemóvel, entra com a tua conta.') ?></p>
        </div>
        <a class="au-btn" href="<?= htmlspecialchars($switch) ?>"><?= te('Entrar com a minha conta') ?></a>
<?php elseif ($link): ?>
        <div class="au-head au-head-center">
          <div class="au-status ok"><i class="bi bi-check-lg" aria-hidden="true"></i></div>
          <h2><?= te('Telemóvel autorizado') ?></h2>
          <p><?= te('Estamos a voltar à app. Se não abrir sozinha, carrega no botão.') ?></p>
        </div>
        <a class="au-btn" id="appBack" href="<?= htmlspecialchars($link) ?>"><?= te('Voltar à app') ?></a>
<?php else: ?>
        <div class="au-head au-head-center">
          <div class="au-status"><i class="bi bi-phone" aria-hidden="true"></i></div>
          <h2><?= te('Autorizar este telemóvel?') ?></h2>
          <p><?= te('A app da Finora em {device} quer entrar na conta {email}.', ['device' => '«' . $device . '»', 'email' => $me['email']]) ?></p>
        </div>
        <?= auth_alert('err', $error ? [$error] : []) ?>
        <ul class="au-scopes">
          <li class="yes"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> <?= te('Ver os teus gastos, cartões, orçamentos, lembretes e poupanças') ?></li>
          <li class="yes"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> <?= te('Registar, editar e apagar transações') ?></li>
          <li class="no"><i class="bi bi-x-circle-fill" aria-hidden="true"></i> <?= te('Não pode mudar a palavra-passe ou o email, nem apagar a conta') ?></li>
        </ul>
        <form method="post" data-once>
          <?= csrf_field() ?>
          <button type="submit" class="au-btn"><?= te('Autorizar') ?></button>
        </form>
        <a class="au-btn au-btn-ghost" href="<?= htmlspecialchars($back(['error' => 'access_denied'])) ?>"><?= te('Cancelar') ?></a>
        <p class="au-hint au-legal"><?= te('Autoriza só se foste tu que abriste esta página a partir da app. Podes desligar o telemóvel quando quiseres, nas Definições.') ?></p>
        <p class="au-foot"><a href="<?= htmlspecialchars($switch) ?>"><?= te('Usar outra conta') ?></a></p>
<?php endif; ?>
      </div>
<?php auth_page_end($link ? "window.location.href = document.getElementById('appBack').href;" : ''); ?>
