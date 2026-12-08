<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-review.php';
require __DIR__ . '/../admin/academy-agent.php';

/* Academy lifecycle: draft, published, archived only; legacy review states migrated without loss. Synthetic text only. */
function acr(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acrReject(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { acr(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$pdo = static fn (): PDO => new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$owner = ['id' => 1, 'role' => 'owner', 'name' => 'o'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'name' => 'r'];
$editor = ['id' => 3, 'role' => 'editor', 'name' => 'e'];
$mcp = ['id' => 'mcp-key:7', 'role' => 'owner'];
$lesson = fn (string $id = 'FND-AQD-01', string $t = 'نص') => ['id' => $id, 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => $t]]]];

// ---- Migration from the old review states (schema 9 -> 10) keeps everything and maps to three states ----
$old = $pdo();
$old->exec('CREATE TABLE academy_migrations(version INTEGER PRIMARY KEY, applied_at INTEGER NOT NULL)');
foreach (ACADEMY_MIGRATIONS as $version => $statements) {
    if ($version >= 10) break;
    foreach ($statements as $statement) $old->exec($statement);
    $old->prepare('INSERT INTO academy_migrations(version, applied_at) VALUES (?, ?)')->execute([$version, 1]);
}
$states = ['FND-AQD-01' => 'draft', 'FND-AQD-02' => 'source_verified', 'FND-AQD-03' => 'scholarly_reviewed', 'FND-AQD-04' => 'language_reviewed',
    'FND-AQD-05' => 'approved', 'FND-AQD-06' => 'published', 'FND-AQD-07' => 'withdrawn'];
foreach ($states as $id => $state) {
    academySave($old, 'lesson', $lesson($id), 0, 'mcp-key:7');
    $old->prepare('UPDATE academy_items SET status = ?, approved_hash = ?, published_revision = ? WHERE id = ?')
        ->execute([$state, $state === 'approved' ? 'h' : null, $state === 'published' ? 1 : null, $id]);
}
$old->exec("INSERT INTO academy_reviews(kind, item_id, revision, content_hash, role, reviewer, verdict, note, at, reviewer_name, qualification)
    VALUES ('lesson','FND-AQD-03',1,'x','language','user:2','changes_requested','wording to settle',1,'Named','Q')");
$reviewsBefore = (int) $old->query('SELECT COUNT(*) FROM academy_reviews')->fetchColumn();
$revisionsBefore = (int) $old->query('SELECT COUNT(*) FROM academy_revisions')->fetchColumn();
academyMigrate($old);
$after = $old->query("SELECT id, status, published_revision FROM academy_items WHERE kind = 'lesson' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
acr(array_column($after, 'status') === ['draft', 'draft', 'draft', 'draft', 'draft', 'published', 'archived'], 'states mapped ' . json_encode(array_column($after, 'status')));
acr((int) $after[5]['published_revision'] === 1, 'published content keeps serving its revision');
$legacy = $old->query('SELECT item_id, legacy_status FROM academy_legacy_statuses ORDER BY item_id')->fetchAll(PDO::FETCH_KEY_PAIR);
acr($legacy === ['FND-AQD-02' => 'source_verified', 'FND-AQD-03' => 'scholarly_reviewed', 'FND-AQD-04' => 'language_reviewed', 'FND-AQD-05' => 'approved', 'FND-AQD-07' => 'withdrawn'], 'legacy states kept');
acr((int) $old->query('SELECT COUNT(*) FROM academy_reviews')->fetchColumn() === $reviewsBefore, 'review history untouched');
acr((int) $old->query('SELECT COUNT(*) FROM academy_revisions')->fetchColumn() === $revisionsBefore, 'revisions untouched');
$w = academyContentWarnings($old, 'lesson', 'FND-AQD-03');
acr(count($w) === 2 && str_contains($w[0], 'scholarly_reviewed') && str_contains($w[1], 'wording to settle'), 'old states and notes shown as warnings ' . json_encode($w));
academyMigrate($old);
acr((int) $old->query('SELECT MAX(version) FROM academy_migrations')->fetchColumn() === ACADEMY_SCHEMA_VERSION, 'migration is idempotent');
acr($old->query("SELECT DISTINCT status FROM academy_items")->fetchAll(PDO::FETCH_COLUMN) == ['draft', 'published', 'archived'] || count(array_diff($old->query("SELECT DISTINCT status FROM academy_items")->fetchAll(PDO::FETCH_COLUMN), ACADEMY_STATUSES)) === 0, 'only three states remain');

// ---- The three-state lifecycle ----
$db = $pdo();
academyMigrate($db);
acr(ACADEMY_STATUSES === ['draft', 'published', 'archived'], 'three states only');
acr(!function_exists('academyReviewRecord') && !function_exists('academyReviewQueue') && !function_exists('academyRequiredRoles'), 'no review stages in code');
academySave($db, 'lesson', $lesson(), 0, 'mcp-key:7');
$item = fn (string $id = 'FND-AQD-01', string $kind = 'lesson') => academyItem($db, $kind, $id);
acr($item()['status'] === 'draft', 'imports are drafts');

// Only the signed-in owner publishes, unpublishes or archives.
foreach ([$reviewer, $editor] as $u) acrReject(fn() => academyPublish($db, $u, 'lesson', 'FND-AQD-01', 1), 'role');
acrReject(fn() => academyPublish($db, $mcp, 'lesson', 'FND-AQD-01', 1), 'signed-in');
acrReject(fn() => academyPublish($db, $owner, 'lesson', 'FND-AQD-01', 9), 'revision');
$p = academyPublish($db, $owner, 'lesson', 'FND-AQD-01', 1);
acr($p['status'] === 'published' && (int) $item()['published_revision'] === 1, 'owner publishes directly from draft');
acr(academyPublish($db, $owner, 'lesson', 'FND-AQD-01', 1)['publishedRevision'] === 1, 'publishing twice is harmless');

// A new revision is a draft; the published revision keeps serving until the owner publishes the new one.
academySave($db, 'lesson', $lesson('FND-AQD-01', 'تعديل'), 1, 'user:3');
acr($item()['status'] === 'draft' && (int) $item()['published_revision'] === 1, 'published revision keeps serving while a new draft waits');
academyPublish($db, $owner, 'lesson', 'FND-AQD-01', 2);

// Unpublish: back to draft, nothing deleted; archive: out of use, needs a reason; restore: back to draft.
acrReject(fn() => academyUnpublish($db, $reviewer, 'lesson', 'FND-AQD-01'), 'role');
$u = academyUnpublish($db, $owner, 'lesson', 'FND-AQD-01');
acr($u['status'] === 'draft' && $item()['published_revision'] === null && (int) $item()['revision'] === 2, 'unpublished to draft');
acrReject(fn() => academyUnpublish($db, $owner, 'lesson', 'FND-AQD-01'), 'published or archived');
acrReject(fn() => academyArchive($db, $owner, 'lesson', 'FND-AQD-01', ''), 'reason');
academyArchive($db, $owner, 'lesson', 'FND-AQD-01', 'superseded');
acr($item()['status'] === 'archived', 'archived');
academySave($db, 'lesson', $lesson('FND-AQD-01', 'بعد الأرشفة'), 2, 'mcp-key:7');
acr($item()['status'] === 'archived', 'an import into an archived record keeps it archived');
academyUnpublish($db, $owner, 'lesson', 'FND-AQD-01', 'back');
acr($item()['status'] === 'draft', 'restored to draft');
acr((int) $db->query("SELECT COUNT(*) FROM academy_revisions WHERE id = 'FND-AQD-01'")->fetchColumn() === 3, 'every revision kept');
$events = $db->query("SELECT event FROM academy_events WHERE item_id = 'FND-AQD-01' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
acr(in_array('unpublished', $events, true) && in_array('archived', $events, true) && in_array('restored', $events, true), 'history ' . json_encode($events));

// Lessons move with their own components.
academySave($db, 'question', ['id' => 'FND-AQD-01-Q01', 'type' => 'multiple_choice', 'prompt' => ['ar' => 'س'],
    'options' => [['id' => 'O01', 'text' => ['ar' => 'أ']], ['id' => 'O02', 'text' => ['ar' => 'ب']]], 'answer' => 'O01'], 0, 'mcp-key:7');
academySave($db, 'quiz', ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01'], 'questionCount' => 1, 'passMark' => 1], 0, 'mcp-key:7');
foreach (['FND-AQD-02', 'FND-AQD-03'] as $id) academySave($db, 'lesson', $lesson($id), 0, 'mcp-key:7');
$sel = fn(string $id): string => $id . ':' . academyPublicationSnapshot(academyPublicationBundle($db, $id));
$selection = [$sel('FND-AQD-01'), $sel('FND-AQD-02')];
acrReject(fn() => academyPublishLessons($db, $reviewer, $selection), 'role');
$changed = $lesson('FND-AQD-02', 'changed'); academySave($db, 'lesson', $changed, 1, 'user:3');
acrReject(fn() => academyPublishLessons($db, $owner, $selection), 'changed');
acr($item()['published_revision'] === null, 'stale batch is atomic');
$result = academyPublishLessons($db, $owner, [$sel('FND-AQD-01'), $sel('FND-AQD-02')]);
acr($result === ['lessons' => 2, 'records' => 4], 'bulk publish of two lessons with their quiz and question');
acr($item('FND-AQD-03')['published_revision'] === null, 'unselected lesson stays draft');
academyArchive($db, $owner, 'lesson', 'FND-AQD-01', 'retired');
acr($item('FND-AQD-01-Q01', 'question')['status'] === 'archived' && $item('FND-AQD-01-QUIZ', 'quiz')['published_revision'] === null, 'components archived with their lesson');

// Technical problems block publishing; warnings never do.
academySave($db, 'quiz', ['id' => 'FND-AQD-03-QUIZ', 'lessonId' => 'FND-AQD-03', 'questionIds' => ['FND-AQD-03-Q01'], 'questionCount' => 1, 'passMark' => 1], 0, 'mcp-key:7');
acr(academyTechnicalProblems($db, 'quiz', 'FND-AQD-03-QUIZ') === ['the quiz names a missing question FND-AQD-03-Q01'], 'missing question is a technical problem');
acrReject(fn() => academyPublish($db, $owner, 'quiz', 'FND-AQD-03-QUIZ', 1), 'cannot work');
$warned = $lesson('FND-AQD-03'); $warned['warnings'] = ['the source cites a page that could not be opened'];
academySave($db, 'lesson', $warned, 1, 'mcp-key:7');
acr(academyContentWarnings($db, 'lesson', 'FND-AQD-03') === ['the source cites a page that could not be opened'], 'warning shown');
acr(academyPublish($db, $owner, 'lesson', 'FND-AQD-03', 2)['status'] === 'published', 'a warning does not block the owner');

// Fixed exam forms: held or unkeyed items are technical problems (ids only, never keys).
$db->prepare('INSERT INTO academy_exam_forms(exam_id, revision, content_sha256, question_count, pass_mark, pass_total, questions, keys, sources, actor, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['FND-FINAL', 1, 'x', 2, 1, 2, json_encode([['id' => 'FND-FINAL-Q001', 'options' => [['id' => 'a'], ['id' => 'b']]], ['id' => 'FND-FINAL-Q002', 'held' => true, 'options' => [['id' => 'a'], ['id' => 'b']]]]),
        json_encode(['FND-FINAL-Q001' => ['answer' => 'b']]), '{}', 'import:test', 1]);
academySave($db, 'exam', ['id' => 'FND-FINAL', 'questionCount' => 2, 'passMark' => 1, 'fixedForm' => 1], 0, 'mcp-key:7');
$problems = academyTechnicalProblems($db, 'exam', 'FND-FINAL');
acr(count($problems) === 2 && str_contains($problems[0], 'FND-FINAL-Q002') && str_contains($problems[1], 'no answer key: FND-FINAL-Q002'), 'held and unkeyed listed ' . json_encode($problems));
acr(!str_contains(json_encode($problems), '"b"'), 'no key in the problems');
acrReject(fn() => academyPublish($db, $owner, 'exam', 'FND-FINAL', 1), 'held for a decision');

// History tables stay immutable.
$db->exec("INSERT INTO academy_reviews(kind, item_id, revision, content_hash, role, reviewer, verdict, note, at, reviewer_name, qualification)
    VALUES ('lesson','FND-AQD-03',1,'x','language','user:2','changes_requested','old note',1,'Named','Q')");
foreach (["UPDATE academy_reviews SET verdict = 'approve'", 'DELETE FROM academy_reviews', 'DELETE FROM academy_publications', "UPDATE academy_publications SET action = 'x'"] as $sql) {
    $blocked = false;
    try { $db->exec($sql); } catch (PDOException $e) { $blocked = str_contains($e->getMessage(), 'immutable'); }
    acr($blocked, "immutable: {$sql}");
}
$drafts = academyDraftList($db);
acr(in_array('FND-AQD-03-QUIZ', array_column($drafts, 'id'), true) && !isset($drafts[0]['blockers']), 'drafts list with technical problems, no blockers');

// MCP reads drafts but has no way to publish, unpublish, archive or review.
foreach (array_column(academyAgentTools(), 'name') as $name) acr(!preg_match('/(^|_)(review|approve|publish|unpublish|withdraw|archive)/', $name), "{$name} is not a lifecycle step");
$agent = file_get_contents(__DIR__ . '/../admin/academy-agent.php');
foreach (['academyPublish', 'academyArchive', 'academyUnpublish', 'academySetLifecycle'] as $fn) acr(!str_contains($agent, $fn), "agent never calls {$fn}");
echo "academy lifecycle tests passed\n";
