<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/academy-backup.php';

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
echo "Academy backup tests passed\n";
