<?php
// site/helpers/retention.php — os prazos da política de privacidade (site/privacidade.php), para todas as contas.
// Corre uma vez por dia, no fim do cron/send_reminders.php.
//
// Algumas páginas também limpam os dados da própria conta quando são abertas. Só isso não chegava: os dados de
// quem deixou de usar a Finora ficavam guardados para sempre.
// Testes: tests/retention_test.php

require_once __DIR__ . '/api_tokens.php';
require_once __DIR__ . '/notifications.php';

// Apaga o que já passou do prazo. Devolve quantas linhas saíram de cada tabela.
function purge_expired(PDO $pdo): array {
    $rules = [   // tabela => condição (só constantes do código, nada vem de um pedido)
        'api_tokens'    => 'expires_at < NOW() OR last_used_at < NOW() - INTERVAL ' . API_TOKEN_IDLE . ' DAY',
        'api_codes'     => 'expires_at < NOW() - INTERVAL 1 DAY',
        'api_requests'  => 'created_at < NOW() - INTERVAL ' . API_KEY_DAYS . ' DAY',
        'auth_throttle' => 'created_at < NOW() - INTERVAL 1 DAY',
        'ai_requests'   => 'created_at < NOW() - INTERVAL 1 DAY',
        'notifications' => 'is_read = 1 AND created_at < NOW() - INTERVAL ' . NOTIF_KEEP_DAYS . ' DAY',
    ];
    $deleted = [];
    foreach ($rules as $table => $where) $deleted[$table] = (int) $pdo->exec("DELETE FROM $table WHERE $where");
    return $deleted;
}
