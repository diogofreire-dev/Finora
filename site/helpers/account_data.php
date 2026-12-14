<?php
// site/helpers/account_data.php — leituras da conta usadas pelas páginas do site E pela API da app.
//
// Estão aqui para o site e a app mostrarem sempre os mesmos números: uma regra (ex.: o que conta para um
// orçamento semanal) muda num só sítio. Só lê; quem grava transações é o helpers/transactions.php.
//
// $uid é sempre a conta de quem pede, e todas as consultas o usam.
// "Hoje" vem da base de dados (db_today): o PHP do servidor pode estar noutro fuso horário e, perto da
// meia-noite, o mesmo ecrã misturava dois dias.
// As ordens acabam no id: duas linhas criadas no mesmo segundo saem sempre pela mesma ordem.
// Testes: tests/api_read_test.php

function db_today(PDO $pdo): string {
    return (string) $pdo->query('SELECT CURDATE()')->fetchColumn();
}

// ── Mês em curso (painel) ────────────────────────────────────────────────────

// Gasto por dia, entre $from (inclusive) e $to (exclusive): [dia do mês => total]
function daily_totals(PDO $pdo, int $uid, string $from, string $to): array {
    $s = $pdo->prepare('SELECT DAY(transaction_date) d, SUM(amount) t FROM transactions
                        WHERE user_id = :uid AND transaction_date >= :f AND transaction_date < :t GROUP BY d');
    $s->execute([':uid' => $uid, ':f' => $from, ':t' => $to]);
    return array_column($s->fetchAll(), 't', 'd');
}

// Gasto acumulado do dia 1 até $days: [1 => …, 2 => …]
function cumulative_totals(array $daily, int $days): array {
    $out = []; $sum = 0;
    for ($d = 1; $d <= $days; $d++) { $sum += (float) ($daily[$d] ?? 0); $out[$d] = $sum; }
    return $out;
}

/**
 * O mês em curso e o anterior, dia a dia, e quanto já tinha sido gasto no mesmo ponto do mês anterior.
 * 'current' vai até hoje; 'previous' é o mês anterior inteiro.
 */
function month_progress(PDO $pdo, int $uid, string $today): array {
    $now   = new DateTimeImmutable($today);
    $start = $now->modify('first day of this month');
    $prev  = $start->modify('-1 month');
    $day   = (int) $now->format('j');
    $prevDays = (int) $prev->format('t');
    $current  = cumulative_totals(daily_totals($pdo, $uid, $start->format('Y-m-d'), $start->modify('+1 month')->format('Y-m-d')), $day);
    $previous = cumulative_totals(daily_totals($pdo, $uid, $prev->format('Y-m-d'), $start->format('Y-m-d')), $prevDays);
    return [
        'day' => $day, 'days' => (int) $now->format('t'), 'month' => $start->format('Y-m'), 'previous_month' => $prev->format('Y-m'),
        'current' => $current, 'previous' => $previous,
        'spent' => $current[$day] ?? 0, 'previous_to_date' => $previous[min($day, $prevDays)] ?? 0,
    ];
}

// Gasto deste mês por categoria, da maior para a menor
function month_categories(PDO $pdo, int $uid): array {
    $st = $pdo->prepare("SELECT COALESCE(category,'Sem Categoria') as category, SUM(amount) as total, COUNT(*) as count FROM transactions
                         WHERE user_id=:uid AND transaction_date>=DATE_FORMAT(CURDATE(),'%Y-%m-01') GROUP BY category ORDER BY total DESC");
    $st->execute([':uid' => $uid]);
    return $st->fetchAll();
}

function recent_transactions(PDO $pdo, int $uid, int $limit): array {
    $st = $pdo->prepare("SELECT t.*, c.name AS card_name FROM transactions t LEFT JOIN cards c ON c.id=t.card_id
                         WHERE t.user_id=:uid ORDER BY t.transaction_date DESC, t.created_at DESC, t.id DESC LIMIT $limit");
    $st->execute([':uid' => $uid]);
    return $st->fetchAll();
}

// ── Transações de um mês, com filtros ────────────────────────────────────────

// Condição comum à lista e ao total. Só cartões ativos ou sem cartão, como a página Transações.
function tx_month_where(int $uid, string $month, array $filters): array {
    $first  = new DateTimeImmutable($month . '-01');
    $sql    = ' FROM transactions t LEFT JOIN cards c ON c.id = t.card_id
                WHERE t.user_id = :uid AND (t.card_id IS NULL OR c.active = 1)
                  AND t.transaction_date >= :from AND t.transaction_date < :to';
    $params = [':uid' => $uid, ':from' => $first->format('Y-m-d'), ':to' => $first->modify('+1 month')->format('Y-m-d')];
    if (($filters['category'] ?? '') !== '') { $sql .= ' AND t.category = :cat'; $params[':cat'] = $filters['category']; }
    if (!empty($filters['card_id']))         { $sql .= ' AND t.card_id = :cid';  $params[':cid'] = (int) $filters['card_id']; }
    if (($filters['q'] ?? '') !== '') {
        // Escapar % e _ para a pesquisa ser literal
        $sql .= ' AND t.description LIKE :q';
        $params[':q'] = '%' . addcslashes($filters['q'], '%_\\') . '%';
    }
    return [$sql, $params];
}

/**
 * Transações do mês 'AAAA-MM', da mais recente para a mais antiga.
 * $after: [data, id] da última já vista. Continua a partir daí em vez de saltar N linhas, para uma
 * transação registada entretanto não repetir nem esconder nenhuma.
 */
function tx_month(PDO $pdo, int $uid, string $month, array $filters, int $limit, ?array $after = null): array {
    [$sql, $params] = tx_month_where($uid, $month, $filters);
    if ($after) {
        $sql .= ' AND (t.transaction_date < :ad OR (t.transaction_date = :ad2 AND t.id < :ai))';
        $params += [':ad' => $after[0], ':ad2' => $after[0], ':ai' => $after[1]];
    }
    $st = $pdo->prepare("SELECT t.*, c.name AS card_name $sql ORDER BY t.transaction_date DESC, t.id DESC LIMIT $limit");
    $st->execute($params);
    return $st->fetchAll();
}

// Quantas são e quanto somam todas as que passam nos filtros, não só as da página
function tx_month_totals(PDO $pdo, int $uid, string $month, array $filters): array {
    [$sql, $params] = tx_month_where($uid, $month, $filters);
    $st = $pdo->prepare("SELECT COUNT(*) AS count, COALESCE(SUM(t.amount), 0) AS total $sql");
    $st->execute($params);
    return $st->fetch();
}

// ── Cartões ──────────────────────────────────────────────────────────────────

// Os ativos primeiro. balance é o que está em uso; total_spent é tudo o que já passou pelo cartão.
function cards_with_totals(PDO $pdo, int $uid): array {
    $st = $pdo->prepare('SELECT c.id, c.name, c.color, c.bank, c.limit_amount, c.balance, c.active, c.created_at,
                                COALESCE(SUM(t.amount), 0) as total_spent, COUNT(t.id) as transaction_count
                         FROM cards c LEFT JOIN transactions t ON t.card_id = c.id
                         WHERE c.user_id = :uid GROUP BY c.id ORDER BY c.active DESC, c.created_at DESC, c.id DESC');
    $st->execute([':uid' => $uid]);
    return $st->fetchAll();
}

// ── Orçamentos ───────────────────────────────────────────────────────────────

// Cada orçamento com o gasto do período em curso: este mês, desde segunda-feira, ou este ano
function budgets_with_spent(PDO $pdo, int $uid): array {
    $st = $pdo->prepare("SELECT b.*, c.name as card_name,
            COALESCE(SUM(CASE WHEN b.period='monthly' AND t.transaction_date>=DATE_FORMAT(CURDATE(),'%Y-%m-01') AND t.transaction_date<=LAST_DAY(CURDATE()) THEN t.amount
                              WHEN b.period='weekly' AND t.transaction_date>=DATE_SUB(CURDATE(),INTERVAL WEEKDAY(CURDATE()) DAY) AND t.transaction_date<=CURDATE() THEN t.amount
                              WHEN b.period='yearly' AND YEAR(t.transaction_date)=YEAR(CURDATE()) THEN t.amount ELSE 0 END),0) as current_spent
        FROM budgets b LEFT JOIN cards c ON c.id=b.card_id
             LEFT JOIN transactions t ON t.user_id=b.user_id AND (b.category IS NULL OR t.category=b.category) AND (b.card_id IS NULL OR t.card_id=b.card_id)
        WHERE b.user_id=:uid GROUP BY b.id ORDER BY b.active DESC, b.created_at DESC, b.id DESC");
    $st->execute([':uid' => $uid]);
    return $st->fetchAll();
}

// Que parte do período já passou (0 a 1) e quantos dias faltam, a contar com hoje
function period_elapsed(string $period, string $today): array {
    $d = new DateTimeImmutable($today);
    [$day, $days] = match ($period) {
        'weekly' => [(int) $d->format('N'), 7],                                       // 1 (segunda) … 7 (domingo)
        'yearly' => [(int) $d->format('z') + 1, $d->format('L') === '1' ? 366 : 365],
        default  => [(int) $d->format('j'), (int) $d->format('t')],
    };
    return ['done' => $day / $days, 'left' => $days - $day + 1];
}

/**
 * Junta a um orçamento: pct (gasto), left (o que sobra, negativo se passou), elapsed (tempo), e
 * ahead: a gastar mais depressa do que o tempo passa; state: ok, warn (80% ou ahead) ou over.
 */
function budget_status(array $b, string $today): array {
    $b['pct']     = $b['amount'] > 0 ? $b['current_spent'] / $b['amount'] * 100 : 0;
    $b['left']    = $b['amount'] - $b['current_spent'];
    $b['elapsed'] = period_elapsed($b['period'], $today);
    $b['ahead']   = $b['pct'] > $b['elapsed']['done'] * 100 + 5;
    $b['state']   = $b['left'] < 0 ? 'over' : (($b['pct'] >= 80 || $b['ahead']) ? 'warn' : 'ok');
    return $b;
}

// ── Lembretes ────────────────────────────────────────────────────────────────

/**
 * status: overdue, upcoming (até 7 dias), future, paid (único, já pago) ou inactive. Por pagar primeiro.
 * Um lembrete único já pago continua com active = 1: quem só olhar para active mostra-o como em atraso.
 */
function reminders_with_status(PDO $pdo, int $uid): array {
    $st = $pdo->prepare("
        SELECT r.*, c.name as card_name, DATEDIFF(r.due_date, CURDATE()) as days_until,
               CASE WHEN r.paid = 1 THEN 'paid'
                    WHEN r.active = 0 THEN 'inactive'
                    WHEN r.due_date < CURDATE() THEN 'overdue'
                    WHEN r.due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) THEN 'upcoming'
                    ELSE 'future' END as status
        FROM payment_reminders r LEFT JOIN cards c ON c.id = r.card_id
        WHERE r.user_id = :uid
        ORDER BY CASE WHEN r.paid=1 THEN 2 WHEN r.active=0 THEN 3 ELSE 1 END, r.due_date, r.id");
    $st->execute([':uid' => $uid]);
    return $st->fetchAll();
}

// Em atraso ou a vencer nos próximos 7 dias
function reminders_due_soon(array $reminders): array {
    return array_values(array_filter($reminders, fn($r) => in_array($r['status'], ['overdue', 'upcoming'], true)));
}

// Por pagar de hoje até ao fim do mês (os atrasados contam-se à parte)
function reminders_due_this_month(array $reminders, string $today): float {
    $end = (new DateTimeImmutable($today))->format('Y-m-t');
    $sum = 0.0;
    foreach ($reminders as $r) {
        if (in_array($r['status'], ['upcoming', 'future'], true) && $r['due_date'] <= $end) $sum += (float) $r['amount'];
    }
    return $sum;
}

function reminders_paid_this_month(PDO $pdo, int $uid): float {
    $st = $pdo->prepare("SELECT COALESCE(SUM(rh.amount),0) FROM reminder_history rh JOIN payment_reminders r ON r.id = rh.reminder_id
                         WHERE r.user_id = :uid AND rh.paid_date >= DATE_FORMAT(CURDATE(),'%Y-%m-01') AND rh.paid_date <= CURDATE()");
    $st->execute([':uid' => $uid]);
    return (float) $st->fetchColumn();
}
