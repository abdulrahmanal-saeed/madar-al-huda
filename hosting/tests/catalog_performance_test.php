<?php
declare(strict_types=1);
// Synthetic scale test for the MCP V2 catalog and relationship engine.
// No real content: package-owned metadata rows and generated relationship ids.
// It prints the measured times; it does not publish or approve anything.
require_once __DIR__ . '/../admin/catalog.php';
require_once __DIR__ . '/../admin/relationships-v2.php';
require_once __DIR__ . '/../admin/topics.php';
require_once __DIR__ . '/../admin/catalog-import.php';

function pcheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
catalogTables($db);
relationshipTables($db);
topicsTables($db);

$records = 3000;
$relationships = 2000;
$now = time();
// 1. Catalog metadata at package scale (one transaction).
$db->exec('BEGIN IMMEDIATE');
$insert = $db->prepare('INSERT INTO catalog_metadata (content_type, original_id, canonical_id, body, revision, updated_at, updated_by) VALUES (?,?,?,?,?,?,?)');
for ($i = 1; $i <= $records; $i++) {
    $id = 'r-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
    $insert->execute(['ramadan_session', $id, catalogCanonicalId('ramadan_session', $id),
        json_encode(['title' => ['ar' => 'جلسة ' . $i, 'en' => 'Session ' . $i], 'topics' => [$i % 10 === 0 ? 'sabr' : 'tazkiyah'],
            'estimatedReadingDuration' => $i % 30, 'publicationStatus' => $i % 2 === 0 ? 'published' : 'draft'], JSON_UNESCAPED_UNICODE),
        1, $now, 'synthetic']);
}
$db->exec('COMMIT');

// 2. Relationship rows at scale.
$db->exec('BEGIN IMMEDIATE');
$insertRel = $db->prepare('INSERT INTO relationship_records (id, schema_version, source_type, source_id, target_type, target_id,
    relation_type, direction, description_ar, description_en, evidence, references_json, topics, origin, editorial_status,
    scientific_review_status, publication_status, runtime_verification_status, blockers, created_at, updated_at, revision, created_by, updated_by)
    VALUES (?,2,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
for ($i = 1; $i <= $relationships; $i++) {
    $a = 'r-' . str_pad((string) ($i % $records + 1), 4, '0', STR_PAD_LEFT);
    $b = 'r-' . str_pad((string) (($i * 7) % $records + 1), 4, '0', STR_PAD_LEFT);
    $id = relationshipId('ramadan_session', $a, 'ramadan_session', $b, 'seasonal_relevance', 'directed');
    $insertRel->execute([$id, 'ramadan_session', $a, 'ramadan_session', $b, 'seasonal_relevance', 'directed',
        'صلة موسمية ' . $i, 'Seasonal link ' . $i, '[]', '[]', '[]', 'synthetic', 'draft',
        $i % 4 === 0 ? 'approved' : 'not_reviewed', $i % 5 === 0 ? 'published' : 'draft', 'verified', '[]', $now, $now, 1, 'synthetic', 'synthetic']);
}
$db->exec('COMMIT');

$timings = [];
$measure = static function (string $label, callable $work) use (&$timings): mixed {
    $start = microtime(true);
    $result = $work();
    $timings[$label] = round((microtime(true) - $start) * 1000, 1);
    return $result;
};

$all = $measure('catalogRecords', static fn (): array => catalogRecords($db));
pcheck(count($all) >= $records, 'catalog sees every synthetic record');
$search = $measure('catalogSearch', static fn (): array => catalogSearch($db, ['query' => 'جلسة 2500'], 20, 0));
pcheck($search['total'] >= 1, 'search finds a record among thousands');
$batch = $measure('catalogResolveMany(50)', static fn (): array => catalogResolveMany($db, array_map(static fn (int $n): string => 'ramadan_session:r-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT), range(1, 50))));
pcheck(count($batch) === 50 && $batch[0]['success'], 'batch resolution works at scale');
$list = $measure('relationshipList(50)', static fn (): array => relationshipList($db, ['publicationStatus' => 'published'], 50, 0));
pcheck($list['total'] > 0, 'relationship list filters at scale');
$graph = $measure('relationshipGraph(depth 2)', static fn (): array => relationshipGraph($db, 'ramadan_session', 'r-0001', 2, 80, 160));
pcheck($graph['nodes'] !== [] && count($graph['nodes']) <= 80, 'graph respects its node cap');

// 3. Real write path: preview + commit 200 drafts over synthetic package records.
mt_srand(42);
$payload = ['schemaVersion' => 2, 'relationships' => []];
for ($i = 1; $i <= 200; $i++) {
    $a = 'r-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
    $b = 'r-' . str_pad((string) ($i + 1000), 4, '0', STR_PAD_LEFT);
    $payload['relationships'][] = ['sourceType' => 'ramadan_session', 'sourceId' => $a, 'targetType' => 'ramadan_session',
        'targetId' => $b, 'relationType' => 'seasonal_relevance', 'direction' => 'directed',
        'description' => ['ar' => 'صلة ' . $i, 'en' => 'Link ' . $i], 'evidence' => []];
}
$key = ['id' => 1, 'label' => 'perf', 'key_hash' => str_repeat('b', 64)];
$context = ['actor' => 'synthetic', 'keyId' => 1, 'scope' => 'draft_write', 'ownerConfirmed' => true];
$preview = $measure('relationship preview(200)', static fn (): array => relationshipRun($db, $payload, 'create', $context));
pcheck($preview['valid'] === true, '200 synthetic relationships preview valid');
$commit = $measure('relationship commit(200)', static fn (): array => relationshipRun($db, $payload, 'create', $context, $preview['confirmation']));
pcheck(($commit['saved'] ?? false) === true && $commit['created'] === 200, '200 drafts committed atomically');

$total = array_sum($timings);
echo "MCP V2 performance (synthetic, in-memory SQLite)\n";
echo 'records=' . $records . ' relationships=' . $relationships . "\n";
foreach ($timings as $label => $ms) echo str_pad($label, 30) . $ms . " ms\n";
echo str_pad('total', 30) . round($total, 1) . " ms\n";
echo "\nSuggested operational ceilings for this host class (measured, not guessed):\n";
foreach (['catalogRecords' => 5000, 'catalogSearch' => 2000, 'catalogResolveMany(50)' => 1500, 'relationshipList(50)' => 2000,
    'relationshipGraph(depth 2)' => 2000, 'relationship preview(200)' => 5000, 'relationship commit(200)' => 10000] as $label => $ceiling) {
    pcheck($timings[$label] <= $ceiling, $label . ' exceeded ' . $ceiling . ' ms: ' . $timings[$label]);
}
echo "All measured operations are under the documented ceilings.\n";
