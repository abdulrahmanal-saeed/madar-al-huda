<?php
declare(strict_types=1);
// M5-04: runs what the owner scheduled (cron, every 5 minutes). CLI only: no address on the site can start it.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$_SERVER['HTTP_HOST'] = 'quran.abdulrahmanalsaeed.com';
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
foreach (['hadith-package', 'hadith-agent', 'content', 'sections', 'library-media', 'storage', 'account', 'governance', 'manage', 'publication-jobs', 'm3'] as $file) require_once __DIR__ . "/$file.php";
try {
    if (!is_file(storage() . '/library.sqlite3')) throw new RuntimeException('Production database missing');
    $db = database();
    if (m1Enabled()) m1Log($db, 0, 'publication.worker');
    $run = publicationTick($db);
    // M6-06: the notifications whose time has come. A failure here is written in their own record and does not hide the publication's result.
    require_once __DIR__ . '/news-campaigns.php';
    $news = notifyTick($db);
    $run['notifications'] = $news['sent'];
    $run['failed'] += $news['failed'];
    // M6-07: what is past its time. Does nothing until the owner approved the policy and turned it on (support.php).
    require_once __DIR__ . '/reports.php';
    if (supportEnabled()) { supportTables($db); $kept = supportRetention($db); $run['expired'] = $kept['private'] + $kept['text']; }
    // Backup copies past their 90 days. Its own faults are logged and do not make the publication's result a failure.
    require_once __DIR__ . '/cloud-admin.php';
    require_once __DIR__ . '/backup-retention.php';
    $run['backups'] = backupRetention($db);
    echo json_encode(['ok' => $run['failed'] === 0] + $run) . "\n";
    exit($run['failed'] === 0 ? 0 : 1);
} catch (Throwable $failure) {
    fwrite(STDERR, 'Madar publication worker: ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine() . "\n");
    exit(1);
}
