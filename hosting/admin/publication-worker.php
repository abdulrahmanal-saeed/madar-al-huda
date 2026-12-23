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
    echo json_encode(['ok' => $run['failed'] === 0] + $run) . "\n";
    exit($run['failed'] === 0 ? 0 : 1);
} catch (Throwable $failure) {
    fwrite(STDERR, 'Madar publication worker: ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine() . "\n");
    exit(1);
}
