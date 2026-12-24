<?php
declare(strict_types=1);

require_once __DIR__ . '/media-workspace.php';
require_once __DIR__ . '/appearance.php';

use Madar\PublicWeb\Shell;

/*
 * M6-02: the website's identity: logo, icons, share picture and loading screen. The owner chooses pictures of the media centre; every size is made here,
 * under an address that carries its own digest, so a browser never shows the old picture for the new one. It reaches both fronts: the public pages
 * (Renderer.php) and the web app's first page and install file (Shell.php). The Android app has its own, and is not touched.
 */

const SITE_IDENTITY_START = ['theme' => '#2B1F6B', 'iconBackground' => '#F4F1F9', 'iconFull' => false,
    'loader' => ['light' => ['background' => '#F4F1F9', 'ink' => '#2B1F6B'], 'dark' => ['background' => '#161123', 'ink' => '#ECE8FF']],
    'logoLight' => null, 'logoDark' => null, 'icon' => null, 'share' => null];
/** Which sizes one icon becomes: side, whether it has the background colour, and how much of the side the picture takes. */
const SITE_ICONS = [
    'favicon' => [48, false, 1.0], 'apple' => [180, true, 0.8], 'any192' => [192, false, 1.0], 'any512' => [512, false, 1.0],
    // A phone may cut a maskable icon to a circle of four fifths; a square of this share stays whole inside it.
    'maskable192' => [192, true, 0.56], 'maskable512' => [512, true, 0.56],
];
const SITE_SHARE = [1200, 630];
const SITE_SHARE_BYTES = 300000;

function siteIdentityFile(): string { return ROOT . '/.madar-identity-on'; }

function siteColor(mixed $v): string
{
    if (!is_string($v) || preg_match('/^#[0-9A-Fa-f]{6}$/D', $v) !== 1) throw new InvalidArgumentException(m2L('اللون غير صالح.', 'Invalid colour.'));
    return strtoupper($v);
}

/** One picture the owner chose, with everything made from it. @param list<string> $names */
function siteMade(mixed $v, array $names): ?array
{
    if ($v === null) return null;
    if (!is_array($v) || !is_array($v['made'] ?? null) || array_diff($names, array_keys($v['made'])) !== []) throw new InvalidArgumentException(m2L('اختر الصورة مرة أخرى.', 'Choose the picture again.'));
    $made = [];
    foreach ($names as $n) $made[$n] = siteImage($v['made'][$n]) ?? throw new InvalidArgumentException(m2L('اختر الصورة مرة أخرى.', 'Choose the picture again.'));
    return ['source' => siteImage($v['source'] ?? null) ?? throw new InvalidArgumentException(m2L('اختر الصورة مرة أخرى.', 'Choose the picture again.')), 'made' => $made];
}

function siteIdentityShape(array $doc): array
{
    $doc += SITE_IDENTITY_START;
    $loader = [];
    foreach (['light', 'dark'] as $mode) foreach (['background', 'ink'] as $c) $loader[$mode][$c] = siteColor($doc['loader'][$mode][$c] ?? null);
    return ['theme' => siteColor($doc['theme']), 'iconBackground' => siteColor($doc['iconBackground']), 'iconFull' => $doc['iconFull'] === true, 'loader' => $loader,
        'logoLight' => siteMade($doc['logoLight'], ['logo']), 'logoDark' => siteMade($doc['logoDark'], ['logo']),
        'icon' => siteMade($doc['icon'], array_keys(SITE_ICONS)), 'share' => siteMade($doc['share'], ['share'])];
}

/** What the two fronts read: the made files only. */
function siteIdentityShown(array $doc): array
{
    $icon = $doc['icon']['made'] ?? [];
    $pick = static fn (string ...$n): array => array_values(array_intersect_key($icon, array_flip($n)));
    return ['theme' => $doc['theme'], 'loader' => $doc['loader'], 'logoLight' => $doc['logoLight']['made']['logo'] ?? null, 'logoDark' => $doc['logoDark']['made']['logo'] ?? null,
        'favicon' => $icon['favicon'] ?? null, 'apple' => $icon['apple'] ?? null, 'icons' => $pick('any192', 'any512'), 'maskable' => $pick('maskable192', 'maskable512'), 'share' => $doc['share']['made']['share'] ?? null];
}

// ---- Making the sizes ----------------------------------------------------------------------------------------------------------------------

/** Opens a picture of the site for drawing. The media centre's limits for design pictures (2 MB, 4 megapixels) were applied when it was chosen. */
function siteOpenPicture(array $image): GdImage
{
    if (!function_exists('imagecreatefromstring')) throw new InvalidArgumentException(m2L('أداة صنع المقاسات غير متاحة على هذا الخادم.', 'The tool that makes the sizes is not available on this server.'));
    $need = $image['width'] * $image['height'] * 10 + 64 * 1048576;
    if (mediaMemoryLimit() < $need) @ini_set('memory_limit', (string) $need);
    if (mediaMemoryLimit() < $need) throw new InvalidArgumentException(m2L('الصورة أكبر من ذاكرة هذا الخادم.', 'The picture is larger than this server’s memory.'));
    $file = ROOT . $image['path'];
    $made = is_file($file) && !is_link($file) ? @imagecreatefromstring((string) file_get_contents($file)) : false;
    if ($made === false) throw new InvalidArgumentException(m2L('تعذّرت قراءة الصورة.', 'The picture could not be read.'));
    imagepalettetotruecolor($made);
    return $made;
}

/** Draws [$from] in the middle of a [$w]×[$h] picture, whole ($cover false) or filling it, and gives it its public address. */
function siteDraw(GdImage $from, int $w, int $h, bool $cover, ?string $background, float $share, string $format): array
{
    [$sw, $sh] = [imagesx($from), imagesy($from)];
    $scale = $cover ? max($w / $sw, $h / $sh) : min($w * $share / $sw, $h * $share / $sh);
    [$dw, $dh] = [max(1, (int) round($sw * $scale)), max(1, (int) round($sh * $scale))];
    $to = imagecreatetruecolor($w, $h);
    imagealphablending($to, false);
    [$r, $g, $b] = $background === null ? [0, 0, 0] : sscanf($background, '#%02x%02x%02x');
    imagefilledrectangle($to, 0, 0, $w, $h, imagecolorallocatealpha($to, $r, $g, $b, $background === null ? 127 : 0));
    imagealphablending($to, $background !== null);
    imagecopyresampled($to, $from, intdiv($w - $dw, 2), intdiv($h - $dh, 2), 0, 0, $dw, $dh, $sw, $sh);
    imagesavealpha($to, $background === null);
    $temp = mediaPrivateFolder('uploads') . '/site-' . bin2hex(random_bytes(8)) . '.tmp';
    try {
        // WhatsApp leaves a heavy picture out of its card, so the share picture gets lighter until it fits.
        foreach ($format === 'jpg' ? [85, 75, 65, 50] : [9] as $quality) {
            if (!($format === 'jpg' ? imagejpeg($to, $temp, $quality) : imagepng($to, $temp, $quality))) throw new RuntimeException('A size was not made');
            clearstatcache(true, $temp);
            if ($format !== 'jpg' || filesize($temp) <= SITE_SHARE_BYTES) break;
        }
        $sha = (string) hash_file('sha256', $temp);
        $path = mediaPublicCopy($temp, $sha, 'uploads/m3/m-' . substr($sha, 0, 32) . '.' . $format);
        return ['path' => '/' . $path, 'sha256' => $sha, 'width' => $w, 'height' => $h];
    } finally { if (is_file($temp)) @unlink($temp); }
}

function siteMakeLogo(?array $source): ?array
{
    if ($source === null) return null;
    $from = siteOpenPicture($source);
    $scale = min(1.0, 480 / max($source['width'], $source['height']));
    return ['source' => $source, 'made' => ['logo' => siteDraw($from, max(1, (int) round($source['width'] * $scale)), max(1, (int) round($source['height'] * $scale)), false, null, 1.0, 'png')]];
}

function siteMakeIcon(?array $source, string $background, bool $full): ?array
{
    if ($source === null) return null;
    if (max($source['width'], $source['height']) < 512) throw new InvalidArgumentException(m2L('صورة الأيقونة أصغر من 512 بكسل، فستظهر مهزوزة. اختر صورة أكبر.', 'The icon picture is under 512 pixels and would look blurred. Choose a larger one.'));
    $from = siteOpenPicture($source);
    $made = [];
    foreach (SITE_ICONS as $name => [$side, $filled, $share]) $made[$name] = siteDraw($from, $side, $side, $full, $filled ? $background : null, $full ? 1.0 : $share, 'png');
    return ['source' => $source, 'made' => $made];
}

/** The share picture: the shape both WhatsApp and Facebook show whole. */
function siteMakeShare(?array $source, string $background = '#F4F1F9'): ?array
{
    if ($source === null) return null;
    [$w, $h] = SITE_SHARE;
    $width = min($w, $source['width'], (int) floor($source['height'] * $w / $h));
    if ($width < 600) throw new InvalidArgumentException(m2L('صورة المشاركة صغيرة. المطلوب 600×315 على الأقل، والأفضل 1200×630.', 'The share picture is too small: at least 600×315, ideally 1200×630.'));
    return ['source' => $source, 'made' => ['share' => siteDraw(siteOpenPicture($source), $width, (int) round($width * $h / $w), true, $background, 1.0, 'jpg')]];
}

// ---- What stops it --------------------------------------------------------------------------------------------------------------------------

/** How much of a picture can be told from a background: the share of its visible points with a contrast of 3 or more. Null when it cannot be measured. */
function sitePictureVisible(array $image, string $background): ?float
{
    if (!function_exists('imagecreatefromstring')) return null;
    $from = siteOpenPicture($image);
    $seen = $clear = 0;
    for ($i = 0; $i < 48; $i++) for ($j = 0; $j < 48; $j++) {
        $c = imagecolorat($from, intdiv($i * $image['width'], 48), intdiv($j * $image['height'], 48));
        if ((($c >> 24) & 0x7f) > 63) continue;
        $seen++;
        if (contrastRatio(sprintf('#%06X', $c & 0xffffff), $background) >= 3) $clear++;
    }
    return $seen === 0 ? 0.0 : $clear / $seen;
}

/** The web app's own first page and install file on this server. @return array{index: ?string, manifest: ?string} */
function siteAppFiles(): array
{
    $read = static fn (string $f): ?string => is_file($f) && !is_link($f) ? (string) file_get_contents($f) : null;
    return ['index' => $read(ROOT . '/web-app/index.html'), 'manifest' => $read(ROOT . '/web-app/manifest.json')];
}

function siteIdentityProblems(array $doc): array
{
    $why = [];
    foreach (['light' => m2L('الفاتح', 'light'), 'dark' => m2L('الداكن', 'dark')] as $mode => $name) {
        $c = $doc['loader'][$mode];
        if (contrastRatio($c['ink'], $c['background']) < 4.5) $why[] = m2L("كلام شاشة التحميل غير واضح على خلفيتها في الوضع {$name}. اختر لونين أبعد عن بعض.", "The loading text is hard to read on its background in {$name} mode. Choose colours further apart.");
        $logo = $doc[$mode === 'dark' ? 'logoDark' : 'logoLight'] ?? $doc[$mode === 'dark' ? 'logoLight' : 'logoDark'];
        if ($logo !== null && is_file(ROOT . $logo['made']['logo']['path']) && (sitePictureVisible($logo['made']['logo'], $c['background']) ?? 1.0) < 0.1) $why[] = m2L("الشعار لا يكاد يظهر على خلفية الوضع {$name}. اختر شعارًا آخر لهذا الوضع أو غيّر الخلفية.", "The logo can hardly be seen on the {$name} background. Choose another logo for it, or change the background.");
    }
    $app = siteAppFiles();
    try {
        if ($app['index'] === null || $app['manifest'] === null || !is_file(ROOT . '/madar-public/app-page.php')) throw new UnexpectedValueException('missing');
        Shell::html($app['index'], siteIdentityShown($doc));
        Shell::manifest($app['manifest'], siteIdentityShown($doc));
    } catch (UnexpectedValueException | JsonException) {
        $why[] = m2L('نسخة التطبيق على الويب ناقصة أو غير معروفة لهذه الصفحة، فلن تظهر الهوية فيها. أكمل نشر الكود أولًا.', 'The web app on this server is missing or not known to this page, so the identity would not show in it. Finish deploying first.');
    }
    return $why;
}

/** The app's loading screen as this identity makes it, in one of the two modes, with nothing in it that runs. Null when the app is not on this server. */
function siteLoaderHtml(?array $shown, bool $dark): ?string
{
    $index = siteAppFiles()['index'];
    if ($index === null) return null;
    if ($shown !== null) try { $index = Shell::html($index, $shown); } catch (UnexpectedValueException) { return null; }
    $index = preg_replace(['#<script\b.*?</script>#s', '#<noscript>.*?</noscript>#s', '#<link rel="manifest"[^>]*>#', '#<base [^>]*>#'], ['', '', '', '<base href="/web-app/"><meta name="robots" content="noindex,nofollow">'], $index);
    return str_replace('(prefers-color-scheme: dark)', $dark ? 'all' : 'not all', (string) $index);
}
