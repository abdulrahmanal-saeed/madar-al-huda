<?php
declare(strict_types=1);

require_once __DIR__ . '/ops-health.php';
require_once __DIR__ . '/ops-deploys.php';
require_once __DIR__ . '/app-errors.php';

/*
 * M7-04 (REQ-209): what needs a person, in one list. An event is one problem, not one message: when it happens again its count grows, and when it comes
 * back after it was closed it opens again. Reading is not solving. Nothing here sends anything to anybody, and nothing is copied out of support messages
 * or logs: an event holds a kind, a place and a name the dashboard itself gave. It has nothing to do with the notifications of M6.
 */

const OPS_EVENT_STATES = ['open', 'acked', 'resolved', 'notice'];
const OPS_SEVERITIES = ['urgent', 'attention', 'info'];
/** Kind => where it is opened, and whether it is a state that ends by itself (true) or something that happened (false). */
const OPS_EVENT_KINDS = [
    'health' => ['ops_health', true], 'readings_old' => ['ops_health', true], 'deploy' => ['ops_deploys', true], 'publication' => ['publication', false], 'notification' => ['notifications', false], 'cloud_job' => ['cloud', false],
    'upload' => ['media_center', true], 'lesson_file' => ['academy', true], 'review_agent' => ['chatgpt', true], 'review_fiqh' => ['fiqh_editor', true], 'tickets' => ['reports', true], 'app_errors' => ['app_errors', true],
    'backup_done' => ['ops_recovery', false], 'deploy_done' => ['ops_deploys', false], 'published' => ['publication', false],
];
const OPS_NOTICES = ['backup_done', 'deploy_done', 'published'];
/** A closed state that is still there after this long opens again. */
const OPS_STILL_THERE = 86400;
/** The same event does not ring twice within this time when it came and went by itself. */
const OPS_RING_GAP = 1800;
const OPS_INBOX_EVERY = 300;

function opsInboxTables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec("CREATE TABLE IF NOT EXISTS ops_events(id INTEGER PRIMARY KEY AUTOINCREMENT, key TEXT NOT NULL UNIQUE, source TEXT NOT NULL, kind TEXT NOT NULL, severity TEXT NOT NULL, section TEXT NOT NULL, target TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '',
        code TEXT NOT NULL DEFAULT '', state TEXT NOT NULL, cause INTEGER NOT NULL DEFAULT 1, owner INTEGER, n INTEGER NOT NULL DEFAULT 0, episodes INTEGER NOT NULL DEFAULT 1, first_at INTEGER NOT NULL, last_at INTEGER NOT NULL, bell_at INTEGER NOT NULL, resolved_at INTEGER, resolved_by INTEGER)");
    $db->exec('CREATE INDEX IF NOT EXISTS ops_events_state ON ops_events(state, last_at)');
    // One row for every occurrence, so that a count is exact however often the list is made.
    $db->exec('CREATE TABLE IF NOT EXISTS ops_event_marks(event INTEGER NOT NULL, mark TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(event, mark)) WITHOUT ROWID');
    // actor 0: the system itself.
    $db->exec("CREATE TABLE IF NOT EXISTS ops_event_log(id INTEGER PRIMARY KEY AUTOINCREMENT, event INTEGER NOT NULL, at INTEGER NOT NULL, actor INTEGER NOT NULL, did TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS ops_event_log_event ON ops_event_log(event, id)');
    $db->exec('CREATE TABLE IF NOT EXISTS ops_event_reads(event INTEGER NOT NULL, user INTEGER NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(event, user)) WITHOUT ROWID');
    $db->exec('CREATE TABLE IF NOT EXISTS ops_filters(user INTEGER NOT NULL, name TEXT NOT NULL, filters TEXT NOT NULL, updated_at INTEGER NOT NULL, PRIMARY KEY(user, name)) WITHOUT ROWID');
    opsDeployTables($db);
    $done[$db] = true;
}

function opsEventLog(PDO $db, int $event, int $actor, string $did, int $now, string $detail = ''): void
{
    $db->prepare('INSERT INTO ops_event_log(event, at, actor, did, detail) VALUES(?,?,?,?,?)')->execute([$event, $now, $actor, $did, $detail]);
}

// ---- What is wrong now ---------------------------------------------------------------------------------------------------------------------------------------

/** One thing found. $marks names each occurrence once: a job's number, the moment a fault began. */
function opsFound(string $key, string $severity, array $marks, string $subject = '', string $code = '', string $target = '', ?string $kind = null): array
{
    $kind ??= strtok($key, ':');
    // A name the dashboard gave, on one line. Never an error text, a message or an address.
    return ['key' => mb_substr($key, 0, 120), 'kind' => $kind, 'severity' => $severity, 'marks' => array_values(array_unique(array_map(static fn (mixed $m): string => substr((string) $m, 0, 80), $marks))),
        'subject' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $subject)), 0, 120), 'code' => preg_match('/^[a-z_]{0,32}$/D', $code) === 1 ? $code : '', 'target' => $target];
}

/**
 * The places events come from. «unsure» in an answer keeps an open event open without adding to it. Each is read on its own: one that cannot be read leaves its events as they are. The dear ones are read by the worker only.
 * @return array<string, array{0: callable, 1: bool}>
 */
function opsEventSources(): array
{
    $has = static fn (PDO $db, string ...$tables): bool => !in_array(false, array_map(static fn (string $t): bool => mediaTableExists($db, $t), $tables), true);
    $all = static fn (PDO $db, string $sql, array $with = []): array => (static function (PDOStatement $q) use ($with): array { $q->execute($with); return $q->fetchAll(PDO::FETCH_ASSOC); })($db->prepare($sql));
    return [
        'health' => [static function (PDO $db, int $now): array {
            $out = []; $cards = opsCards($db, $now); $old = [];
            foreach ($cards as $source => $c) {
                // An old reading or none does not prove that a fault is over: what is open stays as it is.
                if (in_array($c['state'], ['stale', 'unknown'], true)) $out[] = ['key' => "health:$source", 'unsure' => true];
                if ($c['state'] === 'stale') $old[] = $source;
                if (!in_array($c['state'], ['down', 'degraded'], true)) continue;
                // Failed jobs are events of their own, each with its own name and count.
                if ($c['code'] === 'failed_jobs') continue;
                // The jobs card is read as the page opens and has no beginning of its own: for a worker that stopped it is its last turn.
                $since = $c['since'] ?? ($c['code'] . ($c['state'] === 'down' ? ':' . (opsBeat($db, 'publication')['finished_at'] ?? 0) : ''));
                $out[] = opsFound("health:$source", $c['state'] === 'down' ? 'urgent' : 'attention', [$since], $source, $c['code'], $source);
            }
            // When the worker stops every reading grows old. That is one problem, and the jobs card already names it.
            if ($old !== [] && ($cards['jobs']['state'] ?? '') === 'down') $out[] = ['key' => 'readings_old', 'unsure' => true];
            elseif ($old !== []) $out[] = opsFound('readings_old', 'attention', [min(array_map(static fn (string $s): int => (int) $cards[$s]['at'], $old))], (string) count($old));
            return $out;
        }, false],
        'deploy' => [static function (PDO $db, int $now): array {
            $out = [];
            foreach (OPS_COMPONENTS as $c) {
                $p = opsComponent($db, $c, $now);
                $mark = ($p['latest']['run'] ?? 0) . '.' . ($p['latest']['attempt'] ?? 0) . '/' . ($p['live']['key'] ?? '');
                foreach ($p['flags'] as $flag) $out[] = opsFound("deploy:$c:$flag", in_array($flag, ['rollback_incomplete', 'files_differ'], true) ? 'urgent' : 'attention', [$mark], $c, $flag);
            }
            $live = opsLiveDeploy($db, 'dashboard');
            if ($live !== null && $now - (int) $live['at'] < 172800) $out[] = opsFound('deploy_done:' . $live['key'], 'info', [$live['key']], 'dashboard');
            return $out;
        }, false],
        'publication' => [static function (PDO $db, int $now) use ($has, $all): array {
            if (!$has($db, 'publication_jobs')) return [];
            $out = [];
            foreach ($all($db, "SELECT j.kind, j.subject, MAX(j.label) AS label, group_concat(j.id, '|') AS ids, MAX(j.status = 'blocked') AS blocked FROM publication_jobs j WHERE j.status IN ('blocked', 'missed') AND j.finished_at > ?
                AND NOT EXISTS(SELECT 1 FROM publication_jobs n WHERE n.kind = j.kind AND n.subject = j.subject AND n.status IN ('live', 'done') AND n.created_at > j.finished_at) GROUP BY j.kind, j.subject", [$now - 30 * 86400]) as $r)
                $out[] = opsFound("publication:{$r['kind']}:{$r['subject']}", 'urgent', explode('|', $r['ids']), $r['label'], (int) $r['blocked'] === 1 ? 'blocked' : 'missed', "job:{$r['kind']}:{$r['subject']}");
            foreach ($all($db, "SELECT id, label FROM publication_jobs WHERE status IN ('live', 'done') AND applied_at > ?", [$now - 172800]) as $r) $out[] = opsFound("published:{$r['id']}", 'info', [$r['id']], $r['label']);
            return $out;
        }, false],
        'notification' => [static function (PDO $db, int $now) use ($has, $all): array {
            if (!$has($db, 'notify_runs', 'notify_series', 'notify_messages')) return [];
            return array_map(static fn (array $r): array => opsFound("notification:{$r['series']}", 'urgent', explode('|', $r['ids']), (string) $r['name'], (string) $r['status'], "message:{$r['message']}"),
                $all($db, "SELECT r.series, s.message, m.name, MAX(r.status) AS status, group_concat(r.id, '|') AS ids FROM notify_runs r JOIN notify_series s ON s.id = r.series LEFT JOIN notify_messages m ON m.id = s.message WHERE r.status IN ('failed', 'blocked', 'unknown') AND r.updated_at > ? GROUP BY r.series", [$now - 30 * 86400]));
        }, false],
        'cloud' => [static function (PDO $db, int $now) use ($has, $all): array {
            if (!$has($db, 'cloud_jobs', 'cloud_manifests')) return [];
            // A kind that worked again after its last failure is no longer broken.
            $out = array_map(static fn (array $r): array => opsFound("cloud_job:{$r['kind']}", 'attention', explode('|', $r['ids']), '', $r['kind']),
                $all($db, "SELECT j.kind, group_concat(j.id, '|') AS ids FROM cloud_jobs j WHERE j.status = 'failed' AND j.updated_at > ? AND NOT EXISTS(SELECT 1 FROM cloud_jobs n WHERE n.kind = j.kind AND n.status = 'done' AND n.completed_at > j.updated_at) GROUP BY j.kind", [$now - 30 * 86400]));
            $done = $all($db, "SELECT id FROM cloud_manifests WHERE kind = 'backup_db' AND status = 'verified' AND verified_at > ?", [$now - 172800]);
            if ($done !== []) $out[] = opsFound('backup_done', 'info', array_column($done, 'id'));
            return $out;
        }, false],
        'upload' => [static function (PDO $db, int $now) use ($has, $all): array {
            if (!$has($db, 'media_uploads')) return [];
            return array_map(static fn (array $r): array => opsFound("upload:{$r['id']}", 'attention', [$r['id']], $r['name'], '', "upload:{$r['id']}"), $all($db, 'SELECT id, name FROM media_uploads WHERE created_at < ?', [$now - 3600]));
        }, false],
        'lesson_file' => [static function (PDO $db, int $now) use ($has, $all): array {
            if (!$has($db, 'media_versions')) return [];
            $rows = $all($db, "SELECT location FROM media_versions WHERE state = 'missing' AND location LIKE 'academy:%' ORDER BY id LIMIT 500");
            return $rows === [] ? [] : [opsFound('lesson_file', 'attention', array_map(static fn (array $r): string => substr(hash('sha256', $r['location']), 0, 16), $rows), (string) count($rows))];
        }, false],
        'review' => [static function (PDO $db, int $now) use ($has, $all): array {
            $rows = $has($db, 'publish_requests') ? $all($db, "SELECT id FROM publish_requests WHERE status = 'pending' ORDER BY id DESC LIMIT 200") : [];
            return $rows === [] ? [] : [opsFound('review_agent', 'attention', array_column($rows, 'id'), (string) count($rows))];
        }, false],
        'review_fiqh' => [static function (PDO $db, int $now) use ($has): array {
            if (!function_exists('fiqhAdminReady') || !fiqhAdminReady($db)) return [];
            $rows = fiqhReadyToPublish($db, null, 500);
            return $rows === [] ? [] : [opsFound('review_fiqh', 'info', array_column($rows, 'id'), (string) count($rows))];
        }, true],
        'app_errors' => [static function (PDO $db, int $now) use ($has): array {
            // How many kinds wait; a new kind opens the event again after it was closed.
            if (!$has($db, 'app_errors')) return [];
            $open = appErrorsOpen($db, $now);
            return $open === [] ? [] : [opsFound('app_errors', 'attention', $open, (string) count($open))];
        }, false],
        'tickets' => [static function (PDO $db, int $now) use ($has, $all): array {
            // How many wait, and nothing of what they say or who wrote them.
            if (!$has($db, 'support_tickets', 'reports')) return [];
            $rows = $all($db, "SELECT t.report, t.made, t.private FROM support_tickets t WHERE t.status = 'new' LIMIT 500");
            return $rows === [] ? [] : [opsFound('tickets', array_filter($rows, static fn (array $r): bool => (int) $r['private'] === 1) !== [] ? 'urgent' : 'attention', array_map(static fn (array $r): string => $r['report'] . '.' . $r['made'], $rows), (string) count($rows))];
        }, false],
    ];
}

// ---- Keeping events -----------------------------------------------------------------------------------------------------------------------------------------------

/** Brings one found thing into the list. Returns what happened: opened, more, again, still, worse, or '' when nothing new. */
function opsEventKeep(PDO $db, string $source, array $f, int $now): string
{
    [$section, $live] = OPS_EVENT_KINDS[$f['kind']];
    $q = $db->prepare('SELECT * FROM ops_events WHERE key = ?');
    $q->execute([$f['key']]);
    $e = $q->fetch(PDO::FETCH_ASSOC);
    $notice = in_array($f['kind'], OPS_NOTICES, true);
    if ($e === false) {
        $db->prepare('INSERT INTO ops_events(key, source, kind, severity, section, target, subject, code, state, first_at, last_at, bell_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$f['key'], $source, $f['kind'], $f['severity'], $section, $f['target'], $f['subject'], $f['code'], $notice ? 'notice' : 'open', $now, $now, $now]);
        $id = (int) $db->lastInsertId();
        opsEventLog($db, $id, 0, 'opened', $now, $f['code']);
        $was = 'opened';
    } else { $id = (int) $e['id']; $was = ''; }
    $new = 0;
    $mark = $db->prepare('INSERT OR IGNORE INTO ops_event_marks(event, mark, at) VALUES(?,?,?)');
    foreach ($f['marks'] as $m) { $mark->execute([$id, $m, $now]); $new += $mark->rowCount(); }
    if ($new > 0) $db->prepare('UPDATE ops_events SET n = n + ?, last_at = ? WHERE id = ?')->execute([$new, $now, $id]);
    if ($e === false) return $was;
    $worse = array_search($f['severity'], OPS_SEVERITIES, true) < array_search($e['severity'], OPS_SEVERITIES, true);
    $db->prepare('UPDATE ops_events SET severity = ?, target = ?, subject = ?, code = ?, cause = 1 WHERE id = ?')->execute([$f['severity'], $f['target'], $f['subject'], $f['code'], $id]);
    // It rings for everyone again, also for who read it in this very second.
    $ring = static function () use ($db, $id, $now): void { $db->prepare('UPDATE ops_events SET bell_at = ? WHERE id = ?')->execute([$now, $id]); $db->exec("DELETE FROM ops_event_reads WHERE event = $id"); };
    if ($notice) {
        // Good news that repeats is told once a day.
        if ($new > 0 && $now - (int) $e['bell_at'] >= 86400) $ring();
        return $new > 0 ? 'more' : '';
    }
    if ($e['state'] === 'resolved') {
        $byItself = (int) $e['cause'] === 0;
        $still = $live && !$byItself && $new === 0 && $now - (int) $e['resolved_at'] >= OPS_STILL_THERE;
        if ($new === 0 && !$still && !($live && $byItself)) return '';
        $did = $still ? 'still' : 'again';
        $db->prepare("UPDATE ops_events SET state = 'open', episodes = episodes + 1, last_at = ?, n = n + ?, resolved_at = NULL, resolved_by = NULL WHERE id = ?")->execute([$now, $new === 0 && $byItself ? 1 : 0, $id]);
        opsEventLog($db, $id, 0, $did, $now, $f['code']);
        if ((int) $e['resolved_by'] !== 0 || $worse || $now - (int) $e['bell_at'] >= OPS_RING_GAP) $ring();
        return $did;
    }
    if ($worse) {
        $db->prepare("UPDATE ops_events SET state = 'open' WHERE id = ?")->execute([$id]);
        opsEventLog($db, $id, 0, 'worse', $now, $f['code']);
        $ring();
        return 'worse';
    }
    return $new > 0 ? 'more' : '';
}

/**
 * One look at every place. Things that are gone are closed by themselves; a place that could not be read closes nothing.
 * @return array{opened: int, again: int, gone: int, unread: list<string>}
 */
function opsInboxCollect(PDO $db, ?int $now = null, bool $worker = false, ?array $sources = null): array
{
    $now ??= time();
    opsTables($db); opsInboxTables($db);
    $out = ['opened' => 0, 'again' => 0, 'gone' => 0, 'unread' => []];
    foreach ($sources ?? opsEventSources() as $source => [$read, $dear]) {
        if ($dear && !$worker) continue;
        try { $found = $read($db, $now); } catch (Throwable $failure) {
            error_log('Madar inbox ' . $source . ': ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
            $out['unread'][] = $source;
            continue;
        }
        $own = !$db->inTransaction();
        if ($own) $db->exec('BEGIN IMMEDIATE');
        try {
            foreach ($found as $f) { if ($f['unsure'] ?? false) continue; $did = opsEventKeep($db, $source, $f, $now); if ($did === 'opened') $out['opened']++; elseif (in_array($did, ['again', 'still'], true)) $out['again']++; }
            $q = $db->prepare("SELECT id, key, state FROM ops_events WHERE source = ? AND cause = 1 AND state <> 'notice'");
            $q->execute([$source]);
            $here = array_flip(array_column($found, 'key'));
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $e) if (!isset($here[$e['key']])) {
                $db->prepare('UPDATE ops_events SET cause = 0 WHERE id = ?')->execute([$e['id']]);
                if ($e['state'] !== 'resolved') $db->prepare("UPDATE ops_events SET state = 'resolved', resolved_at = ?, resolved_by = 0 WHERE id = ?")->execute([$now, $e['id']]);
                opsEventLog($db, (int) $e['id'], 0, 'gone', $now);
                $out['gone']++;
            }
            if ($own) $db->exec('COMMIT');
        } catch (Throwable $failure) { if ($own) $db->exec('ROLLBACK'); throw $failure; }
    }
    opsReaderSaid($db, 'inbox', '', $now);
    return $out;
}

/** Closed events and good news leave after a while, with everything that hangs on them. */
function opsInboxForget(PDO $db, int $now): void
{
    $old = "SELECT id FROM ops_events WHERE (state = 'resolved' AND cause = 0 AND resolved_at < " . ($now - 90 * 86400) . ") OR (state = 'notice' AND last_at < " . ($now - 30 * 86400) . ')';
    foreach (['ops_event_marks' => 'event', 'ops_event_log' => 'event', 'ops_event_reads' => 'event', 'ops_events' => 'id'] as $table => $column) $db->exec("DELETE FROM $table WHERE $column IN ($old)");
}

/** The worker's turn: look every time, at the dear places once an hour, and tidy up. */
function opsInboxTick(PDO $db, ?int $now = null): void
{
    $now ??= time();
    opsInboxTables($db);
    $dear = opsReader($db, 'inbox_dear');
    $due = $dear === null || $now - (int) $dear['at'] >= 3540;
    opsInboxCollect($db, $now, $due);
    if (!$due) return;
    opsReaderSaid($db, 'inbox_dear', '', $now);
    opsInboxForget($db, $now);
}

/** Called as a page opens: if the worker has not looked for a while, this page looks. So a worker that stopped is still told. */
function opsInboxFresh(PDO $db, ?int $now = null): void
{
    $now ??= time();
    opsInboxTables($db);
    $last = opsReader($db, 'inbox');
    if ($last !== null && $now >= (int) $last['at'] && $now - (int) $last['at'] < OPS_INBOX_EVERY + 60) return;
    $lock = @fopen(storage() . '/ops-inbox.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) return;
    try { opsInboxCollect($db, $now); } finally { flock($lock, LOCK_UN); fclose($lock); }
}

// ---- What one person sees ---------------------------------------------------------------------------------------------------------------------------------------

/** The places this person may open. Asked again on every page and for every action: a filter or a link never widens it. @return list<string> */
function opsEventSections(array $user): array
{
    return array_values(array_unique(array_filter(array_column(OPS_EVENT_KINDS, 0), static fn (string $s): bool => canSee($user, $s))));
}

const OPS_FILTER_STATES = ['needs', 'unread', 'mine', 'open', 'acked', 'resolved', 'notice', 'all'];
const OPS_FILTER_DAYS = ['', '1', '7', '30'];

/** Only known values; anything else falls back to what needs a person. */
function opsFilterClean(array $in): array
{
    $get = static fn (string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    return ['state' => in_array($get('state'), OPS_FILTER_STATES, true) ? $get('state') : 'needs', 'severity' => in_array($get('severity'), OPS_SEVERITIES, true) ? $get('severity') : '',
        'kind' => isset(OPS_EVENT_KINDS[$get('kind')]) ? $get('kind') : '', 'days' => in_array($get('days'), OPS_FILTER_DAYS, true) ? $get('days') : '', 'q' => mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/u', '', $get('q')), 0, 60)];
}

/** @param ?callable $text the words an event is shown with, to search in them */
function opsEvents(PDO $db, array $user, array $filter, int $now, ?callable $text = null, int $limit = 200): array
{
    opsInboxTables($db);
    $sections = opsEventSections($user);
    if ($sections === []) return [];
    $where = ['e.section IN (' . implode(',', array_fill(0, count($sections), '?')) . ')']; $with = [(int) $user['id'], ...$sections];
    $unread = 'e.bell_at > COALESCE(r.at, 0)';
    $where[] = match ($filter['state']) { 'needs' => "e.state IN ('open', 'acked')", 'unread' => "$unread AND e.state <> 'resolved'", 'mine' => "e.owner = " . (int) $user['id'] . " AND e.state <> 'resolved'", 'all' => '1 = 1', default => "e.state = '{$filter['state']}'" };
    if ($filter['severity'] !== '') { $where[] = 'e.severity = ?'; $with[] = $filter['severity']; }
    if ($filter['kind'] !== '') { $where[] = 'e.kind = ?'; $with[] = $filter['kind']; }
    if ($filter['days'] !== '') { $where[] = 'e.last_at >= ?'; $with[] = $now - 86400 * (int) $filter['days']; }
    $q = $db->prepare("SELECT e.*, $unread AS unread FROM ops_events e LEFT JOIN ops_event_reads r ON r.event = e.id AND r.user = ? WHERE " . implode(' AND ', $where)
        . " ORDER BY e.state IN ('open', 'acked') DESC, CASE e.severity WHEN 'urgent' THEN 0 WHEN 'attention' THEN 1 ELSE 2 END, e.last_at DESC, e.id DESC LIMIT 1000");
    $q->execute($with);
    $rows = array_map(opsEventRow(...), $q->fetchAll(PDO::FETCH_ASSOC));
    if ($filter['q'] !== '' && $text !== null) $rows = array_values(array_filter($rows, static fn (array $e): bool => mb_stripos($text($e), $filter['q']) !== false));
    return array_slice($rows, 0, $limit);
}

function opsEventRow(array $e): array
{
    foreach (['id', 'cause', 'n', 'episodes', 'first_at', 'last_at', 'bell_at'] as $k) $e[$k] = (int) $e[$k];
    foreach (['owner', 'resolved_at', 'resolved_by'] as $k) $e[$k] = $e[$k] === null ? null : (int) $e[$k];
    $e['unread'] = (int) ($e['unread'] ?? 0) === 1;
    return $e;
}

/** One event, or null when it is not there or not for this person: the two answers look the same. */
function opsEvent(PDO $db, array $user, int $id): ?array
{
    opsInboxTables($db);
    $q = $db->prepare('SELECT e.*, e.bell_at > COALESCE(r.at, 0) AS unread FROM ops_events e LEFT JOIN ops_event_reads r ON r.event = e.id AND r.user = ? WHERE e.id = ?');
    $q->execute([(int) $user['id'], $id]);
    $e = $q->fetch(PDO::FETCH_ASSOC);
    return $e === false || !canSee($user, $e['section']) ? null : opsEventRow($e);
}

function opsUnread(PDO $db, array $user): int
{
    opsInboxTables($db);
    $sections = opsEventSections($user);
    if ($sections === []) return 0;
    $q = $db->prepare("SELECT COUNT(*) FROM ops_events e LEFT JOIN ops_event_reads r ON r.event = e.id AND r.user = ? WHERE e.state <> 'resolved' AND e.bell_at > COALESCE(r.at, 0) AND e.section IN (" . implode(',', array_fill(0, count($sections), '?')) . ')');
    $q->execute([(int) $user['id'], ...$sections]);
    return (int) $q->fetchColumn();
}

// ---- What a person does ---------------------------------------------------------------------------------------------------------------------------------------------

/** The event for an action, or a refusal. Permission is looked at now, not when the page was made. */
function opsEventFor(PDO $db, array $user, int $id): array
{
    return opsEvent($db, $user, $id) ?? throw new InvalidArgumentException(m2L('هذا التنبيه غير موجود أو ليس من صلاحيتك.', 'This event does not exist or is not yours to open.'));
}

/** Reading only silences the bell for this person. $seen: when the page was made, so that what rang since stays unread. */
function opsEventsRead(PDO $db, array $user, array $ids, int $seen, int $now): int
{
    $n = 0;
    foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 200) as $id) {
        if (opsEvent($db, $user, $id) === null) continue;
        $db->prepare('INSERT INTO ops_event_reads(event, user, at) VALUES(?,?,?) ON CONFLICT(event, user) DO UPDATE SET at = MAX(at, excluded.at)')->execute([$id, (int) $user['id'], min($seen, $now)]);
        $n++;
    }
    return $n;
}

function opsEventAck(PDO $db, array $user, int $id, int $now): void
{
    $e = opsEventFor($db, $user, $id);
    if ($e['state'] !== 'open') throw new InvalidArgumentException(m2L('هذا التنبيه ليس جديدًا.', 'This event is not new.'));
    $db->prepare("UPDATE ops_events SET state = 'acked', owner = COALESCE(owner, ?) WHERE id = ?")->execute([(int) $user['id'], $id]);
    opsEventLog($db, $id, (int) $user['id'], 'acked', $now);
    opsEventsRead($db, $user, [$id], $now, $now);
}

/** People who may be given this event: active, and allowed to open its place. @return array<int, string> */
function opsEventPeople(PDO $db, string $section): array
{
    $out = [];
    foreach ($db->query('SELECT id, username, role FROM users WHERE disabled = 0 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $u) if (canSee($u, $section)) $out[(int) $u['id']] = (string) $u['username'];
    return $out;
}

function opsEventAssign(PDO $db, array $user, int $id, int $to, int $now): void
{
    $e = opsEventFor($db, $user, $id);
    if (($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException(m2L('الإسناد للمالك فقط.', 'Only the owner assigns.'));
    if ($e['state'] === 'notice' || $e['state'] === 'resolved') throw new InvalidArgumentException(m2L('لا يحتاج أحدًا الآن.', 'It needs nobody now.'));
    if (!isset(opsEventPeople($db, $e['section'])[$to])) throw new InvalidArgumentException(m2L('هذا الشخص لا يستطيع فتح هذا القسم.', 'This person cannot open that section.'));
    if ($e['owner'] === $to) return;
    $db->prepare('UPDATE ops_events SET owner = ? WHERE id = ?')->execute([$to, $id]);
    opsEventLog($db, $id, (int) $user['id'], 'assigned', $now, (string) $to);
}

function opsEventMine(array $user, array $e): bool { return ($user['role'] ?? '') === 'owner' || $e['owner'] === (int) $user['id']; }

/** Closing says «I dealt with it»; it does not mend anything. $n is the count the person saw: a newer occurrence must be looked at first. */
function opsEventResolve(PDO $db, array $user, int $id, int $n, string $note, int $now): void
{
    $e = opsEventFor($db, $user, $id);
    if (!opsEventMine($user, $e)) throw new InvalidArgumentException(m2L('يغلقه المالك أو من أُسند إليه.', 'The owner or the person it is assigned to closes it.'));
    if (!in_array($e['state'], ['open', 'acked'], true)) throw new InvalidArgumentException(m2L('التنبيه مغلق بالفعل.', 'It is already closed.'));
    if ($e['n'] !== $n) throw new InvalidArgumentException(m2L('تكرر العطل بعد أن فتحت الصفحة. راجعه ثم أغلقه.', 'It happened again since you opened the page. Look at it, then close it.'));
    $note = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $note));
    if (mb_strlen($note) > 300) throw new InvalidArgumentException(m2L('الملاحظة أطول من 300 حرف.', 'The note is longer than 300 characters.'));
    $db->prepare("UPDATE ops_events SET state = 'resolved', resolved_at = ?, resolved_by = ? WHERE id = ?")->execute([$now, (int) $user['id'], $id]);
    opsEventLog($db, $id, (int) $user['id'], 'resolved', $now, $note);
    opsEventsRead($db, $user, [$id], $now, $now);
}

function opsEventReopen(PDO $db, array $user, int $id, int $now): void
{
    $e = opsEventFor($db, $user, $id);
    if (!opsEventMine($user, $e)) throw new InvalidArgumentException(m2L('يعيد فتحه المالك أو من أُسند إليه.', 'The owner or the person it is assigned to opens it again.'));
    if ($e['state'] !== 'resolved') throw new InvalidArgumentException(m2L('التنبيه مفتوح بالفعل.', 'It is already open.'));
    // Opened by a person: it stays until a person closes it, even if its cause is gone.
    $db->prepare("UPDATE ops_events SET state = 'open', episodes = episodes + 1, resolved_at = NULL, resolved_by = NULL WHERE id = ?")->execute([$id]);
    opsEventLog($db, $id, (int) $user['id'], 'reopened', $now);
}

function opsFilters(PDO $db, array $user): array
{
    opsInboxTables($db);
    $q = $db->prepare('SELECT name, filters FROM ops_filters WHERE user = ? ORDER BY name');
    $q->execute([(int) $user['id']]);
    return array_map(static fn (string $f): array => opsFilterClean((array) json_decode($f, true)), $q->fetchAll(PDO::FETCH_KEY_PAIR));
}

function opsFilterSave(PDO $db, array $user, string $name, array $filter, int $now): void
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 40 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) throw new InvalidArgumentException(m2L('اكتب اسمًا للفلتر حتى 40 حرفًا.', 'Give the filter a name of up to 40 characters.'));
    $mine = opsFilters($db, $user);
    if (!isset($mine[$name]) && count($mine) >= 20) throw new InvalidArgumentException(m2L('عندك 20 فلترًا. احذف واحدًا أولًا.', 'You have 20 filters. Delete one first.'));
    $db->prepare('INSERT INTO ops_filters(user, name, filters, updated_at) VALUES(?,?,?,?) ON CONFLICT(user, name) DO UPDATE SET filters = excluded.filters, updated_at = excluded.updated_at')->execute([(int) $user['id'], $name, json_encode(opsFilterClean($filter), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $now]);
}

function opsFilterDelete(PDO $db, array $user, string $name): void
{
    opsInboxTables($db);
    $q = $db->prepare('DELETE FROM ops_filters WHERE user = ? AND name = ?');
    $q->execute([(int) $user['id'], $name]);
    if ($q->rowCount() === 0) throw new InvalidArgumentException(m2L('الفلتر غير موجود.', 'The filter does not exist.'));
}

/**
 * Where an event leads: [address, still there]. A thing that was withdrawn or deleted since leads to its section, and the page says it is gone.
 * @return array{0: string, 1: bool}
 */
function opsEventTarget(PDO $db, array $e): array
{
    $there = static function (string $sql, string ...$with) use ($db): bool { $q = $db->prepare($sql); $q->execute($with); return $q->fetchColumn() !== false; };
    [$what, $id] = [...explode(':', $e['target'], 2), ''];
    return match ($e['kind']) {
        'health' => [opsLink('ops_health', ['part' => $e['target']]), isset(OPS_SOURCES[$e['target']])],
        'notification' => $there('SELECT 1 FROM notify_messages WHERE id = ?', $id) ? [opsLink('notifications', ['message' => $id]), true] : [opsLink('notifications'), false],
        'publication' => [opsLink('publication'), $there("SELECT 1 FROM publication_jobs WHERE kind || ':' || subject = ?", $id)],
        'upload' => [opsLink('media_center'), $there('SELECT 1 FROM media_uploads WHERE id = ?', $id)],
        'lesson_file' => [opsLink('academy', ['tab' => 'media']), true],
        default => [opsLink($e['section']), true],
    };
}
