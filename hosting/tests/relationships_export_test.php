<?php
declare(strict_types=1);
// Relationship Engine export, filtering and pagination regressions (KG-006, KG-015, KG-017, KG-018).
require_once __DIR__ . '/relationships_export_support.php';

$db = rdb();
$f = rfixtures($db);

// KG-015 / KG-006: every record counted by the overview is reachable through the filtered list.
$overview = rcall($db, 'relationships_overview');
rcheck($overview['total'] === $f['total'] && $overview['byType']['supporting_evidence'] === $f['supporting'], 'overview counts the fixtures');
$seen = [];
for ($offset = 0; $offset < $f['total']; $offset += 50) {
    $page = rcall($db, 'relationships_list', ['relationType' => 'supporting_evidence', 'limit' => 50, 'offset' => $offset]);
    rcheck($page['total'] === $f['supporting'], 'list total equals the overview count');
    foreach ($page['items'] as $row) $seen[$row['id']] = $row;
}
rcheck(count($seen) === $f['supporting'], 'offset paging reaches every supporting_evidence record: ' . count($seen) . ' of ' . $f['supporting']);
rcheck(count(array_filter($seen, static fn (array $r): bool => $r['sourceType'] === 'tafsir' && $r['targetType'] === 'dua')) === $f['tafsirDua'],
    'every tafsir -> dua supporting_evidence record is listed');


$before = rfingerprint($db);
$quiet = static function (string $line): void {};
$noWait = static function (int $seconds): void {};

// The same identifiers through count, offset list, keyset list and export; both legacy stores merged once.
$offsetIds = [];
for ($offset = 0; $offset < $f['total']; $offset += 50) $offsetIds = array_merge($offsetIds, array_column(rcall($db, 'relationships_list', ['limit' => 50, 'offset' => $offset])['items'], 'id'));
$keysetIds = [];
$cursor = null;
do {
    $page = rcall($db, 'relationships_list', ['limit' => 37] + ($cursor === null ? ['paging' => 'keyset'] : ['cursor' => $cursor]));
    $keysetIds = array_merge($keysetIds, array_column($page['items'], 'id'));
    $cursor = $page['pagination']['nextCursor'];
    rcheck($page['pagination']['hasMore'] === ($cursor !== null), 'hasMore and nextCursor agree');
} while ($cursor !== null);
$sorted = $offsetIds;
sort($sorted, SORT_STRING);
rcheck(count($offsetIds) === $f['total'] && count(array_unique($offsetIds)) === $f['total'] && $offsetIds === $sorted, 'offset paging: complete, unique, ordered');
rcheck($keysetIds === $offsetIds, 'keyset paging gives the same sequence (every record shares createdAt, so only the id orders them)');
$legacy = rcall($db, 'relationships_list', ['origin' => 'legacy_hadith']);
rcheck($legacy['total'] === 2 && $legacy['items'][0]['readOnly'] === true, 'legacy rows keep their store');
rcheck(rcall($db, 'relationships_list', ['publicationStatus' => 'archived', 'limit' => 50])['total'] > 0, 'archived records are listed');

// Every filter gives the same number to count, list and export.
foreach ([['relationType' => 'supporting_evidence'], ['sourceType' => 'tafsir', 'targetType' => 'dua'], ['publicationStatus' => 'published'],
    ['origin' => 'mcp'], ['contentType' => 'quran_verse'], ['contentType' => 'article', 'contentId' => 'article-1'], ['sourceId' => 'fx-source-7'],
    ['query' => 'fixture'], ['query' => 'تجريبى'], ['query' => '%'], ['query' => 'fx-article-1', 'relationType' => 'thematic']] as $filters) {
    $label = json_encode($filters, JSON_UNESCAPED_UNICODE);
    $expected = count(array_filter(relationshipAll($db), static fn (array $row): bool => relationshipFilterRow($row, $filters)));
    rcheck(relationshipCount($db, $filters) === $expected, 'count: ' . $label);
    rcheck(rcall($db, 'relationships_list', $filters)['total'] === $expected, 'list: ' . $label);
    $export = rcall($db, 'relationships_export', $filters);
    rcheck($export['total'] === $expected && ($export['hasMore'] || $export['returnedCount'] === $expected), 'export: ' . $label);
}
rcheck(relationshipCount($db, ['query' => 'تجريبى']) === $f['universal'], 'Arabic letter variants are folded in every store');
rcheck(relationshipCount($db, ['contentType' => 'article', 'contentId' => 'fx-name-1']) === 0, 'contentType and contentId describe the same end');

// The old export call still answers, and its relationType filter is applied before the window.
$old = rcall($db, 'relationships_export', ['relationshipType' => 'thematic', 'limit' => 10]);
rcheck($old['total'] === 120 && $old['returnedCount'] === 10 && $old['hasMore'] && count($old['relationships']) === 10, 'legacy export arguments');
rcheck($old['snapshotConsistency'] === 'live_keyset_no_snapshot', 'a live page does not call itself a snapshot');

// Full export: every record, verified against the server's own hashes.
$out = rfolder();
$manifest = exportDownload(rwire($db), $out, ['pageSize' => 90], $quiet, $noWait);
rcheck($manifest['completionStatus'] === 'complete' && $manifest['uniqueCount'] === $f['total'] && $manifest['totalRecords'] === $f['total'], 'full export is complete');
rcheck($manifest['duplicateIds'] === [] && $manifest['missingIds'] === [] && $manifest['totalPages'] === $manifest['completedPages'], 'manifest counts');
rcheck($manifest['SHA256'] === hash_file('sha256', $out . '/relationships.jsonl') && $manifest['fileSize'] === filesize($out . '/relationships.jsonl'), 'manifest hash and size');
rcheck(((array) $manifest['byOrigin'])['legacy_hadith'] === 2 && ((array) $manifest['sourceStores'])['academy'] === 2, 'stores in the manifest');
$lines = file($out . '/relationships.jsonl', FILE_IGNORE_NEW_LINES);
rcheck(array_map(static fn (string $line): string => json_decode($line)->id, $lines) === $offsetIds, 'export identifiers equal the list identifiers');
$first = json_decode($lines[count($lines) - 1], true);
foreach (['id', 'schemaVersion', 'sourceType', 'sourceId', 'sourceRevision', 'targetType', 'targetId', 'targetRevision', 'relationType', 'direction',
    'description', 'evidence', 'references', 'topics', 'origin', 'editorialStatus', 'scientificReviewStatus', 'publicationStatus',
    'runtimeVerificationStatus', 'blockers', 'revision', 'createdAt', 'updatedAt', 'readOnly', 'sourceStore'] as $field) {
    rcheck(array_key_exists($field, $first), 'exported field ' . $field);
}
rcheck((int) $db->query('SELECT COUNT(*) FROM relationship_export_items')->fetchColumn() === 0, 'the finished session is released');

// A changed file fails verification.
file_put_contents($out . '/relationships.jsonl', str_replace('Fixture description', 'Fixture descriptioN', (string) file_get_contents($out . '/relationships.jsonl')));
$tampered = exportDownload(rwire($db), $out, [], $quiet, $noWait);
rcheck($tampered['completionStatus'] === 'failed_verification' && $tampered['checks']['fileMatchesServerSha256'] === false, 'SHA256 catches a changed file');

// Filtered and compact exports.
$out = rfolder();
$manifest = exportDownload(rwire($db), $out, ['filters' => ['relationType' => 'supporting_evidence'], 'mode' => 'compact', 'pageSize' => 500], $quiet, $noWait);
rcheck($manifest['completionStatus'] === 'complete' && $manifest['uniqueCount'] === $f['supporting'], 'filtered compact export');

// Interrupted, then resumed: completed pages are not requested again, a half-written page is discarded.
$out = rfolder();
$calls = 0;
$wire = rwire($db);
$breaking = static function (array $arguments) use ($wire, &$calls): object {
    if (++$calls === 4) throw new ExportRefused('CRASH', 'simulated interruption');
    return $wire($arguments);
};
rcheck(rrefused(static fn () => exportDownload($breaking, $out, ['pageSize' => 100], $quiet, $noWait)) === 'CRASH', 'interrupted');
file_put_contents($out . '/relationships.jsonl.part', '{"id":"half', FILE_APPEND);
$seenArguments = [];
$recording = static function (array $arguments) use ($wire, &$seenArguments): object {
    $seenArguments[] = $arguments;
    return $wire($arguments);
};
$manifest = exportDownload($recording, $out, [], $quiet, $noWait);
rcheck($manifest['completionStatus'] === 'complete' && $manifest['uniqueCount'] === $f['total'], 'resume completes without loss or repeats');
rcheck(isset($seenArguments[0]['cursor']) && !isset($seenArguments[0]['snapshot']) && $manifest['completedPages'] === (int) ceil($f['total'] / 100), 'resume continues after page 3');

// Passing failures repeat the same page; a rate limit waits for Retry-After.
$out = rfolder();
$failures = [new ExportRetry('TIMEOUT', 'slow'), new ExportRetry('RATE_LIMIT', 'limit', 30)];
$waited = [];
$flaky = static function (array $arguments) use ($wire, &$failures): object {
    if ($failures !== []) throw array_shift($failures);
    return $wire($arguments);
};
$manifest = exportDownload($flaky, $out, ['pageSize' => 2000], $quiet, static function (int $seconds) use (&$waited): void { $waited[] = $seconds; });
rcheck($manifest['completionStatus'] === 'complete' && $waited === [2, 30], 'retries and Retry-After');

// NOT_FOUND, TIMEOUT and RATE_LIMIT are different answers.
rcheck(rrefused(static fn () => rcall($db, 'relationships_get', ['id' => 'rel2-000000000000000000000000'])) === 'NOT_FOUND', 'a missing record is NOT_FOUND');
rcheck(rcall($db, 'relationships_get', ['id' => $offsetIds[0]])['relationship']['id'] === $offsetIds[0], 'a legacy record is found');
rcheck(rcall($db, 'relationships_get', ['id' => end($offsetIds)])['relationship']['id'] === end($offsetIds), 'the last record is found');
rcheck(rrefused(static fn () => exportReadResponse(429, ['retry-after' => '12'], '{"error":{"message":"RATE_LIMITED"}}')) === 'RATE_LIMIT', 'HTTP 429');
rcheck(rrefused(static fn () => exportReadResponse(504, [], '')) === 'TIMEOUT', 'HTTP 504');
rcheck(rrefused(static fn () => exportReadResponse(0, [], '', 28)) === 'TIMEOUT', 'client timeout');
rcheck(rrefused(static fn () => exportReadResponse(404, [], '{"error":"Not found"}')) === 'CONNECTOR_NOT_FOUND', 'wrong address');
rcheck(agentIsBusyFailure(new PDOException('SQLSTATE[HY000]: General error: 5 database is locked')) && !agentIsBusyFailure(new PDOException('no such table')), 'busy database is a timeout');

// Cursors: altered, foreign, used with other filters, and expired sessions.
$start = rcall($db, 'relationships_export', ['snapshot' => true, 'relationType' => 'supporting_evidence', 'pageSize' => 10]);
$sid = $start['snapshotId'];
$ask = static fn (array $args): Closure => static fn () => rcall($db, 'relationships_export', $args);
rcheck(rrefused($ask(['snapshotId' => $sid, 'cursor' => $start['nextCursor'] . 'x'])) === 'CURSOR_INVALID', 'altered cursor');
rcheck(rrefused($ask(['snapshotId' => $sid, 'cursor' => 'garbage'])) === 'CURSOR_INVALID', 'malformed cursor');
rcheck(rrefused($ask(['cursor' => $start['nextCursor'], 'relationType' => 'supporting_evidence'])) === 'CURSOR_INVALID', 'session cursor on a live listing');
rcheck(rrefused($ask(['snapshotId' => $sid, 'relationType' => 'thematic', 'cursor' => $start['nextCursor']])) === 'CURSOR_FILTER_MISMATCH', 'other filters');
$live = rcall($db, 'relationships_export', ['relationType' => 'thematic', 'pageSize' => 5]);
rcheck(rrefused($ask(['relationType' => 'biography', 'cursor' => $live['nextCursor']])) === 'CURSOR_FILTER_MISMATCH', 'live cursor, other filters');
rcheck(rrefused(static fn () => rcall($db, 'relationships_list', ['cursor' => $live['nextCursor']])) === 'CURSOR_INVALID', 'export cursor on a list');
rcheck(rrefused(static fn () => rcall($db, 'relationships_list', ['cursor' => 'nonsense'])) === 'CURSOR_INVALID', 'an unknown list cursor is not read as the first page');
rcheck(rrefused(static fn () => relationshipExportPage($db, ['snapshotId' => $sid], time() + RELATIONSHIP_EXPORT_TTL + 1)) === 'SNAPSHOT_EXPIRED', 'expired session');
rcheck(rrefused($ask(['snapshotId' => 'rxs-missing'])) === 'SNAPSHOT_NOT_FOUND', 'unknown session');
relationshipExportPurge($db, time() + RELATIONSHIP_EXPORT_TTL + 1);
rcheck((int) $db->query('SELECT COUNT(*) FROM relationship_export_items')->fetchColumn() === 0, 'expiry removes only the copies');
rcheck(rrefused($ask(['snapshotId' => $sid])) === 'SNAPSHOT_NOT_FOUND', 'purged session');
for ($i = 0; $i < RELATIONSHIP_EXPORT_MAX_ACTIVE; $i++) $open[] = rcall($db, 'relationships_export', ['snapshot' => true, 'sourceId' => 'fx-source-1'])['snapshotId'];
rcheck(rrefused($ask(['snapshot' => true])) === 'SNAPSHOT_LIMIT', 'sessions are bounded');
foreach ($open as $id) rcheck(rcall($db, 'relationships_export', ['snapshotId' => $id, 'release' => true])['released'] === true, 'release');

// Nothing above touched a relationship.
rcheck(rfingerprint($db) === $before, 'exports and listings leave the original data unchanged');

// Drafts stay private: the public read returns published links only, and the tools exist only behind a connector key.
rcheck(array_filter(relationshipPublic($db, 'quran_verse', '2:255'), static fn (array $row): bool => $row['publicationStatus'] !== 'published') === [], 'no draft is public');
foreach (glob(__DIR__ . '/../public-web/*.php') ?: [] as $file) {
    rcheck(!str_contains((string) file_get_contents($file), 'relationships-export'), 'the public site does not load the export');
}

// A session is one point in time: later edits and inserts do not reach it.
$session = rcall($db, 'relationships_export', ['snapshot' => true, 'relationType' => 'thematic', 'pageSize' => 50]);
$db->exec("UPDATE relationship_records SET description_en = 'edited later', revision = 2 WHERE relation_type = 'thematic'");
rinsert($db, 'article', 'fx-late', 'name_of_allah', 'fx-late', 'thematic');
$rows = $session['relationships'];
$cursor = $session['nextCursor'];
while ($cursor !== null) {
    $page = rcall($db, 'relationships_export', ['snapshotId' => $session['snapshotId'], 'cursor' => $cursor, 'pageSize' => 50]);
    $rows = array_merge($rows, $page['relationships']);
    $cursor = $page['nextCursor'];
}
$rows = json_decode((string) json_encode($rows), true);
rcheck(count($rows) === 120 && array_unique(array_column($rows, 'revision')) === [1], 'the frozen copy ignores later writes');

// Heavy records: a page shrinks to the response limit instead of failing, and nothing is skipped.
$heavy = rdb();
$evidence = json_encode(array_fill(0, 20, ['sourceId' => 'test-source', 'reference' => str_repeat('r', 300), 'note' => ['ar' => str_repeat('ن', 1500), 'en' => str_repeat('n', 1500)]]), JSON_UNESCAPED_UNICODE);
for ($i = 0; $i < 30; $i++) rinsert($heavy, 'article', 'heavy-' . $i, 'name_of_allah', 'heavy-' . $i, 'thematic', ['evidence' => $evidence]);
$page = rcall($heavy, 'relationships_list', ['limit' => 50]);
rcheck($page['pagination']['truncatedBySize'] && $page['pagination']['hasMore'] && agentToolResponseBytes($page) <= CATALOG_RESPONSE_MAX, 'a heavy list page is shortened and says so');
rcheck($page['pagination']['nextCursor'] === (string) count($page['items']), 'the next offset follows what was actually sent');
$heavy->exec('CREATE TABLE academy_relationships (id INTEGER PRIMARY KEY, from_id TEXT, target_type TEXT, target_ref TEXT, status TEXT)');
$manifest = exportDownload(rwire($heavy), rfolder(), ['pageSize' => 2000], $quiet, $noWait);
rcheck($manifest['completionStatus'] === 'complete' && $manifest['uniqueCount'] === 30 && $manifest['completedPages'] > 1, 'heavy records export completely');
rcheck(strlen((string) json_encode(json_decode($evidence, true))) > 0 && $manifest['fileSize'] > 30 * 20000, 'evidence is not shortened');

// Long reports are paged, not refused.
$report = rcall($db, 'relationships_find_conflicts', ['limit' => 5]);
rcheck(count($report['conflicts']) === min(5, $report['total']) && $report['hasMore'] === ($report['total'] > 5), 'report paging');
$around = rcall($db, 'relationships_get_for_content', ['contentType' => 'quran_verse', 'contentId' => '2:255', 'limit' => 1]);
rcheck($around['total'] >= 2 && $around['returnedCount'] === 1 && $around['nextCursor'] === '1', 'for-content paging');

// The same download over real HTTP, through serveMcp and the connector key.
$folder = rfolder();
$file = $folder . '/server.sqlite3';
$served = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hadithMigrate($served);
hlibrary($served);
$fixtures = rfixtures($served, 1050, 30, 20);
$secret = agentKeyCreate($served, 'export test');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
putenv('AGENT_TEST_DB=' . $file);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/agent_limits_router.php'],
    [1 => ['file', $folder . '/server.out', 'w'], 2 => ['file', $folder . '/server.err', 'w']], $pipes);
try {
    for ($i = 0; $i < 100 && !($probe = @fsockopen('127.0.0.1', $port)); $i++) usleep(50000);
    rcheck(isset($probe) && $probe !== false, 'the test server started');
    fclose($probe);
    $url = 'http://127.0.0.1:' . $port . '/mcp/';
    $downloads = rfolder();
    $manifest = exportDownload(exportHttpTransport($url . $secret), $downloads, ['pageSize' => 200], $quiet, $noWait);
    rcheck($manifest['completionStatus'] === 'complete' && $manifest['uniqueCount'] === $fixtures['total'], 'export over HTTP');
    rcheck(!str_contains((string) file_get_contents($downloads . '/state.json') . file_get_contents($downloads . '/manifest.json'), $secret), 'the key is never written to disk');
    rcheck(rrefused(static fn () => exportDownload(exportHttpTransport($url . str_repeat('0', 64)), rfolder(), [], $quiet, $noWait)) === 'CONNECTOR_NOT_FOUND', 'no export without a valid key');
    rcheck(rrefused(static fn () => exportHttpTransport('http://example.com/mcp/x')) === 'CONFIG', 'plain http is refused away from this machine');
} finally {
    proc_terminate($server);
    proc_close($server);
    $served = null;
}

echo "relationships_export_test: relationship export, filtering and pagination checks passed\n";
