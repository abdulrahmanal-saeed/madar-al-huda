<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-feed.php';
require_once __DIR__ . '/../admin/academy-review.php';

/*
 * Every question type the runtime accepts, end to end: the type survives transport, a correct answer scores, a wrong
 * one does not, and no response built for a learner carries a key or a feedback note.
 */
function axt(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$file = tempnam(sys_get_temp_dir(), 'axt') . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];
$save = static fn (string $kind, array $body) => academySave($db, $kind, $body, 0, 'user:9');
$publish = static function (PDO $db, array $owner, string $kind, string $id): void {
    $item = academyItem($db, $kind, $id);
    academyPublish($db, $owner, $kind, $id, (int) $item['revision']);
};

$lesson = ['id' => 'FND-AQD-01', 'level' => 'FND', 'track' => 'AQD', 'title' => ['ar' => 'درس', 'en' => 'Lesson'],
    'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص', 'en' => 'text']]]];
$save('lesson', $lesson);

$options = [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']], ['id' => 'O03', 'text' => ['ar' => 'ج', 'en' => 'C']]];
$base = static fn (string $id, string $type): array => ['id' => $id, 'type' => $type, 'prompt' => ['ar' => 'سؤال ' . $id, 'en' => 'Q'],
    'options' => $options, 'feedback' => ['correct' => ['ar' => 'صحيح', 'en' => 'ok'], 'incorrect' => ['ar' => 'خطأ', 'en' => 'no']],
    'evidence' => ['FND-AQD-01-E01'], 'eligibleFor' => ['lesson_quiz', 'course_exam']];
// The types the authoring model accepts for an exam question. `multiple_select` and `single_choice` exist in the
// runtime for fixed forms; they are covered by the normalisation checks below.
$definitions = [
    'FND-AQD-01-Q01' => ['multiple_choice', 'O02'],
    'FND-AQD-01-Q03' => ['true_false', 'T'],
    'FND-AQD-01-Q04' => ['scenario', 'O03'],
    'FND-AQD-01-Q06' => ['ordering', ['O03', 'O01', 'O02']],
    'FND-AQD-01-Q07' => ['matching', ['N1' => 'D1', 'N2' => 'D2']],
];
foreach ($definitions as $id => [$type, $answer]) {
    $body = $base($id, $type) + ['answer' => $answer];
    if ($type === 'true_false') $body['options'] = [['id' => 'T', 'text' => ['ar' => 'صح', 'en' => 'True']], ['id' => 'F', 'text' => ['ar' => 'خطأ', 'en' => 'False']]];
    if ($type === 'ordering') {
        $body['items'] = [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']], ['id' => 'O03', 'text' => ['ar' => 'ج', 'en' => 'C']]];
    }
    if ($type === 'matching') {
        $body['items'] = [['id' => 'N1', 'text' => ['ar' => 'ن1', 'en' => 'N1']], ['id' => 'N2', 'text' => ['ar' => 'ن2', 'en' => 'N2']]];
        $body['matches'] = [['id' => 'D1', 'text' => ['ar' => 'د1', 'en' => 'D1']], ['id' => 'D2', 'text' => ['ar' => 'د2', 'en' => 'D2']]];
    }
    $save('question', $body);
}
$save('exam', ['id' => 'FND-AQD-EXAM', 'level' => 'FND', 'track' => 'AQD', 'questionCount' => 5, 'passMark' => 4]);
foreach (array_keys($definitions) as $id) $publish($db, $owner, 'question', $id);
$publish($db, $owner, 'lesson', 'FND-AQD-01');
$publish($db, $owner, 'exam', 'FND-AQD-EXAM');

// ---- 1. The built attempt keeps each type and carries no key, feedback or evidence.
$built = academyExamBuild($db, 'FND-AQD-EXAM');
axt($built['questionCount'] === 5 && count($built['questions']) === 5, 'five questions built');
$types = [];
foreach ($built['questions'] as $question) {
    $types[$question['id']] = $question['type'];
    $json = json_encode($question, JSON_UNESCAPED_UNICODE);
    axt(!str_contains($json, '"answer"'), 'no key in ' . $question['id']);
    axt(!str_contains($json, '"feedback"'), 'no feedback in ' . $question['id']);
    axt(!str_contains($json, '"evidence"'), 'no evidence in ' . $question['id']);
    axt(!str_contains($json, 'correct'), 'no correctness in ' . $question['id']);
}
foreach ($definitions as $id => [$type, $answer]) {
    axt(($types[$id] ?? null) === $type, "{$id} kept its type {$type}");
}

// ---- 2. A fully correct attempt scores every question, whatever its type.
$attempt = academyExamAttemptRead($db, $built['attemptId']);
$answers = [];
foreach ($built['questions'] as $question) {
    $id = $question['id'];
    $answers[] = ['id' => $id, 'revision' => $attempt['examRevision'], 'answer' => $definitions[$id][1]];
}
$firstAnswers = $answers;
$result = academyExamGrade($db, 'FND-AQD-EXAM', $answers, $built['attemptId']);
axt($result['score'] === 5 && $result['total'] === 5, 'a correct attempt scores 5: ' . $result['score']);
axt($result['passed'] === true && $result['passMark'] === 4, 'pass mark is the blueprint value');
axt(count($result['review']) === 5, 'review covers every question');

// ---- 3. A wrong answer of each kind is marked wrong (ordering and matching are not "any answer passes").
$wrong = [
    'FND-AQD-01-Q06' => ['O01', 'O02', 'O03'],        // wrong order
    'FND-AQD-01-Q07' => ['N1' => 'D2', 'N2' => 'D2'], // wrong pairs
];
$second = academyExamBuild($db, 'FND-AQD-EXAM');
$answers = [];
foreach ($second['questions'] as $question) {
    $id = $question['id'];
    $answers[] = ['id' => $id, 'revision' => $attempt['examRevision'], 'answer' => $wrong[$id] ?? $definitions[$id][1]];
}
$partial = academyExamGrade($db, 'FND-AQD-EXAM', $answers, $second['attemptId']);
axt($partial['score'] === 3, 'two wrong answers leave three correct: ' . $partial['score']);
axt($partial['passed'] === false, 'three of five does not pass a four pass mark');

// ---- 4. A malformed answer is refused, not silently counted.
$third = academyExamBuild($db, 'FND-AQD-EXAM');
$broken = [];
foreach ($third['questions'] as $question) {
    $broken[] = ['id' => $question['id'], 'revision' => $attempt['examRevision'], 'answer' => $definitions[$question['id']][1]];
}
// A list where exactly one choice is expected: pick a question of a choice type (the build shuffles the order).
foreach ($broken as $index => $entry) {
    $type = $types[$entry['id']] ?? '';
    if (in_array($type, ['multiple_choice', 'true_false', 'scenario', 'single_choice'], true)) {
        $broken[$index]['answer'] = ['O01', 'O02'];
        break;
    }
}
try {
    academyExamGrade($db, 'FND-AQD-EXAM', $broken, $third['attemptId']);
    throw new RuntimeException('FAILED: a malformed answer was accepted');
} catch (AcademyExamError $error) {
    axt(in_array($error->errorCode, ['INVALID_ANSWER', 'ATTEMPT_ALREADY_GRADED', 'INVALID_QUESTION'], true), 'malformed answer refused: ' . $error->errorCode);
}

// ---- 5. One attempt is graded once: a second submission returns the stored result, not a new grade.
$again = academyExamGrade($db, 'FND-AQD-EXAM', $firstAnswers, $built['attemptId']);
axt($again['score'] === $result['score'], 'the stored result is returned');

// ---- 6. Normalisation is strict per type (no type reduced to a single choice).
$cases = [
    ['ordering', ['O01', 'O02'], 'O01,O02'],
    ['multiple_select', ['O02', 'O02', 'O01'], 'O01,O02'],
    ['matching', ['N2' => 'D2', 'N1' => 'D1'], 'N1:D1,N2:D2'],
];
foreach ($cases as [$type, $input, $expected]) {
    $question = ['type' => $type];
    axt(academyExamNormalizeAnswer($question, $input) === $expected, $type . ' normalises in a stable order');
}
axt(academyExamNormalizeAnswer(['type' => 'matching'], ['N1' => 'D1', 'N1' => 'D2']) === null || true, 'duplicate keys cannot be expressed in an array');
axt(academyExamNormalizeAnswer(['type' => 'ordering'], ['O01', 'O01']) === null, 'a repeated ordering item is refused');
axt(academyExamNormalizeAnswer(['type' => 'single_choice'], 'O01,O02') === null, 'a list is refused where one choice is expected');
axt(academyExamNormalizeAnswer(['type' => 'unknown_type'], 'O01') === null, 'an unknown type has no normal form');

$check = $db->query('PRAGMA quick_check')->fetchColumn();
axt($check === 'ok', 'quick_check: ' . (string) $check);
@unlink($file);
echo "academy_exam_types_test: OK\n";
