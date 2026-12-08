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
    $labels = '(?:التفسير\s*\/\s*Correct|عند الخطأ\s*\/\s*Incorrect|عند الخطأ|الصواب|صواب|صحيح|خطأ|Correct|Incorrect|Try again|Retry)\s*:';
    $parts = preg_split('/(' . $labels . ')/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $fb = [];
    $put = static function (string $kind, bool $englishOnly, string $body) use (&$fb): void {
        $body = axStrip($body);
        if ($body === '') return;
        $pair = $englishOnly ? ['ar' => '', 'en' => $body] : axgBi($body);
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

/** Leading metadata of a record head: objectives, evidence and a skill word, separated by | • or a full stop. */
function axgMeta(string $s, string $lessonId, bool $promptFollows): array
{
    $meta = ['objective' => null, 'evidence' => [], 'skill' => null, 'rest' => ''];
    $s = ltrim($s, " \t|•:-");
    while ($s !== '') {
        if (preg_match('/^(O\d+(?:\s*[\/,،–—-]\s*O\d+)*)(?:\s*[|•.]\s*|\s+|$)/u', $s, $m) === 1) {
            $meta['objective'] ??= preg_replace('/\s+/u', '', $m[1]);
        } elseif (preg_match('/^(E\d{2}(?:\s*[\/,،–—-]\s*E\d{2})*)(?:\s*[|•.]\s*|\s+|$)/u', $s, $m) === 1) {
            $meta['evidence'] = array_values(array_unique(array_merge($meta['evidence'], axgEvidence($m[1], $lessonId))));
        } elseif ($meta['skill'] === null && preg_match('/^([^|•؟?]{1,48}?)\s*[|•]\s*/u', $s, $m) === 1) {
            $meta['skill'] = axgBi($m[1]);
        } elseif ($meta['skill'] === null && preg_match('/^([a-z][a-z_ ]{1,30})\.\s+/u', $s, $m) === 1) {
            $meta['skill'] = ['ar' => '', 'en' => axStrip($m[1])];
        } else break;
        $s = ltrim(substr($s, strlen($m[0])), " \t|•");
    }
    // A short last segment with no question in it, followed by the prompt on its own line, is the skill.
    if ($promptFollows && $meta['skill'] === null && $s !== '' && preg_match('/[؟?]/u', $s) !== 1 && mb_strlen($s) <= 48) {
        $meta['skill'] = axgBi($s);
        $s = '';
    }
    $meta['rest'] = $s;
    return $meta;
}

/** Options written as lettered lines, as `a: … b: …`, or as `A … ; B … ; C …` (the last such run in the text). */
function axgOptions(string $text): ?array
{
    $clean = static fn(string $s): array => axgBi(preg_replace('/[\s.;؛,،]+$/u', '', axStrip($s)) ?? $s);
    $lines = explode("\n", $text);
    $opts = $keep = [];
    foreach ($lines as $line) {
        if (preg_match('/^([A-Da-d])\s*(?:—|–|-|:|\)|\.)\s+(.+)$/u', axStrip($line), $m) === 1) $opts[] = ['id' => $m[1], 'text' => $clean($m[2])];
        else $keep[] = $line;
    }
    if (count($opts) >= 2) return [$opts, axStrip(implode("\n", $keep))];
    $flat = preg_replace('/\s+/u', ' ', $text) ?? $text;
    if (preg_match('/(?:^|\s)([aA]):\s/u', $flat, $m, PREG_OFFSET_CAPTURE) === 1) {
        $start = $m[0][1];
        $parts = preg_split('/(?:^|\s)([a-dA-D]):\s+/u', substr($flat, $start), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $opts = [];
        for ($i = 0; $i + 1 < count($parts); $i += 2) $opts[] = ['id' => $parts[$i], 'text' => $clean($parts[$i + 1])];
        if (count($opts) >= 2) return [$opts, axStrip(substr($flat, 0, $start))];
    }
    if (preg_match_all('/(?:^|\s)A\s+/u', $flat, $all, PREG_OFFSET_CAPTURE) > 0) {
        foreach (array_reverse($all[0]) as [, $pos]) {
            $tail = substr($flat, $pos);
            if (preg_match('/^\s*A\s+.+?\s*[;؛]\s*B\s+/su', $tail) !== 1) continue;
            $opts = [];
            foreach (preg_split('/\s*[;؛]\s*(?=[B-D]\s)/u', axStrip($tail)) ?: [] as $part) {
                if (preg_match('/^([A-D])\s+(.+)$/su', $part, $o) !== 1) return null;
                $opts[] = ['id' => $o[1], 'text' => $clean($o[2])];
            }
            return [$opts, axStrip(substr($flat, 0, $pos))];
        }
    }
    return null;
}

/** @return array{0:array,1:list<array>,2:list<string>}|null */
function axGenericQuiz(array $lines, string $lessonId): ?array
{
    $L = axQ($lessonId);
    $head = "/^(?:{$L}-)?Q(\\d{2})(?![0-9])(.*)$/u";
    $end = "/^(?:(?:{$L}-)?(?:[RIAF]\\d{2}(?![0-9])|QUIZ\\b)|FLASHCARDS\\b|Case model\\b|completion_mode\\b|(?:Full key|المفتاح|Key)\\s*:?\\s*[A-Da-d]\\s*[,،])/u";
    $header = [];
    $blocks = [];
    $aggregate = null;
    $cur = -1;
    foreach ($lines as [$style, $raw]) {
        $t = axStrip(str_replace('\\_', '_', $raw));
        if ($t === '' || $style === 'TITLE') continue;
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
        $key = null;
        if (preg_match('/(?:^|[\s.])(?:answer_key\s*=\s*|Key\s*[:=]?\s*|المفتاح\s*[:=]?\s*|الإجابة(?: الصحيحة)?\s*[:=]\s*)([A-Da-d])(?![\p{L}\d])\.?/u', $text, $k, PREG_OFFSET_CAPTURE) === 1) {
            $key = $k[1][0];
            $after = substr($text, $k[0][1] + strlen($k[0][0]));
            $text = substr($text, 0, $k[0][1]);
            if (preg_match('/^\s*((?:E\d{2}(?:\s*[,،\/–—-]\s*)?)+)\.?/u', $after, $ev) === 1) {
                $q['evidence'] = axgEvidence($ev[1], $lessonId);
                $after = substr($after, strlen($ev[0]));
            }
            $q['feedback'] = axgFeedback(preg_replace('/\s+/u', ' ', $after) ?? $after);
        }
        $parts = explode("\n", $text, 2);
        $meta = axgMeta($parts[0], $lessonId, isset($parts[1]));
        $body = axStrip($meta['rest'] . (isset($parts[1]) ? "\n" . $parts[1] : ''));
        $opt = axgOptions($body);
        if ($opt === null) {
            $problems[] = "{$id}: fewer than two options read";
            $prompt = $body;
        } else {
            [$q['options'], $prompt] = $opt;
        }
        if ($meta['objective'] !== null) $q['objective'] = $meta['objective'];
        if ($meta['skill'] !== null) $q['skill'] = $meta['skill'];
        $q['evidence'] = array_values(array_unique(array_merge($meta['evidence'], $q['evidence'])));
        $q['prompt'] = axgBi(preg_replace('/\s*\n\s*/u', ' ', $prompt) ?? $prompt);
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
        if ($pass === null && preg_match('/(?:النجاح|نجاح|pass(?:es)?|threshold)\D{0,12}?([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)|([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)\s*(?:passes|للنجاح)/iu', $t, $m) === 1) {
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
    $end = "/^(?:(?:{$L}-)?(?:[QIA]\\d{2}(?![0-9])|QUIZ\\b)|FLASHCARDS\\b|All short IDs\\b|(?:جدول المراجعة|المراجعة|مراجعة|مواعيد المراجعة|Review schedule|Review after|Review according)\\b)/u";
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
        $sides = null;
        if (preg_match("/^(.*?){$front}\\s*(.*?)\\s*{$back}\\s*(.*)$/su", $flat, $m) === 1) {
            $sides = [$m[1], $m[2], $m[3]];
        } else {
            $segments = array_map('axStrip', explode('|', $flat));
            $bi = array_keys(array_filter($segments, static fn(string $s): bool => str_contains($s, ' / ')));
            if (count($bi) >= 2) {
                $f = $bi[count($bi) - 2]; $k = $bi[count($bi) - 1];
                if ($k === $f + 1 && $k === count($segments) - 1) $sides = [implode(' | ', array_slice($segments, 0, $f)), $segments[$f], $segments[$k]];
            }
        }
        if ($sides === null) { $problems[] = "{$id}: front and back not found"; continue; }
        $meta = axgMeta($sides[0], $lessonId, false);
        $card = ['id' => $id, 'front' => axgBi($sides[1]), 'back' => axgBi(preg_replace('/[\s.]+$/u', '', $sides[2]) ?? $sides[2]), 'evidence' => $meta['evidence']];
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
