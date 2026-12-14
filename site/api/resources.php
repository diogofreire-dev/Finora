<?php
// site/api/resources.php — os endpoints de leitura da API (GET). Os números vêm de helpers/account_data.php,
// que o site também usa.
//
// Formato das respostas:
//   - dinheiro em cêntimos inteiros (1250 = 12,50), sempre na moeda da conta (ver GET me). Com casas decimais,
//     a app somava em vírgula flutuante e 0,10 + 0,20 não dava 0,30;
//   - datas AAAA-MM-DD e meses AAAA-MM, pelo relógio da base de dados;
//   - categorias pelo nome com que estão guardadas; a tradução está em GET categories;
//   - os textos são os que a pessoa escreveu, sem tratamento: a app mostra-os como texto, nunca como HTML.

require_once __DIR__ . '/../helpers/account_data.php';
require_once __DIR__ . '/../helpers/transactions.php';
require_once __DIR__ . '/../helpers/savings.php';
require_once __DIR__ . '/../helpers/banks.php';

const API_PAGE         = 50;    // transações por página, se a app não disser
const API_PAGE_MAX     = 100;
const API_SAVINGS_MOVE = 30;    // movimentos de poupança devolvidos (os mais recentes)

// Um parâmetro do endereço. null se não veio; 400 se não tiver a forma certa (ex.: ?month[]=1).
function api_param(string $name, string $regex): ?string {
    $v = $_GET[$name] ?? null;
    if ($v === null || $v === '') return null;
    if (!is_string($v) || !preg_match($regex, $v)) {
        api_error(400, 'invalid_request', t('O parâmetro {name} não é válido.', ['name' => $name]));
    }
    return $v;
}

function api_card_ref(array $row): ?array {
    return $row['card_id'] ? ['id' => (int) $row['card_id'], 'name' => $row['card_name']] : null;
}

function api_transaction(array $t): array {
    return ['id' => (int) $t['id'], 'amount_cents' => tx_cents($t['amount']), 'description' => (string) $t['description'],
            'category' => $t['category'], 'date' => $t['transaction_date'], 'card' => api_card_ref($t)];
}

function api_budget(array $b, string $today): array {
    $active = (bool) $b['active'];
    $b = budget_status($b, $today);
    return ['id' => (int) $b['id'], 'name' => $b['name'], 'period' => $b['period'], 'category' => $b['category'], 'card' => api_card_ref($b),
            'amount_cents' => tx_cents($b['amount']), 'spent_cents' => tx_cents($b['current_spent']), 'left_cents' => tx_cents($b['left']),
            'percent' => round($b['pct'], 1), 'days_left' => $b['elapsed']['left'],
            'active' => $active, 'state' => $active ? $b['state'] : 'paused'];
}

function api_reminder(array $r): array {
    return ['id' => (int) $r['id'], 'name' => $r['name'], 'amount_cents' => tx_cents($r['amount']), 'category' => $r['category'],
            'card' => api_card_ref($r), 'due_date' => $r['due_date'], 'days_until' => (int) $r['days_until'],
            'recurrence' => $r['recurrence'], 'status' => $r['status']];
}

// GET overview — o que o painel mostra
function api_overview(PDO $pdo, int $uid): array {
    $today   = db_today($pdo);
    $p       = month_progress($pdo, $uid, $today);
    $budgets = array_values(array_filter(budgets_with_spent($pdo, $uid), fn($b) => $b['active']));
    $due     = reminders_due_soon(reminders_with_status($pdo, $uid));
    return [
        'today' => $today,
        'month' => [
            'month' => $p['month'], 'previous_month' => $p['previous_month'], 'days' => $p['days'],
            'spent_cents' => tx_cents($p['spent']),
            'previous_to_date_cents' => tx_cents($p['previous_to_date']),        // no mesmo dia do mês anterior
            'daily_cents' => array_map('tx_cents', array_values($p['current'])),     // acumulado, do dia 1 até hoje
            'previous_daily_cents' => array_map('tx_cents', array_values($p['previous'])),
        ],
        'categories' => array_map(fn($c) => ['category' => $c['category'], 'spent_cents' => tx_cents($c['total']), 'count' => (int) $c['count']], month_categories($pdo, $uid)),
        'recent_transactions' => array_map('api_transaction', recent_transactions($pdo, $uid, 6)),
        'main_budget' => $budgets ? api_budget($budgets[0], $today) : null,
        'active_budgets' => count($budgets),
        'due_reminders' => array_map('api_reminder', array_slice($due, 0, 5)),
        'due_reminders_total' => count($due),
    ];
}

// GET transactions?month=AAAA-MM&category=&card_id=&q=&limit=&cursor=
// next_cursor é null na última página; senão a app repete o pedido com cursor=next_cursor.
function api_transactions(PDO $pdo, int $uid): array {
    $month   = api_param('month', '/^20\d{2}-(0[1-9]|1[0-2])$/D') ?? substr(db_today($pdo), 0, 7);
    $filters = [
        'category' => api_param('category', '/^\P{C}{1,100}$/Du'),
        'card_id'  => api_param('card_id', '/^[1-9]\d{0,9}$/D'),
        'q'        => trim(api_param('q', '/^\P{C}{1,80}$/Du') ?? ''),
    ];
    $limit  = min(API_PAGE_MAX, (int) (api_param('limit', '/^[1-9]\d{0,3}$/D') ?? API_PAGE));
    $cursor = api_param('cursor', '/^20\d{2}-\d{2}-\d{2}\.[1-9]\d{0,9}$/D');

    $rows   = tx_month($pdo, $uid, $month, $filters, $limit + 1, $cursor ? explode('.', $cursor) : null);   // mais uma, para saber se há outra página
    $more   = count($rows) > $limit;
    $rows   = array_slice($rows, 0, $limit);
    $last   = end($rows);
    $totals = tx_month_totals($pdo, $uid, $month, $filters);
    return [
        'month' => $month, 'count' => (int) $totals['count'], 'total_cents' => tx_cents($totals['total']),
        'transactions' => array_map('api_transaction', $rows),
        'next_cursor' => $more ? $last['transaction_date'] . '.' . $last['id'] : null,
    ];
}

// GET categories — as que se podem usar, com o nome na língua da conta
function api_categories(): array {
    return ['categories' => array_map(fn($c) => ['category' => $c, 'label' => t($c)], tx_categories())];
}

// GET cards — limit_cents e available_cents são null num cartão sem limite (ex.: débito)
function api_cards(PDO $pdo, int $uid, array $banks): array {
    return ['cards' => array_map(function (array $c) use ($banks): array {
        $limit = (float) $c['limit_amount'] > 0 ? tx_cents($c['limit_amount']) : null;
        $used  = tx_cents($c['balance']);
        $bank  = $c['bank'] ? ($banks[$c['bank']] ?? null) : null;
        return ['id' => (int) $c['id'], 'name' => $c['name'], 'active' => (bool) $c['active'],
                'color' => $c['color'], 'bank' => $bank ? ['key' => $c['bank'], 'name' => $bank['name'], 'color' => $bank['bg'] ?: null] : null,
                'limit_cents' => $limit, 'used_cents' => $used, 'available_cents' => $limit === null ? null : $limit - $used,   // negativo: passou o limite
                'spent_cents' => tx_cents($c['total_spent']), 'transactions' => (int) $c['transaction_count']];
    }, cards_with_totals($pdo, $uid))];
}

// GET budgets — os ativos primeiro; state: ok, warn, over ou paused
function api_budgets(PDO $pdo, int $uid): array {
    $today = db_today($pdo);
    return ['budgets' => array_map(fn($b) => api_budget($b, $today), budgets_with_spent($pdo, $uid))];
}

// GET reminders — status: overdue, upcoming, future, paid ou inactive
function api_reminders(PDO $pdo, int $uid): array {
    $all = reminders_with_status($pdo, $uid);
    return ['due_this_month_cents' => tx_cents(reminders_due_this_month($all, db_today($pdo))),
            'paid_this_month_cents' => tx_cents(reminders_paid_this_month($pdo, $uid)),
            'reminders' => array_map('api_reminder', $all)];
}

// GET savings — total, metas e os últimos movimentos (valor negativo = tirou)
function api_savings(PDO $pdo, int $uid): array {
    $today  = db_today($pdo);
    $byGoal = savings_by_goal($pdo, $uid);
    $st = $pdo->prepare('SELECT id, name, target_amount, target_date, created_at FROM future_goals WHERE user_id = :u ORDER BY target_date, id');
    $st->execute([':u' => $uid]);
    $goals = array_map(fn($g) => [
        'id' => (int) $g['id'], 'name' => $g['name'], 'target_cents' => tx_cents($g['target_amount']),
        'saved_cents' => tx_cents($byGoal[(int) $g['id']] ?? 0), 'target_date' => $g['target_date'],
        'expected_cents' => tx_cents(goal_expected_today($g, $today)),          // onde devia ir hoje para chegar a tempo
    ], $st->fetchAll());
    $st = $pdo->prepare('SELECT s.id, s.amount, s.note, s.saved_on, s.goal_id, g.name AS goal_name FROM savings s LEFT JOIN future_goals g ON g.id = s.goal_id
                         WHERE s.user_id = :u ORDER BY s.saved_on DESC, s.id DESC LIMIT ' . API_SAVINGS_MOVE);
    $st->execute([':u' => $uid]);
    $moves = array_map(fn($m) => ['id' => (int) $m['id'], 'amount_cents' => tx_cents($m['amount']), 'note' => $m['note'], 'date' => $m['saved_on'],
                                  'goal' => $m['goal_id'] ? ['id' => (int) $m['goal_id'], 'name' => $m['goal_name']] : null], $st->fetchAll());
    return ['total_cents' => tx_cents(array_sum($byGoal)), 'without_goal_cents' => tx_cents($byGoal[0] ?? 0),
            'goals' => $goals, 'recent_moves' => $moves];
}
