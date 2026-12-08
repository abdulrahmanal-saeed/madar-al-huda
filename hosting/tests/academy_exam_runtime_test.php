<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-review.php';
require __DIR__ . '/../admin/academy-feed.php';

/*
 * Exam runtime: attempts pinned to the version they began with, graded once, every refusal with its own code,
 * all question types the sources use, and no key before grading. Synthetic wording only.
 */
function aer(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function aerCode(callable $f, string $code): AcademyExamError
{
    try { $f(); } catch (AcademyExamError $e) { aer($e->errorCode === $code, "expected {$code}, got {$e->errorCode}: " . $e->getMessage()); return $e; }
    throw new RuntimeException("FAILED: expected {$code}");
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];
$E = 'FND-FINAL';
$opt = static fn (array $ids): array => array_map(static fn (string $i): array => ['id' => $i, 'text' => ['ar' => "خيار {$i}", 'en' => "Option {$i}"]], $ids);
$q = static fn (int $n, string $type, array $options, array $extra = []): array => ['id' => sprintf('%s-Q%03d', $E, $n), 'type' => $type,
    'prompt' => ['ar' => "سؤال {$n}؟", 'en' => "Question {$n}?"], 'options' => $opt($options), 'lessonId' => 'FND-AQD-0' . $n] + $extra;
$form = static function (int $revision, array $questions, array $keys, int $pass) use ($db, $E): void {
    $db->prepare('INSERT INTO academy_exam_forms(exam_id, revision, content_sha256, question_count, pass_mark, pass_total, questions, keys, sources, actor, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$E, $revision, hash('sha256', (string) $revision), count($questions), $pass, count($questions), json_encode($questions), json_encode($keys), '{}', 'import:test', time()]);
};
$questions = [
    $q(1, 'single_choice', ['a', 'b', 'c']),
    $q(2, 'multiple_select', ['a', 'b', 'c', 'd']),
    $q(3, 'true_false', ['T', 'F']),
    $q(4, 'ordering', ['a', 'b', 'c']),
    $q(5, 'matching', ['1', '2', '3'], ['matches' => $opt(['x', 'y', 'z'])]),
];
$keys = [
    "{$E}-Q001" => ['answer' => 'b', 'explanation' => ['ar' => 'لأن.', 'en' => 'Because.']],
    "{$E}-Q002" => ['answer' => 'c, a'],
    "{$E}-Q003" => ['answer' => 'F'],
    "{$E}-Q004" => ['answer' => 'c,a,b'],
    "{$E}-Q005" => ['answer' => '1-y, 2-z, 3-x'],
];
$form(1, $questions, $keys, 4);
academySave($db, 'exam', ['id' => $E, 'questionCount' => 5, 'passMark' => 4, 'fixedForm' => 1], 0, 'import:test');

// Not published: its own code. Unknown id: its own code.
aerCode(fn() => academyExamBuild($db, $E), 'EXAM_NOT_PUBLISHED');
aerCode(fn() => academyExamBuild($db, 'INT-FINAL'), 'EXAM_NOT_FOUND');
aerCode(fn() => academyExamBuild($db, 'FND-AQD-01'), 'EXAM_NOT_FOUND');
academyPublish($db, $owner, 'exam', $E, 1);

// Build: pinned attempt, the form as written, no key anywhere.
$t0 = 1_900_000_000;
$a = academyExamBuild($db, $E, $t0);
aer(str_starts_with($a['attemptId'], 'a1.' . $E . '.1.') && $a['examRevision'] === 1 && $a['formRevision'] === 1 && $a['passMark'] === 4, 'attempt pinned ' . $a['attemptId']);
aer(array_column($a['questions'], 'type') === ['single_choice', 'multiple_select', 'true_false', 'ordering', 'matching'], 'question types served');
aer(array_column($a['questions'][4]['matches'], 'id') === ['x', 'y', 'z'], 'matching targets served');
$json = json_encode($a);
foreach (['"answer"', 'Because', 'lessonId', '1-y', 'c,a,b', 'explanation'] as $leak) aer(!str_contains($json, $leak), "no {$leak} in the attempt");

// Grading every type; answers in the shapes the app or an old client sends.
$send = static fn (array $given, int $rev = 1): array => array_map(static fn (string $id, mixed $v): array => ['id' => $id, 'revision' => $rev, 'answer' => $v], array_keys($given), array_values($given));
$right = ["{$E}-Q001" => 'b', "{$E}-Q002" => ['a', 'c'], "{$E}-Q003" => 'F', "{$E}-Q004" => ['c', 'a', 'b'], "{$E}-Q005" => ['3' => 'x', '1' => 'y', '2' => 'z']];
$g = academyExamGrade($db, $E, $send($right), $a['attemptId'], $t0 + 60);
aer($g['score'] === 5 && $g['total'] === 5 && $g['passed'] === true && $g['percent'] === 100.0 && $g['replayed'] === false, 'all types graded ' . json_encode($g['review']));
aer($g['review'][1]['answer'] === 'a,c' && $g['review'][4]['answer'] === '1:y,2:z,3:x', 'keys shown only after grading, normalized');

// Idempotent: same answers return the stored result; other answers are refused; nothing is counted twice.
$again = academyExamGrade($db, $E, $send($right), $a['attemptId'], $t0 + 120);
aer($again['replayed'] === true && $again['score'] === 5, 'resubmission returns the stored result');
aerCode(fn() => academyExamGrade($db, $E, $send(['Q' => null] + $right), $a['attemptId'], $t0 + 120), 'ATTEMPT_ALREADY_SUBMITTED');
$wrong = $right; $wrong["{$E}-Q001"] = 'a';
aerCode(fn() => academyExamGrade($db, $E, $send($wrong), $a['attemptId'], $t0 + 120), 'ATTEMPT_ALREADY_SUBMITTED');
aer((int) $db->query('SELECT COUNT(*) FROM academy_exam_attempts')->fetchColumn() === 1, 'one stored result per attempt');
$row = $db->query('SELECT * FROM academy_exam_attempts')->fetch();
aer(array_keys($row) === ['attempt_id', 'exam_id', 'exam_revision', 'form_revision', 'answers_sha256', 'result', 'submitted_at'], 'no identity stored with a result');
$blocked = false;
try { $db->exec("UPDATE academy_exam_attempts SET result = '{}'"); } catch (PDOException $e) { $blocked = str_contains($e->getMessage(), 'immutable'); }
aer($blocked, 'graded attempts cannot be changed (no score from a client)');

// Unanswered and partial-order answers are wrong, never dropped; the total stays.
$b = academyExamBuild($db, $E, $t0);
$part = ["{$E}-Q001" => null, "{$E}-Q002" => ['a'], "{$E}-Q003" => 'T', "{$E}-Q004" => ['a', 'b', 'c'], "{$E}-Q005" => ['1' => 'y', '2' => 'x', '3' => 'z']];
$g = academyExamGrade($db, $E, $send($part), $b['attemptId'], $t0 + 5);
aer($g['score'] === 0 && $g['total'] === 5 && $g['passed'] === false && $g['review'][0]['given'] === null, 'wrong and unanswered count as zero, total kept');
aer($g['review'][0]['feedback'] === ['ar' => 'لأن.', 'en' => 'Because.'], 'feedback after grading');

// Bad attempts: tampered, foreign, expired, malformed answers, foreign question.
$c = academyExamBuild($db, $E, $t0);
aerCode(fn() => academyExamGrade($db, $E, $send($right), substr($c['attemptId'], 0, -1) . 'x', $t0), 'ATTEMPT_NOT_FOUND');
aerCode(fn() => academyExamGrade($db, 'INT-FINAL', $send($right), $c['attemptId'], $t0), 'ATTEMPT_NOT_FOUND');
aerCode(fn() => academyExamGrade($db, $E, $send($right), $c['attemptId'], $t0 + ACADEMY_EXAM_ATTEMPT_TTL + 1), 'ATTEMPT_NOT_FOUND');
aerCode(fn() => academyExamGrade($db, $E, $send(['nope' => 'a'] + $right), $c['attemptId'], $t0), 'INVALID_ANSWER');
$bad = $right; $bad["{$E}-Q002"] = ['a', ['x']];
aerCode(fn() => academyExamGrade($db, $E, $send($bad), $c['attemptId'], $t0), 'INVALID_ANSWER');
$foreign = $right; unset($foreign["{$E}-Q005"]); $foreign['FND-FINAL-Q099'] = 'a';
aerCode(fn() => academyExamGrade($db, $E, $send($foreign), $c['attemptId'], $t0), 'INVALID_QUESTION');
aerCode(fn() => academyExamGrade($db, $E, $send($right, 7), $c['attemptId'], $t0), 'EXAM_VERSION_NOT_FOUND');
aer((int) $db->query('SELECT COUNT(*) FROM academy_exam_attempts')->fetchColumn() === 2, 'refused submissions store nothing');

// A new version published while an attempt is open: that attempt is graded on its own version, the next uses the new one.
$open = academyExamBuild($db, $E, $t0);
$keys2 = $keys; $keys2["{$E}-Q001"] = ['answer' => 'c'];
$form(2, $questions, $keys2, 3);
academySave($db, 'exam', ['id' => $E, 'questionCount' => 5, 'passMark' => 3, 'fixedForm' => 2], 1, 'import:test');
academyPublish($db, $owner, 'exam', $E, 2);
$g = academyExamGrade($db, $E, $send($right), $open['attemptId'], $t0 + 30);
aer($g['score'] === 5 && $g['passMark'] === 4 && $g['examRevision'] === 1, 'open attempt graded on the version it began with');
$next = academyExamBuild($db, $E, $t0 + 40);
aer($next['examRevision'] === 2 && $next['formRevision'] === 2 && $next['passMark'] === 3, 'next attempt gets the new version');
$right2 = $right; $right2["{$E}-Q001"] = 'c';
$g2 = academyExamGrade($db, $E, $send($right2, 2), $next['attemptId'], $t0 + 50);
aer($g2['score'] === 5 && $g2['passMark'] === 3, 'new version graded with its own key and pass mark');
// Apps without attempt ids: graded against the published version whose form they answered.
aer(academyExamGrade($db, $E, $send($right, 1))['passMark'] === 4, 'legacy client on the old form uses the old pass mark');
aer(academyExamGrade($db, $E, $send($right2, 2))['score'] === 5, 'legacy client on the current form');

// Archived exam: no new attempt; an attempt begun before still finishes.
$late = academyExamBuild($db, $E, $t0 + 60);
academyArchive($db, $owner, 'exam', $E, 'test');
aerCode(fn() => academyExamBuild($db, $E), 'EXAM_NOT_PUBLISHED');
aer(academyExamGrade($db, $E, $send($right2, 2), $late['attemptId'], $t0 + 90)['score'] === 5, 'an attempt in progress survives archiving');

// Held or unkeyed questions: the exam cannot start, with the reason; ids only, never a key; no publishing.
$held = $questions; $held[1]['held'] = true;
$form(3, $held, $keys, 4);
academyUnpublish($db, $owner, 'exam', $E);
academySave($db, 'exam', ['id' => $E, 'questionCount' => 5, 'passMark' => 4, 'fixedForm' => 3], 2, 'import:test');
$problems = academyTechnicalProblems($db, 'exam', $E);
aer(count($problems) === 1 && str_contains($problems[0], "{$E}-Q002"), 'held item listed for the owner');
try { academyPublish($db, $owner, 'exam', $E, 3); aer(false, 'held exam published'); } catch (InvalidArgumentException $e) { aer(str_contains($e->getMessage(), 'held'), 'held exam cannot be published'); }
$db->exec("UPDATE academy_items SET status = 'published', published_revision = 3 WHERE id = '{$E}'"); // as if published before this check existed
$e = aerCode(fn() => academyExamBuild($db, $E), 'INVALID_EXAM_CONFIGURATION');
aer(str_contains($e->getMessage(), "{$E}-Q002") && !str_contains($e->getMessage(), 'c, a'), 'reason names the item, not the key');
$nokey = $keys; unset($nokey["{$E}-Q004"]);
$form(4, $questions, $nokey, 4);
academySave($db, 'exam', ['id' => $E, 'questionCount' => 5, 'passMark' => 4, 'fixedForm' => 4], 3, 'import:test');
$db->exec("UPDATE academy_items SET status = 'published', published_revision = 4 WHERE id = '{$E}'");
aerCode(fn() => academyExamBuild($db, $E), 'INVALID_ANSWER_KEY');
$badkey = $keys; $badkey["{$E}-Q004"] = ['answer' => 'c,a'];
aer(academyExamKeyProblem($questions[3], $badkey["{$E}-Q004"]) !== null, 'an ordering key must order every item');
aer(academyExamKeyProblem($questions[4], ['answer' => '1-y, 2-q, 3-x']) !== null, 'a matching key must name real targets');
aer(academyExamKeyProblem($questions[0], ['answer' => 'z']) !== null && academyExamKeyProblem($questions[0], ['answer' => 'b']) === null, 'single choice key checked');

// Normalization is order-insensitive where it should be, and only there.
aer(academyExamNormalizeAnswer($questions[1], 'c ، a') === 'a,c', 'Arabic comma and spaces in a multiple-choice key');
aer(academyExamNormalizeAnswer($questions[3], 'b,a,c') !== academyExamNormalizeAnswer($questions[3], 'a,b,c'), 'order matters for ordering');
aer(academyExamNormalizeAnswer($questions[4], '2→z, 1-y, 3:x') === '1:y,2:z,3:x', 'matching pairs in several notations');
aer(academyExamNormalizeAnswer($questions[0], 'a,b') === null, 'a single choice takes one option');
aer(academyExamNormalizeAnswer(['type' => 'multiple_choice'], 'b') === 'b' && academyExamNormalizeAnswer(['type' => 'multiple_choice'], 'a,b') === null, 'multiple_choice is one answer, as in lesson quizzes');
echo "academy exam runtime tests passed\n";
