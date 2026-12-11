<?php
declare(strict_types=1);
require __DIR__ . '/../admin/catalog.php';
require __DIR__ . '/../admin/journeys-imports.php';

/*
 * Build the public journey files from release snapshots into a new, empty
 * folder. Only journeys the owner released and enabled are included, and
 * within them only the exact session revisions that were approved and
 * released. It uploads nothing and changes no draft: deploying the folder
 * is a separate step the owner runs.
 *
 *   php hosting/tools/journeys-stage.php <existing-private-sqlite-file> <new-output-folder>
 *
 * The folder then holds catalog.json and, per journey, definition.json and
 * sessions/<id>.json, to be served under /journey-data/.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$file = isset($argv[1]) && is_file($argv[1]) ? realpath($argv[1]) : false;
$out = $argv[2] ?? null;
if ($file === false || !is_string($out) || count($argv) !== 3) {
    fwrite(STDERR, "Usage: php hosting/tools/journeys-stage.php <existing-private-sqlite-file> <new-output-folder>\n");
    exit(2);
}
if (file_exists($out)) {
    fwrite(STDERR, "The output folder must not exist yet.\n");
    exit(2);
}
try {
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $bundle = jrnStageBundle($db);
    foreach ($bundle['files'] as $path => $content) {
        if (preg_match('#^(?:catalog\.json|[A-Za-z0-9][A-Za-z0-9._-]{0,63}/(?:definition\.json|sessions/[A-Za-z0-9][A-Za-z0-9._-]{0,63}\.json))$#D', $path) !== 1) {
            throw new RuntimeException("Unexpected path: $path");
        }
        $target = $out . '/' . $path;
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true)) throw new RuntimeException('Cannot create ' . dirname($target));
        if (file_put_contents($target, $content . "\n") === false) throw new RuntimeException("Cannot write $target");
    }
    echo json_encode(['files' => count($bundle['files']), 'held' => $bundle['held']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
