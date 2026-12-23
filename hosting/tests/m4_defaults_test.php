<?php
declare(strict_types=1);

if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/../admin/defaults-m4.php';
require_once __DIR__ . '/../admin/m4-targets.php';

/*
 * M4-06 (REQ-017/018/021/023/024/052): the defaults the owner may set, the rules they keep, and what they never do.
 * Three kinds of evidence are kept apart: (1) the LIMITS are read out of the shipped Dart source, so a drift between app and dashboard fails here;
 * (2) the pinned FIXTURES (prayer-method angles, countries, Hijri dates) are the same file the Dart test checks against the shipped library;
 * (3) the SIMULATIONS (sample users, a sample day) which claim nothing about a device screen.
 */
function md(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function mdrefused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}

$lib = __DIR__ . '/../../apps/mobile/lib/';
$src = static fn (string $rel): string => (string) file_get_contents($lib . $rel);

// 1. The limits are the app's own -----------------------------------------------------------------------------------------------------------
$reading = $src('features/quran/application/reading_preferences.dart');
preg_match('/defaultReadingFontSize = (\d+)/', $reading, $d);
preg_match('/minReadingFontSize = (\d+)/', $reading, $mn);
preg_match('/maxReadingFontSize = (\d+)/', $reading, $mx);
$lim = defaultsLimits();
md((int) $d[1] === $lim['reading']['fontSize']['default'] && (int) $mn[1] === $lim['reading']['fontSize']['min'] && (int) $mx[1] === $lim['reading']['fontSize']['max'], 'font size limits match the app');
preg_match('/enum ReadingPaper \{ ([^}]+) \}/', $reading, $p);
preg_match('/enum ReadingMode \{ ([^}]+) \}/', $reading, $m);
md(array_map('trim', explode(',', $p[1])) === $lim['reading']['paper'] && array_map('trim', explode(',', $m[1])) === $lim['reading']['mode'], 'paper and mode lists match the app');
md(str_contains($reading, 'ReadingPaper.auto,') && preg_match('/defaultReadingMode = ReadingMode\.(\w+);/', $reading, $dm) === 1 && $dm[1] === $lim['reading']['modeDefault'], 'the app\'s own paper and mode defaults are auto and the whole page');
$memorize = $src('features/quran/application/memorization.dart');
preg_match('/enum MemorizeView \{ ([^}]+) \}/', $memorize, $v);
md(array_map('trim', explode(',', $v[1])) === $lim['memorize']['view'], 'memorising views match the app');
$screen = $src('features/quran/presentation/memorize_screen.dart');
$target = $lim['memorize']['target'];
md(str_contains($screen, "int _target = ref.read(startingDefaultsProvider).memorizeTarget ?? {$target['default']};") && str_contains($screen, "_target < {$target['max']}") && str_contains($screen, "_target > {$target['min']}")
    && preg_match('/MemorizeView _view =\s+MemorizeView\.values\.asNameMap\(\)\[[^\]]+\]\s*\?\?\s+MemorizeView\.' . $lim['memorize']['viewDefault'] . ';/', $screen) === 1, 'without published defaults the repeat target starts at 5 (1..50) and the view is the full one');
md(str_contains($src('core/content/library_defaults.dart'), "_whole(memorize['target'], {$target['min']}, {$target['max']})"), 'the app takes a published repeat target only inside the same limits');
preg_match('/playbackSpeeds = \[([^\]]+)\]/', $src('core/audio/playback_speeds.dart'), $s);
md(array_map('floatval', explode(',', $s[1])) === $lim['playback']['speeds'], 'playback speeds match the app');
md(defaultsIqamaSlotsMatchApp($src('features/prayer/domain/iqama.dart')), 'iqama slots and the largest gap match the app');
function defaultsIqamaSlotsMatchApp(string $iqama): bool
{
    return str_contains($iqama, 'maxIqamaMinutes = ' . DEFAULTS_IQAMA_MAX) && preg_match('/PrayerSlot\.fajr,\s*PrayerSlot\.dhuhr,\s*PrayerSlot\.asr,\s*PrayerSlot\.maghrib,\s*PrayerSlot\.isha,/', $iqama) === 1
        && str_contains($iqama, 'fajr: 25') && str_contains($iqama, 'fajr: 20') && defaultsShippedIqama('AE')['fajr'] === 25 && defaultsShippedIqama('EG')['fajr'] === 20;
}
// the country table in the app's source is the dashboard's table
$method = $src('features/prayer/domain/prayer_method.dart');
preg_match('/forCountry\(String country\) => switch \(country\) \{(.*?)\n  \};/s', $method, $body);
$fromApp = [];
foreach (explode("\n", trim($body[1])) as $line) {
    if (!preg_match("/^\s*((?:'[A-Z]{2}'(?: \|\| )?)+) => (\w+),/", $line, $mm)) continue;
    preg_match_all("/'([A-Z]{2})'/", $mm[1], $cs);
    foreach ($cs[1] as $c) $fromApp[$c] = $mm[2];
}
md(count($fromApp) === 32, 'read the app\'s country table (' . count($fromApp) . ' countries)');
foreach ($fromApp as $c => $name) md(defaultsShippedMethod($c) === $name, "$c follows $name in the app and on the dashboard");
foreach (defaultsCountries() as $c) md(isset($fromApp[$c]) ? defaultsShippedMethod($c) === $fromApp[$c] : defaultsShippedMethod($c) === 'muslimWorldLeague', "$c: a country the app does not list follows the Muslim World League");

// 2. The fixtures ---------------------------------------------------------------------------------------------------------------------------
$fx = json_decode((string) file_get_contents(__DIR__ . '/fixtures/prayer-method-fixtures.json'), true, 32, JSON_THROW_ON_ERROR);
md(array_keys($fx['methods']) === array_keys(defaultsMethods()), 'every shipped method has a fixture and nothing else');
foreach (defaultsMethods() as $name => $row) md((float) $fx['methods'][$name]['fajrAngle'] === (float) $row['fajr'] && (float) $fx['methods'][$name]['ishaAngle'] === (float) $row['isha'] && (int) $fx['methods'][$name]['ishaInterval'] === $row['interval'], "$name matches its fixture");
foreach ($fx['countries'] as $c => $name) md(defaultsShippedMethod($c) === $name, "$c matches the pinned country table");
md(array_keys($fx['countries']) === defaultsCountries(), 'the pinned country list is the dashboard list');
md($fx['iqamaAE'] === defaultsShippedIqama('AE') && $fx['iqamaDefault'] === defaultsShippedIqama('EG'), 'the iqama gaps match the pinned ones');
foreach ($fx['hijri'] as $date => $h) md(defaultsHijri($date) === ($h === null ? null : ['year' => $h['year'], 'month' => $h['month'], 'day' => $h['day']]), "the Hijri date of $date matches the app's (pinned)");
foreach ([[1448, 9, 1, '2027-02-08'], [1448, 10, 1, '2027-03-09'], [1448, 12, 10, '2027-05-16'], [1449, 1, 1, '2027-06-06']] as [$y, $mo, $da, $g]) md(defaultsGregorian($y, $mo, $da) === $g, "Hijri $y-$mo-$da is $g");
$roundTrip = true;
for ($y = 1440; $y <= 1470; $y++) for ($mo = 1; $mo <= 12; $mo++) for ($da = 1; $da <= 29; $da++) {
    $g = defaultsGregorian($y, $mo, $da);
    if ($g === null || defaultsHijri($g) !== ['year' => $y, 'month' => $mo, 'day' => $da]) $roundTrip = false;
}
md($roundTrip, 'Hijri ↔ Gregorian round trip over thirty years');
md(defaultsGregorian(1448, 9, 31) === null && defaultsGregorian(1448, 13, 1) === null, 'a day that does not exist is not invented');

// 3. Reading, memorising, playback (REQ-017/018/052) -----------------------------------------------------------------------------------------
md(defaultsReadingValidate(['fontSize' => '30', 'paper' => 'warm', 'mode' => 'swipe']) === ['fontSize' => 30, 'paper' => 'warm', 'mode' => 'swipe'], 'a valid reading default');
md(defaultsReadingValidate(['fontSize' => '27', 'paper' => 'auto', 'mode' => 'page']) === [] && defaultsReadingValidate(['mode' => 'scroll']) === ['mode' => 'scroll'], 'the app\'s own value is not stored as a default');
md(defaultsReadingValidate(['fontSize' => '', 'paper' => '', 'mode' => '']) === [], 'empty means «keep the app\'s own»');
foreach (['19', '41', '27.5', 'x', '-1'] as $bad) mdrefused(fn () => defaultsReadingValidate(['fontSize' => $bad]), 'حجم الخط');
mdrefused(fn () => defaultsReadingValidate(['paper' => 'neon']), 'غير مدعومة');
mdrefused(fn () => defaultsReadingValidate(['mode' => 'carousel']), 'غير مدعومة');
mdrefused(fn () => defaultsReadingValidate(['fontSize' => '30', 'theme' => 'dark']), 'ليس من إعدادات');
md(defaultsMemorizeValidate(['target' => '10', 'view' => 'firstWord']) === ['target' => 10, 'view' => 'firstWord'], 'a valid memorising default');
foreach (['0', '51', 'x'] as $bad) mdrefused(fn () => defaultsMemorizeValidate(['target' => $bad]), 'عدد التكرار');
mdrefused(fn () => defaultsMemorizeValidate(['view' => 'audio']), 'غير مدعوم');
mdrefused(fn () => defaultsMemorizeValidate(['progress' => '3']), 'ليس من إعدادات');
md(defaultsPlaybackValidate(['speed' => '1.25']) === ['speed' => 1.25] && defaultsPlaybackValidate(['speed' => '1']) === [], 'a valid playback speed; the app\'s own is not stored');
foreach (['0.5', '3', 'fast'] as $bad) mdrefused(fn () => defaultsPlaybackValidate(['speed' => $bad]), 'سرعات التطبيق');
mdrefused(fn () => defaultsPlaybackValidate(['speed' => '1.5', 'position' => '10']), 'ليس من إعدادات');

// 4. Prayer by region (REQ-021) -----------------------------------------------------------------------------------------------------------------
md(defaultsPrayerValidate(['country' => 'eg', 'method' => 'muslimWorldLeague', 'iqama' => ['fajr' => '25'], 'hanafiAsr' => '1']) === ['country' => 'EG', 'method' => 'muslimWorldLeague', 'iqama' => ['fajr' => 25], 'hanafiAsr' => true], 'a valid regional default');
md(defaultsPrayerValidate(['country' => 'EG', 'method' => 'egyptian', 'iqama' => ['fajr' => '20']]) === ['country' => 'EG'], 'the country\'s own method and gaps are not stored');
md(defaultsAllowedMethods('EG') === ['egyptian', 'muslimWorldLeague', 'moonsightingCommittee'] && defaultsAllowedMethods('FR')[0] === 'france', 'allowed: the country\'s authority and the two general methods');
mdrefused(fn () => defaultsPrayerValidate(['country' => 'EG', 'method' => 'karachi']), 'ليست طريقة جهة');
mdrefused(fn () => defaultsPrayerValidate(['country' => 'EG', 'method' => 'madeUp']), 'ليست من طرق التطبيق');
mdrefused(fn () => defaultsPrayerValidate(['country' => 'ZZ', 'method' => 'muslimWorldLeague']), 'غير موجودة');
mdrefused(fn () => defaultsPrayerValidate(['country' => 'EG', 'iqama' => ['fajr' => '61']]), 'فاصل الإقامة');
mdrefused(fn () => defaultsPrayerValidate(['country' => 'EG', 'iqama' => ['sunrise' => '5']]), 'ليس من إعدادات');
mdrefused(fn () => defaultsPrayerValidate(['country' => 'EG', 'latitude' => '30']), 'ليس من إعدادات');
mdrefused(fn () => defaultsPrayerValidate(['country' => 'EG', 'hanafiAsr' => 'maybe']), 'نعم أو لا');
$payload = defaultsPrayerSet(['reciters' => []], ['country' => 'AE', 'method' => 'muslimWorldLeague', 'iqama' => ['isha' => '25']]);
md($payload['library']['defaults']['prayer']['AE'] === ['method' => 'muslimWorldLeague', 'iqama' => ['isha' => 25]] && $payload['reciters'] === [], 'saved in the draft, the rest of the payload untouched');
$f = defaultsPrayerFor($payload, 'AE');
md($f['method'] === 'muslimWorldLeague' && $f['iqama']['isha'] === 25 && $f['iqama']['fajr'] === 25 && $f['fixture']['fajr'] === 18.0 && $f['own'] === true, 'the effective regional default carries the method fixture and keeps the app\'s other gaps');
md(!isset(defaultsPrayerRemove($payload, 'ae')['library']), 'removing the only default removes the key');
md(defaultsPrayerFor([], 'AE')['method'] === 'dubai' && defaultsPrayerFor([], 'AE')['own'] === false, 'with no default the app\'s own method applies');

// 5. Qibla guidance (REQ-023) -------------------------------------------------------------------------------------------------------------------
md(defaultsQiblaValidate(['guidanceAr' => 'ضع الهاتف أفقيًا', 'guidanceEn' => 'Hold the phone flat']) === ['guidanceAr' => 'ضع الهاتف أفقيًا', 'guidanceEn' => 'Hold the phone flat'], 'a guidance line');
foreach (['bearing', 'latitude', 'longitude', 'direction', 'sensor', 'degrees'] as $field) mdrefused(fn () => defaultsQiblaValidate([$field => '120']), 'ليس من إعدادات');
mdrefused(fn () => defaultsQiblaValidate(['guidanceAr' => str_repeat('ا', 241)]), 'حتى');
mdrefused(fn () => defaultsQiblaValidate(['guidanceEn' => 'see https://example.org']), 'بلا وسوم ولا روابط');
mdrefused(fn () => defaultsQiblaValidate(['guidanceEn' => '<b>turn</b>']), 'بلا وسوم ولا روابط');
mdrefused(fn () => defaultsQiblaValidate(['guidanceAr' => "\xC3\x28"]), 'حتى');

// 6. The Hijri calendar (REQ-024) -------------------------------------------------------------------------------------------------------------------
md(defaultsCalendarValidate(['hijriAdjust' => '-1', 'hidden' => ['ashura'], 'overrides' => [['id' => 'eid-al-fitr', 'hijriYear' => '1448', 'gregorian' => '2027-03-11']]])
    === ['hijriAdjust' => -1, 'hidden' => ['ashura'], 'overrides' => [['id' => 'eid-al-fitr', 'hijriYear' => 1448, 'gregorian' => '2027-03-11']]], 'a valid calendar default');
foreach (['3', '-3', 'x'] as $bad) mdrefused(fn () => defaultsCalendarValidate(['hijriAdjust' => $bad]), 'يوم أو يومان');
mdrefused(fn () => defaultsCalendarValidate(['hidden' => ['laylat-al-qadr']]), 'مناسبة غير معروفة');
mdrefused(fn () => defaultsOverrideValidate(['id' => 'eid-al-fitr', 'hijriYear' => '1448', 'gregorian' => '2027-03-14']), 'أكثر من يومين');
mdrefused(fn () => defaultsOverrideValidate(['id' => 'eid-al-fitr', 'hijriYear' => '1448', 'gregorian' => '2027-02-30']), 'يومًا حقيقيًا');
mdrefused(fn () => defaultsOverrideValidate(['id' => 'eid-al-fitr', 'hijriYear' => '1300', 'gregorian' => '2027-03-10']), 'السنة الهجرية');
mdrefused(fn () => defaultsOverrideValidate(['id' => 'mawlid', 'hijriYear' => '1448', 'gregorian' => '2026-08-25']), 'مناسبة غير معروفة');
mdrefused(fn () => defaultsOverrideValidate(['id' => 'eid-al-fitr', 'hijriYear' => '1448', 'gregorian' => '2027-03-10', 'month' => '9']), 'ليس من إعدادات');
mdrefused(fn () => defaultsCalendarValidate(['overrides' => [['id' => 'ashura', 'hijriYear' => 1449, 'gregorian' => '2027-06-15'], ['id' => 'ashura', 'hijriYear' => 1449, 'gregorian' => '2027-06-14']]]), 'تاريخان');
// Ramadan journey dates (the key the installed app already reads): within three days of the tabular start
md(defaultsRamadanProblems(['app' => ['ramadan' => ['start' => '2027-02-09']]]) === [] && defaultsRamadanProblems([]) === [] && defaultsRamadanProblems(['app' => ['ramadan' => ['show_from' => '2027-01-01']]]) === [], 'a start close to the calendar is fine; no start, nothing to check');
md(count(defaultsRamadanProblems(['app' => ['ramadan' => ['start' => '2027-02-14']]])) === 1 && count(defaultsRamadanProblems(['app' => ['ramadan' => ['start' => '2027-01-20']]])) === 1, 'a start far from the calendar is refused');
$cal = defaultsCalendarSet([], ['hijriAdjust' => '1', 'hidden' => ['ashura'], 'overrides' => [['id' => 'eid-al-fitr', 'hijriYear' => '1448', 'gregorian' => '2027-03-11']]]);
$dates = defaultsOccasionDates($cal, '2027-02-01');
$byId = [];
foreach ($dates as $r) $byId[$r['id']] ??= $r;   // the first one coming up
md($byId['ramadan-start']['date'] === '2027-02-07' && $byId['ramadan-start']['source'] === 'shifted', 'with a +1 shift the Hijri day arrives one Gregorian day earlier');
md($byId['eid-al-fitr']['date'] === '2027-03-11' && $byId['eid-al-fitr']['source'] === 'owner-date', 'a date the owner gave after sighting beats the shift');
md($byId['ashura']['hidden'] === true && $byId['arafah']['hidden'] === false, 'hidden occasions are marked, not removed');
md(defaultsHijriShifted('2027-02-07', 1) === ['year' => 1448, 'month' => 9, 'day' => 1] && defaultsHijriShifted('2027-02-07', 0) === ['year' => 1448, 'month' => 8, 'day' => 30], 'the shifted Hijri date of a day');

// 7. A choice the user made stays theirs ----------------------------------------------------------------------------------------------------
$base = defaultsSetSimple(defaultsSetSimple(defaultsSetSimple([], 'reading', ['fontSize' => 32, 'paper' => 'warm']), 'memorize', ['target' => 10]), 'playback', ['speed' => 1.25]);
$base = defaultsPrayerSet($base, ['country' => 'EG', 'method' => 'muslimWorldLeague', 'iqama' => ['fajr' => '30']]);
$was = [];
$persona = defaultsPersonas(defaultsStoreOf($was));
$new = defaultsEffective($base, $persona['new']['explicit'], 'EG');
md($new['reading.fontSize'] === ['value' => 32, 'source' => 'owner-default'] && $new['reading.mode'] === ['value' => 'page', 'source' => 'app-default'] && $new['playback.speed']['value'] === 1.25 && $new['prayer.method']['value'] === 'muslimWorldLeague' && $new['prayer.iqama.fajr']['value'] === 30 && $new['prayer.iqama.dhuhr']['value'] === 15, 'a new user gets the owner\'s defaults, then the app\'s own');
$chose = defaultsEffective($base, $persona['chose']['explicit'], 'EG');
md($chose['reading.fontSize'] === ['value' => 34, 'source' => 'user'] && $chose['reading.mode']['value'] === 'swipe' && $chose['reading.paper']['value'] === 'warm' && $chose['playback.speed'] === ['value' => 1.5, 'source' => 'user'], 'a user who chose keeps every choice; the rest follow the defaults');
$same = defaultsEffective($base, ['reading' => ['fontSize' => 27, 'paper' => 'auto']], 'EG');
md($same['reading.fontSize'] === ['value' => 27, 'source' => 'user'] && $same['reading.paper'] === ['value' => 'auto', 'source' => 'user'], 'a user who chose the very value that was the default is not moved by a new default');
$legacy = defaultsEffective($base, $persona['legacy']['explicit'], 'EG');
md($legacy['reading.fontSize']['source'] === 'user' && $legacy['reading.paper']['source'] === 'user' && $legacy['reading.mode']['source'] === 'user', 'a group an older app wrote whole counts as chosen for every field');
$prayerChoice = defaultsEffective($base, ['prayer' => ['method' => 'karachi'], 'iqama' => ['fajr' => 10]], 'EG');
md($prayerChoice['prayer.method'] === ['value' => 'karachi', 'source' => 'user'] && $prayerChoice['prayer.iqama.fajr'] === ['value' => 10, 'source' => 'user'] && $prayerChoice['prayer.iqama.isha']['source'] === 'app-default', 'a chosen method and gap stay; the others follow');
md(defaultsEffective($base, [], '')['reading.fontSize']['value'] === 32 && !isset(defaultsEffective($base, [], '')['prayer.method']), 'without a country there is no regional setting at all (no location is read)');

// 8. What readers receive -----------------------------------------------------------------------------------------------------------------------
md(defaultsPublic([]) === null && defaultsPublic(defaultsSetSimple([], 'reading', [])) === null, 'nothing set means nothing published');
$public = defaultsPublic($base);
md($public['readerLevel'] === DEFAULTS_READER_LEVEL && $public['reading'] === ['fontSize' => 32, 'paper' => 'warm'] && $public['prayer'][0]['country'] === 'EG' && $public['playback'] === ['speed' => 1.25], 'the public form carries the validated defaults and the reader level');
md(!isset($public['calendar']) && !isset($public['ramadan']) && !str_contains(json_encode($public), 'app'), 'the Ramadan journey dates stay in app.ramadan, not here');
$tampered = $base;
$tampered['library']['defaults']['reading']['fontSize'] = 999;
$tampered['library']['defaults']['prayer']['EG']['method'] = 'karachi';
$tampered['library']['defaults']['qibla'] = ['bearing' => 90];
$tampered['library']['defaults']['calendar'] = ['hijriAdjust' => 9];
$t = defaultsPublic($tampered);
md(!isset($t['reading']) && !isset($t['qibla']) && !isset($t['calendar']) && !isset($t['prayer']), 'a stored value that fails the lists is dropped, not repaired');
md(count(defaultsProblems($tampered)) >= 4, 'and the problems are all named for the owner');
md(defaultsProject($base)['library']['defaults'] === $public && !isset(defaultsProject(['library' => ['defaults' => ['reading' => ['fontSize' => 999]]]])['library']), 'the feed projection');
md(array_keys(defaultsStoreOf($base)) === ['reading', 'memorize', 'playback', 'prayer', 'qibla', 'reminders', 'calendar'], 'the store has no theme and no notification consent');

// 9. The preview facts --------------------------------------------------------------------------------------------------------------------------
$draft = defaultsCalendarSet($base, ['hijriAdjust' => '1', 'hidden' => [], 'overrides' => []]);
$draft['app']['ramadan'] = ['start' => '2027-02-09'];
$c = defaultsM4Changes($draft, [], '2027-02-07');
md($c['today']['before'] === '1448-08-30' && $c['today']['after'] === '1448-09-01', 'the sample day shows the Hijri date before and after the shift');
$ids = array_column(m4ReleaseNeeds(), 'id');
md($c['releaseNeeds'] === ['reader-defaults', 'regional-prayer-defaults', 'calendar-overrides'] && array_diff($c['releaseNeeds'], $ids) === [], 'what needs an app release is listed and exists in the table');
md(array_keys($c['personas']) === ['new', 'chose', 'chose-same', 'legacy'], 'four sample users');
$newChanges = array_column($c['personas']['new']['changes'], null, 'setting');
md($newChanges['reading.fontSize']['before'] === 27 && $newChanges['reading.fontSize']['after'] === 32 && $newChanges['prayer.method']['after'] === 'muslimWorldLeague', 'a new user sees the change');
md($c['personas']['chose']['changes'] !== [] && !in_array('reading.fontSize', array_column($c['personas']['chose']['changes'], 'setting'), true) && in_array('reading.fontSize', $c['personas']['chose']['keptAsChosen'], true), 'a user who chose sees the font size stay and is told so');
md($c['personas']['legacy']['changes'] === [] || !in_array('reading.fontSize', array_column($c['personas']['legacy']['changes'], 'setting'), true), 'a legacy group does not move');
md($c['regions'][0]['country'] === 'EG' && $c['regions'][0]['after']['fixture']['fajr'] === 18.0, 'the region shows its method fixture');
md($c['ramadan']['changed'] === true && $c['ramadan']['reachesInstalledApp'] === true, 'the Ramadan journey dates are flagged as reaching the installed app');
$stays = implode(' ', $c['stays']);
foreach (['ثيم رمضان', 'الإشعارات', 'القبلة', 'صوت يعمل الآن'] as $needle) md(str_contains($stays, $needle), "what stays fixed mentions: $needle");
md(defaultsM4Changes($base, $base, '2027-02-07')['releaseNeeds'] === [] && defaultsM4Changes($base, $base, '2027-02-07')['personas']['new']['changes'] === [], 'no difference, no change');

// 10. Separation: the calendar touches no theme and no notification setting ----------------------------------------------------------------
$withTheme = ['appearance' => ['theme' => 'ramadan', 'sections' => [['id' => 'hadith']]], 'notifications' => ['consent' => true], 'library' => ['articles' => []]];
$after = defaultsCalendarSet($withTheme, ['hijriAdjust' => '2', 'hidden' => ['ashura'], 'overrides' => []]);
md($after['appearance'] === $withTheme['appearance'] && $after['notifications'] === $withTheme['notifications'] && $after['library']['articles'] === [], 'a calendar change leaves the theme, the notification consent and the library as they were');
$themeOnly = $after;
$themeOnly['appearance']['theme'] = 'regular';
md(defaultsStoreOf($themeOnly) === defaultsStoreOf($after) && defaultsPublic($themeOnly) === defaultsPublic($after), 'a theme change leaves the calendar defaults as they were');
// ---- M6-06: where reminders on the phone begin (REQ-056) -------------------------------------------------------------------------------
$set = static fn (array $in): array => defaultsSetSimple($base, 'reminders', defaultsRemindersValidate($in));
$r = $set(['times' => ['wirdMinutes' => '20:15', 'beforePrayerMinutes' => '15', 'bedtimeMinutes' => ''], 'texts' => ['adhkar' => ['ar' => 'أذكارك بانتظارك', 'en' => 'Your adhkar are waiting']]]);
md(defaultsPublic($r)['reminders'] === ['times' => ['wirdMinutes' => 1215], 'texts' => ['adhkar' => ['ar' => 'أذكارك بانتظارك', 'en' => 'Your adhkar are waiting']]], 'a time and a line reach readers; the app\'s own value is not stored');
foreach ([['times' => ['adhan' => '1']], ['times' => ['wird' => 'true']], ['enabled' => true], ['texts' => ['dua' => ['ar' => 'x', 'en' => 'x']]]] as $i => $bad) mdrefused(fn () => defaultsRemindersValidate($bad), 'المدعومة');
foreach ([['times' => ['wirdMinutes' => '24:00']], ['times' => ['wirdMinutes' => '1440']], ['times' => ['beforePrayerMinutes' => '90']]] as $i => $bad) { $no = false; try { defaultsRemindersValidate($bad); } catch (InvalidArgumentException) { $no = true; } md($no, "a time outside its range is refused ($i)"); }
mdrefused(fn () => defaultsRemindersValidate(['texts' => ['kahf' => ['ar' => 'نص', 'en' => '']]]), 'معًا');
mdrefused(fn () => defaultsRemindersValidate(['texts' => ['kahf' => ['ar' => 'https://x.y', 'en' => 'x']]]), 'روابط');
$bad = $r;
$bad['library']['defaults']['reminders']['times']['adhan'] = true;
md(!isset(defaultsPublic($bad)['reminders']), 'a stored switch is dropped with the whole part, never passed on');
md(defaultsM4Needs($r, $base) === ['reminder-defaults'], 'the preview says a newer app is needed');
$dart = (string) file_get_contents(__DIR__ . '/../../apps/mobile/lib/features/reminders/domain/reminder_settings.dart');
md(array_column(DEFAULTS_REMINDER_TIMES, 'default') === [15, 22 * 60 + 30, 21 * 60, 20 * 60, 23 * 60, 6 * 60], 'the shipped times');
md(str_contains($dart, 'defaultWirdMinutes = 21 * 60') && str_contains($dart, 'defaultJourneyMinutes = 20 * 60') && str_contains((string) file_get_contents(__DIR__ . '/../../apps/mobile/lib/features/worship/domain/worship_moment.dart'), 'defaultBedtimeMinutes = 22 * 60 + 30'), 'the times shown as the app\'s are the app\'s');
foreach (['ar' => 0, 'en' => 1] as $l => $i) { $arb = json_decode((string) file_get_contents(__DIR__ . "/../../apps/mobile/lib/core/localization/arb/app_$l.arb"), true);
    md(array_column(DEFAULTS_REMINDER_TEXTS, $i) === [$arb['reminderPrayerBody'], $arb['reminderIqamaBody'], $arb['reminderAfterBody'], $arb['reminderAdhkarBody'], $arb['reminderKahfBody']], "and so are the lines ($l)"); }
echo "m4 defaults (REQ-017/018/021/023/024/052): all checks passed\n";
