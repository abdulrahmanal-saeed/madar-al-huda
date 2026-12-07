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

function academyExamQuestionRe(string $examId): string
{
    return '/^(' . preg_quote($examId, '/') . '-Q\d{3})\s*$/u';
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
            $questions[$cur] = ['prompt' => '', 'options' => []];
            continue;
        }
        if ($cur === null) {
            if (preg_match('/(?:النجاح|Pass(?:ing)?(?:\s*mark)?)\s*:?\s*([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/u', $text, $p) === 1) $facts['pass'] = [axDigits($p[1]), axDigits($p[2])];
            if (preg_match('/([\d٠-٩]+)\s*(?:سؤال|questions?)/u', $text, $c) === 1) $facts['count'] = axDigits($c[1]);
            if (preg_match('/^(?:التعليمات|Instructions)\s*:\s*(.*)$/u', $text, $i) === 1) $facts['instructions'] = $i[1];
            continue;
        }
        if (($o = axM('/^([a-z])[.)]\s+(.*)$/', $text)) !== null) {
            $questions[$cur]['options'][$o[1]] = $o[2];
            continue;
        }
        if ($questions[$cur]['options'] === [] && $questions[$cur]['prompt'] === '') { $questions[$cur]['prompt'] = $text; continue; }
        if ($questions[$cur]['options'] === []) { $questions[$cur]['prompt'] .= "\n" . $text; continue; }
        $problems[] = "{$cur}: line not placed in the {$lang} form: " . mb_substr($text, 0, 80);
    }
    return [$questions, $facts, $problems];
}

/** @return array{0: array<string, array>, 1: array, 2: list<string>} [keys by question id, header facts, problems] */
function academyParseExamKeyLines(array $lines, string $examId): array
{
    $fields = ['Correct Answer' => 'answer', 'Answer AR' => 'answerAr', 'Answer EN' => 'answerEn', 'Explanation AR' => 'explanationAr',
        'Explanation EN' => 'explanationEn', 'Incorrect Answer Feedback AR' => 'incorrectAr', 'Incorrect Answer Feedback EN' => 'incorrectEn',
        'Lesson ID' => 'lessonId', 'Original Question ID' => 'originalId', 'Evidence Reference' => 'evidence', 'Source Reference' => 'source'];
    $keys = [];
    $facts = [];
    $problems = [];
    $cur = null;
    foreach ($lines as [$style, $text]) {
        $text = axStrip($text);
        if ($text === '') continue;
        if (($m = axM(academyExamQuestionRe($examId), $text)) !== null) {
            $cur = $m[1];
            if (isset($keys[$cur])) $problems[] = "{$cur}: appears more than once in the answer key";
            $keys[$cur] = [];
            continue;
        }
        if ($cur === null) {
            if (preg_match('/Pass\s*:?\s*([\d٠-٩]+)\s*\/\s*([\d٠-٩]+)/u', $text, $p) === 1) $facts['pass'] = [axDigits($p[1]), axDigits($p[2])];
            continue;
        }
        if (($f = axM('/^(' . implode('|', array_map('axQ', array_keys($fields))) . ')\s*:\s*(.*)$/', $text)) !== null) {
            $keys[$cur][$fields[$f[1]]] = str_replace('\\_', '_', $f[2]);
            continue;
        }
        $problems[] = "{$cur}: line not placed in the answer key: " . mb_substr($text, 0, 80);
    }
    return [$keys, $facts, $problems];
}

/**
 * Joins the two forms and the key. @return array{0: ?array, 1: list<string>} [form, problems]; form is null when
 * any problem was found (nothing partial is stored).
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
        $e = $en[$id] ?? ['prompt' => '', 'options' => []];
        if ($q['prompt'] === '' || $e['prompt'] === '') $problems[] = "{$id}: prompt missing in Arabic or English";
        if (count($q['options']) < 2) $problems[] = "{$id}: fewer than two options";
        if (array_keys($q['options']) !== array_keys($e['options'])) $problems[] = "{$id}: the Arabic and English options differ";
        $k = $keys[$id] ?? null;
        if ($k === null) { $problems[] = "{$id}: no answer key"; continue; }
        if (!isset($k['answer']) || !isset($q['options'][$k['answer']])) $problems[] = "{$id}: the key names an option the question does not have";
        if (isset($k['lessonId']) && !academyIdValid('lesson', $k['lessonId'])) $problems[] = "{$id}: lesson id {$k['lessonId']} is not a lesson id";
        $options = [];
        foreach ($q['options'] as $oid => $text) $options[] = ['id' => (string) $oid, 'text' => ['ar' => $text, 'en' => $e['options'][$oid] ?? '']];
        $questions[] = array_filter(['id' => $id, 'lessonId' => $k['lessonId'] ?? null, 'originalId' => $k['originalId'] ?? null,
            'prompt' => ['ar' => $q['prompt'], 'en' => $e['prompt']], 'options' => $options], static fn(mixed $v): bool => $v !== null);
        $keyed[$id] = array_filter(['answer' => $k['answer'] ?? null,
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
    foreach (['exam_ar', 'exam_en', 'exam_key'] as $need) if (!isset($docs[$need])) $report['problems'][] = "missing document: {$need}";
    if ($report['problems'] !== []) return $report + ['form' => null];
    $lines = [];
    $sources = [];
    foreach (['exam_ar', 'exam_en', 'exam_key'] as $part) {
        $lines[$part] = academyDocLines(academyDriveRetry(fn(): array => $drive->exportDocument($docs[$part]['file_id']), $sleep));
        $sources[$part] = ['fileId' => $docs[$part]['file_id'], 'modified' => $docs[$part]['modified_time']];
    }
    [$form, $problems] = academyParseExamForm($examId, $lines['exam_ar'], $lines['exam_en'], $lines['exam_key']);
    $report['problems'] = $problems;
    $report['importable'] = $form !== null;
    if ($form !== null) {
        $lessons = array_count_values(array_map(static fn(array $q): string => (string) ($q['lessonId'] ?? ''), $form['questions']));
        $report += ['questionCount' => $form['questionCount'], 'passMark' => $form['passMark'] . '/' . $form['passTotal'],
            'keyed' => count($form['keys']), 'lessonsCovered' => count(array_filter(array_keys($lessons)))];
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
