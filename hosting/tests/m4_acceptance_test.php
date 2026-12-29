<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/m4_m3_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/admin-nav.php';
require_once __DIR__ . '/../admin/advanced.php';
require_once __DIR__ . '/../admin/stories.php';
require_once __DIR__ . '/../admin/manage.php';
require_once __DIR__ . '/../admin/appearance.php';
require_once __DIR__ . '/../admin/episode-texts.php';
require_once __DIR__ . '/../admin/fiqh-public.php';
require_once __DIR__ . '/../admin/library-catalog.php';
require_once __DIR__ . '/../admin/library-m4.php';
require_once __DIR__ . '/../admin/defaults-m4.php';
require_once __DIR__ . '/../admin/worship-m4.php';
require_once __DIR__ . '/../admin/m4-acceptance.php';

/*
 * M4-08, acceptance of the whole milestone on the combined code. Three things only:
 *  1. the matrix is complete and honest (29 requirements, files that exist, release needs that are declared, every
 *     publication path bound to the preview except the one documented gap that belongs to milestone M1);
 *  2. a combined publication across the Quran, defaults and worship areas goes through ONE preview and ONE confirmation,
 *     leaves everything an old reader reads byte for byte as it was, survives an interrupted write, and rolls back;
 *  3. the signed M3 configuration (design, theme, switches) and the M4 library content do not touch each other, and the
 *     signed pack is measured against the REQ-142 decision (256 KiB).
 * Synthetic data only; every database is in memory; nothing outside the temp key folder is written.
 */
function ma(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function marefused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException | RuntimeException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}
$root = dirname(__DIR__, 2);

// ---- 1. The matrix ---------------------------------------------------------------------------------------------------------------------
$matrix = m4AcceptanceMatrix();
$ids = array_column($matrix, 'req');
ma(count($matrix) === 29 && $ids === m4AcceptanceRequirementIds() && count(array_unique($ids)) === 29, 'one row for each of the 29 requirements of the plan, in its order');
$planList = file_exists($root . '/docs/ADMIN_PANEL_UPGRADE_MASTER_PLAN.md') ? (string) file_get_contents($root . '/docs/ADMIN_PANEL_UPGRADE_MASTER_PLAN.md') : '';
if ($planList !== '') {
    // The plan itself, when it is checked out beside the code: the 29 bullets of the M4 gate are exactly these rows.
    $section = substr($planList, (int) strpos($planList, '#### Owner acceptance extensions within M4'));
    $section = substr($section, 0, (int) strpos($section, '**Dependencies**'));
    preg_match_all('/^- \[[ x]\] \*\*(REQ-\d{3})\*\*/m', $section, $found);
    ma($found[1] === $ids, 'the matrix is the plan\'s own list of M4 requirements');
}
$needsDeclared = array_column(m4ReleaseNeeds(), 'id');
$referenced = [];
foreach ($matrix as $row) {
    foreach (['req', 'title', 'batch', 'source', 'tests', 'negative', 'compat', 'rollback', 'reader', 'needs', 'result', 'limits'] as $field) ma(array_key_exists($field, $row) && $row[$field] !== '' && $row[$field] !== null, $row['req'] . ': field ' . $field . ' is filled');
    ma(in_array($row['result'], ['PASS', 'PASS-LIMITED'], true), $row['req'] . ': a local verdict from the agreed vocabulary');
    ma(in_array($row['reader'], ['current', 'needs-release', 'mixed', 'not-applicable'], true), $row['req'] . ': a known reader state');
    ma(preg_match('/^0[1-8]$/', $row['batch']) === 1, $row['req'] . ': a batch of M4');
    ma(count($row['tests']) >= 1 && count($row['source']) >= 1, $row['req'] . ': source and tests named');
    foreach (array_merge($row['source'], $row['tests']) as $file) ma(file_exists($root . '/' . $file), $row['req'] . ': ' . $file . ' exists');
    ma($row['tests'] === array_values(array_unique($row['tests'])), $row['req'] . ': no test listed twice');
    foreach ($row['needs'] as $need) { ma(in_array($need, $needsDeclared, true), $row['req'] . ': release need ' . $need . ' is one m4ReleaseNeeds() declares'); $referenced[$need] = true; }
    if ($row['reader'] === 'needs-release') ma($row['needs'] !== [], $row['req'] . ': a requirement that waits for a release names what it waits for');
    if ($row['reader'] === 'current') ma($row['needs'] === [], $row['req'] . ': a requirement the installed reader already honours waits for nothing');
    ma($row['result'] === 'PASS' ? $row['limits'] !== '' : true, $row['req'] . ': even a plain PASS states its limit');
}
$unreferenced = array_values(array_diff($needsDeclared, array_keys($referenced)));
ma($unreferenced === ['reminder-defaults', 'layout-preview'], 'every release need is waited for by some requirement, except the reminders of M6 (REQ-056) and the layout preview which belongs to no single one (' . implode(',', $unreferenced) . ')');
$availability = array_column(m4AcceptanceAvailability(), null, 'id');
ma(count($availability) === count($needsDeclared) && $availability['layout-preview']['status'] === 'not-verified' && $availability['optional-units']['status'] === 'app-release' && $availability['optional-units']['reqs'] === ['REQ-044'], 'the availability table follows the declared needs');
// M4-14: the owner's list. Every line is a page the owner can open, tests that exist, and an honest "what is left".
$ownerList = m4AcceptanceOwnerList();
$needRows = array_column(m4ReleaseNeeds(), null, 'id');
$perArea = [];
foreach ($ownerList as $line) {
    $name = $line['area'] . ' / ' . $line['item'];
    $perArea[$line['area']][] = $line['item'];
    foreach (['where', 'do', 'undo'] as $field) ma(trim($line[$field]) !== '', "$name: $field");
    ma(in_array($line['now'], ['server', 'release', 'decision', 'protected'], true), "$name: a known state");
    foreach ($line['tests'] as $file) ma(file_exists($root . '/' . $file), "$name: $file exists");
    ma($line['tests'] === array_values(array_unique($line['tests'])), "$name: no test twice");
    ma((bool) array_filter($line['tests'], static fn (string $f): bool => str_starts_with($f, 'hosting/')) && (bool) array_filter($line['tests'], static fn (string $f): bool => str_starts_with($f, 'apps/')), "$name: proved on the server and in the app");
    foreach ($line['needs'] as $need) ma(($needRows[$need]['reader'] ?? '') !== '' && file_exists($root . '/apps/mobile/' . $needRows[$need]['reader']), "$name: the coming reader of $need has its own test");
    ma(($line['now'] === 'release') === ($line['needs'] !== [] && $line['now'] !== 'decision'), "$name: waits for a release exactly when it names what it waits for");
}
ma(array_map('count', $perArea) === ['الأكاديمية' => 14, 'المكتبة' => 9, 'القرآن' => 11, 'العبادات' => 13], 'every thing of the owner\'s list has its line');
foreach ($perArea as $area => $items) ma(count($items) === count(array_unique($items)), "$area: no line twice");
$adminIndex = (string) file_get_contents($root . '/hosting/admin/index.php');
foreach (array_unique(array_column($ownerList, 'where')) as $where) ma(preg_match("/'" . $where . "' => '|sections\\['" . $where . "'\\]/", $adminIndex) === 1, "$where is a page of the dashboard");
$namedNeeds = array_unique(array_merge(...array_column($ownerList, 'needs')));
ma(array_values(array_diff(array_column(array_filter($needRows, static fn (array $n): bool => $n['reader'] !== '' && $n['id'] !== 'layout-preview'), 'id'), $namedNeeds)) === ['reminder-defaults'], 'every capability the coming reader gained is on the list; the reminders are on the list of M6 (m6-acceptance.php, REQ-056)');
$scenarios = m4AcceptanceScenarios();
ma(array_column($scenarios, 'id') === ['M4-J1', 'M4-J2', 'M4-Q1', 'M4-Q2'], 'the four owner scenarios are recorded once, under their original requirements');
foreach ($scenarios as $s) ma(file_exists($root . '/' . $s['proof']), $s['id'] . ': proof exists');
foreach (m4AcceptanceGate() as $g) foreach ($g['proof'] as $file) ma(file_exists($root . '/' . $file), 'GATE ' . $g['id'] . ': ' . $file . ' exists');

// The preview coverage: nothing that changes what a reader sees is left outside the preview, except the one documented gap.
$coverage = m4PreviewCoverage();
$unbound = array_values(array_filter($coverage, static fn (array $row): bool => $row['status'] !== 'bound'));
// Independent review of M4-08 (22 Dec 2026): the table used to list one unbound path. The direct write ports of the M1 domains
// (fiqh, hadith, tafsir, relationships) were never in it. They are listed now, each named, none of them among the 29.
$unboundActions = array_map(static fn (array $row): string => $row['action'], $unbound);
ma($unbound === [], 'since M4-09 no documented path stays outside the preview');
$boundActions = implode("\n", array_column(array_filter($coverage, static fn (array $row): bool => $row['batch'] === '09'), 'action'));
foreach (['fiqh_publish', 'hadith_publish', 'tafsir_unpublish', 'relationship_bulk_publish', 'news_publish', 'academy_media_finish'] as $needle) {
    ma(str_contains($boundActions, $needle), 'the bound rows of batch 09 name ' . $needle);
}
foreach ($unbound as $row) {
    preg_match_all('/REQ-\d{3}(?:\/\d{3})*/', $row['req'], $gapReqs);
    $gapIds = [];
    foreach ($gapReqs[0] as $chunk) foreach (explode('/', str_replace('REQ-', '', $chunk)) as $n) $gapIds[] = 'REQ-' . $n;
    ma(array_intersect($gapIds, $ids) === [] && str_contains($row['req'], 'M1'), 'unbound row "' . substr($row['action'], 0, 40) . '" is an M1 domain, not one of the 29');
}
// Every library-level port that reaches the live library goes through storage.php's publish branch, which owns the gate.
$agentSource = (string) file_get_contents($root . '/hosting/admin/agent.php');
ma(str_contains($agentSource, "updateLibrary(\$db, 'publish'"), 'agent_publish_approve ends in the gated library publish');
$m2Source = (string) file_get_contents($root . '/hosting/admin/m2.php');
ma(preg_match('/UPDATE library SET published/', $m2Source) !== 1, 'the M2 bulk and recycle ports never write the live library copy');
// A requirement with no write path that changes a live reader view needs no row of its own: it is read-only or device-only.
$noLivePath = ['REQ-014' => 'read-only check, nothing is written', 'REQ-020' => 'a display of the service table, nothing is written'];
$compact = static function (string $text): array {
    $ids = [];
    foreach (preg_split('/[\s,·]+/', preg_replace('/REQ-(\d{3})(?:\/(\d{3}))+/', '$0', $text)) as $part) {
        if (preg_match_all('/\d{3}/', $part, $nums) && (str_contains($part, 'REQ-') || str_contains($part, '/'))) foreach ($nums[0] as $n) $ids['REQ-' . $n] = true;
    }
    return $ids;
};
$bound = [];
foreach ($coverage as $row) if ($row['status'] === 'bound') foreach ($compact((string) $row['req']) as $k => $_) $bound[$k] = true;
foreach ($ids as $req) ma(isset($bound[$req]) || isset($noLivePath[$req]), "$req: a bound preview row names it (or it has no live write path)");

// The owner can REACH every M4 page from the menu (not only by typing an address), in Arabic and in English, and nobody else can.
$m4Pages = ['library_catalog' => 'المكتبة: السلاسل والمقالات والحديث', 'quran_catalog' => 'القرآن: المصاحف والقراء والترجمات والخدمة', 'defaults_catalog' => 'الإعدادات الافتراضية والتقويم', 'worship_catalog' => 'الأذكار والأدعية والحصن والأسماء والزكاة'];
// The menu calls them by shorter names; the full title still finds each one.
$m4Names = ['library_catalog' => 'السلاسل والمقالات والحديث', 'quran_catalog' => 'المصاحف والترجمات', 'defaults_catalog' => 'القيم الافتراضية والتقويم', 'worship_catalog' => 'النشر والزكاة والتسبيح'];
$navSections = $m4Pages + ['home' => 'الرئيسية'];
foreach (['ar', 'en'] as $lang) {
    $links = adminNavLinks(adminNavigation($navSections, [], static fn (string $s): bool => true, [], $lang));
    $bySection = array_column($links, null, 'section');
    foreach ($m4Pages as $section => $arabic) {
        ma(isset($bySection[$section]) && str_contains($bySection[$section]['href'], 'section=' . $section), "$lang: the menu links to $section");
        ma($lang === 'ar' ? $bySection[$section]['label'] === $m4Names[$section] : ($bySection[$section]['label'] !== $arabic && preg_match('/^[\x20-\x7E]+$/', $bySection[$section]['label']) === 1), "$lang: the menu label of $section is in the page language");
        ma(in_array($section, array_column(adminSearch($links, $arabic), 'section'), true), "$lang: the full title finds $section");
    }
}
foreach ($m4Pages as $section => $_) {
    ma(in_array($section, OWNER_SECTIONS, true), "$section is an owner-only section");
    $editorMenu = adminNavLinks(adminNavigation($navSections, [], static fn (string $s): bool => !in_array($s, OWNER_SECTIONS, true), [], 'ar'));
    ma(!in_array($section, array_column($editorMenu, 'section'), true), "$section is not in an editor's menu");
}

// ---- 2. The combined publication ------------------------------------------------------------------------------------------------------
$T = 1_800_000_000;
$entry = static fn (string $id, array $more = []): array => ['id' => $id, 'title' => ['ar' => "ذكر $id", 'en' => "Dhikr $id"]] + $more;
$base = [
    'reciters' => [['id' => '159', 'ar' => 'ماهر المعيقلي', 'en' => 'Maher', 'source' => 'Quran Foundation · MP3Quran', 'enabled' => true]],
    'adhkar' => [
        'daily' => ['entries' => [$entry('a', ['hadith' => 11]), $entry('b', ['hadith' => 12]), $entry('c', ['hadith' => 13])], 'groups' => [['id' => 'morning', 'entries' => ['a', 'b', 'c']]]],
        'merits' => [$entry('m1', ['hadith' => 7])],
        'hisn' => ['chapterTitles' => [['ar' => 'باب', 'en' => 'Chapter']], 'topics' => [['id' => 'home', 'title' => ['ar' => 'الدخول', 'en' => 'Home'], 'chapterIds' => [0], 'hadiths' => [5]]]],
    ],
    'duas' => ['forgiveness' => [[2, 286, 286]]],
    'library' => ['names' => [['id' => 'n1', 'number' => 1, 'title' => ['ar' => 'الله', 'en' => 'Allah'], 'body' => ['ar' => 'اسم', 'en' => 'name'], 'source' => 'https://example.org/names/1']]],
    'note' => 'a',
];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$db->exec('CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)');
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($base), json_encode($base)]);
$owner = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$seed = ['ayahCounts' => []];
$revision = static fn (): int => (int) $db->query('SELECT revision FROM library')->fetchColumn();
$draftNow = static fn (): array => json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$published = static fn (): array => json_decode((string) $db->query('SELECT published FROM library')->fetchColumn(), true);
$save = static function (callable $change) use ($db, $revision): void { quranM4Draft($db, $revision(), $change); };
$publish = static function (string $token = '', ?int $rev = null) use ($db, $seed, $revision, $owner): void {
    $_POST = ['revision' => (string) ($rev ?? $revision()), 'm4_token' => $token];
    updateLibrary($db, 'publish', $seed, 'reciters', '', $owner);
};
// What an installed (old) reader reads, whichever area changed: its keys, canonical, byte for byte.
$oldReader = static fn (array $payload): string => hash('sha256', json_encode([$payload['adhkar']['daily']['entries'] ?? null, $payload['adhkar']['merits'] ?? null, $payload['adhkar']['hisn'] ?? null, $payload['duas'] ?? null, $payload['reciters'] ?? null, $payload['library']['names'] ?? null], JSON_UNESCAPED_UNICODE));
$legacyBefore = $oldReader($base);
$editionKey = array_key_first(quranStoreOf($base)['editions']);

// Three areas changed in one draft: Quran availability, reading defaults, worship order and defaults.
$save(static fn (array $p): array => quranEditionAvailability($p, $editionKey, false));
$save(static fn (array $p): array => defaultsSetSimple($p, 'reading', defaultsReadingValidate(['fontSize' => '30'])));
$save(static fn (array $p): array => worshipReorder($p, 'group:morning', ['c', 'a', 'b']));
$save(static fn (array $p): array => worshipDefaultsSet($p, ['tasbih' => ['goal' => '99'], 'khatma' => ['pagesPerSession' => '10']]));
$areas = libraryM4Areas($draftNow(), $base);
sort($areas);
ma($areas === ['defaults', 'quran', 'worship'], 'the draft changes three areas of the library');
ma($published() === $base, 'saving changed nothing live');
marefused(fn () => $publish(''), 'معاينة');
$preview = libraryM4Preview($db, $owner, $T);
ma($preview['blockers'] === [] && strlen($preview['confirmation']['token'] ?? '') === 48, 'one preview, one confirmation for all three areas');
$previewAreas = $preview['areas'];
sort($previewAreas);
ma($previewAreas === ['defaults', 'quran', 'worship'], 'the preview shows every area');
foreach (['worship', 'quran', 'defaults'] as $key) ma(isset($preview[$key]) || isset($preview['parts']), "the preview carries the $key section");
ma($preview['publication']['allowed'] === true, 'publication is allowed for the combined change');
$needs = [];
foreach (['worship', 'defaults', 'quran'] as $key) foreach (($preview[$key]['releaseNeeds'] ?? []) as $n) $needs[$n] = true;
ma(isset($needs['zakat-presets']) || isset($needs['tasbih-khatma-defaults']) || isset($needs['reader-defaults']) || isset($needs['quran-edition-availability']), 'the preview says which parts wait for an app release');
// A change in ANY area after the preview invalidates it: one confirmation covers exactly what was shown.
$save(static fn (array $p): array => defaultsSetSimple($p, 'reading', defaultsReadingValidate(['fontSize' => '31'])));
marefused(fn () => $publish($preview['confirmation']['token']), 'تغيّر');
ma($published() === $base, 'the stale confirmation published nothing');
$preview = libraryM4Preview($db, $owner, $T + 1);

// An interrupted write: the publication record cannot be written, so nothing may become live and the confirmation must survive.
$db->exec('ALTER TABLE publications RENAME TO publications_down');
$interrupted = false;
try {
    $publish($preview['confirmation']['token']);
} catch (Throwable $error) {
    $interrupted = true;
}
$db->exec('ALTER TABLE publications_down RENAME TO publications');
ma($interrupted, 'a write that cannot complete is refused');
ma($published() === $base, 'an interrupted write left the live content exactly as it was');
ma((int) $db->query('SELECT COUNT(*) FROM publications')->fetchColumn() === 0, 'and recorded no publication');
$publish($preview['confirmation']['token']);
$live = $published();
ma($live['adhkar']['daily']['groups'][0]['entries'] === ['c', 'a', 'b'], 'after the write works again the same confirmation publishes: the order is live');
ma($oldReader($live) === $legacyBefore, 'everything an installed reader reads is byte for byte what it was (order is a position, not a rewrite)');
ma($live['adhkar']['daily']['entries'] === $base['adhkar']['daily']['entries'], 'entries, ids and references are untouched');
$feed = libraryPublicPayload($db, $live);
ma(($feed['library']['worship']['defaults']['tasbih']['goal'] ?? null) === 99 && ($feed['library']['defaults']['reading']['fontSize'] ?? null) === 31, 'the feed carries the new defaults for the readers that understand them');
ma(!isset($feed['library']['worship']['reviews']) && !isset($feed['library']['worship']['history']), 'and never the private review state');
ma((int) $db->query('SELECT COUNT(*) FROM publications')->fetchColumn() === 1, 'one publication is recorded');

// Rollback: put the earlier content back through the same gate; the reader-visible bytes are the original ones again.
$restore = $base;
$db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode($restore)]);
$back = libraryM4Preview($db, $owner, $T + 2);
ma($back['confirmation'] !== null && $back['blockers'] === [], 'a rollback is previewed like any other publication');
$publish($back['confirmation']['token']);
$after = $published();
ma($oldReader($after) === $legacyBefore && $after['adhkar']['daily']['groups'] === $base['adhkar']['daily']['groups'], 'after the rollback the content is the original');
$feedBack = libraryPublicPayload($db, $after);
ma(!isset($feedBack['library']['worship']) && !isset($feedBack['library']['defaults']) && !isset($feedBack['library']['quran']), 'and no M4 key is left in the feed');

// Another editor's change between preview and publication is a conflict, not a silent overwrite.
$save(static fn (array $p): array => worshipReorder($p, 'group:morning', ['b', 'a', 'c']));
$conflict = libraryM4Preview($db, $owner, $T + 3);
$db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode(worshipReorder($draftNow(), 'group:morning', ['a', 'c', 'b']))]);
marefused(fn () => $publish($conflict['confirmation']['token']), 'تغيّر');
ma($published()['adhkar']['daily']['groups'][0]['entries'] === ['a', 'b', 'c'], 'the conflicting edit published nothing');

// ---- 3. M3 and M4 do not touch each other; the signed pack is measured ---------------------------------------------------------------
$m3db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$m3owner = m4m3Prepare($m3db);
m4m3Publish($m3db, $m3owner, 'play', 'android', true);
$query = m4m3Query('play', 'android', 5);
$signedBefore = m3ConfigResponse($m3db, $query);
ma($signedBefore['status'] === 200, 'a real signed M3 release is served');
$bodyBefore = $signedBefore['body'];
// An M4 publication into the library of the same database leaves the signed pack byte for byte as it was.
$m3payload = json_decode((string) $m3db->query('SELECT draft FROM library')->fetchColumn(), true);
$m3payload['library']['worship'] = ['defaults' => ['tasbih' => ['goal' => 99]]];
$m3db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([json_encode($m3payload)]);
$signedMid = m3ConfigResponse($m3db, $query);
ma($signedMid['body'] === $bodyBefore && ($signedMid['headers']['ETag'] ?? '') === ($signedBefore['headers']['ETag'] ?? 'x'), 'an M4 draft or publication leaves the signed M3 pack and its ETag unchanged');
ma(m3ConfigResponse($m3db, $query, $signedBefore['headers']['ETag'])['status'] === 304, 'and a conditional request still gets 304');
$pack = json_decode($bodyBefore, true);
$collect = static function (mixed $node) use (&$collect): array {
    if (!is_array($node)) return [];
    $keys = [];
    foreach ($node as $k => $v) { if (is_string($k)) $keys[$k] = true; $keys += $collect($v); }
    return $keys;
};
$packKeys = $collect($pack);
foreach (['reciterDetails', 'proposals', 'perGram', 'maxAgeDays', 'pagesPerSession', 'hijriAdjust', 'reviews', 'history', 'dailyDuas', 'duas', 'reciters', 'translations', 'editions'] as $k) ma(!isset($packKeys[$k]), "the signed pack has no M4 content key '$k' (its library, adhkar and zakat words are navigation and switch names)");
ma(!str_contains($bodyBefore, 'Maher') && !str_contains($bodyBefore, 'Dhikr a') && !str_contains($bodyBefore, '"goal":99'), 'and none of the M4 values written in this test');
// And the other way round: a new signed M3 release (a switch change) does not touch the M4 content of the library.
$libraryBefore = (string) $m3db->query('SELECT draft FROM library')->fetchColumn();
m4m3Publish($m3db, $m3owner, 'play', 'android', false);
ma((string) $m3db->query('SELECT draft FROM library')->fetchColumn() === $libraryBefore, 'a new M3 release leaves the library draft (M4 content) byte for byte as it was');
// The signed pack against the REQ-142 decision: signed partial deltas wait for M5 or the first verified payload above 256 KiB.
$limit = 256 * 1024;
$size = strlen($bodyBefore);
ma($size > 0 && $size < $limit, 'the signed pack is ' . $size . ' bytes, under the 256 KiB the decision names (' . round($size / $limit * 100, 1) . '%)');
fwrite(STDERR, 'signed-pack-bytes=' . $size . ' limit=' . $limit . ' ratio=' . round($size / $limit * 100, 2) . "%\n");

echo "m4 acceptance (M4-08: matrix, combined publication, M3 independence, signed pack size): all checks passed\n";
