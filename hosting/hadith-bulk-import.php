<?php
declare(strict_types=1);

/*
 * Bulk draft import of the hadith encyclopedia on the server — command line only, never served by the web.
 *
 * Why it exists: the dashboard and the MCP connector take at most 200 items per request (and the connector 256 KiB), so 46,000 hadiths
 * and 15,000 chapters would need hundreds of uploads. This tool runs the SAME import code (hadithImportRun: validation, preview, token,
 * additive merge, drafts only) over a verified import pack, in order, with a backup first and a rehearsal on a copy of the live database.
 * It saves DRAFTS only. It cannot review, approve or publish, register sources, or remove links; it needs the owner's name to commit.
 *
 *   php hadith-bulk-import.php check     --db <library.sqlite3> --admin <the deployed admin folder>
 *   php hadith-bulk-import.php backup    --db … --admin … --backup-dir <private folder outside public_html>
 *   php hadith-bulk-import.php sources   --db … --admin … --pack <pack folder>
 *   php hadith-bulk-import.php rehearse  --db … --admin … --pack … --report rehearsal.json      (works on a COPY; the live database is untouched)
 *   php hadith-bulk-import.php commit    --db … --admin … --pack … --backup <file> --rehearsal rehearsal.json --approved-by "<owner>" --report commit.json
 *   php hadith-bulk-import.php verify    --db … --admin … --pack …                              (read only; also proves a second import changes nothing)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function bulkFail(string $message, int $code = 2): never
{
    fwrite(STDERR, "error: $message\n");
    exit($code);
}

function bulkArgs(array $argv): array
{
    $out = ['command' => $argv[1] ?? ''];
    for ($i = 2; $i < count($argv); $i++) {
        if (!str_starts_with($argv[$i], '--')) bulkFail('unexpected argument ' . $argv[$i]);
        $out[substr($argv[$i], 2)] = $argv[++$i] ?? bulkFail('missing value for ' . $argv[$i - 1]);
    }
    return $out;
}

$args = bulkArgs($argv);
foreach (['db', 'admin'] as $required) if (!isset($args[$required])) bulkFail("--$required is required");
if (!is_file($args['db'])) bulkFail('the database file does not exist: ' . $args['db']);
if (!is_file($args['admin'] . '/hadith-import.php')) bulkFail('--admin must be the deployed admin folder (hadith-import.php not found)');
require_once $args['admin'] . '/hadith-import.php';
require_once $args['admin'] . '/hadith-package.php';

function bulkOpen(string $path): PDO
{
    $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 30000');
    return $db;
}

function bulkSha(string $path): string
{
    return hash_file('sha256', $path) ?: bulkFail('cannot read ' . $path);
}

function bulkCounts(PDO $db): array
{
    $one = static fn (string $sql): int => (int) $db->query($sql)->fetchColumn();
    $perBook = [];
    foreach ($db->query('SELECT book_id, COUNT(*) AS n FROM hadith_entry_index GROUP BY book_id')->fetchAll() as $row) $perBook[$row['book_id']]['appearances'] = (int) $row['n'];
    foreach ($db->query("SELECT json_extract(r.body, '$.bookId') AS b, COUNT(*) AS n FROM hadith_items i JOIN hadith_revisions r ON r.kind=i.kind AND r.id=i.id AND r.revision=i.revision WHERE i.kind='chapter' GROUP BY b")->fetchAll() as $row) {
        $perBook[$row['b']]['chapters'] = (int) $row['n'];
    }
    ksort($perBook);
    return ['hadithRecords' => $one("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith'"), 'books' => $one("SELECT COUNT(*) FROM hadith_items WHERE kind='book'"),
            'chapters' => $one("SELECT COUNT(*) FROM hadith_items WHERE kind='chapter'"), 'sources' => $one("SELECT COUNT(*) FROM hadith_items WHERE kind='source'"),
            'published' => $one("SELECT COUNT(*) FROM hadith_items WHERE kind IN ('hadith','book','chapter','topic') AND status='published'"), 'notDraft' => $one("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith' AND status<>'draft'"),
            'packages' => $one('SELECT COUNT(*) FROM hadith_packages'), 'perBook' => $perBook];
}

function bulkPlan(string $pack): array
{
    $plan = json_decode((string) @file_get_contents($pack . '/plan.json'), true);
    if (!is_array($plan) || ($plan['format'] ?? null) !== 1 || !is_array($plan['files'] ?? null)) bulkFail('not an import pack: plan.json is missing or unreadable');
    $plan['sha256'] = bulkSha($pack . '/plan.json');
    return $plan;
}

/** Imports the pack in order. $commit false: previews only (nothing is saved). Stops at the first error. */
function bulkRun(PDO $db, array $plan, string $pack, string $actor, bool $commit, ?callable $say = null): array
{
    $totals = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'conflict' => 0, 'error' => 0];
    $rows = [];
    foreach ($plan['files'] as $file) {
        $path = $pack . '/' . $file['path'];
        if (!is_file($path) || bulkSha($path) !== $file['sha256']) bulkFail('file changed or missing (SHA-256 mismatch): ' . $file['path']);
        $payload = json_decode((string) file_get_contents($path), true);
        $preview = hadithImportRun($db, $payload, $actor);
        $row = ['path' => $file['path'], 'book' => $file['book']] + array_intersect_key($preview['summary'], $totals);
        if ($commit && $preview['errors'] === 0 && $preview['confirmation'] !== null) {
            $saved = hadithImportRun($db, $payload, $actor, $preview['confirmation']);
            $row['saved'] = array_intersect_key($saved['summary'], $totals);
        }
        foreach ($totals as $k => $_) $totals[$k] += $preview['summary'][$k] ?? 0;
        $row['warnings'] = array_sum(array_map(static fn (array $r): int => count($r['warnings']), $preview['results']));
        if ($preview['errors'] > 0) {
            $row['firstErrors'] = array_slice(array_values(array_filter(array_map(static fn (array $r): ?string => $r['errors'][0] ?? null, $preview['results']))), 0, 3);
            $rows[] = $row;
            return ['ok' => false, 'stoppedAt' => $file['path'], 'totals' => $totals, 'files' => $rows];
        }
        $rows[] = $row;
        if ($say !== null) $say($row);
    }
    return ['ok' => true, 'totals' => $totals, 'files' => $rows];
}

function bulkCompare(array $counts, array $plan): array
{
    $problems = [];
    foreach ($plan['expected']['books'] as $book => $want) {
        $have = $counts['perBook'][$book] ?? ['appearances' => 0, 'chapters' => 0];
        if (($have['appearances'] ?? 0) !== $want['appearances']) $problems[] = "$book: {$have['appearances']} appearances, expected {$want['appearances']}";
        if (($have['chapters'] ?? 0) !== $want['chapters']) $problems[] = "$book: " . ($have['chapters'] ?? 0) . " chapters, expected {$want['chapters']}";
    }
    if ($counts['hadithRecords'] < $plan['expected']['hadithRecords']) $problems[] = "{$counts['hadithRecords']} hadith records, expected at least {$plan['expected']['hadithRecords']}";
    if ($counts['published'] !== 0) $problems[] = $counts['published'] . ' published items: this tool never publishes, so someone did';
    if ($counts['notDraft'] !== 0) $problems[] = $counts['notDraft'] . ' hadiths are not drafts';
    foreach (array_keys($counts['perBook']) as $book) if (preg_match('/hisn|husn|حصن/i', (string) $book)) $problems[] = "$book: Hisn al-Muslim must not be imported";
    return $problems;
}

$command = $args['command'];
$pack = $args['pack'] ?? '';
switch ($command) {
    case 'check':
        $db = bulkOpen($args['db']);
        $integrity = $db->query('PRAGMA integrity_check')->fetchColumn();
        hadithMigrate($db);
        $sources = [];
        foreach (hadithSources($db) as $id => $s) $sources[$id] = array_intersect_key($s, array_flip(['id', 'version', 'redistribution', 'modification']));
        echo json_encode(['integrity' => $integrity, 'counts' => bulkCounts($db), 'sources' => $sources], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
        exit($integrity === 'ok' ? 0 : 1);
    case 'backup':
        $dir = $args['backup-dir'] ?? bulkFail('--backup-dir is required');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) bulkFail('cannot create the backup folder');
        $to = rtrim($dir, '/') . '/library-' . gmdate('Ymd\THis\Z') . '.sqlite3';
        $db = bulkOpen($args['db']);
        $db->exec('VACUUM INTO ' . $db->quote($to));
        chmod($to, 0600);
        $copy = bulkOpen($to);
        $ok = $copy->query('PRAGMA integrity_check')->fetchColumn() === 'ok';
        $sha = bulkSha($to);
        file_put_contents($to . '.sha256', $sha . '  ' . basename($to) . "\n");
        echo json_encode(['backup' => $to, 'sha256' => $sha, 'integrity' => $ok ? 'ok' : 'FAILED', 'counts' => bulkCounts($copy)], JSON_PRETTY_PRINT), "\n";
        exit($ok ? 0 : 1);
    case 'sources':
        $plan = bulkPlan($pack);
        $db = bulkOpen($args['db']);
        hadithMigrate($db);
        $have = hadithSources($db);
        $bad = [];
        foreach ($plan['sources'] as $id => $want) {
            $got = $have[$id] ?? null;
            if ($got === null) { $bad[] = "$id: not registered (register it in the dashboard first)"; continue; }
            foreach (['redistribution', 'modification'] as $k) if (($got[$k] ?? null) !== $want[$k]) $bad[] = "$id: $k is '" . ($got[$k] ?? '') . "', the pack expects '{$want[$k]}'";
        }
        echo json_encode(['ok' => $bad === [], 'problems' => $bad, 'registered' => array_keys($have)], JSON_PRETTY_PRINT), "\n";
        exit($bad === [] ? 0 : 1);
    case 'rehearse':
        $plan = bulkPlan($pack);
        $tmp = tempnam(sys_get_temp_dir(), 'rehearsal-');
        @unlink($tmp);
        $live = bulkOpen($args['db']);
        $live->exec('VACUUM INTO ' . $live->quote($tmp));
        chmod($tmp, 0600);
        $db = bulkOpen($tmp);
        hadithMigrate($db);
        $started = microtime(true);
        $before = bulkCounts($db);
        $first = bulkRun($db, $plan, $pack, 'rehearsal', true);
        $afterCounts = bulkCounts($db);
        $second = $first['ok'] ? bulkRun($db, $plan, $pack, 'rehearsal', false) : null;
        $report = ['planSha256' => $plan['sha256'], 'before' => $before, 'import' => $first, 'after' => $afterCounts, 'problems' => $first['ok'] ? bulkCompare($afterCounts, $plan) : ['the import stopped'],
                   'secondPass' => $second === null ? null : $second['totals'],
                   'secondPassUnchanged' => $second !== null && $second['ok'] && $second['totals']['created'] === 0 && $second['totals']['updated'] === 0 && $second['totals']['conflict'] === 0,
                   'seconds' => round(microtime(true) - $started, 1), 'liveDatabaseTouched' => false];
        $report['ok'] = $first['ok'] && $report['problems'] === [] && $report['secondPassUnchanged'];
        @unlink($tmp);
        $text = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        if (isset($args['report'])) file_put_contents($args['report'], $text);
        echo $text;
        exit($report['ok'] ? 0 : 1);
    case 'commit':
        $plan = bulkPlan($pack);
        $who = trim($args['approved-by'] ?? '');
        if ($who === '') bulkFail('--approved-by "<the owner\'s name>" is required: nothing is saved without the owner\'s approval');
        $backup = $args['backup'] ?? bulkFail('--backup <file made by the backup command> is required');
        if (!is_file($backup) || !is_file($backup . '.sha256') || !str_starts_with((string) file_get_contents($backup . '.sha256'), bulkSha($backup))) bulkFail('the backup is missing or does not match its SHA-256');
        if (bulkOpen($backup)->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') bulkFail('the backup failed its integrity check');
        $rehearsalFile = $args['rehearsal'] ?? '';
        $rehearsal = $rehearsalFile !== '' && is_file($rehearsalFile) ? json_decode((string) file_get_contents($rehearsalFile), true) : null;
        if (!is_array($rehearsal) || ($rehearsal['ok'] ?? false) !== true || ($rehearsal['planSha256'] ?? '') !== $plan['sha256']) bulkFail('a successful rehearsal of THIS pack is required first');
        $db = bulkOpen($args['db']);
        hadithMigrate($db);
        $actor = 'owner-cli:' . preg_replace('/[^\p{L}\p{N} ._-]/u', '', $who);
        $before = bulkCounts($db);
        $run = bulkRun($db, $plan, $pack, $actor, true, static function (array $row): void { fwrite(STDERR, sprintf("%-60s +%d ~%d =%d\n", $row['path'], $row['created'], $row['updated'], $row['unchanged'])); });
        $after = bulkCounts($db);
        $report = ['planSha256' => $plan['sha256'], 'approvedBy' => $who, 'backupSha256' => bulkSha($backup), 'before' => $before, 'import' => $run, 'after' => $after,
                   'problems' => $run['ok'] ? bulkCompare($after, $plan) : ['the import stopped'], 'savedAs' => 'drafts'];
        $report['ok'] = $run['ok'] && $report['problems'] === [];
        $text = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        if (isset($args['report'])) file_put_contents($args['report'], $text);
        echo $text;
        exit($report['ok'] ? 0 : 1);
    case 'verify':
        $plan = bulkPlan($pack);
        $db = bulkOpen($args['db']);
        $counts = bulkCounts($db);
        $problems = bulkCompare($counts, $plan);
        $again = bulkRun($db, $plan, $pack, 'verify', false);
        $stable = $again['ok'] && $again['totals']['created'] === 0 && $again['totals']['updated'] === 0 && $again['totals']['conflict'] === 0;
        if (!$stable) $problems[] = 'a second import would still change something (not idempotent): ' . json_encode($again['totals']);
        echo json_encode(['ok' => $problems === [], 'problems' => $problems, 'counts' => $counts, 'secondImportWouldChange' => $again['totals']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
        exit($problems === [] ? 0 : 1);
    default:
        bulkFail('commands: check, backup, sources, rehearse, commit, verify');
}
