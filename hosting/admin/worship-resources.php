<?php
declare(strict_types=1);

require_once __DIR__ . '/defaults-resources.php';
require_once __DIR__ . '/quran-resources.php';

/*
 * M4-07 (REQ-025/026/027/028/029/030): adhkar and routines, supplications and their Quran references, Hisn al-Muslim, the Names and
 * the merits, zakat presets, tasbih and khatma defaults. Pure logic: every function takes a library payload and returns a payload
 * (or a verdict); nothing here touches a database, the network or a device.
 *
 * What the owner controls, in four kinds:
 *   ORDER      the order of the routine's groups, the merits and the Hisn topics. Order is only the position in a list: every item is
 *              known by its id, and the device counters are kept by those ids («day/group/entry/variant»), so a reorder keeps them.
 *   REVIEW     a changed item (dhikr, merit, Hisn topic, supplication, daily supplication, Name) has to carry its source/reference and
 *              an approval of exactly the text it has now. A later edit makes the approval stale. An approved item is ELIGIBLE (the fact
 *              REQ-205's scheduler will rely on in M5; nothing is scheduled here). A Hisn topic keeps up to five approved versions, and
 *              restoring one puts it back under the same id as a PENDING item: it needs a new approval before it can be published.
 *   ZAKAT      the supported preset (gold or silver basis) and the reference price's provenance: currency, unit (gram), source,
 *              date and how many days it stays fresh. The rate (2.5%) and the nisab (85 g gold / 595 g silver) are the app's own
 *              and are never entered or changed from the server; no personal figure is ever stored.
 *   DEFAULTS   the starting phrase and goal of a new tasbih counter and the starting pace of a new khatma plan, for devices that have
 *              none yet. Anything a device already stored counts as chosen and stays.
 *
 * The installed app reads none of `library.worship` (ZAKAT and DEFAULTS need a newer reader); the reviews and the history are private
 * and never leave the dashboard.
 */

const WORSHIP_READER_LEVEL = 2;
const WORSHIP_KEEP_VERSIONS = 5;
const WORSHIP_SOURCE_MAX = 160;
const WORSHIP_PRICE_MAX = 1000000.0;
const WORSHIP_AGE_MAX = 90;
const WORSHIP_ZAKAT_RATE = 0.025;
const WORSHIP_NISAB_GOLD = 85.0;
const WORSHIP_NISAB_SILVER = 595.0;
const WORSHIP_DUA_TOPICS = ['forgiveness', 'guidance', 'family', 'hardship', 'gratitude', 'worship', 'hereafter', 'protection'];
const WORSHIP_CURRENCIES = ['AED', 'BHD', 'DZD', 'EGP', 'EUR', 'GBP', 'IDR', 'INR', 'IQD', 'JOD', 'KWD', 'LBP', 'LYD', 'MAD', 'MYR', 'OMR', 'PKR', 'QAR', 'SAR', 'SDG', 'TND', 'TRY', 'USD', 'YER'];
const WORSHIP_FORMULA_WORDS = ['rate', 'percent', 'percentage', 'nisab', 'nisabGrams', 'formula', 'expression', 'multiplier', 'madhhab', 'ratio', 'threshold'];

function worshipFail(string $message): never
{
    throw new InvalidArgumentException($message);
}

/** The app's own starting points and the ranges it accepts (tasbih_controller.dart, daily_reading_plan.dart). */
function worshipLimits(): array
{
    return [
        'tasbih' => ['phrases' => 7, 'phraseDefault' => 0, 'goals' => [33, 99, 100, 0], 'goalDefault' => 33],
        'khatma' => ['pages' => ['min' => 1, 'max' => 604, 'default' => 20]],
        'zakat' => ['rate' => WORSHIP_ZAKAT_RATE, 'nisabGold' => WORSHIP_NISAB_GOLD, 'nisabSilver' => WORSHIP_NISAB_SILVER, 'bases' => ['gold', 'silver'], 'basisDefault' => 'gold'],
    ];
}

/** 0-based verse counts of the 114 surahs, the shape verseRange() of the content editor expects. */
function worshipAyahCounts(): array
{
    $counts = quranSurahVerses();
    ksort($counts);
    return array_values($counts);
}

// ---- The private store ----------------------------------------------------------------------------------------------------------------

function worshipStore(array $payload): array
{
    $w = $payload['library']['worship'] ?? [];
    $w = is_array($w) ? $w : [];
    $map = static fn (mixed $v): array => is_array($v) ? $v : [];
    return ['reviews' => $map($w['reviews'] ?? null), 'history' => $map($w['history'] ?? null), 'zakat' => $map($w['zakat'] ?? null), 'defaults' => $map($w['defaults'] ?? null)];
}

function worshipStoreWrite(array $payload, array $store): array
{
    $out = [];
    foreach (['reviews', 'history', 'zakat', 'defaults'] as $part) {
        if (($store[$part] ?? []) === []) continue;
        $value = $store[$part];
        ksort($value);
        $out[$part] = $value;
    }
    if ($out === []) {
        unset($payload['library']['worship']);
        if (isset($payload['library']) && $payload['library'] === []) unset($payload['library']);
    } else {
        $payload['library']['worship'] = $out;
    }
    return $payload;
}

// ---- Items, fingerprints, eligibility (REQ-026, REQ-028) ----------------------------------------------------------------------------

function worshipCanonical(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    $value = array_map('worshipCanonical', $value);
    if (!array_is_list($value)) ksort($value);
    return $value;
}

/** What an approval is bound to: exactly the text and references an item has. Any edit changes it. */
function worshipFingerprint(array $item): string
{
    return substr(hash('sha256', (string) json_encode(worshipCanonical($item), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);
}

function worshipHisnId(array $topic): string
{
    return is_string($topic['id'] ?? null) && $topic['id'] !== '' ? $topic['id'] : 't-' . substr(sha1((string) ($topic['title']['ar'] ?? '')), 0, 10);
}

function worshipVerseKey(mixed $range): ?string
{
    return is_array($range) && array_is_list($range) && count($range) === 3 && array_filter($range, 'is_int') === $range ? "{$range[0]}:{$range[1]}-{$range[2]}" : null;
}

/** Every reviewed item of the payload by its key: dhikr:ID, merit:ID, hisn:ID, dua:TOPIC:S:F-L, dailyDua:ID, name:ID. */
function worshipItems(array $payload): array
{
    $out = [];
    $add = static function (string $kind, string $id, string $label, array $item) use (&$out): void {
        $out["$kind:$id"] = ['kind' => $kind, 'key' => "$kind:$id", 'id' => $id, 'label' => $label, 'item' => $item];
    };
    foreach (($payload['adhkar']['daily']['entries'] ?? []) as $e) if (is_array($e) && is_string($e['id'] ?? null)) $add('dhikr', $e['id'], (string) ($e['title']['ar'] ?? $e['id']), $e);
    foreach (($payload['adhkar']['merits'] ?? []) as $e) if (is_array($e) && is_string($e['id'] ?? null)) $add('merit', $e['id'], (string) ($e['title']['ar'] ?? $e['id']), $e);
    foreach (($payload['adhkar']['hisn']['topics'] ?? []) as $t) if (is_array($t)) $add('hisn', worshipHisnId($t), (string) ($t['title']['ar'] ?? ''), $t);
    foreach (($payload['duas'] ?? []) as $topic => $rows) {
        if (!is_array($rows)) continue;
        foreach ($rows as $i => $r) {
            $v = worshipVerseKey($r);
            $add('dua', (string) $topic . ':' . ($v ?? '#' . $i), (string) $topic . ' ' . ($v ?? '#' . $i), (array) $r);
        }
    }
    foreach (($payload['dailyDuas'] ?? []) as $e) if (is_array($e) && is_string($e['id'] ?? null)) $add('dailyDua', $e['id'], (string) ($e['title']['ar'] ?? $e['id']), $e);
    foreach (($payload['library']['names'] ?? []) as $n) if (is_array($n) && is_string($n['id'] ?? null)) $add('name', $n['id'], (string) ($n['title']['ar'] ?? $n['id']), $n);
    return $out;
}

function worshipHasText(mixed $value): bool
{
    return is_array($value) ? (trim((string) ($value['ar'] ?? '')) !== '' || trim((string) ($value['en'] ?? '')) !== '') : (is_string($value) && trim($value) !== '');
}

/** An item's own reference problems, in Arabic. Empty means its source and references are in order. */
function worshipItemProblems(string $kind, array $item, ?array $ayahCounts = null): array
{
    $ayahCounts ??= worshipAyahCounts();
    $out = [];
    $label = (string) ($item['title']['ar'] ?? $item['title']['en'] ?? '');
    $named = $label !== '' ? ' «' . $label . '»' : '';
    $verses = static function (array $ranges) use ($ayahCounts, $named, &$out): void {
        foreach ($ranges as $range) {
            $k = worshipVerseKey($range);
            if ($k === null || $range[0] < 1 || !isset($ayahCounts[$range[0] - 1]) || $range[1] < 1 || $range[2] < $range[1] || $range[2] > $ayahCounts[$range[0] - 1]) {
                $out[] = 'مرجع آيات ناقص أو خارج حدود السورة' . $named . ': ' . json_encode($range, JSON_UNESCAPED_UNICODE);
            }
        }
    };
    $sourced = static fn (array $e): bool => (is_int($e['hadith'] ?? null) && $e['hadith'] > 0)
        || (is_array($e['variants'] ?? null) && $e['variants'] !== [] && array_filter($e['variants'], static fn ($v): bool => is_array($v) && is_int($v['hadith'] ?? null) && $v['hadith'] > 0) === $e['variants'])
        || worshipHasText($e['source'] ?? null);
    switch ($kind) {
        case 'dhikr':
        case 'merit':
            if (!$sourced($item)) $out[] = ($kind === 'merit' ? 'الفضيلة' : 'الذكر') . $named . ' بلا مصدر: أضف رقم الحديث أو سطر «المصدر».';
            $verses((array) ($item['quran'] ?? []));
            break;
        case 'hisn':
            $own = (array) ($item['entries'] ?? []);
            if ((array) ($item['chapterIds'] ?? []) === [] && (array) ($item['hadiths'] ?? []) === [] && $own === []) $out[] = 'موضوع الحصن' . $named . ' بلا مرجع ولا ذكر خاص.';
            foreach ($own as $e) if (is_array($e) && !worshipHasText($e['source'] ?? null)) $out[] = 'ذكر خاص في موضوع الحصن' . $named . ' بلا مصدر.';
            break;
        case 'dua':
            if (worshipVerseKey($item) === null) $out[] = 'مرجع الدعاء ناقص: يلزم رقم السورة وأول وآخر آية.';
            else $verses([$item]);
            break;
        case 'dailyDua':
            if (trim((string) ($item['wording']['ar'] ?? '')) === '' || trim((string) ($item['wording']['en'] ?? '')) === '') $out[] = 'الدعاء اليومي' . $named . ' بلا نص عربي وإنجليزي.';
            if (trim((string) ($item['source']['ar'] ?? '')) === '' || trim((string) ($item['source']['en'] ?? '')) === '') $out[] = 'الدعاء اليومي' . $named . ' بلا مصدر عربي وإنجليزي.';
            break;
        case 'name':
            $url = (string) ($item['source'] ?? '');
            $parts = $url === '' ? false : parse_url($url);
            if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) $out[] = 'الاسم' . $named . ' بلا رابط مصدر صالح يبدأ بـ HTTPS.';
            if (trim((string) ($item['body']['ar'] ?? '')) === '') $out[] = 'الاسم' . $named . ' بلا معنى بالعربية.';
            break;
    }
    return $out;
}

/** pending (never approved) · stale (approved, then edited) · approved (this exact text). */
function worshipReviewState(array $payload, string $key): array
{
    $items = worshipItems($payload);
    if (!isset($items[$key])) return ['state' => 'missing'];
    $review = worshipStore($payload)['reviews'][$key] ?? null;
    if (!is_array($review) || !is_string($review['fp'] ?? null)) return ['state' => 'pending'];
    $fp = worshipFingerprint($items[$key]['item']);
    return ['state' => hash_equals($review['fp'], $fp) ? 'approved' : 'stale', 'at' => (int) ($review['at'] ?? 0), 'by' => (string) ($review['by'] ?? '')];
}

/** Whether the item is eligible for scheduled publication (REQ-205 relies on this in M5): its references are in order and exactly this text is approved. */
function worshipEligibility(array $payload, string $key, ?array $ayahCounts = null): array
{
    $items = worshipItems($payload);
    if (!isset($items[$key])) return ['eligible' => false, 'reason' => 'missing'];
    if (worshipItemProblems($items[$key]['kind'], $items[$key]['item'], $ayahCounts) !== []) return ['eligible' => false, 'reason' => 'reference'];
    $state = worshipReviewState($payload, $key)['state'];
    return ['eligible' => $state === 'approved', 'reason' => $state === 'approved' ? null : $state];
}

/** The items whose text or references differ from the live payload (new ones included), by key. */
function worshipChangedItems(array $draft, ?array $published): array
{
    $live = $published === null ? [] : worshipItems($published);
    $out = [];
    foreach (worshipItems($draft) as $key => $row) {
        if (!isset($live[$key]) || worshipFingerprint($live[$key]['item']) !== worshipFingerprint($row['item'])) $out[$key] = $row;
    }
    return $out;
}

function worshipRemovedItems(array $draft, ?array $published): array
{
    $now = worshipItems($draft);
    return array_diff_key($published === null ? [] : worshipItems($published), $now);
}

// ---- Approving and restoring (REQ-026, REQ-027) --------------------------------------------------------------------------------------

function worshipApprove(array $payload, string $key, string $by, int $now): array
{
    $items = worshipItems($payload);
    if (!isset($items[$key])) worshipFail('العنصر غير موجود في المسودة.');
    $problems = worshipItemProblems($items[$key]['kind'], $items[$key]['item']);
    if ($problems !== []) worshipFail('لا يُعتمد عنصر ناقص المرجع: ' . $problems[0]);
    $by = trim($by);
    if ($by === '' || mb_strlen($by) > 80) worshipFail('اسم المعتمِد غير صالح.');
    $fp = worshipFingerprint($items[$key]['item']);
    $store = worshipStore($payload);
    $store['reviews'][$key] = ['at' => $now, 'by' => $by, 'fp' => $fp];
    if ($items[$key]['kind'] === 'hisn') {
        $kept = array_values(array_filter((array) ($store['history'][$key] ?? []), static fn ($h): bool => is_array($h) && ($h['fp'] ?? '') !== $fp));
        array_unshift($kept, ['at' => $now, 'by' => $by, 'fp' => $fp, 'item' => $items[$key]['item']]);
        $store['history'][$key] = array_slice($kept, 0, WORSHIP_KEEP_VERSIONS);
    }
    return worshipStoreWrite($payload, $store);
}

function worshipRevoke(array $payload, string $key): array
{
    $store = worshipStore($payload);
    if (!isset($store['reviews'][$key])) worshipFail('لا اعتماد لهذا العنصر.');
    unset($store['reviews'][$key]);
    return worshipStoreWrite($payload, $store);
}

/** The approved versions of a Hisn topic, newest first. */
function worshipHisnHistory(array $payload, string $id): array
{
    return array_values(array_filter((array) (worshipStore($payload)['history']["hisn:$id"] ?? []), static fn ($h): bool => is_array($h) && is_array($h['item'] ?? null) && is_string($h['fp'] ?? null)));
}

/** Puts an earlier approved version back under the SAME id. It is not approved again: it waits for review like any edit. */
function worshipHisnRestore(array $payload, string $id, string $fp): array
{
    $key = "hisn:$id";
    $items = worshipItems($payload);
    if (!isset($items[$key])) worshipFail('موضوع الحصن غير موجود في المسودة.');
    $version = null;
    foreach (worshipHisnHistory($payload, $id) as $h) if ($h['fp'] === $fp) $version = $h;
    if ($version === null) worshipFail('هذه النسخة ليست من النسخ المعتمدة المحفوظة لهذا الموضوع.');
    if (worshipHisnId($version['item']) !== $id) worshipFail('نسخة بمعرّف آخر لا تُستعاد تحت هذا المعرّف.');
    if (worshipFingerprint($items[$key]['item']) === $fp) worshipFail('هذه هي النسخة الحالية.');
    foreach ($payload['adhkar']['hisn']['topics'] as $i => $topic) {
        if (is_array($topic) && worshipHisnId($topic) === $id) $payload['adhkar']['hisn']['topics'][$i] = $version['item'];
    }
    $store = worshipStore($payload);
    unset($store['reviews'][$key]);
    return worshipStoreWrite($payload, $store);
}

// ---- Order (REQ-025) -------------------------------------------------------------------------------------------------------------

function worshipGroups(array $payload): array
{
    return array_values(array_filter((array) ($payload['adhkar']['daily']['groups'] ?? []), static fn ($g): bool => is_array($g) && is_string($g['id'] ?? null)));
}

/** The routine must stay coherent: each group lists known entries once. */
function worshipOrderProblems(array $payload): array
{
    $out = [];
    $ids = [];
    foreach ((array) ($payload['adhkar']['daily']['entries'] ?? []) as $e) if (is_array($e) && is_string($e['id'] ?? null)) $ids[$e['id']] = ($ids[$e['id']] ?? 0) + 1;
    foreach ($ids as $id => $n) if ($n > 1) $out[] = 'الذكر «' . $id . '» مكرر في الروتين.';
    $seen = [];
    foreach (worshipGroups($payload) as $g) {
        if (isset($seen[$g['id']])) $out[] = 'المجموعة «' . $g['id'] . '» مكررة.';
        $seen[$g['id']] = true;
        $inGroup = [];
        foreach ((array) ($g['entries'] ?? []) as $id) {
            if (!is_string($id) || !isset($ids[$id])) $out[] = 'المجموعة «' . $g['id'] . '» تشير إلى ذكر غير موجود: ' . (is_string($id) ? $id : '؟');
            elseif (isset($inGroup[$id])) $out[] = 'المجموعة «' . $g['id'] . '» فيها الذكر «' . $id . '» مرتين.';
            $inGroup[(string) $id] = true;
        }
    }
    return $out;
}

/** Reorders a list WITHOUT adding or removing anything: [$scope] is «group:ID», «merits» or «hisn». */
function worshipReorder(array $payload, string $scope, array $ordered): array
{
    $ordered = array_values($ordered);
    if (array_filter($ordered, 'is_string') !== $ordered || count(array_unique($ordered)) !== count($ordered)) worshipFail('الترتيب المطلوب فيه معرّف مكرر أو غير صالح.');
    if (str_starts_with($scope, 'group:')) {
        $id = substr($scope, 6);
        foreach ($payload['adhkar']['daily']['groups'] ?? [] as $i => $g) {
            if (($g['id'] ?? null) !== $id) continue;
            $current = array_values((array) $g['entries']);
            if (array_diff($current, $ordered) !== [] || array_diff($ordered, $current) !== []) worshipFail('إعادة الترتيب لا تضيف ولا تحذف: القائمة المطلوبة غير مطابقة لأذكار المجموعة.');
            $payload['adhkar']['daily']['groups'][$i]['entries'] = $ordered;
            return $payload;
        }
        worshipFail('المجموعة غير موجودة.');
    }
    $path = match ($scope) {
        'merits' => ['merits'],
        'hisn' => ['hisn', 'topics'],
        default => worshipFail('لا يمكن ترتيب هذا القسم من هنا.'),
    };
    $rows = $payload['adhkar'][$path[0]] ?? [];
    if (count($path) === 2) $rows = $rows[$path[1]] ?? [];
    $idOf = static fn (array $r): string => $scope === 'hisn' ? worshipHisnId($r) : (string) ($r['id'] ?? '');
    $byId = [];
    foreach ($rows as $r) if (is_array($r)) $byId[$idOf($r)] = $r;
    if (count($byId) !== count($rows) || array_diff(array_keys($byId), $ordered) !== [] || array_diff($ordered, array_keys($byId)) !== []) worshipFail('إعادة الترتيب لا تضيف ولا تحذف: القائمة المطلوبة غير مطابقة للموجود.');
    $new = array_map(static fn (string $id): array => $byId[$id], $ordered);
    if (count($path) === 2) $payload['adhkar'][$path[0]][$path[1]] = $new;
    else $payload['adhkar'][$path[0]] = $new;
    return $payload;
}

/** How the routine's order differs from the live payload: reordered groups, and the entries added or taken out. */
function worshipOrderChanges(array $draft, ?array $published): array
{
    $liveGroups = array_column($published === null ? [] : worshipGroups($published), null, 'id');
    $groups = [];
    foreach (worshipGroups($draft) as $g) {
        $after = array_values((array) $g['entries']);
        $before = array_values((array) ($liveGroups[$g['id']]['entries'] ?? []));
        if (!isset($liveGroups[$g['id']])) { $groups[] = ['group' => $g['id'], 'kind' => 'new', 'before' => [], 'after' => $after, 'added' => $after, 'removed' => []]; continue; }
        if ($before === $after) continue;
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        $groups[] = ['group' => $g['id'], 'kind' => $added === [] && $removed === [] ? 'reordered' : 'changed', 'before' => $before, 'after' => $after, 'added' => $added, 'removed' => $removed];
    }
    foreach ($liveGroups as $id => $g) if (!in_array($id, array_column(worshipGroups($draft), 'id'), true)) $groups[] = ['group' => $id, 'kind' => 'removed', 'before' => array_values((array) $g['entries']), 'after' => [], 'added' => [], 'removed' => array_values((array) $g['entries'])];
    $liveIds = $published === null ? [] : array_column((array) ($published['adhkar']['daily']['entries'] ?? []), 'id');
    $nowIds = array_column((array) ($draft['adhkar']['daily']['entries'] ?? []), 'id');
    $liveMerits = $published === null ? [] : array_column((array) ($published['adhkar']['merits'] ?? []), 'id');
    $nowMerits = array_column((array) ($draft['adhkar']['merits'] ?? []), 'id');
    $liveHisn = $published === null ? [] : array_map('worshipHisnId', array_filter((array) ($published['adhkar']['hisn']['topics'] ?? []), 'is_array'));
    $nowHisn = array_map('worshipHisnId', array_filter((array) ($draft['adhkar']['hisn']['topics'] ?? []), 'is_array'));
    $same = static fn (array $a, array $b): bool => $a !== $b && count($a) === count($b) && array_diff($a, $b) === [] && array_diff($b, $a) === [];
    return [
        'groups' => $groups,
        // ids a device may hold counters or favourites for that this publication no longer lists
        'orphaned' => array_values(array_diff($liveIds, $nowIds)),
        'meritsReordered' => $same(array_values($liveMerits), array_values($nowMerits)),
        'hisnReordered' => $same(array_values($liveHisn), array_values($nowHisn)),
    ];
}

// ---- Zakat presets and reference-price provenance (REQ-029) ------------------------------------------------------------------------

function worshipToday(?string $today = null): string
{
    return $today ?? gmdate('Y-m-d');
}

/** One metal's reference price. An empty row means none. Unit is always the gram; the formula is never an input. */
function worshipZakatPriceValidate(array $in, string $metal, string $today): array
{
    if (($extra = array_diff(array_keys($in), ['currency', 'perGram', 'unit', 'source', 'sourceUrl', 'asOf', 'maxAgeDays'])) !== []) {
        $word = (string) array_values($extra)[0];
        worshipFail(in_array($word, WORSHIP_FORMULA_WORDS, true)
            ? 'معادلة الزكاة ثابتة في التطبيق (٢٫٥٪ والنصاب ٨٥ جم ذهب أو ٥٩٥ جم فضة) ولا تُدخل ولا تُعدَّل من الخادم: «' . $word . '».'
            : 'الحقل «' . $word . '» ليس من إعدادات سعر الزكاة.');
    }
    if (array_filter($in, static fn ($v): bool => !is_string($v) && !is_int($v) && !is_float($v)) !== []) worshipFail('قيمة غير صالحة في سعر الزكاة.');
    // A form always posts the unit and the days; only the price's own fields tell whether the owner means to set one.
    if (trim(implode('', array_map(static fn ($k): string => (string) ($in[$k] ?? ''), ['currency', 'perGram', 'source', 'sourceUrl', 'asOf']))) === '') return [];
    $name = $metal === 'gold' ? 'الذهب' : 'الفضة';
    $currency = strtoupper(trim((string) ($in['currency'] ?? '')));
    if (!in_array($currency, WORSHIP_CURRENCIES, true)) worshipFail('عملة سعر ' . $name . ' غير مدعومة: «' . $currency . '».');
    $unit = strtolower(trim((string) ($in['unit'] ?? 'gram')));
    if ($unit !== 'gram' && $unit !== 'g') worshipFail('وحدة السعر هي الجرام فقط (سعر ' . $name . '): «' . $unit . '» غير مدعومة.');
    $raw = trim((string) ($in['perGram'] ?? ''));
    if (!preg_match('/\A\d{1,7}(\.\d{1,4})?\z/', $raw) || (float) $raw <= 0 || (float) $raw > WORSHIP_PRICE_MAX) worshipFail('سعر الجرام لـ' . $name . ' رقم موجب حتى مليون بأربع خانات عشرية على الأكثر.');
    $source = trim((string) ($in['source'] ?? ''));
    if ($source === '' || mb_strlen($source) > WORSHIP_SOURCE_MAX || preg_match('/[<>]|\p{C}/u', $source)) worshipFail('اكتب مصدر سعر ' . $name . ' (نص عادي حتى ' . WORSHIP_SOURCE_MAX . ' حرفًا).');
    $out = ['asOf' => '', 'currency' => $currency, 'maxAgeDays' => 7, 'perGram' => round((float) $raw, 4), 'source' => $source];
    $link = trim((string) ($in['sourceUrl'] ?? ''));
    if ($link !== '') {
        $parts = parse_url($link);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || strlen($link) > 2048) worshipFail('رابط مصدر السعر يبدأ بـ HTTPS.');
        $out['sourceUrl'] = $link;
    }
    $day = defaultsRealDay(trim((string) ($in['asOf'] ?? '')));
    if ($day === null) worshipFail('اكتب تاريخ السعر يومًا حقيقيًا بصيغة YYYY-MM-DD.');
    if (defaultsDayDiff($day, $today) > 0) worshipFail('تاريخ السعر في المستقبل.');
    $out['asOf'] = $day;
    $age = trim((string) ($in['maxAgeDays'] ?? '7'));
    if (!preg_match('/\A\d{1,3}\z/', $age) || (int) $age < 1 || (int) $age > WORSHIP_AGE_MAX) worshipFail('مدة صلاحية السعر من يوم إلى ' . WORSHIP_AGE_MAX . ' يومًا.');
    $out['maxAgeDays'] = (int) $age;
    ksort($out);
    return $out;
}

/** The zakat presets: the basis and up to two reference prices in one currency. */
function worshipZakatValidate(array $in, ?string $today = null): array
{
    $today = worshipToday($today);
    if (($extra = array_diff(array_keys($in), ['basis', 'gold', 'silver'])) !== []) {
        $word = (string) array_values($extra)[0];
        worshipFail(in_array($word, WORSHIP_FORMULA_WORDS, true)
            ? 'معادلة الزكاة ثابتة في التطبيق (٢٫٥٪ والنصاب ٨٥ جم ذهب أو ٥٩٥ جم فضة) ولا تُدخل ولا تُعدَّل من الخادم: «' . $word . '».'
            : 'الحقل «' . $word . '» ليس من إعدادات الزكاة.');
    }
    $out = [];
    $basis = trim((string) ($in['basis'] ?? ''));
    if ($basis !== '') {
        if (!in_array($basis, worshipLimits()['zakat']['bases'], true)) worshipFail('أساس النصاب «' . $basis . '» غير مدعوم: ذهب أو فضة.');
        if ($basis !== worshipLimits()['zakat']['basisDefault']) $out['basis'] = $basis;
    }
    foreach (['gold', 'silver'] as $metal) {
        $row = $in[$metal] ?? [];
        if (!is_array($row)) worshipFail('سعر ' . ($metal === 'gold' ? 'الذهب' : 'الفضة') . ' غير صالح.');
        $price = worshipZakatPriceValidate($row, $metal, $today);
        if ($price !== []) $out[$metal] = $price;
    }
    if (isset($out['gold'], $out['silver']) && $out['gold']['currency'] !== $out['silver']['currency']) worshipFail('سعرا الذهب والفضة بعملتين مختلفتين؛ اجعلهما بعملة واحدة.');
    ksort($out);
    return $out;
}

function worshipZakatSet(array $payload, array $values, ?string $today = null): array
{
    $store = worshipStore($payload);
    $store['zakat'] = worshipZakatValidate($values, $today);
    return worshipStoreWrite($payload, $store);
}

/** missing · fresh · stale for one price at a day. */
function worshipZakatStatus(?array $price, string $today): array
{
    if ($price === null || $price === []) return ['status' => 'missing', 'ageDays' => null];
    $age = defaultsDayDiff($today, (string) $price['asOf']);
    return ['status' => $age > (int) $price['maxAgeDays'] ? 'stale' : 'fresh', 'ageDays' => max(0, $age)];
}

/** The app's zakat arithmetic (zakat.dart), used only for the example the owner sees: wealth, the nisab, and what is due. */
function worshipZakatCalculate(array $in, string $basis, float $goldPrice, float $silverPrice): array
{
    $wealth = ($in['cash'] ?? 0) + (($in['gold24'] ?? 0) + ($in['gold21'] ?? 0) * 21 / 24 + ($in['gold18'] ?? 0) * 18 / 24) * $goldPrice
        + ($in['silver'] ?? 0) * $silverPrice + ($in['tradeGoods'] ?? 0) + ($in['owedToYou'] ?? 0) - ($in['debts'] ?? 0);
    $price = $basis === 'gold' ? $goldPrice : $silverPrice;
    $nisab = $price > 0 ? $price * ($basis === 'gold' ? WORSHIP_NISAB_GOLD : WORSHIP_NISAB_SILVER) : null;
    $positive = $wealth > 0 ? $wealth : 0.0;
    return ['wealth' => round($positive, 2), 'nisab' => $nisab === null ? null : round($nisab, 2), 'due' => $nisab !== null && $positive >= $nisab ? round($positive * WORSHIP_ZAKAT_RATE, 2) : 0.0];
}

/**
 * A worked example with INVENTED figures. It never stores or asks for a personal amount; with no owner price it says so and uses
 * the labelled demonstration prices.
 */
function worshipZakatExample(array $zakat, string $today): array
{
    $basis = (string) ($zakat['basis'] ?? 'gold');
    $gold = $zakat['gold']['perGram'] ?? null;
    $silver = $zakat['silver']['perGram'] ?? null;
    $demo = $gold === null || $silver === null;
    $goldPrice = (float) ($gold ?? 100.0);
    $silverPrice = (float) ($silver ?? 1.2);
    $sample = ['cash' => 20000, 'gold24' => 30, 'gold21' => 0, 'gold18' => 0, 'silver' => 0, 'tradeGoods' => 0, 'owedToYou' => 0, 'debts' => 2000];
    return [
        'inputs' => $sample, 'basis' => $basis, 'goldPrice' => $goldPrice, 'silverPrice' => $silverPrice, 'demoPrices' => $demo,
        'currency' => (string) ($zakat['gold']['currency'] ?? $zakat['silver']['currency'] ?? ''),
        'result' => worshipZakatCalculate($sample, $basis, $goldPrice, $silverPrice),
        'status' => ['gold' => worshipZakatStatus($zakat['gold'] ?? null, $today), 'silver' => worshipZakatStatus($zakat['silver'] ?? null, $today)],
        'rate' => WORSHIP_ZAKAT_RATE, 'nisabGold' => WORSHIP_NISAB_GOLD, 'nisabSilver' => WORSHIP_NISAB_SILVER,
    ];
}

// ---- Tasbih and khatma defaults for new plans (REQ-030) --------------------------------------------------------------------------------

function worshipDefaultsValidate(array $in): array
{
    if (($extra = array_diff(array_keys($in), ['tasbih', 'khatma'])) !== []) worshipFail('الحقل «' . (string) array_values($extra)[0] . '» ليس من افتراضيات التسبيح والختمة.');
    $lim = worshipLimits();
    $out = [];
    $t = is_array($in['tasbih'] ?? null) ? $in['tasbih'] : [];
    if (($extra = array_diff(array_keys($t), ['phrase', 'goal'])) !== []) worshipFail('الحقل «' . (string) array_values($extra)[0] . '» ليس من افتراضيات التسبيح.');
    $tasbih = [];
    $phrase = trim((string) ($t['phrase'] ?? ''));
    if ($phrase !== '') {
        if (!preg_match('/\A\d\z/', $phrase) || (int) $phrase >= $lim['tasbih']['phrases']) worshipFail('عبارة التسبيح من قائمة التطبيق (٠ إلى ' . ($lim['tasbih']['phrases'] - 1) . ').');
        if ((int) $phrase !== $lim['tasbih']['phraseDefault']) $tasbih['phrase'] = (int) $phrase;
    }
    $goal = trim((string) ($t['goal'] ?? ''));
    if ($goal !== '') {
        if (!preg_match('/\A\d{1,3}\z/', $goal) || !in_array((int) $goal, $lim['tasbih']['goals'], true)) worshipFail('هدف التسبيح من أهداف التطبيق: ' . implode('، ', $lim['tasbih']['goals']) . ' (صفر = بلا هدف).');
        if ((int) $goal !== $lim['tasbih']['goalDefault']) $tasbih['goal'] = (int) $goal;
    }
    if ($tasbih !== []) { ksort($tasbih); $out['tasbih'] = $tasbih; }
    $k = is_array($in['khatma'] ?? null) ? $in['khatma'] : [];
    if (($extra = array_diff(array_keys($k), ['pagesPerSession'])) !== []) worshipFail('الحقل «' . (string) array_values($extra)[0] . '» ليس من افتراضيات الختمة.');
    $pace = trim((string) ($k['pagesPerSession'] ?? ''));
    if ($pace !== '') {
        $p = $lim['khatma']['pages'];
        if (!preg_match('/\A\d{1,3}\z/', $pace) || (int) $pace < $p['min'] || (int) $pace > $p['max']) worshipFail('صفحات الجلسة من ' . $p['min'] . ' إلى ' . $p['max'] . '.');
        if ((int) $pace !== $p['default']) $out['khatma'] = ['pagesPerSession' => (int) $pace];
    }
    ksort($out);
    return $out;
}

function worshipDefaultsSet(array $payload, array $values): array
{
    $store = worshipStore($payload);
    $store['defaults'] = worshipDefaultsValidate($values);
    return worshipStoreWrite($payload, $store);
}

/**
 * What a device ends with. A counter or a plan the device already stored is its owner's: it stays whole, whatever the default (an
 * older app wrote every field at once, so a stored counter cannot be told from a choice). Only a device with none starts from the default.
 */
function worshipDefaultsEffective(array $defaults, array $device): array
{
    $lim = worshipLimits();
    $out = [];
    $tasbih = is_array($device['tasbih'] ?? null) ? $device['tasbih'] : null;
    $out['tasbih.phrase'] = $tasbih !== null ? ['value' => (int) ($tasbih['phrase'] ?? 0), 'source' => 'device'] : ['value' => $defaults['tasbih']['phrase'] ?? $lim['tasbih']['phraseDefault'], 'source' => isset($defaults['tasbih']['phrase']) ? 'owner-default' : 'app-default'];
    $out['tasbih.goal'] = $tasbih !== null ? ['value' => (int) ($tasbih['goal'] ?? 33), 'source' => 'device'] : ['value' => $defaults['tasbih']['goal'] ?? $lim['tasbih']['goalDefault'], 'source' => isset($defaults['tasbih']['goal']) ? 'owner-default' : 'app-default'];
    $out['tasbih.count'] = ['value' => (int) ($tasbih['count'] ?? 0), 'source' => $tasbih !== null ? 'device' : 'app-default'];
    $plan = is_array($device['khatma'] ?? null) ? $device['khatma'] : null;
    $out['khatma.pagesPerSession'] = $plan !== null ? ['value' => (int) ($plan['pagesPerSession'] ?? 20), 'source' => 'device'] : ['value' => $defaults['khatma']['pagesPerSession'] ?? $lim['khatma']['pages']['default'], 'source' => isset($defaults['khatma']['pagesPerSession']) ? 'owner-default' : 'app-default'];
    $out['khatma.pagesRead'] = ['value' => (int) ($plan['pagesRead'] ?? 0), 'source' => $plan !== null ? 'device' : 'app-default'];
    return $out;
}

/** Invented devices for the preview. */
function worshipPersonas(): array
{
    return [
        'new' => ['label' => 'مستخدم جديد (لا عدّاد ولا خطة)', 'device' => []],
        'counter' => ['label' => 'مستخدم عدّاده جارٍ (سبحان الله ٤١ من ١٠٠)', 'device' => ['tasbih' => ['phrase' => 2, 'goal' => 100, 'count' => 41, 'total' => 1200]]],
        'plan' => ['label' => 'مستخدم في ختمة جارية (١٥ صفحة في الجلسة، قرأ ١٢٠)', 'device' => ['khatma' => ['pagesPerSession' => 15, 'pagesRead' => 120]]],
        'same' => ['label' => 'مستخدم اختار القيم نفسها (٣٣ وعشرون صفحة) صراحةً', 'device' => ['tasbih' => ['phrase' => 0, 'goal' => 33, 'count' => 0, 'total' => 0], 'khatma' => ['pagesPerSession' => 20, 'pagesRead' => 0]]],
    ];
}

// ---- Verdict and projection ------------------------------------------------------------------------------------------------------------

/**
 * Everything that would stop a publication that changes the worship area, in Arabic. Only items THIS publication changes need their
 * references and a current approval: an older, untouched problem never stops unrelated content.
 */
function worshipProblems(array $draft, ?array $published, ?string $today = null): array
{
    $out = worshipOrderProblems($draft);
    foreach (worshipChangedItems($draft, $published) as $key => $row) {
        $label = $row['label'] !== '' ? ' «' . $row['label'] . '»' : '';
        foreach (worshipItemProblems($row['kind'], $row['item']) as $line) $out[] = $line;
        $state = worshipReviewState($draft, $key)['state'];
        if ($state !== 'approved') {
            $kind = ['dhikr' => 'الذكر', 'merit' => 'الفضيلة', 'hisn' => 'موضوع الحصن', 'dua' => 'الدعاء القرآني', 'dailyDua' => 'الدعاء اليومي', 'name' => 'الاسم'][$row['kind']];
            $out[] = $kind . $label . ($state === 'stale' ? ': عُدِّل بعد اعتماده، يلزم اعتماد جديد.' : ': غير معتمد، يلزم اعتماده قبل النشر.');
        }
    }
    $s = worshipStore($draft);
    foreach ([static fn () => worshipZakatValidate($s['zakat'], $today), static fn () => worshipDefaultsValidate($s['defaults'])] as $check) {
        try { $check(); } catch (InvalidArgumentException $failure) { $out[] = $failure->getMessage(); }
    }
    return array_values(array_unique($out));
}

/** Throws the first problem a publication that changes the worship area has. */
function worshipValidate(array $draft, ?array $published): void
{
    $problems = worshipProblems($draft, $published);
    if ($problems !== []) worshipFail($problems[0]);
}

/** What readers receive from this batch: the zakat presets and the new-plan defaults. Reviews and history never leave. */
function worshipPublic(array $payload, ?string $today = null): ?array
{
    if (!isset($payload['library']['worship'])) return null;
    $s = worshipStore($payload);
    $out = ['readerLevel' => WORSHIP_READER_LEVEL];
    foreach (['zakat' => static fn (array $v): array => worshipZakatValidate($v, $today), 'defaults' => 'worshipDefaultsValidate'] as $part => $fn) {
        try { $v = $fn($s[$part]); } catch (InvalidArgumentException) { $v = []; }
        if ($v !== []) $out[$part] = $v;
    }
    return count($out) > 1 ? $out : null;
}

function worshipProject(array $payload, ?string $today = null): array
{
    $public = worshipPublic($payload, $today);
    if ($public === null) {
        unset($payload['library']['worship']);
        if (isset($payload['library']) && $payload['library'] === []) unset($payload['library']);
    } else {
        $payload['library']['worship'] = $public;
    }
    return $payload;
}
