<?php
declare(strict_types=1);
// The admin menu (admin-nav.php): ten areas, every dashboard page reachable, a direct link per library section in the app's order,
// role filtering, the current area, search, and the colour-mode cookie.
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
preg_match_all("/'([a-z_]+)' => '/", $block[1], $keys);
$sections = array_fill_keys($keys[1], 'x');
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
navCheck(array_keys($ownerNav) === ['home', 'review', 'adhkar', 'library', 'journeys', 'academy', 'knowledge', 'import', 'app', 'system'], 'ten areas in order');

$links = adminNavLinks($ownerNav);
$reached = array_unique(array_column($links, 'section'));
$missing = array_diff(array_keys($sections), $reached);
navCheck($missing === [], 'every dashboard page is in the menu; missing: ' . implode(', ', $missing));
foreach (array_keys($academyTabs) as $tab) {
    navCheck(in_array('academy:' . $tab, array_column($links, 'id'), true), 'academy tab ' . $tab . ' has a link');
}
$ids = array_column($links, 'id');
navCheck(count($ids) === count(array_unique($ids)), 'no page is linked twice');

// Library sections: one link each, in the app's order; duas sits with the adhkar, radio has nothing to edit.
$libraryLinks = array_values(array_filter($ownerNav['library']['groups']['المكتبة'], static fn (array $i): bool => !$i['extra']));
navCheck(array_column($libraryLinks, 'label') === ['السيرة النبوية', 'الحديث', 'قصص الأنبياء', 'قصص الصحابة', 'أسماء الله الحسنى', 'الفقه المقارن', 'المقالات', 'x', 'x', 'x', 'ترتيب أقسام المكتبة', 'x'],
    'library links follow the app order: ' . implode('، ', array_column($libraryLinks, 'label')));
navCheck($libraryLinks[0]['href'] === './?section=library_sections&edit=seerah', 'a custom section opens its own page directly');
navCheck($libraryLinks[2]['hidden'] === true && $libraryLinks[1]['hidden'] === false, 'a section hidden in the app is marked');
navCheck(array_column($libraryLinks[2]['children'], 'section') === ['story_titles', 'episode_texts'], 'episode titles and texts sit under the prophets\' stories');
navCheck(array_column($libraryLinks[5]['children'], 'section') === ['fiqh'], 'the published fiqh list sits under fiqh');
navCheck(!in_array('radio', array_column($libraryLinks, 'section'), true), 'radio has no link');

// Roles: an editor sees no owner-only page, and an area with nothing left disappears.
$ownerOnly = ['appearance', 'app_settings', 'widget_content', 'library_sections', 'reciters', 'releases', 'users', 'audit', 'reports', 'chatgpt', 'cloud', 'tafsir_journey', 'journeys'];
$editorNav = adminNavigation($sections, $library, static fn (string $s): bool => !in_array($s, $ownerOnly, true), $academyTabs);
$editorSections = array_column(adminNavLinks($editorNav), 'section');
navCheck(array_intersect($ownerOnly, $editorSections) === [], 'editor menu has no owner-only page');
navCheck(!isset($editorNav['app']), 'an editor has no app pages left (all owner-only)');
navCheck(isset($editorNav['library']) && in_array('library_promo', array_column($editorNav['library']['groups']['المكتبة'], 'section'), true), 'an editor still reaches the library cards page');
navCheck(array_keys(adminNavigation($sections, $library, static fn (string $s): bool => $s === 'home', $academyTabs)) === ['home'], 'an area with no allowed page is hidden');
navCheck(!in_array('library_sections', array_column($editorNav['library']['groups']['المكتبة'], 'section'), true), 'custom-section links and «new section» need the sections page');
navCheck(isset($editorNav['system']) && array_column($editorNav['system']['groups']['النظام'], 'section') === ['account'], 'account stays reachable for an editor');

// Feature flags: a page the server did not enable is not linked.
$off = $sections;
unset($off['tafsir_journey'], $off['journeys']);
$offSections = array_column(adminNavLinks(adminNavigation($off, $library, static fn (): bool => true, $academyTabs)), 'section');
navCheck(!in_array('journeys', $offSections, true) && !in_array('tafsir_journey', $offSections, true), 'disabled pages are not linked');

// The current page and area.
navCheck(adminCurrentId('academy', []) === 'academy:overview', 'academy defaults to its overview');
navCheck(adminCurrentId('academy', ['tab' => 'review']) === 'academy:lessons', 'old academy review links count as lessons');
navCheck(adminCurrentArea($ownerNav, adminCurrentId('academy', ['tab' => 'drive']), 'academy') === 'import', 'academy Drive import lives in the import area');
navCheck(adminCurrentArea($ownerNav, adminCurrentId('academy', ['tab' => 'exams']), 'academy') === 'academy', 'academy exams live in the academy area');
navCheck(adminCurrentArea($ownerNav, adminCurrentId('library_sections', ['edit' => 'seerah']), 'library_sections') === 'library', 'editing a custom section is library');
navCheck(adminCurrentArea($ownerNav, adminCurrentId('library_sections', []), 'library_sections') === 'library', 'ordering the sections is library');
navCheck(adminCurrentArea($ownerNav, 'episode_texts', 'episode_texts') === 'library', 'child pages belong to their area');
navCheck(adminCurrentArea($ownerNav, 'home', 'home') === 'home', 'home area');

// Search folds Arabic spelling and matches the area and group too.
$found = adminSearch($links, 'الاذكار');
navCheck($found !== [] && $found[0]['section'] === 'daily', 'search without hamza finds the adhkar first');
navCheck(array_column(adminSearch($links, 'السيره'), 'id') === ['library_sections:seerah'], 'taa marbuta folds');
navCheck(in_array('releases', array_column(adminSearch($links, 'التطبيق'), 'section'), true), 'searching an area lists its pages');
navCheck(adminSearch($links, '   ') === [], 'empty search finds nothing');
navCheck(adminSearch($links, 'لاشيءهنا') === [], 'unknown search finds nothing');

// Colour mode cookie: only the two known values reach the page.
navCheck(adminTheme(['madar_admin_theme' => 'dark']) === 'dark', 'dark cookie');
navCheck(adminTheme(['madar_admin_theme' => 'light']) === 'light', 'light cookie');
navCheck(adminTheme(['madar_admin_theme' => '"><script>']) === '' && adminTheme([]) === '', 'anything else follows the system');

echo "admin navigation checks passed\n";
