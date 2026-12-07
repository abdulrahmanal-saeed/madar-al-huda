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

const ACADEMY_X_ID = '(?:FND|INT|ADV)-(?:AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)-\d{2}';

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
function academyParseArticle(array $lines, string $language): array
{
    $title = '';
    $blocks = [];
    foreach ($lines as [$style, $text]) {
        if ($style === 'TITLE' && $title === '') {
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

function academyParseFlashcards(array $lines, string $lessonId): array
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
        $head = axM("/^(?:{$L}-)?(R\\d{2})\\s*[|•]\\s*(O(?:BJ)?\\d+)\\s*[|•]\\s*(.*)$/", $text);
        if ($head !== null) {
            [$kar, $ken] = axSplitBilingual(preg_replace('/ \/ /u', ' | ', $head[3], 1));
            $cards[] = ['id' => "{$lessonId}-{$head[1]}", 'objective' => $head[2], 'kind' => ['ar' => $kar, 'en' => $ken], 'side' => [], 'evidence' => [], 'last' => null];
            $ci = count($cards) - 1;
            continue;
        }
        if ($ci < 0) continue;
        if (preg_match('/مراجعة بعد|^Review after/u', $text) === 1) {
            $ci = -1;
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
        $out[] = $body;
    }
    return [$out, array_merge($problems, axDuplicates(array_column($cards, 'id'), 'card id appears more than once'))];
}

// ---------- quiz ----------

function academyParseQuiz(array $lines, string $lessonId): array
{
    $L = axQ($lessonId);
    foreach ($lines as [, $t]) {
        if (axM("/^(?:{$L}-)?Q\\d{2}\\s*[|•]\\s*O(?:BJ)?\\d+\\b/", $t) !== null) return axQuizWords($lines, $lessonId);
    }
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
        $fix = axM('/^تصحيح:\s*(.*)$/', $text);
        $ev = axM('/^(?:الدليل|الدليلان|الأدلة)\s+(.*)$/', $text);
        if ($opt !== null) {
            $questions[$ci]['options'][] = ['id' => $opt[1], 'text' => axLocal($opt[2])];
        } elseif ($key !== null) {
            $questions[$ci]['answer'] = $key[1];
            [$ar, $en] = axSplitBilingual(preg_replace('/^صواب:\s*/u', '', $key[2]));
            $questions[$ci]['feedback']['correct'] = ['ar' => $ar, 'en' => preg_replace('/^Correct:\s*/u', '', $en)];
        } elseif ($fix !== null) {
            [$ar, $en] = axSplitBilingual($fix[1]);
            $questions[$ci]['feedback']['incorrect'] = ['ar' => $ar, 'en' => preg_replace('/^Try again:\s*/u', '', $en)];
        } elseif ($ev !== null) {
            preg_match_all("/{$L}-E\\d{2}/u", $text, $e);
            $questions[$ci]['evidence'] = $e[0];
        } elseif (!isset($questions[$ci]['prompt'])) {
            [$ar, $en] = axSplitBilingual($text);
            $questions[$ci]['prompt'] = ['ar' => $ar, 'en' => $en];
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
    $side['ar'] = axStrip(preg_replace('/^(?:صواب|عند الخطأ|إذا أصاب [A-Z]\d+|إذا أخطأ [A-Z]\d+):\s*/u', '', $side['ar'], 1));
    $side['en'] = axStrip(preg_replace('/^(?:Correct|Recheck|Locate)[^:]*:\s*/u', '', $side['en'], 1));
    return $side;
}

/** @return array{0:?array,1:list<string>,2:list<string>} [activity, unparsed, problems] */
function academyParseActivity(array $lines, string $lessonId): array
{
    $L = axQ($lessonId);
    $act = null;
    $unparsed = $problems = $items = $instructions = $completion = [];
    $cats = $key = $fb = $ev = [];
    $curItem = null;
    $section = '';
    foreach ($lines as [$style, $text]) {
        $text = axStrip($text);
        if ($text === '') continue;
        if ($style === 'TITLE' && $act === null) continue;
        $m = axM("/^({$L}-A\\d{2})\\b(.*)$/", $text);
        if ($m !== null && $act === null) {
            $act = ['id' => $m[1], 'lessonId' => $lessonId];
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
                if (preg_match('/^(?:O|OBJ)\d+(?:\s*[\/،,]\s*(?:O|OBJ)\d+)*$/u', $label) === 1) {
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
            $section = preg_match('/مفتاح|Key|key/u', $text) === 1 ? 'key' : (preg_match('/فئات|Categories/u', $text) === 1 ? 'cats' : 'body');
            continue;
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
        if ($curItem !== null && $curItem !== '' && $section === 'key' && preg_match('/^(?:صواب|عند الخطأ):/u', $text) === 1) {
            $side = str_starts_with($text, 'صواب:') ? 'correct' : 'incorrect';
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
        if (($it = axM('/^([A-Z]{1,2}\d+)\s*•\s*(.*)$/', $text)) !== null) {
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
    $act['instructions'] = $instructions !== [] ? axBi(implode(' ', $instructions)) : ['ar' => '', 'en' => ''];
    $act['items'] = $items;
    if ($cats !== []) {
        $act['categories'] = [];
        foreach ($cats as $k => $v) $act['categories'][] = ['id' => (string) $k, 'text' => $v];
    }
    $act['key'] = $key;
    foreach ($ev as $k => $v) $act['itemEvidence'][$k] = $v;
    if ($fb !== []) {
        $act['feedback'] = [];
        foreach ($fb as $k => $v) foreach ($v as $s => $t) $act['feedback'][$k][$s] = axStripLabels($t);
    }
    if ($completion !== []) $act['completion'] = implode(' ', $completion);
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
function academyParseEvidence(array $lines, string $lessonId): array
{
    $L = axQ($lessonId);
    $entries = [];
    $register = $studies = $xrefs = $notes = $unparsed = [];
    $curEntry = null;
    $curStudy = null;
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
            if (preg_match('/سجل المصادر|مواضع المصادر|Source register|References/u', $text) === 1) $section = 'register';
            elseif (preg_match('/خريطة|Cross-reference|Mapping/u', $text) === 1) $section = 'xref';
            elseif (preg_match('/قراءة موجّهة|Guided reading|دراسة حالة|Case|نسبة الأقوال|Attribution/u', $text) === 1) $section = 'study';
            elseif (preg_match('/الأدلة|Evidence|النصوص|مقارنة|Compare|ملف الطالب|Source packet|المسألة/u', $text) === 1) $section = 'entries';
            else $section = 'other';
            continue;
        }
        foreach (preg_split("/\\s+(?={$L}-[ESCIO]\\d{2}\\s*•)/u", $text) as $seg) {
            $seg = axStrip($seg);
            if ($seg === '') continue;
            $m = axM("/^(?:{$L}-)?E(\\d{2})\\s*[•|]\\s*(.*)$/", $seg);
            if ($m !== null && in_array($section, ['entries', 'other', 'study'], true)) {
                $eid = "{$lessonId}-E{$m[1]}";
                $entries[$eid] ??= ['id' => $eid, 'parts' => []];
                $entries[$eid]['parts'][] = ['label' => $m[2], 'text' => []];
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
    $out = [];
    foreach ($entries as $e) {
        $blob = implode(' ', array_map(static fn(array $p): string => $p['label'] . ' ' . implode(' ', $p['text']), $e['parts']));
        $e['urls'] = axUrls($blob);
        preg_match_all('/(?<![A-Za-z0-9-])SRC-[A-Z0-9]+(?![A-Za-z0-9-])|(?<![A-Za-z0-9-])S\d{2}(?![A-Za-z0-9-])/u', $blob, $codes);
        $unique = array_values(array_unique($codes[0]));
        sort($unique);
        $e['sourceCodes'] = $unique;
        $out[] = $e;
    }
    return [['entries' => $out, 'register' => $register, 'studies' => $studies, 'crossReferences' => $xrefs, 'notes' => $notes], $unparsed, $problems];
}
