<?php
declare(strict_types=1);

/*
 * Recovery for everything DERIVED from the hadith records: the published index behind the online feeds and the package membership tables. They
 * can always be dropped and rebuilt; this does both, idempotently (run it as often as you like; a half-finished run is finished by the next).
 * It never changes a hadith, a revision, a review, a source or a package file.
 *
 * Usage:   php hosting/tools/hadith-rebuild-derived.php <library.sqlite3>
 * Take a verified backup first (hosting/tools/library-backup.php). See docs/hadith/PRODUCTION_CHECKLIST.md.
 */
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
    if (!defined('ROOT')) define('ROOT', dirname(__DIR__) . '/admin');
    require_once __DIR__ . '/../admin/hadith-package.php';
    if ($argc !== 2 || !is_file($argv[1])) {
        fwrite(STDERR, "Usage: php hadith-rebuild-derived.php <library.sqlite3>\n");
        exit(2);
    }
    $db = new PDO('sqlite:' . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 30000');
    try {
        if (getenv('MADAR_M1') === '1') {
            require_once __DIR__ . '/../admin/m1.php';
            m1CliWriter($db, 'hadith.rebuild');
        }
        $result = hadithRebuildDerived($db);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Rebuild failed (nothing in the records was changed): ' . $error->getMessage() . "\n");
        exit(1);
    }
    echo json_encode($result) . "\n";
    exit(0);
}
