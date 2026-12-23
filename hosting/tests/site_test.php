<?php
declare(strict_types=1);

/* M6-01: the website's drafts, versions, publication and private preview. Synthetic SQLite and pictures only. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-site-' . bin2hex(random_bytes(5));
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

function st(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function refused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { st(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    st(false, "$m (was accepted)");
}
st(ROOT === "$root/public" && str_replace('\\', '/', storage()) === "$root/.madar-admin", 'the temporary folders: ' . storage());

$db = hdb();
$db->exec('CREATE TABLE IF NOT EXISTS library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE IF NOT EXISTS publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$library = ['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'app' => ['promo' => ['enabled' => true, 'custom' => [
    ['id' => 'c1', 'ar' => 'بطاقة <منشورة>', 'en' => 'Published card', 'subtitle_ar' => 'نص', 'subtitle_en' => 'Text', 'route' => '/journeys'],
    ['id' => 'c2', 'ar' => 'بطاقة منتهية', 'en' => 'Ended card', 'route' => '/quran', 'until' => '2020-01-01'],
    ['id' => 'c3', 'ar' => 'بطاقة خطرة', 'en' => 'Bad card', 'link' => 'javascript:alert(1)'],
]]]];
$secret = $library; $secret['app']['promo']['custom'][] = ['id' => 'c4', 'ar' => 'مسودة-سرية', 'en' => 'DRAFT-SECRET', 'route' => '/quran'];
$db->prepare('INSERT OR REPLACE INTO library(id, draft, revision, published) VALUES(1, ?, 7, ?)')->execute([encode($secret), encode($library)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$other = ['id' => 3, 'role' => 'owner', 'username' => 'second', 'disabled' => 0, 'denied' => []];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
m4PreviewMigrate($db);
siteTables($db);

// ---- Off by default
refused(static fn () => sitePlan($db, 'home'), 'غير مفعّل', 'without the switch nothing is planned');
putenv('MADAR_M6=1');
$rev = static fn (string $id): int => siteRecord($db, $id)['revision'];
$draft = static fn (string $id): array => siteRecord($db, $id)['draft'];
$publish = static function (string $id, string $mode = 'publish') use ($db, $owner): array {
    $p = sitePreview($db, $owner, $id, $mode);
    st($p['confirmation'] !== null, "$id: a confirmation is offered: " . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return siteConfirm($db, $owner, $id, $mode, $p['confirmation']['token']);
};

// ---- One list of destinations for the website and the app
$registry = m3RouteRegistry($db);
st(array_filter(array_keys(SITE_ROUTE_NAMES), static fn (string $r): bool => !m3IsKnownRoute($r, $registry)) === [], 'every named screen is one the app really has');
// A screen added to the app is either named for the website or left out here on purpose: aliases, and pages that hold one person's own things.
$left = ['/adhkar', '/adhkar/morning', '/adhkar/listen', '/adhkar/quran-duas', '/tools', '/worship/progress', '/academy/progress', '/academy/review', '/settings', '/settings/account', '/settings/reminders', '/settings/downloads', '/stats', '/widget-content', '/worship/fajr-alarm'];
$undecided = array_values(array_filter(array_keys($registry), static fn (string $r): bool => !isset(SITE_ROUTE_NAMES[$r]) && !in_array($r, $left, true) && !str_starts_with($r, '/library/s/')));
st($undecided === [], 'screens without a decision: ' . implode(' ', $undecided));
foreach (['app:/nowhere', 'javascript:alert(1)', 'http://plain.example/', '//evil.example', 'site:/admin/', 'app:/../admin/', 'page:../x', 'data:text/html,x', 'https://user:pass@site.example/'] as $bad) refused(static fn () => siteTarget($db, $bad), 'الرابط لا يفتح', "refused destination $bad");

// ---- The first draft is a proposal, and is complete
$start = sitePlan($db, 'home');
st($start['problems'] === [] && $start['record']['revision'] === 0 && siteServed() === null, 'the proposal could be published as it is, and is not: ' . implode(' ', $start['problems']));
$plan = sitePlan($db, 'menus');
st($plan['problems'] === ['انشر الرئيسية أولًا.'], 'the menus wait for Home');
refused(static fn () => siteEdit($db, $editor, 'home', 0, static fn (array $d): array => $d), 'صلاحيتك', 'an editor does not write the website');
refused(static fn () => siteKind('privacy'), 'غير موجود', 'an unknown part');

// ---- Editing, order and hiding
siteEdit($db, $owner, 'home', 0, static fn (array $d): array => ['title' => ['ar' => 'عنوان جديد', 'en' => 'A new title']] + $d);
st($rev('home') === 1 && $draft('home')['title']['en'] === 'A new title', 'the first save keeps the proposal and the change');
refused(static fn () => siteEdit($db, $owner, 'home', 0, static fn (array $d): array => ['title' => ['ar' => 'آخر', 'en' => 'Other']] + $d), 'تغيّرت المسودة', 'the second of two edits made together is refused');
st($draft('home')['title']['en'] === 'A new title', 'and wrote nothing');
siteEdit($db, $owner, 'home', 1, static fn (array $d): array => ['blocks' => siteMove($d['blocks'], 'news', -1)] + $d);
st(array_column($draft('home')['blocks'], 'id') === ['start', 'news', 'inside'], 'sections move');
siteEdit($db, $owner, 'home', 2, static fn (array $d): array => ['blocks' => [...$d['blocks'], ['id' => 'hid', 'type' => 'text', 'hidden' => true, 'title' => ['ar' => 'x', 'en' => 'x'], 'text' => ['ar' => 'نص-مخفي', 'en' => 'HIDDEN-TEXT']]]] + $d);
refused(static fn () => siteEdit($db, $owner, 'home', 3, static fn (array $d): array => ['title' => ['ar' => str_repeat('ا', 81), 'en' => '']] + $d), 'أطول من 80', 'limits are kept');
refused(static fn () => siteEdit($db, $owner, 'home', 3, static fn (array $d): array => ['blocks' => [['type' => 'script']]] + $d), 'نوع القسم', 'only the known sections');
st($rev('home') === 3, 'refused saves change nothing');

// ---- Publishing
$p = sitePreview($db, $owner, 'home');
st($p['confirmation'] !== null && $p['views']['before'] === null, 'a first publication');
refused(static fn () => siteConfirm($db, $owner, 'home', 'publish', str_repeat('0', 48)), 'غير معروفة', 'an invented confirmation');
refused(static fn () => siteConfirm($db, $owner, 'home', 'publish', ''), 'المعاينة مفقودة', 'no confirmation at all');
refused(static fn () => siteConfirm($db, $other, 'home', 'publish', $p['confirmation']['token']), 'مستخدمًا آخر', 'the confirmation is one person’s');
siteEdit($db, $owner, 'home', 3, static fn (array $d): array => ['title' => ['ar' => 'عنوان ثانٍ', 'en' => 'Second title']] + $d);
refused(static fn () => siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']), 'تغيّر شيء منذ المعاينة', 'a draft edited after its preview is not published');
st(siteServed() === null && siteLive($db) === [], 'and nothing reached the website');
$p = sitePreview($db, $owner, 'home');
siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']);
refused(static fn () => siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']), '', 'a confirmation works once');
$served = siteServed();
st($served !== null && $served['pages']['home']['title']['en'] === 'Second title' && siteServedRight($db), 'the website has the draft that was previewed');
$raw = (string) file_get_contents(siteFolder() . '/live.json');
foreach (['HIDDEN-TEXT', 'نص-مخفي', 'DRAFT-SECRET', '"hidden"', 'updated_by', 'user:1'] as $private) st(!str_contains($raw, $private), "the public file does not hold $private");
st(sitePlan($db, 'home')['problems'] === ['المسودة مثل المنشور تمامًا.'], 'nothing to publish now');

// ---- Menus: one name for a destination, another only here
$publish('menus');
$site = static fn (): Site => Site::read(siteFolder(), siteShared($db), 'v') ?? throw new RuntimeException('no site');
$labels = static fn (string $menu, string $l): array => array_column($site()->menu($menu, $l), 'label');
st($labels('header', 'ar') === ['القرآن الكريم', 'مواقيت الصلاة', 'الأكاديمية', 'المكتبة', 'افتح من المتصفح'], 'usual names, and one name of its own: ' . implode('|', $labels('header', 'ar')));
siteEdit($db, $owner, 'menus', $rev('menus'), static function (array $d): array { $d['header'][0]['label'] = ['ar' => 'المصحف', 'en' => 'Mushaf']; $d['header'][1]['hidden'] = true; $d['header'] = siteMove($d['header'], $d['header'][3]['id'], -3); return $d; });
st($labels('header', 'en')[0] === 'Quran', 'the draft is not the menu');
$publish('menus');
st($labels('header', 'en') === ['Library', 'Mushaf', 'Academy', 'Open in the browser'], 'order, hiding and the local name: ' . implode('|', $labels('header', 'en')));
$home = (string) siteHtml($db, siteServed(), '/en/');
st(str_contains($home, '>Quran</a>') && str_contains($home, '>Mushaf</a>'), 'the card keeps the usual name');
st(str_contains($home, 'href="/privacy/"'), 'the privacy policy is on the page');
siteEdit($db, $owner, 'menus', $rev('menus'), static fn (array $d): array => ['footer' => []] + $d);
$publish('menus');
st(str_contains((string) siteHtml($db, siteServed(), '/ar/'), 'href="/privacy/"'), 'even when the footer is empty');

// ---- What comes from the app stays the app's
st(str_contains($home, 'Published card') && !str_contains($home, 'Ended card') && !str_contains($home, 'Bad card') && !str_contains($home, 'javascript:') && !str_contains($home, 'DRAFT-SECRET'), 'the app’s published cards, without ended, unsafe or draft ones');
$ar = (string) siteHtml($db, siteServed(), '/ar/');
st(str_contains($ar, 'بطاقة &lt;منشورة&gt;') && !str_contains($ar, '<منشورة>'), 'text is shown, not run');
$library['app']['promo']['custom'][0]['en'] = 'Renamed in the app';
$db->prepare('UPDATE library SET published = ?')->execute([encode($library)]);
st(str_contains((string) siteHtml($db, siteServed(), '/en/'), 'Renamed in the app'), 'one change, on both fronts, without publishing the website again');
$db->exec('UPDATE library SET published = NULL');
$none = (string) siteHtml($db, siteServed(), '/en/');
st(str_contains($none, 'Second title') === false || str_contains($none, '<h1'), 'the page stands without them');
st(!str_contains($none, 'New in the app'), 'and leaves the empty section out');

// ---- Pictures
$chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
$png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 40, 20, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat(chr(90), 40), 20))) . $chunk('IEND', '');
$sha = hash('sha256', $png);
$name = '/uploads/m3/m-' . substr($sha, 0, 32) . '.png';
file_put_contents(ROOT . $name, $png);
$image = ['path' => $name, 'sha256' => $sha, 'width' => 40, 'height' => 20];
$withImage = static fn (array $d): array => siteBlockChange($d, 'start', static fn (array $b): array => ['image' => $image, 'alt' => ['ar' => 'وصف', 'en' => 'Description']] + $b);
refused(static fn () => siteEdit($db, $owner, 'home', $rev('home'), static fn (array $d): array => siteBlockChange($d, 'start', static fn (array $b): array => ['image' => ['path' => '/uploads/../admin/x.png'] + $image] + $b)), 'مركز الوسائط', 'a picture from anywhere else');
siteEdit($db, $owner, 'home', $rev('home'), $withImage);
$p = sitePreview($db, $owner, 'home');
st($p['confirmation'] !== null, 'a page with a picture');
$before = (string) file_get_contents(siteFolder() . '/live.json');
rename(ROOT . $name, ROOT . $name . '.away');
refused(static fn () => siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']), 'صورة ناقصة', 'a picture that failed to arrive stops the publication');
file_put_contents(ROOT . $name, 'something else');
refused(static fn () => siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']), 'صورة ناقصة', 'and so does one that changed');
st(file_get_contents(siteFolder() . '/live.json') === $before && siteServedRight($db), 'visitors keep the whole earlier page');
unlink(ROOT . $name); rename(ROOT . $name . '.away', ROOT . $name);
siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']);
st(str_contains((string) siteHtml($db, siteServed(), '/en/'), 'src="' . $name . '" width="40" height="20" alt="Description"'), 'the picture, with its size and description');
$refs = siteMediaRefs($db);
st($refs !== [] && count(array_filter($refs, static fn (array $r): bool => str_contains(json_encode($r, JSON_UNESCAPED_SLASHES), substr($sha, 0, 32)))) >= 2, 'the media centre knows it is used by a draft and by a published page: ' . json_encode($refs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

// ---- What stops a publication
$problem = static function (callable $change, string $needle, string $m) use ($db, $owner, $rev, $draft): void {
    $keep = $draft('home');
    siteEdit($db, $owner, 'home', $rev('home'), $change);
    $p = sitePreview($db, $owner, 'home');
    st($p['confirmation'] === null && str_contains(implode(' ', $p['problems']), $needle), "$m: " . implode(' ', $p['problems']));
    siteEdit($db, $owner, 'home', $rev('home'), static fn (): array => $keep);
};
$problem(static fn (array $d): array => ['title' => ['ar' => 'عنوان', 'en' => '']] + $d, 'ناقص بلغة الإنجليزية', 'a missing language');
$problem(static fn (array $d): array => ['locales' => ['ar']] + $d, 'الرئيسية تُنشر باللغتين', 'Home in one language');
$problem(static fn (array $d): array => ['blocks' => []] + $d, 'بلا أقسام', 'an empty page');
$problem(static fn (array $d): array => ['blocks' => [siteBlockNew('faq') + []]] + $d, 'أضف عنصرًا', 'questions without questions');
$problem(static fn (array $d): array => siteBlockChange($d, 'start', static fn (array $b): array => ['buttons' => [['label' => ['ar' => 'زر', 'en' => 'Go'], 'target' => 'page:gone']]] + $b), 'صفحة غير منشورة', 'a button to a page that is not there');
$problem(static fn (array $d): array => siteBlockChange($d, 'start', static fn (array $b): array => ['buttons' => [['label' => ['ar' => 'زر', 'en' => 'Go'], 'target' => '']]] + $b), 'زر بلا وجهة', 'a button that leads nowhere');

// ---- Two people, one website: a publication of another part ends the first preview
siteEdit($db, $owner, 'home', $rev('home'), static fn (array $d): array => ['title' => ['ar' => 'ثالث', 'en' => 'Third']] + $d);
siteEdit($db, $owner, 'menus', $rev('menus'), static function (array $d): array { $d['header'][0]['label'] = ['ar' => 'كتب', 'en' => 'Books']; return $d; });
$first = sitePreview($db, $owner, 'home');
$publish('menus');
refused(static fn () => siteConfirm($db, $owner, 'home', 'publish', $first['confirmation']['token']), 'تغيّر شيء منذ المعاينة', 'the live website moved under the preview');
$expired = sitePreview($db, $owner, 'home');
refused(static fn () => siteConfirm($db, $owner, 'home', 'publish', $expired['confirmation']['token'], time() + 86400), 'انتهت', 'an old preview');
refused(static fn () => siteConfirm($db, $owner, 'menus', 'publish', $expired['confirmation']['token']), '', 'a confirmation of another part');

// ---- The write fails: the records go back with it
$p = sitePreview($db, $owner, 'home');
$live = siteLive($db)['home']['version'];
rename(siteFolder(), siteFolder() . '-away'); file_put_contents(siteFolder(), 'not a folder');
try { @siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']); st(false, 'a failed write is not a publication'); } catch (RuntimeException $e) { st(!str_starts_with($e->getMessage(), 'FAILED'), $e->getMessage()); }
unlink(siteFolder()); rename(siteFolder() . '-away', siteFolder());
st(siteLive($db)['home']['version'] === $live && siteServedRight($db), 'nothing half published');
siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']);
st(siteServed()['pages']['home']['title']['en'] === 'Third', 'and the same confirmation still works after it');

// ---- A damaged file: the one before it answers, and the dashboard says so
$good = (string) file_get_contents(siteFolder() . '/live.json');
file_put_contents(siteFolder() . '/live.json', substr($good, 0, -40));
st(Site::read(siteFolder()) !== null && !siteServedRight($db), 'the previous file serves, and it shows');
file_put_contents(siteFolder() . '/live.json', str_replace('Third', 'Fake!', $good));
st(siteServed() === null, 'a file changed by hand is not believed');
siteWrite(siteProjection($db));
st(siteServedRight($db) && siteServed()['pages']['home']['title']['en'] === 'Third', 'written again from the published versions');
st(glob(siteFolder() . '/next-*') === [], 'no leftovers');

// ---- Versions
$versions = siteVersions($db, 'home');
st(count($versions) === 3, 'every publication is kept: ' . count($versions));
siteRestore($db, $owner, 'home', $rev('home'), (int) end($versions)['id']);
st($draft('home')['title']['en'] === 'Second title' && siteServed()['pages']['home']['title']['en'] === 'Third', 'an earlier version comes back as a draft, and only as a draft');
refused(static fn () => siteRestore($db, $owner, 'menus', $rev('menus'), (int) $versions[0]['id']), 'النسخة غير موجودة', 'a version of another part');
$publish('home');
st(siteServed()['pages']['home']['title']['en'] === 'Second title' && count(siteVersions($db, 'home')) === 4, 'and is published as a new version');

// ---- Withdrawing
st(sitePlan($db, 'home', 'withdraw')['problems'] !== [], 'Home is not withdrawn');
$publish('menus', 'withdraw');
st(siteServed()['menus'] === [] && str_contains((string) siteHtml($db, siteServed(), '/ar/'), 'href="/home"') && siteVersions($db, 'menus') !== [], 'without menus the built-in links serve, and the versions stay');
$publish('menus');

// ---- The private preview
$token = siteViewOpen($db, 'user:1', siteProjection($db));
$view = (string) siteViewHtml($db, $owner, $token, '/ar/');
$public = (string) siteHtml($db, siteServed(), '/ar/');
$same = preg_replace('/content="noindex,nofollow"/', 'content="index,follow"', preg_replace_callback('#\./\?site_view=[a-f0-9]{48}&amp;path=([^"]+)#', static fn (array $m): string => rawurldecode($m[1]), $view));
st($same === $public && $view !== $public && str_contains($view, 'noindex,nofollow'), 'the preview is the public page itself, but for its links and its robots line');
st(siteViewHtml($db, $other, $token, '/ar/') === null && siteViewHtml($db, $owner, str_repeat('a', 48), '/ar/') === null, 'another person, or another address: nothing');
st(siteViewHtml($db, $owner, $token, '/ar/', time() + SITE_PREVIEW_TTL + 5) === null, 'it ends');
st(siteViewHtml($db, $owner, $token, '/ar/missing/') === null, 'a page that is not there');

// ---- The switch
st(!siteIsOn(), 'off at first');
$s = siteSwitchPreview($db, $owner, true);
st($s['confirmation'] === null && str_contains(implode(' ', $s['problems']), 'كود الموقع غير موجود'), 'not without the website’s code');
mkdir(ROOT . '/madar-public/src/Catalog', 0700, true);
foreach (Madar\PublicWeb\Engine::FILES as $f) copy(__DIR__ . "/../public-web/$f", ROOT . "/madar-public/$f");
copy(__DIR__ . '/../public-web/index.php', ROOT . '/madar-public/index.php');
file_put_contents(ROOT . '/madar-public/site.css', "\n/* another version */", FILE_APPEND);
st(str_contains(implode(' ', siteSwitchPlan($db, true)['problems']), 'نسخة مختلفة') && str_contains(implode(' ', sitePlan($db, 'home')['problems']), 'ليس بنفس نسخة'), 'nor with another version of it, and nothing is published against it either');
copy(__DIR__ . '/../public-web/site.css', ROOT . '/madar-public/site.css');
$s = siteSwitchPreview($db, $owner, true);
st($s['confirmation'] !== null, 'ready: ' . implode(' ', $s['problems']) . ($s['publication']['reason'] ?? ''));
refused(static fn () => siteSwitch($db, $owner, false, $s['confirmation']['token']), 'الموقع متوقف بالفعل', 'on is not off');
siteSwitch($db, $owner, true, $s['confirmation']['token']);
st(siteIsOn(), 'on');
refused(static fn () => siteSwitch($db, $owner, true, $s['confirmation']['token']), '', 'once');
$s = siteSwitchPreview($db, $owner, false);
siteSwitch($db, $owner, false, $s['confirmation']['token']);
st(!siteIsOn() && siteServedRight($db), 'off again, with everything published still there');

echo "site drafts, versions, publication, private preview and switch passed\n";
