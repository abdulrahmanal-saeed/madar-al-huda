<?php
declare(strict_types=1);

if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/../admin/worship-m4.php';
require_once __DIR__ . '/../admin/m4-targets.php';

/*
 * M4-07 (REQ-025/026/027/028/029/030): the rules the owner's worship content keeps, and what they never do.
 * Three kinds of evidence are kept apart: (1) the LIMITS and the zakat constants are read out of the shipped Dart source; (2) the DATA rules
 * run on invented payloads; (3) the SIMULATIONS (sample devices, an invented zakat amount) which claim nothing about a device screen.
 */
function mw(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function mwrefused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}
function mwtext(array $problems): string
{
    return implode(' | ', $problems);
}

$lib = __DIR__ . '/../../apps/mobile/lib/';
$src = static fn (string $rel): string => (string) file_get_contents($lib . $rel);
$today = '2027-03-01';

// 1. The limits are the app's own ------------------------------------------------------------------------------------------------------------
$tasbih = $src('features/tasbih/application/tasbih_controller.dart');
preg_match('/tasbihGoals = \[([^\]]+)\]/', $tasbih, $g);
mw(array_map('intval', explode(',', $g[1])) === worshipLimits()['tasbih']['goals'], 'tasbih goals match the app');
mw(substr_count($tasbih, "(ar: '") + 1 === worshipLimits()['tasbih']['phrases'], 'tasbih phrase count (six phrases and the bare counter) matches the app');
mw(str_contains($tasbih, "read('phrase', 0,") && str_contains($tasbih, "read('goal', 33,"), 'the app starts a counter on phrase 0 and goal 33');
$plan = $src('features/worship/data/daily_reading_plan.dart');
mw(str_contains($plan, 'totalPages = 604') && str_contains($plan, '_initial = (pagesPerSession: 20, pagesRead: 0)') && worshipLimits()['khatma']['pages'] === ['min' => 1, 'max' => 604, 'default' => 20], 'khatma pages and the starting pace match the app');
mw(str_contains($plan, 'RangeError.checkValueInInterval(pagesPerSession, 1, totalPages)'), 'the app accepts a pace of 1..604');
$zakat = $src('features/zakat/domain/zakat.dart');
mw(str_contains($zakat, 'goldNisabGrams = 85.0') && str_contains($zakat, 'silverNisabGrams = 595.0') && str_contains($zakat, 'zakatRate = 0.025'), 'zakat constants match the app');
mw(str_contains($zakat, 'input.pureGoldGrams * input.goldPrice') && str_contains($zakat, 'positive * zakatRate'), 'the app\'s zakat arithmetic is the one the preview example ports');
mw(str_contains($zakat, 'gold21 * 21 / 24') && str_contains($zakat, 'gold18 * 18 / 24'), 'karat purity as in the app');
require_once __DIR__ . '/../admin/content.php';
mw(array_keys(topics()) === WORSHIP_DUA_TOPICS, 'the dua topics are the content editor\'s');
$counts = worshipAyahCounts();
mw(count($counts) === 114 && array_sum($counts) === 6236 && $counts[0] === 7 && $counts[1] === 286 && $counts[113] === 6, 'the ground truth: 114 surahs, 6236 verses');

// 2. A small library ---------------------------------------------------------------------------------------------------------------------------
$entry = static fn (string $id, array $more = []): array => ['id' => $id, 'title' => ['ar' => "ذكر $id", 'en' => "Dhikr $id"]] + $more;
$base = [
    'adhkar' => [
        'daily' => ['entries' => [$entry('a', ['hadith' => 11]), $entry('b', ['source' => ['ar' => 'رواه مسلم']]), $entry('c', ['hadith' => 33, 'quran' => [[2, 255, 255]]])],
            'groups' => [['id' => 'morning', 'entries' => ['a', 'b', 'c']], ['id' => 'evening', 'entries' => ['b', 'c']]]],
        'merits' => [$entry('m1', ['hadith' => 7]), $entry('m2', ['variants' => [['hadith' => 8], ['hadith' => 9]]])],
        'hisn' => ['chapterTitles' => [['ar' => 'باب', 'en' => 'Chapter']], 'topics' => [
            ['id' => 'home', 'title' => ['ar' => 'الدخول', 'en' => 'Home'], 'chapterIds' => [0], 'hadiths' => [5]],
            ['id' => 'travel', 'title' => ['ar' => 'السفر', 'en' => 'Travel'], 'chapterIds' => [], 'hadiths' => [], 'entries' => [['id' => 'own-1', 'title' => ['ar' => 'دعاء السفر', 'en' => 'Travel dua'], 'wording' => ['ar' => 'نص'], 'source' => ['ar' => 'رواه الترمذي']]]],
        ]],
    ],
    'duas' => ['forgiveness' => [[2, 286, 286], [3, 8, 8]], 'guidance' => [[1, 6, 7]]],
    'dailyDuas' => [['id' => 'dd1', 'title' => ['ar' => 'دعاء', 'en' => 'Dua'], 'wording' => ['ar' => 'اللهم', 'en' => 'O Allah'], 'source' => ['ar' => 'البخاري', 'en' => 'Bukhari']]],
    'library' => ['names' => [['id' => 'n1', 'number' => 1, 'title' => ['ar' => 'الله', 'en' => 'Allah'], 'body' => ['ar' => 'اسم الذات', 'en' => 'The name'], 'source' => 'https://example.org/names/1']]],
];
$items = worshipItems($base);
mw(array_keys($items) === ['dhikr:a', 'dhikr:b', 'dhikr:c', 'merit:m1', 'merit:m2', 'hisn:home', 'hisn:travel', 'dua:forgiveness:2:286-286', 'dua:forgiveness:3:8-8', 'dua:guidance:1:6-7', 'dailyDua:dd1', 'name:n1'], 'every worship item has a stable key (' . implode(',', array_keys($items)) . ')');
$a1 = worshipFingerprint(['id' => 'x', 'title' => ['ar' => 'ب', 'en' => 'b']]);
mw($a1 === worshipFingerprint(['title' => ['en' => 'b', 'ar' => 'ب'], 'id' => 'x']) && $a1 !== worshipFingerprint(['id' => 'x', 'title' => ['ar' => 'ب', 'en' => 'c']]), 'the fingerprint ignores key order and sees every edit');
mw(worshipFingerprint(['l' => [1, 2]]) !== worshipFingerprint(['l' => [2, 1]]), 'a list\'s order is part of what it is');
$legacy = $base;
unset($legacy['adhkar']['hisn']['topics'][0]['id']);
mw(array_key_exists('hisn:' . worshipHisnId($legacy['adhkar']['hisn']['topics'][0]), worshipItems($legacy)) && str_starts_with(worshipHisnId($legacy['adhkar']['hisn']['topics'][0]), 't-'), 'a topic without an id is known by its title until an id is assigned');

// 3. Source, references and eligibility (REQ-026, REQ-028) ---------------------------------------------------------------------------------------
mw(worshipProblems($base, $base, $today) === [], 'the live library, untouched, has nothing to answer for');
foreach ($items as $key => $row) mw(worshipItemProblems($row['kind'], $row['item']) === [], "$key: sources and references are in order");
$p = worshipItemProblems('dhikr', $entry('z'));
mw(count($p) === 1 && str_contains($p[0], 'بلا مصدر'), 'a dhikr with no hadith, no variants and no source line is refused');
mw(worshipItemProblems('dhikr', $entry('z', ['source' => ['en' => 'Muslim']])) === [] && worshipItemProblems('dhikr', $entry('z', ['variants' => [['hadith' => 4]]])) === [], 'a source line in either language, or hadith variants, is a source');
mw(worshipItemProblems('dhikr', $entry('z', ['variants' => [['hadith' => 0]]])) !== [] && worshipItemProblems('dhikr', $entry('z', ['hadith' => -5])) !== [], 'a hadith number must be positive');
$p = worshipItemProblems('merit', $entry('z'));
mw(count($p) === 1 && str_contains($p[0], 'الفضيلة') && str_contains($p[0], 'بلا مصدر'), 'a merit without a source is refused, as a merit');
mw(worshipItemProblems('dhikr', $entry('z', ['hadith' => 1, 'quran' => [[2, 300, 301]]])) !== [], 'a verse range past the surah is refused');
foreach ([[0, 1, 1], [115, 1, 1], [2, 0, 1], [2, 10, 5], [114, 1, 7], [2, 287, 287], [2, 1], ['2', 1, 1]] as $bad) mw(worshipItemProblems('dua', $bad) !== [], 'a dua reference ' . json_encode($bad) . ' is refused (missing or outside the surah)');
mw(worshipItemProblems('dua', [114, 1, 6]) === [] && worshipItemProblems('dua', [2, 286, 286]) === [] && worshipItemProblems('dua', [1, 1, 7]) === [], 'the edges of the Mushaf are fine');
mw(worshipItemProblems('dailyDua', ['id' => 'x', 'wording' => ['ar' => 'a', 'en' => 'b'], 'source' => ['ar' => 'م']]) !== [] && worshipItemProblems('dailyDua', ['id' => 'x', 'wording' => ['ar' => 'a'], 'source' => ['ar' => 'م', 'en' => 'm']]) !== [], 'a daily dua needs wording and source in both languages');
foreach (['', 'http://example.org/x', 'javascript:alert(1)', 'https://u:p@example.org/x', 'ftp://example.org', 'example.org'] as $url) {
    mw(worshipItemProblems('name', ['id' => 'n', 'title' => ['ar' => 'ن', 'en' => 'n'], 'body' => ['ar' => 'م'], 'source' => $url]) !== [], 'a name\'s source «' . $url . '» is refused');
}
mw(worshipItemProblems('name', ['id' => 'n', 'title' => ['ar' => 'ن', 'en' => 'n'], 'body' => ['ar' => ''], 'source' => 'https://example.org/x']) !== [], 'a name needs its meaning');
mw(worshipItemProblems('hisn', ['id' => 'h', 'title' => ['ar' => 'م', 'en' => 'm'], 'chapterIds' => [], 'hadiths' => []]) !== [], 'a Hisn topic with no reference and no own text is refused');
mw(worshipItemProblems('hisn', ['id' => 'h', 'title' => ['ar' => 'م', 'en' => 'm'], 'chapterIds' => [], 'hadiths' => [], 'entries' => [['id' => 'o', 'wording' => ['ar' => 'ن']]]]) !== [], 'an own Hisn text with no source is refused');

// 3b. A publication that changes things must carry approvals ------------------------------------------------------------------------------------
$draft = $base;
$draft['adhkar']['daily']['entries'][0]['title']['ar'] = 'ذكر معدَّل';
$draft['duas']['forgiveness'][] = [2, 255, 255];
$draft['library']['names'][0]['body']['ar'] = 'معنى جديد';
$draft['adhkar']['merits'][] = $entry('m3');
$changed = worshipChangedItems($draft, $base);
mw(array_keys($changed) === ['dhikr:a', 'merit:m3', 'dua:forgiveness:2:255-255', 'name:n1'], 'only the changed or new items need review (' . implode(',', array_keys($changed)) . ')');
$blockers = mwtext(worshipProblems($draft, $base, $today));
mw(str_contains($blockers, 'الذكر «ذكر معدَّل»: غير معتمد') && str_contains($blockers, 'الدعاء القرآني') && str_contains($blockers, 'الاسم «الله»: غير معتمد') && str_contains($blockers, 'الفضيلة') && str_contains($blockers, 'بلا مصدر'), 'each unreviewed item is named and the merit\'s missing source too');
mw(!str_contains($blockers, 'ذكر b') && !str_contains($blockers, 'ذكر c'), 'items this publication does not change are not asked for anything');
mwrefused(fn () => worshipApprove($draft, 'merit:m3', 'owner', 1), 'لا يُعتمد عنصر ناقص المرجع');
mwrefused(fn () => worshipApprove($draft, 'dhikr:nope', 'owner', 1), 'غير موجود');
mwrefused(fn () => worshipApprove($draft, 'dhikr:a', '', 1), 'المعتمِد');
$draft['adhkar']['merits'][2]['hadith'] = 12;
foreach (['dhikr:a', 'merit:m3', 'dua:forgiveness:2:255-255', 'name:n1'] as $key) $draft = worshipApprove($draft, $key, 'owner', 100);
mw(worshipProblems($draft, $base, $today) === [], 'with every changed item sourced and approved, nothing blocks');
mw(worshipEligibility($draft, 'dhikr:a') === ['eligible' => true, 'reason' => null], 'an approved, sourced item is eligible (REQ-205 relies on this in M5; nothing is scheduled here)');
mw(worshipEligibility($draft, 'dhikr:b') === ['eligible' => false, 'reason' => 'pending'] && worshipEligibility($draft, 'dhikr:zz')['reason'] === 'missing', 'an item never approved is not eligible; an unknown one is missing');
$edited = $draft;
$edited['adhkar']['daily']['entries'][0]['wording'] = ['ar' => 'نص مضاف'];
mw(worshipReviewState($edited, 'dhikr:a')['state'] === 'stale' && worshipEligibility($edited, 'dhikr:a') === ['eligible' => false, 'reason' => 'stale'], 'an edit after the approval makes it stale');
mw(str_contains(mwtext(worshipProblems($edited, $base, $today)), 'عُدِّل بعد اعتماده'), 'and the publication says so');
$revoked = worshipRevoke($draft, 'dhikr:a');
mw(worshipReviewState($revoked, 'dhikr:a')['state'] === 'pending' && !isset($revoked['library']['worship']['reviews']['dhikr:a']), 'an approval can be withdrawn');
mwrefused(fn () => worshipRevoke($revoked, 'dhikr:a'), 'لا اعتماد');
$removed = $draft;
array_splice($removed['adhkar']['daily']['entries'], 1, 1);
$removed['adhkar']['daily']['groups'][0]['entries'] = ['a', 'c'];
$removed['adhkar']['daily']['groups'][1]['entries'] = ['c'];
mw(array_keys(worshipRemovedItems($removed, $base)) === ['dhikr:b'], 'a removed item is reported');
mw(!str_contains(mwtext(worshipProblems($removed, $base, $today)), 'dhikr:b'), 'removing needs no approval');
// an old problem that is not touched never blocks
$oldBad = $base;
$oldBad['adhkar']['daily']['entries'][1] = $entry('b');
mw(worshipProblems($oldBad, $oldBad, $today) === [], 'an older untouched item without a source does not stop an unrelated publication');
mw(array_key_exists('dhikr:b', worshipChangedItems($oldBad, $base)) && worshipProblems($oldBad, $base, $today) !== [], 'but editing it asks for its source and approval');

// 4. Order and the device counters (REQ-025) -----------------------------------------------------------------------------------------------------
$re = worshipReorder($base, 'group:morning', ['c', 'a', 'b']);
mw($re['adhkar']['daily']['groups'][0]['entries'] === ['c', 'a', 'b'] && $re['adhkar']['daily']['groups'][1] === $base['adhkar']['daily']['groups'][1] && $re['adhkar']['daily']['entries'] === $base['adhkar']['daily']['entries'], 'reordering a group moves only that group\'s ids; the entries keep their text, references and ids');
mw(worshipOrderProblems($re) === [], 'and the routine stays coherent');
foreach ([['a', 'b'], ['a', 'b', 'c', 'd'], ['a', 'b', 'x']] as $bad) mwrefused(fn () => worshipReorder($base, 'group:morning', $bad), 'ولا تحذف');
foreach ([['a', 'a', 'b'], ['a', 'b', 'c', 'c']] as $bad) mwrefused(fn () => worshipReorder($base, 'group:morning', $bad), 'مكرر');
mwrefused(fn () => worshipReorder($base, 'group:nothing', ['a']), 'غير موجودة');
mwrefused(fn () => worshipReorder($base, 'names', ['n1']), 'لا يمكن ترتيب');
mwrefused(fn () => worshipReorder($base, 'group:morning', ['a', 1, 'c']), 'مكرر أو غير صالح');
$m = worshipReorder($base, 'merits', ['m2', 'm1']);
mw(array_column($m['adhkar']['merits'], 'id') === ['m2', 'm1'] && $m['adhkar']['merits'][0] === $base['adhkar']['merits'][1], 'merits reorder with their content');
mwrefused(fn () => worshipReorder($base, 'merits', ['m1']), 'ولا تحذف');
$h = worshipReorder($base, 'hisn', ['travel', 'home']);
mw(array_column($h['adhkar']['hisn']['topics'], 'id') === ['travel', 'home'] && $h['adhkar']['hisn']['topics'][1] === $base['adhkar']['hisn']['topics'][0], 'Hisn topics reorder with their content');
$ch = worshipOrderChanges($re, $base);
mw(count($ch['groups']) === 1 && $ch['groups'][0]['kind'] === 'reordered' && $ch['groups'][0]['added'] === [] && $ch['groups'][0]['removed'] === [] && $ch['orphaned'] === [], 'the preview calls a pure reorder a reorder, with nothing added, taken out or orphaned');
mw(worshipChangedItems($re, $base) === [], 'a reorder changes no item, so it needs no approval');
mw(worshipOrderChanges($h, $base)['hisnReordered'] === true && worshipOrderChanges($m, $base)['meritsReordered'] === true, 'merits and Hisn reorders are reported as such');
$cut = $removed;
$ch = worshipOrderChanges($cut, $base);
mw($ch['orphaned'] === ['b'] && $ch['groups'][0]['kind'] === 'changed' && $ch['groups'][0]['removed'] === ['b'], 'an entry taken out is reported as orphaned: counters held for it stay on the device but are no longer shown');
$broken = $base;
$broken['adhkar']['daily']['groups'][0]['entries'][] = 'ghost';
$broken['adhkar']['daily']['groups'][1]['entries'][] = 'c';
$problems = mwtext(worshipOrderProblems($broken));
mw(str_contains($problems, 'ghost') && str_contains($problems, 'مرتين'), 'a group pointing at a missing dhikr, or listing one twice, is named');
mw(worshipProblems($broken, $base, $today) !== [], 'and blocks the publication');
$dupGroup = $base;
$dupGroup['adhkar']['daily']['groups'][] = ['id' => 'morning', 'entries' => []];
mw(str_contains(mwtext(worshipOrderProblems($dupGroup)), 'مكررة'), 'a repeated group id is named');

// 5. Hisn restore through review (REQ-027) ----------------------------------------------------------------------------------------------------------
$v1 = $base;
$v1 = worshipApprove($v1, 'hisn:home', 'owner', 1000);
$fp1 = worshipFingerprint(worshipItems($v1)['hisn:home']['item']);
$v2 = $v1;
$v2['adhkar']['hisn']['topics'][0]['hadiths'] = [5, 6];
$v2 = worshipApprove($v2, 'hisn:home', 'owner', 2000);
$fp2 = worshipFingerprint(worshipItems($v2)['hisn:home']['item']);
$v3 = $v2;
$v3['adhkar']['hisn']['topics'][0]['hadiths'] = [5, 6, 7];
mw(count(worshipHisnHistory($v3, 'home')) === 2 && worshipHisnHistory($v3, 'home')[0]['fp'] === $fp2 && worshipReviewState($v3, 'hisn:home')['state'] === 'stale', 'two approved versions are kept, newest first; the draft edit is stale');
$rest = worshipHisnRestore($v3, 'home', $fp1);
$topic = worshipItems($rest)['hisn:home']['item'];
mw($topic['id'] === 'home' && $topic['hadiths'] === [5] && worshipFingerprint($topic) === $fp1, 'restoring puts the earlier text back under the SAME id');
mw(array_column($rest['adhkar']['hisn']['topics'], 'id') === ['home', 'travel'], 'in the same position, with the other topics untouched');
mw(worshipReviewState($rest, 'hisn:home')['state'] === 'pending' && worshipEligibility($rest, 'hisn:home')['eligible'] === false, 'the restored topic is NOT approved: it waits for review');
$live = $v1;   // what readers have: version 1 live
$live['adhkar']['hisn']['topics'][0]['hadiths'] = [5, 6, 7];
$text = mwtext(worshipProblems($rest, $live, $today));
mw(str_contains($text, 'الدخول') && str_contains($text, 'غير معتمد'), 'a publication carrying the restored topic is blocked until it is approved');
$rest = worshipApprove($rest, 'hisn:home', 'owner', 3000);
mw(worshipProblems($rest, $live, $today) === [] && worshipEligibility($rest, 'hisn:home')['eligible'] === true, 'after the owner approves it, it publishes');
mw(count(worshipHisnHistory($rest, 'home')) === 2 && worshipHisnHistory($rest, 'home')[0]['fp'] === $fp1, 'approving the restored text does not duplicate it in the history');
mwrefused(fn () => worshipHisnRestore($v3, 'home', 'deadbeefdeadbeef'), 'ليست من النسخ المعتمدة');
mwrefused(fn () => worshipHisnRestore($v3, 'travel', $fp1), 'ليست من النسخ المعتمدة');
mwrefused(fn () => worshipHisnRestore($v3, 'nope', $fp1), 'غير موجود');
mwrefused(fn () => worshipHisnRestore($v2, 'home', $fp2), 'النسخة الحالية');
$forged = $v3;
$forged['library']['worship']['history']['hisn:home'][1]['item']['id'] = 'other';
mwrefused(fn () => worshipHisnRestore($forged, 'home', $fp1), 'بمعرّف آخر');
$many = $base;
for ($i = 1; $i <= 8; $i++) { $many['adhkar']['hisn']['topics'][0]['hadiths'] = [5, 100 + $i]; $many = worshipApprove($many, 'hisn:home', 'owner', 5000 + $i); }
mw(count(worshipHisnHistory($many, 'home')) === WORSHIP_KEEP_VERSIONS, 'only the last five approved versions are kept');
mw(worshipHisnHistory($v3, 'travel') === [], 'a topic never approved has no history');

// 6. Zakat presets and the provenance of a price (REQ-029) ---------------------------------------------------------------------------------------
$gold = ['currency' => 'egp', 'perGram' => '3500.5', 'unit' => 'gram', 'source' => 'سعر محلي', 'asOf' => '2027-02-27', 'maxAgeDays' => '7'];
$silver = ['currency' => 'EGP', 'perGram' => '45', 'source' => 'سعر محلي', 'asOf' => '2027-02-01', 'maxAgeDays' => '10'];
$z = worshipZakatValidate(['basis' => 'silver', 'gold' => $gold, 'silver' => $silver], $today);
mw($z['basis'] === 'silver' && $z['gold']['currency'] === 'EGP' && $z['gold']['perGram'] === 3500.5 && $z['gold']['maxAgeDays'] === 7 && !isset($z['gold']['unit']), 'a valid preset; the currency is normalised, the unit is the gram and is implied');
mw(worshipZakatValidate(['basis' => 'gold', 'gold' => [], 'silver' => []], $today) === [], 'the app\'s own basis, and no price, is stored as nothing');
mw(worshipZakatValidate([], $today) === [], 'nothing posted, nothing stored');
foreach (['ounce', 'tola', 'kg', 'oz'] as $unit) mwrefused(fn () => worshipZakatValidate(['gold' => ['unit' => $unit] + $gold], $today), 'الجرام فقط');
mwrefused(fn () => worshipZakatValidate(['gold' => ['currency' => 'XXX'] + $gold], $today), 'غير مدعومة');
foreach (['0', '-5', 'abc', '1e3', '1.00001', '2000000', ''] as $price) mwrefused(fn () => worshipZakatValidate(['gold' => ['perGram' => $price] + $gold], $today), 'سعر الجرام');
mwrefused(fn () => worshipZakatValidate(['gold' => ['source' => ''] + $gold], $today), 'اكتب مصدر');
mwrefused(fn () => worshipZakatValidate(['gold' => ['source' => '<b>x</b>'] + $gold], $today), 'اكتب مصدر');
mwrefused(fn () => worshipZakatValidate(['gold' => ['sourceUrl' => 'http://example.org'] + $gold], $today), 'HTTPS');
mw(worshipZakatValidate(['gold' => ['sourceUrl' => 'https://example.org/p'] + $gold], $today)['gold']['sourceUrl'] === 'https://example.org/p', 'an HTTPS source link is kept');
mwrefused(fn () => worshipZakatValidate(['gold' => ['asOf' => '2027-03-02'] + $gold], $today), 'في المستقبل');
mwrefused(fn () => worshipZakatValidate(['gold' => ['asOf' => '2027-02-30'] + $gold], $today), 'يومًا حقيقيًا');
mwrefused(fn () => worshipZakatValidate(['gold' => ['maxAgeDays' => '0'] + $gold], $today), 'مدة صلاحية');
mwrefused(fn () => worshipZakatValidate(['gold' => ['maxAgeDays' => '91'] + $gold], $today), 'مدة صلاحية');
mwrefused(fn () => worshipZakatValidate(['basis' => 'platinum'], $today), 'غير مدعوم');
mwrefused(fn () => worshipZakatValidate(['gold' => $gold, 'silver' => ['currency' => 'USD'] + $silver], $today), 'عملتين مختلفتين');
foreach (['rate', 'nisab', 'nisabGrams', 'formula', 'percent', 'multiplier', 'madhhab'] as $word) {
    mwrefused(fn () => worshipZakatValidate([$word => '0.05'], $today), 'معادلة الزكاة ثابتة');
    mwrefused(fn () => worshipZakatValidate(['gold' => [$word => '85'] + $gold], $today), 'معادلة الزكاة ثابتة');
}
mwrefused(fn () => worshipZakatValidate(['income' => '5000'], $today), 'ليس من إعدادات الزكاة');
mwrefused(fn () => worshipZakatValidate(['gold' => ['income' => '5000'] + $gold], $today), 'ليس من إعدادات سعر الزكاة');
mwrefused(fn () => worshipZakatValidate(['gold' => 'x'], $today), 'غير صالح');
$s = worshipZakatStatus($z['gold'], $today);
mw($s === ['status' => 'fresh', 'ageDays' => 2], 'a two-day-old price with a week of life is fresh');
mw(worshipZakatStatus($z['silver'], $today) === ['status' => 'stale', 'ageDays' => 28], 'a 28-day-old price with ten days of life is stale');
mw(worshipZakatStatus($z['silver'], '2027-02-11') === ['status' => 'fresh', 'ageDays' => 10] && worshipZakatStatus($z['silver'], '2027-02-12')['status'] === 'stale', 'the last day of its life is still fresh; the next is stale');
mw(worshipZakatStatus(null, $today) === ['status' => 'missing', 'ageDays' => null] && worshipZakatStatus([], $today)['status'] === 'missing', 'no price is missing');
$set = worshipZakatSet([], ['basis' => 'silver', 'gold' => $gold, 'silver' => $silver], $today);
mw($set['library']['worship']['zakat']['basis'] === 'silver' && worshipZakatSet($set, [], $today) === [], 'saved in the draft; clearing it removes every trace');
// the example: invented figures, the app's arithmetic
$ex = worshipZakatExample([], $today);
mw($ex['demoPrices'] === true && $ex['result'] === ['wealth' => 21000.0, 'nisab' => 8500.0, 'due' => 525.0] && $ex['status']['gold']['status'] === 'missing', 'with no owner price the example says its prices are only for demonstration: 20000 + 30 g × 100 − 2000 = 21000; nisab 85 × 100; due 2.5%');
$ex = worshipZakatExample(worshipZakatValidate(['basis' => 'silver', 'gold' => $gold, 'silver' => $silver], $today), $today);
mw($ex['demoPrices'] === false && $ex['basis'] === 'silver' && $ex['currency'] === 'EGP' && $ex['result']['nisab'] === 26775.0, 'with the owner\'s prices the example uses them: silver nisab 595 × 45');
mw(worshipZakatCalculate(['cash' => 100], 'gold', 0.0, 0.0) === ['wealth' => 100.0, 'nisab' => null, 'due' => 0.0], 'without a price there is no nisab and nothing due, as in the app');
mw(worshipZakatCalculate(['cash' => 5000, 'debts' => 9000], 'gold', 100.0, 1.0)['wealth'] === 0.0, 'debts never make wealth negative');
mw(worshipZakatCalculate(['gold21' => 24, 'gold18' => 24], 'gold', 100.0, 1.0)['wealth'] === 3900.0, 'karat purity: 24 g of 21k and 24 g of 18k = 21 + 18 pure grams');
mw(!str_contains(json_encode($ex), 'income') && array_keys($ex['inputs']) === ['cash', 'gold24', 'gold21', 'gold18', 'silver', 'tradeGoods', 'owedToYou', 'debts'], 'the example\'s inputs are the invented ones; nothing personal is read');

// 7. Tasbih and khatma defaults (REQ-030) -------------------------------------------------------------------------------------------------------------
$d = worshipDefaultsValidate(['tasbih' => ['phrase' => '2', 'goal' => '100'], 'khatma' => ['pagesPerSession' => '10']]);
mw($d === ['khatma' => ['pagesPerSession' => 10], 'tasbih' => ['goal' => 100, 'phrase' => 2]], 'valid defaults');
mw(worshipDefaultsValidate(['tasbih' => ['phrase' => '0', 'goal' => '33'], 'khatma' => ['pagesPerSession' => '20']]) === [], 'the app\'s own start is stored as nothing');
mw(worshipDefaultsValidate(['tasbih' => ['goal' => '0']]) === ['tasbih' => ['goal' => 0]], 'zero (count without a goal) is a supported goal');
foreach (['7', '-1', 'x', '10'] as $bad) mwrefused(fn () => worshipDefaultsValidate(['tasbih' => ['phrase' => $bad]]), 'عبارة التسبيح');
foreach (['34', '1000', 'x', '-33'] as $bad) mwrefused(fn () => worshipDefaultsValidate(['tasbih' => ['goal' => $bad]]), 'هدف التسبيح');
foreach (['0', '605', 'x', '-5'] as $bad) mwrefused(fn () => worshipDefaultsValidate(['khatma' => ['pagesPerSession' => $bad]]), 'صفحات الجلسة');
mw(worshipDefaultsValidate(['khatma' => ['pagesPerSession' => '604']]) === ['khatma' => ['pagesPerSession' => 604]], '604 pages in a session is within the app');
mwrefused(fn () => worshipDefaultsValidate(['tasbih' => ['count' => '5']]), 'ليس من افتراضيات التسبيح');
mwrefused(fn () => worshipDefaultsValidate(['khatma' => ['pagesRead' => '5']]), 'ليس من افتراضيات الختمة');
mwrefused(fn () => worshipDefaultsValidate(['reminder' => '1']), 'ليس من افتراضيات');
$withDefaults = worshipDefaultsSet([], ['tasbih' => ['phrase' => '2', 'goal' => '100'], 'khatma' => ['pagesPerSession' => '10']]);
$defaults = worshipStore($withDefaults)['defaults'];
$persona = worshipPersonas();
$new = worshipDefaultsEffective($defaults, $persona['new']['device']);
mw($new['tasbih.phrase'] === ['value' => 2, 'source' => 'owner-default'] && $new['tasbih.goal']['value'] === 100 && $new['khatma.pagesPerSession'] === ['value' => 10, 'source' => 'owner-default'] && $new['tasbih.count']['value'] === 0, 'a new device starts from the owner\'s defaults');
$counter = worshipDefaultsEffective($defaults, $persona['counter']['device']);
mw($counter['tasbih.phrase'] === ['value' => 2, 'source' => 'device'] && $counter['tasbih.goal'] === ['value' => 100, 'source' => 'device'] && $counter['tasbih.count']['value'] === 41 && $counter['khatma.pagesPerSession']['source'] === 'owner-default', 'a running counter keeps its phrase, goal and count; the plan it never had follows the default');
$planned = worshipDefaultsEffective(worshipStore(worshipDefaultsSet([], ['tasbih' => ['goal' => '99'], 'khatma' => ['pagesPerSession' => '40']]))['defaults'], $persona['plan']['device']);
mw($planned['khatma.pagesPerSession'] === ['value' => 15, 'source' => 'device'] && $planned['khatma.pagesRead']['value'] === 120 && $planned['tasbih.goal']['value'] === 99, 'a running khatma keeps its pace and its pages read, whatever the new default');
$same = worshipDefaultsEffective(worshipStore(worshipDefaultsSet([], ['tasbih' => ['goal' => '99'], 'khatma' => ['pagesPerSession' => '40']]))['defaults'], $persona['same']['device']);
mw($same['tasbih.goal'] === ['value' => 33, 'source' => 'device'] && $same['khatma.pagesPerSession'] === ['value' => 20, 'source' => 'device'], 'a device that stored the same value as the old default is not moved by a new default');
$none = worshipDefaultsEffective([], $persona['new']['device']);
mw($none['tasbih.goal'] === ['value' => 33, 'source' => 'app-default'] && $none['khatma.pagesPerSession'] === ['value' => 20, 'source' => 'app-default'], 'with no owner default the app\'s own start applies');

// 8. What readers receive, and what never leaves ----------------------------------------------------------------------------------------------------
$pub = worshipApprove($base, 'dhikr:a', 'owner', 100);
$pub = worshipApprove($pub, 'hisn:home', 'owner', 200);
$pub = worshipZakatSet($pub, ['basis' => 'silver', 'gold' => $gold], $today);
$pub = worshipDefaultsSet($pub, ['tasbih' => ['goal' => '99']]);
mw(isset($pub['library']['worship']['reviews']['dhikr:a']) && isset($pub['library']['worship']['history']['hisn:home']), 'the draft holds reviews and history');
$public = worshipPublic($pub, $today);
mw($public['readerLevel'] === WORSHIP_READER_LEVEL && array_keys($public) === ['readerLevel', 'zakat', 'defaults'] && $public['zakat']['basis'] === 'silver' && $public['defaults'] === ['tasbih' => ['goal' => 99]], 'readers get the zakat presets and the new-plan defaults');
$feed = worshipProject($pub, $today);
mw(!isset($feed['library']['worship']['reviews']) && !isset($feed['library']['worship']['history']) && $feed['adhkar'] === $pub['adhkar'] && $feed['duas'] === $pub['duas'] && $feed['library']['names'] === $pub['library']['names'], 'reviews and history never leave; the content the installed app reads is untouched');
$onlyReviews = worshipApprove($base, 'dhikr:a', 'owner', 100);
mw(worshipPublic($onlyReviews) === null && !isset(worshipProject($onlyReviews)['library']['worship']), 'with only private reviews nothing is published, and the empty branch is gone');
mw(m4PreviewCanonical(worshipPublic($onlyReviews)) === m4PreviewCanonical(worshipPublic($base)), 'approving does not change what readers receive: it is not a publication difference');
$tampered = $pub;
$tampered['library']['worship']['zakat']['gold']['perGram'] = -5;
$tampered['library']['worship']['defaults']['tasbih']['goal'] = 5;
mw(worshipPublic($tampered, $today) === null || !isset(worshipPublic($tampered, $today)['zakat']['gold']), 'a stored zakat value that fails the rules is dropped, not repaired');
mw(count(worshipProblems($tampered, $tampered, $today)) === 2, 'and both problems are named for the owner');
$fx = worshipProject(['library' => ['worship' => ['reviews' => []]]]);
mw($fx === [], 'an empty stored branch leaves no trace in the feed');

// 9. What the preview tells the owner ----------------------------------------------------------------------------------------------------------------
$pre = $re;
$pre = worshipZakatSet($pre, ['basis' => 'silver', 'gold' => $gold, 'silver' => $silver], $today);
$pre = worshipDefaultsSet($pre, ['tasbih' => ['phrase' => '2', 'goal' => '100'], 'khatma' => ['pagesPerSession' => '10']]);
$c = worshipM4Changes($pre, $base, $today);
mw($c['items'] === [] && $c['order']['groups'][0]['kind'] === 'reordered' && $c['counters']['keptOnReorder'] === true && $c['counters']['orphaned'] === [], 'the preview of a reorder with new presets: no item changes, counters kept');
mw($c['releaseNeeds'] === ['zakat-presets', 'tasbih-khatma-defaults'] && array_diff($c['releaseNeeds'], array_column(m4ReleaseNeeds(), 'id')) === [], 'what needs an app release is listed and exists in the table; a reorder and reviews need none');
mw(worshipM4Changes($re, $base, $today)['releaseNeeds'] === [], 'a pure reorder needs no new reader');
mw($c['zakat']['changed'] === true && $c['zakat']['example']['basis'] === 'silver' && $c['zakat']['example']['result']['nisab'] === 26775.0, 'the zakat example uses the owner\'s presets');
mw(array_keys($c['defaults']['personas']) === ['new', 'counter', 'plan', 'same'], 'four sample devices');
$byNew = array_column($c['defaults']['personas']['new']['changes'], null, 'setting');
mw($byNew['tasbih.goal']['before'] === 33 && $byNew['tasbih.goal']['after'] === 100 && $byNew['khatma.pagesPerSession']['after'] === 10, 'a new device sees the change');
mw($c['defaults']['personas']['counter']['changes'] !== [] && !in_array('tasbih.goal', array_column($c['defaults']['personas']['counter']['changes'], 'setting'), true) && in_array('tasbih.goal', $c['defaults']['personas']['counter']['keptOnDevice'], true), 'a device with a running counter keeps it, and the preview says so');
mw(!in_array('khatma.pagesPerSession', array_column($c['defaults']['personas']['plan']['changes'], 'setting'), true) && in_array('khatma.pagesRead', $c['defaults']['personas']['plan']['keptOnDevice'], true), 'a device in a khatma keeps its pace and progress');
$stays = implode(' ', $c['stays']);
foreach (['عدّادات الأذكار', 'عدّاد التسبيح الجاري', 'معادلة الزكاة', 'لا يُحفظ ولا يُرفع'] as $needle) mw(str_contains($stays, $needle), "what stays fixed mentions: $needle");
$c2 = worshipM4Changes($draft, $base, $today);
$keys = array_column($c2['items'], 'key');
mw($keys === ['dhikr:a', 'merit:m3', 'dua:forgiveness:2:255-255', 'name:n1'] && $c2['items'][0]['change'] === 'edited' && $c2['items'][1]['change'] === 'new' && $c2['items'][0]['review'] === 'approved' && $c2['items'][0]['eligible'] === true, 'the preview lists changed items with their review state');
$c3 = worshipM4Changes($removed, $base, $today);
mw(array_column($c3['removed'], 'key') === ['dhikr:b'] && $c3['order']['orphaned'] === ['b'], 'and the items taken out of publication');
mw(worshipM4Changes($base, $base, $today)['items'] === [] && worshipM4Changes($base, $base, $today)['releaseNeeds'] === [] && worshipM4Changes($base, $base, $today)['zakat']['changed'] === false, 'no difference, no change');

// 10. Separation: this batch touches no theme, notification, calendar or reading setting ----------------------------------------------------------------
$with = ['appearance' => ['theme' => 'ramadan'], 'notifications' => ['consent' => true], 'library' => ['defaults' => ['reading' => ['fontSize' => 30]], 'articles' => []]] + $base;
$after = worshipDefaultsSet(worshipZakatSet(worshipApprove($with, 'dhikr:a', 'owner', 1), ['basis' => 'silver'], $today), ['tasbih' => ['goal' => '99']]);
mw($after['appearance'] === $with['appearance'] && $after['notifications'] === $with['notifications'] && $after['library']['defaults'] === $with['library']['defaults'] && $after['library']['articles'] === [], 'saving zakat, defaults or an approval leaves the theme, the notification consent, the reading defaults and the library as they were');
mw(array_keys(worshipStore($after)) === ['reviews', 'history', 'zakat', 'defaults'], 'the private store has four parts and no theme or notification field');
echo "m4 worship (REQ-025/026/027/028/029/030): all checks passed\n";
