<?php
declare(strict_types=1);

require_once __DIR__ . '/defaults-resources.php';
require_once __DIR__ . '/campaigns.php';

/*
 * One page for the days the moon decides: when Ramadan starts, how many days it has, and when Dhu al-Hijjah starts. The app reads such a day from
 * three places (the Ramadan journey, the list of occasions, and the shift of the Hijri calendar), so this page writes the three together, in the draft.
 * An empty day keeps the app's own Umm al-Qura calendar.
 */

/** The occasions this page dates, with the day each starts from. */
const SEASON_DATE_OCCASIONS = ['ramadan-start', 'eid-al-fitr', 'dhul-hijjah-start', 'arafah', 'eid-al-adha'];

/** The coming Ramadan, or this year's until its Hajj is over. */
function seasonDatesYear(string $today): int
{
    $h = defaultsHijri($today) ?? throw new InvalidArgumentException('التاريخ خارج التقويم.');
    return $today > defaultsAddDays((string) defaultsGregorian($h['year'], 12, 13), DEFAULTS_OVERRIDE_DAYS) ? $h['year'] + 1 : $h['year'];
}

/**
 * The days as the draft or the published library has them.
 * @return array{year: int, set: bool, adjust: int, days: array<string, array{calculated: string, date: string}>, length: int, calculatedLength: int}
 */
function seasonDates(array $payload, string $today): array
{
    $year = seasonDatesYear($today);
    $calendar = defaultsStoreOf($payload)['calendar'];
    $own = [];
    foreach ($calendar['overrides'] as $o) if (($o['hijriYear'] ?? null) === $year) $own[$o['id']] = $o['gregorian'];
    $days = [];
    foreach (SEASON_DATE_OCCASIONS as $id) {
        $o = defaultsOccasions()[$id];
        $calculated = (string) defaultsGregorian($year, $o['month'], $o['day']);
        $days[$id] = ['calculated' => $calculated, 'date' => $own[$id] ?? $calculated];
    }
    // The Ramadan journey's day may have been written before this page was made.
    $journey = defaultsRealDay($payload['app']['ramadan']['start'] ?? null);
    if (!isset($own['ramadan-start']) && $journey !== null && abs(defaultsDayDiff($journey, $days['ramadan-start']['calculated'])) <= DEFAULTS_OVERRIDE_DAYS) $days['ramadan-start']['date'] = $journey;
    return ['year' => $year, 'set' => array_intersect_key($own, $days) !== [] || $journey !== null, 'adjust' => $calendar['hijriAdjust'], 'days' => $days,
        'length' => defaultsDayDiff($days['eid-al-fitr']['date'], $days['ramadan-start']['date']), 'calculatedLength' => defaultsDayDiff($days['eid-al-fitr']['calculated'], $days['ramadan-start']['calculated'])];
}

/**
 * The shift of the Hijri calendar that these days ask for on [$today]. A phone has one shift for every day, so it changes the day before a month
 * starts, and not months ahead. Null while none of the days is near: then the shift stays as it is.
 * @return array{shift: int, from: string}|null
 */
function seasonDatesShift(array $dates, string $today): ?array
{
    $before = 0;
    $out = null;
    foreach (['ramadan-start', 'eid-al-fitr', 'dhul-hijjah-start'] as $id) {
        ['calculated' => $calculated, 'date' => $date] = $dates['days'][$id];
        $from = defaultsAddDays(min($date, defaultsAddDays($calculated, -$before)), -1);
        $shift = defaultsDayDiff($calculated, $date);
        if ($today < $from) break;
        $out = ['shift' => $shift, 'from' => $from];
        $before = $shift;
    }
    return $out;
}

/** The shift that should be published now and is not yet, only in the days around the change: afterwards the owner's own choice stands. */
function seasonDatesLate(array $published, string $today): ?int
{
    $dates = seasonDates($published, $today);
    if (!$dates['set']) return null;
    $want = seasonDatesShift($dates, $today);
    return $want === null || $want['shift'] === $dates['adjust'] || defaultsDayDiff($today, $want['from']) > 3 ? null : $want['shift'];
}

/** Reads the form into the draft. */
function changeSeasonDates(array $content, string $today): array
{
    $dates = seasonDates($content, $today);
    if (field('hijri_year') !== (string) $dates['year']) throw new InvalidArgumentException('افتح الصفحة من جديد ثم أعد الحفظ.');
    $day = static function (string $name, string $id, string $label) use ($dates): string {
        $calculated = $dates['days'][$id]['calculated'];
        $value = field($name);
        if ($value === '') return $calculated;
        $value = defaultsRealDay($value) ?? throw new InvalidArgumentException("اكتب {$label} بصيغة سنة-شهر-يوم.");
        if (abs(defaultsDayDiff($value, $calculated)) > DEFAULTS_OVERRIDE_DAYS) throw new InvalidArgumentException("{$label} يبعد أكثر من يومين عن الحساب ({$calculated}). راجع التاريخ.");
        return $value;
    };
    $start = $day('ramadan_start', 'ramadan-start', 'أول يوم في رمضان');
    $hajj = $day('hajj_start', 'dhul-hijjah-start', 'أول ذي الحجة');
    $length = field('ramadan_days');
    if (!in_array($length, ['', '29', '30'], true)) throw new InvalidArgumentException('رمضان 29 أو 30 يومًا.');
    $eidCalculated = $dates['days']['eid-al-fitr']['calculated'];
    $eid = defaultsAddDays($start, $length === '' ? $dates['calculatedLength'] : (int) $length);
    if (abs(defaultsDayDiff($eid, $eidCalculated)) > DEFAULTS_OVERRIDE_DAYS) throw new InvalidArgumentException("بهذه البداية وهذا العدد يصبح العيد {$eid}، وهو يبعد أكثر من يومين عن الحساب ({$eidCalculated}).");

    $new = ['ramadan-start' => $start, 'eid-al-fitr' => $eid, 'dhul-hijjah-start' => $hajj, 'arafah' => defaultsAddDays($hajj, 8), 'eid-al-adha' => defaultsAddDays($hajj, 9)];
    $plain = array_filter($new, static fn (string $date, string $id): bool => $date !== $dates['days'][$id]['calculated'], ARRAY_FILTER_USE_BOTH) === [];
    $calendar = defaultsStoreOf($content)['calendar'];
    $overrides = array_values(array_filter($calendar['overrides'], static fn (array $o): bool => ($o['hijriYear'] ?? null) !== $dates['year'] || !isset($new[$o['id'] ?? ''])));
    // Once one day is the owner's, all five are written: a shift of the calendar would otherwise move the ones left out.
    if (!$plain) foreach ($new as $id => $date) $overrides[] = ['id' => $id, 'hijriYear' => $dates['year'], 'gregorian' => $date];

    $adjust = field('hijri_adjust');
    if (in_array($adjust, ['', 'auto'], true)) {
        foreach ($new as $id => $date) $dates['days'][$id]['date'] = $date;
        $adjust = $plain ? 0 : (seasonDatesShift($dates, $today)['shift'] ?? $calendar['hijriAdjust']);
    }
    $content = defaultsCalendarSet($content, ['hijriAdjust' => $adjust, 'hidden' => $calendar['hidden'], 'overrides' => $overrides]);

    // The Ramadan journey reads its own three days.
    $_POST['ramadan_start'] = $start === $dates['days']['ramadan-start']['calculated'] ? '' : $start;
    $journey = postedRamadanDates();
    if ($journey === []) unset($content['app']['ramadan']);
    else $content['app']['ramadan'] = $journey;
    if (($content['app'] ?? null) === []) unset($content['app']);
    return $content;
}

/** «8 فبراير 2027، الاثنين». */
function seasonDatesDay(string $ymd): string
{
    $months = [['يناير', 'January'], ['فبراير', 'February'], ['مارس', 'March'], ['أبريل', 'April'], ['مايو', 'May'], ['يونيو', 'June'], ['يوليو', 'July'], ['أغسطس', 'August'], ['سبتمبر', 'September'], ['أكتوبر', 'October'], ['نوفمبر', 'November'], ['ديسمبر', 'December']];
    $week = [['الأحد', 'Sunday'], ['الاثنين', 'Monday'], ['الثلاثاء', 'Tuesday'], ['الأربعاء', 'Wednesday'], ['الخميس', 'Thursday'], ['الجمعة', 'Friday'], ['السبت', 'Saturday']];
    $d = new DateTimeImmutable($ymd, new DateTimeZone('UTC'));
    return m2L(...$week[(int) $d->format('w')]) . ' ' . $d->format('j') . ' ' . m2L(...$months[(int) $d->format('n') - 1]) . ' ' . $d->format('Y');
}

function seasonDatesHijri(string $ymd, int $adjust): string
{
    $months = [['محرم', 'Muharram'], ['صفر', 'Safar'], ['ربيع الأول', 'Rabi al-Awwal'], ['ربيع الآخر', 'Rabi al-Akhir'], ['جمادى الأولى', 'Jumada al-Ula'], ['جمادى الآخرة', 'Jumada al-Akhirah'], ['رجب', 'Rajab'], ['شعبان', 'Shaban'], ['رمضان', 'Ramadan'], ['شوال', 'Shawwal'], ['ذو القعدة', 'Dhu al-Qidah'], ['ذو الحجة', 'Dhu al-Hijjah']];
    $h = defaultsHijriShifted($ymd, $adjust);
    return $h === null ? '—' : $h['day'] . ' ' . m2L(...$months[$h['month'] - 1]) . ' ' . $h['year'];
}
