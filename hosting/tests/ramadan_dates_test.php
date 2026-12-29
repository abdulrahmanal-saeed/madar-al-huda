<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
if (!function_exists('m2L')) { function m2L(string $ar, string $en): string { return $ar; } }
require __DIR__ . '/../admin/season-dates.php';

/*
 * «مواعيد رمضان والعيد»: one save writes the Ramadan journey's day, the days of the occasions and, when a month is at hand, the shift of the Hijri
 * calendar. Empty keeps the calculation; a day that is wrong or too far is refused. Ramadan 1448 is calculated for 2027-02-08, 29 days.
 */
function rdCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rdSave(array $post, array $content = [], string $today = '2026-12-29'): array
{
    $_POST = $post + ['hijri_year' => (string) seasonDatesYear($today), 'ramadan_start' => '', 'ramadan_days' => '', 'hajj_start' => '', 'hijri_adjust' => 'auto', 'ramadan_show_from' => '', 'ramadan_show_until' => ''];
    return changeSeasonDates($content, $today);
}

function rdRefused(array $post, string $says): bool
{
    try {
        rdSave($post);
    } catch (InvalidArgumentException $e) {
        return str_contains($e->getMessage(), $says);
    }
    return false;
}

/** The occasions' own days in the draft: id => day. */
function rdDays(array $content): array
{
    return array_column(defaultsStoreOf($content)['calendar']['overrides'], 'gregorian', 'id');
}
$adjust = static fn (array $content): int => defaultsStoreOf($content)['calendar']['hijriAdjust'];

// The calculation, and nothing saved keeps it.
$plain = seasonDates([], '2026-12-29');
rdCheck($plain['year'] === 1448 && !$plain['set'] && $plain['length'] === 29 && array_column($plain['days'], 'date') === ['2027-02-08', '2027-03-09', '2027-05-07', '2027-05-15', '2027-05-16'], 'the calculated days of 1448');
rdCheck(!isset(rdSave([])['app']['ramadan']) && rdDays(rdSave([])) === [], 'an empty form writes no day');
rdCheck(seasonDatesYear('2027-05-20') === 1448 && seasonDatesYear('2027-05-25') === 1449, 'the next Ramadan comes after the Hajj');

// Ramadan on the 9th, 29 days: the journey, the start and the Eid move together, and today's Hijri date does not.
$ninth = rdSave(['ramadan_start' => '2027-02-09', 'ramadan_days' => '29']);
rdCheck($ninth['app']['ramadan'] === ['start' => '2027-02-09'], 'the journey starts on the 9th');
rdCheck(rdDays($ninth) == ['ramadan-start' => '2027-02-09', 'eid-al-fitr' => '2027-03-10', 'dhul-hijjah-start' => '2027-05-07', 'arafah' => '2027-05-15', 'eid-al-adha' => '2027-05-16'], 'the Eid follows 29 days later');
rdCheck($adjust($ninth) === 0, 'six weeks before, the shift stays');
$read = seasonDates($ninth, '2026-12-29');
rdCheck($read['length'] === 29 && $read['set'] && $read['days']['ramadan-start']['date'] === '2027-02-09', 'the page reads back what it wrote');
rdCheck(rdDays(rdSave(['ramadan_start' => '2027-02-08', 'ramadan_days' => '30']))['eid-al-fitr'] === '2027-03-10', '30 days move the Eid alone');
rdCheck(!isset(rdSave(['ramadan_start' => '2027-02-08', 'ramadan_days' => '30'])['app']['ramadan']), 'a calculated start needs no day of its own');

// The day before the month, the shift is due: the home page says so, and one save sets it.
rdCheck(seasonDatesLate($ninth, '2027-02-06') === null && seasonDatesLate($ninth, '2027-02-07') === -1, 'the reminder comes the day before');
rdCheck(seasonDatesLate([], '2027-02-08') === null, 'no own day, no reminder');
$post = ['ramadan_start' => '2027-02-09', 'ramadan_days' => '29'];
$due = rdSave($post, $ninth, '2027-02-08');
rdCheck($adjust($due) === -1 && defaultsHijriShifted('2027-02-09', -1)['day'] === 1 && defaultsHijriShifted('2027-02-09', -1)['month'] === 9, 'the 9th is then 1 Ramadan in the app');
rdCheck(seasonDatesLate($due, '2027-02-09') === null, 'and the reminder is gone');
rdCheck(defaultsHijriShifted('2027-03-09', -1)['day'] === 29 && defaultsHijriShifted('2027-03-10', -1)['month'] === 10, '29 days, then the Eid');
// 30 days: the shift changes again at the Eid. Then it returns with Dhu al-Hijjah.
$thirty = rdSave(['ramadan_start' => '2027-02-08', 'ramadan_days' => '30'], [], '2027-02-20');
rdCheck($adjust($thirty) === 0 && seasonDatesLate($thirty, '2027-03-08') === -1, 'the thirtieth day needs the shift of the Eid');
rdCheck(seasonDatesShift(seasonDates($thirty, '2027-05-06'), '2027-05-06')['shift'] === 0, 'Dhu al-Hijjah brings its own shift');
rdCheck(seasonDatesLate($ninth, '2027-02-20') === null, 'an old difference is the owner’s own choice');
rdCheck($adjust(rdSave($post + ['hijri_adjust' => '1'], $ninth)) === 1, 'a chosen Hijri date wins');

// Going back to the calculation leaves nothing behind.
$back = rdSave([], $due, '2027-02-08');
rdCheck(rdDays($back) === [] && !isset($back['app']['ramadan']) && $adjust($back) === 0, 'emptied boxes clear everything');
// Other years and hidden occasions are not touched.
$other = defaultsCalendarSet([], ['hijriAdjust' => 0, 'hidden' => ['ashura'], 'overrides' => [['id' => 'ashura', 'hijriYear' => 1448, 'gregorian' => '2026-06-26'], ['id' => 'eid-al-fitr', 'hijriYear' => 1449, 'gregorian' => '2028-02-27']]]);
$kept = defaultsStoreOf(rdSave($post, $other))['calendar'];
rdCheck($kept['hidden'] === ['ashura'] && count($kept['overrides']) === 7, 'other days stay');

// The journey's own window.
rdCheck(rdSave(['ramadan_show_from' => '2026-12-11'])['app']['ramadan'] === ['show_from' => '2026-12-11'], 'only the set days are published');
rdCheck(json_decode(json_encode($ninth), true)['app']['ramadan']['start'] === '2027-02-09', 'published JSON carries the day');

// Refused: not a day, an impossible day, a day too far, a length no month has, a reversed window, a page of another year.
rdCheck(rdRefused(['ramadan_start' => '9/2/2027'], 'سنة-شهر-يوم'), 'wrong format refused');
rdCheck(rdRefused(['ramadan_start' => '2027-02-30'], 'سنة-شهر-يوم'), 'impossible day refused');
rdCheck(rdRefused(['ramadan_start' => '2027-02-12'], 'يومين'), 'a day too far refused');
rdCheck(rdRefused(['ramadan_days' => '31'], '29'), 'a month of 31 refused');
rdCheck(rdRefused(['ramadan_start' => '2027-02-10', 'ramadan_days' => '30'], 'العيد'), 'an Eid too far refused');
rdCheck(rdRefused(['ramadan_show_from' => '2027-04-01', 'ramadan_show_until' => '2027-03-01'], ''), 'reversed window refused');
rdCheck(rdRefused(['hijri_year' => '1447'], 'من جديد'), 'an old page refused');

// Saving the settings page keeps the days; the fields stand once, on the page of the days.
$_POST = ['radio_url' => '', 'prayer_verses' => '', 'link' => '', 'until' => '', 'announcement_ar' => '', 'announcement_en' => '', 'min_app_version' => '0'];
rdCheck(changeAppSettings($ninth, [])['app']['ramadan'] === ['start' => '2027-02-09'], 'the settings page keeps the days');
$page = file_get_contents(__DIR__ . '/../admin/season-dates-view.php');
$settings = file_get_contents(__DIR__ . '/../admin/manage-view.php');
foreach (['hijri_year', 'ramadan_start', 'ramadan_days', 'hajj_start', 'hijri_adjust', 'ramadan_show_from', 'ramadan_show_until'] as $name) {
    rdCheck(substr_count($page, 'name="' . $name . '"') === 1 && !str_contains($settings, 'name="' . $name . '"'), "one {$name} field");
}

echo "ramadan dates: ok\n";
