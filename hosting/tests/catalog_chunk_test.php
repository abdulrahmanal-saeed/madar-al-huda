<?php
declare(strict_types=1);
// Chunked/resumable import: more than 200 relationships are written in atomic
// 200-record chunks with per-chunk tracking and package idempotency.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/catalog-import.php';

function kcheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$db = hdb();
catalogTables($db);
relationshipTables($db);
topicsTables($db);
// Package-owned records used as both ends.
for ($i = 1; $i <= 500; $i++) {
    catalogSaveMetadata($db, 'seed', ['contentType' => 'ramadan_session', 'originalId' => 'r-' . $i,
        'title' => ['ar' => 'جلسة ' . $i, 'en' => 'Session ' . $i]]);
}
$relationships = [];
for ($i = 1; $i <= 450; $i++) {
    $relationships[] = ['sourceType' => 'ramadan_session', 'sourceId' => 'r-' . $i,
        'targetType' => 'ramadan_session', 'targetId' => 'r-' . ($i + 1),
        'relationType' => 'seasonal_relevance', 'direction' => 'directed',
        'description' => ['ar' => 'صلة ' . $i, 'en' => 'Link ' . $i], 'evidence' => []];
}
$package = ['schemaVersion' => 2, 'importManifest' => ['schemaVersion' => 2], 'newRelationships' => $relationships];
$context = ['actor' => 'chunk-test', 'keyId' => 1, 'scope' => 'catalog_import', 'ownerConfirmed' => true];
$preview = catalogImportRun($db, $package, $context);
kcheck(($preview['valid'] ?? false) === true && ($preview['counts']['relationships'] ?? 0) === 450, '450 relationships preview as valid');
$commit = catalogImportRun($db, $package, $context, $preview['confirmation']);
kcheck(($commit['saved'] ?? false) === true && ($commit['chunks'] ?? 0) === 3, 'the package is committed in three 200-record chunks');
kcheck(($commit['counts']['created'] ?? 0) === 450, 'all 450 relationships were created');
$chunks = $db->query("SELECT COUNT(*) FROM relationship_import_chunks WHERE import_id = " . $db->quote($commit['importId']) . " AND state = 'committed'")->fetchColumn();
kcheck((int) $chunks === 3, 'each chunk is tracked as committed');
$retry = catalogImportRun($db, $package, $context, $preview['confirmation']);
kcheck(($retry['replayed'] ?? false) === true || ($retry['alreadyImported'] ?? false) === true, 'a retried package is idempotent');
$rollbackPreview = catalogImportRollback($db, $commit['importId'], $context);
$rollback = catalogImportRollback($db, $commit['importId'], $context, $rollbackPreview['confirmation']);
kcheck(($rollback['deleted'] ?? 0) === 450, 'rollback removes only the drafts created by this import');

echo "MCP V2 chunked import checks passed\n";
