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
        if (axStrip($ar) === '' || axStrip($en) === '') continue;
        // Written English first (`importance of rights / عظم الحق`): the sides are named by their script.
        if (preg_match('/[\x{0600}-\x{06FF}]/u', $ar) !== 1 && preg_match('/[\x{0600}-\x{06FF}]/u', $en) === 1 && preg_match('/[A-Za-z]/u', $en) !== 1) [$ar, $en] = [$en, $ar];
        return ['ar' => axStrip($ar), 'en' => axStrip($en)];
    }
    if (preg_match('/^(.*?[؟?])\s+([A-Za-z“"‘\'].*)$/su', $text, $m) === 1 && preg_match('/[\x{0600}-\x{06FF}]/u', $m[1]) === 1) {
        return ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
    }
    [$ar, $en] = axSplitMixed($text);
    // Text with no Arabic letter at all is English (`recall`), never the Arabic side.
    if ($en === '' && preg_match('/[\x{0600}-\x{06FF}]/u', $ar) !== 1 && preg_match('/[A-Za-z]{2}/u', $ar) === 1) return ['ar' => '', 'en' => $ar];
    return ['ar' => $ar, 'en' => $en];
}

const AXG_LABELS = '(?:التفسير\s*\/\s*Correct|عند الخطأ\s*\/\s*Incorrect|عند الخطأ|الصواب|صواب|صحيح|خطأ|Correct feedback|Incorrect feedback|Correct|Incorrect|Try again|Retry)\s*:';

/** A summary key after the questions: `المفتاح A,B,C`, `مفتاح نهائي B,A,C`, `المفتاح الثابت …`, `مراجعة المفاتيح: …`. */
const AXG_AGGREGATE = '/^(?:Full key|(?:ال)?مفتاح(?:\s+(?:نهائي|النهائي|الثابت|التجميع))?|مراجعة المفاتيح)\s*:?\s*([A-Da-d](?:\s*[,،\/]\s*[A-Da-d])+)(?![\p{L}\d])/u';

/** A line holding a question's key followed by more text (its feedback): what follows it closes the question. */
function axgKeyedLine(string $t): bool
{
    return preg_match('/(?:^|[\s.])(?:Key\s*[:=]?\s*(?:Q\d{2}(?:-T)?-)?|المفتاح\s*[:=]?\s*|answer_key\s*=\s*)[A-Da-d](?![\p{L}\d])\.?\s*\S/u', $t) === 1;
}

/** Labelled feedback: text before any label explains the correct answer. */
function axgFeedback(string $text): array
{
    $text = axStrip($text);
    if ($text === '') return [];
    $labels = AXG_LABELS;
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
    foreach ($fb as $k => $v) $fb[$k] = ['ar' => $v['ar'] ?? '', 'en' => $v['en'] ?? ''];
    ksort($fb);
    return $fb;
}

/** Leading metadata of a record head: objectives (O1, OBJ1), evidence, references to cases or activity items, descriptive
 * fields and a skill word, separated by | • : — or a full stop. */
function axgMeta(string $s, string $lessonId, bool $promptFollows): array
{
    $meta = ['objective' => null, 'evidence' => [], 'skill' => null, 'topic' => null, 'rest' => ''];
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
        } elseif ($meta['skill'] === null && preg_match('/^([^|•؟?]{1,48}?\s\|\s[^|•؟?]{1,48}?)\s*•\s*/u', $s, $m) === 1) {
            $meta['skill'] = axgBi($m[1]);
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
    // A bilingual skill (`تطبيق / auditory recognition (…)`) may be longer than a one-word skill.
    if ($promptFollows && $s !== '' && preg_match('/[؟?]/u', $s) !== 1
        && (mb_strlen($s) <= 48 || ($meta['skill'] === null && mb_strlen($s) <= 96 && preg_match('/^[^\/|]*[\x{0600}-\x{06FF}][^\/|]* \/ [A-Za-z][^\x{0600}-\x{06FF}]*$/u', $s) === 1))) {
        if ($meta['skill'] === null) { $meta['skill'] = axgBi($s); $s = ''; }
        elseif ($meta['skill']['en'] === '' && preg_match('/^[A-Za-z][A-Za-z \-]*$/u', $s) === 1) { $meta['skill']['en'] = $s; $s = ''; }
        // A tag after a complete skill (`معرفة / recall | neighborhood`) names the topic; it is not the prompt.
        elseif ($meta['skill']['ar'] !== '' && $meta['skill']['en'] !== '' && preg_match('/^[A-Za-z][A-Za-z \-]*$/u', $s) === 1) { $meta['topic'] = $s; $s = ''; }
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
    // `… ? A نص / text. B نص / text. C نص / text.`: after the prompt's question mark, letters in order, each
    // option closed by a full stop. A letter inside an option's text never starts one unless it is the next letter.
    foreach (['ABCD', 'abcd'] as $order) {
        if (preg_match('/[?؟]\s+(?=' . $order[0] . '\s)/u', $flat, $at, PREG_OFFSET_CAPTURE) !== 1) continue;
        $pos = $at[0][1] + strlen($at[0][0]);
        $tail = axStrip(substr($flat, $pos));
        $opts = [];
        for ($i = 0; $i < 4 && $tail !== ''; $i++) {
            $next = $i < 3 ? $order[$i + 1] : 'Z';
            if (preg_match('/^' . $order[$i] . '\s+(.+?)(?:\.\s+(?=' . $next . '\s)|\.?\s*$)/su', $tail, $o) !== 1) break;
            $opts[] = ['id' => $order[$i], 'text' => axgSide($o[1])];
            $tail = axStrip(substr($tail, strlen($o[0])));
        }
        if (count($opts) >= 2 && $tail === '') return [$opts, axStrip(substr($flat, 0, $pos))];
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
    // `Q05-T` is the written alternative of Q05 (an item that needs approved media); it is never counted with it.
    $head = "/^(?:{$L}-)?Q(\\d{2})(-T)?(?![0-9A-Za-z])(.*)$/u";
    $end = "/^(?:(?:{$L}-)?(?:[RIAF]\\d{2}(?![0-9])|QUIZ\\b)|FLASHCARDS\\b|Flashcards\\b|Case model\\b|completion_mode\\b|review_status\\b|Blueprint\\b|(?:Full key|المفتاح|Key)\\s*:?\\s*[A-Da-d]\\s*[,،])/u";
    $header = $footer = [];
    $blocks = [];
    $aggregate = null;
    $cur = -1;
    foreach ($lines as [$style, $raw]) {
        $t = axStrip(str_replace('\\_', '_', $raw));
        if ($t === '' || $style === 'TITLE') continue;
        // An option written with its question id (`<lesson>-Q01-A: …`) is the lettered option `A: …`.
        $t = preg_replace("/^(?:{$L}-)?Q\\d{2}-([A-Da-d])\\s*:/u", '$1:', $t) ?? $t;
        if (preg_match(AXG_AGGREGATE, $t, $k) === 1) {
            $aggregate = preg_split('/\s*[,،\/]\s*/u', $k[1]);
            if ($blocks !== []) $footer[] = $t;
            $cur = -1;
            continue;
        }
        if (preg_match($head, $t, $m) === 1) {
            $blocks[] = ['num' => $m[1], 'alt' => $m[2] !== '', 'head' => $m[3], 'lines' => [], 'keyed' => false];
            $cur = count($blocks) - 1;
            $blocks[$cur]['keyed'] = axgKeyedLine($m[3]);
            continue;
        }
        if ($cur < 0) { if ($blocks === []) $header[] = $t; else $footer[] = $t; continue; }
        if (preg_match($end, $t) === 1) { $cur = -1; continue; }
        // After a key line that carries its feedback, an unlabelled line is a closing note (scoring, policy).
        if ($blocks[$cur]['keyed'] && preg_match('/^(?:' . AXG_LABELS . '|E\d{2}\b|Evidence\s*:)/u', $t) !== 1) {
            $footer[] = $t;
            $cur = -1;
            continue;
        }
        // A second key line after the question's own key is a closing note, not part of the question.
        $isKey = preg_match('/^(?:answer_key\s*=|Key\s*[:=]?\s*[A-Da-d]\b|المفتاح\s*[:=]?\s*[A-Da-d]\b)/u', $t) === 1;
        if ($isKey && preg_match('/(?:answer_key\s*=|\bKey\s*[:=]?\s*[A-Da-d]\b|المفتاح\s*[:=]?\s*[A-Da-d]\b)/u', implode("\n", [$blocks[$cur]['head'], ...$blocks[$cur]['lines']])) === 1) { $cur = -1; continue; }
        $blocks[$cur]['lines'][] = $t;
        if (axgKeyedLine($t)) $blocks[$cur]['keyed'] = true;
    }
    if ($blocks === []) return null;
    $questions = $problems = [];
    foreach ($blocks as $b) {
        $id = "{$lessonId}-Q{$b['num']}" . ($b['alt'] ? '-T' : '');
        // The full id repeated in brackets after the short one (`Q01 (<lesson>-Q01) • …`) must be the same id.
        if (preg_match('/^\s*\(\s*([A-Z]{3}-[A-Z]{3}-\d{2}-Q\d{2}(?:-T)?)\s*\)/u', $b['head'], $full) === 1) {
            if ($full[1] !== $id) $problems[] = "{$id}: the full id {$full[1]} written beside it is a different question";
            $b['head'] = substr($b['head'], strlen($full[0]));
        }
        $text = $b['head'] . ($b['lines'] !== [] ? "\n" . implode("\n", $b['lines']) : '');
        $q = ['id' => $id, 'type' => 'multiple_choice', 'options' => [], 'feedback' => [], 'evidence' => []];
        $key = $after = null;
        $keyRe = '/(?:^|[\s.])(?:answer_key\s*=\s*|Answer\s+key\s*[:=]\s*|Answer\s*:\s*(?:' . $L . '-)?(?:Q\d{2}-)?|Key\s*[:=]?\s*(?:Q\d{2}(?:-T)?-)?|المفتاح\s*[:=]?\s*|الإجابة(?: الصحيحة)?\s*[:=]\s*)([A-Da-d])(?![\p{L}\d])\.?/u';
        if (preg_match($keyRe, $text, $k, PREG_OFFSET_CAPTURE) === 1) {
            $key = $k[1][0];
            $after = substr($text, $k[0][1] + strlen($k[0][0]));
            // `المفتاح B يجمع …`: with no full stop the letter is the subject of the sentence that follows; kept.
            if (!str_ends_with($k[0][0], '.') && preg_match('/^ +\p{L}/u', $after) === 1) $after = $key . $after;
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
            // `E05,E06; media asset X; do not activate …. صحيح: …`: a production note between the evidence and the
            // feedback. Kept internal, never shown as feedback.
            if (preg_match('/^\s*[;؛]\s*(.+?)\s*(?=' . AXG_LABELS . '|$)/su', $after, $nt) === 1) {
                $q['note'] = axStrip($nt[1]);
                if (preg_match('/\bmedia asset\s+([A-Za-z0-9][A-Za-z0-9_.-]*[A-Za-z0-9])/u', $nt[1], $asset) === 1) $q['media'] = $asset[1];
                $after = substr($after, strlen($nt[0]));
            }
            // The key repeated for the English feedback (`المفتاح A. نص. Key A. Text.`): both must name the same option.
            if (preg_match('/(?:^|\s)Key\s*[:=]?\s*(?:Q\d{2}(?:-T)?-)?([A-Da-d])(?![\p{L}\d])\.?\s*/u', $after, $k2, PREG_OFFSET_CAPTURE) === 1) {
                if ($k2[1][0] !== $key) $problems[] = "{$id}: the Arabic key {$key} and the English key {$k2[1][0]} disagree";
                $en = substr($after, $k2[0][1] + strlen($k2[0][0]));
                if (!str_contains($k2[0][0], '.') && preg_match('/^\p{L}/u', $en) === 1 && preg_match('/^' . AXG_LABELS . '/u', $en) !== 1) $en = $k2[1][0] . ' ' . $en;
                $after = substr($after, 0, $k2[0][1]) . ' ' . (preg_match('/^\s*' . AXG_LABELS . '/u', $en) === 1 ? $en : 'Correct: ' . $en);
            }
            // Evidence closing the feedback, with the source it points to (`… rule. E02, Bukhari 6014.`).
            if (preg_match('/(?:^|(?<=[.!?؟])\s+)(E\d{2}(?:\s*[,،\/–—-]\s*E\d{2})*)(?:\s*[,،;]\s*([^.]*?))?\s*\.?\s*$/u', $after, $ev, PREG_OFFSET_CAPTURE) === 1) {
                $q['evidence'] = array_values(array_unique(array_merge($q['evidence'], axgEvidence($ev[1][0], $lessonId))));
                if (($ev[2][0] ?? '') !== '') $q['locator'] = axStrip($ev[2][0]);
                $after = substr($after, 0, $ev[0][1]);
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
        if ($meta['topic'] !== null) $q['topic'] = $meta['topic'];
        if ($b['alt']) $q['alternativeFor'] = "{$lessonId}-Q{$b['num']}";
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
        // A run of Arabic words in the English prompt means a metadata or Arabic segment was read into it.
        elseif (preg_match('/(?:[\x{0600}-\x{06FF}]+\s+){2}[\x{0600}-\x{06FF}]+/u', $q['prompt']['en']) === 1) $problems[] = "{$id}: the English prompt holds Arabic text";
        foreach ($q['options'] as $o) if ($o['text']['ar'] === '') { $problems[] = "{$id}: option {$o['id']} has no Arabic text"; break; }
        $questions[] = $q;
    }
    $pass = $total = $declared = null;
    // The pass mark may be stated before the questions or in the closing note after them (`النجاح 4 من 5`).
    foreach ([...$header, ...$footer] as $t) {
        if ($pass === null && preg_match('/(?:النجاح|نجاح|pass(?:es)?|threshold)\D{0,12}?([\d٠-٩]+)\s*(?:\/|من|of|out of)\s*([\d٠-٩]+)|([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)\s*(?:passes|للنجاح|نجاح|meets|(?:proposed\s+)?mastery)/iu', $t, $m) === 1) {
            $pass = axDigits(($m[1] ?? '') !== '' ? $m[1] : $m[3]);
            $total = axDigits(($m[2] ?? '') !== '' ? $m[2] : $m[4]);
        }
        if ($declared === null && preg_match('/\b(\d+)\s*×\s*1\b|\b(\d+)\s+(?:single[- ]choice\s+)?questions\b/u', $t, $m) === 1) {
            $declared = (int) (($m[1] ?? '') !== '' ? $m[1] : $m[2]);
        }
    }
    // A written alternative replaces its item in an attempt: the quiz counts the main items only.
    $all = $questions;
    $alternatives = [];
    foreach ($all as $q) {
        if (!isset($q['alternativeFor'])) continue;
        if (!in_array($q['alternativeFor'], array_column($all, 'id'), true)) $problems[] = "{$q['id']}: an alternative of {$q['alternativeFor']}, which the quiz does not have";
        $alternatives[$q['alternativeFor']] = $q['id'];
    }
    $questions = array_values(array_filter($all, static fn(array $q): bool => !isset($q['alternativeFor'])));
    $n = count($questions);
    if ($pass === null) $problems[] = 'pass mark not found in the quiz header';
    elseif ($total !== $n || $pass < 1 || $pass > $n) $problems[] = "the pass mark {$pass}/{$total} does not agree with the {$n} questions read";
    if ($declared !== null && $declared !== $n) $problems[] = "the quiz header declares {$declared} questions but {$n} were read";
    if ($aggregate !== null) {
        $keys = array_map(static fn(array $q): string => (string) ($q['answer'] ?? ''), $questions);
        if ($aggregate !== $keys) $problems[] = 'the summary key does not agree with the keys of the questions';
    }
    $problems = array_merge($problems, axDuplicates(array_column($all, 'id'), 'question id appears more than once'));
    $quiz = ['id' => "{$lessonId}-QUIZ", 'lessonId' => $lessonId, 'questionIds' => array_column($questions, 'id'), 'questionCount' => $n];
    if ($alternatives !== []) { ksort($alternatives); $quiz['alternatives'] = $alternatives; }
    if ($pass !== null) $quiz['passMark'] = $pass;
    return [$quiz, $all, $problems];
}

/** @return array{0:list<array>,1:list<string>}|null */
/** `ما …؟ Front: …?`: an English side label inside one side marks where the English starts. */
function axgSideLabels(string $side): string
{
    if (str_contains($side, ' / ')) return $side;
    return preg_replace('/\s+(?:Front|Back)\s*:\s*/u', ' / ', $side, 1) ?? $side;
}

/** Evidence ids closing the back (`… clause. E01,E05.`) when the card has none. @return array{0: string, 1: list<string>} */
function axgCardEvidence(string $back, string $lessonId, array $evidence): array
{
    if ($evidence !== [] || preg_match('/^(.*?)[\s.]*\s(E\d{2}(?:\s*[,،]\s*E\d{2})*)\s*\.?\s*$/su', $back, $m) !== 1) return [$back, $evidence];
    preg_match_all('/E\d{2}/u', $m[2], $all);
    return [$m[1], array_map(static fn(string $e): string => "{$lessonId}-{$e}", $all[0])];
}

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
        } elseif ($sides === null && preg_match('/؟\s+[A-Za-z“"‘\'][^?؟]*\?\s+\S/u', $first) === 1) {
            // `front؟ front? back`: no label and no slash; the question marks close the two fronts.
            $meta = axgMeta($first, $lessonId, false);
            if (preg_match('/^(.+?؟)\s+([A-Za-z“"‘\'][^?؟]*\?)\s+(\S.*)$/su', $meta['rest'], $m) === 1) {
                $meta['rest'] = $m[1] . ' / ' . $m[2];
                $qa = [$meta, $m[3]];
            }
        }
        if ($qa !== null) {
            $meta = $qa[0];
            [$backText, $evidence] = axgCardEvidence($qa[1], $lessonId, $meta['evidence']);
            $card = ['id' => $id, 'front' => axgBi(axgSideLabels($meta['rest'])), 'back' => axgSide(preg_replace('/[\s.]+$/u', '', axgSideLabels($backText)) ?? $backText), 'evidence' => $evidence];
            $meta['rest'] = '';
        } elseif ($sides === null) { $problems[] = "{$id}: front and back not found"; continue; }
        else {
            $meta = axgMeta($sides[0], $lessonId, false);
            [$backText, $evidence] = axgCardEvidence($sides[2], $lessonId, $meta['evidence']);
            $card = ['id' => $id, 'front' => axgBi(axgSideLabels($sides[1])), 'back' => axgBi(preg_replace('/[\s.]+$/u', '', axgSideLabels($backText)) ?? $backText), 'evidence' => $evidence];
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

// ---------- activities: the generic open reader ----------

/*
 * Used only when no structured activity reader could read the document (items, options and a key). The activity is
 * kept as the learner should see it instead of being hidden: its id, title, instructions, numbered prompts, any
 * model answer (shown on request), evidence ids and the completion note, all taken as written. It is never graded
 * automatically: an open or research task stays open, and a document that declares a graded type (matching,
 * ordering ...) but whose items or key cannot be read is shown as ungraded study with a warning, never as a quiz
 * with an invented key. Delivery notes for the app team stay internal.
 */

/** Keyword -> activity type, most specific first. */
const AXG_ACTIVITY_TYPES = [
    ['قراءة موجهة', 'guided_reading'], ['guided reading', 'guided_reading'],
    ['مشروع بحثي', 'research_project'], ['research project', 'research_project'],
    ['بحث موجه', 'guided_research'], ['guided research', 'guided_research'],
    ['دراسة حالة', 'case_study'], ['case study', 'case_study'],
    ['جدول مقارن', 'comparative_table'], ['comparative table', 'comparative_table'], ['comparison table', 'comparative_table'],
    ['مقارنة علمية', 'scholarly_comparison'], ['scholarly comparison', 'scholarly_comparison'],
    ['تحليل الأدلة', 'evidence_analysis'], ['تحليل الدليل', 'evidence_analysis'], ['evidence analysis', 'evidence_analysis'],
    ['تحليل المصادر', 'source_analysis'], ['تحليل المصدر', 'source_analysis'], ['source analysis', 'source_analysis'],
    ['تحليل النص', 'text_analysis'], ['text analysis', 'text_analysis'],
    ['إعادة بناء الحجة', 'argument_reconstruction'], ['argument reconstruction', 'argument_reconstruction'],
    ['تقييم ذاتي', 'self_assessment'], ['self-assessment', 'self_assessment'], ['self assessment', 'self_assessment'],
    ['إجابة نموذجية', 'model_answer'], ['model answer', 'model_answer'],
    ['سؤال مفتوح', 'open_question'], ['أسئلة مفتوحة', 'open_question'], ['open question', 'open_question'], ['open-ended', 'open_question'], ['open_task', 'open_question'],
    ['تأمل', 'reflection'], ['reflection', 'reflection'],
    ['مقارنة', 'scholarly_comparison'], ['comparison', 'scholarly_comparison'],
    ['بحث', 'guided_research'], ['research', 'guided_research'],
    ['حالة', 'case_study'], ['قراءة', 'guided_reading'], ['reading', 'guided_reading'],
];

/** Graded types a document may declare; read generically they are shown as ungraded study. */
const AXG_DECLARED_GRADED = [
    ['مطابقة', 'matching'], ['matching', 'matching'], ['تصنيف', 'classification'], ['classification', 'classification'],
    ['ترتيب', 'ordering'], ['ordering', 'ordering'], ['فرز', 'sorting'], ['sorting', 'sorting'],
    ['صواب وخطأ', 'true_false'], ['true/false', 'true_false'], ['اختيار من متعدد', 'multiple_choice'], ['multiple choice', 'multiple_choice'],
    ['املأ الفراغ', 'fill_blanks'], ['أكمل الفراغ', 'fill_blanks'], ['fill in the blank', 'fill_blanks'], ['سيناريو', 'scenario'], ['scenario', 'scenario'],
];

/** Types whose written answers stay on the learner's device. */
const AXG_PRIVATE_TYPES = ['reflection', 'self_assessment'];

const AXG_MODEL_LABEL = '/^(?:الإجابة النموذجية|الإجابات النموذجية|إجابة نموذجية|نموذج الإجابة|نماذج الإجابات|الإجابة المقترحة|إجابات مقترحة|مفتاح الإجابة|المفتاح|Model answers?|Suggested answers?|Answer key|Key)(?:\s*[|\/]\s*(?:Model answers?|Suggested answers?|Answer key|Key))?\s*(?::|$)\s*(.*)$/ius';
const AXG_INTERNAL_LABEL = '/^(?:التشغيل|ملاحظات التشغيل|ملاحظة للمطور|ملاحظات للمطور|Delivery|App notes?|Developer notes?|Implementation notes?)(?:\s*[|\/:].*)?$|completion_mode|^(?:زر التحقق|زر الإعادة|رسالة الإتمام)\s*:/ius';
const AXG_COMPLETION_LABEL = '/^(?:الإتمام|يكتمل|Completion)/u';
const AXG_EVIDENCE_LABEL = '/^(?:الأدلة|المصادر|Sources|Evidence)(?:\s*[|\/]\s*(?:Sources|Evidence))?\s*:\s*(.*)$/su';
const AXG_EVIDENCE_TAIL = '/\s*\(?E[0-9]{2}(?:\s*[–—-]\s*E[0-9]{2})?(?:\s*[,،\/]\s*E[0-9]{2}(?:\s*[–—-]\s*E[0-9]{2})?)*\)?\s*\.?$/u';
const AXG_PROMPT = '/^(?:[PQ]\s?([0-9]{1,2})|([0-9]{1,2}))\s*[.)\-–:•]\s*(.+)$/su';

/** {ar, en} of one line of activity text, sides named by their script. */
function axgActivityText(string $text): array
{
    if (preg_match('/[\x{0600}-\x{06FF}]/u', $text) !== 1) return ['ar' => '', 'en' => axStrip($text)];
    return axgBi($text);
}

function axgActivityType(string $text, array $table): ?string
{
    $low = mb_strtolower($text);
    foreach ($table as [$kw, $type]) if (str_contains($low, $kw)) return $type;
    return null;
}

/**
 * @return array{0: list<array>, 1: list<string>} activities and warnings. No activity when the document holds no
 *   learner-facing text.
 */
function axGenericActivities(array $lines, string $lessonId): array
{
    $L = axQ($lessonId);
    $groups = [];
    $pre = [];
    foreach ($lines as [$style, $raw]) {
        $text = axStrip((string) $raw);
        if ($text === '') continue;
        $m = axM("/^({$L}-A[0-9]{2})(?![0-9A-Za-z])\\s*[•|:—–-]?\\s*(.*)$/s", $text);
        if ($m !== null) { $groups[] = ['id' => $m[1], 'head' => $m[2], 'lines' => []]; continue; }
        if ($groups === []) { $pre[] = [(string) $style, $text]; continue; }
        $groups[count($groups) - 1]['lines'][] = [(string) $style, $text];
    }
    $title = null;
    if ($groups === []) {
        // No id line: one activity, its title the first TITLE or HEADING line.
        $body = [];
        foreach ($pre as [$style, $text]) {
            if ($title === null && $body === [] && ($style === 'TITLE' || str_starts_with($style, 'HEADING'))) { $title = $text; continue; }
            $body[] = [$style, $text];
        }
        $groups[] = ['id' => "{$lessonId}-A01", 'head' => '', 'lines' => $body];
    } else {
        foreach ($pre as [$style, $text]) if ($title === null && ($style === 'TITLE' || str_starts_with($style, 'HEADING'))) $title = $text;
    }
    $out = $warnings = $seen = [];
    foreach ($groups as $index => $g) {
        if (isset($seen[$g['id']])) { $warnings[] = "{$g['id']}: the activity id is repeated; the second one is not read"; continue; }
        $seen[$g['id']] = true;
        $labels = array_values(array_filter(array_map('axStrip', preg_split('/\s*•\s*/u', $g['head']) ?: []), static fn(string $x): bool => $x !== ''));
        $act = ['id' => $g['id'], 'lessonId' => $lessonId, 'schemaVersion' => 2];
        $typeText = implode(' ', $labels) . ' ' . ($index === 0 && $title !== null ? $title : '');
        $firstBody = $g['lines'][0][1] ?? '';
        $type = axgActivityType($typeText, AXG_ACTIVITY_TYPES) ?? axgActivityType($firstBody, AXG_ACTIVITY_TYPES);
        $declared = axgActivityType($typeText, AXG_DECLARED_GRADED);
        $headTitle = null;
        foreach ($labels as $label) {
            if (($ob = axM('/^(?:هدف التدريب|الهدف|هدف|Objective)\s*:\s*(.*)$/is', $label)) !== null) { $act['objective'] = axgActivityText($ob[1]); continue; }
            if (preg_match('/^(?:O|OBJ)[0-9]+(?:\s*[\/،,]\s*(?:O|OBJ)[0-9]+)*$/u', $label) === 1) { preg_match_all('/(?:OBJ|O)[0-9]+/u', $label, $o); $act['objectives'] = $o[0]; continue; }
            if (preg_match('/[0-9]+\s*(?:دقائق|دقيقة|minutes?)|دقيقتان/u', $label) === 1) { $act['duration'] = $label; continue; }
            if (axgActivityType($label, AXG_ACTIVITY_TYPES) !== null || axgActivityType($label, AXG_DECLARED_GRADED) !== null) continue;
            if ($headTitle === null) $headTitle = $label;
        }
        $titleText = $headTitle ?? ($index === 0 ? $title : null);
        if ($titleText !== null) $act['title'] = axgActivityText($titleText);
        $blocks = $prompts = $modelBlocks = $byPrompt = $evidence = $completion = [];
        $section = 'body';
        $internal = 0;
        foreach ($g['lines'] as [$style, $text]) {
            $heading = $style === 'TITLE' || str_starts_with($style, 'HEADING');
            if (($mm = axM(AXG_MODEL_LABEL, $text)) !== null) {
                $section = 'model';
                if (axStrip($mm[1]) !== '') $text = axStrip($mm[1]); else continue;
            } elseif (preg_match(AXG_INTERNAL_LABEL, $text) === 1) {
                $internal++;
                if ($heading) $section = 'internal';
                continue;
            } elseif (preg_match(AXG_COMPLETION_LABEL, $text) === 1) {
                if ($heading) $section = 'completion'; else $completion[] = $text;
                continue;
            } elseif (($ev = axM(AXG_EVIDENCE_LABEL, $text)) !== null) {
                $evidence = array_values(array_unique(array_merge($evidence, axgEvidence(preg_replace("/{$L}-E/u", 'E', $ev[1]) ?? $ev[1], $lessonId))));
                continue;
            } elseif ($heading && $section !== 'body') {
                $section = 'body';
            }
            if ($section === 'internal') { $internal++; continue; }
            if ($section === 'completion') { $completion[] = $text; continue; }
            $p = axM(AXG_PROMPT, $text);
            if ($section === 'model') {
                if ($p !== null) {
                    $pid = sprintf('P%02d', (int) ($p[1] !== '' ? $p[1] : $p[2]));
                    $byPrompt[$pid][] = axgActivityText($p[3]);
                } else {
                    $modelBlocks[] = ['type' => 'paragraph', 'text' => axgActivityText($text)];
                }
                continue;
            }
            if ($heading) { $blocks[] = ['type' => 'heading', 'text' => axgActivityText($text)]; continue; }
            if ($p !== null) {
                $pid = sprintf('P%02d', (int) ($p[1] !== '' ? $p[1] : $p[2]));
                if (isset($prompts[$pid])) { $warnings[] = "{$g['id']}: prompt {$pid} is repeated; kept as text"; $blocks[] = ['type' => 'paragraph', 'text' => axgActivityText($text)]; continue; }
                $prompts[$pid] = ['id' => $pid, 'text' => axgActivityText(preg_replace(AXG_EVIDENCE_TAIL, '', $p[3]) ?? $p[3])];
                $pe = axgEvidence($p[3], $lessonId);
                if ($pe !== []) $prompts[$pid]['evidence'] = $pe;
                continue;
            }
            if (($b = axM('/^[-•▪◦*]\s+(.+)$/s', $text)) !== null) { $blocks[] = ['type' => 'list_item', 'text' => axgActivityText($b[1])]; continue; }
            $blocks[] = ['type' => 'paragraph', 'text' => axgActivityText($text)];
        }
        if ($blocks === [] && $prompts === [] && $modelBlocks === [] && $byPrompt === []) {
            $warnings[] = "{$g['id']}: no learner-facing text was found";
            continue;
        }
        foreach (array_keys($byPrompt) as $pid) if (!isset($prompts[$pid])) $warnings[] = "{$g['id']}: model answer {$pid} has no prompt";
        $act['type'] = $type ?? 'guided_study';
        if ($type === null) $warnings[] = "{$g['id']}: UNSUPPORTED_ACTIVITY_TYPE: no activity type was recognised; shown as guided study";
        if ($declared !== null) {
            $act['declaredType'] = $declared;
            $warnings[] = "{$g['id']}: declared {$declared} but its items or key were not read; shown as ungraded study, nothing graded";
        }
        $hasModel = $modelBlocks !== [] || $byPrompt !== [];
        $act['gradingMode'] = $hasModel ? 'self_assessed' : 'ungraded';
        $act['completionMode'] = $hasModel ? 'view_model_answer' : 'mark_complete';
        if (in_array($act['type'], AXG_PRIVATE_TYPES, true)) $act['private'] = true;
        if ($blocks !== []) $act['blocks'] = $blocks;
        if ($prompts !== []) $act['prompts'] = array_values($prompts);
        if ($hasModel) {
            $act['modelAnswer'] = [];
            if ($modelBlocks !== []) $act['modelAnswer']['blocks'] = $modelBlocks;
            if ($byPrompt !== []) { ksort($byPrompt); $act['modelAnswer']['byPrompt'] = $byPrompt; }
        }
        if ($evidence !== []) $act['evidence'] = $evidence;
        if ($completion !== []) $act['completion'] = implode("\n", $completion);
        if ($internal > 0) $act['internalLines'] = $internal;
        $act['reader'] = 'generic-open-1';
        $out[] = $act;
    }
    return [$out, $warnings];
}
