<?php
declare(strict_types=1);

require_once __DIR__ . '/cloud-drive-api.php';
require_once __DIR__ . '/cloud-jobs.php';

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

function cloudBackupDatabase(PDO $db, string $reason = 'manual'): array
{
    cloudEnsureTables($db);
    $tmp = cloudTmpDir();
    $stamp = gmdate('Ymd-His');
    $plain = $tmp . '/library-' . $stamp . '-' . bin2hex(random_bytes(3)) . '.sqlite3';
    $enc = $plain . '.madarbox';

    // consistent snapshot
    $q = $db->quote($plain);
    $db->exec("VACUUM INTO $q");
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
        'meta' => ['plain_tmp' => $plain, 'enc_tmp' => $enc, 'reason' => $reason, 'chunks' => $meta['chunks'] ?? 0],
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
    $enc = (string) ($meta['enc_tmp'] ?? '');
    $plainSha = (string) ($m['sha256_plain'] ?? '');
    $plainTmp = (string) ($meta['plain_tmp'] ?? '');
    $abs = (string) ($payload['abs_path'] ?? ($meta['abs'] ?? ''));

    // Legacy/local file: encrypt into temp first (never delete source).
    if (($enc === '' || !is_file($enc)) && $abs !== '' && is_file($abs)) {
        $plainSha = $plainSha !== '' ? $plainSha : cloudSha256File($abs);
        $enc = cloudTmpDir() . '/enc-' . bin2hex(random_bytes(4)) . '.madarbox';
        $metaEnc = cloudEncryptFile($abs, $enc);
        $plainSha = (string) ($metaEnc['sha256_plain'] ?? $plainSha);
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
        // rebuild DB snapshot only (safe: creates a new snapshot, no source deletion)
        if (($m['kind'] ?? '') === 'backup_db' && is_file(storage() . '/library.sqlite3')) {
            $tmp = cloudBackupDatabase($db, 'rebuild:' . $manifestId);
            $m2 = cloudManifestGet($db, $tmp['manifest_id']);
            $meta = json_decode((string) ($m2['meta_json'] ?? '{}'), true) ?: [];
            $enc = (string) ($meta['enc_tmp'] ?? '');
            $plainSha = (string) ($m2['sha256_plain'] ?? '');
            $manifestId = $tmp['manifest_id'];
            $m = $m2 ?: $m;
        } else {
            throw new RuntimeException('Encrypted temp file missing for manifest ' . $manifestId);
        }
    }

    // ensure folder structure
    $kind = (string) ($m['kind'] ?? 'backup_db');
    $rootName = 'Madar Al Huda Cloud Storage';
    $folder = match ($kind) {
        'backup_db' => [$rootName, 'Backups', 'Database'],
        'backup_admin' => [$rootName, 'Backups', 'Admin'],
        'backup_academy' => [$rootName, 'Backups', 'Academy'],
        'archive_story' => [$rootName, 'Archives', 'Stories', 'Other'],
        default => [$rootName, 'Backups', 'Other'],
    };
    $parentId = cloudDriveEnsurePath($folder);

    $name = (string) ($m['source_name'] ?: basename($enc));
    $props = ['sha256_plain' => $plainSha, 'kind' => $kind, 'manifest' => $manifestId];
    $res = cloudDriveUploadResumable($enc, $name . '.madarbox', $parentId, 'application/octet-stream', $props);

    $driveId = (string) ($res['id'] ?? '');
    if ($driveId === '') throw new RuntimeException('Drive upload returned no file id');

    // verify by downloading and decrypting hash
    $tmpDown = cloudTmpDir() . '/verify-' . bin2hex(random_bytes(4)) . '.madarbox';
    $tmpOut = cloudTmpDir() . '/verify-' . bin2hex(random_bytes(4)) . '.out';
    try {
        cloudDriveDownload($driveId, $tmpDown);
        $dec = cloudDecryptFile($tmpDown, $tmpOut);
        if (!hash_equals($plainSha, (string) $dec['sha256_plain'])) {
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
        default:
            throw new RuntimeException('Unknown cloud job kind: ' . $kind);
    }
}

function cloudWorkerTick(PDO $db, int $maxJobs = 1): array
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
            $done[] = ['id' => $id, 'status' => 'failed', 'error' => $e->getMessage()];
        }
    }
    return $done;
}
