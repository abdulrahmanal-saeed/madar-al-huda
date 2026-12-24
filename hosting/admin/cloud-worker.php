<?php
declare(strict_types=1);
// CLI only: no URL token or public job trigger.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$_SERVER['HTTP_HOST'] = 'quran.abdulrahmanalsaeed.com';
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
require __DIR__ . '/storage.php';
require __DIR__ . '/cloud-admin.php';
require __DIR__ . '/backup-retention.php';
$max = isset($argv[1]) ? max(1,min(50,(int)$argv[1])) : 1;
$maxSeconds = isset($argv[2]) ? max(10,min(300,(int)$argv[2])) : 50;
$schedule = in_array('--schedule',$argv,true);
$migrate = in_array('--migrate',$argv,true);
$started = time();
$done = [];
try {
    if (!is_file(storage().'/library.sqlite3')) throw new RuntimeException('Production database missing');
    $db = database();
    if (m1Enabled()) m1Log($db, 0, 'cloud.worker', '');
    require_once __DIR__ . '/ops-worker.php';
    opsWorkerStart($db, 'cloud');
    if ($migrate) cloudWithWorkerLock(fn()=>cloudScanExistingBackups($db,'cron',50));
    while (time()-$started < $maxSeconds && count($done)<$max) {
        $batch = cloudWorkerTick($db,1,$schedule);
        if (!$batch) break;
        array_push($done,...$batch);
    }
    opsWorkerEnd($db, 'cloud', array_filter($done, static fn (array $j): bool => ($j['status'] ?? '') !== 'done') === []);
    $kept = backupRetention($db);
    echo json_encode(['ok'=>true,'done'=>$done,'count'=>count($done),'backups'=>$kept],JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
} catch (InvalidArgumentException $e) {
    if (isset($db) && function_exists('opsWorkerEnd')) opsWorkerEnd($db, 'cloud', false);
    echo json_encode(['ok'=>false,'message'=>cloudSafeErrorLabel($e->getMessage())],JSON_UNESCAPED_UNICODE)."\n";
    exit(2);
} catch (Throwable $e) {
    if (isset($db) && function_exists('opsWorkerEnd')) opsWorkerEnd($db, 'cloud', false);
    fwrite(STDERR,cloudFailureText($e)."\n");
    exit(1);
}
