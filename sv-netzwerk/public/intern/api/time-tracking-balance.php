<?php
declare(strict_types=1);

function ttBalanceLocalTime(string $utc): DateTimeImmutable
{
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Berlin'));
}

function ttBalanceCutoff(?string $savedAt, array $setting): ?string
{
    if (!$savedAt && (int)($setting['balance_target_year'] ?? 0) === 2026) {
        return '2026-10-30 22:59:59';
    }

    $reference = $savedAt ?: ($setting['updated_at'] ?? null);
    if (!$reference) return null;
    $local = ttBalanceLocalTime($reference);
    // Keep dated opening balances. Legacy undated inputs used the time of saving.
    if ($savedAt && $local->format('H:i:s') === '23:59:59') {
        return $savedAt;
    }

    return $local->setTime(0, 0)->modify('-1 second')
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function ttWorkedLessPlanned(array $entry): int
{
    if ($entry['planned_minutes'] === null) return 0;
    return (int)$entry['worked_minutes'] - (int)$entry['planned_minutes'];
}

function ttEffectiveBalance(array $entry): int
{
    if ($entry['source'] !== 'timemoto_import') return (int)($entry['balance_minutes'] ?? 0);
    if ((int)$entry['planned_minutes'] <= 0) return 0;
    return ttWorkedLessPlanned($entry);
}

function ttDailyBalanceIncrement(array $entry, array &$plannedByDay): int
{
    $balance = ttEffectiveBalance($entry);
    $planned = (int)$entry['planned_minutes'];
    if ($planned <= 0) return $balance;

    $day = ttBalanceLocalTime((string)$entry['started_at'])->format('Y-m-d');
    $previous = $plannedByDay[$day] ?? 0;
    $plannedByDay[$day] = max($previous, $planned);
    return $balance + min($previous, $planned);
}
