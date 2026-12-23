<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/hadith_support.php';
foreach (['governance', 'advanced', 'stories', 'manage', 'appearance', 'episode-texts', 'fiqh-public', 'library-catalog', 'library-m4', 'publication-jobs'] as $file) require_once __DIR__ . "/../admin/$file.php";

/*
 * M5-04 (REQ-205): one approved item at its time.
 *   1 times and summer time      4 an announcement for a week       7 two workers, interruption, retries
 *   2 a Friday article           5 overlap and priority             8 what stops a job, and what it leaves alone
 *   3 nothing leaks early        6 cancel and stop                  9 the confirmation
 */
function pj(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
function pjNo(callable $work, string $contains): void
{
    try { $work(); } catch (InvalidArgumentException $e) { pj(str_contains($e->getMessage(), $contains), "refused for another reason: {$e->getMessage()}"); return; }
    throw new RuntimeException("FAILED: expected a refusal: $contains");
}

$article = static fn (string $id, array $life = [], array $more = []): array => $more + ['id' => $id, 'categoryId' => 'heart', 'title' => ['ar' => "ع $id", 'en' => "T $id"], 'description' => ['ar' => 'و', 'en' => 'd'],
    'body' => ['ar' => "ن $id", 'en' => "B $id"], 'references' => ['ar' => 'م', 'en' => 'r'], 'lifecycle' => $life + ['state' => 'approved', 'notBefore' => null, 'locales' => ['ar' => true, 'en' => true]]];
$dua = static fn (string $id): array => ['id' => $id, 'title' => ['ar' => $id, 'en' => $id], 'wording' => ['ar' => "نص $id", 'en' => "Text $id"], 'source' => ['ar' => 'م', 'en' => 's']];
$card = static fn (string $ar, array $more = []): array => $more + ['ar' => $ar, 'en' => 'Card', 'tone' => 'gold', 'icon' => 'star', 'route' => '/library'];
$base = ['appearance' => ['sections' => [['id' => 'hadith', 'kind' => 'builtin', 'visible' => true]]], 'library' => ['articles' => [$article('first')]], 'dailyDuas' => [$dua('d1')],
    'app' => ['promo' => ['enabled' => true, 'seconds' => 5, 'slots' => [], 'custom' => [$card('قديمة')]], 'announcement' => ['ar' => 'قديم', 'en' => 'Old', 'link' => '', 'until' => '']]];
$db = null;
$fresh = static function () use (&$db, $base): PDO {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
    $db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
    $db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, disabled INTEGER NOT NULL DEFAULT 0)");
    $db->exec("INSERT INTO users(id, username, role) VALUES (1, 'owner', 'owner'), (2, 'other', 'owner')");
    $db->prepare('INSERT INTO library VALUES (1, ?, 1, ?)')->execute([json_encode($base), json_encode($base)]);
    m4PreviewMigrate($db);
    publicationTables($db);
    return $db;
};
$owner = ['id' => 1, 'role' => 'owner'];
$get = static function (string $which) use (&$db): array { return json_decode((string) $db->query("SELECT $which FROM library")->fetchColumn(), true); };
$edit = static function (callable $change) use (&$db, $get): void { $d = $get('draft'); $change($d); $db->prepare('UPDATE library SET draft = ?, revision = revision + 1')->execute([json_encode($d)]); };
$has = static fn (array $p, string $id): bool => in_array($id, array_column($p['library']['articles'], 'id'), true);
$job = static function (string $id) use (&$db): array { return publicationJob($db, $id); };
$plan = static function (array $in, int $now) use (&$db, $owner): string {
    $p = publicationPreview($db, $owner, $in, $now);
    pj($p['problems'] === [] && $p['confirmation'] !== null, 'previewed: ' . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return publicationSchedule($db, $owner, ['start' => $p['start']['local']] + $in, $p['confirmation']['token'], $now + 5);
};
$at = static fn (string $local): int => publicationMoment($local)['at'];
$publishAll = static function () use (&$db, $owner): void {
    $p = libraryM4Preview($db, $owner);
    $_POST = ['revision' => (string) $p['revision'], 'm4_token' => $p['confirmation']['token'] ?? ''];
    updateLibrary($db, 'publish', ['ayahCounts' => []], 'library_catalog', '', $owner);
};

// 1. Times --------------------------------------------------------------------------------------------------------------------------
pj(gmdate('Y-m-d H:i', $at('2027-02-05T06:00')) === '2027-02-05 04:00' && gmdate('Y-m-d H:i', $at('2027-07-02T06:00')) === '2027-07-02 03:00', 'Cairo time is two hours ahead in winter and three in summer');
pjNo(fn () => publicationMoment('2027-04-30T00:30'), 'الصيفي');
pj(publicationMoment('2027-04-30T01:00')['at'] - $at('2027-04-29T23:59') === 60, 'one minute after 23:59 it is 01:00');
$twice = publicationMoment('2027-10-28T23:30');
pj($twice['twice'] && gmdate('H:i', $twice['at']) === '20:30' && !publicationMoment('2027-10-28T22:30')['twice'], 'an hour that comes twice is its first time, and says so');
foreach (['2027-02-30T10:00', '2027-02-05', 'غدا'] as $bad) pjNo(fn () => publicationMoment($bad), 'كاملين');

// 2 and 3. A Friday article, and nothing else of the draft, and nothing early ---------------------------------------------------------
$fresh();
$now = $at('2027-02-01T12:00');
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday'); $d['library']['articles'][] = $article('unready', ['state' => 'draft']); $d['app']['announcement']['ar'] = 'لم يُعتمد'; });
pj(array_map(static fn (array $c): string => "{$c['kind']}:{$c['subject']}", publicationCandidates($db)) === ['article:friday', 'announcement:app'], 'only approved items that differ from the live ones are offered');
$edit(function (array &$d) use ($dua): void { $d['dailyDuas'][] = $dua('unreviewed'); });
pj(!in_array('unreviewed', array_column(publicationCandidates($db), 'subject'), true), 'a supplication whose text is not approved is not offered');
$edit(function (array &$d): void { array_pop($d['dailyDuas']); });
$before = $get('published');
$friday = $plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00'], $now);
pj($get('published') === $before && $job($friday)['status'] === 'scheduled', 'scheduling changes nothing for readers');
pj(publicationTick($db, $at('2027-02-05T06:00') - 1)['done'] === 0 && $get('published') === $before, 'one second early nothing happens');
$publishAll();
pj(!$has($get('published'), 'friday') && $get('published')['app']['announcement']['ar'] === 'لم يُعتمد', 'publishing the library meanwhile leaves the scheduled article out');
$edit(function (array &$d): void { $d['app']['announcement']['ar'] = 'مسودة ثانية'; });
pj(publicationTick($db, $at('2027-02-05T06:03'))['done'] === 1, 'the worker runs it');
$live = $get('published');
pj($has($live, 'friday') && $live['app']['announcement']['ar'] === 'لم يُعتمد', 'the article alone went out; the rest of the draft did not');
pj($job($friday)['status'] === 'done' && (int) $job($friday)['applied_at'] === $at('2027-02-05T06:03') && $db->query('SELECT COUNT(*) FROM publications')->fetchColumn() == 2, 'the result and a restorable version are recorded');
$again = $db->query('SELECT revision, published FROM library')->fetch();
pj(publicationTick($db, $at('2027-02-05T06:10'))['done'] === 0 && $db->query('SELECT revision, published FROM library')->fetch() === $again, 'running again changes nothing');

// 4. An announcement for a week -------------------------------------------------------------------------------------------------------
$fresh();
$edit(function (array &$d): void { $d['app']['announcement'] = ['ar' => 'درس الليلة', 'en' => 'Lesson tonight', 'link' => '', 'until' => '']; });
$week = $plan(['ref' => 'announcement:app', 'start' => '2027-02-02T09:00', 'end' => '2027-02-09T09:00'], $now);
publicationTick($db, $at('2027-02-02T09:01'));
pj($get('published')['app']['announcement'] === ['ar' => 'درس الليلة', 'en' => 'Lesson tonight', 'link' => '', 'until' => '2027-02-09'], 'it shows, with its last day written in it for a device that loses its connection');
$edit(function (array &$d) use ($dua): void { $d['dailyDuas'][] = $dua('d2'); $d = worshipApprove($d, 'dailyDua:d2', 'owner', 1); });
$publishAll();
pj($get('published')['app']['announcement']['ar'] === 'درس الليلة' && count($get('published')['dailyDuas']) === 2, 'another publication during the week keeps it');
publicationTick($db, $at('2027-02-09T09:02'));
pj($get('published')['app']['announcement']['ar'] === 'قديم' && $job($week)['status'] === 'ended', 'after a week what was before is back');
pj($get('draft')['app']['announcement']['ar'] === 'قديم' && libraryM4Areas($get('draft'), $get('published')) === [], 'and the draft would not send it again');
publicationReuse($db, $week, $at('2027-02-10T09:00'));
pj($get('draft')['app']['announcement'] === ['ar' => 'درس الليلة', 'en' => 'Lesson tonight', 'link' => ''], 'the owner can take it again from the finished schedule, without its old last day');
$edit(function (array &$d): void { $d['app']['announcement']['ar'] = 'أحدث من ذلك'; });
pjNo(fn () => publicationReuse($db, $week, $at('2027-02-10T09:05')), 'نسخة أحدث');
pj($get('draft')['app']['announcement']['ar'] === 'أحدث من ذلك', 'taking it again never replaces what the owner wrote since');
$fresh();
$edit(function (array &$d): void { $d['app']['announcement'] = ['ar' => 'درس الليلة', 'en' => 'Lesson tonight', 'link' => '', 'until' => '']; });
$plan(['ref' => 'announcement:app', 'start' => '2027-02-02T09:00', 'end' => '2027-02-09T09:00'], $now);
publicationTick($db, $at('2027-02-02T09:01'));
$edit(function (array &$d): void { $d['app']['announcement']['ar'] = 'أكتبه للأسبوع القادم'; });
publicationTick($db, $at('2027-02-09T09:02'));
pj($get('published')['app']['announcement']['ar'] === 'قديم' && $get('draft')['app']['announcement']['ar'] === 'أكتبه للأسبوع القادم', 'the end of a schedule leaves the draft the owner moved on with');
// A new article that ends is withdrawn in the draft, never deleted.
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday'); });
$plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00', 'end' => '2027-02-06T06:00'], $now);
publicationTick($db, $at('2027-02-05T06:01'));
publicationTick($db, $at('2027-02-06T06:01'));
pj(!$has($get('published'), 'friday') && articleLifecycleOf(publicationItem($get('draft'), 'article', 'friday'))['state'] === 'withdrawn' && publicationItem($get('draft'), 'article', 'friday')['body']['ar'] === 'ن friday', 'an article that ends is withdrawn and its text stays in the draft');

// Also when the live library already carried it unapproved, where no reader sees it.
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday', ['state' => 'draft'], ['body' => ['ar' => 'قديم', 'en' => 'old']]); });
$publishAll();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][1] = $article('friday'); });
$plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00', 'end' => '2027-02-06T06:00'], $now);
publicationTick($db, $at('2027-02-05T06:01'));
publicationTick($db, $at('2027-02-06T06:01'));
$left = publicationItem($get('draft'), 'article', 'friday');
pj(articleVisiblePayload($get('published'))['library']['articles'] === articleVisiblePayload($base)['library']['articles'] && $left['body']['ar'] === 'ن friday' && articleLifecycleOf($left)['state'] === 'withdrawn', 'the newest text is never replaced by the older unapproved one');

// 5. Overlap: the Eid card above an ordinary one ----------------------------------------------------------------------------------------
$fresh();
$edit(function (array &$d): void { $d['app']['announcement'] = ['ar' => 'رمضان', 'en' => 'Ramadan', 'link' => '', 'until' => '']; });
$long = $plan(['ref' => 'announcement:app', 'start' => '2027-03-01T00:00', 'end' => '2027-03-20T00:00', 'priority' => '10'], $now);
$edit(function (array &$d): void { $d['app']['announcement'] = ['ar' => 'عيد مبارك', 'en' => 'Eid', 'link' => '', 'until' => '']; });
$eid = ['ref' => 'announcement:app', 'start' => '2027-03-10T00:00', 'end' => '2027-03-13T00:00'];
$same = publicationPreview($db, $owner, ['priority' => '10'] + $eid, $now);
pj($same['confirmation'] === null && str_contains($same['problems'][0], 'نفس الأولوية') || str_contains($same['problems'][0], 'بنفس الأولوية'), 'the same number in the same days is refused with the reason');
$endless = publicationPreview($db, $owner, ['end' => '', 'priority' => '30'] + $eid, $now);
pj($endless['confirmation'] === null && str_contains($endless['problems'][0], 'بلا نهاية'), 'two schedules of one item both need an end');
$shown = publicationPreview($db, $owner, ['priority' => '20'] + $eid, $now)['timeline'];
pj(array_column($shown, 'label') === ['رمضان', 'عيد مبارك', 'رمضان', null], 'the preview says who shows when');
$feast = $plan(['priority' => '20'] + $eid, $now);
$text = static fn (): string => $get('published')['app']['announcement']['ar'];
foreach ([['2027-03-01T00:01', 'رمضان'], ['2027-03-10T00:01', 'عيد مبارك'], ['2027-03-13T00:01', 'رمضان'], ['2027-03-20T00:01', 'قديم']] as [$when, $expected]) {
    publicationTick($db, $at($when));
    pj($text() === $expected, "at $when: $expected, got " . $text());
}
pj($job($long)['status'] === 'ended' && $job($feast)['status'] === 'ended' && $db->query('SELECT COUNT(*) FROM publication_slots')->fetchColumn() == 0, 'both ended and nothing is held any more');
// The same through one late run: the state decides, not the list of events.
$fresh();
$edit(function (array &$d) use ($card): void { array_unshift($d['app']['promo']['custom'], $card('بنر العيد')); });
$ref = 'card:' . publicationCardId($card('بنر العيد'));
$banner = $plan(['ref' => $ref, 'start' => '2027-03-10T00:00', 'end' => '2027-03-13T00:00'], $now);
$second = $plan(['ref' => $ref, 'start' => '2027-05-17T00:00', 'end' => '2027-05-20T00:00'], $now);
publicationTick($db, $at('2027-03-11T00:00'));
pj(array_column($get('published')['app']['promo']['custom'], 'ar') === ['بنر العيد', 'قديمة'], 'the Eid banner is first and the other card stays');
publicationTick($db, $at('2027-03-13T00:00'));
pj(array_column($get('published')['app']['promo']['custom'], 'ar') === ['قديمة'] && count($get('draft')['app']['promo']['custom']) === 2, 'it leaves with the feast, and the draft keeps it for its second window');
$publishAll();
pj(count($get('published')['app']['promo']['custom']) === 1, 'which does not let it out between the two');
publicationTick($db, $at('2027-05-17T00:04'));
publicationTick($db, $at('2027-05-25T00:00'));
pj($job($second)['status'] === 'ended' && count($get('published')['app']['promo']['custom']) === 1 && count($get('draft')['app']['promo']['custom']) === 1, 'after the last window it is gone from both');

// 6. Cancel and stop ----------------------------------------------------------------------------------------------------------------------
$fresh();
$edit(function (array &$d) use ($dua): void { $d['dailyDuas'][] = $dua('d2'); $d['app']['announcement']['ar'] = 'جديد'; $d = worshipApprove($d, 'dailyDua:d2', 'owner', 1); });
$one = $plan(['ref' => 'dua:d2', 'start' => '2027-02-05T06:00'], $now);
publicationCancel($db, $owner, $one, $now + 60);
publicationTick($db, $at('2027-02-05T07:00'));
pj(count($get('published')['dailyDuas']) === 1 && $job($one)['status'] === 'cancelled', 'a cancelled item never goes out');
pjNo(fn () => publicationCancel($db, $owner, $one), 'بدأ هذا الموعد');
$two = $plan(['ref' => 'announcement:app', 'start' => '2027-02-05T06:00', 'end' => '2027-02-15T06:00'], $now);
$moved = $plan(['ref' => 'announcement:app', 'start' => '2027-02-06T06:00', 'end' => '2027-02-15T06:00', 'replaces' => $two], $now);
pj($job($two)['status'] === 'cancelled' && $job($moved)['replaces'] === $two, 'a new time replaces the old one after its own preview');
pjNo(fn () => publicationStopPreview($db, $owner, $moved), 'غير منشور');
publicationTick($db, $at('2027-02-06T06:00'));
pj($get('published')['app']['announcement']['ar'] === 'جديد', 'the moved one runs');
pjNo(fn () => publicationCancel($db, $owner, $moved), 'أوقف الآن');
$stop = publicationStopPreview($db, $owner, $moved, $at('2027-02-07T06:00'));
pj($stop['after']['ar'] === 'قديم', 'stopping says what comes back');
pjNo(fn () => publicationStop($db, $owner, $moved, str_repeat('a', 48), $at('2027-02-07T06:01')), 'المعاينة غير معروفة');
pj($get('published')['app']['announcement']['ar'] === 'جديد', 'without its own confirmation nothing stops');
publicationStop($db, $owner, $moved, $stop['confirmation']['token'], $at('2027-02-07T06:01'));
pj($get('published')['app']['announcement']['ar'] === 'قديم' && $job($moved)['status'] === 'ended', 'and it comes back at once');

// 7. Two workers, an interruption, retries -------------------------------------------------------------------------------------------------
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday'); });
$id = $plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00'], $now);
$due = $at('2027-02-05T06:00');
$inside = null;
publicationTick($db, $due, 'worker-a', function () use (&$inside, &$db, $due): void { $inside = publicationTick($db, $due, 'worker-b'); });
pj($inside['done'] === 0 && $db->query("SELECT COUNT(*) FROM publications")->fetchColumn() == 1 && $job($id)['status'] === 'done', 'a second worker finds nothing to do while the first has the item');
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday'); });
$id = $plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00'], $now);
// The first worker is slower than its lease; the second does the work; the first then finds that it is done.
publicationTick($db, $due, 'worker-a', function () use (&$db, $due): void { static $once = false; if ($once) return; $once = true; publicationTick($db, $due + PUBLICATION_LEASE, 'worker-b'); });
pj($db->query("SELECT COUNT(*) FROM publications")->fetchColumn() == 1 && $db->query("SELECT COUNT(*) FROM publication_log WHERE event = 'done'")->fetchColumn() == 1, 'one item goes out once, even when two workers believe it is theirs');
// Cancelled between taking the item and running it.
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday'); });
$id = $plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00'], $now);
publicationTick($db, $due, 'worker-a', function () use (&$db, $owner, $id, $due): void { publicationCancel($db, $owner, $id, $due); });
pj(!$has($get('published'), 'friday') && $job($id)['status'] === 'cancelled', 'a cancellation wins over a worker that has not written yet');
// The write breaks: nothing is half done, and it is tried again later.
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday'); });
$id = $plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00'], $now);
$db->exec("CREATE TRIGGER broken BEFORE INSERT ON publications BEGIN SELECT RAISE(ABORT, 'disk'); END");
$log = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
$run = publicationTick($db, $due);
pj($run['failed'] === 1 && !$has($get('published'), 'friday') && $job($id)['status'] === 'scheduled' && (int) $job($id)['attempts'] === 1, 'a broken run leaves readers and the job as they were');
pj(publicationTick($db, $due + 60)['failed'] === 0 && publicationTick($db, $due + 125)['failed'] === 1, 'the next try waits longer');
$db->exec('DROP TRIGGER broken');
publicationTick($db, $due + 1200);
pj($has($get('published'), 'friday') && $job($id)['status'] === 'done', 'and then it goes out');
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday'); });
$id = $plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00'], $now);
$db->exec("CREATE TRIGGER broken BEFORE INSERT ON publications BEGIN SELECT RAISE(ABORT, 'disk'); END");
for ($i = 0; $i < 8; $i++) publicationTick($db, $due + $i * 7200);
pj($job($id)['status'] === 'blocked' && str_contains($job($id)['result'], 'خمس مرات') && (int) $job($id)['attempts'] === 4, 'after five failures it stops and says so');
$db->exec('DROP TRIGGER broken');
ini_set('error_log', (string) $log);

// 8. What stops a job -------------------------------------------------------------------------------------------------------------------------
$sql = static function (string $q) use (&$db): void { $db->exec($q); };
$blocked = static function (callable $between, string $reason, string $status = 'blocked', string $when = '2027-02-05T06:01', ?array $item = null) use ($fresh, $edit, $article, $plan, $now, $at, $job, $get, $has, &$db): void {
    $fresh();
    $edit(function (array &$d) use ($article, $item): void { $d['library']['articles'][] = $item ?? $article('friday'); });
    $id = $plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00', 'end' => '2027-02-05T09:00'], $now);
    $between();
    publicationTick($db, $at($when));
    pj($job($id)['status'] === $status && str_contains($job($id)['result'], $reason), "stopped with its reason ($reason): " . $job($id)['status'] . ' ' . $job($id)['result']);
    pj(count(array_filter($get('published')['library']['articles'], static fn (array $a): bool => $a['id'] === 'friday' && $a['title']['ar'] === 'ع friday')) === 0, 'and readers never got it');
};
$blocked(fn () => $edit(function (array &$d): void { $d['library']['articles'][1]['lifecycle']['state'] = 'withdrawn'; }), 'سُحب اعتماد');
$blocked(fn () => $edit(function (array &$d): void { array_pop($d['library']['articles']); }), 'لم يعد في المسودة');
$blocked(function () use (&$db, $get): void { $p = $get('published'); $p['library']['articles'][] = ['id' => 'friday', 'title' => ['ar' => 'أخرى', 'en' => 'x']]; $db->prepare('UPDATE library SET published = ?')->execute([json_encode($p)]); }, 'تغيّر المنشور');
$blocked(fn () => $sql('UPDATE users SET disabled = 1 WHERE id = 1'), 'لم يعد مالكًا');
$blocked(fn () => $sql("UPDATE publication_jobs SET item_json = replace(item_json, 'ن friday', 'نص آخر')"), 'تالفة');
$blocked(fn () => null, 'مرّ الموعد كله', 'missed', '2027-02-05T10:00');
$root = str_replace('\\', '/', (string) realpath(ROOT));
@mkdir("$root/uploads");
file_put_contents("$root/uploads/friday.png", 'x');
$blocked(fn () => unlink("$root/uploads/friday.png"), 'friday.png', 'blocked', '2027-02-05T06:01', $article('friday', [], ['body' => ['ar' => 'ن https://quran.abdulrahmanalsaeed.com/uploads/friday.png', 'en' => 'B']]));
// A change by hand while it runs is the last word.
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('friday'); });
$id = $plan(['ref' => 'article:friday', 'start' => '2027-02-05T06:00', 'end' => '2027-02-09T06:00'], $now);
publicationTick($db, $due);
$w = articleM4Preview($db, $owner, 'friday', 'withdraw');
articleM4Apply($db, $owner, 'friday', 'withdraw', $w['confirmation']['token']);
$hand = $get('published');
publicationTick($db, $at('2027-02-09T06:00'));
pj($get('published') === $hand && $job($id)['status'] === 'ended' && str_contains($job($id)['result'], 'يدويًا'), 'an article withdrawn by hand is not brought back or touched');
// What the preview itself refuses.
$fresh();
$edit(function (array &$d) use ($article): void { $d['library']['articles'][] = $article('late', ['notBefore' => 1_830_000_000]); $d['app']['announcement'] = ['ar' => 'عربي فقط', 'en' => '', 'link' => '', 'until' => '']; });
$why = static fn (array $in): string => implode(' ', publicationPreview($db, $owner, $in + ['start' => '2027-02-05T06:00'], $now)['problems']);
pj(str_contains($why(['ref' => 'article:late']), 'تاريخ السماح') && str_contains($why(['ref' => 'announcement:app']), 'بالعربية والإنجليزية'), 'an embargo after the time and a missing language are refused before anything is scheduled');
foreach ([[['ref' => 'article:first'], 'نفسه المنشور'], [['ref' => 'article:nothing'], 'غير معتمد'], [['ref' => 'page:x'], 'اختر'], [['ref' => 'announcement:app', 'start' => '2027-01-01T06:00'], 'فات'], [['ref' => 'announcement:app', 'start' => '2029-01-01T06:00'], '400'],
    [['ref' => 'announcement:app', 'end' => '2027-02-05T06:02'], 'خمس دقائق'], [['ref' => 'announcement:app', 'priority' => '0'], 'من 1 إلى 99']] as [$in, $reason]) pjNo(fn () => $why($in), $reason);

// 9. The confirmation -------------------------------------------------------------------------------------------------------------------------------
$fresh();
$edit(function (array &$d): void { $d['app']['announcement'] = ['ar' => 'جديد', 'en' => 'New', 'link' => '', 'until' => '']; });
$in = ['ref' => 'announcement:app', 'start' => '2027-02-05T06:00', 'end' => '2027-02-08T06:00', 'priority' => '10'];
$token = static fn (): string => publicationPreview($db, $owner, $in, $now)['confirmation']['token'];
foreach ([['start' => '2027-02-05T07:00'], ['end' => '2027-02-08T07:00'], ['priority' => '11']] as $other) {
    $t = $token();
    pjNo(fn () => publicationSchedule($db, $owner, $other + $in, $t, $now), '');
}
$t = $token();
pjNo(fn () => publicationSchedule($db, ['id' => 2, 'role' => 'owner'], $in, $t, $now), '');
$t = $token();
$edit(function (array &$d): void { $d['app']['announcement']['ar'] = 'غيره'; });
pjNo(fn () => publicationSchedule($db, $owner, $in, $t, $now), '');
$t = $token();
$id = publicationSchedule($db, $owner, $in, $t, $now);
pjNo(fn () => publicationSchedule($db, $owner, $in, $t, $now), '');
pj((int) $db->query('SELECT COUNT(*) FROM publication_jobs')->fetchColumn() === 1 && strlen($job($id)['fingerprint']) === 64, 'one preview schedules one item, exactly as it was shown');
echo "publication_jobs_test passed\n";
