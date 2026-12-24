<?php
declare(strict_types=1);

require_once __DIR__ . '/ops.php';

/*
 * M7-03 (REQ-069): what was built, what was uploaded, what is really running, and what people can really get. Four different facts, each with its own
 * source, and «not known» when no source says so. A green run on GitHub is not a deployment, and a file in Play is not a version people have.
 *
 * Read-only: nothing here starts a run, publishes, or holds a key. Sources:
 *  server  the private record the deployment leaves on this server (.madar-admin/deploys), checked against the files that are running now
 *  github  the public list of runs of a public repository, asked without a key, and only after the owner turns it on (MADAR_M7_GITHUB=1)
 *  owner   what the owner wrote down about Google Play, with its date; there is no other trusted source for it
 */

const OPS_REPOSITORY = 'abdulrahmanal-saeed/madar-al-huda';
const OPS_COMPONENTS = ['dashboard', 'webapp', 'android', 'functions'];
const OPS_CHANNELS = ['internal', 'closed', 'open', 'production'];
/** The states a deployment ends in, and the ones it passes through. */
const OPS_DEPLOY_DONE = ['deployed', 'rolled_back', 'rollback_incomplete', 'run_ok', 'build_failed', 'deploy_failed', 'cancelled'];
const OPS_DEPLOY_OPEN = ['started', 'running'];
/** What the owner may say about a build in Play. */
const OPS_PLAY_STATES = ['uploaded', 'in_review', 'available', 'rejected', 'halted'];
/** The runs that mean something here: file => [component, the step that carries it to its place]. */
const OPS_WORKFLOWS = ['hostinger-admin-deploy.yml' => ['dashboard', 'Deploy over verified SSH'], 'web-app-deploy.yml' => ['webapp', 'Deploy over verified SSH'], 'play-aab.yml' => ['android', '']];

function opsGithubEnabled(): bool { return opsEnabled() && getenv('MADAR_M7_GITHUB') === '1'; }

function opsDeployTables(PDO $db): void
{
    // built: 1 the package was made, 0 it was not, null nobody knows.
    $db->exec("CREATE TABLE IF NOT EXISTS ops_deploys(key TEXT PRIMARY KEY, source TEXT NOT NULL, component TEXT NOT NULL, channel TEXT NOT NULL DEFAULT '', commit_sha TEXT NOT NULL DEFAULT '', run INTEGER NOT NULL DEFAULT 0, attempt INTEGER NOT NULL DEFAULT 0,
        version TEXT NOT NULL DEFAULT '', build INTEGER, built INTEGER, state TEXT NOT NULL, at INTEGER NOT NULL, seen_at INTEGER NOT NULL, files INTEGER, verified_at INTEGER, differs INTEGER, print TEXT NOT NULL DEFAULT '', actor INTEGER)");
    $db->exec('CREATE INDEX IF NOT EXISTS ops_deploys_component ON ops_deploys(component, source, at)');
    $db->exec('CREATE TABLE IF NOT EXISTS ops_readers(name TEXT PRIMARY KEY, at INTEGER NOT NULL, ok_at INTEGER, code TEXT NOT NULL)');
}

/** Keeps one record. A record that ended is never opened again by an older page that says it still runs. */
function opsDeployKeep(PDO $db, array $r, int $now): void
{
    $q = $db->prepare('SELECT state, at FROM ops_deploys WHERE key = ?');
    $q->execute([$r['key']]);
    $old = $q->fetch(PDO::FETCH_ASSOC);
    if ($old !== false && in_array($old['state'], OPS_DEPLOY_DONE, true) && in_array($r['state'], OPS_DEPLOY_OPEN, true)) return;
    $db->prepare('INSERT INTO ops_deploys(key, source, component, commit_sha, run, attempt, built, state, at, seen_at, files, print) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)
        ON CONFLICT(key) DO UPDATE SET built = excluded.built, state = excluded.state, at = excluded.at, files = COALESCE(excluded.files, files), print = excluded.print')
        ->execute([$r['key'], $r['source'], $r['component'], $r['commit'], $r['run'], $r['attempt'], $r['built'], $r['state'], $r['at'], $now, $r['files'] ?? null, $r['print'] ?? '']);
}

function opsReaderSaid(PDO $db, string $name, string $code, int $now): void
{
    $db->prepare('INSERT INTO ops_readers(name, at, ok_at, code) VALUES(?,?,?,?) ON CONFLICT(name) DO UPDATE SET at = excluded.at, ok_at = COALESCE(excluded.ok_at, ok_at), code = excluded.code')->execute([$name, $now, $code === '' ? $now : null, $code]);
}

function opsReader(PDO $db, string $name): ?array
{
    $q = $db->prepare('SELECT * FROM ops_readers WHERE name = ?');
    $q->execute([$name]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ---- The server's own record ---------------------------------------------------------------------------------------------------------------------------

/**
 * One record: «<run>-<attempt>.json» with commit, times and how it ended, and «<run>-<attempt>.sha256» with the fingerprint of every file it put in place.
 * Only known words and numbers are taken; anything else makes the record unreadable, and it is counted, not shown.
 */
function opsDeployRecord(string $file): ?array
{
    if (preg_match('/^(\d{1,20})-(\d{1,4})\.json$/D', basename($file), $m) !== 1 || is_link($file) || (int) @filesize($file) > 4096) return null;
    $r = json_decode((string) @file_get_contents($file), true);
    if (!is_array($r) || ($r['v'] ?? null) !== 1 || ($r['component'] ?? '') !== 'dashboard' || (int) ($r['run'] ?? 0) !== (int) $m[1] || (int) ($r['attempt'] ?? 0) !== (int) $m[2] || preg_match('/^[0-9a-f]{40}$/D', (string) ($r['commit'] ?? '')) !== 1
        || !is_int($r['started'] ?? null) || !in_array($r['state'] ?? '', ['started', 'deployed', 'rolled_back', 'rollback_incomplete'], true)) return null;
    $ended = $r['ended'] ?? null;
    if ($ended !== null && !is_int($ended)) return null;
    $list = substr($file, 0, -5) . '.sha256';
    return ['print' => is_file($list) && !is_link($list) ? (string) hash_file('sha256', $list) : '', 'key' => "server:dashboard:{$m[1]}:{$m[2]}", 'source' => 'server', 'component' => 'dashboard', 'commit' => $r['commit'], 'run' => (int) $m[1], 'attempt' => (int) $m[2], 'built' => 1, 'state' => $r['state'], 'at' => $ended ?? $r['started'], 'files' => is_int($r['files'] ?? null) ? $r['files'] : null];
}

function opsDeployFolder(): string { return storage() . '/deploys'; }

/** @return array{read: int, unreadable: int} */
function opsDeployRead(PDO $db, int $now): array
{
    opsDeployTables($db);
    $out = ['read' => 0, 'unreadable' => 0];
    foreach (is_dir(opsDeployFolder()) ? (glob(opsDeployFolder() . '/*.json') ?: []) : [] as $file) {
        $r = opsDeployRecord($file);
        if ($r === null || $r['at'] > $now + 300) { $out['unreadable']++; continue; }
        opsDeployKeep($db, $r, $now);
        $out['read']++;
    }
    opsReaderSaid($db, 'server', $out['read'] === 0 ? ($out['unreadable'] > 0 ? 'unreadable' : 'no_record') : '', $now);
    return $out;
}

/** The deployment whose files should be running: the last one that ended well, by the time it ended and not by when its record arrived. */
function opsLiveDeploy(PDO $db, string $component): ?array
{
    $q = $db->prepare("SELECT * FROM ops_deploys WHERE source = 'server' AND component = ? AND state = 'deployed' ORDER BY at DESC, run DESC, attempt DESC LIMIT 1");
    $q->execute([$component]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Compares the files that are running with the fingerprints their deployment left. null when there is nothing to compare with. */
function opsDeployVerify(PDO $db, int $now, ?string $folder = null): ?int
{
    $live = opsLiveDeploy($db, 'dashboard');
    if ($live === null) return null;
    $list = opsDeployFolder() . "/{$live['run']}-{$live['attempt']}.sha256";
    if (!is_file($list) || is_link($list)) return null;
    $differs = 0; $n = 0;
    foreach (preg_split('/\R/', trim((string) file_get_contents($list))) as $line) {
        if (preg_match('/^([0-9a-f]{64}) [ *]([A-Za-z0-9_-]+\.(?:php|css|js)|\.htaccess)$/D', $line, $m) !== 1) return null;
        $n++;
        $file = ($folder ?? __DIR__) . '/' . $m[2];
        if (!is_file($file) || !hash_equals($m[1], (string) hash_file('sha256', $file))) $differs++;
    }
    if ($n === 0) return null;
    $db->prepare('UPDATE ops_deploys SET verified_at = ?, differs = ?, files = ? WHERE key = ?')->execute([$now, $differs, $n, $live['key']]);
    return $differs;
}

// ---- GitHub, when the owner turns it on ----------------------------------------------------------------------------------------------------------------------

/**
 * The last runs of the deployment workflows. Kept: number, attempt, commit, times, and which of the two stages ended well. Never kept: names, messages,
 * branches of other people, logs or addresses. @param callable $fetch as opsFetch()
 */
function opsGithubRead(PDO $db, int $now, callable $fetch, int $jobs = 6): string
{
    opsDeployTables($db);
    $base = 'https://api.github.com/repos/' . OPS_REPOSITORY . '/actions/runs';
    $ask = static function (string $url) use ($fetch): array {
        $r = $fetch($url, ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28']);
        $data = $r[0] === 200 ? json_decode($r[1], true) : null;
        return [match (true) { $r[0] === 200 && is_array($data) => '', $r[0] === 200 => 'unreadable', $r[0] === 401, $r[0] === 404 => 'refused', $r[0] === 403, $r[0] === 429 => str_contains($r[1], 'rate limit') || $r[0] === 429 ? 'limited' : 'refused', $r[0] === 0 => $r[3] === 'timeout' ? 'timeout' : 'no_answer', $r[0] >= 500 => 'server_error', default => 'unexpected' }, $data];
    };
    [$code, $data] = $ask("$base?branch=main&per_page=50&exclude_pull_requests=true");
    if ($code === '' && !is_array($data['workflow_runs'] ?? null)) $code = 'unreadable';
    if ($code !== '') { opsReaderSaid($db, 'github', $code, $now); return $code; }
    foreach ($data['workflow_runs'] as $run) {
        $workflow = OPS_WORKFLOWS[basename((string) strtok((string) ($run['path'] ?? ''), '@'))] ?? null;
        $id = $run['id'] ?? null; $sha = (string) ($run['head_sha'] ?? ''); $at = strtotime((string) ($run['updated_at'] ?? '')); $attempt = (int) ($run['run_attempt'] ?? 1);
        if ($workflow === null || !is_int($id) || $id < 1 || preg_match('/^[0-9a-f]{40}$/D', $sha) !== 1 || $at === false || $at > $now + 300) continue;
        $key = "github:{$workflow[0]}:$id:$attempt";
        $r = ['key' => $key, 'source' => 'github', 'component' => $workflow[0], 'commit' => $sha, 'run' => $id, 'attempt' => $attempt, 'built' => null, 'state' => 'running', 'at' => $at];
        if (($run['status'] ?? '') === 'completed') {
            $end = (string) ($run['conclusion'] ?? '');
            if ($end === 'success') { $r['built'] = 1; $r['state'] = 'run_ok'; }
            elseif ($end === 'cancelled' || $end === 'skipped') $r['state'] = 'cancelled';
            else {
                $q = $db->prepare("SELECT built, state FROM ops_deploys WHERE key = ? AND state IN ('build_failed', 'deploy_failed')");
                $q->execute([$key]);
                // Which stage failed is asked once for each run that failed.
                if ($q->fetch() !== false) continue;
                $r['state'] = 'build_failed';
                if ($workflow[1] !== '' && $jobs-- > 0) {
                    [$why, $detail] = $ask("$base/$id/attempts/$attempt/jobs");
                    $r['built'] = $why === '' ? opsStageBefore($detail, $workflow[1]) : null;
                    if ($r['built'] === 1) $r['state'] = 'deploy_failed';
                } else $r['built'] = $workflow[1] === '' ? 0 : null;
            }
        }
        opsDeployKeep($db, $r, $now);
    }
    opsReaderSaid($db, 'github', '', $now);
    return '';
}

/** 1 when every step before the named one ended well and that one was reached, 0 when an earlier one failed, null when the answer does not say. */
function opsStageBefore(array $detail, string $step): ?int
{
    foreach ($detail['jobs'] ?? [] as $job) foreach ((array) ($job['steps'] ?? []) as $s) {
        if (($s['name'] ?? '') === $step) return in_array($s['conclusion'] ?? '', ['failure', 'cancelled', 'timed_out'], true) ? 1 : (($s['conclusion'] ?? '') === 'skipped' ? 0 : null);
    }
    return ($detail['jobs'] ?? []) === [] ? null : 0;
}

// ---- Google Play, as the owner wrote it down -----------------------------------------------------------------------------------------------------------------------

/** Adds one dated statement. Nothing is edited afterwards: a correction is a new statement. */
function opsPlaySave(PDO $db, array $user, array $input, int $now): void
{
    if (($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException(m2L('حالة Play يسجلها المالك فقط.', 'Only the owner records the state of Play.'));
    opsDeployTables($db);
    $channel = (string) ($input['channel'] ?? ''); $state = (string) ($input['state'] ?? ''); $version = trim((string) ($input['version'] ?? '')); $build = (string) ($input['build'] ?? '');
    if (!in_array($channel, OPS_CHANNELS, true) || !in_array($state, OPS_PLAY_STATES, true)) throw new InvalidArgumentException(m2L('اختر القناة والحالة.', 'Choose the channel and the state.'));
    if (preg_match('/^[1-9]\d{0,9}$/D', $build) !== 1 || (int) $build > 2100000000) throw new InvalidArgumentException(m2L('رقم البناء رقم صحيح، كما في Play.', 'The build number is a whole number, as in Play.'));
    if (preg_match('/^\d{1,4}(\.\d{1,4}){1,3}$/D', $version) !== 1) throw new InvalidArgumentException(m2L('اكتب الإصدار هكذا: 1.2.0', 'Write the version like this: 1.2.0'));
    $day = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string) ($input['at'] ?? ''), new DateTimeZone(PUBLICATION_ZONE));
    if ($day === false || $day->getTimestamp() > $now + 300 || $day->getTimestamp() < 1704067200) throw new InvalidArgumentException(m2L('اكتب وقتًا حدث فعلًا، لا في المستقبل.', 'Give a time that has already happened, not a future one.'));
    $db->prepare("INSERT INTO ops_deploys(key, source, component, channel, version, build, built, state, at, seen_at, actor) VALUES(?, 'owner', 'android', ?, ?, ?, 1, ?, ?, ?, ?)")
        ->execute(['owner:' . bin2hex(random_bytes(8)), $channel, $version, (int) $build, $state, $day->getTimestamp(), $now, (int) $user['id']]);
}

/** The last statement about each channel, and the last build that people in it could get. A build in review does not take the older one away from them. */
function opsPlayChannels(PDO $db): array
{
    opsDeployTables($db);
    $out = [];
    foreach (OPS_CHANNELS as $channel) {
        $get = static function (string $where) use ($db, $channel): ?array { $q = $db->prepare("SELECT * FROM ops_deploys WHERE source = 'owner' AND channel = ? AND $where ORDER BY at DESC, seen_at DESC, rowid DESC LIMIT 1"); $q->execute([$channel]); return $q->fetch(PDO::FETCH_ASSOC) ?: null; };
        $last = $get('1 = 1');
        $available = $get("state = 'available'");
        // A version that was stopped after it was available is not available any more.
        if ($available !== null) {
            $q = $db->prepare("SELECT 1 FROM ops_deploys WHERE source = 'owner' AND channel = ? AND build = ? AND state = 'halted' AND at >= ?");
            $q->execute([$channel, $available['build'], $available['at']]);
            if ($q->fetchColumn() !== false) $available = null;
        }
        $out[$channel] = ['last' => $last, 'available' => $available];
    }
    return $out;
}

// ---- The whole picture -----------------------------------------------------------------------------------------------------------------------------------------------

/**
 * One component: the four facts about its latest run, what is really running, and what does not fit.
 * Each fact is [state: yes|no|wait|unknown, time, commit]. @return array{steps: array, live: ?array, latest: ?array, flags: list<string>}
 */
function opsComponent(PDO $db, string $component, int $now): array
{
    opsDeployTables($db);
    $get = static function (string $where, string $order = 'run DESC, attempt DESC') use ($db, $component): ?array { $q = $db->prepare("SELECT * FROM ops_deploys WHERE component = ? AND $where ORDER BY $order LIMIT 1"); $q->execute([$component]); return $q->fetch(PDO::FETCH_ASSOC) ?: null; };
    $latest = $get("source IN ('server', 'github') AND run > 0");
    $live = opsLiveDeploy($db, $component);
    $steps = array_fill_keys(['built', 'uploaded', 'deployed', 'available'], ['unknown', null]);
    $flags = [];
    if ($latest !== null) {
        $q = $db->prepare('SELECT * FROM ops_deploys WHERE component = ? AND run = ? AND source = ? ORDER BY attempt DESC LIMIT 1');
        $q->execute([$component, $latest['run'], 'github']); $hub = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $q->execute([$component, $latest['run'], 'server']); $server = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        // A run started again: what an earlier attempt left on the server says nothing about the new one.
        if ($hub !== null && $server !== null && (int) $server['attempt'] !== (int) $hub['attempt']) { if ((int) $server['attempt'] > (int) $hub['attempt']) $hub = null; else $server = null; }
        $built = $server !== null ? 1 : ($hub['built'] ?? null);
        $steps['built'] = [$built === null ? (($hub['state'] ?? '') === 'running' ? 'wait' : 'unknown') : ((int) $built === 1 ? 'yes' : 'no'), (int) $latest['at']];
        if ($server !== null) {
            $steps['uploaded'] = ['yes', (int) $server['at']];
            $steps['deployed'] = [match ($server['state']) { 'deployed' => 'yes', 'started' => $now - (int) $server['at'] > 1800 ? 'no' : 'wait', default => 'no' }, (int) $server['at']];
            if ($server['state'] === 'rolled_back') $flags[] = 'rolled_back';
            if ($server['state'] === 'rollback_incomplete') $flags[] = 'rollback_incomplete';
            if ($server['state'] === 'started' && $now - (int) $server['at'] > 1800) $flags[] = 'interrupted';
        } elseif ($hub !== null && in_array($hub['state'], ['deploy_failed', 'build_failed'], true)) {
            $steps['deployed'] = ['no', (int) $hub['at']];
            $flags[] = $hub['state'];
        }
    }
    if ($live !== null) {
        $fresh = $live['verified_at'] !== null && $now - (int) $live['verified_at'] <= 7200;
        $steps['available'] = [!$fresh ? 'unknown' : ((int) $live['differs'] === 0 ? 'yes' : 'no'), $live['verified_at'] === null ? null : (int) $live['verified_at']];
        if ($fresh && (int) $live['differs'] > 0) $flags[] = 'files_differ';
    }
    if ($component === 'dashboard') {
        // The run is green, and the server never wrote that it happened there.
        $green = $get("source = 'github' AND state = 'run_ok'");
        if ($green !== null && ($live === null || (int) $live['run'] < (int) $green['run'])) $flags[] = 'green_but_old';
        $newest = $get("source = 'server' AND state = 'deployed'");
        if ($live !== null && $newest !== null && (int) $newest['run'] > (int) $live['run']) $flags[] = 'older_running';
    }
    return ['steps' => $steps, 'live' => $live, 'latest' => $latest, 'flags' => array_values(array_unique($flags))];
}

function opsDeployHistory(PDO $db, int $limit = 40): array
{
    opsDeployTables($db);
    return $db->query("SELECT * FROM ops_deploys ORDER BY at DESC, run DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
}

/** The worker's turn: read what deployments left, compare what is running once an hour, and ask GitHub every half hour if that is on. */
function opsDeployTick(PDO $db, ?int $now = null, ?callable $fetch = null): void
{
    $now ??= time();
    opsDeployRead($db, $now);
    $live = opsLiveDeploy($db, 'dashboard');
    if ($live !== null && ($live['verified_at'] === null || $now - (int) $live['verified_at'] >= 3300)) opsDeployVerify($db, $now);
    if (!opsGithubEnabled() || ($fetch === null && !opsProduction())) return;
    $last = opsReader($db, 'github');
    // After a refusal or a limit it waits two hours.
    if ($last !== null && $now - (int) $last['at'] < ($last['code'] === '' ? 1740 : 7200)) return;
    opsGithubRead($db, $now, $fetch ?? 'opsFetch');
}
