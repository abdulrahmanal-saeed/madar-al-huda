<?php
declare(strict_types=1);

/*
 * Reader text cleaning, applied while a lesson is sent. Stored revisions are never changed.
 *
 * Authoring codes point into the internal evidence register ("E02", "S05", "SRC-MUS-2664") and mean nothing to a
 * learner. Only positions where removing one cannot break a sentence are touched: a citation bracket, a list label,
 * a sentence or tail made of codes alone. A code used inside a sentence stays.
 *
 * A hadith number's letter ("8a") tells narrations apart, so it is dropped only inside a citation bracket of the
 * Arabic text, and only when the lesson cites that number with no other letter.
 */

/** Bump when a rule changes, so apps and the protocol 2 cache fetch the lessons again. */
const ACADEMY_TEXT_CLEAN_VERSION = 1;

/** Fields that hold references or grading data rather than text a learner reads. */
const ACADEMY_TEXT_SKIP = ['evidence', 'itemEvidence', 'sourceText', 'sourceCodes', 'sourceHeading', 'locator',
    'referenceCards', 'acceptedAlternatives', 'sourceDocuments', 'delivery', 'extraction', 'internal'];

const ACADEMY_CODE = '(?:[ES]\d{2}(?:\s*[–—-]\s*[ES]?\d{2})?|SRC-[A-Z0-9]+(?:-[A-Z0-9]+)*)(?![A-Za-z0-9-])';
const ACADEMY_CODES = ACADEMY_CODE . '(?:\s*[\/,،&]\s*' . ACADEMY_CODE . ')*';
const ACADEMY_LESSON_CODE = '(?:FND|INT|ADV)-[A-Z]{3}-\d{2,3}';

/** Removes the code pieces of one "(…)" or "[…]" group; returns '' when nothing else was in it. */
function academyCleanGroup(string $open, string $inner, string $close): string
{
    $parts = preg_split('/(\s*[،,؛;]\s*)/u', $inner, -1, PREG_SPLIT_DELIM_CAPTURE);
    $kept = '';
    $removed = false;
    $stop = '';
    for ($i = 0; $i < count($parts); $i += 2) {
        $piece = trim($parts[$i]);
        if (preg_match('/\A' . ACADEMY_CODES . '(\.?)\z/u', $piece, $m) === 1) {
            $removed = true;
            $stop = $m[1];
            continue;
        }
        if ($removed && $piece === 'موضع الشاهد') continue;
        $kept .= ($kept === '' ? '' : $parts[$i - 1]) . $parts[$i];
        $stop = '';
    }
    if (!$removed) return $open . $inner . $close;
    return trim($kept) === '' ? '' : $open . $kept . $stop . $close;
}

/** One line of reader text. */
function academyCleanLine(string $line, string $lang, array $ambiguous): string
{
    // Addresses are kept byte for byte.
    $urls = [];
    $line = preg_replace_callback('~https?://[^\s\]\)]+~u', static function (array $m) use (&$urls): string {
        $urls[] = $m[0];
        return "\x1A" . (count($urls) - 1) . "\x1A";
    }, $line);
    $before = $line;
    $codes = ACADEMY_CODES;

    // "… done. (E03)." keeps one full stop.
    $line = preg_replace('/([.؟?!])\s*(?:\(\s*' . $codes . '\.?\s*\)|\[\s*' . $codes . '\.?\s*\])\s*\.?/u', '$1', $line);
    // [مسلم، E02] and (E02/E03).
    $line = preg_replace_callback('/(\s*)(?:(\[)([^\[\]]*)\]|(\()([^()]*)\))/u', static function (array $m): string {
        $square = ($m[2] ?? '') === '[';
        $group = academyCleanGroup($square ? '[' : '(', $square ? $m[3] : $m[5], $square ? ']' : ')');
        return $group === '' ? '' : $m[1] . $group;
    }, $line);
    // "S01 • …" labels a list entry.
    $line = preg_replace('/\A\s*' . ACADEMY_CODE . '\s*•\s*/u', '', $line);
    $line = preg_replace('/' . ACADEMY_CODE . '\s*•\s*/u', '• ', $line);
    // "E01/E02، …" at the start of a line.
    $line = preg_replace('/\A\s*' . $codes . '\s*[:—–|،,]\s*/u', '', $line);
    // "Term | E03، …".
    $line = preg_replace('/(\|\s*)' . $codes . '\s*[،,]\s*/u', '$1', $line);
    // "Evidence: E01/E02" with nothing after it.
    $line = preg_replace('/\s*(?<![\p{L}])(?:Evidence|Sources?|References?|المصادر|المصدر|الأدلة|الدليل)\s*:\s*' . $codes . '\s*(?:\.|\z)/u', '', $line);
    // A sentence made of codes alone: ". E02." or ". E06,E08."
    $line = preg_replace('/(\A|[.؟?!])\s*' . $codes . '\s*(?:\.|\z)/u', '$1', $line);
    // "Title • E01، E04" and "rule | E01–E03".
    $line = preg_replace('/\s*[•|]\s*' . $codes . '\s*\z/u', '', $line);
    // "البناء العلمي | … | INT-AQD-01": the lesson's own code in its heading line.
    $line = preg_replace('/\A\s*' . ACADEMY_LESSON_CODE . '\s*[|•—–:]\s*/u', '', $line);
    $line = preg_replace('/\s*[|•]\s*' . ACADEMY_LESSON_CODE . '(?=\s*(?:\z|[|•]))/u', '', $line);

    if ($lang === 'ar') {
        $line = preg_replace_callback('/\[[^\[\]]*\]/u', static fn (array $m): string => preg_replace_callback(
            '/(?<![\p{L}\p{N}])([0-9٠-٩]{1,5})[a-f](?![\p{L}\p{N}])/u',
            static function (array $n) use ($ambiguous): string {
                if (isset($ambiguous[academyAsciiDigits($n[1])])) return $n[0];
                return strtr($n[1], ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤',
                    '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']);
            }, $m[0]), $line);
    }

    if ($line !== $before) $line = preg_match("/\A\s/u", $before) === 1 ? rtrim($line) : trim($line);
    return preg_replace_callback("/\x1A(\d+)\x1A/", static fn (array $m): string => $urls[(int) $m[1]], $line);
}

function academyAsciiDigits(string $value): string
{
    return strtr($value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
}

function academyCleanText(string $text, string $lang, array $ambiguous = [], bool $mayEmpty = false): string
{
    if (preg_match('/[ES]\d{2}|SRC-|(?:FND|INT|ADV)-|[0-9٠-٩][a-f]/u', $text) !== 1) return $text;
    $lines = explode("\n", $text);
    foreach ($lines as &$line) $line = academyCleanLine($line, $lang, $ambiguous);
    unset($line);
    $clean = implode("\n", $lines);
    // A text that was only a code stays, unless its place can be left out altogether.
    if (trim($clean) !== '') return $clean;
    return $mayEmpty ? '' : $text;
}

/** Hadith numbers a lesson cites with more than one letter. */
function academyAmbiguousNumbers(array $tree): array
{
    $seen = [];
    array_walk_recursive($tree, static function (mixed $value) use (&$seen): void {
        if (!is_string($value)) return;
        preg_match_all('/(?<![\p{L}\p{N}])([0-9٠-٩]{1,5})([a-f])(?![\p{L}\p{N}])/u', $value, $found, PREG_SET_ORDER);
        foreach ($found as $hit) $seen[academyAsciiDigits($hit[1])][$hit[2]] = true;
    });
    return array_filter($seen, static fn (array $letters): bool => count($letters) > 1);
}

/**
 * Cleans every {ar, en} text of a public structure, leaving ids, answers and reference fields alone. A paragraph or an
 * answer note that was only codes goes; anywhere else (an option, a table cell) such a text stays as it is.
 */
function academyCleanTree(array $node, array $ambiguous, bool $mayEmpty = false): array
{
    foreach ($node as $key => $value) {
        if (is_string($key) && in_array($key, ACADEMY_TEXT_SKIP, true)) continue;
        if ($key === 'blocks' && is_array($value) && array_is_list($value)) {
            $node[$key] = academyCleanBlocks($value, $ambiguous);
        } elseif (is_array($value)) {
            $node[$key] = academyCleanTree($value, $ambiguous, $mayEmpty || $key === 'feedback');
        } elseif (is_string($value) && ($key === 'ar' || $key === 'en')) {
            $node[$key] = academyCleanText($value, $key, $ambiguous, $mayEmpty);
        }
    }
    return $node;
}

function academyCleanBlocks(array $blocks, array $ambiguous): array
{
    $out = [];
    foreach ($blocks as $block) {
        if (!is_array($block)) {
            $out[] = $block;
            continue;
        }
        $text = is_array($block['text'] ?? null) ? $block['text'] : null;
        if ($text !== null) unset($block['text']);
        $block = academyCleanTree($block, $ambiguous);
        if ($text !== null) {
            $text = academyCleanTree($text, $ambiguous, true);
            if (trim((string) ($text['ar'] ?? '') . (string) ($text['en'] ?? '')) === '') continue;
            $block['text'] = $text;
        }
        $out[] = $block;
    }
    return $out;
}

/** A lesson title as lists show it: without the lesson's own code in front. */
function academyCleanTitle(mixed $title): mixed
{
    return is_array($title) ? academyCleanTree($title, []) : $title;
}
