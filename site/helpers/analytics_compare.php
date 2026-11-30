<?php
// site/helpers/analytics_compare.php — que meses entram na comparação entre dois anos (página Análise).
//
// Uma comparação justa só usa meses que existem nos dois anos:
//   - num ano que ainda está a decorrer, só os meses que já começaram;
//   - só a partir do primeiro mês com gastos em CADA um dos anos. Quem começou a usar a Finora em
//     outubro de 2025 não tem janeiro a setembro de 2025 a zero: simplesmente não os registou.
//     Antes, 11 meses de 2026 eram comparados com 2 meses de 2025 e a página dizia "+396 %".

// Último mês de um ano que já começou (12 num ano passado, 0 num ano futuro)
function an_last_month(int $year, int $todayYear, int $todayMonth): int {
    if ($year < $todayYear) return 12;
    if ($year > $todayYear) return 0;
    return $todayMonth;
}

/**
 * Janela de meses a comparar: ['from' => mês, 'to' => mês] ou null se não houver meses em comum.
 * $cur e $prev: totais por mês (chaves 1 a 12). $lastMonth: o último mês que os dois anos já tiveram.
 */
function an_compare_window(array $cur, array $prev, int $lastMonth): ?array {
    $first = function (array $totals) use ($lastMonth): ?int {
        for ($m = 1; $m <= $lastMonth; $m++) if (($totals[$m] ?? 0) > 0) return $m;
        return null;
    };
    $a = $first($cur); $b = $first($prev);
    if ($a === null || $b === null) return null;
    return ['from' => max($a, $b), 'to' => $lastMonth];
}

// Soma dos meses da janela
function an_window_sum(array $totals, array $win): float {
    $sum = 0.0;
    for ($m = $win['from']; $m <= $win['to']; $m++) $sum += (float) ($totals[$m] ?? 0);
    return $sum;
}
