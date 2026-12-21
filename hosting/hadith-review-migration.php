<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/admin/hadith-review-migration.php';

try {
    umask(0077);
    $options = getopt('', ['db:', 'apply:', 'backup:']);
    $database = is_string($options['db'] ?? null) ? realpath($options['db']) : false;
    if ($database === false || !is_file($database)) {
        throw new InvalidArgumentException('Usage: php hosting/hadith-review-migration.php --db=/private/copy.sqlite [--apply=PREVIEW_HASH --backup=/private/new-backup.sqlite]');
    }
    $confirmation = $options['apply'] ?? null;
    if ($confirmation !== null && (!is_string($confirmation) || preg_match('/^[a-f0-9]{64}$/D', $confirmation) !== 1)) {
        throw new InvalidArgumentException('Invalid dry run confirmation');
    }
    $db = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=10000');
    if (!hadithReviewTablesReady($db)) throw new InvalidArgumentException('The input must be an existing Hadith Encyclopedia database');
    if ($confirmation !== null) {
        $backup = $options['backup'] ?? null;
        if (!is_string($backup) || realpath(dirname($backup)) === false || file_exists($backup) || is_link($backup)) {
            throw new InvalidArgumentException('Supply a new backup filename inside an existing private directory');
        }
        $db->exec('VACUUM INTO ' . $db->quote($backup));
        $copy = new PDO('sqlite:' . $backup);
        if ($copy->query('PRAGMA quick_check')->fetchColumn() !== 'ok') throw new RuntimeException('Backup integrity check failed');
    } else {
        // Dry runs use a read transaction with no file writes.
        $db->exec('PRAGMA query_only=ON');
    }
    if ($confirmation === null) {
        $db->beginTransaction();
        $report = hadithMigrationPlan($db);
        $db->rollBack();
        $report['confirmation'] = hadithHash($report);
    } else {
        if (getenv('MADAR_M1') === '1') {
            require_once __DIR__ . '/admin/m1.php';
            m1CliWriter($db, 'hadith.migrate');
        }
        $report = hadithMigrationRun($db, $confirmation);
    }
    unset($report['drafts']);
    echo hadithJson($report, true) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
