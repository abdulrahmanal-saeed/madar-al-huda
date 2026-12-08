<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acbk-' . bin2hex(random_bytes(4)));
require_once __DIR__ . '/../admin/storage.php';
require_once __DIR__ . '/../admin/academy-drive-import.php';

/* Two requests on one database file: WAL, job leases, no double step, no duplicate records. Synthetic text only. */
function acc(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function accLesson(string $t): array { return ['id' => 'FND-AQD-01', 'title' => ['ar' => $t, 'en' => 'Test title'], 'blocks' => [['type' => 'paragraph', 'text' => ['ar' => 'نص اختبار', 'en' => 'Test']]]]; }
$file = sys_get_temp_dir() . '/acconc-' . bin2hex(random_bytes(4)) . '.sqlite3';
$open = static function () use ($file): PDO {
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 10000');
    sqliteUseWal($db);
    return $db;
};
$a = $open();
$b = $open();
acc(strtolower((string) $a->query('PRAGMA journal_mode')->fetchColumn()) === 'wal', 'the file uses WAL');
academyMigrate($a);
academyMigrate($b); // a second process finds the migrations done
acc((int) $a->query('SELECT MAX(version) FROM academy_migrations')->fetchColumn() === ACADEMY_SCHEMA_VERSION, 'schema current');

// A reader holding an open read transaction does not block a writer (WAL).
$b->exec('BEGIN');
$b->query('SELECT COUNT(*) FROM academy_items')->fetchColumn();
$t = microtime(true);
academyTx($a, static fn () => academySave($a, 'lesson', accLesson('عنوان'), 0, 'user:1'));
acc(microtime(true) - $t < 2.0, 'a write does not wait for an open reader');
$b->exec('COMMIT');

// Job leases: a second caller is told the job is busy; the lease is released after the step; a stale lease expires.
$job = academyJobCreate($a, 'import', ['mode' => 'changed', 'dryRun' => true], 'user:1');
academyJobSave($a, $job, 'running', [], ['lessons' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0]);
$owner = academyJobLease($a, $job);
acc($owner !== null, 'first caller takes the lease');
acc(academyJobLease($b, $job) === null, 'second caller cannot take it');
$busy = academyJobWithLease($b, $job, static fn (): array => throw new LogicException('must not run'));
acc(($busy['busy'] ?? false) === true && $busy['id'] === $job && !isset($busy['lease_owner']), 'busy job returned unchanged, lease not exposed');
academyJobRelease($a, $job, $owner);
$ran = academyJobWithLease($b, $job, static fn (): array => ['ran' => true]);
acc(($ran['ran'] ?? false) === true, 'lease free again after release');
$a->prepare('UPDATE academy_import_jobs SET lease_until = ?, lease_owner = ? WHERE id = ?')->execute([time() - 1, 'crashed', $job]);
acc(academyJobLease($b, $job) !== null, 'a lease left by a crashed request expires');

// The same record saved by two connections in turn: one revision each, never a duplicate row.
$rev = (int) academyItem($a, 'lesson', 'FND-AQD-01')['revision'];
academyTx($b, static fn () => academySave($b, 'lesson', accLesson('عنوان ٢'), $rev, 'user:2'));
$stale = false;
try { academyTx($a, static fn () => academySave($a, 'lesson', accLesson('x'), $rev, 'user:1')); } catch (Throwable) { $stale = true; }
acc($stale, 'a save on a stale revision is refused, not merged');
acc((int) $a->query("SELECT COUNT(*) FROM academy_items WHERE kind = 'lesson' AND id = 'FND-AQD-01'")->fetchColumn() === 1, 'no duplicate record');
@unlink($file); @unlink($file . '-wal'); @unlink($file . '-shm');
echo "Academy concurrency tests passed\n";
