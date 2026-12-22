<?php
declare(strict_types=1);

/**
 * Registers a prebuilt tafsir release (the folder produced by
 * `python -m tool.tafsir build`) on the server.
 *
 * Run over SSH, never through the web:
 *
 *   php ~/domains/quran.abdulrahmanalsaeed.com/public_html/admin/tafsir-register-cli.php \
 *      --release=/path/to/tafsir-release [--public=/path/to/public_html] [--storage=/path/to/.madar-admin] [--confirm=<code>]
 *
 * Without --confirm it changes nothing: it prints what would go live and a code. The code is bound to this release and
 * to what is published now, so it stops working as soon as either changes.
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

$options = getopt('', ['release:', 'public::', 'storage::', 'confirm:', 'help']);
if (isset($options['help']) || !isset($options['release'])) {
    fwrite(STDOUT, "usage: php tafsir-register-cli.php --release=<dir> [--public=<dir>] [--storage=<dir>] [--confirm=<code>]\n");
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
    $manifestPath = null;
    foreach ([rtrim($release, '/\\') . '/public_html/tafsir-data/manifest.json', rtrim($release, '/\\') . '/manifest.json'] as $candidate) {
        if (is_file($candidate)) { $manifestPath = $candidate; break; }
    }
    if ($manifestPath === null) throw new InvalidArgumentException('no manifest');
    $releaseBytes = (string) file_get_contents($manifestPath);
    $live = array_diff_key(tafsirManifest($db, null, $storageRoot), ['generated_at' => 1]);
    $code = substr(hash('sha256', $releaseBytes . "\0" . m4PreviewCanonical($live)), 0, 16);
    if (!isset($options['confirm'])) {
        $now = array_column($live['books'], 'version', 'id');
        foreach (json_decode($releaseBytes, true)['books'] ?? [] as $entry) {
            fwrite(STDOUT, sprintf("WOULD PUBLISH %s %s (now: %s) sha %s\n", $entry['id'] ?? '?', $entry['version'] ?? '?',
                $now[$entry['id'] ?? ''] ?? 'not published', substr((string) ($entry['artifact']['sha256'] ?? ''), 0, 16)));
        }
        fwrite(STDOUT, "nothing was changed. To publish exactly this, run again with --confirm={$code}\n");
        exit(0);
    }
    if (!hash_equals($code, (string) $options['confirm'])) {
        fwrite(STDERR, "the code does not match this release and what is published now; nothing was changed. Run without --confirm to preview again.\n");
        exit(1);
    }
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
