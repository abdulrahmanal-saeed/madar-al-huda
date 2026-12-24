<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/* M6-01 over real HTTP: the owner's forms on one side, a visitor's browser on the other, with the website's code as it is deployed between them. */
function sh(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
foreach (['MADAR_M1=1', 'MADAR_M2=1', 'MADAR_M3=1', 'MADAR_M6=1'] as $e) putenv($e);
$site = new M4Site('website');
$site->enrol();
$db = $site->db();
$web = "{$site->tmp}/site";
$public = dirname(__DIR__) . '/public-web';
mkdir("$web/madar-public/src/Catalog", 0700, true);
// Line ends as the repository keeps them and as the server gets them, whatever this checkout has.
$deploy = static fn (string $from, string $to): int|false => file_put_contents($to, str_replace("\r\n", "\n", (string) file_get_contents($from)));
foreach (['index.php', 'app-page.php', 'site.css', ...array_map(static fn (string $f): string => substr($f, strlen($public) + 1), [...glob("$public/src/*.php"), ...glob("$public/src/Catalog/*.php")])] as $f) $deploy("$public/$f", "$web/madar-public/$f");

$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$pipes = [];
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $web, "$web/madar-public/index.php"], [['pipe', 'r'], ['file', "{$site->tmp}/visitor.log", 'w'], ['file', "{$site->tmp}/visitor.log", 'a']], $pipes);
register_shutdown_function(static function () use ($server): void { proc_terminate($server); proc_close($server); });
for ($i = 0; $i < 50 && !($c = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
if ($c) fclose($c);
/** @return array{0: int, 1: string, 2: string} status, body, headers */
$visit = static function (string $path, string $language = '') use ($port): array {
    $body = (string) @file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'header' => $language === '' ? '' : "Accept-Language: $language"]]));
    preg_match('/ (\d{3})/', $http_response_header[0] ?? '', $m);
    return [(int) ($m[1] ?? 0), $body, implode("\n", $http_response_header ?? [])];
};
$fill = static function (array $form, array $values): array {
    foreach ($form[1] as &$f) if (array_key_exists($f[0], $values)) { $f[1] = $values[$f[0]]; unset($values[$f[0]]); }
    unset($f);
    foreach ($values as $k => $v) $form[1][] = [$k, $v];
    return $form;
};
$form = static function (string $html, string ...$needles) use ($site): array { return M4Site::form($html, ...$needles) ?? throw new RuntimeException('FAILED: no form ' . implode(' ', $needles) . "\n" . $site->complaints()); };
$live = static fn (): ?string => is_file("{$site->tmp}/.madar-admin/site/live.json") ? hash_file('sha256', "{$site->tmp}/.madar-admin/site/live.json") : null;

// ---- The page, the menu that reaches it, and visitors who have nothing yet
$page = $site->get('section=site');
sh($site->status === 200 && str_contains($page, 'site.css') && str_contains($page, 'الموقع متوقف') && $site->complaints() === '', 'the page opens: ' . $site->complaints());
sh(str_contains($site->get(''), 'href="./?section=site"'), 'the menu reaches it');
sh($visit('/ar/')[0] === 404, 'off: the website answers nothing');

// ---- Edit through the forms
$edit = $form($page, 'value="site_page_save"');
$site->send(...$fill($edit, ['title_ar' => 'مدار <الهدى>', 'title_en' => 'Madar "Home"']));
sh($site->status === 303, 'the title is saved: ' . $site->status . $site->complaints());
$site->send(...$fill($edit, ['title_ar' => 'من تبويب قديم', 'title_en' => 'From an old tab']));
sh(str_contains($site->last, 'تغيّرت المسودة منذ فتحت') && str_contains($site->last, 'From an old tab') && !str_contains($site->get('section=site'), 'From an old tab'), 'an older tab is refused, and keeps what was typed');
$open = $site->get('section=site&block=start');
$block = $form($open, 'value="site_block_save"');
$site->send(...$fill($block, ['title_ar' => 'اقرأ اليوم', 'title_en' => 'Read today', 'text_en' => "First.\n\nSecond <b>part</b>.", 'button[0][target]' => 'app:/quran', 'button[2][label_ar]' => 'الأذكار', 'button[2][label_en]' => 'Adhkar', 'button[2][target]' => 'app:/worship/adhkar']));
sh($site->status === 303, 'a section is saved: ' . $site->complaints());
$site->send(...$fill($form($site->get('section=site&block=start'), 'value="site_block_save"'), ['button[1][url]' => 'javascript:alert(1)', 'title_en' => 'Typed and kept']));
sh($site->status === 200 && str_contains($site->last, 'الرابط لا يفتح شاشة') && str_contains($site->last, 'Typed and kept'), 'an unsafe link is refused, and the form keeps the text');
// A picture of the media centre: chosen once, kept when the section is saved again, and held for as long as a page needs it.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
@mkdir("$web/uploads", 0700, true);
file_put_contents("$web/uploads/photo.png", $png);
$scan = $form($site->get('section=media_center'), 'value="media_scan"');
for ($i = 0; $i < 60 && (json_decode($site->send($scan[0], $scan[1], ['Accept: application/json']), true)['status'] ?? '') === 'running'; $i++);
$open = $site->get('section=site&block=start');
sh(preg_match('/<option value="(media:[^"]+)"[^>]*>photo/', $open, $m) === 1, 'the picture is in the list');
$site->send(...$fill($form($open, 'value="site_block_save"'), ['image' => $m[1], 'alt_ar' => 'صورة', 'alt_en' => 'A photo']));
$picture = '/uploads/m3/m-' . substr(hash('sha256', $png), 0, 32) . '.png';
sh($site->status === 303 && is_file($web . $picture), 'it gets its fixed public copy: ' . $site->complaints());
$again = $site->get('section=site&block=start');
sh(str_contains($again, 'class="cmp-thumb"') && str_contains($again, $picture), 'the editor shows it');
$site->send(...$form($again, 'value="site_block_save"'));
sh(json_decode((string) $db->query("SELECT draft FROM site_records WHERE id = 'home'")->fetchColumn(), true)['blocks'][0]['image']['path'] === $picture, 'saving the section again keeps it');
$site->send(...$fill($form($site->get('section=site&block=start'), 'value="site_block_save"'), ['image' => 'media:nothing']));
sh($site->status === 200 && str_contains($site->last, 'لم تعد في القائمة') , 'a picture outside the list is refused');
$add = $form($site->get('section=site'), 'value="site_block_add"');
$site->send(...$fill($add, ['type' => 'faq']));
preg_match('/block=(s-[a-f0-9]{8})/', $site->target(), $m);
$faq = $m[1] ?? '';
sh($faq !== '', 'a section is added: ' . $site->target());
$site->send(...$fill($form($site->get("section=site&block=$faq"), 'value="site_block_save"'), ['title_ar' => 'أسئلة', 'title_en' => 'Questions', 'item[0][title_ar]' => 'هل هو مجاني؟', 'item[0][title_en]' => 'Is it free?', 'item[0][text_ar]' => 'نعم.', 'item[0][text_en]' => 'Yes.']));
sh($site->status === 303, 'and filled: ' . $site->complaints());
$up = $form($site->get('section=site'), 'value="site_block_do"', 'name="block" value="' . $faq . '"');
$site->send(...$fill($up, ['do' => 'up']));
$site->send(...$fill($form($site->get('section=site'), 'value="site_block_do"', 'name="block" value="news"'), ['do' => 'hide']));
$blocks = json_decode((string) $db->query("SELECT draft FROM site_records WHERE id = 'home'")->fetchColumn(), true)['blocks'];
sh(array_column($blocks, 'id') === ['start', 'inside', $faq, 'news'] && $blocks[3]['hidden'] === true, 'order and hiding from the list');
sh($live() === null, 'nothing of this reached visitors');

// ---- Preview, then publish
$preview = $form($site->get('section=site'), 'value="site_preview"');
$shown = $site->send(...$preview);
sh($site->status === 200 && preg_match_all('/site_view=([a-f0-9]{48})&amp;path=([^"]+)"/', $shown, $m) >= 3, 'the preview shows the page: ' . $site->complaints());
[$view, $csp] = [$site->get("site_view={$m[1][0]}&path=%2Fen%2F"), implode("\n", $site->headers)];
sh($site->status === 200 && str_contains($view, 'Read today') && str_contains($view, 'Second &lt;b&gt;part&lt;/b&gt;.') && str_contains($view, 'noindex,nofollow'), 'the private address draws the draft');
sh(str_contains($csp, 'no-store') && str_contains($csp, 'X-Robots-Tag: noindex') && str_contains($csp, "frame-ancestors 'self'") && str_contains($csp, 'no-referrer') && !str_contains($csp, 'script-src'), 'and is not kept, indexed or framed elsewhere');
sh($visit("/admin/?site_view={$m[1][0]}&path=/en/")[0] === 404 && !str_contains((string) @file_get_contents($site->url("site_view={$m[1][0]}&path=%2Fen%2F"), false, stream_context_create(['http' => ['ignore_errors' => true]])), 'Read today'), 'a person who is not signed in sees nothing of it');
$confirm = $form($shown, 'value="site_publish"');
$site->send($confirm[0], array_values(array_filter($confirm[1], static fn (array $f): bool => $f[0] !== 'm4_token')));
sh(str_contains($site->last, 'المعاينة مفقودة') && $live() === null, 'publishing without the confirmation is refused by the server');
$site->send(...$fill($form($site->get('section=site&block=start'), 'value="site_block_save"'), ['title_en' => 'Read every day']));
$site->send(...$confirm);
sh(str_contains($site->last, 'تغيّر شيء منذ المعاينة') && $live() === null, 'the draft moved after the preview: refused');
sh(str_contains($site->last, 'Read every day') || $site->status === 200, 'the page answers');
$site->get('section=site');
sh($live() === null, 'leaving the preview does nothing');
$confirm = $form($site->send(...$form($site->get('section=site'), 'value="site_preview"')), 'value="site_publish"');
$site->send(...$confirm);
sh($site->status === 303 && $live() !== null, 'published: ' . $site->complaints());
$once = $live();
$site->send(...$confirm);
sh($live() === $once && $site->status === 200, 'the same confirmation again publishes nothing');

$menus = $site->get('section=site&record=menus');
$site->send(...$fill($form($menus, 'value="site_menu_save"'), ['header[0][label_ar]' => 'المصحف', 'header[0][label_en]' => 'Mushaf', 'header[0][order]' => '9', 'footer[3][url]' => 'https://example.org/about', 'footer[3][label_ar]' => 'عنّا', 'footer[3][label_en]' => 'About']));
sh($site->status === 303, 'the menus are saved: ' . $site->complaints());
$site->send(...$form($site->send(...$form($site->get('section=site&record=menus'), 'value="site_preview"')), 'value="site_publish"'));
sh($site->status === 303, 'and published: ' . $site->complaints());

// ---- Turning it on
sh($visit('/en/')[0] === 404, 'published, and still off');
$review = $site->send(...$form($site->get('section=site'), 'value="site_switch_preview"'));
$on = $form($review, 'value="site_switch"');
sh(!is_file("$web/.madar-site-on"), 'reviewing changes nothing');
$site->send(...$on);
sh($site->status === 303 && is_file("$web/.madar-site-on"), 'on: ' . $site->complaints());
[$status, $en, $headers] = $visit('/en/');
sh($status === 200 && str_contains($en, 'Read every day') && str_contains($en, '<title>Madar &quot;Home&quot; · Madar Al-Huda</title>') && str_contains($en, 'index,follow'), 'visitors have the published page');
sh(preg_match('#Prayer times</a>.*Mushaf</a>#s', substr($en, 0, (int) strpos($en, '<main'))) === 1 && str_contains($en, 'href="https://example.org/about"'), 'with the menus, in their order');
sh(str_contains($visit('/ar/')[1], 'مدار &lt;الهدى&gt;') && !str_contains($visit('/ar/')[1], 'site_view'), 'and in Arabic, with no trace of a preview');
sh(str_contains($headers, 'no-store'), 'pages are asked for again on every visit');
sh(str_contains($en, 'src="' . $picture . '"') && str_contains($en, 'alt="A photo"'), 'with the picture');
foreach (['' => '/ar/', 'ar-EG,ar;q=0.9,en;q=0.8' => '/ar/', 'en-US,en;q=0.9' => '/en/', 'fr-FR,fr;q=0.9,ar;q=0.5' => '/en/', 'en;q=0.3, ar' => '/ar/', '*' => '/ar/', "x\0y" => '/ar/'] as $language => $to) {
    [$status, , $h] = $visit('/', (string) $language);
    sh($status === 302 && preg_match('#^Location: ' . $to . '$#mi', $h) === 1 && stripos($h, 'Vary: Accept-Language') !== false, "«/» for " . json_encode($language) . " goes to $to: $h");
}
$xml = $visit('/sitemap-site.pages.xml')[1];
sh(substr_count($xml, '<loc>') === 2 && str_contains($xml, '/ar/</loc>') && str_contains($visit('/sitemap.xml')[1], 'sitemap-site.pages.xml'), 'the sitemap holds the two pages');

// ---- The preview was the page
$token = (static function () use ($site, $form, $fill): string { $site->send(...$fill($form($site->get('section=site'), 'value="site_page_save"'), ['description_en' => 'Another description.'])); $h = $site->send(...$form($site->get('section=site'), 'value="site_preview"')); preg_match('/site_view=([a-f0-9]{48})/', $h, $m); return $m[1]; })();
$draft = $site->get("site_view=$token&path=%2Fen%2F");
$site->send(...$form($site->send(...$form($site->get('section=site'), 'value="site_preview"')), 'value="site_publish"'));
$plain = static fn (string $h): string => preg_replace(['/"dateModified":"[^"]+"/', '/"datePublished":"[^"]+"/'], '', (string) preg_replace('/(?:no)?index,(?:no)?follow/', 'R', (string) preg_replace_callback('#\./\?site_view=[a-f0-9]{48}&amp;path=([^"]+)#', static fn (array $m): string => rawurldecode($m[1]), $h)));
sh($plain($draft) === $plain($visit('/en/')[1]), 'what was previewed is what visitors got, to the letter');

// ---- Restore
$site->send(...$form($site->get('section=site'), 'value="site_restore"', 'name="version" value="1"'));
sh($site->status === 303 && str_contains($visit('/en/')[1], 'Another description.'), 'a restored version waits in the draft');
$site->send(...$form($site->send(...$form($site->get('section=site'), 'value="site_preview"')), 'value="site_publish"'));
sh(!str_contains($visit('/en/')[1], 'Another description.'), 'until it is published');

// ---- The website prepared again: the owner's work stays
$before = $visit('/en/')[1];
$stage = "{$site->tmp}/again";
exec('python3 ' . escapeshellarg("$public/stage.py") . ' ' . escapeshellarg($stage) . ' 2>&1', $out, $code);
sh($code === 0 && !is_file("$stage/.madar-site-on"), 'preparing the site does not turn it on or off: ' . implode("\n", $out));
foreach (['index.php', 'app-page.php', 'site.css', ...array_map(static fn (string $f): string => substr($f, strlen("$stage/madar-public/")), [...glob("$stage/madar-public/src/*.php"), ...glob("$stage/madar-public/src/Catalog/*.php")])] as $f) $deploy("$stage/madar-public/$f", "$web/madar-public/$f");
foreach (glob("$stage/madar-web/*") ?: [] as $f) { @mkdir("$web/madar-web"); copy($f, "$web/madar-web/" . basename($f)); }
sh($visit('/en/')[1] === $before && is_file("$web/.madar-site-on"), 'prepared twice, the same page');

// ---- M6-02: the identity, from the same page to both fronts
mkdir("$web/web-app");
$app = dirname(__DIR__, 2) . '/apps/mobile/web';
$deploy("$app/index.html", "$web/web-app/index.html");
$deploy("$app/manifest.json", "$web/web-app/manifest.json");
$open = $site->get('section=site&record=identity');
sh($site->status === 200 && str_contains($open, 'value="site_identity_save"') && !str_contains($open, 'mode" value="withdraw'), 'the identity page: ' . $site->complaints());
$site->send(...$fill($form($open, 'value="site_identity_save"'), ['theme' => 'javascript:1']));
sh($site->status === 200 && str_contains($site->last, 'اللون غير صالح'), 'a colour is a colour');
$site->send(...$fill($form($open, 'value="site_identity_save"'), ['theme' => '#0a7755', 'light_ink' => '#333333']));
sh($site->status === 303, 'the identity is saved: ' . $site->complaints());
sh(!str_contains($visit('/en/')[1], '#0A7755'), 'and visitors have nothing of it');
$shown = $site->send(...$form($site->get('section=site&record=identity'), 'value="site_preview"'));
preg_match('/site_view=([a-f0-9]{48})&amp;path=%2Fhome&amp;look=dark/', $shown, $m);
sh(isset($m[1]) && str_contains($shown, 'site-whatsapp') && str_contains($shown, 'site-circle'), 'the preview has the loading screen, icons and cards: ' . $site->complaints());
$loader = $site->get("site_view={$m[1]}&path=%2Fhome&look=dark");
$headers = implode("\n", $site->headers);
sh($site->status === 200 && str_contains($loader, '#0A7755') && str_contains($loader, 'madar-loading') && !str_contains($loader, '<script') && !str_contains($headers, 'script-src') && str_contains($headers, "default-src 'none'") && str_contains($headers, 'no-store'), 'the app’s own first page, running nothing');
$site->send(...$form($shown, 'value="site_publish"'));
sh($site->status === 303 && is_file("$web/.madar-identity-on") && str_contains($visit('/en/')[1], '<meta name="theme-color" content="#0A7755">'), 'published: ' . $site->complaints());
sh(str_contains($site->get('section=site&record=identity'), 'name="mode" value="withdraw"'), 'and the way back is offered');
$site->send(...$form($site->send(...$form($site->last, 'name="mode" value="withdraw"')), 'value="site_publish"'));
clearstatcache();
sh($site->status === 303 && !is_file("$web/.madar-identity-on") && !str_contains($visit('/en/')[1], '#0A7755'), 'the built identity again: ' . $site->complaints());

// ---- M6-03: a page of the owner's own, from its first draft to its old address
mkdir("$web/download");
file_put_contents("$web/download/index.html", '<h1 id="hero-title">OLD-DOWNLOAD</h1>');
$pages = $site->get('section=site&record=pages');
sh($site->status === 200 && str_contains($pages, 'value="site_page_new"') && $site->complaints() === '', 'the list of pages: ' . $site->complaints());
$new = $form($pages, 'value="site_page_new"');
$site->send(...$fill($new, ['template' => 'academy', 'slug' => 'quran']));
sh($site->status === 200 && str_contains($site->last, 'محجوز') && str_contains($site->last, 'value="quran"'), 'an address of the app is refused, and kept to be corrected');
$make = static function (string $template, string $slug) use ($site, $form, $fill): string {
    $site->send(...$fill($form($site->get('section=site&record=pages'), 'value="site_page_new"'), ['template' => $template, 'slug' => $slug]));
    sh($site->status === 303 && preg_match('/record=(p-[a-f0-9]{8})/', $site->target(), $m) === 1, "the page $slug is made: " . $site->complaints());
    return $m[1];
};
$go = static function (string $record, string $mode = 'publish') use ($site, $form): string {
    $shown = $site->send(...$form($site->get("section=site&record=$record"), 'value="site_preview"', ...($mode === 'withdraw' ? ['name="mode" value="withdraw"'] : [])));
    $site->send(...$form($shown, 'value="site_publish"'));
    sh($site->status === 303, "$mode $record: " . $site->complaints());
    return $shown;
};
$academy = $make('academy', 'academy');
sh($visit('/ar/academy/')[0] === 404, 'a draft is nobody’s page');
$open = $site->get("section=site&record=$academy&block=levels");
sh(str_contains($open, 'name="subjects"') && str_contains($open, 'name="locale_en"') && str_contains($open, 'name="slug"') && $site->complaints() === '', 'its editor: ' . $site->complaints());
$shown = $go($academy);
sh(str_contains($shown, 'path=%2Far%2Facademy%2F') && str_contains($shown, 'path=%2Fen%2Facademy%2F'), 'the preview is of the page itself');
[$status, $html] = $visit('/ar/academy/');
sh($status === 200 && str_contains($html, 'href="/academy">ابدأ التعلم</a>') && str_contains($html, '<summary>هل أحتاج إلى حساب؟') && !str_contains($html, '<script src'), 'whole, with no script');
sh(str_contains($visit('/sitemap-site.pages.xml')[1], '/en/academy/</loc>'), 'and in the sitemap');
$site->send(...$fill($form($site->get("section=site&record=$academy"), 'value="site_page_save"'), ['slug' => 'Learn']));
sh($site->status === 303, 'another address: ' . $site->complaints());
$go($academy);
[$status, , $headers] = $visit('/ar/academy/');
sh($status === 301 && preg_match('#^Location: /ar/learn/$#mi', $headers) === 1 && $visit('/en/learn/')[0] === 200 && $visit('/ar/nothing/')[0] === 404, "the old address leads there: $headers");
[$status, $html] = $visit('/download/');
sh($status === 200 && str_contains($html, 'OLD-DOWNLOAD'), 'the old download page until there is a new one');
$download = $make('download', 'download');
$go($download);
[$status, , $headers] = $visit('/download/', 'en');
sh($status === 302 && preg_match('#^Location: /en/download/$#mi', $headers) === 1 && str_contains($visit('/en/download/')[1], 'Soon on Google Play') && !str_contains($visit('/en/download/')[1], 'play.google.com'), "then the new one: $headers");
$open = $site->get('section=site&record=downloads');
sh(str_contains($open, 'لا تظهر أبدًا') && !str_contains($open, 'type="url"'), 'the channels, with no place for a link');
$send = $fill($form($open, 'value="site_downloads_save"'), []);
$send[1] = [...array_filter($send[1], static fn (array $f): bool => $f[0] !== 'play'), ['play', '1'], ['url', 'https://example.org/dev.apk'], ['channel', 'dev']];
$site->send($send[0], array_values($send[1]));
$shown = $go('downloads');
sh(str_contains($shown, 'path=%2Fen%2Fdownload%2F') && str_contains($visit('/en/download/')[1], 'play.google.com/store/apps/details?id=com.abdulrahmanalsaeed.madaralhuda"') && !str_contains($visit('/en/download/')[1], 'example.org/dev'), 'open to everyone: Google Play, and never the posted link');
$shown = $go($academy, 'withdraw');
sh($visit('/ar/learn/')[0] === 404 && $visit('/ar/academy/')[0] === 404 && !str_contains($visit('/sitemap-site.pages.xml')[1], '/learn/'), 'withdrawn from every address');
$open = $site->get("section=site&record=$academy");
sh(str_contains($open, 'name="start"') && !str_contains($open, 'value="withdraw"'), 'and can be scheduled');
$start = (new DateTimeImmutable('+2 days', new DateTimeZone('Africa/Cairo')))->format('Y-m-d\TH:i');
$shown = $site->send(...$fill($form($open, 'value="site_preview"', 'name="timed"'), ['start' => $start, 'end' => '']));
$site->send(...$form($shown, 'value="site_publish"'));
sh($site->status === 303 && $visit('/ar/learn/')[0] === 404, 'a time, and nothing now: ' . $site->complaints());
$list = $site->get('section=publication');
sh(str_contains($list, 'صفحة في الموقع') && str_contains($list, "record=$academy") && $site->complaints() === '', 'it is with the other schedules: ' . $site->complaints());
sh(str_contains($site->get("section=site&record=$academy"), 'تُنشر في موعد'), 'and said on its page');
$site->send(...$form($site->get('section=publication'), 'value="pub_cancel"'));
sh((string) $db->query("SELECT status FROM publication_jobs WHERE kind = 'site'")->fetchColumn() === 'cancelled', 'and cancelled from there');
$draft = $make('blank', 'nobody');
$site->send(...$form($site->get('section=site&record=pages'), 'value="site_page_delete"', 'value="' . $draft . '"'));
sh($site->status === 303 && !str_contains($site->get('section=site&record=pages'), $draft), 'a draft nobody saw is deleted: ' . $site->complaints());

// ---- M6-04: help, contact and the legal texts
$policy = static fn (): string => $site->get('privacy=1');
$before = $policy();
sh($site->status === 200 && str_contains($before, 'Madar Al-Huda Privacy Policy') && str_contains($before, 'id="privacy-request"') && str_contains($before, 'December 23, 2026'), 'the policy from before M6: ' . $site->complaints());
$site->send(...$fill($form($site->get('section=site&record=help&question=new'), 'value="site_question_save"'), ['title_ar' => 'سؤال <جديد>', 'title_en' => 'New <question>', 'text_ar' => 'جواب', 'text_en' => 'Zebra answer', 'to[url]' => 'javascript:alert(1)']));
sh($site->status === 200 && str_contains($site->last, 'الرابط لا يفتح شاشة') && str_contains($site->last, 'Zebra answer'), 'an unsafe link in an answer is refused, and the form keeps the text');
$site->send(...$fill($form($site->get('section=site&record=help&question=new'), 'value="site_question_save"'), ['title_ar' => 'سؤال <جديد>', 'title_en' => 'New <question>', 'text_ar' => 'جواب', 'text_en' => 'Zebra answer']));
sh($site->status === 303, 'a question is added: ' . $site->complaints());
sh($visit('/en/help/')[0] === 404, 'help is a draft');
$go('help');
[$status, $html] = $visit('/en/help/');
sh($status === 200 && str_contains($html, 'New &lt;question&gt;') && str_contains($html, 'action="/en/help/"'), 'help');
[$status, $html, $headers] = $visit('/en/help/?q=zebra');
sh($status === 200 && str_contains($html, 'Zebra answer') && substr_count($html, '<details') === 1 && str_contains($headers, 'X-Robots-Tag: noindex') && str_contains($headers, "form-action 'self'"), "a search answers with what it found, and is not indexed: $status $headers");
[$status, $html] = $visit('/en/help/?q=' . rawurlencode('"><script>alert(1)</script>'));
sh($status === 200 && !str_contains($html, '<script>alert'), 'what is typed stays text');
foreach (['?q=', '?q=a&x=1', '?x=1', '?q[]=a'] as $q) sh($visit("/en/help/$q")[0] === 308, "no other query is answered: $q");
sh($visit('/en/?q=zebra')[0] === 308 && str_contains($visit('/en/')[2], "form-action 'none'"), 'and only on the help page');
$site->send(...$fill($form($site->get('section=site&record=contact'), 'value="site_contact_save"'), ['way[1][address]' => 'me@office.local', 'way[1][label_ar]' => 'بريد', 'way[1][label_en]' => 'Mail']));
sh($site->status === 200 && str_contains($site->last, 'عنوان داخلي') && str_contains($site->last, 'me@office.local'), 'an internal address is refused: ' . $site->complaints());
$site->send(...$fill($form($site->get('section=site&record=contact'), 'value="site_contact_save"'), ['way[1][address]' => 'hello@madar-contact.com', 'way[1][label_ar]' => 'بريد', 'way[1][label_en]' => 'Mail']));
$go('contact');
sh(str_contains($visit('/ar/contact/')[1], 'href="mailto:hello@madar-contact.com"') && str_contains($visit('/ar/contact/')[1], 'href="/settings/feedback"'), 'contact');
$send = $form($site->get('section=site&record=contact'), 'value="site_contact_save"');
$site->send(...$fill($send, ['way[1][down]' => '1']));
$go('contact');
sh(!str_contains($visit('/en/contact/')[1], 'hello@madar-contact.com') && str_contains($visit('/en/contact/')[1], 'Use instead'), 'a way out of order gives its place to another');

$save = static fn (array $values): string => $site->send(...$fill($form($site->get('section=site&record=legal-privacy'), 'value="site_legal_save"'), $values));
$review = static fn (string ...$more): string => $site->send(...$form($site->get('section=site&record=legal-privacy'), 'value="site_preview"', ...$more));
sh(!str_contains($review(), 'value="site_legal_approve"') && str_contains($site->last, 'مرجع الاعتماد'), 'the policy is not approved without a reference and a day');
$today = (new DateTimeImmutable('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
$later = (new DateTimeImmutable('+9 days', new DateTimeZone('Africa/Cairo')))->format('Y-m-d');
$old = $form($site->get('section=site&record=legal-privacy'), 'value="site_legal_save"');
$save(['effective' => $today, 'reference' => 'REF-PRIVATE', 'text_ar' => "## عنوان\n\nنص VERSION-A", 'text_en' => "## Heading\n\nText VERSION-A"]);
sh($site->status === 303 && !str_contains($policy(), 'VERSION-A'), 'saving is not approving: ' . $site->complaints());
$site->send(...$fill($old, ['text_en' => 'From an old tab']));
sh(str_contains($site->last, 'تغيّرت المسودة') && str_contains($site->last, 'From an old tab'), 'two people editing: the second is told, and loses nothing');
$shown = $review();
sh(str_contains($shown, 'path=%2Fprivacy%2F') && str_contains($shown, 'diff-added') && str_contains($shown, 'name="legal_ok"') && !str_contains($shown, 'value="site_publish"'), 'compared, drawn, and asked for a statement');
$approve = $form($shown, 'value="site_legal_approve"');
$bare = [$approve[0], array_values(array_filter($approve[1], static fn (array $f): bool => $f[0] !== 'legal_ok'))];
$site->send(...$bare);
sh(str_contains($site->last, 'علّم على إقرار') && !str_contains($policy(), 'VERSION-A'), 'without the statement nothing happens');
$asPublish = $bare; foreach ($asPublish[1] as &$f) if ($f[0] === 'action') $f[1] = 'site_publish'; unset($f);
$site->send(...$asPublish);
sh(str_contains($site->last, 'يُعتمد من صفحته') && !str_contains($policy(), 'VERSION-A'), 'nor by ordinary publishing');
$site->send(...$fill($bare, ['legal_ok' => '1']));
$now = $policy();
sh($site->status === 200 && str_contains($now, 'VERSION-A') && !str_contains($now, 'REF-PRIVATE') && str_contains($now, 'Madar Al-Huda Privacy Policy') && str_contains($now, 'id="privacy-request"'), 'in effect at the old address, and what the deployment checks is there: ' . $site->complaints());
$save(['effective' => $later, 'reference' => 'REF-2', 'text_en' => "## Heading\n\nText VERSION-B"]);
$site->send(...$fill($form($review(), 'value="site_legal_approve"'), ['legal_ok' => '1']));
$now = $policy();
sh(str_contains($now, 'VERSION-A') && str_contains($now, 'VERSION-B') && strpos($now, 'class="next"') !== false, 'a later version is announced');
sh(str_contains($site->get('section=site&record=legal-privacy'), 'REF-2') && str_contains($site->last, 'معتمدة وتنتظر يومها'), 'the record says who, when and why');
$site->send(...$fill($form($review('value="withdraw"'), 'value="site_legal_approve"'), ['legal_ok' => '1']));
sh(str_contains($policy(), 'VERSION-A') && !str_contains($policy(), 'VERSION-B'), 'the last one is taken back');
// The file is lost: the built policy is there all the same.
$kept = [];
foreach (['live.json', 'previous.json'] as $n) { $f = "{$site->tmp}/.madar-admin/site/$n"; $kept[$f] = (string) file_get_contents($f); file_put_contents($f, 'damaged'); }
sh(str_contains($policy(), 'December 23, 2026') && $site->status === 200, 'with a damaged file the page still answers');
foreach ($kept as $f => $body) file_put_contents($f, $body);
sh((int) $db->query("SELECT COUNT(*) FROM audit WHERE action = 'site_legal_approve'")->fetchColumn() >= 3, 'approvals are in the log');
sh($visit('/ar/terms/')[0] === 404 && !str_contains($visit('/ar/')[1], '/terms/'), 'no terms before the owner approves them');

// ---- M6-05: what search engines get
$screen = $site->get('section=site&record=search');
sh($site->status === 200 && $site->complaints() === '' && str_contains($screen, 'خريطة الموقع الآن') && str_contains($screen, 'robots.txt'), 'the screen: ' . $site->complaints());
$draftPage = $make('about', 'secret-plan');
sh(!str_contains($visit('/sitemap-site.pages.xml')[1], 'secret-plan') && $visit('/ar/secret-plan/')[0] === 404, 'a draft is in no map and at no address');
$before = $visit('/sitemap-site.pages.xml')[1];
sh(str_contains($before, '/ar/help/'), 'help is listed');
$site->send(...$fill($form($site->get('section=site&record=search&page=help'), 'value="site_search_page"'), ['hide' => '1', 'reason' => 'PRIVATE-REASON', 'title_ar' => 'أسئلة وأجوبة', 'title_en' => 'Questions and answers']));
sh($site->status === 303 && $visit('/sitemap-site.pages.xml')[1] === $before, 'saved, and nothing changed for visitors: ' . $site->complaints());
$shown = $go('search');
sh(str_contains($shown, 'تخرج من خريطة الموقع (2)'), 'the preview says what leaves the map');
[$status, $html, $headers] = $visit('/en/help/');
sh($status === 200 && str_contains($headers, 'X-Robots-Tag: noindex') && str_contains($html, 'content="noindex,follow"') && str_contains($html, '<title>Questions and answers') && !str_contains($visit('/sitemap-site.pages.xml')[1], '/help/') && !str_contains($html, 'PRIVATE-REASON'), 'kept out: open, not indexed, in no map');
$page = $site->get('section=site&record=search&page=help');
sh(str_contains($page, 'مصدرها') && str_contains($page, 'Question · name') && $site->complaints() === '', 'its facts and their sources: ' . $site->complaints());
$form2 = $form($page, 'value="site_search_page"');
$form2[1] = array_values(array_filter($form2[1], static fn (array $f): bool => $f[0] !== 'hide'));
$site->send(...$form2); $go('search');
sh($visit('/sitemap-site.pages.xml')[1] === $before && !str_contains($visit('/en/help/')[2], 'X-Robots-Tag'), 'let in again');
// Articles, through the owner's confirmation, on the website's own entry point.
$body = json_decode((string) $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn(), true);
$pair = static fn (string $x): array => ['ar' => "$x عربي", 'en' => "$x English"];
$body['library']['articles'] = array_map(static fn (string $id): array => ['id' => $id, 'categoryId' => $body['library']['articleCategories'][0]['id'], 'title' => $pair("Title $id"), 'description' => $pair('About'), 'body' => $pair("Words $id"), 'references' => $pair('Reference'), 'source' => ''], ['first', 'second']);
$store = static function (array $b) use ($db): void { $db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]); };
$store($body);
sh($visit('/ar/articles/first/')[0] === 404 && str_contains($site->get('article=first&lang=ar'), 'content="noindex"'), 'an article nobody confirmed: no page, and the older share page is not indexed');
$send = $form($site->get('section=site&record=search'), 'value="site_search_articles"');
$send[1] = array_values(array_filter($send[1], static fn (array $f): bool => $f[0] !== 'rights_ok' && !($f[0] === 'article[]' && $f[1] === 'second')));
$site->send(...$fill($send, ['on' => '1', 'reference' => 'PRIVATE-RIGHTS']));
sh(str_contains($site->last, 'علّم على إقرار حق النشر'), 'the rights are stated, not assumed');
$site->send(...$fill($send, ['on' => '1', 'reference' => 'PRIVATE-RIGHTS', 'rights_ok' => '1']));
sh($site->status === 303 && $visit('/ar/articles/first/')[0] === 404, 'saved: still nothing: ' . $site->complaints());
sh(str_contains($go('search'), '/ar/articles/first/'), 'the preview names the new addresses');
[$status, $html] = $visit('/ar/articles/first/');
sh($status === 200 && str_contains($html, 'Words first عربي') && !str_contains($html, 'PRIVATE-RIGHTS') && $visit('/ar/articles/second/')[0] === 404, 'its page');
sh(str_contains($visit('/sitemap.xml')[1], 'sitemap-articles.pages.xml') && str_contains($visit('/sitemap-articles.pages.xml')[1], '/en/articles/first/') && !str_contains($visit('/sitemap-articles.pages.xml')[1], 'second'), 'and its map');
sh(str_contains($site->get('article=first&lang=ar'), '<link rel="canonical" href="https://quran.abdulrahmanalsaeed.com/ar/articles/first/">') && str_contains($site->get('article=second&lang=ar'), 'content="noindex"'), 'one address for each article');
$body['library']['articles'][0]['body']['ar'] = 'Other words'; $store($body);
sh($visit('/ar/articles/first/')[0] === 404 && $visit('/en/articles/first/')[0] === 200, 'changed words leave at once');
$body['library']['articles'] = []; $store($body);
sh($visit('/en/articles/first/')[0] === 404 && $visit('/sitemap-articles.pages.xml')[0] === 404 && $visit('/sitemap.xml')[0] === 200 && $visit('/ar/')[0] === 200, 'and so does an article taken from the app; the rest of the site stands');
$site->send(...$fill($form($site->get('section=site&record=search'), 'value="site_search_save"'), ['gptbot' => '1']));
$go('search');
sh(!str_contains($visit('/robots.txt')[1], 'GPTBot') && str_contains($visit('/robots.txt')[1], 'Google-Extended'), 'robots.txt says what the owner chose');
foreach (['/', '/ar/', '/sitemap.xml', '/robots.txt', '/ar/help/', '/sitemap-site.pages.xml'] as $p) sh(!preg_match('/PRIVATE-|secret-plan/', implode('', array_slice($visit($p), 1))), "nothing private at $p");

// ---- Off again
$site->send(...$form($site->send(...$form($site->get('section=site'), 'value="site_switch_preview"')), 'value="site_switch"'));
sh($visit('/en/')[0] === 404 && $visit('/')[0] === 404 && $live() !== null, 'off, and nothing published was lost');
sh((int) $db->query("SELECT COUNT(*) FROM audit WHERE action = 'site_publish'")->fetchColumn() >= 4, 'publications are in the log');
sh($site->complaints() === '', 'no complaints from the server: ' . $site->complaints());
echo "the website over HTTP: edit, preview, publish, visit, restore, prepare again, identity and switch passed\n";
