<?php
declare(strict_types=1);

/* M6-03: landing pages the owner makes, their addresses, the academy and download sections, and pages that go out at a time. Synthetic SQLite only. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-pages-' . bin2hex(random_bytes(5));
mkdir("$root/public/uploads/m3", 0700, true);
mkdir("$root/.madar-admin", 0700, true);
define('ROOT', "$root/public");
register_shutdown_function(static function () use ($root): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($root);
});
require __DIR__ . '/hadith_support.php';
error_reporting(E_ALL & ~E_WARNING);   // storage.php names ROOT again; the temporary one above stays
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'publication-jobs', 'site-admin'] as $file) require_once __DIR__ . "/../admin/$file.php";
error_reporting(E_ALL);
use Madar\PublicWeb\{Shared, Site};

function sp(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function spRefused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { sp(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    sp(false, "$m (was accepted)");
}
sp(ROOT === "$root/public", 'the temporary folders');
putenv('MADAR_M6=1');
$db = hdb();
$db->exec('CREATE TABLE IF NOT EXISTS library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE IF NOT EXISTS publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT OR REPLACE INTO library(id, draft, revision, published) VALUES(1, ?, 1, ?)')->execute([encode(['schemaVersion' => 1]), encode(['schemaVersion' => 1])]);
$db->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, disabled INTEGER NOT NULL DEFAULT 0)");
$db->exec("INSERT OR IGNORE INTO users(id, username, role) VALUES(1, 'owner', 'owner')");
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
m4PreviewMigrate($db);
siteTables($db);
publicationTables($db);
$rev = static fn (string $id): int => siteRecord($db, $id)['revision'];
$edit = static fn (string $id, array $change): array => siteEdit($db, $owner, $id, $rev($id), static fn (array $d): array => $change + $d);
$publish = static function (string $id, string $mode = 'publish', ?int $now = null) use ($db, $owner): array {
    $p = sitePreview($db, $owner, $id, $mode, $now);
    sp($p['confirmation'] !== null, "$id: a confirmation is offered: " . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return siteConfirm($db, $owner, $id, $mode, $p['confirmation']['token'], $now);
};
$see = static fn (string $path): ?string => siteHtml($db, siteServed() ?? ['schema' => 1, 'pages' => [], 'menus' => []], $path);
$site = static fn (): Site => new Site(siteServed(), siteShared($db));
$why = static fn (string $id): string => implode(' ', sitePlan($db, $id)['problems']);

// ---- Making a page, and its address
spRefused(static fn () => siteCreate($db, $editor, 'x', 'blank'), 'صلاحيتك', 'only the owner makes pages');
spRefused(static fn () => siteCreate($db, $owner, '', 'blank'), 'اكتب عنوانًا', 'an address is needed');
foreach (['Bad Slug', '../admin', 'a--b', '-a', 'a_b', 'عربي', 'a/b', str_repeat('a', 61)] as $slug) spRefused(static fn () => siteCreate($db, $owner, $slug, 'blank'), 'بحروف إنجليزية', "the address $slug");
foreach (['quran', 'fiqh', 'privacy', 'en', 'admin', 'home'] as $slug) spRefused(static fn () => siteCreate($db, $owner, $slug, 'blank'), 'محجوز', "the address $slug belongs to the app");
spRefused(static fn () => siteCreate($db, $owner, 'x', 'nothing'), 'اختر بداية', 'a known beginning');
$a = siteCreate($db, $owner, 'academy', 'academy')['id'];
sp(preg_match('/^p-[a-f0-9]{8}$/', $a) === 1 && siteLive($db) === [] && siteServed() === null, 'a draft only');
spRefused(static fn () => siteCreate($db, $owner, 'academy', 'blank'), 'لصفحة أخرى', 'two pages never share an address');
$b = siteCreate($db, $owner, 'other', 'blank')['id'];
spRefused(static fn () => $edit($b, ['slug' => 'academy']), 'لصفحة أخرى', 'nor by a later change');
spRefused(static fn () => $edit('home', ['slug' => 'x']), 'الرئيسية ليس لها', 'Home stays at the root');
foreach (['كل صفحة تبدأ كاملة' => 'academy', 'download' => 'download'] as $m => $t) foreach (siteTemplate($t)['blocks'] as $block) foreach (['title'] as $f) sp($block[$f]['ar'] !== '' && $block[$f]['en'] !== '', "$m: both languages");
sp(str_contains($why($a), 'انشر الرئيسية أولًا'), 'Home comes first: ' . $why($a));
$publish('home');
sp(str_contains($why($b), 'الصفحة بلا أقسام'), 'an empty page is not published: ' . $why($b));

// ---- The academy section: from the academy's own published data, at the moment of the visit
$arb = static fn (string $l): array => json_decode((string) file_get_contents(dirname(__DIR__, 2) . "/apps/mobile/lib/core/localization/arb/app_$l.arb"), true);
foreach (['ar', 'en'] as $l) foreach (Shared::ACADEMY[$l] as $code => $name) sp(($arb($l)[(isset(ACADEMY_LEVELS[$code]) ? 'academyLevel' : 'academyTrack') . $code] ?? null) === $name, "the app's own name of $code in $l");
sp(array_keys(Shared::ACADEMY['ar']) === [...array_keys(ACADEMY_LEVELS), ...ACADEMY_SUBJECTS], 'every level and subject, in order');
sp(siteShared($db)->academy('ar') === [] && Shared::file(ROOT . '/none.sqlite3')->academy('ar') === [], 'no academy: nothing, and no failure');
sp(!str_contains((string) siteHtml($db, siteProjection($db, [$a => siteRecord($db, $a)['draft']]), '/ar/academy/'), 'المستويات والمواد'), 'the section is left out while its source has nothing');
sp(array_column(sitePreview($db, $owner, $a)['quiet'], 'ar') === ['المستويات والمواد'], 'and the owner is told which section that is');
academyMigrate($db);
$lesson = $db->prepare("INSERT INTO academy_items(kind, id, level, track, revision, published_revision, status, content_hash, updated_at, updated_by) VALUES('lesson', ?, ?, ?, 1, ?, ?, 'x', 0, 'x')");
foreach ([['L1', 'FND', 'AQD', 1], ['L2', 'FND', 'SAL', 1], ['L3', 'INT', 'AQD', null]] as [$id, $level, $track, $published]) $lesson->execute([$id, $level, $track, $published, $published === null ? 'draft' : 'published']);
sp(sitePreview($db, $owner, $a)['quiet'] === [], 'every section has something to show');
$publish($a);
$html = (string) $see('/ar/academy/');
sp(str_contains($html, 'المستوى التأسيسي') && str_contains($html, '<li>العقيدة</li><li>الصلاة</li>'), 'the level and its subjects');
sp(!str_contains($html, 'المستوى المتوسط') && !str_contains($html, 'الزكاة</li>'), 'and nothing without a published lesson');
sp(str_contains((string) $see('/en/academy/'), '<h3>Foundation</h3>') && str_contains($html, 'href="/academy">ابدأ التعلم</a>') && str_contains($html, '<details><summary>هل أحتاج إلى حساب؟'), 'in English, with its button and its questions');
$bytes = (string) file_get_contents(siteFolder() . '/live.json');
sp(!str_contains($bytes, 'التأسيسي'), 'the page holds no copy of the names');
$outline = ['schema' => 1, 'core' => ['levels' => ['FND' => ['title' => ['ar' => 'الأساس', 'en' => 'The base'], 'description' => ['ar' => 'بداية الطريق', 'en' => 'Where to begin']]], 'subjects' => ['SAL' => ['hidden' => true]], 'levelOrder' => ['INT', 'FND', 'ADV'], 'subjectOrder' => ACADEMY_SUBJECTS],
    'attached' => ['INT' => [['id' => 'X-SB-1', 'title' => ['ar' => 'مادة مضافة', 'en' => 'Added subject']]]], 'levels' => [['id' => 'X-LV-1', 'title' => ['ar' => 'مستوى <جديد>', 'en' => 'New level'], 'subjects' => [['id' => 'X-SB-2', 'title' => ['ar' => 'السيرة', 'en' => 'Seerah']]]]]];
$put = $db->prepare("INSERT INTO academy_catalog_versions(status, outline, outline_hash, pins, source, published_at, published_by) VALUES(?, ?, ?, '{}', NULL, 0, 'x')");
$secret = $outline; $secret['core']['levels']['FND']['title']['ar'] = 'اسم-سري';
$put->execute(['archived', json_encode($secret), 'a']);
$put->execute(['published', json_encode($outline), 'b']);
$html = (string) $see('/ar/academy/');
sp(str_contains($html, '<h3>الأساس</h3><p>بداية الطريق</p>') && !str_contains($html, 'التأسيسي') && !str_contains($html, '<li>الصلاة</li>') && !str_contains($html, 'اسم-سري'), 'a new name in the academy shows at the next visit, without touching the page');
sp(strpos($html, 'المستوى المتوسط') < strpos($html, 'الأساس</h3>') && str_contains($html, '<li>مادة مضافة</li>') && str_contains($html, 'مستوى &lt;جديد&gt;') && str_contains($html, '<li>السيرة</li>'), 'its order, added subjects and new levels');
sp(file_get_contents(siteFolder() . '/live.json') === $bytes, 'and the published page is the same file');
$block = static fn (array $d): array => siteBlockChange($d, 'levels', static fn (array $x): array => ['subjects' => false] + $x);
siteEdit($db, $owner, $a, $rev($a), $block);
sp(!str_contains((string) siteHtml($db, siteProjection($db, [$a => siteRecord($db, $a)['draft']]), '/ar/academy/'), 'مادة مضافة'), 'levels alone, when asked');

// ---- Moving a page
$edit($a, ['slug' => 'learn']);
sp($see('/ar/academy/') !== null && $see('/ar/learn/') === null, 'a draft moves nothing');
$publish($a);
sp($see('/ar/academy/') === null && $see('/ar/learn/') !== null && $site()->redirect('/ar/academy/') === '/ar/learn/' && $site()->redirect('/en/academy') === '/en/learn/' && $site()->redirect('/ar/none/') === null, 'the old address leads to the new one');
spRefused(static fn () => $edit($b, ['slug' => 'academy']), 'لصفحة أخرى', 'an address that led somewhere never leads elsewhere');
$edit($a, ['slug' => 'study']); $publish($a);
sp($site()->redirect('/ar/academy/') === '/ar/study/' && $site()->redirect('/ar/learn/') === '/ar/study/', 'every earlier address goes straight to the last one');
$edit($a, ['slug' => 'academy']); $publish($a);
sp($see('/ar/academy/') !== null && $site()->redirect('/ar/academy/') === null && $site()->redirect('/ar/learn/') === '/ar/academy/', 'and back, with no loop');
$edit($a, ['locales' => ['ar']]); $publish($a);
sp($see('/en/academy/') === null && $site()->redirect('/en/learn/') === null && !str_contains((string) $see('/ar/academy/'), 'hreflang="en"'), 'one language: the other has no page and no link');

// ---- Links to a page, and withdrawing it
$edit('menus', ['header' => [['id' => 'm-a', 'target' => "page:$a", 'label' => ['ar' => 'تعلّم', 'en' => 'Learn'], 'style' => 'link', 'hidden' => false]]]);
sp(str_contains($why('menus'), 'ليست بكل لغات'), 'a menu in two languages needs a page in two: ' . $why('menus'));
$edit($a, ['locales' => ['ar', 'en']]); $publish($a); $publish('menus');
sp(str_contains((string) $see('/ar/'), 'href="/ar/academy/"'), 'the menu leads to it');
$p = sitePreview($db, $owner, $a, 'withdraw');
sp($p['linked'] === ['menus'], 'the owner is told what leads to it');
siteConfirm($db, $owner, $a, 'withdraw', $p['confirmation']['token']);
sp($see('/ar/academy/') === null && $site()->redirect('/ar/learn/') === null && !str_contains((string) $see('/ar/'), '/ar/academy/') && !in_array('/ar/academy/', iterator_to_array($site()->sitemapPaths('pages'), false), true), 'gone from its address, its old ones, the menu and the sitemap');
spRefused(static fn () => siteDiscard($db, $owner, $a, $rev($a)), 'اسحبها', 'a page that was published is never deleted');
spRefused(static fn () => siteDiscard($db, $owner, 'home', $rev('home')), 'لا يُحذف', 'nor Home');
$versions = siteVersions($db, $a);
siteRestore($db, $owner, $a, $rev($a), (int) end($versions)['id']);
$publish($a);
sp(str_contains((string) $see('/ar/academy/'), 'مادة مضافة'), 'an earlier version comes back');
$copy = siteCreate($db, $owner, 'academy-two', 'blank', $a);
sp($copy['draft']['title']['ar'] === 'أكاديمية مدار الهدى — نسخة' && array_column($copy['draft']['blocks'], 'id') === array_column(siteRecord($db, $a)['draft']['blocks'], 'id'), 'a copy is a page of its own');
spRefused(static fn () => siteDiscard($db, $owner, $copy['id'], 0), 'تغيّرت المسودة', 'a list opened earlier deletes nothing');
siteDiscard($db, $owner, $copy['id'], 1);
spRefused(static fn () => siteRecord($db, $copy['id']), 'غير موجودة', 'a draft nobody saw is deleted');
siteCreate($db, $owner, 'academy-two', 'about');

// ---- Getting the app
$d = siteCreate($db, $owner, 'download', 'download')['id'];
sp($site()->href('site:/download/', 'ar') === '/download/', 'the old page until there is a new one');
$publish($d);
$html = (string) $see('/ar/download/');
sp(str_contains($html, 'قريبًا على Google Play') && str_contains($html, 'href="/home">افتح من المتصفح') && !str_contains($html, 'play.google.com') && $site()->href('site:/download/', 'en') === '/en/download/', 'soon, and the browser');
siteEdit($db, $owner, 'downloads', 0, static fn (): array => ['play' => true, 'url' => 'https://example.com/dev.apk', 'channel' => 'dev']);
sp(siteRecord($db, 'downloads')['draft'] === ['play' => true], 'nothing but yes or no is kept: a file, a channel or an address has no place to be written');
$publish('downloads');
sp(str_contains((string) $see('/en/download/'), 'href="https://play.google.com/store/apps/details?id=com.abdulrahmanalsaeed.madaralhuda">Get it on Google Play'), 'open to everyone');
sp(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/apps/mobile/android/app/build.gradle.kts'), 'applicationId = "com.abdulrahmanalsaeed.madaralhuda"'), 'and it is this app');
$edit('downloads', ['play' => false]); $publish('downloads');
sp(str_contains((string) $see('/en/download/'), 'Soon on Google Play') && !str_contains((string) $see('/en/download/'), 'play.google.com'), 'and back to soon');
foreach (['web/index.html', 'web/app/index.html'] as $f) sp(!preg_match('/apk=|updates=|dev-latest/', (string) file_get_contents(__DIR__ . "/../$f")), "$f offers no test version");

// ---- A page at a time
$t = 1893456000;   // 2030-01-01 02:00 in Cairo
$job = static fn (string $id): array => $db->query("SELECT * FROM publication_jobs WHERE id = '$id'")->fetch(PDO::FETCH_ASSOC);
$schedule = static function (string $id, string $start, string $end = '') use ($db, $owner, $t): string {
    $when = ['start' => $start, 'end' => $end];
    $p = sitePreview($db, $owner, $id, 'publish', $t, $when);
    sp($p['confirmation'] !== null, "a schedule for $id: " . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    spRefused(static fn () => siteConfirm($db, $owner, $id, 'publish', $p['confirmation']['token'], $t), 'المعاينة', 'a yes to a time is not a yes to now');
    $p = sitePreview($db, $owner, $id, 'publish', $t, $when);
    return siteConfirm($db, $owner, $id, 'publish', $p['confirmation']['token'], $t, $when)['job'];
};
$r = siteCreate($db, $owner, 'ramadan', 'about')['id'];
$text = static fn (string $ar): array => ['description' => ['ar' => 'وصف', 'en' => 'About'], 'blocks' => [['id' => 'start', 'type' => 'text', 'title' => ['ar' => $ar, 'en' => 'Ramadan'], 'text' => ['ar' => 'نص', 'en' => 'Text']]]];
$edit($r, $text('خطة رمضان'));
spRefused(static fn () => sitePlan($db, $r, 'publish', ['start' => '2029-12-31T10:00'], $t), 'فات', 'a time that passed');
spRefused(static fn () => sitePlan($db, $r, 'publish', ['start' => '2030-01-02T10:00', 'end' => '2030-01-02T10:01'], $t), 'خمس دقائق', 'an end after its start');
spRefused(static fn () => sitePlan($db, 'menus', 'publish', ['start' => '2030-01-02T10:00'], $t), 'لصفحات الموقع فقط', 'pages only');
$j = $schedule($r, '2030-01-02T10:00', '2030-01-03T10:00');
$edit($r, $text('تعديل بعد الموافقة'));
sp(str_contains($why($r), 'موعد نشر مفتوح') && $see('/ar/ramadan/') === null && str_contains(encode(publicationHold($db, ['a' => 1], null)), '"a":1'), 'it waits, unseen, and the library is not asked about it');
publicationTick($db, $t + 60);
sp($see('/ar/ramadan/') === null && $job($j)['status'] === 'scheduled', 'not before its time');
[$start, $end] = [(int) $job($j)['start_at'], (int) $job($j)['end_at']];
putenv('MADAR_M6'); publicationTick($db, $start + 30);
sp($job($j)['status'] === 'scheduled' && str_contains($job($j)['result'], 'MADAR_M6'), 'a worker without the switch waits and says why');
putenv('MADAR_M6=1');
publicationTick($db, $start + 60); publicationTick($db, $start + 61);
sp(str_contains((string) $see('/ar/ramadan/'), 'خطة رمضان') && !str_contains((string) $see('/ar/ramadan/'), 'تعديل بعد') && $job($j)['status'] === 'live' && count(siteVersions($db, $r)) === 1 && siteServedRight($db), 'the page that was approved, once');
publicationTick($db, $end);
sp($see('/ar/ramadan/') === null && $job($j)['status'] === 'ended', 'and gone at its end');
$edit($a, ['title' => ['ar' => 'أكاديمية رمضان', 'en' => 'Ramadan academy']]);
$j = $schedule($a, '2030-01-05T10:00', '2030-01-06T10:00');
publicationTick($db, (int) $job($j)['start_at']);
sp(siteLive($db)[$a]['body']['title']['ar'] === 'أكاديمية رمضان', 'a page already published changes at its time');
$stop = publicationStopPreview($db, $owner, $j, $t + 5 * 86400);
sp($stop['now']['blocks'] !== [] && $stop['after']['title']['ar'] === 'أكاديمية مدار الهدى', 'stopping shows what comes back');
publicationStop($db, $owner, $j, $stop['confirmation']['token'], $t + 5 * 86400);
sp($see('/ar/academy/') !== null && siteLive($db)[$a]['body']['title']['ar'] === 'أكاديمية مدار الهدى' && $job($j)['status'] === 'ended', 'stopped by the owner: the page from before');
$edit($r, $text('ثالث'));
$j = $schedule($r, '2030-01-07T10:00');
$db->exec('UPDATE users SET disabled = 1 WHERE id = 1');
publicationTick($db, (int) $job($j)['start_at']);
sp($job($j)['status'] === 'blocked' && $see('/ar/ramadan/') === null, 'an account that is no longer active publishes nothing');
$db->exec('UPDATE users SET disabled = 0 WHERE id = 1');
$j = $schedule($r, '2030-01-08T10:00');
publicationCancel($db, $owner, $j, $t);
publicationTick($db, $t + 8 * 86400);
sp($see('/ar/ramadan/') === null && siteJob($db, $r) === null, 'cancelled: nothing');
$j = $schedule($r, '2030-01-08T12:00');
sitePut($db, $r, ['slug' => 'ramadan'] + siteRecord($db, $a)['draft'], 'user:1', $t, 0);
publicationTick($db, (int) $job($j)['start_at']);
sp($job($j)['status'] === 'blocked' && str_contains($job($j)['result'], 'تغيّر المنشور') && siteLive($db)[$r]['body']['title']['ar'] === 'أكاديمية رمضان', 'what visitors have changed since the yes: it does not go out');
sitePut($db, $r, null, 'user:1', $t, 0);
$j = $schedule($r, '2030-01-09T10:00');
$home = siteLive($db)['home'];
$db->exec("DELETE FROM site_live WHERE record = 'home'");
publicationTick($db, (int) $job($j)['start_at']);
sp($job($j)['status'] === 'blocked' && str_contains($job($j)['result'], 'الرئيسية'), 'the rules are asked again at the moment itself');
$db->prepare('INSERT INTO site_live(record, version, first_at, at) VALUES(?, ?, ?, ?)')->execute(['home', $home['version'], $home['first_at'], $home['at']]);
$j = $schedule($r, '2030-01-10T10:00', '2030-01-11T10:00');
publicationTick($db, (int) $job($j)['start_at']);
sitePut($db, $r, siteRecord($db, $a)['draft'], 'user:1', $t, 0);
publicationTick($db, (int) $job($j)['end_at']);
sp($job($j)['status'] === 'ended' && str_contains($job($j)['result'], 'تُركت كما هي') && siteLive($db)[$r]['body']['slug'] === 'academy', 'a page changed meanwhile is left alone');
echo "landing pages, addresses, the academy and download sections, and scheduled pages passed\n";
