<?php
declare(strict_types=1);

// The dashboard's Hijri calendar: the same Umm al-Qura table as the app, checked against ICU's own month starts.

require __DIR__ . '/../admin/hijri-calendar.php';

$checks = 0;
function hc(bool $ok, string $what): void
{
    global $checks;
    $checks++;
    if (!$ok) { fwrite(STDERR, "FAIL: $what\n"); exit(1); }
}

$months = json_decode((string) file_get_contents(__DIR__ . '/fixtures/umm-al-qura-months.json'), true, 8, JSON_THROW_ON_ERROR)['months'];
hc(count($months) > 190, 'the fixture covers the years');
foreach ($months as $i => [$start, $year, $month]) {
    hc(hijriOf($start) === ['year' => $year, 'month' => $month, 'day' => 1], "$start begins $year-$month");
    hc(hijriToCivil($year, $month, 1) === $start, "$year-$month begins on $start");
    if (!isset($months[$i + 1])) continue;
    $length = hijriDaysBetween($start, $months[$i + 1][0]);
    hc((hijriToCivil($year, $month, 30) !== null) === ($length === 30), "$year-$month has $length days");
}
hc(hijriOf('2026-12-22') === ['year' => 1448, 'month' => 7, 'day' => 13], '22 December 2026 is 13 Rajab 1448');
hc(hijriOf('0600-01-01') === null && hijriToCivil(1448, 13, 1) === null, 'no date outside the calendar');
hc(hijriToCivil(1200, 1, 1) !== null && hijriToCivil(1700, 9, 1) !== null, 'the tabular calendar answers outside the table');
hc(hijriTabular('2027-03-09') === ['year' => 1448, 'month' => 9, 'day' => 30] && hijriOf('2027-03-09') === ['year' => 1448, 'month' => 10, 'day' => 1], 'builds up to 7 count one more day of Ramadan 1448');

// Both copies of the table are the same characters.
$dart = (string) file_get_contents(__DIR__ . '/../../apps/mobile/lib/core/localization/civil_hijri_date.dart');
preg_match('/const _ummAlQura =(.*?);/s', $dart, $m);
hc(preg_replace('/[^0-9a-f]/', '', $m[1] ?? '') === HIJRI_UMM_AL_QURA && strlen(HIJRI_UMM_AL_QURA) === 903, 'the app and the dashboard hold the same table');

echo "hijri_calendar_test: $checks checks passed\n";
