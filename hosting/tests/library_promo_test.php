<?php
declare(strict_types=1);
require __DIR__ . '/../admin/content.php';
require __DIR__ . '/../admin/manage.php';
function lpCheck(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function lpRejects(array $post, string $message): void
{
    $_POST = $post;
    try { changeLibraryPromo(LP_DRAFT); } catch (InvalidArgumentException) { return; }
    throw new LogicException($message);
}
const LP_DRAFT = ['appearance' => ['sections' => [
    ['id' => 'seerah', 'kind' => 'links', 'title' => ['ar' => 'السيرة النبوية'], 'seasons' => [
        ['id' => 'season-aaaaaaaaaaaaaaaa', 'title' => ['ar' => 'مكة']]]],
    ['id' => 'companions', 'kind' => 'links', 'title' => ['ar' => 'الصحابة'], 'seasons' => [
        ['id' => 'season-cccccccccccccccc', 'title' => ['ar' => 'أبو بكر الصديق']],
        ['id' => 'season-dddddddddddddddd', 'title' => ['ar' => 'عمر بن الخطاب']]]],
    ['id' => 'stories', 'kind' => 'builtin'],
]]];
$base = ['enabled' => '1', 'seconds' => '4', 'slot' => [
    'name' => ['order' => '2', 'show' => '1', 'pin' => '7'],
    'story' => ['order' => '1', 'show' => '1', 'pin' => 'nuh'],
    'fiqh' => ['order' => '3', 'pin' => ''],
    'article' => ['order' => '4', 'show' => '1', 'pin' => ''],
    'series:seerah' => ['order' => '5', 'show' => '1'],
    'series:companions' => ['order' => '6', 'show' => '1', 'pin' => 'season-dddddddddddddddd'],
    'radio' => ['order' => '7', 'show' => '1'],
]];

// Defaults before anything is saved: every kind shows, in the app's order.
$defaults = promoSettings(LP_DRAFT);
lpCheck($defaults['enabled'] && $defaults['seconds'] === 3, 'defaults');
lpCheck(array_keys($defaults['slots']) === ['name', 'story', 'fiqh', 'article', 'series:seerah', 'series:companions', 'radio'], 'default order, a row per series');
lpCheck($defaults['sections']['companions'][1] === ['season-cccccccccccccccc' => 'أبو بكر الصديق', 'season-dddddddddddddddd' => 'عمر بن الخطاب'], 'season choices');
lpCheck(promoRowLabel('series:companions', $defaults['sections']) === 'سلسلة: الصحابة', 'series row label');
lpCheck(!in_array(false, array_column($defaults['slots'], 'show'), true), 'all kinds shown by default');

$_POST = $base + ['custom' => [
    ['ar' => 'حملة رمضان', 'en' => '', 'subtitle_ar' => 'ختمة جماعية', 'tone' => '1', 'icon' => 'campaign', 'target' => 'route:quran', 'until' => '2027-03-30'],
    ['ar' => 'السيرة', 'tone' => '2', 'icon' => 'book', 'target' => 'section:seerah'],
    ['ar' => 'موقعنا', 'tone' => '0', 'icon' => 'star', 'target' => 'route:quran', 'link' => 'https://example.org/x'],
    ['ar' => '', 'tone' => '0', 'icon' => 'star', 'target' => ''],
    ['ar' => 'محذوفة', 'tone' => '0', 'icon' => 'star', 'target' => 'route:adhkar', 'remove' => '1'],
]];
$content = changeLibraryPromo(LP_DRAFT + ['app' => ['features' => ['radio' => false], 'radio_url' => 'https://r.example']]);
$promo = $content['app']['promo'];
lpCheck($content['app']['features'] === ['radio' => false] && $content['app']['radio_url'] === 'https://r.example', 'other app settings kept');
lpCheck($promo['enabled'] === true && $promo['seconds'] === 4, 'enabled and seconds');
lpCheck($promo['slots'] === [
    ['kind' => 'story', 'pin' => 'nuh'], ['kind' => 'name', 'pin' => '7'], ['kind' => 'article'],
    ['kind' => 'series', 'section' => 'seerah'],
    ['kind' => 'series', 'section' => 'companions', 'pin' => 'season-dddddddddddddddd'], ['kind' => 'radio'],
], 'slots ordered, a slot per series, hidden kind left out, empty pin dropped');
lpCheck(count($promo['custom']) === 3, 'empty and removed custom cards skipped');
lpCheck($promo['custom'][0] === ['ar' => 'حملة رمضان', 'subtitle_ar' => 'ختمة جماعية', 'tone' => 1, 'icon' => 'campaign', 'route' => 'quran', 'until' => '2027-03-30'], 'route card');
lpCheck($promo['custom'][1]['section'] === 'seerah' && !isset($promo['custom'][1]['route']), 'section card');
lpCheck($promo['custom'][2]['link'] === 'https://example.org/x' && !isset($promo['custom'][2]['route']), 'a link wins over a page');

// Saved settings read back the same way the form shows them.
$read = promoSettings($content);
lpCheck(array_keys($read['slots']) === ['story', 'name', 'article', 'series:seerah', 'series:companions', 'radio', 'fiqh'], 'saved order, hidden kinds last');
lpCheck($read['slots']['series:companions']['pin'] === 'season-dddddddddddddddd', 'saved season pin');

// Settings saved before series had a card each show every series.
$legacy = promoSettings(LP_DRAFT + ['app' => ['promo' => ['slots' => [['kind' => 'name'], ['kind' => 'series']]]]]);
lpCheck(array_keys(array_filter($legacy['slots'], fn ($row) => $row['show'])) === ['name', 'series:seerah', 'series:companions'], 'legacy series slot');
lpRejects(['seconds' => '3', 'slot' => $base['slot'] + ['series:missing' => ['order' => '9', 'show' => '1']]], 'unknown section');
lpRejects(['seconds' => '3', 'slot' => $base['slot'] + ['series' => ['order' => '9', 'show' => '1']]], 'bare series row');
lpCheck($read['slots']['fiqh']['show'] === false && $read['slots']['name']['pin'] === '7', 'saved visibility and pins');

// App settings keep the cards when saved from their own page.
$_POST = ['radio_url' => '', 'prayer_verses' => '', 'link' => '', 'until' => '', 'announcement_ar' => '', 'announcement_en' => '', 'min_app_version' => '0'];
$after = changeAppSettings($content, []);
lpCheck(($after['app']['promo'] ?? null) === $promo, 'app settings keep the library cards');

$_POST = ['seconds' => '3', 'slot' => $base['slot']];
lpCheck(changeLibraryPromo(LP_DRAFT)['app']['promo']['enabled'] === false, 'unchecked turns the cards off');

lpRejects(['seconds' => '1'] + $base, 'too short');
lpRejects(['seconds' => '11'] + $base, 'too long');
lpRejects(['seconds' => '3', 'slot' => ['name' => ['order' => '1', 'show' => '1', 'pin' => '<script>']] + $base['slot']], 'bad pin');
lpRejects(['seconds' => '3', 'slot' => ['name' => ['order' => 'x']] + $base['slot']], 'bad order');
foreach ([
    ['ar' => 'x', 'tone' => '0', 'icon' => 'star', 'target' => 'route:evil'],
    ['ar' => 'x', 'tone' => '0', 'icon' => 'star', 'target' => 'section:Bad Id'],
    ['ar' => 'x', 'tone' => '0', 'icon' => 'star', 'target' => '', 'link' => 'http://example.org'],
    ['ar' => 'x', 'tone' => '0', 'icon' => 'star', 'target' => '', 'link' => 'https://user@example.org'],
    ['ar' => 'x', 'tone' => '0', 'icon' => 'star', 'target' => '', 'link' => 'javascript:alert(1)'],
    ['ar' => 'x', 'tone' => '9', 'icon' => 'star', 'target' => 'route:quran'],
    ['ar' => 'x', 'tone' => '0', 'icon' => 'rocket', 'target' => 'route:quran'],
    ['ar' => 'x', 'tone' => '0', 'icon' => 'star', 'target' => 'route:quran', 'until' => '2027-02-30'],
    ['ar' => str_repeat('ب', 81), 'tone' => '0', 'icon' => 'star', 'target' => 'route:quran'],
    ['ar' => ['x'], 'tone' => '0', 'icon' => 'star', 'target' => 'route:quran'],
] as $index => $card) {
    lpRejects($base + ['custom' => [$card]], "custom card {$index}");
}
$_POST = $base + ['custom' => array_fill(0, 9, ['ar' => 'x', 'tone' => '0', 'icon' => 'star', 'target' => 'route:quran'])];
lpCheck(count(changeLibraryPromo(LP_DRAFT)['app']['promo']['custom']) === PROMO_CUSTOM_MAX, 'at most six custom cards');
lpCheck(array_keys(PROMO_ROUTES) === ['quran', 'adhkar', 'library', 'fiqh', 'articles', 'stories', 'names', 'hadith', 'prayer'], 'routes match the app');

// Pin choices come from the draft (and the published fiqh tables when present).
$choices = promoChoices(['library' => [
    'names' => [['number' => 1, 'title' => ['ar' => 'الله']]],
    'articles' => [['id' => 'a1', 'title' => ['ar' => 'مقالة']]],
], 'appearance' => ['sections' => [['id' => 'seerah', 'kind' => 'links', 'title' => ['ar' => 'السيرة']], ['id' => 'x', 'kind' => 'builtin']]]], new PDO('sqlite::memory:'));
lpCheck($choices['name'] === ['1' => '1 · الله'] && $choices['article'] === ['a1' => 'مقالة'], 'name and article choices');
lpCheck($choices['series'] === ['seerah' => 'السيرة'] && $choices['fiqh'] === [], 'section choices; no fiqh tables');
lpCheck($choices['story'] !== [], 'story choices');
echo "library promo: ok\n";
