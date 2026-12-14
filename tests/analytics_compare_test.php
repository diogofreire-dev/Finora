<?php
// tests/analytics_compare_test.php — que meses entram na comparação entre dois anos (página Análise).
// Uso: php tests/analytics_compare_test.php   (sai com código 1 se algum caso falhar)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }   // só na linha de comandos, nunca pelo browser
require_once __DIR__ . '/../site/helpers/analytics_compare.php';

// Totais por mês a partir de [mês => valor]
$y = fn(array $m) => array_replace(array_fill(1, 12, 0), $m);
$full = $y(array_fill_keys(range(1, 12), 100));

$fail = 0;
$check = function (string $name, $got, $want) use (&$fail) {
    $ok = $got === $want;
    echo ($ok ? '✓ ' : '✗ ') . $name . ($ok ? '' : ' — veio ' . json_encode($got) . ', esperava ' . json_encode($want)) . "\n";
    if (!$ok) $fail = 1;
};

// an_last_month: hoje é novembro de 2026
$check('ano passado: 12 meses',  an_last_month(2025, 2026, 11), 12);
$check('ano atual: até novembro', an_last_month(2026, 2026, 11), 11);
$check('ano futuro: nenhum',      an_last_month(2027, 2026, 11), 0);

// an_compare_window
$check('dois anos completos',              an_compare_window($full, $full, 12), ['from' => 1, 'to' => 12]);
$check('ano atual até novembro',           an_compare_window($full, $full, 11), ['from' => 1, 'to' => 11]);
$check('ano anterior só desde outubro (a demo)', an_compare_window($full, $y([10 => 300, 11 => 280, 12 => 310]), 11), ['from' => 10, 'to' => 11]);
$check('ano atual só desde março',          an_compare_window($y([3 => 50, 4 => 60]), $full, 4), ['from' => 3, 'to' => 4]);
$check('ano anterior sem gastos',           an_compare_window($full, $y([]), 11), null);
$check('ano anterior só depois do corte',   an_compare_window($full, $y([12 => 300]), 11), null);
$check('ano futuro (corte 0)',              an_compare_window($full, $full, 0), null);
$check('um mês vazio a meio não corta',     an_compare_window($full, $y([1 => 10, 3 => 10]), 12), ['from' => 1, 'to' => 12]);

// an_window_sum
$check('soma de outubro a novembro', an_window_sum($y([9 => 1, 10 => 300, 11 => 280.5, 12 => 9]), ['from' => 10, 'to' => 11]), 580.5);

echo $fail ? "Falhou.\n" : "Tudo certo.\n";
exit($fail);
