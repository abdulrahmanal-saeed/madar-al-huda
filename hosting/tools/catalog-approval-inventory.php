<?php
declare(strict_types=1);

use Madar\PublicWeb\Catalog\{PublishedLibrary, TanzilQuran};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../public-web/src/bootstrap.php';
require __DIR__ . '/../public-web/src/Catalog/ReviewedCatalog.php';
require __DIR__ . '/../public-web/src/Catalog/PublishedLibrary.php';
require __DIR__ . '/../public-web/src/Catalog/TanzilQuran.php';

$usage = "Usage: php hosting/tools/catalog-approval-inventory.php [--published-json=FILE | --library-db=FILE]\n";
$input = $argv[1] ?? '';
if ($input === '--help' && $argc === 2) {
    echo $usage;
    exit;
}
if ($argc > 2 || ($input !== '' && !preg_match('/\A--(published-json|library-db)=(.+)\z/', $input, $matches))) {
    fwrite(STDERR, $usage);
    exit(2);
}

try {
    $assetPath = __DIR__ . '/../../apps/mobile/assets/quran/';
    $sources = ['quran' => TanzilQuran::entries($assetPath . 'uthmani.txt', $assetPath . 'metadata.xml')];
    if ($input !== '') {
        [, $kind, $path] = $matches;
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Expected a readable local file.');
        }
        if ($kind === 'library-db') {
            $db = new PDO('sqlite:' . $path, options: [
                PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            ]);
            $library = PublishedLibrary::read($db);
        } else {
            $json = file_get_contents($path, false, null, 0, 16 * 1024 * 1024 + 1);
            if ($json === false) {
                throw new \RuntimeException('Could not read published JSON.');
            }
            $library = PublishedLibrary::fromPublishedJson($json);
        }
        $sources['adhkar'] = $library->adhkar();
        $sources['names-of-allah'] = $library->names();
    }

    $counts = [];
    $entries = [];
    foreach ($sources as $feature => $records) {
        $counts[$feature] = 0;
        foreach ($records as $record) {
            if (!$record->hasPublicShape($feature)) {
                continue;
            }
            $path = $record->path($feature);
            if (isset($entries[$path])) {
                throw new \UnexpectedValueException('Duplicate catalog path in inventory.');
            }
            $entries[$path] = [
                'feature' => $feature,
                'id' => $record->id,
                'locale' => $record->locale,
                'path' => $path,
                'sha256' => $record->digest($feature),
            ];
            ++$counts[$feature];
        }
    }
    echo json_encode([
        'kind' => 'madar-catalog-review-candidates',
        'schemaVersion' => 1,
        'counts' => $counts,
        'entries' => array_values($entries),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
} catch (\Throwable $error) {
    fwrite(STDERR, "Could not build a review inventory. Check the file, source hashes and published record identifiers.\n");
    exit(1);
}
