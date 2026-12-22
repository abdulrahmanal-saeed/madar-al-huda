<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-review.php';
require __DIR__ . '/../admin/academy-feed.php';
require __DIR__ . '/../admin/academy-assessment.php';

/*
 * M4-02 / REQ-046, REQ-048: assessment settings are drafts until previewed and confirmed; attempts keep the rules they
 * began with; nothing reveals an answer to a student; a broken reference or a prerequisite cycle is refused.
 * Synthetic wording only.
 */
function aas(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function aasRejects(callable $f, string $needle, string $label): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { aas(str_contains($e->getMessage(), $needle), "{$label}: wrong reason: " . $e->getMessage()); return; }
    throw new RuntimeException("FAILED: expected a rejection for {$label}");
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];
$editor = ['id' => 2, 'role' => 'editor'];
$save = static fn (string $kind, array $body, int $expected = 0) => academySave($db, $kind, $body, $expected, 'user:9');
$pub = static function (string $kind, string $id) use ($db, $owner): void { academyPublish($db, $owner, $kind, $id, (int) academyItem($db, $kind, $id)['revision']); };
$opts = [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']]];

// ---- A published lesson with a four-question quiz (pass mark 3).
$save('lesson', ['id' => 'FND-AQD-01', 'level' => 'FND', 'track' => 'AQD', 'title' => ['ar' => 'درس', 'en' => 'Lesson'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص', 'en' => 'Text']]]]);
$pub('lesson', 'FND-AQD-01');
foreach ([1, 2, 3, 4] as $n) {
    $id = sprintf('FND-AQD-01-Q%02d', $n);
    $save('question', ['id' => $id, 'type' => 'multiple_choice', 'prompt' => ['ar' => "سؤال {$n}", 'en' => "Q{$n}"], 'options' => $opts, 'answer' => 'O01',
        'feedback' => ['correct' => ['ar' => 'صح', 'en' => 'ok'], 'incorrect' => ['ar' => 'خطأ', 'en' => 'no']], 'eligibleFor' => ['lesson_quiz']]);
    $pub('question', $id);
}
$Q = 'FND-AQD-01-QUIZ';
$save('quiz', ['id' => $Q, 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q02', 'FND-AQD-01-Q03', 'FND-AQD-01-Q04'], 'questionCount' => 4, 'passMark' => 3]);
$pub('quiz', $Q);
$liveFeed = static fn (): string => json_encode(academyPublishedBody($db, 'quiz', $Q), JSON_UNESCAPED_UNICODE);
$feed0 = $liveFeed();
$quizHash0 = academyHash(academyRevisionBody($db, 'quiz', $Q, 1));
aas(academyAssessmentAudit($db) === [], 'a clean academy has no reference problems: ' . json_encode(academyAssessmentAudit($db), JSON_UNESCAPED_UNICODE));

// ---- Prerequisite graphs (REQ-048): self, direct, indirect cycles are found; no cycle and unknown nodes are not.
aas(academyPrerequisiteCycle(['a' => ['a']]) === ['a', 'a'], 'self cycle');
aas(academyPrerequisiteCycle(['a' => ['b'], 'b' => ['a']]) === ['a', 'b', 'a'], 'direct cycle');
aas(academyPrerequisiteCycle(['a' => ['b'], 'b' => ['c'], 'c' => ['a'], 'd' => []]) === ['a', 'b', 'c', 'a'], 'indirect cycle');
aas(academyPrerequisiteCycle(['a' => ['b', 'c'], 'b' => ['c'], 'c' => [], 'x' => ['missing']]) === null, 'a diamond and an unknown node are not cycles');
aas(academyPrerequisiteCycleText(['a', 'b', 'a']) === 'a → b → a', 'cycle text');

// ---- Broken references are reported, never silently dropped.
$save('quiz', ['id' => 'FND-AQD-02-QUIZ', 'lessonId' => 'FND-AQD-02', 'questionIds' => ['FND-AQD-02-Q01', 'FND-AQD-02-Q01'], 'questionCount' => 3, 'passMark' => 9]);
$audit = array_column(academyAssessmentAudit($db), 'problem');
$text = implode(' | ', $audit);
foreach (['missing question FND-AQD-02-Q01', 'listed twice', 'questionCount says 3 but 2', 'passMark must be a whole number between 1 and 2', 'its lesson FND-AQD-02 does not exist'] as $needle) {
    aas(str_contains($text, $needle), "audit reports: {$needle}");
}
aas(array_values(array_unique(array_column(academyAssessmentAudit($db, 'quiz', $Q), 'problem'))) === [], 'the audit can be limited to one record');
aasRejects(fn () => academyPublish($db, $owner, 'quiz', 'FND-AQD-02-QUIZ', 1), 'cannot work as it is', 'a quiz with a deleted reference cannot be published');
// A question taken out of service while its published quiz still names it.
$db->exec("UPDATE academy_items SET published_revision = NULL, status = 'archived' WHERE kind = 'question' AND id = 'FND-AQD-01-Q04'");
aas(str_contains(implode('|', array_column(academyAssessmentAudit($db, 'quiz', $Q), 'problem')), 'is not published, so learners would get fewer questions'), 'a withdrawn question under a published quiz is reported');
$db->exec("UPDATE academy_items SET published_revision = 1, status = 'published' WHERE kind = 'question' AND id = 'FND-AQD-01-Q04'");
aas(academyAssessmentAudit($db, 'quiz', $Q) === [], 'restored');
$db->exec("DELETE FROM academy_items WHERE kind = 'quiz' AND id = 'FND-AQD-02-QUIZ'");

// ---- Owner only; the draft is separate from the live quiz.
aasRejects(fn () => academyAssessmentDraftPassMark($db, $editor, 'quiz', $Q, 1, 4), 'role', 'editor');
aasRejects(fn () => academyAssessmentDraftPassMark($db, $owner, 'lesson', 'FND-AQD-01', 1, 4), 'Only quizzes and exams', 'kind');
aasRejects(fn () => academyAssessmentDraftPassMark($db, $owner, 'quiz', $Q, 1, 0), 'between 1 and 4', 'zero pass mark');
aasRejects(fn () => academyAssessmentDraftPassMark($db, $owner, 'quiz', $Q, 1, 5), 'between 1 and 4', 'unreachable pass mark');
aasRejects(fn () => academyAssessmentDraftPassMark($db, $owner, 'quiz', $Q, 7, 4), 'changed while you were editing', 'stale base revision');
aas((int) academyItem($db, 'quiz', $Q)['revision'] === 1, 'rejections saved nothing');
$drafted = academyAssessmentDraftPassMark($db, $owner, 'quiz', $Q, 1, 4);
aas($drafted['revision'] === 2 && $liveFeed() === $feed0, 'saving a draft pass mark changes nothing live');
aasRejects(fn () => academyAssessmentDraftPassMark($db, $owner, 'quiz', $Q, 1, 2), 'changed while you were editing', 'a second editor on the old revision is refused');

// ---- The preview: verdicts before/after, no answer in the student view, learners untouched.
$sim = academyAssessmentSimulate($db, 'quiz', $Q);
aas($sim['ok'], 'simulation ok: ' . implode('|', $sim['errors']));
aas($sim['effect']['direction'] === 'stricter' && $sim['effect']['changed'] === [3] && $sim['effect']['live'] === 3 && $sim['effect']['draft'] === 4, 'score 3 changes from pass to fail');
aas($sim['learners']['storedResultsRewritten'] === false && $sim['learners']['clearedTracksStayCleared'] === true, 'what learners keep is stated');
aas(count($sim['studentView']['questions']) === 4 && !academyAssessmentLeaks($sim['studentView']) && !str_contains(json_encode($sim['studentView']), 'feedback'), 'the student view has no answer or feedback');
aas(academyAssessmentLeaks(['questions' => [['id' => 'x', 'answer' => 'O01']]]) && academyAssessmentLeaks(['a' => ['b' => ['Feedback' => 1]]]) && !academyAssessmentLeaks(['id' => 'x', 'options' => []]), 'the leak detector');
aas(count($sim['pins']) === 4 && $sim['pins'][0]['revision'] === 1 && strlen($sim['pins'][0]['hash']) === 64, 'questions are pinned to revision and hash');

// ---- M4-PRE: nothing without a confirmation; the confirmation dies when anything moves.
aasRejects(fn () => academyAssessmentPublish($db, $owner, 'quiz', $Q, ''), 'المعاينة مفقودة', 'no confirmation');
aasRejects(fn () => academyAssessmentPublish($db, $owner, 'quiz', $Q, str_repeat('b', 48)), 'غير معروفة', 'invented confirmation');
aasRejects(fn () => academyAssessmentPreview($db, $editor, 'quiz', $Q), 'role', 'editor preview');
$preview = academyAssessmentPreview($db, $owner, 'quiz', $Q);
$token = $preview['confirmation']['token'];
aas(strlen($token) === 48, 'confirmation issued');
// 1. the question set changes after the preview
$save('question', ['id' => 'FND-AQD-01-Q04', 'type' => 'multiple_choice', 'prompt' => ['ar' => 'سؤال 4 معدل', 'en' => 'Q4 edited'], 'options' => $opts, 'answer' => 'O01', 'eligibleFor' => ['lesson_quiz']], 1);
$pub('question', 'FND-AQD-01-Q04');
aasRejects(fn () => academyAssessmentPublish($db, $owner, 'quiz', $Q, $token), 'تغيّر شيء منذ المعاينة', 'a question changed after the preview');
// 2. the draft itself changes
$preview = academyAssessmentPreview($db, $owner, 'quiz', $Q);
$token = $preview['confirmation']['token'];
academyAssessmentDraftPassMark($db, $owner, 'quiz', $Q, 2, 2);
aasRejects(fn () => academyAssessmentPublish($db, $owner, 'quiz', $Q, $token), 'تغيّر شيء منذ المعاينة', 'draft edited after the preview');
academyAssessmentDraftPassMark($db, $owner, 'quiz', $Q, 3, 4);
// 3. cancel leaves nothing
$preview = academyAssessmentPreview($db, $owner, 'quiz', $Q);
aas(m4PreviewRevoke($db, 'user:1', $preview['confirmation']['token']), 'cancel');
aasRejects(fn () => academyAssessmentPublish($db, $owner, 'quiz', $Q, $preview['confirmation']['token']), 'أُلغيت', 'cancelled preview');
aas(academyRevisionBody($db, 'quiz', $Q, (int) academyItem($db, 'quiz', $Q)['published_revision'])['passMark'] === 3, 'still the old pass mark live');
// 4. a token for one assessment cannot publish another
$other = m4PreviewIssue($db, 'user:1', ACADEMY_ASSESSMENT_DOMAIN, 'quiz:FND-AQD-09-QUIZ', 'publish', academyAssessmentPreviewParts($db, 'quiz', $Q))['token'];
aasRejects(fn () => academyAssessmentPublish($db, $owner, 'quiz', $Q, $other), 'تخص تغييرًا آخر', 'token for another record');

// ---- Publish: the new mark is live, the pins are recorded, the old revision is intact.
$preview = academyAssessmentPreview($db, $owner, 'quiz', $Q);
aas($preview['simulation']['ok'] && $preview['simulation']['publishedRevision'] === 1, 'fresh preview');
$done = academyAssessmentPublish($db, $owner, 'quiz', $Q, $preview['confirmation']['token']);
aas($done['status'] === 'published' && (int) academyItem($db, 'quiz', $Q)['published_revision'] === (int) academyItem($db, 'quiz', $Q)['revision'], 'published');
aas(academyPublishedBody($db, 'quiz', $Q)['passMark'] === 4, 'learners now get the new pass mark');
aasRejects(fn () => academyAssessmentPublish($db, $owner, 'quiz', $Q, $preview['confirmation']['token']), 'استُخدم هذا التأكيد', 'a confirmation works once');
$pins = $db->query("SELECT pins FROM academy_assessment_pins WHERE item_id = '{$Q}'")->fetchColumn();
aas($pins !== false && count(json_decode((string) $pins, true)) === 4, 'the published revision recorded its pins');
aasRejects(fn () => $db->exec("UPDATE academy_assessment_pins SET actor = 'x'"), 'immutable', 'pins are immutable');
aas(academyAssessmentPreview($db, $owner, 'quiz', $Q)['confirmation'] === null, 'nothing to publish: no confirmation');

// ---- Rollback writes the old content forward and goes through the same preview. The old revision hash is reproduced.
$liveRev = (int) academyItem($db, 'quiz', $Q)['published_revision'];
aasRejects(fn () => academyAssessmentRollbackDraft($db, $owner, 'quiz', $Q, $liveRev, 99), 'never published', 'rollback to a revision that was never live');
$back = academyAssessmentRollbackDraft($db, $owner, 'quiz', $Q, $liveRev, 1);
aas(academyPublishedBody($db, 'quiz', $Q)['passMark'] === 4, 'a rollback draft changes nothing live');
$preview = academyAssessmentPreview($db, $owner, 'quiz', $Q);
aas($preview['simulation']['effect']['direction'] === 'easier' && $preview['simulation']['effect']['changed'] === [3], 'rolling back is previewed as easier');
academyAssessmentPublish($db, $owner, 'quiz', $Q, $preview['confirmation']['token']);
aas(academyHash(academyPublishedBody($db, 'quiz', $Q)) === $quizHash0, 'after the rollback the live quiz is byte-for-byte the original');
aas(json_encode(academyPublishedBody($db, 'quiz', $Q), JSON_UNESCAPED_UNICODE) === $feed0, 'and so is what the app is served');

// ---- Exams: an attempt that started keeps its rules; the same attempt cannot be graded twice.
$E = 'FND-FINAL';
$eo = static fn (array $ids): array => array_map(static fn (string $i): array => ['id' => $i, 'text' => ['ar' => "خيار {$i}", 'en' => "Option {$i}"]], $ids);
$questions = [];
$keys = [];
foreach ([1, 2, 3, 4, 5] as $n) {
    $id = sprintf('%s-Q%03d', $E, $n);
    $questions[] = ['id' => $id, 'type' => 'single_choice', 'prompt' => ['ar' => "سؤال {$n}", 'en' => "Question {$n}"], 'options' => $eo(['a', 'b', 'c']), 'lessonId' => 'FND-AQD-01'];
    $keys[$id] = ['answer' => 'b'];
}
$db->prepare('INSERT INTO academy_exam_forms(exam_id, revision, content_sha256, question_count, pass_mark, pass_total, questions, keys, sources, actor, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$E, 1, hash('sha256', '1'), 5, 4, 5, json_encode($questions), json_encode($keys), '{}', 'import:test', time()]);
$save('exam', ['id' => $E, 'questionCount' => 5, 'passMark' => 4, 'fixedForm' => 1]);
$pub('exam', $E);
$t0 = 1_900_000_000;
$attemptOld = academyExamBuild($db, $E, $t0);
aas($attemptOld['passMark'] === 4, 'the attempt begins with pass mark 4');
$view = academyAssessmentStudentView($db, 'exam', $E);
aas(count($view['questions']) === 5 && !academyAssessmentLeaks($view) && !str_contains(json_encode($view), '"answer"') && !str_contains(json_encode($view), 'lessonId'), 'the exam student view carries no key');
aasRejects(fn () => academyAssessmentDraftPassMark($db, $owner, 'exam', $E, 1, 6), 'between 1 and 5', 'exam pass mark above the question count');
$d = academyAssessmentDraftPassMark($db, $owner, 'exam', $E, 1, 3);
aas($d['passMark'] === 3 && $d['revision'] === 2, 'the exam pass mark is drafted through the existing decision path');
aas(academyExamBlueprint($db, $E)['passMark'] === 4, 'still 4 live');
$preview = academyAssessmentPreview($db, $owner, 'exam', $E);
aas($preview['simulation']['ok'] && $preview['simulation']['effect']['direction'] === 'easier' && $preview['simulation']['effect']['changed'] === [3], 'the exam preview: score 3 would now pass');
academyAssessmentPublish($db, $owner, 'exam', $E, $preview['confirmation']['token']);
aas(academyExamBlueprint($db, $E)['passMark'] === 3, 'the exam now passes at 3');
// 3 right answers of 5: the attempt that began under pass mark 4 is graded under 4; a new attempt under 3.
$three = array_map(static fn (int $n): array => ['id' => sprintf('%s-Q%03d', $E, $n), 'revision' => 1, 'answer' => $n <= 3 ? 'b' : 'a'], [1, 2, 3, 4, 5]);
$old = academyExamGrade($db, $E, $three, $attemptOld['attemptId'], $t0 + 60);
aas($old['score'] === 3 && $old['passMark'] === 4 && $old['passed'] === false, 'the open attempt keeps the rule it began with');
$again = academyExamGrade($db, $E, $three, $attemptOld['attemptId'], $t0 + 90);
aas($again['score'] === $old['score'] && $again['passed'] === $old['passed'], 're-sending the same attempt returns the stored result');
$changed = $three;
$changed[3]['answer'] = 'b';
try { academyExamGrade($db, $E, $changed, $attemptOld['attemptId'], $t0 + 120); aas(false, 'different answers for a graded attempt are refused'); }
catch (AcademyExamError $e) { aas($e->errorCode === 'ATTEMPT_ALREADY_SUBMITTED', 'refused with its own code'); }
$attemptNew = academyExamBuild($db, $E, $t0 + 200);
$threeNew = array_map(static fn (array $a): array => ['revision' => $attemptNew['formRevision']] + $a, $three);
$new = academyExamGrade($db, $E, $threeNew, $attemptNew['attemptId'], $t0 + 260);
aas($new['passMark'] === 3 && $new['passed'] === true, 'the next attempt uses the new pass mark');
aas(academyExamGrade($db, $E, $three, $attemptOld['attemptId'], $t0 + 300)['passed'] === false, 'and the old result is still not rewritten');

// ---- Importing assessments: specific problems before anything is approved, and a strict import saves nothing.
$importDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($importDb);
require_once __DIR__ . '/../admin/academy-import.php';
$qBody = static fn (string $id): array => ['id' => $id, 'type' => 'multiple_choice', 'prompt' => ['ar' => 'س', 'en' => 'Q'], 'options' => $opts, 'answer' => 'O01', 'eligibleFor' => ['lesson_quiz']];
$package = ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'test', 'items' => [
    ['kind' => 'question', 'body' => $qBody('FND-AQD-01-Q01')],
    ['kind' => 'quiz', 'body' => ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01', 'FND-AQD-01-Q99'], 'questionCount' => 2, 'passMark' => 5]],
]];
$count = static fn (): int => (int) $importDb->query('SELECT COUNT(*) FROM academy_items')->fetchColumn();
$preview = academyImport($importDb, $package, 'user:1', false);
aas($preview['committed'] === false && $count() === 0, 'a preview saves nothing');
aas(in_array('FND-AQD-01-QUIZ: names a missing question FND-AQD-01-Q99', $preview['assessmentProblems'], true)
    && in_array('FND-AQD-01-QUIZ: passMark must be a whole number between 1 and 2', $preview['assessmentProblems'], true), 'the report names each problem: ' . json_encode($preview['assessmentProblems']));
aasRejects(fn () => academyImport($importDb, $package, 'user:1', true, true), 'assessment reference problem', 'strict refuses a dangling reference');
aas($count() === 0, 'a strict import with a bad reference saves nothing');
$package['items'][] = ['kind' => 'quiz', 'body' => ['id' => 'FND-AQD-02-QUIZ', 'questionIds' => 'not-a-list']];
aasRejects(fn () => academyImport($importDb, $package, 'user:1', true, true), 'Strict import refused', 'strict refuses a malformed record');
aas($count() === 0, 'a strict import with a malformed record saves nothing');
$good = ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'test', 'items' => [
    ['kind' => 'question', 'body' => $qBody('FND-AQD-01-Q01')],
    ['kind' => 'quiz', 'body' => ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01'], 'questionCount' => 1, 'passMark' => 1]],
]];
$ok = academyImport($importDb, $good, 'user:1', true, true);
aas($ok['assessmentProblems'] === [] && $ok['created'] === 2 && $count() === 2, 'a clean package imports whole');

// ---- Migration 15 runs on a database from before it, and runs again.
foreach (['academy_assessment_pins', 'academy_certificate_templates', 'academy_m4_events'] as $table) $db->exec("DROP TABLE {$table}");
$db->exec('DELETE FROM academy_migrations WHERE version = 15');
academyMigrate($db);
academyMigrate($db);
aas((int) $db->query('SELECT COUNT(*) FROM academy_m4_events')->fetchColumn() === 0 && ACADEMY_SCHEMA_VERSION >= 15, 'migration 15 is repeatable');
echo "academy assessment: all checks passed\n";
