<?php
declare(strict_types=1);

/* M6-02: the website's identity: every size made here, the web app's own first page and install file with it, and what happens when a part is missing.
 * Synthetic pictures and SQLite only. The parts that draw need GD and say so when it is not there. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-identity-' . bin2hex(random_bytes(5));
mkdir("$root/public/uploads/m3", 0700, true);
mkdir("$root/.madar-admin", 0700, true);
define('ROOT', "$root/public");
register_shutdown_function(static function () use ($root): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    @rmdir($root);
});
error_reporting(E_ALL & ~E_WARNING);   // storage.php names ROOT again; the temporary one above stays
require __DIR__ . '/hadith_support.php';
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'publication-jobs', 'site-admin'] as $file) require_once __DIR__ . "/../admin/$file.php";
error_reporting(E_ALL);
use Madar\PublicWeb\{Shell, Site, Store};

function si(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function siRefused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { si(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    si(false, "$m (was accepted)");
}
si(ROOT === "$root/public" && str_replace('\\', '/', storage()) === "$root/.madar-admin", 'the temporary folders');
putenv('MADAR_M6=1');
$db = hdb();
$db->exec('CREATE TABLE IF NOT EXISTS library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
m4PreviewMigrate($db);
siteTables($db);
$web = dirname(__DIR__, 2) . '/apps/mobile/web';
$lf = static fn (string $f): string => str_replace("\r\n", "\n", (string) file_get_contents($f));
$index = str_replace('$FLUTTER_BASE_HREF', '/', $lf("$web/index.html"));
$manifest = $lf("$web/manifest.json");

// ---- The app's own two files, as they are built today
$shot = static fn (string $n, int $w, int $h, string $ext = 'png'): array => ['path' => '/uploads/m3/m-' . substr(hash('sha256', $n), 0, 32) . ".$ext", 'sha256' => hash('sha256', $n), 'width' => $w, 'height' => $h];
$full = ['theme' => '#112233', 'loader' => ['light' => ['background' => '#FFFFFF', 'ink' => '#000000'], 'dark' => ['background' => '#010203', 'ink' => '#FAFBFC']], 'logoLight' => $shot('light', 480, 200), 'logoDark' => $shot('dark', 480, 200),
    'favicon' => $shot('fav', 48, 48), 'apple' => $shot('apple', 180, 180), 'icons' => [$shot('a192', 192, 192), $shot('a512', 512, 512)], 'maskable' => [$shot('m192', 192, 192), $shot('m512', 512, 512)], 'share' => $shot('share', 1200, 630, 'jpg')];
$html = Shell::html($index, $full);
$head = substr($html, 0, (int) strpos($html, '<script'));
foreach (['content="#112233"', 'content="https://quran.abdulrahmanalsaeed.com' . $full['share']['path'] . '"', 'rel="apple-touch-icon" href="' . $full['apple']['path'] . '"', 'href="' . $full['favicon']['path'] . '"', '--bg: #FFFFFF; --ink: #000000; --muted: #000000;', '--bg: #010203; --ink: #FAFBFC; --muted: #FAFBFC;',
    '<source media="(prefers-color-scheme: dark)" srcset="' . $full['logoDark']['path'] . '"><img src="' . $full['logoLight']['path'] . '" alt="مدار الهدى">'] as $part) si(substr_count($head, $part) === 1, "before any script: $part");
si(!str_contains($html, 'splash-logo.png') && !str_contains($html, 'icons/Icon-'), 'nothing of the old identity stays beside the new');
$bare = static fn (string $h): string => preg_replace(['#<picture>.*?</picture>|<img [^>]*>#', '/#[0-9A-Fa-f]{6}/', '/(og:image" content|apple-touch-icon" href|image\/png" href)="[^"]*"/'], ['P', 'C', '$1'], $h);
si($bare($html) === $bare($index), 'and nothing else of the page changed: scripts, base, texts');
foreach (['<meta name="theme-color"' => '<meta name="colour"', '--muted: #a9a3c4' => '--mute: #a9a3c4', 'id="madar-loading"' => 'id="other"'] as $from => $to) {
    try { Shell::html(str_replace($from, $to, $index), $full); si(false, "a page that lost $from is not half changed"); } catch (UnexpectedValueException) {}
}
$one = Shell::html($index, ['logoDark' => null, 'share' => null, 'favicon' => null, 'apple' => null] + $full);
si(!str_contains($one, '<source') && str_contains($one, 'favicon.png') && str_contains($one, 'icons/Icon-512.png'), 'a part the owner left keeps the built one');

$old = json_decode($manifest, true);
$new = json_decode(Shell::manifest($manifest, $full), true);
foreach (['name', 'short_name', 'start_url', 'scope', 'display', 'lang', 'dir', 'orientation', 'prefer_related_applications', 'description'] as $k) si($new[$k] === $old[$k], "the installed app stays the same app: $k");
si(!isset($new['id']) && $new['start_url'] === '/home' && $new['theme_color'] === '#112233' && $new['background_color'] === '#FFFFFF', 'its colours change');
si(array_column($new['icons'], 'sizes') === ['192x192', '512x512', '192x192', '512x512'] && array_column($new['icons'], 'purpose') === ['maskable', 'maskable'] && !str_contains(json_encode($new, JSON_UNESCAPED_SLASHES), 'icons/Icon'), 'and its icons, all of them');
$half = json_decode(Shell::manifest($manifest, ['maskable' => []] + $full), true);
si(count($half['icons']) === 4 && str_contains(json_encode($half, JSON_UNESCAPED_SLASHES), 'Icon-maskable-512'), 'a kind that was not made keeps the built icons');
try { Shell::manifest(str_replace('"/home"', '"/other"', $manifest), $full); si(false, 'an install file of another app'); } catch (UnexpectedValueException) {}

// ---- A picture that is not on the server
foreach ([$full['logoLight'], $full['icons'][0], $full['icons'][1], $full['maskable'][0], $full['favicon']] as $f) file_put_contents(ROOT . $f['path'], 'x');
$there = Shell::present($full, ROOT);
si($there['logoLight'] !== null && $there['logoDark'] === null && $there['share'] === null && $there['apple'] === null && count($there['icons']) === 2 && $there['maskable'] === [], 'only what is there, and never half a set of icons');
si(Shell::present(['favicon' => ['path' => '/../.madar-admin/library.sqlite3']] + $full, ROOT)['favicon'] === null, 'and only pictures of the site');
array_map('unlink', glob(ROOT . '/uploads/m3/*'));

// ---- What stops a publication, before any picture
$why = static fn (): string => implode(' ', sitePlan($db, 'identity')['problems']);
si(str_contains($why(), 'نسخة التطبيق على الويب ناقصة'), 'without the web app there is nothing to show it in: ' . $why());
mkdir(ROOT . '/web-app');
mkdir(ROOT . '/madar-public/src/Catalog', 0700, true);
file_put_contents(ROOT . '/web-app/index.html', $index);
file_put_contents(ROOT . '/web-app/manifest.json', $manifest);
$public = dirname(__DIR__) . '/public-web';
foreach (['index.php', 'app-page.php', 'site.css', ...array_map(static fn (string $f): string => substr($f, strlen($public) + 1), [...glob("$public/src/*.php"), ...glob("$public/src/Catalog/*.php")])] as $f) file_put_contents(ROOT . "/madar-public/$f", $lf("$public/$f"));
si($why() === '', 'the colours alone can be published, before Home: ' . $why());
$rev = static fn (): int => siteRecord($db, 'identity')['revision'];
$edit = static fn (array $change): array => siteEdit($db, $owner, 'identity', $rev(), static fn (array $d): array => $change + $d);
siRefused(static fn () => $edit(['theme' => 'red']), 'اللون غير صالح', 'a colour');
siRefused(static fn () => $edit(['theme' => '#12345;}body{x']), 'اللون غير صالح', 'nothing but a colour');
siRefused(static fn () => $edit(['logoLight' => ['source' => $shot('x', 10, 10), 'made' => ['logo' => ['path' => '/admin/x.png'] + $shot('x', 10, 10)]]]), 'مركز الوسائط', 'a picture from anywhere else');
$edit(['loader' => ['light' => ['background' => '#FFFFFF', 'ink' => '#DDDDDD'], 'dark' => ['background' => '#000000', 'ink' => '#FFFFFF']]]);
si(str_contains($why(), 'غير واضح على خلفيتها في الوضع الفاتح') && !str_contains($why(), 'الداكن'), 'text that cannot be read: ' . $why());
$edit(['loader' => ['light' => ['background' => '#FFFFFF', 'ink' => '#222222'], 'dark' => ['background' => '#000000', 'ink' => '#FFFFFF']], 'theme' => '#334455']);

$publish = static function (string $mode = 'publish') use ($db, $owner): void {
    $p = sitePreview($db, $owner, 'identity', $mode);
    si($p['confirmation'] !== null, 'a confirmation: ' . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    siteConfirm($db, $owner, 'identity', $mode, $p['confirmation']['token']);
};
si(!is_file(siteIdentityFile()), 'a draft is not an identity');
$p = sitePreview($db, $owner, 'identity');
file_put_contents(ROOT . '/web-app/index.html', $index . "\n");
siRefused(static fn () => siteConfirm($db, $owner, 'identity', 'publish', $p['confirmation']['token']), 'تغيّر شيء منذ المعاينة', 'the web app was deployed after the preview');
file_put_contents(ROOT . '/web-app/index.html', $index);
$publish();
si(is_file(siteIdentityFile()) && siteServedRight($db) && siteServed()['identity']['theme'] === '#334455', 'published to both fronts');
$loader = siteViewHtml($db, $owner, sitePreview($db, $owner, 'identity')['views']['after'], '/home', null, true);
si($loader !== null && !str_contains($loader, '<script') && !str_contains($loader, '<noscript') && str_contains($loader, 'noindex') && str_contains($loader, '@media all {') && str_contains($loader, 'madar-loading'), 'the preview is the app’s own first page, and runs nothing');

// ---- app-page.php as the server runs it
$ask = static function (string $path, string $tag = '') : array {
    $code = '$_SERVER["REQUEST_URI"] = ' . var_export($path, true) . '; $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["HTTP_IF_NONE_MATCH"] = ' . var_export($tag, true) . '; register_shutdown_function(static function (): void { fwrite(STDERR, "STATUS " . (http_response_code() ?: 200)); }); require ' . var_export(ROOT . '/madar-public/app-page.php', true) . ';';
    $run = proc_open([PHP_BINARY, '-d', 'log_errors=0', '-d', 'display_errors=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
    proc_close($run);
    return [(int) preg_replace('/.*STATUS (\d+).*/s', '$1', $out[1]), $out[0]];
};
[$status, $body] = $ask('/home?x=1');
si($status === 200 && str_contains($body, 'content="#334455"') && str_contains($body, 'flutter_bootstrap.js'), 'the app’s page has it');
si($ask('/home', 'W/"' . substr(hash('sha256', $body), 0, 32) . '-gzip"')[0] === 304 && $ask('/home', '"other"')[0] === 200, 'and is not sent twice to a browser that has it');
si(json_decode($ask('/manifest.json')[1], true)['theme_color'] === '#334455', 'the install file too');
$live = siteFolder() . '/live.json';
$good = (string) file_get_contents($live);
file_put_contents($live, 'broken');
si($ask('/home')[1] === $index, 'a damaged identity: the built page, whole');
file_put_contents($live, $good);
file_put_contents(ROOT . '/web-app/index.html', str_replace('theme-color', 'other-color', $index));
si($ask('/home')[1] === str_replace('theme-color', 'other-color', $index), 'a build it does not know: that build, untouched');
file_put_contents(ROOT . '/web-app/index.html', $index);
rename(ROOT . '/web-app/index.html', ROOT . '/web-app/away');
si($ask('/home')[0] === 503, 'in the middle of a deployment it asks to come back');
rename(ROOT . '/web-app/away', ROOT . '/web-app/index.html');
$publish('withdraw');
si(!is_file(siteIdentityFile()) && !isset(siteServed()['identity']) && siteServedRight($db) && $ask('/home')[1] === $index, 'going back to the built identity');
siteRestore($db, $owner, 'identity', $rev(), (int) siteVersions($db, 'identity')[0]['id']);
$publish();
si(siteServed()['identity']['theme'] === '#334455', 'and to an earlier one');

// ---- The sizes
if (!function_exists('imagecreatetruecolor')) { echo "the website's identity on both fronts passed (no GD here: the sizes were not made)\n"; return; }
$picture = static function (int $w, int $h, callable $draw, bool $clear = true): array {
    $im = imagecreatetruecolor($w, $h);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocatealpha($im, 255, 255, 255, $clear ? 127 : 0));
    $draw($im);
    ob_start(); imagepng($im); $png = (string) ob_get_clean();
    $sha = hash('sha256', $png);
    file_put_contents(ROOT . '/uploads/m3/m-' . substr($sha, 0, 32) . '.png', $png);
    return ['path' => '/uploads/m3/m-' . substr($sha, 0, 32) . '.png', 'sha256' => $sha, 'width' => $w, 'height' => $h];
};
$dark = $picture(1000, 500, static fn ($im) => imagefilledrectangle($im, 0, 0, 999, 499, imagecolorallocate($im, 20, 10, 60)));
$white = $picture(1000, 500, static fn ($im) => imagefilledrectangle($im, 100, 100, 899, 399, imagecolorallocate($im, 255, 255, 255)));
$small = $picture(300, 300, static fn ($im) => null);
siRefused(static fn () => siteMakeIcon($small, '#FFFFFF', false), 'أصغر من 512', 'a small icon');
siRefused(static fn () => siteMakeShare($small), 'صورة المشاركة صغيرة', 'a small share picture');
$open = static fn (array $i): GdImage => imagecreatefromstring((string) file_get_contents(ROOT . $i['path']));
$at = static fn (GdImage $im, int $x, int $y): array => array_values(imagecolorsforindex($im, imagecolorat($im, $x, $y)));
$icon = siteMakeIcon($dark, '#FF0000', false)['made'];
foreach (SITE_ICONS as $n => [$side]) si([$icon[$n]['width'], $icon[$n]['height']] === [$side, $side] && array_slice((array) getimagesize(ROOT . $icon[$n]['path']), 0, 2) === [$side, $side] && hash_file('sha256', ROOT . $icon[$n]['path']) === $icon[$n]['sha256'], "$n is {$side}×{$side} under its own digest");
// A square logo is the one whose corners come nearest to the cut.
$square = $picture(600, 600, static fn ($im) => imagefilledrectangle($im, 0, 0, 599, 599, imagecolorallocate($im, 20, 10, 60)));
$mask = $open(siteMakeIcon($square, '#FF0000', false)['made']['maskable512']);
$outside = 0;
for ($x = 0; $x < 512; $x += 4) for ($y = 0; $y < 512; $y += 4) if (($x - 256) ** 2 + ($y - 256) ** 2 > (0.4 * 512) ** 2 && $at($mask, $x, $y) !== [255, 0, 0, 0]) $outside++;
si($outside === 0 && $at($mask, 256, 256)[2] === 60, "a circular cut never touches the logo ($outside points)");
si($at($open($icon['any512']), 5, 5)[3] === 127 && $at($open($icon['apple']), 2, 2) === [255, 0, 0, 0], 'clear where it may be, filled where a phone would paint it black');
$fill = $open(siteMakeIcon($dark, '#FF0000', true)['made']['maskable192']);
si($at($fill, 1, 1)[2] === 60, 'a picture with its own background reaches the edges');
$share = siteMakeShare($picture(2000, 1400, static function ($im): void { mt_srand(7); for ($i = 0; $i < 9000; $i++) imagefilledrectangle($im, $x = mt_rand(0, 1990), $y = mt_rand(0, 1390), $x + 40, $y + 40, imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255))); }, false))['made']['share'];
si([$share['width'], $share['height']] === [1200, 630] && str_ends_with($share['path'], '.jpg') && getimagesize(ROOT . $share['path'])[2] === IMAGETYPE_JPEG, 'the share picture has the shape both services show whole');
printf("share picture of noise: %d bytes\n", filesize(ROOT . $share['path']));
$plain = siteMakeShare($dark)['made']['share'];
si($plain['width'] === 952 && filesize(ROOT . $plain['path']) <= SITE_SHARE_BYTES, 'a smaller picture is not stretched: ' . $plain['width']);
$again = siteMakeIcon($dark, '#FF0000', false)['made'];
si($again === $icon, 'the same choice makes the same files');
si(glob(storage() . '/media-files/uploads/site-*') === [] && glob(ROOT . '/uploads/m3/*.part') === [], 'no leftovers');

// ---- A logo that cannot be seen, and one that failed to arrive
$edit(['logoLight' => siteMakeLogo($white), 'logoDark' => null]);
si(str_contains($why(), 'الشعار لا يكاد يظهر على خلفية الوضع الفاتح') && !str_contains($why(), 'الوضع الداكن'), 'a white logo on white: ' . $why());
$edit(['logoLight' => siteMakeLogo($dark), 'logoDark' => siteMakeLogo($white), 'icon' => siteMakeIcon($dark, '#FF0000', false), 'share' => siteMakeShare($dark)]);
si($why() === '', 'each logo on its own background: ' . $why());
$p = sitePreview($db, $owner, 'identity');
$gone = ROOT . siteRecord($db, 'identity')['draft']['icon']['made']['maskable512']['path'];
rename($gone, "$gone.away");
$before = (string) file_get_contents($live);
siRefused(static fn () => siteConfirm($db, $owner, 'identity', 'publish', $p['confirmation']['token']), 'صورة ناقصة', 'one size that failed to arrive stops all of them');
si(file_get_contents($live) === $before, 'and visitors keep the whole earlier identity');
rename("$gone.away", $gone);
siteConfirm($db, $owner, 'identity', 'publish', $p['confirmation']['token']);
$raw = (string) file_get_contents($live);
si(!str_contains($raw, substr($dark['sha256'], 0, 32)) && !str_contains($raw, 'source'), 'the public file names the made sizes only');
$body = $ask('/home')[1];
si(str_contains($body, siteServed()['identity']['logoDark']['path']) && str_contains($body, siteServed()['identity']['share']['path']), 'the app’s page has the pictures');
unlink(ROOT . siteServed()['identity']['share']['path']);
$body = $ask('/home')[1];
si(str_contains($body, 'icons/Icon-512.png') && str_contains($body, siteServed()['identity']['logoDark']['path']), 'a picture lost later: the built one in its place only');

// ---- The website's own pages, and a page with its own share picture
$own = siteMakeShare($picture(1300, 700, static fn ($im) => imagefilledrectangle($im, 0, 0, 1299, 699, imagecolorallocate($im, 0, 90, 0)), false));
siteEdit($db, $owner, 'home', 0, static fn (array $d): array => ['share' => $own] + $d);
$p = sitePreview($db, $owner, 'home');
siteConfirm($db, $owner, 'home', 'publish', $p['confirmation']['token']);
$site = Site::read(siteFolder(), null, 'v', ROOT) ?? throw new RuntimeException('FAILED: no site');
si($site->identity()['share'] === null && $site->identity()['favicon'] !== null, 'the website leaves out the lost picture too');
$html = (string) siteHtml($db, siteServed(), '/en/');
$head = substr($html, 0, (int) strpos($html, '</head>'));
si(str_contains($head, 'og:image" content="https://quran.abdulrahmanalsaeed.com' . $own['made']['share']['path'] . '"><meta property="og:image:width" content="1200"') && str_contains($head, 'summary_large_image') && !str_contains($head, siteServed()['identity']['share']['path']), 'the page’s own picture comes before the general one');
si(str_contains($head, 'rel="icon" href="' . siteServed()['identity']['favicon']['path'] . '"') && str_contains($head, 'theme-color" content="#334455"') && str_contains($html, siteServed()['identity']['logoLight']['path']), 'icon, colour and logo');
$refs = json_encode(siteMediaRefs($db), JSON_UNESCAPED_SLASHES);
foreach ([$dark, siteServed()['identity']['favicon'], $own['made']['share']] as $f) si(str_contains($refs, substr($f['sha256'], 0, 32)), 'the media centre knows every one of them, the originals too');
echo "the website's identity on both fronts, its sizes, checks, preview, fallback and return passed\n";
