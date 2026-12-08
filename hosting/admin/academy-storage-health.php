<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-backup.php';

/*
 * Read-only storage diagnostics for the private Academy storage: what the database, its WAL/SHM files, the backup
 * folder and the media folders occupy, who owns them, how much room the file system and the PHP process allow, and
 * (on request) a trial snapshot taken the same way an import takes one and then deleted. The trial runs as a job
 * (academyBackupProbeBegin): this call returns its id at once and a later call reads the result, because a large
 * database takes longer to copy than an MCP client waits. Nothing here changes the database or removes an existing
 * file. No secret, credential or student data is returned: only paths relative to the private storage, sizes, counts,
 * modes and SQLite status codes.
 */

const ACADEMY_HEALTH_WALK_LIMIT = 200000;

/** @return array{bytes:int, files:int, dirs:int, truncated:bool} */
function academyHealthTree(string $dir): array
{
    $out = ['bytes' => 0, 'files' => 0, 'dirs' => 0, 'truncated' => false];
    if (!is_dir($dir) || is_link($dir)) return $out;
    $stack = [$dir];
    while ($stack !== []) {
        $current = array_pop($stack);
        $out['dirs']++;
        $handle = @opendir($current);
        if ($handle === false) continue;
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $current . '/' . $entry;
            if (is_link($path)) { $out['files']++; continue; }
            if (is_dir($path)) { $stack[] = $path; continue; }
            $out['files']++;
            $out['bytes'] += (int) @filesize($path);
            if ($out['files'] >= ACADEMY_HEALTH_WALK_LIMIT) { $out['truncated'] = true; closedir($handle); return $out; }
        }
        closedir($handle);
    }
    return $out;
}

/** Mode, owner and size of one file, without its contents. */
function academyHealthFile(string $path): array
{
    clearstatcache(true, $path);
    if (!file_exists($path)) return ['exists' => false];
    $stat = @stat($path) ?: [];
    $euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
    return ['exists' => true, 'bytes' => (int) ($stat['size'] ?? 0), 'mode' => sprintf('%04o', ((int) ($stat['mode'] ?? 0)) & 07777),
        'ownedByProcess' => $euid === null ? null : (int) ($stat['uid'] ?? -1) === $euid, 'readable' => is_readable($path),
        'writable' => is_writable($path), 'link' => is_link($path), 'modifiedAt' => (int) ($stat['mtime'] ?? 0)];
}

/** Output of a fixed, argument-free shell command when the host allows it (quota and df show the account limits). */
function academyHealthShell(string $command): ?string
{
    if (!function_exists('shell_exec')) return null;
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (in_array('shell_exec', $disabled, true)) return null;
    $out = @shell_exec($command . ' 2>&1');
    return is_string($out) ? mb_substr(trim($out), 0, 2000) : null;
}

function academyHealthLimits(): array
{
    $limits = [];
    if (function_exists('posix_getrlimit')) {
        $raw = @posix_getrlimit() ?: [];
        foreach (['soft filesize', 'hard filesize', 'soft openfiles', 'hard openfiles'] as $key) if (array_key_exists($key, $raw)) $limits[$key] = $raw[$key];
    }
    return $limits;
}

/**
 * @param array{check?: bool, probe?: bool, method?: ?string} $options check: PRAGMA quick_check on the live file and the
 *   newest snapshot. probe: start a probe job that takes a trial snapshot into the backup folder exactly as an import
 *   would, verifies it and deletes it; method limits it to one backup method ("vacuum" or "online").
 */
function academyStorageHealth(PDO $db, array $options = []): array
{
    $file = '';
    foreach ($db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $row) if ($row['name'] === 'main') $file = (string) $row['file'];
    $root = $file !== '' ? dirname($file) : (function_exists('storage') ? storage() : '');
    $relative = static fn (string $path): string => $root !== '' && str_starts_with($path, $root) ? ltrim(substr($path, strlen($root)), '/') : basename($path);
    $pragma = static function (string $name) use ($db): mixed {
        try { return $db->query('PRAGMA ' . $name)->fetchColumn(); } catch (Throwable $e) { return 'error: ' . $e->getMessage(); }
    };
    $out = [
        'php' => ['version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'sqlite3Extension' => class_exists('SQLite3'), 'sqlite' => class_exists('SQLite3') ? SQLite3::version()['versionString'] : null,
            'pdoSqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION), 'euid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
            'limits' => academyHealthLimits(), 'openBasedir' => (string) ini_get('open_basedir') !== '',
            'tempDir' => ['path' => sys_get_temp_dir(), 'writable' => is_writable(sys_get_temp_dir()),
                'freeBytes' => ($f = @disk_free_space(sys_get_temp_dir())) === false ? null : (int) $f,
                'envTmpdir' => getenv('TMPDIR') !== false, 'envSqliteTmpdir' => getenv('SQLITE_TMPDIR') !== false]],
        'filesystem' => ['freeBytes' => ($f = @disk_free_space($root)) === false ? null : (int) $f, 'totalBytes' => ($t = @disk_total_space($root)) === false ? null : (int) $t,
            'quota' => academyHealthShell('quota -s'), 'df' => academyHealthShell('df -P -k .'), 'dfInodes' => academyHealthShell('df -P -i .')],
        'database' => [
            'file' => academyHealthFile($file), 'wal' => academyHealthFile($file . '-wal'), 'shm' => academyHealthFile($file . '-shm'),
            'journal' => academyHealthFile($file . '-journal'), 'folder' => academyHealthFile($root),
            'journalMode' => $pragma('journal_mode'), 'pageSize' => (int) $pragma('page_size'), 'pageCount' => (int) $pragma('page_count'),
            'freelistCount' => (int) $pragma('freelist_count'), 'walAutocheckpoint' => $pragma('wal_autocheckpoint'), 'tempStore' => $pragma('temp_store'),
        ],
        'folders' => [],
        'backups' => [],
    ];
    foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) $out['folders'][$relative($dir)] = academyHealthTree($dir);
    $backupDir = academyBackupDirectory();
    $out['backups'] = ['folder' => $relative($backupDir), 'files' => array_map(static fn (string $p): array => ['file' => basename($p)] + academyHealthFile($p),
        array_values(array_filter(glob($backupDir . '/*') ?: [], 'is_file'))), 'keep' => ACADEMY_BACKUP_KEEP];
    if (!empty($options['check'])) {
        $out['database']['quickCheck'] = $pragma('quick_check(5)');
        $newest = academyBackupList()[0]['file'] ?? null;
        $out['backups']['newestCheck'] = $newest === null ? null : academyBackupVerify($backupDir . '/' . $newest);
    }
    if (!empty($options['probe'])) $out['probe'] = academyBackupProbeBegin($db, $options['method'] ?? null);
    return $out;
}
