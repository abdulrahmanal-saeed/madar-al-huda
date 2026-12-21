<?php
declare(strict_types=1);

/*
 * Seeds an isolated copy of the real admin for the local private-preview E2E:
 * synthetic owner + TOTP, baseline signed published release, and a custom draft
 * used only by private preview. All files live in the temp site passed by the
 * test; no repository/production data or keys are touched.
 */

if (($argv[1] ?? '') === '') {
    fwrite(STDERR, "usage: php m3_preview_fixture.php <site-dir>\n");
    exit(2);
}
$site = rtrim((string) $argv[1], "/\\");
$admin = $site . '/admin';
$temp = dirname($site);
$keyFile = $temp . '/preview-signing.pem';

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
putenv('MADAR_M3=1');
putenv('MADAR_M3_SIGNING_KEY=' . $keyFile);

require_once $admin . '/hadith-package.php';
require_once $admin . '/hadith-agent.php';
require_once $admin . '/content.php';
require_once $admin . '/sections.php';
require_once $admin . '/library-media.php';
require_once $admin . '/storage.php';
require_once $admin . '/account.php';
require_once $admin . '/agent.php';
require_once $admin . '/m2.php';
require_once $admin . '/m3.php';

$opensslConfig = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $candidate) {
    if ($candidate !== '' && is_file($candidate)) { $opensslConfig = $candidate; break; }
}
$options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
if ($opensslConfig !== null) $options['config'] = $opensslConfig;
$resource = openssl_pkey_new($options);
if ($resource === false) throw new RuntimeException('Cannot generate isolated preview RSA key');
$privatePem = '';
if (!openssl_pkey_export($resource, $privatePem, null, $opensslConfig !== null ? ['config' => $opensslConfig] : null)) {
    throw new RuntimeException('Cannot export isolated preview RSA key');
}
$publicPem = (string) openssl_pkey_get_details($resource)['key'];
file_put_contents($keyFile, $privatePem);
chmod($keyFile, 0600);

$db = database();
usersTable($db);
auditTable($db);
m1Boot($db);
m2Prepare($db);
m3Prepare($db);

$ownerPassword = getenv('MADAR_E2E_PASSWORD') ?: 'Preview-e2e-owner-2026!';
$ownerHash = password_hash($ownerPassword, PASSWORD_DEFAULT);
$totpSecret = 'JBSWY3DPEHPK3PXP';
$db->prepare('DELETE FROM admin')->execute();
$db->prepare('INSERT INTO admin(id, password) VALUES(1, ?)')->execute([$ownerHash]);
$db->prepare('DELETE FROM users')->execute();
$db->prepare('INSERT INTO users(id, username, password, role, totp_secret, totp_last, disabled, created) VALUES(1, ?, ?, ?, ?, 0, 0, ?)')
    ->execute(['owner', $ownerHash, 'owner', $totpSecret, time()]);

$libraryDraft = [
    'schemaVersion' => 1,
    'library' => [
        'articles' => [], 'articleCategories' => articleDefaultCategories(),
        'articleSchemaVersion' => 1,
    ],
    'appearance' => ['sections' => defaultSections()],
];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')
    ->execute([encode($libraryDraft)]);

$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
m2ThemeEnsureDefaults($db, 'system');
m3RegisterKey($db, $owner, 'preview-e2e-key', $publicPem, 'active', null, null, 'synthetic local E2E key');

// Baseline published release remains unchanged while a private draft is edited.
$baseline = m3CreateRelease($db, $owner, 'web', 'web', 0, null, 'preview E2E baseline published config');
$baselineGen = (int) $baseline['release']['generation'];
m3ActivateRelease($db, $owner, $baselineGen, 'baseline published before preview');

$draft = m3Draft($db);
$body = $draft['body'];
$body['design']['enabled'] = true;
$body['design']['tokens']['baseTextScale'] = 110;
$body['design']['tokens']['radii']['card'] = 24;
$body['design']['tokens']['spacing'] = ['scale' => 108, 'density' => 'comfortable'];
$body['design']['tokens']['components']['buttonStyle'] = 'tonal';
$body['design']['tokens']['components']['alignment'] = 'center';
$body['design']['splash'] = ['durationMs' => 1500, 'skippable' => true, 'transition' => 'fade'];
$body['design']['loader'] = ['enabled' => true, 'style' => 'static'];
$body['design']['artwork']['logoLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-light.png'];
$body['design']['artwork']['logoDark'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-dark.png'];
$body['design']['artwork']['wordmarkLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-light.png'];
$body['design']['artwork']['wordmarkDark'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-dark.png'];
$body['design']['artwork']['splashLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-splash-light.png'];
$body['design']['artwork']['splashDark'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-splash-dark.png'];
$body['design']['artwork']['ayahLight'] = ['kind' => 'bundled', 'asset' => 'assets/brand/splash-ayah-light.png'];
$body['design']['artwork']['ayahDark'] = ['kind' => 'bundled', 'asset' => 'assets/brand/splash-ayah-dark.png'];
$body['design']['artwork']['emblem'] = ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-light.png'];

$section = static fn (string $id, string $component, string $ar, string $en): array => [
    'id' => $id, 'component' => $component, 'visible' => true,
    'title' => ['ar' => $ar, 'en' => $en],
];
$body['home']['enabled'] = true;
$body['home']['sections'] = [
    $section('header', 'header', 'معاينة خاصة', 'Private preview'),
    $section('quick_access', 'quick_access', 'اختصارات المعاينة', 'Preview shortcuts'),
    $section('featured_card', 'featured_card', 'بطاقة مميزة', 'Featured preview card'),
    $section('hadith_day', 'hadith_day', 'حديث اليوم', 'Hadith of the day'),
];
$body['home']['shortcuts'] = [
    ['id' => 'preview-morning', 'label' => ['ar' => 'أذكار الصباح', 'en' => 'Preview Morning Adhkar'], 'icon' => 'wb_twilight', 'route' => '/worship/adhkar/morning', 'visible' => true],
    ['id' => 'preview-qibla', 'label' => ['ar' => 'القبلة', 'en' => 'Preview Qibla'], 'icon' => 'explore', 'route' => '/worship/qibla', 'visible' => true],
    ['id' => 'preview-hadith', 'label' => ['ar' => 'الحديث', 'en' => 'Preview Hadith'], 'icon' => 'format_quote', 'route' => '/library/hadith', 'visible' => true],
];
$body['home']['cards'] = [[
    'id' => 'preview-card',
    'slot' => 'featured',
    'title' => ['ar' => 'بطاقة معاينة خاصة', 'en' => 'Private preview card'],
    'body' => ['ar' => 'تظهر في المعاينة فقط', 'en' => 'Visible only in this private preview'],
    'asset' => ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-logo-light.png'],
    'route' => '/library/hadith',
    'visible' => true,
    'expiresAt' => null,
]];
$body['home']['tabs'] = ['library', 'home', 'adhkar', 'quran', 'academy'];
$body['features'] = ['flags' => [], 'emergencyDisabled' => [], 'maintenance' => []];
$saved = m3SaveDraft($db, $owner, $body, $draft['revision'], 'preview E2E customized draft');

// Keep the draft revision history snapshot used by preview token creation.
$preview = [
    'password' => $ownerPassword,
    'totpSecret' => $totpSecret,
    'baselineGeneration' => $baselineGen,
    'draftRevision' => $saved['revision'],
    'signingKey' => $keyFile,
    'storage' => storage(),
];
file_put_contents($temp . '/seed-info.json', json_encode($preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
