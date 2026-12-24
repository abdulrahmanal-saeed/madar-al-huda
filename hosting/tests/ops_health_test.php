<?php
declare(strict_types=1);
require __DIR__ . '/media_support.php';

/* M7-01 (REQ-069): each part has its own reading, and a missing, old or future one is never called healthy. Every outside answer is made up here. */
putenv('MADAR_M7=1');
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
foreach (['MADAR_QURAN_HEALTH_URL=https://quran.example.org/functions', 'MADAR_QURAN_HEALTH_KEY=SECRET-QURAN-KEY', 'MADAR_SUPABASE_HEALTH_URL', 'MADAR_SUPABASE_HEALTH_KEY', 'MADAR_HOSTING_QUOTA_BYTES'] as $e) putenv($e);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../public-web', FilesystemIterator::SKIP_DOTS)) as $f) mput("$mediaTmp/site/public-web/" . substr(str_replace('\\', '/', $f->getPathname()), strlen(str_replace('\\', '/', __DIR__ . '/../public-web')) + 1), (string) file_get_contents($f->getPathname()));
foreach (['cloud-admin', 'media-admin', 'academy-errors', 'academy-media', 'academy-media-variants', 'library-sync', 'quran-resources', 'publication-admin', 'news-campaigns', 'ops-health-view', 'ops-worker'] as $f) require_once "$mediaTmp/site/admin/$f.php";
$db = mproject(['schemaVersion' => 1, 'version' => 1, 'library' => ['articles' => []], 'appearance' => ['sections' => defaultSections()]]);
publicationTables($db); notifyTables($db); cloudEnsureTables($db);
$t0 = 1782864000;   // 2026-07-01 00:00 UTC
$published = $db->query('SELECT published FROM library')->fetchColumn();
if (!is_string($published)) { $published = $db->query('SELECT draft FROM library')->fetchColumn(); $db->prepare('UPDATE library SET published = ?')->execute([$published]); }
$manifest = libraryV2Json(libraryV2Manifest(libraryPublicPayload($db, json_decode($published, true, 64, JSON_THROW_ON_ERROR))));

/** The outside world: every address answers well unless $break says otherwise. */
$break = []; $asked = [];
$fetch = static function (string $url, array $headers = []) use (&$break, &$asked, $manifest): array {
    $asked[] = $url;
    foreach ($break as $part => $answer) if (str_contains($url, $part)) return $answer instanceof Closure ? $answer() : $answer;
    if (str_starts_with($url, 'https://firestore.googleapis.com/')) return [403, '{"error":{"code":403,"status":"PERMISSION_DENIED"}}', 120, ''];
    return [200, str_contains($url, 'library-manifest') ? $manifest : '<title>مدار الهدى</title>', 120, ''];
};
$probe = static fn (string $url): int => 200;
$state = static fn (string $source, int $now): string => opsCard($db, $source, $now)['state'];
$tick = static fn (int $now, bool $all = false): array => opsHealthTick($db, $now, $fetch, $probe, $all);

// ---- Before anything was measured
foreach (array_keys(OPS_SOURCES) as $s) mcheck($state($s, $t0) === 'unknown', "$s is not known before its first reading");
mcheck(opsOverall(opsCards($db, $t0)) === 'unknown', 'and the whole is not called healthy');
mcheck(array_keys(OPS_SOURCES) === array_keys(OPS_SOURCE_NAMES) && count(OPS_SOURCES) === 14, 'fourteen parts, each with its words');

// ---- A site that works beside a mushaf download that does not
$break = ['mushaf' => [503, '', 90, '']];
$run = $tick($t0);
mcheck($run['broken'] === [] && count($run['taken']) === 13, 'every part is read: ' . json_encode($run));
mcheck($state('site', $t0) === 'healthy' && $state('quran', $t0) === 'healthy' && $state('mushaf', $t0) === 'down', 'the mushaf alone is down: ' . json_encode(opsCard($db, 'mushaf', $t0)));
mcheck(opsCard($db, 'mushaf', $t0)['code'] === 'server_error' && opsCard($db, 'mushaf', $t0)['ms'] === 90 && opsCard($db, 'quran', $t0)['ms'] === 120, 'each with its own reason and time');
mcheck(opsOverall(opsCards($db, $t0)) === 'down' && array_key_first(opsCards($db, $t0)) === 'mushaf', 'and it comes first');
$break = [];

// ---- What each answer means
putenv('MADAR_QURAN_HEALTH_KEY'); $db->exec('DELETE FROM ' . 'quran_service_status');
opsMeasureQuran($db, $t0, $fetch);
$c = opsRead($db, 'quran', $t0, $fetch);
mcheck($c['state'] === 'unknown' && $c['code'] === 'partly_measured' && $c['facts']['measured'] === 2 && opsRead($db, 'mushaf', $t0, $fetch)['code'] === 'not_connected', 'two good parts of four are not a healthy service: ' . json_encode($c));
putenv('MADAR_QURAN_HEALTH_KEY=SECRET-QURAN-KEY');
mcheck([opsAge(59), opsAge(60), opsAge(130), opsAge(300), opsAge(900)] === ['الآن', 'قبل دقيقة', 'قبل دقيقتين', 'قبل 5 دقائق', 'قبل 15 دقيقة'], 'ages read well');
$one = static function (string $source, array $answer) use ($db, $t0, &$break, $fetch): array { $break = ['quran.abdulrahmanalsaeed.com' => $answer]; $r = opsRead($db, $source, $t0, $fetch); $break = []; return [$r['state'], $r['code'], $r['ms']]; };
mcheck($one('site', [0, '', 8000, 'timeout']) === ['down', 'timeout', null], 'a wait that ended has no answer time');
mcheck($one('site', [0, '', 3, 'no_name']) === ['down', 'no_name', null] && $one('site', [500, 'x', 9, '']) === ['down', 'server_error', 9], 'no name, and an inner error');
mcheck($one('site', [200, 'parked domain', 9, '']) === ['degraded', 'wrong_page', 9], 'a 200 that is not our page is not a working site');
mcheck($one('site', [200, 'مدار الهدى', OPS_SLOW_MS + 1, '']) === ['degraded', 'slow', OPS_SLOW_MS + 1] && $one('site', [200, 'مدار الهدى', 0, '']) === ['healthy', '', 0], 'slow is not down; zero milliseconds is a real zero');
mcheck($one('site', [403, '', 9, ''])[1] === 'refused' && $one('site', [429, '', 9, ''])[1] === 'limited' && $one('site', [302, '', 9, ''])[1] === 'unexpected', 'refused, limited, unexpected');
mcheck($one('sync', [200, '<html>', 9, '']) === ['down', 'unreadable', 9] && $one('sync', [200, '{"schema":2}', 9, '']) === ['degraded', 'mismatch', 9], 'a list phones cannot read, and one that is not the published one');
mcheck($one('sync', [200, $manifest, 9, ''])[0] === 'healthy', 'and the right one');
$acc = static function (array $answer) use ($db, $t0, &$break, $fetch): array { $break = ['firestore.googleapis.com' => $answer]; $r = opsRead($db, 'accounts', $t0, $fetch); $break = []; return [$r['state'], $r['code']]; };
$no = '{"error":{"code":403,"status":"PERMISSION_DENIED"}}'; $asked = [];
mcheck($acc([403, $no, 9, '']) === ['healthy', ''] && $asked === [OPS_ACCOUNTS_URL] && !str_contains(OPS_ACCOUNTS_URL, 'key='), 'the accounts store refuses a stranger: healthy, asked once and without a key');
mcheck($acc([200, '{"name":"projects/x/users/a","fields":{}}', 9, '']) === ['down', 'strangers'] && $acc([404, '{"error":{"message":"Document \\"users/a\\" not found."}}', 9, '']) === ['down', 'strangers'], 'a store that answers strangers is an alarm, even about what is not there');
mcheck($acc([200, '<html>', 9, '']) === ['degraded', 'unexpected'] && $acc([404, 'no database', 9, ''])[0] === 'degraded' && $acc([403, 'proxy', 9, '']) === ['degraded', 'refused'] && $acc([403, $no, OPS_SLOW_MS + 1, ''])[1] === 'slow' && $acc([503, '', 9, '']) === ['down', 'server_error'] && $acc([0, '', 8000, 'timeout']) === ['down', 'timeout'], 'any other answer is not health');
mcheck(opsRead($db, 'supabase', $t0, $fetch)['code'] === 'not_connected', 'a source without its settings is unknown, not healthy');
putenv('MADAR_SUPABASE_HEALTH_URL=https://abcd.supabase.co/auth/v1/health'); putenv('MADAR_SUPABASE_HEALTH_KEY=SECRET-SUPABASE');
mcheck(opsRead($db, 'supabase', $t0, $fetch)['state'] === 'healthy', 'connected and answering');
putenv('MADAR_SUPABASE_HEALTH_URL=https://evil.example/auth/v1/health'); $asked = [];
mcheck(opsRead($db, 'supabase', $t0, $fetch)['code'] === 'not_connected' && $asked === [], 'the key goes to no other host');
foreach (OPS_OUTSIDE as $s) mcheck(opsRead($db, $s, $t0)['code'] === 'not_production', "$s: a local copy asks nobody");

// ---- One part that throws stops nobody
$break = ['library-manifest' => static fn (): array => throw new RuntimeException('SECRET-PATH C:/private/x.php person@example.com')];
$was = ini_set('error_log', "$mediaTmp/php-errors.log");
$run = $tick($t0 + 4000, true);
mcheck($run['broken'] === ['sync'] && count($run['taken']) === 12 && $state('sync', $t0 + 4000) === 'unknown' && $state('site', $t0 + 4000) === 'healthy', 'one failure, twelve readings');
mcheck(!str_contains((string) @file_get_contents("$mediaTmp/php-errors.log"), 'SECRET-PATH'), 'the log names the place, not the text');
ini_set('error_log', (string) $was);
$break = [];
mcheck(!preg_match('/SECRET|example\.com|@/', json_encode($db->query('SELECT * FROM ops_samples')->fetchAll())), 'nothing secret is ever kept');

// ---- Due, old, future
$tick($t0 + 10000, true);
$asked = []; $run = $tick($t0 + 10060);
mcheck($run['taken'] === [] && $asked === [], 'nothing is asked again a minute later');
$run = $tick($t0 + 10600);
mcheck(in_array('site', $run['taken'], true) && !in_array('storage', $run['taken'], true), 'each part at its own pace: ' . json_encode($run));
$late = $t0 + 10600 + OPS_SOURCES['site']['fresh'] + 1;
$c = opsCard($db, 'site', $late);
mcheck($c['state'] === 'stale' && $c['was'] === 'healthy' && $state('site', $late - 1) === 'healthy', 'an old healthy reading is old, not healthy');
mcheck(opsCard($db, 'site', $t0)['code'] === 'clock' && $state('site', $t0) === 'unknown', 'a reading from the future says nothing');
opsKeep($db, 'site', opsReading('down', 'timeout', null, [], $t0 + 5000), $t0 + 10700);
mcheck($state('site', $t0 + 10700) === 'healthy', 'an answer that comes back late does not replace a newer one');
$zone = date_default_timezone_get();
foreach (['UTC', 'Asia/Dubai', 'America/New_York'] as $z) { date_default_timezone_set($z); mcheck(opsCard($db, 'site', $t0 + 10700)['state'] === 'healthy' && str_contains(opsWhen($t0, $t0), '2026-07-01 03:00'), "the time zone of the server changes nothing ($z)"); }
date_default_timezone_set($zone);

// ---- A row lives while the state is the same; a change is never lost
$rows = static fn (string $s): array => $db->query("SELECT state, n FROM ops_samples WHERE source = '$s' ORDER BY id")->fetchAll();
$db->exec('DELETE FROM ops_samples');
foreach ([['healthy', ''], ['healthy', ''], ['down', 'timeout'], ['healthy', '']] as $i => [$s, $why]) opsKeep($db, 'site', opsReading($s, $why, 10, ['status' => 200]), $t0 + $i * 600);
mcheck(array_map('array_values', $rows('site')) == [['healthy', 2], ['down', 1], ['healthy', 1]], 'three periods: ' . json_encode($rows('site')));
opsForget($db, $t0 + OPS_KEEP_DAYS * 86400 * 2);
mcheck(count($rows('site')) === 1, 'old readings go, and the last stays');
foreach ([[['x', '']], [['healthy', 'Raw Text!']]] as [[$s, $why]]) mrefuse(static fn () => opsKeep($db, 'site', opsReading($s, $why), $t0));
mrefuse(static fn () => opsKeep($db, 'site', opsReading('healthy', '', 1, ['email' => 1]), $t0), 'fact');
mcheck(opsFactText('failed', 0, $t0) === '0' && opsFactText('failed', null, $t0) === 'غير معروف' && opsFactText('writable', 0, $t0) === 'لا', 'zero, unknown and no are three things');

// ---- The worker's heartbeat, and stuck work
$jobs = static fn (int $now): array => opsCard($db, 'jobs', $now);
mcheck($jobs($t0)['code'] === 'worker_never', 'a worker that never came');
opsBeatStart($db, 'publication', $t0);
mcheck($jobs($t0 + 60)['code'] === 'worker_running' && $jobs($t0 + OPS_WORKER_LATE + 1)['code'] === 'worker_died', 'a first run that goes on, then one that died');
opsBeatEnd($db, 'publication', true, '', $t0 + 20);
$c = $jobs($t0 + 300);
mcheck($c['state'] === 'healthy' && $c['facts']['waiting'] === 0 && $c['facts']['stuck'] === 0, 'an empty queue with a live worker is a real zero: ' . json_encode($c));
mcheck($jobs($t0 + 20 + OPS_WORKER_LATE + 1)['code'] === 'worker_stopped' && $jobs($t0 + 20 + OPS_WORKER_LATE)['state'] === 'healthy', 'it stopped');
opsBeatStart($db, 'publication', $t0 + 300); opsBeatEnd($db, 'publication', false, '', $t0 + 310);
mcheck($jobs($t0 + 320)['code'] === 'worker_failed' && opsBeat($db, 'publication')['failures'] === 1 && opsBeat($db, 'publication')['runs'] === 2, 'it runs and fails');
opsBeatStart($db, 'publication', $t0 + 600); opsBeatEnd($db, 'publication', true, '', $t0 + 610);
mcheck(opsBeat($db, 'publication')['failures'] === 0, 'a good run clears the count');
$n = $t0 + 700;
$db->exec("INSERT INTO notify_runs(series, due_at, status, updated_at, lease_owner, lease_until) VALUES('s', $t0, 'sending', " . ($n - 1000) . ", 'w', " . ($n - 950) . ')');
mcheck($jobs($n)['code'] === 'stuck' && $jobs($n)['facts']['stuck'] === 1, 'a message held too long: ' . json_encode($jobs($n)));
$db->exec("UPDATE notify_runs SET status = 'scheduled', lease_owner = '', due_at = " . ($n - 2000));
mcheck($jobs($n)['code'] === 'overdue', 'work past its time');
$db->exec("UPDATE notify_runs SET status = 'failed', updated_at = $n");
mcheck($jobs($n)['code'] === 'failed_jobs' && opsCard($db, 'jobs', $n)['facts']['failed'] === 1, 'work that failed this week');
$db->exec("UPDATE notify_runs SET updated_at = " . ($n - 700000));
mcheck($jobs($n)['state'] === 'healthy', 'an old failure is history');

// ---- Copies, room, files and links
$b = static fn (int $now): array => opsRead($db, 'backups', $now);
mcheck($b($t0)['code'] === 'not_connected', 'no cloud account and no copy');
$copy = static fn (string $id, string $s, int $at) => $db->exec("INSERT INTO cloud_manifests(id, kind, status, created_at, verified_at" . opsMore($db)[0] . ") VALUES('$id', 'backup_db', '$s', $at, " . ($s === 'verified' ? $at : 0) . opsMore($db)[1] . ')');
/** Columns of the manifest table that must be given, whatever they hold. */
function opsMore(PDO $db): array {
    $names = $values = '';
    foreach ($db->query('PRAGMA table_info(cloud_manifests)')->fetchAll() as $c) if ((int) $c['notnull'] === 1 && $c['dflt_value'] === null && !in_array($c['name'], ['id', 'kind', 'status', 'created_at', 'verified_at'], true)) { $names .= ', ' . $c['name']; $values .= ", '1'"; }
    return [$names, $values];
}
$copy('m1', 'verified', $t0);
mcheck($b($t0 + 3600)['code'] === 'disconnected' && $b($t0 + 90000)['code'] === 'backup_old' && $b($t0 + 90000)['state'] === 'degraded' && $b($t0 + 260000)['state'] === 'down', 'a copy grows old');
$copy('m2', 'discovered', $t0);
mcheck($b($t0 + 30000)['code'] === 'backup_blocked' && $b($t0 + 30000)['facts']['unfinished'] === 1, 'one unfinished copy holds up the next ones');
$room = 50 * 1073741824;
mcheck(opsCheckStorage($db, $t0, 1073741824)['code'] === 'filling' && opsCheckStorage($db, $t0, 1048576)['code'] === 'full', 'a server that runs out of disk');
mcheck(opsCheckStorage($db, $t0, $room)['code'] === 'limit_unknown' && opsCheckStorage($db, $t0, $room)['facts']['limit'] === null, 'the server’s free room is not the account’s');
$used = opsRead($db, 'storage', $t0)['facts']['used'];
file_put_contents(storage() . '/linked-a.bin', str_repeat('x', 50000)); link(storage() . '/linked-a.bin', storage() . '/linked-b.bin');
$with = opsRead($db, 'storage', $t0)['facts']['used'];
mcheck($with - $used >= 50000 && $with - $used < 60000, 'a file with two names is counted once: ' . ($with - $used));
unlink(storage() . '/linked-a.bin'); unlink(storage() . '/linked-b.bin');
foreach ([[$used * 10, 'healthy'], [(int) ($used * 1.1), 'degraded'], [$used, 'down']] as [$limit, $want]) { putenv("MADAR_HOSTING_QUOTA_BYTES=$limit"); $r = opsCheckStorage($db, $t0, $room); mcheck($r['state'] === $want, "a limit of $limit: " . json_encode($r)); }
$real = time();
$r = opsRead($db, 'files', $real);
mcheck($r['code'] === 'scan_partial' && $r['state'] === 'unknown', 'a scan that could not reach one store does not say «healthy»');
mkdir("$mediaTmp/site/Prophet Stories", 0700, true); mediaScanRun($db, 'worker');
$r = opsRead($db, 'files', $real);
mcheck($r['state'] === 'healthy' && $r['facts']['missing'] === 0, 'files are scanned, and none is missing: ' . json_encode($r));
$db->exec("INSERT INTO media_assets(id, store, asset_key, kind, created_at, updated_at) VALUES('x1', 'site', 'x', 'image', 1, 1), ('x2', 'external', 'https://pictures.example.org/a.jpg', 'image', 1, 1)");
$db->exec("INSERT INTO media_versions(asset_id, version, role, location, state, first_seen, last_scan) VALUES('x1', 1, 'main', 'x', 'missing', 1, 1)");
mcheck(opsCheckFiles($db, $real, 0)['code'] === 'files_missing' && opsCheckFiles($db, $real + 3 * 86400, 0)['code'] === 'scan_old', 'a lost file, and a scan too old to say so');
mcheck(opsCheckLinks($db, $real, null)['code'] === 'links_unchecked', 'a link nobody tried is not a good link');
mcheck(opsCheckLinks($db, $real, $probe)['state'] === 'healthy' && opsCheckLinks($db, $real + 7200, static fn (): int => 503)['facts']['unsure'] === 1, 'tried; a site that refuses is not broken');
mcheck(opsCheckLinks($db, $real + 14400, static fn (): int => 404)['code'] === 'links_broken', 'a clear «not there» is');

// ---- The page itself
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$draw = static function (array $get, int $now) use ($db, $owner): string { $_GET = $get; $_SESSION['csrf'] = 'x'; ob_start(); opsHealthView($db, $owner, $now); return (string) ob_get_clean(); };
$tick($real, true);
$page = $draw([], $real);
mcheck(substr_count($page, '<li class="ops-card') === 14 && !str_contains($page, 'style=') && !str_contains($page, 'SECRET'), 'fourteen cards, no inline style, no secret');
foreach (array_keys(OPS_SOURCES) as $s) { $part = $draw(['part' => $s], $real); mcheck(str_contains($part, 'الدليل') && !str_contains($part, 'السبب غير مسجل') && !str_contains($part, 'SECRET'), "the page of $s"); }
mcheck(str_contains($draw(['part' => '../x'], $real), 'ops-cards'), 'an unknown part shows all of them');
foreach (glob("$mediaTmp/site/admin/ops-health.php") as $f) { preg_match_all("/'(?:healthy|degraded|down|unknown)', '([a-z_]+)'(?!\s*=>)/", (string) file_get_contents($f), $m); foreach (array_diff($m[1], array_keys(OPS_STATE_NAMES)) as $code) mcheck(isset(OPS_REASONS[$code]), "the reason $code has words"); }
mrefuse(static fn () => opsHealthAction($db, ['role' => 'editor'] + $owner, 'ops_check'), 'للمالك');
putenv('MADAR_M7');
mrefuse(static fn () => opsHealthAction($db, $owner, 'ops_check'), 'غير مفعّلة');
$before = opsBeat($db, 'publication');
opsWorkerStart($db, 'publication'); opsWorkerEnd($db, 'publication', false); opsWorkerChecks($db);
mcheck(opsBeat($db, 'publication') === $before && opsPagesOff(), 'off: the worker writes nothing');
function opsPagesOff(): bool { return !opsEnabled(); }
echo "PASS ops health\n";
