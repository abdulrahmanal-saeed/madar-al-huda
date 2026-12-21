<?php
declare(strict_types=1);

/*
 * M3 core checks. Synthetic SQLite + isolated temporary RSA test keys only.
 * No production keys, network, files in the repository, or real data.
 */

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m3.php';

function m3check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function m3reject(callable $work, string $needle = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($needle !== '' && !str_contains($error->getMessage(), $needle)) {
            throw new RuntimeException('Rejected for the wrong reason: ' . $error->getMessage() . ' (wanted "' . $needle . '")');
        }
        return;
    }
    throw new RuntimeException('Expected rejection' . ($needle !== '' ? ' containing "' . $needle . '"' : ''));
}

function m3Fixture(): array
{
    $db = hdb();
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
    $draft = ['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]];
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')->execute([encode($draft)]);
    $owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
    $editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
    return [$db, $owner, $editor];
}

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
putenv('MADAR_M3=0');
m3check(!m3Enabled(), 'M3 is disabled by default');
putenv('MADAR_M3=1');
m3check(m3Enabled(), 'M3 enabled only through MADAR_M3=1');
m3check(m3CanonicalJson(['b' => 1, 'a' => ['z' => true, 'y' => null]]) === '{"a":{"y":null,"z":true},"b":1}', 'canonical JSON sorts object keys compactly');
m3check(m3CanonicalJson([3, 1, 2]) === '[3,1,2]', 'canonical JSON keeps list order');

[$db, $owner, $editor] = m3Fixture();
m3reject(fn () => m3RegisterKey($db, $editor, 'editor-key', ''), 'Not allowed');
m3reject(fn () => m3AdminAction($db, $editor, 'm3_release', 'm3_home_reset'), 'Not allowed');

// Generate an isolated test-only RSA key in the temp directory; never in the repo.
$dir = sys_get_temp_dir() . '/madar-m3-test-' . bin2hex(random_bytes(5));
if (!mkdir($dir, 0700) && !is_dir($dir)) throw new RuntimeException('Cannot create temp key dir');
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $file) @unlink($file);
    @rmdir($dir);
});
$opensslConfig = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $candidate) {
    if ($candidate !== '' && is_file($candidate)) { $opensslConfig = $candidate; break; }
}
$m3TestKey = static function () use ($opensslConfig): array {
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    if ($opensslConfig !== null) $options['config'] = $opensslConfig;
    $resource = openssl_pkey_new($options);
    if ($resource === false) throw new RuntimeException('FAILED: isolated RSA test key generated');
    $private = '';
    if (!openssl_pkey_export($resource, $private, null, $opensslConfig !== null ? ['config' => $opensslConfig] : null)) {
        throw new RuntimeException('FAILED: isolated RSA test key export');
    }
    return [$resource, $private, (string) openssl_pkey_get_details($resource)['key']];
};
[$res, $privatePem, $publicPem] = $m3TestKey();
$keyFile = $dir . '/signing-test.pem';
file_put_contents($keyFile, $privatePem, LOCK_EX);
chmod($keyFile, 0600);
putenv('MADAR_M3_SIGNING_KEY=' . $keyFile);

m3reject(fn () => m3RegisterKey($db, $owner, 'bad', $privatePem), 'public key only');
$key = m3RegisterKey($db, $owner, 'test-key-2026a', $publicPem, 'active', null, null, 'synthetic test key');
m3check($key['status'] === 'active' && strlen((string) $key['jwk']['n']) > 300, 'public JWK stored, private key never stored');
m3check(!str_contains((string) $key['public_jwk'], 'PRIVATE'), 'key row contains no private material');
$signer = m3ResolveSigner($db);
m3check($signer[0] === 'test-key-2026a', 'signer matches active registered public key');

// A second isolated key lets rotation be exercised, then the old key is retired.
[$res2, $privatePem2, $publicPem2] = $m3TestKey();
file_put_contents($dir . '/next.pem', $privatePem2, LOCK_EX);
$rotated = m3RotateKey($db, $owner, 'test-key-2026a', 'test-key-2026b', $publicPem2);
m3check($rotated['old']['status'] === 'retired' && $rotated['new']['status'] === 'active', 'key rotation retires old and activates new');
putenv('MADAR_M3_SIGNING_KEY=' . $dir . '/next.pem');
m3check(m3ResolveSigner($db)[0] === 'test-key-2026b', 'rotated signer resolves to new active key');
putenv('MADAR_M3_SIGNING_KEY=' . $keyFile);
putenv('MADAR_M3_SIGNING_KEY_ID=test-key-2026a');
m3reject(fn () => m3ResolveSigner($db), 'active registered public key');
putenv('MADAR_M3_SIGNING_KEY_ID');
// Reactivate old key for the main flow (rotation semantics already proved).
m3KeySetStatus($db, $owner, 'test-key-2026a', 'active');
m3KeySetStatus($db, $owner, 'test-key-2026b', 'retired');

// Prepare and inspect baseline draft parity.
m3Prepare($db);
m3check(m3Draft($db)['revision'] === 1, 'fresh M3 draft starts at revision 1');
m3Tables($db); // additive/idempotent rerun
m3check(m3Draft($db)['revision'] === 1, 'tables migration is idempotent and preserves draft');
$defaultPayload = m3BuildPayload($db, m3Draft($db)['body'], 1, false);
$profileCount = 0;
$roleCount = 0;
foreach ($defaultPayload['design']['light']['palettes'] as $palette) {
    $profileCount++;
    $roleCount += count($palette);
}
m3check($profileCount === 6 && $roleCount === 228, 'compiled light pair carries 6x38=228 colour values');
$darkRoles = 0;
foreach ($defaultPayload['design']['dark']['palettes'] as $palette) $darkRoles += count($palette);
m3check($darkRoles === 228, 'compiled dark pair carries 6x38=228 colour values');
$legacy = $defaultPayload['appearance']['palettes']['profiles'];
m3check(count($legacy) === 6 && array_sum(array_map('count', $legacy)) === 228, 'legacy palette projection round-trips 228 profile-role values');
m3check($defaultPayload['design']['mergedProfiles'] === $legacy, 'old and new feed formats share the same 228 values');
m3check($defaultPayload['design']['enabled'] === false && $defaultPayload['home']['enabled'] === false, 'bundled defaults keep legacy rendering parity');
m3check(count($defaultPayload['design']['light']['palettes']['regular-light']) === 38 && array_key_exists('splash', $defaultPayload['design']['light']['palettes']['regular-light']), 'splash surround role is present');

// Invalid draft rejection.
$draft = m3Draft($db);
$body = $draft['body'];
$bad = $body;
$bad['design']['tokens']['typography']['uiFont'] = 'https://evil.example/font.ttf';
m3reject(fn () => m3ValidateDraft($bad, $db), 'bundled font');
$bad = $body;
$bad['design']['tokens']['baseTextScale'] = 126;
m3reject(fn () => m3ValidateDraft($bad, $db), 'out of range');
$bad = $body;
$bad['design']['splash']['skippable'] = false;
m3reject(fn () => m3ValidateDraft($bad, $db), 'skippable');
$bad = $body;
$bad['home']['sections'][0]['component'] = 'remote_webview';
m3reject(fn () => m3ValidateDraft($bad, $db), 'unregistered component');
$bad = $body;
$bad['home']['shortcuts'][0]['route'] = '/admin';
m3reject(fn () => m3ValidateDraft($bad, $db), 'unavailable destination');
$bad = $body;
$bad['home']['shortcuts'][0]['route'] = 'https://evil.example/';
m3reject(fn () => m3ValidateDraft($bad, $db), 'unavailable destination');
$bad = $body;
$bad['home']['cards'] = [[
    'id' => 'hero-card', 'slot' => 'banner', 'title' => ['ar' => 'خبر', 'en' => 'News'],
    'body' => ['ar' => '', 'en' => ''], 'asset' => ['kind' => 'bundled', 'asset' => 'assets/brand/unknown.png'],
    'route' => '/home', 'visible' => true, 'expiresAt' => null,
]];
m3reject(fn () => m3ValidateDraft($bad, $db), 'unapproved bundled asset');
$bad = $body;
$bad['features']['flags']['javascript'] = true;
m3reject(fn () => m3ValidateDraft($bad, $db), 'Unknown feature');
$bad = $body;
$bad['updatePolicy']['playOnly'] = false;
m3reject(fn () => m3ValidateDraft($bad, $db), 'Play-only');
$bad = $body;
$bad['features']['maintenance'] = [[
    'id' => 'bad-window', 'scope' => 'feature', 'target' => 'search', 'startAt' => 100, 'endAt' => 50,
    'channels' => ['play'], 'platforms' => ['android'], 'minBuild' => 0, 'maxBuild' => null,
    'cohortPercent' => 100, 'message' => ['ar' => 'صيانة', 'en' => 'Maintenance'],
]];
m3reject(fn () => m3ValidateDraft($bad, $db), 'window is empty');

// Home editor via admin actions: move, title, hide/restore, duplicate allowed only, reset.
$_POST = ['item' => 'featured_card', 'direction' => 'up'];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_move');
$afterMove = m3Draft($db)['body']['home'];
m3check($afterMove['enabled'] === true && array_search('featured_card', array_column($afterMove['sections'], 'id'), true) < array_search('dua_of_day', array_column($afterMove['sections'], 'id'), true), 'Home section moved and custom mode enabled in draft');
$_POST = ['item' => 'header', 'title_ar' => 'صباح الخير', 'title_en' => 'Good morning'];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_title');
$_POST = ['item' => 'web_banner'];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_toggle');
m3check(m3Draft($db)['body']['home']['sections'][0]['title']['en'] === 'Good morning', 'Home title override saved');
m3check(array_column(m3Draft($db)['body']['home']['sections'], 'visible', 'id')['web_banner'] === false, 'Home section hidden');
$_POST = ['item' => 'header'];
m3reject(fn () => m3AdminAction($db, $owner, 'm3_release', 'm3_home_duplicate'), 'cannot be duplicated');
$_POST = ['item' => 'library_promo'];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_duplicate');
$dupIds = array_column(m3Draft($db)['body']['home']['sections'], 'id');
m3check(count(array_filter($dupIds, fn ($id) => str_starts_with($id, 'library_promo'))) === 2, 'allowed Home section duplicated');
$_POST = ['item' => 'library_promo-copy-000000'];
// Duplicate ids are forbidden from direct list import.
$badList = m3Draft($db)['body']['home']['sections'];
$badList[] = $badList[0];
$_POST = ['list_kind' => 'sections', 'list_json' => encode($badList)];
m3reject(fn () => m3AdminAction($db, $owner, 'm3_release', 'm3_home_list_save'), 'invalid or duplicated');
$_POST = ['list_kind' => 'cards', 'list_json' => encode([[
    'id' => 'approved-card', 'slot' => 'banner', 'title' => ['ar' => 'بطاقة', 'en' => 'Card'],
    'body' => ['ar' => 'نص', 'en' => 'Text'], 'asset' => ['kind' => 'bundled', 'asset' => 'assets/brand/logo-light.png'],
    'route' => '/library/hadith', 'visible' => true, 'expiresAt' => null,
]])];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_list_save');
m3check(m3Draft($db)['body']['home']['cards'][0]['route'] === '/library/hadith', 'approved Home card and action saved');
$_POST = ['list_kind' => 'cards', 'list_json' => '[]'];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_list_save');
$_POST = [];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_reset');
m3check(m3Draft($db)['body']['home']['enabled'] === false, 'Home reset returns to bundled parity');
m3check(m3Draft($db)['body']['home']['sections'] === m3DefaultHomeSections(), 'Home reset restores default section order');
$_POST = ['list_kind' => 'tabs', 'list_json' => encode(['library', 'home', 'adhkar', 'academy', 'quran'])];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_list_save');
m3check(m3Draft($db)['body']['home']['tabs'] === ['library', 'home', 'adhkar', 'academy', 'quran'], 'bottom tab order saved in draft');
$_POST = ['list_kind' => 'tabs', 'list_json' => encode(['home', 'home', 'adhkar', 'academy', 'quran'])];
m3reject(fn () => m3AdminAction($db, $owner, 'm3_release', 'm3_home_list_save'), 'permutation');
$_POST = ['list_kind' => 'tabs', 'list_json' => encode(m3DefaultHomeTabs())];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_list_save');
$_POST = [];

// Paired themes from M2 compiled defaults.
$pair = m3PairCreate($db, $owner, 'زوج تجريبي', 'Test pair', 'compiled-regular-light', 'compiled-regular-dark');
m3reject(fn () => m3PairCreate($db, $owner, 'خطأ', 'Wrong', 'compiled-regular-dark', 'compiled-regular-light'), 'light profile');
$activated = m3PairActivate($db, $owner, $pair['id']);
m3check($activated['draft']['body']['design']['pairId'] === $pair['id'] && $activated['draft']['body']['design']['enabled'] === true, 'new paired theme selected in draft');
$payloadPair = m3BuildPayload($db, m3Draft($db)['body'], 2, false);
m3check($payloadPair['design']['pairId'] === $pair['id'] && count($payloadPair['design']['light']['palettes']) === 6, 'pair payload keeps light/dark documents');
$deactivated = m3PairDeactivate($db, $owner);
m3check($deactivated['body']['design']['pairId'] === null && m3BuildPayload($db, $deactivated['body'], 2, false)['design']['pairId'] === 'compiled-default', 'deactivate falls back to one bundled default pair');
$pair2 = m3PairCreate($db, $owner, 'زوج ثان', 'Second pair', 'compiled-regular-light', 'compiled-regular-dark');
m3PairActivate($db, $owner, $pair2['id']);
m3reject(fn () => m3WithdrawAsset($db, $owner, 'bad key'), 'Invalid withdrawn asset');

// Controls: flags, emergency disable, scoped maintenance, update policy, search gates, rollout.
$control = m3Draft($db)['body'];
$control['features'] = [
    'flags' => ['search' => false, 'radio' => true],
    'emergencyDisabled' => ['qibla'],
    'maintenance' => [[
        'id' => 'prayer-service', 'scope' => 'feature', 'target' => 'prayer', 'startAt' => 1000, 'endAt' => 2000,
        'channels' => ['play'], 'platforms' => ['android'], 'minBuild' => 2, 'maxBuild' => 10,
        'cohortPercent' => 25, 'message' => ['ar' => 'صيانة مؤقتة', 'en' => 'Temporary maintenance'],
    ]],
];
$control['updatePolicy'] = [
    'playOnly' => true, 'minSupportedBuild' => 3, 'recommendedBuild' => 4,
    'mandatoryFrom' => 1800000000, 'expiresAt' => 1900000000, 'offlineGraceHours' => 24,
];
$control['search'] = ['hiddenIds' => ['hadith-hidden-1'], 'withdrawnIds' => ['article-withdrawn-1']];
$control['rollout'] = ['campaign' => 'pilot-2026', 'percent' => 25];
$saved = m3SaveDraft($db, $owner, $control, m3Draft($db)['revision'], 'controls test');
$controlsPayload = m3BuildPayload($db, $saved['body'], 2, false);
m3check($controlsPayload['features']['flags']['search'] === false && $controlsPayload['features']['emergencyDisabled'][0] === 'qibla', 'feature flags and emergency disable preserved in payload');
m3check($controlsPayload['features']['maintenance'][0]['target'] === 'prayer' && $controlsPayload['features']['maintenance'][0]['endAt'] === 2000, 'scoped maintenance preserved');
m3check($controlsPayload['updatePolicy']['playOnly'] === true && $controlsPayload['updatePolicy']['offlineGraceHours'] === 24, 'Play-only update policy preserved');
m3check($controlsPayload['search']['withdrawnIds'] === ['article-withdrawn-1'] && $controlsPayload['rollout']['percent'] === 25, 'search gates and rollout preserved');
m3reject(fn () => m3SaveDraft($db, $owner, $saved['body'], 1, 'stale'), 'revision conflict');

// Signed release lifecycle: stage is not public, activation publishes, ETag/304, wrong channel/build denied.
m3reject(fn () => m3CreateRelease($db, $editor, 'play', 'android'), 'Not allowed');
$env = m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'first staged release');
$gen1 = (int) $env['release']['generation'];
m3check($gen1 === 1 && $env['release']['status'] === 'staged', 'first signed release staged');
m3check(m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1])['status'] === 404, 'staged release is not served');
$manifest = $env['envelope']['manifest'];
$keyRow = m3KeyRow($db, 'test-key-2026a');
m3check(m3VerifyBytes(m3CanonicalJson($manifest), $env['envelope']['signature'], $keyRow['jwk']), 'release manifest verifies with pinned public key');
m3check(hash('sha256', m3CanonicalJson($env['envelope']['payload'])) === $manifest['payloadSha256'], 'payload digest matches canonical payload');
$tampered = $manifest;
$tampered['generation'] = 99;
m3check(!m3VerifyBytes(m3CanonicalJson($tampered), $env['envelope']['signature'], $keyRow['jwk']), 'tampered manifest fails signature');
$wrongKey = m3KeyRow($db, 'test-key-2026b');
m3check(!m3VerifyBytes(m3CanonicalJson($manifest), $env['envelope']['signature'], $wrongKey['jwk']), 'wrong pinned key fails signature');
m3check(count($manifest['requiredCapabilities']) >= 10 && in_array('renderer-flutter-v1', $manifest['requiredCapabilities'], true), 'manifest declares renderer and required capabilities');
m3reject(fn () => m3ActivateRelease($db, $owner, 999), 'not found');
$active1 = m3ActivateRelease($db, $owner, $gen1, 'activate first');
m3check($active1['release']['status'] === 'published', 'staged release activated');
$feed = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1]);
m3check($feed['status'] === 200 && $feed['generation'] === $gen1, 'published release served');
$etag = $feed['headers']['ETag'];
$notModified = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1], $etag);
m3check($notModified['status'] === 304 && $notModified['body'] === '', 'matching ETag returns 304');
m3check(m3ConfigResponse($db, ['channel' => 'dev', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1])['status'] === 404, 'channel isolation: dev cannot read play release');
m3check(m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'web', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1])['status'] === 404, 'platform isolation');
m3check(m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 0, 'schema' => 1])['status'] === 404, 'minimum build compatibility enforced');
m3check(m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 0])['status'] === 404, 'invalid schema rejected');

// New generation with active pair and custom Home; activate then rollback through higher generation.
$_POST = ['item' => 'quick_access', 'direction' => 'up'];
m3AdminAction($db, $owner, 'm3_release', 'm3_home_move');
$_POST = [];
$env2 = m3CreateRelease($db, $owner, 'play', 'android', 2, 5, 'second release');
$gen2 = (int) $env2['release']['generation'];
m3check($gen2 === 2, 'generation increases monotonically');
m3ActivateRelease($db, $owner, $gen2);
$feed2 = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1]);
m3check($feed2['status'] === 200 && $feed2['generation'] === $gen2, 'new generation replaces active pointer');
m3check(m3ReleaseRow($db, $gen1)['status'] === 'superseded', 'old generation retained as superseded');
$rollback = m3RollbackTo($db, $owner, $gen1, 'rollback to first');
$gen3 = (int) $rollback['release']['generation'];
m3check($gen3 === 3 && $gen3 > $gen2 && $rollback['release']['status'] === 'published', 'rollback activates a fresh higher generation');
$payload3 = $rollback['envelope']['payload'];
$payload1 = $env['envelope']['payload'];
$p3 = $payload3;
$p1 = $payload1;
unset($p3['generation'], $p1['generation']);
m3check(m3CanonicalJson($p3) === m3CanonicalJson($p1), 'rollback projection equals the earlier payload without changing the binary');
m3check($rollback['envelope']['manifest']['generation'] === $gen3 && m3VerifyBytes(m3CanonicalJson($rollback['envelope']['manifest']), $rollback['envelope']['signature'], $keyRow['jwk']), 'rollback manifest is freshly signed at the higher generation');
m3reject(fn () => m3ActivateRelease($db, $owner, $gen1, 'replay'), 'staged');
$replay = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1]);
m3check($replay['generation'] === $gen3, 'active feed stays at newest generation');

// Revoked key cannot activate a staged release.
$env4 = m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'staged before key revoke');
$gen4 = (int) $env4['release']['generation'];
m3KeySetStatus($db, $owner, 'test-key-2026a', 'revoked');
m3reject(fn () => m3ActivateRelease($db, $owner, $gen4), 'revoked');
m3reject(fn () => m3CreateRelease($db, $owner, 'play', 'android'), 'active registered public key');
// Register the same isolated public key under a fresh id so rollback signs with a current active key.
$keyC = m3RegisterKey($db, $owner, 'test-key-2026c', $publicPem, 'active', null, null, 'post-revocation replacement');
putenv('MADAR_M3_SIGNING_KEY_ID=test-key-2026c');
m3check(m3ResolveSigner($db)[0] === 'test-key-2026c', 'replacement signer resolves');
m3reject(fn () => m3KeySetStatus($db, $owner, 'test-key-2026a', 'active'), 'cannot be reinstated');

// Rollback to a withdrawn asset (logoLight is in payload defaults) is refused.
m3WithdrawAsset($db, $owner, 'bundled:assets/brand/logo-light.png', 'synthetic rights withdrawal');
m3reject(fn () => m3RollbackTo($db, $owner, $gen2, 'withdrawn'), 'withdrawn asset');
m3check(m3ReleaseRow($db, $gen3)['status'] === 'published', 'refused rollback keeps the active release');

// Private preview token: owner-session bound, no-store/noindex, snapshot revision, expiry/revoke.
$artworkAfterWithdrawal = m3Draft($db)['body']['design']['artwork'];
$artworkAfterWithdrawal['logoLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-light.png'];
$_POST = ['artwork_json' => encode($artworkAfterWithdrawal)];
m3AdminAction($db, $owner, 'm3_release', 'm3_design_artwork_save');
$_POST = [];
$currentRev = m3Draft($db)['revision'];
$preview = m3CreatePreviewToken($db, $owner, $currentRev);
m3check(strlen($preview['token']) === 48 && $preview['expiresAt'] > time(), 'preview token issued with short expiry');
$stored = $db->query('SELECT token_hash FROM m3_preview_tokens ORDER BY created_at DESC LIMIT 1')->fetchColumn();
m3check($stored === hash('sha256', $preview['token']) && $stored !== $preview['token'], 'preview token stored hashed only');
$presp = m3PreviewResponse($db, $preview['token'], $owner);
m3check($presp['status'] === 200 && str_contains($presp['headers']['Cache-Control'], 'no-store') && str_contains($presp['headers']['X-Robots-Tag'], 'noindex'), 'authorized preview is private and non-indexable');
$pbody = json_decode($presp['body'], true, 64, JSON_THROW_ON_ERROR);
m3check($pbody['preview'] === true && $pbody['signature'] === null && $pbody['payload']['preview'] === true && $pbody['payload']['generation'] === 0 && $pbody['manifest']['draftRevision'] === $currentRev, 'preview envelope is isolated from published generations');
m3check(m3PreviewResponse($db, $preview['token'], null)['status'] === 403, 'preview denied without owner session');
m3check(m3PreviewResponse($db, $preview['token'], $editor)['status'] === 403, 'preview denied for editor');
m3check(m3PreviewResponse($db, str_repeat('a', 48), $owner)['status'] === 403, 'unknown preview token denied');
m3check(m3RevokePreviewToken($db, $owner, $preview['token']), 'preview token revoked');
m3check(m3PreviewResponse($db, $preview['token'], $owner)['status'] === 403, 'revoked preview token denied');
$expired = m3CreatePreviewToken($db, $owner, $currentRev);
$db->prepare('UPDATE m3_preview_tokens SET expires_at=? WHERE token_hash=?')->execute([time() - 1, hash('sha256', $expired['token'])]);
m3check(m3PreviewResponse($db, $expired['token'], $owner)['status'] === 403, 'expired preview token denied');

// Audit events are present and append-only M1 triggers remain active.
m3check((int) $db->query('SELECT COUNT(*) FROM m2_events WHERE action LIKE "m3.%"')->fetchColumn() >= 5, 'M3 writes are audited through M2 event log');
m3reject(fn () => $db->exec('DELETE FROM m1_log'), 'append-only');

// Disabled module cannot serve or authorize.
putenv('MADAR_M3=0');
m3check(m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1])['status'] === 404, 'disabled M3 feed hidden');
m3check(!allowedAction($owner, 'm3_release_create', 'm3_release'), 'disabled M3 action denied');
putenv('MADAR_M3=1');

echo "M3 core checks passed (signed config, Home editor, controls, rollback, preview, audit)\n";
