<?php
/**
 * CRON: lembretes de pagamento por EMAIL. Corre todos os dias às 08:00 (ver docs/DEPLOY_AZURE.md).
 *
 * Só envia emails, para os lembretes com o método "Email" ou "Ambos". O aviso no sino
 * (método "Notificação" ou "Ambos") é criado pelo helpers/notifications.php, uma vez por pagamento:
 * antes este script também o criava, todos os dias, e o mesmo pagamento aparecia repetido no sino.
 *
 * No fim apaga os dados que já passaram do prazo da política de privacidade (helpers/retention.php).
 * O registo não tem nomes nem emails, só o número do lembrete: este ficheiro não é apagado com a conta.
 *
 * Para testar no computador:  php cron/send_reminders.php
 */

// Só pode correr pela linha de comandos (cron), nunca por um pedido web
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// ===== CONFIGURAÇÃO =====
define('ROOT_PATH', __DIR__ . '/..');
require_once ROOT_PATH . '/vendor/autoload.php';
require_once ROOT_PATH . '/config/db.php';
require_once ROOT_PATH . '/config/EmailService.php';

// Log file para debug
$logFile = __DIR__ . '/send_reminders.log';

function writeLog($message) {
    global $logFile;
    $timestamp = date('Y-m-d H:i:s');
    $logMessage = "[$timestamp] $message\n";
    file_put_contents($logFile, $logMessage, FILE_APPEND);
    echo $logMessage; // Também imprimir no terminal
}

try {
    writeLog('=== CRON JOB INICIADO ===');
    
    $emailService = new EmailService();
    $remindersEnviados = 0;
    $erros = 0;
    
    // ===== PASSO 1: Buscar lembretes para enviar =====
    $query = $pdo->prepare('
        SELECT 
            pr.id,
            pr.user_id,
            pr.name,
            pr.amount,
            pr.category,
            pr.due_date,
            pr.notify_days_before,
            pr.notify_method,
            pr.last_notification_sent,
            c.name as card_name,
            u.email,
            u.username,
            s.currency,
            s.language,
            DATEDIFF(pr.due_date, CURDATE()) as days_until
        FROM payment_reminders pr
        JOIN users u ON u.id = pr.user_id
        LEFT JOIN user_settings s ON s.user_id = pr.user_id
        LEFT JOIN cards c ON c.id = pr.card_id
        WHERE pr.active = 1
        AND COALESCE(pr.paid, 0) = 0
        AND pr.notify_method IN (\'email\', \'both\')
        AND pr.due_date >= CURDATE()
        AND DATEDIFF(pr.due_date, CURDATE()) <= pr.notify_days_before
        AND (pr.last_notification_sent IS NULL 
             OR DATE(pr.last_notification_sent) < CURDATE())
        ORDER BY pr.due_date ASC
    ');
    
    $query->execute();
    $reminders = $query->fetchAll();
    
    writeLog("Total de lembretes a enviar: " . count($reminders));
    
    // ===== PASSO 2: Enviar notificações para cada lembrete =====
    foreach ($reminders as $reminder) {
        try {
            $daysUntil = (int)$reminder['days_until'];
            // Email e notificação na língua de cada utilizador (o cron corre sem sessão)
            set_lang($reminder['language'] ?? null);
            
            // Dados para o template
            $reminderData = [
                'name' => $reminder['name'],
                'amount' => $reminder['amount'],
                'currency' => valid_currency($reminder['currency']),
                'category' => $reminder['category'] ?? 'Sem categoria',
                'due_date' => date('d/m/Y', strtotime($reminder['due_date'])),
                'days_until' => $daysUntil,
                'card_name' => $reminder['card_name'] ?? null
            ];
            
            $enviado = false;
            
            // O SELECT só traz lembretes com email ("Email" ou "Ambos")
            try {
                $enviado = $emailService->sendPaymentReminder($reminder['email'], $reminder['username'], $reminderData);
                if ($enviado) {
                    writeLog("Email enviado: lembrete {$reminder['id']} (vence em {$daysUntil} dias)");
                }
            } catch (Exception $e) {
                writeLog("Erro ao enviar o email do lembrete {$reminder['id']}: " . $e->getMessage());
            }

            if ($enviado) {
                // Atualizar last_notification_sent
                $updateQuery = $pdo->prepare('
                    UPDATE payment_reminders 
                    SET last_notification_sent = NOW() 
                    WHERE id = ?
                ');
                $updateQuery->execute([$reminder['id']]);
                
                $remindersEnviados++;
            } else {
                $erros++;
                writeLog("ERRO: o email do lembrete {$reminder['id']} não foi enviado");
            }
        } catch (Exception $e) {
            $erros++;
            writeLog("EXCEÇÃO ao processar lembrete {$reminder['id']}: " . $e->getMessage());
        }
    }
    
    // ===== PASSO 3: Apagar o que já passou do prazo =====
    try {
        require_once ROOT_PATH . '/site/helpers/retention.php';
        $apagados = array_filter(purge_expired($pdo));
        writeLog('Dados fora do prazo apagados: ' . ($apagados ? json_encode($apagados) : 'nenhum'));
    } catch (Throwable $e) {
        $erros++;
        writeLog('ERRO ao apagar dados fora do prazo: ' . $e->getMessage());
    }

    writeLog("=== CRON JOB FINALIZADO ===");
    writeLog("Lembretes enviados: {$remindersEnviados}");
    writeLog("Erros: {$erros}");
    writeLog('');
    // Código de saída para o cron/heartbeat.sh: com algum erro, o healthchecks.io avisa o Diogo
    exit($erros > 0 ? 1 : 0);

} catch (Throwable $e) {
    writeLog("✗ ERRO CRÍTICO: " . $e->getMessage());
    exit(1);   // die("…") saía com código 0, como se tivesse corrido bem
}
?>
