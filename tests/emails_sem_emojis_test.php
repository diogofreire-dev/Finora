<?php
// tests/emails_sem_emojis_test.php — os emails da Finora não levam emojis.
// Gera o HTML de cada email em PT e EN (sem enviar nada) e procura emojis.
// Uso: php tests/emails_sem_emojis_test.php   (sai com código 1 se algum email tiver um emoji)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../site/helpers/i18n.php';
require_once __DIR__ . '/../site/helpers/format.php';
require_once __DIR__ . '/../config/EmailService.php';

$svc  = (new ReflectionClass('EmailService'))->newInstanceWithoutConstructor();   // sem chave nem envio
(new ReflectionProperty('EmailService', 'baseUrl'))->setValue($svc, 'https://finora.example/site');
$pay  = ['name' => 'Renda', 'amount' => 650, 'currency' => 'EUR', 'due_date' => '01/12/2026', 'category' => 'Casa'];
$bud  = ['name' => 'Alimentação', 'amount_spent' => 420, 'limit' => 500, 'currency' => 'EUR'];
$emails = [
    'verificação'          => ['tplVerification', ['Marta', '483920']],
    'boas-vindas'          => ['tplWelcome', ['Marta']],
    'recuperar'            => ['tplPasswordReset', ['Marta', 'https://finora.example/r']],
    'lembrete (3 dias)'    => ['tplPaymentReminder', ['Marta', $pay + ['days_until' => 3]]],
    'lembrete (hoje)'      => ['tplPaymentReminder', ['Marta', $pay + ['days_until' => 0]]],
    'lembrete (atraso)'    => ['tplPaymentReminder', ['Marta', $pay + ['days_until' => -2]]],
    'orçamento (80 %)'     => ['tplBudgetAlert', ['Marta', $bud + ['percentage' => 84]]],
    'orçamento (excedido)' => ['tplBudgetAlert', ['Marta', $bud + ['percentage' => 112]]],
    'mudar email'          => ['tplEmailChange', ['Marta', 'novo@finora.example', 'https://finora.example/c']],
    'palavra-passe'        => ['tplPasswordChanged', ['Marta']],
    'mudança de email pedida' => ['tplEmailChangeNotice', ['Marta', 'novo@finora.example', false]],
    'mudança de email feita'  => ['tplEmailChangeNotice', ['Marta', 'novo@finora.example', true]],
    'telemóvel ligado'     => ['tplDeviceLinked', ['Marta', 'Pixel 8 da Marta']],
    'Google ligado'        => ['tplGoogleLink', ['Marta', 'marta@gmail.example']],
    'Google desligado'     => ['tplGoogleLink', ['Marta', null]],
    'conta apagada'        => ['tplAccountDeleted', ['Marta']],
];
// Pictogramas, símbolos e setas com desenho de emoji, e o seletor que transforma um carácter em emoji (FE0F)
$emoji = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2300}-\x{23FF}\x{FE0F}]/u';

$fail = 0;
foreach (['pt', 'en'] as $lang) {
    set_lang($lang);
    foreach ($emails as $name => [$method, $args]) {
        $html = (new ReflectionMethod('EmailService', $method))->invokeArgs($svc, $args);
        $ok   = !preg_match_all($emoji, $html, $m);
        echo ($ok ? '✓ ' : '✗ ') . "$lang $name" . ($ok ? '' : ': ' . implode(' ', array_unique($m[0]))) . "\n";
        if (!$ok) $fail = 1;
    }
}
echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
