<?php
declare(strict_types=1);
/*
 * Dry run of the Ramadan V2 package. Reads files, prints a readiness report,
 * and writes nothing to any database. There is no import command.
 *
 *   php hosting/tools/journeys-ramadan-v2.php dry-run <package-dir> [--live=<checks.json>] [--report=<file>] [--definition=<file>]
 *
 * The package directory holds ramadan-sessions, ramadan-relationships,
 * ramadan-content-catalog and ramadan-editorial-decisions, as .json or .txt.
 */
require __DIR__ . '/../admin/journeys-ramadan-v2.php';

function rv2Fail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

if (PHP_SAPI !== 'cli') rv2Fail('Command line only.', 2);
$args = array_slice($argv, 1);
if (($args[0] ?? null) !== 'dry-run' || !isset($args[1])) {
    rv2Fail('Usage: php hosting/tools/journeys-ramadan-v2.php dry-run <package-dir> [--live=<checks.json>] [--report=<file>] [--definition=<file>]', 2);
}
$options = [];
foreach (array_slice($args, 2) as $arg) {
    if (preg_match('/^--(live|report|definition)=(.+)$/D', $arg, $m) !== 1) rv2Fail("Unknown option: $arg", 2);
    $options[$m[1]] = $m[2];
}
$read = static function (string $path, int $limit): string {
    $size = is_file($path) ? filesize($path) : false;
    if ($size === false || $size > $limit) rv2Fail("Missing or oversized file: $path");
    $raw = file_get_contents($path);
    return $raw === false ? rv2Fail("Cannot read: $path") : $raw;
};
try {
    $files = [];
    foreach (RV2_FILES as $name) {
        $base = rtrim($args[1], '/\\') . DIRECTORY_SEPARATOR . "ramadan-$name";
        $path = is_file("$base.json") ? "$base.json" : "$base.txt";
        $files[$name] = $read($path, RV2_MAX_BYTES);
    }
    $package = rv2ReadPackage($files);
    $live = isset($options['live']) ? rv2Json($read($options['live'], RV2_MAX_BYTES), 'live checks') : null;
    $report = rv2Readiness($package, $live);
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (isset($options['report'])) {
        file_put_contents($options['report'], $json . PHP_EOL) !== false || rv2Fail('Cannot write the report.');
    } else {
        echo $json, PHP_EOL;
    }
    if (isset($options['definition'])) {
        $definition = json_encode(rv2BuildDefinition($package), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($options['definition'], $definition . PHP_EOL) !== false || rv2Fail('Cannot write the definition.');
    }
    exit($report['structurallyValid'] ? 0 : 1);
} catch (Throwable $error) {
    rv2Fail($error->getMessage());
}
