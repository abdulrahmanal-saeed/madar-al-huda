<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-review.php';
require __DIR__ . '/../admin/academy-agent.php';

/* Academy review and publication gates. Synthetic placeholder text only. */
function acr(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function acrReject(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { acr(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
academyMigrate($db);
acr((int) $db->query('SELECT MAX(version) FROM academy_migrations')->fetchColumn() === ACADEMY_SCHEMA_VERSION, 'schema at latest version');

$owner = ['id' => 1, 'role' => 'owner', 'name' => 'o'];
$reviewer = ['id' => 2, 'role' => 'reviewer', 'name' => 'r'];
$editor = ['id' => 3, 'role' => 'editor', 'name' => 'e'];
$mcp = ['id' => 'mcp-key:7', 'role' => 'owner'];
$lesson = fn (string $t = 'نص') => ['id' => 'FND-AQD-01', 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => $t]]]];
academySave($db, 'lesson', $lesson(), 0, 'mcp-key:7');
$read = function () use ($db): array { $i = academyItem($db, 'lesson', 'FND-AQD-01'); return [(int) $i['revision'], (string) $i['content_hash']]; };
$review = function (array $user, string $role, string $verdict = 'approve', string $name = 'Reviewer Name', string $qual = 'Qualification', string $note = '') use ($db, $read): array {
    [$rev, $hash] = $read();
    return academyReviewRecord($db, $user, 'lesson', 'FND-AQD-01', $rev, $hash, $role, $verdict, $name, $qual, $note);
};

// Who may review: signed-in owners and reviewers only.
acrReject(fn() => $review($editor, 'sources'), 'role');
acrReject(fn() => $review($mcp, 'sources'), 'signed-in');
acrReject(fn() => $review(['role' => 'owner'], 'sources'), 'signed-in');
acrReject(fn() => $review($reviewer, 'sources', 'approve', ''), 'named');
acrReject(fn() => $review($reviewer, 'scholarly', 'approve', 'Named Person', ''), 'qualification');
acrReject(fn() => $review($reviewer, 'sources', 'changes_requested'), 'change');
acrReject(fn() => $review($reviewer, 'bogus'), 'Unknown review role');
acrReject(fn() => $review($reviewer, 'assessment'), 'needs no');
acrReject(fn() => $review($reviewer, 'sources', 'maybe'), 'verdict');

// The state machine walks in order and cannot skip.
acr(academyBlockers($db, 'lesson', 'FND-AQD-01') === ['missing sources review', 'missing rights review', 'missing scholarly review', 'missing language review'], 'all blockers at the start');
acr($review($reviewer, 'scholarly')['status'] === 'draft', 'scholarly alone does not advance past draft');
acr($review($reviewer, 'sources')['status'] === 'draft', 'sources alone is not source_verified');
acr($review($reviewer, 'rights')['status'] === 'scholarly_reviewed', 'sources + rights + scholarly');
acr($review($owner, 'language')['status'] === 'approved', 'all required roles -> approved');
$item = academyItem($db, 'lesson', 'FND-AQD-01');
acr($item['approved_hash'] === $item['content_hash'] && academyBlockers($db, 'lesson', 'FND-AQD-01') === [], 'approval bound to the hash');
acr($db->query("SELECT reviewer_name FROM academy_reviews WHERE role = 'language'")->fetchColumn() === 'Reviewer Name', 'named reviewer stored');

// Stale reads are refused; a new revision drops approval and starts over.
[$r1, $h1] = $read();
academySave($db, 'lesson', $lesson('تعديل'), 1, 'user:3');
acrReject(fn() => academyReviewRecord($db, $reviewer, 'lesson', 'FND-AQD-01', $r1, $h1, 'sources', 'approve', 'Reviewer Name'), 'changed');
$item = academyItem($db, 'lesson', 'FND-AQD-01');
acr($item['status'] === 'draft' && $item['approved_hash'] === null && count(academyBlockers($db, 'lesson', 'FND-AQD-01')) === 4, 'revision resets review');

// Publication is the owner's direct decision on this exact revision.
[$rev] = $read();
acrReject(fn() => academyPublish($db, $reviewer, 'lesson', 'FND-AQD-01', $rev), 'role');
acrReject(fn() => academyPublish($db, $mcp, 'lesson', 'FND-AQD-01', $rev), 'signed-in');
acrReject(fn() => academyPublish($db, $owner, 'lesson', 'FND-AQD-01', $rev - 1), 'now at revision');
$pub = academyPublish($db, $owner, 'lesson', 'FND-AQD-01', $rev);
acr($pub['status'] === 'published' && (int) academyItem($db, 'lesson', 'FND-AQD-01')['published_revision'] === $rev, 'published');
acr($db->query('SELECT action FROM academy_publications')->fetchColumn() === 'publish', 'publication logged');

// Editing a published lesson keeps the old text live until the new revision is approved and published.
academySave($db, 'lesson', $lesson('نسخة جديدة'), $rev, 'user:3');
$item = academyItem($db, 'lesson', 'FND-AQD-01');
acr($item['status'] === 'draft' && (int) $item['published_revision'] === $rev, 'draft on top of the published revision');

// A reviewer can object after the fact; withdrawal needs the owner and a reason.
acrReject(fn() => academyWithdraw($db, $reviewer, 'lesson', 'FND-AQD-01', 'why'), 'role');
acrReject(fn() => academyWithdraw($db, $owner, 'lesson', 'FND-AQD-01', ''), 'reason');
$w = academyWithdraw($db, $owner, 'lesson', 'FND-AQD-01', 'disputed wording');
$item = academyItem($db, 'lesson', 'FND-AQD-01');
acr($w['status'] === 'withdrawn' && $item['published_revision'] === null && $item['approved_hash'] === null, 'withdrawn and un-approved');
acrReject(fn() => academyWithdraw($db, $owner, 'lesson', 'FND-AQD-01', 'again'), 'published');
acr((int) $db->query("SELECT COUNT(*) FROM academy_publications WHERE action = 'withdraw'")->fetchColumn() === 1, 'withdrawal logged');
[$rev2] = $read();
// A withdrawn item can be selected again without additional reviews.

// A changes-requested review blocks approval until a later approving review replaces it.
foreach (['sources', 'rights', 'scholarly'] as $role) $review($reviewer, $role);
acr($review($reviewer, 'language', 'changes_requested', 'Reviewer Name', 'Qualification', 'unclear wording')['status'] === 'draft', 'objection keeps it draft');
acr(in_array('language review asks for changes', academyBlockers($db, 'lesson', 'FND-AQD-01'), true), 'objection listed');
acr($review($reviewer, 'language')['status'] === 'approved', 'a later approval replaces the objection');

// Other kinds need other roles; media is required only once a file exists.
academySave($db, 'question', ['id' => 'FND-AQD-01-Q01', 'type' => 'multiple_choice', 'prompt' => ['ar' => 'س', 'en' => ''],
    'options' => [['id' => 'O01', 'text' => ['ar' => 'أ']], ['id' => 'O02', 'text' => ['ar' => 'ب']]], 'answer' => 'O01'], 0, 'mcp-key:7');
acr(academyRequiredRoles($db, 'question', 'FND-AQD-01-Q01') === ['sources', 'scholarly', 'language', 'assessment'], 'question roles');
acr(!in_array('media', academyRequiredRoles($db, 'lesson', 'FND-AQD-01'), true), 'no media role without a file');
$db->exec("INSERT INTO academy_media(id, lesson_id, language, type, file, status, updated_at) VALUES ('FND-AQD-01-AR.mp3','FND-AQD-01','ar','audio','f.mp3','ready',1)");
acr(in_array('media', academyRequiredRoles($db, 'lesson', 'FND-AQD-01'), true), 'media role once a file exists');
acr(in_array('missing media review', academyBlockers($db, 'lesson', 'FND-AQD-01'), true), 'media review blocks');

// A kind with no source roles (an exam) still reaches approved through its own roles.
academySave($db, 'exam', ['id' => 'FND-FINAL', 'questionCount' => 80, 'passMark' => 64], 0, 'mcp-key:7');
$ex = academyItem($db, 'exam', 'FND-FINAL');
$last = '';
foreach (['scholarly', 'language', 'assessment'] as $role) {
    $last = academyReviewRecord($db, $reviewer, 'exam', 'FND-FINAL', (int) $ex['revision'], (string) $ex['content_hash'], $role, 'approve', 'Named Reviewer', 'Qualification')['status'];
}
acr($last === 'approved', 'exam reaches approved without source roles');

// Queue lists what is waiting; immutability of the review trail.
$queue = academyReviewQueue($db);
acr(count($queue) >= 1 && $queue[0]['blockers'] === [], 'queue carries blockers');
foreach (["UPDATE academy_reviews SET verdict = 'approve'", 'DELETE FROM academy_reviews', 'DELETE FROM academy_publications', "UPDATE academy_publications SET action = 'x'"] as $sql) {
    $blocked = false;
    try { $db->exec($sql); } catch (PDOException $e) { $blocked = str_contains($e->getMessage(), 'immutable'); }
    acr($blocked, "immutable: {$sql}");
}

// Owner bulk publishing includes child components, never other lessons or independent exams.
foreach (['FND-AQD-02', 'FND-AQD-03'] as $id) {
    $b = $lesson(); $b['id'] = $id; academySave($db, 'lesson', $b, 0, 'mcp-key:7');
}
academySave($db, 'quiz', ['id' => 'FND-AQD-01-QUIZ', 'lessonId' => 'FND-AQD-01', 'questionIds' => ['FND-AQD-01-Q01'], 'questionCount' => 1, 'passMark' => 1], 0, 'mcp-key:7');
$sel = fn(string $id): string => $id . ':' . academyPublicationSnapshot(academyPublicationBundle($db, $id));
$selection = [$sel('FND-AQD-01'), $sel('FND-AQD-02')];
acrReject(fn() => academyPublishLessons($db, $reviewer, $selection), 'role');
acrReject(fn() => academyPublishLessons($db, $mcp, $selection), 'signed-in');
$changed = $lesson('changed'); $changed['id'] = 'FND-AQD-02'; academySave($db, 'lesson', $changed, 1, 'user:3');
acrReject(fn() => academyPublishLessons($db, $owner, $selection), 'changed');
acr(academyItem($db, 'lesson', 'FND-AQD-01')['published_revision'] === null, 'stale batch is atomic');
$before = (int) $db->query('SELECT COUNT(*) FROM academy_reviews')->fetchColumn();
$result = academyPublishLessons($db, $owner, [$sel('FND-AQD-01'), $sel('FND-AQD-02')]);
acr($result === ['lessons' => 2, 'records' => 4], 'two lessons and their quiz/question published together');
acr(academyItem($db, 'question', 'FND-AQD-01-Q01')['status'] === 'published', 'child published');
acr(academyItem($db, 'lesson', 'FND-AQD-03')['published_revision'] === null, 'unselected lesson stays draft');
acr(academyItem($db, 'exam', 'FND-FINAL')['published_revision'] === null, 'independent exam stays draft');
acr((int) $db->query('SELECT COUNT(*) FROM academy_reviews')->fetchColumn() === $before, 'no fabricated review events');

// MCP can read the queue but has no way to review, approve or publish.
foreach (array_column(academyAgentTools(), 'name') as $name) acr(!preg_match('/review_record|approve|publish|withdraw/', $name), "{$name} is not a review step");
acr(!str_contains(file_get_contents(__DIR__ . '/../admin/academy-agent.php'), 'academyPublish'), 'agent never calls publish');
acr(!str_contains(file_get_contents(__DIR__ . '/../admin/academy-agent.php'), 'academyReviewRecord'), 'agent never records reviews');

echo "Academy review tests passed\n";
