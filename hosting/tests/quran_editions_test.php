<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
$work = sys_get_temp_dir() . '/qed-' . bin2hex(random_bytes(5));
mkdir($work);
define('QURAN_EDITIONS_DIR', $work . '/store');
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/library-m4.php';
require_once __DIR__ . '/../admin/quran-m4.php';
require_once __DIR__ . '/quran_edition_support.php';
register_shutdown_function(static fn () => qesRemove($work));
ini_set('memory_limit', '1024M');

/*
 * M4-11: a mushaf edition built from its original files. SYNTHETIC glyphs: this proves the protocol (nothing missing, nothing mixed,
 * nothing served before it is published) — it is NOT evidence about a real mushaf.
 */
$checks = 0;
function qe(bool $ok, string $what): void { global $checks; $checks++; if (!$ok) throw new RuntimeException('FAILED: ' . $what); }
function qeRefused(callable $work, string $contains): void
{
    global $checks; $checks++;
    try { $work(); } catch (InvalidArgumentException $e) {
        if (!str_contains($e->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal containing "' . $contains . '"');
}

// 1. A whole package builds into one immutable version, and the fonts are stored byte for byte.
$files = qesFiles($work . '/src');
$built = quranEditionBuild('trial-print', qesMeta(), $files);
$m = quranEditionManifest('trial-print', 1);
qe($built['version'] === 1 && $built['warnings'] === [] && $m['pages'] !== 604 && $m['pages'] === $built['pages'], 'the page count comes from the edition, not from 604');
qe($m['protocol'] === 'page-glyph-v1' && $m['readerLevel'] === 2 && $m['verses'] === 6236 && $m['words'] === 12472, 'the manifest states protocol, reader level and coverage');
qe(count($m['files']) === $m['pages'] && count($m['pageStarts']) === $m['pages'] && count($m['juzPages']) === 30, 'one row per page and thirty juz');
qe($m['pageStarts'][0] === '1:1' && $m['juzPages'][0] === 1 && $m['juzPages'] === array_values(array_filter($m['juzPages'], 'is_int')), 'the index starts at the first verse');
$zip = new ZipArchive(); $zip->open($files['fonts']);
$same = true;
for ($p = 1; $p <= $m['pages']; $p++) $same = $same && $zip->getFromName("p{$p}.ttf") === file_get_contents(quranEditionDirectory('trial-print', 1) . "/p{$p}.ttf");
$zip->close();
qe($same, 'the original fonts are never modified');
$seen = 0; $keys = [];
for ($p = 1; $p <= $m['pages']; $p++) foreach (quranEditionPage('trial-print', 1, $p)['lines'] as $line) foreach ($line['w'] ?? [] as [$key]) { $seen++; $keys[$key] = true; }
qe($seen === 12472 && count($keys) === 6236, 'every word of every verse is on a page, once');
qe(quranEditionDamaged('trial-print', 1) === [], 'the stored files match the manifest');
qe(glob($work . '/store/trial-print/build-*') === [], 'no unfinished folder is left');
$order = quranVerseOrder();
$juz = true;
foreach (QURAN_JUZ_STARTS as $i => $verse) {
    $p = $m['juzPages'][$i];
    $after = $m['pageStarts'][$p] ?? null;
    $juz = $juz && $order[$m['pageStarts'][$p - 1]] <= $order[$verse] && ($after === null || $order[$after] > $order[$verse]);
}
qe($juz, 'each juz opens the page that holds its first verse');

// 2. Files that do not belong together, or are damaged, are refused and leave nothing behind.
$bad = static function (callable $change, string $why) use ($work): void {
    $f = qesFiles($work . '/bad', $change);
    qeRefused(static fn () => quranEditionBuild('broken-one', qesMeta(), $f), $why);
};
$bad(static function (array $p): array { unset($p['fonts']['p7.ttf']); return $p; }, 'خطوط صفحات ناقصة: 7');
$bad(static function (array $p): array { $p['fonts']['p7.ttf'] = substr($p['fonts']['p7.ttf'], 0, 900); return $p; }, 'خط الصفحة 7 تالف');
$bad(static function (array $p): array { [$p['fonts']['p7.ttf'], $p['fonts']['p8.ttf']] = [$p['fonts']['p8.ttf'], $p['fonts']['p7.ttf']]; return $p; }, 'هو في الأصل خط الصفحة 8');
$bad(static function (array $p): array { $p['fonts']['p7.ttf'] = qesFont(7, array_slice($p['chars'][7], 0, -1)); return $p; }, 'غير موجودة في خط الصفحة 7');
$bad(static function (array $p): array { array_splice($p['words'], 500, 1); return $p; }, 'غير متتابعة');
$bad(static function (array $p): array { $p['words'] = array_slice($p['words'], 0, -2); return $p; }, 'آية من 6236');
$bad(static function (array $p): array { $p['words'][500][3] = 9; return $p; }, 'خارج الترتيب');
$bad(static function (array $p): array { $p['words'][500][4] = ' '; return $p; }, 'ناقصة البيانات');
$bad(static function (array $p): array { foreach ($p['rows'] as &$r) if ($r[2] === 'ayah' && $r[4] > 1) { $r[4]++; break; } return $p; }, 'لا يخص رموز هذه الطبعة');
$bad(static function (array $p): array { array_pop($p['rows']); return $p; }, 'ينتهي قبل آخر كلمة');
$bad(static function (array $p): array { foreach ($p['rows'] as &$r) if ($r[0] === 9) $r[0] = 99; return $p; }, 'مقطوع');
$bad(static function (array $p): array { $p['rows'][3][2] = 'ornament'; return $p; }, 'بروتوكول');
$bad(static function (array $p): array { $p['fonts']['QCF_P007.TTF'] = $p['fonts']['p7.ttf']; return $p; }, 'مكرر');
// a page that starts inside a verse needs a later protocol, and says so
$bad(static function (array $p): array {
    foreach ($p['rows'] as $i => $r) if ($r[0] === 2 && $r[2] === 'ayah') { $first = $i; break; }
    for ($prev = $first - 1; $p['rows'][$prev][2] !== 'ayah'; $prev--);
    if ($p['rows'][$first][0] !== $p['rows'][$prev][0] + 1) throw new RuntimeException('fixture');
    $p['rows'][$first][4]++; $p['rows'][$prev][5]++;
    $moved = $p['rows'][$first][4] - 2;
    $p['words'][$moved][4] = $p['words'][$moved - 1][4];
    return $p;
}, 'وسط آية');
qeRefused(static fn () => quranEditionBuild('madinah', qesMeta(), $files), 'محجوز');
qeRefused(static fn () => quranEditionBuild('../evil', qesMeta(), $files), 'معرّف');
qeRefused(static fn () => quranEditionBuild('other-one', qesMeta(['source' => 'https://evil.example']), $files), 'مصدر');
qeRefused(static fn () => quranEditionBuild('other-one', qesMeta(['license' => '']), $files), 'الترخيص');
qe(!in_array('broken-one', quranEditionKeys(), true) && quranEditionKeys() === ['trial-print'], 'a refused package leaves no edition');

// 3. The draft offers it; readers are told only what is published, without the owner's note.
$draft = quranHostedUse([], 'trial-print', 1, 'تجربة محلية فقط');
qeRefused(static fn () => quranHostedUse([], 'trial-print', 2, 'x'), 'ناقصة');
qeRefused(static fn () => quranHostedUse([], 'trial-print', 1, ''), 'الترخيص');
$public = quranResourcesPublic($draft);
qe($public['hosted'][0]['key'] === 'trial-print' && !isset($public['hosted'][0]['rights']) && $public['readerLevel'] === 1, 'the public row has no private note and the old level is untouched');
qe(array_column($public['editions'], 'id') === [19, 1], 'the two installed editions keep their ids');
qe(!in_array('trial-print', array_column(quranEditionsFor($draft, 1), 'key'), true) && in_array('trial-print', array_column(quranEditionsFor($draft, 2), 'key'), true), 'the installed app never sees it; a compatible one does');
$off = quranHostedToggle($draft, 'trial-print', false);
qe(quranEditionResolve($off, 'trial-print', 2) === 'tajweed' && quranEditionResolve($draft, 'trial-print', 2) === 'trial-print', 'stopping it opens the default, giving it back opens it again');
qe(quranResourcesPublic($off)['hosted'][0]['available'] === false, 'a stopped edition is announced as stopped, not hidden');
qe(quranHostedToggle($off, 'trial-print', true) == $draft, 'giving it back restores the same row');
qe(quranHostedProblems(quranStoreOf($draft)['hosted']) === [], 'an untouched row has no problem');
$forged = $draft; $forged['library']['quran']['hosted'][0]['bytes'] = 5;
qe(quranHostedProblems(quranStoreOf($forged)['hosted']) !== [], 'a row that does not match its files is refused');

// 4. Publishing goes through the library's gate; the feed serves only what is published and whole.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT, revision INTEGER, published TEXT)');
$db->prepare('INSERT INTO library VALUES (1, ?, 1, ?)')->execute([json_encode($draft), json_encode([])]);
qe(quranHostedLive($db, 'trial-print', 1) === null, 'a draft edition is not served');
$db->prepare('UPDATE library SET published = ?')->execute([json_encode($draft)]);
qe(quranHostedLive($db, 'trial-print', 1) !== null && quranHostedLive($db, 'trial-print', 2) === null, 'a published version is served, another version is not');
$db->prepare('UPDATE library SET published = ?')->execute([json_encode($off)]);
qe(quranHostedLive($db, 'trial-print', 1) === null, 'a stopped edition is not served');
qe(libraryM4Areas($draft, []) === ['quran'], 'adding a mushaf is a change the gate sees');
$changes = quranM4Changes($draft, []);
qe($changes['releaseNeeds'] === ['quran-new-edition'] && $changes['hosted']['after'][0]['version'] === 1, 'the preview names the edition and the release it needs');
$back = quranM4Changes($off, $draft);
qe($back['editions']['samples']['chose trial-print'] === ['before' => 'trial-print', 'after' => 'tajweed'], 'the preview shows what happens to a reader who chose it');
$whole = quranHostedAssets($draft);
$victim = quranEditionDirectory('trial-print', 1) . '/p5.ttf';
$kept = file_get_contents($victim);
file_put_contents($victim, substr_replace($kept, 'X', 2000, 1));
qe(quranEditionDamaged('trial-print', 1) === [5] && quranHostedAssets($draft) !== $whole, 'a changed file is found and makes an old confirmation useless');
qeRefused(static fn () => quranHostedUse([], 'trial-print', 1, 'x'), 'صفحات: 5');
file_put_contents($victim, $kept);

// 5. Uploads: in order, whole, resumable, and only the uploader's own.
$bytes = (string) file_get_contents($files['words']);
$hash = hash('sha256', $bytes);
$up = quranEditionUploadStart($db, 'user:1', 'second-print', 'words', strlen($bytes), $hash);
quranEditionUploadChunk($db, 'user:1', $up['uploadId'], 0, substr($bytes, 0, 1000));
$again = quranEditionUploadStart($db, 'user:1', 'second-print', 'words', strlen($bytes), $hash);
qe($again['uploadId'] === $up['uploadId'] && $again['received'] === 1000, 'the same file goes on from where it stopped');
qeRefused(static fn () => quranEditionUploadChunk($db, 'user:1', $up['uploadId'], 0, 'x'), 'المستلَم حتى الآن: 1000');
qeRefused(static fn () => quranEditionUploadChunk($db, 'user:2', $up['uploadId'], 1000, 'x'), 'غير موجود');
qeRefused(static fn () => quranEditionUploadFinish($db, 'user:1', $up['uploadId']), 'غير مكتمل');
qeRefused(static fn () => quranEditionBuildUploaded($db, 'user:1', 'second-print', qesMeta()), 'الناقص');
$send = static function (string $kind, string $file, ?string $claimed = null) use ($db): void {
    $s = quranEditionUploadStart($db, 'user:1', 'second-print', $kind, filesize($file), $claimed ?? hash_file('sha256', $file));
    for ($at = $s['received'], $all = file_get_contents($file); $at < strlen($all);) $at = quranEditionUploadChunk($db, 'user:1', $s['uploadId'], $at, substr($all, $at, QURAN_EDITION_CHUNK))['received'];
    quranEditionUploadFinish($db, 'user:1', $s['uploadId']);
};
qeRefused(static fn () => $send('layout', $files['layout'], str_repeat('0', 64)), 'بصمة');
foreach ($files as $kind => $file) $send($kind, $file);
qeRefused(static fn () => quranEditionUploadStart($db, 'user:1', 'second-print', 'script', 500, $hash), 'نوع الملف');
$second = quranEditionBuildUploaded($db, 'user:1', 'second-print', qesMeta());
qe($second['version'] === 1 && quranEditionReadyFiles($db, 'user:1') === [] && glob($work . '/store/upload-*') === [], 'the originals are let go once the version is stored');
qe(quranEditionManifest('second-print', 1)['files'] !== $m['files'], 'page data names its own edition, so files of two editions never pass for each other');
quranEditionBuild('second-print', qesMeta(), $files);
qe(quranEditionVersions('second-print') === [1, 2] && quranEditionDamaged('second-print', 1) === [], 'a new version never touches the old one');

// 6. Audio sources: the approved list only, in the chosen order.
qe(array_column(quranStoreOf([])['audioSources'], 'key') === ['quran-foundation', 'mp3quran'], 'the default order is what the app does today');
$audio = quranAudioSourcesSet([], ['mp3quran', 'quran-foundation'], ['mp3quran']);
qe(quranResourcesPublic($audio)['audioSources'] === [['key' => 'mp3quran', 'enabled' => true], ['key' => 'quran-foundation', 'enabled' => false]], 'the order and the switch reach readers');
qe(quranAudioSourcesSet($audio, ['quran-foundation', 'mp3quran'], ['quran-foundation', 'mp3quran']) === [], 'the default leaves no trace');
qeRefused(static fn () => quranAudioSourcesSet([], ['mp3quran'], ['mp3quran']), 'المعتمدة');
qeRefused(static fn () => quranAudioSourcesSet([], ['mp3quran', 'https://evil.example'], ['mp3quran']), 'المعتمدة');
qeRefused(static fn () => quranAudioSourcesSet([], ['mp3quran', 'quran-foundation'], []), 'كل مصادر');
qe(quranAudioProblems(quranAudioSourcesSet([], ['quran-foundation', 'mp3quran'], ['quran-foundation'])) !== [], 'a source that leaves an enabled reciter silent is refused at publication');

// 7. Health: only what was answered is recorded; no quota is made up; what has no address stays unavailable.
$answers = ['https://a.test' => [200, ['x-ratelimit-limit' => '100', 'x-ratelimit-remaining' => '0'], false], 'https://b.test' => [429, [], false], 'https://c.test' => [0, [], true]];
$probe = quranHealthProbe($db, 1000, static fn (string $url, array $h): array => $answers[$url], ['catalog' => ['url' => 'https://a.test', 'headers' => []], 'timing' => ['url' => 'https://b.test', 'headers' => []], 'translation' => ['url' => 'https://c.test', 'headers' => []]]);
$view = quranHealthView($db, 1000);
qe($view['catalog']['state'] === 'ok' && $view['catalog']['quotaRemaining'] === 0 && $view['catalog']['quotaLimit'] === 100, 'a stated zero is a zero');
qe($view['timing']['state'] === 'quota_exhausted' && $view['timing']['quotaRemaining'] === null, 'a quota that was not stated stays unknown');
qe($view['translation']['state'] === 'down' && $view['translation']['lastFailureCode'] === 'timeout', 'a timeout is a timeout');
qe($view['mushaf'] === ['available' => false, 'label' => 'غير متاح'] && in_array('mushaf', $probe['skipped'], true), 'what was not measured is unavailable, not zero');
qe(quranHealthView($db, 1000 + 86401)['catalog']['stale'] === true, 'an old measurement says it is old');
quranHealthProbe($db, 2000, static fn (): array => [200, [], false], ['timing' => ['url' => 'https://b.test', 'headers' => []]]);
qe(quranHealthView($db, 2000)['timing']['state'] === 'ok' && quranHealthView($db, 2000)['timing']['lastFailureAt'] === 1000, 'recovery keeps when it last failed');
putenv('MADAR_QURAN_HEALTH_URL'); putenv('MADAR_QURAN_HEALTH_KEY');
qe(array_keys(quranHealthTargets()) === ['translation', 'timing'], 'the Quran service is not measured without a configured address');
// 8. The same files the Flutter tests read (apps/mobile/test/fixtures/hosted_mushaf). A change on either side breaks one of the two. Write them again with
//    MADAR_WRITE_FIXTURES=1 when the protocol changes on purpose.
$fixtures = __DIR__ . '/../../apps/mobile/test/fixtures/hosted_mushaf';
$contract = quranAudioSourcesSet($draft, ['mp3quran', 'quran-foundation'], ['mp3quran', 'quran-foundation']);
$from = quranEditionDirectory('trial-print', 1);
$last = $m['pages'];
$expected = ['quran.json' => json_encode(quranResourcesPublic($contract), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n", 'quran-stopped.json' => json_encode(quranResourcesPublic($off), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"];
// The hashes of the zip and SQLite originals depend on the library that wrote them, so the shared copy leaves them out.
$fixed = quranEditionJson(['originals' => ['layout' => str_repeat('0', 64), 'words' => str_repeat('0', 64), 'fonts' => str_repeat('0', 64)]] + $m);
foreach (['quran.json', 'quran-stopped.json'] as $name) $expected[$name] = str_replace($draft['library']['quran']['hosted'][0]['manifest'], hash('sha256', $fixed), $expected[$name]);
$expected['manifest.json'] = $fixed;
foreach (['p1.json', 'p1.ttf', 'p2.json', 'p2.ttf', "p{$last}.json", "p{$last}.ttf"] as $name) $expected[$name] = (string) file_get_contents($from . '/' . $name);
if (getenv('MADAR_WRITE_FIXTURES') === '1') { if (!is_dir($fixtures)) mkdir($fixtures, 0777, true); foreach ($expected as $name => $bytes) file_put_contents($fixtures . '/' . $name, $bytes); }
if (is_dir(dirname($fixtures))) foreach ($expected as $name => $bytes) qe(is_file($fixtures . '/' . $name) && file_get_contents($fixtures . '/' . $name) === $bytes, "the reader's fixture {$name} is what the dashboard builds today");
echo "quran editions (page-glyph-v1, synthetic glyphs — NOT evidence about a real mushaf): {$checks} checks passed\n";
