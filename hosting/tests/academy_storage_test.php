<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-storage.php';

/* Academy model and storage. Synthetic placeholder text only. */
function acs(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acsReject(callable $f, string $contains = ''): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) {
        acs($contains === '' || str_contains($e->getMessage(), $contains), 'wrong reason: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected rejection ' . $contains);
}
function acsDb(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    academyMigrate($db);
    return $db;
}
function acsLesson(string $id = 'FND-AQD-01', string $text = 'نص اختبار'): array
{
    return ['id' => $id, 'title' => ['ar' => 'عنوان اختبار', 'en' => 'Test title'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => $text, 'en' => 'Test']]]];
}
function acsQuestion(string $id = 'FND-AQD-01-Q01'): array
{
    return ['id' => $id, 'type' => 'multiple_choice', 'prompt' => ['ar' => 'سؤال اختبار', 'en' => 'Test question'],
        'options' => [['id' => 'O01', 'text' => ['ar' => 'أ', 'en' => 'A']], ['id' => 'O02', 'text' => ['ar' => 'ب', 'en' => 'B']]],
        'answer' => 'O02', 'eligibleFor' => ['lesson_quiz']];
}

// ID grammar
// Two or three digits: the academy grows past 5,000 lessons without a new id shape; four digits stay invalid.
foreach (['FND-AQD-01', 'INT-USL-20', 'ADV-HAD-159'] as $id) {
    acs(academyIdValid('lesson', $id) === true, "lesson id {$id}");
}
acs(!academyIdValid('lesson', 'ADV-HAD-1599'), 'four-digit lesson number refused');
acs(!academyIdValid('lesson', 'ADV-HAD-1'), 'one-digit lesson number refused');
foreach (['FND-AQD-01-QUIZ' => 'quiz', 'FND-AQD-01-Q01' => 'question', 'FND-AQD-01-E03' => 'evidence', 'FND-HAD-EXAM' => 'track_exam', 'FND-FINAL' => 'level_final', 'ACADEMY-FINAL' => 'academy_final', 'O02' => 'option', 'T' => 'option', 'SUMMARY' => 'option', 'mean' => 'option', 'A' => 'option', 'B' => 'option', 'C' => 'option', 'a' => 'option'] as $id => $type) {
    acs(academyIdValid($type, $id), "{$type} {$id}");
}
foreach (['', '1x', 'bad id', '../x', 'a-b', str_repeat('x', 40)] as $bad) {
    acs(!academyIdValid('option', $bad), "option rejects '{$bad}'");
}
foreach (['fnd-aqd-01', 'FND-XXX-01', 'FND-AQD-1', 'FND-AQD-01-Q1', 'EXT-FINAL', ' FND-FINAL'] as $bad) {
    acs(academyKindOf($bad) === null, "rejects {$bad}");
}
acs(academyKindOf('FND-AQD-01') === 'lesson' && academyKindOf('FND-AQD-EXAM') === 'exam' && academyKindOf('ADV-FINAL') === 'exam', 'kind detection');
acs(array_sum(ACADEMY_LEVELS) === 360, 'curriculum totals 360 lessons');
acs(academyParts('INT-ZAK-07') === ['INT', 'ZAK', 7], 'parts');

// Validation
acs(academyValidate('lesson', acsLesson()) === [], 'valid lesson');
acs(academyValidate('lesson', ['id' => 'FND-AQD-01', 'title' => ['ar' => ''], 'blocks' => []]) !== [], 'empty lesson refused');
acs(academyValidate('question', acsQuestion()) === [], 'valid question');
$bad = acsQuestion(); $bad['answer'] = 'O09';
acs(academyValidate('question', $bad) !== [], 'answer must be an option');
$bad = acsQuestion(); $bad['options'][1]['id'] = 'O01';
acs(academyValidate('question', $bad) !== [], 'duplicate option ids');
$bad = acsQuestion(); $bad['eligibleFor'] = ['bogus'];
acs(academyValidate('question', $bad) !== [], 'unknown eligibility');
acs(academyValidate('exam', ['id' => 'FND-FINAL', 'questionCount' => 80, 'passMark' => 64]) === [], 'valid exam');
acs(academyValidate('exam', ['id' => 'FND-FINAL', 'questionCount' => 80, 'passMark' => 81]) !== [], 'pass mark above count');
acs(academyValidate('exam', ['id' => 'FND-AQD-01', 'questionCount' => 5, 'passMark' => 4]) !== [], 'exam id grammar');
acs(academyHash(['b' => 1, 'a' => 2]) === academyHash(['a' => 2, 'b' => 1]), 'hash ignores key order');
acs(academyHash(['a' => [1, 2]]) !== academyHash(['a' => [2, 1]]), 'hash keeps list order');

// Storage
$db = acsDb();
academyMigrate($db); // idempotent
$r = academySave($db, 'lesson', acsLesson(), 0, 'user:1');
acs($r['created'] && $r['revision'] === 1, 'created');
$again = academySave($db, 'lesson', acsLesson(), 1, 'user:1');
acs(!$again['changed'] && $again['revision'] === 1, 'same content saves nothing');
$rev = academySave($db, 'lesson', acsLesson('FND-AQD-01', 'نص آخر'), 1, 'user:1');
acs($rev['revision'] === 2 && $rev['changed'], 'new revision');
acsReject(fn() => academySave($db, 'lesson', acsLesson('FND-AQD-01', 'ثالث'), 1, 'user:2'), 'conflict');
acsReject(fn() => academySave($db, 'lesson', acsLesson(), 0, 'user:1'), 'already exists');
acsReject(fn() => academySave($db, 'lesson', acsLesson('FND-AQD-09'), 3, 'user:1'), 'does not exist');
acsReject(fn() => academySave($db, 'lesson', ['id' => 'nope'], 0, 'user:1'), 'grammar');
$item = academyItem($db, 'lesson', 'FND-AQD-01');
acs($item['level'] === 'FND' && $item['track'] === 'AQD' && (int) $item['sort_order'] === 1 && $item['status'] === 'draft', 'tree columns');
acs(academyRevisionBody($db, 'lesson', 'FND-AQD-01', 1)['blocks'][0]['text']['ar'] === 'نص اختبار', 'old revision kept');
acs(academyLatestBody($db, 'lesson', 'FND-AQD-01')['blocks'][0]['text']['ar'] === 'نص آخر', 'latest body');
academySave($db, 'question', acsQuestion(), 0, 'user:1');
acs(academyItem($db, 'question', 'FND-AQD-01-Q01')['parent_id'] === 'FND-AQD-01', 'question parent');

// A revision drops an earlier approval.
$db->exec("UPDATE academy_items SET status = 'approved', approved_hash = 'x' WHERE kind = 'lesson'");
academySave($db, 'lesson', acsLesson('FND-AQD-01', 'رابع'), 2, 'user:1');
$item = academyItem($db, 'lesson', 'FND-AQD-01');
acs($item['status'] === 'draft' && $item['approved_hash'] === null, 'revision resets approval');

// Immutability
foreach (["UPDATE academy_revisions SET body = 'x'", 'DELETE FROM academy_revisions', "UPDATE academy_events SET note = 'x'", 'DELETE FROM academy_events'] as $sql) {
    $blocked = false;
    try { $db->exec($sql); } catch (PDOException $e) { $blocked = str_contains($e->getMessage(), 'immutable'); }
    acs($blocked, "immutable: {$sql}");
}
acs(count($db->query('SELECT 1 FROM academy_events')->fetchAll()) >= 4, 'events recorded');

// Transactions: rollback keeps nothing, previews carry a result.
$before = (int) $db->query('SELECT COUNT(*) FROM academy_items')->fetchColumn();
acsReject(fn() => academyTx($db, function () use ($db) {
    academySave($db, 'lesson', acsLesson('FND-AQD-02'), 0, 'user:1');
    throw new RuntimeException('boom');
}), 'boom');
acs((int) $db->query('SELECT COUNT(*) FROM academy_items')->fetchColumn() === $before, 'failed transaction leaves nothing');
$preview = academyTx($db, function () use ($db) {
    academySave($db, 'lesson', acsLesson('FND-AQD-03'), 0, 'user:1');
    throw new AcademyRollback(['ok' => true]);
});
acs($preview === ['ok' => true] && academyItem($db, 'lesson', 'FND-AQD-03') === null, 'preview rolls back');
$nested = academyTx($db, function () use ($db) {
    try { academyTx($db, function () use ($db) { academySave($db, 'lesson', acsLesson('FND-AQD-04'), 0, 'user:1'); throw new RuntimeException('inner'); }); } catch (RuntimeException) {}
    academySave($db, 'lesson', acsLesson('FND-AQD-05'), 0, 'user:1');
    return 'done';
});
acs($nested === 'done' && academyItem($db, 'lesson', 'FND-AQD-04') === null && academyItem($db, 'lesson', 'FND-AQD-05') !== null, 'nested savepoint');

$counts = academyCounts($db);
acs(($counts['lesson']['draft'] ?? 0) >= 2 && !isset($counts['lesson']['published']), 'counts; nothing published');

echo "Academy storage tests passed\n";
