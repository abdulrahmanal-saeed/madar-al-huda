<?php
declare(strict_types=1);

/* M7-05: redo, differences with their paths, two versions beside each other, and what counts as having been looked at. Synthetic data only. */
putenv('MADAR_M7=1');
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-compare-' . bin2hex(random_bytes(5));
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
require_once __DIR__ . '/../admin/screen-admin.php';
error_reporting(E_ALL);
st(ROOT === $root, 'the temporary folder');
function st(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function refused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { st(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    st(false, "$m (was accepted)");
}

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

if (!function_exists('e')) { function e(string|int $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); } }
if (!function_exists('controls')) { function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; } }
$ids = static fn (?array $blocks): string => implode(' ', array_column(screenEach($blocks), 'id'));
$base = [screenBlock('header', ['id' => 'header']), $link('a'), $link('b'), screenBlock('row', ['id' => 'row', 'items' => [$link('c'), screenBlock('grid', ['id' => 'grid', 'items' => [$link('d')]])]])];
$set('home', static fn (): array => $base);
$again = static function (string $place = 'home') use ($db, $owner, $rev): void { screenRedo($db, $owner, $rev(), $place); };
$back = static function (string $place = 'home') use ($db, $owner, $rev): void { screenUndo($db, $owner, $rev(), $place); };

// ---- Undo and redo
$one = $now('home'); $set('home', static fn (array $b): array => screenMove($b, 'b', '', 1));
$two = $now('home'); $set('home', static fn (array $b): array => screenChange($b, 'a', static fn (): array => []));
$three = $now('home');
refused(static fn () => $again(), 'لا توجد خطوة لإعادتها', 'nothing was taken back');
$back(); $back(); st($now('home') === $one, 'two steps back');
$again(); st($now('home') === $two, 'one again'); $again(); st($now('home') === $three, 'and the other');
refused(static fn () => $again(), 'لا توجد خطوة لإعادتها', 'no more');
$back(); st($now('home') === $two, 'undo still works after redo');
$set('library', static fn (): array => [screenBlock('main', ['id' => 'main']), $link('l')]);
$again(); st($now('home') === $three, 'a change of another screen does not lose the step');
$back(); $set('home', static fn (array $b): array => screenChange($b, 'b', static fn (array $x): array => [['surface' => 'soft'] + $x]));
refused(static fn () => $again(), 'لا توجد خطوة لإعادتها', 'a new change ends it');
$back(); $as = $now('home');
$set('home', static fn (array $b): array => screenMove($b, 'row', '', 1)); $set('home', static fn (): array => $as);
refused(static fn () => $again(), 'لا توجد خطوة لإعادتها', 'also when later changes happen to end where the undo did');
$back(); $back(); refused(static fn () => screenRedo($db, $owner, $rev() - 1, 'home'), 'تغيّرت المسودة', 'an old page');
refused(static fn () => screenRedo($db, $editor, $rev(), 'home'), 'Not allowed', 'an editor cannot');
// Changed by another way (the design page saves the whole draft): what waits is not laid over it.
$other = m3Draft($db)['body']; $other['layouts']['home'] = [screenBlock('header', ['id' => 'header'])]; m3SaveDraft($db, $owner, $other, $rev(), 'whole draft');
refused(static fn () => $again(), 'لا توجد خطوة لإعادتها', 'not over a draft that came another way');
$theme = $now('theme'); $set('theme', static fn (array $d): array => ['enabled' => !$d['enabled']] + $d); $new = $now('theme'); $back('theme'); st($now('theme') === $theme, 'the theme goes back'); $again('theme'); st($now('theme') === $new, 'and comes again'); $back('theme');

// ---- In and out of a section, for a keyboard
$out = static fn (string $id): string => $ids(screenOutOf($base, $id, screenFind($base, $id)));
st($out('c') === 'header a b row grid d c' && $out('d') === 'header a b row c grid d', 'out, right after the section: ' . $out('c') . ' / ' . $out('d'));
$more = [...$base, $link('z')];
st($ids(screenOutOf($more, 'c', screenFind($more, 'c'))) === 'header a b row grid d c z', 'right after it, not at the end of the page');
$in = static fn (string $id): string => screenBeside($base, screenFind($base, $id))['id'];
st($in('row') === 'b' && $in('grid') === 'c', 'the one before');
refused(static fn () => screenBeside($base, screenFind($base, 'header')), 'لا يوجد قسم قبله', 'the first has none');
refused(static fn () => screenOutOf($base, 'a', screenFind($base, 'a')), 'ليس داخل', 'one that is outside already');

// ---- Differences, each with its path
$diff = static fn (array $a, array $b): array => array_map(static fn (array $d): string => $d['kind'] . ' ' . $d['path'], screenDiff('home', $a, $b));
st($diff($base, $base) === [], 'none');
st($diff($base, screenMove($base, 'b', '', 1)) === ['moved layouts.home[2]'] || $diff($base, screenMove($base, 'b', '', 1)) === ['moved layouts.home[1]'], 'one of the two moved, not both');
st($diff($base, screenMove($base, 'row', '', 1)) === ['moved layouts.home[1]'], 'only the one that moved: ' . json_encode($diff($base, screenMove($base, 'row', '', 1))));
st($diff($base, screenChange($base, 'd', static fn (array $x): array => [array_replace($x, ['title' => ['ar' => 'جديد', 'en' => $x['title']['en']], 'visible' => false])])) === ['changed layouts.home[3].items[1].items[0].visible', 'changed layouts.home[3].items[1].items[0].title.ar'], 'deep inside, field by field');
st($diff($base, screenMove($base, 'd', '', 1)) === ['moved layouts.home[1]'], 'out of a section is one move: ' . json_encode($diff($base, screenMove($base, 'd', '', 1))));
// The section goes and what was in it stays elsewhere.
$kept = screenChange(screenMove($base, 'd', '', 1), 'row', static fn (): array => []);
st($diff($base, $kept) === ['removed layouts.home[3]', 'moved layouts.home[1]'], 'gone with its other button, the kept one moved: ' . json_encode($diff($base, $kept)));
$wrapped = [$base[0], screenBlock('row', ['id' => 'new', 'items' => [$base[1]]]), $base[2], $base[3]];
st($diff($base, $wrapped) === ['added layouts.home[1]', 'moved layouts.home[1].items[0]'], 'into a new section: ' . json_encode($diff($base, $wrapped)));
$when = screenChange($base, 'a', static fn (array $x): array => [array_replace($x, ['when' => ['season' => 'ramadan', 'weekdays' => [], 'from' => null, 'to' => null]])]);
$line = screenDiffLine(screenDiff('home', $base, $when)[0]);
st(str_contains($line, 'وقت الظهور') && str_contains($line, 'فارغ') && str_contains($line, 'في رمضان'), 'in words: ' . $line);
$tabs = screenNavigationStart(); $moved = $tabs; $moved['tabs'] = [$tabs['tabs'][0], $tabs['tabs'][4], ...array_slice($tabs['tabs'], 1, 2)]; $moved['wide'] = 'bar';
$n = array_map(static fn (array $d): string => $d['kind'] . ' ' . $d['path'], screenDiff('navigation', $tabs, $moved));
st($n === ['removed navigation.tabs[3]', 'moved navigation.tabs[1]', 'changed navigation.wide'], 'tabs: ' . json_encode($n));

// ---- Two pages on one draft: what the other changed is named, and nothing is overwritten
$set('home', static fn (): array => $base);
$page = $rev(); $set('home', static fn (array $b): array => screenChange($b, 'a', static fn (array $x): array => [array_replace($x, ['target' => '/library'])]));
try { screenEdit($db, $owner, $page, 'home', static fn (): ?array => null); st(false, 'accepted'); } catch (InvalidArgumentException $x) { st(str_contains($x->getMessage(), 'تغيّرت المسودة') && str_contains($x->getMessage(), 'زر a') && str_contains($x->getMessage(), '«/quran»') && str_contains($x->getMessage(), '«/library»'), 'the path of the conflict: ' . $x->getMessage()); }
st($now('home')[1]['target'] === '/library', 'the other change stays');
$page = $rev(); $set('navigation', static fn (): array => $moved);
try { screenEdit($db, $owner, $page, 'home', static fn (): ?array => null); st(false, 'accepted'); } catch (InvalidArgumentException $x) { st(str_contains($x->getMessage(), 'التبويبات'), 'the change was elsewhere, and it is said: ' . $x->getMessage()); }
$set('navigation', static fn (): ?array => null);

// ---- What each version does with a release
$go('screen:home');
$payload = $live();
st(screenReaderSees($payload, '8') === ['ignored' => [], 'refused' => []] && screenReaderSees($payload, '6')['ignored'] === ['layouts.home'], 'version 6 does not get the screen');
$newer = $payload; $newer['layouts']['home'][3]['items'][1]['items'][0]['target'] = '/worship/progress';
st(screenReaderSees($newer, '7')['refused'] === [['path' => 'layouts.home[3].items[1].items[0].target', 'route' => '/worship/progress', 'since' => 8]] && screenReaderSees($newer, '8')['refused'] === [] && screenReaderSees($newer, '6')['refused'] === [], 'version 7 refuses it, by this exact path');
st(screenReaderPayload($newer, $payload, '7') === $payload && screenReaderPayload($newer, $payload, '8') === $newer && !isset(screenReaderPayload($newer, $payload, '6')['layouts']), 'and keeps what it has');
st(screenReaderPayload($payload, $payload, '6') === m3PayloadForOlder($payload), 'version 6 as the real release for it is made');
st(array_diff(array_values(M3_ROUTES_SINCE), array_map('intval', array_keys(SCREEN_READERS))) === [], 'every version a screen begins at is in the list');

// ---- Only what the app knows, whichever way it comes
$bad = static fn (array $change): callable => static fn () => $set('home', static fn (array $b): array => screenChange($b, 'a', static fn (array $x): array => [array_replace($x, $change)]));
$held = $now('home');
foreach ([['type' => 'webview'], ['target' => 'https://example.com'], ['target' => 'javascript:alert(1)'], ['icon' => 'nobody'], ['script' => 'x']] as $change) refused($bad($change), '', 'not a registered part: ' . json_encode($change));
st($now('home') === $held, 'and the draft is as it was');

// ---- The comparison
$set('home', static fn (array $b): array => screenChange($b, 'b', static fn (): array => []));
$view = screenViewClean(['readers' => ['8', '6'], 'sizes' => ['390', '820'], 'lang' => 'en', 'mode' => 'dark', 'text' => '2']);
$made = screenCompareMake($db, $owner, 'screen:home', $T, $view);
$open = static fn (string $token): array => m3PreviewResponse($db, $token, $owner);
$body = static fn (string $token): array => json_decode($open($token)['body'], true)['payload'] ?? [];
st(count($made['panes']) === 4 && count(array_unique(array_merge(...array_map('array_values', $made['panes'])))) === 8, 'two versions at two sizes, both sides');
$actor = m3Actor($owner);
st($body($made['panes'][0]['live'])['layouts']['home'] === $live()['layouts']['home'] && !isset($body($made['panes'][2]['new'])['layouts']) && $body($made['panes'][2]['new'])['schemaVersion'] === 1, 'now, and what an older version gets');
st($body($made['panes'][0]['live'])['preview'] === true, 'a pane says it is a preview');
$offered = static fn (): bool => campaignPreview($db, $owner, 'screen:home', $T, 'publish')['confirmation'] !== null;
$body($made['panes'][2]['live']); $body($made['panes'][3]['new']);
st(!$offered(), 'the present side and an older version do not stand for having seen the new one');
st($body($made['panes'][1]['new'])['layouts']['home'] === $now('home'), 'the new side is what an approval sends');
st($offered(), 'and that one counts');
$rows = screenParity($db, $actor, $made['of']);
st(count($rows) === 4 && array_sum(array_map(static fn (array $r): int => ($r['live'] !== null ? 1 : 0) + ($r['new'] !== null ? 1 : 0), $rows)) === 5, 'what was opened, case by case: ' . json_encode($rows));
st(screenParity($db, 'user:9', $made['of']) === [] && screenParity($db, $actor, str_repeat('0', 64)) === [], 'for this person and this version only');
st(m3PreviewResponse($db, $made['panes'][0]['new'], ['id' => 5] + $owner)['status'] === 403, 'another account cannot open it');
$confirmation = campaignPreview($db, $owner, 'screen:home', $T, 'publish')['confirmation']['token'];
$set('home', static fn (array $b): array => screenChange($b, 'a', static fn (array $x): array => [array_replace($x, ['surface' => 'accent'])]));
st($open($made['panes'][0]['new'])['status'] === 404 && $open($made['panes'][0]['live'])['status'] === 404, 'after a change nothing of the old comparison opens');
st(!$offered(), 'and the new version was not seen');
refused(static fn () => campaignConfirm($db, $owner, 'screen:home', $T, 'publish', $confirmation), '', 'a confirmation of the version before is refused');
// A draft that version 7 refuses: approval to Play is stopped with the reason, and its pane shows what it keeps.
$set('home', static fn (array $b): array => screenChange($b, 'a', static fn (array $x): array => [array_replace($x, ['target' => '/tools'])]));
$made = screenCompareMake($db, $owner, 'screen:home', $T, screenViewClean(['readers' => ['7', '8']]));
st($body($made['panes'][0]['new'])['layouts'] == $live()['layouts'] && $body($made['panes'][2]['new'])['layouts']['home'][1]['target'] === '/tools', 'version 7 keeps its own, version 8 has the new one');
st(str_contains(implode(' ', campaignPreview($db, $owner, 'screen:home', $T, 'publish')['problems']), '/tools'), 'and it does not go out');

// ---- What was asked for, and views each person keeps
st(screenViewClean(['readers' => ['9', '6', '6'], 'sizes' => 'x', 'lang' => '<b>', 'text' => ['1']]) === ['readers' => ['6', '8'], 'sizes' => ['390', '320'], 'lang' => 'ar', 'mode' => 'light', 'text' => '1', 'day' => '', 'pictures' => 'on'], 'only known values: ' . json_encode(screenViewClean(['readers' => ['9', '6', '6'], 'sizes' => 'x'])));
screenViewSave($db, $actor, ' هاتف  ليلي ', $view); screenViewSave($db, $actor, 'هاتف ليلي', ['lang' => 'en'] + $view);
st(array_keys(screenViews($db, $actor)) === ['هاتف ليلي'] && screenViews($db, 'user:9') === [], 'kept once, for this person');
refused(static fn () => screenViewSave($db, $actor, '', $view), 'اكتب اسمًا', 'a name'); refused(static fn () => screenViewDelete($db, 'user:9', 'هاتف ليلي'), 'غير موجودة', 'not of another');
for ($i = 1; $i < 12; $i++) screenViewSave($db, $actor, "v$i", $view);
refused(static fn () => screenViewSave($db, $actor, 'more', $view), 'الحد 12', 'a bound');

// ---- The pages
$show = static function (callable $work): string { ob_start(); $work(); return (string) ob_get_clean(); };
$tree = $show(static fn () => screenTreeView(screenChange($base, 'd', static fn (array $x): array => [array_replace($x, ['visible' => false])]), 'home', 'c', '', static fn (array $more): string => m3PreviewWebUrl(str_repeat('a', 48), $more)));
st(substr_count($tree, '<li ') === 7 && substr_count($tree, '<details open>') === 3 && substr_count($tree, 'target="scr-preview"') === 6 && str_contains($tree, 'm3_focus=grid') && !str_contains($tree, 'm3_focus=d"') && str_contains($tree, 'مخفي') && !str_contains($tree, 'm3_open'), 'the tree: parts, folding, the way to the preview, and no way to a hidden one');
$tree = $show(static fn () => screenTreeView([screenBlock('main', ['id' => 'main']), $link('l')], 'library', '', '', static fn (array $more): string => m3PreviewWebUrl(str_repeat('a', 48), $more)));
st(str_contains($tree, 'm3_open=library&amp;m3_focus=l'), 'another screen opens first');
$found = static fn (string $q): string => $ids(screenFound($base, $q));
st($found('BUTTON d') === 'row grid d' && $found('شبكه') === 'row grid d' && $found('لا شيء') === '' && $found('زِرّ a') === 'a', 'search finds inside, whatever the marks of Arabic: ' . $found('شبكه') . ' / ' . $found('زِرّ a'));
$html = $show(static fn () => screenDiffView(screenDiff('home', $base, screenChange($base, 'a', static fn (array $x): array => [array_replace($x, ['title' => ['ar' => '<script>', 'en' => 'x']])]))));
st(!str_contains($html, '<script>') && str_contains($html, '<code dir="ltr">layouts.home[1].title.ar</code>'), 'text stays text');
$_SESSION = []; $_GET = [];
$page = $show(static fn () => screenCompareView($db, $owner, screenKit('home'), 'home', $T));
st(str_contains($page, 'ترفضه كله') && str_contains($page, 'layouts.home[1].target') && str_contains($page, 'تتجاهل الجديد') && !str_contains($page, '<iframe'), 'the page names the refusal and its path');
$_SESSION['scr_cmp'] = ['place' => 'home', 'target' => $T, 'set' => $made]; $_GET = ['case' => '2'];
$page = $show(static fn () => screenCompareView($db, $owner, screenKit('home'), 'home', $T));
st(substr_count($page, '<iframe') === 2 && str_contains($page, $made['panes'][2]['new']) && str_contains($page, 'NOT_RUN') && !str_contains($page, 'PASS'), 'two frames of the chosen case, and the phone is not claimed');
$_SESSION['scr_cmp']['set']['at'] -= M3_PREVIEW_TTL; $page = $show(static fn () => screenCompareView($db, $owner, screenKit('home'), 'home', $T));
st(!str_contains($page, '<iframe') && str_contains($page, 'انتهت مدة المقارنة'), 'one that ran out says so');

// ---- Off: as before M7
putenv('MADAR_M7');
$count = (int) $db->query('SELECT COUNT(*) FROM screen_redo')->fetchColumn();
$back(); st((int) $db->query('SELECT COUNT(*) FROM screen_redo')->fetchColumn() === $count && $show(static fn () => screenRedoButton($db, 'home', $now('home'), 'scr', './', 1)) === '', 'nothing is kept or shown');
try { screenEdit($db, $owner, $rev() - 1, 'home', static fn (): ?array => null); st(false, 'accepted'); } catch (InvalidArgumentException $x) { st($x->getMessage() === 'تغيّرت المسودة منذ فتحت الصفحة. راجعها ثم أعد الحفظ.', 'the old words'); }
refused(static fn () => screenCompareAction($db, $owner, 'compare', 'scr', 'home', $T), 'غير متاح', 'no comparison');
echo "PASS screen compare\n";
