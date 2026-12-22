<?php
declare(strict_types=1);

/*
 * A SYNTHETIC mushaf package for contract tests (M4-11): three files in the shapes QUL publishes (layout SQLite, words JSON, zip of
 * page fonts), covering all 6,236 verses. The glyphs are plain boxes and the layout is invented: it proves the protocol, never a
 * real mushaf.
 */

/** A small valid TrueType font: one box glyph per code point in [$codes], named for its page. */
function qesFont(int $page, array $codes): string
{
    sort($codes);
    $n = count($codes);
    $glyph = static function (int $width): string {   // a box as one contour of four points
        $x = [80, $width - 160, 0, -($width - 160)];
        $y = [0, 0, 700, 0];
        return pack('n5', 1, 80, 0, $width - 80, 700) . pack('n', 3) . pack('n', 0) . "\x01\x01\x01\x01"
            . implode('', array_map(static fn (int $v): string => pack('n', $v & 0xFFFF), $x)) . implode('', array_map(static fn (int $v): string => pack('n', $v & 0xFFFF), $y));
    };
    $glyf = '';
    $loca = pack('N', 0);
    $hmtx = '';
    for ($i = 0; $i <= $n; $i++) {
        $width = 500 + ($i % 7) * 90;
        $g = $glyph($width);
        $glyf .= $g . str_repeat("\0", (4 - strlen($g) % 4) % 4);
        $loca .= pack('N', strlen($glyf));
        $hmtx .= pack('nn', $width, 80);
    }
    $ends = $starts = $deltas = '';
    foreach ($codes as $i => $code) { $ends .= pack('n', $code); $starts .= pack('n', $code); $deltas .= pack('n', ($i + 1 - $code) & 0xFFFF); }
    $segments = $n + 1;
    $power = 2 ** (int) floor(log($segments, 2));
    $sub = pack('n', $segments * 2) . pack('n3', $power * 2, (int) log($power, 2), ($segments - $power) * 2) . $ends . pack('n', 0xFFFF) . pack('n', 0) . $starts . pack('n', 0xFFFF) . $deltas . pack('n', 1) . str_repeat("\0\0", $segments);
    $cmap = pack('n2', 0, 1) . pack('n2N', 3, 1, 12) . pack('n3', 4, strlen($sub) + 6, 0) . $sub;
    $strings = '';
    $records = '';
    foreach ([1 => sprintf('SYN_P%03d', $page), 2 => 'Regular', 4 => sprintf('SYN_P%03d', $page), 6 => sprintf('SYN_P%03d', $page)] as $id => $text) {
        $wide = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
        $records .= pack('n6', 3, 1, 0x409, $id, strlen($wide), strlen($strings));
        $strings .= $wide;
    }
    $tables = [
        'OS/2' => pack('n', 4) . pack('n', 600) . pack('n2', 400, 5) . pack('n', 0) . str_repeat("\0", 20) . pack('n', 0) . str_repeat("\0", 10) . str_repeat("\0", 16) . 'SYN ' . pack('n3', 64, $codes[0], end($codes)) . pack('n3', 800, 65336, 0) . pack('n2', 900, 200) . str_repeat("\0", 8) . pack('n5', 500, 700, 0, 32, 1),
        'cmap' => $cmap, 'glyf' => $glyf,
        'head' => pack('N4n2', 0x00010000, 0x00010000, 0, 0x5F0F3CF5, 3, 1000) . str_repeat("\0", 16) . pack('n4', 0, 0, 1040, 700) . pack('n5', 0, 8, 2, 1, 0),
        'hhea' => pack('N', 0x00010000) . pack('n3', 900, 65336, 0) . pack('n', 1040) . pack('n3', 0, 0, 1040) . pack('n3', 1, 0, 0) . str_repeat("\0", 8) . pack('n2', 0, $n + 1),
        'hmtx' => $hmtx, 'loca' => $loca, 'maxp' => pack('N', 0x00010000) . pack('n14', $n + 1, 4, 1, 0, 0, 2, 0, 0, 0, 0, 0, 0, 0, 0),
        'name' => pack('n3', 0, 4, 6 + strlen($records)) . $records . $strings, 'post' => pack('N', 0x00030000) . str_repeat("\0", 28),
    ];
    $sum = static function (string $bytes): int { $t = 0; foreach (unpack('N*', $bytes . str_repeat("\0", (4 - strlen($bytes) % 4) % 4)) as $v) $t = ($t + $v) & 0xFFFFFFFF; return $t; };
    $at = 12 + 16 * count($tables);
    $directory = pack('Nn4', 0x00010000, count($tables), 128, 3, count($tables) * 16 - 128);
    $body = '';
    foreach ($tables as $tag => $bytes) {
        $directory .= str_pad($tag, 4) . pack('N3', $sum($bytes), $at + strlen($body), strlen($bytes));
        $body .= $bytes . str_repeat("\0", (4 - strlen($bytes) % 4) % 4);
    }
    $font = $directory . $body;
    $head = $at + strpos($body, $tables['head']) + 8;
    return substr_replace($font, pack('N', (0xB1B0AFBA - $sum($font)) & 0xFFFFFFFF), $head, 4);
}

/** The package as arrays: words, layout rows and the characters of each page. */
function qesPackage(int $versesPerLine = 12, int $linesPerPage = 15): array
{
    $id = 0;
    $words = $rows = $chars = [];
    [$page, $line] = [1, 0];
    $next = static function () use (&$page, &$line, $linesPerPage): void { if (++$line > $linesPerPage) { $page++; $line = 1; } };
    foreach (quranSurahVerses() as $i => $count) {
        $surah = $i + 1;
        $next();
        $rows[] = [$page, $line, 'surah_name', 1, 0, 0, $surah];
        if ($surah !== 1 && $surah !== 9) { $next(); $rows[] = [$page, $line, 'basmallah', 1, 0, 0, 0]; }
        foreach (array_chunk(range(1, $count), $versesPerLine) as $ayahs) {
            $next();
            $first = $id + 1;
            foreach ($ayahs as $ayah) for ($w = 1; $w <= 2; $w++) {
                $code = 0xFB51 + count($chars[$page] ?? []);
                $chars[$page][] = $code;
                $words[] = [++$id, $surah, $ayah, $w, mb_chr($code)];
            }
            $rows[] = [$page, $line, 'ayah', count($ayahs) < $versesPerLine ? 1 : 0, $first, $id, 0];
        }
    }
    return ['words' => $words, 'rows' => $rows, 'chars' => $chars, 'pages' => $page];
}

/** Writes the package as the three files a person would upload. [$change] may damage it first. */
function qesFiles(string $dir, ?callable $change = null, bool $sqliteWords = false): array
{
    $p = qesPackage();
    $fonts = [];
    foreach ($p['chars'] as $page => $codes) $fonts["p{$page}.ttf"] = qesFont($page, $codes);
    $p['fonts'] = $fonts;
    if ($change !== null) $p = $change($p);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $files = ['layout' => $dir . '/layout.db', 'words' => $dir . '/words.json', 'fonts' => $dir . '/fonts.zip'];
    foreach ($files as $file) @unlink($file);
    $db = new PDO('sqlite:' . $files['layout'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE pages (page_number INTEGER, line_number INTEGER, line_type TEXT, is_centered INTEGER, first_word_id INTEGER, last_word_id INTEGER, surah_number INTEGER)');
    $db->beginTransaction();
    $q = $db->prepare('INSERT INTO pages VALUES (?,?,?,?,?,?,?)');
    foreach ($p['rows'] as $row) $q->execute($row);
    $db->commit();
    $q = $db = null;
    $json = [];
    foreach ($p['words'] as [$id, $s, $a, $w, $text]) $json["$s:$a:$w"] = ['id' => $id, 'surah' => (string) $s, 'ayah' => (string) $a, 'word' => (string) $w, 'location' => "$s:$a:$w", 'text' => $text];
    file_put_contents($files['words'], json_encode($json, JSON_UNESCAPED_UNICODE));
    $zip = new ZipArchive();
    $zip->open($files['fonts'], ZipArchive::CREATE);
    foreach ($p['fonts'] as $name => $bytes) $zip->addFromString($name, $bytes);
    $zip->close();
    return $files;
}

function qesMeta(array $over = []): array
{
    return $over + ['name_ar' => 'مصحف صناعي للاختبار', 'name_en' => 'Synthetic test mushaf', 'riwaya' => 'hafs', 'source' => 'qul', 'license' => 'Synthetic', 'attribution_ar' => 'صناعي', 'attribution_en' => 'Synthetic'];
}

function qesRemove(string $dir): void
{
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
        if (in_array(basename($path), ['.', '..'], true)) continue;
        is_dir($path) && !is_link($path) ? qesRemove($path) : @unlink($path);
    }
    @rmdir($dir);
}
