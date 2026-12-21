<?php
declare(strict_types=1);

/*
 * M3-R04 regression tests: published configuration delivery eligibility,
 * revocation, withdrawal, key rotation/lifecycle, HEAD/GET parity, rollback
 * and preview isolation. Uses only temporary SQLite and isolated RSA keys.
 */

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m3.php';

$r4Count = 0;
function r4check(bool $ok, string $message): void {
    global $r4Count;
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
    $r4Count++;
}
function r4reject(callable $work, string $needle = ''): void {
    global $r4Count;
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($needle !== '' && !str_contains($error->getMessage(), $needle)) {
            throw new RuntimeException('Rejected for the wrong reason: ' . $error->getMessage() . ' (wanted "' . $needle . '")');
        }
        $r4Count++;
        return;
    }
    throw new RuntimeException('Expected rejection' . ($needle !== '' ? ' containing "' . $needle . '"' : ''));
}

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
putenv('MADAR_M3=1');
putenv('MADAR_M3_SIGNING_KEY');
putenv('MADAR_M3_SIGNING_KEY_ID');

$r4Dir = sys_get_temp_dir() . '/madar-m3-r04-' . bin2hex(random_bytes(5));
if (!mkdir($r4Dir, 0700) && !is_dir($r4Dir)) throw new RuntimeException('Cannot create temp key dir');
register_shutdown_function(static function () use ($r4Dir): void {
    foreach (glob($r4Dir . '/*') ?: [] as $file) @unlink($file);
    @rmdir($r4Dir);
});
$r4OpenSslConfig = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $candidate) {
    if ($candidate !== '' && is_file($candidate)) { $r4OpenSslConfig = $candidate; break; }
}
$r4Keys = [];
foreach (['A', 'B', 'C'] as $name) {
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    if ($r4OpenSslConfig !== null) $options['config'] = $r4OpenSslConfig;
    $resource = openssl_pkey_new($options);
    if ($resource === false) throw new RuntimeException('Cannot generate isolated RSA test key');
    $private = '';
    if (!openssl_pkey_export($resource, $private, null, $r4OpenSslConfig !== null ? ['config' => $r4OpenSslConfig] : null)) {
        throw new RuntimeException('Cannot export isolated RSA test key');
    }
    $public = (string) openssl_pkey_get_details($resource)['key'];
    $file = $r4Dir . '/key-' . $name . '.pem';
    file_put_contents($file, $private, LOCK_EX);
    chmod($file, 0600);
    $r4Keys[$name] = ['file' => $file, 'public' => $public];
}

function r4UseKey(string $keyName, string $keyId): void {
    global $r4Keys;
    putenv('MADAR_M3_SIGNING_KEY=' . $r4Keys[$keyName]['file']);
    putenv('MADAR_M3_SIGNING_KEY_ID=' . $keyId);
}

function r4Fixture(): array {
    $db = hdb();
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
    $draft = [
        'schemaVersion' => 1,
        'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1],
        'appearance' => ['sections' => defaultSections()],
    ];
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 1, NULL)')->execute([encode($draft)]);
    $owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
    return [$db, $owner];
}

function r4Register(PDO $db, array $owner, string $keyId, string $keyName, ?int $notBefore = null, ?int $notAfter = null, ?array $channels = null): void {
    global $r4Keys;
    r4UseKey($keyName, $keyId);
    m3RegisterKey($db, $owner, $keyId, $r4Keys[$keyName]['public'], 'active', $notBefore, $notAfter, 'r04 synthetic', $channels);
    m3Prepare($db);
}

function r4Query(string $channel = 'play', string $platform = 'android', int $build = 3): array {
    return ['channel' => $channel, 'platform' => $platform, 'renderer' => 'flutter', 'build' => $build, 'schema' => 1];
}

function r4Publish(PDO $db, array $owner, string $channel = 'play', string $platform = 'android', int $minBuild = 0, ?int $maxBuild = null): array {
    $env = m3CreateRelease($db, $owner, $channel, $platform, $minBuild, $maxBuild, 'r04 fixture ' . $channel);
    $gen = (int) $env['release']['generation'];
    $active = m3ActivateRelease($db, $owner, $gen, 'r04 activate');
    return [$env, $gen, $active];
}

function r4MutateDraft(PDO $db, array $owner, callable $mutator): void {
    $current = m3Draft($db);
    $body = $current['body'];
    $mutator($body);
    m3SaveDraft($db, $owner, $body, $current['revision'], 'r04 fixture draft');
}

function r4Feed(PDO $db, string $channel = 'play', ?string $etag = null): array {
    return m3ConfigResponse($db, r4Query($channel), $etag);
}

/* A/B/L/P/R/T: valid delivery, ETag 304, HEAD/GET parity, rollback and preview isolation. */
[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
[$env1, $gen1] = r4Publish($db, $owner);
$valid = r4Feed($db);
r4check($valid['status'] === 200 && $valid['generation'] === $gen1, 'A valid published release returns 200');
$etag1 = $valid['headers']['ETag'] ?? '';
r4check($etag1 !== '', 'A valid response carries ETag');
r4check(r4Feed($db, 'play', $etag1)['status'] === 304, 'B matching ETag returns 304');
$getHead = m3ConfigFeedResponseForMethod($db, r4Query(), 'GET');
$headHead = m3ConfigFeedResponseForMethod($db, r4Query(), 'HEAD');
r4check($getHead['status'] === 200 && $headHead['status'] === 200 && $getHead['headers'] === $headHead['headers'] && $headHead['body'] === '' && $getHead['body'] !== '', 'M GET and HEAD use identical eligibility and differ only in body suppression');
$head304 = m3ConfigFeedResponseForMethod($db, r4Query(), 'HEAD', $etag1);
r4check($head304['status'] === 304 && $head304['body'] === '', 'M HEAD matching ETag returns 304');
r4check(m3ConfigFeedResponseForMethod($db, r4Query(), 'POST')['status'] === 405, 'M non-GET/HEAD rejected');

// Preview isolation S: create a private preview while published release is valid.
$rev = (int) m3Draft($db)['revision'];
$preview = m3CreatePreviewToken($db, $owner, $rev);
r4check(m3PreviewResponse($db, $preview['token'], $owner)['status'] === 200, 'S authorized private preview renders independently');
$beforeRow = m3ReleaseRow($db, $gen1);
// Revoke the signing key C/D: no 200 and no 304, even with old ETag.
m3KeySetStatus($db, $owner, 'r04-key-a', 'revoked');
r4check(m3KeyRow($db, 'r04-key-a')['status'] === 'revoked', 'C signing key revoked');
$revoked = r4Feed($db);
$revoked304 = r4Feed($db, 'play', $etag1);
r4check($revoked['status'] === 404 && !isset($revoked['headers']['ETag']), 'C revoked signing key prevents new delivery');
r4check($revoked304['status'] === 404 && $revoked304['body'] !== '', 'D revoked signing key with matching ETag cannot return 304');
$headRevoked = m3ConfigFeedResponseForMethod($db, r4Query(), 'HEAD', $etag1);
r4check($headRevoked['status'] === 404 && $headRevoked['body'] === '', 'M HEAD applies revoked eligibility too');
r4check(str_contains($revoked['headers']['Cache-Control'] ?? '', 'no-store'), 'C ineligible responses are not cached');
r4check(m3ReleaseRow($db, $gen1) === $beforeRow, 'R failed delivery leaves stored release/local LKG untouched');
r4check(m3PreviewResponse($db, $preview['token'], $owner)['status'] === 200, 'S private preview remains isolate after published revocation');
$previewBody = json_decode(m3PreviewResponse($db, $preview['token'], $owner)['body'], true, 64, JSON_THROW_ON_ERROR);
r4check($previewBody['preview'] === true && $previewBody['payload']['generation'] === 0, 'S preview envelope stays isolated from published generations');

/* N rotation preserves retired-key release and serves new active-key release; P higher-gen rollback. */
[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
[, $genA] = r4Publish($db, $owner);
$beforeRotate = r4Feed($db);
r4check($beforeRotate['status'] === 200, 'N pre-rotation release served');
$rotated = m3RotateKey($db, $owner, 'r04-key-a', 'r04-key-b', $r4Keys['B']['public']);
r4check($rotated['old']['status'] === 'retired' && $rotated['new']['status'] === 'active', 'N planned rotation retires old and activates new');
r4check(r4Feed($db)['status'] === 200, 'N retired key preserves previously signed release delivery');
r4UseKey('B', 'r04-key-b');
[, $genB] = r4Publish($db, $owner);
$afterRotate = r4Feed($db);
r4check($afterRotate['status'] === 200 && $afterRotate['generation'] === $genB && $genB > $genA, 'N new release signed by active rotated key is served');
$rollback = m3RollbackTo($db, $owner, $genB, 'r04 valid rollback');
$genP = (int) $rollback['release']['generation'];
r4check($genP > $genB && $rollback['release']['key_id'] === 'r04-key-b', 'P valid higher-generation rollback succeeds with active key');
$feedP = r4Feed($db);
r4check($feedP['status'] === 200 && $feedP['generation'] === $genP, 'P rollback generation is delivered');

/* E expired key; F missing key; K revoked release. */
[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A', null, time() + 3600);
[, $genE] = r4Publish($db, $owner);
$etagE = r4Feed($db)['headers']['ETag'] ?? '';
$db->prepare('UPDATE m3_signing_keys SET not_after=? WHERE key_id=?')->execute([time() - 60, 'r04-key-a']);
r4check(r4Feed($db)['status'] === 404, 'E expired signing key prevents delivery');
r4check(r4Feed($db, 'play', $etagE)['status'] === 404, 'E expired key with matching ETag cannot return 304');

[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
r4Publish($db, $owner);
$etagMissing = r4Feed($db)['headers']['ETag'] ?? '';
$db->prepare('DELETE FROM m3_signing_keys WHERE key_id=?')->execute(['r04-key-a']);
r4check(r4Feed($db)['status'] === 404, 'F missing signing key fails safely');
r4check(r4Feed($db, 'play', $etagMissing)['status'] === 404, 'F missing key with matching ETag fails safely');

[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
[, $genK] = r4Publish($db, $owner);
$etagK = r4Feed($db)['headers']['ETag'] ?? '';
m3RevokeRelease($db, $owner, $genK, 'r04 revoke release');
r4check(r4Feed($db)['status'] === 404, 'K revoked release cannot be served');
r4check(r4Feed($db, 'play', $etagK)['status'] === 404, 'K revoked release with matching ETag cannot return 304');

/* G key channel scope and wrong channel query. */
[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-c', 'C', null, null, ['dev']);
r4reject(fn () => m3CreateRelease($db, $owner, 'play', 'android'), 'key_channel');
r4UseKey('C', 'r04-key-c');
[, $genDev] = r4Publish($db, $owner, 'dev');
r4check(r4Feed($db, 'dev')['status'] === 200, 'G dev-scoped key serves dev release');
r4check(r4Feed($db, 'play')['status'] === 404, 'G wrong request channel fails safely');

/* H/J design asset withdrawal, I home card asset withdrawal, L unrelated release unaffected. */
[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
r4MutateDraft($db, $owner, function (array &$body): void {
    $body['design']['artwork']['logoLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-light.png'];
});
[, $genH] = r4Publish($db, $owner);
$etagH = r4Feed($db)['headers']['ETag'] ?? '';
r4check($etagH !== '' && r4Feed($db, 'play', $etagH)['status'] === 304, 'H valid design asset supports 200 and 304');
m3WithdrawAsset($db, $owner, 'bundled:assets/brand/ramadan-logo-light.png', 'r04 withdraw design asset');
r4check(r4Feed($db)['status'] === 404, 'H withdrawn branding asset prevents delivery');
r4check(r4Feed($db, 'play', $etagH)['status'] === 404, 'J withdrawn asset with matching ETag cannot return 304');

[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
r4MutateDraft($db, $owner, function (array &$body): void {
    $body['home']['enabled'] = true;
    $body['home']['cards'] = [[
        'id' => 'r04-card', 'slot' => 'featured',
        'title' => ['ar' => '?????', 'en' => 'Card'], 'body' => ['ar' => '', 'en' => ''],
        'asset' => ['kind' => 'bundled', 'asset' => 'assets/brand/logo-dark.png'],
        'route' => '/home', 'visible' => true, 'expiresAt' => null,
    ]];
});
[, $genI] = r4Publish($db, $owner);
r4check(r4Feed($db)['status'] === 200, 'I valid Home card asset served');
m3WithdrawAsset($db, $owner, 'bundled:assets/brand/logo-dark.png', 'r04 withdraw home card asset');
r4check(r4Feed($db)['status'] === 404, 'I withdrawn Home card asset prevents delivery');

[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
r4Register($db, $owner, 'r04-key-b', 'B');
r4UseKey('A', 'r04-key-a');
r4MutateDraft($db, $owner, function (array &$body): void {
    $body['design']['artwork']['logoLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-light.png'];
});
[, $genPlay] = r4Publish($db, $owner, 'play');
r4MutateDraft($db, $owner, function (array &$body): void {
    $body['design']['artwork']['logoLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/logo-light.png'];
});
r4UseKey('B', 'r04-key-b');
[, $genDevU] = r4Publish($db, $owner, 'dev');
m3WithdrawAsset($db, $owner, 'bundled:assets/brand/ramadan-logo-light.png', 'r04 withdraw play-only asset');
$playAfter = r4Feed($db, 'play');
$devAfter = r4Feed($db, 'dev');
r4check($playAfter['status'] === 404, 'L play release referencing withdrawn asset blocked');
r4check($devAfter['status'] === 200 && $devAfter['generation'] === $genDevU, 'L unrelated valid dev release remains served');
// Unrelated key revocation also leaves the other channel intact.
m3KeySetStatus($db, $owner, 'r04-key-a', 'revoked');
r4check(r4Feed($db, 'play')['status'] === 404 && r4Feed($db, 'dev')['status'] === 200, 'L revoking one channel key leaves other release unaffected');

/* O rollback refuses withdrawn assets and never restores revoked key signatures. */
[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
r4MutateDraft($db, $owner, function (array &$body): void {
    $body['design']['artwork']['logoLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-light.png'];
});
[, $genOldWithdrawn] = r4Publish($db, $owner);
r4MutateDraft($db, $owner, function (array &$body): void {
    $body['design']['artwork']['logoLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/logo-light.png'];
});
[, $genNewSafe] = r4Publish($db, $owner);
m3WithdrawAsset($db, $owner, 'bundled:assets/brand/ramadan-logo-light.png', 'r04 rollback withdrawal');
r4reject(fn () => m3RollbackTo($db, $owner, $genOldWithdrawn, 'r04 rollback withdrawn'), 'withdrawn');
r4check(m3ReleaseRow($db, $genNewSafe)['status'] === 'published' && r4Feed($db)['generation'] === $genNewSafe, 'O refused rollback keeps active release');

[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
[, $genKeyA] = r4Publish($db, $owner);
m3RotateKey($db, $owner, 'r04-key-a', 'r04-key-b', $r4Keys['B']['public']);
m3KeySetStatus($db, $owner, 'r04-key-a', 'revoked');
r4UseKey('B', 'r04-key-b');
$rollbackFromRevoked = m3RollbackTo($db, $owner, $genKeyA, 'r04 rollback from revoked-key target');
$genNewKey = (int) $rollbackFromRevoked['release']['generation'];
r4check($rollbackFromRevoked['release']['key_id'] === 'r04-key-b', 'O rollback signs with current active key, not revoked key');
r4check(m3KeyRow($db, 'r04-key-a')['status'] === 'revoked' && r4Feed($db)['generation'] === $genNewKey, 'O revoked key stays revoked and new generation served');
// With no active signer left, rollback fails rather than restoring old signature.
m3KeySetStatus($db, $owner, 'r04-key-b', 'revoked');
r4reject(fn () => m3RollbackTo($db, $owner, $genNewKey, 'r04 no active signer'), 'active registered public key');

/* Q corrupt or incomplete release metadata fails safely. */
[$db, $owner] = r4Fixture();
r4Register($db, $owner, 'r04-key-a', 'A');
[, $genQ] = r4Publish($db, $owner);
$rowQ = m3ReleaseRow($db, $genQ);
$db->prepare('UPDATE m3_releases SET payload_json=? WHERE generation=?')->execute(['{"broken":true}', $genQ]);
r4check(r4Feed($db)['status'] === 404, 'Q corrupt payload metadata fails safely');
$db->prepare('UPDATE m3_releases SET payload_json=?, manifest_json=? WHERE generation=?')->execute([$rowQ['payload_json'], $rowQ['manifest_json'] . ' ', $genQ]);
r4check(r4Feed($db)['status'] === 404, 'Q tampered manifest metadata fails safely');
$db->prepare('UPDATE m3_releases SET manifest_json=?, payload_sha256=? WHERE generation=?')->execute([$rowQ['manifest_json'], str_repeat('0', 64), $genQ]);
r4check(r4Feed($db)['status'] === 404, 'Q payload digest mismatch fails safely');
$db->prepare('UPDATE m3_releases SET payload_sha256=?, manifest_sha256=? WHERE generation=?')->execute([$rowQ['payload_sha256'], str_repeat('1', 64), $genQ]);
r4check(r4Feed($db)['status'] === 404, 'Q manifest digest mismatch fails safely');

echo "M3-R04 delivery eligibility checks passed (" . $r4Count . " checks across A-T)\n";
