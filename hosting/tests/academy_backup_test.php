<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/academy-backup.php';
require __DIR__ . '/../admin/academy-storage-health.php';

function abk(bool $ok, string $what): void { if (!$ok) { fwrite(STDERR, "FAIL: {$what}\n"); exit(1); } }

$file = sys_get_temp_dir() . '/acdb-' . bin2hex(random_bytes(4)) . '.sqlite3';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE t(id INTEGER PRIMARY KEY, v TEXT)');
for ($i = 0; $i < 50; $i++) $db->exec("INSERT INTO t(v) VALUES ('row {$i}')");

// A half-read cursor on the same connection must not stop the snapshot.
$open = $db->query('SELECT * FROM t');
$open->fetch();
$name = academyBackupBeforeImport($db, 'import');
abk(is_file(ACADEMY_BACKUP_DIR . '/' . $name), 'snapshot file exists');
$copy = new PDO('sqlite:' . ACADEMY_BACKUP_DIR . '/' . $name);
abk((int) $copy->query('SELECT COUNT(*) FROM t')->fetchColumn() === 50, 'snapshot holds the data');
clearstatcache();
abk((fileperms(ACADEMY_BACKUP_DIR . '/' . $name) & 0777) === 0600, 'snapshot is private (0600)');

// Only the newest ACADEMY_BACKUP_KEEP are kept.
for ($i = 0; $i < ACADEMY_BACKUP_KEEP + 2; $i++) { usleep(1100000); academyBackupBeforeImport($db, 'import'); }
abk(count(academyBackupList()) === ACADEMY_BACKUP_KEEP, 'old snapshots pruned');

// The snapshot is of committed data: an uncommitted row is not in it.
$db->beginTransaction();
$db->exec("INSERT INTO t(v) VALUES ('uncommitted')");
$late = academyBackupBeforeImport($db, 'import');
$db->rollBack();
$copy = new PDO('sqlite:' . ACADEMY_BACKUP_DIR . '/' . $late);
abk((int) $copy->query('SELECT COUNT(*) FROM t')->fetchColumn() === 50, 'snapshot excludes uncommitted rows');
// A WAL database with a second open writer: the snapshot holds committed rows written only to the WAL so far.
$walFile = sys_get_temp_dir() . '/acwal-' . bin2hex(random_bytes(4)) . '.sqlite3';
$wal = new PDO('sqlite:' . $walFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
abk(strtolower((string) $wal->query('PRAGMA journal_mode = WAL')->fetchColumn()) === 'wal', 'test database in WAL mode');
$wal->exec('PRAGMA wal_autocheckpoint = 0');
$wal->exec('CREATE TABLE lessons(id TEXT PRIMARY KEY, body TEXT)');
$wal->exec('CREATE INDEX lessons_body ON lessons(body)');
$ins = $wal->prepare('INSERT INTO lessons VALUES (?, ?)');
for ($i = 0; $i < 300; $i++) $ins->execute(['L' . $i, str_repeat('synthetic body ' . $i . ' ', 20)]);
abk(filesize($walFile . '-wal') > 0, 'rows sit in the WAL');
$other = new PDO('sqlite:' . $walFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$other->exec('PRAGMA busy_timeout = 5000');
$reading = $other->query('SELECT id FROM lessons');
$reading->fetch();
$snap = academyBackupBeforeImport($wal, 'import');
$reading->closeCursor();
$check = academyBackupVerify(ACADEMY_BACKUP_DIR . '/' . $snap);
abk($check['ok'] && $check['quickCheck'] === 'ok', 'WAL snapshot passes quick_check');
abk(($check['rows']['lessons'] ?? 0) === 300, 'WAL snapshot holds rows that were only in the WAL');
abk(glob(ACADEMY_BACKUP_DIR . '/*.partial') === [], 'no partial file is left behind');

// Restore drill in an isolated folder: copy the snapshot, open it as the database, read and write it.
$restoreDir = sys_get_temp_dir() . '/acrestore-' . bin2hex(random_bytes(4));
mkdir($restoreDir, 0700);
copy(ACADEMY_BACKUP_DIR . '/' . $snap, $restoreDir . '/library.sqlite3');
$restored = new PDO('sqlite:' . $restoreDir . '/library.sqlite3', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
abk((string) $restored->query('PRAGMA integrity_check')->fetchColumn() === 'ok', 'restored copy passes integrity_check');
abk((int) $restored->query('SELECT COUNT(*) FROM lessons')->fetchColumn() === 300, 'restored copy has every row');
abk((string) $restored->query("SELECT body FROM lessons WHERE id = 'L7'")->fetchColumn() === str_repeat('synthetic body 7 ', 20), 'restored row is byte-identical');
$restored->exec("INSERT INTO lessons VALUES ('restored', 'x')");
abk((int) $restored->query('SELECT COUNT(*) FROM lessons')->fetchColumn() === 301, 'restored copy is writable');
abk(strtolower((string) $restored->query('PRAGMA journal_mode = WAL')->fetchColumn()) === 'wal', 'restored copy can return to WAL');

// Both methods work on their own, and each probe is removed.
$probe = academyBackupProbe($wal);
abk(count($probe) === 2 && $probe[0]['ok'] && $probe[1]['ok'], 'VACUUM INTO and the online backup both succeed');
abk($probe[0]['check']['ok'] && $probe[1]['check']['ok'], 'both probe copies pass their check');
abk(glob(ACADEMY_BACKUP_DIR . '/probe-*') === [], 'probe files are deleted: ' . implode(',', glob(ACADEMY_BACKUP_DIR . '/probe-*')));
$one = academyBackupProbe($wal, 'online');
abk(count($one) === 1 && $one[0]['method'] === 'online' && $one[0]['ok'], 'a probe can run one method');

// When VACUUM INTO cannot write (its target already exists), the online backup takes over.
$taken = ACADEMY_BACKUP_DIR . '/taken.sqlite3';
copy(ACADEMY_BACKUP_DIR . '/' . $snap, $taken);
abk(academyBackupWriteWith('vacuum', $walFile, $taken) !== null, 'VACUUM INTO refuses an existing target');
$err = academyBackupWriteWith('vacuum', $walFile, '/nonexistent-dir-' . bin2hex(random_bytes(3)) . '/x.sqlite3');
abk($err !== null && str_contains($err, 'SQLITE_'), 'a failure names the SQLite result code: ' . $err);
unlink($taken);

// An unreadable or broken snapshot fails verification.
file_put_contents(ACADEMY_BACKUP_DIR . '/broken.bin', str_repeat('not a database', 100));
abk(!academyBackupVerify(ACADEMY_BACKUP_DIR . '/broken.bin')['ok'], 'a broken file fails verification');
unlink(ACADEMY_BACKUP_DIR . '/broken.bin');

// One snapshot at a time: while another process holds the lock, a backup waits and is refused after the wait.
$lockPath = ACADEMY_BACKUP_DIR . '/.backup.lock';
$holder = proc_open([PHP_BINARY, '-r', '$f = fopen($argv[1], "c"); flock($f, LOCK_EX); echo "held\n"; fflush(STDOUT); sleep(4);', $lockPath],
    [1 => ['pipe', 'w']], $pipes);
abk(trim((string) fgets($pipes[1])) === 'held', 'another process holds the backup lock');
$t = microtime(true);
$refused = false;
try { academyBackupLocked(ACADEMY_BACKUP_DIR, static fn () => null, 1); } catch (RuntimeException $e) { $refused = str_contains($e->getMessage(), 'Another backup'); }
abk($refused && microtime(true) - $t >= 0.9, 'a concurrent backup is refused after waiting');
proc_close($holder);
$after = academyBackupBeforeImport($wal, 'import');
abk(is_file(ACADEMY_BACKUP_DIR . '/' . $after), 'the lock is free again once the holder ends');

// Interrupted snapshots are cleared, fresh ones are left alone.
touch(ACADEMY_BACKUP_DIR . '/old.sqlite3.partial', time() - 7200);
touch(ACADEMY_BACKUP_DIR . '/fresh.sqlite3.partial');
academyBackupClearPartials(ACADEMY_BACKUP_DIR);
abk(!is_file(ACADEMY_BACKUP_DIR . '/old.sqlite3.partial') && is_file(ACADEMY_BACKUP_DIR . '/fresh.sqlite3.partial'), 'stale partials removed, fresh kept');
unlink(ACADEMY_BACKUP_DIR . '/fresh.sqlite3.partial');

// Storage diagnostics: sizes, modes and a trial snapshot, without content and without touching existing snapshots.
// The probe is a job: the call answers with its id and the work runs afterwards (here: when the test runs the queue).
$queue = [];
$GLOBALS['academy_probe_runner'] = static function (callable $work) use (&$queue): bool { $queue[] = $work; return true; };
$before = academyBackupList();
$health = academyStorageHealth($wal, ['check' => true, 'probe' => true]);
abk($health['database']['file']['exists'] && $health['database']['journalMode'] === 'wal', 'health reads the database file and mode');
abk($health['database']['quickCheck'] === 'ok' && $health['backups']['newestCheck']['ok'], 'health checks the live file and the newest snapshot');
abk($health['probe']['status'] === 'queued' && $health['probe']['results'] === [] && count($queue) === 1, 'health starts a probe job without copying');
foreach ($queue as $work) $work();
$done = academyBackupProbePoll($wal, $health['probe']['jobId']);
abk($done['status'] === 'done' && $done['ok'] && count($done['results']) === 2, 'health probe job succeeds with both methods');
abk(academyBackupList() === $before, 'health leaves the snapshots as they were');
abk(!str_contains(json_encode($health + ['done' => $done]), 'synthetic body'), 'health returns no content');
abk(!in_array('probe-jobs', array_column(academyStorageHealth($wal)['backups']['files'], 'file'), true), 'the job folder is not listed as a backup file');

echo "Academy backup tests passed\n";
