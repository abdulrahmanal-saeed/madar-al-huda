<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-drive-import.php';

/*
 * Fixed exam forms from Drive: track exams (FND-AQD-EXAM), level finals (ADV-FINAL) and the academy final
 * (ACADEMY-FINAL). An exam is read from its Arabic form, English form and answer key:
 *
 *   ADV-FINAL-Q001            question id (three digits)
 *   <prompt>
 *   a. <option>   b. ...      options, ids local to the question
 *
 *   Answer key: the same id, then "Correct Answer: b", "Explanation AR/EN:", "Incorrect Answer Feedback AR/EN:",
 *   "Lesson ID:", "Original Question ID:", "Evidence Reference:", "Source Reference:"; "Pass: 80/100" in the header.
 *
 * Nothing is invented or re-keyed: a question missing from either form or from the key, a key that names an option
 * the question does not have, or a count that differs from the declared count is a problem, and an exam with
 * problems is not stored. Keys go to academy_exam_forms.keys and are never part of any feed; the exam blueprint
 * draft holds only id, question count and pass mark. Nothing here approves or publishes.
 */

/** Arabic option letters in their fixed abjad order, read as the same display positions as A, B, C… */
const ACADEMY_ARABIC_OPTION_LETTERS = ['أ' => 'a', 'ب' => 'b', 'ج' => 'c', 'د' => 'd', 'هـ' => 'e', 'و' => 'f'];

function academyExamQuestionRe(string $examId): string
{
    return '/^(?:#+\s*)?(' . preg_quote($examId, '/') . '-Q\d{2,3})\s*$/u';
}

/**
 * The question type a form states on its "type | points" line ("Ordering | 1 point", "مطابقة | نقطة واحدة").
 * Classification is matching in which several items may share one category.
 * @return ?array{0: string, 1: ?string} [type, format]
 */
function academyExamTypeLine(string $text): ?array
{
    if (preg_match('/\|\s*(?:[\d٠-٩]+|واحدة|one)?\s*(?:points?|نقطة|نقاط|درجة|درجات)(?:\s*واحدة)?\s*$/iu', $text) !== 1) return null;
    $t = mb_strtolower($text);
    return match (true) {
        (bool) preg_match('/ordering|order|ترتيب/u', $t) => ['ordering', null],
        (bool) preg_match('/classification|classify|تصنيف/u', $t) => ['matching', 'classification'],
        (bool) preg_match('/matching|match|مطابقة|توصيل/u', $t) => ['matching', null],
        (bool) preg_match('/true\s*\/\s*false|true or false|صح أو خطأ|صواب أو خطأ|صح\s*\/\s*خطأ/u', $t) => ['true_false', null],
        (bool) preg_match('/multiple select|اختيار متعدد/u', $t) => ['multiple_select', null],
        default => ['single_choice', null],
    };
}

/** @return array{0: array<string, array>, 1: array, 2: list<string>} [questions by id, header facts, problems] */
function academyParseExamFormLines(array $lines, string $examId, string $lang): array
{
    $questions = [];
    $facts = [];
    $problems = [];
    $cur = null;
    foreach ($lines as [$style, $text]) {
        $text = axStrip($text);
        if ($text === '') continue;
        if (($m = axM(academyExamQuestionRe($examId), $text)) !== null) {
            $cur = $m[1];
            if (isset($questions[$cur])) $problems[] = "{$cur}: appears more than once in the {$lang} form";
            $questions[$cur] = ['prompt' => '', 'options' => [], 'items' => [], 'type' => 'single_choice', 'format' => null, 'typeStated' => false];
            continue;
        }
        // A section heading ("## AQD — …", "Islamic Creed | AQD") ends the question before it.
        if ($cur !== null && (str_starts_with((string) $style, 'HEADING') || $style === 'TITLE'
            || preg_match('/^[^|]{2,80}\|\s*(?:AQD|PUR|SAL|FST|ZAK|HAJ|ETH|QUR|HAD|USL)\s*$/u', $text) === 1)) { $cur = null; continue; }
        if ($cur === null) {
            if (!isset($facts['pass']) && preg_match('/(?:النجاح|Pass(?:ing)?(?:\s*mark)?)\s*:?\s*([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/u', $text, $p) === 1) $facts['pass'] = [axDigits($p[1]), axDigits($p[2])];
            // "الدرجة 100 والنجاح المقترح 80" / "Total 100; proposed pass 80": the total and the pass mark in one line.
            if (!isset($facts['pass']) && preg_match('/(?:الدرجة(?:\s+الكلية)?|Total(?:\s+score)?)\s*:?\s*([\d٠-٩]+)(?![\d٠-٩\/])/u', $text, $tm) === 1
                && preg_match('/(?:النجاح(?:\s+(?:المقترح|المعتمد))?|(?:(?:proposed|suggested)\s+)?pass(?:ing)?(?:\s*mark)?)\s*:?\s*([\d٠-٩]+)(?![\d٠-٩]|\s*\/)/iu', $text, $pm) === 1) $facts['pass'] = [axDigits($pm[1]), axDigits($tm[1])];
            if (!isset($facts['count']) && preg_match('/([\d٠-٩]+)\s*(?:[\p{L}]+\s+)?(?:سؤالًا|سؤالا|سؤال|questions?)/u', $text, $c) === 1) $facts['count'] = axDigits($c[1]);
            if (preg_match('/^(?:التعليمات|Instructions)\s*:\s*(.*)$/u', $text, $i) === 1) $facts['instructions'] = $i[1];
            continue;
        }
        $q = &$questions[$cur];
        if ($q['prompt'] === '' && $q['options'] === [] && !$q['typeStated'] && ($t = academyExamTypeLine($text)) !== null) {
            [$q['type'], $q['format']] = $t;
            $q['typeStated'] = true;
            unset($q);
            continue;
        }
        if (($o = axM('/^P(\d{2})[.)]\s+(.*)$/u', $text)) !== null) {
            if ($q['options'] !== []) $problems[] = "{$cur}: item P{$o[1]} after the choices in the {$lang} form";
            $q['items']['P' . $o[1]] = $o[2];
            unset($q);
            continue;
        }
        if (($o = axM('/^([A-Ha-h]|' . implode('|', array_keys(ACADEMY_ARABIC_OPTION_LETTERS)) . ')\s*(?:[.)]|[—–:])\s+(.*)$/u', $text)) !== null) {
            $oid = ACADEMY_ARABIC_OPTION_LETTERS[$o[1]] ?? strtolower($o[1]);
            if (isset($q['options'][$oid])) $problems[] = "{$cur}: option {$oid} appears twice in the {$lang} form";
            $q['options'][$oid] = $o[2];
            unset($q);
            continue;
        }
        if ($q['options'] === [] && $q['items'] === []) { $q['prompt'] = $q['prompt'] === '' ? $text : $q['prompt'] . "\n" . $text; unset($q); continue; }
        $problems[] = "{$cur}: line not placed in the {$lang} form: " . mb_substr($text, 0, 80);
        unset($q);
    }
    return [$questions, $facts, $problems];
}

/**
 * The answer components of one key line: "C (EXAM-Q001-O03) — text" (one choice), "D (…) — a ؛ C (…) — b" (an order),
 * "P01 → C (…) — text ؛ P02 → …" (matching / classification). @return ?list<array{item: ?string, letter: string, id: ?string, text: string}>
 */
function academyExamKeyComponents(string $value): ?array
{
    $out = [];
    foreach (preg_split('/\s+[؛;]\s+/u', axStrip($value)) ?: [] as $piece) {
        if (preg_match('/^(?:(P\d{2})\s*(?:→|->|=|:)\s*)?([A-Ha-h])\b\s*(?:\(([^)]+)\))?\s*(?:[—–-]\s*(.*))?$/u', axStrip($piece), $m) !== 1) return null;
        $out[] = ['item' => $m[1] !== '' ? $m[1] : null, 'letter' => strtolower($m[2]), 'id' => ($m[3] ?? '') !== '' ? $m[3] : null, 'text' => axStrip($m[4] ?? '')];
    }
    return $out === [] ? null : $out;
}

/** @return array{0: array<string, array>, 1: array, 2: list<string>} [keys by question id, header facts, problems] */
function academyParseExamKeyLines(array $lines, string $examId): array
{
    $fields = ['Correct Answer' => 'answer', 'Answer AR' => 'answerAr', 'Answer EN' => 'answerEn', 'Explanation AR' => 'explanationAr',
        'Explanation EN' => 'explanationEn', 'Incorrect Answer Feedback AR' => 'incorrectAr', 'Incorrect Answer Feedback EN' => 'incorrectEn',
        'Lesson ID' => 'lessonId', 'Original Question ID' => 'originalId', 'Evidence Reference' => 'evidence', 'Source Reference' => 'source',
        'التفسير' => 'explanationAr', 'Explanation' => 'explanationEn', 'عند الخطأ' => 'incorrectAr', 'Incorrect' => 'incorrectEn',
        'الدليل' => 'evidence', 'سجل الدليل' => 'source', 'Evidence' => 'evidence', 'Evidence record' => 'source',
        'الإجابة العربية' => 'answerAr', 'التغذية عند الخطأ' => 'incorrectAr', 'Incorrect feedback' => 'incorrectEn', 'السياق' => 'context'];
    // Longer labels first, so "Incorrect feedback" is not read as "Incorrect".
    uksort($fields, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    $keys = [];
    $facts = [];
    $problems = [];
    $cur = null;
    // The text field the previous line opened: an unlabelled line after it continues it (a quoted wording under
    // `الدليل:` on its own paragraph). Answer and identity fields never continue.
    $last = null;
    $continues = ['evidence', 'explanationAr', 'explanationEn', 'incorrectAr', 'incorrectEn', 'context'];
    $labelled = [];
    foreach ($lines as [$style, $text]) {
        $text = str_replace('\\_', '_', axStrip($text));
        if ($text === '') continue;
        if (($m = axM('/^(?:#+\s*)?(' . preg_quote($examId, '/') . '-Q\d{2,3})(?:\s*\|\s*(.+))?\s*$/u', $text)) !== null) {
            $cur = $m[1];
            $last = null;
            if (isset($keys[$cur])) $problems[] = "{$cur}: appears more than once in the answer key";
            $keys[$cur] = [];
            // "EXAM-Q001 | INT-AQD-01-Q02 | O02 | حرف العرض / Display: B": source question, stable id and display letter.
            $head = $m[2] ?? '';
            if ($head !== '') {
                $keys[$cur]['header'] = $head;
                if (preg_match('/(?<![A-Z-])((?:FND|INT|ADV)-[A-Z]{3}-\d{2})(-Q\d{2,3})\b/u', $head, $om) === 1) { $keys[$cur]['lessonId'] = $om[1]; $keys[$cur]['originalId'] = $om[1] . $om[2]; }
                if (preg_match('/(?:Display|العرض)\s*:\s*([A-Ha-h])\b/u', $head, $dm) === 1) $keys[$cur]['answer'] = strtolower($dm[1]);
                if (preg_match('/(?:^|\|)\s*(O\d{2})\s*(?:\||$)/u', $head, $sm) === 1) $keys[$cur]['answerId'] = $sm[1];
                // "EXAM-Q001 | B | EXAM-Q001-O01": a field that is one letter is the display answer, the option's full
                // stable id is kept as written.
                if (!isset($keys[$cur]['answer']) && preg_match('/(?:^|\|)\s*([A-Ha-h])\s*(?:\||$)/u', $head, $bm) === 1) $keys[$cur]['answer'] = strtolower($bm[1]);
                if (!isset($keys[$cur]['answerId']) && preg_match('/(?:^|\|)\s*(' . preg_quote($cur, '/') . '-O\d{2})\s*(?:\||$)/u', $head, $sm) === 1) $keys[$cur]['answerId'] = $sm[1];
            }
            continue;
        }
        if ($cur === null) {
            if (preg_match('/Pass\s*:?\s*([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/u', $text, $p) === 1) $facts['pass'] = [axDigits($p[1]), axDigits($p[2])];
            continue;
        }
        if (str_starts_with((string) $style, 'HEADING') || $style === 'TITLE') { $cur = null; continue; }
        $k = &$keys[$cur];
        // "FND-AQD-01 | FND-AQD-01-Q02 | اختيار واحد": the linked lesson, the source question and the type.
        if (!isset($k['lessonId']) && preg_match('/^((?:FND|INT|ADV)-[A-Z]{3}-\d{2})\s*\|\s*(\1-Q\d{2,3})\s*(?:\|\s*(.+))?$/u', $text, $lm) === 1) {
            $k['lessonId'] = $lm[1];
            $k['originalId'] = $lm[2];
            if (isset($lm[3])) $k['typeLabel'] = $lm[3];
            $last = null;
            unset($k);
            continue;
        }
        if (preg_match('/^(الإجابة|Answer)\s*:\s*(.+)$/u', $text, $am) === 1 && ($c = academyExamKeyComponents($am[2])) !== null) {
            $k[$am[1] === 'Answer' ? 'componentsEn' : 'componentsAr'] = $c;
            $last = null;
            $labelled[$cur] = true;
            unset($k);
            continue;
        }
        if (($f = axM('/^(' . implode('|', array_map('axQ', array_keys($fields))) . ')\s*:\s*(.*)$/u', $text)) !== null) {
            $name = $fields[$f[1]];
            $k[$name] = isset($k[$name]) && in_array($name, ['evidence', 'source'], true) ? $k[$name] . '; ' . $f[2] : $f[2];
            if ($name === 'answer' && preg_match('/^[A-Ha-h]$/', axStrip($f[2])) === 1) $k['answer'] = strtolower(axStrip($f[2]));
            $last = in_array($name, $continues, true) ? $name : null;
            $labelled[$cur] = true;
            unset($k);
            continue;
        }
        // "راجع FND-AQD-01: …" / "Review FND-AQD-01: …": the feedback for a wrong answer, naming the lesson to review.
        if (preg_match('/^(راجع|Review)\s+((?:FND|INT|ADV)-[A-Z]{3}-\d{2})\s*:\s*(.+)$/u', $text, $rm) === 1) {
            $name = $rm[1] === 'Review' ? 'incorrectEn' : 'incorrectAr';
            if (isset($k[$name])) $problems[] = "{$cur}: more than one review line in " . ($rm[1] === 'Review' ? 'English' : 'Arabic');
            $k[$name] = $text;
            if (isset($k['lessonId']) && $k['lessonId'] !== $rm[2]) $problems[] = "{$cur}: the review line names {$rm[2]} but the key names {$k['lessonId']}";
            $k['lessonId'] ??= $rm[2];
            $last = null;
            unset($k);
            continue;
        }
        if ($last !== null && isset($k[$last])) {
            $k[$last] .= "\n" . $text;
            unset($k);
            continue;
        }
        // In a key with no labelled field, an unlabelled paragraph before the review lines is the explanation; its
        // script names the language. A second one in the same language is still reported as not placed.
        $script = preg_match('/\p{Arabic}/u', $text) === 1 ? 'explanationAr' : (preg_match('/\p{Latin}.*\p{Latin}/u', $text) === 1 ? 'explanationEn' : null);
        if ($script !== null && !isset($k[$script]) && !isset($labelled[$cur]) && !isset($k['incorrectAr']) && !isset($k['incorrectEn'])) {
            $k[$script] = $text;
            unset($k);
            continue;
        }
        $problems[] = "{$cur}: line not placed in the answer key: " . mb_substr($text, 0, 80);
        unset($k);
    }
    return [$keys, $facts, $problems];
}

/**
 * Joins the two forms and the key. @return array{0: ?array, 1: list<string>} [form, problems]; form is null when
 * any problem was found (nothing partial is stored). Single choice and true/false keys name one option; an ordering key
 * lists every option once; a matching or classification key gives every item exactly one choice. Every component is
 * checked against the option text in both languages when the key repeats it. Scoring is all-or-nothing per question.
 */
function academyParseExamForm(string $examId, array $arLines, array $enLines, array $keyLines): array
{
    [$ar, $arFacts, $problems] = academyParseExamFormLines($arLines, $examId, 'Arabic');
    [$en, $enFacts, $p2] = academyParseExamFormLines($enLines, $examId, 'English');
    [$keys, $keyFacts, $p3] = academyParseExamKeyLines($keyLines, $examId);
    array_push($problems, ...$p2, ...$p3);
    if ($ar === []) $problems[] = 'no questions in the Arabic form';
    foreach (array_diff(array_keys($ar), array_keys($en)) as $id) $problems[] = "{$id}: in the Arabic form but not the English one";
    foreach (array_diff(array_keys($en), array_keys($ar)) as $id) $problems[] = "{$id}: in the English form but not the Arabic one";
    foreach (array_diff(array_keys($keys), array_keys($ar)) as $id) $problems[] = "{$id}: in the answer key but not in the form";
    $questions = [];
    $keyed = [];
    foreach ($ar as $id => $q) {
        $e = $en[$id] ?? ['prompt' => '', 'options' => [], 'items' => [], 'type' => $q['type'], 'format' => $q['format']];
        $type = $q['type'];
        if ($q['prompt'] === '' || $e['prompt'] === '') $problems[] = "{$id}: prompt missing in Arabic or English";
        if ([$q['type'], $q['format']] !== [$e['type'], $e['format']]) $problems[] = "{$id}: the Arabic and English forms state different question types";
        if (count($q['options']) < 2) $problems[] = "{$id}: fewer than two options";
        if (array_keys($q['options']) !== array_keys($e['options'])) $problems[] = "{$id}: the Arabic and English options differ";
        if (array_keys($q['items']) !== array_keys($e['items'])) $problems[] = "{$id}: the Arabic and English items differ";
        if ($type === 'matching' && count($q['items']) < 2) $problems[] = "{$id}: a matching question needs at least two items";
        if ($type !== 'matching' && $q['items'] !== []) $problems[] = "{$id}: P items in a question that is not matching";
        $k = $keys[$id] ?? null;
        if ($k === null) { $problems[] = "{$id}: no answer key"; continue; }
        if (isset($k['lessonId']) && !academyIdValid('lesson', $k['lessonId'])) $problems[] = "{$id}: lesson id {$k['lessonId']} is not a lesson id";
        $answer = null;
        $answerIds = [];
        if (isset($k['componentsAr']) || isset($k['componentsEn'])) {
            $cAr = $k['componentsAr'] ?? null;
            $cEn = $k['componentsEn'] ?? null;
            if ($cAr === null || $cEn === null) { $problems[] = "{$id}: the key gives the answer in only one language"; continue; }
            $strip = static fn(array $c): array => array_map(static fn(array $x): array => [$x['item'], $x['letter'], $x['id']], $c);
            if ($strip($cAr) !== $strip($cEn)) { $problems[] = "{$id}: the Arabic and English answers differ"; continue; }
            foreach ([['ar', $cAr, $q], ['en', $cEn, $e]] as [$lang, $comps, $side]) {
                foreach ($comps as $c) {
                    if (!isset($side['options'][$c['letter']])) { $problems[] = "{$id}: the key names an option the question does not have"; continue 2; }
                    if ($c['text'] !== '' && axStrip($c['text']) !== axStrip($side['options'][$c['letter']])) $problems[] = "{$id}: the {$lang} answer text differs from option {$c['letter']}";
                }
            }
            foreach ($cAr as $c) if ($c['id'] !== null) $answerIds[$c['item'] ?? $c['letter']] = $c['id'];
            $letters = array_column($cAr, 'letter');
            if ($type === 'ordering') {
                if (count($letters) !== count($q['options']) || count(array_unique($letters)) !== count($letters)) $problems[] = "{$id}: the order does not list every option once";
                $answer = implode(',', $letters);
            } elseif ($type === 'matching') {
                $pairs = [];
                foreach ($cAr as $c) {
                    if ($c['item'] === null || !isset($q['items'][$c['item']])) { $problems[] = "{$id}: the key names an item the question does not have"; continue; }
                    if (isset($pairs[$c['item']])) $problems[] = "{$id}: item {$c['item']} is given two answers";
                    $pairs[$c['item']] = $c['letter'];
                }
                if (array_diff(array_keys($q['items']), array_keys($pairs)) !== []) $problems[] = "{$id}: the key does not answer every item";
                if ($q['format'] !== 'classification' && count(array_unique($pairs)) !== count($pairs)) $problems[] = "{$id}: a matching key uses one choice twice";
                ksort($pairs, SORT_STRING);
                $answer = implode(',', array_map(static fn(string $l, string $r): string => "{$l}:{$r}", array_keys($pairs), $pairs));
            } else {
                if (count($letters) !== 1 || $cAr[0]['item'] !== null) { $problems[] = "{$id}: a single-choice key must name exactly one option"; continue; }
                $answer = $letters[0];
            }
            $k['answerAr'] ??= implode(' ؛ ', array_filter(array_column($cAr, 'text')));
            $k['answerEn'] ??= implode(' ؛ ', array_filter(array_column($cEn, 'text')));
        } else {
            if ($type !== 'single_choice' && $type !== 'true_false') { $problems[] = "{$id}: a {$type} question needs a full answer in the key"; continue; }
            if (!isset($k['answer']) || !isset($q['options'][$k['answer']])) { $problems[] = "{$id}: the key names an option the question does not have"; continue; }
            $answer = $k['answer'];
            // A key that repeats the answer's words must repeat the option the letter names, in both languages.
            foreach (['answerAr' => [$q, 'ar'], 'answerEn' => [$e, 'en']] as $field => [$side, $lang]) {
                if (isset($k[$field]) && axStrip($k[$field]) !== '' && axStrip($k[$field]) !== axStrip($side['options'][$answer] ?? '')) $problems[] = "{$id}: the {$lang} answer text differs from option {$answer}";
            }
            if (isset($k['answerId'])) $answerIds[$answer] = $k['answerId'];
        }
        $options = [];
        $matches = null;
        $bothSides = static function (array $arList, array $enList): array {
            $list = [];
            foreach ($arList as $oid => $text) $list[] = ['id' => (string) $oid, 'text' => ['ar' => $text, 'en' => $enList[$oid] ?? '']];
            return $list;
        };
        if ($type === 'matching') {
            $options = $bothSides($q['items'], $e['items']);
            $matches = $bothSides($q['options'], $e['options']);
        } else {
            $options = $bothSides($q['options'], $e['options']);
        }
        $questions[] = array_filter(['id' => $id, 'type' => $type !== 'single_choice' ? $type : null, 'format' => $q['format'],
            'lessonId' => $k['lessonId'] ?? null, 'originalId' => $k['originalId'] ?? null,
            'prompt' => ['ar' => $q['prompt'], 'en' => $e['prompt']], 'options' => $options, 'matches' => $matches], static fn(mixed $v): bool => $v !== null);
        $keyed[$id] = array_filter(['answer' => $answer, 'answerIds' => $answerIds !== [] ? $answerIds : null,
            'answerText' => ['ar' => $k['answerAr'] ?? '', 'en' => $k['answerEn'] ?? ''],
            'explanation' => ['ar' => $k['explanationAr'] ?? '', 'en' => $k['explanationEn'] ?? ''],
            'incorrect' => ['ar' => $k['incorrectAr'] ?? '', 'en' => $k['incorrectEn'] ?? ''],
            'evidence' => $k['evidence'] ?? null, 'source' => $k['source'] ?? null], static fn(mixed $v): bool => $v !== null);
    }
    $declared = $arFacts['count'] ?? $enFacts['count'] ?? null;
    if ($declared !== null && $declared !== count($ar)) $problems[] = "the form declares {$declared} questions but has " . count($ar);
    $pass = $keyFacts['pass'] ?? $arFacts['pass'] ?? $enFacts['pass'] ?? null;
    if ($pass === null) $problems[] = 'no pass mark found (e.g. "Pass: 80/100")';
    elseif ($pass[1] !== count($ar)) $problems[] = "the pass mark is out of {$pass[1]} but the form has " . count($ar) . ' questions';
    if ($problems !== []) return [null, $problems];
    return [['examId' => $examId, 'questionCount' => count($questions), 'passMark' => $pass[0], 'passTotal' => $pass[1],
        'instructions' => ['ar' => $arFacts['instructions'] ?? '', 'en' => $enFacts['instructions'] ?? ''],
        'questions' => $questions, 'keys' => $keyed], []];
}

/*
 * Bilingual papers: one learner paper holds both languages ("FND-AQD-EXAM | ورقة الأسئلة | Question paper",
 * "… - Learner Paper AR EN", "… - Student Exam Draft"), with its own answer key. Three real layouts are read:
 *
 *   EXAM-Q01                    question id (two or three digits), alone on its line or as a heading
 *   عربي؟ / English?            the prompt on one line, or Arabic then English on two lines
 *   A — عربي / English          options "A —", "A.", "a." (an English line under an Arabic option is its English side)
 *
 * Keys: "EXAM-Q01 | lesson | …" then "Correct answer: A"; or "display_key=B" (with "answer_key=ID" checked against
 * the option's "[ID]"), and the display-order table "Q01 B | Q02 A …" checked against it; or "Key: b — text"
 * (the text is checked against the option). Items in a "held / مؤجل" section are kept and marked held. Nothing is
 * re-keyed or re-worded; any disagreement is a problem and nothing partial is stored.
 */

function axHasArabic(string $text): bool
{
    // The honorific U+FDFA is used in otherwise English sentences; it is not evidence that the sentence is Arabic.
    return preg_match('/\p{Arabic}/u', str_replace('ﷺ', '', $text)) === 1;
}

/** {'ar','en'}: "عربي / English", or "عربي. English" (the first Latin sentence after Arabic). */
function academyExamBi(string $text): array
{
    $text = axStrip($text);
    $numeric = static fn(string $v): bool => preg_match('/^[0-9٠-٩]+(?:[.,:][0-9٠-٩]+)*(?:\s*(?:g|kg|%|U))?$/uD', axStrip($v)) === 1;
    $separator = str_contains($text, ' | ') ? ' | ' : (str_contains($text, ' / ') ? ' / ' : null);
    if ($separator !== null) {
        [$ar, $en] = explode($separator, $text, 2);
        // The English side may quote an Arabic word (`the mim in كيدهم`) as long as it starts in Latin letters.
        $english = !axHasArabic($en) || preg_match('/^[^\p{L}]*[A-Za-z]/u', axStrip($en)) === 1;
        // A numeral is the Arabic side when the English side spells it out ("17 / Seventeen").
        $spelled = $numeric($ar) && !axHasArabic($en) && preg_match('/[A-Za-z]/', $en) === 1;
        if ((axHasArabic($ar) && $english) || $spelled || ($numeric($ar) && $numeric($en) && axStrip($ar) === axStrip($en))) {
            return ['ar' => axStrip($ar), 'en' => axStrip($en)];
        }
    }
    // A standalone numeral, clock time or stated unit, or any text with no letters at all (`25% (1/4)`), is identical in both languages.
    if ($numeric($text) || ($text !== '' && preg_match('/\p{L}/u', $text) !== 1)) return ['ar' => $text, 'en' => $text];
    if (preg_match('/^(.*?\p{Arabic}[^A-Za-z]*?[.!؟])\s+([A-Za-z].*)$/su', $text, $m) === 1 && !axHasArabic($m[2])) return ['ar' => axStrip($m[1]), 'en' => axStrip($m[2])];
    return axHasArabic($text) ? ['ar' => $text, 'en' => ''] : ['ar' => '', 'en' => $text];
}

/**
 * {'ar','en'} for a feedback line that alternates languages in several pieces ("عربي. / English. عربي | English", or
 * "AR1 / EN1. AR2 / EN2."): every piece is kept, in order, on the side whose letters it is mostly written in. A line
 * that the plain two-sided split reads cleanly is returned exactly as academyExamBi reads it. Nothing is re-worded.
 */
function academyExamBiFeedback(string $text): array
{
    $simple = academyExamBi($text);
    $mixed = preg_match_all('/\s[|\/]\s/u', $text) >= 2 || preg_match('/[A-Za-z]{2,}(?:\s+[A-Za-z]{2,}){2,}/u', $simple['ar']) === 1 || preg_match('/\p{Arabic}{2,}(?:\s+\p{Arabic}{2,}){2,}/u', $simple['en']) === 1;
    if (!$mixed) return $simple;
    $out = ['ar' => [], 'en' => []];
    foreach (preg_split('/\s+[|\/]\s+|(?<=[.!?؟])\s+(?=[^\p{L}]*\p{Arabic})|(?<=[.!?؟])\s+(?=[^\p{L}]*[A-Za-z])/u', axStrip($text)) ?: [] as $piece) {
        $piece = axStrip($piece);
        if ($piece === '') continue;
        $arabic = preg_match_all('/\p{Arabic}/u', str_replace('ﷺ', '', $piece));
        $latin = preg_match_all('/[A-Za-z]/u', $piece);
        $out[$arabic >= $latin ? 'ar' : 'en'][] = $piece;
    }
    return ['ar' => implode(' ', $out['ar']), 'en' => implode(' ', $out['en'])];
}

/**
 * A document that holds the paper and its key ("ADV-ETH-EXAM - Course Exam"): [paper lines, key lines], split at the
 * first answer-key heading that follows a question; null when the document has no such section.
 * @return ?array{0: array, 1: array}
 */
function academyExamSplitCombined(array $lines, string $examId): ?array
{
    $seenQuestion = false;
    foreach ($lines as $i => [$style, $text]) {
        $text = axStrip($text);
        if (str_starts_with($text, $examId . '-Q')) { $seenQuestion = true; continue; }
        if ($seenQuestion && preg_match('/^(?:مفتاح الإجاب(?:ة|ات)|مفاتيح الإجابة|Answer key)(?=\s|$|[|:—–-])/iu', $text) === 1) {
            return [array_slice($lines, 0, $i), array_slice($lines, $i + 1)];
        }
    }
    return null;
}

/** 'paper', 'key', 'combined' or null: what a document of [examId] holds, read from its lines, not its name. */
function academyExamDetectRole(array $lines, string $examId): ?string
{
    if (academyExamSplitCombined($lines, $examId) !== null) return 'combined';
    $ids = $options = $keys = 0;
    foreach ($lines as [$style, $text]) {
        $text = str_replace('\\_', '_', axStrip($text));
        if (preg_match('/^(?:#\s*)?' . preg_quote($examId, '/') . '-Q\d{2,3}\b/u', $text) === 1) $ids++;
        if (preg_match('/^(?:[A-Da-d]|O\d{2})\s*[—–.):]\s+\S/u', $text) === 1) $options++;
        if (preg_match('/(?:answer_key|display_key|correct)\s*=|^(?:Key|Correct answer|المفتاح|الإجابة)\b[^:]*:\s*[A-Da-d]\b/iu', $text) === 1) $keys++;
    }
    if ($ids === 0) return null;
    if ($keys >= max(1, intdiv($ids, 2))) return 'key';
    return $options >= $ids * 2 ? 'paper' : null;
}

/** @return array{0: array<string, array>, 1: array, 2: list<string>} [questions by id, header facts, problems] */
function academyParseExamPaperLines(array $lines, string $examId): array
{
    $idRe = '/^(?:\d{1,3}\.\s+)?(' . preg_quote($examId, '/') . '-Q\d{2,3})(?:\s*\|\s*(.+))?\s*$/u';
    $questions = [];
    $facts = [];
    $problems = [];
    $cur = null;
    $held = false;
    foreach ($lines as [$style, $text]) {
        $text = str_replace('\\_', '_', axStrip($text));
        if ($text === '') continue;
        if (($m = axM($idRe, $text)) !== null) {
            $cur = $m[1];
            if (isset($questions[$cur])) $problems[] = "{$cur}: appears more than once in the paper";
            $tail = $m[2] ?? '';
            $lesson = academyIdValid('lesson', $tail) ? $tail : null;
            // "EXAM-Q01 | فهم | origin ADV-ETH-01-Q01": catalogue facts beside the id, not the prompt.
            $meta = $lesson === null && preg_match('/(?<![A-Z-])((?:FND|INT|ADV)-[A-Z]{3}-\d{2})(-Q\d{2,3})?(?![\d])|\b(?:origin|lesson|source|OBJ\d)\b/u', $tail, $mm) === 1;
            if ($meta && isset($mm[1]) && $mm[1] !== '') $lesson = $mm[1];
            $questions[$cur] = ['prompt' => $tail !== '' && $lesson === null && !$meta ? academyExamBi($tail) : ['ar' => '', 'en' => ''], 'options' => [], 'held' => $held];
            if ($lesson !== null) $questions[$cur]['lessonId'] = $lesson;
            if ($meta) {
                $questions[$cur]['paperMeta'] = $tail;
                if (isset($mm[2]) && $mm[2] !== '') $questions[$cur]['originalId'] = $mm[1] . $mm[2];
            }
            continue;
        }
        // Papers that identify items only by their explicitly printed sequence.
        if (preg_match('/^(\d{1,3})\.\s+(.+)$/u', $text, $numbered) === 1 && (int) $numbered[1] >= 1 && (int) $numbered[1] <= 200) {
            $number = (int) $numbered[1];
            if ($number !== count($questions) + 1) $problems[] = 'numbered paper sequence is not consecutive';
            $cur = $examId . '-Q' . sprintf('%02d', $number);
            if (isset($questions[$cur])) $problems[] = "{$cur}: appears more than once in the paper";
            $questions[$cur] = ['prompt' => academyExamBi($numbered[2]), 'options' => [], 'held' => $held, 'numbered' => true];
            continue;
        }
        if (str_starts_with((string) $style, 'HEADING') || $style === 'TITLE') {
            if (preg_match('/مؤجل|held|do not score|لا تحتسب/iu', $text) === 1) $held = true;
            elseif (preg_match('/مرشح|candidate/iu', $text) === 1) $held = false;
            $cur = null;
            continue;
        }
        if (preg_match('/^(?:نهاية الامتحان|نهاية الاختبار|نهاية (?:ورقة )?الأسئلة|انتهت الأسئلة|انتهى الاختبار|انتهى الامتحان|End of (?:the )?(?:exam|paper|assessment|questions|test))/iu', $text) === 1) { $cur = null; continue; }
        if ($cur === null) {
            if (!isset($facts['pass']) && preg_match('/(?:النجاح(?: المقترح(?: بعد الاعتماد)?)?|Pass(?:ing)?(?:\s*mark)?|Pass at|Proposed pass after approval)\s*:?\s*([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/iu', $text, $p) === 1) $facts['pass'] = [axDigits($p[1]), axDigits($p[2])];
            if (!isset($facts['count']) && preg_match('/([\d٠-٩]+)\s*(?:سؤال|questions?)/u', $text, $c) === 1) $facts['count'] = axDigits($c[1]);
            if (preg_match('/^(?:التعليمات|تعليمات الطالب)[^:]*:\s*(.*)$/u', $text, $i) === 1) $facts['instructions']['ar'] = $i[1];
            if (preg_match('/^(?:Instructions|Learner instructions)[^:]*:\s*(.*)$/u', $text, $i) === 1) $facts['instructions']['en'] = $i[1];
            continue;
        }
        $q = &$questions[$cur];
        // "EXAM-Q01-a: عربي | English": the printed option id is the stable id; its letter is only the display position.
        if (($so = axM('/^(' . preg_quote($examId, '/') . '-Q\d{2,3})-([A-Da-d])\s*[:.)—–]\s*(.+)$/u', $text)) !== null) {
            $letter = strtolower($so[2]);
            if ($so[1] !== $cur) $problems[] = "{$cur}: option id {$so[1]}-{$so[2]} belongs to another question";
            if (isset($q['options'][$letter])) $problems[] = "{$cur}: option {$letter} appears twice";
            $q['options'][$letter] = academyExamBi($so[3]);
            $q['stableIds'][$letter] = $so[1] . '-' . $so[2];
            unset($q);
            continue;
        }
        if (($o = axM('/^(O\d{2}|[A-Da-d])\s*(?:—|–|\.|\))\s+(.+)$/u', $text) ?? axM('/^(O\d{2}|[A-D])\s+(.+\s+\/\s+.+)$/u', $text)
            ?? axM('/^(O\d{2})\s+(.+)$/u', $text)) !== null) {
            $oid = str_starts_with($o[1], 'O') ? $o[1] : strtolower($o[1]);
            if (isset($q['options'][$oid])) $problems[] = "{$cur}: option {$oid} appears twice";
            $q['options'][$oid] = academyExamBi($o[2]);
            unset($q);
            continue;
        }
        if ($q['options'] !== []) {
            $last = array_key_last($q['options']);
            if (!axHasArabic($text) && $q['options'][$last]['en'] === '') { $q['options'][$last]['en'] = $text; unset($q); continue; }
            $problems[] = "{$cur}: line not placed in the paper: " . mb_substr($text, 0, 80);
            unset($q);
            continue;
        }
        $bi = academyExamBi($text);
        foreach (['ar', 'en'] as $lang) if ($bi[$lang] !== '') $q['prompt'][$lang] = trim($q['prompt'][$lang] . "\n" . $bi[$lang]);
        unset($q);
    }
    return [$questions, $facts, $problems];
}

/** @return array{0: array<string, array>, 1: list<string>, 2: array} [keys by question id, problems, facts] */
function academyParseExamKeyBilingual(array $lines, string $examId): array
{
    $idRe = '/^(' . preg_quote($examId, '/') . '-Q\d{2,3})(?:\s*\|\s*(.*))?$/u';
    $keys = [];
    $problems = [];
    $facts = ['display' => [], 'coverage' => []];
    $cur = null;
    $field = null;
    $section = 'items';
    foreach ($lines as [$style, $text]) {
        $text = str_replace(['\\_', '\\[', '\\]'], ['_', '[', ']'], axStrip($text));
        if ($text === '') continue;
        if (($m = axM($idRe, $text)) !== null) {
            $cur = $m[1];
            if (isset($keys[$cur])) $problems[] = "{$cur}: appears more than once in the answer key";
            $head = $m[2] ?? '';
            preg_match('/(?<![A-Z-])((?:FND|INT|ADV)-[A-Z]{3}-\d{2})(?![\d-])/u', $head, $lm);
            $keys[$cur] = array_filter(['lessonId' => $lm[1] ?? null, 'held' => preg_match('/مؤجل|HELD/u', $head) === 1 ? true : null,
                'originalId' => preg_match('/\boriginal\s+(\S+)/u', $head, $om) === 1 ? $om[1] : null, 'header' => $head !== '' ? $head : null,
                'optionIds' => []], static fn(mixed $v): bool => $v !== null);
            $field = null;
            if (preg_match('/(?<![A-Z-])((?:FND|INT|ADV)-[A-Z]{3}-\d{2})-Q\d{2,3}\b/u', $head, $orig) === 1) {
                if (isset($keys[$cur]['lessonId']) && $keys[$cur]['lessonId'] !== $orig[1]) $problems[] = "{$cur}: linked lesson and original question disagree";
                $keys[$cur]['lessonId'] = $orig[1];
                $keys[$cur]['originalId'] = $orig[0];
                // The first field of the compact source header names the original question.
                $fields = array_map('axStrip', explode('|', $head));
                if (isset($fields[1]) && preg_match('/(?:^|[-,\s])E\d{2}\b/u', $fields[1]) === 1) $keys[$cur]['evidence'] = $fields[1];
            }
            if (preg_match('/^(?:Key\s+)?([A-Da-d])\s*\|/u', $head, $hk) === 1 && isset($keys[$cur]['lessonId'])) {
                $keys[$cur]['answer'] = strtolower($hk[1]);
                if (preg_match('/(?:^|\|)\s*(E\d{2}(?:\s*\/\s*E\d{2})*)\s*$/u', $head, $he) === 1) $keys[$cur]['evidence'] = $he[1];
            }
            // Compact exam key: answer | linked lesson | evidence ids | bilingual skill.
            if (preg_match('/^([A-Da-d])\s*\|\s*((?:FND|INT|ADV)-[A-Z]{3}-\d{2})\s*\|\s*(E\d{2}(?:\s*[,،]\s*E\d{2})*)\s*\|\s*(.+)$/u', $head, $compact) === 1) {
                $keys[$cur]['answer'] = strtolower($compact[1]);
                $keys[$cur]['lessonId'] = $compact[2];
                $keys[$cur]['evidence'] = $compact[3];
                $keys[$cur]['skill'] = academyExamBi($compact[4]);
                $field = 'explanation';
            }
            // "EXAM-Q01 | EXAM-Q01-b": the key names the stable option id; its letter is the display position.
            if (preg_match('/^(' . preg_quote($examId, '/') . '-Q\d{2,3})-([A-Da-d])$/u', axStrip($head), $sid) === 1) {
                if ($sid[1] !== $cur) $problems[] = "{$cur}: the key names an option of another question";
                $keys[$cur]['answer'] = strtolower($sid[2]);
                $keys[$cur]['answerId'] = axStrip($head);
                $keys[$cur]['useMappedIds'] = true;
            }
            // "… | correct=b | …", "… | key b": the answer stated in the item header.
            if (!isset($keys[$cur]['answer']) && preg_match('/(?:^|\|)\s*(?:correct|key|answer)\s*[=:]?\s*([A-Da-d])\s*(?:\||$)/iu', $head, $ha) === 1) {
                $keys[$cur]['answer'] = strtolower($ha[1]);
                $field = 'explanation';
            }
            if (!isset($keys[$cur]['evidence'])) {
                if (preg_match('/evidence_ref\s*[= ]\s*([^|]+?)\s*(?:\||$)/u', $head, $he) === 1) $keys[$cur]['evidence'] = $he[1];
                elseif ($head !== '') {
                    $last = axStrip((string) array_reverse(explode('|', $head))[0]);
                    if (preg_match('/(?:^|\s)E\d{2}(?:\s*[\/,،]\s*E\d{2})*$/u', $last) === 1) $keys[$cur]['evidence'] = $last;
                }
            }
            $section = 'items';
            continue;
        }
        // A short key, anywhere: "Key: Q01=b, Q02=a …", "Q01:B، Q02:A …" or "المفتاح المختصر: b, c, a …". Checked, never used as the key.
        if (preg_match_all('/\bQ(\d{2,3})\s*[=:]\s*([A-Da-d])\b/u', $text, $sm, PREG_SET_ORDER) >= 3) {
            foreach ($sm as $d) $facts['display']["{$examId}-Q{$d[1]}"] = strtolower($d[2]);
            continue;
        }
        if (preg_match('/^(?:المفتاح المختصر|المفاتيح المختصرة|Short key|Key summary|Answer summary)[^:]*:\s*([A-Da-d](?:\s*[,،]\s*[A-Da-d])+)\s*\.?$/u', $text, $pl) === 1) {
            $facts['displayOrder'] = array_map(static fn(string $v): string => strtolower(axStrip($v)), preg_split('/[,،]/u', $pl[1]) ?: []);
            continue;
        }
        if ($cur === null && !isset($facts['pass']) && preg_match('/(?:النجاح(?: المقترح(?: بعد الاعتماد)?)?|Pass(?:ing)?(?:\s*mark)?|Proposed pass(?: after approval)?)\s*:?\s*([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/iu', $text, $pp) === 1) {
            $facts['pass'] = [axDigits($pp[1]), axDigits($pp[2])];
        }
        if ($cur === null && str_contains($text, 'A/B/C') && str_contains($text, 'question_id-O01/O02/O03')) {
            $facts['stableOptions'] = true;
        }
        if (preg_match('/^التغطية\s*:/u', $text) === 1) {
            preg_match_all('/((?:FND|INT|ADV)-[A-Z]{3}-\d{2})\s*:\s*([\d٠-٩]+)/u', $text, $coverage, PREG_SET_ORDER);
            foreach ($coverage as $entry) $facts['coverage'][$entry[1]] = axDigits($entry[2]);
            continue;
        }
        if (preg_match('/^(?:تغطية الدروس|خريطة التغطية|Coverage)/u', $text) === 1) { $cur = null; $section = 'coverage'; continue; }
        if (preg_match('/مفتاح نسخة العرض|Display-order key/u', $text) === 1) { $cur = null; $section = 'display'; continue; }
        if ($section === 'display' && preg_match_all('/\bQ(\d{2,3})\s+([A-Da-d])\b/u', $text, $dm, PREG_SET_ORDER) > 0) {
            foreach ($dm as $d) $facts['display']["{$examId}-Q{$d[1]}"] = strtolower($d[2]);
            continue;
        }
        if ($section === 'coverage') {
            if (preg_match('/^((?:FND|INT|ADV)-[A-Z]{3}-\d{2})\s*:\s*([\d٠-٩]+)/u', $text, $cm) === 1
                || preg_match('/^((?:FND|INT|ADV)-[A-Z]{3}-\d{2})\s*—\s*.+?\s*—\s*([\d٠-٩]+)\s*(?:أسئلة|سؤال)/u', $text, $cm) === 1
                || preg_match('/^((?:FND|INT|ADV)-[A-Z]{3}-\d{2})\s*:\s*.+?\s*—\s*([\d٠-٩]+)\s*questions?\b/iu', $text, $cm) === 1) $facts['coverage'][$cm[1]] = axDigits($cm[2]);
            continue;
        }
        if ($cur === null) continue;
        $k = &$keys[$cur];
        if (preg_match('/(?:^|[;|]\s*)lesson_id\s*=\s*((?:FND|INT|ADV)-[A-Z]{3}-\d{2})\b/u', $text, $lm) === 1) {
            if (isset($k['lessonId']) && $k['lessonId'] !== $lm[1]) $problems[] = "{$cur}: lesson references disagree";
            $k['lessonId'] = $lm[1];
            if (preg_match('/(?:origin|source_question_id)\s*=\s*((?:FND|INT|ADV)-[A-Z]{3}-\d{2}-Q\d{2,3})\b/u', $text, $om) === 1) $k['originalId'] = $om[1];
            $k['sourceMetadata'] = $text; unset($k); continue;
        }
        if (preg_match('/^source_question_id\s*=\s*((?:FND|INT|ADV)-[A-Z]{3}-\d{2})(-Q\d{2,3})\b/u', $text, $sq) === 1) {
            if (isset($k['lessonId']) && $k['lessonId'] !== $sq[1]) $problems[] = "{$cur}: lesson references disagree";
            $k['lessonId'] ??= $sq[1];
            $k['originalId'] = $sq[1] . $sq[2];
            if (preg_match('/evidence_ref\s*=\s*([^;]+?)\s*[.;]?\s*$/u', $text, $se) === 1) $k['evidence'] = $se[1];
            $k['sourceMetadata'] = $text; unset($k); continue;
        }
        if (preg_match('/^(?:Source item|مفتاح المصدر\s*\/\s*source question):\s*((?:FND|INT|ADV)-[A-Z]{3}-\d{2}-Q\d{2,3})\b/u', $text, $om) === 1) {
            $k['originalId'] = $om[1]; $k['sourceMetadata'] = $text; unset($k); continue;
        }
        if (preg_match('/^Prompt AR\/EN:\s*(.+)$/u', $text, $pm) === 1) {
            $k['repeatedPrompt'] = academyExamBi($pm[1]); unset($k); continue;
        }
        if (preg_match('/^([A-Da-d])\s*(?:\|\s*([A-Z][A-Z0-9_]*)\s*—|\[([^\]]+)\])\s+(.+)$/u', $text, $map) === 1) {
            $display = strtolower($map[1]); $mapped = $map[2] !== '' ? $map[2] : $map[3];
            if (isset($k['optionIds'][$display]) && $k['optionIds'][$display] !== $mapped) $problems[] = "{$cur}: option mapping differs";
            $k['optionIds'][$display] = $mapped; $k['repeatedOptions'][$display] = academyExamBi($map[4]); unset($k); continue;
        }
        if (preg_match('/^(O\d{2}|[A-Da-d])\s*(?:—|–|\.|\))\s+(.+)$/u', $text, $ro) === 1
            || preg_match('/^(O\d{2})\s+(.+\s+\/\s+.+)$/u', $text, $ro) === 1) {
            $oid = str_starts_with($ro[1], 'O') ? $ro[1] : strtolower($ro[1]);
            $body = preg_replace('/\s*\[origin_option=[^\]]+\]$/u', '', $ro[2]) ?? $ro[2];
            $k['repeatedOptions'][$oid] = academyExamBi($body); unset($k); continue;
        }
        if (preg_match('/^Answer key:\s*(O\d{2})\s*\(عرض الطالب\s+([A-D])\)/u', $text, $ak) === 1) {
            $k['answerId'] = $ak[1]; $k['answer'] = strtolower($ak[2]); $k['useMappedIds'] = true; unset($k); continue;
        }
        if (preg_match('/^correct_option_id\s*=\s*([A-Za-z0-9_-]+)\s*\|\s*display_key\s*=\s*([A-Da-d])\b/u', $text, $ak) === 1) {
            $k['answerId'] = $ak[1]; $k['answer'] = strtolower($ak[2]); $k['useMappedIds'] = true; unset($k); continue;
        }
        if (preg_match('/^(?:exam_key|answer_key)\s*=\s*(O\d{2}|[A-Da-d])\b/u', $text, $ak) === 1 && !str_contains($text, 'display_key')) {
            $k['answer'] = str_starts_with($ak[1], 'O') ? $ak[1] : strtolower($ak[1]);
            $k['sourceKeyMetadata'] = $text; unset($k); continue;
        }
        if (preg_match('/^(?:المفتاح المقترح\s*\/\s*Proposed key):\s*([A-Da-d])\s*—\s*(.+)$/u', $text, $ak) === 1) {
            $k['answer'] = strtolower($ak[1]); $k['answerText'] = academyExamBi($ak[2]); $k['strictAnswerText'] = true; unset($k); continue;
        }
        if (preg_match('/^(?:الإجابة\s*\/\s*(?:Correct answer|answer)|الإجابة الصحيحة\s*\/\s*Correct):\s*(.+)$/iu', $text, $ak) === 1) {
            $k['answerText'] = academyExamBi($ak[1]); $k['strictAnswerText'] = true; unset($k); continue;
        }
        if (preg_match('/^(?:الصواب\s*\/\s*Correct(?: feedback)?|التفسير\s*\/\s*(?:Correct|rationale)|التعليل وتصحيح البدائل\s*\/\s*Rationale and correction):\s*(.+)$/iu', $text, $ex) === 1) {
            $k['explanation'] = academyExamBi($ex[1]); $field = 'explanation'; unset($k); continue;
        }
        if (preg_match('/^صحيح:\s*(.*?)\s+Correct:\s*(.*?)\s+خطأ:\s*(.*?)\s+(?:Incorrect|Retry):\s*(.+)$/u', $text, $ex) === 1) {
            $k['explanation'] = ['ar' => axStrip($ex[1]), 'en' => axStrip($ex[2])];
            $k['incorrect'] = ['ar' => axStrip($ex[3]), 'en' => axStrip($ex[4])]; unset($k); continue;
        }
        if (preg_match('/^الإحالة المحلية\s*\/\s*Local reference:\s*(.+)$/u', $text, $er) === 1) {
            $k['evidence'] = $er[1]; unset($k); continue;
        }
        if (str_starts_with($text, 'الحالة / status:')) { $k['reviewNote'] = $text; unset($k); continue; }
        if (preg_match('/^Key\s+([A-D])\s*\(([^)]+)\)\s*—\s*(.+)$/u', $text, $a) === 1) {
            $k['answer'] = strtolower($a[1]);
            $k['answerId'] = $a[2];
            $k['answerText'] = academyExamBi($a[3]);
            $k['strictAnswerText'] = true;
            if (empty($facts['stableOptions'])) $problems[] = "{$cur}: stable option mapping is not declared";
            $field = null; unset($k); continue;
        }
        if (preg_match('/^Answer:\s*([A-D])\.\s*(.+)$/u', $text, $a) === 1) {
            $k['answer'] = strtolower($a[1]);
            $k['answerText'] = academyExamBi($a[2]);
            $k['strictAnswerText'] = true;
            $field = null; unset($k); continue;
        }
        if (preg_match('/^(?:التفسير\s*\/\s*Explanation|Feedback)\s*:\s*(.+)$/u', $text, $a) === 1) {
            $k['explanation'] = academyExamBi($a[1]); $field = null; unset($k); continue;
        }
        if (preg_match('/^عند الخطأ\s*\/\s*Incorrect\s*:\s*(.+)$/u', $text, $a) === 1) {
            $k['incorrect'] = academyExamBi($a[1]); $field = null; unset($k); continue;
        }
        if (preg_match('/^صحيح:\s*(.*?)\s+خطأ:\s*(.+)$/u', $text, $a) === 1) {
            $k['explanation'] = academyExamBi($a[1]); $k['incorrect'] = academyExamBi($a[2]); $field = null; unset($k); continue;
        }
        if (preg_match('/^(?:(?:ال)?(?:صواب|صحيح)\s*\/\s*Correct|Correct|(?:ال)?(?:صواب|صحيح))(?:\s+feedback)?\s*:\s*(.*)$/iu', $text, $a) === 1) {
            if (axStrip($a[1]) !== '') $k['explanation'] = academyExamBiFeedback($a[1]);
            $field = 'explanation'; unset($k); continue;
        }
        if (preg_match('/^(?:(?:عند\s+)?(?:ال)?خطأ\s*\/\s*(?:Incorrect|Retry)|Incorrect|Retry|(?:عند\s+)?(?:ال)?خطأ|تغذية راجعة للبدائل|تغذية راجعة للبديلين(?:\s*\/\s*Distractor feedback)?|Distractor feedback)(?:\s+feedback)?\s*:\s*(.*)$/iu', $text, $a) === 1) {
            if (axStrip($a[1]) !== '') $k['incorrect'] = academyExamBiFeedback($a[1]);
            $field = 'incorrect'; unset($k); continue;
        }
        if (preg_match('/^(?:Origin|الأصل)\s*:\s*((?:FND|INT|ADV)-[A-Z]{3}-\d{2})(-Q\d{2,3})\b(?:.*?(https?:\/\/\S+))?/u', $text, $og) === 1) {
            if (isset($k['lessonId']) && $k['lessonId'] !== $og[1]) $problems[] = "{$cur}: lesson references disagree";
            $k['lessonId'] ??= $og[1];
            $k['originalId'] = $og[1] . $og[2];
            if (isset($og[3])) $k['links'][] = $og[3];
            $field = null; unset($k); continue;
        }
        if (preg_match('/^Evidence:\s*(.+)$/u', $text, $a) === 1) {
            $k['evidence'] = $a[1]; $field = null; unset($k); continue;
        }
        if (str_starts_with($text, 'عند الخطأ راجع') || str_starts_with($text, 'Review:') || preg_match('/^مراجعة\s*(?:\/\s*Review)?\s*:/u', $text) === 1) {
            $k['reviewNote'] = $text; unset($k); continue;
        }
        if (preg_match('/^Correct answer\s*:\s*([A-Da-d])\b/iu', $text, $a) === 1) { $k['answer'] = strtolower($a[1]); $field = 'explanation'; unset($k); continue; }
        if (preg_match('/display_key\s*=\s*([A-Da-d])\b/u', $text, $a) === 1) {
            $k['answer'] = strtolower($a[1]);
            if (preg_match('/answer_key\s*=\s*([A-Za-z0-9_-]+)/u', $text, $ak) === 1) $k['answerId'] = $ak[1];
            $field = null;
            unset($k);
            continue;
        }
        if (preg_match('/^(?:(?:المفتاح|الإجابة)\s*\/\s*)?Key\s*:\s*([A-Da-d])\b\s*(?:—|–|-)?\s*(.*)$/u', $text, $a) === 1) {
            $k['answer'] = strtolower($a[1]);
            if (axStrip($a[2]) !== '') $k['answerText'] = academyExamBi($a[2]);
            $field = null;
            unset($k);
            continue;
        }
        if (preg_match('/^([A-Da-d])\s*\[([^\]]+)\]\s+/u', $text, $ob) === 1) { $k['optionIds'][strtolower($ob[1])] = $ob[2]; unset($k); continue; }
        if (preg_match('/^(?:explanation_correct(?:\s*AR\/EN)?|التفسير عند الصواب(?:\s*\/\s*Correct feedback)?)\s*:\s*(.*)$/u', $text, $e) === 1) {
            $k['explanation'] = academyExamBi($e[1]); $field = 'explanation'; unset($k); continue;
        }
        if (preg_match('/^(?:explanation_incorrect(?:\s*AR\/EN)?|عند الخطأ(?:\s*\/\s*Incorrect feedback)?)\s*:\s*(.*)$/u', $text, $e) === 1) {
            $k['incorrect'] = academyExamBi($e[1]); $field = 'incorrect'; unset($k); continue;
        }
        if (preg_match('/^(?:source_id\/evidence_id\/locator|الأصل\s*\/\s*Origin|الأدلة\s*\/\s*Evidence)\s*:\s*(.*)$/u', $text, $e) === 1) {
            $k['evidence'] = isset($k['evidence']) ? $k['evidence'] . '; ' . $text : $text; $field = null; unset($k); continue;
        }
        if (preg_match('/^(?:Evidence register|Original quiz|Quiz source|Evidence & Sources|Evidence and Sources|المصدر المباشر|سجل الأدلة|بنك الدرس)[^:]*:\s*(https?:\/\/\S+)/u', $text, $e) === 1) {
            $k['links'][] = $e[1]; $field = null; unset($k); continue;
        }
        // An unlabelled line: the explanation under "Correct answer", or the English side of the field just read.
        if ($field !== null) {
            $bi = academyExamBi($text);
            if (!isset($k[$field])) { $k[$field] = $bi; unset($k); continue; }
            if ($k[$field]['en'] === '' && $bi['ar'] === '') { $k[$field]['en'] = $bi['en']; unset($k); continue; }
        }
        // A numbered learner paper must be cross-checked against the repeated bank prompt.
        if (!isset($k['repeatedPrompt']) && !isset($k['answer']) && empty($k['repeatedOptions'])) {
            $candidate = academyExamBi($text);
            if ($candidate['ar'] !== '' && $candidate['en'] !== '') $k['repeatedPrompt'] = $candidate;
        }
        // Anything else in the key is kept as a note, never as learner text.
        $k['notes'][] = mb_substr($text, 0, 200);
        unset($k);
    }
    return [$keys, $problems, $facts];
}

/** Joins a bilingual paper and its key. @return array{0: ?array, 1: list<string>} [form, problems]; null on any problem. */
function academyParseExamBilingual(string $examId, array $paperLines, array $keyLines): array
{
    [$paper, $facts, $problems] = academyParseExamPaperLines($paperLines, $examId);
    [$keys, $p2, $keyFacts] = academyParseExamKeyBilingual($keyLines, $examId);
    array_push($problems, ...$p2);
    if ($paper === []) $problems[] = 'no questions in the paper';
    foreach (array_diff(array_keys($keys), array_keys($paper)) as $id) $problems[] = "{$id}: in the answer key but not in the paper";
    $questions = [];
    $keyed = [];
    $perLesson = [];
    $held = [];
    foreach ($paper as $id => $q) {
        if ($q['prompt']['ar'] === '' || $q['prompt']['en'] === '') $problems[] = "{$id}: prompt missing in Arabic or English";
        if (count($q['options']) < 2) $problems[] = "{$id}: fewer than two options";
        foreach ($q['options'] as $oid => $o) if ($o['ar'] === '' || $o['en'] === '') $problems[] = "{$id}: option {$oid} is missing its Arabic or English side";
        $k = $keys[$id] ?? null;
        if ($k === null) { $problems[] = "{$id}: no answer key"; continue; }
        $answer = $k['answer'] ?? null;
        if ($answer === null || !isset($q['options'][$answer])) { $problems[] = "{$id}: the key names an option the question does not have"; continue; }
        if (!empty($q['stableIds'])) {
            // The paper prints the stable option ids; the key's letter is checked against them, never re-keyed.
            if (!empty($k['optionIds']) && $k['optionIds'] !== $q['stableIds']) $problems[] = "{$id}: option mapping differs";
            $k['optionIds'] = $q['stableIds'];
            $k['answerId'] ??= $q['stableIds'][$answer];
            $k['useMappedIds'] = true;
        }
        if (isset($q['originalId'], $k['originalId']) && $q['originalId'] !== $k['originalId']) $problems[] = "{$id}: paper and key name different source questions";
        $k['originalId'] ??= $q['originalId'] ?? null;
        $k['lessonId'] ??= $q['lessonId'] ?? null;
        $declaredStable = !empty($keyFacts['stableOptions']);
        $stable = isset($k['answerId']) && ($declaredStable || !empty($k['optionIds']));
        // Existing letter-based forms retain their public option IDs; newly explicit stable-id forms use their declared IDs.
        $useMapped = $stable && ($declaredStable || !empty($k['useMappedIds']));
        if ($declaredStable && !$stable) $problems[] = "{$id}: missing declared stable answer identifier";
        if ($declaredStable && $stable) {
            foreach ($q['options'] as $oid => $_) {
                if (!in_array($oid, ['a','b','c'], true)) $problems[] = "{$id}: option {$oid} is outside declared stable mapping";
                else $k['optionIds'][$oid] = $id . '-O0' . (ord($oid) - ord('a') + 1);
            }
        }
        if ($stable && (array_diff(array_keys($q['options']), array_keys($k['optionIds'])) !== [] || count(array_unique($k['optionIds'])) !== count($q['options']))) $problems[] = "{$id}: incomplete or duplicate stable option mapping";
        if (isset($k['answerId']) && ($k['optionIds'][$answer] ?? null) !== $k['answerId']) $problems[] = "{$id}: display key and answer id disagree";
        if (isset($q['lessonId'], $k['lessonId']) && $q['lessonId'] !== $k['lessonId']) $problems[] = "{$id}: paper lesson and key lesson disagree";
        if (!empty($q['numbered'])) {
            if (($k['repeatedPrompt'] ?? null) !== $q['prompt']) $problems[] = "{$id}: numbered paper prompt does not match the answer bank";
            if (array_keys($k['repeatedOptions'] ?? []) !== array_keys($q['options'])) $problems[] = "{$id}: numbered paper options do not match the answer bank";
        }
        foreach ($k['repeatedOptions'] ?? [] as $oid => $o) {
            if (($q['options'][$oid] ?? null) !== $o) $problems[] = "{$id}: repeated bank option {$oid} differs from paper";
        }
        if (isset($keyFacts['display'][$id]) && $keyFacts['display'][$id] !== $answer) $problems[] = "{$id}: the display-order table names another option";
        if (isset($k['answerText']['ar']) && $k['answerText']['ar'] !== '' && axStrip($k['answerText']['ar']) !== axStrip($q['options'][$answer]['ar'])) {
            $problems[] = "{$id}: the key's answer text differs from option {$answer}";
        }
        if (!empty($k['strictAnswerText'])) {
            foreach (['ar','en'] as $lang) if (empty($k['answerText'][$lang]) || axStrip($k['answerText'][$lang]) !== axStrip($q['options'][$answer][$lang])) {
                $problems[] = "{$id}: the explicit {$lang} answer text differs from option {$answer}";
            }
        }
        if (!isset($k['lessonId'])) $problems[] = "{$id}: the key gives no lesson id";
        elseif (!academyIdValid('lesson', $k['lessonId'])) $problems[] = "{$id}: lesson id {$k['lessonId']} is not a lesson id";
        else $perLesson[$k['lessonId']] = ($perLesson[$k['lessonId']] ?? 0) + 1;
        $isHeld = $q['held'] || !empty($k['held']);
        if ($q['held'] !== !empty($k['held']) && isset($k['header'])) $problems[] = "{$id}: held in one document but not in the other";
        if ($isHeld) $held[] = $id;
        $options = [];
        foreach ($q['options'] as $oid => $o) $options[] = ['id' => $useMapped ? ($k['optionIds'][$oid] ?? $oid) : (string) $oid, 'text' => $o];
        $questions[] = array_filter(['id' => $id, 'lessonId' => $k['lessonId'] ?? null, 'originalId' => $k['originalId'] ?? null,
            'held' => $isHeld ?: null, 'skill' => $k['skill'] ?? null, 'prompt' => $q['prompt'], 'options' => $options], static fn(mixed $v): bool => $v !== null);
        $keyed[$id] = array_filter(['answer' => $useMapped ? $k['answerId'] : $answer, 'displayAnswer' => $useMapped ? $answer : null, 'answerId' => $k['answerId'] ?? null, 'answerText' => $k['answerText'] ?? null,
            'explanation' => $k['explanation'] ?? null, 'incorrect' => $k['incorrect'] ?? null, 'evidence' => $k['evidence'] ?? null,
            'links' => $k['links'] ?? null, 'sourceHeader' => !empty($k['strictAnswerText']) ? ($k['header'] ?? null) : null,
            'reviewNote' => $k['reviewNote'] ?? null, 'sourceMetadata' => $k['sourceMetadata'] ?? null,
            'sourceKeyMetadata' => $k['sourceKeyMetadata'] ?? null], static fn(mixed $v): bool => $v !== null);
    }
    if (isset($keyFacts['displayOrder'])) {
        if (count($keyFacts['displayOrder']) !== count($paper)) $problems[] = 'the short key lists ' . count($keyFacts['displayOrder']) . ' answers but the paper has ' . count($paper) . ' questions';
        else foreach (array_keys($paper) as $i => $id) {
            if (isset($keys[$id]['answer']) && $keys[$id]['answer'] !== $keyFacts['displayOrder'][$i]) $problems[] = "{$id}: the short key names another option";
        }
    }
    foreach ($keyFacts['coverage'] as $lesson => $n) {
        if (($perLesson[$lesson] ?? 0) !== $n) $problems[] = "coverage lists {$n} questions for {$lesson} but the key has " . ($perLesson[$lesson] ?? 0);
    }
    $declared = $facts['count'] ?? null;
    if ($declared !== null && $declared !== count($paper)) $problems[] = "the paper declares {$declared} questions but has " . count($paper);
    if (isset($facts['pass'], $keyFacts['pass']) && $facts['pass'] !== $keyFacts['pass']) $problems[] = 'the paper and the key state different pass marks';
    $pass = $facts['pass'] ?? $keyFacts['pass'] ?? null;
    if ($pass === null) $problems[] = 'no pass mark found (e.g. "Pass: 20/25")';
    elseif ($pass[1] !== count($paper)) $problems[] = "the pass mark is out of {$pass[1]} but the paper has " . count($paper) . ' questions';
    if ($problems !== []) return [null, $problems];
    return [['examId' => $examId, 'questionCount' => count($questions), 'passMark' => $pass[0], 'passTotal' => $pass[1],
        'instructions' => ['ar' => $facts['instructions']['ar'] ?? '', 'en' => $facts['instructions']['en'] ?? ''],
        'held' => $held, 'questions' => $questions, 'keys' => $keyed], []];
}

/** Exam documents in the inventory, grouped by exam id. @return array<string, array<string, array>> */
function academyExamDocuments(PDO $db): array
{
    $rows = $db->query("SELECT file_id, name, part, modified_time FROM academy_drive_files WHERE removed = 0 AND part LIKE 'exam\\_%' ESCAPE '\\' ORDER BY modified_time DESC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $exam = academyDriveExamPart((string) $r['name']);
        if ($exam === null) continue;
        $out[$exam[0]][$r['part']] ??= $r;
    }
    ksort($out);
    return $out;
}

/** Reads one exam from Drive and reports it. Saves nothing. Keys are counted, never returned. */
function academyExamExtract(PDO $db, AcademyDriveClient $drive, string $examId, ?callable $sleep = null): array
{
    $docs = academyExamDocuments($db)[$examId] ?? throw new InvalidArgumentException('No documents for this exam in the inventory; scan its folder first');
    $report = ['examId' => $examId, 'documents' => array_map(static fn(array $d): string => $d['name'], $docs), 'importable' => false, 'problems' => []];
    $read = static fn(array $doc): array => academyDocLines(academyDriveRetry(fn(): array => $drive->exportDocument($doc['file_id']), $sleep));
    $source = static fn(array $doc): array => ['fileId' => $doc['file_id'], 'modified' => $doc['modified_time']];
    $lines = [];
    $sources = [];
    // A document whose name carries the exam id but no known word is read and placed by what it holds.
    if (isset($docs['exam_other']) && (!isset($docs['exam_paper']) || !isset($docs['exam_key']))) {
        $otherLines = $read($docs['exam_other']);
        $role = academyExamDetectRole($otherLines, $examId);
        if ($role === 'combined' || $role === 'paper') {
            $docs['exam_paper'] ??= $docs['exam_other'];
            if ($docs['exam_paper'] === $docs['exam_other']) $lines['exam_paper'] = $otherLines;
        } elseif ($role === 'key') {
            $docs['exam_key'] ??= $docs['exam_other'];
            if ($docs['exam_key'] === $docs['exam_other']) $lines['exam_key'] = $otherLines;
        } else {
            $report['diagnostics'][] = ['code' => 'SOURCE_UNCLASSIFIED', 'document' => $docs['exam_other']['name']];
        }
    }
    // One bilingual paper, or separate Arabic and English forms; either way with an answer key, which may be a section
    // of the paper itself.
    $bilingual = isset($docs['exam_paper']) && !(isset($docs['exam_ar']) && isset($docs['exam_en']));
    $combined = false;
    if ($bilingual && !isset($docs['exam_key'])) {
        $lines['exam_paper'] ??= $read($docs['exam_paper']);
        $split = academyExamSplitCombined($lines['exam_paper'], $examId);
        if ($split !== null) {
            [$lines['exam_paper'], $lines['exam_key']] = $split;
            $sources['exam_paper'] = $sources['exam_key'] = $source($docs['exam_paper']);
            $report['diagnostics'][] = ['code' => 'COMBINED_DOCUMENT', 'document' => $docs['exam_paper']['name']];
            $combined = true;
        }
    }
    $needed = $bilingual ? ['exam_paper', 'exam_key'] : ['exam_ar', 'exam_en', 'exam_key'];
    foreach ($needed as $need) if (!isset($docs[$need]) && !isset($lines[$need])) {
        $report['problems'][] = "missing document: {$need}";
        $report['diagnostics'][] = ['code' => 'SOURCE_NOT_INDEXED', 'part' => $need];
    }
    if ($report['problems'] !== []) return $report + ['form' => null];
    foreach ($needed as $part) {
        $lines[$part] ??= $read($docs[$part]);
        $sources[$part] ??= $source($docs[$part]);
    }
    [$form, $problems] = $bilingual
        ? academyParseExamBilingual($examId, $lines['exam_paper'], $lines['exam_key'])
        : academyParseExamForm($examId, $lines['exam_ar'], $lines['exam_en'], $lines['exam_key']);
    if ($problems !== []) $report['diagnostics'][] = ['code' => preg_grep('/key names|display key|short key|display-order/', $problems) !== [] ? 'INVALID_ANSWER_KEY' : 'PARTIAL_EXTRACTION', 'count' => count($problems)];
    if ($combined) $report['combined'] = true;
    $report['problems'] = $problems;
    $report['importable'] = $form !== null;
    if ($form !== null) {
        $lessons = array_count_values(array_map(static fn(array $q): string => (string) ($q['lessonId'] ?? ''), $form['questions']));
        $report += ['questionCount' => $form['questionCount'], 'passMark' => $form['passMark'] . '/' . $form['passTotal'],
            'keyed' => count($form['keys']), 'lessonsCovered' => count(array_filter(array_keys($lessons)))];
        if (($form['held'] ?? []) !== []) {
            $report['held'] = $form['held'];
            $report['warnings'][] = count($form['held']) . ' items are held for review in the documents themselves; the form is a draft and is not to be administered or scored until they are approved';
        }
    }
    return $report + ['form' => $form, 'sources' => $sources];
}

/**
 * Stores the exam form as a new revision (only when its content changed) and the exam blueprint as a draft.
 * @return array{examId: string, revision: int, changed: bool, blueprint: string}
 */
function academyExamImport(PDO $db, AcademyDriveClient $drive, string $examId, string $actor, bool $commit, ?callable $sleep = null): array
{
    $x = academyExamExtract($db, $drive, $examId, $sleep);
    if (!$x['importable']) throw new InvalidArgumentException('The exam is not importable: ' . implode('; ', array_slice($x['problems'], 0, 10)));
    $form = $x['form'];
    $questions = json_encode($form['questions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $keys = json_encode($form['keys'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $sha = hash('sha256', $questions . "\n" . $keys . "\n" . $form['passMark'] . '/' . $form['passTotal']);
    $last = $db->prepare('SELECT revision, content_sha256 FROM academy_exam_forms WHERE exam_id = ? ORDER BY revision DESC LIMIT 1');
    $last->execute([$examId]);
    $prev = $last->fetch(PDO::FETCH_ASSOC) ?: null;
    $changed = $prev === null || $prev['content_sha256'] !== $sha;
    $revision = $changed ? (int) ($prev['revision'] ?? 0) + 1 : (int) $prev['revision'];
    // The owner's decisions on the exam page (a form revision written by a person) are never replaced by an automatic
    // re-import: an unchanged Drive copy keeps them; a changed one is a conflict the owner settles on the exam page.
    $owner = academyExamOwnerForm($db, $examId);
    if ($owner !== null) {
        if ($owner['importedSha'] === $sha) {
            return ['examId' => $examId, 'revision' => $owner['revision'], 'changed' => false,
                'blueprint' => 'kept: the owner decided on form revision ' . $owner['revision'] . ' and the Drive copy has not changed'] + ($commit ? [] : ['dryRun' => true]);
        }
        throw new InvalidArgumentException('conflict: the owner decided on form revision ' . $owner['revision'] . ' in the dashboard and the Drive copy changed since; settle it on the exam page');
    }
    $blueprint = ['id' => $examId, 'questionCount' => $form['questionCount'],
        'passMark' => (int) ceil($form['passMark'] * $form['questionCount'] / $form['passTotal']), 'fixedForm' => $revision,
        'instructions' => $form['instructions'], 'sourceDocuments' => $x['sources']];
    if (!$commit) return ['examId' => $examId, 'revision' => $revision, 'changed' => $changed, 'blueprint' => 'preview', 'dryRun' => true];
    return academyTx($db, function () use ($db, $examId, $form, $questions, $keys, $sha, $changed, $revision, $blueprint, $actor, $x): array {
        if ($changed) {
            $db->prepare('INSERT INTO academy_exam_forms(exam_id, revision, content_sha256, question_count, pass_mark, pass_total, questions, keys, sources, actor, created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$examId, $revision, $sha, $form['questionCount'], $form['passMark'], $form['passTotal'],
                $questions, $keys, json_encode($x['sources']), ACADEMY_IMPORT_ACTOR_PREFIX . $actor, time()]);
        }
        $report = academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'drive exam ' . $examId, 'items' => [['kind' => 'exam', 'body' => $blueprint]]],
            ACADEMY_IMPORT_ACTOR_PREFIX . $actor, true);
        return ['examId' => $examId, 'revision' => $revision, 'changed' => $changed, 'blueprint' => $report['items'][0]['outcome'] ?? 'unknown',
            'detail' => $report['items'][0]['detail'] ?? ''];
    });
}

/**
 * When the latest form of [examId] was written by a person (the owner's decisions), its revision and the content hash
 * of the last form imported from Drive before it; otherwise null.
 * @return ?array{revision: int, importedSha: ?string}
 */
function academyExamOwnerForm(PDO $db, string $examId): ?array
{
    $rows = $db->prepare('SELECT revision, content_sha256, actor FROM academy_exam_forms WHERE exam_id = ? ORDER BY revision DESC');
    $rows->execute([$examId]);
    $latest = null;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byPerson = str_starts_with((string) $row['actor'], 'user:');
        if ($latest === null) {
            if (!$byPerson) return null;
            $latest = ['revision' => (int) $row['revision'], 'importedSha' => null];
            continue;
        }
        if (!$byPerson) return ['revision' => $latest['revision'], 'importedSha' => (string) $row['content_sha256']];
    }
    return $latest;
}

/** Exams found in Drive and stored, for the readiness report and the dashboard. Never returns keys. */
function academyExamStatus(PDO $db): array
{
    $docs = academyExamDocuments($db);
    $stored = $db->query('SELECT exam_id, MAX(revision) revision, question_count, pass_mark, pass_total, created_at FROM academy_exam_forms GROUP BY exam_id')->fetchAll(PDO::FETCH_ASSOC);
    $byId = [];
    foreach ($stored as $s) $byId[$s['exam_id']] = $s;
    $out = [];
    foreach (array_unique(array_merge(array_keys($docs), array_keys($byId))) as $id) {
        $out[] = ['examId' => $id, 'documents' => array_keys($docs[$id] ?? []), 'stored' => isset($byId[$id]),
            'revision' => isset($byId[$id]) ? (int) $byId[$id]['revision'] : null, 'questionCount' => isset($byId[$id]) ? (int) $byId[$id]['question_count'] : null,
            'passMark' => isset($byId[$id]) ? $byId[$id]['pass_mark'] . '/' . $byId[$id]['pass_total'] : null,
            'draft' => academyItem($db, 'exam', $id) !== null];
    }
    usort($out, static fn(array $a, array $b): int => strcmp($a['examId'], $b['examId']));
    return $out;
}
