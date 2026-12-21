<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/admin/academy-storage.php';

/*
 * Creates the Academy tables in an existing admin database copy.
 * Preview (default) changes nothing and prints a confirmation hash.
 * php hosting/academy-migrate.php --db=/private/copy.sqlite
 * php hosting/academy-migrate.php --db=... --apply=HASH --backup=/private/new-backup.sqlite
 */
try {
    umask(0077);
    $options = getopt('', ['db:', 'apply:', 'backup:']);
    $database = is_string($options['db'] ?? null) ? realpath($options['db']) : false;
    if ($database === false || !is_file($database)) {
        throw new InvalidArgumentException('Usage: php hosting/academy-migrate.php --db=/private/copy.sqlite [--apply=PREVIEW_HASH --backup=/private/new-backup.sqlite]');
    }
    $db = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout=10000');
    $tables = array_column($db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(), 'name');
    $done = in_array('academy_migrations', $tables, true)
        && (bool) $db->query('SELECT 1 FROM academy_migrations WHERE version = ' . ACADEMY_SCHEMA_VERSION)->fetchColumn();
    $report = ['database' => basename($database), 'state' => $done ? 'already migrated' : 'will create the academy_* tables', 'existingTables' => count($tables)];
    $report['confirmation'] = hash('sha256', json_encode($report, JSON_THROW_ON_ERROR));
    $apply = $options['apply'] ?? null;
    if ($apply === null) {
        $report['mode'] = 'preview';
    } else {
        if (!is_string($apply) || !hash_equals($report['confirmation'], $apply)) throw new InvalidArgumentException('The confirmation does not match this database; run a new preview');
        $backup = $options['backup'] ?? null;
        if (!is_string($backup) || realpath(dirname($backup)) === false || file_exists($backup) || is_link($backup)) {
            throw new InvalidArgumentException('Supply a new backup filename inside an existing private directory');
        }
        $db->exec('VACUUM INTO ' . $db->quote($backup));
        $copy = new PDO('sqlite:' . $backup);
        if ($copy->query('PRAGMA quick_check')->fetchColumn() !== 'ok') throw new RuntimeException('Backup integrity check failed');
        if (getenv('MADAR_M1') === '1') {
            require_once __DIR__ . '/admin/m1.php';
            m1CliWriter($db, 'academy.migrate');
        }
        academyMigrate($db);
        $report['mode'] = 'applied';
        $report['backup'] = basename($backup);
    }
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
