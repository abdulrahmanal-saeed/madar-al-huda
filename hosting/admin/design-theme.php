<?php
declare(strict_types=1);

require_once __DIR__ . '/screen-release.php';

/*
 * M5-07: themes as the owner thinks of them. One theme is a pair: a light side and a dark side, each a theme document of the design studio (m2.php),
 * joined in m3_design_pairs. Choosing one changes the draft only; it reaches readers as "screen:theme" (screen-release.php).
 */

const THEME_SIDES = ['light' => ['فاتح', 'Light'], 'dark' => ['داكن', 'Dark']];
/** The three colours the short form asks for; the rest follow from them. */
const THEME_MAIN = ['primary' => ['اللون الأساسي', 'Main colour'], 'secondary' => ['اللون الثاني', 'Second colour'], 'surface' => ['الخلفية', 'Background']];
/** Fonts that suit the parts of the app. The font of the Quran is not a choice here. */
const THEME_FONTS = ['IBMPlexSansArabic' => ['IBM Plex', 'IBM Plex'], 'NotoSansArabic' => ['نوتو سانس', 'Noto Sans'], 'NotoKufiArabic' => ['نوتو كوفي', 'Noto Kufi'], 'NotoNaskhArabic' => ['نوتو نسخ', 'Noto Naskh'], 'ReemKufi' => ['ريم كوفي', 'Reem Kufi'], 'Amiri' => ['أميري', 'Amiri']];
/** Numbers of the form: place in the tokens, least, most, label. */
const THEME_NUMBERS = [
    'text' => [['baseTextScale'], 90, 125, 'حجم الخط ٪', 'Text size %'], 'titles' => [['typography', 'sizes', 'title'], 85, 125, 'حجم العناوين ٪', 'Titles size %'],
    'card' => [['radii', 'card'], 0, 32, 'حواف الكروت', 'Corners of cards'], 'button' => [['radii', 'button'], 0, 28, 'حواف الأزرار', 'Corners of buttons'], 'input' => [['radii', 'input'], 0, 28, 'حواف الحقول', 'Corners of fields'],
    'sheet' => [['radii', 'sheet'], 0, 36, 'حواف الأوراق السفلية', 'Corners of bottom sheets'], 'dialog' => [['radii', 'dialog'], 0, 36, 'حواف النوافذ', 'Corners of dialogs'],
    'space' => [['spacing', 'scale'], 85, 115, 'المسافات ٪', 'Spacing %'], 'icon' => [['components', 'iconSize'], 20, 28, 'حجم الأيقونات', 'Size of symbols'],
];
const THEME_PICKS = [
    'density' => [['spacing', 'density'], ['standard' => ['عادي', 'Standard'], 'compact' => ['متقارب', 'Compact'], 'comfortable' => ['واسع', 'Comfortable']], 'تقارب العناصر', 'Density'],
    'cards' => [['components', 'cardStyle'], ['outlined' => ['بإطار', 'Outlined'], 'filled' => ['ممتلئ', 'Filled'], 'elevated' => ['مرتفع', 'Raised']], 'شكل الكروت', 'Cards'],
    'buttons' => [['components', 'buttonStyle'], ['filled' => ['ممتلئ', 'Filled'], 'tonal' => ['هادئ', 'Tonal'], 'outlined' => ['بإطار', 'Outlined']], 'الأزرار الأساسية', 'Main buttons'],
    'ui' => [['typography', 'uiFont'], THEME_FONTS, 'خط الواجهة', 'Font of the interface'], 'heading' => [['typography', 'headingFont'], THEME_FONTS, 'خط العناوين', 'Font of titles'],
];

// ---- Colours --------------------------------------------------------------------------------------------------------------------------------

/** [$share] of [$b] in [$a]. */
function themeMix(string $a, string $b, float $share): string
{
    $out = '#';
    foreach ([1, 3, 5] as $i) $out .= sprintf('%02X', (int) round(hexdec(substr($a, $i, 2)) * (1 - $share) + hexdec(substr($b, $i, 2)) * $share));
    return $out;
}

/** [$ink] moved towards black or white, only as far as it needs to be read on every one of [$grounds]. */
function themeReadable(string $ink, array $grounds, float $need = 4.5): string
{
    $worst = static fn (string $c): float => min(array_map(static fn (string $g): float => contrastRatio($c, $g), $grounds));
    $to = $worst('#000000') >= $worst('#FFFFFF') ? '#000000' : '#FFFFFF';
    for ($i = 0; $i <= 50; $i++) if ($worst($c = themeMix($ink, $to, $i / 50)) >= $need) return $c;
    return $to;
}

/** What to write on [$ground]: a deep or a pale shade of itself. */
function themeOn(string $ground): string
{
    return themeReadable(themeMix($ground, contrastRatio('#FFFFFF', $ground) >= 4.5 ? '#FFFFFF' : '#000000', .9), [$ground]);
}

/** A whole side from three colours. What a reader could not read is moved until they can, so every check of the design studio holds. */
function themeColours(array $old, bool $dark, string $main, string $second, string $paper): array
{
    foreach ([$main, $second, $paper] as $c) if (preg_match('/^#[0-9A-Fa-f]{6}$/D', $c) !== 1) throw new InvalidArgumentException(m2L('لون غير صالح.', 'Not a colour.'));
    $light = relativeLuminance($paper);
    if ($dark ? $light > .08 : $light < .6) throw new InvalidArgumentException($dark ? m2L('خلفية الوضع الداكن لازم تكون داكنة أكثر.', 'The background of the dark side must be darker.') : m2L('خلفية الوضع الفاتح لازم تكون أفتح.', 'The background of the light side must be lighter.'));
    [$main, $second, $paper] = array_map('strtoupper', [$main, $second, $paper]);
    $up = static fn (float $share): string => themeMix($paper, $dark ? '#FFFFFF' : '#000000', $share);
    $new = ['surface' => $paper, 'surfaceDim' => $dark ? $paper : $up(.06), 'surfaceBright' => $dark ? $up(.14) : themeMix($paper, '#FFFFFF', .9), 'surfaceContainerLowest' => themeMix($paper, $dark ? '#000000' : '#FFFFFF', $dark ? .3 : .9),
        'surfaceContainerLow' => $dark ? $up(.05) : themeMix($paper, '#FFFFFF', .9), 'surfaceContainer' => $up($dark ? .07 : .03), 'surfaceContainerHigh' => $up($dark ? .1 : .06), 'surfaceContainerHighest' => $up($dark ? .14 : .09)];
    $grounds = [$new['surface'], $new['surfaceContainerLow'], $new['surfaceContainerHigh']];
    $new['onSurface'] = themeReadable(themeMix($old['onSurface'], $main, .08), $grounds, 10);
    $new['onSurfaceVariant'] = themeReadable(themeMix($new['onSurface'], $paper, .3), $grounds, 4.6);
    $new += ['outline' => themeReadable(themeMix($new['onSurface'], $paper, .5), [$paper], 3), 'outlineVariant' => themeMix($paper, $new['onSurface'], .12)];
    foreach (['primary' => $main, 'secondary' => $second, 'tertiary' => themeMix($main, $second, .3)] as $role => $c) {
        $new[$role] = themeReadable($c, $grounds);
        $new['on' . ucfirst($role)] = themeOn($new[$role]);
        $new[$role . 'Container'] = themeMix($paper, $new[$role], $dark ? .25 : .14);
        $new['on' . ucfirst($role) . 'Container'] = themeReadable(themeMix($new['onSurface'], $new[$role], .2), [$new[$role . 'Container']], 7);
    }
    // The night card keeps white words, so its colour is what moves.
    $hero = $main;
    for ($i = 1; contrastRatio('#FFFFFF', $hero) < 5.5; $i++) $hero = themeMix($main, '#000000', $i / 50);
    $new += ['heroStart' => $hero, 'heroEnd' => themeMix($hero, '#000000', .3), 'heroInk' => '#FFFFFF', 'splash' => themeMix($paper, $main, .06), 'inverseSurface' => $new['onSurface'], 'onInverseSurface' => themeReadable($paper, [$new['onSurface']])];
    $new['inversePrimary'] = themeReadable($main, [$new['inverseSurface']]);
    return array_replace($old, array_intersect_key($new, $old));
}

// ---- Themes ---------------------------------------------------------------------------------------------------------------------------------

/** @return list<array{id: string, name: array, status: string, own: bool, light: ?array, dark: ?array}> the theme of the app, then the owner's */
function themeList(PDO $db): array
{
    m2ThemeEnsureDefaults($db, 'system');
    $side = static fn (string $id): ?array => ($row = m2ThemeRow($db, $id)) === null || !is_array($row['body'] ?? null) ? null : ['id' => $id, 'revision' => (int) $row['revision'], 'status' => (string) $row['status'], 'profile' => (string) $row['body']['baseProfile'], 'colours' => $row['body']['palettes'][$row['body']['baseProfile']]];
    $out = [['id' => '', 'name' => ['ar' => 'ثيم التطبيق الأصلي', 'en' => 'The app’s own theme'], 'status' => 'compiled', 'own' => false, 'light' => $side('compiled-regular-light'), 'dark' => $side('compiled-regular-dark')]];
    foreach ($db->query("SELECT * FROM m3_design_pairs WHERE status <> 'deleted' ORDER BY status = 'archived', created_at DESC, id") as $p) {
        $out[] = ['id' => (string) $p['id'], 'name' => ['ar' => (string) $p['name_ar'], 'en' => (string) $p['name_en']], 'status' => (string) $p['status'], 'own' => !str_starts_with($p['light_theme_id'], 'compiled-') && !str_starts_with($p['dark_theme_id'], 'compiled-'), 'light' => $side((string) $p['light_theme_id']), 'dark' => $side((string) $p['dark_theme_id'])];
    }
    return $out;
}

function themeOf(PDO $db, string $id): array
{
    foreach (themeList($db) as $t) if ($t['id'] === $id) return $t;
    throw new InvalidArgumentException(m2L('الثيم غير موجود.', 'The theme does not exist.'));
}

/** A new theme of the owner's from any other one: both sides are copied, so changing it changes nothing else. */
function themeCopy(PDO $db, array $user, string $from, string $ar, string $en): string
{
    [$ar, $en] = [trim($ar), trim($en)];
    if ($ar === '' || $en === '' || mb_strlen($ar) > 40 || mb_strlen($en) > 40) throw new InvalidArgumentException(m2L('اكتب اسم الثيم بالعربية والإنجليزية، حتى 40 حرفًا.', 'Name the theme in Arabic and English, up to 40 characters.'));
    $source = themeOf($db, $from);
    $sides = [];
    foreach (THEME_SIDES as $side => [$sideAr, $sideEn]) {
        if ($source[$side] === null || in_array($source[$side]['status'], ['archived', 'deleted'], true)) throw new InvalidArgumentException(m2L('جزء من الثيم الأصلي مؤرشف. استعده أولًا.', 'A side of the original is archived. Restore it first.'));
    }
    foreach (THEME_SIDES as $side => [$sideAr, $sideEn]) $sides[$side] = m2ThemeDuplicate($db, $user, $source[$side]['id'], "{$ar} — {$sideAr}", "{$en} — {$sideEn}")['id'];
    return (string) m3PairCreate($db, $user, $ar, $en, $sides['light'], $sides['dark'])['id'];
}

/** Chooses a theme for the draft; '' is the app's own. Undo is one step, as on every page of the draft. */
function themeUse(PDO $db, array $user, int $revision, string $id): void
{
    $theme = themeOf($db, $id);
    if ($theme['status'] === 'archived') throw new InvalidArgumentException(m2L('الثيم مؤرشف. استعده أولًا.', 'The theme is archived. Restore it first.'));
    if ($id !== '') m3PairThemeDocuments($db, $theme['light']['id'], $theme['dark']['id']);
    screenEdit($db, $user, $revision, 'theme', static fn (?array $d): array => array_replace($d, ['enabled' => true, 'pairId' => $id === '' ? null : $id]));
    $db->prepare("UPDATE m3_design_pairs SET status = CASE WHEN id = ? THEN 'active' ELSE 'draft' END WHERE status IN ('active', 'draft')")->execute([$id]);
}

/** Puts a theme away or brings it back. One that the draft or a reader has stays. */
function themeArchive(PDO $db, array $user, string $id, bool $away): void
{
    m3AssertAllowed($user, 'm3_pair_create');
    $theme = themeOf($db, $id);
    if ($id === '' || ($theme['status'] === 'archived') === $away) throw new InvalidArgumentException(m2L('حالة الثيم تغيّرت. حدّث الصفحة.', 'The state of the theme changed. Reload the page.'));
    locked($db, static function () use ($db, $user, $id, $away): void {
        $design = m3Draft($db)['body']['design'];
        if ($away && in_array($id, [$design['pairId'], $design['highContrastPairId'], $design['tokens']['highContrast']['pairId']], true)) throw new InvalidArgumentException(m2L('الثيم مختار في المسودة. اختر غيره أولًا.', 'The draft uses this theme. Choose another first.'));
        if ($away && themeReaders($db, $id) !== []) throw new InvalidArgumentException(m2L('الثيم عند المستخدمين الآن.', 'Readers have this theme now.'));
        $db->prepare('UPDATE m3_design_pairs SET status = ?, updated_at = ?, updated_by = ? WHERE id = ?')->execute([$away ? 'archived' : 'draft', time(), m3Actor($user), $id]);
        m3Event($db, m3Actor($user), $away ? 'm3.pair.archive' : 'm3.pair.restore', 'design_pair', $id);
    });
}

/** Where readers have this theme now. @return list<string> */
function themeReaders(PDO $db, string $id): array
{
    return array_values(array_filter(CAMPAIGN_TARGETS, static fn (string $t): bool => (screenLive(campaignLive($db, $t), 'theme')['design']['pairId'] ?? '') === ($id === '' ? 'compiled-default' : $id)));
}

/** Three colours for one side of an own theme. @return bool whether one of them had to move to stay readable */
function themeColoursSave(PDO $db, array $user, string $id, string $side, int $revision, array $picked): bool
{
    $theme = themeOf($db, $id);
    if (!$theme['own'] || !isset(THEME_SIDES[$side])) throw new InvalidArgumentException(m2L('انسخ الثيم أولًا، ثم غيّر النسخة.', 'Copy the theme first, then change the copy.'));
    $now = $theme[$side];
    $new = themeColours($now['colours'], $side === 'dark', $picked['primary'] ?? '', $picked['secondary'] ?? '', $picked['surface'] ?? '');
    $changed = array_diff_assoc($new, $now['colours']);
    if ($changed !== []) m2ThemeUpdate($db, $user, $now['id'], ['palette' => $changed], $revision, 'main colours');
    return $new['primary'] !== strtoupper($picked['primary']) || $new['secondary'] !== strtoupper($picked['secondary']);
}

// ---- The posted forms -----------------------------------------------------------------------------------------------------------------------

function themePosted(PDO $db, array $design): array
{
    $set = static function (array &$in, array $path, mixed $value): void { $at = &$in; foreach ($path as $k) $at = &$at[$k]; $at = $value; };
    foreach (THEME_NUMBERS as $name => [$path, $least, $most]) $set($design['tokens'], $path, integer(field($name), $least, $most));
    foreach (THEME_PICKS as $name => [$path, $options]) {
        // A font chosen elsewhere is not one of these; it stays until another is chosen.
        if (field($name) === '') continue;
        $set($design['tokens'], $path, isset($options[field($name)]) ? field($name) : throw new InvalidArgumentException(m2L('اختيار غير معروف.', 'Unknown choice.')));
    }
    $known = campaignPictureChoices($db, themePictures($design), m2L('في الثيم', 'In the theme'));
    foreach (THEME_ARTWORK as $slot => $_) if (isset($_POST['art'])) $design['artwork'][$slot] = campaignPictureFrom($db, is_string($_POST['art'][$slot] ?? null) ? $_POST['art'][$slot] : '', $known) ?? m3DefaultArtwork()[$slot];
    $design['splash'] = ['durationMs' => integer(field('splash_ms'), 0, 1800), 'skippable' => true, 'transition' => field('splash_move')];
    return array_replace($design, ['enabled' => true]);
}

function stylePosted(PDO $db, array $style): array
{
    $text = static fn (string $group, string $place, string $key): string => is_string($_POST[$group][$place][$key] ?? null) ? $_POST[$group][$place][$key] : '';
    foreach (STYLE_CHOICES as $key => $_) $style[$key] = field($key);
    $known = campaignPictureChoices($db, stylePictures($style), m2L('في شكل المكونات', 'In the parts'));
    foreach (['backgrounds' => SCREENS, 'pictures' => STYLE_PICTURES] as $group => $places) foreach ($places as $place) {
        $pair = ['light' => campaignPictureFrom($db, $text($group, $place, 'light'), $known), 'dark' => campaignPictureFrom($db, $text($group, $place, 'dark'), $known)];
        if (count(array_filter($pair)) === 1) throw new InvalidArgumentException(m2L('اختر صورتين: للوضع الفاتح وللداكن.', 'Choose two pictures: one for the light side and one for the dark.') . ' (' . m2L(...DESIGN_PLACE_NAMES[$place]) . ')');
        $style[$group][$place] = $pair['light'] === null ? null : $pair + ($group === 'backgrounds' ? ['veil' => $text($group, $place, 'veil')] : []);
    }
    return $style;
}

/** @return ?array the words that differ from the app's own */
function wordsPosted(): ?array
{
    $out = [];
    foreach (WORD_PLACES as $id => $max) {
        $said = [];
        foreach (['ar', 'en'] as $lang) $said[$lang] = trim(preg_replace('/\s+/u', ' ', is_string($_POST['word'][$id][$lang] ?? null) ? $_POST['word'][$id][$lang] : '') ?? '');
        if ($said === ['ar' => '', 'en' => ''] || $said === (WORD_DEFAULTS[$id] ?? null)) continue;
        if (in_array('', $said, true)) throw new InvalidArgumentException(m2L('النص مطلوب بالعربية والإنجليزية: ', 'Needed in Arabic and English: ') . m2L(...WORD_NAMES[$id]));
        $out[$id] = $said;
    }
    return $out === [] ? null : $out;
}
