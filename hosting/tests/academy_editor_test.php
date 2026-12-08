<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-editor.php';
require __DIR__ . '/../admin/academy-feed.php';

/*
 * The owner's editing in the dashboard: record edits as new drafts, and decisions on held or unkeyed exam questions in
 * a new form revision (never a silent score change, never lost to a re-import). Synthetic wording only.
 */
function aed(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function aedRejects(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { aed(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];
$editor = ['id' => 3, 'role' => 'editor'];
$E = 'ADV-AQD-EXAM';
$opt = static fn (array $ids): array => array_map(static fn (string $i): array => ['id' => $i, 'text' => ['ar' => "خيار {$i}", 'en' => "Option {$i}"]], $ids);
$questions = [];
$keys = [];
for ($n = 1; $n <= 5; $n++) {
    $id = sprintf('%s-Q%02d', $E, $n);
    $questions[] = ['id' => $id, 'type' => 'single_choice', 'prompt' => ['ar' => "سؤال {$n}؟", 'en' => "Question {$n}?"], 'options' => $opt(['a', 'b', 'c'])]
        + ($n === 2 || $n === 4 ? ['held' => true] : []);
    if ($n !== 4) $keys[$id] = ['answer' => 'b'];
}
$db->prepare('INSERT INTO academy_exam_forms(exam_id, revision, content_sha256, question_count, pass_mark, pass_total, questions, keys, sources, actor, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$E, 1, 'sha-drive-1', 5, 4, 5, json_encode($questions), json_encode($keys), json_encode(['exam_key' => ['fileId' => 'F1', 'modified' => 'x']]), 'import:test', time()]);
academySave($db, 'exam', ['id' => $E, 'questionCount' => 5, 'passMark' => 4, 'fixedForm' => 1], 0, 'import:test');

// Held questions are technical problems: no publishing, no attempt, with the ids and the reason.
$problems = academyTechnicalProblems($db, 'exam', $E);
aed(str_contains(implode(' ', $problems), "{$E}-Q02, {$E}-Q04"), 'held items listed ' . json_encode($problems));
aedRejects(fn() => academyPublish($db, $owner, 'exam', $E, 1), 'cannot work as it is');
$self = academyExamSelfTest($db, $E);
aed($self['ok'] === false && $self['problems'] !== [], 'the self-test refuses a form with held items');

// Only the owner decides; each decision needs a reason; a key must fit the question; the base must be current.
aedRejects(fn() => academyExamDecide($db, $editor, $E, 1, ["{$E}-Q02" => ['action' => 'key', 'answer' => 'a', 'note' => 'حسم']], null), 'role');
aedRejects(fn() => academyExamDecide($db, $owner, $E, 1, ["{$E}-Q02" => ['action' => 'key', 'answer' => 'a', 'note' => '']], null), 'Say why');
aedRejects(fn() => academyExamDecide($db, $owner, $E, 1, ["{$E}-Q02" => ['action' => 'key', 'answer' => 'z', 'note' => 'حسم']], null), 'does not fit');
aedRejects(fn() => academyExamDecide($db, $owner, $E, 1, ["{$E}-Q99" => ['action' => 'key', 'answer' => 'a', 'note' => 'حسم']], null), 'not in this form');
aedRejects(fn() => academyExamDecide($db, $owner, $E, 7, ["{$E}-Q02" => ['action' => 'key', 'answer' => 'a', 'note' => 'حسم']], null), 'reload');

// Excluding changes the count: the owner must state the pass mark (never recomputed silently).
aedRejects(fn() => academyExamDecide($db, $owner, $E, 1, ["{$E}-Q02" => ['action' => 'key', 'answer' => 'a', 'note' => 'حسم المالك'],
    "{$E}-Q04" => ['action' => 'exclude', 'note' => 'لا يُحتسب حتى يُحسم']], null), 'state the pass mark');
$out = academyExamDecide($db, $owner, $E, 1, ["{$E}-Q02" => ['action' => 'key', 'answer' => 'a', 'note' => 'حسم المالك'],
    "{$E}-Q04" => ['action' => 'exclude', 'note' => 'لا يُحتسب حتى يُحسم']], 3);
aed($out['formRevision'] === 2 && $out['questionCount'] === 4 && $out['passMark'] === 3 && $out['problems'] === [], 'decided ' . json_encode($out));
$f2 = academyExamLatestForm($db, $E);
$q2 = $f2['questions'][1];
$q4 = $f2['questions'][3];
aed(count($f2['questions']) === 5 && $q4['excluded'] === true && $q4['heldInSource'] === true && empty($q4['held']), 'the excluded question stays as history');
aed($q2['heldInSource'] === true && empty($q2['held']) && $f2['keys']["{$E}-Q02"]['answer'] === 'a' && $f2['keys']["{$E}-Q02"]['ownerKeyed'] === true
    && $q2['ownerDecisions'][0]['note'] === 'حسم المالك' && $q2['ownerDecisions'][0]['by'] === 'user:1', 'the owner key and the reason are recorded');
aed(academyExamFormProblems($db, $E, 1) !== [], 'the first form keeps its held items (append-only)');
$exam = academyItem($db, 'exam', $E);
$blueprint = academyLatestBody($db, 'exam', $E);
aed($exam['status'] === 'draft' && $exam['published_revision'] === null && $blueprint['fixedForm'] === 2 && $blueprint['questionCount'] === 4, 'the exam stays a draft pointing at form 2');
$self = academyExamSelfTest($db, $E);
aed($self['ok'] === true && $self['keyScore'] === '4/4' && $self['blankScore'] === '0/4' && $self['passMark'] === 3, 'self-test ' . json_encode($self));

// Published by the owner, the attempt has 4 questions; the excluded one is never asked nor graded.
academyPublish($db, $owner, 'exam', $E, $exam['revision']);
$a = academyExamBuild($db, $E);
aed($a['questionCount'] === 4 && !in_array("{$E}-Q04", array_column($a['questions'], 'id'), true) && $a['formRevision'] === 2, 'built without the excluded question');
$answers = array_map(static fn (array $q): array => ['id' => $q['id'], 'revision' => 2, 'answer' => $q['id'] === "{$E}-Q02" ? 'a' : 'b'], $a['questions']);
$g = academyExamGrade($db, $E, $answers, $a['attemptId']);
aed($g['score'] === 4 && $g['total'] === 4 && $g['passed'], 'graded with the owner key');
$withExcluded = array_merge($answers, [['id' => "{$E}-Q04", 'revision' => 2, 'answer' => 'b']]);
try { academyExamGrade($db, $E, $withExcluded, academyExamBuild($db, $E)['attemptId']); aed(false, 'an excluded question is refused'); } catch (AcademyExamError $e) { aed($e->errorCode === 'INVALID_ANSWER', 'refused: ' . $e->errorCode); }

// Bringing it back: the count returns to 5 and the owner states the pass mark again; it still has no key, so it is a problem.
$back = academyExamDecide($db, $owner, $E, 2, ["{$E}-Q04" => ['action' => 'include', 'note' => 'أعيد']], 4);
aed($back['questionCount'] === 5 && str_contains(implode(' ', $back['problems']), "no answer key: {$E}-Q04"), 'an included question without a key is a problem ' . json_encode($back));

// A re-import from Drive never replaces the owner's decisions.
aed(academyExamOwnerForm($db, $E) === ['revision' => 3, 'importedSha' => 'sha-drive-1'], 'owner form detected');

// Record edits: a new draft, the id never changes, a stale base is refused, the form pointer is not hand-edited.
academySave($db, 'lesson', ['id' => 'FND-AQD-01', 'title' => ['ar' => 'عنوان', 'en' => 'Title'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص']]]], 0, 'import:test');
aedRejects(fn() => academyOwnerSaveItem($db, $editor, 'lesson', 'FND-AQD-01', 1, '{"id":"FND-AQD-01"}'), 'role');
aedRejects(fn() => academyOwnerSaveItem($db, $owner, 'lesson', 'FND-AQD-01', 1, '{"id":'), 'not valid JSON');
aedRejects(fn() => academyOwnerSaveItem($db, $owner, 'lesson', 'FND-AQD-01', 1, '{"id":"FND-AQD-02","title":{"ar":"x"}}'), 'id cannot be changed');
aedRejects(fn() => academyOwnerSaveItem($db, $owner, 'exam', $E, academyItem($db, 'exam', $E)['revision'], json_encode(['fixedForm' => 1] + $blueprint)), 'exam decisions');
$saved = academyOwnerSaveItem($db, $owner, 'lesson', 'FND-AQD-01', 1, json_encode(['id' => 'FND-AQD-01', 'title' => ['ar' => 'عنوان معدل', 'en' => 'Title'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص']]]]));
aed($saved['changed'] && $saved['revision'] === 2 && academyItem($db, 'lesson', 'FND-AQD-01')['status'] === 'draft', 'owner edit saved as a draft');
aedRejects(fn() => academyOwnerSaveItem($db, $owner, 'lesson', 'FND-AQD-01', 1, json_encode(['id' => 'FND-AQD-01', 'title' => ['ar' => 'آخر', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص']]]])), 'revision');
$events = $db->query("SELECT event, actor FROM academy_events WHERE item_id = 'FND-AQD-01' ORDER BY id DESC LIMIT 1")->fetch();
aed($events === ['event' => 'edited', 'actor' => 'user:1'], 'edit logged');

echo "Academy editor tests passed\n";
