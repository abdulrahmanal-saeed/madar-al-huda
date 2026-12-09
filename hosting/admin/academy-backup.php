<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';

/*
 * A consistent snapshot of the whole database taken before a bulk Drive import writes anything, so a bad import can
 * be undone by restoring the file. Snapshots sit next to the other private storage, are not served, and only the
 * newest few are kept. If no verified snapshot can be taken the import does not start.
 *
 * How a snapshot is written:
 *  - one at a time (an exclusive lock file in the backup folder; a second import waits briefly, then is refused);
 *  - into "<name>.partial" through a separate connection with its own busy timeout, so nothing half-written ever
 *    looks like a snapshot;
 *  - first with VACUUM INTO (sorting in memory, so the system temp folder is not needed), and if SQLite refuses, with
 *    the online backup API (a page copy that needs no temp space at all);
 *  - then opened and checked (quick_check and the table list) before it is renamed into place;
 *  - only after that are older snapshots pruned. When the free space is below what the copy needs, the oldest
 *    snapshots are pruned first, always keeping the newest one until the new snapshot has been verified.
 * Every failure names the SQLite result code (with the extended code) of each method tried.
 */

const ACADEMY_BACKUP_KEEP = 5;
const ACADEMY_BACKUP_MIN_FREE = 64 * 1024 * 1024;
const ACADEMY_BACKUP_LOCK_WAIT = 30;
const ACADEMY_BACKUP_BUSY_MS = 15000;

/** Names of the SQLite result codes a snapshot can meet (primary and extended). */
const ACADEMY_SQLITE_CODES = [
    5 => 'SQLITE_BUSY', 8 => 'SQLITE_READONLY', 10 => 'SQLITE_IOERR', 11 => 'SQLITE_CORRUPT', 13 => 'SQLITE_FULL', 14 => 'SQLITE_CANTOPEN',
    266 => 'SQLITE_IOERR_READ', 522 => 'SQLITE_IOERR_SHORT_READ', 778 => 'SQLITE_IOERR_WRITE', 1034 => 'SQLITE_IOERR_FSYNC',
    1290 => 'SQLITE_IOERR_DIR_FSYNC', 1546 => 'SQLITE_IOERR_TRUNCATE', 1802 => 'SQLITE_IOERR_FSTAT', 2058 => 'SQLITE_IOERR_UNLOCK',
    2314 => 'SQLITE_IOERR_RDLOCK', 2570 => 'SQLITE_IOERR_DELETE', 3082 => 'SQLITE_IOERR_NOMEM', 3338 => 'SQLITE_IOERR_ACCESS',
    3594 => 'SQLITE_IOERR_CHECKRESERVEDLOCK', 3850 => 'SQLITE_IOERR_LOCK', 4106 => 'SQLITE_IOERR_CLOSE', 4618 => 'SQLITE_IOERR_SHMOPEN',
    4874 => 'SQLITE_IOERR_SHMSIZE', 5130 => 'SQLITE_IOERR_SHMLOCK', 5386 => 'SQLITE_IOERR_SHMMAP', 5642 => 'SQLITE_IOERR_SEEK',
    6154 => 'SQLITE_IOERR_MMAP', 6410 => 'SQLITE_IOERR_GETTEMPPATH', 517 => 'SQLITE_BUSY_SNAPSHOT', 261 => 'SQLITE_BUSY_RECOVERY',
];

function academyBackupDirectory(): string
{
    $dir = defined('ACADEMY_BACKUP_DIR') ? (string) constant('ACADEMY_BACKUP_DIR')
        : (function_exists('storage') ? storage() . '/academy-backups' : throw new RuntimeException('No private place for a backup is configured; the import was not started'));
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('The backup folder is unavailable; the import was not started');
    if (!is_writable($dir)) throw new RuntimeException('The backup folder is not writable by the web server; the import was not started');
    return $dir;
}

/** The main database file of a connection ('' for an in-memory or temporary database). */
function academyBackupSourceFile(PDO $db): string
{
    $stmt = @$db->query('PRAGMA database_list');
    $file = '';
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) if ($row['name'] === 'main') $file = (string) $row['file'];
    $stmt->closeCursor();
    return $file;
}

function academySqliteCodeName(?int $code): string
{
    if ($code === null) return 'unknown';
    return (ACADEMY_SQLITE_CODES[$code] ?? ACADEMY_SQLITE_CODES[$code & 0xff] ?? 'SQLITE_' . $code) . ' (' . $code . ')';
}

/** "<method>: <extended code name>: <message>" for the last error of a SQLite3 connection. */
function academyBackupError(string $method, ?SQLite3 $db, ?Throwable $e = null): string
{
    if ($db !== null && $db->lastErrorCode() !== 0) {
        $ext = method_exists($db, 'lastExtendedErrorCode') ? $db->lastExtendedErrorCode() : $db->lastErrorCode();
        return $method . ': ' . academySqliteCodeName($ext) . ': ' . $db->lastErrorMsg();
    }
    return $method . ': ' . ($e !== null ? mb_substr($e->getMessage(), 0, 200) : 'failed without a SQLite error');
}

function academyBackupOpen(string $file, int $flags): SQLite3
{
    $db = new SQLite3($file, $flags);
    $db->enableExceptions(false);
    if (method_exists($db, 'enableExtendedResultCodes')) $db->enableExtendedResultCodes(true);
    $db->busyTimeout(ACADEMY_BACKUP_BUSY_MS);
    return $db;
}

/**
 * Writes a copy of $source into $target with the given method ("vacuum" or "online"). Returns null on success, or the
 * error text. $target must not exist.
 */
function academyBackupWriteWith(string $method, string $source, string $target): ?string
{
    if (!class_exists('SQLite3')) {
        // Without the SQLite3 extension only VACUUM INTO through PDO is available (PDO reports the primary code only).
        if ($method !== 'vacuum') return 'online backup: the SQLite3 extension is not installed';
        try {
            $pdo = new PDO('sqlite:' . $source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = ' . ACADEMY_BACKUP_BUSY_MS);
            $pdo->exec('PRAGMA temp_store = MEMORY');
            $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
            $pdo = null;
            $copy = new PDO('sqlite:' . $target, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $copy->query('PRAGMA journal_mode = DELETE')->fetchColumn();
            $copy = null;
            academyBackupRemove($target, false);
            return null;
        } catch (Throwable $e) {
            return 'VACUUM INTO (PDO): ' . mb_substr($e->getMessage(), 0, 200);
        }
    }
    $src = $dst = null;
    $done = static function (string $target): ?string {
        // A copy of a WAL database is itself marked WAL; a snapshot is kept as one self-contained file instead.
        $db = null;
        try {
            $db = academyBackupOpen($target, SQLITE3_OPEN_READWRITE);
            $mode = @$db->querySingle('PRAGMA journal_mode = DELETE');
            return $mode === 'delete' ? null : academyBackupError('journal mode', $db);
        } finally {
            $db?->close();
            academyBackupRemove($target, false);
        }
    };
    try {
        $src = academyBackupOpen($source, SQLITE3_OPEN_READWRITE);
        if ($method === 'vacuum') {
            // Index rebuilds sort in memory instead of in the system temp folder (which shared hosts often cap).
            @$src->exec('PRAGMA temp_store = MEMORY');
            if (!@$src->exec("VACUUM INTO '" . SQLite3::escapeString($target) . "'")) return academyBackupError('VACUUM INTO', $src);
            $src->close();
            $src = null;
            return $done($target);
        }
        $dst = academyBackupOpen($target, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        if (!@$src->backup($dst)) return academyBackupError('online backup', $src->lastErrorCode() !== 0 ? $src : $dst);
        $dst->close();
        $dst = null;
        return $done($target);
    } catch (Throwable $e) {
        return academyBackupError($method === 'vacuum' ? 'VACUUM INTO' : 'online backup', $src, $e);
    } finally {
        $dst?->close();
        $src?->close();
    }
}

/**
 * Opens a snapshot read-only and checks it: quick_check, the tables it holds and their row counts.
 * @return array{ok: bool, quickCheck: string, tables: int, rows: array<string,int>, bytes: int, error?: string}
 */
function academyBackupVerify(string $path): array
{
    clearstatcache(true, $path);
    $out = ['ok' => false, 'quickCheck' => '', 'tables' => 0, 'rows' => [], 'bytes' => is_file($path) ? (int) filesize($path) : 0];
    if ($out['bytes'] === 0) return $out + ['error' => 'missing or empty'];
    if (!class_exists('SQLite3')) {
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
            $out['quickCheck'] = (string) $pdo->query('PRAGMA quick_check(1)')->fetchColumn();
            foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t)
                $out['rows'][(string) $t] = (int) $pdo->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', (string) $t) . '"')->fetchColumn();
            $out['tables'] = count($out['rows']);
            $out['ok'] = $out['quickCheck'] === 'ok' && $out['tables'] > 0;
        } catch (Throwable $e) {
            $out['error'] = mb_substr($e->getMessage(), 0, 200);
        }
        return $out;
    }
    $db = null;
    try {
        $db = academyBackupOpen($path, SQLITE3_OPEN_READONLY);
        $check = @$db->querySingle('PRAGMA quick_check(1)');
        $out['quickCheck'] = is_string($check) ? $check : academyBackupError('quick_check', $db);
        $res = @$db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        while ($res !== false && ($row = $res->fetchArray(SQLITE3_NUM)) !== false) {
            $count = $db->querySingle('SELECT COUNT(*) FROM "' . str_replace('"', '""', (string) $row[0]) . '"');
            $out['rows'][(string) $row[0]] = (int) $count;
        }
        $out['tables'] = count($out['rows']);
        $out['ok'] = $out['quickCheck'] === 'ok' && $out['tables'] > 0;
    } catch (Throwable $e) {
        $out['error'] = mb_substr($e->getMessage(), 0, 200);
    } finally {
        $db?->close();
    }
    return $out;
}

/** Removes a snapshot file ($main) and the WAL/SHM/journal files SQLite may have left beside it. */
function academyBackupRemove(string $path, bool $main = true): void
{
    foreach (['-wal', '-shm', '-journal'] as $suffix) if (is_file($path . $suffix)) @unlink($path . $suffix);
    if ($main && is_file($path)) @unlink($path);
}

/** Runs $work while holding the backup lock; refuses after ACADEMY_BACKUP_LOCK_WAIT seconds. */
function academyBackupLocked(string $dir, callable $work, int $wait = ACADEMY_BACKUP_LOCK_WAIT): mixed
{
    $lock = @fopen($dir . '/.backup.lock', 'c');
    if ($lock === false) throw new RuntimeException('The backup lock could not be opened; the import was not started');
    try {
        $until = microtime(true) + $wait;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) throw new RuntimeException('Another backup is being written; try again in a minute (the import was not started)');
            usleep(250000);
        }
        try { return $work(); } finally { flock($lock, LOCK_UN); }
    } finally {
        fclose($lock);
    }
}

/** Snapshot files oldest first. */
function academyBackupFiles(string $dir): array
{
    $all = glob($dir . '/academy-*.sqlite3') ?: [];
    sort($all);
    return $all;
}

/**
 * Makes room for a copy of $need bytes by removing the oldest snapshots, never the newest one.
 * @return list<string> removed file names
 */
function academyBackupMakeRoom(string $dir, int $need): array
{
    $removed = [];
    $all = academyBackupFiles($dir);
    while (count($all) > 1 && (int) (@disk_free_space($dir) ?: 0) < $need) {
        $old = array_shift($all);
        if (@unlink($old)) $removed[] = basename($old);
        clearstatcache();
    }
    return $removed;
}

/** Removes leftovers of interrupted snapshots older than an hour. */
function academyBackupClearPartials(string $dir): void
{
    foreach (glob($dir . '/*.partial') ?: [] as $partial) if (@filemtime($partial) < time() - 3600) academyBackupRemove($partial);
}

/** @return string the snapshot file name (no path) */
function academyBackupBeforeImport(PDO $db, string $label): string
{
    $dir = academyBackupDirectory();
    $source = academyBackupSourceFile($db);
    return academyBackupLocked($dir, static function () use ($db, $dir, $source): string {
        academyBackupClearPartials($dir);
        clearstatcache();
        $size = $source === '' ? 0 : (int) @filesize($source) + (int) @filesize($source . '-wal');
        $need = max(ACADEMY_BACKUP_MIN_FREE, $size + ACADEMY_BACKUP_MIN_FREE);
        $free = @disk_free_space($dir);
        if ($free === false) throw new RuntimeException('The free disk space could not be read; the import was not started');
        if ($free < $need) academyBackupMakeRoom($dir, $need);
        clearstatcache();
        $free = (int) @disk_free_space($dir);
        if ($free < $need) throw new RuntimeException(sprintf('Not enough free disk for a backup (%d MB free, %d MB needed); the import was not started',
            intdiv($free, 1048576), intdiv($need, 1048576)));
        $name = 'academy-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite3';
        $path = $dir . '/' . $name;
        $partial = $path . '.partial';
        $errors = [];
        if ($source === '') {
            // An in-memory database (tests) has no file to open again: copy through the same connection.
            try { @$db->exec('VACUUM INTO ' . $db->quote($partial)); } catch (Throwable $e) { $errors[] = 'VACUUM INTO: ' . mb_substr($e->getMessage(), 0, 200); }
        } else {
            foreach (['vacuum', 'online'] as $method) {
                academyBackupRemove($partial);
                $error = academyBackupWriteWith($method, $source, $partial);
                if ($error === null) { $errors = []; break; }
                $errors[] = $error;
            }
        }
        if ($errors !== []) {
            academyBackupRemove($partial);
            throw new RuntimeException('The backup could not be written (' . mb_substr(implode('; ', $errors), 0, 600) . '); the import was not started');
        }
        $check = academyBackupVerify($partial);
        if (!$check['ok']) {
            academyBackupRemove($partial);
            throw new RuntimeException('The backup did not pass its check (' . ($check['error'] ?? $check['quickCheck']) . '); the import was not started');
        }
        @chmod($partial, 0600);
        if (!@rename($partial, $path)) {
            academyBackupRemove($partial);
            throw new RuntimeException('The backup could not be put in place; the import was not started');
        }
        $all = academyBackupFiles($dir);
        foreach (array_slice($all, 0, max(0, count($all) - ACADEMY_BACKUP_KEEP)) as $old) academyBackupRemove($old);
        return $name;
    });
}

/** The ways a snapshot is written, in the order an import tries them. */
const ACADEMY_BACKUP_METHODS = ['vacuum', 'online'];

/** @return list<string> the one method asked for, or all of them; refuses an unknown name */
function academyBackupProbeMethods(?string $method): array
{
    if ($method === null) return ACADEMY_BACKUP_METHODS;
    if (!in_array($method, ACADEMY_BACKUP_METHODS, true)) throw new InvalidArgumentException('Unknown backup method; use one of: ' . implode(', ', ACADEMY_BACKUP_METHODS));
    return [$method];
}

/** One trial copy with one method into $probe, checked, then removed whatever happened. No table names or rows are kept. */
function academyBackupProbeOne(string $method, string $source, string $probe): array
{
    $started = microtime(true);
    try {
        $error = academyBackupWriteWith($method, $source, $probe);
        $row = ['method' => $method, 'ok' => $error === null, 'seconds' => round(microtime(true) - $started, 2)];
        if ($error !== null) $row['error'] = $error;
        else { $check = academyBackupVerify($probe); unset($check['rows']); $row['check'] = $check; $row['ok'] = $check['ok']; }
        return $row;
    } finally {
        academyBackupRemove($probe);
    }
}

/**
 * A trial snapshot for diagnostics, run in this request: each method (or the one given) is tried on its own into a
 * probe file in the backup folder, the result is checked and the probe is deleted. Existing snapshots and the database
 * are not touched. A large database can take longer than an MCP client waits: MCP uses the probe job below.
 */
function academyBackupProbe(PDO $db, ?string $method = null): array
{
    $methods = academyBackupProbeMethods($method);
    $dir = academyBackupDirectory();
    $source = academyBackupSourceFile($db);
    if ($source === '') return ['skipped' => 'in-memory database'];
    return academyBackupLocked($dir, static function () use ($dir, $source, $methods): array {
        $out = [];
        foreach ($methods as $m) $out[] = academyBackupProbeOne($m, $source, $dir . '/probe-' . bin2hex(random_bytes(4)) . '.sqlite3.partial');
        return $out;
    });
}

// ---------- probe jobs ----------
/*
 * On production a trial VACUUM INTO of a 380 MB database had written 353 MB when the MCP client gave up after 60 s: the
 * probe finished and cleaned up on the server, but its answer was lost. So for MCP the probe is a job:
 *  - its state is a small JSON file in "<backup folder>/probe-jobs", never a database row (a probe must not change the
 *    database it copies);
 *  - the work starts after the answer has been sent where the server allows it (PHP-FPM, LiteSpeed), otherwise at the
 *    very end of the request; either way the result is saved after each method;
 *  - a later call reads the job: while a method runs, how many bytes its trial file holds; once done, each result;
 *  - a worker holds the job's lock file while it runs. A method still marked running when no worker holds the lock
 *    was cut short (the host stopped the request): it is recorded as interrupted, its trial file is removed, it is not
 *    retried, and the job resumes with the methods left;
 *  - every trial file is written under the backup lock, so a worker that holds it removes any probe file it finds.
 */
const ACADEMY_PROBE_JOB_PATTERN = '/\Aprobe-\d{8}-\d{6}-[a-f0-9]{8}\z/';
const ACADEMY_PROBE_JOB_KEEP = 7 * 86400;

function academyBackupProbeJobsDir(): string
{
    $dir = academyBackupDirectory() . '/probe-jobs';
    if ((!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('The probe job folder is unavailable');
    return $dir;
}

function academyBackupProbeJobPath(string $id, string $ext = 'json'): string
{
    if (preg_match(ACADEMY_PROBE_JOB_PATTERN, $id) !== 1) throw new InvalidArgumentException('Unknown probe job');
    return academyBackupProbeJobsDir() . '/' . $id . '.' . $ext;
}

/** Where a job writes its trial copy for one method (in the backup folder, like an import's snapshot). */
function academyBackupProbeFile(string $id, string $method): string
{
    return academyBackupDirectory() . '/' . $id . '-' . $method . '.sqlite3.partial';
}

function academyBackupProbeRead(string $id): array
{
    $path = academyBackupProbeJobPath($id);
    clearstatcache(true, $path);
    $raw = is_file($path) ? @file_get_contents($path) : false;
    $state = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($state) || ($state['id'] ?? null) !== $id) throw new InvalidArgumentException('Unknown probe job');
    return $state;
}

function academyBackupProbeWrite(array $state): void
{
    $path = academyBackupProbeJobPath((string) $state['id']);
    $tmp = $path . '.' . bin2hex(random_bytes(3)) . '.tmp';
    if (@file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) throw new RuntimeException('The probe job could not be saved');
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('The probe job could not be saved'); }
}

/** @return resource|null the job's lock, held for as long as a worker runs it; null when another worker has it */
function academyBackupProbeClaim(string $id)
{
    $handle = @fopen(academyBackupProbeJobPath($id, 'lock'), 'c');
    if ($handle === false) throw new RuntimeException('The probe job lock could not be opened');
    if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return null; }
    return $handle;
}

/** @param resource $handle */
function academyBackupProbeRelease($handle): void
{
    flock($handle, LOCK_UN);
    fclose($handle);
}

/** @return list<string> methods without a result yet */
function academyBackupProbePending(array $state): array
{
    return array_values(array_diff($state['methods'], array_column($state['results'], 'method')));
}

/** Records a method left running by a worker that is gone as interrupted and removes its trial file. Hold the claim. */
function academyBackupProbeSettle(array $state): array
{
    if (!is_array($state['running'] ?? null)) return $state;
    $method = (string) $state['running']['method'];
    academyBackupRemove(academyBackupProbeFile((string) $state['id'], $method));
    $state['results'][] = ['method' => $method, 'ok' => false, 'seconds' => max(0, time() - (int) $state['running']['startedAt']),
        'error' => 'interrupted: the request running it ended before it finished (the host may stop long requests); its trial file was removed'];
    $state['running'] = null;
    if (academyBackupProbePending($state) === []) { $state['status'] = 'done'; $state['finishedAt'] = time(); }
    else $state['status'] = 'queued';
    academyBackupProbeWrite($state);
    return $state;
}

/** Creates a probe job (nothing is copied yet). */
function academyBackupProbeStart(PDO $db, ?string $method = null): array
{
    $methods = academyBackupProbeMethods($method);
    $source = academyBackupSourceFile($db);
    if ($source === '') throw new InvalidArgumentException('An in-memory database has no file to probe');
    $dir = academyBackupProbeJobsDir();
    foreach (glob($dir . '/probe-*') ?: [] as $old) if ((int) @filemtime($old) < time() - ACADEMY_PROBE_JOB_KEEP) @unlink($old);
    clearstatcache();
    $state = ['id' => 'probe-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)), 'status' => 'queued', 'methods' => $methods, 'results' => [],
        'running' => null, 'databaseBytes' => (int) @filesize($source) + (int) @filesize($source . '-wal'), 'createdAt' => time(), 'finishedAt' => null];
    academyBackupProbeWrite($state);
    return $state;
}

/**
 * The worker: runs the job's remaining methods one by one under the backup lock and saves the job after each. Safe
 * to call more than once: a second worker on the same job returns at once, and a finished job is left as it is. When
 * another backup holds the lock past $lockWait seconds the job stays queued (lastError says why) for a later call.
 */
function academyBackupProbeRun(string $source, string $id, int $lockWait = ACADEMY_BACKUP_LOCK_WAIT): array
{
    $claim = academyBackupProbeClaim($id);
    if ($claim === null) return academyBackupProbeRead($id);
    $current = null;
    $cleanup = static function () use (&$current): void { if ($current !== null) academyBackupRemove($current); $current = null; };
    // Even a fatal error (a time limit) runs shutdown functions: the trial file does not stay behind.
    register_shutdown_function($cleanup);
    $state = null;
    try {
        $state = academyBackupProbeSettle(academyBackupProbeRead($id));
        if (academyBackupProbePending($state) === []) return $state;
        $dir = academyBackupDirectory();
        return academyBackupLocked($dir, static function () use ($dir, $source, $id, &$state, &$current): array {
            // Under the backup lock no other probe is writing: a probe file found here was left by a worker that is gone.
            foreach (glob($dir . '/probe-*.partial') ?: [] as $left) academyBackupRemove($left);
            unset($state['lastError']);
            $state['status'] = 'running';
            foreach (academyBackupProbePending($state) as $method) {
                $current = academyBackupProbeFile($id, $method);
                $state['running'] = ['method' => $method, 'startedAt' => time()];
                academyBackupProbeWrite($state);
                $row = academyBackupProbeOne($method, $source, $current);
                $current = null;
                $state['results'][] = $row;
                $state['running'] = null;
                academyBackupProbeWrite($state);
            }
            $state['status'] = 'done';
            $state['finishedAt'] = time();
            academyBackupProbeWrite($state);
            return $state;
        }, $lockWait);
    } catch (Throwable $e) {
        if ($state === null) throw $e;
        $state['status'] = 'queued';
        $state['running'] = null;
        $state['lastError'] = str_contains($e->getMessage(), 'Another backup') ? 'Another backup is being written; read the job again in a minute and it resumes'
            : mb_substr($e->getMessage(), 0, 300);
        try { academyBackupProbeWrite($state); } catch (Throwable) {}
        return $state;
    } finally {
        $cleanup();
        academyBackupProbeRelease($claim);
    }
}

/**
 * Hands the worker over to run after the answer has been sent (PHP-FPM, LiteSpeed), otherwise at the end of the request.
 * Tests replace the runner through $GLOBALS['academy_probe_runner'] (a callable that receives the work).
 * @return bool whether the answer is sent before the work starts
 */
function academyBackupProbeSchedule(string $source, string $id): bool
{
    $work = static function () use ($source, $id): void { academyBackupProbeRun($source, $id); };
    $runner = $GLOBALS['academy_probe_runner'] ?? null;
    if (is_callable($runner)) return $runner($work) !== false;
    register_shutdown_function(static function () use ($work): void {
        ignore_user_abort(true);
        @set_time_limit(0);
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
        try { $work(); } catch (Throwable $e) { error_log('academy backup probe: ' . $e->getMessage()); }
    });
    return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
}

/** A job as an answer: no paths and no content. While a method runs: its name, seconds so far and bytes written. */
function academyBackupProbeView(array $state, bool $workerAlive): array
{
    $view = ['jobId' => $state['id'], 'status' => $state['status'], 'methods' => $state['methods'], 'pending' => academyBackupProbePending($state),
        'results' => $state['results'], 'databaseBytes' => $state['databaseBytes'], 'createdAt' => $state['createdAt'], 'finishedAt' => $state['finishedAt'],
        'ok' => $state['status'] === 'done' ? !in_array(false, array_column($state['results'], 'ok'), true) : null];
    if (is_array($state['running'] ?? null) && $workerAlive) {
        $file = academyBackupProbeFile((string) $state['id'], (string) $state['running']['method']);
        clearstatcache(true, $file);
        $view['running'] = ['method' => $state['running']['method'], 'seconds' => max(0, time() - (int) $state['running']['startedAt']),
            'bytesWritten' => is_file($file) ? (int) filesize($file) : 0];
    }
    if (isset($state['lastError'])) $view['lastError'] = $state['lastError'];
    return $view;
}

/** Starts a probe job and schedules its worker. Returns at once with the job id to read later. */
function academyBackupProbeBegin(PDO $db, ?string $method = null): array
{
    $state = academyBackupProbeStart($db, $method);
    $early = academyBackupProbeSchedule(academyBackupSourceFile($db), (string) $state['id']);
    return academyBackupProbeView($state, false) + ['runsAfterAnswer' => $early,
        'next' => 'Read the result with academy_storage_health and probeJob="' . $state['id'] . '" (call again while status is queued or running).'];
}

/**
 * Reads a job for a later call. When no worker holds it, a method left running is settled as interrupted, and if
 * methods remain a worker is scheduled again (scheduled=true): the job resumes, like a Drive job step.
 */
function academyBackupProbePoll(PDO $db, string $id): array
{
    academyBackupProbeRead($id);
    $claim = academyBackupProbeClaim($id);
    if ($claim === null) return academyBackupProbeView(academyBackupProbeRead($id), true);
    try {
        $state = academyBackupProbeSettle(academyBackupProbeRead($id));
    } finally {
        academyBackupProbeRelease($claim);
    }
    if (academyBackupProbePending($state) === []) return academyBackupProbeView($state, false);
    $source = academyBackupSourceFile($db);
    if ($source === '') throw new InvalidArgumentException('An in-memory database has no file to probe');
    return academyBackupProbeView($state, false) + ['scheduled' => true, 'runsAfterAnswer' => academyBackupProbeSchedule($source, $id)];
}

/** Snapshots on disk, newest first. */
function academyBackupList(): array
{
    $all = academyBackupFiles(academyBackupDirectory());
    rsort($all);
    return array_map(static fn (string $p): array => ['file' => basename($p), 'bytes' => (int) filesize($p), 'at' => (int) filemtime($p)], $all);
}
