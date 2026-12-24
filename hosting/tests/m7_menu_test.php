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
// «مراجعة الرحلات» stands in two areas on purpose (review, and the journeys themselves); the search shows an address once.
$twice = array_keys(array_filter(array_count_values($menu), static fn (int $n): bool => $n > 1));
m7j(count($menu) > 40 && $twice === ['section=journeys'], 'the menu and the search name every page once: ' . implode(' ', $twice));
$menu = array_values(array_unique($menu));
foreach ($areas as $name => $section) m7j(array_filter($menu, static fn (string $h): bool => preg_match('/^section=' . $section . '(&|$)/', $h) === 1) !== [], "$name is in the menu");
$closed = [];
foreach ($menu as $h) { $page = $site->get($h); if ($site->status !== 200 || !str_contains($page, 'admin-search-index')) $closed[] = "$h {$site->status}"; }
m7j($closed === [], $say('every link of the menu opens, not: ' . implode(', ', $closed)));
$cards = static fn (string $page): int => substr_count(substr($page, (int) strpos($page, 'home-library-title')), 'href="./?section=');
m7j($cards($site->get('section=home')) > 5 && $cards($site->get('section=home&lang=en')) === $cards($site->get('section=home&lang=ar')), $say('the shortcuts of the home page are there in both languages'));
m7j($site->complaints() === '', $say('and none of them complains'));

$db = null; $site->close();
echo 'm7_menu_test passed: ', count($menu), " pages open\n";
