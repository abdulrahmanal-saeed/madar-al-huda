<?php
declare(strict_types=1);

require_once __DIR__ . '/screens.php';

/*
 * M5-07 (REQ-010, 103, 104, 114, 121, 125–130): how the installed app draws its own parts, and the few words the owner may say differently.
 * A choice is always one of the names below; the app knows how to draw each of them, so nothing here is code or a free number.
 * apps/mobile/lib/core/config/m3_style.dart reads the same rules, and style_cases.json is checked by both sides.
 */

/** Every choice, the first being what the app does by itself. */
const STYLE_CHOICES = [
    'depth' => ['flat', 'soft', 'raised'],
    'dialog' => ['plain', 'outlined', 'raised'], 'sheet' => ['plain', 'outlined', 'raised'], 'veil' => ['normal', 'light', 'strong'],
    'field' => ['outlined', 'filled', 'line'], 'focus' => ['thin', 'thick'], 'press' => ['normal', 'soft', 'strong'],
    'loader' => ['orbit', 'pulse', 'still'], 'bar' => ['normal', 'thin', 'thick'],
    'screens' => ['platform', 'fade', 'rise', 'none'], 'pace' => ['normal', 'calm', 'quick'],
];
const STYLE_VEILS = ['strong', 'medium', 'soft'];
/** Decorative places only: official marks, verses and the Google mark have no place here. */
const STYLE_PICTURES = ['welcome', 'empty', 'problem'];

const DESIGN_PLACE_NAMES = ['home' => ['الرئيسية', 'Home'], 'library' => ['المكتبة', 'Library'], 'worship' => ['العبادات', 'Worship'], 'academy' => ['الأكاديمية', 'Academy'], 'welcome' => ['أول تشغيل', 'First start'], 'empty' => ['لا يوجد محتوى', 'Nothing here'], 'problem' => ['تعذّر التحميل', 'Could not load']];

/** The words that may change, with their length in characters. What is not here cannot be changed: consent, permissions, warnings, religious text. */
const WORD_PLACES = [
    'appName' => 30, 'welcomeTitle' => 60, 'welcomeBody' => 240, 'setupTitle' => 60, 'splashWelcome' => 60,
    'loading' => 40, 'emptyText' => 120, 'problemText' => 120, 'retry' => 24,
];
/** What the app says by itself; a test compares it with the app's own files. */
const WORD_DEFAULTS = [
    'appName' => ['ar' => 'مدار الهدى', 'en' => 'Madar Al-Huda'],
    'welcomeTitle' => ['ar' => 'مرحبًا بك في مدار الهدى', 'en' => 'Welcome to Madar Al-Huda'],
    'welcomeBody' => ['ar' => 'سجّل الدخول لتحفظ تقدّمك في الصلاة والأكاديمية والختمة وتنقله إلى أي جهاز. يمكنك البدء كضيف وتسجيل الدخول لاحقًا.', 'en' => 'Sign in to keep your prayer, Academy and khatma progress and take it to any device. You can start as a guest and sign in later.'], 'setupTitle' => ['ar' => 'اختر اللغة والمظهر', 'en' => 'Choose your language and look'], 'splashWelcome' => ['ar' => '', 'en' => ''],
    'loading' => ['ar' => 'جارٍ التحميل', 'en' => 'Loading'], 'emptyText' => ['ar' => 'لم يُضف محتوى هنا بعد.', 'en' => 'Nothing has been added here yet.'],
    'problemText' => ['ar' => 'تعذّر تحميل الأكاديمية. تحقق من الاتصال وحاول مرة أخرى.', 'en' => 'The Academy could not be loaded. Check your connection and try again.'], 'retry' => ['ar' => 'إعادة المحاولة', 'en' => 'Retry'],
];

/** The pictures of the brand that may be replaced. The verse of the start screen is not among them. */
const THEME_ARTWORK = ['logoLight' => ['الشعار، فاتح', 'Logo, light'], 'logoDark' => ['الشعار، داكن', 'Logo, dark'], 'wordmarkLight' => ['الاسم المرسوم، فاتح', 'Drawn name, light'], 'wordmarkDark' => ['الاسم المرسوم، داكن', 'Drawn name, dark'],
    'splashLight' => ['شاشة البداية، فاتح', 'Start screen, light'], 'splashDark' => ['شاشة البداية، داكن', 'Start screen, dark'], 'emblem' => ['قلب علامة التحميل', 'Middle of the loading sign'], 'orbit' => ['دائرة علامة التحميل', 'Ring of the loading sign']];

/** Today's look, spelled out: where a change begins. */
function styleStart(): array
{
    return array_map(static fn (array $names): string => $names[0], STYLE_CHOICES) + ['backgrounds' => array_fill_keys(SCREENS, null), 'pictures' => array_fill_keys(STYLE_PICTURES, null)];
}

function styleValidate(mixed $s, ?PDO $db, ?array $withdrawn = null): ?array
{
    if ($s === null) return null;
    if (!is_array($s)) throw new InvalidArgumentException('Style must be an object.');
    m3ExactKeys($s, [...array_keys(STYLE_CHOICES), 'backgrounds', 'pictures'], 'Style');
    $out = [];
    foreach (STYLE_CHOICES as $key => $names) $out[$key] = in_array($s[$key], $names, true) ? $s[$key] : throw new InvalidArgumentException('Style has an unknown ' . $key . '.');
    foreach (['backgrounds' => SCREENS, 'pictures' => STYLE_PICTURES] as $group => $places) {
        if (!is_array($s[$group])) throw new InvalidArgumentException('Style ' . $group . ' must be an object.');
        m3ExactKeys($s[$group], $places, 'Style ' . $group);
        foreach ($places as $place) {
            $p = $s[$group][$place];
            if ($p !== null) {
                $label = 'Style ' . $group . ' ' . $place;
                if (!is_array($p)) throw new InvalidArgumentException($label . ' must be an object.');
                m3ExactKeys($p, $group === 'backgrounds' ? ['light', 'dark', 'veil'] : ['light', 'dark'], $label);
                if ($group === 'backgrounds' && !in_array($p['veil'], STYLE_VEILS, true)) throw new InvalidArgumentException($label . ' has an unknown veil.');
                // One picture for each side: a light picture under the night colours cannot be read.
                $p = array_replace($p, ['light' => campaignPicture($p['light'], $db, $label . ' light', $withdrawn), 'dark' => campaignPicture($p['dark'], $db, $label . ' dark', $withdrawn)]);
            }
            $out[$group][$place] = $p;
        }
    }
    return $out;
}

/** @return ?array<string, array{ar: string, en: string}> the changed words only */
function wordsValidate(mixed $w): ?array
{
    if ($w === null) return null;
    if (!is_array($w) || $w === [] || array_is_list($w)) throw new InvalidArgumentException('Words must be an object with something in it.');
    if (array_diff(array_keys($w), array_keys(WORD_PLACES)) !== []) throw new InvalidArgumentException('Words name an unknown place.');
    $out = [];
    foreach (WORD_PLACES as $id => $max) {
        if (!array_key_exists($id, $w)) continue;
        $out[$id] = m3Bilingual($w[$id], $max * 4, true, 'Words ' . $id);
        foreach ($out[$id] as $text) {
            if (mb_strlen($text) > $max) throw new InvalidArgumentException('Words ' . $id . ' is too long.');
            if (preg_match('/[\x{00}-\x{1F}\x{7F}-\x{9F}\x{200B}\x{202A}-\x{202E}\x{2028}\x{2029}\x{2066}-\x{2069}\x{FEFF}]/u', $text) !== 0) throw new InvalidArgumentException('Words ' . $id . ' has a hidden character.');
        }
    }
    return $out;
}

/** Every picture of a style, in the shape of campaignPictures. */
function stylePictures(?array $style): array
{
    $out = [];
    foreach (['backgrounds', 'pictures'] as $group) foreach ($style[$group] ?? [] as $place => $p) foreach (['light', 'dark'] as $side) if ($p !== null) $out[] = ['campaign' => 'style', 'place' => "{$group}:{$place}:{$side}", 'ref' => $p[$side], 'crop' => 'center'];
    return $out;
}

/** The pictures of the theme that are not the app's own, in the shape of campaignPictures. */
function themePictures(array $design): array
{
    $out = [];
    foreach (THEME_ARTWORK as $slot => $_) if ($design['artwork'][$slot] !== m3DefaultArtwork()[$slot]) $out[] = ['campaign' => 'theme', 'place' => $slot, 'ref' => $design['artwork'][$slot]];
    return $out;
}
