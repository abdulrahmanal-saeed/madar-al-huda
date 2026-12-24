<?php
declare(strict_types=1);

require_once __DIR__ . '/campaigns.php';

/*
 * M5-06 (REQ-001, REQ-124, REQ-138): the arrangement of a screen and of the main tabs, as data inside the signed configuration. A screen is a
 * list of blocks; a block names a part the installed app already has, never code. apps/mobile/lib/core/config/m3_layout.dart reads the same
 * rules, and screen_layout_cases.json is checked by both sides.
 *
 * Removing a block from a screen never removes its content: the content stays where it is kept, and its own screen still opens.
 */

const SCREENS = ['home', 'library', 'worship', 'academy'];
const SCREEN_MAX_SECTIONS = 20;
const SCREEN_MAX_BLOCKS = 60;
const SCREEN_MAX_DEPTH = 3;
const SCREEN_MAX_ITEMS = 12;
const SCREEN_SURFACES = ['none', 'soft', 'accent'];
const SCREEN_SEASONS = ['ramadan', 'eid', 'ordinary'];
/** The parts of Home that are there already, and how often each may appear. */
const SCREEN_HOME_PARTS = ['header' => 1, 'update_banner' => 1, 'announcement' => 1, 'prayer' => 1, 'ramadan' => 1, 'journeys' => 1, 'quick_access' => 2, 'web_banner' => 1, 'library_promo' => 2, 'dua_of_day' => 1, 'featured_card' => 2, 'hadith_day' => 1, 'campaign' => 1];
/** Blocks for every screen. `in` lists what may be placed inside. */
const SCREEN_BLOCKS = [
    'link' => ['in' => []], 'banner' => ['in' => []], 'journey' => ['in' => []], 'khatma' => ['in' => []], 'lesson' => ['in' => []],
    'grid' => ['in' => ['link']], 'lessons' => ['in' => ['lesson']], 'row' => ['in' => ['link', 'banner', 'journey', 'khatma', 'grid', 'lessons']],
];
/** What the pages call each block. */
const SCREEN_TYPE_NAMES = ['header' => ['الترحيب والتاريخ', 'Greeting and date'], 'update_banner' => ['شريط التحديث', 'Update banner'], 'announcement' => ['الإعلان', 'Announcement'], 'prayer' => ['الصلاة القادمة', 'Next prayer'], 'ramadan' => ['بطاقة رمضان', 'Ramadan card'],
    'journeys' => ['الرحلات', 'Journeys'], 'quick_access' => ['الوصول السريع', 'Quick access'], 'web_banner' => ['شريط الويب', 'Web banner'], 'library_promo' => ['بطاقات المكتبة', 'Library cards'], 'dua_of_day' => ['دعاء اليوم', 'Supplication of the day'], 'featured_card' => ['البطاقة المميزة', 'Featured card'], 'hadith_day' => ['حديث اليوم', 'Hadith of the day'],
    'campaign' => ['مكان بنرات الحملة', 'Place of campaign banners'], 'main' => ['محتوى الشاشة', 'The screen’s own content'], 'link' => ['زر يفتح شاشة', 'Button to a screen'], 'banner' => ['بنر بصورة', 'Banner with a picture'], 'journey' => ['رحلة محددة', 'One journey'],
    'khatma' => ['الختمة', 'Khatma'], 'lesson' => ['درس', 'Lesson'], 'grid' => ['شبكة أزرار', 'Grid of buttons'], 'lessons' => ['دروس مميزة', 'Featured lessons'], 'row' => ['صف بأعمدة', 'Row with columns']];
/** One symbol by name; the app draws its outline, and the filled one for the current tab. */
const SCREEN_ICONS = ['menu_book', 'explore', 'radio', 'school', 'balance', 'people', 'touch_app', 'psychology', 'wb_twilight', 'format_quote', 'auto_stories', 'notifications', 'search', 'insights', 'calculate', 'nightlight', 'book', 'schedule', 'headphones',
    'home', 'local_library', 'mosque', 'favorite', 'star', 'public', 'video_library', 'volunteer_activism', 'celebration', 'tour', 'download', 'person', 'lightbulb'];
const SCREEN_TABS = ['home', 'quran', 'adhkar', 'academy', 'library'];
const SCREEN_TAB_ICONS = ['home' => 'home', 'quran' => 'menu_book', 'adhkar' => 'wb_twilight', 'academy' => 'school', 'library' => 'local_library'];

/** A block with nothing chosen yet. Every block has the same fields; the ones a type does not use keep these values. */
function screenBlock(string $type, array $more = []): array
{
    return array_replace(['id' => $type . '-' . bin2hex(random_bytes(3)), 'type' => $type, 'visible' => true, 'title' => ['ar' => '', 'en' => ''], 'body' => ['ar' => '', 'en' => ''], 'icon' => null, 'surface' => 'none', 'columns' => $type === 'grid' || $type === 'row' ? 2 : 1,
        'when' => null, 'target' => null, 'asset' => null, 'crop' => 'center', 'items' => []], $more);
}

/** What a type may be given, for the page and for the check. @return array{title: bool, body: bool, icon: bool, target: bool, asset: bool, columns: bool, items: list<string>} */
function screenFields(string $type): array
{
    return ['title' => !in_array($type, ['update_banner', 'announcement', 'web_banner', 'campaign', 'main', 'journey', 'khatma', 'journeys', 'prayer'], true), 'body' => in_array($type, ['link', 'banner', 'grid', 'lessons', 'row'], true),
        'icon' => $type === 'link', 'target' => in_array($type, ['link', 'banner', 'journey', 'lesson'], true), 'asset' => $type === 'banner', 'columns' => in_array($type, ['grid', 'row', 'lessons'], true), 'items' => SCREEN_BLOCKS[$type]['in'] ?? []];
}

/** Types that may stand at the top of [$screen]. @return array<string, int> with how often */
function screenTypes(string $screen): array
{
    $any = array_fill_keys(array_diff(array_keys(SCREEN_BLOCKS), ['lesson']), SCREEN_MAX_SECTIONS);
    return $screen === 'home' ? SCREEN_HOME_PARTS + $any : ['main' => 1] + $any;
}

/** The parts a screen cannot do without: Home keeps its header, which opens Settings and Privacy; the other screens keep their own content. */
function screenKept(string $screen): string { return $screen === 'home' ? 'header' : 'main'; }

function screenWhen(mixed $w): ?array
{
    if ($w === null) return null;
    if (!is_array($w)) throw new InvalidArgumentException('A condition must be an object.');
    m3ExactKeys($w, ['season', 'weekdays', 'from', 'to'], 'Condition');
    if ($w['season'] !== null && !in_array($w['season'], SCREEN_SEASONS, true)) throw new InvalidArgumentException('Condition season is not registered.');
    $days = $w['weekdays'];
    if (!is_array($days) || !array_is_list($days) || count(array_filter($days, static fn (mixed $d): bool => is_int($d) && $d >= 1 && $d <= 7)) !== count($days) || count(array_unique($days)) !== count($days)) throw new InvalidArgumentException('Condition weekdays are invalid.');
    foreach (['from', 'to'] as $k) if ($w[$k] !== null && (!is_string($w[$k]) || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $w[$k]) !== 1)) throw new InvalidArgumentException('Condition time is invalid.');
    if (($w['from'] === null) !== ($w['to'] === null) || ($w['from'] !== null && $w['from'] === $w['to'])) throw new InvalidArgumentException(m2L('اكتب وقت البداية ووقت النهاية معًا.', 'Give both the start and the end time.'));
    if ($w['season'] === null && $days === [] && $w['from'] === null) throw new InvalidArgumentException('A condition must say something.');
    return ['season' => $w['season'], 'weekdays' => $days, 'from' => $w['from'], 'to' => $w['to']];
}

/**
 * Does a condition hold on [$day] at [$time] of the device's own clock? A season here is the calendar's, whatever the reader chose about decorations.
 * Hours that pass midnight belong to the day they began on: Friday 22:00 to 02:00 ends on Saturday morning.
 */
function screenOpen(?array $when, string $day, string $time): bool
{
    if ($when === null) return true;
    if ($when['season'] !== null && $when['season'] !== (campaignOn(campaignBuiltInSeasons(), $day) ?? 'ordinary')) return false;
    $began = $when['from'] !== null && $when['from'] > $when['to'] && $time < $when['to'] ? defaultsAddDays($day, -1) : $day;
    if ($when['weekdays'] !== [] && !in_array((int) (new DateTimeImmutable($began . ' 12:00 UTC'))->format('N'), $when['weekdays'], true)) return false;
    if ($when['from'] === null) return true;
    return $when['from'] < $when['to'] ? $when['from'] <= $time && $time < $when['to'] : $time >= $when['from'] || $time < $when['to'];
}

/** The blocks of one screen, checked one by one. null: the arrangement the app has always had. */
function screenValidate(string $screen, mixed $blocks, ?PDO $db, ?array $withdrawn = null, ?array $routes = null): ?array
{
    if (!in_array($screen, SCREENS, true)) throw new InvalidArgumentException('Screen is not registered.');
    if ($blocks === null) return null;
    if (!is_array($blocks) || !array_is_list($blocks) || $blocks === [] || count($blocks) > SCREEN_MAX_SECTIONS) throw new InvalidArgumentException(m2L('الشاشة تحمل من قسم إلى 20 قسمًا.', 'A screen holds 1 to 20 sections.'));
    $routes ??= m3RouteRegistry($db);
    $seen = [];
    $times = [];
    $check = static function (mixed $b, array $allowed, int $depth) use (&$check, &$seen, &$times, $screen, $db, $withdrawn, $routes): array {
        if (!is_array($b)) throw new InvalidArgumentException('Block must be an object.');
        m3ExactKeys($b, ['id', 'type', 'visible', 'title', 'body', 'icon', 'surface', 'columns', 'when', 'target', 'asset', 'crop', 'items'], 'Block');
        if ($depth > SCREEN_MAX_DEPTH) throw new InvalidArgumentException(m2L('الحد 3 مستويات داخل بعضها.', 'Blocks nest at most 3 levels.'));
        if (!is_string($b['id']) || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $b['id']) !== 1 || isset($seen[$b['id']])) throw new InvalidArgumentException('Block id is invalid or repeated.');
        $seen[$b['id']] = true;
        if (count($seen) > SCREEN_MAX_BLOCKS) throw new InvalidArgumentException(m2L('الشاشة تحمل حتى 60 عنصرًا.', 'A screen holds up to 60 blocks.'));
        $type = $b['type'];
        if (!is_string($type) || !in_array($type, $allowed, true)) throw new InvalidArgumentException(m2L('هذا المكون غير مدعوم هنا.', 'This block is not supported here.'));
        if ($depth === 1 && ($times[$type] = ($times[$type] ?? 0) + 1) > screenTypes($screen)[$type]) throw new InvalidArgumentException(m2L('هذا القسم مكرر أكثر من المسموح.', 'This section is repeated too often.'));
        if (!is_bool($b['visible'])) throw new InvalidArgumentException('Block visible must be boolean.');
        $fields = screenFields($type);
        $title = m3Bilingual($b['title'], 160, false, 'Block title');
        $body = m3Bilingual($b['body'], 480, false, 'Block text');
        foreach ([[$title, 'title'], [$body, 'body']] as [$text, $k]) {
            if (($text['ar'] === '') !== ($text['en'] === '')) throw new InvalidArgumentException(m2L('اكتب النص بالعربية والإنجليزية، أو اتركهما فارغين.', 'Write the text in both languages, or leave both empty.'));
            if (!$fields[$k] && $text['ar'] !== '') throw new InvalidArgumentException('This block takes no such text.');
        }
        if ($title['ar'] === '' && in_array($type, ['link', 'banner'], true)) throw new InvalidArgumentException(m2L('العنوان مطلوب بالعربية والإنجليزية.', 'The title is needed in Arabic and English.'));
        if ($b['icon'] !== null && (!$fields['icon'] || !in_array($b['icon'], SCREEN_ICONS, true))) throw new InvalidArgumentException(m2L('أيقونة غير مسجلة.', 'The icon is not registered.'));
        if (!in_array($b['surface'], SCREEN_SURFACES, true)) throw new InvalidArgumentException('Block background is not registered.');
        $columns = m3IntIn($b['columns'], 1, 4, 'Block columns');
        if (!$fields['columns'] && $columns !== 1) throw new InvalidArgumentException('This block has no columns.');
        $target = $b['target'];
        if ($fields['target']) {
            if (!is_string($target) || !m3IsKnownRoute($target, $routes)) throw new InvalidArgumentException(m2L('الرابط لا يفتح شاشة معروفة في التطبيق.', 'The link does not open a known screen of the app.'));
            if ($type === 'journey' && preg_match('#^/journeys/[^/]+$#D', $target) !== 1) throw new InvalidArgumentException(m2L('اختر رحلة.', 'Choose a journey.'));
            if ($type === 'lesson' && preg_match('#^/academy/lesson/[^/]+$#D', $target) !== 1) throw new InvalidArgumentException(m2L('اختر درسًا.', 'Choose a lesson.'));
        } elseif ($target !== null) throw new InvalidArgumentException('This block opens nothing.');
        if (!in_array($b['crop'], CAMPAIGN_CROPS, true)) throw new InvalidArgumentException('Block crop is not registered.');
        if ($b['asset'] !== null && !$fields['asset']) throw new InvalidArgumentException('This block has no picture.');
        $when = screenWhen($b['when']);
        if ($depth === 1 && $type === screenKept($screen) && (!$b['visible'] || $when !== null)) throw new InvalidArgumentException($screen === 'home'
            ? m2L('قسم الترحيب يبقى ظاهرًا دائمًا: منه تُفتح الإعدادات والخصوصية.', 'The greeting always stays: Settings and Privacy open from it.') : m2L('محتوى الشاشة نفسه يبقى ظاهرًا دائمًا.', 'The screen’s own content always stays.'));
        if (!is_array($b['items']) || !array_is_list($b['items']) || count($b['items']) > SCREEN_MAX_ITEMS || ($fields['items'] === [] && $b['items'] !== [])) throw new InvalidArgumentException(m2L('القسم يحمل حتى 12 عنصرًا.', 'A section holds up to 12 items.'));
        return ['id' => $b['id'], 'type' => $type, 'visible' => $b['visible'], 'title' => $title, 'body' => $body, 'icon' => $b['icon'], 'surface' => $b['surface'], 'columns' => $columns, 'when' => $when, 'target' => $target,
            'asset' => $b['asset'] === null ? null : campaignPicture($b['asset'], $db, 'Block', $withdrawn), 'crop' => $b['crop'], 'items' => array_map(static fn (mixed $i): array => $check($i, $fields['items'], $depth + 1), $b['items'])];
    };
    $out = array_map(static fn (mixed $b): array => $check($b, array_keys(screenTypes($screen)), 1), $blocks);
    if (!isset($times[screenKept($screen)])) throw new InvalidArgumentException($screen === 'home' ? m2L('قسم الترحيب لازم يبقى في الرئيسية.', 'Home must keep its greeting.') : m2L('محتوى الشاشة نفسه لازم يبقى فيها.', 'The screen must keep its own content.'));
    return $out;
}

/** The main tabs: which, in what order, with what words and symbols. null: the ones the app has always had. */
function screenNavigation(mixed $n): ?array
{
    if ($n === null) return null;
    if (!is_array($n)) throw new InvalidArgumentException('Navigation must be an object.');
    m3ExactKeys($n, ['tabs', 'wide', 'current'], 'Navigation');
    if (!in_array($n['wide'], ['rail', 'bar'], true) || !in_array($n['current'], ['filled', 'outlined'], true)) throw new InvalidArgumentException('Navigation style is not registered.');
    if (!is_array($n['tabs']) || !array_is_list($n['tabs']) || count($n['tabs']) < 3 || count($n['tabs']) > 5) throw new InvalidArgumentException(m2L('الشريط يحمل من 3 إلى 5 تبويبات.', 'The bar holds 3 to 5 tabs.'));
    $tabs = [];
    foreach ($n['tabs'] as $t) {
        if (!is_array($t)) throw new InvalidArgumentException('Tab must be an object.');
        m3ExactKeys($t, ['id', 'label', 'icon'], 'Tab');
        if (!is_string($t['id']) || !in_array($t['id'], SCREEN_TABS, true) || isset($tabs[$t['id']])) throw new InvalidArgumentException(m2L('تبويب غير معروف أو مكرر.', 'A tab is unknown or repeated.'));
        if (!is_string($t['icon']) || !in_array($t['icon'], SCREEN_ICONS, true)) throw new InvalidArgumentException(m2L('أيقونة غير مسجلة.', 'The icon is not registered.'));
        $label = m3Bilingual($t['label'], 40, false, 'Tab label');
        if (($label['ar'] === '') !== ($label['en'] === '')) throw new InvalidArgumentException(m2L('اكتب اسم التبويب باللغتين، أو اتركهما فارغين.', 'Name the tab in both languages, or leave both empty.'));
        $tabs[$t['id']] = ['id' => $t['id'], 'label' => $label, 'icon' => $t['icon']];
    }
    if (!isset($tabs['home'])) throw new InvalidArgumentException(m2L('تبويب الرئيسية لا يُحذف: منه تُفتح الإعدادات والخصوصية.', 'The Home tab stays: Settings and Privacy open from it.'));
    return ['tabs' => array_values($tabs), 'wide' => $n['wide'], 'current' => $n['current']];
}

function screenNavigationStart(): array
{
    return ['tabs' => array_map(static fn (string $id): array => ['id' => $id, 'label' => ['ar' => '', 'en' => ''], 'icon' => SCREEN_TAB_ICONS[$id]], SCREEN_TABS), 'wide' => 'rail', 'current' => 'filled'];
}

/** Every screen of a draft or a release. @return array<string, ?array> */
function screensValidate(mixed $layouts, ?PDO $db, ?array $withdrawn = null): array
{
    if (!is_array($layouts)) throw new InvalidArgumentException('Layouts must be an object.');
    m3ExactKeys($layouts, SCREENS, 'Layouts');
    $routes = array_filter($layouts) === [] ? [] : m3RouteRegistry($db);
    $out = [];
    foreach (SCREENS as $screen) $out[$screen] = screenValidate($screen, $layouts[$screen], $db, $withdrawn, $routes);
    return $out;
}

/** The pictures of campaigns and screens share the room a phone keeps for them. */
function screensQuota(array $campaigns, array $layouts, ?array $style = null): void
{
    $all = [...campaignPictures($campaigns), ...stylePictures($style)];
    foreach ($layouts as $screen => $blocks) array_push($all, ...screenPictures((string) $screen, $blocks));
    if (count(array_filter($all, static fn (array $p): bool => $p['ref']['kind'] === 'https')) > CAMPAIGN_MAX_PICTURES) throw new InvalidArgumentException(m2L('صور الحملات والشاشات والتصميم كلها حدها 24 صورة.', 'Campaigns, screens and the design together hold up to 24 pictures.'));
}

function screensNone(): array { return array_fill_keys(SCREENS, null); }

/** What a page calls one block: its own title, else its kind. */
function screenBlockName(array $b): string { return $b['title']['ar'] !== '' ? m2L($b['title']['ar'], $b['title']['en']) : m2L(...SCREEN_TYPE_NAMES[$b['type']]); }

/** The visible sections of a screen in one line. */
function screenWords(array $blocks): string { return implode(' ← ', array_map('screenBlockName', array_values(array_filter($blocks, static fn (array $b): bool => $b['visible'])))); }

/** Every block of a list with the ones inside it, outside first. */
function screenEach(?array $blocks): array
{
    $out = [];
    foreach ($blocks ?? [] as $b) array_push($out, $b, ...screenEach($b['items']));
    return $out;
}

/** @return list<array{campaign: string, place: string, ref: array, crop: ?string}> the same shape as campaignPictures */
function screenPictures(string $owner, ?array $blocks): array
{
    $out = [];
    foreach (screenEach($blocks) as $b) if ($b['asset'] !== null) $out[] = ['campaign' => $owner, 'place' => 'block:' . $b['id'], 'ref' => $b['asset'], 'crop' => $b['crop']];
    return $out;
}

/** The arrangement to begin from: what the app shows today. */
function screenStart(string $screen, array $body): array
{
    if ($screen !== 'home') return [screenBlock('main', ['id' => 'main'])];
    $sections = $body['home']['enabled'] ? $body['home']['sections'] : m3DefaultHomeSections();
    $out = [];
    foreach ($sections as $s) {
        $title = screenFields($s['component'])['title'] && $s['title']['ar'] !== '' && $s['title']['en'] !== '' ? $s['title'] : ['ar' => '', 'en' => ''];
        $out[] = screenBlock($s['component'], ['id' => $s['id'], 'visible' => $s['component'] === 'header' || $s['visible'], 'title' => $title]);
        if ($s['component'] === 'header') $out[] = screenBlock('campaign', ['id' => 'campaign']);
    }
    if (!in_array('header', array_column($out, 'type'), true)) array_unshift($out, screenBlock('header', ['id' => 'header']));
    return $out;
}

/** Ready arrangements of Home. [$journeys] and [$lessons] are published ids, so that a template never points at nothing. */
function screenTemplate(string $name, array $body, array $journeys = [], array $lessons = []): array
{
    $link = static fn (string $ar, string $en, string $icon, string $to): array => screenBlock('link', ['title' => ['ar' => $ar, 'en' => $en], 'icon' => $icon, 'target' => $to]);
    $part = static fn (string $type): array => screenBlock($type, ['id' => $type]);
    $journey = array_values(array_filter($journeys, static fn (string $id): bool => str_contains($id, 'ramadan')))[0] ?? null;
    return match ($name) {
        'ordinary' => screenStart('home', $body),
        'ramadan' => array_values(array_filter([
            $part('header'), $part('campaign'), $part('ramadan'), $part('prayer'),
            $journey === null ? null : screenBlock('journey', ['target' => '/journeys/' . $journey]),
            screenBlock('khatma'),
            screenBlock('row', ['columns' => 2, 'items' => [$link('القرآن', 'Quran', 'menu_book', '/quran'), $link('الأذكار', 'Adhkar', 'wb_twilight', '/worship/adhkar')]]),
            $lessons === [] ? null : screenBlock('lessons', ['title' => ['ar' => 'دروس مميزة', 'en' => 'Featured lessons'], 'items' => array_map(static fn (string $id): array => screenBlock('lesson', ['target' => '/academy/lesson/' . $id]), array_slice($lessons, 0, 3))]),
            $part('announcement'), $part('quick_access'),
        ])),
        'simple' => [$part('header'), $part('campaign'), $part('announcement'), $part('prayer'), $part('ramadan'), $part('quick_access'), $part('dua_of_day')],
        default => throw new InvalidArgumentException(m2L('قالب غير معروف.', 'Unknown template.')),
    };
}

// ---- Changing one arrangement ---------------------------------------------------------------------------------------------------------------

/** The same list with the block [$id] replaced by what [$work] returns for it (none, one or two blocks). */
function screenChange(array $blocks, string $id, callable $work): array
{
    $found = false;
    $walk = static function (array $list) use (&$walk, &$found, $id, $work): array {
        $out = [];
        foreach ($list as $b) {
            if ($b['id'] === $id) { $found = true; array_push($out, ...$work($b)); continue; }
            $out[] = array_replace($b, ['items' => $walk($b['items'])]);
        }
        return $out;
    };
    $out = $walk($blocks);
    if (!$found) throw new InvalidArgumentException(m2L('القسم غير موجود. حدّث الصفحة.', 'The section is not there. Reload the page.'));
    return $out;
}

/** Puts [$block] inside [$parent] ('' for the screen itself) at place [$at] from 0. */
function screenInsert(array $blocks, array $block, string $parent, int $at): array
{
    if ($parent === '') { array_splice($blocks, max(0, min($at, count($blocks))), 0, [$block]); return $blocks; }
    return screenChange($blocks, $parent, static function (array $b) use ($block, $at): array {
        if (!in_array($block['type'], SCREEN_BLOCKS[$b['type']]['in'] ?? [], true)) throw new InvalidArgumentException(m2L('هذا المكون لا يوضع داخل هذا القسم.', 'This block does not go inside that section.'));
        array_splice($b['items'], max(0, min($at, count($b['items']))), 0, [$block]);
        return [$b];
    });
}

/** Where a block is: its parent's id ('' for the screen) and its place. @return array{parent: string, at: int, block: array, count: int} */
function screenFind(array $blocks, string $id, string $parent = ''): ?array
{
    foreach ($blocks as $at => $b) {
        if ($b['id'] === $id) return ['parent' => $parent, 'at' => $at, 'block' => $b, 'count' => count($blocks)];
        if (($deep = screenFind($b['items'], $id, $b['id'])) !== null) return $deep;
    }
    return null;
}

/** Moves a block; dropping it inside itself is refused, because it is taken out first. */
function screenMove(array $blocks, string $id, string $parent, int $at): array
{
    $held = screenFind($blocks, $id);
    if ($held === null) throw new InvalidArgumentException(m2L('القسم غير موجود. حدّث الصفحة.', 'The section is not there. Reload the page.'));
    return screenInsert(screenChange($blocks, $id, static fn (array $b): array => []), $held['block'], $parent, $at);
}

/** The section just before a block, when it can take it. */
function screenBeside(array $blocks, array $held): array
{
    $list = $held['parent'] === '' ? $blocks : screenFind($blocks, $held['parent'])['block']['items'];
    return $list[$held['at'] - 1] ?? throw new InvalidArgumentException(m2L('لا يوجد قسم قبله.', 'There is no section before it.'));
}

/** Out of its section, to the place right after it. */
function screenOutOf(array $blocks, string $id, array $held): array
{
    if ($held['parent'] === '') throw new InvalidArgumentException(m2L('العنصر ليس داخل قسم.', 'The block is not inside a section.'));
    $around = screenFind($blocks, $held['parent']);
    return screenMove($blocks, $id, $around['parent'], $around['at'] + 1);
}

/** The same block with new ids all through. */
function screenAgain(array $b): array { return array_replace($b, ['id' => $b['type'] . '-' . bin2hex(random_bytes(3)), 'items' => array_map('screenAgain', $b['items'])]); }

// ---- What stops an approval -----------------------------------------------------------------------------------------------------------------

/** The released journeys that are open on [$day], or now. @return list<string> */
function screenJourneys(PDO $db, ?string $day = null): array
{
    if (!function_exists('jrnPublicPayload') || $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'journey_releases'")->fetchColumn() === false) return [];
    return array_column(jrnPublicPayload($db, 'journeys', [], $day === null ? null : (int) strtotime($day . ' 12:00 UTC'))['journeys'] ?? [], 'id');
}

/** The first day of [$season] from [$day] on. */
function screenSeasonDay(string $season, string $day): string
{
    for ($i = 0; $i < 800; $i++) if ((campaignOn(campaignBuiltInSeasons(), $on = defaultsAddDays($day, $i)) ?? 'ordinary') === $season) return $on;
    return $day;
}

/** @return array{journeys: list<string>, lessons: array<string, array{ar: string, en: string}>} what readers have now, or will have on [$day] */
function screenPublished(PDO $db, ?string $day = null): array
{
    $has = static fn (string $t): bool => $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $db->quote($t))->fetchColumn() !== false;
    $journeys = screenJourneys($db, $day);
    $lessons = [];
    if (function_exists('academyPublishedBody') && $has('academy_items')) foreach ($db->query("SELECT id FROM academy_items WHERE kind = 'lesson' AND published_revision IS NOT NULL ORDER BY id LIMIT 2000")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (($body = academyPublishedBody($db, 'lesson', (string) $id)) === null) continue;
        $title = $body['title'] ?? null;
        $lessons[(string) $id] = is_array($title) ? ['ar' => (string) ($title['ar'] ?? $id), 'en' => (string) ($title['en'] ?? $id)] : ['ar' => (string) ($title ?? $id), 'en' => (string) ($title ?? $id)];
    }
    return ['journeys' => $journeys, 'lessons' => $lessons];
}

/** Why an arrangement may not go to readers yet. [$day]: the first day it shows, or null for now. A section of a season is asked about that season's first day. @return list<string> */
function screenProblems(PDO $db, ?array $blocks, ?string $day = null): array
{
    $why = [];
    $lessons = null;
    $journeys = [];
    $list = [];
    $walk = static function (array $blocks, array $seasons) use (&$walk, &$list): void {
        foreach ($blocks as $b) {
            $mine = isset($b['when']['season']) ? [...$seasons, $b['when']['season']] : $seasons;
            $list[] = [$b, $mine];
            $walk($b['items'], $mine);
        }
    };
    $walk($blocks ?? [], []);
    foreach ($list as [$b, $seasons]) {
        if (!$b['visible']) continue;
        $name = $b['title']['ar'] === '' ? '' : ' «' . m2L($b['title']['ar'], $b['title']['en']) . '»';
        if ((SCREEN_BLOCKS[$b['type']]['in'] ?? []) !== [] && array_filter($b['items'], static fn (array $i): bool => $i['visible']) === []) $why[] = m2L('قسم فارغ', 'An empty section') . $name . m2L('. أضف له عنصرًا أو أخفه.', '. Add an item or hide it.');
        if ($b['target'] !== null) {
            if (preg_match('#^/journeys/([^/]+)#', $b['target'], $m) === 1) {
                $on = $day;
                foreach ($seasons as $season) $on = screenSeasonDay($season, $on ?? campaignToday());
                if (!in_array($m[1], $journeys[$on ?? ''] ??= screenJourneys($db, $on), true)) $why[] = m2L('رحلة متوقفة أو غير منشورة: ', 'A journey that is stopped or not published: ') . $m[1];
            }
            if (preg_match('#^/academy/lesson/([^/]+)#', $b['target'], $m) === 1 && !isset(($lessons ??= screenPublished($db)['lessons'])[$m[1]])) $why[] = m2L('درس غير منشور: ', 'A lesson that is not published: ') . $m[1];
        }
    }
    return array_values(array_unique([...$why, ...campaignPictureProblems(screenPictures('', $blocks))]));
}
