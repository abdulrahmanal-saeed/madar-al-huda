<?php
declare(strict_types=1);
require __DIR__ . '/../admin/academy-import.php';

/* Academy import engine. Synthetic placeholder text only. */
function aci(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function aciDb(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    academyMigrate($db);
    return $db;
}
function aciLesson(string $id, string $text = 'نص'): array
{
    return ['id' => $id, 'title' => ['ar' => 'عنوان', 'en' => 'T'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => $text]]]];
}
function aciPackage(array $items, array $extra = []): array
{
    return $extra + ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'test', 'items' => array_map(fn($b) => ['kind' => 'lesson', 'body' => $b], $items)];
}
function aciCount(PDO $db, string $table = 'academy_items'): int { return (int) $db->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(); }
function aciReject(callable $f, string $c): void
{
    try { $f(); } catch (InvalidArgumentException | RuntimeException $e) { aci(str_contains($e->getMessage(), $c), 'wrong reason: ' . $e->getMessage()); return; }
    throw new RuntimeException('FAILED: expected rejection ' . $c);
}

$db = aciDb();
$pkg = aciPackage([aciLesson('FND-AQD-01'), aciLesson('FND-AQD-02')], [
    'media' => [['lessonId' => 'FND-AQD-01', 'language' => 'ar', 'type' => 'audio'], ['lessonId' => 'bad', 'language' => 'ar', 'type' => 'audio']],
    'relationships' => [['from' => 'FND-AQD-01', 'targetType' => 'quran_verse', 'targetRef' => '1:1'], ['from' => 'FND-AQD-01', 'targetType' => 'nope', 'targetRef' => 'x']],
]);

// Preview writes nothing.
$preview = academyImport($db, $pkg, 'user:1', false);
aci(!$preview['committed'] && $preview['created'] === 2 && $preview['quarantined'] === 2, 'preview report');
aci(aciCount($db) === 0 && aciCount($db, 'academy_media') === 0 && aciCount($db, 'academy_import_batches') === 0, 'preview leaves no trace');

// Commit: good records in, bad quarantined, all drafts.
$done = academyImport($db, $pkg, 'user:1', true);
aci($done['created'] === 2 && $done['quarantined'] === 2 && $done['media'] === 1 && $done['relationships'] === 1, 'commit report');
aci(aciCount($db) === 2 && aciCount($db, 'academy_media') === 1 && aciCount($db, 'academy_relationships') === 1, 'rows written');
aci($db->query("SELECT COUNT(*) FROM academy_items WHERE status <> 'draft'")->fetchColumn() == 0, 'drafts only');
aci($db->query('SELECT status FROM academy_media')->fetchColumn() === 'missing', 'media starts missing');
aci(aciCount($db, 'academy_import_items') === 4, 'item history kept');

// Idempotent: the same package again changes nothing.
$events = aciCount($db, 'academy_events');
$again = academyImport($db, $pkg, 'user:1', true);
aci($again['created'] === 0 && $again['updated'] === 0 && $again['unchanged'] === 2, 'idempotent');
aci(aciCount($db, 'academy_events') === $events && academyItem($db, 'lesson', 'FND-AQD-01')['revision'] == 1, 'no new revisions');
aci(aciCount($db, 'academy_relationships') === 1 && aciCount($db, 'academy_media') === 1, 'no duplicate links');
aci(count(academyImportHistory($db)) === 2 && $again['packageHash'] === $done['packageHash'], 'history and stable hash');

// Changed content becomes a new revision; approval is dropped.
$db->exec("UPDATE academy_items SET status = 'approved', approved_hash = 'x' WHERE id = 'FND-AQD-01'");
$changed = academyImport($db, aciPackage([aciLesson('FND-AQD-01', 'جديد')]), 'user:1', true);
aci($changed['updated'] === 1 && academyItem($db, 'lesson', 'FND-AQD-01')['status'] === 'draft', 'update resets to draft');

// Revision conflict and in-package duplicates are quarantined.
$conflict = aciPackage([aciLesson('FND-AQD-02', 'x')]);
$conflict['items'][0]['baseRevision'] = 9;
$r = academyImport($db, $conflict, 'user:1', true);
aci($r['quarantined'] === 1 && str_contains($r['items'][0]['detail'], 'conflict'), 'conflict quarantined');
$dup = academyImport($db, aciPackage([aciLesson('FND-AQD-03'), aciLesson('FND-AQD-03', 'y')]), 'user:1', true);
aci($dup['created'] === 1 && $dup['quarantined'] === 1, 'duplicate quarantined');

// A bad record never blocks good ones; strict refuses everything and leaves nothing.
$mixed = aciPackage([aciLesson('FND-AQD-04'), ['id' => 'junk']]);
$before = aciCount($db);
aciReject(fn() => academyImport($db, $mixed, 'user:1', true, true), 'Strict');
aci(aciCount($db) === $before && academyItem($db, 'lesson', 'FND-AQD-04') === null, 'strict leaves nothing');
$lax = academyImport($db, $mixed, 'user:1', true);
aci($lax['created'] === 1 && $lax['quarantined'] === 1, 'lenient keeps good');

// Envelope problems are refused outright.
aciReject(fn() => academyImport($db, ['format' => 'x', 'items' => []], 'u', true), 'format');
aciReject(fn() => academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'items' => 'no'], 'u', true), 'items');
aciReject(fn() => academyImport($db, 'text', 'u', true), 'object');
aciReject(fn() => academyImport($db, ['format' => ACADEMY_PACKAGE_FORMAT, 'items' => array_fill(0, ACADEMY_PACKAGE_MAX_ITEMS + 1, [])], 'u', true), 'too many');

// Export round-trips into a fresh database with identical content.
$export = academyExport($db);
$fresh = aciDb();
$copy = academyImport($fresh, $export, 'user:2', true);
aci($copy['quarantined'] === 0 && $copy['created'] === aciCount($db), 'export imports cleanly');
aci(academyItem($fresh, 'lesson', 'FND-AQD-01')['content_hash'] === academyItem($db, 'lesson', 'FND-AQD-01')['content_hash'], 'same content hash');
aci(count(academyExport($db, 'INT')['items']) === 0, 'level filter');

$guarded = academyExport($db, null, true);
aci(academyImport($db, $guarded, 'user:1', true)['unchanged'] === aciCount($db), 'export with revisions re-imports as unchanged');
academyImport($db, aciPackage([aciLesson('FND-AQD-01', 'تعديل لاحق')]), 'user:1', true);
aci(academyImport($db, $guarded, 'user:1', true)['quarantined'] >= 1, 'stale revisions are caught');

// An owner's dashboard edit is never replaced by an automatic import without naming that revision.
$edited = aciDb();
academyImport($edited, aciPackage([aciLesson('FND-AQD-05', 'من الملف')]), 'mcp-key:3', true);
academySave($edited, 'lesson', aciLesson('FND-AQD-05', 'تعديل المالك'), 1, 'user:1');
$again = academyImport($edited, aciPackage([aciLesson('FND-AQD-05', 'من الملف بعد تغييره')]), 'mcp-key:3', true);
aci($again['quarantined'] === 1 && str_contains($again['items'][0]['detail'], 'edited by a person'), 'owner edit reported as a conflict');
aci(academyLatestBody($edited, 'lesson', 'FND-AQD-05')['blocks'][0]['text']['ar'] === 'تعديل المالك', 'owner edit kept');
$deliberate = ['format' => ACADEMY_PACKAGE_FORMAT, 'source' => 'test', 'items' => [['kind' => 'lesson', 'baseRevision' => 2, 'body' => aciLesson('FND-AQD-05', 'من الملف بعد تغييره')]]];
aci(academyImport($edited, $deliberate, 'mcp-key:3', true)['updated'] === 1, 'a re-import naming the edited revision replaces it on purpose');

echo "Academy import tests passed\n";
