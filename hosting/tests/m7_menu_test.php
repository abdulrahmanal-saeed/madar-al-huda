<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M7-08: one menu for the whole dashboard, over real HTTP: every area the owner asked for is in it, and every link of it opens without a complaint. The other roles: m7_rights_test. */
function m7j(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1', 'MADAR_M7=1'] as $e) putenv($e);
$site = new M4Site('m7menu');
$site->enrol();
$db = $site->db();
$say = static fn (string $m): string => $m . ': ' . $site->status . ' ' . $site->location() . ' ' . $site->complaints();

// ---- One menu for everything, and every link of it opens
$entry = static fn (string $id): array => ['id' => $id, 'title' => ['ar' => "ذكر $id", 'en' => "Dhikr $id"], 'hadith' => 11];
$draft = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true) + ['reciters' => [['id' => '159', 'ar' => 'قارئ وهمي', 'en' => 'Made up', 'source' => 'made up', 'enabled' => true]], 'duas' => ['forgiveness' => [[2, 286, 286]]],
    'adhkar' => ['daily' => ['entries' => [$entry('a'), $entry('b')], 'groups' => [['id' => 'morning', 'entries' => ['a', 'b']]]], 'merits' => [$entry('m')], 'hisn' => ['chapterTitles' => [['ar' => 'باب', 'en' => 'Chapter']], 'topics' => [['id' => 'home', 'title' => ['ar' => 'الدخول', 'en' => 'Home'], 'chapterIds' => [0], 'hadiths' => [5]]]]]];
$draft['library']['names'] = [['id' => 'n1', 'number' => 1, 'title' => ['ar' => 'اسم', 'en' => 'Name'], 'body' => ['ar' => 'نص', 'en' => 'text'], 'source' => 'https://example.test/1']];
$db->prepare('UPDATE library SET draft = ? WHERE id = 1')->execute([json_encode($draft, JSON_UNESCAPED_UNICODE)]);
$areas = ['لوحة الأساس' => 'home', 'إدارة التطبيق' => 'app_settings', 'التصميم' => 'design_studio', 'شكل التطبيق' => 'app_look', 'القرآن' => 'quran_catalog', 'العبادات' => 'worship_catalog', 'الأكاديمية' => 'academy', 'الرحلات' => 'journeys', 'المكتبة' => 'library_catalog', 'الكتب' => 'books',
    'الوسائط' => 'media_center', 'الجدولة' => 'publication', 'الحملات' => 'campaigns', 'الشاشات' => 'screens', 'الموقع' => 'site', 'الإشعارات' => 'notifications', 'الدعم' => 'reports', 'الصحة' => 'ops_health', 'النسخ' => 'ops_recovery', 'الإصدارات' => 'ops_deploys', 'المتابعة' => 'ops_inbox',
    'الإدارة' => 'users', 'الأمان' => 'account', 'السجل' => 'audit'];
$index = static function (string $page): array { preg_match('/<ul id="admin-search-index".*?<\/ul>/s', $page, $m); preg_match_all('/href="\.\/\?([^"]+)"/', $m[0] ?? '', $h); return array_map('html_entity_decode', $h[1]); };
$menu = $index($site->get('section=home'));
$twice = array_keys(array_filter(array_count_values($menu), static fn (int $n): bool => $n > 1));
m7j(count($menu) > 40 && $twice === [], 'the menu and the search name every page once: ' . implode(' ', $twice));
$menu = array_values(array_unique($menu));
foreach ($areas as $name => $section) m7j(array_filter($menu, static fn (string $h): bool => preg_match('/^section=' . $section . '(&|$)/', $h) === 1) !== [], "$name is in the menu");
$closed = [];
foreach ($menu as $h) { $page = $site->get($h); if ($site->status !== 200 || !str_contains($page, 'admin-search-index')) $closed[] = "$h {$site->status}"; }
m7j($closed === [], $say('every link of the menu opens, not: ' . implode(', ', $closed)));
$cards = static fn (string $page): int => substr_count(substr($page, (int) strpos($page, 'home-library-title')), 'href="./?section=');
m7j($cards($site->get('section=home')) > 5 && $cards($site->get('section=home&lang=en')) === $cards($site->get('section=home&lang=ar')), $say('the shortcuts of the home page are there in both languages'));
// Each area opens on a page that names what it holds, in both languages; an unknown area is the home page.
foreach (['content' => 12, 'academy' => 5, 'look' => 4, 'publish' => 5, 'support' => 4, 'advanced' => 9] as $area => $pages) foreach (['ar', 'en'] as $lang) {
    $page = $site->get("section=home&area=$area&lang=$lang");
    m7j($site->status === 200 && preg_match('/<ul class="hub">(.*?)<\/ul>/s', $page, $hub) === 1 && substr_count($hub[1], '<a href="./?section=') === $pages && !str_contains($page, 'home-library-title'), $say("the page of $area names its $pages pages in $lang"));
}
m7j(str_contains($site->get('section=home&area=nothing&lang=ar'), 'home-library-title'), $say('an unknown area is the home page'));
// Every page says where it stands: its area and its page are marked, and its own tab when it has tabs.
$lost = [];
foreach ($menu as $h) {
    $page = $site->get($h);
    if (str_contains($h, 'section=account') || str_contains($h, 'section=users')) continue;
    if (preg_match_all('/<a href="[^"]+" aria-current="true">\s*<svg/', $page) !== 1 || (str_contains($page, 'id="admin-pages"') && preg_match('/id="admin-pages">.*?aria-current="page".*?<\/ul>/s', $page) !== 1)
        || (str_contains($page, 'class="page-tabs"') && preg_match('/class="page-tabs".*?aria-current="page".*?<\/nav>/s', $page) !== 1)) $lost[] = $h;
}
m7j($lost === [], 'every page is marked in the menu, not: ' . implode(', ', $lost));
// The home page offers the publication of a changed draft: the first press shows the preview and publishes nothing, the confirmation publishes.
$live = (string) $db->query('SELECT published FROM library')->fetchColumn();
$next = json_decode($live, true);
$next['appearance']['sections'] = array_reverse($next['appearance']['sections']);
$db->prepare('UPDATE library SET draft = ? WHERE id = 1')->execute([json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
$form = M4Site::form($site->get('section=home'), 'راجع وانشر');
m7j($form !== null, $say('the home page offers to review and publish'));
$page = $site->send($form[0], [...$form[1], ['action', 'publish']]);
$sure = M4Site::form($page, 'name="m4_token"');
m7j($site->status === 200 && $sure !== null && $db->query('SELECT published FROM library')->fetchColumn() === $live, $say('the button opens the preview and publishes nothing'));
$site->send($sure[0] !== '' ? $sure[0] : 'section=home', $sure[1]);
m7j($site->status === 303 && $db->query('SELECT published FROM library')->fetchColumn() !== $live && !str_contains($site->get('section=home'), 'راجع وانشر'), $say('the confirmation publishes, and the home page has nothing left to publish'));
m7j($site->complaints() === '', $say('and none of them complains'));

$db = null; $site->close();
echo 'm7_menu_test passed: ', count($menu), " pages open\n";
