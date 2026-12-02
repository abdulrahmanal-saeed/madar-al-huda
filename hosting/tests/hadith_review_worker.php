<?php
declare(strict_types=1);
// One process of the multi-process checks in hadith_review_test.php. Waits for a shared start time so the processes really overlap.
//   migrate <db> <startAt>                       runs the review schema upgrade
//   commit <db> <secret> <payloadFile> <startAt> previews, then commits, the same batch (as an MCP key would)
require __DIR__ . '/../admin/hadith-review.php';
[, $mode, $path, $a, $b, $c] = $argv + [null, '', '', '', '', ''];
$db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA busy_timeout = 20000');
$wait = static function (string $at): void { while (microtime(true) < (float) $at) usleep(500); };
if ($mode === 'migrate') {
    $wait($a);
    hadithReviewMigrate($db);
    echo "ok\n";
    exit(0);
}
if ($mode === 'commit') {
    $payload = json_decode((string) file_get_contents($b), true);
    $wait($c);
    $ctx = ['actor' => 'mcp-key:7', 'channel' => 'mcp', 'secret' => $a];
    try {
        $preview = hadithReviewRun($db, $payload, $ctx);
        $done = hadithReviewRun($db, $payload, $ctx + ['ownerConfirmed' => true], $preview['confirmation']);
        echo 'saved ' . json_encode($done['summary']) . "\n";
    } catch (InvalidArgumentException $error) {
        echo 'refused ' . $error->getMessage() . "\n";
    }
    exit(0);
}
fwrite(STDERR, "unknown mode\n");
exit(2);
