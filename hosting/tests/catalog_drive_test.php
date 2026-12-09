<?php
declare(strict_types=1);
// Read-only Drive package import for the Knowledge Graph, using the in-memory
// Drive client. No network and no real content.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/catalog-drive-import.php';

function dcheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$db = hdb();
$catalog = ['schemaVersion' => 2, 'importManifest' => ['schemaVersion' => 2], 'contentCatalog' => [[
    'contentType' => 'ramadan_session', 'originalId' => 'rm-drive-1', 'title' => ['ar' => 'جلسة', 'en' => 'Session'],
]]];
$doc = ['body' => ['content' => [
    ['paragraph' => ['elements' => [['textRun' => ['content' => "{\n  \"schemaVersion\": 2,\n  \"content-duration-metadata\": [{\"contentType\":\"ramadan_session\",\"originalId\":\"rm-drive-1\",\"estimatedReadingDuration\":9}]\n}"]]]]],
]]];
$drive = new AcademyFakeDrive(
    ['folder-000001' => [
        ['id' => 'file-json', 'name' => 'content-catalog.json', 'mimeType' => 'application/json', 'size' => strlen(json_encode($catalog))],
        ['id' => 'file-doc', 'name' => 'content-duration-metadata', 'mimeType' => 'application/vnd.google-apps.document'],
        ['id' => 'file-notes', 'name' => 'notes.txt', 'mimeType' => 'text/plain', 'size' => 10],
    ]],
    ['file-doc' => $doc],
    ['file-json' => json_encode($catalog)],
    100,
);
$GLOBALS['academy_drive_client'] = $drive;

$status = catalogDriveStatus();
dcheck($status['configured'] === true && $status['readOnly'] === true, 'Drive status is read-only');
$inventory = catalogDriveInventory('folder-000001');
dcheck(count($inventory['files']) === 3, 'Drive inventory lists the folder files');
$read = catalogDriveReadPackage('folder-000001');
dcheck(count($read['files']) === 2 && count($read['skipped']) === 1, 'JSON and Google Docs are read; other files are skipped');
dcheck(isset($read['package']['content-duration-metadata']), 'a Google Doc containing JSON is parsed as package data');
$context = ['actor' => 'drive-test', 'keyId' => 1, 'scope' => 'catalog_import', 'ownerConfirmed' => true];
$preview = catalogDrivePreview($db, $context, 'folder-000001');
dcheck(($preview['valid'] ?? false) === true && is_string($preview['confirmation']), 'Drive package previews with a token');
try {
    catalogDriveCommit($db, $context, 'folder-000001', 'rt2.9999999999.' . str_repeat('a', 32));
    throw new RuntimeException('FAILED: a wrong token was accepted');
} catch (InvalidArgumentException) {
}
$commit = catalogDriveCommit($db, $context, 'folder-000001', $preview['confirmation']);
dcheck(($commit['saved'] ?? false) === true && ($commit['published'] ?? true) === false, 'Drive package commits drafts only');
$record = catalogResolveOne($db, 'ramadan_session:rm-drive-1');
dcheck($record['success'] && $record['record']['estimatedReadingDuration'] === 9, 'the Drive duration metadata was applied');

echo "MCP V2 Drive import checks passed\n";
