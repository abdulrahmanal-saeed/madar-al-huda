<?php
declare(strict_types=1);
/*
 * Conformance of a journey package against the reference list of sessions. Reads two files, loads the package into
 * a throw-away in-memory database, prints ids, counts, hashes and lengths, and writes nothing else. No lesson text
 * is printed. There is no import command and nothing is published.
 *
 *   php hosting/tools/journeys-conformance.php <journey-package.json> <reference.csv> [--report=<file>]
 *
 * The package is the generic journey package (madar-journey-package); the reference is the owner's list: session
 * id, Arabic title, English title, then free columns that are ignored.
 */
require __DIR__ . '/../admin/journeys-conformance.php';

function jcfFail(string $message, int $code = 1): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

if (PHP_SAPI !== 'cli') jcfFail('Command line only.', 2);
$args = array_slice($argv, 1);
if (count($args) < 2) jcfFail('Usage: php hosting/tools/journeys-conformance.php <journey-package.json> <reference.csv> [--report=<file>]', 2);
$report = null;
foreach (array_slice($args, 2) as $arg) {
    if (preg_match('/^--report=(.+)$/D', $arg, $m) !== 1) jcfFail("Unknown option: $arg", 2);
    $report = $m[1];
}
foreach ([$args[0], $args[1]] as $path) {
    $size = is_file($path) ? filesize($path) : false;
    if ($size === false || $size > JRN_PACKAGE_MAX_BYTES) jcfFail("Missing or oversized file: $path");
}
try {
    $package = jrnReadPackage((string) file_get_contents($args[0]));
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $preview = jrnPreviewImport($db, $package, 1);
    $packageProblems = $preview['invalid'] ?? [];
    if (isset($preview['confirmation'])) jrnCommitImport($db, $package, 1, 'conformance-cli', $preview['confirmation'], true);
    $reference = jrnConformanceReadReference((string) file_get_contents($args[1]));
    $result = jrnConformanceReport($db, $package['journeyId'], $reference, 'draft');
    $result['packageProblems'] = array_slice($packageProblems, 0, 100);
    $result['packageProblemCount'] = count($packageProblems);
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if ($report !== null) file_put_contents($report, $json . PHP_EOL) !== false || jcfFail('Cannot write the report.');
    else echo $json, PHP_EOL;
    fwrite(STDERR, sprintf("%s: reference %d, journey %d, complete %d, partial %d, overview-only %d, wrong-language %d, missing %d, conforms: %s\n",
        $result['journeyId'], $result['referenceCount'], $result['definitionCount'], $result['overall']['complete'], $result['overall']['partial'],
        $result['overall']['overview_only'], $result['overall']['wrong_language'], $result['overall']['missing'], $result['conforms'] ? 'yes' : 'no'));
    exit($result['conforms'] ? 0 : 3);
} catch (Throwable $error) {
    jcfFail('Conformance failed: ' . $error->getMessage());
}
