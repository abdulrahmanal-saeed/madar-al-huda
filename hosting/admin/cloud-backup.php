<?php
declare(strict_types=1);

require_once __DIR__ . '/cloud-drive-api.php';
require_once __DIR__ . '/cloud-jobs.php';
require_once __DIR__ . '/cloud-cleanup.php';

/*
 * Backup + upload engine.
 * - Creates a consistent SQLite snapshot using libraryBackup() semantics (VACUUM INTO) into private tmp.
 * - Encrypts + uploads to Google Drive with resumable upload.
 * - Verifies by downloading encrypted object to tmp and comparing SHA-256 of encrypted bytes + decrypt round-trip hash.
 * - Records manifest. Never deletes local source.
 */

function cloudTmpDir(): string
{
    $dir = storage() . '/tmp';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) {
        throw new RuntimeException('Temp folder is unavailable');
    }
    return $dir;
}

/** Shared lock for CLI and manual workers, scans and snapshot creation. */
function cloudWithWorkerLock(callable $work): mixed
{
    $path = cloudConfigPath('worker.lock');
    if (is_link($path)) throw new RuntimeException('Invalid cloud worker lock');
    $lock = @fopen($path, 'c');
    if ($lock === false) throw new RuntimeException('Cloud worker lock unavailable');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) throw new InvalidArgumentException('عامل السحابة يعمل بالفعل؛ أعد المحاولة لاحقًا.');
        return $work();
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function cloudRequireReady(): string
{
    $email = (string)(cloudConfig()['account_email'] ?? '');
    if (!cloudConnected() || $email === '' || !cloudHasPassphraseWrap()) {
        throw new InvalidArgumentException('اربط حساب Google Drive واحفظ غلاف الاستعادة أولًا.');
    }
    return $email;
}

function cloudBackupDatabase(PDO $db, string $reason = 'manual'): array
{
    cloudEnsureTables($db);
    $account = cloudRequireReady();
    $tmp = cloudTmpDir();
    $stamp = gmdate('Ymd-His');
    $plain = $tmp . '/library-' . $stamp . '-' . bin2hex(random_bytes(3)) . '.sqlite3';
    $enc = $plain . '.madarbox';

    // consistent snapshot
    $q = $db->quote($plain);
    $db->exec('PRAGMA temp_store=MEMORY');
    $db->exec("VACUUM INTO $q");
    $check = new PDO('sqlite:' . $plain, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($check->query('PRAGMA quick_check')->fetchColumn() !== 'ok') throw new RuntimeException('Database snapshot quick_check failed');
    $check = null;
    @chmod($plain, 0600);

    $plainSha = cloudSha256File($plain);
    $plainSize = filesize($plain);
    $meta = cloudEncryptFile($plain, $enc);
    $encSize = filesize($enc);

    $manifestId = cloudManifestUpsert($db, [
        'kind' => 'backup_db',
        'source_path' => 'library.sqlite3',
        'source_name' => basename($plain),
        'source_mtime' => time(),
        'size_plain' => (int) $plainSize,
        'sha256_plain' => $plainSha,
        'size_cipher' => (int) $encSize,
        'status' => 'local_ready',
        'protected' => 0,
        'pinned' => 0,
        'note' => $reason,
        'meta' => ['plain_tmp' => $plain, 'enc_tmp' => $enc, 'reason' => $reason, 'account_email' => $account, 'chunks' => $meta['chunks'] ?? 0],
    ]);

    // enqueue upload
    cloudEnqueue($db, 'upload_manifest', ['manifest_id' => $manifestId]);

    // keep encrypted+plain temp until upload verified; worker will clean them
    return ['manifest_id' => $manifestId, 'plain' => $plain, 'enc' => $enc, 'sha256_plain' => $plainSha, 'size_plain' => (int) $plainSize, 'size_cipher' => (int) $encSize];
}

function cloudRunUploadManifest(PDO $db, array $job): void
{
    $payload = json_decode((string) $job['payload'], true) ?: [];
    $manifestId = (string) ($payload['manifest_id'] ?? '');
    $m = cloudManifestGet($db, $manifestId);
    if (!$m) throw new RuntimeException('Manifest not found: ' . $manifestId);
    if (($m['status'] ?? '') === 'verified' && !empty($m['drive_file_id'])) return;
    $meta = json_decode((string) ($m['meta_json'] ?? '{}'), true) ?: [];
    $account = cloudRequireReady();
    if (isset($meta['account_email']) && !hash_equals((string)$meta['account_email'], $account)) {
        throw new RuntimeException('Backup account changed; reconnect original account before retrying');
    }
    $meta['account_email'] = $account;
    $enc = (string) ($meta['enc_tmp'] ?? '');
    $plainSha = (string) ($m['sha256_plain'] ?? '');
    $plainTmp = (string) ($meta['plain_tmp'] ?? '');
    $abs = (string) ($payload['abs_path'] ?? ($meta['abs'] ?? ''));

    // Legacy/local file: encrypt into temp first (never delete source).
    if (($enc === '' || !is_file($enc)) && $abs !== '' && is_file($abs)) {
        $expected = cloudMigrationSource((string)$m['source_path']);
        if ($expected !== $abs || !is_file($expected) || is_link($expected)) throw new RuntimeException('Migration source unavailable or invalid');
        clearstatcache(true, $abs);
        if (filemtime($abs) !== (int)$m['source_mtime'] || filesize($abs) !== (int)$m['size_plain']) throw new RuntimeException('Migration source changed; original retained');
        $enc = cloudTmpDir() . '/enc-' . bin2hex(random_bytes(4)) . '.madarbox';
        $metaEnc = cloudEncryptFile($abs, $enc);
        clearstatcache(true, $abs);
        if (filemtime($abs) !== (int)$m['source_mtime'] || filesize($abs) !== (int)$m['size_plain'] || $metaEnc['size_plain'] !== (int)$m['size_plain']) {
            throw new RuntimeException('Migration source changed during encryption; original retained');
        }
        $plainSha = (string)$metaEnc['sha256_plain'];
        $meta['enc_tmp'] = $enc;
        $meta['abs'] = $abs;
        cloudManifestUpsert($db, [
            'id' => $manifestId,
            'kind' => (string) $m['kind'],
            'source_path' => (string) $m['source_path'],
            'source_name' => (string) $m['source_name'],
            'source_mtime' => (int) $m['source_mtime'],
            'size_plain' => (int) ($m['size_plain'] ?: filesize($abs)),
            'sha256_plain' => $plainSha,
            'size_cipher' => (int) ($metaEnc['size_cipher'] ?? filesize($enc)),
            'drive_file_id' => (string) $m['drive_file_id'],
            'drive_parent_id' => (string) $m['drive_parent_id'],
            'drive_path' => (string) $m['drive_path'],
            'status' => 'encrypted',
            'protected' => (int) $m['protected'],
            'pinned' => (int) $m['pinned'],
            'note' => (string) $m['note'],
            'meta' => $meta + ['chunks' => $metaEnc['chunks'] ?? 0],
            'verified_at' => (int) $m['verified_at'],
        ]);
        $m = cloudManifestGet($db, $manifestId) ?: $m;
    }

    if ($enc === '' || !is_file($enc)) {
        throw new RuntimeException('Encrypted temp file missing; do not silently substitute a newer database');
    }

    $kind = (string)($m['kind'] ?? 'backup_db');
    $folder = cloudManifestFolder($kind, (string)$m['source_path']);
    $parentId = cloudDriveEnsurePath($folder);
    $name = (string)($m['source_name'] ?: basename($enc));
    $props = ['sha256_plain'=>$plainSha, 'kind'=>$kind, 'manifest'=>$manifestId];
    // Reserve the Drive ID before upload, so retries cannot create another file.
    $driveId = (string)($m['drive_file_id'] ?? '');
    if ($driveId === '') {
        $driveId = cloudDriveGenerateId();
        $m['drive_file_id'] = $driveId;
        $m['drive_parent_id'] = $parentId;
        $m['drive_path'] = implode('/', $folder);
        $m['meta'] = $meta;
        cloudManifestUpsert($db, $m);
    }
    $remote = cloudDriveFileMetadata($driveId);
    if ($remote === null) {
        $remote = cloudDriveUploadResumable($enc, $name . '.madarbox', $parentId, 'application/octet-stream', $props, null, $driveId);
    }
    if (($remote['id'] ?? '') !== $driveId || !empty($remote['trashed']) ||
        (string)($remote['appProperties']['manifest'] ?? '') !== $manifestId ||
        (string)($remote['appProperties']['sha256_plain'] ?? '') !== $plainSha ||
        (int)($remote['size'] ?? -1) !== filesize($enc)) {
        throw new RuntimeException('Drive object identity or encrypted size mismatch; original retained');
    }

    // verify by downloading and decrypting hash
    $tmpDown = cloudTmpDir() . '/verify-' . bin2hex(random_bytes(4)) . '.madarbox';
    $tmpOut = cloudTmpDir() . '/verify-' . bin2hex(random_bytes(4)) . '.out';
    try {
        cloudDriveDownload($driveId, $tmpDown);
        $dec = cloudDecryptFile($tmpDown, $tmpOut);
        if (!hash_equals($plainSha, (string)$dec['sha256_plain']) ||
            !hash_equals($plainSha, cloudSha256File($tmpOut)) ||
            filesize($tmpOut) !== (int)$m['size_plain']) {
            throw new RuntimeException('Verification failed: decrypted hash mismatch');
        }
        cloudManifestUpsert($db, [
            'id' => $manifestId,
            'kind' => $kind,
            'source_path' => $m['source_path'],
            'source_name' => $m['source_name'],
            'source_mtime' => (int) $m['source_mtime'],
            'size_plain' => (int) $m['size_plain'],
            'sha256_plain' => $plainSha,
            'size_cipher' => (int) $m['size_cipher'],
            'drive_file_id' => $driveId,
            'drive_parent_id' => $parentId,
            'drive_path' => implode('/', $folder),
            'status' => 'verified',
            'protected' => (int) $m['protected'],
            'pinned' => (int) $m['pinned'],
            'note' => (string) $m['note'],
            'meta' => $meta + ['verified_remote_sha256_plain' => $dec['sha256_plain']],
            'verified_at' => time(),
        ]);
    } finally {
        @unlink($tmpDown);
        @unlink($tmpOut);
    }

    // safe local temp cleanup (never source)
    $encTmp = (string) ($meta['enc_tmp'] ?? '');
    $plainTmp = (string) ($meta['plain_tmp'] ?? '');
    if ($encTmp !== '' && is_file($encTmp)) @unlink($encTmp);
    if ($plainTmp !== '' && is_file($plainTmp)) @unlink($plainTmp);
}

function cloudRunJob(PDO $db, array $job): void
{
    $kind = (string) $job['kind'];
    switch ($kind) {
        case 'upload_manifest':
            cloudRunUploadManifest($db, $job);
            return;
        case 'backup_db':
            cloudBackupDatabase($db, 'scheduled');
            return;
        case 'cleanup_deploy':
            cloudRunCleanupJob($db, $job);
            return;
        default:
            throw new RuntimeException('Unknown cloud job kind: ' . $kind);
    }
}

function cloudWorkerTick(PDO $db, int $maxJobs = 1, bool $schedule = false): array
{
    return cloudWithWorkerLock(function () use ($db, $maxJobs, $schedule): array {
        cloudRequireReady();
        if ($schedule) cloudScheduleDatabase($db);
        return cloudWorkerTickUnlocked($db, $maxJobs);
    });
}

/** Schedule at most one snapshot per six hours, without piling up during an outage. */
function cloudScheduleDatabase(PDO $db): bool
{
    cloudEnsureTables($db);
    $pending = (int)$db->query("SELECT COUNT(*) FROM cloud_jobs WHERE kind='backup_db' AND status IN ('queued','retry','running')")->fetchColumn();
    $unverified = (int)$db->query("SELECT COUNT(*) FROM cloud_manifests WHERE kind='backup_db' AND status!='verified'")->fetchColumn();
    $last = (int)$db->query("SELECT COALESCE(MAX(created_at),0) FROM cloud_manifests WHERE kind='backup_db'")->fetchColumn();
    if ($pending || $unverified || $last > time() - 21600) return false;
    cloudEnqueue($db, 'backup_db', []);
    return true;
}

function cloudWorkerTickUnlocked(PDO $db, int $maxJobs): array
{
    cloudEnsureTables($db);
    $owner = php_uname('n') . ':' . getmypid();
    $done = [];
    for ($i = 0; $i < $maxJobs; $i++) {
        $job = cloudJobLeaseNext($db, $owner, 600);
        if (!$job) break;
        $id = (string) $job['id'];
        try {
            cloudRunJob($db, $job);
            cloudJobComplete($db, $id, $owner);
            $done[] = ['id' => $id, 'status' => 'done'];
        } catch (Throwable $e) {
            cloudJobFail($db, $id, $owner, $e->getMessage());
            $done[] = ['id' => $id, 'status' => (string)(cloudJobGet($db,$id)['status'] ?? 'failed'), 'error' => $e->getMessage()];
        }
    }
    return $done;
}

/** Canonical, non-symlink path for an explicitly allowed historical file. */
function cloudMigrationSource(string $relative): string
{
    $parts = explode('/', $relative);
    if (count($parts) < 2 || !in_array($parts[0], ['backups','academy-backups','stories-archive'], true)) throw new InvalidArgumentException('Invalid historical source');
    $path = storage();
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..' || str_starts_with($part, '.') || str_contains($part, "\\") || preg_match('/[\x00-\x1f]/', $part)) throw new InvalidArgumentException('Invalid historical path component');
        $path .= '/' . $part;
        if (is_link($path)) throw new InvalidArgumentException('Historical symlinks are not allowed');
    }
    return $path;
}

function cloudManifestFolder(string $kind, string $relative): array
{
    $root = 'Madar Al Huda Cloud Storage';
    if ($kind === 'backup_db') return [$root,'Backups','Database'];
    cloudMigrationSource($relative);
    $parts = explode('/', $relative);
    $expectedRoot = match ($kind) {
        'backup_admin' => 'backups',
        'backup_academy' => 'academy-backups',
        'archive_story' => 'stories-archive',
        default => throw new InvalidArgumentException('Invalid migration kind'),
    };
    if ($parts[0] !== $expectedRoot) throw new InvalidArgumentException('Historical kind and path mismatch');
    $base = match ($kind) {
        'backup_admin' => [$root,'Backups','Admin'],
        'backup_academy' => [$root,'Backups','Academy'],
        'archive_story' => [$root,'Archives','Stories','Other'],
    };
    return array_merge($base, array_slice($parts,1,-1));
}
