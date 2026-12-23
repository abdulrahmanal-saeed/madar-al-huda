<?php
declare(strict_types=1);

/* M6-06: notifications: drafts, templates, times, cancelling, what phones and the provider get, and honest results. Synthetic SQLite and a made-up provider only: nothing here reaches a network. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-notify-' . bin2hex(random_bytes(5));
mkdir("$root/public/uploads/m3", 0700, true);
mkdir("$root/.madar-admin", 0700, true);
define('ROOT', "$root/public");
register_shutdown_function(static function () use ($root): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($root);
});
require __DIR__ . '/hadith_support.php';
error_reporting(E_ALL & ~E_WARNING);
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'reports', 'publication-jobs', 'publication-admin', 'site-admin', 'media-index', 'news-campaigns', 'journeys-imports'] as $file) require_once __DIR__ . "/../admin/$file.php";
error_reporting(E_ALL);

function nq(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function nqRefused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { nq(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    nq(false, "$m (was accepted)");
}
nq(ROOT === "$root/public", 'the temporary folders');
putenv('MADAR_M6=1');
putenv('MADAR_NEWS_LIVE');
$db = hdb();
$db->exec('CREATE TABLE IF NOT EXISTS library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$t = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
require_once __DIR__ . '/../admin/articles-model.php';
$category = articleDefaultCategories()[0]['id'];
$article = static fn (string $id): array => ['id' => $id, 'categoryId' => $category, 'title' => $t("مقال $id", "Article $id"), 'description' => $t('وصف', 'About'), 'body' => $t('نص المقال', 'The text')];
$library = static function (array $articles) use ($db): void {
    $json = encode(['schemaVersion' => 1, 'appearance' => ['sections' => [['kind' => 'links', 'id' => 'seerah', 'title' => ['ar' => 'السيرة']]]], 'library' => ['articles' => $articles, 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 2]]);
    $db->prepare('INSERT OR REPLACE INTO library(id, draft, revision, published) VALUES(1, ?, 1, ?)')->execute([$json, $json]);
};
$library([$article('patience')]);
$db->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, disabled INTEGER NOT NULL DEFAULT 0)");
$db->exec("INSERT OR IGNORE INTO users(id, username, role) VALUES(1, 'owner', 'owner')");
$db->exec('CREATE TABLE academy_items(kind TEXT, id TEXT, level TEXT, track TEXT, published_revision INTEGER, sort_order INTEGER DEFAULT 0)');
$db->exec('CREATE TABLE academy_revisions(kind TEXT, id TEXT, revision INTEGER, body TEXT)');
foreach (['FND-01' => 2, 'DRAFT-01' => null] as $id => $live) {
    $db->prepare("INSERT INTO academy_items(kind, id, level, track, published_revision) VALUES('lesson', ?, 'FND', 'AQD', ?)")->execute([$id, $live]);
    foreach ([1, 2] as $r) $db->prepare("INSERT INTO academy_revisions VALUES('lesson', ?, ?, ?)")->execute([$id, $r, encode(['title' => $t("درس $id/$r", "Lesson $id/$r")])]);
}
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
m4PreviewMigrate($db);
siteTables($db);
notifyTables($db);
notifyTables($db);
$at = static fn (string $local): int => publicationMoment($local)['at'];
$now = $at('2027-01-10T09:00');
$doc = static fn (array $more = []): array => $more + ['title' => $t('درس جديد', 'New lesson'), 'body' => $t('شرح مختصر في العقيدة.', 'A short lesson in creed.'), 'category' => 'academy', 'target' => 'lesson:FND-01'] + notifyBlank();
$make = static function (array $more = []) use ($db, $owner, $doc): string { $id = notifyNew($db, $owner); notifySave($db, $owner, $id, 1, $doc($more)); return $id; };
$send = static function (string $id, array $when, int $now) use ($db, $owner): string {
    $p = notifyPreview($db, $owner, $id, $when, $now);
    nq($p['confirmation'] !== null, 'a confirmation is offered: ' . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return notifyApprove($db, $owner, $id, $when, $p['confirmation']['token'], $now);
};
$runs = static fn (string $series): array => $db->query("SELECT * FROM notify_runs WHERE series = '$series' ORDER BY due_at")->fetchAll(PDO::FETCH_ASSOC);
$said = [];
$fake = static function (string $state, string $why = '') use (&$said): callable { return static function (array $payload) use ($state, $why, &$said): array { $said[] = $payload; return ['state' => $state, 'ref' => $state === 'accepted' ? 'messages/1' : '', 'why' => $why]; }; };

// ---- Destinations: only what is published --------------------------------------------------------------------------------------------------
$known = notifyPublished($db);
nq(array_keys($known['lesson']) === ['FND-01'] && $known['lesson']['FND-01']['en'] === 'Lesson FND-01/2', 'a lesson by its published title; a draft is not offered');
nq(array_keys($known['article']) === ['patience'], 'the published article');
nqRefused(fn () => $make(['target' => 'https://example.com']), 'من القائمة', 'an outside address is no destination');
nqRefused(fn () => $make(['target' => 'screen:/admin']), 'من القائمة', 'neither is a screen that does not exist');
nq(notifyTarget($db, 'lesson:../../x') === null, 'nor an id with a path in it');
nq(notifyTarget($db, 'lesson:DRAFT-01')['open'] === false && notifyTarget($db, 'lesson:DRAFT-01')['route'] === '/academy', 'an unpublished lesson opens the Academy, not itself');
nq(notifyTarget($db, 'screen:/library/lessons')['old'] === '/learning/lessons' && notifyTarget($db, 'screen:/academy')['old'] === '/home', 'older versions get a route they know');
nq(notifyTarget($db, 'screen:/library/s/seerah')['old'] === '/library/s/seerah', 'a section of the library is known to all');

// ---- Drafts and templates ------------------------------------------------------------------------------------------------------------------
nqRefused(fn () => notifyNew($db, $editor), 'صلاحيتك', 'only the owner');
$id = $make();
nqRefused(fn () => notifySave($db, $owner, $id, 1, $doc()), 'نافذة أخرى', 'an old window does not overwrite');
nqRefused(fn () => notifySave($db, $owner, $id, 2, $doc(['title' => $t(str_repeat('ا', 81), '')])), '80', 'a long title is refused');
nqRefused(fn () => notifyNew($db, $owner, $id, 'template'), 'اسم القالب', 'a template has a name');
$template = notifyNew($db, $owner, $id, 'template', 'درس الأسبوع');
nq(notifyMessage($db, $template)['doc']['title']['en'] === 'New lesson', 'the template keeps both languages');
nqRefused(fn () => notifyPreview($db, $owner, $template, ['mode' => 'now'], $now), 'القالب لا يُرسل', 'a template is not sent');
nq(notifyMessage($db, notifyNew($db, $owner, $template))['kind'] === 'draft', 'a notification from a template is a draft');
foreach (array_keys(notifyStarters()) as $starter) nq(notifyMessage($db, notifyNew($db, $owner, $starter))['doc']['audience'] === 'dev', "$starter starts with the test phones");

// ---- What stops it -------------------------------------------------------------------------------------------------------------------------
$why = static fn (array $more): string => implode(' ', notifyPreview($db, $owner, $make($more), ['mode' => 'now'], $now)['problems']);
nq(str_contains($why(['title' => $t('عنوان', '')]), 'ناقص بالإنجليزية'), 'a missing language stops it');
nq($why(['title' => $t('عنوان', ''), 'body' => $t('نص', ''), 'locales' => ['ar']]) === '', 'unless that language was not chosen');
nq(str_contains($why(['locales' => []]), 'لغة واحدة'), 'at least one language');
nq(str_contains($why(['audience' => 'live']), 'غير مفعّل'), 'everyone stays closed until the server allows it');
nq(str_contains($why(['image' => ['path' => '/uploads/m3/m-' . str_repeat('a', 32) . '.png', 'sha256' => str_repeat('b', 64), 'width' => 10, 'height' => 10]]), 'الصورة غير موجودة'), 'a picture that is not there stops it');
nqRefused(fn () => $make(['image' => ['path' => 'https://example.com/a.png', 'sha256' => str_repeat('b', 64), 'width' => 10, 'height' => 10]]), 'مركز الوسائط', 'pictures come from the media centre only');
$longest = $doc(['title' => $t(str_repeat('ع', 80), str_repeat('w', 80)), 'body' => $t(str_repeat('ع', 220), str_repeat('w', 220)), 'image' => ['path' => '/uploads/m3/m-' . str_repeat('a', 32) . '.png']]);
nq(strlen(encode(notifyPayload(PHP_INT_MAX, 'live', $now, notifyItem($longest, notifyTarget($db, 'lesson:FND-01'))))) <= NOTIFY_BYTES, 'the longest text allowed fits what the provider takes');

// ---- Times ---------------------------------------------------------------------------------------------------------------------------------
$when = static fn (array $w): array => array_map(static fn (array $r): string => publicationLocal($r['at']), notifyWhen($w, $now)['runs']);
nq(notifyWhen(['mode' => 'now'], $now)['runs'][0]['at'] === $now, 'now is now');
nqRefused(fn () => $when(['mode' => 'once', 'start' => '2027-01-10T08:00']), 'فات', 'a past time is refused');
nqRefused(fn () => $when(['mode' => 'repeat', 'every' => 'day', 'start' => '2027-01-11T20:00']), 'آخر يوم', 'a series needs an end');
nqRefused(fn () => $when(['mode' => 'repeat', 'every' => 'day', 'start' => '2027-01-11T20:00', 'until' => '2027-06-01']), '60', 'and is not endless');
nqRefused(fn () => $when(['mode' => 'repeat', 'every' => 'week', 'start' => '2027-01-11T20:00', 'until' => '2027-01-12']), 'الموعد الثاني', 'a series of one is not a series');
nq(count($when(['mode' => 'repeat', 'every' => 'day', 'start' => '2027-01-11T20:00', 'until' => '2027-01-15'])) === 5, 'each day, the last one included');
$fridays = notifyWhen(['mode' => 'repeat', 'every' => 'week', 'days' => [5], 'start' => '2027-04-22T00:30', 'until' => '2027-05-07'], $now)['runs'];
// Egypt's summer time starts on the last Friday of April at 00:00: 00:30 does not exist on 30 April 2027.
nq(count($fridays) === 3 && array_column($fridays, 'moved') === [false, true, false], 'the hour that does not exist moves, that day only');
$c = static fn (int $at): string => (new DateTimeImmutable("@$at"))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i');
nq(array_map($c, array_column($fridays, 'at')) === ['2027-04-23 00:30', '2027-04-30 01:30', '2027-05-07 00:30'], 'the hour on the wall stays the same before and after summer time');
nq(array_map($c, array_column(notifyWhen(['mode' => 'repeat', 'every' => 'month', 'start' => '2027-01-31T10:00', 'until' => '2027-04-01'], $now)['runs'], 'at')) === ['2027-01-31 10:00', '2027-02-28 10:00', '2027-03-31 10:00'], 'the 31st of a shorter month is its last day');

// ---- Confirmation --------------------------------------------------------------------------------------------------------------------------
$id = $make();
$once = ['mode' => 'once', 'start' => '2027-01-11T20:00'];
$p = notifyPreview($db, $owner, $id, $once, $now);
nqRefused(fn () => notifyApprove($db, $owner, $id, $once, str_repeat('0', 48), $now), 'غير معروفة', 'no approval without its preview');
nqRefused(fn () => notifyApprove($db, $owner, $id, ['mode' => 'once', 'start' => '2027-01-11T21:00'], $p['confirmation']['token'], $now), 'تغيّر شيء', 'another time needs another preview');
notifySave($db, $owner, $id, 2, $doc(['title' => $t('عنوان آخر', 'Another title')]));
nqRefused(fn () => notifyApprove($db, $owner, $id, $once, $p['confirmation']['token'], $now), 'تغيّر شيء', 'and so does another text');
$p = notifyPreview($db, $owner, $id, $once, $now);
nqRefused(fn () => notifyApprove($db, $editor, $id, $once, $p['confirmation']['token'], $now), 'صلاحيتك', 'an editor cannot approve');
$series = notifyApprove($db, $owner, $id, $once, $p['confirmation']['token'], $now);
nqRefused(fn () => notifyApprove($db, $owner, $id, $once, $p['confirmation']['token'], $now), 'استُخدم', 'a confirmation works once');
nq(notifyFeed($db, 'dev', $now) === [], 'phones do not see what waits');
notifySave($db, $owner, $id, 3, $doc(['title' => $t('بعد الاعتماد', 'After approval')]));

// ---- The worker ----------------------------------------------------------------------------------------------------------------------------
$due = $at('2027-01-11T20:00');
nq(notifyTick($db, $due - 1, $fake('accepted'))['sent'] === 0 && $said === [], 'one second early nothing goes out');
nq(notifyTick($db, $due + 60, $fake('accepted'))['sent'] === 1 && count($said) === 1, 'it goes out in its time');
nq(notifyTick($db, $due + 120, $fake('accepted'))['sent'] === 0 && count($said) === 1, 'and only once');
$m = $said[0]['message'];
$v2 = json_decode($m['data']['v2'], true);
nq($m['topic'] === 'madar-content-dev' && $m['data']['title'] === 'عنوان آخر' && $v2['title'] === ['en' => 'Another title'], 'what was approved goes out, not a later edit of the draft');
nq($m['data']['route'] === '/home' && $v2['route'] === '/academy/lesson/FND-01' && $v2['section'] === '/academy' && $v2['category'] === 'academy', 'the lesson for new versions, Home for old ones');
nq(array_filter($m['data'], static fn (mixed $x): bool => !is_string($x)) === [], 'the provider takes text values only');
nq($runs($series)[0]['status'] === 'accepted' && $runs($series)[0]['provider_ref'] !== '', 'accepted by the provider is what is written');
$feed = notifyFeed($db, 'dev', $due + 60);
nq(count($feed) === 1 && $feed[0]['title'] === $t('عنوان آخر', 'Another title') && $feed[0]['id'] === (int) $m['data']['id'] && notifyFeed($db, 'live', $due + 60) === [], 'phones that ask find the same message under the same number');
nq(notifyFeed($db, 'dev', $due + 8 * 86400) === [], 'for a week');

// ---- A series, and cancelling --------------------------------------------------------------------------------------------------------------
$said = [];
$daily = ['mode' => 'repeat', 'every' => 'day', 'start' => '2027-01-20T20:00', 'until' => '2027-01-24'];
$series = $send($make(), $daily, $now);
$five = $runs($series);
nq(count($five) === 5, 'every time is written down');
notifyTick($db, $at('2027-01-20T20:01'), $fake('accepted'));
notifyCancel($db, $owner, $series, (int) $five[1]['id'], $at('2027-01-21T10:00'));
notifyTick($db, $at('2027-01-21T20:01'), $fake('accepted'));
nq(count($said) === 1, 'a cancelled time does not go out');
notifyTick($db, $at('2027-01-22T20:01'), $fake('accepted'));
nq(count($said) === 2, 'the others do');
nqRefused(fn () => notifyCancel($db, $owner, $series, (int) $five[0]['id']), 'لا يمكن سحبه', 'what went out cannot be cancelled');
nq(notifyCancel($db, $owner, $series) === 2, 'the rest of the series is cancelled together');
notifyTick($db, $at('2027-01-24T20:01'), $fake('accepted'));
nq(count($said) === 2 && array_column($runs($series), 'status') === ['accepted', 'cancelled', 'accepted', 'cancelled', 'cancelled'], 'and stays so');
nqRefused(fn () => notifyCancel($db, $editor, $series), 'صلاحيتك', 'only the owner cancels');

// ---- Failures ------------------------------------------------------------------------------------------------------------------------------
$said = [];
$start = $at('2027-02-01T10:00');
$series = $send($make(), ['mode' => 'now'], $start);
notifyTick($db, $start, $fake('retry', '503 UNAVAILABLE'));
$r = $runs($series)[0];
nq($r['status'] === 'sending' && (int) $r['next_run_at'] === $start + 120 && $r['note'] === '503 UNAVAILABLE', 'a passing failure waits and says why');
notifyTick($db, $start + 60, $fake('accepted'));
nq(count($said) === 1, 'not before its time');
notifyTick($db, $start + 180, $fake('accepted'));
nq($runs($series)[0]['status'] === 'accepted' && $said[0]['message']['data']['id'] === $said[1]['message']['data']['id'], 'tried again under the same number');
$go = static function (string $state, int $from) use ($db, $send, $make, $fake, $runs): array { $s = $send($make(), ['mode' => 'now'], $from); for ($i = 0; $i < 9; $i++) notifyTick($db, $from + $i * 3600, $fake($state, 'why')); return [$s, $runs($s)[0]]; };
$said = [];
[$s, $r] = $go('refused', $start += 86400);
nq($r['status'] === 'failed' && count($said) === 1, 'a refusal is not repeated');
[$s, $r] = $go('retry', $start += 86400);
nq($r['status'] === 'failed' && (int) $r['attempts'] === NOTIFY_ATTEMPTS && count($said) === 1 + NOTIFY_ATTEMPTS, 'five tries, then failed');
notifyAgain($db, $owner, (int) $r['id'], $start + 9 * 3600);
notifyTick($db, $start + 9 * 3600, $fake('accepted'));
nq($runs($s)[0]['status'] === 'accepted', 'the owner can ask again');
[$s, $r] = $go('unknown', $start += 86400);
nq($r['status'] === 'unknown', 'a lost answer is unknown, not failed and not sent');
$s = $send($make(), ['mode' => 'now'], $start += 86400);
notifyTick($db, $start, $fake('unknown'));
for ($i = 1; $i < 9; $i++) notifyTick($db, $start + $i * 3600, $fake('refused'));
nq($runs($s)[0]['status'] === 'unknown', 'a later refusal does not turn a lost answer into a failure');
$s = $send($make(), ['mode' => 'now'], $start += 86400);
notifyTick($db, $start, static fn (): array => throw new RuntimeException('secret detail'));
nq($runs($s)[0]['note'] === 'broken run', 'a broken run is recorded without its details');
notifyTick($db, $start + 7200, $fake('accepted'));

foreach ([[200, 0, '{"name":"projects/x/messages/77"}', 'accepted'], [429, 0, '', 'retry'], [503, 0, '{"error":{"status":"UNAVAILABLE"}}', 'retry'], [400, 0, '{"error":{"status":"INVALID_ARGUMENT","message":"private"}}', 'refused'], [403, 0, '', 'refused'], [0, 7, '', 'retry'], [0, 28, '', 'unknown'], [0, 56, '', 'unknown']] as [$status, $error, $body, $state]) {
    $a = notifyAnswer($status, $error, $body);
    nq($a['state'] === $state && !str_contains($a['why'], 'private'), "answer $status/$error means $state");
}

// ---- Two workers, a stopped worker, a late worker ------------------------------------------------------------------------------------------
$said = [];
$s = $send($make(), ['mode' => 'now'], $start += 86400);
$inner = null;
notifyTick($db, $start, function (array $p) use ($db, $start, $fake, &$inner): array { $inner = notifyTick($db, $start, $fake('accepted')); return ['state' => 'accepted', 'ref' => 'x', 'why' => '']; });
nq($inner === ['sent' => 0, 'failed' => 0] && $said === [], 'a second worker finds nothing while the first holds it');
$s = $send($make(), ['mode' => 'now'], $start += 86400);
$job = locked($db, static fn () => notifyClaim($db, $start, 'w-gone'));
notifyTick($db, $start + 60, $fake('accepted'));
nq($said === [], 'its lease is respected');
notifyTick($db, $start + NOTIFY_LEASE + 1, $fake('refused'));
$r = $runs($s)[0];
nq(count($said) === 1 && $said[0]['message']['data']['id'] === $job['payload']['message']['data']['id'] && (int) $db->query("SELECT COUNT(*) FROM content_news WHERE id >= {$r['news_id']}")->fetchColumn() === 1, 'after a stopped worker the same message is taken up, not a second one');
nq($r['status'] === 'unknown', 'and what the stopped worker did is not known');
locked($db, static fn () => notifyRecord($db, $job, ['state' => 'accepted', 'ref' => 'late', 'why' => ''], 'w-gone', $start + 500));
nq($runs($s)[0]['status'] === 'unknown', 'a worker that lost its lease changes nothing');
$said = [];
$s = $send($make(), ['mode' => 'once', 'start' => '2027-03-01T10:00'], $start);
notifyTick($db, $at('2027-03-01T13:30'), $fake('accepted'));
nq($runs($s)[0]['status'] === 'missed' && $said === [] && $runs($s)[0]['news_id'] === null, 'over three hours late it does not go out at all');

// ---- The world changes before the time -----------------------------------------------------------------------------------------------------
$s = $send($make(), ['mode' => 'once', 'start' => '2027-03-02T10:00'], $start);
$db->exec("UPDATE academy_items SET published_revision = NULL WHERE id = 'FND-01'");
notifyTick($db, $at('2027-03-02T10:00'), $fake('accepted'));
$v2 = json_decode($said[0]['message']['data']['v2'], true);
nq($v2['route'] === '/academy' && str_contains($runs($s)[0]['note'], 'سُحب') && $runs($s)[0]['status'] === 'accepted', 'a withdrawn lesson opens the Academy, and the record says so');
$db->exec("UPDATE academy_items SET published_revision = 2 WHERE id = 'FND-01'");
$s = $send($make(), ['mode' => 'once', 'start' => '2027-03-03T10:00'], $start);
$db->exec('UPDATE users SET disabled = 1');
notifyTick($db, $at('2027-03-03T10:00'), $fake('accepted'));
nq($runs($s)[0]['status'] === 'blocked' && count($said) === 1, 'not in the name of an account that was closed');
$db->exec('UPDATE users SET disabled = 0');
putenv('MADAR_NEWS_LIVE=1');
$s = $send($make(['audience' => 'live']), ['mode' => 'once', 'start' => '2027-03-04T10:00'], $start);
$twice = notifyPreview($db, $owner, $make(['audience' => 'live']), ['mode' => 'once', 'start' => '2027-03-04T18:00'], $start)['warnings'];
nq(str_contains(implode(' ', $twice), 'نصف اليوم'), 'two to everyone on one day are pointed out');
putenv('MADAR_NEWS_LIVE');
notifyTick($db, $at('2027-03-04T10:00'), $fake('accepted'));
nq($runs($s)[0]['status'] === 'blocked' && count($said) === 1, 'the server’s switch is asked again at the time');
$s = $send($make(), ['mode' => 'once', 'start' => '2027-03-05T10:00'], $start);
$db->exec("UPDATE notify_series SET doc = replace(doc, 'New lesson', 'Changed') WHERE id = '$s'");
notifyTick($db, $at('2027-03-05T10:00'), $fake('accepted'));
nq($runs($s)[0]['status'] === 'blocked', 'a copy changed after approval does not go out');
$s = $send($make(), ['mode' => 'once', 'start' => '2027-03-06T10:00'], $start);
putenv('MADAR_M6');
nq(notifyTick($db, $at('2027-03-06T10:00'), $fake('accepted')) === ['sent' => 0, 'failed' => 0] && $runs($s)[0]['status'] === 'scheduled', 'nothing runs while the switch is off');
putenv('MADAR_M6=1');
notifyCancel($db, $owner, $s);

// ---- No provider, stopping, copying --------------------------------------------------------------------------------------------------------
nq(!notifyProviderReady(), 'no key here');
$t0 = $at('2027-03-10T10:00');
$s = $send($make(['title' => $t('', 'English only'), 'body' => $t('', 'Text'), 'locales' => ['en']]), ['mode' => 'now'], $t0);
notifyTick($db, $t0);
nq($runs($s)[0]['status'] === 'feed', 'without a provider it is only there for phones that ask, and says so');
nq(notifyFeed($db, 'dev', $t0)[0]['title'] === ['en' => 'English only'] && $db->query('SELECT title FROM content_news ORDER BY id DESC LIMIT 1')->fetchColumn() === '', 'older versions get no title in a language they did not ask for, and show nothing');
notifyStop($db, $owner, (int) $runs($s)[0]['id'], $t0);
nq(notifyFeed($db, 'dev', $t0) === [], 'a stopped message is found by nobody new');
nqRefused(fn () => notifyStop($db, $owner, (int) $runs($s)[0]['id']), 'من قبل', 'stopped once');
nqRefused(fn () => notifyAgain($db, $owner, (int) $runs($s)[0]['id'], $t0), 'لا يُعاد', 'and not sent again');
$copy = notifyMessage($db, notifyNew($db, $owner, $s));
nq($copy['doc']['title']['en'] === 'English only' && $copy['doc']['audience'] === 'dev', 'something sent can be copied to a new draft for the test phones');
nq(count(notifyRuns($db, true)) === 0 && count(notifyRuns($db, false)) > 5, 'the record holds everything that ended');
$db->prepare("INSERT INTO content_news(digest, channel, title, body, route, created_at, state) VALUES('old', 'dev', 'حلقة', 'نص', '/library', ?, 'sent')")->execute([$t0]);
nq(notifyFeed($db, 'dev', $t0)[0]['title']['en'] === 'حلقة', 'messages of the older kind are found by new versions too');
// ---- What stops it at the last step too, and what a stopped or finished message may not do --------------------------------------------------
$why = static fn (array $more): string => implode(' ', notifyPreview($db, $owner, $make($more), ['mode' => 'now'], $now)['problems']);
nq(str_contains($why(['target' => 'lesson:DRAFT-01']), 'لم يعد منشورًا'), 'a lesson that is not published stops the message');
$picture = static function (string $bytes) use ($root): array { $path = '/uploads/m3/m-' . substr(hash('sha256', $bytes), 0, 32) . '.png'; file_put_contents("$root/public$path", $bytes); return ['path' => $path, 'sha256' => hash('sha256', $bytes), 'width' => 10, 'height' => 10]; };
$small = $picture('small');
nq($why(['image' => $small]) === '', 'a picture that is there is fine');
nq(str_contains($why(['image' => $picture(str_repeat('x', 1048577))]), '1 ميجا'), 'one over a megabyte is not');
file_put_contents($root . '/public' . $small['path'], 'other');
nq(str_contains($why(['image' => $small]), 'الصورة غير موجودة'), 'nor one that changed after it was chosen');
nq(str_contains(implode(' ', notifyProblems($db, $doc(['body' => $t(str_repeat('ع', 900), str_repeat('w', 220))]), notifyTarget($db, 'lesson:FND-01'))), 'أكبر من الحد'), 'nor a message larger than the provider takes');
$start = $at('2027-03-10T10:00');
$id = $make();
$p = notifyPreview($db, $owner, $id, ['mode' => 'now'], $start);
$db->exec("UPDATE academy_items SET published_revision = NULL WHERE id = 'FND-01'");
nqRefused(fn () => notifyApprove($db, $owner, $id, ['mode' => 'now'], $p['confirmation']['token'], $start), 'لم يعد منشورًا', 'a lesson withdrawn between the preview and the confirmation stops it, and says why');
$db->exec("UPDATE academy_items SET published_revision = 2 WHERE id = 'FND-01'");

$said = [];
$s = $send($make(), ['mode' => 'now'], $start);
notifyTick($db, $start, $fake('retry'));
notifyStop($db, $owner, (int) $runs($s)[0]['id'], $start + 10);
notifyTick($db, $start + 7200, $fake('accepted'));
nq(count($said) === 1 && $runs($s)[0]['status'] === 'stopped', 'a message stopped between two tries is not tried again');
// Stopped by another hand while its state still says that it is being sent.
$s = $send($make(), ['mode' => 'now'], $start += 86400);
notifyTick($db, $start, $fake('retry'));
$db->exec("UPDATE content_news SET state = 'stopped' WHERE id = " . (int) $runs($s)[0]['news_id']);
notifyTick($db, $start + 7200, $fake('accepted'));
nq(count($said) === 2 && $runs($s)[0]['status'] === 'stopped', 'and the message itself is asked before each try');

putenv('MADAR_NEWS_LIVE=1');
$s = $send($make(['audience' => 'live']), ['mode' => 'now'], $start += 86400);
notifyTick($db, $start, $fake('retry'));
putenv('MADAR_NEWS_LIVE');
notifyTick($db, $start + 7200, $fake('accepted'));
nq(count($said) === 3 && $runs($s)[0]['status'] === 'failed' && $runs($s)[0]['note'] !== '', 'sending to everyone, closed between two tries, stays closed');

$s = $send($make(), ['mode' => 'now'], $start += 86400);
$job = notifyClaim($db, $start, 'first');
notifyRecord($db, $job, ['state' => 'refused', 'ref' => '', 'why' => 'late answer'], 'second', $start);
nq($runs($s)[0]['status'] === 'sending' && $runs($s)[0]['note'] !== 'late answer', 'only the worker that holds a run writes its result');
notifyRecord($db, $job, ['state' => 'accepted', 'ref' => 'messages/9', 'why' => ''], 'first', $start);
nqRefused(fn () => notifyAgain($db, $owner, (int) $runs($s)[0]['id'], $start), 'لا يُعاد', 'what the provider took is not sent again');

$s = $send($make(), ['mode' => 'now'], $start += 86400);
for ($i = 1; $i <= NOTIFY_ATTEMPTS; $i++) { notifyTick($db, $start, $fake('retry')); $db->exec("UPDATE notify_runs SET next_run_at = $start WHERE status = 'sending'"); }
nq($runs($s)[0]['status'] === 'failed', 'the last try ends it at once, without waiting for another turn');

// ---- The app and the dashboard know the same places, kinds and sizes ----------------------------------------------------------------------
$mobile = dirname(__DIR__, 2) . '/apps/mobile';
$rules = (string) file_get_contents("$mobile/android/app/src/main/kotlin/com/abdulrahmanalsaeed/madaralhuda/ContentNewsRules.kt");
$links = (string) file_get_contents("$mobile/lib/app/deep_links.dart");
$paths = (string) file_get_contents("$mobile/lib/core/routing/app_routes.dart");
$roots = [];
preg_match('/const _linkable = \[(.*?)\];/s', $links, $m);
$value = static function (string $name) use (&$value, $paths): string { return preg_match("/String $name\\s*=\\s*'([^']*)'/", $paths, $x) === 1 ? preg_replace_callback('/\$\{?(\w+)\}?/', static fn (array $y): string => $value($y[1]), $x[1]) : '?'; };
preg_match_all('/AppRoutes\.(\w+)/', $m[1] ?? '', $names);
foreach ($names[1] as $n) $roots[] = $value($n);
nq(count($roots) > 10 && !in_array('?', $roots, true), 'the places a link may open are read from the app');
foreach (array_keys(notifyScreens($db)) as $route) {
    if (str_starts_with($route, '/library/s/')) continue;
    nq(str_contains($rules, '"' . $route . '"'), "the phone knows $route");
    nq(array_filter($roots, static fn (string $r): bool => $route === $r || str_starts_with($route, "$r/")) !== [], "the app opens $route from a notification");
}
foreach (NOTIFY_CATEGORIES as $id => $n) nq(str_contains((string) file_get_contents("$mobile/lib/core/content/content_news.dart"), "'$id': (ar: '$n[0]', en: '$n[1]')"), "the user can turn off $id under the same name");
echo "News campaign tests passed.\n";
