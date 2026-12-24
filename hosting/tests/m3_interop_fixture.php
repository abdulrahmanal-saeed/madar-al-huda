<?php
declare(strict_types=1);

/*
 * Generates real PHP-signed M3 envelopes and canonical JSON vectors in a temp
 * directory for the Dart interoperability test. Synthetic SQLite and isolated
 * temporary keys only; nothing is written to the repository or production.
 */

if (($argv[1] ?? '') === '') {
    fwrite(STDERR, "usage: php m3_interop_fixture.php <output-dir>\n");
    exit(2);
}
$out = rtrim((string) $argv[1], "/\\");
if (!is_dir($out) && !mkdir($out, 0700, true) && !is_dir($out)) {
    fwrite(STDERR, "cannot create output directory\n");
    exit(2);
}

require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/m3.php';

putenv('MADAR_M1=1');
putenv('MADAR_M2=1');
putenv('MADAR_M3=1');
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$libraryDraft = ['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')->execute([encode($libraryDraft)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];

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
$keyFile = $out . '/signing.pem';
file_put_contents($keyFile, $privatePem);
chmod($keyFile, 0600);
putenv('MADAR_M3_SIGNING_KEY=' . $keyFile);

m3Prepare($db);
m2ThemeEnsureDefaults($db, 'system');
$keyId = 'interop-key-2026a';
m3RegisterKey($db, $owner, $keyId, $publicPem, 'active', null, null, 'interop fixture');

$draft = m3Draft($db);
$body = $draft['body'];
$body['features'] = ['flags' => [], 'emergencyDisabled' => [], 'maintenance' => []];
$body['home']['enabled'] = true;
$body['home']['sections'][0]['title'] = ['ar' => 'مرحبًا بكم', 'en' => 'Welcome'];
$body['home']['shortcuts'][0]['label'] = ['ar' => 'وردك اليومي', 'en' => 'Daily reading'];
$saved = m3SaveDraft($db, $owner, $body, $draft['revision'], 'interop draft with empty flags');

$first = m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'interop generation 1');
$gen1 = (int) $first['release']['generation'];
m3ActivateRelease($db, $owner, $gen1);

$body2 = $saved['body'];
$body2['home']['sections'][0]['title'] = ['ar' => 'تحديث موقّع', 'en' => 'Signed update'];
m3SaveDraft($db, $owner, $body2, m3Draft($db)['revision'], 'interop second draft');
$second = m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'interop generation 2');
$gen2 = (int) $second['release']['generation'];
m3ActivateRelease($db, $owner, $gen2);
// What the feed sends a device that says which release it holds (REQ-142).
$difference = static function (int $base) use ($db): string {
    $answer = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 3, 'schema' => 1, 'delta' => true, 'base' => m3ReleaseRow($db, $base)['manifest_sha256']]);
    if (($answer['delta'] ?? false) !== true) throw new RuntimeException("No difference from generation $base");
    return $answer['body'];
};
$delta12 = $difference($gen1);

$rollback = m3RollbackTo($db, $owner, $gen1, 'interop higher-generation rollback');
$gen3 = (int) $rollback['release']['generation'];
$delta23 = $difference($gen2);
$delta13 = $difference($gen1);

// Batch 05: a campaign approved by the real dashboard. A build that reads schema 2 gets it; an older one gets the twin without it.
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/campaign-release.php';
campaignTables($db);
$campaign = campaignCreate($db, $owner, m3Draft($db)['revision'], 'ramadan');
$edited = campaignFind(m3Draft($db)['body'], $campaign);
$edited['banners'] = [['id' => 'b-1', 'title' => ['ar' => 'اقرأ وردك', 'en' => 'Read today'], 'body' => ['ar' => '', 'en' => ''], 'asset' => null, 'crop' => 'center', 'route' => '/quran']];
$edited['layout'] = screenTemplate('simple', m3Draft($db)['body']);
$edited['layout'][3]['when'] = ['season' => 'ramadan', 'weekdays' => [], 'from' => null, 'to' => null];
campaignSave($db, $owner, m3Draft($db)['revision'], $edited);
$feed = static function (int $schema, ?int $base = null) use ($db): string {
    $answer = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 7, 'schema' => $schema] + ($base === null ? [] : ['delta' => true, 'base' => m3ReleaseRow($db, $base)['manifest_sha256']]));
    if ($base !== null && ($answer['delta'] ?? false) !== true) throw new RuntimeException("No schema-$schema difference from generation $base");
    return $answer['body'];
};
$approve = static function (string $mode, ?string $what = null) use ($db, $owner, $campaign): void {
    $campaign = $what ?? $campaign;
    if ($mode === 'publish') m3PreviewResponse($db, campaignPreviewToken($db, $owner, $campaign, 'play/android'), $owner);
    $preview = campaignPreview($db, $owner, $campaign, 'play/android', $mode);
    if ($preview['confirmation'] === null) throw new RuntimeException("No confirmation to $mode: " . json_encode([$preview['problems'], $preview['publication']], JSON_UNESCAPED_UNICODE));
    campaignConfirm($db, $owner, $campaign, 'play/android', $mode, $preview['confirmation']['token']);
};
$approve('publish');
$withCampaign = $feed(2);
$twin = $feed(1);
$gen4 = json_decode($withCampaign, true)['manifest']['generation'];
$edited['banners'][0]['title']['en'] = 'Read a page today';
campaignSave($db, $owner, m3Draft($db)['revision'], $edited);
$approve('publish');
$changed = $feed(2, $gen4);
$approve('withdraw');
$stopped = $feed(2);
// Batch 07: the theme, the drawing of the parts and the changed words, each approved alone.
require_once __DIR__ . '/../admin/design-admin.php';
$green = themeCopy($db, $owner, '', 'أخضر', 'Green');
themeColoursSave($db, $owner, $green, 'light', themeOf($db, $green)['light']['revision'], ['primary' => '#0F6A43', 'secondary' => '#8A5A00', 'surface' => '#FFFFFF']);
themeUse($db, $owner, m3Draft($db)['revision'], $green);
screenEdit($db, $owner, m3Draft($db)['revision'], 'style', static fn (): array => array_replace(styleStart(), ['depth' => 'raised', 'field' => 'line', 'backgrounds' => ['library' => ['light' => ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-screen-background-light.png'], 'dark' => ['kind' => 'bundled', 'asset' => 'assets/brand/ramadan-screen-background-dark.png'], 'veil' => 'soft']] + array_fill_keys(SCREENS, null)]));
screenEdit($db, $owner, m3Draft($db)['revision'], 'words', static fn (): array => ['retry' => ['ar' => 'أعد', 'en' => 'Again']]);
foreach (['screen:theme', 'screen:style', 'screen:words'] as $part) {
    $before = json_decode($feed(2), true)['manifest']['generation'];
    $approve('publish', $part);
    if ($part === 'screen:style') $lookBase = $feed(2);
}
$look = $feed(2, $before);
$lookTwin = $feed(1);
// M7-07: the launcher icon of a season, for schema 3 only.
putenv('MADAR_M7=1');
$season = campaignCreate($db, $owner, m3Draft($db)['revision'], 'ramadan');
$seasonBody = campaignFind(m3Draft($db)['body'], $season);
$seasonBody['window'] = ['type' => 'hijri', 'from' => '09-01', 'to' => '09-30', 'year' => 1448];
campaignSave($db, $owner, m3Draft($db)['revision'], $seasonBody, ['icon' => 'ramadan', 'widgets' => 'ramadan']);
$approve('publish', $season);
$season3 = $feed(3);
$season2 = $feed(2);
putenv('MADAR_M7');

$keyRow = m3KeyRow($db, $keyId);
$publicKeys = [[
    'kid' => $keyId,
    'kty' => 'RSA',
    'alg' => 'RS256',
    'use' => 'sig',
    'n' => $keyRow['jwk']['n'],
    'e' => $keyRow['jwk']['e'],
    'channels' => ['play'],
]];

$write = static function (string $name, string $contents) use ($out): void {
    if (file_put_contents($out . '/' . $name, $contents, LOCK_EX) === false) {
        throw new RuntimeException('Could not write ' . $name);
    }
};
$json = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

$write('public_keys.json', $json($publicKeys));
$write('envelope1.json', $json($first['envelope']));
$write('envelope2.json', $json($second['envelope']));
$write('delta12.json', $delta12);
$write('delta23.json', $delta23);
$write('delta13.json', $delta13);
$write('campaign2.json', $withCampaign);
$write('campaign1.json', $twin);
$write('campaign_changed_delta.json', $changed);
$write('campaign_stopped.json', $stopped);
$write('look_base.json', $lookBase);
$write('look_delta.json', $look);
$write('look1.json', $lookTwin);
$write('season3.json', $season3);
$write('season2.json', $season2);
$write('rollback.json', $json($rollback['envelope']));
$write('payload1_canonical.txt', m3CanonicalJson($first['envelope']['payload']));
$vectorRaw = '{"empty":{},"flags":{"search":false,"quran":true},"arabic":"مرحبا — مدار الهدى","list":[3,1,2],"nested":{"b":1.0,"a":"x/y"}}';
$write('canonical_vector.json', $vectorRaw);
$write('canonical_expected.txt', m3CanonicalJson(json_decode($vectorRaw, false, 64, JSON_THROW_ON_ERROR)));
$write('meta.json', $json([
    'gen1' => $gen1,
    'gen2' => $gen2,
    'gen3' => $gen3,
    'gen4' => $gen4,
    'campaign' => $campaign,
    'season' => $season,
    'flagsEmptyInPayload' => str_contains($json($rollback['envelope']), '"flags":{}'),
]));
