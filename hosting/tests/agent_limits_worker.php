<?php
declare(strict_types=1);
// One process of the multi-process checks in agent_limits_test.php. Waits for a shared start time so the processes really overlap.
//   reserve <db> <keyId> <startAt>      takes one call from the key's hourly allowance; prints "ok <reservationId>" or "refused"
//   migrate <db> <startAt>              runs the connector schema upgrade; prints "ok"
//   http <port> <secret> <startAt>      POSTs one tools/call to the running connector; prints the HTTP status
require __DIR__ . '/../admin/agent-limits.php';
[, $mode, $first, $second, $third] = $argv + [null, '', '', '', ''];
$wait = static function (string $at): void { while (microtime(true) < (float) $at) usleep(500); };
if ($mode === 'http') {
    $wait($third);
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'ignore_errors' => true, 'timeout' => 30,
        'content' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'hadith_get_coverage', 'arguments' => new stdClass()]])]]);
    @file_get_contents("http://127.0.0.1:$first/mcp/$second", false, $ctx);
    preg_match('#^HTTP/\S+ (\d+)#', (string) ($http_response_header[0] ?? ''), $m);
    $retry = '';
    foreach ($http_response_header ?? [] as $line) if (stripos($line, 'Retry-After:') === 0) $retry = trim(substr($line, 12));
    echo ($m[1] ?? '0') . ' ' . $retry . "\n";
    exit(0);
}
$db = new PDO('sqlite:' . $first, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA busy_timeout = 10000');
if ($mode === 'migrate') {
    $wait($second);
    agentLimitsMigrate($db);
    echo "ok\n";
    exit(0);
}
if ($mode === 'reserve') {
    $q = $db->prepare('SELECT * FROM agent_keys WHERE id = ?');
    $q->execute([(int) $second]);
    $key = $q->fetch();
    $q->closeCursor();   // an unfinished read would keep its lock and make the processes wait for each other forever
    $wait($third);
    $r = agentRateReserve($db, $key, 'hadith_get_items');
    echo $r['reservation'] === null ? "refused\n" : 'ok ' . $r['reservation'] . ' ' . $r['remaining'] . "\n";
    exit(0);
}
fwrite(STDERR, "unknown mode\n");
exit(2);
