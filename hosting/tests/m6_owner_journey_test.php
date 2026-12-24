<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/*
 * M6-08: the whole of M6 on ONE store, over real HTTP and only through the forms the owner sees: a new Academy page in two languages up to its
 * button and the honest download page, the website's identity, a question, how a page looks in search, an article, all of it withdrawn and brought
 * back; a notification that opens a lesson, a series that is cancelled, a provider whose answers are not taken for arrival; two reports of one
 * problem and a suggestion, and a deletion request that fails and goes on. At the end every public answer is searched for what is private.
 * Synthetic data and a made-up provider: nothing leaves this computer.
 */
function jq(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1'] as $e) putenv($e);
putenv('MADAR_NEWS_LIVE'); putenv('MADAR_SUPPORT_RETENTION');
$site = new M4Site('m6journey');
$site->enrol();
$db = $site->db();
$web = "{$site->tmp}/site";
$source = dirname(__DIR__) . '/public-web';
mkdir("$web/madar-public/src/Catalog", 0700, true);
foreach (['index.php', 'app-page.php', 'site.css', ...array_map(static fn (string $f): string => substr($f, strlen($source) + 1), [...glob("$source/src/*.php"), ...glob("$source/src/Catalog/*.php")])] as $f) file_put_contents("$web/madar-public/$f", str_replace("\r\n", "\n", (string) file_get_contents("$source/$f")));
mkdir("$web/web-app");
foreach (['index.html', 'manifest.json'] as $f) file_put_contents("$web/web-app/$f", (string) file_get_contents(dirname(__DIR__, 2) . "/apps/mobile/web/$f"));
// The one rule of root.htaccess this server lacks: the app's own addresses. The rules themselves are tested by web_app_htaccess_test and on Apache.
file_put_contents("{$site->tmp}/router.php", '<?php $w = ' . var_export($web, true) . '; clearstatcache(); if (parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH) === "/home") { if (is_file("$w/.madar-identity-on")) require "$w/madar-public/app-page.php"; else readfile("$w/web-app/index.html"); return; } require "$w/madar-public/index.php";');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$pipes = [];
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $web, "{$site->tmp}/router.php"], [['pipe', 'r'], ['file', "{$site->tmp}/visitor.log", 'w'], ['file', "{$site->tmp}/visitor.log", 'a']], $pipes);
register_shutdown_function(static function () use ($server): void { proc_terminate($server); proc_close($server); });
for ($i = 0; $i < 50 && !($c = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
if ($c) fclose($c);

$public = [];   // every answer to someone who is not signed in
/** @return array{0: int, 1: string, 2: string} status, body, headers */
$visit = static function (string $path) use ($port, &$public): array {
    $body = (string) @file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20]]));
    preg_match('/ (\d{3})/', $http_response_header[0] ?? '', $m);
    $public[] = $body . implode("\n", $http_response_header ?? []);
    return [(int) ($m[1] ?? 0), $body, implode("\n", $http_response_header ?? [])];
};
$stranger = static function (string $query, ?array $json = null) use ($site, &$public): array {
    $owner = $site->signedIn();
    $body = $site->request($query, $json === null ? null : json_encode($json, JSON_UNESCAPED_UNICODE), $json === null ? [] : ['Content-Type: application/json']);
    $public[] = $body . implode("\n", $site->headers);
    $out = [$site->status, $body];
    $site->signedIn($owner);
    return $out;
};
$fill = static function (array $form, array $values): array {
    foreach ($form[1] as &$f) if (array_key_exists($f[0], $values)) { $f[1] = $values[$f[0]]; unset($values[$f[0]]); }
    unset($f);
    foreach ($values as $k => $v) foreach ((array) $v as $x) $form[1][] = [$k, (string) $x];
    return $form;
};
$form = static fn (string $html, string ...$needles): array => M4Site::form($html, ...$needles) ?? throw new RuntimeException('FAILED: no form ' . implode(' ', $needles) . "\n" . $site->complaints() . mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~.*<main~s', '', $html)))), 0, 500));
$post = static function (array $form, string $what) use ($site): void { $site->send(...$form); jq($site->status === 303, "$what: {$site->status} " . $site->complaints() . mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~.*<main~s', '', $site->last)))), 0, 400)); };
$go = static function (string $record, string ...$more) use ($site, $form, $post): string {
    $shown = $site->send(...$form($site->get("section=site&record=$record"), 'value="site_preview"', ...$more));
    $post($form($shown, 'value="site_publish"'), "publish $record");
    return $shown;
};
$pages = static fn (): string => $visit('/sitemap-site.pages.xml')[1];
$back = 'name="mode" value="withdraw"';

// ---- What was there before M6: an article and a lesson
$post($form($site->get('section=site'), 'value="site_page_save"'), 'the front page is saved');
$t = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
$kept = json_decode((string) $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn(), true);
$kept['library']['articles'] = [['id' => 'patience', 'categoryId' => $kept['library']['articleCategories'][0]['id'], 'title' => $t('الصبر', 'Patience'), 'description' => $t('وصف', 'About'), 'body' => $t('نص المقال', 'The text of it'), 'references' => $t('مرجع', 'A reference'), 'source' => '']];
$db->prepare('UPDATE library SET published = ?, draft = ?')->execute(array_fill(0, 2, json_encode($kept, JSON_UNESCAPED_UNICODE)));
$site->get('section=academy');
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
define('ROOT', $web);
error_reporting(E_ALL & ~E_WARNING);   // the dashboard names its own folder; this one was named first
foreach (['hadith-package', 'hadith-agent', 'content', 'sections', 'library-media', 'storage', 'account', 'governance', 'manage', 'm3', 'academy-storage', 'news-campaigns', 'reports'] as $file) require_once __DIR__ . "/../admin/$file.php";
error_reporting(E_ALL);
jq(ROOT === $web, 'the temporary folders');
academyMigrate($db);
$row = static function (string $table, array $values) use ($db): void {
    foreach ($db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $c) if ((int) $c['notnull'] === 1 && $c['dflt_value'] === null && !array_key_exists($c['name'], $values) && (int) $c['pk'] === 0) $values[$c['name']] = str_contains(strtoupper($c['type']), 'INT') ? 0 : '';
    $db->prepare("INSERT INTO $table(" . implode(',', array_keys($values)) . ') VALUES(' . implode(',', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
};
$row('academy_items', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'level' => 'FND', 'track' => 'AQD', 'published_revision' => 1]);
$row('academy_revisions', ['kind' => 'lesson', 'id' => 'FND-AQD-01', 'revision' => 1, 'body' => json_encode(['title' => $t('ما الإسلام؟', 'What is Islam?')], JSON_UNESCAPED_UNICODE)]);

// ---- 1. A new page about the Academy, to its button, and a download that is honest
$make = static function (string $template, string $slug) use ($site, $form, $fill, $post): string {
    $post($fill($form($site->get('section=site&record=pages'), 'value="site_page_new"'), ['template' => $template, 'slug' => $slug]), "a new page $slug");
    preg_match('/record=(p-[a-f0-9]{8})/', $site->target(), $m);
    return $m[1];
};
$shell = $visit('/home')[1];
$go('home');
$go('menus');
$post($form($site->send(...$form($site->get('section=site'), 'value="site_switch_preview"')), 'value="site_switch"'), 'the website is turned on');
$academy = $make('academy', 'learn');
$post($fill($form($site->get("section=site&record=$academy"), 'value="site_page_save"'), ['title_ar' => 'أكاديمية مدار الهدى', 'title_en' => 'The Academy', 'description_en' => 'MARK-DRAFT']), 'its title');
jq($visit('/ar/learn/')[0] === 404 && !str_contains($pages(), '/learn/'), 'a draft has no address and is in no list');
$go($academy);
[$status, $ar] = $visit('/ar/learn/');
jq($status === 200 && str_contains($ar, 'أكاديمية مدار الهدى') && str_contains($ar, 'dir="rtl"') && str_contains($ar, 'href="/academy">ابدأ التعلم</a>') && $visit('/en/learn/')[0] === 200, 'the page in two languages, up to «start learning»');
$download = $make('download', 'download');
$go($download);
$dl = $visit('/en/download/')[1];
jq(str_contains($dl, 'Soon on Google Play') && !str_contains($dl, '.apk') && !str_contains($dl, 'play.google.com'), 'nothing to install yet, and it says so');

// ---- 2. The identity, a question and how the page looks in search; no new version of the app
$post($fill($form($site->get('section=site&record=identity'), 'value="site_identity_save"'), ['theme' => '#0a7755']), 'a colour');
$go('identity');
jq(str_contains($visit('/en/learn/')[1], 'content="#0A7755"') && str_contains($visit('/home')[1], '#0A7755') && !str_contains($shell, '#0A7755'), 'both fronts have it: the website and the app’s own page');
$post($fill($form($site->get('section=site&record=help&question=new'), 'value="site_question_save"'), ['title_ar' => 'هل يحتاج إنترنت؟', 'title_en' => 'Does it need the internet?', 'text_ar' => 'التطبيق يعمل من غيره.', 'text_en' => 'The app works without it.']), 'a question');
$go('help');
jq(str_contains($visit('/en/help/')[1], 'Does it need the internet?') && str_contains($visit('/en/help/')[1], '"FAQPage"'), 'the question, for people and for search');
$post($fill($form($site->get("section=site&record=search&page=$academy"), 'value="site_search_page"'), ['title_en' => 'Learn Islam step by step', 'title_ar' => 'تعلم الإسلام خطوة بخطوة', 'description_en' => 'Free lessons in order.', 'description_ar' => 'دروس مجانية مرتبة.']), 'its look in search');
$words = $form($site->get('section=site&record=search'), 'value="site_search_articles"');
$words[1] = array_values(array_filter($words[1], static fn (array $f): bool => !in_array($f[0], ['article[]', 'on', 'rights_ok', 'reference'], true)));
$post($fill($words, ['on' => '1', 'rights_ok' => '1', 'reference' => 'MARK-RIGHTS', 'article[]' => 'patience']), 'an article is confirmed');
jq($visit('/en/articles/patience/')[0] === 404, 'confirmed is not published');
$go('search');
jq(str_contains($visit('/en/learn/')[1], '<title>Learn Islam step by step') && str_contains($visit('/en/articles/patience/')[1], 'The text of it') && str_contains($visit('/en/articles/patience/')[1], '"@type":"Article"'), 'in the page itself, before any script');
jq(str_contains($pages(), '/en/learn/</loc>'), 'and the sitemap');

// ---- 3. Taken back, gone from every list, and brought back
$go($academy, $back);
jq($visit('/ar/learn/')[0] === 404 && $visit('/en/learn/')[0] === 404 && !str_contains($pages(), '/learn/') && !str_contains($visit('/en/')[1], 'href="/en/learn/"'), 'withdrawn: no address, no sitemap, no link to it');
$go($academy);
jq($visit('/en/learn/')[0] === 200 && str_contains($pages(), '/en/learn/</loc>'), 'and back at the same address');
$go('identity', $back);
jq(!str_contains($visit('/home')[1], '#0A7755') && $visit('/home')[1] === $shell, 'the built identity again, to the letter');

// ---- 4. Notifications: a lesson, a series that is cancelled, and answers that are not arrival
$new = static function (array $values) use ($site, $form, $fill, $post): string {
    $post($form($site->get('section=notifications'), 'value="ntf_new"'), 'a new message');
    preg_match('/message=([^&#]+)/', $site->target(), $m);
    $edit = $form($site->get('section=notifications&message=' . $m[1]), 'value="ntf_save"');
    $post($fill($edit, $values), 'its words');
    return $m[1];
};
$say = ['title_ar' => 'درس جديد', 'title_en' => 'A new lesson', 'body_ar' => 'ابدأ من هنا.', 'body_en' => 'Begin here.', 'category' => 'academy', 'target' => 'lesson:FND-AQD-01', 'audience' => 'dev'];
$approve = static function (string $id, array $when) use ($site, $form, $fill, $post): void {
    $f = $form($site->get("section=notifications&message=$id"), 'value="ntf_preview"');
    $f[1] = array_values(array_filter($f[1], static fn (array $x): bool => !isset($when[$x[0]])));
    $post($form($site->send(...$fill($f, $when)), 'value="ntf_send"'), 'after its preview');
};
$feed = static fn (string $form = '&v=2'): array => (array) json_decode($stranger("feed=content-news&channel=dev$form")[1], true);
$one = $new($say);
jq(!str_contains(json_encode($feed()), 'FND-AQD-01'), 'a draft reaches nobody');
$approve($one, ['mode' => 'now']);
$run = static fn (string $where = '1'): array => $db->query("SELECT * FROM notify_runs WHERE $where ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
if ($run()[0]['status'] === 'scheduled') notifyTick($db);
$got = json_encode($feed(), JSON_UNESCAPED_SLASHES);
jq(str_contains($got, '/academy/lesson/FND-AQD-01') && $run()[0]['status'] === 'feed', 'with no provider: it waits for phones that ask, and is not called sent: ' . $run()[0]['status'] . ' ' . substr((string) $got, 0, 300) . $site->complaints());
jq(($feed('')['items'][0]['route'] ?? '') === '/home', 'and versions before 9, which do not know a lesson by name, get a screen they know');
$two = $new(['title_ar' => 'تذكير الدرس'] + $say);
$soon = (new DateTimeImmutable('+1 day', new DateTimeZone('Africa/Cairo')));
$approve($two, ['mode' => 'repeat', 'start' => $soon->format('Y-m-d\TH:i'), 'every' => 'day', 'until' => $soon->modify('+4 days')->format('Y-m-d')]);
$waiting = $run("status = 'scheduled'");
jq(count($waiting) === 5, 'five times: ' . count($waiting));
$asked = [];
notifyTick($db, (int) end($waiting)['due_at'], static function (array $p) use (&$asked): array { $asked[] = $p; return ['state' => 'accepted', 'ref' => 'messages/1', 'why' => '']; });
jq(count($asked) === 1 && $run("due_at = " . end($waiting)['due_at'])[0]['status'] === 'accepted', 'accepted by the provider, once');
$record = $site->get('section=notifications');
jq(str_contains($record, 'قبله المزوّد') && !preg_match('/وصل إلى|تم التسليم|وصل للأجهزة/u', strip_tags($record)), 'and the page says accepted, not arrived');
$own = static fn (): string => hash('sha256', (string) json_encode($db->query('SELECT * FROM library')->fetchAll(PDO::FETCH_ASSOC)));   // where the starting points of the phone's own reminders are kept
$before = $own();
$post($form($record, 'value="ntf_cancel"', 'هذا الموعد'), 'one time is cancelled');
jq(count($run("status = 'scheduled'")) === 3, 'and the others stay');
$post($form($site->get('section=notifications'), 'value="ntf_cancel"', 'السلسلة'), 'then the rest of the series');
notifyTick($db, time() + 20 * 86400, static function (array $p) use (&$asked): array { $asked[] = $p; return ['state' => 'accepted', 'ref' => 'messages/2', 'why' => '']; });
jq($run("status = 'scheduled'") === [] && count($asked) === 1, 'nothing of a cancelled series goes out');
jq($own() === $before, 'and nothing about the phone’s own reminders has changed');
$db->exec("UPDATE academy_items SET published_revision = NULL WHERE id = 'FND-AQD-01'");
jq(!str_contains($site->get("section=notifications&message=$two"), '<option value="lesson:FND-AQD-01">'), 'a withdrawn lesson is not offered as a destination');

// ---- 5. Two reports of one problem, a suggestion, and a request to delete
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
$tell = static fn (array $d): array => (array) json_decode($stranger('report=1', $d + ['kind' => 'problem', 'app' => 'build 9'])[1], true);
$a = $tell(['message' => 'MARK-REPORT الصوت يقف', 'contact' => 'one@example.com', 'image' => $png]);
$b = $tell(['message' => 'التلاوة تقف وحدها', 'contact' => 'mark-person@example.com']);
$c = $tell(['kind' => 'suggestion', 'message' => 'خط أكبر في القراءة']);
$ask = $tell(['message' => "[Privacy request: account deletion]\nاحذفوا حسابي", 'contact' => 'mark-person@example.com', 'app' => 'Privacy website']);
$at = static fn (array $x): string => 'section=reports&ticket=' . str_replace('-', '', $x['ref']);
$count = static function () use ($site): array { preg_match('/(\d+) reports and suggestions about (\d+) subject/', strip_tags((string) preg_replace('~.*<main~s', '', $site->get('section=reports&tab=numbers&lang=en'))), $m); $site->get('section=reports&lang=ar'); return [(int) ($m[1] ?? 0), (int) ($m[2] ?? 0)]; };
$unique = static fn (): array => $db->query("SELECT COUNT(*) AS r, COUNT(DISTINCT COALESCE('i' || issue, 'r' || report)) AS p FROM support_tickets WHERE private = 0")->fetch(PDO::FETCH_NUM);
jq($count() === [3, 3], 'three reports, three subjects: ' . json_encode($count()));
$site->submit($at($a), ['value="sup_note"'], ['note' => 'MARK-NOTE']);
$site->submit($at($a), ['name="title"', 'value="sup_link"'], ['title' => 'MARK-ISSUE']);
$site->submit($at($b), ['name="issue"', 'value="sup_link"'], ['issue' => (string) $db->query('SELECT id FROM support_issues')->fetchColumn()]);
jq($count() === [3, 2] && array_map('intval', $unique()) === [3, 2], 'linked: still three reports, now two subjects');
$site->submit($at($b), ['value="sup_unlink"']);
jq($count() === [3, 3], 'unlinked: as it was');
$site->submit($at($a), ['value="sup_draft"'], ['reply' => 'وجدنا السبب.']);
$site->submit($at($a), ['value="sup_send"']);
$follow = static fn (array $x): array => $stranger('ticket=1', ['ref' => $x['ref'], 'code' => $x['code']]);
jq(str_contains($follow($a)[1], 'وجدنا السبب'), 'the sender reads the reply without an account');
$step = static function (string $name, string $state, array $more = []) use ($site, $form, $fill, $at, $ask): void {
    $f = $form($site->get($at($ask)), 'value="sup_step"', 'value="' . $name . '"');
    $f[1] = array_values(array_filter($f[1], static fn (array $x): bool => !isset($more[$x[0]]) && $x[0] !== 'state'));
    $site->send(...$fill($f, $more + ['state' => $state]));
};
$open = $site->get($at($ask));
jq(M4Site::form($open, 'value="sup_step"') === null, 'no step is offered before the account’s owner is known');
$note = $form($open, 'value="sup_note"');
foreach ($note[1] as &$f) if ($f[0] === 'action') $f[1] = 'sup_step';
unset($f);
$site->send(...$fill($note, ['step' => 'reports', 'state' => 'done', 'email' => 'mark-person@example.com']));
jq((int) $db->query('SELECT COUNT(*) FROM reports')->fetchColumn() === 4 && $site->status !== 303, 'and one sent by hand deletes nothing');
$site->submit($at($ask), ['name="why"'], ['why' => 'رد من بريد الحساب نفسه']);
$step('account', 'failed', ['note' => 'لم يستجب']);
$finish = M4Site::form($site->get($at($ask)), 'value="sup_finish"');
if ($finish !== null) $site->send(...$finish);
jq($db->query('SELECT finished_at FROM privacy_cases')->fetchColumn() === null, 'a failure keeps the request open');
foreach (['account' => [], 'progress' => [], 'reports' => ['email' => 'mark-person@example.com'], 'backups' => []] as $name => $more) $step($name, 'done', $more);
$site->submit($at($ask), ['value="sup_finish"']);
$left = json_encode([$db->query('SELECT * FROM reports')->fetchAll(), $db->query('SELECT * FROM support_events')->fetchAll(), $db->query('SELECT * FROM privacy_cases')->fetchAll()], JSON_UNESCAPED_UNICODE);
jq($db->query('SELECT finished_at FROM privacy_cases')->fetchColumn() !== null && !str_contains($left, 'mark-person') && str_contains($left, 'one@example.com'), 'finished: that person is gone from the dashboard, and nobody else');
jq(str_contains($left, '\"backups\":{\"state\":\"later\"') || str_contains(stripslashes($left), '"backups":{"state":"later"'), 'and the copies are written as remaining');

// ---- 6. What the public was ever given
foreach (['/', '/ar/', '/en/', '/robots.txt', '/sitemap.xml', '/ar/help/', '/ar/contact/', '/admin/?section=reports', '/ar/reports/', '/.madar-admin/library.sqlite3'] as $path) $visit($path);
foreach (['section=reports', $at($a), 'section=notifications', 'section=site', 'report_image=1'] as $q) $stranger($q);
$all = implode("\n", $public);
foreach (['MARK-NOTE', 'MARK-ISSUE', 'MARK-REPORT', 'MARK-RIGHTS', 'mark-person', 'one@example.com', $png, 'site_view='] as $mark) jq(!str_contains($all, $mark), "no public answer ever held $mark");
// robots.txt names no private address on purpose (Seo::robots): each closed page refuses for itself.
$door = $stranger('section=reports')[1];
jq(str_contains($door, '<meta name="robots" content="noindex, nofollow">') && !str_contains($door, 'MD-') && !str_contains($visit('/robots.txt')[1] . $visit('/sitemap.xml')[1] . $pages(), 'admin'), 'the dashboard asks for a sign-in, refuses search itself, and is named nowhere');
jq($site->complaints() === '' && !preg_match('/PHP (Fatal|Warning|Notice|Deprecated)/', (string) file_get_contents("{$site->tmp}/visitor.log")), 'no complaint: ' . $site->complaints());
echo "m6_owner_journey_test passed\n";
