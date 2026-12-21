<?php
declare(strict_types=1);

/**
 * Registers a prebuilt tafsir release (the folder produced by
 * `python -m tool.tafsir build`) on the server.
 *
 * Run over SSH, never through the web:
 *
 *   php ~/domains/quran.abdulrahmanalsaeed.com/public_html/admin/tafsir-register-cli.php \
 *      --release=/path/to/tafsir-release [--public=/path/to/public_html] [--storage=/path/to/.madar-admin]
 *
 * It verifies every artifact against the manifest, stores the database in the
 * private area, records the version in the dashboard database, builds the
 * private read.db and publishes the manifest. Copying files into public_html
 * alone is not enough and is refused by the read API (no database record).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/tafsir-admin.php';

$options = getopt('', ['release:', 'public::', 'storage::', 'help']);
if (isset($options['help']) || !isset($options['release'])) {
    fwrite(STDOUT, "usage: php tafsir-register-cli.php --release=<dir> [--public=<dir>] [--storage=<dir>]\n");
    exit(isset($options['help']) ? 0 : 2);
}

$release = (string) $options['release'];
$public = isset($options['public']) ? (string) $options['public'] : null;
$storageRoot = isset($options['storage']) ? (string) $options['storage'] : null;

try {
    $db = database();
    m1CliWriter($db, 'tafsir.register');
    tafsirMigrate($db);
    if (m1Enabled()) m1AttachAudit($db);
    $user = ['id' => 0, 'role' => 'owner', 'username' => 'cli'];
    $results = tafsirRegisterRelease($db, $user, $release, $storageRoot, $public);
    $failed = 0;
    foreach ($results as $result) {
        if (($result['error'] ?? null) !== null) {
            $failed++;
            fwrite(STDERR, sprintf("FAIL %s %s: %s\n", $result['book'], $result['version'], $result['error']));
        } else {
            fwrite(STDOUT, sprintf("OK   %s %s: %d ayahs, sha %s\n", $result['book'],
                $result['version'], $result['ayahs'], substr((string) $result['sha256'], 0, 16)));
        }
    }
    fwrite(STDOUT, sprintf("registered %d book(s), %d failed\n", count($results), $failed));
    exit($failed === 0 ? 0 : 1);
} catch (Throwable $failure) {
    fwrite(STDERR, 'registration failed: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine() . "\n");
    exit(1);
}
