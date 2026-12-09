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
    $needed = ['rate_limit' => 'INTEGER', 'max_concurrent' => 'INTEGER', 'allow_large' => 'INTEGER NOT NULL DEFAULT 0',
        'scope' => "TEXT NOT NULL DEFAULT 'draft_write'"];
    $missing = static fn (): array => array_diff_key($needed, array_flip(array_column($db->query('PRAGMA table_info(agent_keys)')->fetchAll(), 'name')));
    $tables = static fn (): bool => (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE (type = 'table' AND name = 'agent_inflight') OR (type = 'index' AND name = 'agent_log_key_at')")->fetchColumn() === 2;
    // The usual request finds everything in place and takes no write lock.
    if ($missing() !== [] || !$tables()) {
        // Several PHP processes may arrive together on an old database: one changes the schema at a time (the others wait for the lock,
        // then find the work done). Schema changes in SQLite are transactional, so a failure leaves nothing half-made.
        $db->exec('BEGIN IMMEDIATE');
        try {
            foreach ($missing() as $name => $type) {
                $db->exec("ALTER TABLE agent_keys ADD COLUMN $name $type");
            }
            $db->exec('CREATE INDEX IF NOT EXISTS agent_log_key_at ON agent_log(key_id, at)');
            $db->exec('CREATE TABLE IF NOT EXISTS agent_inflight (token TEXT PRIMARY KEY, key_id INTEGER NOT NULL, started_at INTEGER NOT NULL)');
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->exec('ROLLBACK');
            throw $error;
        }
    }
    $done[$db] = true;
}

/** The effective limits of a key (a key made before they were adjustable gets the old defaults). */
function agentKeyLimits(array $key): array
{
    $rate = isset($key['rate_limit']) && $key['rate_limit'] !== null ? (int) $key['rate_limit'] : AGENT_DEFAULT_RATE;
    $concurrent = isset($key['max_concurrent']) && $key['max_concurrent'] !== null ? (int) $key['max_concurrent'] : AGENT_DEFAULT_CONCURRENCY;
    $large = (int) ($key['allow_large'] ?? 0) === 1;
    $scope = ($key['scope'] ?? 'draft_write') === 'read_only' ? 'read_only' : 'draft_write';
    return ['rate' => $rate, 'concurrent' => $concurrent, 'large' => $large, 'scope' => $scope,
        'bytes' => $large ? AGENT_LARGE_BYTES : AGENT_DEFAULT_BYTES];
}

/**
 * Usage of a key in the last hour (tool calls, the one being served included once it is reserved). `resetAt` is when the next request is
 * available: now while some remain, otherwise the moment enough calls have left the window for the key to be under its limit again. That
 * also holds when the limit was lowered below the current usage: then several calls must leave, not just the oldest. `retryAfter` is the
 * same in seconds.
 *
 * @return array{limit: int, used: int, remaining: int, over: int, resetAt: int, retryAfter: int, windowSeconds: int}
 */
function agentRateStatus(PDO $db, array $key, ?int $now = null): array
{
    agentLimitsMigrate($db);
    $now ??= time();
    $limit = agentKeyLimits($key)['rate'];
    $q = $db->prepare('SELECT COUNT(*) FROM agent_log WHERE key_id = ? AND at > ?');
    $q->execute([(int) $key['id'], $now - 3600]);
    $used = (int) $q->fetchColumn();
    $remaining = max(0, $limit - $used);
    $resetAt = $now;
    if ($remaining === 0) {
        // The call that, once it leaves the window, brings the count to limit - 1: the (used - limit + 1)th oldest.
        $o = $db->prepare('SELECT at FROM agent_log WHERE key_id = ? AND at > ? ORDER BY at ASC, id ASC LIMIT 1 OFFSET ?');
        $o->execute([(int) $key['id'], $now - 3600, max(0, $used - $limit)]);
        $at = $o->fetchColumn();
        $resetAt = $at === false ? $now : (int) $at + 3600;
    }
    return ['limit' => $limit, 'used' => $used, 'remaining' => $remaining, 'over' => max(0, $used - $limit),
        'resetAt' => $resetAt, 'retryAfter' => max(0, $resetAt - $now), 'windowSeconds' => 3600];
}

/**
 * Takes one call from the key's hourly allowance BEFORE the tool runs. Counting and recording happen in one write transaction, so requests
 * arriving together (even in different PHP processes) cannot all pass on the same last remaining call. The row it writes is the call's log
 * entry: agentLogFinish() fills in the outcome, so the call is counted once.
 *
 * @return array{limit: int, used: int, remaining: int, over: int, resetAt: int, retryAfter: int, windowSeconds: int, reservation: ?int}
 *         `reservation` is null when the allowance is spent; the numbers then describe the refusal. Otherwise they include this call.
 */
function agentRateReserve(PDO $db, array $key, string $tool, ?int $now = null): array
{
    agentLimitsMigrate($db);
    $now ??= time();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $before = agentRateStatus($db, $key, $now);
        if ($before['remaining'] < 1) {
            $db->exec('COMMIT');
            return $before + ['reservation' => null];
        }
        $db->prepare("INSERT INTO agent_log (key_id, at, tool, ok, detail) VALUES (?, ?, ?, 0, 'pending')")->execute([(int) $key['id'], $now, mb_substr($tool, 0, 80)]);
        $id = (int) $db->lastInsertId();
        $after = agentRateStatus($db, $key, $now);
        $db->exec('COMMIT');
        return $after + ['reservation' => $id];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->exec('ROLLBACK');
        throw $error;
    }
}

/** Records how a reserved call ended (the same row, so the call is not counted twice). */
function agentLogFinish(PDO $db, int $reservation, string $tool, bool $ok, string $detail = ''): void
{
    try {
        $db->prepare('UPDATE agent_log SET tool = ?, ok = ?, detail = ? WHERE id = ?')->execute([mb_substr($tool, 0, 80), $ok ? 1 : 0, mb_substr($detail, 0, 300), $reservation]);
    } catch (Throwable) {
        // Bookkeeping never costs the caller the request; the reserved row still counts the call.
    }
}

const AGENT_ID_MAX_BYTES = 128; // the longest JSON-RPC request id (as encoded) the connector accepts; the client chooses it and it is echoed in the answer

/**
 * The JSON-RPC id of the request being served, so the size of an answer is measured with the real id. serveMcp sets it before a tool runs;
 * without one (a direct call) the longest id the connector accepts is assumed, so a measured size is never too small.
 */
function agentRequestId(string|int|null|false $set = false): string|int
{
    static $id = null;
    if ($set !== false) $id = $set;
    return $id ?? str_repeat('x', AGENT_ID_MAX_BYTES - 2);
}

/** Whether a request id may be echoed: a string or an integer whose encoding is at most AGENT_ID_MAX_BYTES (absent is fine). */
function agentRequestIdValid(mixed $id): bool
{
    if ($id === null) return true;
    if (!is_string($id) && !is_int($id)) return false;
    $encoded = json_encode($id, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded !== false && strlen($encoded) <= AGENT_ID_MAX_BYTES;
}

/** What a tool's answer looks like on the wire: the text copy and the structured copy of the same data. */
function agentToolResult(array $out): array
{
    return ['content' => [['type' => 'text', 'text' => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]], 'structuredContent' => $out, 'isError' => false];
}

/** The exact size of the whole JSON-RPC response for a tool answer, both copies and the envelope included (with the id of the request being served, see agentRequestId). */
function agentToolResponseBytes(array $out): int
{
    $json = json_encode(['jsonrpc' => '2.0', 'id' => agentRequestId()] + ['result' => agentToolResult($out)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json === false ? PHP_INT_MAX : strlen($json);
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
        $mineCount = (int) $mine->fetchColumn();
        $mine->closeCursor();
        if ($mineCount >= agentKeyLimits($key)['concurrent'] || $all >= AGENT_GLOBAL_CONCURRENCY) {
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
    $scope = $input['scope'] ?? 'draft_write';
    if (!in_array($scope, ['draft_write', 'read_only'], true)) throw new InvalidArgumentException('نطاق المفتاح قراءة فقط أو كتابة مسودات.');
    $exists = $db->prepare('SELECT 1 FROM agent_keys WHERE id = ? AND revoked_at IS NULL');
    $exists->execute([$keyId]);
    if ($exists->fetchColumn() === false) throw new InvalidArgumentException('الرابط غير موجود أو أُلغي.');
    $db->prepare('UPDATE agent_keys SET rate_limit = ?, max_concurrent = ?, allow_large = ?, scope = ? WHERE id = ?')
        ->execute([$rate, $concurrent, !empty($input['large']) ? 1 : 0, $scope, $keyId]);
}

function agentBytesLabel(int $bytes): string
{
    return $bytes >= 1048576 ? rtrim(rtrim(number_format($bytes / 1048576, 2), '0'), '.') . ' MiB' : (int) round($bytes / 1024) . ' KiB';
}
