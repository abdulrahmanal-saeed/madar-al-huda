<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';

const GOLDEN = __DIR__ . '/../../apps/mobile/test/fixtures/hadith_server_package.json';
$reviewer = huser();

/** The package as the app will see it, with the build time made fixed. */
function hnormal(array $package): array
{
    foreach ($package['hadiths'] as &$h) $h['updatedAt'] = '2026-01-01T00:00:00Z';
    return $package;
}

// Nothing is built until a human asks.
$db = hdb();
hlibrary($db);
hcheck(hadithManifest($db)['packages'] === [], 'no packages before a build');
hreject(fn () => hadithBuildPackages($db, ['id' => 'mcp-key:1', 'role' => 'owner']), 'signed-in');
hreject(fn () => hadithBuildPackages($db, huser('editor', 9)), 'role');

// --- Build ------------------------------------------------------------------
$result = hadithBuildPackages($db, $reviewer);
hcheck(count($result['built']) === 1 && $result['built'][0]['version'] === '1.0.0' && $result['errors'] === [], 'first build is 1.0.0');
$manifest = hadithManifest($db);
$entry = $manifest['packages'][0];
hcheck($manifest['kind'] === 'hadith_packages' && $entry['id'] === 'test-book' && $entry['hadithCount'] === 2, 'manifest lists the package');
hcheck(str_starts_with($entry['url'], '/admin/?feed=hadith-package&id=test-book&version=1.0.0'), 'manifest url');
$row = hadithPackageRow($db, 'test-book', '1.0.0');
hcheck($row['sha256'] === $entry['sha256'] && hash('sha256', $row['body']) === $entry['sha256'] && strlen($row['body']) === $entry['bytes'], 'sha256 and size match the file');
$package = json_decode((string) gzdecode($row['body']), true, 64, JSON_THROW_ON_ERROR);
hcheck($package['schemaVersion'] === 1 && $package['kind'] === 'hadith_package' && $package['package']['version'] === '1.0.0', 'package header');
hcheck(count($package['hadiths']) === 2 && count($package['entries']) === 2 && $package['sources'][0]['redistribution'] === 'allowed', 'content');
hcheck($package['hadiths'][0]['reviewStatus'] === 'published', 'only published records are packaged');
hcheck(array_column($package['entries'], 'number') === ['1', '2'], 'the edition\'s numbering and order are kept');
hcheck(!isset($package['books'][0]['visibility']) && !isset($package['sources'][0]['notes']), 'server-only fields are not shipped');

// Rebuilding without changes makes no new version.
$again = hadithBuildPackages($db, $reviewer);
hcheck($again['built'] === [] && $again['unchanged'] === ['test-book'], 'unchanged content is not rebuilt');

// A draft edit is not packaged until it is approved and published.
$item = hadithItem($db, 'hadith', 'mh:test-2');
hadithSave($db, 'hadith', hhadith('mh:test-2', ['title' => ['ar' => 'عنوان معدل', 'en' => ''], 'text' => ['ar' => 'نص ثان', 'en' => 'Second text'],
    'entries' => [['bookId' => 'test-book', 'chapterId' => null, 'number' => '2', 'order' => 2, 'edition' => '']]]), (int) $item['revision'], 'user:5');
hcheck(hadithBuildPackages($db, $reviewer)['built'] === [], 'drafts are never packaged');
$rev = (int) hadithItem($db, 'hadith', 'mh:test-2')['revision'];
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'hadith', 'mh:test-2', $step, $rev);
$next = hadithBuildPackages($db, $reviewer);
hcheck($next['built'][0]['version'] === '1.0.1', 'a published change builds the next version');
hcheck(count($db->query("SELECT 1 FROM hadith_packages")->fetchAll()) === 2, 'old versions stay');
hcheck(hadithManifest($db)['packages'][0]['version'] === '1.0.1', 'the manifest lists the newest');
hcheck(hadithPackageRow($db, 'test-book', '1.0.0') !== null, 'an older version can still be fetched');

// Withdrawing a hadith removes it from the next version.
hadithTransition($db, $reviewer, 'hadith', 'mh:test-2', 'archive', $rev);
$next = hadithBuildPackages($db, $reviewer);
$latest = json_decode((string) gzdecode(hadithPackageRow($db, 'test-book', $next['built'][0]['version'])['body']), true);
hcheck(count($latest['hadiths']) === 1, 'a withdrawn hadith leaves the next package');

// A hidden or unpublished book is not offered.
$bookRev = (int) hadithItem($db, 'book', 'test-book')['revision'];
hadithSave($db, 'book', hbook('test-book', ['visibility' => 'hidden']), $bookRev, 'user:1');
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'book', 'test-book', $step, $bookRev + 1);
hcheck(hadithManifest($db)['packages'] === [], 'a hidden book is not in the manifest');
hcheck(hadithPackageRow($db, 'test-book', '1.0.0') === null, 'a hidden book\'s files are not served');
hcheck(hadithBuildPackages($db, $reviewer)['built'] === [], 'a hidden book is not built');

// A source that stops allowing redistribution blocks the build.
$db = hdb();
hlibrary($db);
$srcRev = (int) hadithItem($db, 'source', 'test-source')['revision'];
hadithSave($db, 'source', hsource('test-source', 'restricted'), $srcRev, 'user:1');
$blocked = hadithBuildPackages($db, $reviewer);
hcheck($blocked['built'] === [] && str_contains(implode(' ', $blocked['errors']['test-book']), 'not cleared for redistribution'), 'a changed licence blocks the build');

// --- Delivery -----------------------------------------------------------------
$db = hdb();
hlibrary($db);
hadithBuildPackages($db, $reviewer);
$row = hadithPackageRow($db, 'test-book', '1.0.0');
$size = strlen($row['body']);
$all = hadithPackageResponse($row, null);
hcheck($all['status'] === 200 && $all['headers']['Content-Length'] === (string) $size && $all['body'] === $row['body'], 'full response');
hcheck($all['headers']['ETag'] === '"' . $row['sha256'] . '"' && $all['headers']['Accept-Ranges'] === 'bytes', 'etag and range support');
$half = intdiv($size, 2);
$part = hadithPackageResponse($row, 'bytes=' . $half . '-');
hcheck($part['status'] === 206 && $part['headers']['Content-Range'] === 'bytes ' . $half . '-' . ($size - 1) . '/' . $size, 'resume from an offset');
hcheck(substr($row['body'], 0, $half) . $part['body'] === $row['body'], 'the two parts rebuild the file');
hcheck(hadithPackageResponse($row, 'bytes=0-9')['body'] === substr($row['body'], 0, 10), 'bounded range');
hcheck(hadithPackageResponse($row, 'bytes=' . $size . '-')['status'] === 416, 'range past the end');
hcheck(hadithPackageResponse($row, 'bytes=0-1,5-6')['status'] === 416, 'multiple ranges are refused');
hcheck(hadithPackageResponse(null, null)['status'] === 404, 'unknown package');
hcheck(hadithPackageRow($db, '../x', '1.0.0') === null && hadithPackageRow($db, 'test-book', 'latest') === null, 'ids and versions are checked');

// --- The same file the app's tests parse -------------------------------------
$db = hdb();
hlibrary($db);
hadithBuildPackages($db, $reviewer);
$built = hnormal(json_decode((string) gzdecode(hadithPackageRow($db, 'test-book', '1.0.0')['body']), true, 64, JSON_THROW_ON_ERROR));
$json = hadithJson($built, true) . "\n";
if (getenv('HADITH_WRITE_GOLDEN') === '1') {
    @mkdir(dirname(GOLDEN), 0775, true);
    file_put_contents(GOLDEN, $json);
}
hcheck(is_file(GOLDEN), 'golden package missing; run with HADITH_WRITE_GOLDEN=1');
hcheck(file_get_contents(GOLDEN) === $json, 'the server\'s package changed; regenerate the golden file with HADITH_WRITE_GOLDEN=1 and run the app tests');

echo "Hadith package checks passed\n";
