<?php
declare(strict_types=1);

/* Backup copies past 90 days: what goes, what must never go, and that new copies are still scheduled afterwards. Synthetic files and a stand-in for Drive. */
require __DIR__ . '/../admin/cloud-admin.php';
require __DIR__ . '/../admin/backup-retention.php';
function storage(): string { static $path; if ($path === null) { $path = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-retention-' . bin2hex(random_bytes(6)); mkdir($path, 0700, true); } return $path; }
function bk(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
register_shutdown_function(static function (): void { backupDeleteTree(storage()); });
error_reporting(E_ALL);
ini_set('error_log', storage() . '/error.log');
$day = 86400; $now = time(); $root = storage();

// ---- On the server
$copy = static function (string $name, int $days) use ($root, $day, $now): string {
    $dir = "$root/backups/$name"; mkdir("$dir/code", 0700, true);
    foreach (['library.sqlite3', 'code/index.php'] as $f) { file_put_contents("$dir/$f", 'synthetic'); touch("$dir/$f", $now - $days * $day); }
    return $dir;
};
$file = static function (string $name, int $days) use ($root, $day, $now): string { @mkdir(dirname("$root/$name"), 0700, true); file_put_contents("$root/$name", 'synthetic'); touch("$root/$name", $now - $days * $day); return "$root/$name"; };
$file('library.sqlite3', 400);
$old = $copy('admin-ci.aaaaaa', 91); $edge = $copy('admin-ci.bbbbbb', 89); $new = $copy('admin-ci.cccccc', 1);
$lone = $copy('hadith-editorial.dddddd', 300);
$hand = $copy('by-hand-before-ramadan', 300);
$hand1 = $copy('pre-f1-20260101T051859Z', 120); $hand2 = $file('backups/pre-pr315-20260102T091457Z.sqlite3', 110); $hand3 = $file('backups/pre-journey-lessons-20260201.sqlite3', 95); $hand4 = $file('backups/pre-notes-20260101.json', 300);
$web = "$root/backups/web-app-ci.eeeeee"; mkdir($web, 0700); touch($web, $now - 200 * $day); $web2 = "$root/backups/web-app-ci.ffffff"; mkdir($web2, 0700);
$a1 = $file('academy-backups/academy-20260101-a.sqlite3', 120); $a2 = $file('academy-backups/academy-20260201-b.sqlite3', 100); $lock = $file('academy-backups/note.txt', 300);
$left = $file('tmp/library-20260101-000000-abc123.sqlite3', 100); $fresh = $file('tmp/library-20261201-000000-abc123.sqlite3.madarbox', 1); $upload = $file('tmp/upload-part', 300);
$outside = $file('stories-archive/kept.mp3', 400);
$linked = @symlink("$root/stories-archive", "$old/link");
$did = backupPruneLocal($root, $now);
clearstatcache();
bk(!is_dir($hand1) && !is_file($hand2) && is_file($hand3) && is_file($hand4), 'the ones made by hand go too, but the newest, and nothing else with such a name');
bk(!is_dir($old) && !is_dir($web) && !is_file($a1) && !is_file($left), 'copies past 90 days are gone');
bk(is_file("$edge/library.sqlite3") && is_file("$new/library.sqlite3") && is_dir($web2) && is_file($fresh), 'younger ones stay');
bk(is_file("$lone/library.sqlite3") && is_file($a2), 'the newest of each kind stays, however old');
bk(is_file("$hand/library.sqlite3") && is_file($lock) && is_file($upload), 'what we did not name is left alone');
bk(is_file($outside) && is_file("$root/library.sqlite3"), 'nothing outside the copies' . ($linked ? ', not even through a link' : ''));
bk($did === ['removed' => 6, 'kept' => 7, 'other' => 3, 'failed' => 0], 'the counts say so: ' . json_encode($did));
bk(backupPruneLocal($root, $now)['removed'] === 0, 'a second run finds nothing');

// ---- Of the deployments' copies only the newest five, whatever their age; other kinds are not counted
$many = array_map(static fn (int $i): string => $copy("admin-ci.many0$i", 10 + $i), range(0, 5)); // beside one of 1 day and one of 89
$byHand = array_map(static fn (int $i): string => $copy("pre-many$i-20261201", 10 + $i), range(0, 6));
$did = backupPruneLocal($root, $now);
clearstatcache();
bk(is_dir($new) && array_map(is_dir(...), $many) === [true, true, true, true, false, false] && !is_dir($edge) && !is_file($hand3) && $did['removed'] === 4, 'the newest five deployments stay (and the copy of 95 days goes, now that a newer one of its kind exists): ' . json_encode($did));
bk(!in_array(false, array_map(is_dir(...), $byHand), true), 'the count is for deployments only');

// ---- As each deployment runs it
$cli = static function (string ...$args): array { exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/admin/backup-retention.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $said, $code); return [$code, implode("\n", $said)]; };
$again = $copy('admin-ci.gggggg', 95);
[$code, $said] = $cli($root);
bk($code === 0 && !is_dir($again) && str_contains($said, 'removed 1') && !str_contains($said, 'gggggg'), 'the command removes, and prints numbers only: ' . $said);
bk($cli("$root/stories-archive")[0] === 2 && $cli('')[0] === 2, 'a folder that is not the private one is refused');

// ---- On Drive
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
bk(backupPruneCloud($db, $now) === ['removed' => 0, 'failed' => 0], 'not connected: nothing to do');
cloudSaveConfig(['account_email' => 'synthetic@example.test']);
cloudSaveOauth(['refresh_token' => 'synthetic-test-only']);
cloudWrapDek('synthetic-passphrase-1234');
cloudEnsureTables($db);
$drive = [];
$row = static function (string $id, string $kind, string $name, int $days, array $more = []) use ($db, $day, $now, &$drive): void {
    $at = $now - $days * $day;
    cloudManifestUpsert($db, $more + ['id' => $id, 'kind' => $kind, 'source_path' => $name, 'source_name' => basename($name), 'source_mtime' => $at, 'drive_file_id' => "d-$id", 'status' => 'verified', 'verified_at' => $at, 'meta' => ['account_email' => 'synthetic@example.test']]);
    $db->prepare('UPDATE cloud_manifests SET created_at = ?, updated_at = ? WHERE id = ?')->execute([$more['made'] ?? $at, $at, $id]);
    $drive["d-$id"] = ['id' => "d-$id", 'appProperties' => ['manifest' => $id]];
};
$row('old1', 'backup_db', 'library.sqlite3', 200); $row('old2', 'backup_db', 'library.sqlite3', 100); $row('new1', 'backup_db', 'library.sqlite3', 5); $row('mid1', 'backup_db', 'library.sqlite3', 89); $row('mid2', 'backup_db', 'library.sqlite3', 6);
$row('stuck', 'backup_db', 'library.sqlite3', 95, ['status' => 'local_ready', 'drive_file_id' => '']);
$row('hist', 'backup_admin', 'backups/admin-ci.a/library.sqlite3', 95, ['protected' => 1, 'pinned' => 1]); $row('hist2', 'backup_admin', 'backups/admin-ci.b/library.sqlite3', 20);
$row('code', 'backup_admin', 'backups/admin-ci.b/code/index.php', 300, ['made' => $now - 20 * $day]);
$row('acad', 'backup_academy', 'academy-backups/academy-x.sqlite3', 300);
$row('story', 'archive_story', 'stories-archive/old.mp3', 400);
$row('wrong', 'backup_db', 'library.sqlite3', 150); $drive['d-wrong']['appProperties']['manifest'] = 'someone-else';
$row('other', 'backup_db', 'library.sqlite3', 150, ['meta' => ['account_email' => 'before@example.test']]);
$row('gone', 'backup_db', 'library.sqlite3', 150); unset($drive['d-gone']);
cloudEnqueue($db, 'upload_manifest', ['manifest_id' => 'stuck']); cloudEnqueue($db, 'upload_manifest', ['manifest_id' => 'new1']);
$see = static function (string $id) use (&$drive): ?array { return $drive[$id] ?? null; };
$drop = static function (string $id) use (&$drive): void { unset($drive[$id]); };
$ids = static fn (): array => $db->query('SELECT id FROM cloud_manifests ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$did = backupPruneCloud($db, $now, $see, $drop);
bk($did === ['removed' => 5, 'failed' => 2], 'five go and two are refused: ' . json_encode($did));
bk($ids() === ['acad', 'code', 'hist2', 'mid1', 'mid2', 'new1', 'other', 'story', 'wrong'], 'the right ones: ' . implode(' ', $ids()));
bk(isset($drive['d-wrong'], $drive['d-other'], $drive['d-story'], $drive['d-acad'], $drive['d-new1'], $drive['d-code']) && !isset($drive['d-old1']) && !isset($drive['d-old2']) && !isset($drive['d-hist']), 'and on Drive too');
bk($db->query("SELECT COUNT(*) FROM cloud_jobs")->fetchColumn() == 1, 'the job of a removed copy goes with it');
bk((int) $db->query("SELECT COUNT(*) FROM cloud_audit WHERE action = 'backup_expired'")->fetchColumn() === 5, 'each one is written down');
bk(backupPruneCloud($db, $now + 60, $see, $drop) === ['removed' => 0, 'failed' => 0], 'a refused one is not tried at every turn');
bk(backupPruneCloud($db, $now + 3700, $see, $drop)['failed'] === 2, 'but again after an hour');
$drop('d-wrong'); $drop('d-other'); $db->exec("DELETE FROM cloud_manifests WHERE id IN ('wrong', 'other', 'mid1', 'mid2')"); $db->exec('DELETE FROM cloud_jobs');
$db->exec("UPDATE cloud_manifests SET source_mtime = source_mtime - 8640000, created_at = created_at - 8640000 WHERE id = 'new1'");
bk(backupPruneCloud($db, $now + 7400, $see, $drop)['removed'] === 0 && in_array('new1', $ids(), true), 'the last verified database is never removed');
bk(cloudScheduleDatabase($db), 'the next copy is still scheduled');
$row('busy', 'backup_db', 'library.sqlite3', 200);
bk(cloudWithWorkerLock(static fn (): array => backupRetention($db))['failed'] === 0 && in_array('busy', $ids(), true), 'during an upload the cloud waits');
echo "backup retention checks passed\n";
