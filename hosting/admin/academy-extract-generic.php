<?php
declare(strict_types=1);

/*
 * Generic block readers for quizzes and review cards (owner brief 2026-12-08, Phase 3).
 *
 * A record starts at its id (`Q01`, `<lesson>-Q01`, `R01`, `<lesson>-R01`) and runs to the next record or a
 * closing note. Inside a record the reader looks for the parts every layout has, whatever their order or line
 * breaks: metadata (objective O#, evidence E##, a skill word), a bilingual prompt, lettered options, one key
 * (`Key A`, `answer_key=A`, `المفتاح A`) and labelled feedback. Nothing is invented: a part not written in the
 * document stays missing and is reported. These readers are used only when the layout readers in
 * academy-extract.php could not read a document (see academyParseQuiz / academyParseFlashcards), so documents
 * that already import are never read differently. tool/academy/extract_docs.py has the same functions.
 */

/** Lesson-qualified evidence ids, with ranges (E01–E04) expanded. */
function axgEvidence(string $text, string $lessonId): array
{
    $text = preg_replace_callback('/\bE(\d{2})\s*[–—-]\s*E(\d{2})\b/u', static function (array $r): string {
        $a = (int) $r[1]; $b = (int) $r[2];
        if ($b < $a || $b - $a > 30) return $r[0];
        return implode('/', array_map(static fn(int $i): string => sprintf('E%02d', $i), range($a, $b)));
    }, $text) ?? $text;
    preg_match_all('/\bE\d{2}\b/u', $text, $m);
    return array_values(array_unique(array_map(static fn(string $id): string => "{$lessonId}-{$id}", $m[0])));
}

/** Arabic/English: ' / ' (or ' | '), else after the Arabic question mark, else at the first Latin word after Arabic. */
function axgBi(string $text): array
{
    $text = axStrip($text);
    foreach ([' / ', ' | '] as $sep) {
        if (!str_contains($text, $sep)) continue;
        [$ar, $en] = explode($sep, $text, 2);
        if (axStrip($ar) !== '' && axStrip($en) !== '') return ['ar' => axStrip($ar), 'en' => axStrip($en)];
    }
    if (preg_match('/^(.*?[؟?])\s+([A-Za-z“"‘\'].*)$/su', $text, $m) === 1 && preg_match('/[\x{0600}-\x{06FF}]/u', $m[1]) === 1) {
        return ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
    }
    [$ar, $en] = axSplitMixed($text);
    return ['ar' => $ar, 'en' => $en];
}

/** Labelled feedback: text before any label explains the correct answer. */
function axgFeedback(string $text): array
{
    $text = axStrip($text);
    if ($text === '') return [];
    $labels = '(?:التفسير\s*\/\s*Correct|عند الخطأ\s*\/\s*Incorrect|عند الخطأ|الصواب|صواب|صحيح|خطأ|Correct feedback|Incorrect feedback|Correct|Incorrect|Try again|Retry)\s*:';
    $parts = preg_split('/(' . $labels . ')/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $fb = [];
    $put = static function (string $kind, bool $englishOnly, string $body) use (&$fb): void {
        $body = axStrip(preg_replace('/\s*\/\s*$/u', '', $body) ?? $body);
        if ($body === '') return;
        // An English label over a bilingual body (`Correct feedback: نص. / Text.`) still splits.
        $pair = $englishOnly && preg_match('/[\x{0600}-\x{06FF}]/u', $body) !== 1 ? ['ar' => '', 'en' => $body] : axgBi($body);
        foreach (['ar', 'en'] as $l) if ($pair[$l] !== '' && ($fb[$kind][$l] ?? '') === '') $fb[$kind][$l] = $pair[$l];
    };
    $put('correct', false, $parts[0]);
    for ($i = 1; $i + 1 < count($parts); $i += 2) {
        $kind = preg_match('/خطأ|Incorrect|Try again|Retry/u', $parts[$i]) === 1 ? 'incorrect' : 'correct';
        $put($kind, preg_match('/^(?:Correct|Incorrect|Try again|Retry)/u', $parts[$i]) === 1, $parts[$i + 1]);
    }
    foreach ($fb as $k => $v) $fb[$k] = $v + ['ar' => '', 'en' => ''];
    ksort($fb);
    return $fb;
}

/** Leading metadata of a record head: objectives (O1, OBJ1), evidence, references to cases or activity items, descriptive
 * fields and a skill word, separated by | • : — or a full stop. */
function axgMeta(string $s, string $lessonId, bool $promptFollows): array
{
    $meta = ['objective' => null, 'evidence' => [], 'skill' => null, 'rest' => ''];
    $sep = '(?:\s*[|•.:—–]\s*|\s+|$)';
    $s = preg_replace('/^[\s|•:—–-]+/u', '', $s) ?? $s;
    while ($s !== '') {
        if (preg_match('/^((?:OBJ|O)\d+(?:\s*[\/,،–—-]\s*(?:OBJ|O)?\d+)*)' . $sep . '/u', $s, $m) === 1) {
            $meta['objective'] ??= preg_replace('/\s+/u', '', $m[1]);
        } elseif (preg_match('/^(E\d{2}(?:\s*[\/,،–—-]\s*E\d{2})*)' . $sep . '/u', $s, $m) === 1) {
            $meta['evidence'] = array_values(array_unique(array_merge($meta['evidence'], axgEvidence($m[1], $lessonId))));
        } elseif (preg_match('/^(?:[CA]\d{2}(?:-\d+)?)' . $sep . '/u', $s, $m) === 1) {
            // A reference to a case or an activity item: kept out of the prompt, not a record field.
        } elseif (preg_match('/^(skill|tags?)\s*:\s*([^|]*?)\s*(?:\||$)/iu', $s, $m) === 1) {
            if (strtolower($m[1]) === 'skill' && $meta['skill'] === null && $m[2] !== '') $meta['skill'] = axgBi($m[2]);
        } elseif (preg_match('/^(?:single|multiple)_choice\b' . $sep . '/u', $s, $m) === 1) {
            // The question type word; every generic question is single choice.
        } elseif ($meta['skill'] === null && preg_match('/^([a-z][a-z_ -]{1,30}?)\s+(?=E\d{2}\b)/u', $s, $m) === 1) {
            $meta['skill'] = ['ar' => '', 'en' => axStrip($m[1])];
        } elseif ($meta['skill'] === null && preg_match('/^([^|•؟?]{1,48}?)\s*[|•]\s*/u', $s, $m) === 1) {
            $meta['skill'] = axgBi($m[1]);
        } elseif ($meta['skill'] === null && preg_match('/^([a-z][a-z_ ]{1,30})\.\s+/u', $s, $m) === 1) {
            $meta['skill'] = ['ar' => '', 'en' => axStrip($m[1])];
        } else break;
        $s = preg_replace('/^[\s|•]+/u', '', substr($s, strlen($m[0]))) ?? '';
    }
    // A short last segment with no question in it, followed by the prompt on its own line, is the skill (or the
    // English half of an Arabic skill written before it: `فهم | Understanding`).
    if ($promptFollows && $s !== '' && preg_match('/[؟?]/u', $s) !== 1 && mb_strlen($s) <= 48) {
        if ($meta['skill'] === null) { $meta['skill'] = axgBi($s); $s = ''; }
        elseif ($meta['skill']['en'] === '' && preg_match('/^[A-Za-z][A-Za-z \-]*$/u', $s) === 1) { $meta['skill']['en'] = $s; $s = ''; }
    }
    $meta['rest'] = preg_replace('/^[\s|•:—–-]+/u', '', $s) ?? $s;
    return $meta;
}

/** One side of an option or card: a value with no words (a number, a formula) reads the same in both languages. */
function axgSide(string $s): array
{
    $s = preg_replace('/[\s.;؛,،]+$/u', '', axStrip($s)) ?? $s;
    if (preg_match('/[\x{0600}-\x{06FF}]/u', $s) !== 1 && preg_match('/[A-Za-z]{2}/u', $s) !== 1) return ['ar' => $s, 'en' => $s];
    return axgBi($s);
}

/**
 * Options written as lettered lines (`a — …`, `a: …`, or `a …` when the lines run a, b, c in order), as `a: … b: …`,
 * as `A … ; B … ; C …` (the run after the prompt's question mark, else the last such run), or as bare values
 * (`A 60000 B 50000 C 70000`).
 */
function axgOptions(string $text): ?array
{
    $lines = explode("\n", $text);
    $opts = $keep = [];
    foreach ($lines as $line) {
        if (preg_match('/^([A-Da-d])\s*(?:—|–|-|:|\)|\.)\s+(.+)$/u', axStrip($line), $m) === 1) $opts[] = ['id' => $m[1], 'text' => axgSide($m[2])];
        else $keep[] = $line;
    }
    if (count($opts) >= 2) return [$opts, axStrip(implode("\n", $keep))];
    // `a text` lines: the last run of consecutive lines lettered a, b, c… in order.
    $run = $best = [];
    foreach ($lines as $i => $line) {
        $ok = preg_match('/^([A-Da-d])\s+(\S.*)$/u', axStrip($line), $m) === 1;
        $prev = $run === [] ? null : $run[count($run) - 1];
        if ($ok && $prev !== null && $prev[0] === $i - 1 && ord($m[1]) === ord($prev[1]) + 1) { $run[] = [$i, $m[1], $m[2]]; }
        elseif ($ok && in_array($m[1], ['A', 'a'], true)) { $run = [[$i, $m[1], $m[2]]]; }
        else $run = [];
        if (count($run) >= 2) $best = $run;
    }
    if ($best !== []) {
        $taken = array_column($best, 0);
        $keep = array_values(array_diff_key($lines, array_flip($taken)));
        return [array_map(static fn(array $r): array => ['id' => $r[1], 'text' => axgSide($r[2])], $best), axStrip(implode("\n", $keep))];
    }
    $flat = preg_replace('/\s+/u', ' ', $text) ?? $text;
    if (preg_match('/(?:^|\s)([aA]):\s/u', $flat, $m, PREG_OFFSET_CAPTURE) === 1) {
        $start = $m[0][1];
        $parts = preg_split('/(?:^|\s)([a-dA-D]):\s+/u', substr($flat, $start), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $opts = [];
        for ($i = 0; $i + 1 < count($parts); $i += 2) $opts[] = ['id' => $parts[$i], 'text' => axgSide($parts[$i + 1])];
        if (count($opts) >= 2) return [$opts, axStrip(substr($flat, 0, $start))];
    }
    foreach (['A' => 'B-D', 'a' => 'b-d'] as $first => $range) {
        $second = $range[0];
        if (preg_match_all('/(?:^|\s)' . $first . '\s+/u', $flat, $all, PREG_OFFSET_CAPTURE) === 0) continue;
        $afterQuestion = $others = [];
        foreach ($all[0] as [, $pos]) {
            if (preg_match('/[?؟:]\s*$/u', substr($flat, 0, $pos + 1)) === 1) $afterQuestion[] = $pos; else $others[] = $pos;
        }
        foreach ([...array_reverse($afterQuestion), ...array_reverse($others)] as $pos) {
            $tail = substr($flat, $pos);
            if (preg_match('/^\s*' . $first . '\s+.+?\s*[;؛]\s*' . $second . '\s+/su', $tail) !== 1) continue;
            $opts = [];
            foreach (preg_split('/\s*[;؛]\s*(?=[' . $range . ']\s)/u', axStrip($tail)) ?: [] as $part) {
                if (preg_match('/^([' . $first . $range . '])\s+(.+)$/su', $part, $o) !== 1) return null;
                $opts[] = ['id' => $o[1], 'text' => axgSide($o[2])];
            }
            return [$opts, axStrip(substr($flat, 0, $pos))];
        }
    }
    if (preg_match('/(?:^|\s)([Aa])\s+([^\s\p{L}]+)\s+([Bb])\s+([^\s\p{L}]+)(?:\s+([Cc])\s+([^\s\p{L}]+))?(?:\s+([Dd])\s+([^\s\p{L}]+))?\s*\.?\s*$/u', $flat, $m, PREG_OFFSET_CAPTURE) === 1) {
        $opts = [];
        for ($i = 1; $i + 1 < count($m); $i += 2) if (($m[$i][0] ?? '') !== '') $opts[] = ['id' => $m[$i][0], 'text' => axgSide($m[$i + 1][0])];
        return [$opts, axStrip(substr($flat, 0, $m[0][1]))];
    }
    return null;
}

/** @return array{0:array,1:list<array>,2:list<string>}|null */
function axGenericQuiz(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $head = "/^(?:{$L}-)?Q(\\d{2})(?![0-9])(.*)$/u";
    $end = "/^(?:(?:{$L}-)?(?:[RIAF]\\d{2}(?![0-9])|QUIZ\\b)|FLASHCARDS\\b|Flashcards\\b|Case model\\b|completion_mode\\b|review_status\\b|Blueprint\\b|(?:Full key|المفتاح|Key)\\s*:?\\s*[A-Da-d]\\s*[,،])/u";
    $header = [];
    $blocks = [];
    $aggregate = null;
    $cur = -1;
    foreach ($lines as [$style, $raw]) {
        $t = axStrip(str_replace('\\_', '_', $raw));
        if ($t === '' || $style === 'TITLE') continue;
        // An option written with its question id (`<lesson>-Q01-A: …`) is the lettered option `A: …`.
        $t = preg_replace("/^(?:{$L}-)?Q\\d{2}-([A-Da-d])\\s*:/u", '$1:', $t) ?? $t;
        if (preg_match('/^(?:Full key|المفتاح)\s*:?\s*([A-Da-d](?:\s*[,،]\s*[A-Da-d])+)/u', $t, $k) === 1) {
            $aggregate = preg_split('/\s*[,،]\s*/u', $k[1]);
            $cur = -1;
            continue;
        }
        if (preg_match($head, $t, $m) === 1) {
            $blocks[] = ['num' => $m[1], 'head' => $m[2], 'lines' => []];
            $cur = count($blocks) - 1;
            continue;
        }
        if ($cur < 0) { if ($blocks === []) $header[] = $t; continue; }
        if (preg_match($end, $t) === 1) { $cur = -1; continue; }
        // A second key line after the question's own key is a closing note, not part of the question.
        $isKey = preg_match('/^(?:answer_key\s*=|Key\s*[:=]?\s*[A-Da-d]\b|المفتاح\s*[:=]?\s*[A-Da-d]\b)/u', $t) === 1;
        if ($isKey && preg_match('/(?:answer_key\s*=|\bKey\s*[:=]?\s*[A-Da-d]\b|المفتاح\s*[:=]?\s*[A-Da-d]\b)/u', implode("\n", [$blocks[$cur]['head'], ...$blocks[$cur]['lines']])) === 1) { $cur = -1; continue; }
        $blocks[$cur]['lines'][] = $t;
    }
    if ($blocks === []) return null;
    $questions = $problems = [];
    foreach ($blocks as $b) {
        $id = "{$lessonId}-Q{$b['num']}";
        $text = $b['head'] . ($b['lines'] !== [] ? "\n" . implode("\n", $b['lines']) : '');
        $q = ['id' => $id, 'type' => 'multiple_choice', 'options' => [], 'feedback' => [], 'evidence' => []];
        $key = $after = null;
        $keyRe = '/(?:^|[\s.])(?:answer_key\s*=\s*|Answer\s+key\s*[:=]\s*|Answer\s*:\s*(?:' . $L . '-)?(?:Q\d{2}-)?|Key\s*[:=]?\s*|المفتاح\s*[:=]?\s*|الإجابة(?: الصحيحة)?\s*[:=]\s*)([A-Da-d])(?![\p{L}\d])\.?/u';
        if (preg_match($keyRe, $text, $k, PREG_OFFSET_CAPTURE) === 1) {
            $key = $k[1][0];
            $after = substr($text, $k[0][1] + strlen($k[0][0]));
            $text = substr($text, 0, $k[0][1]);
        }
        $read = static function (string $text) use ($lessonId): array {
            $parts = explode("\n", $text, 2);
            $meta = axgMeta($parts[0], $lessonId, isset($parts[1]));
            $body = axStrip($meta['rest'] . (isset($parts[1]) ? "\n" . $parts[1] : ''));
            return [$meta, $body, axgOptions($body)];
        };
        [$meta, $body, $opt] = $read($text);
        // A key written as a bare letter after the last option (`… c الثالث / third. a؛ السبب.`) counts only when
        // the text before it reads as options that include that letter.
        if ($key === null && preg_match_all('/\.\s+([A-Da-d])\s*(?:[؛;.](?=\s|$)|$)/u', $text, $bare, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($bare as $b2) {
                $before = substr($text, 0, $b2[0][1] + 1);
                [$m2, $body2, $opt2] = $read($before);
                if ($opt2 === null || !in_array($b2[1][0], array_column($opt2[0], 'id'), true)) continue;
                [$key, $meta, $body, $opt] = [$b2[1][0], $m2, $body2, $opt2];
                $after = substr($text, $b2[0][1] + strlen($b2[0][0]));
                break;
            }
        }
        if ($after !== null) {
            $after = preg_replace('/^\s*\|?\s*alternatives\s*:\s*none\b\.?/iu', '', $after) ?? $after;
            if (preg_match('/^\s*((?:E\d{2}(?:\s*[,،\/–—-]\s*)?)+)\.?/u', $after, $ev) === 1) {
                $q['evidence'] = axgEvidence($ev[1], $lessonId);
                $after = substr($after, strlen($ev[0]));
            }
            if (preg_match('/(?:^|\s)Evidence\s*:\s*((?:E\d{2}(?:\s*[,،\/–—-]\s*|\s+)?)+)\.?/u', $after, $ev) === 1) {
                $q['evidence'] = array_values(array_unique(array_merge($q['evidence'], axgEvidence($ev[1], $lessonId))));
                $after = str_replace($ev[0], ' ', $after);
            }
            $q['feedback'] = axgFeedback(preg_replace('/\s+/u', ' ', $after) ?? $after);
        }
        if ($opt === null) {
            $problems[] = "{$id}: fewer than two options read";
            $prompt = $body;
        } else {
            [$q['options'], $prompt] = $opt;
        }
        if ($meta['objective'] !== null) $q['objective'] = $meta['objective'];
        if ($meta['skill'] !== null) $q['skill'] = $meta['skill'];
        $q['evidence'] = array_values(array_unique(array_merge($meta['evidence'], $q['evidence'])));
        $pl = explode("\n", $prompt);
        $q['prompt'] = count($pl) === 2 && preg_match('/[\x{0600}-\x{06FF}]/u', $pl[0]) === 1 && preg_match('/[\x{0600}-\x{06FF}]/u', $pl[1]) !== 1
            ? ['ar' => axStrip($pl[0]), 'en' => axStrip($pl[1])] : axgBi(preg_replace('/\s*\n\s*/u', ' ', $prompt) ?? $prompt);
        if ($key !== null) $q['answer'] = $key;
        $ids = array_column($q['options'], 'id');
        if ($key === null) $problems[] = "{$id}: no answer found";
        elseif ($opt !== null && !in_array($key, $ids, true)) $problems[] = "{$id}: key {$key} is not one of its options";
        if (count(array_unique($ids)) !== count($ids)) $problems[] = "{$id}: option id repeated";
        // An option may be Arabic only (a Quranic or hadith wording); the prompt is written in both languages.
        if ($q['prompt']['ar'] === '' || $q['prompt']['en'] === '') $problems[] = "{$id}: the prompt is missing its Arabic or English text";
        foreach ($q['options'] as $o) if ($o['text']['ar'] === '') { $problems[] = "{$id}: option {$o['id']} has no Arabic text"; break; }
        $questions[] = $q;
    }
    $pass = $total = $declared = null;
    foreach ($header as $t) {
        if ($pass === null && preg_match('/(?:النجاح|نجاح|pass(?:es)?|threshold)\D{0,12}?([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)|([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)\s*(?:passes|للنجاح|meets|(?:proposed\s+)?mastery)/iu', $t, $m) === 1) {
            $pass = axDigits(($m[1] ?? '') !== '' ? $m[1] : $m[3]);
            $total = axDigits(($m[2] ?? '') !== '' ? $m[2] : $m[4]);
        }
        if ($declared === null && preg_match('/\b(\d+)\s*×\s*1\b|\b(\d+)\s+(?:single[- ]choice\s+)?questions\b/u', $t, $m) === 1) {
            $declared = (int) (($m[1] ?? '') !== '' ? $m[1] : $m[2]);
        }
    }
    $n = count($questions);
    if ($pass === null) $problems[] = 'pass mark not found in the quiz header';
    elseif ($total !== $n || $pass < 1 || $pass > $n) $problems[] = "the pass mark {$pass}/{$total} does not agree with the {$n} questions read";
    if ($declared !== null && $declared !== $n) $problems[] = "the quiz header declares {$declared} questions but {$n} were read";
    if ($aggregate !== null) {
        $keys = array_map(static fn(array $q): string => (string) ($q['answer'] ?? ''), $questions);
        if ($aggregate !== $keys) $problems[] = 'the summary key does not agree with the keys of the questions';
    }
    $problems = array_merge($problems, axDuplicates(array_column($questions, 'id'), 'question id appears more than once'));
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => array_column($questions, 'id'), 'questionCount' => $n];
    if ($pass !== null) $quiz['passMark'] = $pass;
    return [$quiz, $questions, $problems];
}

/** @return array{0:list<array>,1:list<string>}|null */
function axGenericFlashcards(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $head = "/^(?:{$L}-)?([RF])(\\d{2})(?![0-9])(.*)$/u";
    $end = "/^(?:(?:{$L}-)?(?:[QIA]\\d{2}(?![0-9])|QUIZ\\b)|FLASHCARDS\\b|All short IDs\\b|review_status\\b|(?:جدول المراجعة|المراجعة|مراجعة|مواعيد المراجعة|جدولة|الإجمالي|معرف كامل|Review schedule|Review after|Review according|Total)\\b)/u";
    $blocks = [];
    $cur = -1;
    foreach ($lines as [$style, $raw]) {
        $t = axStrip($raw);
        if ($t === '' || $style === 'TITLE') continue;
        if (preg_match($head, $t, $m) === 1) {
            $blocks[] = ['letter' => $m[1], 'num' => $m[2], 'text' => $m[3]];
            $cur = count($blocks) - 1;
            continue;
        }
        if ($cur < 0) continue;
        if (preg_match($end, $t) === 1) { $cur = -1; continue; }
        $blocks[$cur]['text'] .= "\n" . $t;
    }
    if ($blocks === []) return null;
    $front = '(?:وجه\s*\/\s*Front|الوجه|وجه|الأمام|أمام|Front|س)\s*:';
    $back = '(?:ظهر\s*\/\s*Back|الظهر|ظهر|الخلف|خلف|Back|ج)\s*:';
    $cards = $problems = [];
    foreach ($blocks as $b) {
        $id = "{$lessonId}-{$b['letter']}{$b['num']}";
        $flat = axStrip(preg_replace('/\s*\n\s*/u', ' ', $b['text']) ?? $b['text']);
        // Forms written on the record's own line read that line only; a note on the lines after it is not the card.
        $first = axStrip(explode("\n", $b['text'])[0]);
        $sides = $qa = null;
        if (preg_match("/^(.*?){$front}\\s*(.*?)\\s*{$back}\\s*(.*)$/su", $flat, $m) === 1) {
            $sides = [$m[1], $m[2], $m[3]];
        }
        if ($sides === null && str_contains($flat, '|')) {
            $segments = array_map('axStrip', explode('|', $flat));
            $bi = array_keys(array_filter($segments, static fn(string $s): bool => str_contains($s, ' / ')));
            if (count($bi) >= 2) {
                $f = $bi[count($bi) - 2]; $k = $bi[count($bi) - 1];
                if ($k === $f + 1 && $k === count($segments) - 1) $sides = [implode(' | ', array_slice($segments, 0, $f)), $segments[$f], $segments[$k]];
            }
        }
        if ($sides === null && preg_match('/^(.*?)(?:^|\s)(?:ظهر\s*\/\s*Back|الظهر|ظهر|الخلف|خلف|Back)\s*:\s*(.*)$/su', $first, $m) === 1) {
            // Only the back is labelled: the front is what follows the metadata.
            $qa = [axgMeta($m[1], $lessonId, false), $m[2]];
        } elseif ($sides === null && preg_match('/[؟?]\s*[\/|]\s*[^?]*\?\s*(?:[—–-]\s*)?\S/u', $first) === 1) {
            // `front؟ / front? back / back`, with or without a dash before the back.
            $meta = axgMeta($first, $lessonId, false);
            if (preg_match('/^(.+?[؟?]\s*[\/|]\s*[^?؟]*?\?)\s*(?:[—–-]\s*)?(\S.*)$/su', $meta['rest'], $m) === 1) {
                $meta['rest'] = $m[1];
                $qa = [$meta, $m[2]];
            }
        }
        if ($qa !== null) {
            $meta = $qa[0];
            $card = ['id' => $id, 'front' => axgBi($meta['rest']), 'back' => axgSide(preg_replace('/[\s.]+$/u', '', $qa[1]) ?? $qa[1]), 'evidence' => $meta['evidence']];
            $meta['rest'] = '';
        } elseif ($sides === null) { $problems[] = "{$id}: front and back not found"; continue; }
        else {
            $meta = axgMeta($sides[0], $lessonId, false);
            $card = ['id' => $id, 'front' => axgBi($sides[1]), 'back' => axgBi(preg_replace('/[\s.]+$/u', '', $sides[2]) ?? $sides[2]), 'evidence' => $meta['evidence']];
        }
        if ($meta['objective'] !== null) $card['objective'] = $meta['objective'];
        $kind = $meta['skill'] ?? ($meta['rest'] !== '' ? axgBi(rtrim($meta['rest'], '.')) : null);
        if ($kind !== null) $card['kind'] = $kind;
        $ok = true;
        foreach (['front', 'back'] as $side) foreach (['ar', 'en'] as $lang) if ($card[$side][$lang] === '') {
            $ok = false; $problems[] = "{$id}: missing {$side} {$lang}";
        }
        if ($ok) $cards[] = $card;
    }
    return [$cards, array_merge($problems, axDuplicates(array_column($cards, 'id'), 'card id appears more than once'))];
}

/** The lesson title written at the top of an article next to the lesson id (`Title — INT-AQD-06`), when no line has the Title style. */
function axgArticleTitle(array $lines, string $lessonId): ?string
{
    foreach ($lines as [$style, $raw]) {
        $t = axStrip($raw);
        if ($t === '') continue;
        if (!str_contains($t, $lessonId) || mb_strlen($t) > 200) return null;
        $title = axStrip(preg_replace('/\s*[—–|:-]?\s*' . axQ($lessonId) . '\s*[—–|:-]?\s*/u', ' ', $t) ?? '');
        return $title === '' ? null : $title;
    }
    return null;
}
