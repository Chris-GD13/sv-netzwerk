<?php
declare(strict_types=1);

require_once __DIR__ . '/../public/intern/api/time-tracking-balance.php';

function check(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf('Expected %s, got %s', var_export($expected, true), var_export($actual, true)));
    }
}

function entry(string $start, int $worked, int $planned): array
{
    return ['started_at'=>$start, 'worked_minutes'=>$worked, 'planned_minutes'=>$planned, 'balance_minutes'=>$worked - $planned, 'source'=>'portal'];
}

$days = [];
$first = entry('2026-12-03 05:52:28', 231, 300);
$second = entry('2026-12-03 09:52:36', 47, 300);
check(ttDailyBalanceIncrement($first, $days) + ttDailyBalanceIncrement($second, $days), -22);

$cutoff = ttBalanceCutoff('2026-12-04 08:27:00', []);
check($cutoff, '2026-12-03 22:59:59');
check(ttBalanceCutoff('2026-12-03 22:59:59', []), $cutoff);
check(ttBalanceCutoff(null, ['balance_target_year'=>2026]), '2026-10-30 22:59:59');
check(ttBalanceCutoff('2026-06-05 21:59:59', []), '2026-06-05 21:59:59');

foreach ([271=>-29, 329=>29] as $worked=>$balance) {
    $days = [];
    $entries = [$first, entry('2026-12-04 06:52:00', $worked, 300)];
    $total = 0;
    foreach ($entries as $entry) {
        $increment = ttDailyBalanceIncrement($entry, $days);
        if ($entry['started_at'] > $cutoff) $total += $increment;
    }
    check($total, $balance);
}

$days = [];
check(ttDailyBalanceIncrement(entry('2026-12-04 23:30:00', 60, 300), $days), -240);
check(ttDailyBalanceIncrement(entry('2026-12-05 08:00:00', 90, 300), $days), 90);

echo "time_tracking_balance_test: passed\n";
