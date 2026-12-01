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
hcheck(agentKeyLimits($oldKey) === ['rate' => 300, 'concurrent' => 4, 'large' => false, 'bytes' => 262144], 'a key made without limits keeps the old behaviour');
$raw = agentKeyCreate($db, 'content', ['rate' => 3000, 'concurrent' => 6, 'large' => true]);
$key = agentKeyVerify($db, $raw);
hcheck(agentKeyLimits($key) === ['rate' => 3000, 'concurrent' => 6, 'large' => true, 'bytes' => 4194304 + 65536], 'a key made with limits gets them');
hreject(fn () => agentKeyCreate($db, 'bad', ['rate' => 5, 'concurrent' => 4, 'large' => false]), 'بين');
hcheck((int) $db->query("SELECT COUNT(*) FROM agent_keys WHERE label = 'bad'")->fetchColumn() === 0, 'a refused key is not left behind');

// --- Editing limits (validated, not clamped) ------------------------------------------------------
agentLimitsSave($db, (int) $key['id'], ['rate' => '1200', 'concurrent' => '3', 'large' => false]);
$key = agentKeyVerify($db, $raw);
hcheck(agentKeyLimits($key) === ['rate' => 1200, 'concurrent' => 3, 'large' => false, 'bytes' => 262144], 'limits are editable per key without code changes');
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

// --- Real HTTP: serveMcp behind php -S -------------------------------------------------------------
$file = tempnam(sys_get_temp_dir(), 'agentlimits') ?: throw new RuntimeException('tempnam');
$http = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
hadithMigrate($http);
agentTables($http);
auditTable($http);
$secret = agentKeyCreate($http, 'http', ['rate' => 60, 'concurrent' => 2, 'large' => false]);
$bigSecret = agentKeyCreate($http, 'http large', ['rate' => 3000, 'concurrent' => 2, 'large' => true]);
$port = random_int(20000, 40000);
$cmd = sprintf('AGENT_TEST_DB=%s %s -S 127.0.0.1:%d %s', escapeshellarg($file), escapeshellarg(PHP_BINARY), $port, escapeshellarg(__DIR__ . '/agent_limits_router.php'));
$proc = proc_open($cmd . ' >/dev/null 2>&1', [], $pipes);
register_shutdown_function(static function () use ($proc, $file): void {
    if (is_resource($proc)) { $st = proc_get_status($proc); proc_terminate($proc); if (!empty($st['pid'])) { @exec('pkill -P ' . (int) $st['pid'] . ' 2>/dev/null'); } }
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
// Wrong address: still a plain 404.
hcheck($post(str_repeat('0', 64), $rpc('tools/list'))['status'] === 404, 'an unknown key is not found');

echo "Agent limits checks passed\n";
