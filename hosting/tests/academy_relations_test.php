<?php
declare(strict_types=1);
require_once __DIR__ . '/../admin/academy-import.php';
require_once __DIR__ . '/../admin/academy-review.php';
require_once __DIR__ . '/../admin/academy-feed.php';
require_once __DIR__ . '/../admin/academy-admin.php';
require_once __DIR__ . '/../admin/governance.php';

/* Academy relationships. Synthetic placeholder text only. */
function acl(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function aclReject(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { acl(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
academyMigrate($db);
$owner = ['id' => 1, 'role' => 'owner'];

// Grammar per target type.
acl(academyRelationRef('quran_verse', ' 2:255 ') === '2:255', 'verse ok');
acl(academyRelationRef('quran_verse', '114:6') === '114:6' && academyRelationRef('quran_verse', '1:7') === '1:7', 'edges ok');
foreach (['0:1', '115:1', '1:8', '114:7', '2:287', '2-255', '2:', '02:1', 'x', '2:255 3'] as $bad) acl(academyRelationRef('quran_verse', $bad) === null, "verse {$bad}");
acl(academyRelationRef('hadith', 'nawawi-40:12') === 'nawawi-40:12', 'hadith id');
foreach (['hadith', 'fiqh_issue', 'adhkar', 'article', 'seerah_episode'] as $type) {
    foreach (['', '../x', 'a b', 'a/b', '<script>', str_repeat('a', 65), "x\ny"] as $bad) acl(academyRelationRef($type, $bad) === null, "{$type} rejects " . json_encode($bad));
}
acl(academyRelationRef('nope', 'x') === null, 'unknown type');
acl(array_sum(ACADEMY_QURAN_AYAT) === 6236 && count(ACADEMY_QURAN_AYAT) === 114, 'verse table');

// Import: grammar-checked, verses resolve themselves, the rest wait for a person.
$lesson = fn (string $id) => ['kind' => 'lesson', 'body' => ['id' => $id, 'title' => ['ar' => 'ع', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص']]]]];
$report = academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 't', 'items' => [$lesson('FND-AQD-01'), $lesson('FND-AQD-02')],
    'relationships' => [
        ['from' => 'FND-AQD-01', 'targetType' => 'quran_verse', 'targetRef' => '2:255'],
        ['from' => 'FND-AQD-01', 'targetType' => 'quran_verse', 'targetRef' => '2:999'],
        ['from' => 'FND-AQD-01', 'targetType' => 'hadith', 'targetRef' => 'h-1'],
        ['from' => 'FND-AQD-01', 'targetType' => 'article', 'targetRef' => '../etc'],
        ['from' => 'FND-AQD-02', 'targetType' => 'adhkar', 'targetRef' => 'evening'],
    ]], 'user:1', true);
acl($report['relationships'] === 3 && $report['quarantined'] === 2, 'two bad references quarantined: ' . json_encode($report['quarantined']));
$byRef = array_column(academyRelationList($db, null), null, 'target_ref');
acl($byRef['2:255']['status'] === 'resolved' && $byRef['h-1']['status'] === 'unresolved' && $byRef['evening']['status'] === 'unresolved', 'initial statuses');

// A person decides; MCP can only read.
$hadith = $byRef['h-1'];
aclReject(fn () => academyRelationSet($db, ['id' => 0, 'role' => 'agent'], (int) $hadith['id'], 'resolved'), '');
aclReject(fn () => academyRelationSet($db, $owner, (int) $hadith['id'], 'maybe'), 'حالة');
aclReject(fn () => academyRelationSet($db, $owner, 9999, 'resolved'), 'غير موجود');
aclReject(fn () => academyRelationSet($db, $owner, (int) $hadith['id'], 'resolved', str_repeat('م', 301)), '300');
acl(academyRelationList($db, 'unresolved') !== [] && count(academyRelationList($db, 'resolved')) === 1, 'filters');
foreach (['academy_relation_set'] as $action) acl(isset(ACTION_ROLES[$action]) && !in_array('viewer', ACTION_ROLES[$action], true), "{$action} has roles");

// Feed: resolved links of a published lesson only, nothing else leaks.
$feedLinks = function () use ($db): array {
    foreach (academyFeedSections($db) as [$path, $content]) {
        if ($path === ['lessons', 'FND', 'AQD']) return $content['FND-AQD-01']['links'] ?? [];
    }
    return ['none'];
};
acl($feedLinks() === ['none'], 'draft lesson: nothing in the feed');
foreach (academyRequiredRoles($db, 'lesson', 'FND-AQD-01') as $role) {
    $item = academyItem($db, 'lesson', 'FND-AQD-01');
    academyReviewRecord($db, $owner, 'lesson', 'FND-AQD-01', (int) $item['revision'], (string) $item['content_hash'], $role, 'approve', 'Named Reviewer', 'Qualification');
}
academyPublish($db, $owner, 'lesson', 'FND-AQD-01', (int) academyItem($db, 'lesson', 'FND-AQD-01')['revision']);
acl($feedLinks() === [['targetType' => 'quran_verse', 'targetRef' => '2:255']], 'only the resolved verse is published');
$_POST = [];
$out = academyRelationSet($db, $owner, (int) $hadith['id'], 'resolved', 'checked in the hadith section');
acl($out['status'] === 'resolved' && count($feedLinks()) === 2, 'resolved by a person appears');
academyRelationSet($db, $owner, (int) $hadith['id'], 'rejected');
acl(count($feedLinks()) === 1 && !str_contains(json_encode($feedLinks()), 'checked'), 'rejected disappears, notes never published');
academyWithdraw($db, $owner, 'lesson', 'FND-AQD-01', 'test');
acl($feedLinks() === ['none'], 'withdrawn lesson: links gone');

// Dashboard action.
$_POST = ['id' => (string) $hadith['id'], 'status' => 'resolved', 'note' => ''];
acl(str_contains(academyAdminChange($db, $owner, 'academy_relation_set'), 'resolved'), 'dashboard action');

echo "Academy relations tests passed\n";
