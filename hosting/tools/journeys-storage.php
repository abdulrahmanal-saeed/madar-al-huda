<?php
declare(strict_types=1);
require __DIR__ . '/../admin/journeys-model.php';

/*
 * Prepare or undo the journeys tables in a private SQLite file. Run it on a
 * copy first. The migration only adds tables. Rollback drops only those
 * tables, and refuses to drop drafts or decisions until they are exported
 * to a new file.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$usage = "Usage:\n  php hosting/tools/journeys-storage.php status <existing-private-sqlite-file>\n"
    . "  php hosting/tools/journeys-storage.php migrate <existing-private-sqlite-file>\n"
    . "  php hosting/tools/journeys-storage.php rollback <existing-private-sqlite-file> --confirm [--export=<new-json-file>]\n";
$operation = $argv[1] ?? '';
$file = isset($argv[2]) && is_file($argv[2]) ? realpath($argv[2]) : false;
$options = array_slice($argv, 3);
$export = null;
foreach ($options as $option) {
    if (str_starts_with($option, '--export=')) {
        $export = substr($option, 9);
    }
}
$valid = match ($operation) {
    'status', 'migrate' => $options === [],
    'rollback' => in_array('--confirm', $options, true)
        && count($options) === ($export === null ? 1 : 2)
        && ($export === null || ($export !== '' && !file_exists($export))),
    default => false,
};
if ($file === false || !is_writable($file) || !$valid) {
    fwrite(STDERR, $usage);
    exit(2);
}
try {
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA foreign_keys = ON');
    if ($operation !== 'status' && getenv('MADAR_M1') === '1') {
        require_once __DIR__ . '/../admin/m1.php';
        m1CliWriter($db, 'journeys.' . $operation);
    }
    if ($operation === 'status') {
        echo catalogJson(jrnTableCounts($db)) . PHP_EOL;
    } elseif ($operation === 'migrate') {
        jrnMigrate($db, 'local-cli');
        echo "Journey tables are ready.\n";
    } else {
        if ($export !== null) {
            $json = catalogJson(jrnExport($db));
            if (file_put_contents($export, $json, LOCK_EX) !== strlen($json)) {
                throw new RuntimeException('Could not write the export.');
            }
            chmod($export, 0600);
        }
        $dropped = jrnRollbackSchema($db, $export !== null);
        echo 'Dropped ' . count($dropped) . " journey tables. Tafsir Journey tables were not touched.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
