<?php
declare(strict_types=1);

/*
 * Google Docs JSON -> draft records, on the host. A faithful port of tool/academy/extract_docs.py: the same
 * layouts (Foundation, Intermediate, Advanced), the same rules (text is copied as written, ids are never
 * renamed, anything not placed is reported, never guessed). hosting/tests/academy_extract_parity_test.php
 * runs both implementations on the same documents and requires identical output.
 *
 * Pure functions: no database, no network. The Drive job runner feeds them documents.
 */
require_once __DIR__ . '/academy-extract-generic.php';

/** The deterministic readers' version, recorded with every AI reading so it can be traced and redone. Bump on reader changes. */
const ACADEMY_PARSER_VERSION = '2026.12.08';

const ACADEMY_X_ID = '(?:FND|INT|ADV)-(?:AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2,3}';

function axStrip(string $s): string
{
    return preg_replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/u', '', $s) ?? $s;
}

function axDigits(string $s): int
{
    return (int) strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
}

/** preg_match helper: groups or null. */
function axM(string $pattern, string $text): ?array
{
    return preg_match($pattern . 'u', $text, $m) === 1 ? $m : null;
}

function axQ(string $s): string
{
    return preg_quote($s, '/');
}

// ---------- Docs JSON -> lines ----------

function axRuns(array $paragraph): string
{
    $out = '';
    foreach ($paragraph['elements'] ?? [] as $e) $out .= $e['textRun']['content'] ?? '';
    return $out;
}

/** @return list<array{0:string,1:string}> [style, text] in reading order; table rows become one TABLE line. */
function academyDocLines(array $doc): array
{
    $content = $doc['content'] ?? $doc;
    $out = [];
    $walk = function (array $elements) use (&$out): void {
        foreach ($elements as $e) {
            if (isset($e['paragraph'])) {
                $text = rtrim(axRuns($e['paragraph']), "\n");
                if (axStrip($text) !== '') $out[] = [$e['paragraph']['paragraphStyle']['namedStyleType'] ?? 'NORMAL_TEXT', $text];
            } elseif (isset($e['table'])) {
                foreach ($e['table']['tableRows'] ?? [] as $row) {
                    $cells = [];
                    foreach ($row['tableCells'] ?? [] as $cell) {
                        $parts = [];
                        foreach ($cell['content'] ?? [] as $c) {
                            if (isset($c['paragraph']) && axStrip(axRuns($c['paragraph'])) !== '') $parts[] = axStrip(axRuns($c['paragraph']));
                        }
                        $cells[] = implode(' / ', $parts);
                    }
                    $out[] = ['TABLE', implode(' | ', $cells)];
                }
            }
        }
    };
    $tabs = function (array $items) use (&$tabs, $walk): void {
        foreach ($items as $tab) {
            $walk($tab['documentTab']['body']['content'] ?? []);
            $tabs($tab['childTabs'] ?? []);
        }
    };
    $tabs($content['tabs'] ?? []);
    if (empty($content['tabs'])) $walk($content['body']['content'] ?? []);
    return $out;
}

/** 'ar | en' -> [ar, en]; no separator means Arabic only. */
function axSplitBilingual(string $text): array
{
    if (str_contains($text, ' | ')) {
        [$ar, $en] = explode(' | ', $text, 2);
        return [axStrip($ar), axStrip($en)];
    }
    return [axStrip($text), ''];
}

/** 'عربي English' with no separator -> split at the first Latin word that follows Arabic. */
function axSplitMixed(string $text): array
{
    if (preg_match_all('/(?:(?<=\s)|^)(?=[A-Za-z“"\'‘][A-Za-z])/u', $text, $all, PREG_OFFSET_CAPTURE) > 0) {
        foreach ($all[0] as [, $byte]) {
            $before = substr($text, 0, $byte);
            if ($byte > 0 && preg_match('/[\x{0600}-\x{06FF}]/u', $before) === 1) return [axStrip($before), axStrip(substr($text, $byte))];
        }
    }
    return [axStrip($text), ''];
}

function axLocal(string $rest): array
{
    $sep = str_contains($rest, ' | ') ? ' | ' : (str_contains($rest, ' / ') ? ' / ' : null);
    if ($sep === null) return ['ar' => axStrip($rest), 'en' => ''];
    [$ar, $en] = explode($sep, $rest, 2);
    return ['ar' => axStrip($ar), 'en' => axStrip($en)];
}

/** {'ar','en'} when the line has exactly one ' / ' with text on both sides, else null. */
function axSlashPair(string $text): ?array
{
    $parts = explode(' / ', $text);
    if (count($parts) === 2 && axStrip($parts[0]) !== '' && axStrip($parts[1]) !== '') return ['ar' => axStrip($parts[0]), 'en' => axStrip($parts[1])];
    return null;
}

// ---------- article ----------

/** @return array{0:string,1:list<array>} */
/**
 * One document holding both articles (`Lesson AR EN`): ['ar' => lines, 'en' => lines] or null. The lesson id line
 * (`<lesson> | …`) opens each language; the second part starts at the title written just before its id line. Each
 * part must be written in one script (Arabic, or Latin), else nothing is split.
 */
function academySplitBilingualArticle(array $lines, string $lessonId): ?array
{
    $ids = [];
    foreach ($lines as $i => [, $t]) if (preg_match('/^' . axQ($lessonId) . '\s*\|/u', axStrip($t)) === 1) $ids[] = $i;
    if (count($ids) !== 2) return null;
    $start = $ids[1];
    for ($i = $ids[1] - 1; $i > $ids[0]; $i--) if (axStrip($lines[$i][1]) !== '') { $start = $i; break; }
    $parts = [array_slice($lines, 0, $start), array_slice($lines, $start)];
    $script = static function (array $part): ?string {
        $text = implode(' ', array_column($part, 1));
        $ar = preg_match_all('/[\x{0600}-\x{06FF}]/u', $text);
        $la = preg_match_all('/[A-Za-z]/u', $text);
        return $ar > 3 * $la ? 'ar' : ($la > 3 * $ar ? 'en' : null);
    };
    $langs = [$script($parts[0]), $script($parts[1])];
    if (!in_array('ar', $langs, true) || !in_array('en', $langs, true)) return null;
    // A part with no Title-style line: the line just before its id line is its title.
    foreach ($parts as $k => $part) {
        $filled = array_keys(array_filter($part, static fn(array $l): bool => axStrip($l[1]) !== ''));
        if (!in_array('TITLE', array_column($part, 0), true) && count($filled) >= 2 && preg_match('/^' . axQ($lessonId) . '\s*\|/u', axStrip($part[$filled[1]][1])) === 1) {
            $parts[$k][$filled[0]][0] = 'TITLE';
        }
    }
    return [$langs[0] => $parts[0], $langs[1] => $parts[1]];
}

function academyParseArticle(array $lines, string $language, ?string $lessonId = null): array
{
    $title = '';
    $blocks = [];
    // No line in the Title style: the first line, when it is the title written next to the lesson id, is the title.
    $first = null;
    if ($lessonId !== null && !array_filter($lines, static fn(array $l): bool => $l[0] === 'TITLE')) {
        $first = axgArticleTitle($lines, $lessonId);
    }
    foreach ($lines as [$style, $text]) {
        if ($first !== null && $title === '') {
            $title = $first;
        } elseif ($style === 'TITLE' && $title === '') {
            $title = $text;
        } elseif (str_starts_with($style, 'HEADING')) {
            $blocks[] = ['type' => 'heading', 'level' => (int) substr($style, -1), 'language' => $language, 'text' => [$language => $text]];
        } elseif ($style === 'TABLE') {
            $blocks[] = ['type' => 'table', 'language' => $language, 'text' => [$language => $text]];
        } else {
            $blocks[] = ['type' => 'paragraph', 'language' => $language, 'text' => [$language => $text]];
        }
    }
    return [$title, $blocks];
}

// ---------- review cards ----------

const ACADEMY_X_FRONT = ['الوجه', 'وجه', 'الأمام', 'أمام', 'Front', 'س', 'Q'];

/**
 * Layout D: `<L>-R01 • عنوان | Title`, then `الوجه: ar | en`, `الظهر: ar | en` and `المهارة: ar / en. الدليل <L>-E03.`
 * (س/ج, Q/A, Front/Back accepted). `F##` is read as an alias of `R##`: the same number is written once.
 */
function axFlashcardsHeaded(array $lines, string $lessonId): array
{
    $L = axQ($lessonId);
    $cards = [];
    $problems = [];
    $ci = -1;
    foreach ($lines as [$style, $text]) {
        $text = axStrip($text);
        $h = axM("/^({$L}-([RF])(\\d{2}))\\s*•\\s*(.+)$/", $text);
        if ($h !== null) {
            $cards[] = ['id' => $h[1], 'num' => $h[3], 'title' => axLocal($h[4]), 'side' => [], 'evidence' => [], 'skill' => null];
            $ci = count($cards) - 1;
            continue;
        }
        if (str_starts_with($style, 'HEADING')) { $ci = -1; continue; }
        // The closing review-schedule note belongs to the deck, not to the last card.
        if (preg_match('/^(?:مواعيد المراجعة|جدول المراجعة|المواعيد المقترحة|Review schedule)\s*:/u', $text) === 1) { $ci = -1; continue; }
        if ($ci < 0 || $style === 'TITLE') continue;
        if (count($cards[$ci]['side']) === 2 && preg_match('/^اعرض السؤال قبل الجواب/u', $text) === 1) { $ci = -1; continue; }
        $m = axM('/^(الوجه|وجه|الأمام|أمام|Front|الظهر|ظهر|الخلف|خلف|Back|س|ج|Q|A)\s*:\s*(.*)$/', $text);
        if ($m !== null) {
            $sideText = $m[2];
            if (preg_match("/\\s*•\\s*({$L}-E\\d{2}(?:\\s*[،,]\\s*{$L}-E\\d{2})*)\\.?\\s*$/u", $sideText, $tail, PREG_OFFSET_CAPTURE) === 1) {
                preg_match_all("/{$L}-E\\d{2}/u", $tail[1][0], $e);
                $cards[$ci]['evidence'] = array_values(array_unique(array_merge($cards[$ci]['evidence'], $e[0])));
                $sideText = substr($sideText, 0, $tail[0][1]);
            }
            $cards[$ci]['side'][in_array($m[1], ACADEMY_X_FRONT, true) ? 'front' : 'back'] = axLocal($sideText);
            continue;
        }
        $m = axM('/^(?:المهارة|مهارة|Skill)\s*:\s*(.*)$/', $text);
        if ($m !== null) {
            preg_match_all("/{$L}-E\\d{2}/u", $m[1], $e);
            $cards[$ci]['evidence'] = $e[0];
            $body = preg_split("/\\s+(?:الدليلان|الأدلة|الدليل|Evidence)\\s*:?\\s+(?={$L}-E)/u", $m[1], 2)[0];
            $cards[$ci]['skill'] = axLocal($body);
            continue;
        }
        // Headed cards can also have exactly two unlabeled bilingual lines.
        if (count($cards[$ci]['side']) < 2) {
            $sideText = $text;
            $evidence = [];
            if (preg_match("/\\s*•\\s*({$L}-E\\d{2}(?:\\s*[،,]\\s*{$L}-E\\d{2})*)\\.?\\s*$/u", $sideText, $tail, PREG_OFFSET_CAPTURE) === 1) {
                preg_match_all("/{$L}-E\\d{2}/u", $tail[1][0], $e);
                $evidence = $e[0];
                $sideText = substr($sideText, 0, $tail[0][1]);
            }
            $side = axLocal($sideText);
            if ($side['ar'] !== '' && $side['en'] !== '' && preg_match('/\p{Arabic}/u', $side['ar']) === 1 && preg_match('/[A-Za-z]/', $side['en']) === 1) {
                $field = isset($cards[$ci]['side']['front']) ? 'back' : 'front';
                $cards[$ci]['side'][$field] = $side;
                $cards[$ci]['evidence'] = array_values(array_unique(array_merge($cards[$ci]['evidence'], $evidence)));
                continue;
            }
        }
        $problems[] = "{$cards[$ci]['id']}: line not placed: " . mb_substr($text, 0, 80);
    }
    $out = [];
    $seen = [];
    foreach ($cards as $c) {
        if (isset($seen[$c['num']])) {
            $problems[] = "{$c['id']}: same card number as {$seen[$c['num']]}; written once";
            continue;
        }
        $seen[$c['num']] = $c['id'];
        $bad = false;
        foreach (['front', 'back'] as $side) {
            $v = $c['side'][$side] ?? null;
            if ($v === null || $v['ar'] === '' || $v['en'] === '') {
                $problems[] = "{$c['id']}: {$side} is missing its Arabic or English text; card not written";
                $bad = true;
                break;
            }
        }
        if ($bad) continue;
        $body = ['id' => $c['id'], 'title' => $c['title'], 'front' => $c['side']['front'], 'back' => $c['side']['back']];
        if ($c['skill'] !== null) $body['skill'] = $c['skill'];
        if ($c['evidence'] !== []) $body['evidence'] = $c['evidence'];
        $out[] = $body;
    }
    return [$out, $problems];
}

/** Every card id the document declares must come out as a card; a document with no card at all is a problem. */
/** Explicitly language-labelled card sides, independent of their order. */
function axFlashcardsLanguageLabels(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $detected = false;
    foreach ($lines as [, $text]) if (preg_match('/^(?:Front|Back)\s+(?:AR|EN)\s*:/i', axStrip($text)) === 1) { $detected = true; break; }
    if (!$detected) return null;
    $cards = $problems = [];
    $cur = null;
    foreach ($lines as [, $raw]) {
        $text = axStrip($raw);
        if ($text === '') continue;
        if (($m = axM("/^({$L}-[RF]\\d{2})\\s*\\|\\s*((?:O\\d+)(?:\\s*\\/\\s*O\\d+)*)\\s*\\|\\s*(.+)$/u", $text)) !== null) {
            $cur = $m[1];
            if (isset($cards[$cur])) { $problems[] = "{$cur}: duplicate card id"; continue; }
            $cards[$cur] = ['id' => $cur, 'objective' => $m[2], 'kind' => axLocal($m[3]), 'front' => [], 'back' => [], 'evidence' => []];
            continue;
        }
        if ($cur === null) continue;
        if (preg_match('/^(?:جدول المراجعة|المراجعة بعد|مراجعة بعد|Review schedule|Review after)/iu', $text) === 1) { $cur = null; continue; }
        if (($m = axM('/^(Front|Back)\s+(AR|EN)\s*:\s*(.+)$/iu', $text)) !== null) {
            $side = strtolower($m[1]); $lang = strtolower($m[2]);
            if (isset($cards[$cur][$side][$lang])) $problems[] = "{$cur}: duplicate {$side} {$lang}";
            $cards[$cur][$side][$lang] = $m[3];
            continue;
        }
        if (preg_match('/^(?:Evidence\s*:?\s+|Evidence:\s*)?E\d{2}\b/iu', $text) === 1) {
            $expanded = preg_replace_callback('/\bE(\d{2})\s*[–—-]\s*E(\d{2})\b/u', static function (array $r): string {
                $first = (int) $r[1]; $last = (int) $r[2];
                if ($last < $first) return $r[0];
                return implode('/', array_map(static fn(int $i): string => sprintf('E%02d', $i), range($first, $last)));
            }, $text) ?? $text;
            if (preg_match('/\bE\d{2}\s*[–—-]\s*E\d{2}\b/u', $expanded) === 1) $problems[] = "{$cur}: invalid evidence range";
            preg_match_all('/\bE\d{2}\b/u', $expanded, $refs);
            $cards[$cur]['evidence'] = array_values(array_unique(array_merge($cards[$cur]['evidence'], array_map(static fn(string $id): string => "{$lessonId}-{$id}", $refs[0]))));
            $cards[$cur]['locator'] = $text;
            continue;
        }
        $problems[] = "{$cur}: line not placed: " . mb_substr($text, 0, 80);
    }
    $out = [];
    foreach ($cards as $card) {
        $ok = true;
        foreach (['front','back'] as $side) foreach (['ar','en'] as $lang) if (empty($card[$side][$lang])) {
            $ok = false; $problems[] = "{$card['id']}: missing {$side} {$lang}";
        }
        if ($ok) $out[] = $card;
    }
    return [$out, $problems];
}

/** Inline four-side cards, with either a one-line or two-line card header. */
function axFlashcardsInlineSides(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $detected = false;
    foreach ($lines as [, $t]) if (preg_match('/وجه:\s*.+\s+ظهر:\s*.+\s+Front:\s*.+\s+Back:/u', $t) === 1) { $detected = true; break; }
    if (!$detected) return null;
    $out = $problems = $seen = [];
    $cur = null;
    foreach ($lines as [, $raw]) {
        $t = axStrip($raw);
        if ($t === '') continue;
        if (($m = axM("/^({$L}-[RF]\\d{2})\\s*\\|\\s*((?:O\\d+)(?:\\/O\\d+)*)(?:\\s*\\|\\s*(.*)|\\s*:\\s*(.*))$/u", $t)) !== null) {
            $cur = ['id' => $m[1], 'objective' => $m[2], 'sourceText' => [$t]];
            if (isset($seen[$cur['id']])) $problems[] = "{$cur['id']}: duplicate card id";
            $seen[$cur['id']] = true;
            $t = axStrip(($m[4] ?? '') !== '' ? $m[4] : $m[3]);
            if (!str_starts_with($t, 'وجه:')) continue;
        } elseif ($cur !== null) {
            $cur['sourceText'][] = $t;
        } else continue;
        $m = axM('/^وجه:\s*(.+?)\s+ظهر:\s*(.+?)\s+Front:\s*(.+?)\s+Back:\s*(.+?)\s+(E\d{2}(?:\s*[\/،,]\s*E\d{2})*)\.?$/u', $t);
        if ($m === null) { $problems[] = "{$cur['id']}: inline sides or evidence missing"; $cur = null; continue; }
        $cur['front'] = ['ar' => axStrip($m[1]), 'en' => axStrip($m[3])];
        $cur['back'] = ['ar' => axStrip($m[2]), 'en' => axStrip($m[4])];
        preg_match_all('/\bE\d{2}\b/u', $m[5], $refs);
        $cur['evidence'] = array_values(array_unique(array_map(static fn(string $id): string => "{$lessonId}-{$id}", $refs[0])));
        $out[] = $cur; $cur = null;
    }
    return [$out, $problems];
}

/** Separate front labels, combined bilingual back, and explicit source locator. */
function axFlashcardsCombinedBack(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    if (!array_filter($lines, static fn(array $l): bool => preg_match('/^ظهر\s*\/\s*Back:/u', axStrip($l[1])) === 1)) return null;
    $cards = $problems = []; $cur = null;
    foreach ($lines as [, $raw]) {
        $t = axStrip($raw);
        if ($t === '') continue;
        if (($m = axM("/^({$L}-R\\d{2})\\s*\\|\\s*((?:O\\d+)(?:\\/O\\d+)*)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $cur = $m[1];
            if (isset($cards[$cur])) { $problems[] = "{$cur}: duplicate card id"; continue; }
            $cards[$cur] = ['id' => $cur, 'objective' => $m[2], 'kind' => axLocal($m[3]), 'front' => [], 'back' => [], 'evidence' => [], 'sourceText' => [$t]];
            continue;
        }
        if ($cur === null) continue;
        $c = &$cards[$cur]; $c['sourceText'][] = $t;
        if (($m = axM('/^(وجه|Front):\s*(.+)$/', $t)) !== null) {
            $lang = $m[1] === 'وجه' ? 'ar' : 'en';
            if (isset($c['front'][$lang])) $problems[] = "{$cur}: duplicate front {$lang}";
            $c['front'][$lang] = $m[2];
        } elseif (($m = axM('/^ظهر\s*\/\s*Back:\s*(.+?)\s+\/\s+(.+)$/', $t)) !== null) {
            if ($c['back'] !== []) $problems[] = "{$cur}: duplicate back";
            $c['back'] = ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
        } elseif (preg_match('/^المصدر\s*\/\s*evidence:/iu', $t)) {
            if (isset($c['locator'])) $problems[] = "{$cur}: duplicate source locator";
            $c['locator'] = $t;
            preg_match_all('/\bE\d{2}\b/u', $t, $refs);
            $c['evidence'] = array_values(array_unique(array_map(static fn(string $id): string => "{$lessonId}-{$id}", $refs[0])));
        } elseif (preg_match('/^(?:لا تقويم طبي|كل بطاقة تختبر|لا تُفعّل|لا تفعيل قبل (?:الإقرار|المراجعة)|R\d{2}(?:[\/–-]R\d{2})*\s+(?:معلق|بعد إقرار).*لا تفعيل قبل)/u', $t) && $c['evidence'] !== []) {
            unset($c); $cur = null; continue;
        } else $problems[] = "{$cur}: line not placed: " . mb_substr($t, 0, 80);
        unset($c);
    }
    $out = [];
    foreach ($cards as $c) {
        $ok = true;
        foreach (['front', 'back'] as $side) foreach (['ar', 'en'] as $lang) if (empty($c[$side][$lang])) { $problems[] = "{$c['id']}: missing {$side} {$lang}"; $ok = false; }
        if ($c['evidence'] === []) { $problems[] = "{$c['id']}: evidence locator missing"; $ok = false; }
        if ($ok) $out[] = $c;
    }
    return [$out, $problems];
}

/** Single-paragraph bilingual retrieval cards; require explicit delimiters and evidence. */
function axFlashcardsOneParagraph(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $pipe = "/^(?:(R\\d{2})\\s+)?({$L}-R\\d{2})\\s*\\|\\s*(O\\d+(?:\\/O\\d+)*)\\s*\\|\\s*(?:(?!E\\d{2})([^|]+?)\\s*\\|\\s*)?(E\\d{2}(?:[\\/،,]E\\d{2})*)\\s*\\|\\s*(.+)$/u";
    $label = '/^(R\d{2})\s+(O\d+(?:\/O\d+)*)\s+([^:]+):\s*(.+?)\s+ظهر\s*\/\s*Back:\s*(.+?)\s+(E\d{2}(?:[\/،,]E\d{2})*)(.*)$/u';
    $out = $problems = $seen = [];
    $detected = false;
    foreach ($lines as [, $raw]) {
        $t = axStrip($raw);
        $card = null; $front = $back = null; $refs = '';
        if (preg_match($pipe, $t, $m)) {
            if (substr_count($m[6], ' / ') < 2) continue;
            $detected = true;
            $id = $m[2];
            if ($m[1] !== '' && !str_ends_with($id, '-' . $m[1])) $problems[] = "{$id}: mismatched short id";
            $card = ['id' => $id, 'objective' => $m[3], 'sourceText' => [$t]];
            if ($m[4] !== '') $card['kind'] = ['ar' => axStrip($m[4]), 'en' => ''];
            $refs = $m[5];
            if (preg_match('/^(.+?) \/ (.+?\?)\s+([\x{0600}-\x{06FF}].+?) \/ (.+)$/u', $m[6], $s)
                && substr_count($m[6], ' / ') === 2) {
                $front = ['ar' => axStrip($s[1]), 'en' => axStrip($s[2])];
                $back = ['ar' => axStrip($s[3]), 'en' => axStrip($s[4])];
            }
        } elseif (preg_match($label, $t, $m)) {
            $detected = true;
            $id = "{$lessonId}-{$m[1]}";
            $card = ['id' => $id, 'objective' => $m[2], 'kind' => axLocal($m[3]), 'sourceText' => [$t], 'locator' => axStrip($m[6] . $m[7])];
            $front = axSlashPair($m[4]); $back = axSlashPair($m[5]); $refs = $m[6];
        }
        if ($card === null) continue;
        if (isset($seen[$id])) $problems[] = "{$id}: duplicate card id";
        $seen[$id] = true;
        if ($front === null || $back === null || in_array('', $front, true) || in_array('', $back, true)) {
            $problems[] = "{$id}: ambiguous inline card boundaries";
            continue;
        }
        preg_match_all('/\bE\d{2}\b/u', $refs, $e);
        $card['front'] = $front; $card['back'] = $back;
        $card['evidence'] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", $e[0])));
        $out[] = $card;
    }
    return $detected ? [$out, $problems] : null;
}

/** Explicit short/full card IDs and evidence in the header, with labelled sides. */
function axFlashcardsHeaderEvidence(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $head = "/^(R\\d{2})\\s*\\|\\s*({$L}-R\\d{2})\\s*\\|\\s*(O\\d+(?:\\/O\\d+)*)\\s*\\|\\s*([^|]+?)\\s*\\|\\s*(E\\d{2}(?:\\s*[–-]\\s*E?\\d{2})?(?:\\s*\\/\\s*E\\d{2}(?:\\s*[–-]\\s*E?\\d{2})?)*)$/u";
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!array_filter($source, static fn(string $t): bool => preg_match($head, $t) === 1)) return null;
    $cards = $problems = [];
    $i = -1; $closed = false;
    foreach ($source as $t) {
        if (preg_match($head, $t, $m)) {
            if ($closed) $problems[] = 'card after review schedule';
            if (!str_ends_with($m[2], '-' . $m[1])) $problems[] = $m[2] . ': card header codes disagree';
            $ev = [];
            preg_match_all('/E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?/u', $m[5], $refs, PREG_SET_ORDER);
            foreach ($refs as $r) {
                $a = (int)$r[1]; $b = isset($r[2]) ? (int)$r[2] : $a;
                if ($a > $b) $problems[] = $m[2] . ': reversed evidence range';
                for ($n = $a; $n <= $b; $n++) $ev[] = sprintf('%s-E%02d', $lessonId, $n);
            }
            $cards[] = ['id' => $m[2], 'objective' => $m[3], 'kind' => ['ar' => axStrip($m[4]), 'en' => ''],
                'evidence' => array_values(array_unique($ev)), 'locator' => $m[5]];
            $i++; continue;
        }
        if ($i < 0) continue;
        $id = $cards[$i]['id'];
        if (preg_match('/^(?:سياق مشترك، المراجعة|المراجعة بعد|Review after)/u', $t)) { $closed = true; continue; }
        if (!$closed && preg_match('/^(وجه|ظهر):\s*(.*?)\s+\/\s+(?:(Front|Back):\s*)?(.+)$/u', $t, $m)) {
            $side = $m[1] === 'وجه' ? 'front' : 'back';
            if ($m[3] !== '' && strtolower($m[3]) !== $side) $problems[] = "{$id}: conflicting side labels";
            if (isset($cards[$i][$side])) $problems[] = "{$id}: duplicate {$side}";
            $cards[$i][$side] = ['ar' => axStrip($m[2]), 'en' => axStrip($m[4])];
            continue;
        }
        $problems[] = "{$id}: unplaced card line";
    }
    foreach ($cards as $c) {
        foreach (['front', 'back'] as $side) if (empty($c[$side]['ar']) || empty($c[$side]['en'])) $problems[] = $c['id'] . ": missing bilingual {$side}";
        if ($c['evidence'] === []) $problems[] = $c['id'] . ': missing evidence';
    }
    return [$cards, array_merge($problems, axDuplicates(array_column($cards, 'id'), 'card id appears more than once'))];
}

/** Compact Quran science flashcards with explicit bilingual sides and evidence. */
function axQuranInlineCards(array $lines, string $lessonId): ?array
{
    if (!preg_match('/^INT-QUR-\d{2}$/u', $lessonId)) return null;
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!$source || !str_starts_with($source[0], $lessonId . ' |')) return null;
    $refs = 'E\d{2}(?:\s*[–-]\s*E?\d{2})?(?:\s*[,\/،]\s*E\d{2}(?:\s*[–-]\s*E?\d{2})?)*';
    $labelled = '/^(R\d{2})\s+(O\d+(?:\/O\d+)*):\s*(.+?)\s+ظهر:\s*(.+?)\s+(' . $refs . ')\.(.*)$/u';
    $piped = '/^(R\d{2})\s+(O\d+(?:\/O\d+)*)\s+(' . $refs . ')\s*\|\s*([^|]+)\|\s*([^|]+)$/u';
    if (!array_filter(array_slice($source, 1), static fn(string $t): bool => preg_match($labelled, $t) === 1 || preg_match($piped, $t) === 1)) return null;
    $out = $problems = $seen = []; $schedule = null;
    foreach (array_slice($source, 1) as $t) {
        $a = preg_match($labelled, $t, $m);
        $b = !$a && preg_match($piped, $t, $p);
        if (!$a && !$b) {
            if ($schedule === null && preg_match('/^(?:المراجعة بعد|مراجعة أيام|مراجعة\s+\d|Review days)/u', $t)) $schedule = $t;
            else $problems[] = 'unplaced Quran card line: ' . mb_substr($t, 0, 80);
            continue;
        }
        $r = $a ? $m : $p;
        $id = $lessonId . '-' . $r[1];
        if (isset($seen[$id]) || $schedule !== null) $problems[] = $id . ': duplicate or late card';
        $seen[$id] = true;
        $front = axSlashPair($a ? $m[3] : $p[4]);
        $back = axSlashPair($a ? $m[4] : $p[5]);
        $locator = axStrip($a ? $m[5] . '.' . $m[6] : $p[3]);
        if ($front === null || $back === null || in_array('', $front, true) || in_array('', $back, true)) {
            $problems[] = $id . ': ambiguous bilingual card sides'; continue;
        }
        $evidence = [];
        preg_match_all('/E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?/u', $a ? $m[5] : $p[3], $found, PREG_SET_ORDER);
        foreach ($found as $e) {
            $lo = (int)$e[1]; $hi = isset($e[2]) ? (int)$e[2] : $lo;
            if ($lo > $hi) $problems[] = $id . ': reversed evidence range';
            for ($n = $lo; $n <= $hi; $n++) $evidence[] = sprintf('%s-E%02d', $lessonId, $n);
        }
        if (!$evidence) $problems[] = $id . ': missing evidence';
        $out[] = ['id' => $id, 'objective' => $r[2], 'front' => $front, 'back' => $back,
            'locator' => $locator, 'evidence' => array_values(array_unique($evidence)), 'sourceText' => [$t]];
    }
    if ($schedule === null) $problems[] = 'missing Quran card review schedule';
    else foreach ($out as &$card) $card['sourceText'][] = $schedule;
    unset($card);
    return [$out, $problems];
}

/** The layout readers first; when they write no card at all, the generic block reader is used if it reads every card. */
function academyParseFlashcards(array $lines, string $lessonId): array
{
    $layout = axParseFlashcardsLayouts($lines, $lessonId);
    if ($layout[1] === []) return $layout;
    // A complete generic reading is used when the layout readers wrote no card, or fewer cards than it reads.
    $generic = axGenericFlashcards($lines, $lessonId);
    return $generic !== null && $generic[0] !== [] && $generic[1] === [] && count($generic[0]) > count($layout[0]) ? $generic : $layout;
}

function axParseFlashcardsLayouts(array $lines, string $lessonId): array
{
    $labelled = axQuranInlineCards($lines, $lessonId) ?? axFlashcardsHeaderEvidence($lines, $lessonId) ?? axFlashcardsOneParagraph($lines, $lessonId) ?? axFlashcardsCombinedBack($lines, $lessonId) ?? axFlashcardsLanguageLabels($lines, $lessonId) ?? axFlashcardsInlineSides($lines, $lessonId);
    $L = axQ($lessonId);
    $headed = false;
    foreach ($lines as [, $t]) if (axM("/^{$L}-[RF]\\d{2}\\s*•\\s*(?![OE]\\d)\\S/", axStrip($t)) !== null) { $headed = true; break; }
    [$out, $problems] = $labelled ?? ($headed ? axFlashcardsHeaded($lines, $lessonId) : axFlashcardsBasic($lines, $lessonId));
    $got = array_map(static fn(array $c): string => substr($c['id'], -2), $out);
    $declared = [];
    foreach ($lines as [, $t]) {
        $m = axM("/^(?:{$L}-)?([RF])(\\d{2})(?![0-9])/", axStrip($t));
        if ($m !== null && !in_array($m[2], $declared, true)) $declared[] = $m[2];
    }
    foreach ($declared as $num) {
        if (in_array($num, $got, true)) continue;
        $mentioned = false;
        foreach ($problems as $p) if (preg_match("/^{$L}-[RF]{$num}:/u", $p) === 1) { $mentioned = true; break; }
        if (!$mentioned) $problems[] = "{$lessonId}-R{$num}: declared in the document but no card was written";
    }
    if ($out === []) $problems[] = 'no review cards were read from this document';
    return [$out, $problems];
}

function axFlashcardsBasic(array $lines, string $lessonId): array
{
    $L = axQ($lessonId);
    foreach ($lines as [, $t]) {
        if (axM("/^(?:{$L}-)?R\\d{2}\\s*[|•]\\s*O(?:BJ)?\\d+\\s*[|•]\\s*(?=\\S)(?!E\\d+\\s*(?:[,،]|$))/", axStrip($t)) !== null) {
            return axFlashcardsLabeled($lines, $lessonId);
        }
    }
    $cards = [];
    $problems = [];
    $cur = null;
    $curIndex = -1;
    foreach ($lines as [$style, $text]) {
        $text = axStrip($text);
        $head = axM('/^(' . ACADEMY_X_ID . '-[RF]\d{2})\b\s*(?:•\s*(O\d+))?\s*(?:•\s*(E\d+(?:\s*[,،]\s*E\d+)*))?\s*$/', $text);
        if ($head !== null) {
            $cardId = $head[1];
            if (!str_starts_with($cardId, $lessonId . '-')) $problems[] = "{$cardId}: card id does not belong to {$lessonId}";
            $card = ['id' => $cardId, 'lines' => []];
            if (($head[2] ?? '') !== '') $card['objective'] = $head[2];
            if (($head[3] ?? '') !== '') $card['evidence'] = array_map('axStrip', preg_split('/[,،]/u', $head[3]));
            $cards[] = $card;
            $curIndex = count($cards) - 1;
        } elseif ($curIndex >= 0 && $style !== 'TITLE') {
            if (axM('/^(?:مراجعة|راجع|Review|Recall)\b.*\d/', $text) !== null && count($cards[$curIndex]['lines']) >= 2) {
                $curIndex = -1;
            } else {
                $cards[$curIndex]['lines'][] = $text;
            }
        }
    }
    $out = [];
    foreach ($cards as $card) {
        $bodyLines = array_map(static fn(string $l): string => preg_replace('/^(?:س|ج|Q|A)\s*:\s*/u', '', $l, 1) ?? $l, $card['lines']);
        if (count($bodyLines) !== 2) {
            $problems[] = "{$card['id']}: expected a front and a back line, found " . count($bodyLines) . '; card not written';
            continue;
        }
        $body = ['id' => $card['id']];
        foreach (['objective', 'evidence'] as $key) if (isset($card[$key])) $body[$key] = $card[$key];
        foreach (['front', 'back'] as $i => $field) {
            $split = axSlashPair($bodyLines[$i]);
            // Some backs have a bilingual answer followed by a separately bilingual source locator.
            if ($split === null && $field === 'back' && count(explode(' / ', $bodyLines[$i])) === 3
                && preg_match('/^(.+?)\s+\/\s+([^\p{Arabic}]+[.!?])\s+(\p{Arabic}.+?)\s+\/\s+([^\p{Arabic}]+)$/u', $bodyLines[$i], $pair) === 1
                && preg_match('/\p{Arabic}/u', $pair[1]) === 1) {
                $split = ['ar' => axStrip($pair[1]) . ' ' . axStrip($pair[3]), 'en' => axStrip($pair[2]) . ' ' . axStrip($pair[4])];
            }
            if ($split !== null) {
                $body[$field] = $split;
            } else {
                $body[$field] = ['raw' => $bodyLines[$i]];
                $problems[] = "{$card['id']}: {$field} did not split into one Arabic and one English part; kept whole";
            }
        }
        $out[] = $body;
    }
    return [$out, array_merge($problems, axDuplicates(array_column($cards, 'id'), 'card id appears more than once'))];
}

/** @param list<string> $ids */
function axDuplicates(array $ids, string $message): array
{
    $counts = array_count_values($ids);
    $dups = array_keys(array_filter($counts, static fn(int $c): bool => $c > 1));
    sort($dups);
    return array_map(static fn(string $d): string => "{$d}: {$message}", $dups);
}

function axFlashcardsLabeled(array $lines, string $lessonId): array
{
    $L = axQ($lessonId);
    $cards = [];
    $problems = [];
    $ci = -1;
    foreach ($lines as [, $text]) {
        $text = axStrip($text);
        $head = axM("/^(?:{$L}-)?(R\\d{2})\\s*[|•]\\s*(O(?:BJ)?\\d+(?:\\s*\\/\\s*O(?:BJ)?\\d+)*)\\s*[|•]\\s*(.*)$/", $text);
        if ($head !== null) {
            [$kar, $ken] = axSplitBilingual(preg_replace('/\s*\/\s*/u', ' | ', $head[3], 1));
            $cards[] = ['id' => "{$lessonId}-{$head[1]}", 'objective' => $head[2], 'kind' => ['ar' => $kar, 'en' => $ken], 'side' => [], 'evidence' => [], 'last' => null];
            $ci = count($cards) - 1;
            continue;
        }
        if ($ci < 0) continue;
        if (preg_match('/مراجعة بعد|^Review after/u', $text) === 1) {
            $ci = -1;
            continue;
        }
        // Explicit locale labels take precedence over script heuristics (e.g. 1/40 = 2.5%).
        if (preg_match('/^(وجه|أمام|ظهر|خلف)\s*:\s*(.*?)\s+\/\s+(Front|Back)\s*:\s*(.+)$/u', $text, $m)) {
            $side = in_array($m[1], ['وجه', 'أمام'], true) ? 'front' : 'back';
            if (($side === 'front') !== ($m[3] === 'Front')) { $problems[] = "{$cards[$ci]['id']}: conflicting side labels"; continue; }
            if (isset($cards[$ci]['side'][$side])) $problems[] = "{$cards[$ci]['id']}: duplicate {$side}";
            $en = axStrip($m[4]);
            if ($side === 'back' && preg_match('/\s+(E\d{2}(?:\s*[–-]\s*E?\d{2})?(?:\s*[\/،,]\s*E\d{2}(?:\s*[–-]\s*E?\d{2})?)*)(?=\s|[؛;,.]|$)(.*)$/u', $en, $loc, PREG_OFFSET_CAPTURE)) {
                preg_match_all('/E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?/u', $loc[1][0], $refs, PREG_SET_ORDER);
                $found = [];
                foreach ($refs as $r) {
                    $a = (int)$r[1]; $b = isset($r[2]) ? (int)$r[2] : $a;
                    if ($a > $b) $problems[] = "{$cards[$ci]['id']}: reversed evidence range";
                    for ($n = $a; $n <= $b; $n++) $found[] = sprintf('%s-E%02d', $lessonId, $n);
                }
                $cards[$ci]['evidence'] = array_values(array_unique($found));
                $cards[$ci]['locator'] = axStrip(substr($en, $loc[0][1]));
                $en = axStrip(substr($en, 0, $loc[0][1]));
            }
            $cards[$ci]['side'][$side] = ['ar' => axStrip($m[2]), 'en' => $en];
            $cards[$ci]['last'] = $side;
            continue;
        }
        $m = axM('/^(وجه|أمام|Front|ظهر|خلف|Back)\s*:\s*(.*)$/', $text);
        if ($m !== null) {
            $side = in_array($m[1], ['وجه', 'أمام', 'Front'], true) ? 'front' : 'back';
            $entry = $cards[$ci]['side'][$side] ?? ['ar' => '', 'en' => ''];
            if (!in_array($m[1], ['Front', 'Back'], true)) {
                [$ar, $en] = axSplitMixed($m[2]);
                $entry['ar'] = $ar;
                $entry['en'] = $entry['en'] !== '' ? $entry['en'] : $en;
            } else {
                $entry['en'] = $m[2];
            }
            $cards[$ci]['side'][$side] = $entry;
            $cards[$ci]['last'] = $side;
            continue;
        }
        $ev = axM('/^((?:E\d{2}|S\d{2})(?:\s*[\/،,]\s*(?:E\d{2}|S\d{2}))*)\b/', $text);
        if ($ev !== null && $cards[$ci]['last'] === 'back') {
            preg_match_all('/E\d{2}/u', $ev[1], $e);
            $cards[$ci]['evidence'] = array_map(static fn(string $x): string => "{$lessonId}-{$x}", $e[0]);
        }
    }
    $out = [];
    foreach ($cards as $c) {
        $trail = $c['side']['back']['en'] ?? '';
        if (preg_match('/\s+((?:[ES]\d{2}\/?)+)\.?$/u', $trail, $m, PREG_OFFSET_CAPTURE) === 1) {
            preg_match_all('/E\d{2}/u', $m[1][0], $e);
            $c['evidence'] = array_map(static fn(string $x): string => "{$lessonId}-{$x}", $e[0]);
            $c['side']['back']['en'] = rtrim(substr($trail, 0, $m[0][1]));
        }
        $bad = false;
        foreach (['front', 'back'] as $side) {
            $v = $c['side'][$side] ?? null;
            if ($v === null || $v['ar'] === '' || $v['en'] === '') {
                $problems[] = "{$c['id']}: {$side} is missing its Arabic or English text; card not written";
                $bad = true;
                break;
            }
        }
        if ($bad) continue;
        $body = ['id' => $c['id'], 'objective' => $c['objective'], 'front' => $c['side']['front'], 'back' => $c['side']['back'], 'kind' => $c['kind']];
        if ($c['evidence'] !== []) $body['evidence'] = $c['evidence'];
        if (isset($c['locator'])) $body['locator'] = $c['locator'];
        $out[] = $body;
    }
    return [$out, array_merge($problems, axDuplicates(array_column($cards, 'id'), 'card id appears more than once'))];
}

// ---------- quiz ----------

/** Compact Foundation quizzes with letter/word codes, explicit keys and a header pass mark. */
function axCompactQuiz(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $detected = false;
    foreach ($lines as [, $t]) {
        if (preg_match('/^المفتاح\s+[A-Z][A-Z0-9_]*\.\s*/u', $t) === 1 || preg_match('/^[A-Z][A-Z0-9_]*\s+✓\s*/u', $t) === 1) {
            if (preg_match('/^المفتاح\s+(?:O\d{2}|T|F)\./u', $t) !== 1) $detected = true;
        }
    }
    if (!$detected) return null;
    // Do not steal established layouts that have explicit type metadata or English key labels.
    foreach ($lines as [, $t]) if (preg_match("/^{$L}-Q\\d{2}\\s*•\\s*(?:multiple_choice|true_false|scenario|matching|ordering|short_answer)\\b/u", $t) === 1) return null;
    $questions = $problems = [];
    $pass = $total = null;
    $i = -1;
    $refs = static function (string $s) use ($lessonId): array {
        preg_match_all('/\bE\d{2}\b/u', $s, $m);
        return array_values(array_unique(array_map(static fn(string $id): string => "{$lessonId}-{$id}", $m[0])));
    };
    foreach ($lines as [$style, $raw]) {
        $text = axStrip($raw);
        if ($text === '' || $style === 'TITLE') continue;
        if ($i < 0 && preg_match('/(?:النجاح(?: المقترح)?\s*([\d٠-٩]+)\s*(?:\/|من)\s*([\d٠-٩]+)|([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)\s*للنجاح)/u', $text, $m) === 1) {
            $pass = axDigits($m[1] !== '' ? $m[1] : $m[3]);
            $total = axDigits($m[2] !== '' ? $m[2] : $m[4]);
            continue;
        }
        if (($h = axM("/^(?:{$L}-)?(Q\\d{2})\\s*•\\s*(.*)$/u", $text)) !== null) {
            $parts = array_map('axStrip', explode(' • ', $h[2]));
            $q = ['id' => "{$lessonId}-{$h[1]}", 'type' => 'multiple_choice', 'options' => [], 'feedback' => [], 'evidence' => $refs($h[2])];
            if (preg_match('/^(?:OBJ|O)\d+$/u', $parts[0]) === 1) {
                $q['objective'] = array_shift($parts);
                if ($parts !== [] && preg_match('/^E\d{2}(?:\s*[,،\/]\s*E\d{2})*$/u', end($parts)) === 1) array_pop($parts);
            }
            if ($parts !== []) $q['skill'] = axLocal(array_shift($parts));
            if ($parts !== [] && in_array($parts[0], ['سهل', 'متوسط', 'صعب'], true)) $q['difficultyLabel'] = array_shift($parts);
            foreach ($parts as $part) if (preg_match('/^الدرس(?:\/المسار)?(?:\/النهائي)?$/u', $part) === 1) {
                $q['eligibleFor'] = [];
                foreach (explode('/', $part) as $use) $q['eligibleFor'][] = ['الدرس' => 'lesson_quiz', 'المسار' => 'course_exam', 'النهائي' => 'final_exam'][$use];
            }
            $questions[] = $q;
            $i++;
            continue;
        }
        if ($i < 0) continue;
        $q = &$questions[$i];
        if (preg_match('/^معرف(?:ات| كل)/u', $text) === 1 && isset($q['answer'])) { unset($q); continue; }
        $key = axM('/^المفتاح\s+([A-Z][A-Z0-9_]*)\.\s*(.*)$/u', $text) ?? axM('/^([A-Z][A-Z0-9_]*)\s+✓\s*(.*)$/u', $text);
        if ($key !== null) {
            if (isset($q['answer'])) $problems[] = "{$q['id']}: repeated key";
            $q['answer'] = $key[1];
            $body = $key[2];
            if (preg_match('/\s*•\s*(E\d{2}(?:\s*[,،\/]\s*E\d{2})*)\.?$/u', $body, $tail, PREG_OFFSET_CAPTURE) === 1) {
                $q['evidence'] = array_values(array_unique(array_merge($q['evidence'], $refs($tail[1][0]))));
                $body = substr($body, 0, $tail[0][1]);
            }
            $fb = axLocal($body);
            $fb['en'] = preg_replace('/^(?:Key\s+)?' . preg_quote($key[1], '/') . '\.\s*/u', '', $fb['en']);
            $q['feedback']['correct'] = $fb;
            unset($q);
            continue;
        }
        if (!isset($q['prompt'])) {
            $q['prompt'] = axLocal($text);
            unset($q);
            continue;
        }
        $opts = [];
        if (($one = axM('/^([A-Z][A-Z0-9_]*)\s*•\s*(.*)$/u', $text)) !== null) {
            $opts[] = ['id' => $one[1], 'text' => axLocal($one[2])];
        } else {
            foreach (preg_split('/\s+[•·]\s+/u', $text) ?: [] as $part) {
                $o = axM('/^([A-Z][A-Z0-9_]*)\s+(.+)$/u', $part);
                if ($o === null || !str_contains($o[2], ' / ')) { $opts = []; break; }
                $opts[] = ['id' => $o[1], 'text' => axLocal($o[2])];
            }
        }
        if ($opts !== [] && !isset($q['answer'])) $q['options'] = array_merge($q['options'], $opts);
        else $problems[] = "{$q['id']}: unplaced line: " . mb_substr($text, 0, 80);
        unset($q);
    }
    foreach ($questions as $q) {
        $ids = array_column($q['options'], 'id');
        if (count($ids) < 2 || count(array_unique($ids)) !== count($ids)) $problems[] = "{$q['id']}: missing or duplicate options";
        if (!isset($q['answer']) || !in_array($q['answer'], $ids, true)) $problems[] = "{$q['id']}: missing or invalid answer";
        foreach (array_merge([$q['prompt'] ?? [], $q['feedback']['correct'] ?? []], array_column($q['options'], 'text')) as $bi) {
            if (empty($bi['ar']) || empty($bi['en'])) $problems[] = "{$q['id']}: missing bilingual text";
        }
    }
    if ($pass === null || $total !== count($questions) || $pass < 1 || $pass > $total) $problems[] = 'compact quiz header count or pass mark does not agree with the extracted questions';
    if ($questions === []) $problems[] = 'no questions were recognised in the compact quiz';
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => array_column($questions, 'id'), 'questionCount' => count($questions)];
    if ($pass !== null) $quiz['passMark'] = $pass;
    return [$quiz, $questions, array_merge($problems, axDuplicates(array_column($questions, 'id'), 'question id appears more than once'))];
}

/** Letter-coded MCQ bank with explicit bilingual feedback and a second aggregate answer key. */
function axLetterKeyQuiz(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $headRe = "/^({$L}-Q\\d{2})\\s*\\|\\s*((?:O\\d+)(?:\\/O\\d+)*)\\s*\\|\\s*MCQ\\s*\\|\\s*(.+)$/u";
    $detected = false;
    foreach ($lines as [, $t]) if (preg_match($headRe, axStrip($t)) === 1) { $detected = true; break; }
    if (!$detected) return null;
    $questions = $problems = $aggregate = [];
    $ci = -1; $pass = $total = null;
    foreach ($lines as [, $raw]) {
        $text = axStrip($raw);
        if ($text === '') continue;
        if ($ci < 0 && preg_match('/النجاح(?: المقترح)?\s*([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/u', $text, $m) === 1) {
            $pass = axDigits($m[1]); $total = axDigits($m[2]);
        }
        if (($h = axM($headRe, $text)) !== null) {
            $parts = explode(' | ', $h[3], 2);
            $q = ['id' => $h[1], 'objective' => $h[2], 'type' => 'multiple_choice', 'skill' => axLocal($parts[0]),
                'options' => [], 'feedback' => [], 'evidence' => [], 'eligibleFor' => ['lesson_quiz']];
            if (isset($parts[1])) $q['sourceMetadata'] = $parts[1];
            $questions[] = $q; $ci++; continue;
        }
        if ($ci < 0) continue;
        if (str_starts_with($text, 'Aggregate key:')) {
            preg_match_all('/\b(Q\d{2})\s+([A-D])\b/u', $text, $keys, PREG_SET_ORDER);
            foreach ($keys as $k) {
                if (isset($aggregate["{$lessonId}-{$k[1]}"])) $problems[] = 'duplicate aggregate key ' . $k[1];
                $aggregate["{$lessonId}-{$k[1]}"] = $k[2];
            }
            continue;
        }
        $q = &$questions[$ci];
        if (!isset($q['prompt'])) {
            $q['prompt'] = axLocal($text); unset($q); continue;
        }
        if (($o = axM('/^([A-D])\s+(.+)$/u', $text)) !== null && !isset($q['answer'])) {
            $q['options'][] = ['id' => $o[1], 'text' => axLocal($o[2])]; unset($q); continue;
        }
        if (($k = axM('/^Key\s+([A-D])\.\s*(.+)$/u', $text)) !== null) {
            if (isset($q['answer'])) $problems[] = "{$q['id']}: duplicate key";
            $q['answer'] = $k[1]; $body = $k[2];
            if (preg_match('/\s+(E\d{2}\b.*)$/u', $body, $tail, PREG_OFFSET_CAPTURE) === 1) {
                $q['locator'] = $tail[1][0]; $body = substr($body, 0, $tail[0][1]);
                preg_match_all('/\bE\d{2}\b/u', $q['locator'], $refs);
                $q['evidence'] = array_values(array_unique(array_map(static fn(string $id): string => "{$lessonId}-{$id}", $refs[0])));
            }
            if (($fb = axM('/^(?:صحيح|صواب|التفسير):\s*(.*?)\s+(?:Correct|Explanation):\s*(.*?)\s+(?:خطأ|عند الخطأ):\s*(.*?)\s+(?:Retry|Incorrect):\s*(.+)$/u', $body)) !== null) {
                $q['feedback'] = ['correct' => ['ar' => axStrip($fb[1]), 'en' => axStrip($fb[2])],
                    'incorrect' => ['ar' => axStrip($fb[3]), 'en' => axStrip($fb[4])]];
            } else $problems[] = "{$q['id']}: feedback labels could not be separated";
            if ($q['evidence'] === []) $problems[] = "{$q['id']}: evidence locator missing";
            unset($q); continue;
        }
        $problems[] = "{$q['id']}: unplaced line: " . mb_substr($text, 0, 80);
        unset($q);
    }
    $expectedKeys = [];
    foreach ($questions as $q) {
        $id = $q['id']; $ids = array_column($q['options'], 'id');
        if (isset($expectedKeys[$id])) $problems[] = "{$id}: duplicate question";
        if (!isset($q['answer']) || !in_array($q['answer'], $ids, true) || count($ids) < 2 || count(array_unique($ids)) !== count($ids)) $problems[] = "{$id}: missing or invalid key/options";
        $expectedKeys[$id] = $q['answer'] ?? '';
        foreach (array_merge([$q['prompt'] ?? [], $q['feedback']['correct'] ?? [], $q['feedback']['incorrect'] ?? []], array_column($q['options'], 'text')) as $bi) {
            if (empty($bi['ar']) || empty($bi['en'])) $problems[] = "{$id}: missing bilingual text";
        }
    }
    ksort($expectedKeys); ksort($aggregate);
    if ($expectedKeys !== $aggregate) $problems[] = 'aggregate key does not agree with the individual question keys';
    if ($pass === null || $total !== count($questions) || $pass < 1 || $pass > $total) $problems[] = 'quiz pass mark or question count is inconsistent';
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => array_column($questions, 'id'), 'questionCount' => count($questions)];
    if ($pass !== null) $quiz['passMark'] = $pass;
    return [$quiz, $questions, $problems];
}

/** Pipe-headed MCQs with word options and a single explicit bilingual Key line. */
function axInlineWordQuiz(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $head = "/^({$L}-Q\\d{2})\\s*\\|\\s*((?:O\\d+)(?:\\/O\\d+)*)\\s*\\|\\s*(.+)$/u";
    $detected = false;
    foreach ($lines as [, $t]) {
        if (preg_match('/^Key\s+[A-Z][A-Z0-9_]*\.\s+/u', axStrip($t)) === 1) $detected = true;
        if (preg_match('/^Aggregate key:/u', axStrip($t)) === 1) return null;
    }
    if (!$detected || !array_filter($lines, static fn(array $line): bool => preg_match('/^[A-Z][A-Z0-9_]*\s+—\s+/u', axStrip($line[1])) === 1) || !array_filter($lines, static fn(array $line): bool => preg_match('/اجتياز\s+[\d٠-٩]+\s*\/\s*[\d٠-٩]+/u', $line[1]) === 1)) return null;
    $questions = $problems = $intro = [];
    $pass = $total = null;
    $i = -1;
    $pair = static function (string $s): array {
        $p = explode(' / ', $s, 2);
        return ['ar' => axStrip($p[0]), 'en' => isset($p[1]) ? axStrip($p[1]) : (preg_match('/^\d+(?::\d+)?$/D', $p[0]) === 1 ? $p[0] : '')];
    };
    foreach ($lines as [, $raw]) {
        $t = axStrip($raw);
        if ($t === '') continue;
        if (($m = axM($head, $t)) !== null) {
            $questions[] = ['id' => $m[1], 'objective' => $m[2], 'sourceHeading' => $t, 'type' => 'multiple_choice',
                'options' => [], 'evidence' => [], 'feedback' => [], 'sourceText' => [$t]];
            $i++;
            continue;
        }
        if ($i < 0) {
            $intro[] = $t;
            if (($m = axM('/اجتياز\s+([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/u', $t)) !== null) {
                if ($pass !== null) $problems[] = 'duplicate pass mark';
                $pass = axDigits($m[1]); $total = axDigits($m[2]);
            }
            continue;
        }
        $q = &$questions[$i];
        $q['sourceText'][] = $t;
        if (($m = axM('/^([A-Z][A-Z0-9_]*)\s+—\s+(.+)$/u', $t)) !== null && !isset($q['answer'])) {
            $q['options'][] = ['id' => $m[1], 'text' => $pair($m[2])];
        } elseif (($m = axM('/^Key\s+([A-Z][A-Z0-9_]*)\.\s*صواب:\s*(.*?)\s*خطأ:\s*(.*?)\s*\/\s*Correct:\s*(.*?)\s*Retry:\s*(.*?)\s+(E\d{2}(?:\s*[\/،,]\s*E\d{2})*)\.?$/u', $t)) !== null) {
            if (isset($q['answer'])) $problems[] = "{$q['id']}: duplicate key";
            $q['answer'] = $m[1];
            $q['feedback'] = ['correct' => ['ar' => axStrip($m[2]), 'en' => axStrip($m[4])], 'incorrect' => ['ar' => axStrip($m[3]), 'en' => axStrip($m[5])]];
            preg_match_all('/\bE\d{2}\b/u', $m[6], $refs);
            $q['evidence'] = array_values(array_unique(array_map(static fn(string $id): string => "{$lessonId}-{$id}", $refs[0])));
        } elseif (($m = axM('/^Key\s+([A-Z][A-Z0-9_]*)\.\s*(?!صواب:)(.*?)\s+\/\s+(.*?)\s+(E\d{2}(?:\s*[\/،,]\s*E\d{2})*)\.?$/', $t)) !== null) {
            if (isset($q['answer'])) $problems[] = "{$q['id']}: duplicate key";
            $q['answer'] = $m[1];
            // The source supplies a single explanation, not a separate retry message.
            $q['feedback'] = ['correct' => ['ar' => axStrip($m[2]), 'en' => axStrip($m[3])]];
            preg_match_all('/\bE\d{2}\b/u', $m[4], $refs);
            $q['evidence'] = array_values(array_unique(array_map(static fn(string $id): string => "{$lessonId}-{$id}", $refs[0])));
        } elseif (!isset($q['prompt']) && !str_starts_with($t, 'Key ')) {
            $q['prompt'] = $pair($t);
        } elseif (!isset($q['answer']) || !preg_match('/^التوزيع\b/u', $t)) {
            $problems[] = "{$q['id']}: unplaced line: " . mb_substr($t, 0, 80);
        }
        unset($q);
    }
    foreach ($questions as $q) {
        $ids = array_column($q['options'], 'id');
        if (count($ids) < 2 || count(array_unique($ids)) !== count($ids) || !in_array($q['answer'] ?? '', $ids, true)) $problems[] = "{$q['id']}: missing or invalid key/options";
        foreach (array_merge([$q['prompt'] ?? [], $q['feedback']['correct'] ?? []], isset($q['feedback']['incorrect']) ? [$q['feedback']['incorrect']] : [], array_column($q['options'], 'text')) as $bi) {
            if (empty($bi['ar']) || empty($bi['en'])) $problems[] = "{$q['id']}: missing bilingual text";
        }
        if ($q['evidence'] === []) $problems[] = "{$q['id']}: evidence locator missing";
    }
    if ($pass === null || $total !== count($questions) || $pass < 1 || $pass > $total) $problems[] = 'quiz pass mark or question count is inconsistent';
    $ids = array_column($questions, 'id');
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => $ids, 'questionCount' => count($questions), 'sourceInstructions' => implode("\n", $intro)];
    if ($pass !== null) $quiz['passMark'] = $pass;
    return [$quiz, $questions, array_merge($problems, axDuplicates($ids, 'question id appears more than once'))];
}

/** Numbered options, separate prompts and explicit aggregate keys. */
function axNumberedQuiz(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^key=O\d{2}(?:\.|$)/u', $t) === 1)
        || !array_filter($source, static fn(string $t): bool => preg_match('/^O\d{2}:?\s+.+\s+\/\s+.+$/u', $t) === 1)) return null;
    $questions = $problems = $intro = [];
    $cur = null; $pass = $total = null; $aggregate = null; $closing = null;
    $pair = static function (string $t): ?array {
        $p = explode(' / ', $t, 2);
        return count($p) === 2 && axStrip($p[0]) !== '' && axStrip($p[1]) !== '' ? ['ar' => axStrip($p[0]), 'en' => axStrip($p[1])] : null;
    };
    $finish = static function () use (&$cur, &$questions, &$problems): void {
        if ($cur === null) return;
        $id = $cur['id']; $ids = array_column($cur['options'], 'id');
        if (count($ids) < 2 || count(array_unique($ids)) !== count($ids) || !in_array($cur['answer'] ?? '', $ids, true)) $problems[] = "{$id}: missing or invalid answer/options";
        foreach (array_merge([$cur['prompt'] ?? [], $cur['feedback']['correct'] ?? [], $cur['feedback']['incorrect'] ?? []], array_column($cur['options'], 'text')) as $bi)
            if (empty($bi['ar']) || empty($bi['en'])) $problems[] = "{$id}: missing bilingual text";
        if ($cur['evidence'] === []) $problems[] = "{$id}: missing evidence";
        $questions[] = $cur; $cur = null;
    };
    foreach ($source as $t) {
        if (($m = axM("/^({$L}-Q\\d{2})\\s*\\|\\s*((?:O\\d+)(?:\\/O\\d+)*)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $finish();
            $cur = ['id' => $m[1], 'objective' => $m[2], 'sourceHeading' => $t, 'type' => 'multiple_choice', 'options' => [], 'feedback' => [], 'evidence' => [], 'sourceText' => [$t]];
            continue;
        }
        if (preg_match('/^(?:مراجعة المفاتيح|المفاتيح)(?::|\s+(?=Q\d{2}\s+O\d{2}))/u', $t)) {
            $finish(); $closing = $t; $aggregate = [];
            preg_match_all('/\b(Q\d{2})\s+(O\d{2})\b/u', $t, $pairs, PREG_SET_ORDER);
            foreach ($pairs as $m) { $qid = "{$lessonId}-{$m[1]}"; if (isset($aggregate[$qid])) $problems[] = 'duplicate aggregate quiz key'; $aggregate[$qid] = $m[2]; }
            continue;
        }
        if ($cur === null) {
            if ($questions !== []) { $problems[] = 'unplaced quiz line: ' . mb_substr($t, 0, 80); continue; }
            $intro[] = $t;
            if (($m = axM('/النجاح\s+([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/u', $t)) !== null) {
                if ($pass !== null) $problems[] = 'duplicate pass mark';
                $pass = axDigits($m[1]); $total = axDigits($m[2]);
            }
            continue;
        }
        $cur['sourceText'][] = $t; $id = $cur['id'];
        if (($m = axM('/^(O\d{2}):?\s+(.+)$/', $t)) !== null && !isset($cur['answer'])) {
            $p = $pair($m[2]); if ($p === null) $problems[] = "{$id}: invalid bilingual option"; else $cur['options'][] = ['id' => $m[1], 'text' => $p]; continue;
        }
        if (($m = axM('/^key=(O\d{2})(?:\.\s*صحيح:\s*(.*?)\s*Correct:\s*(.+))?$/', $t)) !== null) {
            if (isset($cur['answer'])) $problems[] = "{$id}: duplicate answer";
            $cur['answer'] = $m[1];
            if (isset($m[2], $m[3])) $cur['feedback']['correct'] = ['ar' => axStrip($m[2]), 'en' => axStrip($m[3])];
            continue;
        }
        if (($m = axM('/^صحيح\s*\/\s*correct:\s*(.+)$/i', $t)) !== null) {
            if (isset($cur['feedback']['correct'])) $problems[] = "{$id}: duplicate correct feedback";
            $p = $pair($m[1]); if ($p === null) $problems[] = "{$id}: invalid correct feedback"; else $cur['feedback']['correct'] = $p; continue;
        }
        if (($m = axM('/^عند الخطأ\s*\/\s*retry:\s*(.+)$/i', $t)) !== null) {
            if (isset($cur['feedback']['incorrect'])) $problems[] = "{$id}: duplicate retry";
            $p = $pair($m[1]); if ($p === null) $problems[] = "{$id}: invalid retry feedback"; else $cur['feedback']['incorrect'] = $p; continue;
        }
        if (($m = axM('/^عند الخطأ:\s*(.*?)\s*Retry:\s*(.*?)\s+(E\d{2}\b.*)$/', $t)) !== null) {
            if (isset($cur['feedback']['incorrect']) || $cur['evidence'] !== []) $problems[] = "{$id}: duplicate retry or evidence";
            $cur['feedback']['incorrect'] = ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
            $cur['locator'] = $m[3]; preg_match_all('/\bE\d{2}\b/u', $m[3], $refs); $cur['evidence'] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0]))); continue;
        }
        if (preg_match('/^التوثيق\s*\/\s*source:/iu', $t)) {
            if ($cur['evidence'] !== []) $problems[] = "{$id}: duplicate evidence";
            $cur['locator'] = $t; preg_match_all('/\bE\d{2}\b/u', $t, $refs); $cur['evidence'] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0]))); continue;
        }
        if (!isset($cur['answer']) && $cur['options'] === []) {
            if (!isset($cur['prompt']['ar'])) { $cur['prompt']['ar'] = $t; continue; }
            if (!isset($cur['prompt']['en'])) { $cur['prompt']['en'] = $t; continue; }
        }
        $problems[] = "{$id}: unplaced line: " . mb_substr($t, 0, 80);
    }
    $finish();
    $ids = array_column($questions, 'id');
    $keys = []; foreach ($questions as $q) $keys[$q['id']] = $q['answer'] ?? '';
    if ($aggregate === null || $aggregate != $keys) $problems[] = 'aggregate quiz key disagrees with item keys';
    if ($pass === null || $total !== count($questions) || $pass < 1 || $pass > $total) $problems[] = 'quiz pass mark or question count is inconsistent';
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => $ids, 'questionCount' => count($questions), 'sourceInstructions' => implode("\n", $intro)];
    if ($closing !== null) $quiz['sourceReview'] = $closing;
    if ($pass !== null) $quiz['passMark'] = $pass;
    return [$quiz, $questions, array_merge($problems, axDuplicates($ids, 'question id appears more than once'))];
}

/** Tagged pipe quiz with numbered options. Verify the redundant answer key; never infer answers. */
function axTaggedOptionQuiz(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $head = "/^({$L}-Q\\d{2})\\s*\\|\\s*(O(?:BJ)?\\d+(?:\\/O(?:BJ)?\\d+)*)\\s*\\|\\s*(.+)$/u";
    $headerEvidence = "/^(?:(Q\\d{2})\\s*(?:\\|\\s*|\\s+))?({$L}-Q\\d{2})\\s*\\|\\s*(O\\d+(?:\\/O\\d+)*)\\s*\\|\\s*([^|]+?)\\s*\\|\\s*(E\\d{2}(?:\\s*[–-]\\s*E?\\d{2})?(?:\\s*\\/\\s*E\\d{2}(?:\\s*[–-]\\s*E?\\d{2})?)*)(?:\\s*\\|\\s*tag:\\s*([A-Za-z0-9_-]+))?$/u";
    $tagged = $numbered = $headerMode = false;
    $source = [];
    foreach ($lines as [, $raw]) {
        $t = axStrip($raw);
        if (preg_match($head, $t) && str_contains($t, 'tag:')) $tagged = true;
        if (preg_match($headerEvidence, $t)) $headerMode = true;
        if ($t !== '') $source[] = $t;
        if (preg_match('/^O\d{2}\s+.+ \/ .+$/u', $t)) $numbered = true;
    }
    $headerMode = $headerMode && (bool)array_filter($source, static fn(string $t): bool => preg_match('/^key\s+O\d{2}\.\s*(?:الصحيح|صحيح):.+\s+Incorrect:/u', $t) === 1);
    if ((!$tagged && !$headerMode) || !$numbered) return null;
    $questions = $problems = [];
    $pass = $total = $summary = null;
    $i = -1;
    foreach ($lines as [, $raw]) {
        $t = axStrip($raw);
        if ($t === '') continue;
        if ($headerMode && $i < 0 && preg_match('/(\d+)\s*\/\s*(\d+)\s+للنجاح/u', $t, $m)) {
            $p = axDigits($m[1]); $n = axDigits($m[2]);
            if ($pass !== null && ($p !== $pass || $n !== $total)) $problems[] = 'conflicting pass marks';
            $pass = $p; $total = $n;
        }
        if ($i < 0 && preg_match('/النجاح\s+(\d+)\s*\/\s*(\d+)/u', $t, $m)) {
            $p = axDigits($m[1]); $n = axDigits($m[2]);
            if ($pass !== null && ($p !== $pass || $n !== $total)) $problems[] = 'conflicting pass marks';
            $pass = $p; $total = $n;
        }
        if ($headerMode && preg_match($headerEvidence, $t, $m)) {
            if ($m[1] !== '' && !str_ends_with($m[2], '-' . $m[1])) $problems[] = 'question header codes disagree: ' . $m[2];
            $ev = [];
            preg_match_all('/E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?/u', $m[5], $refs, PREG_SET_ORDER);
            foreach ($refs as $r) {
                $a = (int)$r[1]; $b = isset($r[2]) ? (int)$r[2] : $a;
                if ($a > $b) $problems[] = "{$m[2]}: invalid evidence range";
                for ($n = $a; $n <= $b; $n++) $ev[] = sprintf('%s-E%02d', $lessonId, $n);
            }
            $questions[] = ['id' => $m[2], 'objective' => $m[3], 'options' => [], 'feedback' => [],
                'evidence' => array_values(array_unique($ev)), 'sourceCodes' => [], 'layout' => 'words', 'type' => 'multiple_choice', 'skill' => axLocal($m[4])];
            if (($m[6] ?? '') !== '') $questions[count($questions) - 1]['tag'] = $m[6];
            $i++; continue;
        }
        if (!$headerMode && preg_match($head, $t, $m)) {
            if ($summary !== null) $problems[] = 'question after aggregate key';
            $questions[] = ['id' => $m[1], 'objective' => $m[2], 'options' => [], 'feedback' => [], 'evidence' => [],
                'sourceCodes' => [], 'layout' => 'words', 'type' => 'multiple_choice',
                'skill' => axLocal(preg_replace('/\s*\/\s*/u', ' / ', $m[3], 1))];
            $i++; continue;
        }
        if ($i < 0) continue;
        if (preg_match('/^(?:المفتاح|مفتاح|المفاتيح)\s+Q(\d{2})[–-](?:Q)?(\d{2})\s+(O\d{2}(?:\/O\d{2})*)\./u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate key';
            $summary = []; $keys = explode('/', $m[3]);
            if (count($keys) !== (int)$m[2] - (int)$m[1] + 1) $problems[] = 'aggregate key range mismatch';
            foreach ($keys as $n => $key) $summary[] = [sprintf('%s-Q%02d', $lessonId, (int)$m[1] + $n), $key];
            continue;
        }
        if (preg_match('/^(?:المفتاح|مفتاح)\s+(Q\d{2}:O\d{2}(?:\s+Q\d{2}:O\d{2})*)\./u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate key';
            $summary = [];
            foreach (preg_split('/\s+/u', $m[1]) as $p) {
                [$id, $key] = explode(':', $p, 2); $summary[] = ["{$lessonId}-{$id}", $key];
            }
            continue;
        }
        if (preg_match('/^مفتاح الأسئلة:\s*(O\d{2}(?:\/O\d{2})*)\./u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate key';
            $summary = [];
            foreach (explode('/', $m[1]) as $n => $key) $summary[] = [sprintf('%s-Q%02d', $lessonId, $n + 1), $key];
            continue;
        }
        $q = &$questions[$i]; $id = $q['id'];
        if ($headerMode && isset($q['answer']) && preg_match('/^(?:لا (?:اختبار|درجات|سؤال|أسئلة|فتوى فردية)|المصادر والمواضع|مرجع الأدلة)/u', $t)) {
            unset($q); continue;
        }
        if ($headerMode && preg_match('/^key\s+(O\d{2})\.\s*(?:الصحيح|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Incorrect:\s*(.+)$/u', $t, $m)) {
            if (isset($q['answer'])) $problems[] = "{$id}: duplicate key";
            $q['answer'] = $m[1];
            $q['feedback'] = ['correct' => ['ar' => axStrip($m[2]), 'en' => axStrip($m[3])],
                'incorrect' => ['ar' => axStrip($m[4]), 'en' => axStrip($m[5])]];
            unset($q); continue;
        }
        if ($summary !== null) $problems[] = 'unplaced text after aggregate key';
        elseif (preg_match('/^(O\d{2})\s+(.+)$/u', $t, $m)) {
            if (isset($q['answer'])) $problems[] = "{$id}: option after key";
            if (preg_match('/^(?:O\d{2}\s+[\d,.%]+(?:\s*\|\s*|\s+))*O\d{2}\s+[\d,.%]+$/u', $t)) {
                preg_match_all('/(O\d{2})\s+([\d,.%]+)/u', $t, $numeric, PREG_SET_ORDER);
                foreach ($numeric as $o) $q['options'][] = ['id' => $o[1], 'text' => ['ar' => $o[2], 'en' => $o[2]]];
            } else {
                $bi = axSlashPair($m[2]);
                if ($bi === null) $problems[] = "{$id}: invalid bilingual option";
                else $q['options'][] = ['id' => $m[1], 'text' => $bi];
            }
        } elseif (preg_match('/^(?:key|المفتاح)\s+(O\d{2})\.\s*(?:الصواب|صواب):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:\s*[\/,،–-]\s*E\d{2})*)(.*)$/u', $t, $m)) {
            if (isset($q['answer'])) $problems[] = "{$id}: duplicate key";
            $q['answer'] = $m[1];
            $q['feedback'] = ['correct' => ['ar' => axStrip($m[2]), 'en' => axStrip($m[3])],
                'incorrect' => ['ar' => axStrip($m[4]), 'en' => axStrip($m[5])]];
            $q['locator'] = axStrip($m[6] . $m[7]);
            preg_match_all('/E(\d{2})(?:\s*[–-]\s*E(\d{2}))?/u', $m[6], $refs, PREG_SET_ORDER);
            foreach ($refs as $ref) {
                $a = (int)$ref[1]; $b = isset($ref[2]) ? (int)$ref[2] : $a;
                if ($a > $b) $problems[] = "{$id}: invalid evidence range";
                for ($n = $a; $n <= $b; $n++) $q['evidence'][] = sprintf('%s-E%02d', $lessonId, $n);
            }
            $q['evidence'] = array_values(array_unique($q['evidence']));
        } elseif (!isset($q['prompt']) && ($bi = axSlashPair($t)) !== null) $q['prompt'] = $bi;
        else $problems[] = "{$id}: unplaced tagged quiz line";
        unset($q);
    }
    $actual = []; $seen = [];
    foreach ($questions as $q) {
        $id = $q['id']; $ids = array_column($q['options'], 'id');
        if (isset($seen[$id])) $problems[] = "{$id}: duplicate question";
        $seen[$id] = true;
        if (empty($q['prompt']['ar']) || empty($q['prompt']['en'])) $problems[] = "{$id}: missing bilingual prompt";
        if (count($ids) < 2 || count($ids) !== count(array_unique($ids))) $problems[] = "{$id}: missing or duplicate options";
        if (!isset($q['answer']) || !in_array($q['answer'], $ids, true)) $problems[] = "{$id}: missing or invalid answer";
        if (empty($q['evidence'])) $problems[] = "{$id}: missing evidence";
        $actual[] = [$id, $q['answer'] ?? ''];
    }
    if ((!$headerMode || $summary !== null) && $summary !== $actual) $problems[] = 'aggregate key does not match individual keys';
    if ($pass === null || $total !== count($questions) || $pass < 1 || $pass > $total) $problems[] = 'tagged quiz count or pass mark mismatch';
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => array_column($questions, 'id'), 'questionCount' => count($questions)];
    if ($pass !== null) $quiz['passMark'] = $pass;
    if ($headerMode) $quiz['sourceText'] = $source;
    return [$quiz, $questions, $problems];
}

/** Explicit four-line Quran science MCQ blocks, with an aggregate answer key. */
function axQuranCompactQuiz(array $lines, string $lessonId): ?array
{
    if (!preg_match('/^INT-QUR-0[1-8]$/u', $lessonId)) return null;
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (count($source) < 3 || !str_starts_with($source[0], $lessonId . '-QUIZ |')) return null;
    $head = '/^(Q\d{2})\s*\|\s*(O\d+(?:\/O\d+)*)\s*\|\s*(.+)$/u';
    if (!preg_match($head, $source[2])) return null;
    $refs = 'E\d{2}(?:\s*[–-]\s*E?\d{2})?(?:\s*[,\/،]\s*E\d{2}(?:\s*[–-]\s*E?\d{2})?)*';
    $questions = $problems = $seen = []; $aggregate = null; $passed = $total = null;
    if (preg_match('/(?:نجاح\s*|pass\s*)(\d+)\s*\/\s*(\d+)|(\d+)\s*\/\s*(\d+)\s*نجاح/u', $source[1], $mark)) {
        $passed = (int)($mark[1] !== '' ? $mark[1] : $mark[3]);
        $total = (int)($mark[2] !== '' ? $mark[2] : $mark[4]);
    }
    $idx = 2;
    while ($idx < count($source)) {
        $t = $source[$idx];
        if (preg_match('/^المفتاح\s+([A-Z](?:,[A-Z])+)\.(.*)$/u', $t, $end)) {
            if ($aggregate !== null || $idx !== count($source) - 1) $problems[] = 'duplicate or nonfinal Quran quiz aggregate';
            $aggregate = explode(',', $end[1]); $idx++; continue;
        }
        if (!preg_match($head, $t, $h) || $idx + 3 >= count($source)) {
            $problems[] = 'unplaced Quran quiz line: ' . mb_substr($t, 0, 80); $idx++; continue;
        }
        $id = $lessonId . '-' . $h[1];
        if (isset($seen[$id]) || $aggregate !== null) $problems[] = $id . ': duplicate or late question';
        $seen[$id] = true;
        $prompt = axSlashPair($source[$idx + 1]); $skill = axSlashPair($h[3]); $opts = [];
        foreach (preg_split('/؛\s*(?=[A-Z]\s)/u', $source[$idx + 2]) as $part) {
            $o = []; $bi = preg_match('/^([A-Z])\s+(.+)$/u', $part, $o) ? axSlashPair($o[2]) : null;
            if ($bi === null || in_array('', $bi, true) || in_array($o[1] ?? '', array_column($opts, 'id'), true)) $problems[] = $id . ': invalid option';
            else $opts[] = ['id' => $o[1], 'text' => $bi];
        }
        if (!preg_match('/^Key\s+([A-Z])\.\s*(' . $refs . ')\.\s*صحيح:\s*(.+?)\s+خطأ:\s*(.+)$/u', $source[$idx + 3], $k)
            || $prompt === null || $skill === null || in_array('', $prompt, true) || in_array('', $skill, true) || count($opts) < 2) {
            $problems[] = $id . ': incomplete question block'; $idx += 4; continue;
        }
        $correct = axSlashPair($k[3]); $incorrect = axSlashPair($k[4]);
        if ($correct === null || $incorrect === null || in_array('', $correct, true) || in_array('', $incorrect, true) || !in_array($k[1], array_column($opts, 'id'), true)) {
            $problems[] = $id . ': invalid feedback or key'; $idx += 4; continue;
        }
        $ev = [];
        preg_match_all('/E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?/u', $k[2], $found, PREG_SET_ORDER);
        foreach ($found as $e) {
            $a = (int)$e[1]; $b = isset($e[2]) ? (int)$e[2] : $a;
            if ($a > $b) $problems[] = $id . ': reversed evidence range';
            for ($n = $a; $n <= $b; $n++) $ev[] = sprintf('%s-E%02d', $lessonId, $n);
        }
        $questions[] = ['id' => $id, 'objective' => $h[2], 'type' => 'multiple_choice', 'skill' => $skill, 'prompt' => $prompt,
            'options' => $opts, 'answer' => $k[1], 'feedback' => ['correct' => $correct, 'incorrect' => $incorrect],
            'evidence' => array_values(array_unique($ev)), 'locator' => $k[2], 'eligibleFor' => ['lesson_quiz'], 'sourceText' => array_slice($source, $idx, 4)];
        $idx += 4;
    }
    if ($aggregate !== array_column($questions, 'answer')) $problems[] = 'Quran aggregate key disagrees with question keys';
    if ($passed === null || $total !== count($questions) || $passed < 1 || $passed > $total) $problems[] = 'Quran quiz pass mark or question count is inconsistent';
    $quiz = ['id' => $lessonId . '-QUIZ', 'lessonId' => $lessonId, 'questionIds' => array_column($questions, 'id'),
        'questionCount' => count($questions), 'sourceText' => $source];
    if ($passed !== null) $quiz['passMark'] = $passed;
    return [$quiz, $questions, $problems];
}

/**
 * The layout readers first; when they leave questions without options or a key, the generic block reader is
 * tried (see below for when its reading is used).
 */
function academyParseQuiz(array $lines, string $lessonId): array
{
    $layout = axParseQuizLayouts($lines, $lessonId);
    if ($layout[2] === []) return $layout;
    $unread = static fn(array $qs): bool => array_filter($qs, static fn(array $q): bool => !isset($q['answer']) || count($q['options'] ?? []) < 2) !== [];
    if ($layout[1] !== [] && !$unread($layout[1])) return $layout;
    $generic = axGenericQuiz($lines, $lessonId);
    if ($generic === null || $generic[1] === []) return $layout;
    // Read whole, or read every question's options and key and more questions than the layout reader: the generic
    // reader's problems then name the real gaps in the document (a missing English prompt), not a layout mismatch.
    if ($generic[2] === [] || (!$unread($generic[1]) && count($generic[1]) > count($layout[1]))) return $generic;
    return $layout;
}

function axParseQuizLayouts(array $lines, string $lessonId): array
{
    $quranCompact = axQuranCompactQuiz($lines, $lessonId);
    if ($quranCompact !== null) return $quranCompact;
    $tagged = axTaggedOptionQuiz($lines, $lessonId);
    if ($tagged !== null) return $tagged;
    $numbered = axNumberedQuiz($lines, $lessonId);
    if ($numbered !== null) return $numbered;
    $letter = axLetterKeyQuiz($lines, $lessonId);
    if ($letter !== null) return $letter;
    $inline = axInlineWordQuiz($lines, $lessonId);
    if ($inline !== null) return $inline;
    $compact = axCompactQuiz($lines, $lessonId);
    if ($compact !== null) return $compact;
    $L = axQ($lessonId);
    foreach ($lines as [, $t]) {
        if (axM("/^(?:{$L}-)?Q\\d{2}\\s*[|•]\\s*O(?:BJ)?\\d+\\b/", $t) !== null) return axQuizWords($lines, $lessonId);
    }
    // Some Foundation documents place the bilingual heading and the actual type on consecutive lines.
    $normalized = [];
    for ($i = 0; $i < count($lines); $i++) {
        [$style, $text] = $lines[$i];
        $head = axM("/^({$L}-Q\\d{2})\\s*•\\s*(.*)$/u", $text);
        $next = $lines[$i + 1][1] ?? '';
        if ($head !== null && preg_match('/^(multiple_choice|true_false|scenario|matching|ordering|short_answer)\s*•/u', $next) === 1) {
            $normalized[] = [$style, $head[1] . ' • ' . $next . ' • الهدف: ' . $head[2]];
            $i++;
        } else {
            $normalized[] = [$style, $text];
        }
    }
    $lines = $normalized;
    $questions = [];
    $problems = [];
    $ci = -1;
    $stop = false;
    $pass = null;
    $expected = null;
    foreach ($lines as [$style, $text]) {
        if ($stop) {
            if (preg_match('/النجاح\s+([\d٠-٩]+)\s+من\s+([\d٠-٩]+)/u', $text, $mm) === 1) $pass = axDigits($mm[1]);
            continue;
        }
        if (preg_match("/^{$L}-QUIZ\\b.*?([\\d٠-٩]+)\\s*(?:أسئلة|سؤال|questions)/u", $text, $d) === 1) $expected = axDigits($d[1]);
        if (preg_match("/^({$L}-Q\\d{2})\\s*•\\s*(.*)$/u", $text, $h) === 1) {
            $parts = array_map('axStrip', explode(' • ', $h[2]));
            $q = ['id' => $h[1], 'options' => [], 'feedback' => [], 'evidence' => [], 'eligibleFor' => [], 'type' => $parts[0]];
            foreach (array_slice($parts, 1) as $part) {
                if (str_starts_with($part, 'eligible_for:')) {
                    $items = explode(',', explode(':', $part, 2)[1]);
                    $q['eligibleFor'] = array_values(array_filter(array_map('axStrip', $items), static fn(string $x): bool => $x !== ''));
                } elseif (str_starts_with($part, 'الهدف:')) {
                    $q['objective'] = axLocal(preg_replace('/ \/ /u', ' | ', axStrip(explode(':', $part, 2)[1]), 1));
                } elseif (!isset($q['skill'])) {
                    $q['skill'] = axLocal(preg_replace('/ \/ /u', ' | ', $part, 1));
                }
            }
            $questions[] = $q;
            $ci = count($questions) - 1;
            continue;
        }
        if (str_starts_with($style, 'HEADING') && str_contains($text, 'Scoring')) {
            $stop = true;
            continue;
        }
        if ($ci < 0) continue;
        $opt = axM('/^(O\d{2}|T|F)\s*•\s*(.*)$/', $text);
        $key = axM('/^المفتاح\s+(O\d{2}|T|F)\.\s*(.*)$/', $text);
        $fix = axM('/^تصحيح(?: الخطأ)?(?:\s*\/\s*Try again)?\s*:\s*(.*)$/u', $text);
        $ev = axM('/^(?:الدليل|الدليلان|الأدلة)\s+(.*)$/', $text);
        if ($opt !== null) {
            $questions[$ci]['options'][] = ['id' => $opt[1], 'text' => axLocal($opt[2])];
        } elseif ($key !== null) {
            $questions[$ci]['answer'] = $key[1];
            $feedback = axLocal(preg_replace('/^(?:صواب|الصواب|صحيح)(?:\s*\/\s*Correct)?\s*:\s*/u', '', $key[2]));
            $feedback['en'] = preg_replace('/^Correct:\s*/u', '', $feedback['en']);
            $questions[$ci]['feedback']['correct'] = $feedback;
        } elseif ($fix !== null) {
            $feedback = axLocal($fix[1]);
            $feedback['en'] = preg_replace('/^Try again:\s*/u', '', $feedback['en']);
            $questions[$ci]['feedback']['incorrect'] = $feedback;
        } elseif ($ev !== null) {
            preg_match_all("/{$L}-E\\d{2}/u", $text, $e);
            $questions[$ci]['evidence'] = $e[0];
        } elseif (!isset($questions[$ci]['prompt'])) {
            $questions[$ci]['prompt'] = axLocal($text);
        } elseif ($questions[$ci]['prompt']['en'] === '' && $questions[$ci]['options'] === []
            && preg_match('/^[A-Za-z“‘]/u', $text) === 1) {
            $questions[$ci]['prompt']['en'] = $text;
        }
    }
    if ($questions === []) $problems[] = 'no questions were recognised in the quiz document';
    foreach ($questions as $q) {
        foreach (['prompt', 'answer'] as $needed) if (!isset($q[$needed])) $problems[] = "{$q['id']}: no {$needed} found";
    }
    if ($expected !== null && $expected !== count($questions)) $problems[] = "the quiz header declares {$expected} questions but " . count($questions) . ' were read';
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => array_column($questions, 'id'), 'questionCount' => count($questions)];
    if ($pass !== null) $quiz['passMark'] = $pass; else $problems[] = 'pass mark not found in the scoring section';
    return [$quiz, $questions, $problems];
}

function axQuizWords(array $lines, string $lessonId): array
{
    $L = axQ($lessonId);
    $questions = [];
    $problems = [];
    $ci = -1;
    $pass = $total = null;
    foreach ($lines as [, $text]) {
        $m = axM('/(?:نجاح|threshold)\D{0,12}([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/', $text) ?? axM('/([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*تحقق/', $text);
        if ($m !== null && $pass === null && $ci < 0) { $pass = axDigits($m[1]); $total = axDigits($m[2]); }
        $head = axM("/^(?:{$L}-)?(Q\\d{2})\\s*[|•]\\s*(O(?:BJ)?\\d+)\\s*[|•]\\s*(.*)$/", $text);
        if ($head !== null) {
            $parts = array_map('axStrip', explode(' • ', $head[3]));
            $sources = [];
            if ($parts !== [] && preg_match('/^(?:[ES]\d{2}\/?)+$/u', end($parts)) === 1) $sources = explode('/', array_pop($parts));
            $questions[] = ['id' => "{$lessonId}-{$head[1]}", 'objective' => $head[2], 'options' => [], 'feedback' => [], 'sourceCodes' => $sources,
                'evidence' => [], 'layout' => 'words', 'type' => 'multiple_choice',
                'skill' => $parts !== [] ? axLocal(implode(' | ', $parts)) : ['ar' => '', 'en' => '']];
            $ci = count($questions) - 1;
            continue;
        }
        if ($ci < 0) continue;
        $q = &$questions[$ci];
        $opt = axM('/^([A-Z][A-Z0-9_]+)\s+—\s+(.+?)\s+—\s+(.+)$/', $text);
        $key = axM('/^المفتاح\s*\/\s*key:\s*([A-Z][A-Z0-9_]+)\.?\s*(.*)$/', $text) ?? axM('/^المفتاح\s+([a-z][a-z0-9_]*)\.\s*(.*)$/', $text);
        $retry = axM('/^عند الخطأ\s*\/\s*retry:\s*(.*)$/', $text);
        $loc = axM('/^الدليل والموضع\s*\/\s*source locator:\s*(.*)$/', $text);
        $short = ($opt === null && !isset($q['answer'])) ? axM('/^([a-z][a-z0-9_]*)\s+•\s+(.+)$/', $text) : null;
        if ($short !== null) {
            [$ar, $en] = axSplitMixed($short[2]);
            $q['options'][] = ['id' => $short[1], 'text' => ['ar' => $ar, 'en' => $en]];
        } elseif ($opt !== null) {
            $q['options'][] = ['id' => $opt[1], 'text' => ['ar' => axStrip($opt[2]), 'en' => axStrip($opt[3])]];
        } elseif ($key !== null) {
            $q['answer'] = $key[1];
            [$ar, $en] = axSplitMixed($key[2]);
            $q['feedback']['correct'] = ['ar' => $ar, 'en' => $en];
            if (str_contains($ar, 'عند الخطأ:')) {
                [$a1, $a2] = explode('عند الخطأ:', $ar, 2);
                $pos = strpos($en, 'Recheck');
                $e1 = $pos === false ? $en : substr($en, 0, $pos);
                $e2 = $pos === false ? '' : substr($en, $pos + strlen('Recheck'));
                $lab = static fn(string $v, string $pat): string => axStrip(preg_replace($pat, '', axStrip($v), 1) ?? $v);
                $q['feedback'] = ['correct' => ['ar' => $lab($a1, '/^صواب:\s*/u'), 'en' => $lab($e1, '/^Correct:\s*/u')],
                    'incorrect' => ['ar' => axStrip($a2), 'en' => $e2 !== '' ? $lab($e2, '/^:\s*/u') : '']];
            }
        } elseif ($retry !== null) {
            [$ar, $en] = axSplitMixed($retry[1]);
            $q['feedback']['incorrect'] = ['ar' => $ar, 'en' => $en];
        } elseif ($loc !== null) {
            preg_match_all('/E\d{2}/u', $loc[1], $e);
            $q['evidence'] = array_map(static fn(string $x): string => "{$lessonId}-{$x}", $e[0]);
            $q['locator'] = axStrip($loc[1]);
        } elseif (!isset($q['prompt'])) {
            [$ar, $en] = axSplitMixed($text);
            $q['prompt'] = ['ar' => $ar, 'en' => $en];
        } elseif ($q['prompt']['en'] === '' && $q['options'] === []) {
            $q['prompt']['en'] = $text;
        }
        unset($q);
    }
    foreach ($questions as $q) {
        foreach (['prompt', 'answer'] as $needed) if (!isset($q[$needed])) $problems[] = "{$q['id']}: no {$needed} found";
        if (count($q['options']) < 2) {
            $problems[] = "{$q['id']}: fewer than two options read";
        } elseif (isset($q['answer']) && !in_array($q['answer'], array_column($q['options'], 'id'), true)) {
            $problems[] = "{$q['id']}: key {$q['answer']} is not one of its options";
        }
    }
    if ($total !== null && $total !== count($questions)) $problems[] = "the quiz header declares {$total} questions but " . count($questions) . ' were read';
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => array_column($questions, 'id'), 'questionCount' => count($questions)];
    if ($pass !== null) $quiz['passMark'] = $pass; else $problems[] = 'pass mark not found in the quiz header';
    return [$quiz, $questions, $problems];
}

// ---------- activities ----------

const ACADEMY_X_ACTIVITY_TYPES = [
    ['مطابقة', 'matching'], ['matching', 'matching'], ['تصنيف', 'classification'], ['classification', 'classification'],
    ['ترتيب', 'ordering'], ['ordering', 'ordering'], ['فرز', 'sorting'], ['sorting', 'sorting'],
    ['صواب', 'true_false'], ['true/false', 'true_false'], ['سيناريو', 'scenario'], ['scenario', 'scenario'],
    ['إجابة قصيرة', 'short_answer'], ['short answer', 'short_answer'], ['تأمل', 'reflection'], ['reflection', 'reflection'],
];
const ACADEMY_X_MODE_TYPES = ['submit_classification' => 'classification', 'submit_matching' => 'matching', 'submit_order' => 'ordering'];

function axBi(string $text): array
{
    if (str_contains($text, ' | ')) {
        [$ar, $en] = explode(' | ', $text, 2);
        return ['ar' => axStrip($ar), 'en' => axStrip($en)];
    }
    $parts = explode(' / ', $text);
    if (count($parts) === 2) return ['ar' => axStrip($parts[0]), 'en' => axStrip($parts[1])];
    [$ar, $en] = axSplitMixed($text);
    return ['ar' => $ar, 'en' => $en];
}

function axStripLabels(array $side): array
{
    $side['ar'] = axStrip(preg_replace('/^(?:صواب|صحيح|عند الخطأ|إذا أصاب [A-Z]\d+|إذا أخطأ [A-Z]\d+):\s*/u', '', $side['ar'], 1));
    $side['en'] = axStrip(preg_replace('/^(?:Correct|Recheck|Locate|Try again)[^:]*:\s*/u', '', $side['en'], 1));
    return $side;
}

/** Explicitly ungraded open tasks: prompts and supplied model answers, never a fabricated key. */
function axOpenTask(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $act = null;
    $title = null;
    $prompts = $models = $feedback = $evidence = $unparsed = $problems = [];
    foreach ($lines as [$style, $raw]) {
        $text = axStrip($raw);
        if ($text === '') continue;
        if ($act === null) {
            $head = axM("/^({$L}-A\\d{2})\\s*•\\s*open_task\\s*•\\s*(.*?)\\s*•\\s*هدف:\\s*(.*)$/u", $text);
            if ($head !== null) {
                $act = ['id' => $head[1], 'lessonId' => $lessonId, 'type' => 'reflection', 'private' => true,
                    'title' => $title ?? ['ar' => '', 'en' => ''], 'duration' => $head[2], 'objective' => axLocal($head[3])];
            } elseif ($style === 'TITLE') $title = axLocal($text);
            continue;
        }
        if (($m = axM('/^P(\d+)\s*•\s*(.*)$/u', $text)) !== null) {
            if (isset($prompts[$m[1]])) $problems[] = 'duplicate prompt P' . $m[1];
            $prompts[$m[1]] = axLocal($m[2]);
            continue;
        }
        if (($m = axM('/^M(\d+)\s*•\s*(.*)$/u', $text)) !== null) {
            if (isset($models[$m[1]])) $problems[] = 'duplicate model M' . $m[1];
            $body = $m[2];
            if (preg_match("/\\s*•\\s*((?:{$L}-E\\d{2})(?:\\s*[،,]\\s*{$L}-E\\d{2})*)\\.?$/u", $body, $tail, PREG_OFFSET_CAPTURE) === 1) {
                preg_match_all("/{$L}-E\\d{2}/u", $tail[1][0], $refs);
                $evidence['P' . $m[1]] = $refs[0];
                $body = substr($body, 0, $tail[0][1]);
            }
            $models[$m[1]] = axLocal($body);
            continue;
        }
        if (str_starts_with($text, 'فحص ذاتي:')) { $feedback['selfCheck']['correct'] = axLocal($text); continue; }
        if (str_starts_with($text, 'إذا اكتمل المعنى:')) {
            $parts = preg_split('/\s+(?=إذا غاب شيء:)/u', $text, 2);
            foreach ($parts as $i => $part) $feedback['guidance' . ($i + 1)]['correct'] = axLocal($part);
            continue;
        }
        if (str_starts_with($text, 'يكتمل التدريب')) { $act['completion'] = $text; continue; }
        if (!isset($act['instructions']) && $prompts === []) { $act['instructions'] = axLocal($text); continue; }
        $unparsed[] = $text;
    }
    if ($act === null) return null;
    $act['items'] = [];
    $act['key'] = [];
    $act['feedback'] = [];
    foreach ($prompts as $n => $v) {
        $act['items'][] = ['id' => 'P' . $n, 'text' => $v];
        if (!isset($models[$n])) $problems[] = 'missing model for P' . $n;
        else $act['feedback']['P' . $n]['correct'] = $models[$n];
    }
    foreach ($models as $n => $v) if (!isset($prompts[$n])) $problems[] = 'model M' . $n . ' has no prompt';
    $act['feedback'] = array_merge($act['feedback'], $feedback);
    if ($evidence !== []) $act['itemEvidence'] = $evidence;
    if ($prompts === []) $problems[] = 'open task has no prompts';
    if (!isset($act['completion']) || !str_contains($act['completion'], 'لا تصحيح آلي')) $problems[] = 'open task must explicitly be ungraded';
    foreach (array_merge(array_values($prompts), array_values($models), [$act['instructions'] ?? [], $act['objective'], $act['title']]) as $pair) {
        if (empty($pair['ar']) || empty($pair['en'])) $problems[] = 'open task is missing bilingual text';
    }
    return [$act, $unparsed, $problems];
}

/** @return array{0:?array,1:list<string>,2:list<string>} [activity, unparsed, problems] */
/** Compact matching and study-card layouts with explicit source keys. */
function axCompactMatching(array $lines, string $lessonId): ?array
{
    $detected = false;
    foreach ($lines as [, $raw]) if (preg_match('/^(?:[LS]\d+\s*—\s*|الوجوه\s*\/\s*Fronts$)/u', axStrip($raw)) === 1) { $detected = true; break; }
    if (!$detected) return null;
    $L = axQ($lessonId);
    $act = null; $title = null; $items = $targets = $key = $feedback = $ev = $notes = $unparsed = $problems = [];
    $phase = 'items';
    foreach ($lines as [$style, $raw]) {
        $text = axStrip($raw);
        if ($text === '') continue;
        if ($act === null) {
            if ($style === 'TITLE') { $title = axLocal($text); continue; }
            $h = axM("/^({$L}-A\\d{2})\\s*•\\s*(O\\d+)\\s*•\\s*matching\\s*•\\s*(.+)$/u", $text);
            $s = axM("/^({$L}-A\\d{2})\\s*•\\s*بطاقات تعليمية\\s*\\/\\s*Study cards\\s*•\\s*(O\\d+)\\s*•\\s*(.+)$/u", $text);
            if ($h === null && $s === null) return null;
            $m = $h ?? $s;
            $act = ['id' => $m[1], 'lessonId' => $lessonId, 'type' => $h !== null ? 'matching' : 'study_cards',
                'title' => $title ?? ['ar' => '', 'en' => ''], 'objectives' => [$m[2]], 'duration' => $m[3]];
            continue;
        }
        $study = $act['type'] === 'study_cards';
        if (!isset($act['instructions'])) { $act['instructions'] = axLocal($text); continue; }
        if (str_starts_with($text, 'الإتمام')) { $act['completion'] = $text; continue; }
        if (!$study) {
            if (($m = axM('/^([LS]\d+)\s*—\s*(.+)$/u', $text)) !== null) {
                if (isset($items[$m[1]]) || isset($targets[$m[1]])) $problems[] = 'duplicate activity option ' . $m[1];
                if ($m[1][0] === 'L') $items[$m[1]] = axLocal($m[2]);
                else $targets[$m[1]] = axLocal($m[2]);
                continue;
            }
            if (($m = axM('/^المفتاح\s*\|\s*Key\s*•\s*(.+)$/u', $text)) !== null) {
                foreach (preg_split('/\s*[,،]\s*/u', rtrim($m[1], '.')) ?: [] as $pair) {
                    if (($k = axM('/^(L\d+)\s*[–—-]\s*(S\d+)\s*\((E\d{2})\)$/u', $pair)) === null) { $unparsed[] = $pair; continue; }
                    if (isset($key[$k[1]])) $problems[] = 'duplicate key ' . $k[1];
                    $key[$k[1]] = [$k[2]]; $ev[$k[1]] = [$lessonId . '-' . $k[3]];
                }
                continue;
            }
            if ($text === 'التغذية الراجعة / Feedback') continue;
            if (($m = axM('/^(L\d+)\s*✓\s*(.*?)\s*↺\s*(.+)$/u', $text)) !== null) {
                $feedback[$m[1]] = ['correct' => axLocal($m[2]), 'incorrect' => axLocal($m[3])]; continue;
            }
        } else {
            if ($text === 'الوجوه / Fronts') { $phase = 'items'; continue; }
            if ($text === 'الأظهر / Backs') { $phase = 'targets'; continue; }
            if ($text === 'مفتاح التقليب والتغذية الراجعة / Flip to check') { $phase = 'key'; continue; }
            if ($phase !== 'key' && ($m = axM('/^([A-Z][A-Z0-9_]+)\s+(.+)$/u', $text)) !== null) {
                if (isset($items[$m[1]]) || isset($targets[$m[1]])) $problems[] = 'duplicate activity option ' . $m[1];
                if ($phase === 'items') $items[$m[1]] = axLocal($m[2]);
                else $targets[$m[1]] = axLocal($m[2]);
                continue;
            }
            if (($m = axM('/^([A-Z][A-Z0-9_]+)\s+(.+?)\s+—\s+([A-Z][A-Z0-9_]+)\s+(.+?)\s+•\s*(E\d{2})\s+•\s+(.+)$/u', $text)) !== null) {
                if (isset($key[$m[1]])) $problems[] = 'duplicate key ' . $m[1];
                if (($items[$m[1]] ?? null) !== axLocal($m[2]) || ($targets[$m[3]] ?? null) !== axLocal($m[4])) $problems[] = 'study card text disagrees with list: ' . $m[1];
                $key[$m[1]] = [$m[3]]; $ev[$m[1]] = [$lessonId . '-' . $m[5]];
                $feedback[$m[1]] = ['correct' => axLocal($m[6])];
                continue;
            }
            if (str_starts_with($text, 'صحيح:') || str_starts_with($text, 'عند الخطأ:')) { $notes[] = $text; continue; }
        }
        $unparsed[] = $text;
    }
    if ($act === null) return null;
    $act['items'] = []; $act['categories'] = [];
    foreach ($items as $id => $text) $act['items'][] = ['id' => $id, 'text' => $text];
    foreach ($targets as $id => $text) $act['categories'][] = ['id' => $id, 'text' => $text];
    $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev;
    if ($notes !== []) $act['delivery'] = $notes;
    if ($items === [] || $targets === [] || count($key) !== count($items)) $problems[] = 'compact activity has incomplete items or key';
    foreach ($key as $id => $to) if (!isset($items[$id], $targets[$to[0]], $feedback[$id], $ev[$id])) $problems[] = 'invalid or incomplete compact key ' . $id;
    foreach (array_merge(array_values($items), array_values($targets), [$act['title'], $act['instructions'] ?? []]) as $bi) if (empty($bi['ar']) || empty($bi['en'])) $problems[] = 'compact activity is missing bilingual text';
    if (!isset($act['completion'])) $problems[] = 'compact activity has no completion rule';
    return [$act, $unparsed, $problems];
}

/** Shared category activities: a bilingual list and individual, explicit letter keys. */
function axSharedCategoryActivity(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $act = null; $cats = $items = $key = $feedback = $ev = $locators = $problems = $unparsed = $pre = $footer = [];
    $original = array_map(static fn(array $line): string => $line[1], $lines);
    foreach ($lines as [, $raw]) {
        $text = axStrip($raw);
        if ($text === '') continue;
        if ($act === null) {
            $h = axM("/^({$L}-A\\d{2})\\s*\\|\\s*(.*?)\\s*\\|\\s*v[\\d.]+$/u", $text);
            if ($h === null) return null;
            $title = axLocal($h[2]);
            if (empty($title['en'])) return null;
            $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'classification', 'title' => $title];
            continue;
        }
        if ($items === [] && $cats === []) {
            // Categories occur on a single line, separated by Arabic semicolons.
            if (preg_match('/(?:^|\s)A\s+(?=\p{Arabic})/u', $text, $start, PREG_OFFSET_CAPTURE) === 1) {
                $offset = $start[0][1] + strpos($start[0][0], 'A');
                $candidate = [];
                $notes = [];
                foreach (preg_split('/\s*؛\s*/u', substr($text, $offset)) ?: [] as $part) {
                    $m = axM('/^([A-Z])\s+(.+?)\s+\/\s+(.+)$/u', axStrip($part));
                    if ($m === null || isset($candidate[$m[1]])) { $candidate = []; break; }
                    $en = axStrip($m[3]);
                    if (preg_match('/^(.*?[.!?])\s+(\p{Arabic}.*)$/u', $en, $tail) === 1) {
                        $en = $tail[1]; $notes[] = $tail[2];
                    }
                    $candidate[$m[1]] = ['ar' => axStrip($m[2]), 'en' => $en];
                }
                if (count($candidate) >= 2 && isset($candidate['A'])) {
                    $cats = $candidate;
                    $lead = axStrip(substr($text, 0, $offset));
                    if ($lead !== '') $pre[] = $lead;
                    array_push($pre, ...$notes);
                    continue;
                }
            }
        }
        if (($m = axM('/^(I\d{2})\s*[—–:]\s*(.*?)\s+Key\s+([A-Z])\s*[,;]\s*((?:E\d{2})(?:\s*(?:\/|,|[–—-])\s*E\d{2})*)\.\s*(.*)$/u', $text)) !== null) {
            if ($cats === []) return null;
            $id = $m[1];
            if (isset($items[$id])) $problems[] = 'duplicate item ' . $id;
            $bi = axSlashPair($m[2]);
            if ($bi === null) { [$ar, $en] = axSplitMixed($m[2]); $bi = ['ar' => $ar, 'en' => $en]; }
            $items[$id] = $bi;
            $key[$id] = [$m[3]];
            if (!isset($cats[$m[3]])) $problems[] = 'unknown category ' . $m[3] . ' for ' . $id;
            $locators[$id] = $m[4];
            // Expand only explicitly stated inclusive ranges, retain the original notation.
            $expanded = preg_replace_callback('/E(\d{2})\s*[–—-]\s*E(\d{2})/u', static function (array $r): string {
                $a = (int) $r[1]; $b = (int) $r[2];
                if ($b < $a) return $r[0];
                return implode('/', array_map(static fn(int $n): string => sprintf('E%02d', $n), range($a, $b)));
            }, $m[4]) ?? $m[4];
            preg_match_all('/\bE\d{2}\b/u', $expanded, $refs);
            $ev[$id] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0])));
            if ($m[5] !== '') {
                $fb = axM('/^(?:صحيح|صواب):\s*(.*?)\s+Correct:\s*(.+)$/u', $m[5]);
                if ($fb !== null) $feedback[$id]['correct'] = ['ar' => axStrip($fb[1]), 'en' => axStrip($fb[2])];
                else { [$ar, $en] = axSplitMixed($m[5]); $feedback[$id]['correct'] = ['ar' => $ar, 'en' => $en]; }
            }
            continue;
        }
        if ($items === []) { $pre[] = $text; continue; }
        if (preg_match('/^(?:التغذية الراجعة|Feedback:|مفتاح)/u', $text) === 1) { $footer[] = $text; continue; }
        $unparsed[] = $text;
    }
    if ($act === null || $cats === [] || $items === []) return null;
    $act['items'] = []; $act['categories'] = [];
    foreach ($items as $id => $text) $act['items'][] = ['id' => $id, 'text' => $text];
    foreach ($cats as $id => $text) $act['categories'][] = ['id' => $id, 'text' => $text];
    $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['itemLocators'] = $locators;
    $act['sourceText'] = $original;
    // Keep source instructions in their original wording; split a separately supplied English sentence where possible.
    $instructions = ['ar' => [], 'en' => []];
    foreach ($pre as $p) {
        [$ar, $en] = axSplitMixed($p);
        if ($ar !== '') $instructions['ar'][] = $ar;
        if ($en !== '') $instructions['en'][] = $en;
    }
    $act['instructions'] = ['ar' => implode("\n", $instructions['ar']), 'en' => implode("\n", $instructions['en'])];
    if ($footer !== []) $act['completion'] = implode("\n", $footer);
    foreach ($footer as $p) {
        if (preg_match('/مفتاح(?:\s+A\d{2})?\s*[:：]?\s*([A-Z](?:\s*[\/,]\s*[A-Z])+)(?![A-Z])/u', $p, $agg) === 1) {
            $expected = preg_split('/\s*[\/,]\s*/u', $agg[1]);
            if ($expected !== array_map(static fn(array $k): string => $k[0], array_values($key))) $problems[] = 'aggregate activity key disagrees with item keys';
        }
    }
    foreach (array_merge(array_values($items), array_values($cats)) as $bi) {
        if (empty($bi['ar']) || empty($bi['en'])) $problems[] = 'activity item or category is missing bilingual text';
    }
    // A row that failed to parse is never silently discarded.
    foreach ($original as $line) if (preg_match('/^(I\d{2})\b/u', axStrip($line), $m) === 1 && !isset($items[$m[1]])) $problems[] = 'unread activity item ' . $m[1];
    return [$act, $unparsed, $problems];
}

/** Scenario blocks with the same explicit categories on every item. */
function axScenarioClassification(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $detected = false;
    $variable = false;
    foreach ($lines as [, $raw]) if (preg_match('/^lesson_id\s+.*\|\s*(scenario_classification|branching_decision_chart|branching scenario \+ single choice)\s*\|/u', axStrip($raw), $mode)) { $detected = true; $variable = $mode[1] !== 'scenario_classification'; break; }
    if (!$detected) return null;
    $act = null;
    $items = $categories = $key = $feedback = $ev = $problems = $unparsed = $source = [];
    $instructions = ['ar' => '', 'en' => ''];
    $cur = null;
    $opts = [];
    $finish = static function () use (&$cur, &$opts, &$items, &$categories, &$key, &$feedback, &$ev, &$problems, &$variable): void {
        if ($cur === null) return;
        $id = $cur['id'];
        if (!isset($cur['text']) || empty($cur['text']['ar']) || empty($cur['text']['en'])) $problems[] = "{$id}: missing bilingual scenario";
        if (count($opts) < 2) $problems[] = "{$id}: fewer than two categories";
        if ($categories === []) $categories = $opts;
        else {
            $a = $categories; $b = $opts; ksort($a); ksort($b);
            if (array_keys($a) !== array_keys($b)) $variable = true;
            elseif ($a !== $b && !$variable) $problems[] = "{$id}: categories differ from other scenarios";
        }
        if (!isset($key[$id]) || !isset($opts[$key[$id][0]])) $problems[] = "{$id}: missing or invalid key";
        if (!isset($feedback[$id]) || !isset($ev[$id])) $problems[] = "{$id}: missing feedback or evidence";
        $cur['options'] = [];
        foreach ($opts as $oid => $label) $cur['options'][] = ['id' => $oid, 'text' => $label];
        if (isset($cur['text'])) $items[] = $cur;
        $cur = null; $opts = [];
    };
    foreach ($lines as [, $raw]) {
        $t = axStrip($raw);
        if ($t === '') continue;
        $source[] = $t;
        if ($act === null && ($h = axM("/^({$L}-A\\d{2})\\s*—\\s*(.*?)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'classification', 'title' => ['ar' => axStrip($h[2]), 'en' => axStrip($h[3])]];
            continue;
        }
        if ($act === null) { $unparsed[] = $t; continue; }
        if (str_starts_with($t, 'lesson_id ')) continue;
        if (($m = axM('/^(?:التعليمات|تعليمات):\s*(.+)$/', $t)) !== null) { $instructions['ar'] = $m[1]; continue; }
        if (str_starts_with($t, 'Instructions:')) { $instructions['en'] = axStrip(substr($t, strlen('Instructions:'))); continue; }
        if (($m = axM('/^' . axQ($act['id']) . '-(I\d{2})\s*\|\s*(.+)$/', $t)) !== null) {
            $finish();
            if (in_array($m[1], array_column($items, 'id'), true)) $problems[] = "duplicate item {$m[1]}";
            $cur = ['id' => $m[1]];
            continue;
        }
        if (preg_match('/^(?:الإتمام\s*:|حالة المحاكاة:)/u', $t)) { $finish(); $act['completion'] = $t; continue; }
        if ($cur === null) { $unparsed[] = $t; continue; }
        $id = $cur['id'];
        if (($m = axM('/^([A-Z][A-Z0-9_]*)\s+—\s+(.+)$/', $t)) !== null) {
            $p = axSlashPair($m[2]);
            if ($p === null || empty($p['ar']) || empty($p['en'])) $problems[] = "{$id}: category is missing bilingual text";
            elseif (isset($opts[$m[1]])) $problems[] = "{$id}: duplicate category {$m[1]}";
            else $opts[$m[1]] = $p;
            continue;
        }
        if (($m = axM('/^Key\s+([A-Z][A-Z0-9_]*)\.\s*صواب:\s*(.*?)\s*خطأ:\s*(.*?)\s*\/\s*Correct:\s*(.*?)\s*Retry:\s*(.*?)\s+(E\d{2}(?:\s*\/\s*E\d{2})*)\.?$/', $t)) !== null) {
            if (isset($key[$id])) $problems[] = "{$id}: duplicate key";
            $key[$id] = [$m[1]];
            $feedback[$id] = ['correct' => ['ar' => axStrip($m[2]), 'en' => axStrip($m[4])], 'incorrect' => ['ar' => axStrip($m[3]), 'en' => axStrip($m[5])]];
            preg_match_all('/\bE\d{2}\b/u', $m[6], $refs);
            $ev[$id] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0])));
            foreach ($feedback[$id] as $bi) if (empty($bi['ar']) || empty($bi['en'])) $problems[] = "{$id}: missing bilingual feedback";
            continue;
        }
        if (!isset($cur['text']) && !str_starts_with($t, 'Key ')) {
            $p = axSlashPair($t);
            if ($p !== null) { $cur['text'] = $p; continue; }
        }
        $unparsed[] = $t;
    }
    $finish();
    if ($act === null) return [null, $unparsed, ['scenario activity header missing']];
    if ($items === [] || count($key) !== count($items)) $problems[] = 'scenario items or keys incomplete';
    if ($instructions['ar'] === '' || $instructions['en'] === '') $problems[] = 'missing bilingual instructions';
    $act['instructions'] = $instructions;
    $act['categories'] = [];
    if ($variable) {
        $act['type'] = 'scenario';
    } else {
        foreach ($items as &$item) unset($item['options']);
        unset($item);
        foreach ($categories as $id => $text) $act['categories'][] = ['id' => $id, 'text' => $text];
    }
    $act['items'] = $items;
    $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Text fallback of audio matching, followed by explicit single-choice items. */
function axAudioTextMatching(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!array_filter($source, static fn(string $s): bool => preg_match('/^lesson_id\s+.*\|\s*audio_text_matching\s*\|/u', $s) === 1)) return null;
    $act = null;
    $items = $key = $feedback = $ev = $bank = $cards = $used = $problems = $unparsed = [];
    $instructions = ['ar' => '', 'en' => ''];
    $section = ''; $card = null; $cur = null;
    $pair = static function (string $s): ?array {
        $p = explode(' / ', $s, 2);
        return count($p) === 2 && axStrip($p[0]) !== '' && axStrip($p[1]) !== '' ? ['ar' => axStrip($p[0]), 'en' => axStrip($p[1])] : null;
    };
    $finish = static function () use (&$cur, &$items, &$key, &$feedback, &$ev, &$problems): void {
        if ($cur === null) return;
        $id = $cur['id']; $ids = array_column($cur['options'], 'id');
        if (empty($cur['text']) || count($ids) < 2 || count(array_unique($ids)) !== count($ids) || !isset($key[$id]) || !in_array($key[$id][0], $ids, true) || !isset($feedback[$id], $ev[$id])) $problems[] = "{$id}: incomplete choice item";
        if (isset($cur['text'])) $items[] = $cur;
        $cur = null;
    };
    foreach ($source as $t) {
        if ($act === null && ($h = axM("/^({$L}-A\\d{2})\\s*—\\s*(.*?)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'matching', 'title' => ['ar' => $h[2], 'en' => $h[3]]]; continue;
        }
        if ($act === null) { $unparsed[] = $t; continue; }
        if (str_starts_with($t, 'lesson_id ')) continue;
        if (($m = axM('/^(?:تعليمات|التعليمات):\s*(.+)$/', $t)) !== null) { $instructions['ar'] = $m[1]; continue; }
        if (str_starts_with($t, 'Instructions:')) { $instructions['en'] = axStrip(substr($t, 13)); continue; }
        if (str_starts_with($t, 'بنك الأوصاف')) { $section = 'bank'; continue; }
        if (str_starts_with($t, 'بطاقات المادة')) { $section = 'cards'; continue; }
        if (str_starts_with($t, 'مفاتيح المطابقة')) { $section = 'keys'; continue; }
        if ($section === 'bank' && ($m = axM('/^(D\d{2})\s+—\s+(.+)$/', $t)) !== null) {
            $p = $pair($m[2]);
            if ($p === null || isset($bank[$m[1]])) $problems[] = 'invalid or duplicate description ' . $m[1];
            else $bank[$m[1]] = $p;
            continue;
        }
        if ($section === 'cards') {
            if (preg_match('/^M\d{2}$/u', $t)) {
                if (isset($cards[$t])) $problems[] = 'duplicate stimulus ' . $t;
                $card = $t; $cards[$card] ??= []; continue;
            }
            if ($card !== null) { $cards[$card][] = $t; continue; }
        }
        if ($section === 'keys' && ($m = axM('/^' . axQ($act['id']) . '-(I\d{2})\s*\|\s*(M\d{2})\s*→\s*(D\d{2})\s*\|\s*(E\d{2}(?:\/E\d{2})*)\.\s*صواب:\s*(.*?)\s*خطأ:\s*(.*?)\s*\/\s*Correct:\s*(.*?)\s*Retry:\s*(.+)$/', $t)) !== null) {
            $id = $m[1]; $correct = $pair($m[5]); $right = $pair($m[7]);
            if (isset($key[$id]) || isset($used[$m[2]]) || empty($cards[$m[2]]) || !isset($bank[$m[3]]) || $correct === null || $right === null) { $problems[] = "{$id}: invalid matching row"; continue; }
            $used[$m[2]] = true;
            $text = implode("\n", $cards[$m[2]]);
            $options = []; foreach ($bank as $oid => $label) $options[] = ['id' => $oid, 'text' => $label];
            // The recited Arabic is intentionally the same in both UI languages.
            $items[] = ['id' => $id, 'text' => ['ar' => $text, 'en' => $text], 'options' => $options, 'type' => 'multiple_choice', 'stimulusId' => $m[2]];
            $key[$id] = [$m[3]];
            $feedback[$id] = ['correct' => ['ar' => $correct['ar'], 'en' => $right['en']], 'incorrect' => ['ar' => $m[6], 'en' => $m[8]]];
            preg_match_all('/\bE\d{2}\b/u', $m[4], $refs); $ev[$id] = array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0]);
            continue;
        }
        if (($m = axM('/^' . axQ($act['id']) . '-(I\d{2})\s*\|\s*(O\d+)(?:\s*\|.*)?$/', $t)) !== null) {
            $finish(); $section = 'choice';
            if (isset($key[$m[1]])) $problems[] = 'duplicate item ' . $m[1];
            $cur = ['id' => $m[1], 'options' => [], 'type' => 'multiple_choice']; continue;
        }
        if (str_starts_with($t, 'الإتمام:')) { $finish(); $act['completion'] = $t; continue; }
        if ($cur !== null) {
            $id = $cur['id'];
            if (($m = axM('/^([A-Z][A-Z0-9_]*)\s+—\s+(.+)$/', $t)) !== null) {
                $p = $pair($m[2]); if ($p === null) $problems[] = "{$id}: missing bilingual choice"; else $cur['options'][] = ['id' => $m[1], 'text' => $p]; continue;
            }
            if (($m = axM('/^Key\s+([A-Z][A-Z0-9_]*)\.\s*صواب:\s*(.*?)\s*خطأ:\s*(.*?)\s*\/\s*Correct:\s*(.*?)\s*Retry:\s*(.*?)\s+(E\d{2}(?:\/E\d{2})*)\.?$/', $t)) !== null) {
                if (isset($key[$id])) $problems[] = "{$id}: duplicate key";
                $key[$id] = [$m[1]]; $feedback[$id] = ['correct' => ['ar' => $m[2], 'en' => $m[4]], 'incorrect' => ['ar' => $m[3], 'en' => $m[5]]];
                preg_match_all('/\bE\d{2}\b/u', $m[6], $refs); $ev[$id] = array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0]); continue;
            }
            if (!isset($cur['text']) && !str_starts_with($t, 'Key ') && ($p = $pair($t)) !== null) { $cur['text'] = $p; continue; }
        }
        $unparsed[] = $t;
    }
    $finish();
    if ($act === null) return [null, $unparsed, ['audio-text activity header missing']];
    if (count($bank) < 2 || count($cards) !== count($used) || count($items) <= count($used) || count($items) !== count($key)) $problems[] = 'incomplete matching or application items';
    if ($instructions['ar'] === '' || $instructions['en'] === '') $problems[] = 'missing bilingual instructions';
    $act['instructions'] = $instructions; $act['items'] = $items; $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Explicit category bank and per-item key/evidence rows. */
function axKeyedMatching(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^lesson_id=.*[؛;]\s*type=matching[؛;]/u', $t) === 1)) return null;
    $act = null;
    $items = $bank = $key = $feedback = $ev = $problems = $unparsed = [];
    $cur = null;
    $finish = static function () use (&$cur, &$items, &$key, &$feedback, &$ev, &$problems, &$bank): void {
        if ($cur === null) return;
        $id = $cur['id'];
        if (count($cur['text']) !== 2 || !isset($key[$id], $feedback[$id], $ev[$id]) || !isset($bank[$key[$id][0]])) $problems[] = "{$id}: incomplete matching item";
        $items[] = ['id' => $id, 'text' => ['ar' => $cur['text'][0] ?? '', 'en' => $cur['text'][1] ?? '']];
        $cur = null;
    };
    foreach ($source as $t) {
        if ($act === null && ($h = axM("/^({$L}-A\\d{2})\\s*\\|\\s*(.*?)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'matching', 'title' => ['ar' => $h[2], 'en' => $h[3]]]; continue;
        }
        if ($act === null) { $unparsed[] = $t; continue; }
        if (str_starts_with($t, 'lesson_id=')) continue;
        if ($cur === null && $bank === [] && preg_match('/^[A-Z][A-Z0-9_]*\s*=/u', $t)) {
            foreach (preg_split('/\s*؛\s*/u', $t) as $part) {
                $m = axM('/^([A-Z][A-Z0-9_]*)\s*=\s*(.+?)\s+\/\s+(.+)$/', rtrim($part, '.'));
                if ($m === null || isset($bank[$m[1]])) $problems[] = 'invalid or duplicate matching category';
                else $bank[$m[1]] = ['ar' => axStrip($m[2]), 'en' => axStrip($m[3])];
            }
            continue;
        }
        if (($m = axM('/^' . axQ($act['id']) . '-(I\d{2})\s*\|\s*(.+)$/', $t)) !== null) {
            $finish();
            if (in_array($m[1], array_column($items, 'id'), true)) $problems[] = 'duplicate matching item ' . $m[1];
            $cur = ['id' => $m[1], 'text' => []]; continue;
        }
        if (str_starts_with($t, 'مفتاح المطابقة:')) {
            $finish();
            $act['completion'] = $t;
            preg_match_all('/\b(I\d{2})=([A-Z][A-Z0-9_]*)\b/u', $t, $pairs, PREG_SET_ORDER);
            $aggregate = [];
            foreach ($pairs as $m) { if (isset($aggregate[$m[1]])) $problems[] = 'duplicate aggregate key'; $aggregate[$m[1]] = [$m[2]]; }
            $a = $aggregate; $b = $key; ksort($a); ksort($b);
            if ($a !== $b) $problems[] = 'aggregate matching key disagrees with item keys';
            continue;
        }
        if ($cur !== null) {
            $id = $cur['id'];
            if (($m = axM('/^key=([A-Z][A-Z0-9_]*);\s*evidence=(E\d{2}(?:\s*,\s*E\d{2})*)$/', $t)) !== null) {
                if (isset($key[$id])) $problems[] = "{$id}: duplicate key";
                $key[$id] = [$m[1]];
                preg_match_all('/\bE\d{2}\b/u', $m[2], $refs); $ev[$id] = array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0]); continue;
            }
            if (($m = axM('/^صحيح:\s*(.*?)\s*Correct:\s*(.*?)\s*عند الخطأ:\s*(.*?)\s*Retry:\s*(.+)$/', $t)) !== null) {
                if (isset($feedback[$id])) $problems[] = "{$id}: duplicate feedback";
                $feedback[$id] = ['correct' => ['ar' => $m[1], 'en' => $m[2]], 'incorrect' => ['ar' => $m[3], 'en' => $m[4]]]; continue;
            }
            if (count($cur['text']) < 2 && !str_starts_with($t, 'key=') && !str_starts_with($t, 'صحيح:')) { $cur['text'][] = $t; continue; }
        }
        if ($cur === null && $bank === [] && !isset($act['instructions'])) {
            [$ar, $en] = axSplitMixed($t); $act['instructions'] = ['ar' => $ar, 'en' => $en]; continue;
        }
        $unparsed[] = $t;
    }
    $finish();
    if ($act === null) return [null, $unparsed, ['missing matching activity header']];
    if (count($bank) < 2 || $items === [] || count($key) !== count($items) || !isset($act['completion'])) $problems[] = 'incomplete matching bank, items or aggregate key';
    if (empty($act['instructions']['ar']) || empty($act['instructions']['en'])) $problems[] = 'missing bilingual matching instructions';
    $act['items'] = $items; $act['categories'] = [];
    foreach ($bank as $id => $label) $act['categories'][] = ['id' => $id, 'text' => $label];
    $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Explicitly ungraded, untracked fictional plan with model answers. */
function axPrivatePlan(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^lesson_id=.*[؛;]\s*activity_type=open_task[؛;]/u', $t) === 1)) return null;
    $act = null;
    $items = $feedback = $problems = $unparsed = $evidence = [];
    $cur = null;
    $split = static function (string $t): array { [$ar, $en] = axSplitMixed($t); return ['ar' => $ar, 'en' => $en]; };
    $instruction = ['ar' => [], 'en' => []];
    foreach ($source as $t) {
        if ($act === null && ($h = axM("/^({$L}-A\\d{2})\\s*\\|\\s*(.*?)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'reflection', 'private' => true, 'trackCompletion' => false, 'title' => ['ar' => $h[2], 'en' => $h[3]]]; continue;
        }
        if ($act === null) { $unparsed[] = $t; continue; }
        if (str_starts_with($t, 'lesson_id=')) continue;
        if (preg_match('/^(?:التعليمات:|فرضيات:)/u', $t)) {
            $pair = $split($t); foreach (['ar', 'en'] as $lang) $instruction[$lang][] = $pair[$lang]; continue;
        }
        if (str_starts_with($t, 'الخيارات المرجعية:')) {
            // Reference bank exists only in Arabic; retain it unchanged in both interfaces.
            foreach (['ar', 'en'] as $lang) $instruction[$lang][] = $t;
            preg_match_all('/\bE\d{2}\b/u', $t, $refs); $evidence = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0]))); continue;
        }
        if (($m = axM('/^(C\d{2})\s*\|\s*(I\d{2})\s*\|\s*((?:O\d+)(?:\/O\d+)*)\s*—\s*(.+)$/', $t)) !== null) {
            $cur = $m[2]; if (isset($items[$cur])) $problems[] = "duplicate plan item {$cur}";
            $items[$cur] = ['id' => $cur, 'text' => $split($m[4]), 'sourceCase' => $m[1], 'objective' => $m[3]]; continue;
        }
        if (str_starts_with($t, 'نموذج:') && $cur !== null) {
            if (isset($feedback[$cur])) $problems[] = "{$cur}: duplicate model";
            $m = axM('/^نموذج:\s*(.*?)\s*Model:\s*(.+)$/', $t);
            if ($m === null) { $problems[] = "{$cur}: missing bilingual model"; continue; }
            $en = $m[2]; $ar = $m[1];
            if (($hint = axM('/^(.*?)\s*تلميح:\s*(.*?)\s*Hint:\s*(.+)$/', $en)) !== null) { $ar .= ' تلميح: ' . $hint[2]; $en = $hint[1] . ' Hint: ' . $hint[3]; }
            $feedback[$cur] = ['correct' => ['ar' => $ar, 'en' => $en]]; $cur = null; continue;
        }
        if (str_starts_with($t, 'قالب الجدول الخاص')) { $pair = axLocal($t); foreach (['ar', 'en'] as $lang) $instruction[$lang][] = $pair[$lang]; continue; }
        if (str_starts_with($t, 'اليوم الافتراضي /')) {
            $cols = ['ar' => [], 'en' => []];
            foreach (explode(' | ', $t) as $part) { $pair = axSlashPair($part); if ($pair === null) $problems[] = 'invalid private template column'; else foreach (['ar', 'en'] as $lang) $cols[$lang][] = $pair[$lang]; }
            foreach (['ar', 'en'] as $lang) $instruction[$lang][] = implode(' | ', $cols[$lang]); continue;
        }
        if (str_starts_with($t, 'معايير مراجعة ذاتية')) { $feedback['selfCheck'] = ['correct' => $split($t)]; continue; }
        if (str_starts_with($t, 'تغذية راجعة:')) {
            $act['completion'] = $t;
            $m = axM('/^(.*?)\s*(If the choice.*?)\s*(البدائل الصحيحة:.*?)\s*(Completion mode:.*)$/', $t);
            if ($m === null) $problems[] = 'private plan feedback not placed';
            else $feedback['guidance'] = ['correct' => ['ar' => $m[1] . ' ' . $m[3], 'en' => $m[2] . ' ' . $m[4]]];
            continue;
        }
        $unparsed[] = $t;
    }
    if ($act === null) return [null, $unparsed, ['missing private plan header']];
    if ($items === [] || $evidence === [] || !str_contains($act['completion'] ?? '', 'No automated grading, no tracking')) $problems[] = 'private plan must explicitly be ungraded and untracked';
    foreach ($items as $id => $item) {
        if (empty($item['text']['ar']) || empty($item['text']['en']) || empty($feedback[$id]['correct']['ar']) || empty($feedback[$id]['correct']['en'])) $problems[] = "{$id}: missing bilingual private plan prompt or model";
    }
    $act['items'] = array_values($items); $act['key'] = []; $act['feedback'] = $feedback; $act['evidence'] = $evidence; $act['sourceText'] = $source;
    $act['instructions'] = ['ar' => implode("\n", $instruction['ar']), 'en' => implode("\n", $instruction['en'])];
    return [$act, $unparsed, $problems];
}

/** Case studies and text alternatives to decision trees, with explicit per-item options. */
function axCaseDecisionActivity(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    $mode = null;
    foreach ($source as $t) {
        if (preg_match('/^lesson_id=.*\|\s*case_study\s*\|/u', $t)) $mode = 'case';
        elseif (preg_match('/^lesson_id=.*;\s*activity_type=decision_tree;/u', $t)) $mode = 'decision';
    }
    if ($mode === null) return null;
    $act = null; $cur = null;
    $items = $key = $feedback = $ev = $problems = $unparsed = [];
    $instructions = [];
    $finish = static function () use (&$cur, &$items, &$key, &$feedback, &$ev, &$problems): void {
        if ($cur === null) return;
        $id = $cur['id']; $ids = array_column($cur['options'], 'id');
        if (empty($cur['text']['ar']) || empty($cur['text']['en']) || count($ids) < 2 || count(array_unique($ids)) !== count($ids) || !isset($key[$id], $feedback[$id], $ev[$id]) || !in_array($key[$id][0], $ids, true)) $problems[] = "{$id}: incomplete case item";
        foreach ($feedback[$id] ?? [] as $bi) if (empty($bi['ar']) || empty($bi['en'])) $problems[] = "{$id}: missing bilingual feedback";
        $items[] = $cur; $cur = null;
    };
    foreach ($source as $t) {
        if ($act === null && ($h = axM("/^({$L}-A\\d{2})\\s*\\|\\s*(.*?)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'scenario', 'title' => ['ar' => $h[2], 'en' => $h[3]]]; continue;
        }
        if ($act === null) { $unparsed[] = $t; continue; }
        if (str_starts_with($t, 'lesson_id=')) continue;
        $h = $mode === 'case' ? axM('/^(C\d{2})\s*\|\s*(O\d+)\s*\|\s*(.*?)\s*\|\s*(.+)$/', $t) : axM('/^' . axQ($act['id']) . '-(I\d{2})\s*\|\s*(C\d{2})\s*\|\s*(O\d+)$/', $t);
        if ($h !== null) {
            $finish();
            if (in_array($h[1], array_column($items, 'id'), true)) $problems[] = 'duplicate item ' . $h[1];
            $cur = ['id' => $h[1], 'objective' => $mode === 'case' ? $h[2] : $h[3], 'options' => []];
            if ($mode === 'case') $cur['text'] = ['ar' => $h[3] . ' | ' . $h[4]];
            else $cur['sourceCase'] = $h[2];
            continue;
        }
        if (str_starts_with($t, 'completion_mode=')) { $finish(); $act['completion'] = $t; continue; }
        if (str_starts_with($t, 'حالة المراجعة:') && isset($act['completion'])) { $act['reviewNote'] = $t; continue; }
        if ($cur === null && $items === []) { $instructions[] = $t; continue; }
        if ($cur === null) { $unparsed[] = $t; continue; }
        $id = $cur['id'];
        if (preg_match('/^[A-Z][A-Z0-9_]*:\s+/u', $t) && !isset($key[$id])) {
            $parts = preg_split('/\s+(?=[A-Z][A-Z0-9_]*:\s+)/u', $t);
            foreach ($parts as $part) {
                $m = axM('/^([A-Z][A-Z0-9_]*):\s*(.*?)\s+\/\s+(.+)$/', $part);
                if ($m === null || axStrip($m[2]) === '' || axStrip($m[3]) === '') $problems[] = "{$id}: invalid bilingual option";
                else $cur['options'][] = ['id' => $m[1], 'text' => ['ar' => axStrip($m[2]), 'en' => axStrip($m[3])]];
            }
            continue;
        }
        if (($m = axM('/^(?:Key\s+|المفتاح:\s*)([A-Z][A-Z0-9_]*)(?:\s*\(([^)]+)\))?\.\s*(.*?)\s+(E\d{2}(?:\s*,\s*E\d{2})*)\.*$/', $t)) !== null) {
            if (isset($key[$id])) $problems[] = "{$id}: duplicate key";
            $key[$id] = [$m[1]];
            if ($m[2] !== '') $cur['keyQualifier'] = $m[2];
            preg_match_all('/\bE\d{2}\b/u', $m[4], $refs); $ev[$id] = array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0]);
            $parts = preg_split('/\s+(?=خطأ:|عند الخطأ(?::|\s))/u', $m[3], 2);
            if (count($parts) !== 2) { $problems[] = "{$id}: feedback not placed"; continue; }
            $good = preg_replace('/^صحيح:\s*/u', '', $parts[0]);
            $bad = preg_replace('/^(?:خطأ:|عند الخطأ:?)\s*/u', '', $parts[1]);
            $g = preg_split('/\s+Correct:\s*/u', $good, 2);
            $r = preg_split('/\s+Retry:\s*/u', $bad, 2);
            $correct = count($g) === 2 ? ['ar' => axStrip($g[0]), 'en' => axStrip($g[1])] : axSlashPair($good);
            $incorrect = count($r) === 2 ? ['ar' => axStrip($r[0]), 'en' => axStrip($r[1])] : axSlashPair($bad);
            if ($correct === null || $incorrect === null) $problems[] = "{$id}: feedback not bilingual";
            else $feedback[$id] = ['correct' => $correct, 'incorrect' => $incorrect];
            continue;
        }
        if (empty($cur['text']['ar'])) { $cur['text']['ar'] = $t; continue; }
        if (empty($cur['text']['en'])) { $cur['text']['en'] = $t; continue; }
        $unparsed[] = $t;
    }
    $finish();
    if ($act === null) return [null, $unparsed, ['case activity header missing']];
    if ($items === [] || count($items) !== count($key) || !isset($act['completion']) || $instructions === []) $problems[] = 'incomplete case activity';
    // The instructions switch languages more than once. Keep the complete bilingual text in each locale.
    $instruction = implode("\n", $instructions);
    $act['instructions'] = ['ar' => $instruction, 'en' => $instruction];
    $act['items'] = $items; $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Shared bilingual category bank with separate case prompts, keyed feedback and ordered summary. */
function axSharedCaseBank(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    $mode = null;
    foreach ($source as $t) if (($m = axM('/^lesson_id=.*[؛;]\s*(?:activity_)?type=(classification|matching|case_study)[؛;]/', $t)) !== null) $mode = $m[1];
    if ($mode === null || !array_filter($source, static fn(string $t): bool => preg_match('/^key=[A-Z][A-Z0-9_]*$/u', $t) === 1)) return null;
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^(?:المفاتيح|مفتاح)\s+[A-Z](?:\/[A-Z])+\b/u', $t) === 1)) return null;
    $act = null; $cur = null; $aggregate = null;
    $items = $bank = $key = $feedback = $ev = $problems = $unparsed = $instructions = [];
    $pair = static function (string $t): ?array {
        $p = explode(' / ', $t, 2);
        return count($p) === 2 && axStrip($p[0]) !== '' && axStrip($p[1]) !== '' ? ['ar' => axStrip($p[0]), 'en' => axStrip($p[1])] : null;
    };
    $finish = static function () use (&$cur, &$items, &$key, &$feedback, &$ev, &$bank, &$problems): void {
        if ($cur === null) return;
        $id = $cur['id'];
        if (empty($cur['text']['ar']) || empty($cur['text']['en']) || !isset($key[$id], $ev[$id]) || !isset($bank[$key[$id][0]]) || empty($ev[$id])) $problems[] = "{$id}: incomplete shared case";
        foreach (['correct','incorrect'] as $f) foreach (['ar','en'] as $lang) if (empty($feedback[$id][$f][$lang])) $problems[] = "{$id}: missing {$f} {$lang}";
        $items[] = $cur; $cur = null;
    };
    foreach ($source as $t) {
        if ($act === null && ($h = axM("/^({$L}-A\\d{2})\\s*(?:\\||—)\\s*(.*?)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => $mode === 'matching' ? 'matching' : 'classification', 'title' => ['ar' => $h[2], 'en' => $h[3]]]; continue;
        }
        if ($act === null) { $unparsed[] = $t; continue; }
        if (($h = axM('/^' . axQ($act['id']) . '-(I\d{2})\s*\|\s*(C\d{2})\s*\|\s*(O\d+(?:\/O\d+)*)$/', $t)) !== null) {
            $finish();
            if (in_array($h[1], array_column($items, 'id'), true)) $problems[] = 'duplicate shared case ' . $h[1];
            $cur = ['id' => $h[1], 'sourceCase' => $h[2], 'objective' => $h[3], 'text' => []]; continue;
        }
        if (($m = axM('/^(?:المفاتيح|مفتاح)\s+([A-Z](?:\/[A-Z])+)\b(.*)$/', $t)) !== null) {
            $finish();
            if ($aggregate !== null) $problems[] = 'duplicate ordered summary';
            $aggregate = explode('/', $m[1]); $act['completion'] = $t; continue;
        }
        if ($cur === null && $items === [] && preg_match('/^[A-Z]\s*[:=]\s*/u', $t)) {
            foreach (preg_split('/\s*؛\s*(?=[A-Z]\s*[:=])/u', $t) as $p) {
                $m = axM('/^([A-Z])\s*[:=]\s*(.+)$/', $p); $bi = $m !== null ? $pair($m[2]) : null;
                if ($bi === null || isset($bank[$m[1]])) $problems[] = 'invalid or duplicate shared category'; else $bank[$m[1]] = $bi;
            }
            continue;
        }
        if ($cur === null && $items === [] && $aggregate === null) { $instructions[] = $t; continue; }
        if ($cur === null) { $unparsed[] = $t; continue; }
        $id = $cur['id'];
        if (($m = axM('/^key=([A-Z])$/', $t)) !== null) {
            if (isset($key[$id])) $problems[] = "{$id}: duplicate key"; $key[$id] = [$m[1]]; continue;
        }
        if (($m = axM('/^(?:صحيح\s*\/\s*Correct|عند الخطأ\s*\/\s*Retry):\s*(.+)$/', $t)) !== null) {
            $f = str_starts_with($t, 'صحيح') ? 'correct' : 'incorrect'; $bi = $pair($m[1]);
            if ($bi === null || isset($feedback[$id][$f])) $problems[] = "{$id}: invalid or duplicate {$f} feedback"; else $feedback[$id][$f] = $bi; continue;
        }
        if (($m = axM('/^صحيح:\s*(.+)$/', $t)) !== null) {
            if (isset($feedback[$id]['correct']['ar'])) $problems[] = "{$id}: duplicate correct ar";
            $feedback[$id]['correct']['ar'] = $m[1]; continue;
        }
        if (($m = axM('/^Correct:\s*(.+)$/', $t)) !== null) {
            if (isset($feedback[$id]['correct']['en'])) $problems[] = "{$id}: duplicate correct en";
            $feedback[$id]['correct']['en'] = $m[1]; continue;
        }
        if (($m = axM('/^عند الخطأ:\s*(.*?)\s*\/\s*Retry:\s*(.+)$/', $t)) !== null) {
            if (isset($feedback[$id]['incorrect'])) $problems[] = "{$id}: duplicate incorrect feedback";
            $feedback[$id]['incorrect'] = ['ar' => $m[1], 'en' => $m[2]]; continue;
        }
        if (($m = axM('/^(?:(?:الدليل\s*\/\s*)?Evidence:\s*)?(E\d{2}(?:\s*,\s*E\d{2})*)\.?$/', $t)) !== null) {
            if (isset($ev[$id])) $problems[] = "{$id}: duplicate evidence";
            preg_match_all('/\bE\d{2}\b/u', $m[1], $refs); $ev[$id] = array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0]); continue;
        }
        if (!isset($key[$id])) {
            if (!isset($cur['text']['ar'])) { $cur['text']['ar'] = $t; continue; }
            if (!isset($cur['text']['en'])) { $cur['text']['en'] = $t; continue; }
        }
        $unparsed[] = $t;
    }
    $finish();
    if ($act === null) return [null, $unparsed, ['missing shared case header']];
    $ordered = []; foreach ($items as $item) $ordered[] = $key[$item['id']][0] ?? '';
    if ($aggregate !== $ordered) $problems[] = 'ordered summary disagrees with case keys';
    if (count($bank) < 2 || $items === [] || count($key) !== count($items) || $instructions === []) $problems[] = 'incomplete shared case activity';
    $instruction = implode("\n", $instructions); $act['instructions'] = ['ar' => $instruction, 'en' => $instruction];
    $act['items'] = $items; $act['categories'] = [];
    foreach ($bank as $id => $label) $act['categories'][] = ['id' => $id, 'text' => $label];
    $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Compact bilingual choices and explicitly private self-review plans. */
function axCompactFastingActivity(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    $mode = null;
    foreach ($source as $t) if (($m = axM('/(?:^|[؛;]\s*)type=(comparison|timeline|case_study|self_plan)[؛;]/', $t)) !== null) $mode = $m[1];
    if ($mode === null || ($mode === 'case_study' && !array_filter($source, static fn(string $t): bool => preg_match('/\skey=[A-Z]\./u', $t) === 1))) return null;
    $act = null; $cur = null; $aggregate = null; $model = [];
    $items = $bank = $key = $feedback = $ev = $problems = $unparsed = $instructions = [];
    $pair = static function (string $t): ?array {
        $p = explode(' / ', $t, 2);
        return count($p) === 2 && axStrip($p[0]) !== '' && axStrip($p[1]) !== '' ? ['ar' => axStrip($p[0]), 'en' => axStrip($p[1])] : null;
    };
    $refs = static function (string $t) use ($lessonId): array {
        preg_match_all('/E(\d{2})(?:[–-]E(\d{2}))?/u', $t, $matches, PREG_SET_ORDER);
        $out = [];
        foreach ($matches as $m) {
            $a = (int) $m[1]; $b = isset($m[2]) ? (int) $m[2] : $a;
            if ($a > $b) continue;
            for ($i = $a; $i <= $b; $i++) $out[] = sprintf('%s-E%02d', $lessonId, $i);
        }
        return array_values(array_unique($out));
    };
    $finish = static function () use (&$cur, &$items, &$key, &$feedback, &$ev, &$problems, $mode): void {
        if ($cur === null) return;
        $id = $cur['id'];
        if (empty($cur['text']['ar']) || empty($cur['text']['en'])) $problems[] = "{$id}: missing bilingual prompt";
        if ($mode !== 'self_plan') {
            $ids = array_column($cur['options'] ?? [], 'id');
            if (count($ids) < 2 || count($ids) !== count(array_unique($ids)) || !in_array($key[$id][0] ?? '', $ids, true) || empty($ev[$id]) || empty($feedback[$id]['correct']['ar']) || (empty($feedback[$id]['correct']['en']) && empty($feedback[$id]['incorrect']['en']))) $problems[] = "{$id}: incomplete compact choice";
        }
        $items[] = $cur; $cur = null;
    };
    foreach ($source as $t) {
        if ($act === null && ($h = axM("/^({$L}-A\\d{2})\\s*(?:\\||—)\\s*(.*?)\\s*\\|\\s*(.+)$/", $t)) !== null) {
            $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => $mode === 'self_plan' ? 'reflection' : 'scenario', 'title' => ['ar' => $h[2], 'en' => $h[3]]];
            if ($mode === 'self_plan') { $act['private'] = true; $act['trackCompletion'] = false; }
            continue;
        }
        if ($act === null) { $unparsed[] = $t; continue; }
        if ($mode === 'self_plan') {
            if (($m = axM('/^(I\d{2})\s*\|\s*(O\d+)\s*\|\s*(.*?)\s+نموذج:\s*(.+)$/', $t)) !== null) {
                $bi = $pair($m[3]);
                if ($bi === null || in_array($m[1], array_column($items, 'id'), true)) $problems[] = 'invalid or duplicate plan item';
                else { $items[] = ['id' => $m[1], 'objective' => $m[2], 'text' => $bi]; $feedback[$m[1]] = ['correct' => ['ar' => $m[4], 'en' => '']]; }
                continue;
            }
            if (($m = axM('/^(نموذج كامل AR|Model EN):\s*(.+)$/', $t)) !== null) {
                $lang = $m[1] === 'Model EN' ? 'en' : 'ar';
                if (isset($model[$lang])) $problems[] = 'duplicate full plan model'; $model[$lang] = $m[2]; continue;
            }
            if (str_starts_with($t, 'معايير المراجعة الذاتية / self-check:')) { $act['completion'] = $t; $act['evidence'] = $refs($t); continue; }
            if ($items === []) { $instructions[] = $t; continue; }
            $unparsed[] = $t; continue;
        }
        if (($m = axM('/^(?:مهمة مفتوحة غير محسوبة:.*?\s+)?المفاتيح\s+([A-Z](?:\/[A-Z])+)\b(.*)$/', $t)) !== null) {
            $finish(); $aggregate = explode('/', $m[1]); $act['completion'] = $t; continue;
        }
        $h = axM('/^(?:' . axQ($act['id']) . '-)?(I\d{2})\s*\|\s*(?:(C\d{2}(?:\/C\d{2})*)\s*\|\s*)?(O\d+)\s*[:|]\s*(.+)$/', $t);
        if ($h !== null) {
            $finish();
            if (in_array($h[1], array_column($items, 'id'), true)) $problems[] = 'duplicate compact item ' . $h[1];
            $body = $h[4]; $parts = preg_split('/\s+key=/u', $body, 2);
            $bi = $pair($parts[0]);
            $cur = ['id' => $h[1], 'objective' => $h[3], 'text' => $bi ?? [], 'options' => []];
            if (!empty($h[2])) $cur['sourceCase'] = $h[2];
            if ($mode === 'case_study' && count($parts) === 2) { $cur['options'] = array_values($bank); $t = 'key=' . $parts[1]; }
            else continue;
        }
        if ($cur === null && $items === [] && $mode === 'case_study' && ($m = axM('/^(.*?)\s+(A=.+)$/', $t)) !== null) {
            $instructions[] = $m[1];
            foreach (preg_split('/\s*؛\s*(?=[A-Z]=)/u', $m[2]) as $p) {
                $o = axM('/^([A-Z])=(.+)$/', $p); $bi = $o !== null ? $pair($o[2]) : null;
                if ($bi === null || isset($bank[$o[1]])) $problems[] = 'invalid compact category'; else $bank[$o[1]] = ['id' => $o[1], 'text' => $bi];
            }
            continue;
        }
        if ($cur === null && $items === []) { $instructions[] = $t; continue; }
        if ($cur === null) { $unparsed[] = $t; continue; }
        $id = $cur['id'];
        if (($m = axM('/^(.*?)\bkey=([A-Z])\.\s*(.*?)\s+(E\d{2}(?:(?:,|[–-])E\d{2})*)\.?$/', $t)) !== null) {
            if (isset($key[$id])) $problems[] = "{$id}: duplicate key";
            if (axStrip($m[1]) !== '') {
                foreach (preg_split('/\s*؛\s*(?=[A-Z](?:[: ]))/u', axStrip($m[1])) as $p) {
                    $o = axM('/^([A-Z]):?\s+(.+)$/', $p); $bi = $o !== null ? $pair($o[2]) : null;
                    if ($bi === null && $o !== null && preg_match('/^T\d{2}\/T\d{2}\.?$/u', $o[2])) $bi = ['ar' => $o[2], 'en' => $o[2]];
                    if ($bi === null) $problems[] = "{$id}: invalid compact option"; else $cur['options'][] = ['id' => $o[1], 'text' => $bi];
                }
            }
            $key[$id] = [$m[2]]; $ev[$id] = $refs($m[4]);
            $body = preg_replace('/^(?:صحيح|صواب):\s*/u', '', $m[3]);
            $parts = preg_split('/\s+(?=(?:خطأ|Correct|Retry):)/u', $body);
            $fb = ['correct' => ['ar' => axStrip(array_shift($parts)), 'en' => '']];
            foreach ($parts as $p) {
                $f = axM('/^(خطأ|Correct|Retry):\s*(.+)$/', $p);
                if ($f === null) { $problems[] = "{$id}: feedback not placed"; continue; }
                $field = $f[1] === 'Correct' ? 'correct' : 'incorrect'; $lang = $f[1] === 'خطأ' ? 'ar' : 'en';
                if (isset($fb[$field][$lang]) && $fb[$field][$lang] !== '') $problems[] = "{$id}: duplicate feedback";
                $fb[$field][$lang] = $f[2];
            }
            if (isset($fb['incorrect'])) $fb['incorrect'] += ['ar' => '', 'en' => ''];
            $feedback[$id] = $fb; continue;
        }
        $unparsed[] = $t;
    }
    $finish();
    if ($act === null) return [null, $unparsed, ['missing compact activity title']];
    if ($items === [] || $instructions === [] || !isset($act['completion'])) $problems[] = 'incomplete compact activity';
    if ($mode === 'self_plan') {
        if (empty($model['ar']) || empty($model['en']) || empty($act['evidence'])) $problems[] = 'incomplete private plan model or evidence';
        else $feedback['fullModel'] = ['correct' => $model];
        $act['key'] = [];
    } else {
        $ordered = []; foreach ($items as $item) $ordered[] = $key[$item['id']][0] ?? '';
        if ($aggregate !== $ordered) $problems[] = 'ordered summary disagrees with compact keys';
        $act['key'] = $key; $act['itemEvidence'] = $ev;
    }
    $instruction = implode("\n", $instructions); $act['instructions'] = ['ar' => $instruction, 'en' => $instruction];
    $act['items'] = $items; $act['feedback'] = $feedback; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Explicit category bank in plain paragraphs, with individual and aggregate keys.
 * Only this fully keyed classification layout is handled; compound activities are not flattened. */
function axPlainCategoryActivity(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    $header = $source[0] ?? '';
    $h = axM("/^({$L}-A\\d{2})\\s*\\|\\s*(.*?)\\s*\\|\\s*v[\\d.]+\\s*\\|.*$/", $header);
    if ($h === null || !str_contains($h[2], 'تصنيف') || !str_contains($h[2], 'classification')) return null;
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^F\d{2}\s+.+ \/ .+$/u', $t) === 1)) return null;
    $title = axSlashPair($h[2]);
    if ($title === null) return null;
    $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'classification', 'title' => $title];
    $cats = $items = $key = $feedback = $ev = $problems = $unparsed = $pre = $footer = [];
    $summary = null;
    foreach (array_slice($source, 1) as $t) {
        if (preg_match('/^(F\d{2})\s+(.+)$/u', $t, $m)) {
            if ($items !== []) $problems[] = 'category after item';
            $bi = axSlashPair($m[2]);
            if ($bi === null || isset($cats[$m[1]])) $problems[] = 'invalid or duplicate category ' . $m[1];
            else $cats[$m[1]] = $bi;
            continue;
        }
        if (preg_match('/^(I\d{2})\s+(.+?)\s+key\s+(F\d{2})\s+(E\d{2}(?:\s*[\/,،–-]\s*E\d{2})*)\.\s*(?:صحيح|صواب):\s*(.+?)\s+Correct:\s*(.+?)\s+خطأ:\s*(.+?)\s+Incorrect:\s*(.+)$/u', $t, $m)) {
            $id = $m[1];
            if (isset($items[$id]) || $summary !== null) $problems[] = 'duplicate or late item ' . $id;
            $bi = axSlashPair($m[2]);
            if ($bi === null) { $problems[] = 'invalid bilingual item ' . $id; $unparsed[] = $t; continue; }
            $items[$id] = $bi; $key[$id] = [$m[3]];
            if (!isset($cats[$m[3]])) $problems[] = 'unknown category ' . $m[3] . ' for ' . $id;
            $refs = [];
            preg_match_all('/E(\d{2})(?:\s*[–-]\s*E(\d{2}))?/u', $m[4], $matches, PREG_SET_ORDER);
            foreach ($matches as $r) {
                $a = (int)$r[1]; $b = isset($r[2]) ? (int)$r[2] : $a;
                if ($a > $b) $problems[] = 'invalid evidence range for ' . $id;
                for ($n = $a; $n <= $b; $n++) $refs[] = sprintf('%s-E%02d', $lessonId, $n);
            }
            $ev[$id] = array_values(array_unique($refs));
            $feedback[$id] = ['correct' => ['ar' => axStrip($m[5]), 'en' => axStrip($m[6])],
                'incorrect' => ['ar' => axStrip($m[7]), 'en' => axStrip($m[8])]];
            continue;
        }
        if (preg_match('/^completion formative[؛;]\s*keys\s+(F\d{2}(?:\/F\d{2})*)\./u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate activity key';
            $summary = explode('/', $m[1]); $footer[] = $t; continue;
        }
        if (preg_match('/^[IF]\d{2}\b/u', $t)) { $problems[] = 'unread classification row: ' . mb_substr($t, 0, 60); $unparsed[] = $t; continue; }
        if ($items === []) $pre[] = $t;
        else $unparsed[] = $t;
    }
    if (count($cats) < 2 || $items === [] || $pre === []) $problems[] = 'incomplete classification activity';
    if ($summary !== array_map(static fn(array $k): string => $k[0], array_values($key))) $problems[] = 'aggregate activity key disagrees with item keys';
    $act['items'] = []; $act['categories'] = [];
    foreach ($items as $id => $text) $act['items'][] = ['id' => $id, 'text' => $text];
    foreach ($cats as $id => $text) $act['categories'][] = ['id' => $id, 'text' => $text];
    $instructions = implode("\n", $pre);
    $act['instructions'] = ['ar' => $instructions, 'en' => $instructions];
    $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev;
    $act['sourceText'] = $source;
    if ($footer !== []) $act['completion'] = implode("\n", $footer);
    return [$act, $unparsed, $problems];
}

/** Explicit F## category bank and keyed prose items, with an unscored source footer. */
function axProseCategoryActivity(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    $header = $source[0] ?? '';
    if (!preg_match("/^({$L}-A\\d{2})\\s*\\|\\s*([^|]+?)\\s*\\|\\s*([^|]+)$/u", $header, $h)) return null;
    $inlineBank = '/^(تعليمات:.*?)\s+الفئات:\s*(F\d{2}\s+.+)$/u';
    $shortBank = '/^(?:(?:العقد|فئات)\s+)?(F\d{2}\s+.+[؛;]\s*F\d{2}\s+.+)$/u';
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^(?:الفئات\s*\/\s*(?:Categories|targets)|خيارات التصنيف لكل بند):/u', $t) === 1 || preg_match($inlineBank, $t) === 1 || preg_match($shortBank, $t) === 1)) return null;
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^I\d{2}\s+.+\s+key\s+F\d{2}\./u', $t) === 1)) return null;
    $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'classification', 'title' => ['ar' => axStrip($h[2]), 'en' => axStrip($h[3])]];
    $cats = $items = $key = $feedback = $ev = $problems = $unparsed = $pre = [];
    $summary = null;
    $add = static function (string $row) use (&$cats, &$problems): void {
        if (!preg_match('/^(F\d{2})\s+(.+)$/u', axStrip($row), $m)) { $problems[] = 'unread category row'; return; }
        $bi = axSlashPair($m[2]);
        if ($bi === null || isset($cats[$m[1]])) $problems[] = 'invalid or duplicate category ' . $m[1];
        else $cats[$m[1]] = $bi;
    };
    foreach (array_slice($source, 1) as $t) {
        if (preg_match($shortBank, $t, $short)) {
            if ($items !== [] || $cats !== []) $problems[] = 'duplicate or late category bank';
            foreach (preg_split('/\s*[؛;]\s*(?=F\d{2}\s)/u', $short[1]) as $row) $add($row);
            continue;
        }
        if (preg_match($inlineBank, $t, $inline)) {
            if ($items !== [] || $cats !== []) $problems[] = 'duplicate or late category bank';
            $pre[] = axStrip($inline[1]);
            foreach (preg_split('/\s*[؛;]\s*(?=F\d{2}\s)/u', $inline[2]) as $row) $add($row);
            continue;
        }
        if (preg_match('/^(?:الفئات\s*\/\s*(?:Categories|targets)|خيارات التصنيف لكل بند):\s*(.*)$/u', $t, $m)) {
            if ($items !== [] || $cats !== []) $problems[] = 'duplicate or late category bank';
            $bank = $m[1];
            if (preg_match('/^(.*?)(\s+اختر الإجابة بحسب العبارة.*)$/u', $bank, $n)) { $bank = $n[1]; $pre[] = axStrip($n[2]); }
            if ($bank !== '') foreach (preg_split('/\s*[؛;]\s*(?=F\d{2}\s)/u', $bank) as $row) $add($row);
            continue;
        }
        if (preg_match('/^F\d{2}\s/u', $t)) {
            if ($items !== []) $problems[] = 'category after item';
            $add($t); continue;
        }
        if (preg_match('/^(I\d{2})\s+(.+?)\s+key\s+(F\d{2})\.\s*(?:الصواب|صواب|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+)$/u', $t, $m)) {
            $id = $m[1];
            if (isset($items[$id]) || $summary !== null) $problems[] = 'duplicate or late item ' . $id;
            $bi = axSlashPair($m[2]);
            if ($bi === null) { $problems[] = 'invalid bilingual item ' . $id; $unparsed[] = $t; continue; }
            $items[$id] = $bi; $key[$id] = [$m[3]];
            if (!isset($cats[$m[3]])) $problems[] = 'unknown category ' . $m[3] . ' for ' . $id;
            // Keep each explicitly cited E##, including an abbreviated inclusive range E01–03.
            preg_match_all('/(?<![A-Za-z0-9-])E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?(?![0-9])/u', implode(' ', array_slice($m, 4)), $refs, PREG_SET_ORDER);
            $found = [];
            foreach ($refs as $r) {
                $a = (int)$r[1]; $b = isset($r[2]) ? (int)$r[2] : $a;
                if ($a > $b) $problems[] = 'invalid evidence range for ' . $id;
                for ($n = $a; $n <= $b; $n++) $found[] = sprintf('%s-E%02d', $lessonId, $n);
            }
            $ev[$id] = array_values(array_unique($found));
            if ($ev[$id] === []) $problems[] = 'missing evidence for ' . $id;
            $feedback[$id] = ['correct' => ['ar' => axStrip($m[4]), 'en' => axStrip($m[5])],
                'incorrect' => ['ar' => axStrip($m[6]), 'en' => axStrip($m[7])]];
            continue;
        }
        if (preg_match('/^(?:المفتاح|مفتاح)\s+(F\d{2}(?:\/F\d{2})*)(?:[.;؛،]|\s|$)/u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate activity key';
            $summary = explode('/', $m[1]); $act['completion'] = $t; continue;
        }
        if (preg_match('/^[IF]\d{2}\b/u', $t)) { $problems[] = 'unread classification row: ' . mb_substr($t, 0, 60); $unparsed[] = $t; continue; }
        if ($items === []) $pre[] = $t;
        else $unparsed[] = $t;
    }
    if (count($cats) < 2 || $items === [] || $pre === []) $problems[] = 'incomplete classification activity';
    if ($summary !== array_map(static fn(array $k): string => $k[0], array_values($key))) $problems[] = 'aggregate activity key disagrees with item keys';
    $act['items'] = []; $act['categories'] = [];
    foreach ($items as $id => $text) $act['items'][] = ['id' => $id, 'text' => $text];
    foreach ($cats as $id => $text) $act['categories'][] = ['id' => $id, 'text' => $text];
    $instructions = implode("\n", $pre);
    $act['instructions'] = ['ar' => $instructions, 'en' => $instructions];
    $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Pipe-separated per-item options in explicitly keyed teaching simulations. */
function axPipeSimulationActivity(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!preg_match("/^({$L}-A\\d{2})\\s*\\|\\s*([^|]+?)\\s*\\|\\s*([^|]+)$/u", $source[0] ?? '', $h)) return null;
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^I\d{2}:?\s+.+\s+O\d{2}\s+.+\s+\|\s+O\d{2}\s+.+\.\s+key\s+O\d{2}\./u', $t) === 1)) return null;
    $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'scenario', 'title' => ['ar' => axStrip($h[2]), 'en' => axStrip($h[3])]];
    $items = $key = $feedback = $ev = $problems = $unparsed = $pre = $footer = [];
    $summary = null;
    foreach (array_slice($source, 1) as $t) {
        if (preg_match('/^(I\d{2}):?\s+(.+?)\s+(O\d{2}\s+.*?)\.\s+key\s+(O\d{2})\.\s*(?:الصواب|صواب|صحيح)\s*:?\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:\s*(?:\/|,|،|–|-)\s*E?\d{2})*)\.$/u', $t, $m)) {
            $id = $m[1]; $prompt = axSlashPair($m[2]);
            if (isset($key[$id]) || $summary !== null) $problems[] = 'duplicate or late simulation item ' . $id;
            $opts = []; $seen = [];
            foreach (preg_split('/\s*\|\s*(?=O\d{2}\s)/u', $m[3]) as $part) {
                if (!preg_match('/^(O\d{2})\s+(.+)$/u', $part, $o)) { $problems[] = "{$id}: invalid option row"; continue; }
                $value = axStrip($o[2]);
                $bi = preg_match('/^\d+(?:[,.]\d+)*%?$/u', $value) ? ['ar' => $value, 'en' => $value] : axSlashPair($value);
                if ($bi === null || isset($seen[$o[1]])) { $problems[] = "{$id}: invalid or duplicate option"; continue; }
                $seen[$o[1]] = true; $opts[] = ['id' => $o[1], 'text' => $bi];
            }
            if ($prompt === null || count($opts) < 2 || !isset($seen[$m[4]])) $problems[] = "{$id}: incomplete simulation item";
            $items[] = ['id' => $id, 'text' => $prompt ?? ['ar' => '', 'en' => ''], 'options' => $opts];
            $key[$id] = [$m[4]];
            $feedback[$id] = ['correct' => ['ar' => axStrip($m[5]), 'en' => axStrip($m[6])],
                'incorrect' => ['ar' => axStrip($m[7]), 'en' => axStrip($m[8])]];
            preg_match_all('/E(\d{2})(?:\s*[–-]\s*E?(\d{2}))?/u', $m[9], $refs, PREG_SET_ORDER);
            $found = [];
            foreach ($refs as $r) {
                $a = (int)$r[1]; $b = isset($r[2]) ? (int)$r[2] : $a;
                if ($a > $b) $problems[] = "{$id}: reversed evidence range";
                for ($n = $a; $n <= $b; $n++) $found[] = sprintf('%s-E%02d', $lessonId, $n);
            }
            $ev[$id] = array_values(array_unique($found));
            continue;
        }
        if (preg_match('/^(?:المفتاح|مفتاح)\s*:?\s*(O\d{2}(?:\/O\d{2})*)(?:[.;؛]|\s|$)/u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate simulation key';
            $summary = explode('/', $m[1]); $footer[] = $t; continue;
        }
        if (str_starts_with($t, 'مهمة مفتوحة:') && $items !== []) { $footer[] = $t; continue; }
        if (preg_match('/^I\d{2}\b/u', $t)) { $problems[] = 'unread simulation item: ' . mb_substr($t, 0, 60); $unparsed[] = $t; continue; }
        if ($items === []) $pre[] = $t;
        else $unparsed[] = $t;
    }
    if ($items === [] || $pre === []) $problems[] = 'incomplete simulation activity';
    if ($summary !== array_map(static fn(array $k): string => $k[0], array_values($key))) $problems[] = 'aggregate simulation key disagrees with item keys';
    $instructions = implode("\n", $pre);
    $act['instructions'] = ['ar' => $instructions, 'en' => $instructions];
    $act['items'] = $items; $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev;
    $act['completion'] = implode("\n", $footer); $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Comparison items with inline explicit A/B choices, source feedback, and ordered key. */
function axInlineKeyComparison(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!preg_match("/^({$L}-A\\d{2})\\s*(?:—|\\|)\\s*(.*?)\\s*\\|\\s*([^|]+)$/u", $source[0] ?? '', $h)) return null;
    if (!array_filter($source, static fn(string $t): bool => preg_match('/(?:^|[؛;]\s*)type=comparison[؛;]/u', $t) === 1)) return null;
    if (!array_filter($source, static fn(string $t): bool => preg_match('/^I\d{2}\s*\|.*\skey=[A-Z]؛\s*A=/u', $t) === 1)) return null;
    $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'scenario', 'title' => ['ar' => axStrip($h[2]), 'en' => axStrip($h[3])]];
    $items = $key = $feedback = $ev = $problems = $unparsed = $pre = [];
    $summary = null;
    foreach (array_slice($source, 1) as $t) {
        if (preg_match('/^(I\d{2})\s*\|\s*(O\d+)\s*\|\s*(.*?)\s+key=([A-Z])؛\s*(.*?)\.\s*((?:الصحيح|صحيح|صواب):\s*.*?)\s+(E\d{2}(?:\s*(?:,|\/|–|-)\s*E\d{2})*)\.$/u', $t, $m)) {
            $id = $m[1]; $prompt = axSlashPair($m[3]); $opts = []; $seen = [];
            if (isset($key[$id]) || $summary !== null) $problems[] = 'duplicate or late comparison item ' . $id;
            foreach (preg_split('/\s*;\s*(?=[A-Z]=)/u', $m[5]) as $part) {
                if (!preg_match('/^([A-Z])=(.+)$/u', $part, $o)) { $problems[] = "{$id}: invalid option row"; continue; }
                $bi = axSlashPair($o[2]);
                if ($bi === null || isset($seen[$o[1]])) { $problems[] = "{$id}: invalid or duplicate option"; continue; }
                $seen[$o[1]] = true; $opts[] = ['id' => $o[1], 'text' => $bi];
            }
            if ($prompt === null || count($opts) < 2 || !isset($seen[$m[4]])) $problems[] = "{$id}: incomplete comparison item";
            $items[] = ['id' => $id, 'objective' => $m[2], 'text' => $prompt ?? ['ar' => '', 'en' => ''], 'options' => $opts];
            $key[$id] = [$m[4]];
            // Split explicit feedback labels only. Do not treat a translation of the error as the correct answer.
            $parts = preg_split('/\s+(?=(?:الخطأ|خطأ):)/u', $m[6], 2);
            $good = preg_replace('/^(?:الصحيح|صحيح|صواب):\s*/u', '', $parts[0]);
            $feedback[$id]['correct'] = axSlashPair($good) ?? ['ar' => axStrip($good), 'en' => ''];
            if (isset($parts[1])) {
                $bad = preg_replace('/^(?:الخطأ|خطأ):\s*/u', '', $parts[1]);
                $feedback[$id]['incorrect'] = axSlashPair($bad) ?? ['ar' => axStrip($bad), 'en' => ''];
            }
            preg_match_all('/E(\d{2})(?:\s*[–-]\s*E(\d{2}))?/u', $m[7], $refs, PREG_SET_ORDER);
            $found = [];
            foreach ($refs as $r) {
                $a = (int)$r[1]; $b = isset($r[2]) ? (int)$r[2] : $a;
                if ($a > $b) $problems[] = "{$id}: reversed evidence range";
                for ($n = $a; $n <= $b; $n++) $found[] = sprintf('%s-E%02d', $lessonId, $n);
            }
            $ev[$id] = array_values(array_unique($found));
            continue;
        }
        if (preg_match('/^(?:مهمة مفتوحة:.*?\s+)?المفاتيح\s+([A-Z](?:\/[A-Z])+)\./u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate comparison key';
            $summary = explode('/', $m[1]); $act['completion'] = $t; continue;
        }
        if (preg_match('/^I\d{2}\b/u', $t)) { $problems[] = 'unread comparison item'; $unparsed[] = $t; continue; }
        if ($items === []) $pre[] = $t;
        else $unparsed[] = $t;
    }
    if ($items === [] || $pre === []) $problems[] = 'incomplete comparison activity';
    if ($summary !== array_map(static fn(array $k): string => $k[0], array_values($key))) $problems[] = 'aggregate comparison key disagrees with item keys';
    $instructions = implode("\n", $pre);
    $act['instructions'] = ['ar' => $instructions, 'en' => $instructions];
    $act['items'] = $items; $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** A declared shared case bank with explicit per-item and aggregate keys. */
function axSharedProseCaseOptions(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!preg_match("/^({$L}-A\\d{2})\\s*\\|\\s*([^|]+?)\\s*\\|\\s*([^|]+)$/u", $source[0] ?? '', $h)) return null;
    if (!array_filter($source, static fn(string $s): bool => preg_match('/^الحالات\s*\/\s*cases:\s*C\d{2}\s/u', $s) === 1)) return null;
    if (!array_filter($source, static fn(string $s): bool => preg_match('/^I\d{2}\s+.+\s+options\s+C\d{2}(?:\/C\d{2})+;\s+key\s+C\d{2}\./u', $s) === 1)) return null;
    $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'scenario', 'title' => ['ar' => axStrip($h[2]), 'en' => axStrip($h[3])]];
    $bank = $items = $keys = $feedback = $ev = $problems = $unparsed = $pre = [];
    $declared = $summary = null;
    foreach (array_slice($source, 1) as $t) {
        if (preg_match('/^الحالات\s*\/\s*cases:\s*(C\d{2}\s+.+)$/u', $t, $m)) {
            if ($bank !== [] || $items !== []) $problems[] = 'duplicate or late case bank';
            foreach (preg_split('/\s+(?=C\d{2}\s)/u', $m[1]) as $row) {
                if (!preg_match('/^(C\d{2})\s+(.+)$/u', $row, $r)) { $problems[] = 'invalid case row'; continue; }
                $bi = axSlashPair($r[2]);
                if ($bi === null || isset($bank[$r[1]])) { $problems[] = 'invalid or duplicate case ' . $r[1]; continue; }
                $bank[$r[1]] = ['id' => $r[1], 'text' => $bi];
            }
            continue;
        }
        if (preg_match('/^(I\d{2})\s+(.+?)(?:\s+options\s+(C\d{2}(?:\/C\d{2})+);\s*|\s+)key\s+(C\d{2})\.\s*(?:الصواب|صواب|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:\/E\d{2})*)\.$/u', $t, $m)) {
            $id = $m[1];
            if (isset($keys[$id]) || $summary !== null) $problems[] = 'duplicate or late case item ' . $id;
            if ($m[3] !== '') {
                $ids = explode('/', $m[3]);
                if ($declared !== null && $ids !== $declared) $problems[] = 'inconsistent shared case options';
                $declared = $ids;
                if ($ids !== array_keys($bank)) $problems[] = 'declared case options disagree with bank';
            }
            $bi = axSlashPair($m[2]);
            if ($bi === null || $declared === null || !in_array($m[4], $declared, true) || !isset($bank[$m[4]])) $problems[] = "{$id}: incomplete case item";
            $items[] = ['id' => $id, 'text' => $bi ?? ['ar' => '', 'en' => ''], 'options' => array_values($bank)];
            $keys[$id] = [$m[4]];
            $feedback[$id] = ['correct' => ['ar' => axStrip($m[5]), 'en' => axStrip($m[6])], 'incorrect' => ['ar' => axStrip($m[7]), 'en' => axStrip($m[8])]];
            $ev[$id] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", explode('/', $m[9]))));
            continue;
        }
        if (preg_match('/^المفاتيح\s+(C\d{2}(?:\/C\d{2})+)\./u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate case key';
            $summary = explode('/', $m[1]); $act['completion'] = $t; continue;
        }
        if (preg_match('/^[IC]\d{2}\b/u', $t)) { $problems[] = 'unread case row'; $unparsed[] = $t; continue; }
        if ($items === []) $pre[] = $t;
        else $unparsed[] = $t;
    }
    if (count($bank) < 2 || $items === [] || $pre === [] || $declared === null) $problems[] = 'incomplete shared case activity';
    if ($summary !== array_map(static fn(array $k): string => $k[0], array_values($keys))) $problems[] = 'aggregate case key disagrees with item keys';
    $instructions = implode("\n", $pre);
    $act['instructions'] = ['ar' => $instructions, 'en' => $instructions];
    $act['items'] = $items; $act['key'] = $keys; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Matching with distinct item/target sections, explicit mapping, and keyed feedback. */
function axProseMatchingActivity(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!preg_match("/^({$L}-A\\d{2})\\s*\\|\\s*([^|]+?)\\s*\\|\\s*([^|]+)$/u", $source[0] ?? '', $h)) return null;
    if (!in_array('البطاقات / items:', $source, true) || !in_array('الفئات / targets:', $source, true)) return null;
    if (!array_filter($source, static fn(string $s): bool => preg_match('/^المفتاح\s+I\d{2}:T\d{2}/u', $s) === 1)) return null;
    $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'matching', 'title' => ['ar' => axStrip($h[2]), 'en' => axStrip($h[3])]];
    $items = $bank = $key = $feedback = $ev = $problems = $unparsed = $pre = $footer = [];
    $phase = 0;
    foreach (array_slice($source, 1) as $t) {
        if ($t === 'البطاقات / items:') {
            if ($phase !== 0) $problems[] = 'unexpected items section';
            $phase = 1; continue;
        }
        if ($t === 'الفئات / targets:') {
            if ($phase !== 1) $problems[] = 'unexpected targets section';
            $phase = 2; continue;
        }
        if (preg_match('/^المفتاح\s+((?:I\d{2}:T\d{2})(?:\s+I\d{2}:T\d{2})*)\.(.*)$/u', $t, $m)) {
            if ($phase !== 2 || $key !== []) $problems[] = 'unexpected or duplicate matching key';
            foreach (preg_split('/\s+/u', $m[1]) as $p) {
                [$id, $target] = explode(':', $p, 2);
                if (isset($key[$id])) $problems[] = 'duplicate matching key ' . $id;
                $key[$id] = [$target];
            }
            $footer[] = $t; $phase = 3; continue;
        }
        if ($t === 'التغذية الراجعة:') {
            if ($phase !== 3) $problems[] = 'unexpected feedback section';
            $phase = 4; continue;
        }
        if ($phase === 1 || $phase === 2) {
            $pattern = $phase === 1 ? '/^(I\d{2})\s+(.+)$/u' : '/^(T\d{2})\s+(.+)$/u';
            if (!preg_match($pattern, $t, $m)) { $unparsed[] = $t; continue; }
            $bi = axSlashPair($m[2]);
            if ($bi === null || isset($items[$m[1]]) || isset($bank[$m[1]])) { $problems[] = 'invalid or duplicate matching row ' . $m[1]; continue; }
            if ($phase === 1) $items[$m[1]] = $bi; else $bank[$m[1]] = $bi;
            continue;
        }
        if ($phase === 4 && preg_match('/^(I\d{2})\s+(?:الصواب|صواب|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:\/E\d{2})*)\.$/u', $t, $m)) {
            $id = $m[1];
            if (isset($feedback[$id])) $problems[] = 'duplicate feedback ' . $id;
            $feedback[$id] = ['correct' => ['ar' => axStrip($m[2]), 'en' => axStrip($m[3])], 'incorrect' => ['ar' => axStrip($m[4]), 'en' => axStrip($m[5])]];
            $ev[$id] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", explode('/', $m[6]))));
            continue;
        }
        if ($phase === 4 && str_starts_with($t, 'مهمة مفتوحة:')) { $footer[] = $t; $phase = 5; continue; }
        if ($phase === 0) $pre[] = $t; else $unparsed[] = $t;
    }
    if (count($bank) < 2 || $items === [] || $pre === [] || $phase < 4) $problems[] = 'incomplete prose matching activity';
    foreach ($items as $id => $text) if (!isset($key[$id], $feedback[$id], $ev[$id]) || !isset($bank[$key[$id][0]])) $problems[] = 'incomplete matching item ' . $id;
    foreach (array_unique(array_merge(array_keys($key), array_keys($feedback))) as $id) if (!isset($items[$id])) $problems[] = 'unknown matching item ' . $id;
    $act['items'] = []; $act['categories'] = [];
    foreach ($items as $id => $text) $act['items'][] = ['id' => $id, 'text' => $text];
    foreach ($bank as $id => $text) $act['categories'][] = ['id' => $id, 'text' => $text];
    $instructions = implode("\n", $pre);
    $act['instructions'] = ['ar' => $instructions, 'en' => $instructions];
    $act['key'] = $key; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['completion'] = implode("\n", $footer); $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Explicit inline choice codes and source feedback, including untranslated numeric explanations. */
function axSpaceSimulationActivity(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!preg_match("/^({$L}-A\\d{2})\\s*\\|\\s*([^|]+?)\\s*\\|\\s*([^|]+)$/u", $source[0] ?? '', $h)) return null;
    // Do not steal pipe-separated layouts or infer a bank from unlabeled values.
    if (!array_filter($source, static fn(string $s): bool => preg_match('/^I\d{2}\s+[^|]+\s+O01\s+[^|]+\s+O02\s+[^|]+\.\s+key\s+O\d{2}[.:]/u', $s) === 1)) return null;
    $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'scenario', 'title' => ['ar' => axStrip($h[2]), 'en' => axStrip($h[3])]];
    $items = $keys = $feedback = $ev = $problems = $unparsed = $pre = [];
    $summary = null;
    foreach (array_slice($source, 1) as $t) {
        if (preg_match('/^(I\d{2})\s+(.+?)\s+(O01\s+[^|]+?)\.\s+key\s+(O\d{2})[.:]\s*(.+)$/u', $t, $m)) {
            $id = $m[1]; $prompt = axSlashPair($m[2]); $opts = []; $seen = [];
            if (isset($keys[$id]) || $summary !== null) $problems[] = 'duplicate or late simulation item ' . $id;
            foreach (preg_split('/\s+(?=O\d{2}\s)/u', $m[3]) as $part) {
                if (!preg_match('/^(O\d{2})\s+(.+)$/u', $part, $o)) { $problems[] = "{$id}: invalid option row"; continue; }
                $value = axStrip($o[2]);
                $bi = preg_match('/^\d+(?:[,.]\d+)*%?$/u', $value) ? ['ar' => $value, 'en' => $value] : axSlashPair($value);
                if ($bi === null || isset($seen[$o[1]])) { $problems[] = "{$id}: invalid or duplicate option"; continue; }
                $seen[$o[1]] = true; $opts[] = ['id' => $o[1], 'text' => $bi];
            }
            if ($prompt === null || count($opts) < 2 || !isset($seen[$m[4]])) $problems[] = "{$id}: incomplete simulation item";
            $items[] = ['id' => $id, 'text' => $prompt ?? ['ar' => '', 'en' => ''], 'options' => $opts];
            $keys[$id] = [$m[4]];
            // Keep explicitly cited evidence even when it occurs inside the explanation.
            $body = $m[5];
            preg_match_all('/(?<![A-Za-z0-9-])E\d{2}(?!\d)/u', $body, $refs);
            $ev[$id] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", $refs[0])));
            if ($ev[$id] === []) $problems[] = "{$id}: missing evidence";
            $body = preg_replace('/\s+E\d{2}(?:\/E\d{2})*\.$/u', '', $body);
            if (!preg_match('/^(.*?)\s+(?:الخطأ|خطأ):\s*(.*?)\s+Retry:\s*(.+)$/u', $body, $fb)) {
                $problems[] = "{$id}: unplaced feedback"; continue;
            }
            $good = preg_replace('/^(?:الصواب|صواب|صحيح)\s*:?\s*/u', '', $fb[1]);
            $parts = preg_split('/\s+Correct\s*:?\s+/u', $good, 2);
            $ar = axStrip($parts[0]); $en = axStrip($parts[1] ?? '');
            // A bare arithmetic expression is shared literally, not translated.
            if ($en === '' && preg_match('/^[\d,.+\-×÷\/=()\s]+[.]?$/u', $ar)) $en = $ar;
            if ($ar === '') $problems[] = "{$id}: missing correct feedback";
            $feedback[$id] = ['correct' => ['ar' => $ar, 'en' => $en],
                'incorrect' => ['ar' => axStrip($fb[2]), 'en' => axStrip($fb[3])]];
            continue;
        }
        if (preg_match('/^(?:المفتاح|مفتاح)\s+(O\d{2}(?:\/O\d{2})+)\./u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate simulation key';
            $summary = explode('/', $m[1]); $act['completion'] = $t; continue;
        }
        if (preg_match('/^I\d{2}\b/u', $t)) { $problems[] = 'unread simulation item'; $unparsed[] = $t; continue; }
        if ($items === []) $pre[] = $t; else $unparsed[] = $t;
    }
    if ($items === [] || $pre === []) $problems[] = 'incomplete simulation activity';
    if ($summary !== array_map(static fn(array $k): string => $k[0], array_values($keys))) $problems[] = 'aggregate simulation key disagrees with item keys';
    $instructions = implode("\n", $pre);
    $act['instructions'] = ['ar' => $instructions, 'en' => $instructions];
    $act['items'] = $items; $act['key'] = $keys; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Explicit timeline dates and classification choices remain separate per item. */
function axTimelineChoiceBanks(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!preg_match("/^({$L}-A\\d{2})\\s*\\|\\s*([^|]+?)\\s*\\|\\s*([^|]+)$/u", $source[0] ?? '', $h)) return null;
    if (!array_filter($source, static fn(string $s): bool => str_contains($s, '| timeline/classification |'))) return null;
    if (!array_filter($source, static fn(string $s): bool => str_starts_with($s, 'خيارات التواريخ T01 '))) return null;
    $act = ['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'scenario', 'title' => ['ar' => axStrip($h[2]), 'en' => axStrip($h[3])]];
    $banks = ['T' => [], 'F' => []];
    $items = $keys = $feedback = $ev = $problems = $unparsed = $pre = $footer = $cases = [];
    $summary = null;
    foreach (array_slice($source, 1) as $t) {
        if (preg_match('/^خيارات التواريخ\s+(T\d{2}\s+.+?)\.\s+فئات\s+(F\d{2}\s+.+)\.$/u', $t, $m)) {
            if ($items !== [] || $banks['T'] !== [] || $banks['F'] !== []) $problems[] = 'duplicate or late timeline banks';
            foreach (['T' => $m[1], 'F' => $m[2]] as $prefix => $bank) {
                foreach (preg_split('/\s*،\s*(?=[TF]\d{2}\s)/u', $bank) as $row) {
                    if (!preg_match('/^([TF]\d{2})\s+([^\/]+)\/([^\/]+)$/u', $row, $r) || $r[1][0] !== $prefix || isset($banks[$prefix][$r[1]])) { $problems[] = 'invalid timeline option'; continue; }
                    $banks[$prefix][$r[1]] = ['id' => $r[1], 'text' => ['ar' => axStrip($r[2]), 'en' => axStrip($r[3])]];
                }
            }
            continue;
        }
        if ($items === [] && preg_match('/^(C\d{2}):\s+.+$/u', $t, $m)) {
            if (isset($cases[$m[1]])) $problems[] = 'duplicate timeline case ' . $m[1];
            $cases[$m[1]] = true; $pre[] = $t; continue;
        }
        if (preg_match('/^(I\d{2})\s+(C\d{2}):\s*(.+?؟)\s+(.+?\?)\s+([TF]\d{2})\.\s*(?:الصواب|صواب|صحيح):\s*(.+?)\s+Correct:\s*(.+?)\s+(?:الخطأ|خطأ):\s*(.+?)\s+Retry:\s*(.+?)\s+(E\d{2}(?:\/E\d{2})*)\.$/u', $t, $m)) {
            $id = $m[1]; $target = $m[5]; $bank = $banks[$target[0]];
            if (isset($keys[$id]) || $summary !== null) $problems[] = 'duplicate or late timeline item ' . $id;
            if (!isset($cases[$m[2]]) || !isset($bank[$target]) || count($bank) < 2) $problems[] = 'incomplete timeline item ' . $id;
            $items[] = ['id' => $id, 'text' => ['ar' => $m[2] . ': ' . axStrip($m[3]), 'en' => $m[2] . ': ' . axStrip($m[4])], 'options' => array_values($bank)];
            $keys[$id] = [$target];
            $feedback[$id] = ['correct' => ['ar' => axStrip($m[6]), 'en' => axStrip($m[7])], 'incorrect' => ['ar' => axStrip($m[8]), 'en' => axStrip($m[9])]];
            $ev[$id] = array_values(array_unique(array_map(static fn(string $e): string => "{$lessonId}-{$e}", explode('/', $m[10]))));
            continue;
        }
        if (preg_match('/^مفتاح ثابت\s+((?:I\d{2}:[TF]\d{2})(?:\s+I\d{2}:[TF]\d{2})*)[؛.](.*)$/u', $t, $m)) {
            if ($summary !== null) $problems[] = 'duplicate aggregate timeline key';
            $summary = [];
            foreach (preg_split('/\s+/u', $m[1]) as $p) {
                [$id, $target] = explode(':', $p, 2);
                if (isset($summary[$id])) $problems[] = 'duplicate aggregate timeline item ' . $id;
                $summary[$id] = [$target];
            }
            $footer[] = $t; continue;
        }
        if ($summary !== null && str_starts_with($t, 'مهمة مفتوحة:')) { $footer[] = $t; continue; }
        if (preg_match('/^[ICTF]\d{2}\b/u', $t)) { $problems[] = 'unread timeline row'; $unparsed[] = $t; continue; }
        if ($items === []) $pre[] = $t; else $unparsed[] = $t;
    }
    if ($items === [] || $pre === [] || $cases === [] || count($banks['T']) < 2 || count($banks['F']) < 2) $problems[] = 'incomplete timeline activity';
    if ($summary !== $keys) $problems[] = 'aggregate timeline key disagrees with item keys';
    $instructions = implode("\n", $pre);
    $act['instructions'] = ['ar' => $instructions, 'en' => $instructions];
    $act['items'] = $items; $act['key'] = $keys; $act['feedback'] = $feedback; $act['itemEvidence'] = $ev; $act['completion'] = implode("\n", $footer); $act['sourceText'] = $source;
    return [$act, $unparsed, $problems];
}

/** Explicitly keyed fictional ethics cases, with the open model kept ungraded. */
function axEthicsLetterCases(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!preg_match("/^({$L}-A\\d{2})\\s*\\|\\s*(.+?)\\s*\\/\\s*(Fictional case analysis|Comparing fictional spending decisions)\\s*\\|.*$/u", $source[0] ?? '', $h)) return null;
    $items = $keys = $feedback = $ev = $pre = $footer = $problems = $unparsed = [];
    $current = $summary = null; $openSeen = false;
    $pair = static function(string $t): ?array {
        $p = array_map('axStrip', explode(' / ', $t, 2));
        return count($p) === 2 && $p[0] !== '' && $p[1] !== '' ? ['ar' => $p[0], 'en' => $p[1]] : null;
    };
    foreach (array_slice($source, 1) as $t) {
        $plain = preg_match('/^I(\d{2})\s+(?!\|)(.+)$/u', $t, $m);
        if ($plain && str_contains($t, 'غير محسوب')) {
            if ($current !== null || $openSeen || !$items || $summary !== null) $problems[] = 'unexpected open case';
            $openSeen = true; $footer[] = $t; continue;
        }
        $labelled = !$plain && preg_match('/^(I\d{2})\s*\|\s*(.+?)\s*\|\s*(.+)$/u', $t, $m2);
        if ($plain || $labelled) {
            $id = $plain ? 'I' . $m[1] : $m2[1];
            $prompt = $pair($plain ? $m[2] : $m2[3]);
            if ($labelled) {
                $label = $pair($m2[2]);
                $prompt = $label && $prompt ? ['ar' => $label['ar'] . ' | ' . $prompt['ar'], 'en' => $label['en'] . ' | ' . $prompt['en']] : null;
            }
            if ($current !== null || isset($keys[$id]) || $openSeen || $summary !== null || $prompt === null) $problems[] = 'invalid case ' . $id;
            $current = ['id' => $id, 'text' => $prompt ?? ['ar' => '', 'en' => ''], 'options' => []]; continue;
        }
        if ($current !== null && preg_match('/^([A-Z])\s+(.+)$/u', $t, $o)) {
            $bi = $pair($o[2]);
            if ($bi === null || in_array($o[1], array_column($current['options'], 'id'), true)) $problems[] = 'invalid case option';
            else $current['options'][] = ['id' => $o[1], 'text' => $bi];
            continue;
        }
        if ($current !== null && preg_match('/^key\s+([A-Z])\s*(?:\|\s*)?(E\d{2}(?:\/E\d{2})*)\.\s*صحيح:\s*(.+)$/u', $t, $k)) {
            $id = $current['id'];
            if (count($current['options']) < 2 || !in_array($k[1], array_column($current['options'], 'id'), true)) $problems[] = 'invalid case key ' . $id;
            $body = $k[3];
            if (preg_match('/^(.+?)\s+Correct:\s*(.+?)\s+خطأ:\s*(.+?)\s+Incorrect:\s*(.+)$/u', $body, $fb)) {
                [, $ga, $ge, $ba, $be] = $fb;
            } elseif (preg_match('/^(.+?)؛\s*خطأ:\s*(.+?)\s+Correct:\s*(.+?)[;؛]\s*incorrect:\s*(.+)$/u', $body, $fb)) {
                [, $ga, $ba, $ge, $be] = $fb;
            } else {
                $problems[] = 'invalid case feedback ' . $id; $fb = null;
            }
            if ($fb !== null) $feedback[$id] = ['correct' => ['ar' => axStrip($ga), 'en' => axStrip($ge)], 'incorrect' => ['ar' => axStrip($ba), 'en' => axStrip($be)]];
            $keys[$id] = [$k[1]];
            $ev[$id] = array_map(static fn(string $e): string => $lessonId . '-' . $e, explode('/', $k[2]));
            $items[] = $current; $current = null; continue;
        }
        if (preg_match('/I01[–-](?:I)?05\s+مفاتيح(?: ثابتة)?\s+([A-Z](?:\/[A-Z])+)/u', $t, $s) && (str_starts_with($t, 'completion formative') || str_starts_with($t, 'تلميح:'))) {
            if ($summary !== null || $current !== null) $problems[] = 'duplicate or premature case summary';
            $summary = explode('/', $s[1]); $footer[] = $t; continue;
        }
        if (!$items && $current === null && !preg_match('/^I\d{2}\b/u', $t)) $pre[] = $t;
        else { $unparsed[] = $t; $problems[] = 'unplaced case line'; }
    }
    if ($current !== null || !$pre || !$openSeen || count($items) !== 5 || $summary !== array_map(static fn(array $v): string => $v[0], array_values($keys))) $problems[] = 'incomplete or inconsistent case sequence';
    $instructions = implode("\n", $pre);
    return [['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'scenario', 'title' => ['ar' => axStrip($h[2]), 'en' => $h[3]], 'instructions' => ['ar' => $instructions, 'en' => $instructions], 'items' => $items, 'key' => $keys, 'feedback' => $feedback, 'itemEvidence' => $ev, 'completion' => implode("\n", $footer), 'sourceText' => $source], $unparsed, $problems];
}

/** Shared category bank, separate keys and the explicit ungraded model. */
function axSeparatedClassification(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!preg_match("/^({$L}-A\\d{2})\\s*\\|\\s*(.+?)\\s*\\/\\s*(Social competition classification)\\s*\\|.*$/u", $source[0] ?? '', $h)) return null;
    $cats = $items = $keys = $feedback = $ev = $pre = $footer = $unparsed = $problems = [];
    $current = $summary = null; $openSeen = false;
    $pair = static function(string $t): ?array {
        $p = array_map('axStrip', explode(' / ', $t, 2));
        return count($p) === 2 && $p[0] !== '' && $p[1] !== '' ? ['ar' => $p[0], 'en' => $p[1]] : null;
    };
    foreach (array_slice($source, 1) as $t) {
        if (preg_match('/^(F\d{2})\s+(.+)$/u', $t, $c)) {
            $bi = $pair($c[2]);
            if ($items || $current !== null || isset($cats[$c[1]]) || $bi === null) $problems[] = 'invalid or late category ' . $c[1];
            else $cats[$c[1]] = $bi;
            continue;
        }
        $i = preg_match('/^(I\d{2})\s+(.+)$/u', $t, $m);
        if ($i && str_contains($t, 'غير محسوب')) {
            if ($current !== null || $openSeen || !$items || $summary !== null) $problems[] = 'unexpected open classification model';
            $openSeen = true; $footer[] = $t; continue;
        }
        if ($i) {
            $bi = $pair($m[2]);
            if ($current !== null || isset($items[$m[1]]) || $openSeen || $summary !== null || $bi === null) $problems[] = 'invalid classification item ' . $m[1];
            $current = [$m[1], $bi]; continue;
        }
        if ($current !== null && preg_match('/^key\s+(F\d{2})\s*\|\s*(E\d{2}(?:\/E\d{2})*)\.\s*صحيح:\s*(.+?)\s+Correct:\s*(.+?)\s+خطأ:\s*(.+?)\s+Incorrect:\s*(.+)$/u', $t, $k)) {
            [$id, $bi] = $current;
            if (!isset($cats[$k[1]])) $problems[] = 'unknown classification category ' . $k[1];
            $items[$id] = $bi ?? ['ar' => '', 'en' => '']; $keys[$id] = [$k[1]];
            $ev[$id] = array_map(static fn(string $e): string => $lessonId . '-' . $e, explode('/', $k[2]));
            $feedback[$id] = ['correct' => ['ar' => axStrip($k[3]), 'en' => axStrip($k[4])], 'incorrect' => ['ar' => axStrip($k[5]), 'en' => axStrip($k[6])]];
            $current = null; continue;
        }
        if (str_starts_with($t, 'التغذية الراجعة والتلميح:') && preg_match('/completion formative؛\s*keys\s+(F\d{2}(?:\/F\d{2})+)/u', $t, $s)) {
            if ($summary !== null || $current !== null || !$openSeen) $problems[] = 'unexpected classification summary';
            $summary = explode('/', $s[1]); $footer[] = $t; continue;
        }
        if (!$cats && !$items && $current === null && !preg_match('/^[IF]\d{2}\b/u', $t)) $pre[] = $t;
        else { $unparsed[] = $t; $problems[] = 'unplaced classification line'; }
    }
    if (count($cats) < 2 || !$items || !$pre || !$openSeen || $current !== null || $summary !== array_map(static fn(array $v): string => $v[0], array_values($keys))) $problems[] = 'incomplete or inconsistent classification sequence';
    $instructions = implode("\n", $pre);
    $rows = static function(array $map): array {
        $out = []; foreach ($map as $id => $text) $out[] = ['id' => $id, 'text' => $text]; return $out;
    };
    return [['id' => $h[1], 'lessonId' => $lessonId, 'type' => 'classification', 'title' => ['ar' => axStrip($h[2]), 'en' => $h[3]], 'instructions' => ['ar' => $instructions, 'en' => $instructions], 'categories' => $rows($cats), 'items' => $rows($items), 'key' => $keys, 'feedback' => $feedback, 'itemEvidence' => $ev, 'completion' => implode("\n", $footer), 'sourceText' => $source], $unparsed, $problems];
}

function academyParseActivity(array $lines, string $lessonId): array
{
    $separated = axSeparatedClassification($lines, $lessonId);
    if ($separated !== null) return $separated;
    $ethicsCases = axEthicsLetterCases($lines, $lessonId);
    if ($ethicsCases !== null) return $ethicsCases;
    $timelineBanks = axTimelineChoiceBanks($lines, $lessonId);
    if ($timelineBanks !== null) return $timelineBanks;
    $spaceSimulation = axSpaceSimulationActivity($lines, $lessonId);
    if ($spaceSimulation !== null) return $spaceSimulation;
    $proseMatching = axProseMatchingActivity($lines, $lessonId);
    if ($proseMatching !== null) return $proseMatching;
    $sharedCases = axSharedProseCaseOptions($lines, $lessonId);
    if ($sharedCases !== null) return $sharedCases;
    $inlineComparison = axInlineKeyComparison($lines, $lessonId);
    if ($inlineComparison !== null) return $inlineComparison;
    $pipeSimulation = axPipeSimulationActivity($lines, $lessonId);
    if ($pipeSimulation !== null) return $pipeSimulation;
    $proseCategory = axProseCategoryActivity($lines, $lessonId);
    if ($proseCategory !== null) return $proseCategory;
    $plainCategory = axPlainCategoryActivity($lines, $lessonId);
    if ($plainCategory !== null) return $plainCategory;
    $audio = axAudioTextMatching($lines, $lessonId);
    if ($audio !== null) return $audio;
    $compactFasting = axCompactFastingActivity($lines, $lessonId);
    if ($compactFasting !== null) return $compactFasting;
    $sharedCase = axSharedCaseBank($lines, $lessonId);
    if ($sharedCase !== null) return $sharedCase;
    $matched = axKeyedMatching($lines, $lessonId);
    if ($matched !== null) return $matched;
    $plan = axPrivatePlan($lines, $lessonId);
    if ($plan !== null) return $plan;
    $case = axCaseDecisionActivity($lines, $lessonId);
    if ($case !== null) return $case;
    $scenario = axScenarioClassification($lines, $lessonId);
    if ($scenario !== null) return $scenario;
    $shared = axSharedCategoryActivity($lines, $lessonId);
    if ($shared !== null) return $shared;
    $compact = axCompactMatching($lines, $lessonId);
    if ($compact !== null) return $compact;
    $open = axOpenTask($lines, $lessonId);
    if ($open !== null) return $open;
    $L = axQ($lessonId);
    $act = null;
    $unparsed = $problems = $items = $instructions = $completion = [];
    $cats = $key = $fb = $ev = $catHints = [];
    $curItem = null;
    $section = '';
    $delivery = $strings = $fullKey = $pre = [];
    foreach ($lines as [$style, $text]) {
        $text = axStrip($text);
        if ($text === '') continue;
        $m = axM("/^({$L}-A\\d{2})\\b(.*)$/", $text);
        if ($act === null && $m === null) {
            $pre[] = $text;
            continue;
        }
        if ($m !== null && $act === null) {
            $act = ['id' => $m[1], 'lessonId' => $lessonId, 'objective' => null];
            $labels = array_values(array_filter(array_map('axStrip', explode('•', $m[2])), static fn(string $x): bool => $x !== ''));
            foreach ($labels as $label) {
                $low = mb_strtolower($label);
                if (!isset($act['type'])) {
                    foreach (ACADEMY_X_ACTIVITY_TYPES as [$kw, $canon]) {
                        if (str_contains($low, $kw)) {
                            $act['type'] = $canon;
                            $act['typeLabel'] = axBi(preg_replace('/ \/ /u', ' | ', $label, 1));
                            break;
                        }
                    }
                }
                if (($ob = axM('/^(?:هدف التدريب|الهدف|هدف)\s*:\s*(.*)$/', $label)) !== null) {
                    $act['objective'] = axBi($ob[1]);
                } elseif (preg_match('/^(?:O|OBJ)\d+(?:\s*[\/،,]\s*(?:O|OBJ)\d+)*$/u', $label) === 1) {
                    preg_match_all('/(?:OBJ|O)\d+/u', $label, $o);
                    $act['objectives'] = $o[0];
                } elseif (preg_match('/\d+\s*(?:دقائق|دقيقة|minutes?)|دقيقتان|minutes/u', $label) === 1) {
                    $act['duration'] = $label;
                }
            }
            continue;
        }
        if ($act === null) continue;
        if (str_starts_with($style, 'HEADING')) {
            if (preg_match('/مفتاح|Key|key/u', $text) === 1) $section = 'key';
            elseif (preg_match('/فئات|Categories|الأفرع|أفرع|Branch/u', $text) === 1) $section = 'cats';
            elseif (preg_match('/^(?:الإتمام|Completion)/u', $text) === 1) $section = 'completion';
            elseif (preg_match('/التشغيل|Delivery/u', $text) === 1) $section = 'delivery';
            else $section = 'body';
            continue;
        }
        if ($section === 'completion') {
            $completion[] = $text;
            continue;
        }
        if ($section === 'delivery') {
            if (preg_match('/(?:المفتاح الكامل|Full key)\s*:?\s*((?:[A-Z]\d+\s*=\s*[A-Z]+\d*\s*[،,]?\s*)+)/u', $text, $fk) === 1) {
                preg_match_all('/([A-Z]\d+)\s*=\s*([A-Z]+\d*)/u', $fk[1], $pairs, PREG_SET_ORDER);
                foreach ($pairs as $pr) $fullKey[$pr[1]][] = $pr[2];
            }
            if (preg_match_all('/(زر التحقق|زر الإعادة|رسالة الإتمام)\s*:\s*(.*?)(?=\s*(?:زر التحقق|زر الإعادة|رسالة الإتمام)\s*:|$)/u', $text, $sm, PREG_SET_ORDER) > 0) {
                $names = ['زر التحقق' => 'check', 'زر الإعادة' => 'retry', 'رسالة الإتمام' => 'complete'];
                foreach ($sm as $x) $strings[$names[$x[1]]] = axLocal(axStrip($x[2]));
                continue;
            }
            $delivery[] = $text;
            continue;
        }
        if ($act['objective'] === null && $items === []) {
            $ob = axM('/^(?:الهدف|هدف)\s*:\s*(.*)$/', $text);
            if ($ob !== null) {
                $act['objective'] = axBi($ob[1]);
                $act['objective']['en'] = preg_replace('/^Objective\s*:\s*/u', '', $act['objective']['en']);
                continue;
            }
        }
        if (preg_match('/completion_mode:\s*(\w+)/u', $text, $mode) === 1 && !isset($act['type']) && isset(ACADEMY_X_MODE_TYPES[$mode[1]])) {
            $act['type'] = ACADEMY_X_MODE_TYPES[$mode[1]];
        }
        if (preg_match('/^(?:الإتمام|يكتمل|الخريطة)/u', $text) === 1 || str_contains($text, 'completion_mode')) {
            $completion[] = $text;
            continue;
        }
        if (($src = axM('/^(?:الأدلة\s*\|\s*Sources|Sources)\s*:\s*(.*)$/', $text)) !== null) {
            $clean = preg_replace('/' . $L . '-E/u', 'E', $src[1]);
            preg_match_all('/E?(\d{2})/u', (string) $clean, $n);
            $act['evidence'] = array_map(static fn(string $x): string => "{$lessonId}-E{$x}", $n[1]);
            continue;
        }
        if (($fk = axM('/^المفتاح\s*\|\s*Key:\s*(.*)$/', $text)) !== null) {
            foreach (preg_split('/[،,]\s*/u', rtrim($fk[1], '.')) as $pair) {
                if (($a = axM('/^([A-Z]+\d*)\s*→\s*([A-Z]+\d*)$/', axStrip($pair))) !== null) $key[$a[1]][] = $a[2];
                elseif (axStrip($pair) !== '') $unparsed[] = $text;
            }
            continue;
        }
        if (($ik = axM('/^(I\d{2})\s*→\s*([A-Z][A-Z0-9_]*)\s*\|\s*(E\d{2}(?:\/E\d{2})*)\s*$/', $text)) !== null) {
            $key[$ik[1]][] = $ik[2];
            $ev[$ik[1]] = array_map(static fn(string $e): string => "{$lessonId}-{$e}", explode('/', $ik[3]));
            $curItem = $ik[1];
            continue;
        }
        if (($ak = axM('/^([A-Z]\d+)=([A-Z])[،,]\s*([A-Z0-9\/]+)\.\s*(.*)$/', $text)) !== null) {
            $key[$ak[1]][] = $ak[2];
            preg_match_all('/E\d{2}/u', $ak[3], $e);
            $ev[$ak[1]] = array_map(static fn(string $x): string => "{$lessonId}-{$x}", $e[0]);
            [$ar, $en] = axSplitMixed($ak[4]);
            $a1 = $ar;
            $a2 = '';
            if (($p = strpos($ar, 'عند الخطأ:')) !== false) { $a1 = substr($ar, 0, $p); $a2 = substr($ar, $p + strlen('عند الخطأ:')); }
            $e1 = $en;
            $e2 = '';
            if (($p = strpos($en, 'Recheck')) !== false) { $e1 = substr($en, 0, $p); $e2 = substr($en, $p + strlen('Recheck')); }
            $fb[$ak[1]] = [
                'correct' => ['ar' => preg_replace('/^صواب:\s*/u', '', axStrip($a1)), 'en' => preg_replace('/^Correct:\s*/u', '', axStrip($e1))],
                'incorrect' => ['ar' => axStrip($a2), 'en' => $e2 !== '' ? preg_replace('/^[^:]*:\s*/u', '', axStrip('Recheck' . $e2)) : ''],
            ];
            continue;
        }
        if (($ff = axM('/^إذا (أصاب|أخطأ) ([A-Z]+\d*):\s*(.*)$/', $text)) !== null) {
            $fb[$ff[2]][$ff[1] === 'أصاب' ? 'correct' : 'incorrect'] = axBi($ff[3]);
            continue;
        }
        if (($kp = axM('/^([A-Z]\d+)\s*→\s*([A-Z]+\d*)\.\s+((?:صحيح|صواب)\s*:.*)$/', $text)) !== null) {
            $key[$kp[1]][] = $kp[2];
            $curItem = $kp[1];
            $rest = $kp[3];
            if (preg_match("/\\s*•\\s*((?:{$L}-)?E\\d{2}(?:\\s*[،,]\\s*(?:{$L}-)?E\\d{2})*)\\.?\\s*$/u", $rest, $tail, PREG_OFFSET_CAPTURE) === 1) {
                preg_match_all('/E(\d{2})/u', $tail[1][0], $en);
                $ev[$curItem] = array_map(static fn(string $n): string => "{$lessonId}-E{$n}", $en[1]);
                $rest = substr($rest, 0, $tail[0][1]);
            }
            [$right, $wrong] = array_pad(preg_split('/\s+(?=عند الخطأ\s*:)/u', $rest, 2), 2, '');
            $pair = static function (string $s, string $enLabel): array {
                $parts = preg_split('/\s+\/\s+(?=' . $enLabel . '\s*:)/u', $s, 2);
                return count($parts) === 2 ? ['ar' => axStrip($parts[0]), 'en' => axStrip($parts[1])] : axBi($s);
            };
            $fb[$curItem]['correct'] = axStripLabels($pair($right, 'Correct'));
            if ($wrong !== '') $fb[$curItem]['incorrect'] = axStripLabels($pair($wrong, '(?:Try again|Recheck|Locate)'));
            continue;
        }
        if (($kf = axM('/^([A-Z]\d+)\s*→\s*([A-Z]+\d*)\s*•\s*((?:صواب|Correct)\s*:.*)$/', $text)) !== null) {
            $key[$kf[1]][] = $kf[2];
            $curItem = $kf[1];
            $fb[$curItem]['correct'] = axStripLabels(axBi($kf[3]));
            continue;
        }
        if ($curItem !== null && $curItem !== '' && $section === 'key' && preg_match('/^(?:صواب|عند الخطأ):/u', $text) === 1) {
            $side = str_starts_with($text, 'صواب:') ? 'correct' : 'incorrect';
            if (preg_match("/\\s*•\\s*((?:{$L}-)?E\\d{2}(?:\\s*[،,]\\s*(?:{$L}-)?E\\d{2})*)\\.?\\s*$/u", $text, $tail, PREG_OFFSET_CAPTURE) === 1) {
                preg_match_all('/E(\d{2})/u', $tail[1][0], $en);
                $ev[$curItem] = array_map(static fn(string $n): string => "{$lessonId}-E{$n}", $en[1]);
                $text = substr($text, 0, $tail[0][1]);
            }
            $fb[$curItem][$side] = axStripLabels(axBi(preg_replace('/^عند الخطأ:\s*/u', 'عند الخطأ: ', $text, 1)));
            continue;
        }
        if (($ck = axM('/^([A-Z])\s+—\s+(.*)$/', $text)) !== null) {
            $cats[$ck[1]] = axBi($ck[2]);
            continue;
        }
        if (preg_match('/\b[A-Z]{3,}\s+—\s+/u', $text) === 1 && $section !== 'key') {
            preg_match_all('/([A-Z]{3,})\s+—\s+(.*?)(?=\s+[A-Z]{3,}\s+—\s+|$)/u', $text, $cs, PREG_SET_ORDER);
            foreach ($cs as $c) $cats[$c[1]] = axBi(axStrip($c[2]));
            continue;
        }
        if (($ib = axM("/^{$L}-A\\d{2}-(I\\d{2})$/", $text)) !== null) {
            $curItem = $ib[1];
            $items[] = ['id' => $curItem, '_lines' => []];
            continue;
        }
        if (($cb = axM('/^([A-Z]{1,2}\d+)\s+(?![•→=])(.+)$/', $text)) !== null && in_array($section, ['cats', 'body'], true) && preg_match('/^[A-Z]{1,2}\d+\s*•/u', $text) !== 1) {
            if ($section === 'cats') {
                $bits = preg_split('/\s+•\s+/u', $cb[2], 2);
                $cats[$cb[1]] = axBi($bits[0]);
                if (isset($bits[1])) $catHints[$cb[1]] = axBi($bits[1]);
            } else {
                $items[] = ['id' => $cb[1], 'text' => axBi($cb[2]), '_lines' => []];
                $curItem = $cb[1];
            }
            continue;
        }
        if (($it = axM('/^([A-Z]{1,2}\d+)\s*•\s*(.*)$/', $text)) !== null && $section === 'cats') {
            $cats[$it[1]] = axBi($it[2]);
            continue;
        }
        if ($it !== null) {
            $items[] = ['id' => $it[1], 'text' => axBi($it[2]), '_lines' => []];
            $curItem = $it[1];
            continue;
        }
        $last = $items === [] ? null : count($items) - 1;
        if ($last !== null && empty($items[$last]['text']) && $section !== 'key' && preg_match('/^I\d{2}$/u', $items[$last]['id']) === 1) {
            $items[$last]['_lines'][] = $text;
            continue;
        }
        if (in_array($section, ['', 'body'], true) && $items === [] && $key === []) {
            $instructions[] = $text;
            continue;
        }
        $unparsed[] = $text;
    }
    if ($act === null) return [null, [], ["no activity header {$lessonId}-A## found"]];
    if ($act['objective'] === null) unset($act['objective']);
    if ($pre !== []) $act['title'] = count($pre) === 1 ? axBi($pre[0]) : ['ar' => $pre[0], 'en' => $pre[1]];
    foreach ($items as &$i) {
        $raw = $i['_lines'];
        unset($i['_lines']);
        if ($raw !== [] && !array_key_exists('text', $i)) {
            $ar = implode(' ', array_filter($raw, static fn(string $l): bool => preg_match('/[\x{0600}-\x{06FF}]/u', $l) === 1));
            $en = implode(' ', array_filter($raw, static fn(string $l): bool => preg_match('/[\x{0600}-\x{06FF}]/u', $l) !== 1));
            $i['text'] = ['ar' => $ar, 'en' => $en];
        }
    }
    unset($i);
    if (!isset($act['type'])) {
        $act['type'] = 'unknown';
        $problems[] = "{$act['id']}: activity type not recognised";
    }
    $hasBar = false;
    foreach ($instructions as $l) if (str_contains($l, ' | ')) $hasBar = true;
    if (count($instructions) > 1 && !$hasBar) {
        $isAr = static fn(string $l): bool => preg_match('/[\x{0600}-\x{06FF}]/u', $l) === 1;
        $act['instructions'] = ['ar' => implode(' ', array_values(array_filter($instructions, $isAr))),
            'en' => implode(' ', array_values(array_filter($instructions, static fn(string $l): bool => !$isAr($l))))];
    } else {
        $act['instructions'] = $instructions !== [] ? axBi(implode(' ', $instructions)) : ['ar' => '', 'en' => ''];
    }
    $act['items'] = $items;
    if ($cats !== []) {
        $act['categories'] = [];
        foreach ($cats as $k => $v) $act['categories'][] = ['id' => (string) $k, 'text' => $v] + (isset($catHints[$k]) ? ['hint' => $catHints[$k]] : []);
    }
    $act['key'] = $key;
    foreach ($ev as $k => $v) $act['itemEvidence'][$k] = $v;
    if ($fb !== []) {
        $act['feedback'] = [];
        foreach ($fb as $k => $v) foreach ($v as $s => $t) $act['feedback'][$k][$s] = axStripLabels($t);
    }
    if ($completion !== []) $act['completion'] = implode(' ', $completion);
    if ($delivery !== []) $act['delivery'] = $delivery;
    if ($strings !== []) $act['strings'] = $strings;
    if ($fullKey !== []) {
        $a = $fullKey; $b = $key; ksort($a); ksort($b);
        if ($key !== [] && $a !== $b) $problems[] = "{$act['id']}: the full key line does not agree with the per-item key";
        elseif ($key === []) { $key = $fullKey; $act['key'] = $key; }
    }
    if ($act['type'] === 'reflection') $act['private'] = true; // learners' reflections stay on their device
    $ids = array_column($items, 'id');
    foreach ($key as $k => $targets) {
        if (!in_array((string) $k, $ids, true)) $problems[] = "{$act['id']}: key names {$k}, which is not an item";
        foreach ($targets as $t) {
            if ($cats !== [] && !array_key_exists($t, $cats) && !in_array($t, $ids, true)) $problems[] = "{$act['id']}: key {$k} -> {$t} is not a category or item";
            elseif ($cats === [] && !in_array($t, $ids, true)) $problems[] = "{$act['id']}: key {$k} -> {$t} is not an item";
        }
    }
    $seen = array_merge(...array_values($key ?: [[]]));
    foreach ($ids as $i) {
        if (!array_key_exists($i, $key) && !in_array($i, $seen, true) && $key !== []) $problems[] = "{$act['id']}: item {$i} has no key entry";
    }
    if ($items === []) $problems[] = "{$act['id']}: no items read";
    if ($key === []) $problems[] = "{$act['id']}: no answer key read";
    return [$act, $unparsed, $problems];
}

// ---------- evidence and sources ----------

function axUrls(string $text): array
{
    preg_match_all('/https?:\/\/[^\s<>«»"]+/u', $text, $m);
    return array_map(static fn(string $u): string => rtrim($u, ".،,;)\\"), $m[0]);
}

/** @return array{0:array,1:list<string>,2:list<string>} [evidence, unparsed, problems] */
/** Explicit short-id = full-id evidence register used by plain lesson documents. */
function axAssignedEvidence(array $lines, string $lessonId): ?array
{
    $detected = false;
    foreach ($lines as [, $raw]) if (preg_match('/^E\d{2}\s*=\s*(?:FND|INT|ADV)-[A-Z]+-\d{2}-E\d{2}\b/u', axStrip($raw))) { $detected = true; break; }
    if (!$detected) return null;
    $entries = $notes = $problems = $seen = [];
    $cur = null;
    foreach ($lines as [$style, $raw]) {
        $t = axStrip($raw);
        if ($t === '' || $style === 'TITLE') continue;
        if (($m = axM('/^(E\d{2})\s*=\s*((?:FND|INT|ADV)-[A-Z]+-\d{2}-E\d{2})\s*\|\s*(.+)$/', $t)) !== null) {
            $cur = null;
            $id = "{$lessonId}-{$m[1]}";
            if ($id !== $m[2] || isset($seen[$id])) {
                $problems[] = "{$id}: mismatched or duplicate assigned evidence id";
                $notes[] = $t; continue;
            }
            $seen[$id] = true;
            $parts = explode(' | ', $t, 3);
            if (count($parts) !== 3 || axStrip($parts[2]) === '') {
                $problems[] = "{$id}: assigned entry has no source text"; $notes[] = $t; continue;
            }
            $entries[] = ['id' => $id, 'title' => ['ar' => axStrip($parts[1]), 'en' => ''],
                'parts' => [['label' => $parts[0] . ' | ' . $parts[1], 'text' => [$parts[2]]]]];
            $cur = count($entries) - 1;
            continue;
        }
        if (preg_match('/^E\d{2}\s*=/u', $t)) { $problems[] = 'malformed assigned evidence header'; $cur = null; }
        if (preg_match('/^(?:المقارنة الفقهية|القراءات الموجهة|قراءتان موجهتان|الحالات|حالات افتراضية|خريطة التوثيق|التحقق والحقوق|سجل المصادر)/u', $t)) $cur = null;
        if ($cur !== null) $entries[$cur]['parts'][0]['text'][] = $t;
        else $notes[] = $t;
    }
    foreach ($entries as &$e) {
        $blob = $e['parts'][0]['label'] . ' ' . implode(' ', $e['parts'][0]['text']);
        $e['urls'] = axUrls($blob);
        preg_match_all('/(?<![A-Za-z0-9-])SRC-[A-Za-z0-9-]+/u', $blob, $codes);
        $e['sourceCodes'] = array_values(array_unique($codes[0])); sort($e['sourceCodes']);
        preg_match_all('/﴿[^﴾]*﴾|«[^»]*»/u', $blob, $q); $e['quotes'] = $q[0];
    }
    unset($e);
    return [['entries' => $entries, 'register' => [], 'studies' => [], 'crossReferences' => [], 'notes' => $notes], [], $problems];
}

/** One-paragraph evidence: explicit E## and source code before colon/dash.
 * Preserve original source text and supplementary notes; never infer a missing ID. */
function axSourcePrefixedEvidence(array $lines, string $lessonId): ?array
{
    // `E01/SRC01: …`, `E01 SRC-x — …`, `<lesson>-E01 / SRC-x — …`; a full id may follow a short lead-in
    // (`استكمال المقابلة • 4 ديسمبر • <lesson>-E05 / SRC-x. …`).
    $L = axQ($lessonId);
    $pattern = "/^(?:(?:[^•\\n]{1,40}•\\s*){1,2}{$L}-|(?:{$L}-)?)(E\\d{2})(?:\\s*\\/\\s*(SRC\\d{2})(?:\\s*\\([^)]{1,40}\\))?\\s*:|\\s+(SRC-[A-Za-z0-9–-]+(?:\\/(?:SRC-)?[A-Za-z0-9–-]+)*)\\s+—|\\s*\\/\\s*(SRC-[A-Za-z0-9–-]*[A-Za-z0-9])\\s*[—.:])\\s*(.*)$/u";
    $detected = false;
    foreach ($lines as [, $raw]) if (preg_match($pattern, axStrip($raw))) { $detected = true; break; }
    if (!$detected) return null;
    $entries = $notes = $problems = $seen = [];
    $last = null;
    foreach ($lines as [, $raw]) {
        $t = axStrip($raw);
        if ($t === '') continue;
        if (!preg_match($pattern, $t, $m)) {
            if ($last !== null && preg_match('~^https?://[^\s<>«»"]+$~u', trim($t, '<>')) === 1) {
                // A link on its own line right after an entry belongs to it.
                $entries[$last]['parts'][0]['text'][] = $t;
                $entries[$last]['urls'] = array_merge($entries[$last]['urls'], axUrls($t));
                continue;
            }
            $last = null;
            if (preg_match("/^(?:{$L}-)?E\\d{2}(?:\\s+SRC|\\s*\\/\\s*SRC|\\s*[:•|—])/u", $t)) $problems[] = 'unsupported evidence entry in source-prefixed register: ' . mb_substr($t, 0, 60);
            $notes[] = $t;
            continue;
        }
        $id = "{$lessonId}-{$m[1]}"; $code = ($m[2] ?? '') !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : $m[4]);
        $body = axStrip($m[5]);
        if (isset($seen[$id]) || $body === '') {
            $problems[] = "{$id}: duplicate id or missing evidence text";
            $notes[] = $t;
            $last = null;
            continue;
        }
        $seen[$id] = true;
        // The entire original prefix is retained rather than synthesising a title from the quotation.
        $label = axStrip(substr($t, 0, strlen($t) - strlen($m[5])));
        preg_match_all('/(?<![A-Za-z0-9-])(?:SRC-[A-Za-z0-9–-]+|SRC\d{2})(?![A-Za-z0-9-])/u', $t, $codes);
        $sourceCodes = array_values(array_unique(array_merge(explode('/', $code), $codes[0]))); sort($sourceCodes);
        preg_match_all('/﴿[^﴾]*﴾|«[^»]*»/u', $body, $quotes);
        $entries[] = ['id' => $id, 'title' => ['ar' => $code, 'en' => ''],
            'parts' => [['label' => $label, 'text' => [$body]]],
            'sourceCodes' => $sourceCodes, 'quotes' => $quotes[0], 'urls' => axUrls($body)];
        $last = count($entries) - 1;
    }
    return [['entries' => $entries, 'register' => [], 'studies' => [], 'crossReferences' => [], 'notes' => $notes], [], $problems];
}

function academyParseEvidence(array $lines, string $lessonId): array
{
    $prefixed = axSourcePrefixedEvidence($lines, $lessonId);
    if ($prefixed !== null) return $prefixed;
    $assigned = axAssignedEvidence($lines, $lessonId);
    if ($assigned !== null) return $assigned;
    $L = axQ($lessonId);
    $entries = [];
    $register = $studies = $xrefs = $notes = $unparsed = $rights = $links = [];
    $curEntry = null;
    $curStudy = null;
    $inline = []; // "id#part" of entries written on one line ("E01 • source. text …"), not under a heading
    $sourceSlash = false; // entries written `E01/S01 — …`: each is one paragraph, and what follows the last is notes
    $section = 'entries';
    foreach ($lines as [$style, $text]) {
        $text = axStrip($text);
        if ($text === '' || $style === 'TITLE') continue;
        if (str_starts_with($style, 'HEADING')) {
            preg_match("/{$L}-([ESCIO]\\d{2})\\b/u", $text, $hm);
            $hid = $hm ?: null;
            if ($hid !== null && str_starts_with($hid[1], 'E')) {
                $eid = "{$lessonId}-{$hid[1]}";
                $entries[$eid] ??= ['id' => $eid, 'parts' => []];
                $entries[$eid]['parts'][] = ['label' => $text, 'text' => []];
                $curEntry = $eid;
                $curStudy = null;
                $section = 'entries';
                continue;
            }
            if ($hid !== null) {
                $studies[] = ['id' => "{$lessonId}-{$hid[1]}", 'heading' => $text, 'text' => []];
                $curStudy = count($studies) - 1;
                $curEntry = null;
                $section = 'study';
                continue;
            }
            $curEntry = $curStudy = null;
            if (preg_match('/الحقوق|permissions|Rights/u', $text) === 1) $section = 'rights';
            elseif (preg_match('/الربط داخل|In-app/u', $text) === 1) $section = 'links';
            elseif (preg_match('/سجل المصادر|مواضع المصادر|Source register|References/u', $text) === 1) $section = 'register';
            elseif (preg_match('/خريطة|خريطت|Cross-reference|Mapping/u', $text) === 1) $section = 'xref';
            elseif (preg_match('/قراءة موجّهة|Guided reading|دراسة حالة|Case|نسبة الأقوال|Attribution/u', $text) === 1) $section = 'study';
            elseif (preg_match('/الأدلة|Evidence|النصوص|مقارنة|Compare|ملف الطالب|Source packet|المسألة/u', $text) === 1) $section = 'entries';
            else $section = 'other';
            continue;
        }
        if ($section === 'rights') { $rights[] = $text; continue; }
        if ($section === 'links') {
            preg_match_all('/[a-z][a-z0-9-]*:\d+/u', $text, $refs);
            $links[] = ['text' => $text, 'refs' => $refs[0], 'urls' => axUrls($text)];
            continue;
        }
        foreach (preg_split("/\\s+(?={$L}-[ESCIO]\\d{2}\\s*•)/u", $text) as $seg) {
            $seg = axStrip($seg);
            if ($seg === '') continue;
            $m = axM("/^(?:{$L}-)?E(\\d{2})(?:\\s*\\/\\s*((?:SRC|S)\\d{2}(?:\\s*\\/\\s*(?:SRC|S)\\d{2})*))?\\s*[•|—]\\s*(.*)$/", $seg);
            if ($m !== null && in_array($section, ['entries', 'other', 'study'], true)) {
                $eid = "{$lessonId}-E{$m[1]}";
                $entries[$eid] ??= ['id' => $eid, 'parts' => []];
                if (preg_match('/^S\d{2}/', $m[2] ?? '') === 1) {
                    // `E01/S01 — text`: the source codes are the label and the whole paragraph is the entry's text.
                    $sourceSlash = true;
                    $entries[$eid]['parts'][] = ['label' => preg_replace('/\s+/u', '', $m[2]), 'text' => $m[3] !== '' ? [$m[3]] : []];
                    $curEntry = $eid;
                    $curStudy = null;
                    continue;
                }
                $entries[$eid]['parts'][] = ['label' => (($m[2] ?? '') !== '' ? $m[2] . ' | ' : '') . $m[3], 'text' => []];
                $inline[$eid . '#' . (count($entries[$eid]['parts']) - 1)] = true;
                $curEntry = $eid;
                $curStudy = null;
                continue;
            }
            $m = axM("/^{$L}-([SCIO]\\d{2})\\s*[•|]?\\s*(.*)$/", $seg);
            if ($m !== null && !str_starts_with($seg, "{$lessonId}-E")) {
                $studies[] = ['id' => "{$lessonId}-{$m[1]}", 'heading' => '', 'text' => ($m[2] ?? '') !== '' ? [$m[2]] : []];
                $curStudy = count($studies) - 1;
                $curEntry = null;
                continue;
            }
            if (preg_match('/^(?:Mapping:|E\d{2}\s*(?:→|←))/u', $seg) === 1) { $xrefs[] = $seg; continue; }
            if ($sourceSlash && $curEntry !== null) { $notes[] = $seg; $curEntry = null; continue; }
            if ($section === 'register') {
                $reg = axM('/^(SRC-[A-Z0-9]+)\s+—\s+(.*)$/', $seg) ?? axM('/^(S\d{2})\s*•\s*(.*)$/', $seg);
                if ($reg !== null) {
                    foreach (preg_split('/\s+(?=S\d{2}\s*•)/u', $seg) as $chunk) {
                        $r2 = axM('/^(SRC-[A-Z0-9]+|S\d{2})\s*(?:—|•)\s*(.*)$/', axStrip($chunk));
                        if ($r2 !== null) $register[] = ['code' => $r2[1], 'text' => $r2[2], 'urls' => axUrls($r2[2])];
                    }
                    continue;
                }
                $bare = trim($seg, '<>');
                if ($register !== [] && preg_match('/^https?:\/\/[^\s<>«»"]+$/u', $bare) === 1) {
                    $last = count($register) - 1;
                    $register[$last]['urls'] = array_merge($register[$last]['urls'], axUrls($seg));
                    continue;
                }
                $notes[] = $seg;
                continue;
            }
            if ($section === 'xref') { $xrefs[] = $seg; continue; }
            if ($curStudy !== null && $section === 'study') { $studies[$curStudy]['text'][] = $seg; continue; }
            if ($curEntry !== null) {
                $parts = count($entries[$curEntry]['parts']) - 1;
                $entries[$curEntry]['parts'][$parts]['text'][] = $seg;
                continue;
            }
            if (in_array($section, ['entries', 'other'], true)) $notes[] = $seg; else $unparsed[] = $seg;
        }
    }
    $problems = [];
    if ($entries === []) $problems[] = 'no evidence entries (E##) were recognised';
    $declared = [];
    foreach ($lines as [, $text]) {
        $m = axM("/^(?:{$L}-)?E(\\d{2})(?:\\s*\\/\\s*(?:SRC|S)\\d{2}(?:\\s*\\/\\s*(?:SRC|S)\\d{2})*)?\\s*[•|—]/", axStrip($text));
        if ($m !== null && !in_array("{$lessonId}-E{$m[1]}", $declared, true)) $declared[] = "{$lessonId}-E{$m[1]}";
    }
    foreach ($declared as $d) if (!isset($entries[$d])) $problems[] = "{$d}: declared in the document but not extracted";
    $out = [];
    foreach ($entries as $e) {
        // A one-line entry with nothing under it: its first sentence is the label, the rest is its text.
        foreach ($e['parts'] as $k => $p) {
            if ($p['text'] === [] && isset($inline[$e['id'] . '#' . $k]) && preg_match('/^(.+?)\.\s+(.+)$/su', $p['label'], $sp) === 1) {
                $e['parts'][$k] = ['label' => axStrip($sp[1]), 'text' => [axStrip($sp[2])]];
            }
        }
        $blob = implode(' ', array_map(static fn(array $p): string => $p['label'] . ' ' . implode(' ', $p['text']), $e['parts']));
        $e['urls'] = axUrls($blob);
        preg_match_all('/(?<![A-Za-z0-9-])(?:SRC-[A-Z0-9]+|SRC\d{2})(?![A-Za-z0-9-])|(?<![A-Za-z0-9-])S\d{2}(?![A-Za-z0-9-])/u', $blob, $codes);
        $unique = array_values(array_unique($codes[0]));
        sort($unique);
        $e['sourceCodes'] = $unique;
        preg_match_all('/﴿[^﴾]*﴾|«[^»]*»/u', $blob, $q);
        $e['quotes'] = $q[0];
        $head = axM("/^(?:{$L}-)?E\\d{2}\\s*[•|]\\s*(.*)$/", $e['parts'][0]['label']);
        $e['title'] = axLocal($head !== null ? $head[1] : $e['parts'][0]['label']);
        $hasText = false;
        foreach ($e['parts'] as $p) {
            if ($p['text'] !== []) $hasText = true;
            foreach ($p['text'] as $t) {
                $mm = axM('/^(?:المعنى التعليمي|وجه الاستفادة)\s*:\s*(.*)$/', $t);
                if ($mm !== null && !isset($e['meaning'])) $e['meaning'] = axLocal($mm[1]);
            }
        }
        if (!$hasText) $problems[] = "{$e['id']}: entry has a heading but no text";
        $out[] = $e;
    }
    $evidence = ['entries' => $out, 'register' => $register, 'studies' => $studies, 'crossReferences' => $xrefs, 'notes' => $notes];
    if ($rights !== []) $evidence['rightsNotes'] = $rights;
    if ($links !== []) $evidence['internalLinks'] = $links;
    return [$evidence, $unparsed, $problems];
}

// ---------- lesson card and review log ----------

const ACADEMY_X_REVIEW_FIELDS = [
    ['العنوان', 'titleAr', false], ['English title', 'titleEn', false], ['الوصف', 'descriptionAr', false],
    ['Description', 'descriptionEn', false], ['الهدف المنهجي|الهدف المعتمد|الهدف', 'objective', true],
    ['مؤشرات الفهم|المؤشرات', 'indicators', true], ['المدة', 'duration', false], ['وصف', 'description', true],
    ['محاور الدرس بالترتيب|محاور الدرس|المحاور', 'outline', false],
];

/** A bilingual card value: "عربي | English", "عربي / English" or "عربي. Description: English". */
function axReviewBi(string $value): array
{
    if (preg_match('/^(.*?)\s+(?:Description|Objective)\s*:\s*(.*)$/su', $value, $m) === 1) return ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
    return axLocal($value);
}

/**
 * An objective line that lists numbered outcomes "… O1 عربي / English. O2 …": the lead text is the objective,
 * each outcome keeps its id and both sides, and Arabic text after the last English sentence is the outline.
 * Null when the line has no numbered outcomes. Text is kept as written.
 */
function axReviewObjectives(string $value): ?array
{
    $english = '';
    $parts = preg_split('/\s+In English\s*:\s*/u', axStrip($value), 2) ?: [$value];
    if (isset($parts[1])) $english = axStrip($parts[1]);
    $segments = preg_split('/\s+(?=(?:OBJ|O)\d+\s)/u', axStrip($parts[0])) ?: [];
    $lead = '';
    if ($segments !== [] && preg_match('/^(?:OBJ|O)\d+\s/u', $segments[0]) !== 1) $lead = axStrip((string) array_shift($segments));
    if ($segments === []) return null;
    $out = ['objective' => ['ar' => $lead, 'en' => $english], 'objectives' => []];
    foreach ($segments as $i => $segment) {
        if (preg_match('/^((?:OBJ|O)\d+)\s+(.*?)(?:\s+\/\s+(.*))?$/su', $segment, $m) !== 1) return null;
        $en = $m[3] ?? '';
        if ($i === count($segments) - 1) {
            $tail = preg_split('/(?<=\.)\s+(?=[\x{0600}-\x{06FF}])/u', $en, 2) ?: [$en];
            $en = $tail[0];
            if (isset($tail[1]) && axStrip($tail[1]) !== '') $out['outline'] = axStrip($tail[1]);
        }
        $out['objectives'][] = ['id' => $m[1], 'ar' => axStrip($m[2]), 'en' => axStrip($en)];
    }
    return $out;
}

/**
 * The lesson card ("بطاقة الدرس وسجل المراجعة"): metadata for the lesson record plus the asset list, recording
 * notes and the review record. Recording notes and the review record are internal: they go to `internal`,
 * which the dashboard shows and the learner feed never ships.
 *
 * @return array{0:array,1:list<string>} [card, problems]
 */
/** Compact prose cards with an inline title and a separate file-index label/link pair. */
function axProseLessonCard(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $card = ['lessonId' => $lessonId];
    $internal = ['recording' => [], 'review' => []];
    $assets = $problems = [];
    $pending = null;
    $index = false;
    $placed = false;
    foreach ($lines as [$style, $raw]) {
        $text = axStrip($raw);
        if ($text === '' || $style === 'TITLE') continue;
        if (!isset($card['title'])) {
            $m = axM("/^{$L}\\s*•\\s*([^•]+?)\\s+\\|\\s+([^•]+)$/u", $text);
            if ($m === null) return null;
            $card['title'] = ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
            continue;
        }
        if (!$placed) {
            if (preg_match('/^المستوى\s+([^،]+)،\s*المسار\s+([^،]+)،\s*وحدة\s+([^،]+)،\s*الدرس\s+([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\./u', $text, $m) !== 1) return null;
            $placed = true;
            $bi = axLocal($text);
            foreach (['level', 'track', 'unit'] as $i => $name) $card[$name] = ['ar' => axStrip($m[$i + 1])];
            $card['trackOrder'] = axDigits($m[4]);
            $card['trackSize'] = axDigits($m[5]);
            if (preg_match('/^([^,]+),\s*([^,]+),\s*([^,]+?)\s+unit,\s*lesson\s+(\d+)\s+of\s+(\d+)/i', $bi['en'], $ep) === 1) {
                if ($card['trackOrder'] !== (int) $ep[4] || $card['trackSize'] !== (int) $ep[5]) $problems[] = 'bilingual placement counts disagree';
                foreach (['level', 'track', 'unit'] as $i => $name) $card[$name]['en'] = axStrip($ep[$i + 1]);
            }
            if (preg_match('/الإصدار\s+(\d+(?:\.\d+)*)/u', $bi['ar'], $vm) === 1) $card['version'] = 'v' . $vm[1];
            if (preg_match('/(?:يوصى بسبق|متطلب سابق)\s+(.+)$/u', $bi['ar'], $pre) === 1) $card['prerequisitesText'] = axStrip($pre[0]);
            $card['placementText'] = $text;
            $internal['review'][] = $text;
            continue;
        }
        if (preg_match('/^فهرس الملفات\s*\|\s*File index$/iu', $text) === 1) { $index = true; continue; }
        if ($index) {
            if (preg_match('/https:\/\/docs\.google\.com\/[a-z]+\/d\/([A-Za-z0-9_-]+)/u', $text, $u, PREG_OFFSET_CAPTURE) === 1) {
                $label = (string) preg_replace('/[\s<—–-]+$/u', '', axStrip(substr($text, 0, $u[0][1])));
                if ($label !== '' && $pending !== null) $problems[] = 'asset line without a document link: ' . mb_substr($pending, 0, 80);
                $assets[] = ['label' => $label !== '' ? $label : ($pending ?? ''), 'fileId' => $u[1][0]];
                $pending = null;
            } else {
                if ($pending !== null) $problems[] = 'asset line without a document link: ' . mb_substr($pending, 0, 80);
                $pending = $text;
            }
            continue;
        }
        if (!isset($card['description']) && preg_match('/^(?:يتعلم|يستطيع|يتمكن)\s+/u', $text) === 1 && str_contains($text, ' | ')) {
            $card['description'] = $card['objective'] = axLocal($text);
            continue;
        }
        if (str_starts_with($text, 'مدة المحتوى المتوقعة')) {
            $card['duration'] = axStrip(explode('،', $text, 2)[0]);
            $internal['recording'][] = $text;
            continue;
        }
        if (str_starts_with($text, 'المحتوى التعليمي والمفاتيح:')) { $internal['review'][] = $text; continue; }
        $problems[] = 'line not placed: ' . mb_substr($text, 0, 80);
    }
    if (!$placed) return null;
    if ($pending !== null) $problems[] = 'asset line without a document link: ' . mb_substr($pending, 0, 80);
    foreach (['title', 'description', 'objective'] as $field) foreach (['ar', 'en'] as $lang) {
        if (empty($card[$field][$lang])) $problems[] = "{$lessonId}: missing {$field} {$lang}";
    }
    if ($assets !== []) $card['assets'] = $assets;
    $card['internal'] = $internal;
    return [$card, $problems];
}

/** Plain paragraph lesson cards with an ordinal or code header and numbered bilingual outcomes. */
function axOutcomeLessonCard(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $card = ['lessonId' => $lessonId];
    $internal = ['recording' => [], 'review' => []];
    $problems = []; $indicators = ['ar' => [], 'en' => []]; $seen = [];
    $header = false;
    foreach ($lines as [$style, $raw]) {
        $text = axStrip($raw);
        if ($text === '' || $style === 'TITLE') continue;
        if (!$header) {
            $m = axM('/^([^•|]+)\s*•\s*([^•|]+)\s*•\s*الدرس\s+([^|]+)\s*\|\s*([^•]+)\s*•\s*([^•]+)\s*•\s*Lesson\s+(\d+)$/u', $text);
            $n = axM("/^{$L}\\s*•\\s*([^•]+)\\s*•\\s*([^•]+)\\s*•\\s*(\\d+)\\s*•\\s*(v[\\d.]+)\\s*•\\s*(.+)$/u", $text);
            if ($m === null && $n === null) return null;
            if ($m !== null) {
                $card['level'] = ['ar' => axStrip($m[1]), 'en' => axStrip($m[4])];
                $card['track'] = ['ar' => axStrip($m[2]), 'en' => axStrip($m[5])];
                $card['trackOrder'] = (int) $m[6];
            } else {
                $card['track'] = axLocal($n[1]); $card['level'] = axLocal($n[2]); $card['trackOrder'] = (int) $n[3]; $card['version'] = $n[4];
            }
            if ($card['trackOrder'] !== (int) substr($lessonId, -2)) $problems[] = 'lesson card order disagrees with identifier';
            $internal['review'][] = $text; $header = true; continue;
        }
        if (!isset($card['title'])) {
            $parts = array_map('axStrip', explode(' • ', $text));
            $card['title'] = axLocal($parts[0]);
            foreach (array_slice($parts, 1) as $part) if (preg_match('/^v[\d.]+$/u', $part) === 1) $card['version'] = $part;
            if (count($parts) > 1) $internal['review'][] = $text;
            continue;
        }
        if (!isset($card['description']) && (preg_match('/^وصف\s*:\s*(.+)$/u', $text, $m) === 1 || preg_match('/^(يتعلم\s+.+)$/u', $text, $m) === 1)) {
            $card['description'] = $card['objective'] = axLocal($m[1]); continue;
        }
        if (($m = axM('/^((?:OBJ|O)\d+)\s+(.+)$/u', $text)) !== null) {
            if (isset($seen[$m[1]])) $problems[] = 'duplicate objective ' . $m[1];
            $seen[$m[1]] = true; $bi = axLocal($m[2]);
            foreach (['ar', 'en'] as $lang) {
                if ($bi[$lang] === '') $problems[] = 'objective is missing ' . $lang . ': ' . $m[1];
                $indicators[$lang][] = $m[1] . ' ' . $bi[$lang];
            }
            continue;
        }
        if (preg_match('/^(?:للمراجعة السابقة|مراجعة سابقة):/u', $text) === 1) {
            $card['prerequisitesText'] = $text;
            preg_match_all('/' . ACADEMY_X_ID . '/u', $text, $ids);
            $card['prerequisites'] = array_values(array_unique($ids[0]));
            $internal['recording'][] = $text; continue;
        }
        if (preg_match('/^(?:خريطة 03:|المادة البصرية:|Visual production:)/u', $text) === 1) { $internal['recording'][] = $text; continue; }
        if (preg_match('/^(?:الأدلة E|التحرير الأولي:|المطابقة التحريرية:|Editorial checks completed|Human scholarly and language approval)/u', $text) === 1) {
            $internal['review'][] = $text; continue;
        }
        $problems[] = 'line not placed: ' . mb_substr($text, 0, 80);
    }
    if (!$header) return null;
    if ($seen !== []) $card['indicators'] = ['ar' => implode("\n", $indicators['ar']), 'en' => implode("\n", $indicators['en'])];
    foreach (['title','description','objective'] as $field) foreach (['ar','en'] as $lang) {
        if (empty($card[$field][$lang])) $problems[] = "{$lessonId}: missing {$field} {$lang}";
    }
    if ($seen === []) $problems[] = 'no numbered outcomes read';
    $card['internal'] = $internal;
    return [$card, $problems];
}

/** Plain metadata with explicit AR/EN descriptions and numbered bilingual outcomes. */
function axInlineMetadataCard(array $lines, string $lessonId): ?array
{
    $detected = false;
    foreach ($lines as [, $raw]) if (str_starts_with(axStrip($raw), 'وصف AR:')) { $detected = true; break; }
    if (!$detected) return null;
    $card = ['lessonId' => $lessonId];
    $internal = ['recording' => [], 'review' => []];
    $problems = [];
    foreach ($lines as [$style, $raw]) {
        $t = axStrip($raw);
        if ($t === '' || $style === 'TITLE') continue;
        if (($m = axM('/^المستوى\s+([^،]+)،\s*المسار\s+([^،]+)،\s*(?:الوحدة\s*([^،]+)،\s*)?الترتيب\s+([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)\.\s*(.*?)\s+\/\s+(.*?)\.\s*(v\d+(?:\.\d+)*)\b.*$/', $t)) !== null) {
            $card['level'] = ['ar' => axStrip($m[1])]; $card['track'] = ['ar' => axStrip($m[2])]; if ($m[3] !== '') $card['unit'] = ['ar' => axStrip($m[3])];
            $card['trackOrder'] = axDigits($m[4]); $card['trackSize'] = axDigits($m[5]);
            $card['title'] = ['ar' => axStrip($m[6]), 'en' => axStrip($m[7])]; $card['version'] = $m[8];
            $card['placementText'] = $t;
        } elseif (($m = axM('/^وصف AR:\s*(.*?)\s+EN:\s*(.*?)\s+(?:الهدف المنهجي|هدف المنهج):\s*(.*?)\.\s+(O1.*?)\s+المحاور:\s*(.*)$/', $t)) !== null) {
            $card['description'] = ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
            $ar = $en = [];
            foreach (preg_split('/\s+(?=O\d+\s)/u', $m[4]) as $outcome) {
                $parts = explode(' / ', $outcome, 2);
                if (count($parts) !== 2 || axStrip($parts[1]) === '') { $problems[] = 'outcome missing bilingual text'; continue; }
                $ar[] = axStrip($parts[0]); $en[] = axStrip($parts[1]);
            }
            if ($ar !== []) $card['objective'] = ['ar' => implode(' ', $ar), 'en' => implode(' ', $en)];
            $card['outline'] = $m[5];
            if (preg_match('/(?:المتطلبات المنهجية|المتطلب)\s+([^؛،.]+)/u', $m[5], $pre)) {
                $card['prerequisitesText'] = axStrip($pre[1]);
                preg_match_all('/' . ACADEMY_X_ID . '(?:\/\d{2})*/u', $pre[1], $refs);
                $ids = [];
                foreach ($refs[0] as $ref) {
                    $parts = explode('/', $ref); $first = array_shift($parts); $ids[] = $first;
                    foreach ($parts as $suffix) $ids[] = substr($first, 0, -2) . $suffix;
                }
                $card['prerequisites'] = array_values(array_unique($ids));
            }
        } elseif (str_starts_with($t, 'المقال AR')) $internal['recording'][] = $t;
        $internal['review'][] = $t;
    }
    foreach (['title','description','objective'] as $f) foreach (['ar','en'] as $lang) if (empty($card[$f][$lang])) $problems[] = "{$lessonId}: missing {$f} {$lang}";
    if (!isset($card['trackOrder'], $card['trackSize']) || $card['trackOrder'] < 1 || $card['trackOrder'] > $card['trackSize']) $problems[] = "{$lessonId}: invalid placement";
    $card['internal'] = $internal;
    return [$card, $problems];
}

/** Metadata whose source explicitly supplies Arabic-only outcomes and an unconfirmed unit. */
function axDraftMetadataCard(array $lines, string $lessonId): ?array
{
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (!array_filter($source, static fn(string $s): bool => str_starts_with($s, 'هدف المنهج:'))
        || !array_filter($source, static fn(string $s): bool => str_starts_with($s, 'البيانات:') || str_starts_with($s, 'عنوان المنهج:'))) return null;
    $card = ['lessonId' => $lessonId];
    $internal = ['recording' => [], 'review' => $source];
    $problems = [];
    foreach ($source as $t) {
        if (($m = axM('/^عنوان المنهج:\s*(.*?)\s*\|\s*(.*?)\.?$/', $t)) !== null) {
            $card['title'] = ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
        } elseif (($m = axM('/^البيانات:\s*(.*?)\s*\|\s*(.*?)\.\s*level=([A-Z]+)[،؛]\s*course_code=([A-Z]+)[،؛]\s*order=(\d+)\/(\d+)\.\s*(.*?)\s+وصف:\s*(.*?)\s+Description:\s*(.+)$/', $t)) !== null) {
            $card['title'] = ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
            $card['level'] = ['ar' => $m[3]]; $card['track'] = ['ar' => $m[4]];
            $card['trackOrder'] = (int) $m[5]; $card['trackSize'] = (int) $m[6];
            $card['description'] = ['ar' => axStrip($m[8]), 'en' => axStrip($m[9])];
            $card['placementText'] = $t;
        } elseif (($m = axM('/^المستوى\s+([A-Z]+)،\s*المسار\s+([A-Z]+)،\s*الترتيب\s+(\d+)\s+من\s+(\d+)؛\s*الوحدة:\s*(.*?)\s+وصف:\s*(.*?)\s+Description:\s*(.+)$/', $t)) !== null) {
            $card['level'] = ['ar' => $m[1]]; $card['track'] = ['ar' => $m[2]];
            $card['trackOrder'] = (int) $m[3]; $card['trackSize'] = (int) $m[4];
            $card['description'] = ['ar' => axStrip($m[6]), 'en' => axStrip($m[7])];
            $card['placementText'] = $t;
        } elseif (($m = axM('/^هدف المنهج:\s*(.*?)\s+(O1.*?)\s+(?:المحاور(?: بالترتيب| حسب المنهج)?|محاور المنهج):\s*(.*)$/', $t)) !== null) {
            $card['objective'] = ['ar' => axStrip($m[1]) . ' ' . axStrip($m[2]), 'en' => ''];
            $card['outline'] = $m[3];
            if (preg_match('/(?:المتطلبات المساندة|متطلبات مساندة|متطلب مساند)\s*:?\s*(.*)$/u', $m[3], $pre)) {
                $card['prerequisitesText'] = axStrip($pre[1]);
                preg_match_all('/' . ACADEMY_X_ID . '/u', $pre[1], $refs);
                $card['prerequisites'] = array_values(array_unique($refs[0]));
            }
        } elseif (preg_match('/^(?:القراءة:|المقالات:)/u', $t)) $internal['recording'][] = $t;
        if (!isset($card['version']) && preg_match('/\bv(\d+(?:\.\d+)*)\b/u', $t, $v)) $card['version'] = 'v' . $v[1];
    }
    foreach (['title','description'] as $f) foreach (['ar','en'] as $lang) if (empty($card[$f][$lang])) $problems[] = "{$lessonId}: missing {$f} {$lang}";
    if (empty($card['objective']['ar'])) $problems[] = "{$lessonId}: missing Arabic objective";
    // Preserve the gap explicitly instead of claiming the source has an English objective.
    elseif ($card['objective']['en'] === '') $internal['review'][] = 'Source objective is Arabic-only; English objective requires human review.';
    if (!isset($card['trackOrder'], $card['trackSize']) || $card['trackOrder'] < 1 || $card['trackOrder'] > $card['trackSize']) $problems[] = "{$lessonId}: invalid placement";
    [$level, $track, $order] = explode('-', $lessonId);
    if (($card['level']['ar'] ?? '') !== $level || ($card['track']['ar'] ?? '') !== $track || ($card['trackOrder'] ?? 0) !== (int) $order) $problems[] = "{$lessonId}: placement disagrees with lesson id";
    $card['internal'] = $internal;
    return [$card, $problems];
}

/** Explicit title, placement and labelled prose metadata; all review text remains internal. */
function axSeparateProseReview(array $lines, string $lessonId): ?array
{
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    $L = axQ($lessonId);
    if (count($source) < 4 || !preg_match("/^{$L}\\s*\\|\\s*(?:بيانات الدرس وسجل المراجعة|سجل مراجعة الدرس)\\s*\\|\\s*Review$/u", $source[0])) return null;
    $title = preg_split('/\s+(?:\||—)\s+/u', $source[1]);
    if (count($title) !== 2 || axStrip($title[0]) === '' || axStrip($title[1]) === '') return null;
    $placement = '/^المستوى\s+([A-Z]+)،\s*المسار\s+([A-Z]+)،\s*(?:(.*?)،\s*)?الترتيب\s+(\d+)\s+من\s+(\d+)؛\s*(v\d+(?:\.\d+)*)\b/u';
    $pipe = '/^([A-Z]+)\s*\|\s*([A-Z]+)\s*\|\s*(.*?)\s*\|\s*الدرس\s+(\d+)\s+من\s+(\d+)\s*\|\s*(v\d+(?:\.\d+)*)\b/u';
    if (!preg_match($placement, $source[2], $p) && !preg_match($pipe, $source[2], $p)) return null;
    if (!preg_match('/^(?:الهدف المنهجي|الهدف المعتمد):\s*(.*?)(?:\s+وصف:\s*(.*?))?\s+Description:\s*(.*?)(?=\s+المتطلب(?:ات)?\s+|\s+المحاور(?: الخمسة حسب المنهج)?:|$)(.*)$/u', $source[3], $m)) return null;
    $card = ['lessonId' => $lessonId, 'title' => ['ar' => axStrip($title[0]), 'en' => axStrip($title[1])],
        'level' => ['ar' => $p[1]], 'track' => ['ar' => $p[2]], 'unit' => ['ar' => axStrip($p[3])],
        'trackOrder' => (int)$p[4], 'trackSize' => (int)$p[5], 'version' => $p[6],
        'description' => ['ar' => axStrip($m[2]), 'en' => axStrip($m[3])],
        'objective' => ['ar' => axStrip($m[1]), 'en' => ''],
        'internal' => ['recording' => [], 'review' => $source]];
    $problems = [];
    [$level, $track, $order] = explode('-', $lessonId);
    if ($level !== $p[1] || $track !== $p[2] || (int)$order !== $card['trackOrder'] || $card['trackOrder'] < 1 || $card['trackOrder'] > $card['trackSize']) $problems[] = "{$lessonId}: placement disagrees with lesson id";
    foreach (['ar', 'en'] as $lang) if ($card['description'][$lang] === '') $problems[] = "{$lessonId}: missing {$lang} description";
    if ($card['description']['ar'] === '') $card['internal']['review'][] = 'Source description is English-only; Arabic description requires human review.';
    if ($card['unit']['ar'] === '') $card['internal']['review'][] = 'Source does not name a unit; curriculum placement requires human review.';
    if ($card['objective']['ar'] === '') $problems[] = "{$lessonId}: missing Arabic objective";
    else $card['internal']['review'][] = 'Source objective is Arabic-only; English objective requires human review.';
    if (preg_match('/^\s*(المتطلب(?:ات)?\s+.*?)(?=\s+المحاور(?: الخمسة حسب المنهج)?:|$)/u', $m[4], $pre)) $card['prerequisitesText'] = axStrip($pre[1]);
    if (preg_match('/(?:^|\s)المحاور(?: الخمسة حسب المنهج)?:\s*(.*)$/u', $m[4], $outline)) $card['outline'] = $outline[1];
    foreach (array_slice($source, 4) as $t) {
        if (preg_match('/^(?:تقدير زمن القراءة|المقالان|المدة:|الوسيط:|الوسائط:)/u', $t)) $card['internal']['recording'][] = $t;
        if (preg_match('/^(.+?)\s+—\s+https:\/\/docs\.google\.com\/document\/d\/([A-Za-z0-9_-]+)/u', $t, $a)) $card['assets'][] = ['label' => $a[1], 'fileId' => $a[2]];
    }
    return [$card, $problems];
}

/** Compact prose review: explicit locale markers, placement codes, and full internal source. */
function axLocaleProseReview(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $source = array_values(array_filter(array_map(static fn(array $l): string => axStrip($l[1]), $lines), static fn(string $s): bool => $s !== ''));
    if (count($source) < 3 || !preg_match("/^{$L}\\s+—\\s+(?:بيانات الدرس وسجل المراجعة|سجل المراجعة)\\s*\\|\\s*(v\\d+(?:\\.\\d+)*)\\s*\\|/u", $source[0], $h)) return null;
    $meta = $source[1]; $bodyStart = 2;
    if (count($source) >= 4
        && preg_match('/^العنوان:\s*(.+?)\s*\|\s*(.+?)\.?$/u', $source[1], $title)
        && preg_match('/^([A-Z]+)،\s*([A-Z]+)،\s*الدرس\s+(\d+)\/(\d+)[؛،]\s*(.+)$/u', $source[2], $place)) {
        $meta = "{$place[1]}، {$place[2]}، ترتيب {$place[3]}/{$place[4]}. AR {$title[1]}؛ EN {$title[2]}. {$place[5]}";
        $bodyStart = 3;
    }
    if (!preg_match('/^(?:المستوى\s+)?([A-Z]+)[^،؛]*[،؛]\s*(?:(?:المسار|مسار)\s+)?([A-Z]+)[^،؛]*[،؛]\s*(?:الترتيب|ترتيب)\s+(\d+)\/(\d+)\.\s*(?:العنوان\s+)?AR\s+(.+?)؛\s*EN\s+(.+?)\.\s+(.*)$/u', $meta, $m)) return null;
    $rest = $m[7];
    // English description ends at the next explicit metadata label, never an inferred sentence boundary.
    $boundary = '(?:هدف المنهج:|(?:الوحدة|اسم الوحدة)|المتطلب(?:ات)?|محاور المنهج|المحاور|(?:الوصف|وصف)(?:\s+AR)?:|قوبل|خريطة العرض:)';
    if (!preg_match('/(?:^|\s)(?:الوصف|وصف)(?:\s+AR)?:\s*(.*?)\s+EN:\s*(.*?)(?=\s+' . $boundary . '|$)/u', $rest, $d)) return null;
    if (!preg_match('/(?:^|\s)هدف المنهج:\s*(.*?)(?=\s+' . $boundary . '|$)/u', $rest, $o)) return null;
    $card = ['lessonId' => $lessonId, 'title' => ['ar' => axStrip($m[5]), 'en' => axStrip($m[6]) . '.'],
        'level' => ['ar' => $m[1]], 'track' => ['ar' => $m[2]], 'trackOrder' => (int)$m[3], 'trackSize' => (int)$m[4],
        'version' => $h[1], 'description' => ['ar' => axStrip($d[1]), 'en' => axStrip($d[2])],
        'objective' => ['ar' => axStrip($o[1]), 'en' => ''], 'internal' => ['recording' => [], 'review' => $source]];
    // The full stop separates the title from metadata, not part of the title.
    $card['title']['en'] = axStrip($m[6]);
    $problems = [];
    [$level, $track, $order] = explode('-', $lessonId);
    if ($level !== $m[1] || $track !== $m[2] || (int)$order !== $card['trackOrder'] || $card['trackOrder'] < 1 || $card['trackOrder'] > $card['trackSize']) $problems[] = "{$lessonId}: placement disagrees with lesson id";
    foreach (['title','description'] as $field) foreach (['ar','en'] as $lang) if ($card[$field][$lang] === '') $problems[] = "{$lessonId}: missing {$lang} {$field}";
    if ($card['objective']['ar'] === '') $problems[] = "{$lessonId}: missing Arabic objective";
    else $card['internal']['review'][] = 'Source objective is Arabic-only; English objective requires human review.';
    if (preg_match('/(?:الوحدة|اسم الوحدة)[^.;؛]*(?:غير مثبت|غير مثبتة|غير مثبتان|يحتاجان مقابلة)/u', $rest)) $card['internal']['review'][] = 'Source does not establish a unit; curriculum placement requires human review.';
    if (preg_match('/(?:^|\s)(المتطلبات(?: المقترحة)?\s*:?\s*.*?)(?=\s+(?:المحاور|محاور المنهج|قوبل|المنهج وخريطة|خريطة العرض:|النشاط )|$)/u', $rest, $p)) $card['prerequisitesText'] = axStrip($p[1]);
    if (preg_match('/(?:^|\s)((?:محاور المنهج|المحاور)[^:]*:\s*.*?)(?=\s+(?:المتطلبات|قوبل|المنهج وخريطة|خريطة العرض:|النشاط )|$)/u', $rest, $outline)) $card['outline'] = axStrip($outline[1]);
    foreach (array_slice($source, $bodyStart) as $t) {
        if (!isset($card['outline']) && preg_match('/^(محاور المنهج[^:]*:\s*.*?)(?=\s+النشاط |$)/u', $t, $out)) $card['outline'] = axStrip($out[1]);
        if (str_starts_with($t, 'محاور المنهج') && (str_contains($t, 'المقالان ') || str_contains($t, 'السكريبتان '))) $card['internal']['recording'][] = $t;
        if (preg_match('/^(?:المقالان|المقالات|مقالات AR\/EN|المدة:|الوسيط:|الوسائط:)/u', $t)) $card['internal']['recording'][] = $t;
        if (preg_match('/^(.+?)\s+—\s+https:\/\/docs\.google\.com\/document\/d\/([A-Za-z0-9_-]+)/u', $t, $a)) $card['assets'][] = ['label' => $a[1], 'fileId' => $a[2]];
    }
    return [$card, $problems];
}

function academyParseReviewLog(array $lines, string $lessonId): array
{
    $locale = axLocaleProseReview($lines, $lessonId);
    if ($locale !== null) return $locale;
    $separate = axSeparateProseReview($lines, $lessonId);
    if ($separate !== null) return $separate;
    $draft = axDraftMetadataCard($lines, $lessonId);
    if ($draft !== null) return $draft;
    $inline = axInlineMetadataCard($lines, $lessonId);
    if ($inline !== null) return $inline;
    $outcome = axOutcomeLessonCard($lines, $lessonId);
    if ($outcome !== null) return $outcome;
    $prose = axProseLessonCard($lines, $lessonId);
    if ($prose !== null) return $prose;
    $L = axQ($lessonId);
    $card = ['lessonId' => $lessonId];
    $internal = ['recording' => [], 'review' => []];
    $assets = $problems = [];
    $section = 'meta';
    $docTitle = null;
    [$levelCode, $trackCode] = array_pad(explode('-', $lessonId), 2, '');
    foreach ($lines as [$style, $text]) {
        $text = axStrip($text);
        if ($text === '') continue;
        if ($style === 'TITLE') { $docTitle ??= $text; continue; }
        if (str_starts_with($style, 'HEADING')) {
            if (preg_match('/مواد|assets|فهرس|ملفات/iu', $text) === 1) $section = 'assets';
            elseif (preg_match('/زمن التعلم|دورة الدرس والمدة|Timing|التسجيل|Recording|القراءة والصوت|الوسيط|وسائط/u', $text) === 1) $section = 'recording';
            elseif (preg_match('/سجل المراجعة|Review record|المراجعة|تحقق/u', $text) === 1) $section = 'review';
            elseif (preg_match('/الوصف|Description/u', $text) === 1) $section = 'describe';
            else $section = 'meta';
            continue;
        }
        $named = axM("/^{$L}\\s*\\|\\s*(.+?)\\s*\\|\\s*(.+)$/", $text);
        if ($named !== null && !isset($card['titleAr'])) {
            $card['titleAr'] = axStrip($named[1]);
            $card['titleEn'] = axStrip($named[2]);
            continue;
        }
        $head = axM("/^{$L}\\s*•\\s*(.*)$/", $text);
        if ($head !== null && !isset($card['version'])) {
            $parts = array_map('axStrip', explode('•', $head[1]));
            foreach ($parts as $i => $part) {
                if (preg_match('/^v[\d.]+$/u', $part) === 1) $card['version'] = $part;
                elseif (preg_match('/^الإصدار\s*([\d.]+)$/u', $part, $vm) === 1) $card['version'] = 'v' . $vm[1];
                elseif (preg_match('/^(?:(.+?)،\s*)?ترتيب\s+([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*في المسار$/u', $part, $om) === 1) {
                    $card['trackOrder'] = axDigits($om[2]);
                    $card['trackSize'] = axDigits($om[3]);
                    if ($om[1] !== '') $card['unit'] = ['ar' => axStrip($om[1])];
                } elseif ($part === $levelCode) $card['level'] = ['ar' => $part];
                elseif ($part === $trackCode) $card['track'] = ['ar' => $part];
                elseif ($i === 0 && preg_match('/^[A-Za-z][A-Za-z\s\'’,:-]+$/u', $part) === 1) $card['titleEn'] = $part;
            }
            if (count($parts) > 1 && preg_match('/\d/u', $parts[count($parts) - 1]) !== 1) $card['status'] = $parts[count($parts) - 1];
            continue;
        }
        if ($section === 'assets') {
            if (preg_match('/https:\/\/docs\.google\.com\/[a-z]+\/d\/([A-Za-z0-9_-]+)/u', $text, $u, PREG_OFFSET_CAPTURE) === 1) {
                $assets[] = ['label' => (string) preg_replace('/[\s<—–-]+$/u', '', axStrip(substr($text, 0, $u[0][1]))), 'fileId' => $u[1][0]];
            } else {
                $problems[] = 'asset line without a document link: ' . mb_substr($text, 0, 80);
            }
            continue;
        }
        if ($section === 'recording' || $section === 'review') { $internal[$section][] = $text; continue; }
        if (($desc = axM('/^الوصف\s*:\s*(.*)$/u', $text)) !== null && (str_contains($desc[1], ' | ') || str_contains($desc[1], ' / '))) {
            $card['description'] = axLocal($desc[1]);
            continue;
        }
        if (($ob = axM('/^الهدف\s*:\s*(.*?)\s+(مؤشرا الاختبار:\s*.*)$/u', $text)) !== null) {
            $card['objective'] = axLocal($ob[1]);
            $card['indicators'] = ['ar' => $ob[2], 'en' => ''];
            continue;
        }
        $placed = false;
        foreach (ACADEMY_X_REVIEW_FIELDS as [$label, $field, $bi]) {
            $m = axM("/^(?:{$label})\\s*:\\s*(.*)$/", $text);
            if ($m !== null) {
                $objectives = $field === 'objective' ? axReviewObjectives($m[1]) : null;
                if ($objectives !== null) $card = array_replace($card, $objectives);
                else $card[$field] = $bi ? axReviewBi($m[1]) : axStrip($m[1]);
                $placed = true;
                break;
            }
        }
        if ($placed) continue;
        if ($section === 'describe' && !isset($card['description'])
            && preg_match('/^([^A-Za-z]*\p{Arabic}[^A-Za-z]*?[.!؟])\s+([A-Za-z].*)$/su', $text, $dm) === 1) {
            $card['description'] = ['ar' => axStrip($dm[1]), 'en' => axStrip($dm[2])];
            continue;
        }
        // Prose card: "المستوى INT، المسار AQD …، الوحدة …، الترتيب ١ من ١٥ في المسار. v1.0، … الجمهور …. المتطلب …".
        if (preg_match('/^المستوى\s+([^،]+)،\s*المسار\s+([^،]+)،\s*الوحدة\s+([^،]+?)،\s*الترتيب\s+([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*في المسار\.?/u', $text, $o) === 1) {
            foreach (['level', 'track', 'unit'] as $i => $name) $card[$name] = ['ar' => axStrip($o[$i + 1])];
            $card['trackOrder'] = axDigits($o[4]);
            $card['trackSize'] = axDigits($o[5]);
            $rest = substr($text, strlen($o[0]));
            if (!isset($card['version']) && preg_match('/(?<![\w.])v(\d+(?:\.\d+)*)/u', $rest, $vm) === 1) $card['version'] = 'v' . $vm[1];
            if (preg_match('/الجمهور\s+([^.]+)\./u', $rest, $am) === 1) $card['audience'] = ['ar' => axStrip($am[1])];
            if (preg_match('/(?:المتطلبات|المتطلب)(?:\s+(?:المساندة|المساند|السابقة|السابق))?\s*:?\s+(.*)$/u', $rest, $pm) === 1) {
                $card['prerequisitesText'] = axStrip($pm[1]);
                preg_match_all('/' . ACADEMY_X_ID . '/u', $pm[1], $ids);
                $card['prerequisites'] = $ids[0];
            }
            $card['placementText'] = $text;
            continue;
        }
        if (preg_match('/([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*في المسار\s*[،,]?\s*و\s*([\d٠-٩]+)\s*من\s*([\d٠-٩]+)\s*في المستوى\.?/u', $text, $o, PREG_OFFSET_CAPTURE) === 1) {
            [$arPart, $enPart] = array_pad(explode(' | ', $text, 2), 2, '');
            $card['trackOrder'] = axDigits($o[1][0]);
            $card['trackSize'] = axDigits($o[2][0]);
            $card['levelOrder'] = axDigits($o[3][0]);
            $card['levelSize'] = axDigits($o[4][0]);
            $bits = array_values(array_filter(array_map('axStrip', explode('•', substr($text, 0, $o[0][1]))), static fn(string $x): bool => $x !== ''));
            foreach (['level', 'track', 'unit'] as $i => $name) if (isset($bits[$i])) $card[$name] = str_contains($bits[$i], ' / ') ? axLocal($bits[$i]) : ['ar' => $bits[$i]];
            $after = axStrip(substr($arPart, $o[0][1] + strlen($o[0][0])));
            if ($after !== '') {
                $card['prerequisitesText'] = $after;
                preg_match_all('/' . ACADEMY_X_ID . '/u', $after, $ids);
                $card['prerequisites'] = $ids[0];
            }
            if (axStrip($enPart) !== '') $card['placementEn'] = axStrip($enPart);
            continue;
        }
        // Compact card: a placement line "… • ٢ من ١٠ في المسار و٢ من ٨٠ في المستوى. …" (handled above), then the title.
        // Compact card: the first other line "عنوان | Title" is the title.
        if (!isset($card['titleAr']) && !isset($card['title']) && str_contains($text, ' | ') && preg_match('/[\x{0600}-\x{06FF}]/u', $text) === 1) {
            [$ar, $en] = explode(' | ', $text, 2);
            $card['titleAr'] = axStrip($ar);
            $card['titleEn'] = axStrip($en);
            continue;
        }
        if (preg_match('/الترتيب\s*:\s*([\d٠-٩]+)\s*من\s*([\d٠-٩]+)[^،.]*(?:،\s*و?([\d٠-٩]+)\s*من\s*([\d٠-٩]+))?/u', $text, $o, PREG_OFFSET_CAPTURE) === 1) {
            $card['trackOrder'] = axDigits($o[1][0]);
            $card['trackSize'] = axDigits($o[2][0]);
            if (isset($o[3]) && $o[3][1] >= 0 && $o[3][0] !== '') {
                $card['levelOrder'] = axDigits($o[3][0]);
                $card['levelSize'] = axDigits($o[4][0]);
            }
            $bits = array_values(array_filter(array_map('axStrip', explode('•', substr($text, 0, $o[0][1]))), static fn(string $x): bool => $x !== ''));
            foreach (['level', 'track', 'unit'] as $i => $name) if (isset($bits[$i])) $card[$name] = axLocal($bits[$i]);
            if (preg_match('/متطلبات سابقة\s*:\s*(.*)$/u', $text, $pre) === 1) {
                $card['prerequisitesText'] = axStrip($pre[1]);
                preg_match_all('/' . ACADEMY_X_ID . '/u', $pre[1], $ids);
                $card['prerequisites'] = $ids[0];
            }
            continue;
        }
        $problems[] = 'line not placed: ' . mb_substr($text, 0, 80);
    }
    if (!isset($card['titleAr']) && $docTitle !== null && preg_match('/^مراجعة(?:\s+مسودة)?\s+(.+)$/u', $docTitle, $tm) === 1) $card['titleAr'] = axStrip($tm[1]);
    $title = ['ar' => $card['titleAr'] ?? '', 'en' => $card['titleEn'] ?? ''];
    $description = isset($card['description']) && is_array($card['description'])
        ? $card['description'] : ['ar' => $card['descriptionAr'] ?? '', 'en' => $card['descriptionEn'] ?? ''];
    unset($card['titleAr'], $card['titleEn'], $card['descriptionAr'], $card['descriptionEn']);
    $card['title'] = $title;
    $card['description'] = $description;
    foreach ([['Arabic title', $title['ar']], ['English title', $title['en']], ['Arabic description', $description['ar']], ['English description', $description['en']]] as [$need, $value]) {
        if ($value === '') $problems[] = "{$lessonId}: the lesson card has no {$need}";
    }
    if (!isset($card['objective'])) $problems[] = "{$lessonId}: the lesson card has no objective";
    if ($assets !== []) $card['assets'] = $assets;
    $card['internal'] = $internal;
    return [$card, $problems];
}
