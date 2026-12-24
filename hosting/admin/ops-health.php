<?php
declare(strict_types=1);

require_once __DIR__ . '/ops.php';

/*
 * M7-01 (REQ-069): is each part of the project working, and how do we know. Every part has its own reading, taken by the worker and kept with its
 * time; a page never calls a part healthy because another one is, because nothing complained, or because a number is missing.
 * A reading is ['state', 'code', 'ms' => ?int, 'facts' => array<string, int|null>, 'at' => ?int]. null in a fact means «not known»; 0 means zero.
 * The words a person reads are made from the code. No exception text, address with a key, path or name of a person is ever stored.
 */

const OPS_STATES = ['down', 'degraded', 'stale', 'unknown', 'healthy'];
/** Slower than this is «affected» even when the answer is right. */
const OPS_SLOW_MS = 4000;
const OPS_KEEP_DAYS = 90;
/** Which measurements of the Quran service belong to which card. */
const OPS_QURAN = ['quran' => ['catalog', 'recitation', 'translation', 'timing'], 'mushaf' => ['mushaf']];

/** What is measured: how often, and after how long a reading no longer says anything about now. */
const OPS_SOURCES = [
    'site' => ['every' => 600, 'fresh' => 1800], 'hostinger' => ['every' => 600, 'fresh' => 1800], 'database' => ['every' => 600, 'fresh' => 1800],
    'accounts' => ['every' => 3600, 'fresh' => 10800], 'supabase' => ['every' => 3600, 'fresh' => 10800], 'quran' => ['every' => 3600, 'fresh' => 10800], 'mushaf' => ['every' => 3600, 'fresh' => 10800],
    'academy' => ['every' => 3600, 'fresh' => 10800], 'sync' => ['every' => 900, 'fresh' => 2700], 'storage' => ['every' => 3600, 'fresh' => 10800],
    'jobs' => ['every' => 0, 'fresh' => 0], 'backups' => ['every' => 900, 'fresh' => 2700], 'files' => ['every' => 3600, 'fresh' => 10800], 'links' => ['every' => 3600, 'fresh' => 10800],
];

function opsReading(string $state, string $code = '', ?int $ms = null, array $facts = [], ?int $at = null): array
{
    return ['state' => $state, 'code' => $code, 'ms' => $ms, 'facts' => $facts, 'at' => $at];
}

/** The state of an HTTP answer that should be 200. */
function opsAnswer(array $r): array
{
    [$status, , $ms, $why] = $r;
    return match (true) {
        $status === 200 && $ms > OPS_SLOW_MS => ['degraded', 'slow'], $status === 200 => ['healthy', ''],
        $status === 0 => ['down', $why !== '' ? $why : 'no_answer'], $status === 401, $status === 403 => ['degraded', 'refused'], $status === 429 => ['degraded', 'limited'],
        $status >= 500 => ['down', 'server_error'], default => ['degraded', 'unexpected'],
    };
}

// ---- One reader for each part -------------------------------------------------------------------------------------------------------------

/** The public page, asked for by the server itself: it cannot see a break between the server and the world. */
function opsCheckSite(PDO $db, int $now, callable $fetch): array
{
    $r = $fetch(OPS_SITE . '/', []);
    [$state, $code] = opsAnswer($r);
    // A 200 that is not our page (a parking page, an empty answer) is not a working site.
    if ($state !== 'down' && $r[0] === 200 && !str_contains($r[1], 'مدار الهدى')) [$state, $code] = ['degraded', 'wrong_page'];
    return opsReading($state, $code, $r[0] === 0 ? null : $r[2], ['status' => $r[0] ?: null]);
}

/** PHP on the host answers, and the private folder can be written: what every other page needs. */
function opsCheckHostinger(PDO $db, int $now, callable $fetch): array
{
    $r = $fetch(OPS_SITE . '/admin/', []);
    [$state, $code] = opsAnswer($r);
    $writable = is_writable(storage()) && is_writable(sys_get_temp_dir());
    if (!$writable && $state !== 'down') [$state, $code] = ['down', 'not_writable'];
    return opsReading($state, $code, $r[0] === 0 ? null : $r[2], ['status' => $r[0] ?: null, 'writable' => (int) $writable, 'php' => PHP_VERSION_ID]);
}

function opsCheckDatabase(PDO $db, int $now): array
{
    $started = hrtime(true);
    $revision = $db->query('SELECT revision FROM library WHERE id = 1')->fetchColumn();
    $ms = (int) ceil((hrtime(true) - $started) / 1e6);
    $bytes = (int) $db->query('PRAGMA page_count')->fetchColumn() * (int) $db->query('PRAGMA page_size')->fetchColumn();
    $wal = @filesize(storage() . '/library.sqlite3-wal');
    // The structure of the whole file is read once a day; between, the last answer is kept with its own time.
    $last = opsLast($db, 'database')['facts'] ?? [];
    $at = $last['integrityAt'] ?? null;
    $ok = $last['integrity'] ?? null;
    if ($at === null || $now - $at >= 86400 || $at > $now) { $ok = (int) ($db->query('PRAGMA quick_check(1)')->fetchColumn() === 'ok'); $at = $now; }
    [$state, $code] = match (true) { $ok === 0 => ['down', 'damaged'], $revision === false => ['down', 'empty'], $ms > 1000 => ['degraded', 'slow'], $wal !== false && $wal > 268435456 => ['degraded', 'wal'], default => ['healthy', ''] };
    return opsReading($state, $code, $ms, ['bytes' => $bytes, 'walBytes' => $wal === false ? null : $wal, 'integrity' => $ok, 'integrityAt' => $at]);
}

/** An address that belongs to nobody, in the store where the app keeps accounts' progress. The project's name is public: it is inside every copy of the app. */
const OPS_ACCOUNTS_URL = 'https://firestore.googleapis.com/v1/projects/madar-alhuda/databases/(default)/documents/users/dashboard-check';

/**
 * Accounts live in Firebase. The store is asked as a stranger, without a key and for an account that does not exist, so nobody's data can come back:
 * «permission denied» is the healthy answer. Any answer that shows what is or is not there means the store no longer refuses strangers.
 */
function opsCheckAccounts(PDO $db, int $now, callable $fetch): array
{
    $r = $fetch(OPS_ACCOUNTS_URL, []);
    [$state, $code] = opsAnswer($r);
    if ($r[0] === 403 && str_contains($r[1], 'PERMISSION_DENIED')) [$state, $code] = $r[2] > OPS_SLOW_MS ? ['degraded', 'slow'] : ['healthy', ''];
    elseif (($r[0] === 200 && str_contains($r[1], '"name"')) || ($r[0] === 404 && str_contains($r[1], 'Document '))) [$state, $code] = ['down', 'strangers'];
    elseif ($r[0] === 200) [$state, $code] = ['degraded', 'unexpected'];
    return opsReading($state, $code, $r[0] === 0 ? null : $r[2], ['status' => $r[0] ?: null]);
}

/** Supabase runs the Quran function, and still holds the accounts from before Firebase. Its own health address is asked with the public key, only where the host was given both. */
function opsCheckSupabase(PDO $db, int $now, callable $fetch): array
{
    $url = (string) getenv('MADAR_SUPABASE_HEALTH_URL'); $key = (string) getenv('MADAR_SUPABASE_HEALTH_KEY');
    if ($key === '' || preg_match('~\Ahttps://[a-z0-9-]+\.supabase\.co/auth/v1/health\z~', $url) !== 1) return opsReading('unknown', 'not_connected');
    $r = $fetch($url, ['apikey: ' . $key]);
    [$state, $code] = opsAnswer($r);
    return opsReading($state, $code, $r[0] === 0 ? null : $r[2], ['status' => $r[0] ?: null]);
}

/** Reads what quran-resources.php measured. [$resources] keeps the mushaf pages apart from the rest. */
function opsQuranReading(PDO $db, int $now, array $resources): array
{
    $view = array_intersect_key(quranHealthView($db, $now), array_flip($resources));
    $known = array_filter($view, static fn (array $v): bool => $v['available']);
    $facts = ['measured' => count($known), 'parts' => count($resources), 'quotaLeft' => null];
    if ($known === []) return opsReading('unknown', 'not_connected', null, $facts);
    foreach ($known as $v) if ($v['quotaRemaining'] !== null) $facts['quotaLeft'] = min($facts['quotaLeft'] ?? PHP_INT_MAX, $v['quotaRemaining']);
    $at = min(array_column($known, 'measuredAt'));
    $states = array_column($known, 'state');
    $bad = array_values(array_filter($known, static fn (array $v): bool => $v['state'] !== 'ok'));
    $facts['failing'] = count($bad);
    $code = ['rate_limited' => 'limited', 'resource_unavailable' => 'missing', 'service_unavailable' => 'server_error', 'timeout' => 'timeout', 'request_failed' => 'no_answer', 'invalid_parameters' => 'unexpected'][$bad[0]['lastFailureCode'] ?? ''] ?? '';
    if ($bad !== []) return opsReading(count(array_filter($states, static fn (string $s): bool => $s === 'down')) === count($states) ? 'down' : 'degraded', $code, null, $facts, $at);
    // Everything measured is fine, but something was never measured: that is not «healthy».
    return count($known) < count($resources) ? opsReading('unknown', 'partly_measured', null, $facts, $at) : opsReading('healthy', '', null, $facts, $at);
}

/** Taken once for the two cards that read it. Without $fetch it asks as the Quran page does, which also reads the quota. @return array<string, int> milliseconds of each answer */
function opsMeasureQuran(PDO $db, int $now, ?callable $fetch): array
{
    $ms = [];
    $names = array_column(array_map(static fn (string $k, array $t): array => [$t['url'], $k], array_keys($t = quranHealthTargets()), $t), 1, 0);
    quranHealthProbe($db, $now, static function (string $url, array $headers) use ($fetch, &$ms, $names): array {
        $from = hrtime(true);
        if ($fetch === null) $answer = quranHealthFetch($url, $headers);
        else { $r = $fetch($url, $headers); $answer = [$r[0], [], $r[3] === 'timeout']; }
        if ($answer[0] !== 0) $ms[$names[$url]] = $fetch === null ? (int) round((hrtime(true) - $from) / 1e6) : $r[2];
        return $answer;
    });
    return $ms;
}

function opsCheckAcademy(PDO $db, int $now): array
{
    if (!mediaTableExists($db, 'academy_publications')) return opsReading('unknown', 'not_used');
    $published = (int) $db->query('SELECT COUNT(*) FROM academy_publications')->fetchColumn();
    $report = academyErrorReport($db, [], 5000);
    $errors = count(array_filter($report['rows'], static fn (array $r): bool => $r['severity'] === 'error'));
    $facts = ['published' => $published, 'errors' => $errors, 'warnings' => $report['total'] - $errors];
    return $errors > 0 ? opsReading('degraded', 'academy_errors', null, $facts) : opsReading('healthy', '', null, $facts);
}

/** What phones download when the library changes, asked for as a phone asks, and compared with what the store would send now. */
function opsCheckSync(PDO $db, int $now, callable $fetch): array
{
    $published = $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn();
    if (!is_string($published)) return opsReading('unknown', 'nothing_published');
    $expected = libraryV2Json(libraryV2Manifest(libraryPublicPayload($db, json_decode($published, true, 64, JSON_THROW_ON_ERROR))));
    $r = $fetch(OPS_SITE . '/admin/?feed=library-manifest', []);
    [$state, $code] = opsAnswer($r);
    $facts = ['status' => $r[0] ?: null, 'bytes' => strlen($r[1])];
    if ($r[0] === 200 && !is_array(json_decode($r[1], true))) [$state, $code] = ['down', 'unreadable'];
    elseif ($r[0] === 200 && !hash_equals(hash('sha256', $expected), hash('sha256', $r[1]))) [$state, $code] = ['degraded', 'mismatch'];
    return opsReading($state, $code, $r[0] === 0 ? null : $r[2], $facts);
}

/** Bytes under a folder. A file with two names (the Academy links its variants to the originals) fills the disk once, so it is counted once. */
function opsDiskBytes(string $path): int
{
    $bytes = 0; $seen = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $f) {
        $s = $f->isFile() ? @lstat($f->getPathname()) : false;
        if ($s === false) continue;
        if ($s['nlink'] > 1 && $s['ino'] !== 0) { $id = $s['dev'] . ':' . $s['ino']; if (isset($seen[$id])) continue; $seen[$id] = true; }
        $bytes += $s['size'];
    }
    return $bytes;
}

function opsCheckStorage(PDO $db, int $now, ?int $free = null): array
{
    if ($free === null) { $disk = @disk_free_space(storage()); $free = $disk === false ? null : (int) $disk; }
    $limit = filter_var(getenv('MADAR_HOSTING_QUOTA_BYTES'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    $used = opsDiskBytes(dirname(storage()));
    $facts = ['used' => $used, 'limit' => $limit, 'diskFree' => $free];
    if (mediaTableExists($db, 'academy_media_uploads') && mediaTableExists($db, 'academy_media_variants')) { $m = academyMediaQuotaStatus($db); $facts += ['mediaUsed' => $m['usedBytes'], 'mediaLimit' => $m['quotaBytes']]; }
    $share = max($limit === null ? 0 : $used / $limit, isset($facts['mediaLimit']) ? $facts['mediaUsed'] / max(1, $facts['mediaLimit']) : 0);
    return match (true) {
        $share >= .97, $free !== null && $free < 268435456 => opsReading('down', 'full', null, $facts),
        $share >= .85, $free !== null && $free < 2147483648 => opsReading('degraded', 'filling', null, $facts),
        // The free space of a shared server is not the room of this account.
        $limit === null => opsReading('unknown', 'limit_unknown', null, $facts), default => opsReading('healthy', '', null, $facts),
    };
}

/** Read as the page opens, so that a worker which stopped cannot hide that it stopped. */
function opsCheckJobs(PDO $db, int $now): array
{
    $count = static function (string $table, string $where) use ($db): int { return mediaTableExists($db, $table) ? (int) $db->query("SELECT COUNT(*) FROM $table WHERE $where")->fetchColumn() : 0; };
    $old = $now - OPS_WORKER_LATE; $week = $now - 604800;
    $facts = [
        'waiting' => $count('publication_jobs', "status = 'scheduled'") + $count('notify_runs', "status = 'scheduled'") + $count('cloud_jobs', "status IN ('queued', 'retry')"),
        'overdue' => $count('publication_jobs', "status = 'scheduled' AND start_at < $old") + $count('notify_runs', "status = 'scheduled' AND due_at < $old"),
        'stuck' => $count('publication_jobs', "lease_owner <> '' AND lease_until > 0 AND lease_until < $old AND status IN ('scheduled', 'live')") + $count('notify_runs', "status = 'sending' AND updated_at < $old") + $count('cloud_jobs', "status = 'running' AND lease_until < $old"),
        'failed' => $count('publication_jobs', "status = 'blocked' AND updated_at > $week") + $count('notify_runs', "status IN ('failed', 'unknown') AND updated_at > $week") + $count('cloud_jobs', "status = 'failed' AND updated_at > $week"),
    ];
    $beat = opsBeat($db, 'publication');
    $facts['workerAt'] = $beat['finished_at'] ?? null;
    [$state, $code] = match (opsBeatState($beat, $now)) {
        'never' => ['unknown', 'worker_never'], 'late' => ['down', 'worker_stopped'], 'died' => ['down', 'worker_died'],
        default => match (true) { ($beat['ok'] ?? 1) === 0 => ['degraded', 'worker_failed'], $facts['stuck'] > 0 => ['degraded', 'stuck'], $facts['overdue'] > 0 => ['degraded', 'overdue'], $facts['failed'] > 0 => ['degraded', 'failed_jobs'],
            ($beat['finished_at'] ?? null) === null => ['unknown', 'worker_running'], default => ['healthy', ''] },
    };
    return opsReading($state, $code, null, $facts, $now);
}

function opsCheckBackups(PDO $db, int $now): array
{
    cloudEnsureTables($db);
    $row = $db->query("SELECT MAX(verified_at) AS at, COUNT(*) AS n FROM cloud_manifests WHERE kind = 'backup_db' AND status = 'verified'")->fetch(PDO::FETCH_ASSOC);
    $facts = ['copies' => (int) $row['n'], 'lastAt' => (int) $row['at'] ?: null, 'failed' => (int) $db->query("SELECT COUNT(*) FROM cloud_jobs WHERE status = 'failed'")->fetchColumn(),
        // One copy that never finished stops cloudScheduleDatabase() from starting the next: seen here before it costs days.
        'unfinished' => (int) $db->query("SELECT COUNT(*) FROM cloud_manifests WHERE kind = 'backup_db' AND status <> 'verified' AND created_at < " . ($now - 21600))->fetchColumn()];
    return match (true) {
        !cloudConnected() && $facts['lastAt'] === null => opsReading('unknown', 'not_connected', null, $facts),
        $facts['lastAt'] === null => opsReading('down', 'never_backed_up', null, $facts),
        $now - $facts['lastAt'] > 259200 => opsReading('down', 'backup_old', null, $facts),
        $facts['unfinished'] > 0 => opsReading('degraded', 'backup_blocked', null, $facts),
        $now - $facts['lastAt'] > 86400 => opsReading('degraded', 'backup_old', null, $facts),
        !cloudConnected() => opsReading('degraded', 'disconnected', null, $facts),
        default => opsReading('healthy', '', null, $facts),
    };
}

/** Lost and damaged files, from the media index. A new scan is taken when the last one is a day old, a bounded piece each turn. */
function opsCheckFiles(PDO $db, int $now, float $seconds = 15.0): array
{
    $scan = mediaLatestScan($db);
    if ($seconds > 0 && ($scan === null || $now - (int) $scan['finished_at'] >= MEDIA_SCAN_FRESH)) { mediaScanRun($db, 'worker', $seconds); $scan = mediaLatestScan($db); }
    if ($scan === null) return opsReading('unknown', 'scan_running');
    $n = static fn (string $state): int => (int) $db->query("SELECT COUNT(*) FROM media_versions v JOIN media_assets a ON a.id = v.asset_id WHERE v.state = '$state' AND a.store NOT IN ('external', 'bundled')")->fetchColumn();
    $facts = ['missing' => $n('missing'), 'damaged' => $n('damaged'), 'files' => $n('present'), 'scanAt' => (int) $scan['finished_at']];
    [$state, $code] = match (true) { $facts['missing'] + $facts['damaged'] > 0 => ['degraded', $facts['missing'] > 0 ? 'files_missing' : 'files_damaged'], $scan['status'] !== 'complete' => ['unknown', 'scan_partial'], default => ['healthy', ''] };
    // A scan older than two days says nothing about today, whatever it found.
    return $now - $facts['scanAt'] > 2 * MEDIA_SCAN_FRESH ? opsReading('unknown', 'scan_old', null, $facts) : opsReading($state, $code, null, $facts);
}

function opsCheckLinks(PDO $db, int $now, ?callable $probe, float $seconds = 12.0): array
{
    mediaMigrate($db);
    if ($probe !== null) mediaCheckLinks($db, ['role' => 'owner', 'id' => 0], $seconds, $probe, $now);
    $n = static fn (string $where): int => (int) $db->query("SELECT COUNT(*) FROM media_assets a LEFT JOIN media_links l ON l.asset_id = a.id WHERE a.store = 'external' AND $where")->fetchColumn();
    $facts = ['links' => $n('1 = 1'), 'broken' => $n("l.status = 'broken'"), 'unsure' => $n("l.status = 'unsure'"), 'unchecked' => $n('l.checked_at IS NULL')];
    return match (true) {
        $facts['broken'] > 0 => opsReading('degraded', 'links_broken', null, $facts), mediaLatestScan($db) === null => opsReading('unknown', 'scan_running', null, $facts),
        $facts['unchecked'] > 0 => opsReading('unknown', 'links_unchecked', null, $facts), default => opsReading('healthy', '', null, $facts),
    };
}

// ---- Taking and keeping readings --------------------------------------------------------------------------------------------------------------

/** Readings that ask something outside this server. */
const OPS_OUTSIDE = ['site', 'hostinger', 'accounts', 'supabase', 'quran', 'mushaf', 'sync'];

/** @param ?callable $fetch as opsFetch(); without one, a copy of the dashboard that is not production asks nobody */
function opsRead(PDO $db, string $source, int $now, ?callable $fetch = null, ?callable $probe = null): array
{
    if ($fetch === null && opsProduction()) $fetch = 'opsFetch';
    if ($probe === null && opsProduction()) $probe = 'mediaProbe';
    if ($fetch === null && in_array($source, OPS_OUTSIDE, true)) return opsReading('unknown', 'not_production');
    return match ($source) {
        'site' => opsCheckSite($db, $now, $fetch), 'hostinger' => opsCheckHostinger($db, $now, $fetch), 'database' => opsCheckDatabase($db, $now),
        'accounts' => opsCheckAccounts($db, $now, $fetch), 'supabase' => opsCheckSupabase($db, $now, $fetch),
        'quran' => opsQuranReading($db, $now, OPS_QURAN['quran']), 'mushaf' => opsQuranReading($db, $now, OPS_QURAN['mushaf']),
        'academy' => opsCheckAcademy($db, $now), 'sync' => opsCheckSync($db, $now, $fetch), 'storage' => opsCheckStorage($db, $now), 'jobs' => opsCheckJobs($db, $now),
        'backups' => opsCheckBackups($db, $now), 'files' => opsCheckFiles($db, $now), 'links' => opsCheckLinks($db, $now, $probe),
    };
}

function opsLast(PDO $db, string $source): ?array
{
    opsTables($db);
    $q = $db->prepare('SELECT * FROM ops_samples WHERE source = ? ORDER BY id DESC LIMIT 1');
    $q->execute([$source]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : opsSampleRow($row);
}

function opsSampleRow(array $row): array
{
    return ['source' => $row['source'], 'since' => (int) $row['since'], 'at' => (int) $row['at'], 'state' => $row['state'], 'code' => $row['code'], 'ms' => $row['ms'] === null ? null : (int) $row['ms'], 'facts' => (array) json_decode($row['facts'], true), 'n' => (int) $row['n']];
}

function opsKeep(PDO $db, string $source, array $r, int $now): void
{
    if (!isset(OPS_SOURCES[$source]) || !in_array($r['state'], ['healthy', 'degraded', 'down', 'unknown'], true) || preg_match('/^[a-z_]{0,32}$/D', $r['code']) !== 1) throw new InvalidArgumentException('Unknown reading.');
    foreach ($r['facts'] as $k => $v) if (!isset(OPS_FACTS[$k]) || !($v === null || is_int($v))) throw new InvalidArgumentException('Unknown fact.');
    $at = $r['at'] ?? $now;
    $facts = json_encode((object) $r['facts'], JSON_THROW_ON_ERROR);
    $q = $db->prepare('SELECT id, state, code, at, since FROM ops_samples WHERE source = ? ORDER BY id DESC LIMIT 1');
    $q->execute([$source]);
    $last = $q->fetch(PDO::FETCH_ASSOC);
    // An answer that comes back late does not replace a newer one.
    if ($last !== false && (int) $last['at'] > $at && (int) $last['at'] <= $now) return;
    if ($last !== false && $last['state'] === $r['state'] && $last['code'] === $r['code'] && $at - (int) $last['since'] < 86400 * 7 && (int) $last['at'] <= $at)
        $db->prepare('UPDATE ops_samples SET at = ?, ms = ?, facts = ?, n = n + 1 WHERE id = ?')->execute([$at, $r['ms'], $facts, $last['id']]);
    else $db->prepare('INSERT INTO ops_samples(source, since, at, state, code, ms, facts) VALUES(?,?,?,?,?,?,?)')->execute([$source, $at, $at, $r['state'], $r['code'], $r['ms'], $facts]);
}

/** Old readings go; the last one of each part always stays. */
function opsForget(PDO $db, int $now): void
{
    $db->prepare('DELETE FROM ops_samples WHERE at < ? AND id NOT IN (SELECT MAX(id) FROM ops_samples GROUP BY source)')->execute([$now - OPS_KEEP_DAYS * 86400]);
}

/**
 * One turn: every part whose reading is due, each on its own. A part that throws is written as «could not be read» and the next one goes on.
 * @return array{taken: list<string>, broken: list<string>}
 */
function opsHealthTick(PDO $db, ?int $now = null, ?callable $fetch = null, ?callable $probe = null, bool $all = false, float $seconds = 90.0): array
{
    $clock = $now === null;
    $now ??= time();
    opsTables($db);
    $until = microtime(true) + $seconds;
    $out = ['taken' => [], 'broken' => []];
    $quran = null;
    foreach (OPS_SOURCES as $source => $rule) {
        if ($rule['every'] === 0) continue;
        $last = opsLast($db, $source);
        // A minute of grace: cron does not start on the second.
        if (!$all && $last !== null && $last['at'] <= $now && $now - $last['at'] < $rule['every'] - 60) continue;
        if (microtime(true) >= $until) break;
        try {
            $isQuran = isset(OPS_QURAN[$source]);
            if ($isQuran && $quran === null && ($fetch !== null || opsProduction())) $quran = opsMeasureQuran($db, $now, $fetch);
            $reading = opsRead($db, $source, $now, $fetch, $probe);
            if ($isQuran) $reading['ms'] = max([0, ...array_values(array_intersect_key($quran ?? [], array_flip(OPS_QURAN[$source])))]) ?: null;
            opsKeep($db, $source, $reading, $clock ? time() : $now);
            $out['taken'][] = $source;
        } catch (Throwable $failure) {
            error_log('Madar health ' . $source . ': ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
            $out['broken'][] = $source;
            try { opsKeep($db, $source, opsReading('unknown', 'unreadable_source'), $clock ? time() : $now); } catch (Throwable) { }
        }
    }
    opsForget($db, $now);
    return $out;
}

/** What one card says now: the last reading, unless it is too old, from the future, or was never taken. */
function opsCard(PDO $db, string $source, int $now): array
{
    if (OPS_SOURCES[$source]['every'] === 0) {
        try { $r = opsRead($db, $source, $now); } catch (Throwable) { $r = opsReading('unknown', 'unreadable_source'); }
        return ['source' => $source, 'was' => null, 'since' => null, 'at' => $now] + $r;
    }
    $row = opsLast($db, $source);
    $none = ['source' => $source, 'state' => 'unknown', 'code' => 'never', 'was' => null, 'since' => null, 'at' => null, 'ms' => null, 'facts' => []];
    if ($row === null) return $none;
    if ($row['at'] > $now + 300) return ['code' => 'clock', 'at' => $row['at']] + $none;
    if ($now - $row['at'] > OPS_SOURCES[$source]['fresh']) return ['state' => 'stale', 'was' => $row['state'], 'code' => 'old'] + $row;
    return ['was' => null] + $row;
}

/** @return array<string, array> every card, the ones that need attention first */
function opsCards(PDO $db, int $now): array
{
    $cards = [];
    foreach (array_keys(OPS_SOURCES) as $source) $cards[$source] = opsCard($db, $source, $now);
    uasort($cards, static fn (array $a, array $b): int => array_search($a['state'], OPS_STATES, true) <=> array_search($b['state'], OPS_STATES, true));
    return $cards;
}

/** One word for the whole: healthy only when every part was read lately and is healthy. */
function opsOverall(array $cards): string
{
    $states = array_column($cards, 'state');
    foreach (OPS_STATES as $state) if (in_array($state, $states, true)) return $state;
    return 'unknown';
}

/** The numbers a reading may hold, with their words. 'b' bytes, 't' a time, 'y' yes or no, 'v' a PHP version, '' a count. */
const OPS_FACTS = [
    'status' => ['رد الخادم', 'Server answer', ''], 'writable' => ['المجلد الخاص يقبل الكتابة', 'Private folder can be written', 'y'], 'php' => ['نسخة PHP', 'PHP version', 'v'],
    'bytes' => ['الحجم', 'Size', 'b'], 'walBytes' => ['سجل الكتابة المنتظر', 'Pending write log', 'b'], 'integrity' => ['بنية الملف سليمة', 'File structure is sound', 'y'], 'integrityAt' => ['آخر فحص للبنية', 'Structure last checked', 't'],
    'measured' => ['أجزاء قيست', 'Parts measured', ''], 'parts' => ['كل الأجزاء', 'All parts', ''], 'failing' => ['أجزاء بها عطل', 'Parts failing', ''], 'quotaLeft' => ['المتبقي من الحصة', 'Quota left', ''],
    'published' => ['نسخ منشورة', 'Published versions', ''], 'errors' => ['أخطاء', 'Errors', ''], 'warnings' => ['ملاحظات', 'Warnings', ''],
    'used' => ['المستخدم', 'Used', 'b'], 'limit' => ['حد الحساب', 'Account limit', 'b'], 'diskFree' => ['الفارغ على الخادم كله', 'Free on the whole server', 'b'], 'mediaUsed' => ['وسائط الأكاديمية', 'Academy media', 'b'], 'mediaLimit' => ['حد وسائط الأكاديمية', 'Academy media limit', 'b'],
    'waiting' => ['منتظرة', 'Waiting', ''], 'overdue' => ['فات موعدها', 'Overdue', ''], 'stuck' => ['عالقة', 'Stuck', ''], 'failed' => ['فشلت', 'Failed', ''], 'workerAt' => ['آخر تشغيل', 'Last run', 't'],
    'copies' => ['نسخ مؤكدة', 'Verified copies', ''], 'lastAt' => ['آخر نسخة مؤكدة', 'Last verified copy', 't'], 'unfinished' => ['نسخ لم تكتمل', 'Unfinished copies', ''],
    'missing' => ['مفقودة', 'Missing', ''], 'damaged' => ['تالفة', 'Damaged', ''], 'files' => ['ملفات موجودة', 'Files present', ''], 'scanAt' => ['آخر فحص للملفات', 'Files last scanned', 't'],
    'links' => ['روابط', 'Links', ''], 'broken' => ['مكسورة', 'Broken', ''], 'unsure' => ['غير مؤكدة', 'Not sure', ''], 'unchecked' => ['لم تُفحص بعد', 'Not checked yet', ''],
];
