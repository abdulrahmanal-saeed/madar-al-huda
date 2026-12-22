<?php
declare(strict_types=1);

require_once __DIR__ . '/advanced.php';

/*
 * M4-05: Quran resources the owner controls — mushaf editions, page fonts, reciters, translations — and how the Quran service is doing.
 * REQ-012 (editions) · REQ-013 (reciters) · REQ-014 (verse timing) · REQ-015 (translations) · REQ-020 (service health) · M4-Q1 · M4-Q2.
 *
 * Everything the owner decides lives in the library draft under `library.quran`:
 *     editions        [{key, available}]                   availability of the two editions the reader ships (tajweed, madinah)
 *     proposals       [{key, name, riwaya, source, ...}]   «add a mushaf» wizard drafts: private, never in the public feed
 *     fonts           [{key, kind, license, ...}]          font records (drafts): UI/reading fonts vs mushaf page fonts, kept apart
 *     hosted          [{key, version, available, ...}]    editions built from their original files and served by this site (quran-editions.php)
 *     audioSources    [{key, enabled}]                    the approved recitation sources in the order a reader tries them
 *     translations    [{key, enabled}]                     the supported translation catalog (fixed list)
 *     reciterDetails  [{id, riwaya, license, portrait, timing, disabledSurahs}]
 * and is published with the rest of the library, only through the M4-PRE preview and confirmation (library-m4.php).
 *
 * What it will NOT do, by design: edit a verse or a page image, accept a free server or font URL, accept an edition whose template or
 * page count the reader cannot render, swap a mushaf page font for a general font, or invent provider health it was never told.
 * The two editions the shipped reader knows are fixed; an added edition, a new general font and reciter metadata beyond the licensed
 * readers' own surah list need an app release (see m4ReleaseNeeds()). The shipped app ignores the keys it does not know.
 */

/** The reader level the installed app has. Anything that needs a higher level is held back from it. */
const QURAN_READER_LEVEL = 1;
const QURAN_PAGES = 604;
const QURAN_TOTAL_VERSES = 6236;
const QURAN_MAX_PAGE_FONT_BYTES = 1048576;
const QURAN_RIWAYAT = ['hafs', 'warsh', 'qalon', 'shuba', 'douri', 'susi'];

/** The editions the installed reader ships. Ids, folders and the Tanzil fall-back never change. */
function quranFixedEditions(): array
{
    $common = ['template' => 'qcf-v2-pages', 'pages' => QURAN_PAGES, 'riwaya' => 'hafs', 'source' => 'quran-foundation', 'readerLevel' => 1];
    return [
        'tajweed' => ['id' => 19, 'folder' => 'tajweed', 'ar' => 'مصحف التجويد', 'en' => 'Tajweed Mushaf', 'selectable' => true, 'default' => true] + $common,
        'madinah' => ['id' => 1, 'folder' => 'madinah', 'ar' => 'مصحف المدينة', 'en' => 'Madinah Mushaf', 'selectable' => true, 'default' => false] + $common,
        'tanzil' => ['id' => 0, 'folder' => 'tanzil', 'ar' => 'تنزيل', 'en' => 'Tanzil', 'selectable' => false, 'default' => false] + $common,
    ];
}

/** The page templates the reader can draw. A template not listed here needs a new build of the reader. */
function quranTemplates(): array
{
    return ['qcf-v2-pages' => ['pages' => QURAN_PAGES, 'files' => ['page-data', 'page-font'], 'fontBytesMax' => QURAN_MAX_PAGE_FONT_BYTES]];
}

/** Where an edition's pages may come from. */
function quranApprovedSources(): array
{
    return ['quran-foundation' => ['ar' => 'Quran Foundation', 'en' => 'Quran Foundation']];
}

/** Fonts the shipped build embeds: switching to one of them is a setting, not a download. */
function quranBundledFonts(): array
{
    return ['NotoSansArabic', 'NotoKufiArabic', 'NotoNaskhArabic', 'IBMPlexSansArabic', 'AmiriQuran', 'ReemKufi', 'Amiri'];
}

function quranFail(string $message): never
{
    throw new InvalidArgumentException($message);
}

function quranText(mixed $value, string $label, int $max = 120, bool $required = true): string
{
    $text = is_string($value) ? trim($value) : '';
    if ($text === '' && !$required) return '';
    if ($text === '' || mb_strlen($text) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text) === 1) quranFail($label . ': مطلوب وبحدّ ' . $max . ' حرفًا بلا رموز تحكم.');
    return $text;
}

function quranKey(mixed $value, string $label): string
{
    $key = is_string($value) ? trim($value) : '';
    if (preg_match('/\A[a-z][a-z0-9-]{2,40}\z/', $key) !== 1) quranFail($label . ': معرّف بحروف إنجليزية صغيرة وأرقام وشرطات (٣–٤١ حرفًا).');
    return $key;
}

/** A picture reference: https, no credentials/query, an image file, on a host a supported source owns. */
function quranPictureLink(mixed $value, string $label): string
{
    $url = is_string($value) ? trim($value) : '';
    $parts = parse_url($url);
    $host = strtolower((string) ($parts['host'] ?? ''));
    $allowed = $host === 'mp3quran.net' || str_ends_with($host, '.mp3quran.net') || $host === 'quran.foundation' || str_ends_with($host, '.quran.foundation');
    if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || !$allowed || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
        || isset($parts['query']) || isset($parts['fragment']) || strlen($url) > 300
        || preg_match('/\.(png|jpe?g|webp)\z/i', (string) ($parts['path'] ?? '')) !== 1) {
        quranFail($label . ': رابط صورة https من مصدر مدعوم (mp3quran.net أو quran.foundation) بلا بيانات دخول ولا استعلام.');
    }
    return $url;
}

// ---- The store -----------------------------------------------------------------------------------------------------------------------------

/** The stored choices with their defaults. Nothing is written by reading. */
function quranStoreOf(array $payload): array
{
    $q = $payload['library']['quran'] ?? [];
    $q = is_array($q) ? $q : [];
    $editions = [];
    foreach (quranFixedEditions() as $key => $edition) {
        if (!$edition['selectable']) continue;
        $editions[$key] = true;
    }
    foreach ($q['editions'] ?? [] as $row) {
        if (is_array($row) && isset($editions[$row['key'] ?? ''])) $editions[$row['key']] = ($row['available'] ?? true) === true;
    }
    $translations = [];
    foreach (quranTranslations() as $key => $_) $translations[$key] = true;
    foreach ($q['translations'] ?? [] as $row) {
        if (is_array($row) && isset($translations[$row['key'] ?? ''])) $translations[$row['key']] = ($row['enabled'] ?? true) === true;
    }
    return [
        'editions' => $editions,
        'proposals' => array_values(array_filter($q['proposals'] ?? [], 'is_array')),
        'hosted' => array_values(array_filter($q['hosted'] ?? [], static fn (mixed $h): bool => is_array($h) && is_string($h['key'] ?? null) && is_int($h['version'] ?? null) && is_bool($h['available'] ?? null))),
        'audioSources' => quranAudioOrder($q['audioSources'] ?? []),
        'fonts' => array_values(array_filter($q['fonts'] ?? [], 'is_array')),
        'translations' => $translations,
        'reciterDetails' => array_values(array_filter($q['reciterDetails'] ?? [], 'is_array')),
    ];
}

/** The store written back in its canonical, sorted form (an untouched default is not written as a change). */
function quranStoreWrite(array $payload, array $store): array
{
    $defaults = quranStoreOf([]);
    $out = [];
    $editions = [];
    foreach ($store['editions'] as $key => $available) if ($available !== $defaults['editions'][$key]) $editions[] = ['key' => $key, 'available' => $available];
    $translations = [];
    foreach ($store['translations'] as $key => $enabled) if ($enabled !== $defaults['translations'][$key]) $translations[] = ['key' => $key, 'enabled' => $enabled];
    if ($editions !== []) $out['editions'] = $editions;
    if ($translations !== []) $out['translations'] = $translations;
    if ($store['audioSources'] !== $defaults['audioSources']) $out['audioSources'] = $store['audioSources'];
    foreach (['proposals' => 'key', 'hosted' => 'key', 'fonts' => 'key', 'reciterDetails' => 'id'] as $field => $by) {
        $rows = $store[$field];
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a[$by] ?? ''), (string) ($b[$by] ?? '')));
        if ($rows !== []) $out[$field] = $rows;
    }
    if ($out === []) unset($payload['library']['quran']);
    else $payload['library']['quran'] = $out;
    if (isset($payload['library']) && $payload['library'] === []) unset($payload['library']);
    return $payload;
}

// ---- Editions (REQ-012, M4-Q1) --------------------------------------------------------------------------------------------------------------

/** Turns an installed edition on or off for readers. At least one selectable edition must stay on. */
function quranEditionAvailability(array $payload, string $key, bool $available): array
{
    $store = quranStoreOf($payload);
    if (!isset($store['editions'][$key])) quranFail('هذه الطبعة ليست من الطبعات المثبّتة في القارئ.');
    $store['editions'][$key] = $available;
    if (!in_array(true, $store['editions'], true)) quranFail('لا يمكن إيقاف كل الطبعات؛ يجب أن تبقى طبعة واحدة على الأقل متاحة.');
    return quranStoreWrite($payload, $store);
}

/**
 * Validates one «add a mushaf» wizard entry against what the reader can draw. Returns the normalised proposal.
 * It refuses a template, a page count or a source the reader does not support, and says why a new build would be needed.
 */
function quranProposalValidate(array $in): array
{
    $key = quranKey($in['key'] ?? null, 'معرّف الطبعة');
    $reserved = array_merge(array_keys(quranFixedEditions()), array_column(quranFixedEditions(), 'folder'));
    if (in_array($key, $reserved, true)) quranFail('معرّف الطبعة محجوز لطبعة مثبّتة؛ معرّفات المدينة والتجويد وتنزيل ومجلداتها لا تتغيّر.');
    $template = (string) ($in['template'] ?? '');
    $templates = quranTemplates();
    if (!isset($templates[$template])) quranFail('القالب «' . $template . '» لا يرسمه القارئ الحالي؛ طبعة بهذا القالب تحتاج بناءً جديدًا للقارئ ولا تُقبل هنا.');
    $pages = filter_var($in['pages'] ?? null, FILTER_VALIDATE_INT);
    if ($pages !== $templates[$template]['pages']) quranFail('عدد الصفحات (' . (is_int($pages) ? $pages : '؟') . ') غير الذي يدعمه القارئ لهذا القالب (' . $templates[$template]['pages'] . ')؛ يحتاج بناءً جديدًا.');
    $riwaya = (string) ($in['riwaya'] ?? '');
    if (!in_array($riwaya, QURAN_RIWAYAT, true)) quranFail('الرواية غير معروفة في القائمة.');
    $source = (string) ($in['source'] ?? '');
    if (!isset(quranApprovedSources()[$source])) quranFail('المصدر غير معتمد؛ المصادر المعتمدة: ' . implode('، ', array_keys(quranApprovedSources())) . '.');
    $version = (string) ($in['version'] ?? '');
    if (preg_match('/\A\d{1,3}\.\d{1,3}(\.\d{1,3})?\z/', $version) !== 1) quranFail('الإصدار بصيغة 1.0 أو 1.0.0.');
    $verses = filter_var($in['verseIndex'] ?? null, FILTER_VALIDATE_INT);
    if ($verses !== QURAN_TOTAL_VERSES) quranFail('فهرس الآيات (' . (is_int($verses) ? $verses : '؟') . ') لا يطابق عدد آيات المصحف (' . QURAN_TOTAL_VERSES . ').');
    $juz = filter_var($in['juzIndex'] ?? null, FILTER_VALIDATE_INT);
    if ($juz !== 30) quranFail('فهرس الأجزاء يجب أن يكون ٣٠ جزءًا.');
    $bytes = filter_var($in['downloadBytes'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 524288000]]);
    if ($bytes === false) quranFail('حجم التنزيل (بايت) رقم موجب حتى ٥٠٠ ميجابايت.');
    $hash = strtolower((string) ($in['sha256'] ?? ''));
    if (preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) quranFail('بصمة الحزمة SHA-256 (٦٤ خانة) مطلوبة.');
    $fonts = array_values(array_unique(array_map(static fn (mixed $k): string => quranKey($k, 'خط الصفحات'), (array) ($in['fontKeys'] ?? []))));
    sort($fonts);
    $proposal = [
        'key' => $key,
        'name' => ['ar' => quranText($in['name_ar'] ?? null, 'الاسم بالعربية', 80), 'en' => quranText($in['name_en'] ?? null, 'الاسم بالإنجليزية', 80)],
        'riwaya' => $riwaya, 'source' => $source, 'version' => $version, 'template' => $template, 'pages' => $pages,
        'verseIndex' => $verses, 'juzIndex' => $juz, 'downloadBytes' => $bytes, 'sha256' => $hash, 'fontKeys' => $fonts,
        'readerLevel' => QURAN_READER_LEVEL + 1,
    ];
    if (trim((string) ($in['cover'] ?? '')) !== '') $proposal['cover'] = quranPictureLink($in['cover'], 'الغلاف');
    return $proposal;
}

/** Everything that keeps a proposal from being «ready». Empty means complete. */
function quranProposalProblems(array $store, array $proposal): array
{
    $problems = [];
    $fonts = array_column($store['fonts'], null, 'key');
    if ($proposal['fontKeys'] === []) $problems[] = 'لا خط صفحات مرتبط بالطبعة.';
    foreach ($proposal['fontKeys'] as $key) {
        $font = $fonts[$key] ?? null;
        if ($font === null) { $problems[] = 'خط الصفحات «' . $key . '» غير مسجّل.'; continue; }
        if ($font['kind'] !== 'mushaf-page' || ($font['edition'] ?? null) !== $proposal['key'] || ($font['editionVersion'] ?? null) !== $proposal['version']) {
            $problems[] = 'الخط «' . $key . '» غير مطابق لهذه الطبعة وإصدارها.';
        }
        if (!in_array($font['license'], ['open', 'licensed'], true)) $problems[] = 'ترخيص الخط «' . $key . '» غير مثبت.';
    }
    return $problems;
}

function quranProposalSave(array $payload, array $in): array
{
    $store = quranStoreOf($payload);
    $proposal = quranProposalValidate($in);
    $store['proposals'] = array_values(array_filter($store['proposals'], static fn (array $p): bool => $p['key'] !== $proposal['key']));
    if (count($store['proposals']) >= 20) quranFail('الحد الأقصى ٢٠ مسودة طبعة.');
    $store['proposals'][] = $proposal;
    return quranStoreWrite($payload, $store);
}

function quranProposalRemove(array $payload, string $key): array
{
    $store = quranStoreOf($payload);
    $count = count($store['proposals']);
    $store['proposals'] = array_values(array_filter($store['proposals'], static fn (array $p): bool => $p['key'] !== $key));
    if (count($store['proposals']) === $count) quranFail('لا توجد مسودة طبعة بهذا المعرّف.');
    $store['fonts'] = array_values(array_filter($store['fonts'], static fn (array $f): bool => ($f['edition'] ?? null) !== $key));
    return quranStoreWrite($payload, $store);
}

/**
 * What a reader of the given level is offered: the installed editions that are on, and for a LATER level only, the proposals that
 * are complete. The installed reader (level 1) never sees a proposal; nothing here goes into the public feed.
 */
function quranEditionsFor(array $payload, int $readerLevel): array
{
    $store = quranStoreOf($payload);
    $out = [];
    foreach (quranFixedEditions() as $key => $edition) {
        if ($edition['selectable'] && $store['editions'][$key]) $out[] = ['key' => $key, 'id' => $edition['id'], 'name' => ['ar' => $edition['ar'], 'en' => $edition['en']], 'kind' => 'installed'];
    }
    foreach ($store['hosted'] as $row) {
        if ($row['available'] && $row['readerLevel'] <= $readerLevel) $out[] = ['key' => $row['key'], 'id' => null, 'name' => $row['name'], 'kind' => 'hosted'];
    }
    foreach ($store['proposals'] as $proposal) {
        if ($proposal['readerLevel'] <= $readerLevel && quranProposalProblems($store, $proposal) === []) $out[] = ['key' => $proposal['key'], 'id' => null, 'name' => $proposal['name'], 'kind' => 'proposal'];
    }
    return $out;
}

/** The edition a reader opens given what it saved: the saved one if still offered, else the default, else the first on. */
function quranEditionResolve(array $payload, ?string $saved, int $readerLevel = QURAN_READER_LEVEL): ?string
{
    $offered = array_column(quranEditionsFor($payload, $readerLevel), 'key');
    if ($saved !== null && in_array($saved, $offered, true)) return $saved;
    foreach (quranFixedEditions() as $key => $edition) if ($edition['default'] && in_array($key, $offered, true)) return $key;
    return $offered[0] ?? null;
}

/**
 * Checks a list of page numbers (an INDEX) against the page count. This proves the bookkeeping, NOT that any file is whole:
 * the result says so in `evidence`. Use quranEditionFolderCheck() for the files themselves.
 *
 * @param list<mixed> $pages
 */
function quranPageIndexCheck(array $pages, int $expected = QURAN_PAGES): array
{
    $seen = [];
    $duplicates = [];
    $outside = [];
    foreach ($pages as $page) {
        if (!is_int($page) || $page < 1 || $page > $expected) { $outside[] = is_scalar($page) ? (string) $page : gettype($page); continue; }
        if (isset($seen[$page])) $duplicates[$page] = true;
        $seen[$page] = true;
    }
    $missing = [];
    for ($page = 1; $page <= $expected; $page++) if (!isset($seen[$page])) $missing[] = $page;
    return ['evidence' => 'index-only', 'expected' => $expected, 'present' => count($seen), 'missing' => array_slice($missing, 0, 20), 'missingCount' => count($missing),
        'duplicates' => array_keys($duplicates), 'outOfRange' => array_slice($outside, 0, 20), 'ok' => $missing === [] && $duplicates === [] && $outside === []];
}

/** The same structure check the reader applies to a page font (SFNT header and table directory, within bounds). */
function quranFontSfntValid(string $bytes): bool
{
    $size = strlen($bytes);
    if ($size < 12 || $size > QURAN_MAX_PAGE_FONT_BYTES) return false;
    $version = unpack('N', substr($bytes, 0, 4))[1];
    if (!in_array($version, [0x00010000, 0x4F54544F, 0x74727565, 0x74797031], true)) return false;
    $tables = unpack('n', substr($bytes, 4, 2))[1];
    if ($tables < 1 || $tables > 128) return false;
    $directoryEnd = 12 + $tables * 16;
    if ($directoryEnd > $size) return false;
    $filled = 0;
    for ($i = 0; $i < $tables; $i++) {
        $record = unpack('Noffset/Nlength', substr($bytes, 12 + $i * 16 + 8, 8));
        if ($record['offset'] < $directoryEnd || $record['offset'] > $size || $record['length'] > $size - $record['offset']) return false;
        if ($record['length'] > 0) $filled++;
    }
    return $filled > 0;
}

/** One page's data file: it must name this edition and page, and every verse must have a key and glyphs, once. */
function quranPageDataValid(string $json, int $edition, int $page): bool
{
    $data = json_decode($json, true);
    if (!is_array($data) || ($data['edition'] ?? null) !== $edition || ($data['page'] ?? null) !== $page || !is_array($data['verses'] ?? null) || $data['verses'] === []) return false;
    $keys = [];
    foreach ($data['verses'] as $verse) {
        $key = is_array($verse) ? ($verse['key'] ?? null) : null;
        $words = is_array($verse) ? ($verse['words'] ?? null) : null;
        if (!is_string($key) || isset($keys[$key]) || !is_array($words) || $words === []) return false;
        $keys[$key] = true;
        foreach ($words as $word) if (!is_array($word) || !isset($word[1]) || !is_string($word[1]) || $word[1] === '') return false;
    }
    return true;
}

/**
 * The files themselves: p1.json … pN.json and p1.ttf … pN.ttf of one edition in a folder. Missing, damaged, wrong-edition and
 * oversize files are listed by page. This reads real bytes; run it on a real folder to prove a real edition.
 */
function quranEditionFolderCheck(string $dir, int $edition, int $expected = QURAN_PAGES): array
{
    $missing = [];
    $damaged = [];
    $bytes = 0;
    for ($page = 1; $page <= $expected; $page++) {
        $data = @file_get_contents($dir . '/p' . $page . '.json');
        $font = @file_get_contents($dir . '/p' . $page . '.ttf');
        if ($data === false || $font === false) { $missing[] = $page; continue; }
        $bytes += strlen($data) + strlen($font);
        if (!quranPageDataValid($data, $edition, $page) || !quranFontSfntValid($font)) $damaged[] = $page;
    }
    return ['evidence' => 'files', 'expected' => $expected, 'present' => $expected - count($missing), 'missing' => array_slice($missing, 0, 20), 'missingCount' => count($missing),
        'damaged' => array_slice($damaged, 0, 20), 'damagedCount' => count($damaged), 'bytes' => $bytes, 'ok' => $missing === [] && $damaged === []];
}

/** What a page preview of an edition can honestly claim. A proposal's pages cannot be drawn by the installed reader at all. */
function quranEditionPreviewPlan(?array $proposal): array
{
    $steps = ['التنقل بين الصفحات', 'البحث', 'التكبير', 'التشكيل', 'علامات الوقف', 'حدود الآيات', 'الوضع الفاتح', 'الوضع الداكن'];
    $proven = $proposal === null;
    return array_map(static fn (string $step): array => ['step' => $step, 'proven' => $proven,
        'basis' => $proven ? 'القارئ المثبّت يرسم هذه الطبعة ويجرَّب في اختبارات القارئ' : 'القارئ المثبّت لا يرسم هذه الطبعة؛ لا معاينة حقيقية قبل إصدار يدعمها'], $steps);
}

// ---- Fonts (M4-Q2) --------------------------------------------------------------------------------------------------------------------------

const QURAN_FONT_COVERAGE = ['letters', 'diacritics', 'digits', 'waqf-marks', 'verse-markers'];

/**
 * Validates a font record. A general (UI or reading) font and a mushaf PAGE font are different things: a page font is bound to one
 * edition, its version and a character map, and a general font may not carry those. There is no URL field: a font is registered by
 * its fingerprint and reaches a device only through the build or the approved page protocol.
 */
function quranFontValidate(array $in): array
{
    $key = quranKey($in['key'] ?? null, 'معرّف الخط');
    $kind = (string) ($in['kind'] ?? '');
    if (!in_array($kind, ['ui', 'reading', 'mushaf-page'], true)) quranFail('نوع الخط: واجهة أو قراءة أو صفحات مصحف.');
    $license = (string) ($in['license'] ?? '');
    if (!in_array($license, ['open', 'licensed', 'pending', 'unknown'], true)) quranFail('حالة الترخيص غير معروفة.');
    $style = (string) ($in['style'] ?? 'normal');
    $weight = filter_var($in['weight'] ?? 400, FILTER_VALIDATE_INT);
    if (!in_array($style, ['normal', 'italic'], true) || !is_int($weight) || $weight < 100 || $weight > 900 || $weight % 100 !== 0) quranFail('النمط أو الوزن غير صالح.');
    $languages = array_values(array_unique(array_map('strval', (array) ($in['languages'] ?? []))));
    sort($languages);
    if ($languages === [] || array_diff($languages, ['ar', 'en']) !== []) quranFail('لغة الخط: ar أو en.');
    $coverage = array_values(array_unique(array_map('strval', (array) ($in['coverage'] ?? []))));
    sort($coverage);
    if ($coverage === [] || array_diff($coverage, QURAN_FONT_COVERAGE) !== []) quranFail('التغطية من: ' . implode('، ', QURAN_FONT_COVERAGE) . '.');
    $source = quranText($in['source'] ?? null, 'مصدر الخط', 120);
    $font = ['key' => $key, 'kind' => $kind, 'name' => ['ar' => quranText($in['name_ar'] ?? null, 'الاسم بالعربية', 80), 'en' => quranText($in['name_en'] ?? null, 'الاسم بالإنجليزية', 80)],
        'source' => $source, 'license' => $license, 'style' => $style, 'weight' => $weight, 'languages' => $languages, 'coverage' => $coverage];
    $family = trim((string) ($in['family'] ?? ''));
    if ($kind === 'mushaf-page') {
        if ($family !== '') quranFail('خط صفحات المصحف لا يُسجَّل باسم عائلة عامة.');
        $font['edition'] = quranKey($in['edition'] ?? null, 'طبعة الخط');
        if (preg_match('/\A\d{1,3}\.\d{1,3}(\.\d{1,3})?\z/', (string) ($in['editionVersion'] ?? '')) !== 1) quranFail('إصدار الطبعة مطلوب لخط الصفحات.');
        $font['editionVersion'] = (string) $in['editionVersion'];
        if (preg_match('/\A[a-z0-9-]{3,40}\z/', (string) ($in['charmap'] ?? '')) !== 1) quranFail('خريطة المحارف مطلوبة لخط الصفحات.');
        $font['charmap'] = (string) $in['charmap'];
        if (isset(quranFixedEditions()[$font['edition']])) quranFail('خطوط صفحات الطبعات المثبّتة تأتي من خدمة القرآن وحدها ولا تُستبدل.');
    } else {
        foreach (['edition', 'editionVersion', 'charmap'] as $field) {
            if (trim((string) ($in[$field] ?? '')) !== '') quranFail('الخط العام لا يرتبط بطبعة ولا بخريطة محارف؛ سجّله خط صفحات إن كان كذلك.');
        }
        if ($family !== '') {
            if (!in_array($family, quranBundledFonts(), true)) quranFail('العائلة «' . $family . '» غير مضمّنة في البناء الحالي.');
            $font['family'] = $family;
        }
    }
    $limit = $kind === 'mushaf-page' ? QURAN_MAX_PAGE_FONT_BYTES : 8388608;
    if (($in['bytes'] ?? '') !== '' && ($in['bytes'] ?? null) !== null) {
        $bytes = filter_var($in['bytes'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $limit]]);
        if ($bytes === false) quranFail('حجم الخط خارج الحد (' . $limit . ' بايت).');
        $font['bytes'] = $bytes;
    }
    if (trim((string) ($in['sha256'] ?? '')) !== '') {
        $hash = strtolower((string) $in['sha256']);
        if (preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) quranFail('بصمة SHA-256 غير صالحة.');
        $font['sha256'] = $hash;
    }
    return $font;
}

/**
 * Where a font stands: draft (license not proven) · activatable (a font the build already embeds, switched by setting) ·
 * awaiting-release (registered and ready, but only a build that embeds it can show it).
 */
function quranFontState(array $font): array
{
    if (!in_array($font['license'], ['open', 'licensed'], true)) return ['state' => 'draft', 'note' => 'الترخيص غير مثبت؛ لا يُجهَّز قبل إثباته.', 'minRelease' => null];
    if ($font['kind'] !== 'mushaf-page' && isset($font['family'])) return ['state' => 'activatable', 'note' => 'خط مضمّن في البناء الحالي؛ تفعيله إعداد لا تنزيل.', 'minRelease' => null];
    return ['state' => 'awaiting-release', 'note' => 'بانتظار إصدار يدعمه؛ لا يصل أي جهاز قبل أن يضمّنه بناء معتمد.', 'minRelease' => 'next'];
}

/** What the sample preview of a font can honestly say: only a font the renderer has can be drawn. */
function quranFontSample(array $font): array
{
    $state = quranFontState($font);
    $real = $state['state'] === 'activatable';
    return ['samples' => ['letters' => 'ابتثجحخدذرزسشصضطظعغفقكلمنهوي', 'diacritics' => 'بِسْمِ ٱللَّهِ ٱلرَّحْمَٰنِ ٱلرَّحِيمِ', 'digits' => '٠١٢٣٤٥٦٧٨٩ 0123456789', 'waqf-marks' => 'ۖ ۗ ۘ ۙ ۚ ۛ ۜ', 'verse-markers' => '﴿١﴾'],
        'real' => $real, 'note' => $real ? 'العارض يملك هذا الخط.' : 'العارض لا يملك هذا الخط؛ لا معاينة حقيقية له قبل إصدار يدعمه.', 'claimed' => $font['coverage'],
        'checks' => ['التشكيل', 'الحروف', 'الأرقام', 'السطر', 'القص', 'التكبير', 'البديل']];
}

function quranFontSave(array $payload, array $in): array
{
    $store = quranStoreOf($payload);
    $font = quranFontValidate($in);
    if ($font['kind'] === 'mushaf-page') {
        $editions = array_column($store['proposals'], 'key');
        if (!in_array($font['edition'], $editions, true)) quranFail('طبعة الخط غير موجودة في مسودات الطبعات.');
    }
    $store['fonts'] = array_values(array_filter($store['fonts'], static fn (array $f): bool => $f['key'] !== $font['key']));
    if (count($store['fonts']) >= 60) quranFail('الحد الأقصى ٦٠ خطًا مسجّلًا.');
    $store['fonts'][] = $font;
    return quranStoreWrite($payload, $store);
}

function quranFontRemove(array $payload, string $key): array
{
    $store = quranStoreOf($payload);
    foreach ($store['proposals'] as $proposal) if (in_array($key, $proposal['fontKeys'], true)) quranFail('الخط مرتبط بمسودة الطبعة «' . $proposal['key'] . '»؛ أزل الارتباط أولًا.');
    $count = count($store['fonts']);
    $store['fonts'] = array_values(array_filter($store['fonts'], static fn (array $f): bool => $f['key'] !== $key));
    if (count($store['fonts']) === $count) quranFail('لا يوجد خط بهذا المعرّف.');
    return quranStoreWrite($payload, $store);
}

/** A general font may never take the place of a mushaf page font (or the reverse). Throws; the caller's store is untouched. */
function quranFontAssign(array $payload, string $editionKey, string $fontKey): array
{
    $store = quranStoreOf($payload);
    $font = array_column($store['fonts'], null, 'key')[$fontKey] ?? null;
    if ($font === null) quranFail('الخط غير مسجّل.');
    if (isset(quranFixedEditions()[$editionKey])) quranFail('خط صفحات طبعة مثبّتة يأتي من الخدمة ولا يُستبدل بخط آخر.');
    if ($font['kind'] !== 'mushaf-page') quranFail('لا يُستبدل خط صفحات مصحف بخط عام.');
    foreach ($store['proposals'] as &$proposal) {
        if ($proposal['key'] !== $editionKey) continue;
        if ($font['edition'] !== $editionKey || $font['editionVersion'] !== $proposal['version']) quranFail('الخط لا يطابق الطبعة وإصدارها.');
        $proposal['fontKeys'] = array_values(array_unique(array_merge($proposal['fontKeys'], [$fontKey])));
        sort($proposal['fontKeys']);
        unset($proposal);
        return quranStoreWrite($payload, $store);
    }
    quranFail('مسودة الطبعة غير موجودة.');
}

// ---- Translations (REQ-015) -----------------------------------------------------------------------------------------------------------------

/** The translations the Quran reader can take. Provider, language and attribution come from here, never from the owner. */
function quranTranslations(): array
{
    return ['quranenc:english_rwwad' => ['provider' => 'QuranEnc', 'host' => 'quranenc.com', 'providerKey' => 'english_rwwad', 'language' => 'en',
        'name' => ['ar' => 'ترجمة معاني القرآن الكريم إلى الإنجليزية (مركز رواد الترجمة)', 'en' => 'English translation of the meanings (Rowwad Translation Center)'],
        'attribution' => ['ar' => 'المصدر: موقع QuranEnc.com — مركز رواد الترجمة', 'en' => 'Source: QuranEnc.com — Rowwad Translation Center'],
        'edition' => 'يُقرأ إصدار الترجمة من المزوّد عند القراءة ويُعرض معها', 'verses' => QURAN_TOTAL_VERSES]];
}

function quranTranslationSet(array $payload, string $key, bool $enabled): array
{
    $store = quranStoreOf($payload);
    if (!isset($store['translations'][$key])) quranFail('هذه الترجمة ليست في الفهرس المدعوم.');
    $store['translations'][$key] = $enabled;
    return quranStoreWrite($payload, $store);
}

/** The ground truth: how many verses each of the 114 surahs has. */
function quranSurahVerses(): array
{
    static $counts = null;
    $counts ??= array_map(static fn (array $row): int => (int) $row[1], require __DIR__ . '/quran-surahs.php');
    return $counts;
}

/**
 * Checks a translation's verse map against the Mushaf: every surah, every verse once and in order, no empty text, nothing extra.
 * A map that does not match is refused with the first problems found. $rows: [['sura'=>int,'aya'=>int,'translation'=>string], ...]
 *
 * @return list<string> problems; empty means the map matches
 */
function quranTranslationMapProblems(array $rows): array
{
    $counts = quranSurahVerses();
    $next = array_fill(1, 114, 1);
    $problems = [];
    foreach ($rows as $i => $row) {
        $sura = is_array($row) ? filter_var($row['sura'] ?? null, FILTER_VALIDATE_INT) : false;
        $aya = is_array($row) ? filter_var($row['aya'] ?? null, FILTER_VALIDATE_INT) : false;
        $text = is_array($row) ? ($row['translation'] ?? null) : null;
        if ($sura === false || $aya === false || $sura < 1 || $sura > 114) { $problems[] = 'صف ' . ($i + 1) . ': سورة أو آية غير صالحة.'; continue; }
        if ($aya < 1 || $aya > $counts[$sura - 1]) { $problems[] = 'الآية ' . $sura . ':' . $aya . ' خارج السورة (عدد آياتها ' . $counts[$sura - 1] . ').'; continue; }
        if (!is_string($text) || trim($text) === '') { $problems[] = 'الآية ' . $sura . ':' . $aya . ' بلا ترجمة.'; continue; }
        if ($aya !== $next[$sura]) { $problems[] = 'الآية ' . $sura . ':' . $aya . ' ليست الترتيب المتوقع (' . $sura . ':' . $next[$sura] . ').'; if ($aya >= $next[$sura]) $next[$sura] = $aya + 1; continue; }
        $next[$sura]++;
    }
    for ($sura = 1; $sura <= 114; $sura++) {
        if ($next[$sura] !== $counts[$sura - 1] + 1) { $problems[] = 'السورة ' . $sura . ': ' . ($next[$sura] - 1) . ' آية من ' . $counts[$sura - 1] . '.'; }
    }
    return array_slice($problems, 0, 30);
}

// ---- Reciters (REQ-013) and verse timing (REQ-014) ------------------------------------------------------------------------------------------

/** The reciters the owner may pick from: the defaults plus the licensed MP3Quran sources. */
function quranReaderCatalog(): array
{
    return availableReaders();
}

/** The surahs a source really has audio for. A reader row without a list (the three defaults) covers all 114. */
function quranCatalogSurahs(array $source): array
{
    $list = $source['chapters'] ?? range(1, 114);
    return array_values(array_unique(array_map('intval', $list)));
}

function quranReciterDetailsValidate(array $in, array $catalog): array
{
    $id = (string) ($in['id'] ?? '');
    if (!isset($catalog[$id])) quranFail('القارئ غير موجود في قائمة المصادر.');
    $riwaya = (string) ($in['riwaya'] ?? 'hafs');
    if (!in_array($riwaya, QURAN_RIWAYAT, true)) quranFail('الرواية غير معروفة في القائمة.');
    $license = (string) ($in['license'] ?? 'listed');
    if (!in_array($license, ['listed', 'verified', 'restricted'], true)) quranFail('حالة الترخيص: مذكور في المصدر أو موثّق أو مقيَّد.');
    $timing = (string) ($in['timing'] ?? 'inherit');
    if (!in_array($timing, ['inherit', 'none'], true)) quranFail('سياسة التوقيت: من المزوّد المعتمد أو بلا تظليل.');
    $available = quranCatalogSurahs($catalog[$id]);
    $disabled = [];
    foreach ((array) ($in['disabledSurahs'] ?? []) as $surah) {
        $n = filter_var($surah, FILTER_VALIDATE_INT);
        if ($n === false || $n < 1 || $n > 114) quranFail('رقم سورة غير صالح.');
        if (!in_array($n, $available, true)) quranFail('السورة ' . $n . ' ليست متوفرة أصلًا في تسجيلات هذا القارئ.');
        $disabled[$n] = $n;
    }
    ksort($disabled);
    if (count($disabled) >= count($available)) quranFail('لا يمكن إيقاف كل سور القارئ؛ أزِله من القائمة بدل ذلك.');
    $out = ['id' => $id, 'riwaya' => $riwaya, 'license' => $license, 'timing' => $timing, 'disabledSurahs' => array_values($disabled)];
    if (trim((string) ($in['portrait'] ?? '')) !== '') $out['portrait'] = quranPictureLink($in['portrait'], 'صورة القارئ');
    return $out;
}

/** The surahs a reciter is offered for: what the source has, minus what the owner switched off. */
function quranReciterEffective(array $details, array $source): array
{
    return array_values(array_diff(quranCatalogSurahs($source), $details['disabledSurahs'] ?? []));
}

/**
 * Saves a reciter's details in the draft. For a licensed reader the reader row's own surah list follows (the shipped app reads it);
 * the three default readers have no list on their row, so their switched-off surahs wait for a newer reader.
 */
function quranReciterDetailsSave(array $payload, array $in, array $catalog): array
{
    $details = quranReciterDetailsValidate($in, $catalog);
    $store = quranStoreOf($payload);
    $store['reciterDetails'] = array_values(array_filter($store['reciterDetails'], static fn (array $d): bool => $d['id'] !== $details['id']));
    $store['reciterDetails'][] = $details;
    $payload = quranStoreWrite($payload, $store);
    if (isset($catalog[$details['id']]['chapters'])) {
        foreach ($payload['reciters'] ?? [] as $i => $row) {
            if (($row['id'] ?? null) === $details['id']) $payload['reciters'][$i]['chapters'] = quranReciterEffective($details, $catalog[$details['id']]);
        }
    }
    return $payload;
}

/** The problems with the reciters as drafted, against the audio each source really has. */
function quranReciterProblems(array $payload, array $catalog): array
{
    $details = array_column(quranStoreOf($payload)['reciterDetails'], null, 'id');
    $problems = [];
    foreach ($payload['reciters'] ?? [] as $row) {
        $id = (string) ($row['id'] ?? '');
        if (empty($row['enabled'])) continue;
        $source = $catalog[$id] ?? null;
        $name = (string) ($row['ar'] ?? $id);
        if ($source === null) { $problems[] = 'القارئ «' . $name . '» لم يعد في قائمة المصادر.'; continue; }
        $has = quranCatalogSurahs($source);
        $claimed = quranCatalogSurahs($row);
        $beyond = array_values(array_diff($claimed, $has));
        if ($beyond !== []) $problems[] = 'القارئ «' . $name . '» يدّعي سورًا بلا تسجيل في مصدره (' . implode('، ', array_slice($beyond, 0, 5)) . ').';
        if (array_intersect($claimed, $has) === []) $problems[] = 'القارئ «' . $name . '» بلا أي سورة متاحة.';
        if (($details[$id]['license'] ?? 'listed') === 'restricted') $problems[] = 'القارئ «' . $name . '» مقيَّد الترخيص ولا يُنشر مفعّلًا.';
    }
    foreach ($details as $id => $d) {
        if (!isset($catalog[$id])) $problems[] = 'تفاصيل قارئ «' . $id . '» لا مصدر له.';
    }
    return $problems;
}

/**
 * Whether the times of one surah's recording can drive the highlight. Mirrors the reader's own rule: every verse once and in order,
 * strictly increasing starts, each end after its start and inside the recording. Anything else means NO highlight — the audio plays on.
 *
 * @param list<array{0:int,1:int,2:int}> $ayahs [ayah, startMs, endMs]
 * @return array{status: string, usable: bool, highlight: string, problem: ?string}
 */
function quranTimingCheck(array $ayahs, int $verses, int $durationMs): array
{
    if ($ayahs === []) return ['status' => 'missing', 'usable' => false, 'highlight' => 'none', 'problem' => 'لا توقيت لهذه السورة'];
    $starts = [];
    $previous = -1;
    foreach ($ayahs as $row) {
        [$ayah, $start, $end] = $row;
        if ($ayah <= 0) continue;
        if ($ayah < count($starts) || $ayah > count($starts) + 1) return ['status' => 'regressive', 'usable' => false, 'highlight' => 'none', 'problem' => 'ترتيب الآيات في التوقيت غير متتابع'];
        if ($start <= $previous) return ['status' => 'regressive', 'usable' => false, 'highlight' => 'none', 'problem' => 'توقيت يرجع إلى الوراء عند الآية ' . $ayah];
        if ($end <= $start || $end > $durationMs) return ['status' => 'regressive', 'usable' => false, 'highlight' => 'none', 'problem' => 'نهاية الآية ' . $ayah . ' خارج التسجيل'];
        if (!isset($starts[$ayah])) $starts[$ayah] = $start;
        $previous = $start;
    }
    if (count($starts) !== $verses) return ['status' => 'partial', 'usable' => false, 'highlight' => 'none', 'problem' => count($starts) . ' آية من ' . $verses];
    return ['status' => 'complete', 'usable' => true, 'highlight' => 'verse', 'problem' => null];
}

// ---- Recitation sources ----------------------------------------------------------------------------------------------------------------------

/** The approved sources of recitation audio and its verse times, in the order today's reader tries them. Never a free address. */
function quranAudioSources(): array
{
    return ['quran-foundation' => ['ar' => 'Quran Foundation (عبر خدمة القرآن)', 'en' => 'Quran Foundation (through the Quran service)'], 'mp3quran' => ['ar' => 'MP3Quran', 'en' => 'MP3Quran']];
}

/** The stored order made whole: unknown rows are dropped, a source that is not named keeps its default place and stays on. */
function quranAudioOrder(mixed $rows): array
{
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $key = is_array($row) ? ($row['key'] ?? null) : null;
        if (is_string($key) && isset(quranAudioSources()[$key]) && !isset($out[$key])) $out[$key] = ['key' => $key, 'enabled' => ($row['enabled'] ?? true) === true];
    }
    foreach (quranAudioSources() as $key => $_) $out[$key] ??= ['key' => $key, 'enabled' => true];
    return array_values($out);
}

/** Sets which sources are used and which is tried first. [$order] names every source once. */
function quranAudioSourcesSet(array $payload, array $order, array $enabled): array
{
    $known = array_keys(quranAudioSources());
    $sorted = $order;
    sort($sorted);
    $expected = $known;
    sort($expected);
    if ($sorted !== $expected || array_diff($enabled, $known) !== []) quranFail('مصادر الصوت من القائمة المعتمدة فقط، وكل مصدر مرة واحدة.');
    if ($enabled === []) quranFail('لا يمكن إيقاف كل مصادر الصوت.');
    $store = quranStoreOf($payload);
    $store['audioSources'] = array_map(static fn (string $key): array => ['key' => $key, 'enabled' => in_array($key, $enabled, true)], array_values($order));
    return quranStoreWrite($payload, $store);
}

/** Enabled reciters left without a recording by the sources that are off. The three default readers and the licensed ones all have MP3Quran files. */
function quranAudioProblems(array $payload): array
{
    $on = array_column(array_filter(quranStoreOf($payload)['audioSources'], static fn (array $s): bool => $s['enabled']), 'key');
    if (in_array('mp3quran', $on, true)) return [];
    $silent = [];
    foreach ($payload['reciters'] ?? defaultReaders() as $row) if (!empty($row['enabled']) && !ctype_digit((string) ($row['id'] ?? ''))) $silent[] = (string) ($row['ar'] ?? $row['id']);
    return $silent === [] ? [] : ['إيقاف MP3Quran يترك قرّاء مفعّلين بلا تسجيل: ' . implode('، ', array_slice($silent, 0, 5)) . '. أوقفهم أولًا أو أبقِ المصدر.'];
}

// ---- The Quran service (REQ-020) ------------------------------------------------------------------------------------------------------------

const QURAN_HEALTH_RESOURCES = ['catalog', 'recitation', 'mushaf', 'translation', 'timing'];
const QURAN_HEALTH_STATES = ['ok', 'degraded', 'down', 'quota_exhausted'];
const QURAN_HEALTH_FAILURES = ['rate_limited', 'resource_unavailable', 'service_unavailable', 'timeout', 'request_failed', 'invalid_parameters'];

function quranHealthMigrate(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS quran_service_status (resource TEXT PRIMARY KEY, state TEXT NOT NULL, measured_at INTEGER NOT NULL,
        quota_limit INTEGER, quota_remaining INTEGER, last_failure_code TEXT, last_failure_at INTEGER)');
}

/**
 * Records one measurement the operator was actually given. Only these fields are accepted — no key, token, address or request detail
 * can be stored, because there is no place for them.
 */
function quranHealthRecord(PDO $db, array $in): void
{
    quranHealthMigrate($db);
    $allowed = ['resource', 'state', 'measuredAt', 'quotaLimit', 'quotaRemaining', 'lastFailureCode', 'lastFailureAt'];
    if (($extra = array_diff(array_keys($in), $allowed)) !== []) quranFail('حقول غير مسموحة في قياس الخدمة: ' . implode('، ', array_slice($extra, 0, 3)) . '.');
    if (!in_array($in['resource'] ?? null, QURAN_HEALTH_RESOURCES, true)) quranFail('المورد غير معروف.');
    if (!in_array($in['state'] ?? null, QURAN_HEALTH_STATES, true)) quranFail('حالة المورد غير معروفة.');
    $at = filter_var($in['measuredAt'] ?? null, FILTER_VALIDATE_INT);
    if ($at === false || $at < 1) quranFail('وقت القياس مطلوب.');
    $int = static function (mixed $v, string $label): ?int {
        if ($v === null) return null;
        $n = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($n === false) quranFail($label . ' رقم غير سالب.');
        return $n;
    };
    $limit = $int($in['quotaLimit'] ?? null, 'حد الحصة');
    $left = $int($in['quotaRemaining'] ?? null, 'المتبقي من الحصة');
    if ($limit !== null && $left !== null && $left > $limit) quranFail('المتبقي أكبر من حد الحصة.');
    $code = $in['lastFailureCode'] ?? null;
    if ($code !== null && !in_array($code, QURAN_HEALTH_FAILURES, true)) quranFail('رمز الفشل غير معروف.');
    $db->prepare('INSERT OR REPLACE INTO quran_service_status (resource, state, measured_at, quota_limit, quota_remaining, last_failure_code, last_failure_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$in['resource'], $in['state'], $at, $limit, $left, $code, $int($in['lastFailureAt'] ?? null, 'وقت آخر فشل')]);
}

/** What the dashboard shows for each resource: the stored measurement, or «unavailable» — never a guess. */
function quranHealthView(PDO $db, int $now): array
{
    quranHealthMigrate($db);
    $rows = array_column($db->query('SELECT * FROM quran_service_status')->fetchAll(PDO::FETCH_ASSOC), null, 'resource');
    $out = [];
    foreach (QURAN_HEALTH_RESOURCES as $resource) {
        $row = $rows[$resource] ?? null;
        if ($row === null) { $out[$resource] = ['available' => false, 'label' => 'غير متاح']; continue; }
        $out[$resource] = ['available' => true, 'state' => $row['state'], 'measuredAt' => (int) $row['measured_at'], 'stale' => $now - (int) $row['measured_at'] > 86400,
            'quotaLimit' => $row['quota_limit'] === null ? null : (int) $row['quota_limit'], 'quotaRemaining' => $row['quota_remaining'] === null ? null : (int) $row['quota_remaining'],
            'lastFailureCode' => $row['last_failure_code'], 'lastFailureAt' => $row['last_failure_at'] === null ? null : (int) $row['last_failure_at']];
    }
    return $out;
}

/** The fixed addresses a measurement may call. The Quran service itself is measured only where the host configured it. */
function quranHealthTargets(): array
{
    $targets = [
        'translation' => ['url' => 'https://quranenc.com/api/v1/translation/aya/english_rwwad/1/1', 'headers' => []],
        'timing' => ['url' => 'https://www.mp3quran.net/api/v3/ayat_timing/reads', 'headers' => []],
    ];
    $base = (string) getenv('MADAR_QURAN_HEALTH_URL');
    $key = (string) getenv('MADAR_QURAN_HEALTH_KEY');
    if ($key !== '' && preg_match('~\Ahttps://[a-z0-9.-]+(?:/[A-Za-z0-9._/-]*)?\z~', $base) === 1) {
        foreach (['catalog' => 'catalog?lang=ar', 'recitation' => 'recitation?surah=1&resource=159', 'mushaf' => 'mushaf?edition=1&page=1'] as $resource => $path) {
            $targets[$resource] = ['url' => rtrim($base, '/') . '/v1/' . $path, 'headers' => ['Authorization: Bearer ' . $key, 'apikey: ' . $key]];
        }
    }
    return $targets;
}

/** One GET with a short limit: [status or 0, lower-case headers]. The body is not kept. */
function quranHealthFetch(string $url, array $headers): array
{
    $found = [];
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$found): int {
            if (str_contains($line, ':')) { [$name, $value] = explode(':', $line, 2); $found[strtolower(trim($name))] = trim($value); }
            return strlen($line);
        }]);
    $ok = curl_exec($curl) !== false;
    $status = $ok ? (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 0;
    $late = curl_errno($curl) === CURLE_OPERATION_TIMEDOUT;
    curl_close($curl);
    return [$status, $found, $late];
}

/**
 * Measures the services now and records what was really answered. A quota is stored only when the provider states it; a resource
 * without a configured address is not measured and stays «unavailable».
 *
 * @return array{measured: list<string>, skipped: list<string>}
 */
function quranHealthProbe(PDO $db, int $now, ?callable $fetch = null, ?array $targets = null): array
{
    $fetch ??= 'quranHealthFetch';
    $targets ??= quranHealthTargets();
    $number = static fn (array $headers, string $name): ?int => ctype_digit($headers[$name] ?? '') ? (int) $headers[$name] : null;
    foreach ($targets as $resource => $target) {
        [$status, $headers, $late] = $fetch($target['url'], $target['headers']);
        $code = match (true) {
            $status >= 200 && $status < 300 => null, $late => 'timeout', $status === 429 => 'rate_limited', $status === 404 => 'resource_unavailable',
            $status === 400 => 'invalid_parameters', $status >= 500 => 'service_unavailable', default => 'request_failed',
        };
        $limit = $number($headers, 'x-ratelimit-limit');
        $left = $number($headers, 'x-ratelimit-remaining');
        if ($limit === null || $left === null || $left > $limit) $limit = $left = null;
        $before = quranHealthView($db, $now)[$resource];
        quranHealthRecord($db, ['resource' => $resource, 'state' => $code === null ? 'ok' : ($code === 'rate_limited' ? 'quota_exhausted' : ($code === 'resource_unavailable' || $code === 'invalid_parameters' ? 'degraded' : 'down')),
            'measuredAt' => $now, 'quotaLimit' => $limit, 'quotaRemaining' => $left, 'lastFailureCode' => $code ?? ($before['lastFailureCode'] ?? null), 'lastFailureAt' => $code === null ? ($before['lastFailureAt'] ?? null) : $now]);
    }
    return ['measured' => array_keys($targets), 'skipped' => array_values(array_diff(QURAN_HEALTH_RESOURCES, array_keys($targets)))];
}

// ---- Publication ----------------------------------------------------------------------------------------------------------------------------

/** Every problem that stops the draft from being published, in readable form. Empty means the Quran part may go ahead. */
function quranResourcesProblems(array $payload): array
{
    $problems = [];
    $store = quranStoreOf($payload);
    $catalog = quranReaderCatalog();
    foreach ($store['proposals'] as $proposal) {
        try { quranProposalValidate(['name_ar' => $proposal['name']['ar'], 'name_en' => $proposal['name']['en'], 'verseIndex' => $proposal['verseIndex'], 'juzIndex' => $proposal['juzIndex']] + $proposal); }
        catch (InvalidArgumentException $failure) { $problems[] = 'مسودة الطبعة «' . $proposal['key'] . '»: ' . $failure->getMessage(); }
    }
    foreach ($store['fonts'] as $font) {
        try { quranFontValidate(['name_ar' => $font['name']['ar'], 'name_en' => $font['name']['en']] + $font); }
        catch (InvalidArgumentException $failure) { $problems[] = 'الخط «' . ($font['key'] ?? '؟') . '»: ' . $failure->getMessage(); }
    }
    foreach ($store['reciterDetails'] as $details) {
        try { quranReciterDetailsValidate($details, $catalog); }
        catch (InvalidArgumentException $failure) { $problems[] = 'تفاصيل القارئ «' . ($details['id'] ?? '؟') . '»: ' . $failure->getMessage(); }
    }
    return array_merge($problems, quranHostedProblems($store['hosted']), quranAudioProblems($payload), quranReciterProblems($payload, $catalog));
}

function quranResourcesValidate(array $payload): void
{
    if (($problems = quranResourcesProblems($payload)) !== []) quranFail($problems[0]);
}

/**
 * What readers receive of the Quran settings: rebuilt from the fixed lists. Proposals and font drafts never leave the dashboard;
 * a stored value that no longer matches the lists is dropped, not repaired.
 */
function quranResourcesPublic(array $payload): ?array
{
    if (!isset($payload['library']['quran'])) return null;
    $store = quranStoreOf($payload);
    $catalog = quranReaderCatalog();
    $editions = [];
    foreach (quranFixedEditions() as $key => $edition) {
        if ($edition['selectable']) $editions[] = ['key' => $key, 'id' => $edition['id'], 'available' => $store['editions'][$key]];
    }
    $translations = [];
    foreach (quranTranslations() as $key => $t) {
        $translations[] = ['key' => $key, 'enabled' => $store['translations'][$key], 'language' => $t['language'], 'name' => $t['name'], 'attribution' => $t['attribution'], 'host' => $t['host']];
    }
    $reciters = [];
    foreach ($store['reciterDetails'] as $details) {
        try { $clean = quranReciterDetailsValidate($details, $catalog); } catch (InvalidArgumentException) { continue; }
        $reciters[] = $clean;
    }
    // Only private drafts stored (proposals, fonts), or every choice at its default: there is nothing for readers, so nothing is published.
    $defaults = quranStoreOf([]);
    if ($store['editions'] === $defaults['editions'] && $store['translations'] === $defaults['translations'] && $store['audioSources'] === $defaults['audioSources'] && $store['hosted'] === [] && $reciters === []) return null;
    return ['readerLevel' => QURAN_READER_LEVEL, 'editions' => $editions, 'translations' => $translations, 'reciters' => $reciters]
        + ($store['hosted'] === [] ? [] : ['hosted' => quranHostedPublic($store['hosted'])])
        + ($store['audioSources'] === $defaults['audioSources'] ? [] : ['audioSources' => $store['audioSources']]);
}

function quranResourcesProject(array $payload): array
{
    $public = quranResourcesPublic($payload);
    if ($public === null) unset($payload['library']['quran']);
    else $payload['library']['quran'] = $public;
    return $payload;
}

require_once __DIR__ . '/quran-editions.php';
