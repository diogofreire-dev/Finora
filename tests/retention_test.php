<?php
// tests/retention_test.php — os prazos da política de privacidade: o que passou do prazo sai, o resto fica.
// Precisa só da base de dados. Cria uma conta temporária (@finora.test) e apaga-a no fim.
// Corre a limpeza verdadeira, para todas as contas (é o mesmo que o cron faz todos os dias).
// Uso: php tests/retention_test.php   (sai com código 1 se algum caso falhar)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/browser.php';
require_once __DIR__ . '/../site/helpers/retention.php';

$uid  = test_account($pdo, 'ret-' . bin2hex(random_bytes(5)) . '@finora.test', bin2hex(random_bytes(12)));
$mark = str_repeat('0', 64); $subject = hash('sha256', "retention_test $uid");
$rnd  = fn(): string => hash('sha256', random_bytes(16));
$run  = fn(string $sql, array $args = []) => $pdo->prepare($sql)->execute($args);

// Em cada tabela: uma linha que já passou do prazo e outra quase a passar
$token = fn(string $used, string $expires) => $run("INSERT INTO api_tokens (user_id, token_hash, device_name, auth_mark, last_used_at, expires_at)
                                                    VALUES (?, ?, 'Teste', '$mark', NOW() - INTERVAL $used, NOW() + INTERVAL $expires)", [$uid, $rnd()]);
$token('31 DAY', '50 DAY'); $token('1 DAY', '-1 HOUR'); $token('29 DAY', '50 DAY');
foreach (['25 HOUR', '23 HOUR'] as $ago) {
    $run("INSERT INTO api_codes (code_hash, user_id, challenge, device_name, auth_mark, expires_at) VALUES (?, ?, ?, 'Teste', '$mark', NOW() - INTERVAL $ago)", [$rnd(), $uid, str_repeat('a', 43)]);
    $run("INSERT INTO auth_throttle (action, subject, created_at) VALUES ('teste', ?, NOW() - INTERVAL $ago)", [$subject]);
    $run("INSERT INTO ai_requests (user_id, created_at) VALUES (?, NOW() - INTERVAL $ago)", [$uid]);
}
foreach (['31 DAY', '29 DAY'] as $ago) $run("INSERT INTO api_requests (user_id, key_hash, body_hash, created_at) VALUES (?, ?, '$mark', NOW() - INTERVAL $ago)", [$uid, $rnd()]);
foreach ([['181 DAY', 1], ['181 DAY', 0], ['179 DAY', 1]] as $i => [$ago, $read])
    $run("INSERT INTO notifications (user_id, type, title, message, dedupe_key, is_read, created_at) VALUES (?, 'budget', 'Teste', 'Teste', ?, ?, NOW() - INTERVAL $ago)", [$uid, "ret-$i", $read]);

$left = function () use ($pdo, $uid, $subject): array {
    $n = [];
    foreach (['api_tokens', 'api_codes', 'api_requests', 'ai_requests', 'notifications'] as $t) $n[$t] = (int) $pdo->query("SELECT COUNT(*) FROM $t WHERE user_id = $uid")->fetchColumn();
    $st = $pdo->prepare('SELECT COUNT(*) FROM auth_throttle WHERE subject = ?'); $st->execute([$subject]);
    return $n + ['auth_throttle' => (int) $st->fetchColumn()];
};
$before = $left();
check('preparação', $before === ['api_tokens' => 3, 'api_codes' => 2, 'api_requests' => 2, 'ai_requests' => 2, 'notifications' => 3, 'auth_throttle' => 2], json_encode($before));
$deleted = purge_expired($pdo); $after = $left();
foreach (['api_tokens' => 1, 'api_codes' => 1, 'api_requests' => 1, 'ai_requests' => 1, 'notifications' => 2, 'auth_throttle' => 1] as $t => $n)
    check("$t: sai o que passou do prazo, fica o resto", $after[$t] === $n && $deleted[$t] >= $before[$t] - $n, "ficaram {$after[$t]}");
check('uma notificação por ler nunca sai', (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = $uid AND is_read = 0")->fetchColumn() === 1);
check('a conta continua lá', (int) $pdo->query("SELECT COUNT(*) FROM users WHERE id = $uid")->fetchColumn() === 1);
purge_expired($pdo);
check('correr outra vez não apaga mais nada', $left() === $after);

echo "A política diz os mesmos prazos que o código\n";
$policy = (string) file_get_contents(__DIR__ . '/../site/privacidade.php');
foreach ([
    'telemóveis'    => 'ou ' . API_TOKEN_IDLE . ' dias sem uso (' . API_TOKEN_DAYS . ' dias no máximo)',
    'compras'       => 'Identificadores das compras registadas pela app: ' . API_KEY_DAYS . ' dias.',
    'notificações'  => 'Notificações já lidas: ' . intdiv(NOTIF_KEEP_DAYS, 30) . ' meses.',
] as $name => $text) check($name, str_contains($policy, $text), "não encontrei «{$text}»");
$cron = (string) file_get_contents(__DIR__ . '/../cron/send_reminders.php');
check('o trabalho diário chama a limpeza', str_contains($cron, 'purge_expired($pdo)'));
check('o registo dos lembretes não leva nomes nem emails', !preg_match('/writeLog\([^;]*(username|\[\'email\'\]|\[\'name\'\])/', $cron));

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
