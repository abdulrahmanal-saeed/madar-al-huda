<?php
declare(strict_types=1);
require __DIR__ . '/../admin/tafsir-journey-import.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$usage = "Usage:\n  php hosting/tools/tafsir-journey-storage.php migrate <existing-private-sqlite-file>\n"
    . "  php hosting/tools/tafsir-journey-storage.php rollback <existing-private-sqlite-file> <manifest-sha256> --confirm\n";
$operation = $argv[1] ?? '';
$file = isset($argv[2]) && is_file($argv[2]) ? realpath($argv[2]) : false;
if ($file === false || !is_writable($file) || !in_array($operation, ['migrate', 'rollback'], true)) {
    fwrite(STDERR, $usage);
    exit(2);
}
if (($operation === 'migrate' && $argc !== 3)
    || ($operation === 'rollback' && ($argc !== 5 || $argv[4] !== '--confirm'
        || preg_match('/^[a-f0-9]{64}$/D', $argv[3]) !== 1))) {
    fwrite(STDERR, $usage);
    exit(2);
}
try {
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA foreign_keys = ON');
    if (getenv('MADAR_M1') === '1') {
        require_once __DIR__ . '/../admin/m1.php';
        m1CliWriter($db, 'qtj.' . $operation);
    }
    if ($operation === 'migrate') {
        qtjMigrate($db);
        echo "Journey draft storage is ready.\n";
    } else {
        $restored = qtjRollbackImport($db, $argv[3], 'local-cli');
        echo "Restored $restored Journey draft heads. Import history was retained.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
