<?php
declare(strict_types=1);
// Production-scale synthetic test: 75k / 150k / 300k catalog records and
// 10k / 50k / 100k relationships. Isolated in-memory databases; no production
// data is touched. Prints P50/P95 and peak memory.
require_once __DIR__ . '/../admin/catalog.php';
require_once __DIR__ . '/../admin/relationships-v2.php';
require_once __DIR__ . '/../admin/topics.php';
require_once __DIR__ . '/../admin/catalog-import.php';
require_once __DIR__ . '/../admin/graph-analysis.php';

function scheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function sdb(): PDO
{
    // File-backed SQLite: the data set does not inflate PHP memory the way an
    // in-memory database would, which matches the Hostinger deployment.
    $file = tempnam(sys_get_temp_dir(), 'madar-scale-');
    if ($file === false) throw new RuntimeException('temp database unavailable');
    register_shutdown_function(static function () use ($file): void { @unlink($file); @unlink($file . '-wal'); @unlink($file . '-shm'); });
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA journal_mode = WAL');
    catalogTables($db);
    relationshipTables($db);
    topicsTables($db);
    return $db;
}

function spercent(array $values, float $p): float
{
    sort($values);
    $index = (int) floor((count($values) - 1) * $p);
    return round($values[$index], 1);
}

$mode = $argv[1] ?? 'all';
$report = [];
if ($mode === 'all' || $mode === 'catalog') foreach ([75000, 150000, 300000] as $size) {
    $db = sdb();
    $now = time();
    $db->exec('BEGIN IMMEDIATE');
    $insert = $db->prepare('INSERT INTO catalog_metadata (content_type,original_id,canonical_id,body,revision,updated_at,updated_by) VALUES (?,?,?,?,?,?,?)');
    for ($i = 1; $i <= $size; $i++) {
        $id = 'r-' . $i;
        $insert->execute(['ramadan_session', $id, catalogCanonicalId('ramadan_session', $id),
            json_encode(['title' => ['ar' => 'جلسة ' . $i, 'en' => 'Session ' . $i], 'publicationStatus' => 'published',
                'estimatedReadingDuration' => $i % 30], JSON_UNESCAPED_UNICODE), 1, $now, 'synthetic']);
    }
    $db->exec('COMMIT');
    $overview = []; $search = []; $resolve = [];
    for ($run = 0; $run < 5; $run++) {
        $t = microtime(true); catalogOverview($db); $overview[] = (microtime(true) - $t) * 1000;
        $t = microtime(true); catalogSearch($db, ['contentType' => 'ramadan_session', 'query' => 'جلسة ' . $size], 20, 0); $search[] = (microtime(true) - $t) * 1000;
        $t = microtime(true); catalogResolveOne($db, 'ramadan_session:r-' . $size); $resolve[] = (microtime(true) - $t) * 1000;
    }
    scheck(spercent($overview, 0.95) < 5000, $size . ' overview P95 exceeded 5s');
    scheck(spercent($search, 0.95) < 3000, $size . ' search P95 exceeded 3s');
    scheck(memory_get_peak_usage(true) < 400 * 1048576, $size . ' peak memory exceeded 400 MiB');
    $report['catalog_' . $size] = ['overview_p50' => spercent($overview, 0.5), 'overview_p95' => spercent($overview, 0.95),
        'search_p50' => spercent($search, 0.5), 'search_p95' => spercent($search, 0.95),
        'resolve_p50' => spercent($resolve, 0.5), 'resolve_p95' => spercent($resolve, 0.95),
        'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)];
    unset($db, $insert);
    gc_collect_cycles();
}

if ($mode === 'all' || $mode === 'relationships') foreach ([10000, 50000, 100000] as $size) {
    $db = sdb();
    $now = time();
    $db->exec('BEGIN IMMEDIATE');
    $insert = $db->prepare('INSERT INTO relationship_records (id, schema_version, source_type, source_id, target_type, target_id,
        relation_type, direction, description_ar, description_en, evidence, references_json, topics, origin, editorial_status,
        scientific_review_status, publication_status, runtime_verification_status, blockers, created_at, updated_at, revision, created_by, updated_by)
        VALUES (?,2,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    for ($i = 1; $i <= $size; $i++) {
        $a = 'r-' . $i; $b = 'r-' . (($i * 7) % $size + 1);
        $id = relationshipId('ramadan_session', $a, 'ramadan_session', $b, 'seasonal_relevance', 'directed');
        $insert->execute([$id, 'ramadan_session', $a, 'ramadan_session', $b, 'seasonal_relevance', 'directed',
            'صلة موسمية ' . $i, 'Seasonal link ' . $i, '[]', '[]', '[]', 'synthetic', 'draft',
            $i % 4 === 0 ? 'approved' : 'not_reviewed', $i % 5 === 0 ? 'published' : 'draft', 'verified', '[]', $now, $now, 1, 'synthetic', 'synthetic']);
    }
    $db->exec('COMMIT');
    $list = []; $graph = []; $coverage = [];
    for ($run = 0; $run < 5; $run++) {
        $t = microtime(true); relationshipList($db, ['publicationStatus' => 'published'], 50, 0); $list[] = (microtime(true) - $t) * 1000;
        $t = microtime(true); relationshipGraph($db, 'ramadan_session', 'r-1', 2, 80, 160); $graph[] = (microtime(true) - $t) * 1000;
        $t = microtime(true); knowledgeGraphImportReadiness($db); $coverage[] = (microtime(true) - $t) * 1000;
    }
    scheck(spercent($list, 0.95) < 4000, $size . ' relationship list P95 exceeded 4s');
    scheck(spercent($graph, 0.95) < 3000, $size . ' graph P95 exceeded 3s');
    scheck(spercent($coverage, 0.95) < 8000, $size . ' readiness report P95 exceeded 8s');
    $report['relationships_' . $size] = ['list_p50' => spercent($list, 0.5), 'list_p95' => spercent($list, 0.95),
        'graph_p50' => spercent($graph, 0.5), 'graph_p95' => spercent($graph, 0.95),
        'readiness_p50' => spercent($coverage, 0.5), 'readiness_p95' => spercent($coverage, 0.95),
        'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1)];
    unset($db, $insert);
    gc_collect_cycles();
}

echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
echo "MCP V2 scale checks passed\n";
