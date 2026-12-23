<?php
declare(strict_types=1);
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/defaults-resources.php';
require_once __DIR__ . '/../admin/campaign-schedule.php';

/* M5-04, REQ-009: which campaign shows on a day. The cases file is what the Dart test reads; run with M5_WRITE_CASES=1 after a rule changes. */
function cs(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$h = static fn (string $from, string $to, ?int $year = null): array => campaignWindow(['type' => 'hijri', 'from' => $from, 'to' => $to, 'year' => $year]);
$c = static fn (string $id, int $priority, array $window): array => ['id' => $id, 'priority' => $priority, 'window' => $window];
$sets = [
    'seasons' => [$c('ramadan', 10, $h('09-01', '09-30')), $c('fitr', 10, $h('10-01', '10-03')), $c('hajj', 10, $h('12-01', '12-13')), $c('adha', 20, $h('12-10', '12-13')), $c('arafah', 30, $h('12-09', '12-09'))],
    'one-year' => [$c('ramadan-1448', 10, $h('09-01', '09-30', 1448))],
    'new-year' => [$c('turn', 10, $h('12-25', '01-05', 1448)), $c('days', 5, campaignWindow(['type' => 'dates', 'from' => '2027-06-01', 'to' => '2027-06-12']))],
    'tie' => [$c('b', 10, $h('09-01', '09-30')), $c('a', 10, $h('09-10', '09-12'))],
    'built-in' => campaignBuiltInSeasons(),
];
$days = [];
foreach (['2026-02-10', '2027-01-30', '2027-05-01', '2027-06-01', '2028-01-20'] as $from) for ($i = 0; $i < 45; $i++) $days[] = defaultsAddDays($from, $i);
$cases = ['sets' => $sets, 'days' => array_values(array_unique($days)), 'expected' => []];
foreach ($sets as $name => $set) foreach ($cases['days'] as $day) $cases['expected'][$name][] = campaignOn($set, $day);

$on = static fn (string $set, string $day): ?string => campaignOn($sets[$set], $day);
cs($on('seasons', '2027-02-07') === null && $on('seasons', '2027-02-08') === 'ramadan' && $on('seasons', '2027-03-08') === 'ramadan' && $on('seasons', '2027-03-09') === 'fitr' && $on('seasons', '2027-03-12') === null, 'Ramadan 1448 starts and ends by the calendar of the app, and the ordinary design is back after the feast');
cs($on('seasons', '2027-05-07') === 'hajj' && $on('seasons', '2027-05-15') === 'arafah' && $on('seasons', '2027-05-16') === 'adha' && $on('seasons', '2027-05-20') === null, 'on the days that belong to two campaigns the higher number shows');
cs($on('one-year', '2027-02-08') === 'ramadan-1448' && $on('one-year', '2026-02-20') === null && $on('one-year', '2028-01-30') === null, 'a campaign of one Hijri year does not come back');
$turn = defaultsGregorian(1448, 12, 25);
cs($on('new-year', $turn) === 'turn' && $on('new-year', (string) defaultsGregorian(1449, 1, 5)) === 'turn' && $on('new-year', (string) defaultsGregorian(1448, 1, 3)) !== 'turn' && $on('new-year', (string) defaultsGregorian(1449, 12, 26)) === null, 'a window over the new year belongs to the year it starts in');
cs($on('tie', '2027-02-18') === 'a', 'a tie is never a coin toss');
cs(campaignClash($sets['tie'][0], $sets['tie'][1], '2027-01-01') === '2027-02-17' && campaignClash($sets['seasons'][2], $sets['seasons'][3], '2027-01-01') === null && campaignClash($sets['seasons'][0], $sets['seasons'][1], '2027-01-01') === null, 'only equal numbers on a shared day clash, and the day is named');
foreach ([null, ['type' => 'moon', 'from' => 'a', 'to' => 'b'], ['type' => 'hijri', 'from' => '13-01', 'to' => '01-01'], ['type' => 'hijri', 'from' => '09-31', 'to' => '10-01'], ['type' => 'hijri', 'from' => '09-01', 'to' => '09-30', 'year' => '1448'],
    ['type' => 'dates', 'from' => '2027-02-30', 'to' => '2027-03-01'], ['type' => 'dates', 'from' => '2027-03-02', 'to' => '2027-03-01']] as $bad) {
    try { campaignWindow($bad); } catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('FAILED: accepted ' . json_encode($bad));
}
$file = __DIR__ . '/../../apps/mobile/test/core/config/campaign_schedule_cases.json';
$json = json_encode($cases, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (getenv('M5_WRITE_CASES') === '1') file_put_contents($file, $json);
cs(str_replace("\r\n", "\n", (string) file_get_contents($file)) === $json, 'the cases the app is tested on are these; run once with M5_WRITE_CASES=1');
echo "campaign_schedule_test passed\n";
