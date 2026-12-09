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
$docText = $doc['body']['content'][0]['paragraph']['elements'][0]['textRun']['content'];
$manifest = ['schemaVersion' => 2, 'packageId' => 'drive-test', 'files' => [
    'content-catalog.json' => ['sha256' => hash('sha256', json_encode($catalog))],
    'content-duration-metadata' => ['sha256' => hash('sha256', $docText), 'hashBasis' => 'text'],
]];
$drive = new AcademyFakeDrive(
    ['folder-000001' => [
        ['id' => 'file-manifest', 'name' => 'import-manifest.json', 'mimeType' => 'application/json', 'size' => strlen(json_encode($manifest))],
        ['id' => 'file-json', 'name' => 'content-catalog.json', 'mimeType' => 'application/json', 'size' => strlen(json_encode($catalog))],
        ['id' => 'file-doc', 'name' => 'content-duration-metadata', 'mimeType' => 'application/vnd.google-apps.document'],
        ['id' => 'file-notes', 'name' => 'notes.txt', 'mimeType' => 'text/plain', 'size' => 10],
    ]],
    ['file-doc' => $doc],
    ['file-json' => json_encode($catalog), 'file-manifest' => json_encode($manifest)],
    100,
);
$GLOBALS['academy_drive_client'] = $drive;

$status = catalogDriveStatus();
dcheck($status['configured'] === true && $status['readOnly'] === true, 'Drive status is read-only');
$inventory = catalogDriveInventory('folder-000001');
dcheck(count($inventory['files']) === 4, 'Drive inventory lists the folder files');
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

// Missing required file, hash mismatch, duplicate basenames and missing manifest.
$baseManifest = ['schemaVersion' => 2, 'files' => [
    'content-catalog.json' => ['sha256' => hash('sha256', json_encode($catalog))],
    'content-duration-metadata' => ['sha256' => hash('sha256', $docText), 'hashBasis' => 'text'],
]];
$badCases = [
    'missing' => new AcademyFakeDrive(
        ['folder-000001' => [
            ['id' => 'm', 'name' => 'import-manifest.json', 'mimeType' => 'application/json'],
            ['id' => 'c', 'name' => 'content-catalog.json', 'mimeType' => 'application/json'],
        ]], [], ['m' => json_encode($baseManifest), 'c' => json_encode($catalog)]),
    'hash' => new AcademyFakeDrive(
        ['folder-000001' => [
            ['id' => 'm', 'name' => 'import-manifest.json', 'mimeType' => 'application/json'],
            ['id' => 'c', 'name' => 'content-catalog.json', 'mimeType' => 'application/json'],
            ['id' => 'd', 'name' => 'content-duration-metadata', 'mimeType' => 'application/vnd.google-apps.document'],
        ]],
        ['d' => $doc],
        ['m' => json_encode(['schemaVersion' => 2, 'files' => ['content-catalog.json' => ['sha256' => str_repeat('0', 64)]]]),
            'c' => json_encode($catalog)]),
    'duplicate' => new AcademyFakeDrive(
        ['folder-000001' => [
            ['id' => 'm', 'name' => 'import-manifest.json', 'mimeType' => 'application/json'],
            ['id' => 'c1', 'name' => 'content-catalog.json', 'mimeType' => 'application/json'],
            ['id' => 'sub', 'name' => 'sub', 'mimeType' => 'application/vnd.google-apps.folder'],
        ], 'sub' => [
            ['id' => 'c2', 'name' => 'content-catalog.json', 'mimeType' => 'application/json'],
        ]], [], ['m' => json_encode(['schemaVersion' => 2, 'files' => ['content-catalog.json' => []]]),
            'c1' => json_encode($catalog), 'c2' => json_encode($catalog)]),
    'no-manifest' => new AcademyFakeDrive(
        ['folder-000001' => [['id' => 'c', 'name' => 'content-catalog.json', 'mimeType' => 'application/json']]],
        [], ['c' => json_encode($catalog)]),
];
foreach ($badCases as $label => $badDrive) {
    $GLOBALS['academy_drive_client'] = $badDrive;
    $bad = catalogDrivePreview($db, $context, 'folder-000001');
    dcheck(($bad['valid'] ?? true) === false && ($bad['errors'] ?? []) !== [], 'Drive refuses a ' . $label . ' package');
}
// Total package size, including Google Docs, is bounded separately from the per-file limit.
$big = json_encode(['padding' => str_repeat('x', 3 * 1024 * 1024)]);
$bigFiles = [];
$bigBlobs = [];
$bigSpecs = [];
for ($i = 1; $i <= 3; $i++) {
    $name = 'content-catalog-' . $i . '.json';
    $bigFiles[] = ['id' => 'b' . $i, 'name' => $name, 'mimeType' => 'application/json', 'size' => strlen($big)];
    $bigBlobs['b' . $i] = $big;
    $bigSpecs[$name] = ['sha256' => hash('sha256', $big)];
}
$bigFiles[] = ['id' => 'bm', 'name' => 'import-manifest.json', 'mimeType' => 'application/json'];
$bigBlobs['bm'] = json_encode(['schemaVersion' => 2, 'files' => $bigSpecs]);
$GLOBALS['academy_drive_client'] = new AcademyFakeDrive(['folder-000001' => $bigFiles], [], $bigBlobs);
$tooBig = catalogDriveReadPackage('folder-000001');
dcheck($tooBig['errors'] !== [], 'the total package limit includes every file, not only the per-file limit');

echo "MCP V2 Drive import checks passed\n";
