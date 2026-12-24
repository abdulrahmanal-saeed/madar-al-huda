<?php
declare(strict_types=1);

/* M7-07: the launcher icon and the widget look of a campaign, from the draft to readers and back. Synthetic SQLite, temporary RSA keys and pictures only. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-looks-' . bin2hex(random_bytes(5));
mkdir("$root/uploads/m3", 0700, true);
define('ROOT', $root);
register_shutdown_function(static function () use ($root): void {
    foreach ([...(glob("$root/uploads/m3/*") ?: []), ...(glob("$root/*.pem") ?: [])] as $f) @unlink($f);
    foreach (["$root/uploads/m3", "$root/uploads", $root] as $d) @rmdir($d);
});
require __DIR__ . '/hadith_support.php';
if (!function_exists('e')) { function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); } }
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'publication-jobs', 'campaign-release', 'journeys', 'journeys-public'] as $file) if (is_file(__DIR__ . "/../admin/$file.php")) require_once __DIR__ . "/../admin/$file.php";
function ct(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function refused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { ct(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    ct(false, "$m (was accepted)");
}

putenv('MADAR_M1=1'); putenv('MADAR_M2=1'); putenv('MADAR_M3=1'); putenv('MADAR_M7=1');
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')->execute([encode(['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]])]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
file_put_contents("$root/k.pem", $pem);
putenv("MADAR_M3_SIGNING_KEY=$root/k.pem");
m3Prepare($db);
m2ThemeEnsureDefaults($db, 'system');
m3RegisterKey($db, $owner, 'campaign-key', (string) openssl_pkey_get_details($key)['key']);
campaignTables($db);

require_once __DIR__ . '/../admin/screen-compare.php';
$rev = static fn (): int => m3Draft($db)['revision'];
$get = static fn (string $id): array => campaignFind(m3Draft($db)['body'], $id);
$feed = static fn (int $build, int $schema): array => json_decode((string) m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => $build, 'schema' => $schema, 'capabilities' => m3RequiredCapabilities(min($schema, 3))])['body'], true)['payload'];
$T = 'play/android';
$seen = static function (string $id) use ($db, $owner, $T): array { return m3PreviewResponse($db, campaignPreviewToken($db, $owner, $id, $T), $owner); };
$approve = static function (string $id) use ($db, $owner, $seen, $T): array {
    ct($seen($id)['status'] === 200, 'the private preview opens');
    $p = campaignPreview($db, $owner, $id, $T, 'publish');
    ct($p['confirmation'] !== null, 'approval offered: ' . implode(' ', $p['problems']));
    return campaignConfirm($db, $owner, $id, $T, 'publish', $p['confirmation']['token']);
};
$stop = static function (string $id) use ($db, $owner, $T): array { $s = campaignPreview($db, $owner, $id, $T, 'withdraw'); return campaignConfirm($db, $owner, $id, $T, 'withdraw', $s['confirmation']['token']); };
$live = static fn (): array => array_column($db->query("SELECT generation, schema_version, twin_of FROM m3_releases WHERE status = 'published' ORDER BY generation")->fetchAll(PDO::FETCH_ASSOC), 'schema_version');

// ---- The choice
$r = campaignCreate($db, $owner, $rev(), 'ramadan');
$h = campaignCreate($db, $owner, $rev(), 'hajj');
ct(lookOf($db, $r) === LOOK_NONE, 'a new campaign keeps the original icon and widgets');
$was = $rev();
campaignSave($db, $owner, $rev(), $get($r), ['icon' => 'ramadan', 'widgets' => 'ramadan']);
ct(lookOf($db, $r) === ['icon' => 'ramadan', 'widgets' => 'ramadan'] && $rev() === $was + 1, 'the choice is kept with the draft, and the draft moves on');
ct(array_diff_key($get($r), campaignTemplate('ramadan', campaignToday())) === [] && !isset(m3Draft($db)['body']['looks']), 'the draft itself stays readable by the dashboard of before M7');
refused(fn () => campaignSave($db, $owner, $rev(), $get($r), ['icon' => 'https://example.com/a.png', 'widgets' => 'ramadan']), 'داخل التطبيق', 'an icon from outside the app');
refused(fn () => campaignSave($db, $owner, $rev(), $get($r), ['icon' => 'ramadan']), 'داخل التطبيق', 'a form without the widget look');
refused(fn () => campaignSave($db, $owner, $was, $get($r), ['icon' => 'eid', 'widgets' => 'eid']), 'تغيّرت المسودة', 'an old page');
refused(fn () => campaignSave($db, $owner, $rev(), array_replace($get($r), ['priority' => 0]), ['icon' => 'eid', 'widgets' => 'eid']), 'priority', 'a draft that is refused');
ct(lookOf($db, $r)['icon'] === 'ramadan', 'a refused save leaves the choice as it was');
$copy = campaignCopy($db, $owner, $rev(), $r);
ct(lookOf($db, $copy) === lookOf($db, $r), 'a copy keeps the choice');
campaignRemove($db, $owner, $rev(), $copy);

// ---- What is signed
$approve($h);
ct($live() === [1, 2] && !isset($feed(9, 3)['looks']), 'a campaign with nothing chosen needs no third release: a new app reads the second');
$first = $approve($r);
ct($live() === [1, 2, 3], 'one release for each reader');
[$old, $eight, $new] = [$feed(6, 1), $feed(8, 2), $feed(9, 3)];
ct($new['schemaVersion'] === 3 && $new['looks'] === [['campaign' => $r, 'icon' => 'ramadan', 'widgets' => 'ramadan']], 'the new app gets the choice');
ct($eight['schemaVersion'] === 2 && !isset($eight['looks']) && !isset($old['looks'], $old['campaigns']), 'builds 7 and 8 get nothing they do not know');
$same = static fn (array $p): array => array_diff_key($p, ['looks' => 1, 'schemaVersion' => 1, 'generation' => 1]);
ct($same($new) === $same($eight), 'and the rest is the same release');
ct($old['generation'] < $eight['generation'] && $eight['generation'] < $new['generation'], 'a phone that updates the app always moves forward');
ct((int) $first['generation'] === $old['generation'] && m3ReleaseTwin($db, $old['generation'])['schema_version'] === 3 && (int) m3ReleaseTwin($db, $old['generation'], 2)['generation'] === $eight['generation'], 'the three are one release for the owner');
ct(count(array_filter(publicationCandidates($db), static fn (array $c): bool => $c['kind'] === 'release')) === 0, 'nothing of it waits');
ct(m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => 9, 'schema' => 3, 'capabilities' => m3RequiredCapabilities(2)])['status'] !== 200 || !isset($feed(8, 2)['looks']), 'a reader that does not name the ability is not given it');
ct(screenReaderSees($new, '8')['ignored'] === ['looks[0]'] && screenReaderPayload($new, $new, '8') == ['schemaVersion' => 2] + $same($new) + ['generation' => $new['generation']], 'the comparison says what version 8 leaves out');

// ---- The review
ct(str_contains(implode(' ', campaignPlan($db, $r, $T, 'publish')['problems']), 'بالفعل'), 'the same again is refused');
campaignSave($db, $owner, $rev(), $get($r), ['icon' => 'original', 'widgets' => 'ramadan']);
$p = campaignPlan($db, $r, $T, 'publish');
ct($p['problems'] === [] && $p['looks'] === ['before' => ['icon' => 'ramadan', 'widgets' => 'ramadan'], 'after' => ['icon' => 'original', 'widgets' => 'ramadan']], 'only the icon changed, and the review says so');
$seen($r);
$page = campaignPreview($db, $owner, $r, $T, 'publish');
campaignSave($db, $owner, $rev(), $get($r), ['icon' => 'eid', 'widgets' => 'ramadan']);
refused(fn () => campaignConfirm($db, $owner, $r, $T, 'publish', $page['confirmation']['token']), '', 'an icon changed after the review is not what was confirmed');
ct(campaignPreview($db, $owner, $r, $T, 'publish')['confirmation'] === null, 'and needs a new look first');
ob_start(); lookWarningView(LOOK_NONE, ['icon' => 'eid', 'widgets' => 'original']); $warn = (string) ob_get_clean();
ct(str_contains($warn, 'اختصار') && str_contains($warn, 'أول فتح'), 'the review warns about the shortcut and about a late stop');
ob_start(); lookWarningView(LOOK_NONE, LOOK_NONE); ct(ob_get_clean() === '', 'no warning when nothing changes');
foreach (array_keys(LOOK_NAMES) as $id) foreach (['icon', 'widget'] as $kind) ct(str_starts_with((string) lookArt("$kind-$id"), "\x89PNG\r\n"), "the drawing of $kind $id is on the page");
ct(lookArt('icon-../../m3') === null && lookArt('') === null, 'no other name gives a file');
$approve($r);
ct($feed(9, 3)['looks'][0]['icon'] === 'eid', 'the new choice reached the new app');

// ---- Other changes leave it, a stop takes it, a rollback brings it back
$approve($r === $h ? $r : (function () use ($db, $owner, $rev, $get, $h): string { campaignSave($db, $owner, $rev(), array_replace($get($h), ['priority' => 25])); return $h; })());
ct(array_column($feed(9, 3)['looks'], 'icon') === ['eid'], 'another campaign goes out and this one keeps its icon');
$before = $feed(6, 1)['generation'];
$stop($r);
ct(!isset($feed(9, 3)['looks']) && $feed(9, 3)['schemaVersion'] === 2 && array_column($feed(9, 3)['campaigns'], 'id') === [$h], 'a stop takes the icon with the campaign');
ct($feed(9, 3)['generation'] > $before + 2, 'and a phone that holds the third release still moves forward');
m3RollbackTo($db, $owner, $before, 'back');
ct($feed(9, 3)['looks'][0]['icon'] === 'eid' && !isset($feed(8, 2)['looks']) && $live() === [1, 2, 3], 'a rollback brings the three back');
$back = m3ReleaseTwins($db, $feed(6, 1)['generation']);
$from = array_map(static fn (array $x): int => (int) m3ReleaseRow($db, (int) $x['based_on_generation'])['schema_version'], $back);
ct($from === [2, 3], 'each made from the one its readers had');

$liveNow = campaignLive($db, $T);
ct(isset($liveNow['payload']['looks']) && !isset(campaignPayload($db, $liveNow, array_values(array_filter($liveNow['campaigns'], static fn (array $c): bool => $c['id'] !== $r)))['looks']), 'a campaign that is over takes its icon with it when another goes out');

// ---- An ordinary design release, revoking, and turning M7 off
$c = $get($r); $c['enabled'] = true; campaignSave($db, $owner, $rev(), $c);
$staged = m3CreateRelease($db, $owner, 'play', 'android', 0, null, 'design');
ct(count(m3ReleaseTwins($db, (int) $staged['release']['generation'])) === 2, 'a design release carries the looks of the draft');
$third = (int) m3ReleaseTwin($db, (int) $staged['release']['generation'])['generation'];
$signed = (string) $db->query("SELECT signature FROM m3_releases WHERE generation = $third")->fetchColumn();
$db->prepare('UPDATE m3_releases SET signature = ? WHERE generation = ?')->execute([strrev($signed), $third]);
refused(fn () => m3ActivateRelease($db, $owner, (int) $staged['release']['generation']), 'signature', 'a third release whose signature is broken stops the three');
$db->prepare('UPDATE m3_releases SET signature = ? WHERE generation = ?')->execute([$signed, $third]);
m3RevokeRelease($db, $owner, (int) m3ReleaseTwin($db, (int) $staged['release']['generation'])['generation'], 'by one of its halves');
ct((int) $db->query("SELECT COUNT(*) FROM m3_releases WHERE status = 'staged'")->fetchColumn() === 0, 'revoking any of them revokes all');
$c['enabled'] = false; campaignSave($db, $owner, $rev(), $c);
ct(m3DraftSchema(m3Draft($db)['body'], $db) === 2, 'one that is off asks for no third release');
$good = $feed(9, 3);
foreach ([['campaign' => 'nobody-1', 'icon' => 'eid', 'widgets' => 'eid'], ['campaign' => $r, 'icon' => 'xmas', 'widgets' => 'eid'], ['campaign' => $r, 'icon' => 'original', 'widgets' => 'original'], ['campaign' => $r, 'icon' => 'eid', 'widgets' => 'eid', 'url' => 'x']] as $i => $one)
    refused(fn () => m3ValidatePayloadForActivation($db, ['looks' => [$one]] + $good), '', "a look that must not be signed ($i)");
refused(fn () => m3ValidatePayloadForActivation($db, ['looks' => [$good['looks'][0], $good['looks'][0]]] + $good), 'twice', 'one campaign twice');
refused(fn () => m3ValidatePayloadForActivation($db, ['schemaVersion' => 2] + $good), 'unknown fields', 'a second release never holds a look');
putenv('MADAR_M7=0');
ct(lookOf($db, $r) === LOOK_NONE && m3DraftSchema(m3Draft($db)['body'], $db) === 2, 'M7 off: nothing is chosen');
ob_start(); lookEditorView($db, $r); ct(ob_get_clean() === '', 'and the editor has no such lists');
campaignSave($db, $owner, $rev(), array_replace($get($h), ['priority' => 26]));
$approve($h);
ct($live() === [1, 2] && !isset($feed(9, 3)['looks']), 'the next release after turning M7 off drops every icon');
m3RollbackTo($db, $owner, $before, 'back');
ct($live() === [1, 2], 'and a rollback does not bring one back while it is off');
echo "PASS season looks\n";
