<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m3.php';

/*
 * Real, signed M3 releases for the M4 tests (M4-R05): the journeys switch must be read through the same eligibility
 * rules the app feed uses, so the fixtures are produced by the real M3 code with isolated throw-away RSA keys, never by
 * hand-written rows. Synthetic data only; nothing is written outside the given in-memory database and the temp key folder.
 */
function m4m3Boot(): void
{
    static $booted = false;
    if ($booted) return;
    $booted = true;
    putenv('MADAR_M1=1');
    putenv('MADAR_M2=1');
    putenv('MADAR_M3=1');
    $GLOBALS['m4m3Dir'] = sys_get_temp_dir() . '/madar-m4-m3-' . bin2hex(random_bytes(5));
    if (!mkdir($GLOBALS['m4m3Dir'], 0700) && !is_dir($GLOBALS['m4m3Dir'])) throw new RuntimeException('Cannot create temp key dir');
    $dir = $GLOBALS['m4m3Dir'];
    register_shutdown_function(static function () use ($dir): void {
        foreach (glob($dir . '/*') ?: [] as $file) @unlink($file);
        @rmdir($dir);
    });
    $config = null;
    foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $candidate) {
        if ($candidate !== '' && is_file($candidate)) { $config = $candidate; break; }
    }
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config !== null ? ['config' => $config] : []);
    $resource = openssl_pkey_new($options);
    if ($resource === false) throw new RuntimeException('Cannot generate an isolated RSA test key');
    $private = '';
    if (!openssl_pkey_export($resource, $private, null, $config !== null ? ['config' => $config] : null)) throw new RuntimeException('Cannot export the test key');
    $file = $dir . '/key.pem';
    file_put_contents($file, $private, LOCK_EX);
    chmod($file, 0600);
    $GLOBALS['m4m3Key'] = ['file' => $file, 'public' => (string) openssl_pkey_get_details($resource)['key']];
}

/** Adds the M3 side (library draft, signing key) to a database that may already hold journeys tables. */
function m4m3Prepare(PDO $db): array
{
    m4m3Boot();
    putenv('MADAR_M3_SIGNING_KEY=' . $GLOBALS['m4m3Key']['file']);
    putenv('MADAR_M3_SIGNING_KEY_ID=m4-key');
    $db->exec('CREATE TABLE IF NOT EXISTS library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
    $draft = ['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]];
    $db->prepare('INSERT OR IGNORE INTO library(id, draft, revision, published) VALUES(1, ?, 1, NULL)')->execute([encode($draft)]);
    $owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
    m3Prepare($db);
    m3RegisterKey($db, $owner, 'm4-key', $GLOBALS['m4m3Key']['public'], 'active', null, null, 'm4 synthetic', null);
    m3Prepare($db);
    return $owner;
}

/**
 * Publishes a real, signed release whose payload says [$flag] for journeys (null = no flag) and, optionally, an emergency
 * disable. [$expiresAt] re-signs the manifest with an expiry (the M3 publisher itself issues none), so an expired release is
 * a genuine signed release that has run out, not a hand-made row.
 */
function m4m3Publish(PDO $db, array $owner, string $channel, string $platform, ?bool $flag, bool $emergency = false, int $min = 0, ?int $max = null, ?int $expiresAt = null): int
{
    putenv('MADAR_M3_SIGNING_KEY=' . $GLOBALS['m4m3Key']['file']);
    putenv('MADAR_M3_SIGNING_KEY_ID=m4-key');
    $current = m3Draft($db);
    $body = $current['body'];
    if ($flag === null) unset($body['features']['flags']['journeys']); else $body['features']['flags']['journeys'] = $flag;
    $body['features']['emergencyDisabled'] = $emergency ? ['journeys'] : [];
    m3SaveDraft($db, $owner, $body, $current['revision'], 'm4 fixture');
    $created = m3CreateRelease($db, $owner, $channel, $platform, $min, $max, 'm4 fixture');
    $generation = (int) $created['release']['generation'];
    if ($expiresAt !== null) {
        $row = m3ReleaseRow($db, $generation);
        $manifest = json_decode((string) $row['manifest_json'], true);
        $manifest['expiresAt'] = $expiresAt;
        $manifestJson = m3CanonicalJson($manifest);
        $signature = m3SignBytes($manifestJson, (string) file_get_contents($GLOBALS['m4m3Key']['file']));
        $db->prepare('UPDATE m3_releases SET manifest_json = ?, manifest_sha256 = ?, signature = ? WHERE generation = ?')
            ->execute([$manifestJson, hash('sha256', $manifestJson), $signature, $generation]);
    }
    m3ActivateRelease($db, $owner, $generation, 'm4 fixture');
    return $generation;
}

/** A query a given build would make, as the app feed receives it. */
function m4m3Query(string $channel, string $platform, int $build): array
{
    return ['channel' => $channel, 'platform' => $platform, 'renderer' => 'flutter', 'build' => $build, 'schema' => 1];
}
