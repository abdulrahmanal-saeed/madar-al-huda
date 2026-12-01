<?php
declare(strict_types=1);

/*
 * Connection limits of the ChatGPT / Claude connector (MCP), per key, adjustable by the owner from the dashboard:
 *   - tool calls per hour (rolling window, counted from agent_log): the owner sets it for each key;
 *   - the size of one request: 256 KiB by default, up to 4 MiB (plus the JSON-RPC envelope) for a key the owner allowed; a larger request is
 *     refused with HTTP 413 and a clear message, never cut off;
 *   - simultaneous requests: a few per key and a global cap, so one client cannot starve the others or the dashboard.
 * Nothing here changes what a tool may do: review, approval, publication, source rights and the 200-records-per-batch import limit are
 * enforced where they always were.
 */
const AGENT_DEFAULT_RATE = 300;            // keys made before the limits became adjustable keep this
const AGENT_SUGGESTED_RATE = 3000;         // pre-filled when the owner creates a key for content management
const AGENT_RATE_MIN = 60;
const AGENT_RATE_MAX = 20000;
const AGENT_DEFAULT_BYTES = 262144;        // 256 KiB
const AGENT_LARGE_BYTES = 4194304 + 65536; // 4 MiB of import content plus the JSON-RPC envelope
const AGENT_DEFAULT_CONCURRENCY = 4;
const AGENT_CONCURRENCY_MAX = 16;
const AGENT_GLOBAL_CONCURRENCY = 24;
const AGENT_INFLIGHT_STALE = 120;          // seconds after which a request that never finished stops counting

function agentLimitsMigrate(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $columns = array_column($db->query('PRAGMA table_info(agent_keys)')->fetchAll(), 'name');
    foreach (['rate_limit' => 'INTEGER', 'max_concurrent' => 'INTEGER', 'allow_large' => 'INTEGER NOT NULL DEFAULT 0'] as $name => $type) {
        if (!in_array($name, $columns, true)) $db->exec("ALTER TABLE agent_keys ADD COLUMN $name $type");
    }
    $db->exec('CREATE INDEX IF NOT EXISTS agent_log_key_at ON agent_log(key_id, at)');
    $db->exec('CREATE TABLE IF NOT EXISTS agent_inflight (token TEXT PRIMARY KEY, key_id INTEGER NOT NULL, started_at INTEGER NOT NULL)');
    $done[$db] = true;
}

/** The effective limits of a key (a key made before they were adjustable gets the old defaults). */
function agentKeyLimits(array $key): array
{
    $rate = isset($key['rate_limit']) && $key['rate_limit'] !== null ? (int) $key['rate_limit'] : AGENT_DEFAULT_RATE;
    $concurrent = isset($key['max_concurrent']) && $key['max_concurrent'] !== null ? (int) $key['max_concurrent'] : AGENT_DEFAULT_CONCURRENCY;
    $large = (int) ($key['allow_large'] ?? 0) === 1;
    return ['rate' => $rate, 'concurrent' => $concurrent, 'large' => $large, 'bytes' => $large ? AGENT_LARGE_BYTES : AGENT_DEFAULT_BYTES];
}

/**
 * Usage of a key in the last hour (tool calls). `resetAt` is when the next request is available: now while some remain, otherwise the moment
 * the oldest call of the window leaves it. `retryAfter` is the same in seconds.
 *
 * @return array{limit: int, used: int, remaining: int, resetAt: int, retryAfter: int, windowSeconds: int}
 */
function agentRateStatus(PDO $db, array $key, ?int $now = null): array
{
    agentLimitsMigrate($db);
    $now ??= time();
    $limit = agentKeyLimits($key)['rate'];
    $q = $db->prepare('SELECT COUNT(*) AS n, MIN(at) AS oldest FROM agent_log WHERE key_id = ? AND at > ?');
    $q->execute([(int) $key['id'], $now - 3600]);
    $row = $q->fetch();
    $used = (int) $row['n'];
    $remaining = max(0, $limit - $used);
    $resetAt = $remaining > 0 || $row['oldest'] === null ? $now : (int) $row['oldest'] + 3600;
    return ['limit' => $limit, 'used' => $used, 'remaining' => $remaining, 'resetAt' => $resetAt, 'retryAfter' => max(0, $resetAt - $now), 'windowSeconds' => 3600];
}

/** Acquires a slot for a request, or returns null when the key (or the whole connector) already has too many in flight. */
function agentInflightAcquire(PDO $db, array $key, ?int $now = null): ?string
{
    agentLimitsMigrate($db);
    $now ??= time();
    // One transaction, so two requests arriving together cannot both take the last slot.
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('DELETE FROM agent_inflight WHERE started_at < ?')->execute([$now - AGENT_INFLIGHT_STALE]);
        $mine = $db->prepare('SELECT COUNT(*) FROM agent_inflight WHERE key_id = ?');
        $mine->execute([(int) $key['id']]);
        $all = (int) $db->query('SELECT COUNT(*) FROM agent_inflight')->fetchColumn();
        if ((int) $mine->fetchColumn() >= agentKeyLimits($key)['concurrent'] || $all >= AGENT_GLOBAL_CONCURRENCY) {
            $db->exec('COMMIT');
            return null;
        }
        $token = bin2hex(random_bytes(8));
        $db->prepare('INSERT INTO agent_inflight (token, key_id, started_at) VALUES (?, ?, ?)')->execute([$token, (int) $key['id'], $now]);
        $db->exec('COMMIT');
        return $token;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->exec('ROLLBACK');
        throw $error;
    }
}

function agentInflightRelease(PDO $db, ?string $token): void
{
    if ($token === null) return;
    try {
        $db->prepare('DELETE FROM agent_inflight WHERE token = ?')->execute([$token]);
    } catch (Throwable) {
        // A slot that cannot be released expires by itself.
    }
}

/**
 * The owner's change of one key's limits, validated. A value outside its bounds is refused, not clamped.
 *
 * @param array{rate: mixed, concurrent: mixed, large: mixed} $input
 */
function agentLimitsSave(PDO $db, int $keyId, array $input): void
{
    agentLimitsMigrate($db);
    $rate = filter_var($input['rate'] ?? null, FILTER_VALIDATE_INT);
    $concurrent = filter_var($input['concurrent'] ?? null, FILTER_VALIDATE_INT);
    if ($rate === false || $rate < AGENT_RATE_MIN || $rate > AGENT_RATE_MAX) {
        throw new InvalidArgumentException('عدد الطلبات في الساعة بين ' . AGENT_RATE_MIN . ' و' . AGENT_RATE_MAX . '.');
    }
    if ($concurrent === false || $concurrent < 1 || $concurrent > AGENT_CONCURRENCY_MAX) {
        throw new InvalidArgumentException('الطلبات المتزامنة بين 1 و' . AGENT_CONCURRENCY_MAX . '.');
    }
    $exists = $db->prepare('SELECT 1 FROM agent_keys WHERE id = ? AND revoked_at IS NULL');
    $exists->execute([$keyId]);
    if ($exists->fetchColumn() === false) throw new InvalidArgumentException('الرابط غير موجود أو أُلغي.');
    $db->prepare('UPDATE agent_keys SET rate_limit = ?, max_concurrent = ?, allow_large = ? WHERE id = ?')
        ->execute([$rate, $concurrent, !empty($input['large']) ? 1 : 0, $keyId]);
}

function agentBytesLabel(int $bytes): string
{
    return $bytes >= 1048576 ? rtrim(rtrim(number_format($bytes / 1048576, 2), '0'), '.') . ' MiB' : (int) round($bytes / 1024) . ' KiB';
}
