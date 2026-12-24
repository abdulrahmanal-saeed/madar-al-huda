<?php
declare(strict_types=1);

/*
 * Backup copies hold what was deleted since, so they do not stay for ever: 90 days (the owner's decision of 2026-12-24), on the
 * server and in the cloud. The newest copy of each kind always stays, however old it is.
 * Run by both scheduled workers, and by each deployment for the server's own copies: php backup-retention.php <private folder>
 */
const BACKUP_KEEP_DAYS = 90;
/** Each deployment copies the whole database, and 20 such copies filled the hosting plan's disk: only the newest few stay, whatever their age. */
const BACKUP_KEEP_DEPLOYS = 5;

/** Deletes a folder and what is in it. A link is removed as a link and never followed. */
function backupDeleteTree(string $dir): bool
{
    if (is_link($dir) || !is_dir($dir)) return false;
    $done = true;
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = "$dir/$name";
        $done = (is_dir($path) && !is_link($path) ? backupDeleteTree($path) : @unlink($path)) && $done;
    }
    return @rmdir($dir) && $done;
}

/**
 * The server's own copies. Only names that our own steps give are touched, and «pre-…-date», the copies made by hand before a release; anything else is counted and left.
 * @return array{removed: int, kept: int, other: int, failed: int}
 */
function backupPruneLocal(string $private, ?int $now = null): array
{
    $limit = ($now ?? time()) - BACKUP_KEEP_DAYS * 86400;
    $out = ['removed' => 0, 'kept' => 0, 'other' => 0, 'failed' => 0];
    $groups = [];
    foreach (['backups' => '/^(?:(admin-ci|web-app-ci|hadith-editorial)\.[A-Za-z0-9]{6}|(pre)-[a-z0-9-]+-\d{8}(?:T\d{6}Z)?(?:\.sqlite3)?)$/', 'academy-backups' => '/^(academy)-.+\.sqlite3$/', 'tmp' => '/^(library|enc|verify)-.+\.(?:sqlite3|madarbox|out)$/'] as $folder => $ours) {
        $root = "$private/$folder";
        if (is_link($root) || !is_dir($root)) continue;
        foreach (scandir($root) ?: [] as $name) {
            $path = "$root/$name";
            if ($name[0] === '.' || $name === 'index.html') continue;
            if (is_link($path) || preg_match($ours, $name, $m) !== 1 || is_dir($path) !== ($folder === 'backups' && !str_ends_with($name, '.sqlite3'))) { if ($folder !== 'tmp') $out['other']++; continue; }
            // The database inside was written when the copy was made; the files beside it keep the dates of their originals.
            $made = @filemtime(is_file("$path/library.sqlite3") ? "$path/library.sqlite3" : $path);
            if ($made === false) { $out['failed']++; continue; }
            $groups["$folder/" . end($m)][$path] = $made;
        }
    }
    foreach ($groups as $group => $copies) {
        arsort($copies);
        // What is in tmp is a leftover of an upload, not a copy to return to.
        $newest = str_starts_with($group, 'tmp/') ? null : array_key_first($copies);
        $extra = in_array($group, ['backups/admin-ci', 'backups/web-app-ci'], true) ? array_slice($copies, BACKUP_KEEP_DEPLOYS, null, true) : [];
        foreach ($copies as $path => $made) {
            if ($path === $newest || ($made >= $limit && !isset($extra[$path]))) { $out['kept']++; continue; }
            if (is_dir($path) ? backupDeleteTree($path) : @unlink($path)) $out['removed']++; else $out['failed']++;
        }
    }
    return $out;
}

/**
 * The encrypted copies on Drive, a few at a time. The row goes with its file: a row left behind as «deleted» would stop the next
 * copies from being scheduled (cloudScheduleDatabase). A failure is tried again after an hour.
 * [$metadata] and [$delete] stand in for Drive in tests.
 * @return array{removed: int, failed: int}
 */
function backupPruneCloud(PDO $db, ?int $now = null, ?callable $metadata = null, ?callable $delete = null, int $most = 20): array
{
    $now ??= time();
    $out = ['removed' => 0, 'failed' => 0];
    if (!cloudConnected()) return $out;
    cloudEnsureTables($db);
    $metadata ??= cloudDriveFileMetadata(...);
    $delete ??= cloudDriveDelete(...);
    // A file kept beside a database carries the date of its original, so its age is counted from when it was noted.
    $age = "CASE WHEN source_name LIKE '%.sqlite3' THEN source_mtime ELSE created_at END";
    // The times are written into the query as numbers: a bound value is text, and SQLite puts every number before any text.
    $limit = $now - BACKUP_KEEP_DAYS * 86400;
    $rows = $db->query("SELECT * FROM cloud_manifests AS c WHERE kind IN ('backup_db', 'backup_admin', 'backup_academy') AND $age < $limit AND updated_at < " . ($now - 3600) . "
        AND id IS NOT (SELECT id FROM cloud_manifests WHERE kind = c.kind AND status = 'verified' AND source_name LIKE '%.sqlite3' ORDER BY source_mtime DESC, id DESC LIMIT 1)
        ORDER BY $age LIMIT " . max(1, $most))->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) return $out;
    $account = (string) (cloudConfig()['account_email'] ?? '');
    foreach ($rows as $row) {
        $id = (string) $row['id'];
        try {
            $meta = json_decode((string) $row['meta_json'], true) ?: [];
            if (isset($meta['account_email']) && !hash_equals((string) $meta['account_email'], $account)) throw new RuntimeException('Backup account changed; reconnect original account before retrying');
            if ($row['drive_file_id'] !== '') {
                $file = $metadata((string) $row['drive_file_id']);
                if ($file !== null) {
                    if (($file['appProperties']['manifest'] ?? null) !== $id) throw new RuntimeException('Drive object identity mismatch');
                    $delete((string) $row['drive_file_id']);
                }
            }
            $db->beginTransaction();
            $db->prepare("DELETE FROM cloud_jobs WHERE kind = 'upload_manifest' AND json_extract(payload, '$.manifest_id') = ?")->execute([$id]);
            $db->prepare('DELETE FROM cloud_manifests WHERE id = ?')->execute([$id]);
            cloudAudit($db, 'worker', 'backup_expired', $id);
            $db->commit();
            $out['removed']++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $db->prepare('UPDATE cloud_manifests SET updated_at = ? WHERE id = ?')->execute([$now, $id]);
            error_log('Madar backup retention: ' . $e::class . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
            $out['failed']++;
        }
    }
    return $out;
}

/** Both, for the scheduled workers. While an upload runs, the cloud waits for the next turn. A fault here never stops the worker's own job. */
function backupRetention(PDO $db): array
{
    $out = ['removed' => 0, 'failed' => 0];
    foreach ([static fn (): array => backupPruneLocal(storage()), static fn (): array => cloudWithWorkerLock(static fn (): array => backupPruneCloud($db))] as $part) {
        try {
            $did = $part();
            $out['removed'] += $did['removed'];
            $out['failed'] += $did['failed'];
        } catch (InvalidArgumentException) {
        } catch (Throwable $e) {
            error_log('Madar backup retention: ' . $e::class . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
            $out['failed']++;
        }
    }
    return $out;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $private = rtrim(str_replace('\\', '/', (string) ($argv[1] ?? '')), '/');
    if ($private === '' || !is_file("$private/library.sqlite3")) { fwrite(STDERR, "Not the dashboard's private folder\n"); exit(2); }
    $did = backupPruneLocal($private);
    echo "Backup copies past " . BACKUP_KEEP_DAYS . " days or the newest " . BACKUP_KEEP_DEPLOYS . " deployments: removed {$did['removed']}, kept {$did['kept']}, other {$did['other']}, failed {$did['failed']}\n";
    exit($did['failed'] === 0 ? 0 : 1);
}
