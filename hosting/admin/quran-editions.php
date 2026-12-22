<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/quran-resources.php';

/*
 * M4-11: mushaf editions the owner adds from the dashboard (REQ-012, M4-Q1), protocol `page-glyph-v1`.
 *
 * An edition is made from its three ORIGINAL files: the page layout (SQLite), the word glyphs (JSON or SQLite) and one font per
 * page (zip). They are read, tied together word by word and page by page, and written as one immutable version:
 *     <storage>/quran-editions/<key>/v<N>/manifest.json · p1.json … pN.json · p1.ttf … pN.ttf
 * The fonts are stored byte for byte as they came; nothing here draws, corrects or re-types a verse.
 *
 * What readers are offered is `library.quran.hosted` in the library draft, published only through the library's preview and
 * confirmation. The two editions of the Quran service (1 and 19) are not touched by any of this, and an edition added here needs
 * no change in the reader or in the service as long as it follows this protocol.
 */

const QURAN_EDITION_PROTOCOL = 'page-glyph-v1';
const QURAN_EDITION_READER_LEVEL = 2;
const QURAN_EDITION_MAX_PAGES = 1200;
const QURAN_EDITION_MAX_LINES = 20;
const QURAN_EDITION_MAX_VERSIONS = 9;
const QURAN_EDITION_MAX_HOSTED = 12;
const QURAN_EDITION_CHUNK = 2 * 1024 * 1024;
const QURAN_EDITION_UPLOAD_TTL = 86400;
const QURAN_EDITION_FILES = ['layout' => 20 * 1024 * 1024, 'words' => 60 * 1024 * 1024, 'fonts' => 300 * 1024 * 1024];
const QURAN_JUZ_STARTS = ['1:1', '2:142', '2:253', '3:93', '4:24', '4:148', '5:82', '6:111', '7:88', '8:41', '9:93', '11:6', '12:53', '15:1', '17:1',
    '18:75', '21:1', '23:1', '25:21', '27:56', '29:46', '33:31', '36:28', '39:32', '41:47', '46:1', '51:31', '58:1', '67:1', '78:1'];

/** Who published the original files. The licence itself is read and confirmed by the owner, never assumed from this list. */
function quranEditionSources(): array
{
    return ['qul' => ['ar' => 'QUL — مكتبة Tarteel للموارد القرآنية', 'en' => 'QUL — Quranic Universal Library (Tarteel)'],
        'kfgqpc' => ['ar' => 'مجمع الملك فهد لطباعة المصحف الشريف', 'en' => 'King Fahd Glorious Quran Printing Complex']];
}

function quranEditionRoot(): string
{
    $dir = defined('QURAN_EDITIONS_DIR') ? QURAN_EDITIONS_DIR : storage() . '/quran-editions';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('Mushaf edition storage unavailable');
    return $dir;
}

function quranEditionKey(mixed $value): string
{
    $key = quranKey($value, 'معرّف الطبعة');
    if (isset(quranFixedEditions()[$key])) quranFail('معرّف الطبعة محجوز لطبعة مثبّتة؛ مصحف المدينة ومصحف التجويد لا يُستبدلان.');
    return $key;
}

function quranEditionDirectory(string $key, int $version): string
{
    return quranEditionRoot() . '/' . quranEditionKey($key) . '/v' . $version;
}

// ---- Reading a font --------------------------------------------------------------------------------------------------------------------------

/** The table directory of a font that passed quranFontSfntValid(): tag => [offset, length]. */
function quranFontTables(string $ttf): array
{
    $tables = [];
    for ($i = 0, $n = unpack('n', $ttf, 4)[1]; $i < $n; $i++) {
        $row = unpack('a4tag/Nsum/Noffset/Nlength', $ttf, 12 + $i * 16);
        $tables[$row['tag']] = [$row['offset'], $row['length']];
    }
    return $tables;
}

/** Every character the font can really draw (its glyph is not «missing»), as code point => true. */
function quranFontCharacters(string $ttf): array
{
    [$at, $length] = quranFontTables($ttf)['cmap'] ?? [0, 0];
    if ($length < 4) return [];
    $cmap = substr($ttf, $at, $length);
    $u16 = static fn (int $o): int => $o + 2 <= strlen($cmap) ? unpack('n', $cmap, $o)[1] : 0;
    $u32 = static fn (int $o): int => $o + 4 <= strlen($cmap) ? unpack('N', $cmap, $o)[1] : 0;
    $out = [];
    for ($i = 0, $n = min(64, $u16(2)); $i < $n; $i++) {
        if (!in_array($u16(4 + $i * 8), [0, 3], true)) continue;   // Unicode and Windows encodings
        $t = $u32(4 + $i * 8 + 4);
        $format = $u16($t);
        if ($format === 4) {
            $segments = intdiv($u16($t + 6), 2);
            for ($s = 0; $s < $segments; $s++) {
                $end = $u16($t + 14 + 2 * $s);
                $start = $u16($t + 16 + 2 * $segments + 2 * $s);
                $delta = $u16($t + 16 + 4 * $segments + 2 * $s);
                $rangeAt = $t + 16 + 6 * $segments + 2 * $s;
                $range = $u16($rangeAt);
                for ($c = $start; $c <= $end && $c < 0xFFFF; $c++) {
                    $glyph = $range === 0 ? ($c + $delta) & 0xFFFF : $u16($rangeAt + $range + 2 * ($c - $start));
                    if ($range !== 0 && $glyph !== 0) $glyph = ($glyph + $delta) & 0xFFFF;
                    if ($glyph !== 0) $out[$c] = true;
                }
            }
        } elseif ($format === 12) {
            for ($g = 0, $groups = min(20000, $u32($t + 12)); $g < $groups; $g++) {
                $start = $u32($t + 16 + 12 * $g);
                $end = min($u32($t + 20 + 12 * $g), $start + 65535, 0x10FFFF);
                $glyph = $u32($t + 24 + 12 * $g);
                for ($c = $start; $c <= $end; $c++) if ($glyph + $c - $start !== 0) $out[$c] = true;
            }
        }
    }
    return $out;
}

/** The page number a page font carries in its own name (QCF_P003 → 3), or null when it carries none. */
function quranFontPageNumber(string $ttf): ?int
{
    [$at, $length] = quranFontTables($ttf)['name'] ?? [0, 0];
    if ($length < 6) return null;
    $name = substr($ttf, $at, $length);
    $head = unpack('nformat/ncount/nstrings', $name);
    for ($i = 0; $i < min(200, $head['count']); $i++) {
        if (6 + ($i + 1) * 12 > $length) break;
        $row = unpack('nplatform/nencoding/nlanguage/nid/nlength/noffset', $name, 6 + $i * 12);
        if (!in_array($row['id'], [1, 4, 6], true)) continue;
        $text = str_replace("\0", '', substr($name, $head['strings'] + $row['offset'], $row['length']));
        if (preg_match('/P(\d{3})(?!\d)/', $text, $m) === 1) return (int) $m[1];
    }
    return null;
}

// ---- Reading the original files ---------------------------------------------------------------------------------------------------------------

/** A download is often a zip with one file in it: the path of that file's bytes. */
function quranEditionUnwrap(string $path, string $extensions): string
{
    if (file_get_contents($path, false, null, 0, 4) !== "PK\x03\x04") return $path;
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) quranFail('ملف zip تالف.');
    try {
        $found = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if (preg_match('/\.(?:' . $extensions . ')\z/i', $entry['name']) === 1 && !str_contains($entry['name'], '__MACOSX')) $found[] = $entry;
        }
        if (count($found) !== 1 || $found[0]['size'] > 200 * 1024 * 1024) quranFail('يجب أن يحتوي ملف zip على ملف بيانات واحد (' . str_replace('|', ' أو ', $extensions) . ').');
        $target = $path . '.data';
        $in = $zip->getStream($found[0]['name']);
        if ($in === false || file_put_contents($target, $in) !== $found[0]['size']) throw new RuntimeException('Archive could not be read');
        return $target;
    } finally {
        $zip->close();
    }
}

function quranEditionSqlite(string $path): PDO
{
    return new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
}

/** The words of the edition in reading order: list of [id, surah, ayah, word, glyphs]. Refuses a gap, a repeat or a missing verse. */
function quranEditionWords(string $path): array
{
    $path = quranEditionUnwrap($path, 'json|db|sqlite|sqlite3');
    if (file_get_contents($path, false, null, 0, 15) === 'SQLite format 3') {
        $rows = quranEditionSqlite($path)->query('SELECT id, surah, ayah, word, text FROM words ORDER BY id')->fetchAll();
    } else {
        $rows = json_decode((string) file_get_contents($path), true, 8);
        if (!is_array($rows)) quranFail('ملف رموز الكلمات ليس JSON صالحًا.');
    }
    $words = [];
    foreach ($rows as $row) {
        if (!is_array($row)) quranFail('صف كلمة غير مفهوم.');
        $place = isset($row['location']) ? explode(':', (string) $row['location']) : [$row['surah'] ?? '', $row['ayah'] ?? '', $row['word'] ?? ''];
        $numbers = array_map(static fn (mixed $v): int => ctype_digit((string) $v) ? (int) $v : 0, [$row['id'] ?? 0, ...array_pad($place, 3, 0)]);
        $text = $row['text'] ?? '';
        if (count($numbers) !== 4 || min($numbers) < 1 || !is_string($text) || trim($text) === '' || strlen($text) > 64 || !mb_check_encoding($text, 'UTF-8')) quranFail('كلمة ناقصة البيانات عند ' . implode(':', $place) . '.');
        $words[] = [...$numbers, trim($text)];
    }
    unset($rows);
    usort($words, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
    $counts = quranSurahVerses();
    [$surah, $ayah, $word, $id] = [1, 0, 0, ($words[0][0] ?? 1) - 1];
    $verses = 0;
    foreach ($words as $w) {
        if ($w[0] !== $id + 1) quranFail('أرقام الكلمات غير متتابعة بعد ' . $id . '.');
        $id = $w[0];
        if ($w[1] === $surah && $w[2] === $ayah && $w[3] === $word + 1) { $word++; continue; }
        $next = $ayah < $counts[$surah - 1] ? [$surah, $ayah + 1] : [$surah + 1, 1];
        if ([$w[1], $w[2], $w[3]] !== [...$next, 1]) quranFail("كلمة خارج الترتيب: {$w[1]}:{$w[2]}:{$w[3]} بعد {$surah}:{$ayah}:{$word}.");
        [$surah, $ayah, $word] = [$next[0], $next[1], 1];
        $verses++;
    }
    if ($verses !== QURAN_TOTAL_VERSES) quranFail('رموز الكلمات تغطي ' . $verses . ' آية من ' . QURAN_TOTAL_VERSES . '.');
    return $words;
}

/** The printed lines: page => list of [line, type, centered, first word, last word, surah]. */
function quranEditionLayout(string $path): array
{
    $path = quranEditionUnwrap($path, 'db|sqlite|sqlite3');
    if (file_get_contents($path, false, null, 0, 15) !== 'SQLite format 3') quranFail('ملف تخطيط الصفحات ليس قاعدة SQLite.');
    try {
        $rows = quranEditionSqlite($path)->query('SELECT page_number, line_number, line_type, is_centered, first_word_id, last_word_id, surah_number FROM pages ORDER BY page_number, line_number')->fetchAll();
    } catch (PDOException) {
        quranFail('ملف التخطيط لا يحتوي على جدول pages بالأعمدة المتوقعة.');
    }
    $pages = [];
    foreach ($rows as $row) {
        [$page, $line] = [(int) $row['page_number'], (int) $row['line_number']];
        $type = ['ayah' => 'text', 'surah_name' => 'surah', 'basmallah' => 'basmala', 'basmala' => 'basmala'][$row['line_type']] ?? null;
        if ($type === null) quranFail('نوع سطر غير معروف في صفحة ' . $page . '؛ هذه الطبعة تحتاج بروتوكولًا أحدث.');
        if ($page !== count($pages) && $page !== count($pages) + 1) quranFail('ترتيب صفحات التخطيط مقطوع عند صفحة ' . $page . '.');
        if ($line < 1 || $line > QURAN_EDITION_MAX_LINES || (isset($pages[$page]) && end($pages[$page])[0] >= $line)) quranFail('رقم سطر غير صالح في صفحة ' . $page . '.');
        $pages[$page][] = [$line, $type, (int) $row['is_centered'] === 1, (int) $row['first_word_id'], (int) $row['last_word_id'], (int) $row['surah_number']];
    }
    if ($pages === [] || count($pages) > QURAN_EDITION_MAX_PAGES) quranFail('عدد صفحات التخطيط غير مقبول.');
    return $pages;
}

/** The page fonts inside the archive: page => entry index. Other files are ignored; a page named twice is refused. */
function quranEditionFontIndex(ZipArchive $zip): array
{
    $out = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->statIndex($i);
        if (str_contains($entry['name'], '__MACOSX') || preg_match('~(?:\A|/)(?:p|QCF_?P|page)?0*(\d{1,4})\.ttf\z~i', $entry['name'], $m) !== 1) continue;
        if (isset($out[(int) $m[1]])) quranFail('خط الصفحة ' . $m[1] . ' مكرر في الأرشيف.');
        if ($entry['size'] > QURAN_MAX_PAGE_FONT_BYTES) quranFail('خط الصفحة ' . $m[1] . ' أكبر من الحد.');
        $out[(int) $m[1]] = $i;
    }
    return $out;
}

// ---- Building a version ----------------------------------------------------------------------------------------------------------------------

function quranEditionMeta(array $in): array
{
    $source = (string) ($in['source'] ?? '');
    if (!isset(quranEditionSources()[$source])) quranFail('اختر مصدر الملفات من القائمة.');
    $riwaya = (string) ($in['riwaya'] ?? '');
    if (!in_array($riwaya, QURAN_RIWAYAT, true)) quranFail('الرواية غير معروفة في القائمة.');
    return ['name' => ['ar' => quranText($in['name_ar'] ?? null, 'الاسم بالعربية', 80), 'en' => quranText($in['name_en'] ?? null, 'الاسم بالإنجليزية', 80)],
        'riwaya' => $riwaya, 'source' => $source, 'license' => quranText($in['license'] ?? null, 'الترخيص كما كتبه المصدر', 200),
        'attribution' => ['ar' => quranText($in['attribution_ar'] ?? null, 'العزو بالعربية', 200), 'en' => quranText($in['attribution_en'] ?? null, 'العزو بالإنجليزية', 200)]];
}

/**
 * Builds the next version of an edition from its three files. Every word of every line must exist, once and in order, and be
 * drawable by the font of the page it is printed on; otherwise nothing is kept.
 *
 * @param array{layout:string,words:string,fonts:string} $files paths of the originals
 */
function quranEditionBuild(string $key, array $meta, array $files): array
{
    $key = quranEditionKey($key);
    $meta = quranEditionMeta($meta);
    @ini_set('memory_limit', '768M');
    @set_time_limit(600);
    $words = quranEditionWords($files['words']);
    $layout = quranEditionLayout($files['layout']);
    $base = quranEditionRoot() . '/' . $key;
    if (!is_dir($base) && !mkdir($base, 0700, true)) throw new RuntimeException('Edition folder unavailable');
    $versions = quranEditionVersions($key);
    if (count($versions) >= QURAN_EDITION_MAX_VERSIONS) quranFail('بلغت الطبعة الحد الأقصى من النسخ (' . QURAN_EDITION_MAX_VERSIONS . ').');
    $version = $versions === [] ? 1 : max($versions) + 1;
    $free = @disk_free_space($base);
    if ($free !== false && $free < 3 * (int) filesize($files['fonts']) + 200 * 1024 * 1024) quranFail('المساحة الفاضية لا تكفي لبناء الطبعة.');
    $zip = new ZipArchive();
    if ($zip->open($files['fonts'], ZipArchive::RDONLY) !== true) quranFail('أرشيف الخطوط ليس zip صالحًا.');
    $temporary = $base . '/build-' . bin2hex(random_bytes(6));
    mkdir($temporary, 0700);
    try {
        $fonts = quranEditionFontIndex($zip);
        $missing = array_diff(array_keys($layout), array_keys($fonts));
        if ($missing !== []) quranFail('خطوط صفحات ناقصة: ' . implode('، ', array_slice($missing, 0, 10)) . ' (العدد ' . count($missing) . ').');
        $index = [];
        $starts = [];
        $at = 0;
        $most = 0;
        $headers = [];
        $basmalas = 0;
        $total = 0;
        $warnings = [];
        foreach ($layout as $page => $lines) {
            $font = (string) $zip->getFromIndex($fonts[$page]);
            if (!quranFontSfntValid($font)) quranFail('خط الصفحة ' . $page . ' تالف.');
            $named = quranFontPageNumber($font);
            if ($named !== null && $named !== $page) quranFail('الخط المسمّى للصفحة ' . $page . ' هو في الأصل خط الصفحة ' . $named . '.');
            $has = quranFontCharacters($font);
            $out = [];
            foreach ($lines as [$line, $type, $centered, $first, $last, $surah]) {
                $most = max($most, $line);
                if ($type === 'surah') {
                    if ($surah < 1 || $surah > 114 || isset($headers[$surah])) quranFail('عنوان سورة غير صالح أو مكرر في صفحة ' . $page . '.');
                    $headers[$surah] = $page;
                    $out[] = ['n' => $line, 't' => 'surah', 's' => $surah];
                    continue;
                }
                if ($type === 'basmala') { $basmalas++; $out[] = ['n' => $line, 't' => 'basmala']; continue; }
                if (!isset($words[$at]) || $first !== $words[$at][0] || $last < $first) quranFail('السطر ' . $line . ' في صفحة ' . $page . ' لا يبدأ من الكلمة التالية؛ التخطيط لا يخص رموز هذه الطبعة.');
                $row = [];
                for (; isset($words[$at]) && $words[$at][0] <= $last; $at++) {
                    [, $s, $a, , $text] = $words[$at];
                    foreach (mb_str_split($text) as $char) {
                        if ($char !== ' ' && !isset($has[mb_ord($char)])) quranFail('الكلمة ' . $s . ':' . $a . ' غير موجودة في خط الصفحة ' . $page . '؛ الخطوط لا تخص رموز هذه الطبعة.');
                    }
                    $row[] = [$s . ':' . $a, $text];
                }
                if ($words[$at - 1][0] !== $last) quranFail('السطر ' . $line . ' في صفحة ' . $page . ' ينتهي بكلمة غير موجودة.');
                $out[] = ['n' => $line, 't' => 'text', 'c' => $centered, 'w' => $row];
                if (!isset($starts[$page])) {
                    $begin = $words[$at - count($row)];
                    if ($begin[3] !== 1) quranFail('الصفحة ' . $page . ' تبدأ في وسط آية؛ هذا يحتاج بروتوكولًا أحدث من ' . QURAN_EDITION_PROTOCOL . '.');
                    $starts[$page] = $begin[1] . ':' . $begin[2];
                }
            }
            if (!isset($starts[$page])) quranFail('الصفحة ' . $page . ' بلا آيات.');
            $data = quranEditionJson(['protocol' => QURAN_EDITION_PROTOCOL, 'edition' => $key, 'page' => $page, 'lines' => $out]);
            foreach (['json' => $data, 'ttf' => $font] as $extension => $bytes) {
                if (file_put_contents("{$temporary}/p{$page}.{$extension}", $bytes) !== strlen($bytes)) throw new RuntimeException('Edition file could not be written');
            }
            $index[] = [hash('sha256', $data), strlen($data), hash('sha256', $font), strlen($font)];
            $total += strlen($data) + strlen($font);
        }
        if ($at !== count($words)) quranFail('التخطيط ينتهي قبل آخر كلمة (' . (count($words) - $at) . ' كلمة بلا سطر).');
        if (count($headers) !== 114) $warnings[] = 'عناوين السور في التخطيط ' . count($headers) . ' من 114.';
        if ($basmalas !== 112) $warnings[] = 'أسطر البسملة في التخطيط ' . $basmalas . ' (المتوقع 112).';
        $order = quranVerseOrder();
        $juz = [];
        foreach (QURAN_JUZ_STARTS as $verse) {
            $page = 1;
            foreach ($starts as $number => $first) if ($order[$first] <= $order[$verse]) $page = $number;
            $juz[] = $page;
        }
        $manifest = ['protocol' => QURAN_EDITION_PROTOCOL, 'key' => $key, 'version' => $version, 'readerLevel' => QURAN_EDITION_READER_LEVEL] + $meta
            + ['pages' => count($layout), 'linesPerPage' => $most, 'verses' => QURAN_TOTAL_VERSES, 'words' => count($words), 'bytes' => $total, 'pageStarts' => array_values($starts), 'juzPages' => $juz,
                'originals' => array_map(static fn (string $path): string => (string) hash_file('sha256', $path), ['layout' => $files['layout'], 'words' => $files['words'], 'fonts' => $files['fonts']]), 'files' => $index];
        file_put_contents($temporary . '/manifest.json', quranEditionJson($manifest));
        if (!rename($temporary, $base . '/v' . $version)) throw new RuntimeException('Edition could not be stored');
        return ['key' => $key, 'version' => $version, 'manifest' => hash_file('sha256', $base . '/v' . $version . '/manifest.json'), 'pages' => count($layout), 'bytes' => $total, 'warnings' => $warnings];
    } finally {
        $zip->close();
        if (is_dir($temporary)) quranEditionDropBuild($temporary);
        foreach (['layout', 'words'] as $kind) if (is_file($files[$kind] . '.data')) @unlink($files[$kind] . '.data');
    }
}

/** Removes the unfinished folder this build itself made. */
function quranEditionDropBuild(string $dir): void
{
    if (preg_match('~/build-[a-f0-9]{12}\z~', $dir) !== 1) return;
    foreach (glob($dir . '/*') ?: [] as $file) @unlink($file);
    @rmdir($dir);
}

function quranEditionJson(array $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** "surah:ayah" => its place in the Mushaf, from 0. */
function quranVerseOrder(): array
{
    static $order = null;
    if ($order !== null) return $order;
    $order = [];
    foreach (quranSurahVerses() as $i => $count) for ($a = 1; $a <= $count; $a++) $order[($i + 1) . ':' . $a] = count($order);
    return $order;
}

// ---- Stored versions -------------------------------------------------------------------------------------------------------------------------

/** @return list<int> */
function quranEditionVersions(string $key): array
{
    $out = [];
    foreach (glob(quranEditionRoot() . '/' . quranEditionKey($key) . '/v*', GLOB_ONLYDIR) ?: [] as $dir) if (preg_match('/v(\d{1,4})\z/', $dir, $m) === 1) $out[] = (int) $m[1];
    sort($out);
    return $out;
}

/** Every edition that has at least one built version. */
function quranEditionKeys(): array
{
    $out = [];
    foreach (glob(quranEditionRoot() . '/*', GLOB_ONLYDIR) ?: [] as $dir) if (glob($dir . '/v*', GLOB_ONLYDIR)) $out[] = basename($dir);
    sort($out);
    return $out;
}

function quranEditionManifest(string $key, int $version): ?array
{
    $path = quranEditionDirectory($key, $version) . '/manifest.json';
    if (!is_file($path) || is_link($path)) return null;
    $manifest = json_decode((string) file_get_contents($path), true);
    return is_array($manifest) && ($manifest['key'] ?? null) === $key && ($manifest['version'] ?? null) === $version ? $manifest : null;
}

/** Reads every file of a version again. Returns the pages that are missing or not what was built; empty means whole. */
function quranEditionDamaged(string $key, int $version): array
{
    $manifest = quranEditionManifest($key, $version);
    if ($manifest === null) return [0];
    $dir = quranEditionDirectory($key, $version);
    $bad = [];
    foreach ($manifest['files'] as $i => [$data, , $font]) {
        $page = $i + 1;
        if (@hash_file('sha256', "{$dir}/p{$page}.json") !== $data || @hash_file('sha256', "{$dir}/p{$page}.ttf") !== $font) $bad[] = $page;
    }
    return $bad;
}

/** One page ready to draw in the dashboard preview. */
function quranEditionPage(string $key, int $version, int $page): ?array
{
    $data = json_decode((string) @file_get_contents(quranEditionDirectory($key, $version) . "/p{$page}.json"), true);
    return is_array($data) && ($data['page'] ?? null) === $page ? $data : null;
}

// ---- The draft: what readers are offered -----------------------------------------------------------------------------------------------------

/** What one version says about itself, as stored in the draft and sent to readers. */
function quranHostedEntry(string $key, int $version, bool $available, string $rights): array
{
    $m = quranEditionManifest($key, $version) ?? quranFail('هذه النسخة من الطبعة غير موجودة.');
    return ['key' => $key, 'version' => $version, 'manifest' => (string) hash_file('sha256', quranEditionDirectory($key, $version) . '/manifest.json'), 'available' => $available, 'rights' => $rights,
        'protocol' => $m['protocol'], 'readerLevel' => $m['readerLevel'], 'name' => $m['name'], 'riwaya' => $m['riwaya'], 'source' => $m['source'], 'license' => $m['license'],
        'attribution' => $m['attribution'], 'pages' => $m['pages'], 'linesPerPage' => $m['linesPerPage'], 'bytes' => $m['bytes']];
}

/** Offers a built version (a first one, a newer one, or an older one again). [$rights] is what the owner confirmed about the licence. */
function quranHostedUse(array $payload, string $key, int $version, string $rights): array
{
    $store = quranStoreOf($payload);
    $rights = quranText($rights, 'ما تأكدت منه بخصوص الترخيص', 300);
    if (($bad = quranEditionDamaged($key, $version)) !== []) quranFail('ملفات الطبعة ناقصة أو تغيّرت (صفحات: ' . implode('، ', array_slice($bad, 0, 8)) . ').');
    $store['hosted'] = array_values(array_filter($store['hosted'], static fn (array $h): bool => $h['key'] !== $key));
    if (count($store['hosted']) >= QURAN_EDITION_MAX_HOSTED) quranFail('الحد الأقصى ' . QURAN_EDITION_MAX_HOSTED . ' طبعة مستضافة.');
    $store['hosted'][] = quranHostedEntry($key, $version, true, $rights);
    return quranStoreWrite($payload, $store);
}

/** Stops an edition or gives it back. It stays in the list as stopped, so a reader who chose it is told, not left with a blank page. */
function quranHostedToggle(array $payload, string $key, bool $available): array
{
    $store = quranStoreOf($payload);
    foreach ($store['hosted'] as $i => $row) {
        if ($row['key'] !== $key) continue;
        $store['hosted'][$i]['available'] = $available;
        return quranStoreWrite($payload, $store);
    }
    quranFail('الطبعة ليست في المسودة.');
}

/** Quick checks of the drafted editions (the files are hashed again when the publication is previewed and when it runs). */
function quranHostedProblems(array $rows): array
{
    $problems = [];
    foreach ($rows as $row) {
        $key = (string) ($row['key'] ?? '?');
        try {
            if (m4PreviewCanonical(quranHostedEntry(quranEditionKey($key), (int) ($row['version'] ?? 0), ($row['available'] ?? null) === true, quranText($row['rights'] ?? null, 'تأكيد الترخيص', 300))) !== m4PreviewCanonical($row)) {
                $problems[] = 'بيانات الطبعة «' . $key . '» لا تطابق ملفاتها. اختر النسخة من جديد.';
            }
        } catch (InvalidArgumentException $failure) {
            $problems[] = 'الطبعة «' . $key . '»: ' . $failure->getMessage();
        }
    }
    return $problems;
}

/** Fingerprints of the files behind the offered editions, for the publication's confirmation. */
function quranHostedAssets(array $payload): array
{
    $out = [];
    foreach (quranStoreOf($payload)['hosted'] as $row) {
        if ($row['available'] !== true) continue;
        $out[$row['key']] = quranEditionDamaged($row['key'], $row['version']) === [] ? $row['manifest'] : 'damaged';
    }
    ksort($out);
    return $out;
}

/** The entry without what is only the owner's note. */
function quranHostedPublic(array $rows): array
{
    return array_map(static function (array $row): array { unset($row['rights']); return $row; }, $rows);
}

// ---- Uploading the originals ------------------------------------------------------------------------------------------------------------------

function quranEditionUploads(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS quran_edition_uploads (id TEXT PRIMARY KEY, edition TEXT NOT NULL, kind TEXT NOT NULL, bytes INTEGER NOT NULL, sha256 TEXT NOT NULL,
        received INTEGER NOT NULL DEFAULT 0, done INTEGER NOT NULL DEFAULT 0, actor TEXT NOT NULL, created_at INTEGER NOT NULL)');
}

function quranEditionUploadPath(string $id): string
{
    if (preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) quranFail('رقم الرفع غير صالح.');
    return quranEditionRoot() . '/upload-' . $id . '.part';
}

function quranEditionUploadDrop(PDO $db, string $id): void
{
    @unlink(quranEditionUploadPath($id));
    $db->prepare('DELETE FROM quran_edition_uploads WHERE id = ?')->execute([$id]);
}

/** Starts, or goes on with, one original. The same file for the same edition continues from what the server already holds. */
function quranEditionUploadStart(PDO $db, string $actor, string $key, string $kind, int $bytes, string $sha256): array
{
    quranEditionUploads($db);
    $key = quranEditionKey($key);
    if (!isset(QURAN_EDITION_FILES[$kind])) quranFail('نوع الملف: التخطيط أو رموز الكلمات أو الخطوط.');
    if ($bytes < 100 || $bytes > QURAN_EDITION_FILES[$kind]) quranFail('حجم الملف غير مقبول لهذا النوع.');
    if (preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1) quranFail('بصمة SHA-256 غير صالحة.');
    $old = $db->prepare('SELECT id FROM quran_edition_uploads WHERE done = 0 AND created_at < ?');
    $old->execute([time() - QURAN_EDITION_UPLOAD_TTL]);
    foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $id) quranEditionUploadDrop($db, (string) $id);
    $same = $db->prepare('SELECT * FROM quran_edition_uploads WHERE edition = ? AND kind = ? AND actor = ?');
    $same->execute([$key, $kind, $actor]);
    foreach ($same->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ((int) $row['bytes'] === $bytes && $row['sha256'] === $sha256 && @filesize(quranEditionUploadPath($row['id'])) === (int) $row['received']) {
            return ['uploadId' => $row['id'], 'chunkBytes' => QURAN_EDITION_CHUNK, 'received' => (int) $row['received']];
        }
        quranEditionUploadDrop($db, (string) $row['id']);
    }
    $free = @disk_free_space(quranEditionRoot());
    if ($free !== false && $free < $bytes + 200 * 1024 * 1024) quranFail('المساحة الفاضية لا تكفي للرفع.');
    $id = bin2hex(random_bytes(16));
    if (file_put_contents(quranEditionUploadPath($id), '') === false) throw new RuntimeException('Upload could not start');
    @chmod(quranEditionUploadPath($id), 0600);
    $db->prepare('INSERT INTO quran_edition_uploads(id, edition, kind, bytes, sha256, actor, created_at) VALUES (?,?,?,?,?,?,?)')->execute([$id, $key, $kind, $bytes, $sha256, $actor, time()]);
    return ['uploadId' => $id, 'chunkBytes' => QURAN_EDITION_CHUNK, 'received' => 0];
}

function quranEditionUpload(PDO $db, string $actor, string $id): array
{
    quranEditionUploads($db);
    $q = $db->prepare('SELECT * FROM quran_edition_uploads WHERE id = ? AND actor = ?');
    $q->execute([$id, $actor]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: quranFail('الرفع غير موجود أو انتهت مهلته.');
}

function quranEditionUploadChunk(PDO $db, string $actor, string $id, int $offset, string $data): array
{
    $row = quranEditionUpload($db, $actor, $id);
    $length = strlen($data);
    if ($length < 1 || $length > QURAN_EDITION_CHUNK) quranFail('حجم الجزء غير مقبول.');
    if ($offset !== (int) $row['received']) quranFail('ترتيب الأجزاء غير صحيح. المستلَم حتى الآن: ' . $row['received'] . ' بايت.');
    if ($offset + $length > (int) $row['bytes']) quranFail('الأجزاء تتجاوز الحجم المعلن.');
    $path = quranEditionUploadPath($id);
    if (!is_file($path) || filesize($path) !== $offset) throw new RuntimeException('Upload file is out of step');
    if (file_put_contents($path, $data, FILE_APPEND | LOCK_EX) !== $length) throw new RuntimeException('Chunk could not be written');
    $db->prepare('UPDATE quran_edition_uploads SET received = ? WHERE id = ?')->execute([$offset + $length, $id]);
    return ['received' => $offset + $length];
}

function quranEditionUploadFinish(PDO $db, string $actor, string $id): array
{
    $row = quranEditionUpload($db, $actor, $id);
    if ((int) $row['received'] !== (int) $row['bytes']) quranFail('الرفع غير مكتمل: المستلَم ' . $row['received'] . ' من ' . $row['bytes'] . ' بايت.');
    if (hash_file('sha256', quranEditionUploadPath($id)) !== $row['sha256']) {
        quranEditionUploadDrop($db, $id);
        quranFail('بصمة الملف لا تطابق ما أُعلن عند البدء. أعد الرفع.');
    }
    $db->prepare('UPDATE quran_edition_uploads SET done = 1 WHERE id = ?')->execute([$id]);
    return ['edition' => $row['edition'], 'kind' => $row['kind']];
}

/** The complete originals waiting to be built: edition => kind => row. */
function quranEditionReadyFiles(PDO $db, string $actor): array
{
    quranEditionUploads($db);
    $q = $db->prepare('SELECT * FROM quran_edition_uploads WHERE done = 1 AND actor = ? ORDER BY created_at');
    $q->execute([$actor]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $out[$row['edition']][$row['kind']] = $row;
    return $out;
}

/** Builds from the uploaded originals and lets them go only when the version is stored. */
function quranEditionBuildUploaded(PDO $db, string $actor, string $key, array $meta): array
{
    $ready = quranEditionReadyFiles($db, $actor)[quranEditionKey($key)] ?? [];
    $missing = array_diff(array_keys(QURAN_EDITION_FILES), array_keys($ready));
    if ($missing !== []) quranFail('ارفع الملفات الثلاثة أولًا. الناقص: ' . implode('، ', array_map(static fn (string $k): string => ['layout' => 'التخطيط', 'words' => 'رموز الكلمات', 'fonts' => 'الخطوط'][$k], $missing)) . '.');
    $built = quranEditionBuild($key, $meta, array_map(static fn (array $row): string => quranEditionUploadPath($row['id']), $ready));
    foreach ($ready as $row) quranEditionUploadDrop($db, $row['id']);
    return $built;
}

// ---- What readers fetch -----------------------------------------------------------------------------------------------------------------------

/** The published, available entry of an edition version, or null. Nothing else is ever served to the public. */
function quranHostedLive(PDO $db, string $key, int $version): ?array
{
    $published = $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn();
    $payload = is_string($published) ? json_decode($published, true) : null;
    foreach (is_array($payload) ? quranStoreOf($payload)['hosted'] : [] as $row) {
        if ($row['key'] === $key && $row['version'] === $version && $row['available'] === true) return $row;
    }
    return null;
}

/** ?feed=quran-edition (the manifest) and ?feed=quran-edition-file (one page's data or font). */
function serveQuranEdition(PDO $db, string $feed, array $query, string $method, ?string $ifNoneMatch): never
{
    header('X-Content-Type-Options: nosniff');
    $refuse = static function (int $status, string $code): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['error' => $code]);
        exit;
    };
    if (!in_array($method, ['GET', 'HEAD'], true)) { header('Allow: GET, HEAD'); $refuse(405, 'METHOD'); }
    $key = is_string($query['key'] ?? null) ? $query['key'] : '';
    $version = filter_var($query['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999]]);
    if (preg_match('/\A[a-z][a-z0-9-]{2,40}\z/', $key) !== 1 || $version === false) $refuse(400, 'BAD_REQUEST');
    $live = quranHostedLive($db, $key, $version);
    $manifest = $live === null ? null : quranEditionManifest($key, $version);
    if ($manifest === null) $refuse(404, 'EDITION_NOT_PUBLISHED');
    $dir = quranEditionDirectory($key, $version);
    if ($feed === 'quran-edition') {
        [$path, $hash, $type] = [$dir . '/manifest.json', $live['manifest'], 'application/json; charset=utf-8'];
    } else {
        $page = filter_var($query['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $manifest['pages']]]);
        $kind = $query['kind'] ?? '';
        if ($page === false || !in_array($kind, ['data', 'font'], true)) $refuse(400, 'BAD_REQUEST');
        $row = $manifest['files'][$page - 1];
        [$path, $hash, $type] = $kind === 'data' ? ["{$dir}/p{$page}.json", $row[0], 'application/json; charset=utf-8'] : ["{$dir}/p{$page}.ttf", $row[2], 'font/ttf'];
    }
    $bytes = is_link($path) ? false : @file_get_contents($path);
    if ($bytes === false || hash('sha256', $bytes) !== $hash) { error_log("mushaf edition file does not match its manifest: {$key} v{$version}"); $refuse(503, 'FILE_UNAVAILABLE'); }
    header('Content-Type: ' . $type);
    header('ETag: "' . $hash . '"');
    header('Cache-Control: no-cache');   // a stopped edition must stop; an unchanged file costs one 304
    if (trim((string) $ifNoneMatch) === '"' . $hash . '"') { http_response_code(304); exit; }
    header('Content-Length: ' . strlen($bytes));
    if ($method !== 'HEAD') echo $bytes;
    exit;
}

/** The owner's private preview of a built page: its own font through a same-origin stylesheet (the dashboard allows no inline style). */
function serveQuranEditionPreview(string $what, string $key, int $version, int $page): never
{
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    $manifest = preg_match('/\A[a-z][a-z0-9-]{2,40}\z/', $key) === 1 && !isset(quranFixedEditions()[$key]) ? quranEditionManifest($key, $version) : null;
    if ($manifest === null || $page < 1 || $page > $manifest['pages']) { http_response_code(404); exit; }
    if ($what === 'font') {
        header('Content-Type: font/ttf');
        readfile(quranEditionDirectory($key, $version) . "/p{$page}.ttf");
        exit;
    }
    header('Content-Type: text/css; charset=utf-8');
    echo '@font-face{font-family:"mushaf-preview";src:url("?quran_edition_preview=font&key=' . rawurlencode($key) . '&version=' . $version . '&page=' . $page . '") format("truetype")}'
        . '.mushaf-sheet .glyphs{font-family:"mushaf-preview"}';
    exit;
}
