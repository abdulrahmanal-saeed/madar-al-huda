<?php
declare(strict_types=1);
require __DIR__ . '/media_support.php';

/* M7-04: one problem is one line with a count; reading is not solving; what comes back opens again; and nobody sees a place they may not open. */
putenv('MADAR_M7=1');
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../public-web', FilesystemIterator::SKIP_DOTS)) as $f) mput("$mediaTmp/site/public-web/" . substr(str_replace('\\', '/', $f->getPathname()), strlen(str_replace('\\', '/', __DIR__ . '/../public-web')) + 1), (string) file_get_contents($f->getPathname()));
foreach (['cloud-admin', 'academy-backup', 'publication-admin', 'news-campaigns', 'support', 'agent', 'media-workspace', 'releases', 'ops-inbox-view'] as $f) require_once "$mediaTmp/site/admin/$f.php";
$db = mproject(['schemaVersion' => 1, 'version' => 1, 'library' => ['articles' => []], 'appearance' => ['sections' => defaultSections()]]);
cloudEnsureTables($db); publicationTables($db); opsInboxTables($db); opsTables($db);
$t = 1798000000;
$db->exec('CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY, username TEXT NOT NULL UNIQUE, password TEXT NOT NULL, role TEXT NOT NULL, disabled INTEGER NOT NULL DEFAULT 0, totp_secret TEXT)');
foreach ([[1, 'owner', 'owner'], [2, 'reviewer', 'reviewer'], [3, 'editor', 'editor'], [4, 'gone', 'owner']] as [$id, $name, $role]) $db->prepare('INSERT INTO users(id, username, password, role, disabled) VALUES(?,?,?,?,?)')->execute([$id, $name, 'x', $role, $id === 4 ? 1 : 0]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner']; $reviewer = ['id' => 2, 'role' => 'reviewer', 'username' => 'reviewer']; $editor = ['id' => 3, 'role' => 'editor', 'username' => 'editor'];
$look = static function (int $now, array $found, string $source = 'cloud') use ($db): array { return opsInboxCollect($db, $now, true, [$source => [static fn (): array => $found, false]]); };
$event = static function (string $key) use ($db): ?array { $q = $db->prepare('SELECT * FROM ops_events WHERE key = ?'); $q->execute([$key]); $r = $q->fetch(PDO::FETCH_ASSOC); return $r === false ? null : opsEventRow($r); };
$did = static fn (int $id): array => $db->query("SELECT did FROM ops_event_log WHERE event = $id ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$view = static function (array $user, int $now, array $get = []) use ($db): string { $_GET = $get; ob_start(); opsInboxView($db, $user, $now); return (string) ob_get_clean(); };
$quiet = static function (int $now) use ($db): void { opsReaderSaid($db, 'inbox', '', $now); };
$job = static fn (array $marks, string $severity = 'attention'): array => opsFound('cloud_job:backup_db', $severity, $marks, '', 'backup_db');

// ---- A job that fails again and again is one event with a count
$look($t, [$job(['a'])]);
mcheck(opsUnread($db, $owner) === 1 && $event('cloud_job:backup_db')['n'] === 1, 'one event');
$id = $event('cloud_job:backup_db')['id'];
opsEventsRead($db, $owner, [$id], $t + 10, $t + 10);
mcheck(opsUnread($db, $owner) === 0 && $event('cloud_job:backup_db')['state'] === 'open', 'reading is not solving');
for ($i = 1; $i <= 30; $i++) $look($t + $i * 300, [$job(array_map(static fn (int $n): string => "a$n", range(1, $i))  + [100 => 'a'])]);
$e = $event('cloud_job:backup_db');
mcheck($e['n'] === 31 && opsUnread($db, $owner) === 0 && (int) $db->query('SELECT COUNT(*) FROM ops_events')->fetchColumn() === 1 && $did($id) === ['opened'], '31 failures, one line, one ring: ' . json_encode($e));
$look($t + 9001, [$job(['a30'])]); mcheck($event('cloud_job:backup_db')['n'] === 31, 'the same failure is not counted twice');

// ---- Taken, then closed; a newer failure must be looked at first
opsEventAck($db, $owner, $id, $t + 9100);
mcheck($event('cloud_job:backup_db')['state'] === 'acked' && $event('cloud_job:backup_db')['owner'] === 1, 'taken by the one who took it');
mrefuse(static fn () => opsEventAck($db, $owner, $id, $t + 9101), 'ليس جديدًا');
$look($t + 9200, [$job(['a30', 'b'])]);
mcheck($event('cloud_job:backup_db')['state'] === 'acked', 'one more leaves it taken');
mrefuse(static fn () => opsEventResolve($db, $owner, $id, 31, '', $t + 9300), 'تكرر العطل');
opsEventResolve($db, $owner, $id, 32, "ربط الحساب\nمن جديد", $t + 9300);
mcheck($event('cloud_job:backup_db')['state'] === 'resolved' && $event('cloud_job:backup_db')['cause'] === 1, 'closed, and its cause is still known to be there');
mcheck(str_contains($view($owner, $t + 9300, ['event' => (string) $id]), 'أُغلق والسبب ما زال موجودًا'), 'and the page says so');
$look($t + 9400, [$job(['b'])]); $look($t + 9400 + 5 * 86400, [$job(['b'])]);
mcheck($event('cloud_job:backup_db')['state'] === 'resolved', 'something that happened once does not come back by itself');
$look($t + 600000, [$job(['b', 'c'])]);
$e = $event('cloud_job:backup_db');
mcheck($e['state'] === 'open' && $e['episodes'] === 2 && $e['n'] === 33 && opsUnread($db, $owner) === 1 && $did($id) === ['opened', 'acked', 'resolved', 'again'], 'a new failure opens it again and rings: ' . json_encode([$e, $did($id)]));
$look($t + 600300, []);
mcheck($event('cloud_job:backup_db')['state'] === 'resolved' && $event('cloud_job:backup_db')['resolved_by'] === 0 && opsUnread($db, $owner) === 0, 'when its cause is gone it closes by itself');

// ---- A state that lasts: closed by hand, still there after a day
$h = static fn (string $since, string $s = 'attention', string $code = 'slow'): array => opsFound('health:site', $s, [$since], 'site', $code, 'site');
$u = $t + 700000;
$look($u, [$h('1')], 'health'); $id = $event('health:site')['id'];
opsEventResolve($db, $owner, $id, 1, '', $u + 60);
$look($u + 3600, [$h('1')], 'health'); mcheck($event('health:site')['state'] === 'resolved', 'not within the day');
$look($u + 60 + 86400, [$h('1')], 'health'); $e = $event('health:site');
mcheck($e['state'] === 'open' && $e['n'] === 1 && in_array('still', $did($id), true) && opsUnread($db, $owner) === 1, 'still there a day later');
// Worse rings even when it was read; the same or better does not.
opsEventAck($db, $owner, $id, $u + 87900); $look($u + 88000, [$h('1', 'urgent', 'server_error')], 'health');
mcheck($event('health:site')['state'] === 'open' && opsUnread($db, $owner) === 1 && $event('health:site')['owner'] === 1, 'worse');
opsEventsRead($db, $owner, [$id], $u + 88100, $u + 88100); $look($u + 88200, [$h('1')], 'health');
mcheck(opsUnread($db, $owner) === 0 && $event('health:site')['severity'] === 'attention', 'better is quiet');
// Coming and going: one line that does not ring each time.
$look($u + 90400, [], 'health'); $look($u + 90700, [$h('2')], 'health');
mcheck($event('health:site')['state'] === 'open' && $event('health:site')['n'] === 2 && opsUnread($db, $owner) === 1, 'back after it had rung long ago');
opsEventsRead($db, $owner, [$id], $u + 90750, $u + 90750); $look($u + 90800, [], 'health'); $look($u + 91000, [$h('3')], 'health');
mcheck($event('health:site')['n'] === 3 && opsUnread($db, $owner) === 0, 'and again within minutes: counted, not rung');
// Opened by a person: it stays even though the cause is gone.
$look($u + 91100, [], 'health'); opsEventReopen($db, $owner, $id, $u + 91200); $look($u + 91300, [], 'health');
mcheck($event('health:site')['state'] === 'open' && $event('health:site')['cause'] === 0, 'a person opened it');
mrefuse(static fn () => opsEventReopen($db, $owner, $id, $u + 91400), 'مفتوح بالفعل');

// ---- A place that cannot be read closes nothing, and does not stop the others
$look($u + 91500, [$h('4')], 'health');
$r = opsInboxCollect($db, $u + 91600, true, ['health' => [static function (): array { throw new RuntimeException('SECRET person@example.com'); }, false], 'upload' => [static fn (): array => [opsFound('upload:x', 'attention', ['x'], 'صورة.png', '', 'upload:x')], false]]);
mcheck($r['unread'] === ['health'] && $event('health:site')['cause'] === 1 && $event('health:site')['state'] === 'open' && $event('upload:x') !== null, 'unreadable is not healthy');
$look($u + 91700, [['key' => 'health:site', 'unsure' => true]], 'health'); mcheck($event('health:site')['state'] === 'open', 'an old reading does not prove it is over');

// ---- What each person sees, asked every time
$look($u + 91800, [opsFound('review_fiqh', 'info', ['i1', 'i2'], '2')], 'review_fiqh');
mcheck(opsUnread($db, $reviewer) === 1 && array_column(opsEvents($db, $reviewer, opsFilterClean(['state' => 'all']), $u + 92000), 'kind') === ['review_fiqh'], 'a reviewer sees what a reviewer may open');
$hid = $event('health:site')['id']; $fid = $event('review_fiqh')['id'];
mcheck(opsEvent($db, $reviewer, $hid) === null && opsEventsRead($db, $reviewer, [$hid, $fid], $u + 92000, $u + 92000) === 1, 'and reads only that');
foreach ([static fn () => opsEventAck($db, $reviewer, $hid, $u), static fn () => opsEventResolve($db, $reviewer, $hid, 4, '', $u), static fn () => opsEventReopen($db, $reviewer, $hid, $u), static fn () => opsEventAssign($db, $reviewer, $hid, 2, $u), static fn () => opsEventAck($db, $reviewer, 999999, $u)] as $f) mrefuse($f, 'ليس من صلاحيتك');
mcheck(!str_contains($page = $view($reviewer, $u + 92000, ['event' => (string) $hid]), 'الموقع') && str_contains($page, 'غير موجود أو ليس من صلاحيتك'), 'the page of a hidden event says nothing about it');
$page = $view($reviewer, $u + 92000, ['state' => 'all']);
mcheck(substr_count($page, '<li class="ops-event') === 1 && !str_contains($page, 'value="health"') && !str_contains($page, 'value="ops_inbox_look"'), 'nor do the filters');
// A filter that was saved by an owner who became a reviewer.
opsFilterSave($db, $owner, 'أعطال', ['kind' => 'health', 'state' => 'all', 'evil' => '1 OR 1'], $u);
$was = ['role' => 'reviewer'] + $owner;
mcheck(opsFilters($db, $was)['أعطال']['kind'] === 'health' && !isset(opsFilters($db, $was)['أعطال']['evil']) && opsEvents($db, $was, opsFilters($db, $was)['أعطال'], $u + 92000) === [] && count(opsEvents($db, $owner, opsFilters($db, $owner)['أعطال'], $u + 92000)) === 1, 'a saved filter gives no permission');
mcheck(opsFilters($db, $reviewer) === [], 'filters are each person’s own');
mrefuse(static fn () => opsFilterDelete($db, $reviewer, 'أعطال'), 'غير موجود'); mrefuse(static fn () => opsFilterSave($db, $owner, ' ', [], $u), 'اسمًا');

// ---- Giving it to somebody
mcheck(opsEventPeople($db, 'ops_health') === [1 => 'owner'] && opsEventPeople($db, 'fiqh_editor') === [1 => 'owner', 2 => 'reviewer', 3 => 'editor'], 'only active people who may open the place');
mrefuse(static fn () => opsEventAssign($db, $owner, $hid, 2, $u), 'لا يستطيع فتح'); mrefuse(static fn () => opsEventAssign($db, $owner, $hid, 4, $u), 'لا يستطيع فتح'); mrefuse(static fn () => opsEventAssign($db, $reviewer, $fid, 3, $u), 'للمالك');
mcheck(str_contains($view($owner, $u + 92000, ['event' => (string) $hid]), 'أنت الوحيد'), 'with one owner the page says so');
mrefuse(static fn () => opsEventResolve($db, $reviewer, $fid, 2, '', $u), 'المالك أو من');
opsEventAssign($db, $owner, $fid, 2, $u + 92100); opsEventResolve($db, $reviewer, $fid, 2, 'راجعتها', $u + 92200);
mcheck($event('review_fiqh')['resolved_by'] === 2 && str_contains($p = $view($owner, $u + 92300, ['event' => (string) $fid]), 'راجعتها') && str_contains($p, 'أسنده'), 'the one it was given to closes it, and the history names both');

// ---- Filters
$look($u + 93000, [opsFound('publication:article:x', 'urgent', ['j1'], 'مقال <b>رمضان</b>', 'missed', 'job:article:x'), opsFound('published:j9', 'info', ['j9'], 'مقال الهجرة')], 'publication');
$keys = static fn (array $f, int $now) => array_column(opsEvents($db, $owner, opsFilterClean($f), $now, static fn (array $e): string => implode(' ', opsEventText($e))), 'key');
mcheck($keys(['severity' => 'urgent'], $u + 93100) === ['publication:article:x'] && $keys(['q' => 'رمضان'], $u + 93100) === ['publication:article:x'] && $keys(['state' => 'notice'], $u + 93100) === ['published:j9'] && $keys(['state' => 'mine'], $u + 93100) !== [], 'severity, words, news, mine');
mcheck($keys(['days' => '1', 'state' => 'all'], $u + 93000 + 2 * 86400) === [] && $keys(['state' => 'nonsense', 'severity' => "' OR 1"], $u + 93100) === $keys([], $u + 93100), 'time, and values that are not known');
mcheck($keys([], $u + 93100)[0] === 'publication:article:x', 'urgent first');
$page = $view($owner, $u + 93100, ['state' => 'all']);
mcheck(!str_contains($page, '<b>رمضان') && str_contains($page, 'فات موعده'), 'a name is written as text');
// The link of something that was deleted.
$db->prepare("UPDATE ops_events SET target = 'job:article:gone' WHERE key = 'publication:article:x'")->execute();
mcheck(opsEventTarget($db, $event('publication:article:x')) === [opsLink('publication'), false] && str_contains($view($owner, $u + 93100, ['event' => (string) $event('publication:article:x')['id']]), 'لم يعد موجودًا'), 'a withdrawn thing leads to its section');
// Rang after the page was made: it stays unread.
$pid = $event('publication:article:x')['id']; opsEventsRead($db, $owner, [$pid], $u + 92999, $u + 93500);
mcheck(in_array('publication:article:x', $keys(['state' => 'unread'], $u + 93600), true), 'what rang since the page was made stays unread');

// ---- The real places, on a made-up project
$db->exec('DELETE FROM ops_events'); $db->exec('DELETE FROM ops_event_marks'); $db->exec('DELETE FROM ops_readers'); $db->exec('DELETE FROM ops_event_reads');
$now = time();
$cj = static fn (string $id, string $s, int $at, int $done = 0) => $db->prepare("INSERT INTO cloud_jobs(id, kind, status, payload, last_error, created_at, updated_at, completed_at) VALUES(?, 'backup_db', ?, '{}', 'HTTP 403 SECRET-TOKEN person@example.com', ?, ?, ?)")->execute([$id, $s, $at, $at, $done]);
$cj('c1', 'failed', $now - 900); $cj('c2', 'failed', $now - 600);
$db->prepare("INSERT INTO publication_jobs(id, kind, subject, label, item_json, item_sha, base_sha, start_at, start_local, zone, priority, status, actor, fingerprint, finished_at, result, created_at, updated_at) VALUES('p1','card','ramadan','بطاقة رمضان','{}','a','b',?, '', 'Africa/Cairo', 0, 'blocked', 1, 'f', ?, 'SECRET reason', ?, ?)")->execute([$now - 700, $now - 600, $now - 900, $now - 600]);
foreach (['media-index', 'fiqh-admin'] as $f) require_once "$mediaTmp/site/admin/$f.php"; mediaMigrate($db); mediaWorkspaceMigrate($db);
$db->prepare("INSERT INTO media_uploads(id, name, folder, bytes, sha256, received, actor, created_at) VALUES('u1', 'درس.mp3', '', 100, 'x', 10, 1, ?)")->execute([$now - 7200]);
$db->exec("INSERT INTO media_versions(asset_id, version, role, location, state, first_seen, last_scan) VALUES('academy:x', 1, 'source', 'academy:lost.webp', 'missing', 1, 1)");
agentTables($db); $db->exec("INSERT INTO publish_requests(at, key_id, label, note, revision) VALUES($now, 1, 'Claude', 'SECRET note', 1)");
opsKeep($db, 'site', opsReading('down', 'server_error'), $now - 60); opsKeep($db, 'storage', opsReading('degraded', 'filling'), $now - 60);
opsBeatStart($db, 'publication', $now - 60); opsBeatEnd($db, 'publication', true, '', $now - 58);
$r = opsInboxCollect($db, $now, true);
$got = $db->query('SELECT key, n FROM ops_events ORDER BY key')->fetchAll(PDO::FETCH_KEY_PAIR);
mcheck($r['unread'] === [] && $got == ['cloud_job:backup_db' => 2, 'health:site' => 1, 'health:storage' => 1, 'lesson_file' => 1, 'publication:card:ramadan' => 1, 'review_agent' => 1, 'upload:u1' => 1], 'every place is read: ' . json_encode([$r, $got], JSON_UNESCAPED_UNICODE));
$all = json_encode($db->query('SELECT * FROM ops_events')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE) . json_encode($db->query('SELECT * FROM ops_event_log')->fetchAll(PDO::FETCH_ASSOC)) . $view($owner, $now, ['state' => 'all']);
mcheck(!str_contains($all, 'SECRET') && !str_contains($all, 'person@'), 'no error text, note or address is copied');
opsInboxCollect($db, $now + 5, true); mcheck($db->query('SELECT SUM(n) FROM ops_events')->fetchColumn() == 8, 'looking again counts nothing twice');
// The backup works again and the card is published from a new job.
$cj('c3', 'done', $now + 10, $now + 10);
$db->exec("INSERT INTO cloud_manifests(id, kind, source_path, source_name, size_plain, sha256_plain, status, created_at, updated_at, verified_at) VALUES('m1','backup_db','l','l',1,'a','verified',$now,$now,$now)");
$db->exec("UPDATE media_versions SET state = 'present'"); $db->exec("UPDATE publish_requests SET status = 'approved'"); $db->exec('DELETE FROM media_uploads');
opsInboxCollect($db, $now + 20, true);
mcheck(array_map(static fn (string $k): array => [$event($k)['state'], $event($k)['resolved_by']], ['cloud_job:backup_db', 'lesson_file', 'review_agent', 'upload:u1']) === array_fill(0, 4, ['resolved', 0]) && $event('backup_done')['state'] === 'notice', 'treated causes close by themselves, and the backup is news');
$db->exec("UPDATE cloud_manifests SET id = 'm2'"); $db->exec('UPDATE ops_event_reads SET at = 0'); opsEventsRead($db, $owner, [$event('backup_done')['id']], $now + 30, $now + 30);
opsInboxCollect($db, $now + 21600, true); mcheck($event('backup_done')['n'] === 2 && !in_array('backup_done', $keys(['state' => 'unread'], $now + 21600), true), 'the next backup is counted, not rung');

// ---- The worker stops: every reading grows old, and that is one event, told by the page that opens
$later = $now + 90000;
$db->exec('DELETE FROM ops_readers'); $db->exec("DELETE FROM publication_jobs");
opsInboxFresh($db, $later);
$open = $db->query("SELECT key FROM ops_events WHERE state = 'open' ORDER BY key")->fetchAll(PDO::FETCH_COLUMN);
mcheck($open === ['health:jobs', 'health:site', 'health:storage'] && $event('health:jobs')['code'] === 'worker_stopped' && $event('health:jobs')['severity'] === 'urgent', 'one event for the worker; the open faults stay: ' . json_encode($open));
$n = (int) $db->query('SELECT COUNT(*) FROM ops_event_log')->fetchColumn();
opsInboxFresh($db, $later + 60); opsInboxCollect($db, $later + 400); opsInboxCollect($db, $later + 800);
mcheck($event('health:jobs')['n'] === 1 && (int) $db->query('SELECT COUNT(*) FROM ops_event_log')->fetchColumn() === $n, 'and it is told once');
opsBeatStart($db, 'publication', $later + 900); opsBeatEnd($db, 'publication', true, '', $later + 901);
opsInboxCollect($db, $later + 910); mcheck($event('health:jobs')['state'] === 'resolved' && $event('readings_old')['state'] === 'open' && $event('readings_old')['n'] === 1, 'it works again, and the old readings are named: ' . json_encode([$event('health:jobs'), $event('readings_old')]));

// ---- The bell, tidying, names
$quiet(time());
mcheck(str_contains(opsBell($db, $owner), 'href="./?section=ops_inbox"') && preg_match('/غير مقروء: (\d+)/', opsBell($db, $owner), $m) === 1 && (int) $m[1] === opsUnread($db, $owner), 'the bell counts what is unread');
putenv('MADAR_M7'); mcheck(opsBell($db, $owner) === '', 'M7 off: no bell'); putenv('MADAR_M7=1');
$db->exec('UPDATE ops_events SET resolved_at = 5, cause = 0 WHERE state = \'resolved\''); $kept = (int) $db->query("SELECT COUNT(*) FROM ops_events WHERE state <> 'resolved'")->fetchColumn();
opsInboxForget($db, $now); mcheck((int) $db->query('SELECT COUNT(*) FROM ops_events')->fetchColumn() === $kept && (int) $db->query('SELECT COUNT(*) FROM ops_event_marks WHERE event NOT IN (SELECT id FROM ops_events)')->fetchColumn() === 0, 'old closed events leave with their marks, open ones never');
mcheck(array_keys(OPS_EVENT_NAMES) === array_keys(OPS_EVENT_KINDS) && array_keys(OPS_FILTER_NAMES) === OPS_FILTER_STATES && array_keys(OPS_SEVERITY_NAMES) === OPS_SEVERITIES && array_keys(OPS_EVENT_STATE_NAMES) === OPS_EVENT_STATES, 'everything has a name');
foreach (['ops-inbox.php', 'ops-inbox-view.php'] as $f) mcheck(preg_match('/contentNews|notifySend|\bmail\(|curl_|supportSend/', (string) file_get_contents(dirname(__DIR__) . "/admin/$f")) === 0, "$f sends nothing to anybody");
echo "PASS ops inbox\n";
