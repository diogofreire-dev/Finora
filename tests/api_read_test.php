<?php
// tests/api_read_test.php — os endpoints de leitura da API: valores certos, iguais aos do site, e só da própria conta.
// Precisa da base de dados e do site a correr. Cria duas contas temporárias (@finora.test) e apaga-as no fim.
// Uso: php tests/api_read_test.php http://localhost/Finora/site   (sai com código 1 se algum caso falhar)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/browser.php';
require_once __DIR__ . '/../site/helpers/account_data.php';
require_once __DIR__ . '/../site/helpers/format.php';

$base = rtrim($argv[1] ?? '', '/');
if ($base === '') { fwrite(STDERR, "Uso: php tests/api_read_test.php <url da pasta site>\n"); exit(2); }

$pw = 'Aa1!' . bin2hex(random_bytes(8));
$email = 'apir-' . bin2hex(random_bytes(5)) . '@finora.test';
$uid = test_account($pdo, $email, $pw); $uidB = test_account($pdo, 'apir-' . bin2hex(random_bytes(5)) . '@finora.test', $pw);
$token = test_token($pdo, $uid); $tokenB = test_token($pdo, $uidB);
$get  = fn(string $path, ?string $t = null): array => (array) api('GET', $path, $t ?? $token)[1];
$code = fn(string $path): int => api('GET', $path, $token)[0];
$ids  = fn(array $rows): array => array_column($rows, 'id');
$one  = fn(array $rows, string $name): array => current(array_filter($rows, fn($r) => ($r['name'] ?? $r['category'] ?? '') === $name)) ?: [];
$ins  = function (string $table, array $row) use ($pdo): int {   // $table e colunas escritas aqui no teste
    $pdo->prepare("INSERT INTO $table (" . implode(',', array_keys($row)) . ') VALUES (' . rtrim(str_repeat('?,', count($row)), ',') . ')')->execute(array_values($row));
    return (int) $pdo->lastInsertId();
};
$today = db_today($pdo); $now = new DateTimeImmutable($today);
$day   = fn(string $mod): string => $now->modify($mod)->format('Y-m-d');
$month = substr($today, 0, 7); $prev = $now->modify('first day of last month');
$tx    = fn(int $u, ?int $card, float $a, string $d, ?string $c, string $date): int => $ins('transactions', ['user_id' => $u, 'card_id' => $card, 'amount' => $a, 'description' => $d, 'category' => $c, 'transaction_date' => $date]);

echo "Conta vazia\n";
foreach (['overview', 'transactions', 'cards', 'budgets', 'reminders', 'savings', 'categories'] as $r) {
    [$c, $j, $h] = api('GET', $r, $token);
    check("$r: 200, JSON e sem cache", $c === 200 && is_array($j) && stripos($h, 'Cache-Control: no-store') !== false, "HTTP $c");
    check("  sem token: 401", api('GET', $r)[0] === 401);
}
$o = $get('overview');
check('tudo a zero, sem erros', $o['month']['spent_cents'] === 0 && $o['categories'] === [] && $o['main_budget'] === null && $o['due_reminders'] === []);
check('uma entrada por cada dia do mês até hoje', count($o['month']['daily_cents']) === (int) $now->format('j') && count($o['month']['previous_daily_cents']) === (int) $prev->format('t'));

// ── Dados: a conta A com valores conhecidos, a B com um segredo em cada tabela ──
$visa  = $ins('cards', ['user_id' => $uid, 'name' => 'Visa', 'limit_amount' => 100, 'balance' => 120.5, 'bank' => 'cgd', 'color' => 'green']);
$debit = $ins('cards', ['user_id' => $uid, 'name' => 'Débito', 'limit_amount' => 0, 'balance' => 10]);
$old   = $ins('cards', ['user_id' => $uid, 'name' => 'Antigo', 'limit_amount' => 50, 'active' => 0]);
$t1 = $tx($uid, $visa, 0.10, 'Café <b>da</b> esquina 100%', 'Alimentação', $today);
$t2 = $tx($uid, $debit, 0.20, 'Autocarro', 'Transporte', $today);
$t3 = $tx($uid, null, 33.33, 'Livro', 'Educação', $today);
$t4 = $tx($uid, $old, 5, 'Num cartão desativado', null, $today);
$p1 = $tx($uid, $visa, 40, 'Mês passado', 'Alimentação', $prev->format('Y-m-d'));
$ins('budgets', ['user_id' => $uid, 'name' => 'Comida', 'amount' => 0.05, 'period' => 'monthly', 'category' => 'Alimentação', 'start_date' => $today, 'created_at' => "$today 10:00:00"]);
$ins('budgets', ['user_id' => $uid, 'name' => 'Parado', 'amount' => 10, 'period' => 'weekly', 'start_date' => $today, 'active' => 0]);
$ins('budgets', ['user_id' => $uid, 'name' => 'Geral', 'amount' => 300, 'period' => 'yearly', 'start_date' => $today, 'created_at' => "$today 09:00:00"]);
$rem = fn(int $u, string $n, float $a, string $due, array $x = []): int => $ins('payment_reminders', $x + ['user_id' => $u, 'name' => $n, 'amount' => $a, 'due_date' => $due]);
$rem($uid, 'Atrasado', 5, $day('-2 days')); $rem($uid, 'Hoje', 7, $today); $rem($uid, 'Longe', 9, $day('+40 days'));
$paid = $rem($uid, 'Já pago', 11, $day('-3 days'), ['paid' => 1, 'last_paid_date' => $today]);
$ins('reminder_history', ['reminder_id' => $paid, 'paid_date' => $today, 'amount' => 11]);
$goal = $ins('future_goals', ['user_id' => $uid, 'name' => 'Viagem', 'target_amount' => 500, 'target_date' => $day('+100 days')]);
$ins('savings', ['user_id' => $uid, 'goal_id' => $goal, 'amount' => 50, 'saved_on' => $today]);
$ins('savings', ['user_id' => $uid, 'amount' => 20.2, 'saved_on' => $day('-1 day')]); $ins('savings', ['user_id' => $uid, 'amount' => -0.1, 'note' => 'Gelado', 'saved_on' => $today]);

$cardB = $ins('cards', ['user_id' => $uidB, 'name' => 'SEGREDO', 'limit_amount' => 10]);
$tx($uidB, $cardB, 999, 'SEGREDO', 'Compras', $today);
$ins('budgets', ['user_id' => $uidB, 'name' => 'SEGREDO', 'amount' => 1, 'start_date' => $today]); $rem($uidB, 'SEGREDO', 1, $today);
$goalB = $ins('future_goals', ['user_id' => $uidB, 'name' => 'SEGREDO', 'target_amount' => 5, 'target_date' => $day('+9 days')]);
$ins('savings', ['user_id' => $uidB, 'goal_id' => $goalB, 'amount' => 1, 'note' => 'SEGREDO', 'saved_on' => $today]);

echo "Painel\n";
$o = $get('overview');
check('gasto do mês em cêntimos, sem erros de vírgula', $o['month']['spent_cents'] === 3863 && end($o['month']['daily_cents']) === 3863, json_encode($o['month']['spent_cents']));
check('mesmo ponto do mês anterior', $o['month']['previous_to_date_cents'] === 4000 && $o['month']['previous_month'] === $prev->format('Y-m'));
check('categorias, da maior para a menor', array_column($o['categories'], 'category') === ['Educação', 'Sem Categoria', 'Transporte', 'Alimentação']);
check('transações recentes, a última primeiro', $ids($o['recent_transactions'])[0] === $t4 && count($o['recent_transactions']) === 5);
check('orçamento principal: o ativo mais recente', $o['main_budget']['name'] === 'Comida' && $o['active_budgets'] === 2);
check('lembretes: só atrasados e próximos, e um já pago não aparece', array_column($o['due_reminders'], 'name') === ['Atrasado', 'Hoje'] && $o['due_reminders_total'] === 2);

echo "Transações\n";
$t = $get('transactions');
check('sem mês: o mês em curso', $t['month'] === $month && $ids($t['transactions']) === [$t3, $t2, $t1], json_encode($ids($t['transactions'] ?? [])));
check('total e número do mês (sem cartões desativados, como no site)', $t['total_cents'] === 3363 && $t['count'] === 3);
check('o texto vem como foi escrito e o cartão com nome', end($t['transactions'])['description'] === 'Café <b>da</b> esquina 100%' && end($t['transactions'])['card'] === ['id' => $visa, 'name' => 'Visa']);
check('outro mês', $ids($get('transactions?month=' . $prev->format('Y-m'))['transactions']) === [$p1]);
check('por categoria', $ids($get('transactions?category=' . urlencode('Educação'))['transactions']) === [$t3]);
check('por cartão', $ids($get("transactions?card_id=$debit")['transactions']) === [$t2]);
check('pesquisa: % é texto, não um curinga', $ids($get('transactions?q=' . urlencode('100%'))['transactions']) === [$t1] && $get('transactions?q=%25%25')['count'] === 0);
check('página de 2 + cursor: nenhuma repete nem falta', (function () use ($get, $t1, $t2, $t3, $ids, $tx, $uid, $today, $pdo) {
    $a = $get('transactions?limit=2');
    $new = $tx($uid, null, 1, 'Registada entre páginas', null, $today);
    $b = $get('transactions?limit=2&cursor=' . $a['next_cursor']);
    $pdo->prepare('DELETE FROM transactions WHERE id = ?')->execute([$new]);
    return $ids($a['transactions']) === [$t3, $t2] && $a['count'] === 3 && $ids($b['transactions']) === [$t1] && $b['next_cursor'] === null;
})());
foreach (['month=2026-13', 'month=ontem', 'month[]=2026-01', 'card_id=1%20OR%201=1', 'card_id=-1', 'limit=0', 'limit=abc', 'cursor=x', "cursor=$today.1%27", 'q=' . str_repeat('a', 81), 'q=%00abc', 'q=%ff'] as $bad) {
    [$c, $j] = api('GET', "transactions?$bad", $token);
    check("recusa $bad", $c === 400 && $j['error']['code'] === 'invalid_request', "HTTP $c");
}
check('limite máximo de ' . 100 . ' por página', $code('transactions?limit=9999') === 200);

echo "Cartões, orçamentos, lembretes e poupanças\n";
$c = $get('cards')['cards'];
check('cartão acima do limite: disponível negativo', $one($c, 'Visa')['limit_cents'] === 10000 && $one($c, 'Visa')['used_cents'] === 12050 && $one($c, 'Visa')['available_cents'] === -2050);
check('banco com nome e cor', $one($c, 'Visa')['bank']['name'] === 'Caixa Geral de Depósitos' && $one($c, 'Visa')['bank']['color'] === '#006B3F');
check('sem limite: limite e disponível a null', $one($c, 'Débito')['limit_cents'] === null && $one($c, 'Débito')['available_cents'] === null);
check('os desativados no fim', end($c)['name'] === 'Antigo' && end($c)['active'] === false);
$b = $get('budgets')['budgets'];
check('orçamento ultrapassado', $one($b, 'Comida')['state'] === 'over' && $one($b, 'Comida')['spent_cents'] === 10 && $one($b, 'Comida')['left_cents'] === -5 && $one($b, 'Comida')['percent'] == 200);
check('percentagem curta no JSON', (function () use ($base, $token): bool {
    $raw = (string) file_get_contents("$base/api/v1/budgets", false, stream_context_create(['http' => ['header' => "Authorization: Bearer $token"]]));
    return preg_match('/"percent":\d+\.\d,/', $raw) === 1 && !preg_match('/"percent":\d+\.\d{2}/', $raw);
})());
check('orçamento em pausa', $one($b, 'Parado')['state'] === 'paused' && $one($b, 'Parado')['active'] === false);
$r = $get('reminders');
check('estado de cada lembrete', array_column($r['reminders'], 'status', 'name') === ['Atrasado' => 'overdue', 'Hoje' => 'upcoming', 'Longe' => 'future', 'Já pago' => 'paid'], json_encode(array_column($r['reminders'], 'status', 'name')));
check('por pagar este mês conta com o que vence hoje', $r['due_this_month_cents'] === 700 && $r['paid_this_month_cents'] === 1100);
$s = $get('savings');
check('poupanças: total, meta e sem meta', $s['total_cents'] === 7010 && $s['without_goal_cents'] === 2010 && $s['goals'][0]['saved_cents'] === 5000 && $s['goals'][0]['target_cents'] === 50000);
check('últimos movimentos, com os que tiram dinheiro negativos', array_column($s['recent_moves'], 'amount_cents') === [-10, 5000, 2020]);
$k = $get('categories')['categories'];
check('categorias sem "Sem Categoria"', count($k) === 8 && !in_array('Sem Categoria', array_column($k, 'category'), true));

echo "Iguais ao site\n";
$web = new Browser($base); $web->login($email, $pw);
$page = fn(string $p): string => html_entity_decode(strip_tags($web->req($p)[2]));
$eur  = fn(int $cents): string => fmt_money($cents / 100);
check('total das transações', str_contains($page('pages/transactions.php'), $eur($t['total_cents']) . ' no total'));
check('por pagar até ao fim do mês', str_contains($page('pages/reminders.php'), $eur($r['due_this_month_cents'])));
check('total poupado', str_contains($page('pages/savings.php'), $eur($s['total_cents'])));
$dash = $page('dashboard.php');
check('painel: gasto do mês e mesmo ponto do mês anterior', str_contains($dash, $eur($o['month']['spent_cents'])));
check('painel: um lembrete já pago não aparece como em atraso', !str_contains($dash, 'Já pago') && str_contains($dash, 'Atrasado'));

echo "Só a própria conta\n";
foreach (['overview', 'transactions', "transactions?card_id=$cardB", 'transactions?q=SEGREDO', 'cards', 'budgets', 'reminders', 'savings', "overview?user_id=$uidB"] as $path) {
    check("$path não mostra nada da outra conta", !str_contains(json_encode($get($path), JSON_UNESCAPED_UNICODE), 'SEGREDO'));
}
check('a outra conta vê os seus dados (o teste acima prova alguma coisa)', substr_count(json_encode(array_map(fn($p) => $get($p, $tokenB), ['overview', 'transactions', 'cards', 'budgets', 'reminders', 'savings'])), 'SEGREDO') >= 8);
foreach (['overview', 'transactions', 'cards', 'budgets', 'reminders', 'savings'] as $r) check("$r é só de leitura", api('POST', $r, $token, [])[0] === 405 && api('DELETE', $r, $token)[0] === 405);

echo "Língua da conta\n";
$pdo->prepare("UPDATE user_settings SET language = 'en' WHERE user_id = ?")->execute([$uid]);
$en = $one($get('categories')['categories'], 'Alimentação');
check('o nome traduzido muda, a categoria guardada não', $en['category'] === 'Alimentação' && $en['label'] !== 'Alimentação', json_encode($en));

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
