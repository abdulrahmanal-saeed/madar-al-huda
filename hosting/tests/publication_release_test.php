<?php
declare(strict_types=1);

/* M5-04: a signed design release that waits for its time. Synthetic SQLite and a temporary RSA key only. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/hadith_support.php';
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'publication-jobs'] as $file) require_once __DIR__ . "/../admin/$file.php";
function pr(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }

putenv('MADAR_M1=1'); putenv('MADAR_M2=1'); putenv('MADAR_M3=1');
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')->execute([encode(['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['sections' => defaultSections()]])]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$dir = sys_get_temp_dir() . '/madar-m3-schedule-' . bin2hex(random_bytes(5));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void { array_map('unlink', glob($dir . '/*') ?: []); @rmdir($dir); });
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
file_put_contents("$dir/k.pem", $pem);
putenv("MADAR_M3_SIGNING_KEY=$dir/k.pem");
m3Prepare($db);
m2ThemeEnsureDefaults($db, 'system');
m3RegisterKey($db, $owner, 'schedule-key', (string) openssl_pkey_get_details($key)['key']);

$db->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, disabled INTEGER NOT NULL DEFAULT 0)");
if ($db->query('SELECT 1 FROM users WHERE id = 1')->fetchColumn() === false) $db->exec("INSERT INTO users(id, username, role) VALUES (1, 'owner', 'owner')");
$db->exec("UPDATE users SET role = 'owner', disabled = 0 WHERE id = 1");

$stage = static function (int $scale) use ($db, $owner): int {
    $draft = m3Draft($db);
    $draft['body']['design']['tokens']['baseTextScale'] = $scale;
    m3SaveDraft($db, $owner, $draft['body'], $draft['revision'], 'test');
    return (int) m3CreateRelease($db, $owner, 'play', 'android', 1, null, 'test')['release']['generation'];
};
$status = static fn (int $g): string => (string) $db->query("SELECT status FROM m3_releases WHERE generation = $g")->fetchColumn();
$now = time();
$first = $stage(100);
m3ActivateRelease($db, $owner, $first, 'test');
$plan = static function (int $g, int $at) use ($db, $owner, $now): string {
    $in = ['ref' => 'release:play/android', 'generation' => (string) $g, 'start' => publicationLocal($at)];
    $p = publicationPreview($db, $owner, $in, $now);
    pr($p['confirmation'] !== null, 'previewed: ' . implode(' ', $p['problems']));
    return publicationSchedule($db, $owner, $in, $p['confirmation']['token'], $now);
};
$second = $stage(105);
pr(array_column(array_filter(publicationCandidates($db), static fn (array $c): bool => $c['kind'] === 'release'), 'item')[0]['generation'] === $second, 'a staged release is offered, the live one is not');
$at = $now + 3600;
$job = $plan($second, $at);
publicationTick($db, $now + 600);
pr($status($second) === 'staged' && $status($first) === 'published', 'it waits');
// Cron without the switches: nothing is wrong with the release, so it waits for a run that has them.
foreach ([['MADAR_M1', 'MADAR_M2', 'MADAR_M3'], ['MADAR_M3'], ['MADAR_M1']] as $off) {
    foreach ($off as $name) putenv($name);
    $run = publicationTick($db, $at + 30);
    foreach ($off as $name) putenv("$name=1");
    $held = publicationJob($db, $job);
    pr($run === ['done' => 0, 'failed' => 0] && $held['status'] === 'scheduled' && $status($second) === 'staged' && str_contains($held['result'], 'cron'), 'a worker without ' . implode(', ', $off) . ' leaves it waiting and says why');
}
pr(publicationTick($db, $at + 60)['done'] === 1 && $status($second) === 'published' && $status($first) === 'superseded' && publicationJob($db, $job)['status'] === 'done', 'and is activated at its time, still signed as it was');
publicationTick($db, $at + 120);
pr((int) $db->query("SELECT COUNT(*) FROM m3_releases WHERE status = 'published'")->fetchColumn() === 1, 'once');
// Another release went live meanwhile: the owner approved against something else.
$third = $stage(110);
$job = $plan($third, $at + 3600);
m3RollbackTo($db, $owner, $first, 'test');
publicationTick($db, $at + 3700);
pr($status($third) === 'staged' && publicationJob($db, $job)['status'] === 'blocked' && str_contains(publicationJob($db, $job)['result'], 'تغيّر المنشور'), 'a changed live design stops it with its reason');
// A release that ends is a campaign, not a schedule.
$fourth = $stage(115);
try { publicationPreview($db, $owner, ['ref' => 'release:play/android', 'generation' => (string) $fourth, 'start' => publicationLocal($now + 7200), 'end' => publicationLocal($now + 90000)], $now); $said = ''; } catch (InvalidArgumentException $e) { $said = $e->getMessage(); }
pr(str_contains($said, 'الحملات'), 'an end is refused and points at campaigns');
// Withdrawn before its time.
$job = $plan($fourth, $now + 7200);
m3RevokeRelease($db, $owner, $fourth, 'test');
publicationTick($db, $now + 7300);
pr($status($fourth) === 'revoked' && publicationJob($db, $job)['status'] === 'blocked' && str_contains(publicationJob($db, $job)['result'], 'لم يعد في الانتظار'), 'a revoked release never comes back');
echo "publication_release_test passed\n";
