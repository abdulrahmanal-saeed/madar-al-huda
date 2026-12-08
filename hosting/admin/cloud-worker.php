<?php
declare(strict_types=1);

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'quran.abdulrahmanalsaeed.com';
$_SERVER['DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__);

require __DIR__ . '/storage.php';
require __DIR__ . '/cloud-backup.php';

if (PHP_SAPI !== 'cli') {
    // Optional token-protected web trigger for cron systems that can only call URLs.
    $cfg = cloudConfig();
    $token = (string) ($cfg['worker_token'] ?? '');
    $given = (string) ($_GET['token'] ?? '');
    if ($token === '' || !hash_equals($token, $given)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "forbidden\n";
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
}

$lockPath = storage() . '/cloud/worker.lock';
$lock = @fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "locked\n";
    exit(0);
}

$max = isset($argv[1]) ? max(1, (int) $argv[1]) : 1;
$maxSeconds = isset($argv[2]) ? max(10, (int) $argv[2]) : 50;
$started = time();
$done = [];
try {
    $db = database();
    cloudEnsureTables($db);
    while ((time() - $started) < $maxSeconds) {
        $batch = cloudWorkerTick($db, 1);
        if (empty($batch)) break;
        foreach ($batch as $r) $done[] = $r;
        if (count($done) >= $max) break;
    }
    echo json_encode(['ok' => true, 'done' => $done, 'count' => count($done)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'done' => $done], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
