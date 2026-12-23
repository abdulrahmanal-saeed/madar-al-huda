<?php
declare(strict_types=1);

/* M5-06: the arrangement of screens and tabs. Synthetic SQLite, temporary RSA keys and pictures only. The first cases are the ones screen_layout_test.dart reads. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-screens-' . bin2hex(random_bytes(5));
mkdir("$root/uploads/m3", 0700, true);
define('ROOT', $root);
register_shutdown_function(static function () use ($root): void {
    foreach ([...(glob("$root/uploads/m3/*") ?: []), ...(glob("$root/*.pem") ?: [])] as $f) @unlink($f);
    foreach (["$root/uploads/m3", "$root/uploads", $root] as $d) @rmdir($d);
});
require __DIR__ . '/hadith_support.php';
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'publication-jobs', 'campaign-release', 'journeys', 'journeys-public'] as $file) if (is_file(__DIR__ . "/../admin/$file.php")) require_once __DIR__ . "/../admin/$file.php";
error_reporting(E_ALL & ~E_WARNING);   // storage.php names ROOT again; the temporary one above stays
require_once __DIR__ . '/../admin/media-index.php';
error_reporting(E_ALL);
st(ROOT === $root, 'the temporary folder');
function st(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function refused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { st(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    st(false, "$m (was accepted)");
}

// ---- The rules, shared with the app
$cases = json_decode((string) file_get_contents(__DIR__ . '/../../apps/mobile/test/core/config/screen_layout_cases.json'), true, 64, JSON_THROW_ON_ERROR);
$accepts = static function (callable $read): bool { try { $read(); return true; } catch (InvalidArgumentException) { return false; } };
foreach ($cases['layouts'] as $c) st($accepts(static fn () => screenValidate($c['screen'], $c['blocks'], null)) === $c['ok'], "layout: {$c['name']}");
foreach ($cases['navigation'] as $c) st($accepts(static fn () => screenNavigation($c['navigation'])) === $c['ok'], "navigation: {$c['name']}");
foreach ($cases['open'] as $c) { [$day, $time] = explode(' ', $c['at']); st(screenOpen(screenWhen($c['when']), $day, $time) === $c['open'], 'condition ' . encode($c['when']) . ' at ' . $c['at']); }
st(count($cases['layouts']) > 50 && count($cases['open']) > 10, 'the case file is whole');
preg_match_all("/^  '([a-z_]+)': \(/m", (string) file_get_contents(__DIR__ . '/../../apps/mobile/lib/core/config/m3_icons.dart'), $m);
st($m[1] === SCREEN_ICONS, 'the same symbols on both sides');
st(array_diff(m3AllowedIcons(), SCREEN_ICONS) === [], 'every older symbol stays');

putenv('MADAR_M1=1'); putenv('MADAR_M2=1'); putenv('MADAR_M3=1');
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 7, NULL)')->execute([encode(['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1], 'appearance' => ['activeThemeId' => null, 'themes' => []]])]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
$config = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) if ($c !== '' && is_file($c)) { $config = ['config' => $c]; break; }
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($config ?? []));
openssl_pkey_export($key, $pem, null, $config);
file_put_contents("$root/k.pem", $pem);
putenv("MADAR_M3_SIGNING_KEY=$root/k.pem");
m3Prepare($db);
m2ThemeEnsureDefaults($db, 'system');
m3RegisterKey($db, $owner, 'screens-key', (string) openssl_pkey_get_details($key)['key']);
screenTables($db);
$picture = static function (int $w, int $h, int $shade = 90) use ($root): array {
    // Drawn by hand: a server or a test machine without the image library must give the same answers.
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat(chr($shade), $w), $h))) . $chunk('IEND', '');
    $sha = hash('sha256', $png);
    file_put_contents("$root/uploads/m3/m-" . substr($sha, 0, 32) . '.png', $png);
    return ['kind' => 'https', 'url' => 'https://quran.abdulrahmanalsaeed.com/uploads/m3/m-' . substr($sha, 0, 32) . '.png', 'sha256' => $sha];
};
$T = 'play/android';
$rev = static fn (): int => m3Draft($db)['revision'];
$now = static fn (string $place): ?array => screenDraft(m3Draft($db)['body'], $place);
$set = static function (string $place, callable $work) use ($db, $owner, $rev): void { screenEdit($db, $owner, $rev(), $place, $work); };
$feed = static fn (int $build, int $schema): ?array => ($r = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => $build, 'schema' => $schema, 'capabilities' => m3RequiredCapabilities($schema)]))['status'] === 200 ? json_decode($r['body'], true) : null;
$live = static fn (): array => campaignLive($db, $T)['payload'] ?? [];
$look = static fn (string $id): array => m3PreviewResponse($db, campaignPreviewToken($db, $owner, $id, $T), $owner);
$go = static function (string $id, string $mode = 'publish') use ($db, $owner, $look, $T): array {
    if ($mode === 'publish') st($look($id)['status'] === 200, 'the private preview opens');
    $p = campaignPreview($db, $owner, $id, $T, $mode);
    st($p['confirmation'] !== null, 'offered: ' . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return campaignConfirm($db, $owner, $id, $T, $mode, $p['confirmation']['token']);
};
$link = static fn (string $id, string $to = '/quran'): array => screenBlock('link', ['id' => $id, 'title' => ['ar' => 'زر ' . $id, 'en' => 'Button ' . $id], 'target' => $to]);

// ---- The draft
st(m3Draft($db)['body']['layouts'] === screensNone() && $now('navigation') === null, 'a new draft is the original arrangement');
$db->exec("UPDATE m3_drafts SET body = json_remove(body, '$.layouts', '$.navigation')");
st(m3ValidateDraft(m3Draft($db)['body'], $db)['layouts'] === screensNone(), 'a draft from before this still opens');
st(m3DraftSchema(m3Draft($db)['body']) === 1, 'nothing new in it: one release for every build');
$set('home', static fn (?array $was, array $body): array => screenTemplate('ordinary', $body));
st(array_slice(array_column($now('home'), 'type'), 0, 2) === ['header', 'campaign'] && m3DraftSchema(m3Draft($db)['body']) === 2, 'it starts from what the app shows, with the place of campaign banners');
st(array_values(array_diff(array_column($now('home'), 'type'), ['campaign'])) === array_column(m3Draft($db)['body']['home']['sections'], 'component'), 'the same sections in the same order');
$stale = $rev() - 1;
refused(fn () => screenEdit($db, $owner, $stale, 'home', static fn (): ?array => null), 'تغيّرت المسودة', 'an old page cannot overwrite');
refused(fn () => screenEdit($db, $editor, $rev(), 'home', static fn (): ?array => null), 'Not allowed', 'an editor cannot');
refused(fn () => screenEdit($db, $owner, $rev(), 'settings', static fn (): ?array => null), 'شاشة غير معروفة', 'an unknown screen');
$known = m3Draft($db)['body']; unset($known['layouts'], $known['navigation'], $known['campaigns']);
m3SaveDraft($db, $owner, $known, $rev(), 'json from an older page');
st($now('home') !== null, 'a page that does not know layouts does not drop them');

// ---- Moving, copying, hiding, undo
$set('home', static fn (): array => [screenBlock('header', ['id' => 'header']), $link('a'), $link('b'), screenBlock('row', ['id' => 'row', 'items' => [$link('c'), screenBlock('grid', ['id' => 'grid', 'items' => [$link('d')]])]])]);
$ids = static fn (?array $blocks): string => implode(' ', array_column(screenEach($blocks), 'id'));
$was = $now('home');
st($ids(screenMove($was, 'b', '', 1)) === 'header b a row c grid d', 'up');
st($ids(screenMove($was, 'a', '', 2)) === 'header b a row c grid d', 'down');
st($ids(screenMove($was, 'a', 'grid', 0)) === 'header b row c grid a d', 'into a grid inside a row');
st($ids(screenMove($was, 'd', '', 99)) === 'header a b row c grid d', 'out again, to the end');
refused(fn () => screenMove($was, 'row', 'grid', 0), 'غير موجود', 'a section cannot go inside itself');
refused(fn () => screenMove($was, 'header', 'row', 0), 'لا يوضع داخل', 'the greeting cannot go inside a row');
refused(fn () => screenMove($was, 'nobody', '', 0), 'غير موجود', 'one that is gone');
$copied = screenChange($was, 'row', static fn (array $b): array => [$b, screenAgain($b)]);
st(count(array_unique(array_column(screenEach($copied), 'id'))) === count(screenEach($copied)) && count(screenEach($copied)) === 11, 'a copy has its own ids, inside too');
st(screenValidate('home', $copied, $db) === $copied, 'and it is valid');
refused(fn () => $set('home', static fn (array $b): array => screenChange($b, 'header', static fn (): array => [])), 'قسم الترحيب', 'the greeting cannot be taken away');
st($now('home') === $was, 'a refused change leaves the draft');
$left = screenUndoLeft($db, 'home');
$set('home', static fn (array $b): array => $b);
st(screenUndoLeft($db, 'home') === $left, 'nothing changed: no step');
$set('home', static fn (array $b): array => screenChange($b, 'a', static fn (): array => []));
$set('home', static fn (array $b): array => screenChange($b, 'b', static fn (): array => []));
screenUndo($db, $owner, $rev(), 'home');
st($ids($now('home')) === 'header b row c grid d', 'undo is one step');
screenUndo($db, $owner, $rev(), 'home');
st($now('home') === $was, 'and one more');
for ($i = 0; $i < SCREEN_UNDO_STEPS + 5; $i++) $set('worship', static fn (): array => [screenBlock('main', ['id' => 'main']), $link("w$i")]);
st(screenUndoLeft($db, 'worship') === SCREEN_UNDO_STEPS && screenUndoLeft($db, 'home') > 0, 'steps are bounded, each screen its own');
for ($i = 0; $i < SCREEN_UNDO_STEPS; $i++) screenUndo($db, $owner, $rev(), 'worship');
refused(fn () => screenUndo($db, $owner, $rev(), 'worship'), 'لا توجد خطوة', 'no more steps');
$set('worship', static fn (): ?array => null);

// ---- Templates
foreach (['ordinary', 'ramadan', 'simple'] as $name) st(screenValidate('home', $t = screenTemplate($name, m3Draft($db)['body'], ['ramadan-30-journey'], ['A1-L01', 'A1-L02', 'A1-L03', 'A1-L04']), $db) === $t, "template $name is valid");
$r = array_column(screenTemplate('ramadan', m3Draft($db)['body'], ['ramadan-30-journey'], ['A1-L01']), null, 'type');
st(array_keys($r) === ['header', 'campaign', 'ramadan', 'prayer', 'journey', 'khatma', 'row', 'lessons', 'announcement', 'quick_access'] && array_column($r['row']['items'], 'target') === ['/quran', '/worship/adhkar'], 'the example of Ramadan, block by block');
st(!isset(array_column(screenTemplate('ramadan', m3Draft($db)['body']), null, 'type')['journey']), 'no journey published: the template does not point at one');

// ---- What stops an approval
$say = static fn (array $blocks): string => implode(' ', screenProblems($db, $blocks));
$with = static fn (array ...$more): array => [screenBlock('header', ['id' => 'header']), ...$more];
st($say($with($link('a'))) === '', 'a good one');
st(str_contains($say($with(screenBlock('row', ['title' => ['ar' => 'صف', 'en' => 'Row']]))), 'قسم فارغ «صف»'), 'an empty section');
st($say($with(screenBlock('row', ['visible' => false]))) === '', 'a hidden one may be empty');
st(str_contains($say($with(screenBlock('journey', ['target' => '/journeys/nobody']))), 'nobody'), 'a journey that is not published');
st(str_contains($say($with(screenBlock('lessons', ['items' => [screenBlock('lesson', ['target' => '/academy/lesson/X1'])]]))), 'X1'), 'a lesson that is not published');
$wide = $picture(1600, 700); $square = $picture(800, 800);
$banner = static fn (array $asset): array => screenBlock('banner', ['title' => ['ar' => 'بنر', 'en' => 'Banner'], 'target' => '/quran', 'asset' => $asset]);
st($say($with($banner($wide))) === '' && str_contains($say($with($banner($square))), '40%'), 'a picture the crop would spoil');
refused(fn () => $set('home', static fn (): array => $with($banner(['kind' => 'https', 'url' => 'https://example.com/x.png', 'sha256' => str_repeat('a', 64)]))), '', 'a picture from elsewhere');

// ---- To readers: one screen, alone
$set('home', static fn (): array => $with(screenBlock('prayer', ['id' => 'prayer']), $banner($wide), $link('a')));
$set('library', static fn (): array => [screenBlock('main', ['id' => 'main']), $link('unfinished')]);
$p = campaignPreview($db, $owner, 'screen:home', $T, 'publish');
st($p['confirmation'] === null && $p['problems'] === [] && $p['publication']['missing'] === ['layout'], 'not before it was seen in the app');
$seen = $look('screen:home');
$shown = json_decode($seen['body'], true)['payload'];
st($shown['schemaVersion'] === 2 && $shown['layouts']['home'] === $now('home') && $shown['layouts']['library'] === null, 'the preview shows this screen and not the unfinished one');
$p = campaignPreview($db, $owner, 'screen:home', $T, 'publish');
st($p['confirmation'] !== null, 'offered after it was seen');
$set('home', static fn (array $b): array => screenChange($b, 'a', static fn (array $x): array => [['surface' => 'soft'] + $x]));
refused(fn () => campaignConfirm($db, $owner, 'screen:home', $T, 'publish', $p['confirmation']['token']), '', 'a change after the review needs a new one');
st($live() === [], 'nothing went out');
$go('screen:home');
st($live()['layouts']['home'] === $now('home') && $live()['layouts']['library'] === null && $live()['navigation'] === null && $live()['campaigns'] === [], 'readers have this screen alone');
st($feed(7, 2) !== null && $feed(6, 1) !== null, 'both generations of the app are served');
$one = json_decode((string) $db->query('SELECT payload_json FROM m3_releases WHERE twin_of IS NULL ORDER BY generation DESC LIMIT 1')->fetchColumn(), true);
st($one['schemaVersion'] === 1 && !isset($one['layouts'], $one['navigation'], $one['campaigns']), 'builds 5 and 6 get what they can read');
st(str_contains(implode(' ', campaignPreview($db, $owner, 'screen:home', $T, 'publish')['problems']), 'بالفعل'), 'the same version again is not a release');

// A second screen, on top of the first; one with a problem is not offered at all.
$set('worship', static fn (): array => [screenBlock('main', ['id' => 'main']), screenBlock('row', ['id' => 'hollow'])]);
$look('screen:worship');
$p = campaignPreview($db, $owner, 'screen:worship', $T, 'publish');
st($p['confirmation'] === null && str_contains(implode(' ', $p['problems']), 'قسم فارغ'), 'an empty section stops the approval');
$set('worship', static fn (): array => [screenBlock('main', ['id' => 'main']), $link('w')]);
$go('screen:worship');
st($live()['layouts']['worship'] === $now('worship') && $live()['layouts']['home'] === $now('home'), 'both screens are there');
$go('screen:worship', 'withdraw');
st($live()['layouts']['worship'] === null && $live()['layouts']['home'] === $now('home'), 'and one goes back alone');

// ---- The tabs, on top of the screen; then a campaign with its own Home, on top of both
$set('navigation', static fn (): array => ['tabs' => array_slice(screenNavigationStart()['tabs'], 0, 4)] + screenNavigationStart());
$go('screen:navigation');
st(count($live()['navigation']['tabs']) === 4 && $live()['layouts']['home'] === $now('home'), 'the tabs, and the screen stays');
$id = campaignCreate($db, $owner, $rev(), 'ramadan');
screenEdit($db, $owner, $rev(), "campaign:$id", static fn (?array $was, array $body): array => screenTemplate('simple', $body));
st($now("campaign:$id") !== null && $now('home') !== null, 'a campaign has a Home of its own');
$go($id);
st($live()['campaigns'][0]['layout'] === $now("campaign:$id") && $live()['navigation'] !== null && $live()['layouts']['home'] === $now('home'), 'the campaign, and the rest stays');
$go($id, 'withdraw');
st($live()['campaigns'] === [] && $live()['navigation'] !== null, 'stopped, and the rest stays');

// ---- Back to the original
$draftHome = $now('home');
$go('screen:home', 'withdraw');
st($live()['layouts']['home'] === null && $live()['navigation'] !== null && $now('home') === null, 'the original again, in the draft too');
screenUndo($db, $owner, $rev(), 'home');
st($now('home') === $draftHome, 'and the work is one undo away');
$go('screen:navigation', 'withdraw');
st($live()['schemaVersion'] === 1, 'with nothing of its own left, one release serves every build');
refused(fn () => campaignPreview($db, $owner, 'screen:navigation', $T, 'withdraw'), 'بالفعل', 'nothing to stop');
refused(fn () => campaignPreview($db, $editor, 'screen:home', $T, 'publish'), 'Not allowed', 'an editor cannot approve');

// ---- The ordinary release, the media index and the room for pictures
$set('home', static fn (): array => $with($banner($square)));
$release = static fn () => m3CreateRelease($db, $owner, 'play', 'android', 0, null, 'ordinary');
try { $release(); st(false, 'an ordinary release takes a screen with problems'); } catch (InvalidArgumentException $e) { st(str_contains($e->getMessage(), '40%'), 'an ordinary release says why: ' . $e->getMessage()); }
$refs = array_filter(mediaRefsDesign($db), static fn (array $r): bool => in_array('section=screens', $r, true) || str_contains(encode($r), 'ترتيب شاشة'));
st($refs !== [], 'the media centre knows a picture of a screen');
$many = array_map(static fn (int $i): array => $banner($picture(1600, 700, 100 + $i)), range(1, 13));
$set('home', static fn (): array => $with(...$many));
refused(fn () => $set('library', static fn (): array => [screenBlock('main', ['id' => 'main']), ...$many]), '24', 'more pictures than a phone keeps');
// ---- A journey that readers really have: released and switched on by the journeys' own code, not a stand-in
$session = static fn (string $id): array => ['id' => $id, 'title' => ['ar' => 'عنوان', 'en' => 'Title']];
$package = jrnReadPackage(catalogJson(['schemaVersion' => 1, 'kind' => 'madar-journey-package', 'packageId' => 'synthetic-open-pkg', 'journeyId' => 'synthetic-open', 'publishAllowed' => false,
    'definition' => ['id' => 'synthetic-open', 'version' => 1, 'title' => ['ar' => 'رحلة تجريبية', 'en' => 'Synthetic'], 'category' => 'learning', 'publication' => 'draft', 'plans' => [['id' => 'steady', 'strategy' => 'sequential']],
        'phases' => [['id' => 'one', 'sessions' => [$session('S-01') + ['blocks' => [['id' => 'body', 'type' => 'overview']]]]]]],
    'sessions' => [$session('S-01') + ['documents' => [['kind' => 'overview', 'language' => 'ar', 'plainText' => 'نص تجريبي'], ['kind' => 'overview', 'language' => 'en', 'plainText' => 'Placeholder']], 'source' => ['lessonId' => 'lesson-S-01', 'compositionRecord' => 'r-1']]]]));
jrnCommitImport($db, $package, 5, 'test', jrnPreviewImport($db, $package, 5)['confirmation'], true);
$step = static fn (): array => $with(screenBlock('journey', ['id' => 'j', 'target' => '/journeys/synthetic-open']));
st(str_contains($say($step()), 'synthetic-open'), 'a journey that is only a draft');
foreach (jrnSessionHeads($db, 'synthetic-open') as $sid => $head) jrnRecordDecision($db, 'synthetic-open', 'session', $sid, $head['revision'], $head['hash'], 'approved', '', 'owner');
jrnRelease($db, 'synthetic-open', jrnDefinition($db, 'synthetic-open')['revision'], true, 'owner');
jrnSaveSettings($db, 'synthetic-open', ['enabled' => true] + jrnSettings($db, 'synthetic-open'), 'owner');
st(screenPublished($db)['journeys'] === ['synthetic-open'], 'the editor offers the published journey');
st($say($step()) === '', 'a section may open it: ' . $say($step()));
$set('home', $step);
$go('screen:home');
st($live()['layouts']['home'] === $now('home'), 'and it reaches readers');
$ramadan = campaignTemplate('ramadan', campaignToday());
$ramadan['banners'] = [['id' => 'b1', 'title' => ['ar' => 'رحلة رمضان', 'en' => 'Ramadan journey'], 'body' => ['ar' => '', 'en' => ''], 'asset' => null, 'crop' => 'center', 'route' => '/journeys/synthetic-open']];
st(campaignProblems($db, [$ramadan], campaignToday()) === [], 'a campaign banner may open it too: ' . encode(campaignProblems($db, [$ramadan], campaignToday())));
// It opens with the campaign: asked about the campaign's first day, not about the day of the approval.
$from = campaignNext($ramadan['window'], campaignToday())['from'];
$opens = static fn (string $day): mixed => jrnSaveSettings($db, 'synthetic-open', ['availableFrom' => $day] + jrnSettings($db, 'synthetic-open'), 'owner');
$opens($from);
$ramadan['layout'] = $step();
st(screenPublished($db)['journeys'] === [] && screenJourneys($db, $from) === ['synthetic-open'], 'closed today, open on the first day of Ramadan');
st(campaignProblems($db, [$ramadan], campaignToday()) === [], 'a campaign may be approved before its journey opens: ' . encode(campaignProblems($db, [$ramadan], campaignToday())));
$season = static fn (?string $name): array => $with(screenBlock('row', ['id' => 'r', 'when' => $name === null ? null : ['season' => $name, 'weekdays' => [], 'from' => null, 'to' => null], 'items' => [screenBlock('journey', ['id' => 'j', 'target' => '/journeys/synthetic-open'])]]));
st($say($season('ramadan')) === '', 'so may a section that shows in Ramadan only: ' . $say($season('ramadan')));
st(str_contains($say($season(null)), 'synthetic-open'), 'but not one that shows now');
$opens(defaultsAddDays($from, 1));
st(campaignProblems($db, [$ramadan], campaignToday()) !== [] && str_contains($say($season('ramadan')), 'synthetic-open'), 'a journey that opens a day later is still refused');
jrnWithdraw($db, 'synthetic-open', true, 'owner');
st(str_contains($say($step()), 'synthetic-open') && campaignProblems($db, [$ramadan], campaignToday()) !== [], 'not after it was stopped');
$go('screen:home', 'withdraw');

// ---- Years of approvals: each keeps its releases for ever, and none of that may stop the next one
$row = $db->query('SELECT * FROM m3_releases ORDER BY generation DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$copy = $db->prepare('INSERT INTO m3_releases(' . implode(',', array_keys($row)) . ') VALUES(' . implode(',', array_fill(0, count($row), '?')) . ')');
$fill = static function (int $to) use ($db, $row, $copy): void {
    $db->beginTransaction();
    for ($g = (int) $db->query('SELECT MIN(generation) FROM m3_releases')->fetchColumn(), $n = (int) $db->query('SELECT COUNT(*) FROM m3_releases')->fetchColumn(); $n < $to; $n++) $copy->execute(array_values(array_replace($row, ['sequence' => null, 'generation' => --$g, 'status' => 'superseded', 'twin_of' => null])));
    $db->commit();
};
$set('home', static fn (): array => $with($link('late')));
$fill(400);
$go('screen:home');
st($live()['layouts']['home'] === $now('home'), 'the 400th release goes out');
$late = [$live()['layouts']['home'], (int) $db->query("SELECT MAX(generation) FROM m3_releases WHERE status = 'published'")->fetchColumn()];
$fill(M3_MAX_RELEASES);
$set('home', static fn (): array => $with($link('later')));
$look('screen:home');
refused(fn () => $go('screen:home'), 'سجل الإصدارات', 'a full history says so, in words');
$go('screen:home', 'withdraw');
st($live()['schemaVersion'] === 1, 'and taking something back is never refused');
m3RollbackTo($db, $owner, $late[1], 'test');
st($live()['layouts']['home'] === $late[0], 'nor is going back to an earlier release');
st(count(m3ReleaseList($db, 100000)) <= 200, 'the page still lists the newest ones only');
echo "screens_test: PASS\n";
