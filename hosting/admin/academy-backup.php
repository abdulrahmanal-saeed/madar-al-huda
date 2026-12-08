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

/**
 * A trial snapshot for diagnostics: each method is tried on its own into a probe file in the backup folder, the
 * result is checked and the probe is deleted. Existing snapshots and the database are not touched.
 */
function academyBackupProbe(PDO $db): array
{
    $dir = academyBackupDirectory();
    $source = academyBackupSourceFile($db);
    if ($source === '') return ['skipped' => 'in-memory database'];
    return academyBackupLocked($dir, static function () use ($dir, $source): array {
        $out = [];
        foreach (['vacuum', 'online'] as $method) {
            $probe = $dir . '/probe-' . bin2hex(random_bytes(4)) . '.sqlite3.partial';
            $started = microtime(true);
            $error = academyBackupWriteWith($method, $source, $probe);
            $row = ['method' => $method, 'ok' => $error === null, 'seconds' => round(microtime(true) - $started, 2)];
            if ($error !== null) $row['error'] = $error;
            else { $check = academyBackupVerify($probe); unset($check['rows']); $row['check'] = $check; }
            academyBackupRemove($probe);
            $out[] = $row;
        }
        return $out;
    });
}

/** Snapshots on disk, newest first. */
function academyBackupList(): array
{
    $all = academyBackupFiles(academyBackupDirectory());
    rsort($all);
    return array_map(static fn (string $p): array => ['file' => basename($p), 'bytes' => (int) filesize($p), 'at' => (int) filemtime($p)], $all);
}
