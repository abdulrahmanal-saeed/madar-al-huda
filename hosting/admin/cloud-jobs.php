<?php
declare(strict_types=1);

require_once __DIR__ . '/cloud-vault.php';

/*
 * Cloud job queue (SQLite-backed) and manifest.
 *
 * Manifest tables live in the same private library.sqlite3 DB (admin storage)
 * to keep atomic state with existing admin data. No separate DB file.
 */

function cloudEnsureTables(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS cloud_jobs (
        id TEXT PRIMARY KEY,
        kind TEXT NOT NULL,
        status TEXT NOT NULL,
        payload TEXT NOT NULL,
        cursor_json TEXT NOT NULL DEFAULT "{}",
        attempts INTEGER NOT NULL DEFAULT 0,
        max_attempts INTEGER NOT NULL DEFAULT 10,
        next_run_at INTEGER NOT NULL DEFAULT 0,
        lease_owner TEXT NOT NULL DEFAULT "",
        lease_until INTEGER NOT NULL DEFAULT 0,
        last_error TEXT NOT NULL DEFAULT "",
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        completed_at INTEGER NOT NULL DEFAULT 0
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS cloud_jobs_status_run ON cloud_jobs(status, next_run_at)');
    $db->exec('CREATE TABLE IF NOT EXISTS cloud_manifests (
        id TEXT PRIMARY KEY,
        kind TEXT NOT NULL,
        source_path TEXT NOT NULL,
        source_name TEXT NOT NULL,
        source_mtime INTEGER NOT NULL DEFAULT 0,
        size_plain INTEGER NOT NULL DEFAULT 0,
        sha256_plain TEXT NOT NULL DEFAULT "",
        size_cipher INTEGER NOT NULL DEFAULT 0,
        drive_file_id TEXT NOT NULL DEFAULT "",
        drive_parent_id TEXT NOT NULL DEFAULT "",
        drive_path TEXT NOT NULL DEFAULT "",
        status TEXT NOT NULL,
        protected INTEGER NOT NULL DEFAULT 0,
        pinned INTEGER NOT NULL DEFAULT 0,
        note TEXT NOT NULL DEFAULT "",
        meta_json TEXT NOT NULL DEFAULT "{}",
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        verified_at INTEGER NOT NULL DEFAULT 0
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS cloud_manifests_status ON cloud_manifests(status, updated_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS cloud_manifests_sha ON cloud_manifests(sha256_plain)');
    $db->exec('CREATE INDEX IF NOT EXISTS cloud_manifests_source ON cloud_manifests(source_path)');
    $db->exec('CREATE TABLE IF NOT EXISTS cloud_audit (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        at INTEGER NOT NULL,
        actor TEXT NOT NULL,
        action TEXT NOT NULL,
        detail TEXT NOT NULL
    )');
    // Install connection-local audit guards for these tables on connections that created them after boot.
    if (function_exists('m1Boot') && function_exists('m1Enabled') && m1Enabled()) m1Boot($db);
}

function cloudJobId(): string { return 'cj_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4)); }

function cloudEnqueue(PDO $db, string $kind, array $payload, int $runAt = 0): string
{
    cloudEnsureTables($db);
    $id = cloudJobId();
    $now = time();
    $stmt = $db->prepare('INSERT INTO cloud_jobs(id,kind,status,payload,cursor_json,attempts,max_attempts,next_run_at,lease_owner,lease_until,last_error,created_at,updated_at,completed_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,0)');
    $stmt->execute([$id, $kind, 'queued', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '{}', 0, (int) ($payload['max_attempts'] ?? 10), $runAt ?: $now, '', 0, '', $now, $now]);
    return $id;
}

function cloudJobGet(PDO $db, string $id): ?array
{
    cloudEnsureTables($db);
    $st = $db->prepare('SELECT * FROM cloud_jobs WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function cloudJobsList(PDO $db, int $limit = 50): array
{
    cloudEnsureTables($db);
    $st = $db->prepare('SELECT * FROM cloud_jobs ORDER BY updated_at DESC LIMIT ?');
    $st->execute([$limit]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function cloudJobLeaseNext(PDO $db, string $owner, int $leaseSeconds = 300): ?array
{
    cloudEnsureTables($db);
    $now = time();
    $db->beginTransaction();
    try {
        $recover = $db->prepare("UPDATE cloud_jobs SET status='retry', lease_owner='', lease_until=0, next_run_at=?, updated_at=? WHERE status='running' AND lease_until < ?");
        $recover->execute([$now, $now, $now]);
        $st = $db->prepare("SELECT * FROM cloud_jobs WHERE status IN ('queued','retry') AND next_run_at <= ? AND (lease_until = 0 OR lease_until < ?) ORDER BY next_run_at ASC, created_at ASC LIMIT 1");
        $st->execute([$now, $now]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $db->commit(); return null; }
        $up = $db->prepare("UPDATE cloud_jobs SET status='running', lease_owner=?, lease_until=?, updated_at=? WHERE id=? AND status IN ('queued','retry')");
        $up->execute([$owner, $now + $leaseSeconds, $now, $row['id']]);
        if ($up->rowCount() < 1) { $db->rollBack(); return null; }
        $db->commit();
        $row['status'] = 'running';
        $row['lease_owner'] = $owner;
        $row['lease_until'] = $now + $leaseSeconds;
        return $row;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function cloudJobHeartbeat(PDO $db, string $id, string $owner, array $cursor = [], int $leaseSeconds = 300): void
{
    $st = $db->prepare("UPDATE cloud_jobs SET cursor_json=?, lease_until=?, updated_at=? WHERE id=? AND lease_owner=? AND status='running'");
    $st->execute([json_encode($cursor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time() + $leaseSeconds, time(), $id, $owner]);
}

function cloudJobComplete(PDO $db, string $id, string $owner, string $note = ''): void
{
    $now = time();
    $st = $db->prepare("UPDATE cloud_jobs SET status='done', lease_owner='', lease_until=0, updated_at=?, completed_at=?, last_error=? WHERE id=? AND lease_owner=?");
    $st->execute([$now, $now, $note, $id, $owner]);
}

function cloudJobFail(PDO $db, string $id, string $owner, string $error): void
{
    $now = time();
    $row = cloudJobGet($db, $id);
    $attempts = ((int) ($row['attempts'] ?? 0)) + 1;
    $max = max(1, (int) ($row['max_attempts'] ?? 10));
    $final = $attempts >= $max;
    $delay = min(3600, (int) pow(2, min($attempts, 10)) * 30); // 60s,120s,240s...
    $status = $final ? 'failed' : 'retry';
    $next = $final ? 0 : ($now + $delay);
    $st = $db->prepare("UPDATE cloud_jobs SET status=?, attempts=?, next_run_at=?, lease_owner='', lease_until=0, last_error=?, updated_at=? WHERE id=? AND lease_owner=? AND status='running'");
    $st->execute([$status, $attempts, $next, mb_substr($error, 0, 1000), $now, $id, $owner]);
}

function cloudManifestUpsert(PDO $db, array $m): string
{
    cloudEnsureTables($db);
    $now = time();
    $id = (string) ($m['id'] ?? ('cm_' . bin2hex(random_bytes(8))));
    $existing = cloudManifestGet($db, $id);
    if ($existing) {
        $st = $db->prepare('UPDATE cloud_manifests SET kind=?,source_path=?,source_name=?,source_mtime=?,size_plain=?,sha256_plain=?,size_cipher=?,drive_file_id=?,drive_parent_id=?,drive_path=?,status=?,protected=?,pinned=?,note=?,meta_json=?,updated_at=?,verified_at=? WHERE id=?');
        $st->execute([
            (string) $m['kind'], (string) ($m['source_path'] ?? ''), (string) ($m['source_name'] ?? ''), (int) ($m['source_mtime'] ?? 0),
            (int) ($m['size_plain'] ?? 0), (string) ($m['sha256_plain'] ?? ''), (int) ($m['size_cipher'] ?? 0),
            (string) ($m['drive_file_id'] ?? ''), (string) ($m['drive_parent_id'] ?? ''), (string) ($m['drive_path'] ?? ''),
            (string) ($m['status'] ?? 'pending'), (int) ($m['protected'] ?? 0), (int) ($m['pinned'] ?? 0), (string) ($m['note'] ?? ''),
            json_encode($m['meta'] ?? (json_decode($existing['meta_json'] ?? '{}', true) ?: []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $now, (int) ($m['verified_at'] ?? $existing['verified_at'] ?? 0), $id,
        ]);
        return $id;
    }
    $st = $db->prepare('INSERT INTO cloud_manifests(id,kind,source_path,source_name,source_mtime,size_plain,sha256_plain,size_cipher,drive_file_id,drive_parent_id,drive_path,status,protected,pinned,note,meta_json,created_at,updated_at,verified_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([
        $id, (string) $m['kind'], (string) ($m['source_path'] ?? ''), (string) ($m['source_name'] ?? ''), (int) ($m['source_mtime'] ?? 0),
        (int) ($m['size_plain'] ?? 0), (string) ($m['sha256_plain'] ?? ''), (int) ($m['size_cipher'] ?? 0),
        (string) ($m['drive_file_id'] ?? ''), (string) ($m['drive_parent_id'] ?? ''), (string) ($m['drive_path'] ?? ''),
        (string) ($m['status'] ?? 'pending'), (int) ($m['protected'] ?? 0), (int) ($m['pinned'] ?? 0), (string) ($m['note'] ?? ''),
        json_encode($m['meta'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $now, $now, (int) ($m['verified_at'] ?? 0),
    ]);
    return $id;
}

function cloudManifestGet(PDO $db, string $id): ?array
{
    cloudEnsureTables($db);
    $st = $db->prepare('SELECT * FROM cloud_manifests WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function cloudManifestFindBySha(PDO $db, string $sha256): ?array
{
    cloudEnsureTables($db);
    $st = $db->prepare("SELECT * FROM cloud_manifests WHERE sha256_plain = ? AND status = 'verified' ORDER BY verified_at DESC LIMIT 1");
    $st->execute([$sha256]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function cloudManifestsList(PDO $db, int $limit = 100): array
{
    cloudEnsureTables($db);
    $st = $db->prepare('SELECT * FROM cloud_manifests ORDER BY updated_at DESC LIMIT ?');
    $st->execute([$limit]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function cloudAudit(PDO $db, string $actor, string $action, string $detail): void
{
    cloudEnsureTables($db);
    $st = $db->prepare('INSERT INTO cloud_audit(at,actor,action,detail) VALUES(?,?,?,?)');
    $st->execute([time(), $actor, $action, $detail]);
}
