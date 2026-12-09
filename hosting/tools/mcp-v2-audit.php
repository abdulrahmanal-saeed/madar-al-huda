<?php
declare(strict_types=1);
// Read-only audit of the MCP V2 catalog and knowledge graph on this server.
// Usage: php hosting/tools/mcp-v2-audit.php [baseline.json]
// It opens the real private database through the dashboard's own storage()
// function and changes nothing. Exit code 1 means a regression against the
// baseline counts (draft/published/legacy), never an automatic repair.
require_once __DIR__ . '/../admin/catalog.php';
require_once __DIR__ . '/../admin/relationships-v2.php';
require_once __DIR__ . '/../admin/topics.php';
require_once __DIR__ . '/../admin/catalog-import.php';
require_once __DIR__ . '/../admin/graph-analysis.php';
require_once __DIR__ . '/../admin/storage.php';

$db = database();
$report = [
    'generatedAt' => time(),
    'catalog' => ['total' => count(catalogRecords($db)), 'types' => count(catalogTypes())],
    'relationships' => ['total' => count(relationshipAll($db))],
    'legacy' => [
        'hadith' => count(relationshipLegacyHadith($db)),
        'academy' => count(relationshipLegacyAcademy($db)),
    ],
    'states' => knowledgeGraphReviewStatus($db),
    'unresolved' => catalogImportUnresolved($db, 'open', 500)['items'],
    'broken' => relationshipBroken($db),
    'duplicates' => relationshipDuplicates($db),
    'topics' => ['count' => count(topicsList($db))],
    'imports' => catalogImportStatus($db)['imports'],
];
$failures = [];
if ($argc > 1) {
    $baseline = json_decode((string) file_get_contents($argv[1]), true);
    if (!is_array($baseline)) {
        fwrite(STDERR, "Baseline is not valid JSON\n");
        exit(2);
    }
    foreach (['hadith', 'academy'] as $store) {
        $before = (int) ($baseline['legacy'][$store] ?? 0);
        $after = (int) $report['legacy'][$store];
        if ($after < $before) $failures[] = 'legacy ' . $store . ' relationships fell from ' . $before . ' to ' . $after;
    }
    $beforePublished = (int) ($baseline['states']['relationships']['published'] ?? 0);
    $afterPublished = (int) ($report['states']['relationships']['published'] ?? 0);
    if ($afterPublished < $beforePublished) $failures[] = 'published relationships fell from ' . $beforePublished . ' to ' . $afterPublished;
}
echo json_encode($report + ['baselineFailures' => $failures], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
exit($failures === [] ? 0 : 1);
