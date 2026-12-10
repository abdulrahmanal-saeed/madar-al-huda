<?php
declare(strict_types=1);
require __DIR__ . '/../admin/tafsir-journey-import.php';
if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Usage: php hosting/tools/tafsir-journey-preview.php <private-package-directory>\n");
    exit(2);
}
try {
    $bytes = 0;
    $payload = [];
    foreach (['manifest.json', 'drafts.json', 'source-audit.json'] as $name) {
        $path = rtrim($argv[1], '/\\') . DIRECTORY_SEPARATOR . $name;
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > QTJ_IMPORT_MAX_BYTES - $bytes) {
            throw new InvalidArgumentException("Missing or oversized Journey file: $name");
        }
        $bytes += $size;
        $json = file_get_contents($path);
        if ($json === false) {
            throw new InvalidArgumentException("Cannot read Journey file: $name");
        }
        $payload[] = $json;
    }
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $preview = qtjPreviewImport($db, qtjReadImport(...$payload), -1, null);
    echo catalogJson($preview) . PHP_EOL;
    exit($preview['invalid'] === [] ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
