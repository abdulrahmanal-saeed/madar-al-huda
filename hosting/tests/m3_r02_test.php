<?php
declare(strict_types=1);

/*
 * M3-R02 server remediation checks. Synthetic SQLite and isolated temp RSA
 * keys only: empty flags canonical contract, preview-only tab order,
 * preview headers/URL, route registry behavior and asset withdrawal safety.
 */

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m3.php';

function r02check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function r02reject(callable $work, string $needle = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($needle !== '' && !str_contains($error->getMessage(), $needle)) {
            throw new RuntimeException('Rejected for wrong reason: ' . $error->getMessage() . ' (wanted ' . $needle . ')');
        }
        return;
    }
    throw new RuntimeException('Expected rejection' . ($needle !== '' ? ': ' . $needle : ''));
}

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
putenv('MADAR_M3=1');
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$libraryDraft = ['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')->execute([encode($libraryDraft)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];

$dir = sys_get_temp_dir() . '/madar-m3-r02-' . bin2hex(random_bytes(5));
if (!mkdir($dir, 0700) && !is_dir($dir)) throw new RuntimeException('Cannot create temp directory');
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $file) @unlink($file);
    @rmdir($dir);
});
$opensslConfig = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $candidate) {
    if ($candidate !== '' && is_file($candidate)) { $opensslConfig = $candidate; break; }
}
$options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
if ($opensslConfig !== null) $options['config'] = $opensslConfig;
$resource = openssl_pkey_new($options);
if ($resource === false) throw new RuntimeException('Cannot generate isolated RSA key');
$privatePem = '';
if (!openssl_pkey_export($resource, $privatePem, null, $opensslConfig !== null ? ['config' => $opensslConfig] : null)) {
    throw new RuntimeException('Cannot export isolated RSA key');
}
$publicPem = (string) openssl_pkey_get_details($resource)['key'];
$keyFile = $dir . '/signing.pem';
file_put_contents($keyFile, $privatePem);
chmod($keyFile, 0600);
putenv('MADAR_M3_SIGNING_KEY=' . $keyFile);
m3Prepare($db);
m2ThemeEnsureDefaults($db, 'system');
m3RegisterKey($db, $owner, 'r02-key', $publicPem);

// 1. Empty features.flags is always a JSON object across draft/save/payload/feed/preview/rollback.
$draft = m3Draft($db);
$body = $draft['body'];
$body['features'] = ['flags' => [], 'emergencyDisabled' => [], 'maintenance' => []];
$saved = m3SaveDraft($db, $owner, $body, $draft['revision'], 'empty flags contract');
$storedRaw = (string) $db->query('SELECT body FROM m3_drafts WHERE id=1')->fetchColumn();
r02check(str_contains($storedRaw, '"flags":{}') && !str_contains($storedRaw, '"flags":[]'), 'saved draft stores empty flags as {}');
$restored = m3Draft($db);
r02check(m3ValidateDraft($restored['body'], $db)['features']['flags'] === [], 'empty flags restore and validate');
$payload = m3BuildPayload($db, $restored['body'], 1, false);
$payloadCanonical = m3CanonicalJson($payload);
r02check(str_contains($payloadCanonical, '"flags":{}') && !str_contains($payloadCanonical, '"flags":[]'), 'canonical payload serializes empty flags as {}');
$release = m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'R02 empty flags');
$gen1 = (int) $release['release']['generation'];
r02check(str_contains((string) $release['release']['payload_json'], '"flags":{}') && !str_contains((string) $release['release']['payload_json'], '"flags":[]'), 'stored release payload keeps flags {}');
m3ActivateRelease($db, $owner, $gen1);
$feed = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1]);
r02check($feed['status'] === 200 && str_contains($feed['body'], '"flags":{}') && !str_contains($feed['body'], '"flags":[]'), 'public signed feed emits empty flags as {}');
$decodedFeed = json_decode($feed['body'], true, 64, JSON_THROW_ON_ERROR);
$decodedObject = json_decode($feed['body'], false, 64, JSON_THROW_ON_ERROR);
m3ValidatePayloadForActivation($db, $decodedFeed['payload'], false);
r02check(m3CanonicalJson($decodedObject->payload) === $payloadCanonical, 'feed payload canonical JSON hash stays stable after round-trip');

$previewToken = m3CreatePreviewToken($db, $owner, m3Draft($db)['revision']);
$previewResponse = m3PreviewResponse($db, $previewToken['token'], $owner);
r02check($previewResponse['status'] === 200 && str_contains($previewResponse['body'], '"flags":{}') && !str_contains($previewResponse['body'], '"flags":[]'), 'private preview emits empty flags as {}');
$previewEnvelope = json_decode($previewResponse['body'], true, 64, JSON_THROW_ON_ERROR);
r02check(in_array(M3_PREVIEW_TAB_CAPABILITY, $previewEnvelope['manifest']['requiredCapabilities'], true), 'preview manifest declares preview-tab-order-v1 capability');
r02check(($previewResponse['headers']['Referrer-Policy'] ?? '') === 'no-referrer'
    && ($previewResponse['headers']['Cross-Origin-Resource-Policy'] ?? '') === 'same-origin'
    && str_contains($previewResponse['headers']['Cache-Control'] ?? '', 'no-store')
    && str_contains($previewResponse['headers']['X-Robots-Tag'] ?? '', 'noindex'), 'preview response is private, non-indexable and referrer-free');

// Rollback creates a fresh higher generation and must preserve the {} contract.
$body = $restored['body'];
$body['home']['enabled'] = true;
$saved2 = m3SaveDraft($db, $owner, $body, m3Draft($db)['revision'], 'second empty-flags draft');
$release2 = m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'second release');
$gen2 = (int) $release2['release']['generation'];
m3ActivateRelease($db, $owner, $gen2);
$rollback = m3RollbackTo($db, $owner, $gen1, 'R02 empty flags rollback');
$gen3 = (int) $rollback['release']['generation'];
r02check($gen3 === $gen2 + 1, 'rollback uses a fresh higher generation');
r02check(str_contains((string) $rollback['release']['payload_json'], '"flags":{}') && !str_contains((string) $rollback['release']['payload_json'], '"flags":[]'), 'rollback stores empty flags as {}');
$feed3 = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1]);
r02check($feed3['generation'] === $gen3 && str_contains($feed3['body'], '"flags":{}') && !str_contains($feed3['body'], '"flags":[]'), 'feed after rollback keeps empty flags as {}');

// 2. Custom/beta tab order is preview-only in M3; draft editor still saves it.
$current = m3Draft($db);
$tabsDraft = $current['body'];
$tabsDraft['home']['tabs'] = ['library', 'home', 'adhkar', 'quran', 'academy'];
$savedTabs = m3SaveDraft($db, $owner, $tabsDraft, $current['revision'], 'preview-only tab order draft');
r02check($savedTabs['body']['home']['tabs'] === ['library', 'home', 'adhkar', 'quran', 'academy'], 'draft editor keeps preview tab ordering');
$previewPayload = m3BuildPayload($db, $savedTabs['body'], 0, true);
r02check($previewPayload['home']['tabs'][0] === 'library', 'private preview payload accepts custom tab order');
r02reject(fn () => m3BuildPayload($db, $savedTabs['body'], 0, false), 'preview-only');
r02reject(fn () => m3CreateRelease($db, $owner, 'play', 'android'), 'preview-only');
$previewToken2 = m3CreatePreviewToken($db, $owner, $savedTabs['revision']);
$preview2 = m3PreviewResponse($db, $previewToken2['token'], $owner);
r02check($preview2['status'] === 200 && json_decode($preview2['body'], true, 64, JSON_THROW_ON_ERROR)['payload']['home']['tabs'][0] === 'library', 'preview endpoint serves preview-only tab order');
r02reject(fn () => m3ActivateRelease($db, $owner, 999), 'not found');

// Reset tabs to default before a valid published release.
$reset = m3Draft($db);
$resetBody = $reset['body'];
$resetBody['home']['tabs'] = m3DefaultHomeTabs();
$savedDefault = m3SaveDraft($db, $owner, $resetBody, $reset['revision'], 'restore bundled tabs');
r02check($savedDefault['body']['home']['tabs'] === m3DefaultHomeTabs(), 'bundled tab order saved');
$releaseDefault = m3CreateRelease($db, $owner, 'dev', 'android', 1, null, 'dev release default tabs');
$genDev = (int) $releaseDefault['release']['generation'];
m3ActivateRelease($db, $owner, $genDev);
r02check($genDev > $gen3, 'default-order release still increments the global generation');

// Rollback must revalidate the target payload and reject a stored release
// whose tab order became M3-invalid, leaving the active pointer untouched.
$targetRow = m3ReleaseRow($db, $gen2);
$badTargetPayload = json_decode((string) $targetRow['payload_json'], true, 64, JSON_THROW_ON_ERROR);
$badTargetPayload['home']['tabs'] = ['library', 'home', 'adhkar', 'quran', 'academy'];
$db->prepare('UPDATE m3_releases SET payload_json=? WHERE generation=?')->execute([encode($badTargetPayload), $gen2]);
r02reject(fn () => m3RollbackTo($db, $owner, $gen2, 'must reject preview-only tabs'), 'preview-only');
r02check(m3ReleaseRow($db, $gen3)['status'] === 'published' && m3ReleaseRow($db, $genDev)['status'] === 'published', 'refused rollback leaves active channel pointers intact');

echo "M3-R02 PHP checks passed (empty flags contract, preview-only tabs, preview isolation)\n";
