<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';
require_once __DIR__ . '/../admin/m4-preview.php';
require_once __DIR__ . '/../admin/m4-screen.php';

/*
 * M4-13 over real HTTP: the private screen preview. A visual change (a series cover) is refused until the owner has opened it in the
 * four required looks, each measured, compared with what the server sent and accepted; the proof is bound to the change, the owner,
 * the build and a short time. The build here is a stand-in made of a few files: it proves the protocol, not the pictures.
 */
function ps(bool $ok, string $what): void { static $n = 0; if (!$ok) { fwrite(STDERR, "FAILED: $what\n"); exit(1); } $n++; if ($what === 'done') echo "M4 private screen preview: {$n} checks passed\n"; }

$site = new M4Site('screen');
$cover = 'https://covers.example.org/one.webp';
$db = $site->db();
$body = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$body['appearance']['sections'][] = ['id' => 's-aaaa1111', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'سلسلة اصطناعية', 'en' => 'Synthetic series'], 'items' => []];
$setLive = static fn (array $b) => $db->prepare('UPDATE library SET draft = ?, published = ?, revision = revision + 1')->execute([json_encode($b), json_encode($b)]);
$setDraft = static fn (array $b) => $db->prepare('UPDATE library SET draft = ?, revision = revision + 1')->execute([json_encode($b)]);
$setLive($body);
$live = static fn (): string => (string) $db->query('SELECT published FROM library')->fetchColumn();
$withCover = static function (string $url) use ($body): array { $b = $body; $b['appearance']['sections'][count($b['appearance']['sections']) - 1]['cover'] = $url; return $b; };
$setDraft($withCover($cover));

$install = static function (string $label, int $at, string $kind = 'next', bool $probe = true) use ($site): string {
    $files = ['index.html' => '<!DOCTYPE html><html><head><base href="/"><link rel="manifest" href="manifest.json"></head><body><img src="splash-logo.png"><script>var a = 1;</script><script src="flutter_bootstrap.js" async></script></body></html>',
        'flutter_bootstrap.js' => "var _flutter = {loader: {load: function () {}}};\n_flutter.loader.load({x: 1});", 'main.dart.js' => "// {$label}", 'assets/a.json' => '{}'];
    $manifest = ['schema' => 1, 'kind' => $kind, 'label' => $label, 'source' => str_repeat('a', 64), 'createdAt' => $at, 'probe' => $probe, 'files' => []];
    foreach ($files as $name => $text) $manifest['files'][$name] = ['sha256' => hash('sha256', $text), 'bytes' => strlen($text)];
    $id = m4ScreenBuildId($manifest);
    foreach ($files as $name => $text) {
        $path = "{$site->tmp}/.madar-admin/screen-app/{$id}/app/{$name}";
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        file_put_contents($path, $text);
    }
    file_put_contents("{$site->tmp}/.madar-admin/screen-app/{$id}/build.json", json_encode($manifest));
    return $id;
};
/** The publication preview of the library page: [html, its confirmation form or null]. */
$ask = static function () use ($site): array {
    $page = $site->get('section=library_catalog');
    $form = M4Site::form($page, 'value="lib_publish_preview"');
    $shown = $site->send('section=library_catalog', $form[1]);
    return [$shown, M4Site::form($shown, 'name="m4_token"', 'value="publish"')];
};
$panel = '/screen/';
/** Posts the form of [$html] that holds [$needles]; returns where it leads. */
$press = static function (string $html, string ...$needles) use ($site): string {
    $form = M4Site::form($html, ...$needles) ?? throw new RuntimeException('no such button: ' . implode(', ', $needles));
    $site->send($form[0], $form[1]);
    return str_replace('/admin/index.php', '', $site->target());
};
$config = static function (string $view) use ($site): array {
    $page = $site->get("/screen/view/{$view}/library");
    preg_match('#<script type="application/json" id="madar-screen">(.*?)</script>#s', $page, $m);
    return json_decode($m[1] ?? 'null', true) ?? [];
};
$report = static function (array $c, array $change = []) use ($site): array {
    $sent = $site->get(str_replace('/admin/index.php', '', $c['feed']) . '?feed=library');
    $look = $c['preferences'];
    return $change + ['width' => 0, 'height' => 0, 'scale' => $c['scale'], 'language' => $look['settings.language'], 'direction' => $look['settings.language'] === 'ar' ? 'rtl' : 'ltr', 'theme' => $look['settings.theme'],
        'images' => [], 'broken' => [], 'overflow' => [], 'routes' => ['/library'], 'received' => [hash('sha256', $sent)]];
};
$tell = static function (array $c, array $r, ?string $key = null) use ($site): int {
    $site->request(str_replace('/admin/index.php', '', $c['report']), json_encode($r), ['Content-Type: application/json', 'X-Madar-Screen: ' . ($key ?? $c['key'])]);
    return $site->status;
};
$viewOf = static function (string $to): string { preg_match('/v=([a-f0-9]{32})/', $to, $m); return $m[1] ?? ''; };

// 1. Blocked, and the page says what to do -----------------------------------------------------------------------------------------
[$shown, $confirm] = $ask();
ps($confirm === null && str_contains($shown, 'معاينة كما يراها المستخدم') && str_contains($shown, 'تغيير بصري ينتظر إثبات'), 'a new cover gets no confirmation; the page offers the screen preview');
$before = $live();
$to = $press($shown, 'value="m4_screen_open"', '{"kind":"library"}');
ps($site->status === 303 && $to === '/screen/', "the button opens the panel ({$to})");
$page = $site->get($panel);
ps($site->status === 200 && str_contains($page, 'لم تُجهَّز نسخة التطبيق') && !str_contains($page, 'm4_screen_confirm'), 'without an installed build nothing can be shown or proven, and the panel says so');
ps($live() === $before, 'opening a preview wrote nothing to the live payload');

// 2. The private copies -------------------------------------------------------------------------------------------------------------
$copies = glob("{$site->tmp}/.madar-admin/screen/*/*.sqlite");
ps(count($copies) === 2, 'two private copies exist');
foreach ($copies as $file) {
    $copy = new PDO("sqlite:{$file}");
    foreach (['users', 'admin', 'audit', 'm4_preview_confirmations', 'm4_screen_sessions'] as $table) {
        if ($copy->query("SELECT 1 FROM sqlite_master WHERE name = '{$table}'")->fetchColumn()) ps((int) $copy->query("SELECT count(*) FROM {$table}")->fetchColumn() === 0, "a copy keeps no {$table}");
    }
    $has = str_contains((string) $copy->query('SELECT published FROM library')->fetchColumn(), 'covers.example.org');
    ps($has === str_ends_with($file, 'after.sqlite'), 'the change is applied to one copy only');
    ps(!str_contains((string) file_get_contents($file), '$2y$'), 'no password hash is left in the file');
    $copy = null;
}

// 3. Views: the four looks ----------------------------------------------------------------------------------------------------------
$build = $install('one', 1_800_000_000);
$page = $site->get($panel);
ps(substr_count($page, 'data-scenario="') === 4 && str_contains($page, 'غلاف السلسلة s-aaaa1111') && str_contains($page, 'value="m4_screen_cover"'), 'the four looks wait, and the new cover is named with its site');
$to = $press($page, 'value="m4_screen_cover"');
$page = $site->get($panel);
ps(!str_contains($page, 'value="m4_screen_cover"'), 'the owner allowed the picture of this change');
$to = $press($page, 'value="m4_screen_view"', 'value="ar-light"');
$first = $viewOf($to);
$page = $site->get($to);
ps(str_contains($page, "view/{$first}/library") && str_contains($page, 'width="360" height="720"') && str_contains($page, 'sandbox="allow-scripts allow-same-origin"'), 'the look opens at its size in a sandboxed frame');
$c = $config($first);
ps($c['covers'] === [$cover] && $c['preferences']['settings.language'] === 'ar' && $c['preferences']['app.firstRunDone.v1'] === true && $c['learner'] === ['lessons' => [], 'quizzes' => [], 'exams' => []], 'the app gets the settings of the look and a new user');
$csp = implode("\n", $site->headers);
ps(str_contains($csp, "frame-ancestors 'self'") && str_contains($csp, 'connect-src \'self\' https://covers.example.org') && !str_contains($csp, "'unsafe-eval'") && str_contains($csp, 'no-store'), 'the frame may reach only this server and the allowed picture, and is not cached');
ps(str_contains($site->last, "/screen/build/{$build}/") && !str_contains($site->last, 'load({x: 1})') && !str_contains($site->last, 'manifest.json'), 'the app starts from the installed files');
$feedPath = str_replace('/admin/index.php', '', $c['feed']);
$after = $site->get("{$feedPath}?feed=library");
ps($site->status === 200 && str_contains($after, 'covers.example.org') && !preg_match('/^(ETag|Access-Control-Allow-Origin):/mi', implode("\n", $site->headers)) && str_contains(implode("\n", $site->headers), 'no-store'), 'the frame reads the draft from the private feed, uncached and closed to other sites');
ps(!str_contains($site->get('feed=library'), 'covers.example.org') && !str_contains($site->get('feed=library-manifest'), 'covers.example.org'), 'the public feed does not know the draft');
foreach (['content-news', 'pilot-review', 'reports', 'nothing', 'm3-preview'] as $feed) { $site->get("{$feedPath}?feed={$feed}"); ps($site->status === 404, "the preview does not serve {$feed}"); }

// 4. A report is only a claim ---------------------------------------------------------------------------------------------------------
$good = ['width' => 360, 'height' => 720, 'images' => [$cover]];
ps($tell($c, $report($c, $good), str_repeat('0', 48)) === 403, 'a report without the key of the view is refused');
$site->get(str_replace('/admin/index.php', '', $c['report']));
ps($site->status === 403, 'a report cannot be sent by a link');
$state = static fn (string $view): array => json_decode($site->get("/screen/state/{$view}"), true);
ps($state($first)['report'] === null && $state($first)['problems'] !== [], 'nothing reported: nothing seen');
$has = static fn (string $view, string $part): bool => array_filter($state($view)['problems'], static fn (string $p): bool => str_contains($p, $part)) !== [];
ps($tell($c, ['width' => 900] + $report($c, $good)) === 200 && $has($first, 'مقاس'), 'another size is not the required look');
$tell($c, ['language' => 'en', 'direction' => 'ltr', 'theme' => 'dark', 'scale' => 1.5] + $report($c, $good));
ps($has($first, 'لغة') && $has($first, 'ثيم') && $has($first, 'حجم الخط'), 'nor another language, theme or text size');
$csrf = M4Site::csrf($site->get('section=home'));
$press2 = static function (string $action, array $fields) use ($site, $csrf): string {
    $site->send('section=home', [['csrf', $csrf], ['action', $action], ...$fields]);
    return str_replace('/admin/index.php', '', $site->target());
};
$press2('m4_screen_confirm', [['scenario', 'ar-light']]);
ps(str_contains($site->get($panel), 'لا يمكن اعتماد هذه الشاشة بعد') && (int) $db->query('SELECT count(*) FROM m4_screen_views WHERE accepted_at IS NOT NULL')->fetchColumn() === 0, 'a posted "accepted" is refused while the measurements disagree');
$tell($c, ['received' => [str_repeat('b', 64)]] + $report($c, $good));
ps($has($first, 'لا يطابق ما أرسله الخادم'), 'a report about bytes this server never sent to the view is not believed');
// That view is spoiled for good (reports only add up); a fresh one starts clean.
$press2('m4_screen_close', []);
ps($site->target() === './?section=home' && glob("{$site->tmp}/.madar-admin/screen/*/*") === [], 'closing deletes the copies');
$site->get("/screen/view/{$first}/library"); ps($site->status === 410, 'and the old frame is gone');
$site->get("{$feedPath}?feed=library"); ps($site->status === 410, 'and so is its feed');
ps($press2('m4_screen_view', [['scenario', 'ar-light']]) === '/screen/' && str_contains($site->get($panel), 'انتهت جلسة المعاينة'), 'a step without a session is refused');

// 5. The whole way ------------------------------------------------------------------------------------------------------------------
/** Opens a session on the library draft and proves [$only] looks. */
$prove = static function (array $only, bool $open = true) use ($site, $press2, $panel, $viewOf, $config, $report, $tell, $cover): void {
    if ($open) $press2('m4_screen_open', [['change', '{"kind":"library"}']]);
    foreach ($only as $name) {
        $look = M4_SCREEN_SCENARIOS[$name];
        $c = $config($viewOf($press2('m4_screen_view', [['scenario', $name], ['start', '/library']])));
        $tell($c, $report($c, ['width' => $look['width'], 'height' => $look['height'], 'images' => [$cover]]));
        $press2('m4_screen_confirm', [['scenario', $name]]);
    }
};
$looks = array_keys(M4_SCREEN_SCENARIOS);
$prove(array_slice($looks, 0, 3));
ps($ask()[1] === null, 'three looks out of four are not a proof');
$press2('m4_screen_view', [['scenario', 'ar-light']]);
ps(substr_count($site->get($panel), 'اعتمدتَها') === 3, 'a frame closed before it drew anything takes nothing back');
$c = $config($viewOf($press2('m4_screen_view', [['scenario', 'en-dark']])));
$tell($c, $report($c, ['width' => 360, 'height' => 720, 'images' => []]));
$press2('m4_screen_confirm', [['scenario', 'en-dark']]);
ps(str_contains($site->get($panel), 'صورة جديدة لم تظهر') && $ask()[1] === null, 'a look in which the new picture was not drawn is not accepted');
$tell($c, $report($c, ['width' => 360, 'height' => 720, 'images' => [$cover], 'overflow' => ['RenderFlex: Library title']]));
$press2('m4_screen_confirm', [['scenario', 'en-dark']]);
ps(str_contains($site->get($panel), 'مقصوص: RenderFlex') && $ask()[1] === null, 'nor one with something cut off');
$prove($looks);
ps(str_contains($site->get($panel), 'اكتملت الشاشات الأربع') && $live() === $before, 'the fourth acceptance completes the proof and publishes nothing');
[$shown, $confirm] = $ask();
ps($confirm !== null && !str_contains($shown, 'ينتظر إثبات'), 'now the publication preview has its confirmation');

// 6. The proof belongs to this change, this owner, this build and a short time ------------------------------------------------------
$proof = $db->query('SELECT * FROM m4_screen_proofs')->fetchAll();
ps(count($proof) === 1 && $proof[0]['actor'] === 'user:1' && $proof[0]['build'] === $build, 'one proof, for this owner and build');
ps(m4ScreenProofMoved($db, 'user:2', $proof[0]['domain'], $proof[0]['subject'], str_repeat('0', 64)) === false, 'another person has no proof');
$other = $install('two', 1_800_000_100);
ps($ask()[1] === null, 'a newer build of the app ends the proof');
$site->send($confirm[0], $confirm[1]);
ps($live() === $before, 'even for a confirmation already given');
foreach (['app/main.dart.js', 'app/index.html', 'app/flutter_bootstrap.js', 'app/assets/a.json', 'build.json'] as $file) unlink("{$site->tmp}/.madar-admin/screen-app/{$other}/{$file}");
ps($ask()[1] !== null, 'with that build gone the proof counts again');
$db->exec('UPDATE m4_screen_proofs SET expires_at = ' . (time() - 1));
ps($ask()[1] === null, 'an expired proof does not count');
$db->exec('UPDATE m4_screen_proofs SET expires_at = ' . (time() + 900));
[, $confirm] = $ask();
$setDraft($withCover('https://covers.example.org/two.webp'));
$site->send($confirm[0], $confirm[1]);
ps($live() === $before, 'a confirmation does not publish a draft that changed after the screens were seen');
[$shown, $none] = $ask();
ps($none === null && str_contains($shown, 'تغيّر شيء بعد أن راجعت'), 'and the page says that something changed since');
$setDraft($withCover($cover));
// A look measured on a build that is replaced in the middle of the session: seen again on the build in use, it holds nothing back.
$late = $install('three', 1_800_000_200);
$prove(['ar-light']);
foreach (['app/main.dart.js', 'app/index.html', 'app/flutter_bootstrap.js', 'app/assets/a.json', 'build.json'] as $file) unlink("{$site->tmp}/.madar-admin/screen-app/{$late}/{$file}");
ps(!str_contains($site->get($panel), 'اعتمدتَها'), 'a look accepted on a replaced build is asked for again');
$prove($looks, false);
ps(str_contains($site->get($panel), 'اكتملت الشاشات الأربع'), 'and does not stop the looks at the build in use');
[, $confirm] = $ask();
$site->send($confirm[0], $confirm[1]);
ps($live() !== $before && str_contains($live(), $cover), 'the seen change publishes with its confirmation');
$setLive($body); $setDraft($withCover($cover));
$site->send($confirm[0], $confirm[1]);
ps(!str_contains($live(), $cover), 'and the confirmation does not work twice');

// 7. Who may look, and whose files --------------------------------------------------------------------------------------------------
$press2('m4_screen_open', [['change', '{"kind":"library"}']]);
$to = $press2('m4_screen_view', [['moment', 'both'], ['build', $build], ['language', 'en'], ['theme', 'dark'], ['width', '320'], ['height', '640'], ['scale', '130'], ['learner', 'done'], ['region', 'EG'], ['date', '2027-02-08'], ['platform', 'ios'], ['start', '/library/articles']]);
$page = $site->get($to);
ps(substr_count($page, '<iframe') === 2 && str_contains($page, 'قبل') && str_contains($page, 'بعد'), 'before and after open side by side with any settings');
preg_match_all('#/screen/view/([a-f0-9]{32})/library/articles#', $page, $m);
[$one, $two] = $m[1];
$c = $config($one);
ps($c['platform'] === 'ios' && $c['scale'] === 1.3 && $c['date'] === '2027-02-08' && json_decode($c['preferences']['worship.city'], true)['cc'] === 'EG' && isset($c['preferences']['tasbih.v1']), 'the app gets the chosen platform, size, date, place and an older user');
ps(!str_contains($site->get("/screen/feed/{$one}?feed=library"), 'covers.example.org') && str_contains($site->get("/screen/feed/{$two}?feed=library"), 'covers.example.org'), '"before" shows the live content, "after" the draft');
$site->get("/screen/build/{$build}/assets/a.json"); ps($site->status === 200 && $site->last === '{}', 'a file of the build is served');
foreach (["{$build}/../build.json", "{$build}/none.js", str_repeat('0', 32) . '/main.dart.js'] as $path) { $site->get("/screen/build/{$path}"); ps(in_array($site->status, [404, 400], true), "{$path} is not served"); }
file_put_contents("{$site->tmp}/.madar-admin/screen-app/{$build}/app/main.dart.js", '// altered');
$site->get("/screen/build/{$build}/main.dart.js"); ps($site->status === 409, 'an altered file stops the preview');
$cookies = $site->signedIn();
foreach (['/screen/', "/screen/view/{$one}/library", "/screen/feed/{$two}?feed=library", "/screen/state/{$one}", "/screen/build/{$build}/assets/a.json"] as $path) {
    $site->get($path);
    ps($site->status === 403 && !str_contains($site->last, 'covers.example.org'), "without signing in {$path} is closed");
}
$site->signedIn($cookies);
$db->exec("UPDATE users SET role = 'editor' WHERE id = 1");
$site->get('/screen/'); ps($site->status === 403, 'only the owner may look');
$db->exec("UPDATE users SET role = 'owner' WHERE id = 1");
$db->exec('UPDATE m4_screen_sessions SET expires_at = ' . (time() - 1));
$site->get("/screen/feed/{$two}?feed=library"); ps($site->status === 410, 'an expired session answers nothing');

// 8. Changes the preview cannot show say why ------------------------------------------------------------------------------------------
$press2('m4_screen_open', [['change', '{"kind":"news"}']]);
ps($site->status !== 303 || $site->target() !== '/admin/index.php/screen/', 'an unknown change opens nothing');
$press2('m4_screen_open', [['change', '{"kind":"gated","section":"tafsir","post":{"action":"tafsir_publish"}}']]);
ps(str_contains($site->last, 'يكتب ملفات') || str_contains($site->get('section=home'), 'يكتب ملفات'), 'an action that writes files is not rehearsed, with the reason');
$setDraft($body);
$press2('m4_screen_open', [['change', '{"kind":"library"}']]);
ps(str_contains($site->get($panel), 'لا يمكن عرض «بعد»'), 'nothing to publish: the panel shows the live app and says so');
$db = $copy = null;
ps($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
ps(true, 'done');
