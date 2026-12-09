<?php
declare(strict_types=1);
define('ACADEMY_BACKUP_DIR', sys_get_temp_dir() . '/acprobe-' . bin2hex(random_bytes(4)));
require __DIR__ . '/../admin/academy-backup.php';
require __DIR__ . '/../admin/academy-storage-health.php';

/*
 * The backup probe as a job (synthetic data only): the call that starts it returns at once, the work runs afterwards,
 * a later call reads the result; one method per job when asked; a worker that died is settled and the job resumes;
 * a busy backup lock leaves the job queued; the database and existing snapshots never change; no probe file, path or
 * content is left or returned.
 */
function apb(bool $ok, string $what): void { if (!$ok) { fwrite(STDERR, "FAIL: {$what}\n"); exit(1); } }
function apbRejects(callable $f, string $reason): void
{
    try { $f(); } catch (InvalidArgumentException $e) { apb(str_contains($e->getMessage(), $reason), 'wrong reason: ' . $e->getMessage()); return; }
    apb(false, 'expected a refusal: ' . $reason);
}
/** Starts a PHP child that takes an exclusive lock on $path, says "held" and keeps it for $seconds. */
function apbHold(string $path, int $seconds): array
{
    $proc = proc_open([PHP_BINARY, '-r', '$f = fopen($argv[1], "c"); flock($f, LOCK_EX); echo "held\n"; fflush(STDOUT); sleep((int) $argv[2]);', $path, (string) $seconds],
        [1 => ['pipe', 'w']], $pipes);
    apb(trim((string) fgets($pipes[1])) === 'held', 'child holds ' . basename($path));
    return [$proc, $pipes];
}

$dbFile = sys_get_temp_dir() . '/acprobe-db-' . bin2hex(random_bytes(4)) . '.sqlite3';
register_shutdown_function(static function () use ($dbFile): void {
    foreach (['', '-wal', '-shm'] as $s) @unlink($dbFile . $s);
    exec('rm -rf ' . escapeshellarg(ACADEMY_BACKUP_DIR));
});
$db = new PDO('sqlite:' . $dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->query('PRAGMA journal_mode = WAL')->fetchColumn();
$db->exec('PRAGMA wal_autocheckpoint = 0');
$db->exec('CREATE TABLE lessons(id TEXT PRIMARY KEY, body TEXT)');
$db->exec('CREATE INDEX lessons_body ON lessons(body)');
$ins = $db->prepare('INSERT INTO lessons VALUES (?, ?)');
for ($i = 0; $i < 400; $i++) $ins->execute(['L' . $i, str_repeat('synthetic probe body ' . $i . ' ', 30)]);

$content = static fn (): string => sha1(implode("\n", $db->query('SELECT id || ":" || body FROM lessons ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
$dataVersion = static fn (): int => (int) $db->query('PRAGMA data_version')->fetchColumn();
$snapshot = academyBackupBeforeImport($db, 'import');
$snapshotHash = sha1_file(ACADEMY_BACKUP_DIR . '/' . $snapshot);
$contentBefore = $content();
$versionBefore = $dataVersion();
$leftovers = static fn (): array => glob(ACADEMY_BACKUP_DIR . '/*.partial*') ?: [];

$queue = [];
$GLOBALS['academy_probe_runner'] = static function (callable $work) use (&$queue): bool { $queue[] = $work; return true; };
$drain = static function () use (&$queue): void { while ($queue !== []) (array_shift($queue))(); };

// 1. One method: the start copies nothing and answers with the job id; the work runs after the answer.
$start = academyBackupProbeBegin($db, 'online');
apb(preg_match(ACADEMY_PROBE_JOB_PATTERN, $start['jobId']) === 1, 'job id has the probe pattern');
apb($start['status'] === 'queued' && $start['methods'] === ['online'] && $start['pending'] === ['online'] && $start['results'] === [], 'start only queues one method');
apb($start['runsAfterAnswer'] === true && str_contains($start['next'], $start['jobId']) && count($queue) === 1, 'the worker is handed over, the answer says how to read it');
apb($leftovers() === [], 'nothing is written before the answer');
$json = json_encode($start);
apb(!str_contains($json, ACADEMY_BACKUP_DIR) && !str_contains($json, $dbFile) && !str_contains($json, sys_get_temp_dir()), 'no path in the answer');
$drain();
$read = academyBackupProbePoll($db, $start['jobId']);
apb($read['status'] === 'done' && $read['ok'] === true && $read['pending'] === [] && !isset($read['scheduled']), 'a later call reads the finished job');
apb(count($read['results']) === 1 && $read['results'][0]['method'] === 'online' && $read['results'][0]['check']['quickCheck'] === 'ok', 'only the asked method ran, checked');
apb(!isset($read['results'][0]['check']['rows']) && !str_contains(json_encode($read), 'synthetic'), 'no table rows or content returned');
apb($read['databaseBytes'] > 0, 'the database size is reported for progress');
apb($leftovers() === [], 'the probe file is removed');

// 2. A second worker on a finished job (or a duplicate hand-over) does not run the methods again.
$again = academyBackupProbeRun($dbFile, $start['jobId']);
apb(count($again['results']) === 1, 'a finished job is not run twice');

// 3. Both methods by default.
$both = academyBackupProbeBegin($db);
apb($both['methods'] === ACADEMY_BACKUP_METHODS, 'without method, both are probed');
$drain();
$read = academyBackupProbePoll($db, $both['jobId']);
apb($read['ok'] && array_column($read['results'], 'method') === ['vacuum', 'online'], 'VACUUM INTO then the online backup');

// 4. Refusals: unknown method, unknown or malformed job id (no path is ever built from it).
apbRejects(fn () => academyBackupProbeBegin($db, 'copy'), 'Unknown backup method');
apbRejects(fn () => academyBackupProbePoll($db, 'probe-20261208-000000-deadbeef'), 'Unknown probe job');
apbRejects(fn () => academyBackupProbePoll($db, '../../library'), 'Unknown probe job');
apbRejects(fn () => academyBackupProbePoll($db, 'job-20261208-000000-deadbeef'), 'Unknown probe job');
$memory = new PDO('sqlite::memory:');
apbRejects(fn () => academyBackupProbeBegin($memory), 'in-memory');

// 5. While a worker runs: the job reports the running method and how far its trial file got, and is not taken over.
$live = academyBackupProbeStart($db, 'vacuum');
$state = academyBackupProbeRead($live['id']);
$state['status'] = 'running';
$state['running'] = ['method' => 'vacuum', 'startedAt' => time() - 42];
academyBackupProbeWrite($state);
file_put_contents(academyBackupProbeFile($live['id'], 'vacuum'), str_repeat("\0", 8192));
[$holder, $pipes] = apbHold(academyBackupProbeJobPath($live['id'], 'lock'), 3);
$queue = [];
$running = academyBackupProbePoll($db, $live['id']);
apb($running['status'] === 'running' && $running['running']['method'] === 'vacuum' && $running['running']['bytesWritten'] === 8192, 'progress of the running method');
apb($running['running']['seconds'] >= 42 && $running['results'] === [] && $queue === [], 'a live worker is left alone');
apb(!str_contains(json_encode($running), ACADEMY_BACKUP_DIR), 'progress carries no path');
$second = academyBackupProbeRun($dbFile, $live['id']);
apb($second['results'] === [] && $second['running']['method'] === 'vacuum' && filesize(academyBackupProbeFile($live['id'], 'vacuum')) === 8192, 'a second worker does not take over a live job');

// 6. The worker is gone (the host stopped the request): the method is recorded as interrupted, its file removed,
//    it is not retried, and the job resumes with what is left.
proc_close($holder);
$state = academyBackupProbeRead($live['id']);
$state['methods'] = ['vacuum', 'online'];
academyBackupProbeWrite($state);
$settled = academyBackupProbePoll($db, $live['id']);
apb($settled['results'][0]['method'] === 'vacuum' && $settled['results'][0]['ok'] === false && str_contains($settled['results'][0]['error'], 'interrupted'), 'dead worker settled as interrupted');
apb(!is_file(academyBackupProbeFile($live['id'], 'vacuum')), 'its trial file is removed');
apb($settled['status'] === 'queued' && $settled['pending'] === ['online'] && $settled['scheduled'] === true && count($queue) === 1, 'the job resumes with the method left');
$drain();
$read = academyBackupProbePoll($db, $live['id']);
apb($read['status'] === 'done' && $read['ok'] === false && count($read['results']) === 2 && $read['results'][1]['ok'], 'online ran, vacuum stays interrupted');

// 7. A leftover trial file from a worker that died is removed by the next worker (under the backup lock).
$stray = ACADEMY_BACKUP_DIR . '/probe-20261208-000000-0000abcd-vacuum.sqlite3.partial';
file_put_contents($stray, 'left by a worker that died');
$sweep = academyBackupProbeBegin($db, 'online');
$drain();
apb(!is_file($stray) && $leftovers() === [], 'stray probe file swept');

// 8. Another backup holds the lock: the job stays queued with the reason, then resumes once the lock is free.
$busy = academyBackupProbeBegin($db, 'online');
$queue = [];
[$holder, $pipes] = apbHold(ACADEMY_BACKUP_DIR . '/.backup.lock', 3);
$waited = academyBackupProbeRun($dbFile, $busy['jobId'], 1);
apb($waited['status'] === 'queued' && $waited['results'] === [] && str_contains($waited['lastError'], 'Another backup'), 'busy lock leaves the job queued');
apb(str_contains(json_encode(academyBackupProbePoll($db, $busy['jobId'])), 'Another backup'), 'the reason is shown');
proc_close($holder);
$drain();
$read = academyBackupProbePoll($db, $busy['jobId']);
apb($read['status'] === 'done' && $read['ok'] && !isset($read['lastError']), 'the job finished once the lock was free');

// 9. Without a test runner: a separate PHP process starts the job and ends; the work runs at its shutdown (in CLI no
//    early answer is possible, so runsAfterAnswer is false) and the result is there for a later call.
$child = '$db = new PDO("sqlite:" . $argv[2]); define("ACADEMY_BACKUP_DIR", $argv[3]); require $argv[1];'
    . ' echo json_encode(academyBackupProbeBegin($db, "online"));';
$proc = proc_open([PHP_BINARY, '-r', $child, __DIR__ . '/../admin/academy-backup.php', $dbFile, ACADEMY_BACKUP_DIR], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$answer = json_decode((string) stream_get_contents($pipes[1]), true);
$errors = stream_get_contents($pipes[2]);
apb(proc_close($proc) === 0 && is_array($answer), 'child started a probe: ' . $errors);
apb($answer['status'] === 'queued' && $answer['runsAfterAnswer'] === false, 'CLI cannot answer first and says so');
$read = academyBackupProbePoll($db, $answer['jobId']);
apb($read['status'] === 'done' && $read['ok'] && !isset($read['scheduled']), 'the work ran after the call and the result was kept');

// 10. Health with probe=true starts the job; the backups list holds files only.
$health = academyStorageHealth($db, ['probe' => true, 'method' => 'vacuum']);
apb($health['probe']['status'] === 'queued' && $health['probe']['methods'] === ['vacuum'], 'health starts a one-method job');
$drain();
apb(academyBackupProbePoll($db, $health['probe']['jobId'])['ok'], 'health job finished');
apb(!in_array('probe-jobs', array_column($health['backups']['files'], 'file'), true), 'job folder not listed as a backup');

// 11. Old job files are pruned when a new job starts.
$oldId = 'probe-20261101-000000-0000beef';
academyBackupProbeWrite(['id' => $oldId, 'status' => 'done', 'methods' => ['online'], 'results' => [], 'running' => null, 'databaseBytes' => 0, 'createdAt' => 0, 'finishedAt' => 0]);
touch(academyBackupProbeJobPath($oldId), time() - ACADEMY_PROBE_JOB_KEEP - 60);
academyBackupProbeBegin($db, 'online');
$drain();
apbRejects(fn () => academyBackupProbeRead($oldId), 'Unknown probe job');

// The database and the existing snapshot never changed; job files are private; no probe file is left.
apb($dataVersion() === $versionBefore, 'no other connection changed the database');
apb($content() === $contentBefore, 'database content unchanged');
apb(array_column(academyBackupList(), 'file') === [$snapshot] && sha1_file(ACADEMY_BACKUP_DIR . '/' . $snapshot) === $snapshotHash, 'existing snapshot untouched');
apb($leftovers() === [], 'no probe file left: ' . implode(',', $leftovers()));
foreach (glob(academyBackupProbeJobsDir() . '/*.json') ?: [] as $f) apb((fileperms($f) & 0777) === 0600, 'job file is private: ' . basename($f));

echo "Academy backup probe job tests passed\n";
