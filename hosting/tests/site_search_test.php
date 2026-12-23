<?php
declare(strict_types=1);

/* M6-05: what search engines are given: pages listed, kept out or not there at all, articles by confirmed words, facts with their sources, the sitemap and robots.txt. Synthetic SQLite only. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-search-' . bin2hex(random_bytes(5));
mkdir("$root/public/uploads/m3", 0700, true);
mkdir("$root/.madar-admin", 0700, true);
define('ROOT', "$root/public");
register_shutdown_function(static function () use ($root): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($root);
});
require __DIR__ . '/hadith_support.php';
error_reporting(E_ALL & ~E_WARNING);   // storage.php names ROOT again; the temporary one above stays
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'reports', 'publication-jobs', 'publication-admin', 'site-admin'] as $file) require_once __DIR__ . "/../admin/$file.php";
error_reporting(E_ALL);
use Madar\PublicWeb\{Seo, Site};

function sq(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function sqRefused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { sq(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    sq(false, "$m (was accepted)");
}
// The two helpers of the dashboard's own page that the screens draw with.
function e(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; }
sq(ROOT === "$root/public", 'the temporary folders');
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
    sq($p['confirmation'] !== null, "$id: a confirmation is offered: " . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return siteConfirm($db, $owner, $id, $mode, $p['confirmation']['token'], $now);
};
$see = static fn (string $path): ?string => siteHtml($db, siteServed() ?? ['schema' => 1, 'pages' => [], 'menus' => []], $path);
$site = static fn (): Site => new Site(siteServed(), siteShared($db));
$why = static fn (string $id): string => implode(' ', sitePlan($db, $id)['problems']);

$t = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
$db->exec('CREATE TABLE IF NOT EXISTS admin_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
$library = static function (array $articles, array $more = []) use ($db): void {
    $db->prepare('UPDATE library SET published = ?, draft = ?')->execute([$json = encode(['schemaVersion' => 1, 'library' => ['articles' => $articles, 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1]] + $more), $json]);
};
require_once __DIR__ . '/../admin/articles-model.php';
$category = articleDefaultCategories()[0]['id'];
$article = static fn (string $id, array $more = []): array => $more + ['id' => $id, 'categoryId' => $category, 'title' => $t("مقال $id", "Article $id"), 'description' => $t("وصف $id", "About $id"), 'body' => $t("نص $id", "Body of $id"), 'references' => $t("مرجع $id", "Reference of $id"), 'source' => ''];
$map = static fn (): array => array_map(static fn (string $u): string => substr($u, strlen(Seo::ORIGIN)), siteSearchMap($db, siteServed())['urls']);
$rowOf = static fn (string $id): array => array_column(siteSearchRows($db, siteProjection($db), siteLive($db)['search']['body'] ?? siteSearchStart()), null, 'id')[$id];
$pages = static fn (array $rows): array => ['pages' => $rows];
$one = static fn (bool $hide = false, string $reason = '', array $title = ['ar' => '', 'en' => ''], array $description = ['ar' => '', 'en' => '']): array => compact('hide', 'reason', 'title', 'description');

// ---- Drafts, times, publication and withdrawal, before any search record
$library([$article('one'), $article('two')]);
$about = siteCreate($db, $owner, 'about-us', 'about')['id'];
$edit($about, ['description' => $t('وصف التعريف', 'About text'), 'title' => $t('DRAFT-MARK عنوان', 'DRAFT-MARK title'), 'blocks' => [['id' => 'a', 'type' => 'text', 'hidden' => false, 'title' => $t('أ', 'A'), 'text' => $t('نص', 'Text'), 'buttons' => []]]]);
$publish('home');
sq($map() === ['/ar/', '/en/'] && $rowOf($about)['state'] === 'private' && str_contains($rowOf($about)['why'], 'مسودة') && $see('/ar/about-us/') === null, 'a draft is in no map and at no address');
sq(!str_contains((string) json_encode(siteServed(), JSON_UNESCAPED_UNICODE), 'DRAFT-MARK'), 'nor anywhere in the file the website reads');
$soon = publicationLocal(time() + 7200);
$p = sitePreview($db, $owner, $about, 'publish', null, ['start' => $soon, 'end' => '']);
siteConfirm($db, $owner, $about, 'publish', $p['confirmation']['token'], null, ['start' => $soon, 'end' => '']);
sq($map() === ['/ar/', '/en/'] && str_contains($rowOf($about)['why'], 'موعد') && $see('/ar/about-us/') === null && !str_contains((string) json_encode(siteServed(), JSON_UNESCAPED_UNICODE), 'DRAFT-MARK'), 'nor is one that waits for its time');
$job = siteJob($db, $about);
$db->prepare("UPDATE publication_jobs SET status = 'cancelled' WHERE id = ?")->execute([$job['id']]);
$publish($about);
sq($map() === ['/ar/', '/en/', '/ar/about-us/', '/en/about-us/'] && $rowOf($about)['state'] === 'listed', 'published: listed in both languages');
$card = siteSearchCard($db, siteServed(), '/ar/about-us/');
sq($card['robots'] === 'index,follow' && $card['canonical'] === Seo::ORIGIN . '/ar/about-us/' && array_keys($card['alternates']) === ['ar', 'en'], 'its address, its languages and its state');

// ---- Kept out by the owner, and let in again
sq(siteSearchMap($db, siteServed())['robots'] === "User-agent: *\nDisallow:\n\nUser-agent: GPTBot\nDisallow: /\n\nUser-agent: Google-Extended\nDisallow: /\n\nSitemap: " . Seo::ORIGIN . "/sitemap.xml\n", 'training is refused until the owner allows it');
$edit('search', $pages([$about => $one(true)]));
sq(str_contains($why('search'), 'اكتب سبب استبعاد'), 'a reason is needed');
$edit('search', $pages([$about => $one(true, 'سبب REASON-MARK')]));
sq($rowOf($about)['state'] === 'listed' && count($map()) === 4, 'a saved draft changes nothing');
$p = sitePreview($db, $owner, 'search');
ob_start(); siteSearchReview($db, $p); $review = ob_get_clean();
sq(str_contains($review, 'تخرج من خريطة الموقع (2)') && str_contains($review, '/ar/about-us/'), 'the preview names what leaves the map');
$publish('search');
$html = $see('/ar/about-us/');
sq($map() === ['/ar/', '/en/'] && $html !== null && str_contains($html, '<meta name="robots" content="noindex,follow">') && !str_contains($html, 'hreflang="en" href="' . Seo::ORIGIN) && $rowOf($about)['state'] === 'excluded', 'open, not indexed, in no map, and no language points to it');
sq(str_contains($rowOf($about)['why'], 'REASON-MARK') && !str_contains((string) json_encode(siteServed(), JSON_UNESCAPED_UNICODE), 'REASON-MARK'), 'the reason is the owner’s, not the website’s');
$edit('search', $pages([$about => $one(false, '', $t('عنوان البحث', 'Search <title>'), $t('وصف البحث', 'Search text'))]));
$publish('search');
$card = siteSearchCard($db, siteServed(), '/en/about-us/');
sq(count($map()) === 4 && $card['title'] === 'Search <title> · Madar Al-Huda' && $card['description'] === 'Search text' && str_contains((string) $see('/en/about-us/'), '>A</h1>') && !str_contains((string) $see('/en/about-us/'), 'Search <title>'), 'let in again, with its own line for search; the page itself keeps its words');
$edit('search', $pages([$about => $one(false, '', $t('عنوان البحث', ''))]));
sq(siteRecord($db, 'search')['draft']['pages'][$about]['title']['ar'] === 'عنوان البحث', 'a title without a description is kept');
sq(str_contains($why('search'), 'الإنجليزية'), 'a line for search is in every language of the page');
$edit('search', $pages([]));
// Publication comes before the choice: a page withdrawn is gone whatever this record says.
$publish('search');
$publish($about, 'withdraw');
sq($map() === ['/ar/', '/en/'] && $see('/ar/about-us/') === null && str_contains($rowOf($about)['why'], 'سُحبت') && !str_contains((string) json_encode(siteServed(), JSON_UNESCAPED_UNICODE), 'DRAFT-MARK'), 'withdrawn: no address, no map, no trace in the file');
sqRefused(static fn () => $edit('search', $pages(['menus' => $one(true, 'x')])), 'ليست من صفحات الموقع', 'only pages');
sqRefused(static fn () => $edit('search', $pages([$about => $one(false, '', $t(str_repeat('ا', 71), 'x'))])), 'أطول', 'a title for search has a limit');
sqRefused(static fn () => siteEdit($db, $editor, 'search', $rev('search'), static fn (array $d): array => $d), 'صلاحيتك', 'the owner only');

// ---- Articles: by confirmed words only
sq(array_keys(siteSearchArticles($db)) === ['one', 'two'], 'the app’s published articles');
$confirm = static fn (array $ids, bool $on = true, string $reference = 'RIGHTS-MARK'): array => siteEdit($db, $owner, 'search', $rev('search'), static fn (array $d): array => siteSearchConfirmArticles($db, $d, $ids, $on, $reference));
$confirm(['one'], true, '');
sq(str_contains($why('search'), 'مرجع حق النشر'), 'the rights have a reference');
$confirm([]);
sq(str_contains($why('search'), 'لم تؤكد أي مقال'), 'an empty list opens nothing');
sqRefused(static fn () => $confirm(['three']), 'تغيّرت قائمة المقالات', 'an article that is not there');
$confirm(['one']);
sq($see('/ar/articles/one/') === null, 'confirmed in the draft is not published');
$publish('search');
$html = (string) $see('/ar/articles/one/');
sq(str_contains($html, '<h1>مقال one</h1>') && str_contains($html, 'نص one') && str_contains($html, 'مرجع one') && str_contains($html, '"@type":"Article"') && $see('/ar/articles/two/') === null, 'the confirmed one has a page with its references, the other none');
sq($map() === ['/ar/', '/en/', '/ar/articles/one/', '/en/articles/one/', '/ar/articles/', '/en/articles/'] && str_contains((string) $see('/en/articles/'), 'href="/en/articles/one/"') && !str_contains((string) $see('/en/articles/'), 'Article two'), 'in the map with their list');
sq(!str_contains((string) json_encode(siteServed()), 'RIGHTS-MARK') && !str_contains($html, 'RIGHTS-MARK'), 'the reference is private');
sq(siteSearchArticlePage($db, 'one', 'ar') === Seo::ORIGIN . '/ar/articles/one/' && siteSearchArticlePage($db, 'two', 'ar') === null, 'the older share page knows its one address');
$library([$article('one', ['body' => $t('نص CHANGED', 'Body of one')]), $article('two')]);
sq($see('/ar/articles/one/') === null && $see('/en/articles/one/') !== null && !in_array('/ar/articles/one/', $map(), true) && siteSearchArticleStates($db, siteLive($db)['search']['body']['articles']['entries'])['rows']['one']['state'] === 'changed', 'changed words lose their page until they are confirmed; the other language keeps its own');
$library([$article('one', ['lifecycle' => ['state' => 'withdrawn']]), $article('two')]);
sq($see('/en/articles/one/') === null && $map() === ['/ar/', '/en/'], 'withdrawn from the app: gone from the website at once');
// The app's own rules come before the confirmation: an article that waits for its day, or a language switched off, is confirmed and still closed.
$library([$article('one', ['lifecycle' => ['state' => 'approved', 'notBefore' => time() + 3600]]), $article('two')]);
sq($see('/ar/articles/one/') === null && $map() === ['/ar/', '/en/'], 'an article that waits for its day has no page yet');
$library([$article('one', ['lifecycle' => ['state' => 'approved', 'notBefore' => time() - 5, 'locales' => ['ar' => true, 'en' => false]]]), $article('two')]);
sq($see('/en/articles/one/') === null && !in_array('/en/articles/one/', $map(), true), 'nor has the language that is switched off');
$library([$article('one'), $article('two')], ['appearance' => ['sections' => [['id' => 'articles', 'visible' => false]]]]);
sq($see('/ar/articles/one/') === null, 'the section hidden in the app has no pages here');
$library([$article('one'), $article('two')]);
$menus = siteRecord($db, 'menus')['draft'];
$menus['footer'][] = ['id' => 'm-art', 'target' => 'site:/articles/', 'label' => $t('', ''), 'style' => 'link', 'hidden' => false];
$edit('menus', $menus);
sq(!str_contains($why('menus'), 'المقالات') && $see('/ar/articles/one/') !== null, 'a menu may lead to the articles once they are open');
$confirm(['one'], false);
$publish('search');
sq($see('/ar/articles/one/') === null && $map() === ['/ar/', '/en/'] && str_contains($why('menus'), 'رابط للمقالات قبل فتحها'), 'closed again: no page, no map, and a menu may not lead there');

// ---- Crawlers and fiqh
siteEdit($db, $owner, 'search', $rev('search'), static fn (array $d): array => ['crawlers' => ['GPTBot' => true, 'Other' => true], 'fiqh' => ['on' => true, 'reference' => '']] + $d);
sq(str_contains($why('search'), 'الفقه المقارن'), 'fiqh needs its reference too');
siteEdit($db, $owner, 'search', $rev('search'), static fn (array $d): array => ['fiqh' => ['on' => true, 'reference' => 'FIQH-MARK']] + $d);
$publish('search');
$now = siteSearchMap($db, siteServed());
sq(!str_contains($now['robots'], 'GPTBot') && str_contains($now['robots'], 'Google-Extended') && !isset(siteServed()['crawlers']['Other']), 'one crawler allowed, the other still refused');
sq($now['others'] === [] && siteServed()['fiqh'] === true && !str_contains((string) json_encode(siteServed()), 'FIQH-MARK'), 'fiqh that is closed in the app is in no map');
$db->exec("CREATE TABLE IF NOT EXISTS fiqh_settings(key TEXT PRIMARY KEY, body TEXT)");
$db->exec("INSERT OR REPLACE INTO fiqh_settings(key, body) VALUES('public_enabled', 'true')");
sq(siteSearchMap($db, array_diff_key(siteServed(), ['fiqh' => 1]))['others'] === [], 'open in the app is not enough: the owner’s choice is needed too');
sq(siteSearchMap($db, siteServed())['others'] === ['https://quran.abdulrahmanalsaeed.com/admin/fiqh/sitemap.xml'], 'and joins it when it is open');

// ---- Facts: visible, true, and each with its source
$edit('contact', ['methods' => [...siteRecord($db, 'contact')['draft']['methods'], ['id' => 'w-mail', 'type' => 'email', 'address' => 'hello@madar-contact.com', 'label' => $t('بريد', 'Mail'), 'note' => $t('', ''), 'down' => false, 'hidden' => false],
    ['id' => 'w-down', 'type' => 'link', 'address' => 'https://example.org/broken', 'label' => $t('رابط', 'Link'), 'note' => $t('', ''), 'down' => true, 'hidden' => false], ['id' => 'w-link', 'type' => 'link', 'address' => 'https://example.org/madar', 'label' => $t('رابط', 'Link'), 'note' => $t('', ''), 'down' => false, 'hidden' => false]]]);
foreach (['help', 'contact'] as $id) $publish($id);
$download = siteCreate($db, $owner, 'download', 'download')['id'];
$publish($download);
$graph = static fn (string $path): array => siteSearchCard($db, siteServed(), $path)['graph'];
$help = $graph('/en/help/')[0];
sq($help['@type'] === 'FAQPage' && $help['mainEntity'] !== [] && str_contains((string) $see('/en/help/'), htmlspecialchars($help['mainEntity'][0]['name'], ENT_QUOTES)), 'the questions of the help page, as it shows them');
$organization = array_column($graph('/ar/'), null, '@type')['Organization'];
sq($organization['email'] === 'hello@madar-contact.com' && $organization['sameAs'] === ['https://example.org/madar'], 'the ways to reach us, without the one out of order');
sq($graph('/en/contact/')[0]['@type'] === 'ContactPage', 'the contact page');
$app = $graph('/en/download/')[0]['mainEntity'];
sq($app['@type'] === 'WebApplication' && !isset($app['installUrl']) && !str_contains(json_encode($graph('/en/download/')), 'aggregateRating'), 'the app, with no store it is not in and no rating');
$edit('downloads', ['play' => true]); $publish('downloads');
sq($graph('/en/download/')[0]['mainEntity']['installUrl'] === Site::PLAY, 'and its store once it is open there');
$count = 0;
foreach (['home' => '/ar/', 'help' => '/ar/help/', 'contact' => '/ar/contact/', $download => '/en/download/'] as $id => $path) foreach (siteSearchFacts($graph($path), (string) $id) as [$what, , $source]) { sq($source !== '', "a fact without a source: $what"); $count++; }
sq($count > 30, "facts: $count");

// ---- The screen, in both languages
foreach (['ar', 'en'] as $lang) {
    $_GET['lang'] = $lang;
    foreach (['', 'home', $about, 'help'] as $page) { ob_start(); siteSearchView($db, siteRecord($db, 'search'), $page); $out = ob_get_clean(); sq(strlen($out) > 500 && !str_contains($out, 'Warning'), "the screen: $lang $page"); }
}
sq(siteServedRight($db), 'the file is the one these records say');
echo "search: drafts, times, exclusion, articles, crawlers and facts passed\n";
