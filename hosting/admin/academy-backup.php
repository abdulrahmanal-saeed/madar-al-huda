<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';

/*
 * A consistent snapshot of the whole database (VACUUM INTO) taken before a bulk Drive import writes anything, so a
 * bad import can be undone by restoring the file. Snapshots sit next to the other private storage, are not served,
 * and only the newest few are kept. If the snapshot cannot be taken the import does not start.
 */

const ACADEMY_BACKUP_KEEP = 5;
const ACADEMY_BACKUP_MIN_FREE = 64 * 1024 * 1024;

function academyBackupDirectory(): string
{
    $dir = defined('ACADEMY_BACKUP_DIR') ? (string) constant('ACADEMY_BACKUP_DIR')
        : (function_exists('storage') ? storage() . '/academy-backups' : throw new RuntimeException('No private place for a backup is configured; the import was not started'));
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) throw new RuntimeException('The backup folder is unavailable; the import was not started');
    return $dir;
}

/** @return string the snapshot file name (no path) */
function academyBackupBeforeImport(PDO $db, string $label): string
{
    $dir = academyBackupDirectory();
    $free = @disk_free_space($dir);
    if ($free === false || $free < ACADEMY_BACKUP_MIN_FREE) throw new RuntimeException('Not enough free disk for a backup; the import was not started');
    $name = 'academy-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite3';
    $path = $dir . '/' . $name;
    try {
        // A fresh connection to the same file: VACUUM refuses to run while this connection has an unfinished
        // statement (a half-read cursor anywhere in the request), and a snapshot of committed data is what we want.
        $file = '';
        foreach ($db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $row) if ($row['name'] === 'main') $file = (string) $row['file'];
        $source = $file !== '' ? new PDO('sqlite:' . $file) : $db;
        $source->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $source->exec('VACUUM INTO ' . $source->quote($path));
    } catch (Throwable $e) {
        @unlink($path);
        throw new RuntimeException('The backup could not be written (' . mb_substr($e->getMessage(), 0, 160) . '); the import was not started');
    }
    if (!is_file($path) || filesize($path) === 0) throw new RuntimeException('The backup is empty; the import was not started');
    @chmod($path, 0600);
    $all = glob($dir . '/academy-*.sqlite3') ?: [];
    sort($all);
    foreach (array_slice($all, 0, max(0, count($all) - ACADEMY_BACKUP_KEEP)) as $old) @unlink($old);
    if (function_exists('academyJobLog')) { /* the caller logs the file name against the job */ }
    return $name;
}

/** Snapshots on disk, newest first. */
function academyBackupList(): array
{
    $all = glob(academyBackupDirectory() . '/academy-*.sqlite3') ?: [];
    rsort($all);
    return array_map(static fn (string $p): array => ['file' => basename($p), 'bytes' => (int) filesize($p), 'at' => (int) filemtime($p)], $all);
}
