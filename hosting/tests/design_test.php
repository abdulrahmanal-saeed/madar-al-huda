<?php
declare(strict_types=1);

/* M5-07: themes, the drawing of the parts and the changed words. Synthetic SQLite, temporary RSA keys and pictures only. The first cases are the ones style_test.dart reads. */
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$root = str_replace('\\', '/', sys_get_temp_dir()) . '/madar-design-' . bin2hex(random_bytes(5));
mkdir("$root/uploads/m3", 0700, true);
define('ROOT', $root);
register_shutdown_function(static function () use ($root): void {
    foreach ([...(glob("$root/uploads/m3/*") ?: []), ...(glob("$root/*.pem") ?: [])] as $f) @unlink($f);
    foreach (["$root/uploads/m3", "$root/uploads", $root] as $d) @rmdir($d);
});
require __DIR__ . '/hadith_support.php';
error_reporting(E_ALL & ~E_WARNING);   // storage.php names ROOT again; the temporary one above stays
foreach (['governance', 'advanced', 'manage', 'appearance', 'm2', 'm3', 'publication-jobs', 'campaign-release', 'journeys', 'journeys-public', 'media-index', 'design-admin'] as $file) if (is_file(__DIR__ . "/../admin/$file.php")) require_once __DIR__ . "/../admin/$file.php";
error_reporting(E_ALL);
function dt(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
function refused(callable $work, string $needle, string $m): void {
    try { $work(); } catch (InvalidArgumentException $e) { dt(str_contains($e->getMessage(), $needle), "$m (said: {$e->getMessage()})"); return; }
    dt(false, "$m (was accepted)");
}
dt(ROOT === $root, 'the temporary folder');

// ---- The rules, shared with the app
$cases = json_decode((string) file_get_contents(__DIR__ . '/../../apps/mobile/test/core/config/style_cases.json'), true, 64, JSON_THROW_ON_ERROR);
$accepts = static function (callable $read): bool { try { $read(); return true; } catch (InvalidArgumentException) { return false; } };
foreach ($cases['styles'] as $c) dt($accepts(static fn () => styleValidate($c['style'], null)) === $c['ok'], "style: {$c['name']}");
foreach ($cases['words'] as $c) dt($accepts(static fn () => wordsValidate($c['words'])) === $c['ok'], "words: {$c['name']}");
dt($cases['choices'] === STYLE_CHOICES && count($cases['styles']) > 60, 'the same choices in the same order on both sides');
dt(array_keys(STYLE_NAMES) === array_keys(STYLE_CHOICES) && array_map(static fn (array $n): int => count($n[1]), STYLE_NAMES) === array_map('count', STYLE_CHOICES), 'every choice has a name on the page');
dt(array_merge(...array_column(STYLE_PARTS, 2)) === array_keys(STYLE_CHOICES) && array_keys(WORD_NAMES) === array_keys(WORD_PLACES), 'every choice and every word has a field');
foreach (['ar', 'en'] as $lang) {
    $arb = json_decode((string) file_get_contents(__DIR__ . "/../../apps/mobile/lib/core/localization/arb/app_$lang.arb"), true, 64, JSON_THROW_ON_ERROR);
    foreach (['appName' => 'appTitle', 'welcomeTitle' => 'firstRunAccountTitle', 'welcomeBody' => 'firstRunAccountBody', 'setupTitle' => 'firstRunLookTitle', 'loading' => 'loadingLabel', 'emptyText' => 'librarySectionEmpty', 'problemText' => 'academyCouldNotLoad', 'retry' => 'contentRetry'] as $id => $key) dt((WORD_DEFAULTS[$id][$lang] ?? null) === $arb[$key], "the page shows the app's own words: $id $lang");
}
foreach (['consent', 'privacy', 'permission', 'verse', 'dedication', 'google', 'warning'] as $guarded) foreach (array_keys(WORD_PLACES) as $id) dt(stripos($id, $guarded) === false, "no field for $guarded");
dt(!isset(THEME_ARTWORK['ayahLight']) && !isset(THEME_ARTWORK['ayahDark']) && !isset(THEME_FONTS['AmiriQuran']), 'the verse and its font are not on the page');

// ---- Colours: whatever is picked, every text of the side stays readable
$sides = m2DesignTokens()['palettes'];
foreach ([['#3B2C8F', '#C43F23', '#F6F4EF'], ['#FFFF00', '#FFFFFF', '#FFFFFF'], ['#0F4A43', '#B8893A', '#FBF5E6'], ['#808080', '#7F7F7F', '#E0E0E0'], ['#000000', '#FF0000', '#FFF0F0']] as $p) foreach (paletteChecks(themeColours($sides['regular-light'], false, ...$p)) as $c) dt($c['ok'], 'light ' . implode(' ', $p) . ' ' . $c['label'] . ' ' . round($c['ratio'], 2));
foreach ([['#BBA9FF', '#FF8A6A', '#100E18'], ['#000000', '#111111', '#000000'], ['#0000FF', '#FF0000', '#1A1A1A'], ['#FFFFFF', '#808080', '#202030']] as $p) foreach (paletteChecks(themeColours($sides['regular-dark'], true, ...$p)) as $c) dt($c['ok'], 'dark ' . implode(' ', $p) . ' ' . $c['label'] . ' ' . round($c['ratio'], 2));
$kept = themeColours($sides['regular-light'], false, '#3B2C8F', '#A03010', '#F6F4EF');
dt($kept['primary'] === '#3B2C8F' && $kept['secondary'] === '#A03010' && $kept['surface'] === '#F6F4EF' && $kept['error'] === $sides['regular-light']['error'], 'readable colours are taken as they are, and the colour of errors stays');
refused(static fn () => themeColours($sides['regular-light'], false, '#3B2C8F', '#A03010', '#202020'), 'أفتح', 'a light side is light');
refused(static fn () => themeColours($sides['regular-dark'], true, '#3B2C8F', '#A03010', '#F0F0F0'), 'داكنة', 'a dark side is dark');
refused(static fn () => themeColours($sides['regular-light'], false, 'red', '#A03010', '#FFFFFF'), 'لون غير صالح', 'a colour is six digits');

// ---- A dashboard
foreach (['M1', 'M2', 'M3'] as $k) putenv("MADAR_$k=1");
$db = hdb();
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->exec('CREATE TABLE IF NOT EXISTS audit (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL, action TEXT NOT NULL, section TEXT NOT NULL, item_id TEXT NOT NULL, at INTEGER NOT NULL)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES(1, ?, 1, ?)')->execute([$lib = encode(['schemaVersion' => 1, 'library' => ['articles' => [], 'articleCategories' => articleDefaultCategories(), 'articleSchemaVersion' => 1]]), $lib]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner', 'disabled' => 0, 'denied' => []];
$conf = array_values(array_filter([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', '/etc/ssl/openssl.cnf'], 'is_file'))[0] ?? null;
$options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($conf === null ? [] : ['config' => $conf]);
$key = openssl_pkey_new($options);
openssl_pkey_export($key, $pem, null, $conf === null ? null : ['config' => $conf]);
file_put_contents("$root/key.pem", $pem);
putenv("MADAR_M3_SIGNING_KEY=$root/key.pem");
m3Prepare($db);
m2ThemeEnsureDefaults($db, 'system');
m3RegisterKey($db, $owner, 'design-key', (string) openssl_pkey_get_details($key)['key']);
screenTables($db);
$picture = static function (int $shade) use ($root): array {
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 40, 20, 8, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat(chr($shade), 40), 20))) . $chunk('IEND', '');
    $sha = hash('sha256', $png);
    file_put_contents("$root/uploads/m3/m-" . substr($sha, 0, 32) . '.png', $png);
    return ['kind' => 'https', 'url' => 'https://quran.abdulrahmanalsaeed.com/uploads/m3/m-' . substr($sha, 0, 32) . '.png', 'sha256' => $sha];
};
$T = CAMPAIGN_TARGETS[0];
$rev = static fn (): int => m3Draft($db)['revision'];
$draft = static fn (string $place): ?array => screenDraft(m3Draft($db)['body'], $place);
$feed = static function (int $build, int $schema) use ($db): ?array {
    $r = m3ConfigResponse($db, ['channel' => 'play', 'platform' => 'android', 'renderer' => 'flutter', 'build' => $build, 'schema' => $schema, 'capabilities' => m3RequiredCapabilities($schema)]);
    return $r['status'] === 200 ? json_decode($r['body'], true)['payload'] : null;
};
$look = static fn (string $id): array => m3PreviewResponse($db, campaignPreviewToken($db, $owner, $id, $T), $owner);
$go = static function (string $id, string $mode = 'publish') use ($db, $owner, $look, $T): array {
    if ($mode === 'publish') dt($look($id)['status'] === 200, 'the private preview opens');
    $p = campaignPreview($db, $owner, $id, $T, $mode);
    dt($p['confirmation'] !== null, 'offered: ' . implode(' ', $p['problems']) . ($p['publication']['reason'] ?? ''));
    return campaignConfirm($db, $owner, $id, $T, $mode, $p['confirmation']['token']);
};

// ---- Themes: copy, colour, choose, put away
refused(static fn () => themeCopy($db, $owner, '', 'أخضر', ''), 'بالعربية والإنجليزية', 'a theme has both names');
$green = themeCopy($db, $owner, '', 'أخضر', 'Green');
$t = themeOf($db, $green);
dt($t['own'] && $t['light']['id'] !== 'compiled-regular-light' && $t['dark']['profile'] === 'regular-dark', 'both sides are copies of their own');
refused(static fn () => themeColoursSave($db, $owner, '', 'light', 1, ['primary' => '#0F6A43', 'secondary' => '#8A5A00', 'surface' => '#FFFFFF']), 'انسخ الثيم', 'the app’s own theme does not change');
dt(themeColoursSave($db, $owner, $green, 'light', $t['light']['revision'], ['primary' => '#0F6A43', 'secondary' => '#8A5A00', 'surface' => '#FFFFFF']) === false, 'colours that can be read are kept');
dt(themeColoursSave($db, $owner, $green, 'light', $t['light']['revision'] + 1, ['primary' => '#FFEE00', 'secondary' => '#8A5A00', 'surface' => '#FFFFFF']) === true, 'and one that cannot is moved, which is said');
try { themeColoursSave($db, $owner, $green, 'light', $t['light']['revision'], ['primary' => '#0F6A43', 'secondary' => '#8A5A00', 'surface' => '#FFFFFF']); $late = false; } catch (M2ConflictException) { $late = true; }
dt($late, 'a page opened before another change does not overwrite it');
themeColoursSave($db, $owner, $green, 'light', themeOf($db, $green)['light']['revision'], ['primary' => '#0F6A43', 'secondary' => '#8A5A00', 'surface' => '#FFFFFF']);
dt(m2ThemeRow($db, 'compiled-regular-light')['body']['palettes'] === m2DesignTokens()['palettes'], 'the app’s own colours did not change');
themeUse($db, $owner, $rev(), $green);
dt($draft('theme')['pairId'] === $green && $draft('theme')['enabled'], 'chosen for the draft');
refused(static fn () => themeArchive($db, $owner, $green, true), 'مختار في المسودة', 'a chosen theme is not put away');
$old = themeCopy($db, $owner, $green, 'قديم', 'Old');
themeArchive($db, $owner, $old, true);
refused(static fn () => themeUse($db, $owner, $rev(), $old), 'مؤرشف', 'an archived theme is not chosen');
themeArchive($db, $owner, $old, false);
dt(themeOf($db, $old)['status'] === 'draft' && themeOf($db, $old)['light']['colours']['primary'] === '#0F6A43', 'it comes back as it was');
$body = m3Draft($db)['body'];

// ---- The theme goes out alone, to every version of the app
screenEdit($db, $owner, $rev(), 'words', static fn (): array => ['retry' => ['ar' => 'أعد', 'en' => 'Again']]);
$p = campaignPreview($db, $owner, 'screen:theme', $T, 'publish');
dt($p['confirmation'] === null && $p['problems'] === [], 'nothing is approved before it is seen');
dt($p['parts']['audience']['readers'] === ['every-app'], 'and it says who gets it');
$go('screen:theme');
$new = $feed(7, 2) ?? $feed(7, 1); $older = $feed(6, 1);
dt($older['design']['enabled'] && $older['design']['mergedProfiles']['regular-light']['primary'] === '#0F6A43' && $older['schemaVersion'] === 1, 'an older build gets the theme too');
dt(!isset($new['words']) && $new['schemaVersion'] === 1, 'the words of the draft did not go out with it');
dt(themeReaders($db, $green) === [$T], 'the page knows who has it');
refused(static fn () => themeArchive($db, $owner, $green, true), 'المسودة', 'it stays while in use');
themeUse($db, $owner, $rev(), '');
refused(static fn () => themeArchive($db, $owner, $green, true), 'عند المستخدمين', 'and while a reader has it');
themeUse($db, $owner, $rev(), $green);
$facts = designFacts('theme', screenLive(campaignLive($db, $T), 'theme'));
dt($facts[m2L('اللون الأساسي', 'Main colour') . ' — ' . m2L('فاتح', 'Light')] === '#0F6A43', 'the comparison names the colour');
// A colour changed in the full editor after the preview: the confirmation no longer holds.
dt($look('screen:theme')['status'] === 200, 'seen');
refused(static function () use ($db, $owner, $T): void { $p = campaignPreview($db, $owner, 'screen:theme', $T, 'publish'); throw new InvalidArgumentException(implode(' ', $p['problems'])); }, 'عند المستخدمين بالفعل', 'the same theme twice is not an approval');
themeColoursSave($db, $owner, $green, 'dark', themeOf($db, $green)['dark']['revision'], ['primary' => '#8FE0B8', 'secondary' => '#FFC26A', 'surface' => '#0E1512']);
dt($look('screen:theme')['status'] === 200, 'seen again');
$token = campaignPreview($db, $owner, 'screen:theme', $T, 'publish')['confirmation']['token'];
themeColoursSave($db, $owner, $green, 'dark', themeOf($db, $green)['dark']['revision'], ['primary' => '#90D0FF', 'secondary' => '#FFC26A', 'surface' => '#0E1512']);
try { campaignConfirm($db, $owner, 'screen:theme', $T, 'publish', $token); $held = false; } catch (InvalidArgumentException) { $held = true; }
dt($held && $feed(6, 1)['design']['mergedProfiles']['regular-dark']['primary'] === $sides['regular-dark']['primary'], 'a colour changed after the look stops the approval');

// ---- The parts and the words, each alone
$light = $picture(230); $dark = $picture(20);
screenEdit($db, $owner, $rev(), 'style', static fn (): array => array_replace(styleStart(), ['field' => 'line', 'screens' => 'fade', 'backgrounds' => ['library' => ['light' => $light, 'dark' => $dark, 'veil' => 'soft']] + array_fill_keys(SCREENS, null)]));
$p = campaignPreview($db, $owner, 'screen:style', $T, 'publish');
dt($p['parts']['audience']['readers'] === ['newer-app'] && count($p['parts']['assets']) === 2, 'its pictures are part of what is confirmed');
$go('screen:style');
$new = $feed(7, 2);
dt($new['schemaVersion'] === 2 && $new['style']['field'] === 'line' && $new['words'] === null, 'a new build gets the parts, without the words');
dt($new['design']['mergedProfiles']['regular-light']['primary'] === '#0F6A43', 'and keeps the theme it had');
$older = $feed(6, 1);
dt($older['schemaVersion'] === 1 && !isset($older['style']) && $older['design']['pairId'] === $green, 'an older build keeps the theme and gets nothing it cannot read');
$go('screen:words');
dt(($now = $feed(7, 2))['words'] === ['retry' => ['ar' => 'أعد', 'en' => 'Again']] && $now['style']['field'] === 'line', 'the words join, and the parts stay');

// ---- A campaign and a screen keep the look, and the look keeps them
$ramadan = campaignCreate($db, $owner, $rev(), 'ramadan');
$go($ramadan);
$now = $feed(7, 2);
dt(count($now['campaigns']) === 1 && $now['style']['field'] === 'line' && $now['words'] !== null && $now['design']['pairId'] === $green, 'approving a campaign changes nothing of the look');
$go('screen:words', 'withdraw');
$now = $feed(7, 2);
dt($now['words'] === null && count($now['campaigns']) === 1 && $now['style']['field'] === 'line', 'the words go back alone');
dt($draft('words') === null && screenUndoLeft($db, 'words') > 0, 'the draft too, with a way back');

// ---- A picture that is gone, and back to the app as it came
unlink("$root/uploads/m3/" . basename($light['url']));
screenEdit($db, $owner, $rev(), 'style', static fn (?array $s): array => array_replace($s, ['field' => 'filled']));
$p = campaignPreview($db, $owner, 'screen:style', $T, 'publish');
dt($p['problems'] !== [] && $p['confirmation'] === null, 'a missing picture stops the approval');
$theme = $draft('theme');
$logo = static fn (array $ref): array => array_replace($theme, ['artwork' => array_replace($theme['artwork'], ['logoLight' => $ref])]);
screenEdit($db, $owner, $rev(), 'theme', static fn (): array => $logo($light));
dt(campaignPreview($db, $owner, 'screen:theme', $T, 'publish')['problems'] !== [], 'and so does a missing logo');
screenEdit($db, $owner, $rev(), 'theme', static fn (): array => $logo($dark));
$p = campaignPreview($db, $owner, 'screen:theme', $T, 'publish');
dt($p['problems'] === [] && count($p['parts']['assets']) === 1, 'a logo that is there does not');
$go('screen:style', 'withdraw');
$go('screen:theme', 'withdraw');
$now = $feed(7, 2);
dt($now['style'] === null && $now['design']['enabled'] === false && $now['design']['mergedProfiles']['regular-light'] === $sides['regular-light'] && count($now['campaigns']) === 1, 'the app as it came, and the campaign stays');
refused(static fn () => campaignPreview($db, $owner, 'screen:style', $T, 'withdraw'), 'الأصل بالفعل', 'what is already the original is not withdrawn');
dt($draft('theme') === m3DefaultDraft()['design'], 'the draft of the theme is the original');
screenUndo($db, $owner, $rev(), 'theme');
dt($draft('theme')['pairId'] === $green, 'and one step back finds it');
dt(themeOf($db, $green)['light']['colours']['primary'] === '#0F6A43', 'the theme itself was never deleted');

// ---- Whoever may not
$editor = ['id' => 2, 'role' => 'editor', 'username' => 'editor', 'disabled' => 0, 'denied' => []];
foreach ([static fn () => themeArchive($db, $editor, $old, true), static fn () => campaignPreview($db, $editor, 'screen:theme', $T, 'publish'), static fn () => screenEdit($db, $editor, $rev(), 'words', static fn (): ?array => null)] as $i => $work) refused($work, 'Not allowed', "an editor cannot ($i)");
echo "design_test: PASS\n";
