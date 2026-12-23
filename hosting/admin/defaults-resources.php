<?php
declare(strict_types=1);

require_once __DIR__ . '/advanced.php';
require_once __DIR__ . '/hijri-calendar.php';

/*
 * M4-06: the defaults the owner may set for reading, memorising, audio playback, prayer methods and iqama by region, qibla guidance and the
 * Hijri calendar. REQ-017 · REQ-018 · REQ-052 · REQ-021 · REQ-023 · REQ-024.
 *
 * Everything lives in the library draft under `library.defaults`, stored only when it differs from the app's own default:
 *     reading   {fontSize, paper, mode}           the Mushaf reading look, inside the ranges the app already clamps to
 *     memorize  {target, view}                    where a memorising session starts (the repeat target, how verses are shown)
 *     playback  {speed}                           one of the app's own speeds
 *     prayer    {COUNTRY: {method, iqama, hanafiAsr}}   regional defaults, only methods the app knows and fixtures the owner can compare
 *     qibla     {guidanceAr, guidanceEn}          a short guidance line; the direction is never touched
 *     calendar  {hijriAdjust, hidden, overrides}  a day shift, hidden occasions, sighting-based dates inside a reviewed bound
 *     reminders {times, texts}                M6-06: the times a reminder starts with, and a short line of the app's own wording (REQ-056).
 *                                             There is no field that turns a reminder on: only the user does, on the phone
 * A default is only ever a DEFAULT: a reader applies it where the user has not chosen, and a value the user saved — even one equal to the old
 * default — stays theirs (defaultsEffective). The installed app reads none of this yet (`readerLevel` 2); the Ramadan journey dates stay in
 * `app.ramadan`, which the installed app already reads. Nothing here touches the theme (M3 seasonal decoration) or notification consent.
 */

/** Nothing in the installed app reads library.defaults: it needs a reader that does (see m4ReleaseNeeds()). */
const DEFAULTS_READER_LEVEL = 2;
/** The times the app starts its reminders with, in minutes (reminder_settings.dart). A time of day counts from midnight. */
const DEFAULTS_REMINDER_TIMES = ['beforePrayerMinutes' => ['min' => 5, 'max' => 60, 'default' => 15], 'bedtimeMinutes' => ['min' => 0, 'max' => 1439, 'default' => 1350], 'wirdMinutes' => ['min' => 0, 'max' => 1439, 'default' => 1260],
    'journeyMinutes' => ['min' => 0, 'max' => 1439, 'default' => 1200], 'quietStartMinutes' => ['min' => 0, 'max' => 1439, 'default' => 1380], 'quietEndMinutes' => ['min' => 0, 'max' => 1439, 'default' => 360]];
/** The second line of these reminders may be reworded. Supplications, verses and hadith come from their reviewed sources and are not here. */
const DEFAULTS_REMINDER_TEXTS = ['adhan' => ['اضغط لعرض مواقيت اليوم.', "Tap to see today's prayer times."], 'beforeIqama' => ['استعد للصلاة', 'Get ready for the prayer'], 'afterPrayer' => ['خذ دقيقة لأذكار ما بعد الصلاة.', 'Take a minute for the remembrance after prayer.'],
    'adhkar' => ['اضغط لفتح الأذكار.', 'Tap to open the remembrance.'], 'kahf' => ['تذكير بقراءة سورة الكهف اليوم.', 'A reminder to read Surat Al-Kahf today.']];
/** The dashboard's names for both lists. */
const DEFAULTS_REMINDER_NAMES = ['beforePrayerMinutes' => ['قبل الصلاة بكام دقيقة', 'Minutes before a prayer'], 'bedtimeMinutes' => ['أذكار النوم', 'Bedtime adhkar'], 'wirdMinutes' => ['الورد اليومي', 'Daily reading'], 'journeyMinutes' => ['الرحلات الإيمانية', 'Faith journeys'],
    'quietStartMinutes' => ['بداية ساعات الهدوء', 'Quiet hours begin'], 'quietEndMinutes' => ['نهاية ساعات الهدوء', 'Quiet hours end'],
    'adhan' => ['وقت الصلاة', 'Prayer time'], 'beforeIqama' => ['قبل الإقامة', 'Before the iqama'], 'afterPrayer' => ['أذكار بعد الصلاة', 'Adhkar after prayer'], 'adhkar' => ['أذكار الصباح والمساء والنوم', 'Morning, evening and bedtime adhkar'], 'kahf' => ['سورة الكهف', 'Surah Al-Kahf']];
const DEFAULTS_REMINDER_TEXT_MAX = 90;
const DEFAULTS_IQAMA_SLOTS = ['fajr', 'dhuhr', 'asr', 'maghrib', 'isha'];
const DEFAULTS_IQAMA_MAX = 60;
const DEFAULTS_GUIDANCE_MAX = 240;
const DEFAULTS_OVERRIDE_DAYS = 2;
const DEFAULTS_RAMADAN_DAYS = 3;
const DEFAULTS_MAX_OVERRIDES = 40;

function defaultsFail(string $message): never
{
    throw new InvalidArgumentException($message);
}

/** The app's own defaults and the ranges it accepts (reading_preferences.dart, memorize_screen.dart, playback_speeds.dart). */
function defaultsLimits(): array
{
    return [
        'reading' => ['fontSize' => ['min' => 20, 'max' => 40, 'default' => 27], 'paper' => ['auto', 'light', 'warm', 'night', 'amber'], 'paperDefault' => 'auto',
            'mode' => ['page', 'scroll', 'swipe', 'flip'], 'modeDefault' => 'page'],   // an app that does not know 'page' reads it as scroll
        'memorize' => ['target' => ['min' => 1, 'max' => 50, 'default' => 5], 'view' => ['full', 'firstWord', 'hidden'], 'viewDefault' => 'full'],
        'playback' => ['speeds' => [1.0, 1.25, 1.5, 2.0], 'default' => 1.0],
    ];
}

/**
 * The calculation methods the app ships, with the angles it computes by (pinned in tests/fixtures/prayer-method-fixtures.json and checked
 * against the shipped Dart enum), and the countries whose own authority the app follows. Methods not tied to a country list follow the Muslim World League.
 */
function defaultsMethods(): array
{
    return [
        'egyptian' => ['fajr' => 19.5, 'isha' => 17.5, 'interval' => 0, 'countries' => ['EG', 'SD', 'SS', 'LY', 'SY', 'IQ', 'LB']],
        'ummAlQura' => ['fajr' => 18.5, 'isha' => 0.0, 'interval' => 90, 'countries' => ['SA', 'YE']],
        'dubai' => ['fajr' => 18.2, 'isha' => 18.2, 'interval' => 0, 'countries' => ['AE']],
        'qatar' => ['fajr' => 18.0, 'isha' => 0.0, 'interval' => 90, 'countries' => ['QA']],
        'kuwait' => ['fajr' => 18.0, 'isha' => 17.5, 'interval' => 0, 'countries' => ['KW']],
        'gulfRegion' => ['fajr' => 19.5, 'isha' => 0.0, 'interval' => 90, 'countries' => ['BH', 'OM']],
        'jordan' => ['fajr' => 18.0, 'isha' => 18.0, 'interval' => 0, 'countries' => ['JO', 'PS']],
        'morocco' => ['fajr' => 19.0, 'isha' => 17.0, 'interval' => 0, 'countries' => ['MA']],
        'algerian' => ['fajr' => 18.0, 'isha' => 17.0, 'interval' => 0, 'countries' => ['DZ']],
        'tunisia' => ['fajr' => 18.0, 'isha' => 18.0, 'interval' => 0, 'countries' => ['TN']],
        'turkiye' => ['fajr' => 18.0, 'isha' => 17.0, 'interval' => 0, 'countries' => ['TR']],
        'karachi' => ['fajr' => 18.0, 'isha' => 18.0, 'interval' => 0, 'countries' => ['PK', 'IN', 'BD', 'AF']],
        'singapore' => ['fajr' => 20.0, 'isha' => 18.0, 'interval' => 0, 'countries' => ['SG', 'MY', 'BN']],
        'indonesian' => ['fajr' => 20.0, 'isha' => 18.0, 'interval' => 0, 'countries' => ['ID']],
        'northAmerica' => ['fajr' => 15.0, 'isha' => 15.0, 'interval' => 0, 'countries' => ['US', 'CA']],
        'moonsightingCommittee' => ['fajr' => 18.0, 'isha' => 18.0, 'interval' => 0, 'countries' => []],
        'france' => ['fajr' => 12.0, 'isha' => 12.0, 'interval' => 0, 'countries' => ['FR']],
        'russia' => ['fajr' => 16.0, 'isha' => 15.0, 'interval' => 0, 'countries' => ['RU']],
        'muslimWorldLeague' => ['fajr' => 18.0, 'isha' => 17.0, 'interval' => 0, 'countries' => []],
    ];
}

/** The countries a regional default can name (ISO 3166 alpha-2). The method for any other place is the app's own. */
function defaultsCountries(): array
{
    return ['AE', 'AF', 'AL', 'AU', 'AZ', 'BA', 'BD', 'BE', 'BH', 'BN', 'CA', 'DE', 'DJ', 'DZ', 'EG', 'ES', 'FR', 'GB', 'ID', 'IN', 'IQ', 'IR', 'IT', 'JO', 'KM', 'KW', 'KZ',
        'LB', 'LY', 'MA', 'MR', 'MY', 'NG', 'NL', 'NZ', 'OM', 'PK', 'PS', 'QA', 'RU', 'SA', 'SD', 'SE', 'SG', 'SN', 'SO', 'SS', 'SY', 'TJ', 'TN', 'TR', 'US', 'UZ', 'XK', 'YE', 'ZA'];
}

/** The method the app follows for a country when the user has not chosen one (PrayerMethod.forCountry). */
function defaultsShippedMethod(string $country): string
{
    foreach (defaultsMethods() as $name => $row) if (in_array($country, $row['countries'], true)) return $name;
    return 'muslimWorldLeague';
}

/** The adhan-to-iqama gaps the app uses for a country (IqamaOffsets.forCountry). */
function defaultsShippedIqama(string $country): array
{
    return $country === 'AE' ? ['fajr' => 25, 'dhuhr' => 20, 'asr' => 20, 'maghrib' => 10, 'isha' => 20] : ['fajr' => 20, 'dhuhr' => 15, 'asr' => 15, 'maghrib' => 10, 'isha' => 15];
}

/** The methods a country may be given: its own authority's (the app's), or one of the two general ones. */
function defaultsAllowedMethods(string $country): array
{
    return array_values(array_unique([defaultsShippedMethod($country), 'muslimWorldLeague', 'moonsightingCommittee']));
}

/** The occasions the calendar can show. Their Hijri month and day are fixed; the owner can hide one or give a year's date after sighting. */
function defaultsOccasions(): array
{
    return [
        'islamic-new-year' => ['month' => 1, 'day' => 1, 'ar' => 'رأس السنة الهجرية', 'en' => 'Islamic New Year'],
        'ashura' => ['month' => 1, 'day' => 10, 'ar' => 'يوم عاشوراء', 'en' => 'Day of Ashura'],
        'ramadan-start' => ['month' => 9, 'day' => 1, 'ar' => 'أول رمضان', 'en' => 'First of Ramadan'],
        'eid-al-fitr' => ['month' => 10, 'day' => 1, 'ar' => 'عيد الفطر', 'en' => 'Eid al-Fitr'],
        'dhul-hijjah-start' => ['month' => 12, 'day' => 1, 'ar' => 'أول ذي الحجة', 'en' => 'First of Dhu al-Hijjah'],
        'arafah' => ['month' => 12, 'day' => 9, 'ar' => 'يوم عرفة', 'en' => 'Day of Arafah'],
        'eid-al-adha' => ['month' => 12, 'day' => 10, 'ar' => 'عيد الأضحى', 'en' => 'Eid al-Adha'],
    ];
}

// ---- The Hijri calendar the app uses (hijri-calendar.php), so a date can be checked here -------------------------------------------------

function defaultsEpochDays(string $ymd): int
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('UTC'));
    $epoch = new DateTimeImmutable('0622-07-19', new DateTimeZone('UTC'));
    return $d === false ? 0 : (int) $epoch->diff($d)->format('%r%a');
}

/** @return array{year:int, month:int, day:int}|null */
function defaultsHijri(string $ymd): ?array
{
    return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $ymd) ? hijriOf($ymd) : null;
}

/** The Gregorian date (Y-m-d) of a Hijri day, or null when it does not exist. */
function defaultsGregorian(int $year, int $month, int $day): ?string
{
    return hijriToCivil($year, $month, $day);
}

function defaultsAddDays(string $ymd, int $days): string
{
    return (new DateTimeImmutable($ymd, new DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

function defaultsDayDiff(string $a, string $b): int
{
    return defaultsEpochDays($a) - defaultsEpochDays($b);
}

function defaultsRealDay(mixed $value): ?string
{
    if (!is_string($value) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;
    return $value;
}

// ---- The store ---------------------------------------------------------------------------------------------------------------------------

function defaultsStoreOf(array $payload): array
{
    $d = $payload['library']['defaults'] ?? [];
    $d = is_array($d) ? $d : [];
    $cal = is_array($d['calendar'] ?? null) ? $d['calendar'] : [];
    return [
        'reading' => is_array($d['reading'] ?? null) ? $d['reading'] : [],
        'memorize' => is_array($d['memorize'] ?? null) ? $d['memorize'] : [],
        'playback' => is_array($d['playback'] ?? null) ? $d['playback'] : [],
        'prayer' => is_array($d['prayer'] ?? null) ? $d['prayer'] : [],
        'qibla' => is_array($d['qibla'] ?? null) ? $d['qibla'] : [],
        'reminders' => is_array($d['reminders'] ?? null) ? $d['reminders'] : [],
        'calendar' => ['hijriAdjust' => is_int($cal['hijriAdjust'] ?? null) ? $cal['hijriAdjust'] : 0, 'hidden' => array_values(array_filter((array) ($cal['hidden'] ?? []), 'is_string')),
            'overrides' => array_values(array_filter((array) ($cal['overrides'] ?? []), 'is_array'))],
    ];
}

/** Writes the store back in canonical form; an untouched default is not stored, and an empty store removes the key. */
function defaultsStoreWrite(array $payload, array $store): array
{
    $out = [];
    foreach (['reading', 'memorize', 'playback', 'qibla', 'reminders'] as $k) {
        ksort($store[$k]);
        if ($store[$k] !== []) $out[$k] = $store[$k];
    }
    ksort($store['prayer']);
    if ($store['prayer'] !== []) $out['prayer'] = $store['prayer'];
    $cal = [];
    if ($store['calendar']['hijriAdjust'] !== 0) $cal['hijriAdjust'] = $store['calendar']['hijriAdjust'];
    $hidden = array_values(array_unique($store['calendar']['hidden']));
    sort($hidden);
    if ($hidden !== []) $cal['hidden'] = $hidden;
    $overrides = $store['calendar']['overrides'];
    usort($overrides, static fn (array $a, array $b): int => [$a['id'] ?? '', $a['hijriYear'] ?? 0] <=> [$b['id'] ?? '', $b['hijriYear'] ?? 0]);
    if ($overrides !== []) $cal['overrides'] = $overrides;
    if ($cal !== []) $out['calendar'] = $cal;
    if ($out === []) unset($payload['library']['defaults']);
    else $payload['library']['defaults'] = $out;
    if (isset($payload['library']) && $payload['library'] === []) unset($payload['library']);
    return $payload;
}

function defaultsNoExtra(array $in, array $allowed, string $what): void
{
    if (($extra = array_diff(array_keys($in), $allowed)) !== []) defaultsFail('الحقل «' . (string) array_values($extra)[0] . '» ليس من إعدادات ' . $what . ' المدعومة.');
}

// ---- Reading (REQ-017), memorising (REQ-018), playback (REQ-052) -------------------------------------------------------------------------

/** An empty value means «no default of mine: keep the app's own». */
function defaultsReadingValidate(array $in): array
{
    defaultsNoExtra($in, ['fontSize', 'paper', 'mode'], 'القراءة');
    $lim = defaultsLimits()['reading'];
    $out = [];
    $size = trim((string) ($in['fontSize'] ?? ''));
    if ($size !== '') {
        $n = filter_var($size, FILTER_VALIDATE_INT);
        if (!is_int($n) || $n < $lim['fontSize']['min'] || $n > $lim['fontSize']['max']) defaultsFail('حجم الخط الافتراضي بين ' . $lim['fontSize']['min'] . ' و' . $lim['fontSize']['max'] . '.');
        if ($n !== $lim['fontSize']['default']) $out['fontSize'] = $n;
    }
    foreach (['paper' => 'paper', 'mode' => 'mode'] as $field => $list) {
        $v = trim((string) ($in[$field] ?? ''));
        if ($v === '') continue;
        if (!in_array($v, $lim[$list], true)) defaultsFail('قيمة «' . $v . '» غير مدعومة في ' . ($field === 'paper' ? 'خلفية الصفحة' : 'نمط التصفح') . '.');
        if ($v !== $lim[$field . 'Default']) $out[$field] = $v;
    }
    return $out;
}

function defaultsMemorizeValidate(array $in): array
{
    defaultsNoExtra($in, ['target', 'view'], 'التحفيظ');
    $lim = defaultsLimits()['memorize'];
    $out = [];
    $t = trim((string) ($in['target'] ?? ''));
    if ($t !== '') {
        $n = filter_var($t, FILTER_VALIDATE_INT);
        if (!is_int($n) || $n < $lim['target']['min'] || $n > $lim['target']['max']) defaultsFail('عدد التكرار الافتراضي بين ' . $lim['target']['min'] . ' و' . $lim['target']['max'] . '.');
        if ($n !== $lim['target']['default']) $out['target'] = $n;
    }
    $v = trim((string) ($in['view'] ?? ''));
    if ($v !== '') {
        if (!in_array($v, $lim['view'], true)) defaultsFail('نمط عرض التحفيظ «' . $v . '» غير مدعوم؛ المدعوم: الآية كاملة أو أول كلمة أو مخفية.');
        if ($v !== $lim['viewDefault']) $out['view'] = $v;
    }
    return $out;
}

function defaultsPlaybackValidate(array $in): array
{
    defaultsNoExtra($in, ['speed'], 'التشغيل');
    $lim = defaultsLimits()['playback'];
    $s = trim((string) ($in['speed'] ?? ''));
    if ($s === '') return [];
    $f = filter_var($s, FILTER_VALIDATE_FLOAT);
    if ($f === false || !in_array((float) $f, $lim['speeds'], true)) defaultsFail('سرعة التشغيل الافتراضية من سرعات التطبيق فقط: ' . implode('، ', $lim['speeds']) . '.');
    return (float) $f === $lim['default'] ? [] : ['speed' => (float) $f];
}

function defaultsSetSimple(array $payload, string $section, array $values): array
{
    $store = defaultsStoreOf($payload);
    $store[$section] = $values;
    return defaultsStoreWrite($payload, $store);
}

// ---- Prayer methods and iqama by region (REQ-021) ----------------------------------------------------------------------------------------

/** One regional default. A method outside the country's own authority and the two general ones is refused. */
function defaultsPrayerValidate(array $in): array
{
    defaultsNoExtra($in, ['country', 'method', 'iqama', 'hanafiAsr'], 'الصلاة');
    $country = strtoupper(trim((string) ($in['country'] ?? '')));
    if (!in_array($country, defaultsCountries(), true)) defaultsFail('الدولة «' . $country . '» غير موجودة في قائمة الدول المعتمدة.');
    $out = [];
    $method = trim((string) ($in['method'] ?? ''));
    if ($method !== '') {
        if (!isset(defaultsMethods()[$method])) defaultsFail('طريقة الحساب «' . $method . '» ليست من طرق التطبيق المعروفة.');
        if (!in_array($method, defaultsAllowedMethods($country), true)) defaultsFail('الطريقة «' . $method . '» ليست طريقة جهة ' . $country . ' ولا إحدى الطريقتين العامّتين؛ المسموح: ' . implode('، ', defaultsAllowedMethods($country)) . '.');
        if ($method !== defaultsShippedMethod($country)) $out['method'] = $method;
    }
    $gaps = $in['iqama'] ?? [];
    if (!is_array($gaps)) defaultsFail('فواصل الإقامة قائمة بالدقائق لكل صلاة.');
    defaultsNoExtra($gaps, DEFAULTS_IQAMA_SLOTS, 'الإقامة');
    $iqama = [];
    foreach (DEFAULTS_IQAMA_SLOTS as $slot) {
        $raw = trim((string) ($gaps[$slot] ?? ''));
        if ($raw === '') continue;
        $n = filter_var($raw, FILTER_VALIDATE_INT);
        if (!is_int($n) || $n < 0 || $n > DEFAULTS_IQAMA_MAX) defaultsFail('فاصل الإقامة بين ٠ و' . DEFAULTS_IQAMA_MAX . ' دقيقة.');
        if ($n !== defaultsShippedIqama($country)[$slot]) $iqama[$slot] = $n;
    }
    if ($iqama !== []) $out['iqama'] = $iqama;
    if (array_key_exists('hanafiAsr', $in) && $in['hanafiAsr'] !== '' && $in['hanafiAsr'] !== null) {
        $b = filter_var($in['hanafiAsr'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($b === null) defaultsFail('عصر الحنفية: نعم أو لا.');
        if ($b === true) $out['hanafiAsr'] = true;
    }
    return ['country' => $country] + $out;
}

function defaultsPrayerSet(array $payload, array $in): array
{
    $row = defaultsPrayerValidate($in);
    $store = defaultsStoreOf($payload);
    $country = $row['country'];
    unset($row['country']);
    if ($row === []) unset($store['prayer'][$country]);
    else {
        if (count($store['prayer']) >= 60 && !isset($store['prayer'][$country])) defaultsFail('٦٠ دولة على الأكثر في الإعدادات الإقليمية.');
        $store['prayer'][$country] = $row;
    }
    return defaultsStoreWrite($payload, $store);
}

function defaultsPrayerRemove(array $payload, string $country): array
{
    $store = defaultsStoreOf($payload);
    unset($store['prayer'][strtoupper(trim($country))]);
    return defaultsStoreWrite($payload, $store);
}

/** What the app does for a country: the owner's regional default over the app's own. Method fixtures are shown next to it. */
function defaultsPrayerFor(array $payload, string $country): array
{
    $mine = defaultsStoreOf($payload)['prayer'][$country] ?? [];
    $method = $mine['method'] ?? defaultsShippedMethod($country);
    return ['country' => $country, 'method' => $method, 'fixture' => defaultsMethods()[$method] ?? null,
        'iqama' => ($mine['iqama'] ?? []) + defaultsShippedIqama($country), 'hanafiAsr' => ($mine['hanafiAsr'] ?? false) === true,
        'own' => $mine !== []];
}

// ---- Qibla guidance (REQ-023) ----------------------------------------------------------------------------------------------------------

/** Only a line of guidance. The direction, the sensor and the location are never settings. */
function defaultsQiblaValidate(array $in): array
{
    defaultsNoExtra($in, ['guidanceAr', 'guidanceEn'], 'القبلة');
    $out = [];
    foreach (['guidanceAr' => 'العربية', 'guidanceEn' => 'الإنجليزية'] as $k => $label) {
        $text = trim((string) ($in[$k] ?? ''));
        if ($text === '') continue;
        if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > DEFAULTS_GUIDANCE_MAX) defaultsFail('إرشاد القبلة بال' . $label . ' حتى ' . DEFAULTS_GUIDANCE_MAX . ' حرفًا.');
        if (preg_match('/[<>]|https?:|www\./iu', $text)) defaultsFail('إرشاد القبلة نص عادي بلا وسوم ولا روابط.');
        $out[$k] = $text;
    }
    return $out;
}

// ---- Reminders on the phone (REQ-056) ----------------------------------------------------------------------------------------------------

/** 90 → 01:30 */
function defaultsClock(int $minutes): string { return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60); }

/** @param array{times?: array<string, mixed>, texts?: array<string, mixed>} $in a time of day as minutes or HH:MM */
function defaultsRemindersValidate(array $in): array
{
    defaultsNoExtra($in, ['times', 'texts'], 'التذكيرات');
    $times = is_array($in['times'] ?? null) ? $in['times'] : [];
    $texts = is_array($in['texts'] ?? null) ? $in['texts'] : [];
    // Nothing here can name a switch: a reminder is turned on by the user only.
    defaultsNoExtra($times, array_keys(DEFAULTS_REMINDER_TIMES), 'أوقات التذكيرات');
    defaultsNoExtra($texts, array_keys(DEFAULTS_REMINDER_TEXTS), 'نصوص التذكيرات');
    $out = [];
    foreach (DEFAULTS_REMINDER_TIMES as $k => $rule) {
        $v = trim((string) ($times[$k] ?? ''));
        if ($v === '') continue;
        $n = $rule['max'] === 1439 && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', $v, $m) === 1 ? (int) $m[1] * 60 + (int) $m[2] : filter_var($v, FILTER_VALIDATE_INT);
        if (!is_int($n) || $n < $rule['min'] || $n > $rule['max']) defaultsFail($rule['max'] === 1439 ? 'اكتب الوقت كساعة ودقيقة، مثل 21:30.' : 'التنبيه قبل الصلاة من ' . $rule['min'] . ' إلى ' . $rule['max'] . ' دقيقة.');
        if ($n !== $rule['default']) $out['times'][$k] = $n;
    }
    foreach (DEFAULTS_REMINDER_TEXTS as $k => $shipped) {
        $pair = [];
        foreach (['ar', 'en'] as $i => $l) {
            $text = trim((string) (is_array($texts[$k] ?? null) ? $texts[$k][$l] ?? '' : ''));
            if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > DEFAULTS_REMINDER_TEXT_MAX || preg_match('/[\x00-\x1f\x7f]/', $text) === 1) defaultsFail('سطر التذكير قصير: حتى ' . DEFAULTS_REMINDER_TEXT_MAX . ' حرفًا في سطر واحد.');
            if (preg_match('/[<>]|https?:|www\./iu', $text)) defaultsFail('سطر التذكير نص عادي بلا وسوم ولا روابط.');
            $pair[$l] = $text;
        }
        if ($pair['ar'] === '' && $pair['en'] === '') continue;
        if ($pair['ar'] === '' || $pair['en'] === '') defaultsFail('اكتب سطر التذكير بالعربية والإنجليزية معًا، أو اترك الاثنين.');
        if ($pair !== ['ar' => $shipped[0], 'en' => $shipped[1]]) $out['texts'][$k] = $pair;
    }
    return $out;
}

// ---- The Hijri calendar (REQ-024) --------------------------------------------------------------------------------------------------------

function defaultsCalendarValidate(array $in): array
{
    defaultsNoExtra($in, ['hijriAdjust', 'hidden', 'overrides'], 'التقويم');
    $adjust = $in['hijriAdjust'] ?? 0;
    $adjust = is_string($adjust) && trim($adjust) === '' ? 0 : filter_var($adjust, FILTER_VALIDATE_INT);
    if (!is_int($adjust) || $adjust < -DEFAULTS_OVERRIDE_DAYS || $adjust > DEFAULTS_OVERRIDE_DAYS) defaultsFail('تعديل التاريخ الهجري يوم أو يومان أقل أو أكثر على الأكثر.');
    $hidden = [];
    foreach ((array) ($in['hidden'] ?? []) as $id) {
        if (!is_string($id) || !isset(defaultsOccasions()[$id])) defaultsFail('مناسبة غير معروفة في قائمة المناسبات.');
        $hidden[] = $id;
    }
    $overrides = [];
    $seen = [];
    foreach ((array) ($in['overrides'] ?? []) as $row) {
        if (!is_array($row)) defaultsFail('صف تقويم غير صالح.');
        $overrides[] = defaultsOverrideValidate($row);
        $key = $overrides[count($overrides) - 1]['id'] . '/' . $overrides[count($overrides) - 1]['hijriYear'];
        if (isset($seen[$key])) defaultsFail('مناسبة واحدة لا يُحدَّد لها تاريخان في السنة نفسها.');
        $seen[$key] = true;
    }
    if (count($overrides) > DEFAULTS_MAX_OVERRIDES) defaultsFail(DEFAULTS_MAX_OVERRIDES . ' تاريخًا على الأكثر.');
    return ['hijriAdjust' => $adjust, 'hidden' => $hidden, 'overrides' => $overrides];
}

/** A date given for an occasion after moon sighting. It must be real and within two days of the calculated date. */
function defaultsOverrideValidate(array $row): array
{
    defaultsNoExtra($row, ['id', 'hijriYear', 'gregorian'], 'تاريخ المناسبة');
    $id = (string) ($row['id'] ?? '');
    if (!isset(defaultsOccasions()[$id])) defaultsFail('مناسبة غير معروفة في قائمة المناسبات.');
    $year = filter_var($row['hijriYear'] ?? null, FILTER_VALIDATE_INT);
    if (!is_int($year) || $year < 1400 || $year > 1600) defaultsFail('السنة الهجرية بين ١٤٠٠ و١٦٠٠.');
    $date = defaultsRealDay($row['gregorian'] ?? null);
    if ($date === null) defaultsFail('اكتب التاريخ الميلادي بصيغة سنة-شهر-يوم وليكن يومًا حقيقيًا.');
    $o = defaultsOccasions()[$id];
    $tabular = defaultsGregorian($year, $o['month'], $o['day']);
    if ($tabular === null) defaultsFail('تعذّر حساب تاريخ أم القرى لهذه المناسبة.');
    if (abs(defaultsDayDiff($date, $tabular)) > DEFAULTS_OVERRIDE_DAYS) defaultsFail('التاريخ يبعد أكثر من يومين عن حساب أم القرى (' . $tabular . ')؛ راجع التاريخ أو السنة الهجرية.');
    return ['id' => $id, 'hijriYear' => $year, 'gregorian' => $date];
}

function defaultsCalendarSet(array $payload, array $in): array
{
    $store = defaultsStoreOf($payload);
    $store['calendar'] = defaultsCalendarValidate($in);
    return defaultsStoreWrite($payload, $store);
}

/** The Ramadan journey dates the installed app already reads (`app.ramadan`): a start within three days of the calculated one. */
function defaultsRamadanProblems(?array $payload): array
{
    $r = $payload['app']['ramadan'] ?? null;
    if (!is_array($r) || !isset($r['start'])) return [];
    $start = defaultsRealDay($r['start']);
    if ($start === null) return ['تاريخ أول رمضان غير صالح.'];
    $h = defaultsHijri($start);
    if ($h === null) return ['تاريخ أول رمضان خارج التقويم.'];
    $best = null;
    foreach ([$h['year'] - 1, $h['year'], $h['year'] + 1] as $y) {
        $g = defaultsGregorian($y, 9, 1);
        if ($g !== null && ($best === null || abs(defaultsDayDiff($start, $g)) < abs(defaultsDayDiff($start, $best)))) $best = $g;
    }
    return $best !== null && abs(defaultsDayDiff($start, $best)) > DEFAULTS_RAMADAN_DAYS
        ? ['أول رمضان (' . $start . ') يبعد أكثر من ' . DEFAULTS_RAMADAN_DAYS . ' أيام عن حساب أم القرى (' . $best . ').'] : [];
}

/** The Hijri date of a day under the owner's shift (only readers that understand `calendar` apply it). */
function defaultsHijriShifted(string $ymd, int $adjust): ?array
{
    return defaultsHijri(defaultsAddDays($ymd, $adjust));
}

/** The occasions in the year after [$today]: calculated date, the owner's date when given, whether it is hidden. */
function defaultsOccasionDates(array $payload, string $today): array
{
    $store = defaultsStoreOf($payload)['calendar'];
    $h = defaultsHijri($today);
    $out = [];
    if ($h === null) return $out;
    $overrides = [];
    foreach ($store['overrides'] as $o) $overrides[$o['id'] . '/' . $o['hijriYear']] = $o['gregorian'];
    foreach (defaultsOccasions() as $id => $o) {
        foreach ([$h['year'], $h['year'] + 1] as $y) {
            $tab = defaultsGregorian($y, $o['month'], $o['day']);
            if ($tab === null) continue;
            $shown = $overrides[$id . '/' . $y] ?? defaultsAddDays($tab, -$store['hijriAdjust']);
            if (defaultsDayDiff($shown, $today) < 0 || defaultsDayDiff($shown, $today) > 400) continue;
            $out[] = ['id' => $id, 'hijriYear' => $y, 'tabular' => $tab, 'date' => $shown, 'source' => isset($overrides[$id . '/' . $y]) ? 'owner-date' : ($store['hijriAdjust'] !== 0 ? 'shifted' : 'tabular'),
                'hidden' => in_array($id, $store['hidden'], true)];
        }
    }
    usort($out, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
    return $out;
}

// ---- What a user ends up with: explicit choices win -----------------------------------------------------------------------------------

/**
 * The value a reader uses for each setting, in order: what the user chose (even if it equals a default), the owner's default, the app's own.
 * `$explicit` is what the user's device holds; a value a user saved is never replaced, and a value an older app wrote for every field
 * of a group at once counts as chosen for every field of that group (it cannot be told apart from a choice).
 */
function defaultsEffective(array $payload, array $explicit, string $country = ''): array
{
    $s = defaultsStoreOf($payload);
    $lim = defaultsLimits();
    $row = static function (string $setting, mixed $mine, mixed $owner, mixed $app) use ($explicit): array {
        [$group, $key] = explode('.', $setting);
        if (array_key_exists($key, $explicit[$group] ?? [])) return ['value' => $explicit[$group][$key], 'source' => 'user'];
        if ($owner !== null) return ['value' => $owner, 'source' => 'owner-default'];
        return ['value' => $app, 'source' => 'app-default'];
    };
    $out = [
        'reading.fontSize' => $row('reading.fontSize', null, $s['reading']['fontSize'] ?? null, $lim['reading']['fontSize']['default']),
        'reading.paper' => $row('reading.paper', null, $s['reading']['paper'] ?? null, $lim['reading']['paperDefault']),
        'reading.mode' => $row('reading.mode', null, $s['reading']['mode'] ?? null, $lim['reading']['modeDefault']),
        'memorize.target' => $row('memorize.target', null, $s['memorize']['target'] ?? null, $lim['memorize']['target']['default']),
        'memorize.view' => $row('memorize.view', null, $s['memorize']['view'] ?? null, $lim['memorize']['viewDefault']),
        'playback.speed' => $row('playback.speed', null, $s['playback']['speed'] ?? null, $lim['playback']['default']),
    ];
    if ($country !== '') {
        $mine = $s['prayer'][$country] ?? [];
        $out['prayer.method'] = $row('prayer.method', null, $mine['method'] ?? null, defaultsShippedMethod($country));
        $out['prayer.hanafiAsr'] = $row('prayer.hanafiAsr', null, $mine['hanafiAsr'] ?? null, false);
        foreach (DEFAULTS_IQAMA_SLOTS as $slot) $out['prayer.iqama.' . $slot] = array_key_exists($slot, $explicit['iqama'] ?? [])
            ? ['value' => $explicit['iqama'][$slot], 'source' => 'user'] : (isset($mine['iqama'][$slot]) ? ['value' => $mine['iqama'][$slot], 'source' => 'owner-default'] : ['value' => defaultsShippedIqama($country)[$slot], 'source' => 'app-default']);
    }
    return $out;
}

/** Sample users for the preview: a new one, one who chose, one who chose the very value that was the default, and one an older app wrote everything for. */
function defaultsPersonas(array $before): array
{
    $lim = defaultsLimits();
    $oldSize = $before['reading']['fontSize'] ?? $lim['reading']['fontSize']['default'];
    return [
        'new' => ['label' => 'مستخدم جديد', 'explicit' => []],
        'chose' => ['label' => 'مستخدم اختار حجم خط وسرعة ونمط تصفح', 'explicit' => ['reading' => ['fontSize' => 34, 'mode' => 'swipe'], 'playback' => ['speed' => 1.5]]],
        'chose-same' => ['label' => 'مستخدم اختار صراحةً القيمة نفسها التي كانت الافتراضية', 'explicit' => ['reading' => ['fontSize' => $oldSize, 'paper' => $before['reading']['paper'] ?? $lim['reading']['paperDefault']]]],
        'legacy' => ['label' => 'مستخدم قديم كتب له إصدار سابق كل حقول القراءة معًا', 'explicit' => ['reading' => ['fontSize' => $lim['reading']['fontSize']['default'], 'paper' => 'auto', 'mode' => 'scroll']]],
    ];
}

// ---- Validation and the public form --------------------------------------------------------------------------------------------------------

function defaultsProblems(array $payload): array
{
    $out = [];
    $s = defaultsStoreOf($payload);
    $try = static function (callable $check) use (&$out): void {
        try { $check(); } catch (InvalidArgumentException $failure) { $out[] = $failure->getMessage(); }
    };
    $try(static fn () => defaultsReadingValidate($s['reading']));
    $try(static fn () => defaultsMemorizeValidate($s['memorize']));
    $try(static fn () => defaultsPlaybackValidate($s['playback']));
    $try(static fn () => defaultsQiblaValidate($s['qibla']));
    $try(static fn () => defaultsRemindersValidate($s['reminders']));
    $try(static fn () => defaultsCalendarValidate($s['calendar']));
    foreach ($s['prayer'] as $country => $row) $try(static fn () => defaultsPrayerValidate(['country' => (string) $country] + (array) $row));
    foreach (defaultsRamadanProblems($payload) as $line) $out[] = $line;
    return $out;
}

function defaultsValidate(array $payload): void
{
    if (($problems = defaultsProblems($payload)) !== []) defaultsFail($problems[0]);
}

/** What readers receive: rebuilt from the fixed lists, so a stored value that does not pass them is dropped, not repaired. Null when nothing is set. */
function defaultsPublic(array $payload): ?array
{
    if (!isset($payload['library']['defaults'])) return null;
    $s = defaultsStoreOf($payload);
    $out = ['readerLevel' => DEFAULTS_READER_LEVEL];
    $guard = static function (callable $make): ?array {
        try { return $make(); } catch (InvalidArgumentException) { return null; }
    };
    foreach (['reading' => 'defaultsReadingValidate', 'memorize' => 'defaultsMemorizeValidate', 'playback' => 'defaultsPlaybackValidate', 'qibla' => 'defaultsQiblaValidate', 'reminders' => 'defaultsRemindersValidate'] as $k => $fn) {
        $v = $guard(static fn (): array => $fn($s[$k]));
        if ($v !== null && $v !== []) $out[$k] = $v;
    }
    $prayer = [];
    foreach ($s['prayer'] as $country => $row) {
        $v = $guard(static fn (): array => defaultsPrayerValidate(['country' => (string) $country] + (array) $row));
        if ($v !== null && count($v) > 1) $prayer[] = $v;
    }
    if ($prayer !== []) $out['prayer'] = $prayer;
    $cal = $guard(static fn (): array => defaultsCalendarValidate($s['calendar']));
    if ($cal !== null) {
        $c = [];
        if ($cal['hijriAdjust'] !== 0) $c['hijriAdjust'] = $cal['hijriAdjust'];
        if ($cal['hidden'] !== []) $c['hidden'] = $cal['hidden'];
        if ($cal['overrides'] !== []) $c['overrides'] = $cal['overrides'];
        if ($c !== []) $out['calendar'] = $c;
    }
    return count($out) > 1 ? $out : null;
}

function defaultsProject(array $payload): array
{
    $public = defaultsPublic($payload);
    if ($public === null) {
        unset($payload['library']['defaults']);
        if (isset($payload['library']) && $payload['library'] === []) unset($payload['library']);
    } else {
        $payload['library']['defaults'] = $public;
    }
    return $payload;
}
