<?php
declare(strict_types=1);
// The admin menu (admin-nav.php): seven areas and the account, every dashboard page reachable once, a direct link per library section
// the owner added, role filtering, the current area, search, and the colour-mode cookie.
require_once __DIR__ . '/../admin/sections.php';
require_once __DIR__ . '/../admin/admin-nav.php';

function navCheck(bool $ok, string $message): void
{
    if (!$ok) {
        fwrite(STDERR, 'FAILED: ' . $message . "\n");
        exit(1);
    }
}

// Every page the dashboard defines, read from index.php so a page added there without a menu link fails here.
$index = (string) file_get_contents(__DIR__ . '/../admin/index.php');
navCheck(preg_match('/\$sections = \[(.*?)\n\];/s', $index, $block) === 1, 'index.php declares $sections');
preg_match_all("/'([a-z_]+)' => '([^']+)'/u", $block[1], $keys);
$sections = array_combine($keys[1], $keys[2]);
// The pages that a server adds by its settings.
preg_match_all("/\\\$sections\['([a-z0-9_]+)'\] = '([^']+)'/u", $index, $more);
navCheck(count($more[1]) > 15, 'the pages added by the settings are parsed');
$sections = array_combine($more[1], $more[2]) + $sections;
require_once __DIR__ . '/../admin/ops-admin.php';
$sections += OPS_PAGES + M7_PAGES;
navCheck(isset($sections['home'], $sections['daily'], $sections['tafsir']), 'pages parsed from index.php');
$sections['tafsir_journey'] = 'ختمة التفسير';
$sections['journeys'] = 'مراجعة الرحلات';
preg_match("/const ACADEMY_ADMIN_TABS = (\[.*?\]);/", (string) file_get_contents(__DIR__ . '/../admin/academy-admin.php'), $tabsBlock);
preg_match_all("/'([a-z]+)' => '([^']+)'/u", $tabsBlock[1] ?? '', $tabMatches);
$academyTabs = array_combine($tabMatches[1], $tabMatches[2]);
navCheck(count($academyTabs) === 13 && isset($academyTabs['builder']), 'academy tabs parsed');
navCheck(str_contains((string) file_get_contents(__DIR__ . '/../admin/academy-admin-view.php'), '$tabs = ACADEMY_ADMIN_TABS;'), 'academy page uses the shared tab list');

$library = [
    ['id' => 'duas', 'kind' => 'builtin', 'visible' => true],
    ['id' => 'seerah', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'السيرة النبوية', 'en' => 'Seerah']],
    ['id' => 'hadith', 'kind' => 'builtin', 'visible' => true],
    ['id' => 'stories', 'kind' => 'builtin', 'visible' => false],
    ['id' => 'radio', 'kind' => 'builtin', 'visible' => true],
    ['id' => 'companions', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'قصص الصحابة', 'en' => 'Companions']],
    ['id' => 'names', 'kind' => 'builtin', 'visible' => true],
    ['id' => 'fiqh', 'kind' => 'builtin', 'visible' => true],
    ['id' => 'articles', 'kind' => 'builtin', 'visible' => true],
];
$ownerNav = adminNavigation($sections, $library, static fn (string $s): bool => true, $academyTabs);
navCheck(array_keys($ownerNav) === ['home', 'content', 'academy', 'look', 'publish', 'support', 'advanced', 'account'], 'seven areas in order, and the account');

$links = adminNavLinks($ownerNav);
$reached = array_unique(array_column($links, 'section'));
$missing = array_diff(array_keys($sections), $reached);
navCheck($missing === [], 'every dashboard page is in the menu; missing: ' . implode(', ', $missing));
foreach (array_keys($academyTabs) as $tab) {
    navCheck(in_array('academy:' . $tab, array_column($links, 'id'), true), 'academy tab ' . $tab . ' has a link');
}
$ids = array_column($links, 'id');
navCheck(count($ids) === count(array_unique($ids)), 'no page is linked twice');

// The home page keeps what waits for a decision; every area of several pages opens on a page that names them.
navCheck($ownerNav['home']['href'] === './?section=home' && count($ownerNav['home']['pages']) === 1, 'home is one page');
navCheck($ownerNav['content']['href'] === './?section=home&area=content' && adminCurrentId('home', ['area' => 'content']) === 'area:content', 'an area opens on its own page');
navCheck(adminCurrentId('home', ['area' => 'nothing']) === 'home' && adminCurrentId('home', ['area' => ['x']]) === 'home', 'an unknown area is the home page');

// Library sections: the owner's stories stand with the stories, any other added section gets a page of its own.
$content = $ownerNav['content']['pages'];
navCheck(array_column($content['stories']['links'], 'id') === ['stories', 'story_titles', 'episode_texts', 'library_sections:seerah', 'library_sections:companions'], 'the stories page holds every kind of story');
navCheck($content['stories']['links'][3]['href'] === './?section=library_sections&edit=seerah', 'a custom section opens its own page directly');
$more = adminNavigation($sections, [...$library, ['id' => 'kids', 'kind' => 'links', 'visible' => false, 'title' => ['ar' => 'للأطفال', 'en' => 'Kids']]], static fn (string $s): bool => true, $academyTabs, 'en');
navCheck(array_slice(array_keys($more['content']['pages']), 4, 3) === ['stories', 'added:kids', 'names'] && $more['content']['pages']['added:kids']['label'] === 'Kids' && $more['content']['pages']['added:kids']['hidden'], 'another added section stands after the stories, in the language of the menu');
navCheck($content['stories']['links'][0]['hidden'] === true && $content['hadith']['hidden'] === false, 'a section hidden in the app is marked');
navCheck($content['stories']['hidden'] === false, 'a page is marked hidden only when all of it is');
navCheck(array_column($content['fiqh']['links'], 'section') === ['fiqh_editor', 'fiqh'], 'the published fiqh list sits with fiqh');
navCheck(!in_array('radio', $reached, true), 'radio has no link');

// Roles: an editor sees no owner-only page, and an area with nothing left disappears.
$ownerOnly = ['appearance', 'app_settings', 'widget_content', 'library_sections', 'reciters', 'releases', 'users', 'audit', 'reports', 'chatgpt', 'cloud', 'tafsir_journey', 'journeys'];
$editorNav = adminNavigation($sections, $library, static fn (string $s): bool => !in_array($s, $ownerOnly, true), $academyTabs);
$editorSections = array_column(adminNavLinks($editorNav), 'section');
navCheck(array_intersect($ownerOnly, $editorSections) === [], 'editor menu has no owner-only page');
navCheck(!isset($editorNav['look']['pages']['settings']) || !in_array('app_settings', array_column($editorNav['look']['pages']['settings']['links'], 'section'), true), 'an editor has no app settings');
navCheck(array_column($editorNav['content']['pages']['order']['links'], 'section') === ['library_promo'], 'an editor still reaches the library cards page');
navCheck(array_keys(adminNavigation($sections, $library, static fn (string $s): bool => $s === 'home', $academyTabs)) === ['home'], 'an area with no allowed page is hidden');
navCheck(!in_array('library_sections', $editorSections, true), 'custom-section links need the sections page');
navCheck(array_column($editorNav['account']['pages']['account']['links'], 'section') === ['account'], 'account stays reachable for an editor');

// Feature flags: a page the server did not enable is not linked.
$off = $sections;
unset($off['tafsir_journey'], $off['journeys']);
$offSections = array_column(adminNavLinks(adminNavigation($off, $library, static fn (): bool => true, $academyTabs)), 'section');
navCheck(!in_array('journeys', $offSections, true) && !in_array('tafsir_journey', $offSections, true), 'disabled pages are not linked');

// The current page and area.
navCheck(adminCurrentId('academy', []) === 'academy:overview', 'academy defaults to its overview');
navCheck(adminCurrentId('academy', ['tab' => 'review']) === 'academy:lessons', 'old academy review links count as lessons');
navCheck(adminCurrentArea($ownerNav, adminCurrentId('academy', ['tab' => 'drive']), 'academy') === 'advanced', 'academy Drive import lives with every import');
navCheck(adminCurrentArea($ownerNav, adminCurrentId('academy', ['tab' => 'exams']), 'academy') === 'academy', 'academy exams live in the academy area');
navCheck(adminCurrentArea($ownerNav, adminCurrentId('library_sections', ['edit' => 'seerah']), 'library_sections') === 'content', 'editing a custom section is library');
navCheck(adminCurrentArea($ownerNav, adminCurrentId('library_sections', []), 'library_sections') === 'content', 'ordering the sections is library');
navCheck(adminCurrentArea($ownerNav, 'episode_texts', 'episode_texts') === 'content', 'child pages belong to their area');
navCheck(adminCurrentArea($ownerNav, 'home', 'home') === 'home', 'home area');
navCheck(adminCurrentArea($ownerNav, 'area:look', 'home') === 'look', 'the page of an area is in that area');
navCheck(adminCurrentArea($ownerNav, 'journeys', 'journeys') === 'content', 'the journeys are in one place');
navCheck(adminCurrentLink($ownerNav, 'library_sections:gone', 'library_sections')['id'] === 'library_sections:seerah' || adminCurrentArea($ownerNav, 'library_sections:gone', 'library_sections') === 'content', 'a section that is gone still has an area');

// Search folds Arabic spelling and matches the area and group too.
$found = adminSearch($links, 'الاذكار');
navCheck($found !== [] && $found[0]['section'] === 'daily', 'search without hamza finds the adhkar first');
navCheck(array_column(adminSearch($links, 'السيره'), 'id') === ['library_sections:seerah', 'stories', 'story_titles', 'episode_texts', 'library_sections:companions'], 'taa marbuta folds, and a page is found by the page it stands in');
navCheck(in_array('releases', array_column(adminSearch($links, 'التطبيق'), 'section'), true), 'searching an area lists its pages');
// What the menu called a page before still finds it, and an Arabic name does in the English menu too.
foreach (['المراقبة' => 'ops_health', 'المعرفة والعلاقات' => 'graph', 'المراجعة والنشر' => 'history', 'مركز الوسائط' => 'media_center', 'محرر الشاشات' => 'screens', 'قائمة المراجعة' => 'review', 'مراجعة الرحلات' => 'journeys', 'سجل الموحد' => 'cms_registry', 'كتالوج' => 'catalog', 'الفقه المقارن' => 'fiqh_editor', 'المستخدمون' => 'users', 'القيم الافتراضية' => 'defaults_catalog'] as $word => $section) {
    foreach (['ar', 'en'] as $menu) navCheck(in_array($section, array_column(adminSearch(adminNavLinks(adminNavigation($sections, $library, static fn (): bool => true, $academyTabs, $menu)), $word), 'section'), true), "«{$word}» finds {$section} in {$menu}");
}
// Every name in the menu has an English one.
foreach (ADMIN_AREAS as [$name, , $note]) foreach (array_filter([$name, $note]) as $label) navCheck(isset(ADMIN_SHELL_EN[$label]), "no English for «{$label}»");
foreach (ADMIN_PAGES as $pages) foreach ($pages as [$name, $note]) foreach (array_filter([$name, $note]) as $label) navCheck(isset(ADMIN_SHELL_EN[$label]), "no English for «{$label}»");
foreach (ADMIN_NAV_LABELS as $label) navCheck(isset(ADMIN_SHELL_EN[$label]), "no English for «{$label}»");
navCheck(adminSearch($links, '   ') === [], 'empty search finds nothing');
navCheck(adminSearch($links, 'لاشيءهنا') === [], 'unknown search finds nothing');

// Colour mode cookie: only the two known values reach the page.
navCheck(adminTheme(['madar_admin_theme' => 'dark']) === 'dark', 'dark cookie');
navCheck(adminTheme(['madar_admin_theme' => 'light']) === 'light', 'light cookie');
navCheck(adminTheme(['madar_admin_theme' => '"><script>']) === '' && adminTheme([]) === '', 'anything else follows the system');

echo "admin navigation checks passed\n";
