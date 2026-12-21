<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/reports.php';

/*
 * Connector limits: adjustable rate limit per key, usage and next-available time, Retry-After on 429, requests up to 4 MiB for allowed keys
 * (larger ones refused, never truncated), concurrency guard, and the owner-only settings. Synthetic data only.
 */
$db = hdb();
agentTables($db);

// --- Defaults and the suggested value -------------------------------------------------------------
hcheck(AGENT_SUGGESTED_RATE === 3000 && AGENT_DEFAULT_RATE === 300, 'suggested 3000 per hour, old keys keep 300');
$old = agentKeyCreate($db, 'old key');
$oldKey = agentKeyVerify($db, $old);
hcheck(agentKeyLimits($oldKey) === ['rate' => 300, 'concurrent' => 4, 'large' => false, 'scope' => 'draft_write', 'bytes' => 262144], 'a key made without limits keeps the old behaviour');
$raw = agentKeyCreate($db, 'content', ['rate' => 3000, 'concurrent' => 6, 'large' => true]);
$key = agentKeyVerify($db, $raw);
hcheck(agentKeyLimits($key) === ['rate' => 3000, 'concurrent' => 6, 'large' => true, 'scope' => 'draft_write', 'bytes' => 4194304 + 65536], 'a key made with limits gets them');
hreject(fn () => agentKeyCreate($db, 'bad', ['rate' => 5, 'concurrent' => 4, 'large' => false]), 'بين');
hcheck((int) $db->query("SELECT COUNT(*) FROM agent_keys WHERE label = 'bad'")->fetchColumn() === 0, 'a refused key is not left behind');

// --- Editing limits (validated, not clamped) ------------------------------------------------------
agentLimitsSave($db, (int) $key['id'], ['rate' => '1200', 'concurrent' => '3', 'large' => false]);
$key = agentKeyVerify($db, $raw);
hcheck(agentKeyLimits($key) === ['rate' => 1200, 'concurrent' => 3, 'large' => false, 'scope' => 'draft_write', 'bytes' => 262144], 'limits are editable per key without code changes');
foreach ([['rate' => '59'], ['rate' => '20001'], ['rate' => 'abc'], ['rate' => ''], ['rate' => '1.5'], ['concurrent' => '0'], ['concurrent' => '17'], ['concurrent' => 'x']] as $bad) {
    hreject(fn () => agentLimitsSave($db, (int) $key['id'], $bad + ['rate' => '1200', 'concurrent' => '3', 'large' => false]), 'بين');
}
hcheck(agentKeyLimits(agentKeyVerify($db, $raw))['rate'] === 1200, 'refused edits change nothing');
hreject(fn () => agentLimitsSave($db, 99999, ['rate' => '1200', 'concurrent' => '3', 'large' => false]), 'غير موجود');
agentLimitsSave($db, (int) $key['id'], ['rate' => '3000', 'concurrent' => '4', 'large' => true]);
$key = agentKeyVerify($db, $raw);

// --- Usage, remaining and the moment the next request is available -------------------------------
$now = 1_800_000_000;
$s = agentRateStatus($db, ['id' => $key['id'], 'rate_limit' => 5, 'max_concurrent' => 4, 'allow_large' => 0], $now);
hcheck($s['used'] === 0 && $s['remaining'] === 5 && $s['retryAfter'] === 0 && $s['resetAt'] === $now, 'an unused key has everything left');
$log = $db->prepare('INSERT INTO agent_log (key_id, at, tool, ok, detail) VALUES (?, ?, ?, 1, ?)');
foreach ([$now - 3500, $now - 3000, $now - 100, $now - 50, $now - 10] as $at) $log->execute([$key['id'], $at, 'hadith_get_items', '']);
$log->execute([$key['id'], $now - 4000, 'old', '']);   // outside the window
$log->execute([$key['id'] + 1, $now - 5, 'other key', '']);   // another key
$five = ['id' => $key['id'], 'rate_limit' => 5, 'max_concurrent' => 4, 'allow_large' => 0];
$s = agentRateStatus($db, $five, $now);
hcheck($s['limit'] === 5 && $s['used'] === 5 && $s['remaining'] === 0, 'usage counts only this key, only the last hour');
hcheck($s['resetAt'] === $now - 3500 + 3600 && $s['retryAfter'] === 100, 'the next request is available when the oldest call leaves the window');
$s = agentRateStatus($db, $five, $now + 100);
hcheck($s['remaining'] === 1 && $s['retryAfter'] === 0, 'after that moment one request is available again');
$six = ['rate_limit' => 6] + $five;
$s = agentRateStatus($db, $six, $now);
hcheck($s['remaining'] === 1 && $s['retryAfter'] === 0, 'raising the limit gives room at once');

// --- A limit lowered below the current usage ----------------------------------------------------------
$lowered = ['id' => 4242, 'rate_limit' => 4, 'max_concurrent' => 4, 'allow_large' => 0];
foreach ([-3500, -3300, -3000, -2500, -2000, -1500, -1000, -600, -300, -100] as $age) $log->execute([4242, $now + $age, 'hadith_get_items', '']);
$s = agentRateStatus($db, $lowered, $now);
hcheck($s['used'] === 10 && $s['remaining'] === 0 && $s['over'] === 6, 'ten calls in the window against a limit of four: six over');
// The key is under its limit again only when SEVEN calls have left the window (10 - 4 + 1), not just the oldest.
hcheck($s['resetAt'] === $now - 1000 + 3600 && $s['retryAfter'] === 2600, 'resetAt is when the seventh oldest call leaves: ' . json_encode($s));
$at = agentRateStatus($db, $lowered, $s['resetAt'] - 1);
hcheck($at['remaining'] === 0 && $at['resetAt'] === $s['resetAt'], 'a second before it there is still nothing');
$at = agentRateStatus($db, $lowered, $s['resetAt']);
hcheck($at['used'] === 3 && $at['remaining'] === 1 && $at['retryAfter'] === 0, 'at that moment one call is available');
$r = agentRateReserve($db, $lowered, 'x', $now);
hcheck($r['reservation'] === null && $r['retryAfter'] === 2600, 'the reservation is refused with the same retry time');

// --- Reservation: the call is counted once, before the tool runs ---------------------------------------
$res = ['id' => 4343, 'rate_limit' => 3, 'max_concurrent' => 4, 'allow_large' => 0];
$a = agentRateReserve($db, $res, 'hadith_get_items', $now);
hcheck($a['reservation'] !== null && $a['used'] === 1 && $a['remaining'] === 2, 'remaining reflects the call being served');
$b = agentRateReserve($db, $res, 'hadith_get_items', $now);
$c = agentRateReserve($db, $res, 'hadith_get_items', $now);
hcheck($c['remaining'] === 0 && $c['reservation'] !== null && $c['resetAt'] === $now + 3600 && $c['retryAfter'] === 3600, 'the last call leaves nothing and says when more is available');
$d = agentRateReserve($db, $res, 'hadith_get_items', $now);
hcheck($d['reservation'] === null && $d['used'] === 3, 'the fourth is refused and writes nothing');
$rows = static fn (int $keyId): int => (int) $db->query('SELECT COUNT(*) FROM agent_log WHERE key_id = ' . $keyId)->fetchColumn();
hcheck($rows(4343) === 3, 'one log row per call');
agentLogFinish($db, $a['reservation'], 'hadith_get_items', true, 'done');
agentLogFinish($db, $b['reservation'], 'hadith_get_items', false, 'failed');
hcheck($rows(4343) === 3 && (int) $db->query('SELECT ok FROM agent_log WHERE id = ' . $a['reservation'])->fetchColumn() === 1
    && (string) $db->query('SELECT detail FROM agent_log WHERE id = ' . $b['reservation'])->fetchColumn() === 'failed', 'finishing a call updates its row; it is not counted twice');

// --- Concurrency -------------------------------------------------------------------------------------
$two = ['id' => 501, 'max_concurrent' => 2] + $five;
$a = agentInflightAcquire($db, $two, $now);
$b = agentInflightAcquire($db, $two, $now);
hcheck($a !== null && $b !== null && $a !== $b, 'two slots are given');
hcheck(agentInflightAcquire($db, $two, $now) === null, 'the third is refused');
hcheck(agentInflightAcquire($db, ['id' => 502] + $two, $now) !== null, 'another key is not affected');
agentInflightRelease($db, $a);
hcheck(agentInflightAcquire($db, $two, $now) !== null, 'a released slot is reusable');
hcheck(agentInflightAcquire($db, $two, $now + AGENT_INFLIGHT_STALE + 1) !== null, 'a slot that never finished expires');
$db->exec('DELETE FROM agent_inflight');
for ($i = 0; $i < AGENT_GLOBAL_CONCURRENCY; $i++) $db->prepare('INSERT INTO agent_inflight (token, key_id, started_at) VALUES (?, ?, ?)')->execute(['t' . $i, 600 + $i, $now]);
hcheck(agentInflightAcquire($db, ['id' => 777] + $two, $now) === null, 'the global cap protects the dashboard and other clients');
$db->exec('DELETE FROM agent_inflight');
agentInflightRelease($db, null);

// --- Permissions ---------------------------------------------------------------------------------------
$permissions = file_get_contents(__DIR__ . '/../admin/governance.php');
hcheck(preg_match("/'agent_key_limits'\\s*=>\\s*\\['owner'\\]/", $permissions) === 1, 'only the owner changes limits');

// --- Upgrading a database made before the limits existed --------------------------------------------
$legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$legacy->exec('CREATE TABLE agent_keys (id INTEGER PRIMARY KEY, label TEXT NOT NULL, key_hash TEXT NOT NULL UNIQUE, created_at INTEGER NOT NULL, last_used_at INTEGER, use_count INTEGER NOT NULL DEFAULT 0, revoked_at INTEGER)');
$legacy->exec('CREATE TABLE agent_log (id INTEGER PRIMARY KEY, key_id INTEGER NOT NULL, at INTEGER NOT NULL, tool TEXT NOT NULL, ok INTEGER NOT NULL, detail TEXT NOT NULL DEFAULT \'\')');
$legacy->exec("INSERT INTO agent_keys (id, label, key_hash, created_at, revoked_at) VALUES (1, 'old', '" . hash('sha256', 'a') . "', 1, NULL), (2, 'revoked', '" . hash('sha256', 'b') . "', 1, 5)");
$legacy->exec('INSERT INTO agent_log (key_id, at, tool, ok, detail) VALUES (1, ' . (time() - 60) . ", 'list_sections', 1, ''), (1, " . (time() - 7200) . ", 'old', 1, '')");
agentTables($legacy);
$cols = array_column($legacy->query('PRAGMA table_info(agent_keys)')->fetchAll(), 'name');
hcheck(count(array_intersect(['rate_limit', 'max_concurrent', 'allow_large'], $cols)) === 3, 'the new columns are added to an old database');
hcheck($legacy->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('agent_log_key_at', 'agent_inflight')")->fetchColumn() == 2, 'and the index and the slots table');
$oldRow = $legacy->query('SELECT * FROM agent_keys WHERE id = 1')->fetch();
hcheck(agentKeyLimits($oldRow) === ['rate' => 300, 'concurrent' => 4, 'large' => false, 'scope' => 'draft_write', 'bytes' => 262144], 'existing keys keep 300 per hour, 256 KiB and 4 at once');
hcheck(agentRateStatus($legacy, $oldRow)['used'] === 1 && (int) $legacy->query('SELECT COUNT(*) FROM agent_keys')->fetchColumn() === 2 && (int) $legacy->query('SELECT COUNT(*) FROM agent_log')->fetchColumn() === 2, 'nothing was lost and the old log still counts');
agentLimitsMigrate($legacy);
agentTables($legacy);
hcheck(agentInflightAcquire($legacy, $oldRow) !== null && count(array_keys(array_column($legacy->query('PRAGMA table_info(agent_keys)')->fetchAll(), 'name'), 'rate_limit', true)) === 1, 'running the upgrade again is a no-op');

// --- Several PHP processes at once -----------------------------------------------------------------------
$spawn = static function (array $args) {
    $proc = proc_open([PHP_BINARY, __DIR__ . '/agent_limits_worker.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [$proc, $pipes];
};
$collect = static function (array $jobs): array {
    $out = [];
    foreach ($jobs as [$proc, $pipes]) {
        $stdout = trim((string) stream_get_contents($pipes[1]));
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) throw new RuntimeException('FAILED: a worker process ended with ' . $code . ': ' . $stderr . $stdout);
        $out[] = $stdout;
    }
    return $out;
};
$mp = tempnam(sys_get_temp_dir(), 'agentmp') ?: throw new RuntimeException('tempnam');
register_shutdown_function(static function () use ($mp): void { @unlink($mp); });
$m = new PDO('sqlite:' . $mp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$m->exec('PRAGMA busy_timeout = 10000');
agentTables($m);
$m->prepare('INSERT INTO agent_keys (id, label, key_hash, created_at, rate_limit, max_concurrent, allow_large) VALUES (1, ?, ?, 1, 5, 16, 0)')->execute(['mp', hash('sha256', 'mp')]);
$ins = $m->prepare('INSERT INTO agent_log (key_id, at, tool, ok, detail) VALUES (1, ?, ?, 1, ?)');
for ($i = 0; $i < 3; $i++) $ins->execute([time() - 100 - $i, 'earlier', '']);
$start = microtime(true) + 1.5;
$jobs = [];
for ($i = 0; $i < 16; $i++) $jobs[] = $spawn(['reserve', $mp, '1', (string) $start]);
$results = $collect($jobs);
$granted = count(array_filter($results, static fn (string $r): bool => str_starts_with($r, 'ok')));
hcheck($granted === 2, 'sixteen processes at once, two calls left: exactly two get them (' . $granted . ': ' . implode(' | ', $results) . ')');
hcheck((int) $m->query('SELECT COUNT(*) FROM agent_log WHERE key_id = 1')->fetchColumn() === 5, 'and the log holds exactly the limit, never more');
$reservations = array_map(static fn (string $r): string => explode(' ', $r)[1], array_values(array_filter($results, static fn (string $r): bool => str_starts_with($r, 'ok'))));
hcheck(count(array_unique($reservations)) === 2, 'each of them has its own log row');

// The same upgrade run by many processes at once on an old database.
$old = tempnam(sys_get_temp_dir(), 'agentold') ?: throw new RuntimeException('tempnam');
register_shutdown_function(static function () use ($old): void { @unlink($old); });
$o = new PDO('sqlite:' . $old, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$o->exec('CREATE TABLE agent_keys (id INTEGER PRIMARY KEY, label TEXT NOT NULL, key_hash TEXT NOT NULL UNIQUE, created_at INTEGER NOT NULL, last_used_at INTEGER, use_count INTEGER NOT NULL DEFAULT 0, revoked_at INTEGER)');
$o->exec('CREATE TABLE agent_log (id INTEGER PRIMARY KEY, key_id INTEGER NOT NULL, at INTEGER NOT NULL, tool TEXT NOT NULL, ok INTEGER NOT NULL, detail TEXT NOT NULL DEFAULT \'\')');
$o->exec("INSERT INTO agent_keys (id, label, key_hash, created_at) VALUES (1, 'old', 'h', 1)");
$start = microtime(true) + 1.5;
$jobs = [];
for ($i = 0; $i < 12; $i++) $jobs[] = $spawn(['migrate', $old, (string) $start]);
$results = $collect($jobs);
hcheck(count(array_filter($results, static fn (string $r): bool => $r === 'ok')) === 12, 'twelve processes upgrading one old database together all succeed');
$cols = array_column($o->query('PRAGMA table_info(agent_keys)')->fetchAll(), 'name');
hcheck(count(array_keys($cols, 'rate_limit', true)) === 1 && in_array('max_concurrent', $cols, true) && in_array('allow_large', $cols, true), 'each column exists exactly once');
hcheck((int) $o->query('SELECT COUNT(*) FROM agent_keys')->fetchColumn() === 1, 'and the key is still there');

// --- Real HTTP: serveMcp behind php -S -------------------------------------------------------------
$file = tempnam(sys_get_temp_dir(), 'agentlimits') ?: throw new RuntimeException('tempnam');
$http = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hadithMigrate($http);
agentTables($http);
auditTable($http);
$secret = agentKeyCreate($http, 'http', ['rate' => 60, 'concurrent' => 2, 'large' => false]);
$bigSecret = agentKeyCreate($http, 'http large', ['rate' => 3000, 'concurrent' => 2, 'large' => true]);
$port = random_int(20000, 40000);
$env = getenv();
$env['AGENT_TEST_DB'] = $file;
if (PHP_OS_FAMILY !== 'Windows') $env['PHP_CLI_SERVER_WORKERS'] = '8';
$log = getenv('AGENT_TEST_LOG') ?: (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/agent_limits_router.php'],
    [1 => ['file', $log, 'a'], 2 => ['redirect', 1]], $pipes, null, $env);
register_shutdown_function(static function () use ($proc, $file): void {
    if (is_resource($proc)) {
        $st = proc_get_status($proc);
        if (PHP_OS_FAMILY !== 'Windows' && !empty($st['pid'])) @exec('pkill -P ' . (int) $st['pid'] . ' 2>/dev/null');
        proc_terminate($proc);
        proc_close($proc);
    }
    @unlink($file);
});
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $e, $m, 0.2);
    if ($c) { fclose($c); break; }
    usleep(100000);
}
$post = static function (string $secret, string $body, array $headers = []) use ($port): array {
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", ['Content-Type: application/json'] + $headers), 'content' => $body, 'ignore_errors' => true, 'timeout' => 20]]);
    $out = @file_get_contents("http://127.0.0.1:$port/mcp/$secret", false, $ctx);
    $status = 0;
    $h = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $mm)) $status = (int) $mm[1];
        elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $h[strtolower(trim($k))] = trim($v); }
    }
    return ['status' => $status, 'headers' => $h, 'json' => json_decode((string) $out, true), 'raw' => (string) $out];
};
$rpc = static fn (string $method, array $params = [], int $id = 1): string => json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);

$r = $post($secret, $rpc('initialize', ['protocolVersion' => '2025-03-26', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]));
hcheck($r['status'] === 200 && ($r['headers']['x-ratelimit-limit'] ?? '') === '60' && ($r['headers']['x-ratelimit-remaining'] ?? '') === '60', 'every answer tells the limit and what is left: ' . $r['status'] . ' ' . $r['raw'] . json_encode($r['headers']));
$r = $post($secret, $rpc('tools/call', ['name' => 'hadith_get_coverage', 'arguments' => new stdClass()], 2));
hcheck($r['status'] === 200 && isset($r['json']['result']), 'a tool call works: ' . $r['raw']);
$r = $post($secret, $rpc('tools/call', ['name' => 'hadith_get_items', 'arguments' => ['ids' => ['mh:none']]], 3));
hcheck($r['status'] === 200 && str_contains($r['raw'], 'missing'), 'hadith_get_items is reachable through the connector: ' . $r['raw']);
$tools = $post($secret, $rpc('tools/list', [], 4));
hcheck(in_array('hadith_get_items', array_column($tools['json']['result']['tools'] ?? [], 'name'), true), 'tools/list offers hadith_get_items');

// Size: over 256 KiB is refused whole for a normal key (413), never truncated into something else.
$pad = str_repeat('a', 300000);
$big = json_encode(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'hadith_get_coverage', 'arguments' => new stdClass(), 'pad' => $pad]]);
$r = $post($secret, $big);
hcheck($r['status'] === 413 && ($r['json']['error']['code'] ?? 0) === -32001 && ($r['json']['error']['data']['maxBytes'] ?? 0) === 262144, '300 KB refused with 413 and the limit: ' . substr($r['raw'], 0, 200));
// A key the owner allowed accepts up to 4 MiB (+ envelope), and refuses more, again whole.
$pad4 = str_repeat('a', 4 * 1048576 - 2000);
$ok = json_encode(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'hadith_get_coverage', 'arguments' => new stdClass(), 'pad' => $pad4]]);
$r = $post($bigSecret, $ok);
hcheck($r['status'] === 200 && isset($r['json']['result']), 'a 4 MiB request is accepted for an allowed key: ' . $r['status'] . ' ' . substr($r['raw'], 0, 200));
$tooBig = json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'hadith_get_coverage', 'arguments' => new stdClass(), 'pad' => str_repeat('a', 4 * 1048576 + 70000)]]);
$r = $post($bigSecret, $tooBig);
hcheck($r['status'] === 413 && ($r['json']['error']['data']['maxBytes'] ?? 0) === 4194304 + 65536, 'more than 4 MiB is refused even for an allowed key');
// Exactly one byte over the limit is refused too (no silent cut at the boundary).
$boundary = $rpc('tools/call', ['name' => 'hadith_get_coverage', 'arguments' => new stdClass(), 'pad' => '']);
$fill = 262144 + 1 - strlen($boundary);
$edge = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'hadith_get_coverage', 'arguments' => new stdClass(), 'pad' => str_repeat('a', $fill)]]);
hcheck(strlen($edge) === 262145 && $post($secret, $edge)['status'] === 413, 'one byte over the limit is refused');

// Concurrency: with every slot busy, the next request gets 429 + Retry-After, and releasing a slot lets it through.
$http->prepare('INSERT INTO agent_inflight (token, key_id, started_at) VALUES (?, ?, ?)')->execute(['s1', 1, time()]);
$http->prepare('INSERT INTO agent_inflight (token, key_id, started_at) VALUES (?, ?, ?)')->execute(['s2', 1, time()]);
$r = $post($secret, $rpc('tools/list', [], 8));
hcheck($r['status'] === 429 && ($r['headers']['retry-after'] ?? '') === '1' && ($r['json']['error']['code'] ?? 0) === -32002, 'too many simultaneous requests: 429 with Retry-After: ' . $r['raw']);
$http->exec('DELETE FROM agent_inflight');
$r = $post($secret, $rpc('tools/list', [], 9));
hcheck($r['status'] === 200, 'and it is accepted once a slot is free');
hcheck((int) $http->query('SELECT COUNT(*) FROM agent_inflight')->fetchColumn() === 0, 'slots are released when the request ends');

// Rate limit: 429 with Retry-After and the numbers, only for tool calls; the key keeps working after the limit is raised.
$keyRow = agentKeyVerify($http, $secret);
$insert = $http->prepare('INSERT INTO agent_log (key_id, at, tool, ok, detail) VALUES (?, ?, ?, 1, ?)');
$have = (int) $http->query('SELECT COUNT(*) FROM agent_log WHERE key_id = ' . (int) $keyRow['id'] . ' AND at > ' . (time() - 3600))->fetchColumn();
$oldest = time() - 3000;
for ($i = $have; $i < 60; $i++) $insert->execute([$keyRow['id'], $oldest + $i, 'hadith_get_coverage', '']);
$r = $post($secret, $rpc('tools/call', ['name' => 'hadith_get_coverage', 'arguments' => new stdClass()], 10));
$retry = (int) ($r['headers']['retry-after'] ?? 0);
hcheck($r['status'] === 429 && str_contains($r['raw'], 'RATE_LIMITED') && $retry > 0 && $retry <= 3600, 'over the limit: 429, RATE_LIMITED, Retry-After ' . $retry . ': ' . $r['raw']);
hcheck(($r['headers']['x-ratelimit-remaining'] ?? '') === '0' && ($r['json']['error']['data']['limit'] ?? 0) === 60 && ($r['json']['error']['data']['retryAfterSeconds'] ?? 0) === $retry, 'the 429 carries the numbers');
hcheck(abs(((int) ($r['headers']['x-ratelimit-reset'] ?? 0)) - (time() + $retry)) <= 2, 'the reset time matches Retry-After');
hcheck($post($secret, $rpc('tools/list', [], 11))['status'] === 200, 'listing tools is not counted against the limit');
agentLimitsSave($http, (int) $keyRow['id'], ['rate' => '3000', 'concurrent' => '2', 'large' => false]);
$r = $post($secret, $rpc('tools/call', ['name' => 'hadith_get_coverage', 'arguments' => new stdClass()], 12));
hcheck($r['status'] === 200 && ($r['headers']['x-ratelimit-limit'] ?? '') === '3000', 'raising the limit in the dashboard takes effect at once');
// The remaining count includes the call being served; a call is one log row, finished in place.
$hdr = agentKeyCreate($http, 'hdr', ['rate' => 60, 'concurrent' => 4, 'large' => false]);
$hdrKey = agentKeyVerify($http, $hdr);
$r = $post($hdr, $rpc('tools/call', ['name' => 'hadith_get_coverage', 'arguments' => new stdClass()], 20));
hcheck($r['status'] === 200 && ($r['headers']['x-ratelimit-remaining'] ?? '') === '59', 'the first call leaves 59, not 60: ' . json_encode($r['headers']));
$r = $post($hdr, $rpc('tools/call', ['name' => 'hadith_get_coverage', 'arguments' => new stdClass()], 21));
hcheck(($r['headers']['x-ratelimit-remaining'] ?? '') === '58', 'the second leaves 58');
$rows = $http->query('SELECT tool, ok, detail FROM agent_log WHERE key_id = ' . (int) $hdrKey['id'])->fetchAll();
hcheck(count($rows) === 2 && $rows[0]['tool'] === 'hadith_get_coverage' && (int) $rows[0]['ok'] === 1 && $rows[0]['detail'] !== 'pending', 'two calls are two finished log rows');
hcheck(agentRateStatus($http, $hdrKey)['used'] === 2, 'and the dashboard counts two');

// Real concurrent requests (the server runs 8 worker processes): exactly the remaining allowance is granted, never more.
$race = agentKeyCreate($http, 'race', ['rate' => 60, 'concurrent' => 16, 'large' => false]);
$raceKey = agentKeyVerify($http, $race);
$fill = $http->prepare('INSERT INTO agent_log (key_id, at, tool, ok, detail) VALUES (?, ?, ?, 1, ?)');
for ($i = 0; $i < 52; $i++) $fill->execute([$raceKey['id'], time() - 600 + $i, 'hadith_get_coverage', '']);
$start = microtime(true) + 1.5;
$jobs = [];
for ($i = 0; $i < 16; $i++) $jobs[] = $spawn(['http', (string) $port, $race, (string) $start]);
$answers = $collect($jobs);
$ok = array_filter($answers, static fn (string $a): bool => str_starts_with($a, '200'));
$limited = array_filter($answers, static fn (string $a): bool => str_starts_with($a, '429 ') && (int) substr($a, 4) > 0);
hcheck(count($ok) === 8 && count($limited) === 8, 'sixteen simultaneous calls, eight left: eight answered, eight told 429 with Retry-After (' . implode(' | ', $answers) . ')');
hcheck((int) $http->query('SELECT COUNT(*) FROM agent_log WHERE key_id = ' . (int) $raceKey['id'])->fetchColumn() === 60, 'and the key used exactly its 60');
hcheck((int) $http->query('SELECT COUNT(*) FROM agent_inflight')->fetchColumn() === 0, 'no slot is left behind');

// hadith_get_items: maxBytes bounds the real response on the wire (both copies of the data and the envelope).
hadithSave($http, 'source', hsource(), 0, 'user:1');
hadithSave($http, 'hadith', hhadith('mh:wire-long', ['entries' => [['bookId' => 'b', 'chapterId' => 'c', 'number' => '1', 'order' => 1, 'edition' => '']], 'explanation' => ['ar' => str_repeat('شرح طويل ', 12000), 'en' => '']]), 0, 'user:1');
hadithSave($http, 'hadith', hhadith('mh:wire-small', ['entries' => [['bookId' => 'b', 'chapterId' => 'c', 'number' => '2', 'order' => 2, 'edition' => '']]]), 0, 'user:1');
foreach ([65536, 20000, 262144, 1048576] as $cap) {
    $r = $post($bigSecret, $rpc('tools/call', ['name' => 'hadith_get_items', 'arguments' => ['ids' => ['mh:wire-long', 'mh:wire-small'], 'maxBytes' => $cap]], 30));
    $data = $r['json']['result']['structuredContent'] ?? null;
    hcheck($r['status'] === 200 && is_array($data) && strlen($r['raw']) <= $cap, 'the whole response (' . strlen($r['raw']) . ' bytes) is within maxBytes ' . $cap);
    $returned = array_column($data['items'], 'id');
    $large = array_column($data['tooLarge'], 'id');
    hcheck(in_array('mh:wire-small', $returned, true) && ($cap >= 1048576 ? in_array('mh:wire-long', $returned, true) : $large === ['mh:wire-long']), 'the large record is returned only when it fits, otherwise reported: ' . $cap);
}

// Edge cases of hadith_get_items over HTTP: long ids that do not exist, a long JSON-RPC id, small caps. Whatever happens, the whole
// response is within maxBytes and no requested id is lost silently.
$manyMissing = array_map(static fn (int $i): string => 'mh:' . str_pad((string) $i, 64, 'z', STR_PAD_LEFT), range(1, 50));
$rpcId = static fn (mixed $id, string $method, array $params): string => json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
$call50 = static fn (array $ids, int $cap, mixed $id = 40): array => $post($bigSecret, $rpcId($id, 'tools/call', ['name' => 'hadith_get_items', 'arguments' => ['ids' => $ids, 'maxBytes' => $cap]]));
$r = $call50($manyMissing, 4096);
hcheck($r['status'] === 200 && ($r['json']['result']['isError'] ?? false) === true && strlen($r['raw']) <= 4096
    && str_contains($r['json']['result']['content'][0]['text'] ?? '', 'maxBytes 4096 is too small') && str_contains($r['json']['result']['content'][0]['text'] ?? '', '50 missing'), '50 long unknown ids with maxBytes 4096: a small clear error, within the cap (' . strlen($r['raw']) . ' bytes)');
$r = $call50($manyMissing, 65536);
hcheck(($r['json']['result']['isError'] ?? true) === false && ($r['json']['result']['structuredContent']['missing'] ?? []) === $manyMissing && strlen($r['raw']) <= 65536, 'the same ids with room are all reported');
$longId = str_repeat('i', 126);   // 128 bytes once encoded: the longest id accepted
$ids = array_merge(['mh:wire-long', 'mh:wire-small'], array_slice($manyMissing, 0, 40));
foreach ([4096, 5000, 8000, 12000, 20000, 33000, 65536, 262144, 1048576] as $cap) {
    foreach ([40, $longId] as $reqId) {
        $r = $call50($ids, $cap, $reqId);
        hcheck($r['status'] === 200 && strlen($r['raw']) <= $cap, 'cap ' . $cap . ', id of ' . strlen((string) $reqId) . ': ' . strlen($r['raw']) . ' bytes');
        hcheck(($r['json']['id'] ?? null) === $reqId, 'the id is echoed unchanged');
        $d = $r['json']['result']['structuredContent'] ?? null;
        if (($r['json']['result']['isError'] ?? false) === true) {
            hcheck(str_contains($r['json']['result']['content'][0]['text'], 'maxBytes'), 'an error at ' . $cap . ' says what to change');
            continue;
        }
        $seenIds = array_merge(array_column($d['items'], 'id'), $d['missing'], $d['notReturned'], array_column($d['tooLarge'], 'id'));
        sort($seenIds);
        $want = $ids;
        sort($want);
        hcheck($seenIds === $want, 'cap ' . $cap . ': every requested id is accounted for exactly once');
    }
}
// A request id that could not be echoed within the budget is refused up front, and nothing is spent on it.
$spentBefore = (int) $http->query('SELECT COUNT(*) FROM agent_log')->fetchColumn();
foreach ([str_repeat('i', 127), [1], 1.5, true] as $badId) {
    $r = $post($bigSecret, $rpcId($badId, 'tools/call', ['name' => 'hadith_get_coverage', 'arguments' => new stdClass()]));
    hcheck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32600 && ($r['json']['error']['data']['maxIdBytes'] ?? 0) === 128, 'an unacceptable request id is refused: ' . substr($r['raw'], 0, 120));
}
hcheck((int) $http->query('SELECT COUNT(*) FROM agent_log')->fetchColumn() === $spentBefore, 'and it costs no call from the allowance');
$r = $post($bigSecret, $rpcId(9007199254740991, 'tools/call', ['name' => 'hadith_get_coverage', 'arguments' => new stdClass()]));
hcheck($r['status'] === 200 && ($r['json']['id'] ?? null) === 9007199254740991, 'a large integer id is fine');

// Wrong address: still a plain 404.
hcheck($post(str_repeat('0', 64), $rpc('tools/list'))['status'] === 404, 'an unknown key is not found');

echo "Agent limits checks passed\n";
