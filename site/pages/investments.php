<?php
// site/pages/investments.php — carteira de investimentos registada à mão
require_once __DIR__ . '/../helpers/auth.php';
require_pro('investments');   // Finora Pro (ver helpers/plan.php)
require_once __DIR__ . '/../../config/db.php';
$uid = (int) ($_SESSION['user_id'] ?? 0);
require_once __DIR__ . '/../helpers/theme_helper.php';
$currentTheme = getUserTheme($pdo, $uid);
require_once __DIR__ . '/../helpers/market.php';

// Tipos: rótulo, slot de cor (--cat-N, paleta validada) e ícone
const INVESTMENT_TYPES = [
    'acoes'      => ['Ações',            1, 'graph-up'],
    'etf'        => ['ETF',              3, 'collection'],
    'cripto'     => ['Cripto',           4, 'currency-bitcoin'],
    'ppr'        => ['PPR',              6, 'umbrella'],
    'deposito'   => ['Depósito a prazo', 2, 'bank'],
    'obrigacoes' => ['Obrigações',       7, 'file-earmark-text'],
    'fundo'      => ['Fundo',            5, 'pie-chart'],
    'outro'      => ['Outro',            8, 'three-dots'],
];

// Aceita "1 234,56" ou "1234.56"; devolve null se não for um número válido
function parse_amount($raw): ?float {
    $s = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim((string) $raw));
    if (substr_count($s, ',') === 1 && substr_count($s, '.') >= 1) $s = str_replace('.', '', $s);
    $s = str_replace(',', '.', $s);
    return is_numeric($s) ? (float) $s : null;
}

// Valida os dados do formulário; devolve [dados, erro]
function investment_input(array $in): array {
    $name   = trim($in['name'] ?? '');
    $type   = $in['type'] ?? 'outro';
    $ticker = strtoupper(trim($in['ticker'] ?? ''));
    $qty    = parse_amount($in['quantity'] ?? '');
    $buy    = parse_amount($in['buy_price'] ?? '');
    $cur    = parse_amount($in['current_price'] ?? '');
    if ($cur === null && $buy !== null) $cur = $buy;     // sem preço atual: usa o de compra

    if (mb_strlen($name) < 2 || mb_strlen($name) > 100)          return [null, t('O nome tem de ter entre 2 e 100 caracteres.')];
    if (!isset(INVESTMENT_TYPES[$type]))                          return [null, t('Escolhe um tipo válido.')];
    if ($ticker !== '' && !preg_match('/^[A-Z0-9.\-:]{1,20}$/', $ticker)) return [null, t('O símbolo só pode ter letras, números, ponto, hífen e dois pontos (máx. 20).')];
    if ($qty === null || $qty <= 0 || $qty > 1e10)                 return [null, t('A quantidade tem de ser maior que zero e até 10 mil milhões.')];
    if ($buy === null || $buy < 0 || $buy > 1e9)                   return [null, t('O preço de compra tem de ser um número igual ou maior que zero.')];
    if ($cur === null || $cur < 0 || $cur > 1e9)                   return [null, t('O preço atual tem de ser um número igual ou maior que zero.')];

    return [['name' => $name, 'type' => $type, 'ticker' => $ticker ?: null,
             'quantity' => $qty, 'buy_price' => $buy, 'current_price' => $cur], null];
}

// ── Ações (POST → guarda → redireciona: recarregar a página não repete a ação) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int) ($_POST['investment_id'] ?? 0);
    $flash  = ['danger', t('Não foi possível guardar. Tenta novamente.')];
    try {
        if ($action === 'create' || $action === 'update') {
            [$d, $err] = investment_input($_POST);
            if ($err) {
                $flash = ['danger', $err];
            } elseif ($action === 'create') {
                $pdo->prepare("INSERT INTO investments (user_id, name, type, ticker, quantity, buy_price, current_price, price_updated_at)
                               VALUES (:uid, :name, :type, :ticker, :qty, :buy, :cur, NOW())")
                    ->execute([':uid' => $uid, ':name' => $d['name'], ':type' => $d['type'], ':ticker' => $d['ticker'],
                               ':qty' => $d['quantity'], ':buy' => $d['buy_price'], ':cur' => $d['current_price']]);
                $flash = ['success', t('Investimento adicionado.')];
            } else {
                $st = $pdo->prepare("UPDATE investments SET name=:name, type=:type, ticker=:ticker, quantity=:qty, buy_price=:buy,
                                            current_price=:cur, price_updated_at=NOW() WHERE id=:id AND user_id=:uid");
                $st->execute([':id' => $id, ':uid' => $uid, ':name' => $d['name'], ':type' => $d['type'], ':ticker' => $d['ticker'],
                              ':qty' => $d['quantity'], ':buy' => $d['buy_price'], ':cur' => $d['current_price']]);
                $flash = $st->rowCount() ? ['success', t('Investimento atualizado.')] : ['info', t('Nada para atualizar.')];
            }
        } elseif ($action === 'price') {
            $cur = parse_amount($_POST['current_price'] ?? '');
            if ($cur === null || $cur < 0 || $cur > 1e9) {
                $flash = ['danger', t('O preço atual tem de ser um número igual ou maior que zero.')];
            } else {
                $st = $pdo->prepare("UPDATE investments SET current_price=:cur, price_updated_at=NOW() WHERE id=:id AND user_id=:uid");
                $st->execute([':cur' => $cur, ':id' => $id, ':uid' => $uid]);
                $flash = $st->rowCount() ? ['success', t('Preço atualizado.')] : ['info', t('O preço já era esse.')];
            }
        } elseif ($action === 'delete') {
            $st = $pdo->prepare("DELETE FROM investments WHERE id=:id AND user_id=:uid");
            $st->execute([':id' => $id, ':uid' => $uid]);
            $flash = $st->rowCount() ? ['success', t('Investimento apagado.')] : ['danger', t('Investimento não encontrado.')];
        }
    } catch (PDOException $e) {
        error_log('[investments] ' . $e->getMessage());
    }
    $_SESSION['flash_investments'] = $flash;
    header('Location: investments.php');
    exit;
}

[$messageType, $message] = $_SESSION['flash_investments'] ?? ['', ''];
unset($_SESSION['flash_investments']);

// ── Cotações automáticas (Bolsa) ─────────────────────────────────────────────
// Posições com símbolo e tipo cotado recebem o preço da fonte (cache de 15 min).
// Se a fonte falhar, fica o último preço guardado e aparece o botão para o pôr à mão.
const MARKET_TYPES = ['acoes', 'etf', 'cripto', 'fundo'];
$quotes = [];
$stmt = $pdo->prepare("SELECT id, ticker, type, current_price FROM investments WHERE user_id = :uid AND ticker IS NOT NULL");
$stmt->execute([':uid' => $uid]);
foreach (array_slice($stmt->fetchAll(), 0, 25) as $p) {
    if (!in_array($p['type'], MARKET_TYPES, true)) continue;
    $sym = market_symbol_for((string) $p['ticker'], $p['type']);
    $q   = $sym ? market_quote($pdo, $uid, $sym) : null;
    if (!$q) continue;
    $quotes[(int) $p['id']] = $q;
    if (!$q['stale'] && abs($q['price_eur'] - (float) $p['current_price']) > 0.00005) {
        $pdo->prepare('UPDATE investments SET current_price = :c, price_updated_at = :t WHERE id = :id AND user_id = :uid')
            ->execute([':c' => round($q['price_eur'], 4), ':t' => $q['fetched_at'], ':id' => $p['id'], ':uid' => $uid]);
    }
}

// ── Dados ────────────────────────────────────────────────────────────────────
$stmt = $pdo->prepare("SELECT *, quantity * current_price AS value, quantity * buy_price AS cost,
                              DATEDIFF(NOW(), price_updated_at) AS price_age
                       FROM investments WHERE user_id = :uid ORDER BY quantity * current_price DESC");
$stmt->execute([':uid' => $uid]);
$investments = $stmt->fetchAll();

$totalValue = array_sum(array_column($investments, 'value'));
$totalCost  = array_sum(array_column($investments, 'cost'));
$totalGain  = $totalValue - $totalCost;
$totalPct   = $totalCost > 0 ? $totalGain / $totalCost * 100 : 0;

$byType = [];
foreach ($investments as $i) $byType[$i['type']] = ($byType[$i['type']] ?? 0) + $i['value'];
arsort($byType);

function signed_eur(float $v): string { return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . fmt_eur(abs($v)); }
function signed_pct(float $v): string { return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . fmt_num(abs($v), 1) . '%'; }
function fmt_price(float $v): string { return fmt_price_in($v, 'EUR'); }
function fmt_qty(float $v): string { $sep = current_lang() === 'en' ? '.' : ','; return rtrim(rtrim(fmt_num($v, 8), '0'), $sep); }

$activePage = 'investments'; $sidebarPrefix = '../';
?>
<!doctype html>
<html lang="<?= html_lang() ?>" data-theme="<?= $currentTheme ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= te('Investimentos - Finora') ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
  <link rel="stylesheet" href="../css/theme.css">
  <link rel="icon" href="../assets/favicon.svg" type="image/svg+xml">
  <link rel="manifest" href="../manifest.webmanifest">
  <meta name="apple-mobile-web-app-title" content="Finora">
  <script src="../js/pwa.js" defer></script>
  <link rel="apple-touch-icon" href="../assets/apple-touch-icon.png">
  <link rel="stylesheet" href="../css/sidebar.css?v=7">
  <link rel="stylesheet" href="../css/finora.css?v=11">
  <style>
    .iv { max-width: 1200px; margin: 0 auto; padding-bottom: 56px; }
    .iv-head { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 18px; }
    .iv-head h1 { margin: 0; font-family: var(--fn-font-brand); font-weight: 700; font-size: 30px; letter-spacing: -0.6px; color: var(--fn-ink); }

    .iv-hero { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 32px; background: var(--fn-surface); border: 1px solid var(--fn-line); border-radius: 20px; padding: 26px 28px; margin-bottom: 24px; }
    .iv-label { font-size: 14px; color: var(--fn-muted); margin: 0; }
    .iv-total { margin: 2px 0 0; font-family: var(--fn-font-brand); font-weight: 700; font-size: clamp(30px, 4vw, 44px); letter-spacing: -1px; color: var(--fn-ink); line-height: 1.1; }
    .iv-gain { display: inline-flex; align-items: center; gap: 6px; margin-top: 10px; font-size: 15px; font-weight: 700; padding: 4px 10px; border-radius: 999px; }
    .iv-gain.up   { background: #ecfdf3; color: #067647; }
    .iv-gain.down { background: #fef3f2; color: #b42318; }
    .iv-gain.flat { background: var(--fn-paper); color: var(--fn-muted); }
    [data-theme="dark"] .iv-gain.up   { background: rgba(117,224,167,.12); color: #75e0a7; }
    [data-theme="dark"] .iv-gain.down { background: rgba(253,162,155,.12); color: #fda29b; }
    .iv-sub { margin: 10px 0 0; font-size: 14px; color: var(--fn-muted); }

    .iv-alloc-bar { display: flex; height: 14px; border-radius: 7px; overflow: hidden; gap: 2px; background: var(--fn-paper); margin: 10px 0 14px; }
    .iv-alloc-bar span { display: block; height: 100%; }
    .iv-alloc { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: 1fr 1fr; gap: 6px 20px; }
    .iv-alloc li { display: flex; align-items: center; gap: 8px; font-size: 14px; color: var(--fn-text); }
    .iv-alloc i { width: 10px; height: 10px; border-radius: 3px; flex-shrink: 0; }
    .iv-alloc .pc { margin-left: auto; color: var(--fn-muted); }

    .iv-list { list-style: none; margin: 0; padding: 0; background: var(--fn-surface); border: 1px solid var(--fn-line); border-radius: 18px; }
    .iv-item { display: grid; grid-template-columns: 44px minmax(0, 2fr) minmax(0, 1.2fr) minmax(0, 1.1fr) auto; gap: 16px; align-items: center; padding: 16px 18px; }
    .iv-item + .iv-item { border-top: 1px solid var(--fn-line); }
    .iv-ico { width: 44px; height: 44px; border-radius: 12px; display: grid; place-items: center; font-size: 19px; }
    .iv-name { font-size: 15px; font-weight: 700; color: var(--fn-text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .iv-meta { font-size: 13px; color: var(--fn-muted); }
    .iv-meta .tk { font-weight: 700; color: var(--fn-text); letter-spacing: .3px; }
    .iv-val { text-align: right; }
    .iv-val b { display: block; font-size: 16px; color: var(--fn-text); }
    .iv-delta { text-align: right; font-size: 14px; font-weight: 700; }
    .iv-delta small { display: block; font-weight: 500; font-size: 13px; }
    .iv-delta.up { color: #067647; } .iv-delta.down { color: #b42318; } .iv-delta.flat { color: var(--fn-muted); }
    [data-theme="dark"] .iv-delta.up { color: #75e0a7; } [data-theme="dark"] .iv-delta.down { color: #fda29b; }
    .iv-old { color: #b54708; }
    [data-theme="dark"] .iv-old { color: #fedf89; }

    .iv-actions { display: flex; gap: 2px; justify-content: flex-end; }
    /* Bolsa: variação do dia e gráfico do mês */
    .mk-chip { display: inline-block; margin-top: 3px; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 700; background: var(--fn-paper); color: var(--fn-muted); }
    .mk-chip.up { background: #ecfdf3; color: #067647; } .mk-chip.down { background: #fef3f2; color: #b42318; }
    [data-theme="dark"] .mk-chip.up { background: rgba(117,224,167,.12); color: #75e0a7; } [data-theme="dark"] .mk-chip.down { background: rgba(253,162,155,.12); color: #fda29b; }
    .mk-spark { display: block; width: 110px; height: 26px; margin-top: 6px; }
    .mk-spark polyline { stroke-width: 2; stroke: #12b76a; } .mk-spark.down polyline { stroke: #f04438; }
    .iv-actions form { margin: 0; }
    .iv-actions .ico { width: 34px; height: 34px; display: inline-grid; place-items: center; border-radius: 9px; border: 0; background: transparent; color: var(--fn-muted); cursor: pointer; }
    .iv-actions .ico:hover { background: var(--fn-paper); color: var(--fn-text); }
    .iv-actions .del:hover { background: #fef3f2; color: #b42318; }
    .main-content .iv-actions .btn-s { min-height: 34px; padding: 4px 10px; font-size: 13px; margin-right: 4px; }

    .iv-note { margin: 18px 4px 0; font-size: 13px; color: var(--fn-muted); }
    .iv-empty { padding: 56px 24px; text-align: center; background: var(--fn-surface); border: 1px solid var(--fn-line); border-radius: 20px; }
    .iv-empty-art { display: inline-grid; place-items: center; width: 72px; height: 72px; margin-bottom: 18px; border-radius: 20px; background: var(--fn-gold-soft); color: var(--fn-gold); font-size: 32px; }
    .iv-empty h2 { margin: 0 0 6px; font-size: 20px; font-weight: 700; color: var(--fn-text); }
    .iv-empty p { margin: 0 auto 20px; max-width: 48ch; color: var(--fn-muted); font-size: 15px; }

    .iv-dialog { border: 1px solid var(--fn-line); border-radius: 18px; padding: 24px; width: min(520px, calc(100% - 32px)); background: var(--fn-surface); color: var(--fn-text); }
    .iv-dialog::backdrop { background: rgba(14, 20, 32, .45); }
    .iv-dialog h2 { margin: 0 0 16px; font-family: var(--fn-font-brand); font-size: 20px; font-weight: 700; color: var(--fn-ink); }
    .iv-dialog .row2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    .iv-dialog .mb { margin-bottom: 14px; }
    .iv-dialog .form-label { font-size: 14px; font-weight: 600; margin-bottom: 6px; }
    .iv-dialog .form-control, .iv-dialog .form-select { min-height: 44px; border-radius: 10px; border: 1px solid var(--fn-line); background-color: var(--fn-surface); color: var(--fn-text); }
    .iv-dialog .form-select { padding-right: 38px; }
    .iv-dialog .form-control::placeholder { color: var(--fn-muted); opacity: .75; }
    .iv-dialog .hint { font-size: 13px; color: var(--fn-muted); margin-top: 5px; }
    .iv-dialog .acts { display: flex; gap: 8px; justify-content: flex-end; margin-top: 8px; }

    @media (max-width: 900px) {
      .iv-hero { grid-template-columns: 1fr; }
      .iv-item { grid-template-columns: 44px minmax(0, 1fr) auto; }
      .iv-item .iv-val, .iv-item .iv-delta { grid-column: 2 / 3; text-align: left; }
      .iv-item .iv-actions { grid-column: 3; grid-row: 1 / span 3; flex-direction: column; align-items: flex-end; }
    }
    @media (max-width: 560px) {
      .iv-head h1 { font-size: 26px; }
      .iv-alloc { grid-template-columns: 1fr; }
      .iv-dialog .row2 { grid-template-columns: 1fr; }
      /* Valor e ganho lado a lado, ações numa linha por baixo */
      .iv-item { grid-template-columns: 44px minmax(0, 1fr) minmax(0, 1fr); gap: 10px 12px; align-items: start; }
      .iv-item > div:nth-child(2) { grid-column: 2 / 4; }
      .iv-item .iv-val { grid-column: 2; }
      .iv-item .iv-delta { grid-column: 3; text-align: right; }
      .iv-item .iv-actions { grid-column: 2 / 4; grid-row: auto; flex-direction: row; align-items: center; justify-content: flex-start; }
    }
    @media (max-width: 380px) {
      .iv-item { grid-template-columns: 36px minmax(0, 1fr) minmax(0, 1fr); gap: 8px 10px; padding: 14px 12px; }
      .iv-ico { width: 36px; height: 36px; font-size: 16px; }
    }
  </style>
</head>
<body>
<div class="app-layout">
<?php include __DIR__ . '/../components/sidebar.php'; ?>
<main class="main-content">
<div class="page-content">
<div class="iv">

  <div class="iv-head">
    <h1><?= te('Investimentos') ?></h1>
    <button type="button" class="btn-s btn-s-primary js-new"><i class="bi bi-plus-lg"></i> <?= te('Adicionar investimento') ?></button>
  </div>

  <?php if ($message): ?>
    <div class="s-alert s-alert-<?= htmlspecialchars($messageType) ?>" role="status">
      <i class="bi bi-<?= $messageType === 'success' ? 'check-circle' : 'exclamation-circle' ?>"></i>
      <span><?= htmlspecialchars($message) ?></span>
    </div>
  <?php endif; ?>

  <?php if (empty($investments)): ?>
    <div class="iv-empty">
      <span class="iv-empty-art" aria-hidden="true"><i class="bi bi-graph-up-arrow"></i></span>
      <h2><?= te('Ainda não registaste investimentos') ?></h2>
      <p><?= te('Adiciona as tuas ações, ETFs, cripto, PPR ou depósitos com a quantidade e o preço de compra. A Finora mostra quanto valem hoje e quanto ganhaste ou perdeste.') ?></p>
      <button type="button" class="btn-s btn-s-primary js-new"><i class="bi bi-plus-lg"></i> <?= te('Adicionar o primeiro') ?></button>
    </div>
  <?php else:
    $state = $totalGain > 0.005 ? 'up' : ($totalGain < -0.005 ? 'down' : 'flat'); ?>

    <section class="iv-hero" aria-label="<?= te('Resumo da carteira') ?>">
      <div>
        <p class="iv-label"><?= te('Valor atual da carteira') ?></p>
        <p class="iv-total"><?= fmt_eur($totalValue) ?></p>
        <span class="iv-gain <?= $state ?>">
          <i class="bi bi-<?= $state === 'up' ? 'arrow-up-right' : ($state === 'down' ? 'arrow-down-right' : 'dash') ?>"></i>
          <?= signed_eur($totalGain) ?> (<?= signed_pct($totalPct) ?>)
        </span>
        <p class="iv-sub"><?= count($investments) === 1 ? te('Investiste {amount} em 1 posição.', ['amount' => fmt_eur($totalCost)]) : te('Investiste {amount} em {n} posições.', ['amount' => fmt_eur($totalCost), 'n' => count($investments)]) ?></p>
      </div>
      <div>
        <p class="iv-label"><?= te('Distribuição por tipo') ?></p>
        <div class="iv-alloc-bar" role="img" aria-label="<?= te('Distribuição da carteira por tipo de investimento') ?>">
          <?php foreach ($byType as $t => $v): if ($totalValue <= 0) break; ?>
            <span style="width:<?= round($v / $totalValue * 100, 2) ?>%;background:var(--cat-<?= INVESTMENT_TYPES[$t][1] ?>)"></span>
          <?php endforeach; ?>
        </div>
        <ul class="iv-alloc">
          <?php foreach ($byType as $t => $v): ?>
            <li><i style="background:var(--cat-<?= INVESTMENT_TYPES[$t][1] ?>)"></i><?= te(INVESTMENT_TYPES[$t][0]) ?><span class="pc"><?= $totalValue > 0 ? round($v / $totalValue * 100) : 0 ?>%</span></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </section>

    <ul class="iv-list" aria-label="<?= te('Posições') ?>">
      <?php foreach ($investments as $i):
        [$tLabel, $slot, $icon] = INVESTMENT_TYPES[$i['type']] ?? INVESTMENT_TYPES['outro'];
        $gain = $i['value'] - $i['cost'];
        $pct  = $i['cost'] > 0 ? $gain / $i['cost'] * 100 : 0;
        $st   = $gain > 0.005 ? 'up' : ($gain < -0.005 ? 'down' : 'flat');
        $age  = $i['price_age'] === null ? null : (int) $i['price_age'];
        $q    = $quotes[(int) $i['id']] ?? null;
      ?>
        <li class="iv-item">
          <span class="iv-ico" style="background:color-mix(in srgb, var(--cat-<?= $slot ?>) 15%, transparent);color:var(--cat-<?= $slot ?>)"><i class="bi bi-<?= $icon ?>"></i></span>
          <div style="min-width:0">
            <div class="iv-name"><?= htmlspecialchars($i['name']) ?></div>
            <div class="iv-meta">
              <?php if ($i['ticker']): ?><span class="tk"><?= htmlspecialchars($i['ticker']) ?></span> · <?php endif; ?><?= te($tLabel) ?>
              · <?= fmt_qty((float) $i['quantity']) ?> × <?= fmt_price((float) $i['current_price']) ?>
            </div>
          </div>
          <div class="iv-val">
            <b><?= fmt_eur($i['value']) ?></b>
            <?php if ($q && !$q['stale']): ?>
              <span class="iv-meta"><i class="bi bi-broadcast" aria-hidden="true"></i> <?= te('Cotação automática') ?> · <?= $q['minutes'] < 1 ? te('agora') : te('há {n} min', ['n' => $q['minutes']]) ?></span>
              <?php if ($q['change_pct'] !== null): $cp = (float) $q['change_pct']; ?>
                <span class="mk-chip <?= $cp > 0.005 ? 'up' : ($cp < -0.005 ? 'down' : '') ?>" title="<?= te('Variação desde o fecho anterior') ?>"><?= te('{pct} hoje', ['pct' => signed_pct($cp)]) ?></span>
              <?php endif; ?>
            <?php else: ?>
              <span class="iv-meta <?= $age !== null && $age > 30 ? 'iv-old' : '' ?>">
                <?= $q ? te('Sem ligação à bolsa') . ' · ' : '' ?><?= $age === null ? te('Preço por atualizar') : ($age === 0 ? te('Preço de hoje') : ($age > 1 ? te('Preço de há {n} dias', ['n' => $age]) : te('Preço de há 1 dia'))) ?>
              </span>
            <?php endif; ?>
            <?= $q ? market_spark_svg($q['spark'], t('Evolução do último mês de {name}', ['name' => $i['name']])) : '' ?>
          </div>
          <div class="iv-delta <?= $st ?>">
            <?= signed_eur($gain) ?><small><?= signed_pct($pct) ?> · <?= te('compra a {price}', ['price' => fmt_price((float) $i['buy_price'])]) ?></small>
          </div>
          <div class="iv-actions">
            <?php if (!$q || $q['stale']): ?>
            <button type="button" class="btn-s js-price" aria-label="<?= te('Atualizar preço de {name}', ['name' => $i['name']]) ?>" data-id="<?= (int) $i['id'] ?>" data-name="<?= htmlspecialchars($i['name']) ?>" data-price="<?= htmlspecialchars((string) (float) $i['current_price']) ?>"><i class="bi bi-arrow-repeat"></i> <?= te('Preço') ?></button>
            <?php endif; ?>
            <button type="button" class="ico js-edit" aria-label="<?= te('Editar {name}', ['name' => $i['name']]) ?>" title="<?= te('Editar') ?>"
                    data-id="<?= (int) $i['id'] ?>" data-name="<?= htmlspecialchars($i['name']) ?>" data-type="<?= htmlspecialchars($i['type']) ?>"
                    data-ticker="<?= htmlspecialchars($i['ticker'] ?? '') ?>" data-quantity="<?= htmlspecialchars((string) (float) $i['quantity']) ?>"
                    data-buy="<?= htmlspecialchars((string) (float) $i['buy_price']) ?>" data-current="<?= htmlspecialchars((string) (float) $i['current_price']) ?>"><i class="bi bi-pencil"></i></button>
            <form method="post" data-confirm="<?= te('Apagar este investimento? Não é possível desfazer.') ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="investment_id" value="<?= (int) $i['id'] ?>">
              <button type="submit" class="ico del" aria-label="<?= te('Apagar {name}', ['name' => $i['name']]) ?>" title="<?= te('Apagar') ?>"><i class="bi bi-trash3"></i></button>
            </form>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="iv-note"><?= te('Ações, ETFs, fundos e cripto com símbolo são cotados automaticamente (Yahoo Finance, com atraso; câmbio do BCE). Os outros preços são introduzidos por ti. A Finora regista e calcula, mas não dá aconselhamento financeiro.') ?></p>
  <?php endif; ?>

</div><!-- /iv -->
</div><!-- /page-content -->
</main>
</div>

<!-- Adicionar / editar -->
<dialog class="iv-dialog" id="ivForm" aria-labelledby="ivFormTitle">
  <h2 id="ivFormTitle"><?= te('Adicionar investimento') ?></h2>
  <form method="post" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <input type="hidden" name="investment_id" value="">
    <div class="mb">
      <label class="form-label" for="ivName"><?= te('Nome') ?></label>
      <input id="ivName" type="text" name="name" class="form-control" required minlength="2" maxlength="100" placeholder="<?= te('Ex: Vanguard FTSE All-World') ?>">
    </div>
    <div class="row2 mb">
      <div>
        <label class="form-label" for="ivType"><?= te('Tipo') ?></label>
        <select id="ivType" name="type" class="form-select">
          <?php foreach (INVESTMENT_TYPES as $k => [$label]): ?><option value="<?= $k ?>"><?= te($label) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="form-label" for="ivTicker"><?= te('Símbolo') ?> <span style="font-weight:400;color:var(--fn-muted)"><?= te('(opcional)') ?></span></label>
        <input id="ivTicker" type="text" name="ticker" class="form-control" maxlength="20" placeholder="<?= te('Ex: VWCE.DE ou escreve o nome') ?>" autocapitalize="characters" autocomplete="off" list="ivTickerList">
        <datalist id="ivTickerList"></datalist>
        <div class="hint"><?= te('Com símbolo, o preço atualiza-se sozinho.') ?></div>
      </div>
    </div>
    <div class="mb">
      <label class="form-label" for="ivQty"><?= te('Quantidade') ?></label>
      <input id="ivQty" type="text" name="quantity" class="form-control" inputmode="decimal" required placeholder="<?= te('Ex: 12 ou 0,05') ?>">
      <div class="hint"><?= te('Unidades, ações ou moedas. Para um depósito, indica 1.') ?></div>
    </div>
    <div class="row2 mb">
      <div>
        <label class="form-label" for="ivBuy"><?= te('Preço médio de compra (€)') ?></label>
        <input id="ivBuy" type="text" name="buy_price" class="form-control" inputmode="decimal" required placeholder="<?= te('Ex: 105,40') ?>">
      </div>
      <div>
        <label class="form-label" for="ivCur"><?= te('Preço atual (€)') ?></label>
        <input id="ivCur" type="text" name="current_price" class="form-control" inputmode="decimal" placeholder="<?= te('Igual ao de compra') ?>">
      </div>
    </div>
    <div class="acts">
      <button type="button" class="btn-s" data-close-dialog><?= te('Cancelar') ?></button>
      <button type="submit" class="btn-s btn-s-primary"><i class="bi bi-check2"></i> <span><?= te('Adicionar') ?></span></button>
    </div>
  </form>
</dialog>

<!-- Atualizar só o preço -->
<dialog class="iv-dialog" id="ivPrice" aria-labelledby="ivPriceTitle">
  <h2 id="ivPriceTitle"><?= te('Atualizar preço') ?></h2>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="price">
    <input type="hidden" name="investment_id" value="">
    <div class="mb">
      <label class="form-label" for="ivNewPrice"><?= te('Preço atual por unidade (€) de') ?> <strong class="js-pname"></strong></label>
      <input id="ivNewPrice" type="text" name="current_price" class="form-control" inputmode="decimal" required>
    </div>
    <div class="acts">
      <button type="button" class="btn-s" data-close-dialog><?= te('Cancelar') ?></button>
      <button type="submit" class="btn-s btn-s-primary"><i class="bi bi-check2"></i> <?= te('Guardar preço') ?></button>
    </div>
  </form>
</dialog>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
  const formDlg = document.getElementById('ivForm'), f = formDlg.querySelector('form');
  const priceDlg = document.getElementById('ivPrice'), pf = priceDlg.querySelector('form');
  const toPt = n => String(n).replace('.', ',');

  document.querySelectorAll('.js-new').forEach(b => b.addEventListener('click', () => {
    f.reset(); f.elements.action.value = 'create'; f.elements.investment_id.value = '';
    document.getElementById('ivFormTitle').textContent = <?= tj('Adicionar investimento') ?>;
    f.querySelector('[type=submit] span').textContent = <?= tj('Adicionar') ?>;
    formDlg.showModal(); f.elements.name.focus();
  }));
  document.querySelectorAll('.js-edit').forEach(b => b.addEventListener('click', () => {
    const d = b.dataset;
    f.elements.action.value = 'update'; f.elements.investment_id.value = d.id;
    f.elements.name.value = d.name; f.elements.type.value = d.type; f.elements.ticker.value = d.ticker;
    f.elements.quantity.value = toPt(d.quantity); f.elements.buy_price.value = toPt(d.buy); f.elements.current_price.value = toPt(d.current);
    document.getElementById('ivFormTitle').textContent = <?= tj('Editar investimento') ?>;
    f.querySelector('[type=submit] span').textContent = <?= tj('Guardar') ?>;
    formDlg.showModal(); f.elements.name.focus();
  }));
  document.querySelectorAll('.js-price').forEach(b => b.addEventListener('click', () => {
    pf.elements.investment_id.value = b.dataset.id;
    pf.elements.current_price.value = toPt(b.dataset.price);
    priceDlg.querySelector('.js-pname').textContent = b.dataset.name;
    priceDlg.showModal(); pf.elements.current_price.select();
  }));
  [formDlg, priceDlg].forEach(d => d.addEventListener('click', e => { if (e.target === d) d.close(); }));

  // Vindo da Bolsa ("À carteira"): abre o formulário com o símbolo preenchido
  const add = new URLSearchParams(location.search).get('add');
  if (add && /^[A-Z0-9^][A-Z0-9.\-=^]{0,19}$/.test(add)) {
    document.querySelector('.js-new').click();
    f.elements.ticker.value = add;
    f.elements.type.value = add.endsWith('-EUR') ? 'cripto' : (add.includes('.') ? 'etf' : 'acoes');
    setTimeout(() => f.elements.ticker.dispatchEvent(new Event('input')), 0);   // depois de o ouvinte abaixo existir
  }

  // Sugestões de símbolos: escreves "edp" e aparece EDP.LS (Lisboa). O pedido sai do nosso servidor.
  const tk = f.elements.ticker, list = document.getElementById('ivTickerList');
  let timer = null, found = {};
  tk.addEventListener('input', () => {
    clearTimeout(timer);
    const q = tk.value.trim();
    if (found[q.toUpperCase()]) {                       // escolheu uma sugestão: preenche nome e tipo se estiverem vazios
      const r = found[q.toUpperCase()];
      if (!f.elements.name.value) f.elements.name.value = r.name;
      f.elements.type.value = r.kind;
      return;
    }
    if (q.length < 2) return;
    timer = setTimeout(async () => {
      try {
        const res = await fetch('market_search.php?q=' + encodeURIComponent(q), { credentials: 'same-origin' });
        const rows = res.ok ? await res.json() : [];
        list.replaceChildren(...rows.map(r => {
          found[r.symbol] = r;
          const o = document.createElement('option');
          o.value = r.symbol; o.label = r.name + (r.exchange ? ' · ' + r.exchange : '');   // textContent/label: nunca HTML
          return o;
        }));
        // Símbolo exato (ex.: vindo da Bolsa): preenche nome e tipo
        const exact = found[q.toUpperCase()];
        if (exact) { if (!f.elements.name.value) f.elements.name.value = exact.name; f.elements.type.value = exact.kind; }
      } catch (e) {}
    }, 300);
  });
})();
</script>
</body>
</html>
