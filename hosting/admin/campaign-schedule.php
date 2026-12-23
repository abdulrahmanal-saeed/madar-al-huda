<?php
declare(strict_types=1);

/*
 * M5-04 (REQ-009): when a season or a campaign shows. The same rules as apps/mobile/lib/core/config/campaign_schedule.dart: the device
 * decides, at its own midnight, from the civil Hijri calendar the app already uses — no connection, no location, no server clock.
 * hosting/tests/campaign_schedule_test.php writes the cases that the Dart test reads, so the two cannot drift apart.
 *
 * A window is one of (both days included):
 *   ['type' => 'hijri', 'from' => '09-01', 'to' => '09-30', 'year' => null]     every year, or one Hijri year; may cross the new year
 *   ['type' => 'dates', 'from' => '2027-02-08', 'to' => '2027-03-09']           days of the device's own calendar
 */

function campaignWindow(mixed $w): array
{
    if (!is_array($w)) throw new InvalidArgumentException('Unknown campaign window.');
    [$from, $to] = [$w['from'] ?? null, $w['to'] ?? null];
    if (($w['type'] ?? null) === 'hijri') {
        $year = $w['year'] ?? null;
        foreach ([$from, $to] as $d) if (!is_string($d) || preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|30)$/D', $d) !== 1) throw new InvalidArgumentException('Unknown Hijri day.');
        if ($year !== null && (!is_int($year) || $year < 1400 || $year > 1600)) throw new InvalidArgumentException('Unknown Hijri year.');
        return ['type' => 'hijri', 'from' => $from, 'to' => $to, 'year' => $year];
    }
    if (($w['type'] ?? null) !== 'dates') throw new InvalidArgumentException('Unknown campaign window.');
    foreach ([$from, $to] as $d) if (!is_string($d) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) throw new InvalidArgumentException('Unknown day.');
    if ($to < $from) throw new InvalidArgumentException('The window ends before it starts.');
    return ['type' => 'dates', 'from' => $from, 'to' => $to];
}

/** Is [$window] open on [$day] (Y-m-d, the device's own date)? [$hijri] is the calendar of the device: the app's own unless another is named. */
function campaignOpen(array $window, string $day, string $hijri = 'defaultsHijri'): bool
{
    if ($window['type'] === 'dates') return $window['from'] <= $day && $day <= $window['to'];
    $h = $hijri($day);
    if ($h === null) return false;
    $at = sprintf('%02d-%02d', $h['month'], $h['day']);
    $crosses = $window['to'] < $window['from'];
    $open = $crosses ? $at >= $window['from'] || $at <= $window['to'] : $window['from'] <= $at && $at <= $window['to'];
    // One year means the year the window starts in.
    return $open && ($window['year'] === null || $window['year'] === $h['year'] - ($crosses && $at <= $window['to'] ? 1 : 0));
}

/** The campaign that shows on [$day]: the highest priority among the open ones, or null for the ordinary design. @param list<array{id: string, priority: int, window: array}> $campaigns */
function campaignOn(array $campaigns, string $day): ?string
{
    $best = null;
    foreach ($campaigns as $c) {
        if (!campaignOpen($c['window'], $day)) continue;
        // Equal priorities are refused before approval; if one ever arrives, every device still picks the same campaign.
        if ($best === null || [-$c['priority'], $c['id']] < [-$best['priority'], $best['id']]) $best = $c;
    }
    return $best['id'] ?? null;
}

/** The first day, within [$days] of [$from], on which two campaigns of equal priority are both open; null when there is none. */
function campaignClash(array $a, array $b, string $from, int $days = 1100): ?string
{
    if ($a['priority'] !== $b['priority']) return null;
    for ($i = 0; $i < $days; $i++) if (campaignOpen($a['window'], $day = defaultsAddDays($from, $i)) && campaignOpen($b['window'], $day)) return $day;
    return null;
}

/** The seasons the installed app already has (brand_season.dart). */
function campaignBuiltInSeasons(): array
{
    return [['id' => 'ramadan', 'priority' => 10, 'window' => ['type' => 'hijri', 'from' => '09-01', 'to' => '09-30', 'year' => null]],
        ['id' => 'eid', 'priority' => 10, 'window' => ['type' => 'hijri', 'from' => '10-01', 'to' => '10-01', 'year' => null]]];
}
