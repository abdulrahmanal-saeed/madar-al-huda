<?php
declare(strict_types=1);
require __DIR__ . '/media_support.php';

/* M7-02: what is copied, what is not, and a restore that only ends well when every file and every relation is right. No Drive, no real key. */
putenv('MADAR_M7=1');
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
foreach (['cloud-admin', 'academy-backup', 'publication-admin', 'ops-health-view', 'ops-recovery-view'] as $f) require_once "$mediaTmp/site/admin/$f.php";
$db = mproject(['schemaVersion' => 1, 'version' => 1, 'library' => ['articles' => []], 'appearance' => ['sections' => defaultSections()]]);
cloudEnsureTables($db);
$now = time();
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$manifest = static function (string $id, string $kind, string $status, int $at, string $path = 'library.sqlite3', int $size = 1000, string $sha = '') use ($db): void {
    $db->prepare('INSERT INTO cloud_manifests(id, kind, source_path, source_name, size_plain, sha256_plain, status, created_at, updated_at, verified_at) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$id, $kind, $path, basename($path), $size, $sha, $status, $at, $at, $status === 'verified' ? $at + 60 : 0]);
};
$state = static fn (): array => opsRecoveryState($db, $now);
$verdict = static fn (string $id): string => opsRecoveryVerdict($state()[$id], $now);

// ---- Nothing copied, and then an attempt that is not a copy
mcheck(array_keys($state()) === array_keys(OPS_DATA) && array_keys(OPS_DATA) === array_keys(OPS_DATA_NAMES), 'every kind is listed and named');
mcheck($verdict('database') === 'none' && $state()['database']['okAt'] === null && $state()['database']['attemptAt'] === null && $state()['database']['gap'] === null, 'nothing yet');
$manifest('m1', 'backup_db', 'discovered', $now - 7200);
$r = $state()['database'];
mcheck($r['attemptAt'] === $now - 7200 && $r['attemptOk'] === false && $r['okAt'] === null && $verdict('database') === 'none', 'an attempt is not a copy');
$manifest('m0', 'backup_db', 'verified', $now - 20 * 86400); $manifest('m2', 'backup_db', 'verified', $now - 3 * 86400, sha: 'aa'); $manifest('m3', 'backup_db', 'verified', $now - 90000, sha: 'aa');
$r = $state()['database'];
mcheck($r['okAt'] === $now - 90000 + 60 && $r['n'] === 3 && $r['waiting'] === 1 && $r['twins'] === 1 && $verdict('database') === 'old', 'a copy over a day old, a repeated one and an unfinished one: ' . json_encode($r));
mcheck($r['gap'] === 17 * 86400, 'the longest gap is between two copies: ' . $r['gap']);
$db->exec("UPDATE cloud_manifests SET verified_at = $now - 2 * 86400 WHERE verified_at > 0");
mcheck($state()['database']['gap'] === 2 * 86400, 'and the time since the last one counts too');
$db->prepare("INSERT INTO cloud_jobs(id, kind, status, payload, attempts, last_error, created_at, updated_at) VALUES('j1', 'backup_db', 'failed', '{}', 5, ?, ?, ?)")->execute(['HTTP 403 SECRET-TOKEN person@example.com', $now - 100, $now - 60]);
$r = $state()['database'];
mcheck($r['attemptAt'] === $now - 60 && $r['attemptOk'] === false && $r['why'] !== '' && !preg_match('/SECRET|example\.com/', $r['why']), 'the last attempt failed, in safe words: ' . $r['why']);

// ---- Files: copied, copied under another name, changed since, and lost
$file = static function (string $location, int $bytes, string $state = 'present', string $sha = '') use ($db): void {
    static $n = 0; $n++;
    $db->exec("INSERT INTO media_assets(id, store, asset_key, kind, created_at, updated_at) VALUES('a$n', 't', '$n', 'audio', 1, 1)");
    $db->prepare('INSERT INTO media_versions(asset_id, version, role, location, bytes, sha256, state, first_seen, last_scan) VALUES(?, 1, ?, ?, ?, ?, ?, 1, 1)')->execute(["a$n", 'original', $location, $bytes, $sha, $state]);
};
$file('academy:one.webp', 700); $file('catalog:two.mp3', 300); $file('academy:gone.webp', 50, 'missing');
$r = $state()['academy'];
mcheck([$r['files'], $r['bytes'], $r['covered'], $r['lost']] === [2, 1000, 0, 1] && $verdict('academy') === 'none' && $r['copies'] === 'none', 'academy media has no copy: ' . json_encode($r));
$file('stories-archive:a.mp3', 10); $file('stories-archive:b.mp3', 20); $file('stories-archive:c.mp3', 30, sha: 'cc');
$manifest('s1', 'archive_story', 'verified', $now, 'stories-archive/a.mp3', 10); $manifest('s2', 'archive_story', 'verified', $now, 'stories-archive/b.mp3', 19);
mcheck($state()['stories_archive']['covered'] === 1 && $verdict('stories_archive') === 'partly', 'the same name with another size is not the same file');
$manifest('s3', 'archive_story', 'uploaded', $now, 'stories-archive/c.mp3', 30, 'cc');
mcheck($state()['stories_archive']['covered'] === 1, 'an upload that was not verified does not count');
$db->exec("UPDATE cloud_manifests SET status = 'verified', verified_at = $now, size_plain = 20 WHERE id IN ('s2', 's3')");
mcheck($state()['stories_archive']['covered'] === 3 && $verdict('stories_archive') === 'once', 'all copied, once: that is not a repeating backup');
$file('library:shared.mp3', 30, sha: 'cc');
mcheck($verdict('library') === 'once' && $verdict('quran') === 'empty', 'the same content copied under another name counts; no files is not «copied»');

// ---- The laboratory
$lab = opsLab(); mkdir("$lab/t", 0700);
$key = random_bytes(32);
$p = opsDrillPackage("$lab/t", $key); $from = "$lab/t/copy";
$plan = opsRestorePlan($p, $from, "$lab/new");
mcheck($plan['new'] === 7 && $plan['missing'] === [] && $plan['empty'], 'an empty destination');
$r = opsRestore($p, $from, "$lab/new", $key);
mcheck($r['ok'] && $r['files'] === 7 && $r['rows'] === 486 && $r['tables'] === 3 && $r['ms'] > 0 && !is_dir("$lab/new.partial"), 'it comes back whole: ' . json_encode($r));
foreach ($p['items'] as $i) mcheck(hash_file('sha256', "$lab/new/{$i['path']}") === hash_file('sha256', "$lab/t/live/{$i['path']}"), "the same bytes: {$i['path']}");
$plan = opsRestorePlan($p, $from, "$lab/new");
mcheck($plan['same'] === 7 && !$plan['empty'], 'the plan sees what is there already');
file_put_contents("$lab/new/media/lesson-1.bin", 'changed after'); touch("$lab/new/media/lesson-1.bin", $p['made'] + 500);
file_put_contents("$lab/new/media/lesson-2.bin", 'changed before'); touch("$lab/new/media/lesson-2.bin", $p['made'] - 500);
file_put_contents("$lab/new/mine.txt", 'x');
clearstatcache();
$plan = opsRestorePlan($p, $from, "$lab/new");
mcheck([$plan['same'], $plan['newer'], $plan['differs'], $plan['extra']] === [5, 1, 1, 1], 'newer, different and extra files are told apart: ' . json_encode($plan));
mcheck(opsRestore($p, $from, "$lab/new", $key)['code'] === 'newer_there' && file_get_contents("$lab/new/media/lesson-1.bin") === 'changed after', 'and nothing is written over them');
$bad = $p; $bad['rows']['lessons'] = 241;
mcheck(opsRestore($bad, $from, "$lab/rows", $key)['code'] === 'rows_differ' && !is_dir("$lab/rows"), 'a count that differs stops it');
$bad = $p; $bad['items'][2]['sha256'] = str_repeat('0', 64);
mcheck(opsRestore($bad, $from, "$lab/sha", $key)['code'] === 'part_damaged', 'another file under the same name is refused');
// Relations: a lesson that names a media row that is not there.
$x = new PDO("sqlite:$lab/t/live/project.sqlite3"); $x->exec('UPDATE lessons SET media_id = 99 WHERE id = 5'); $x = null;
$meta = cloudEncryptFile("$lab/t/live/project.sqlite3", "$from/part-0001.madarbox", $key, 65536);
$bad = $p; $bad['items'][0] = ['bytes' => $meta['size_plain'], 'sha256' => $meta['sha256_plain']] + $p['items'][0];
mcheck(opsRestore($bad, $from, "$lab/rel", $key)['code'] === 'relations_broken' && !is_dir("$lab/rel"), 'a broken relation stops it');
foreach (['../x', '/etc/x', 'a/../../b', 'C:/x', '', 'a//b', '.hidden'] as $path) mrefuse(static fn () => opsPackagePath($path), 'Unsafe');
foreach ([storage() . '/library-media', ROOT . '/uploads', storage() . '/ops-lab-evil', dirname(storage()) . '/x'] as $to) mrefuse(static fn () => opsRestore($p, $from, $to, $key), 'المعمل');
mrefuse(static fn () => opsLabClear(ROOT . '/admin'), 'laboratory');
foreach (['t', 'new', 'rows.partial', 'sha.partial', 'rel.partial'] as $d) if (is_dir("$lab/$d")) opsLabClear("$lab/$d");

// ---- The drill, as the button runs it
$d = opsDrill($db);
mcheck($d['ok'] && count($d['cases']) === 8 && $d['ms'] > 0, 'every case ends as it should: ' . json_encode($d));
mcheck(array_diff(scandir($lab), ['.', '..', 'drill.lock']) === [], 'and nothing is left behind: ' . json_encode(scandir($lab)));
mcheck(count(opsDrills($db)) === 1 && opsDrills($db)[0]['ok'] && $state()['database']['restoredAt'] === null, 'it is recorded, and is not called a restore of the real data');
$held = fopen("$lab/drill.lock", 'c'); flock($held, LOCK_EX);
mrefuse(static fn () => opsDrill($db), 'تعمل الآن'); flock($held, LOCK_UN); fclose($held);

// ---- What going back would change
mkdir(storage() . '/academy-backups', 0700, true);
$snap = storage() . '/academy-backups/academy-20260701-000000-abcdef.sqlite3';
$db->exec('VACUUM INTO ' . $db->quote($snap));
$list = academyBackupList();
if ($list === []) { $names = glob(storage() . '/academy-backups/*'); mcheck(false, 'the snapshot is not listed; names are ' . json_encode($names)); }
$db->exec("INSERT INTO ops_drills(at, ok, ms, facts, cases) VALUES(1, 1, 1, '{}', '{}')"); $db->exec('CREATE TABLE later(id INTEGER)');
$c = opsCopyPlan($db, basename($snap), $now + 60);
mcheck($c['sound'] && $c['where'] === 'server' && $c['tables']['ops_drills'] === ['now' => 2, 'copy' => 1] && $c['tables']['later'] === ['now' => 0, 'copy' => null] && $c['same'] > 5, 'the counts that differ: ' . json_encode($c['tables']));
mcheck(opsCopyPlan($db, 'm3', $now)['tables'] === null && opsCopyPlan($db, 'm3', $now)['newer'] === true && opsCopyPlan($db, 'm1', $now)['sound'] === false && opsCopyPlan($db, 'none', $now) === null, 'a copy in Drive is not opened, and says so');
file_put_contents($snap, substr((string) file_get_contents($snap), 0, 5000));
mcheck(opsCopyPlan($db, basename($snap), $now)['sound'] === false, 'a cut snapshot is not sound');

// ---- The page
$_SESSION['csrf'] = 'x';
$draw = static function (array $get) use ($db, $owner): string { $_GET = $get; ob_start(); opsRecoveryView($db, $owner); return (string) ob_get_clean(); };
$page = $draw([]);
mcheck(substr_count($page, '<li class="ops-card') === count(OPS_DATA) && str_contains($page, 'لو ضاع الخادم الآن') && str_contains($page, 'غير محفوظ') && !preg_match('/style=|SECRET|example\.com/', $page), 'the page');
mcheck(str_contains($page, 'لم يكتمل فحص للملفات'), 'without a scan the files are not called safe');
mcheck(str_contains($draw(['copy' => 'm3']), 'الموقع الحالي أحدث') && !str_contains($draw(['copy' => 'm3']), '<form') && str_contains($draw(['copy' => '../../x']), 'غير موجودة'), 'the plan has a warning and no button');
foreach (array_keys(OPS_DRILL_CASES) as $case) mcheck(isset(OPS_CASE_NAMES[$case]), "$case has words");
mrefuse(static fn () => opsRecoveryAction($db, ['role' => 'reviewer'] + $owner, 'ops_drill'), 'للمالك');
echo "PASS ops recovery\n";
