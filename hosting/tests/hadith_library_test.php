<?php
declare(strict_types=1);
// Hadith Library: the empty-package root cause, the package guards, the published-only online feeds and the pipeline report.
// Everything here is a synthetic fixture (a 42-record "Nawawi-like" book); no real religious record is read, saved or published.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-feed.php';
require_once __DIR__ . '/../admin/hadith-pipeline.php';

const FIXTURE_BOOK = 'nawawi-40';

/** A published source, topic, book and chapter; hadith records are added by the caller. */
function lbook(PDO $db, int $expected = 42): void
{
    hadithSave($db, 'source', hsource(), 0, 'user:1');
    hpublish($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic'], 'sortOrder' => 1]);
    hpublish($db, 'book', hbook(FIXTURE_BOOK, ['title' => ['ar' => 'الأربعون النووية (اختبار)', 'en' => 'Forty Hadith (fixture)'],
        'author' => ['ar' => 'مؤلف اختبار', 'en' => 'Fixture author'], 'expectedCount' => $expected]));
    hpublish($db, 'chapter', ['id' => FIXTURE_BOOK . '-k1', 'bookId' => FIXTURE_BOOK, 'parentId' => null, 'title' => ['ar' => 'باب أول', 'en' => 'Chapter one'], 'sortOrder' => 1]);
}

function lhadith(int $n, bool $publish): void
{
    global $db;
    $body = hhadith("mh:nawawi-$n", ['legacyId' => null, 'title' => ['ar' => "حديث رقم $n", 'en' => "Hadith $n"],
        'text' => ['ar' => "إنما الأعمال بالنيات رقم $n", 'en' => "Actions are by intentions number $n"],
        'entries' => [['bookId' => FIXTURE_BOOK, 'chapterId' => $n <= 20 ? FIXTURE_BOOK . '-k1' : null, 'number' => (string) $n, 'order' => $n, 'edition' => '']]]);
    $publish ? hpublish($db, 'hadith', $body) : hadithSave($db, 'hadith', $body, 0, 'user:1');
}

$reviewer = huser('reviewer');

// 1. ROOT CAUSE: a published book with NO published hadiths used to produce, list and serve a metadata-only package (about 327 bytes).
$db = hdb();
lbook($db);
for ($i = 1; $i <= 3; $i++) lhadith($i, false);
$result = hadithBuildPackages($db, $reviewer);
hcheck($result['built'] === [], 'an empty book must not be built');
hcheck(isset($result['errors'][FIXTURE_BOOK]) && str_contains($result['errors'][FIXTURE_BOOK][0], 'no published hadiths'), 'the refusal must say why');
hcheck((int) $db->query('SELECT COUNT(*) FROM hadith_packages')->fetchColumn() === 0, 'nothing is stored for an empty book');
hcheck(hadithManifest($db)['packages'] === [], 'the manifest lists no empty package');
hcheck(hadithPackageRow($db, FIXTURE_BOOK, '0.0.1') === null, 'an empty package cannot be served');
$pipeline = hadithPipeline($db);
hcheck(in_array('published_without_hadiths', array_column($pipeline['warnings'], 'code'), true), 'the dashboard warns about a published book without published hadiths');
hcheck($pipeline['books'][0]['imported'] === 3 && $pipeline['books'][0]['published'] === 0 && $pipeline['books'][0]['package'] === null, 'imported and published are counted apart');
$plan = hadithPackagePlan($db);
hcheck($plan[0]['action'] === 'blocked' && $plan[0]['reasons'] !== [], 'the plan shows the book as blocked and why');
hcheck(hadithFeedBooks($db)['books'] === [], 'the online catalogue hides a book with no published hadith');
hcheck(hadithFeedBook($db, FIXTURE_BOOK) === null, 'the online book page does not exist until a hadith is published');

// 2. A package that an OLD server stored (metadata only) is invalidated by the migration and never offered.
$legacy = hdb();
$empty = gzencode(json_encode(['kind' => 'hadith_package', 'package' => ['id' => FIXTURE_BOOK, 'version' => '0.0.1'], 'hadiths' => [], 'entries' => [], 'chapters' => []]), 9);
hadithSave($legacy, 'source', hsource(), 0, 'user:1');
hpublish($legacy, 'book', hbook(FIXTURE_BOOK));
$legacy->prepare('INSERT INTO hadith_packages(id,version,sha256,bytes,body,content_hash,hadith_count,built_by,built_at) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([FIXTURE_BOOK, '0.0.1', hash('sha256', $empty), strlen($empty), $empty, 'x', 5, 'user:1', time()]);
hadithPackageMigrate($legacy);
hcheck((int) $legacy->query('SELECT valid FROM hadith_packages')->fetchColumn() === 0, 'an old empty package is marked invalid by the migration');
hcheck((int) $legacy->query('SELECT hadith_count FROM hadith_packages')->fetchColumn() === 0, 'the real count replaces the claimed one');
hcheck(hadithManifest($legacy)['packages'] === [], 'an old empty package is not listed');
hcheck(hadithPackageRow($legacy, FIXTURE_BOOK, '0.0.1') === null, 'an old empty package is not served');
hcheck(hadithPipeline($legacy)['books'][0]['invalidPackages'] === 1, 'the dashboard counts the hidden invalid package');
hadithPackageMigrate($legacy);
hcheck((int) $legacy->query('SELECT COUNT(*) FROM hadith_migrations WHERE version = 3')->fetchColumn() === 1, 'the migration runs once');

// 3. The 42-record fixture: 30 published, 12 still drafts. Only the 30 are ever offered; counts and size are real.
$db = hdb();
lbook($db);
for ($i = 1; $i <= 42; $i++) lhadith($i, $i <= 30);
$before = $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind = 'hadith'")->fetchColumn();
hcheck((int) $before === 42, 'all 42 records are imported');
$result = hadithBuildPackages($db, $reviewer);
hcheck(count($result['built']) === 1 && $result['built'][0]['hadiths'] === 30 && $result['errors'] === [], 'one package of the 30 published hadiths is built');
$manifest = hadithManifest($db)['packages'];
hcheck(count($manifest) === 1 && $manifest[0]['hadithCount'] === 30 && $manifest[0]['entryCount'] === 30 && $manifest[0]['chapterCount'] === 1, 'the manifest carries the real counts');
hcheck($manifest[0]['bytes'] > 1500, 'the package is no longer a few hundred bytes (' . $manifest[0]['bytes'] . ')');
$row = hadithPackageRow($db, FIXTURE_BOOK, $manifest[0]['version']);
hcheck($row !== null && hash('sha256', (string) $row['body']) === $manifest[0]['sha256'] && strlen((string) $row['body']) === $manifest[0]['bytes'], 'the manifest checksum and size match the file');
$package = json_decode((string) gzdecode((string) $row['body']), true);
hcheck(count($package['hadiths']) === 30 && $package['package']['counts']['hadiths'] === 30, 'the file itself holds 30 hadiths and says so');
$stable = array_column($package['hadiths'], 'stableId');
hcheck(!in_array('mh:nawawi-31', $stable, true) && in_array('mh:nawawi-30', $stable, true), 'drafts are never packaged');
$again = hadithBuildPackages($db, $reviewer);
hcheck($again['built'] === [] && $again['unchanged'] === [FIXTURE_BOOK], 'rebuilding without a change creates no new version');
$pipeline = hadithPipeline($db)['books'][0];
hcheck($pipeline['imported'] === 42 && $pipeline['drafts'] === 12 && $pipeline['published'] === 30 && $pipeline['package']['hadiths'] === 30, 'the dashboard keeps each stage apart');
hcheck(hadithPackagePlan($db)[0]['action'] === 'unchanged', 'the plan says nothing would change');
// the reviewer now publishes the existing draft (an immutable revision is approved as it is, never rewritten)
$rev = (int) hadithItem($db, 'hadith', 'mh:nawawi-31')['revision'];
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'hadith', 'mh:nawawi-31', $step, $rev);
hcheck(hadithPackagePlan($db)[0]['action'] === 'build', 'after one more hadith is published the plan says a new version would be built');
hcheck(in_array('package_out_of_date', array_column(hadithPipeline($db)['warnings'], 'code'), true), 'the dashboard flags the out-of-date package');
$next = hadithBuildPackages($db, $reviewer);
hcheck($next['built'][0]['hadiths'] === 31 && hadithManifest($db)['packages'][0]['version'] !== $manifest[0]['version'], 'the new version holds 31 and replaces the old one in the manifest');
$oldRow = hadithPackageRow($db, FIXTURE_BOOK, $manifest[0]['version']);
hcheck($oldRow !== null, 'the previous version stays downloadable so a half-finished update can resume or roll back');

// 4. Online feeds: published only, drafts never leak, Arabic search ignores diacritics and letter variants.
$books = hadithFeedBooks($db)['books'];
hcheck(count($books) === 1 && $books[0]['hadithCount'] === 31 && $books[0]['chapterCount'] === 1, 'the catalogue shows the real published count');
$entries = hadithFeedEntries($db, FIXTURE_BOOK, null, 0, 100);
hcheck($entries['total'] === 31 && count($entries['entries']) === 31, 'the table of contents lists published hadiths only');
hcheck(hadithFeedEntries($db, FIXTURE_BOOK, FIXTURE_BOOK . '-k1', 0, 100)['total'] === 20, 'a chapter lists only its own hadiths');
hcheck(hadithFeedRecord($db, 'mh:nawawi-40') === null && hadithFeedRecord($db, 'mh:nawawi-5') !== null, 'a draft hadith has no online record; a published one has');
$daily = hadithFeedDailyIds($db)['ids'];
hcheck(count($daily) === 31 && in_array('mh:nawawi-31', $daily, true) && !in_array('mh:nawawi-32', $daily, true), 'the daily pool only includes published hadiths');
$page = hadithFeedEntries($db, FIXTURE_BOOK, null, 30, 10);
hcheck(count($page['entries']) === 1, 'paging works at the end of the list');
hcheck(hadithFeedSearch($db, 'الأعمال بالنِّيَّات', null, 0, 50)['total'] === 31, 'diacritics do not stop a match');
hcheck(hadithFeedSearch($db, 'إنما الاعمال', null, 0, 5)['total'] === 31, 'hamza variants do not stop a match');
hcheck(hadithFeedSearch($db, 'intentions number 7', null, 0, 5)['total'] >= 1, 'English search works');
hcheck(hadithFeedSearch($db, '40', null, 0, 5)['total'] === 0, 'a draft number finds nothing');
hcheck(hadithFeedSearch($db, 'حديث رقم 12', FIXTURE_BOOK, 0, 5)['hits'][0]['stableId'] === 'mh:nawawi-12', 'searching by title and number finds the record');
hcheck(hadithFeedSearch($db, 'x', null, 0, 5) !== null, 'a one-letter query does not fail');
hcheck(hadithFeedSearch($db, 'a', null, 0, 500) === null, 'an oversized page is refused');

// A hadith that is withdrawn disappears from the online feed on the next read.
hadithTransition($db, $reviewer, 'hadith', 'mh:nawawi-5', 'archive', (int) hadithItem($db, 'hadith', 'mh:nawawi-5')['revision']);
hcheck(hadithFeedRecord($db, 'mh:nawawi-5') === null && hadithFeedEntries($db, FIXTURE_BOOK, null, 0, 100)['total'] === 30, 'an unpublished hadith leaves the online feed');
hcheck(!in_array('mh:nawawi-5', hadithFeedDailyIds($db)['ids'], true), 'an archived record leaves the daily pool');

// The feed answers: ETag, 304, 404.
$ok = hadithFeedResponse(hadithFeedBooks($db), null);
hcheck($ok['status'] === 200 && isset($ok['headers']['ETag']), 'the catalogue has an ETag');
hcheck(hadithFeedResponse(hadithFeedBooks($db), $ok['headers']['ETag'])['status'] === 304, 'a matching ETag gives 304');
hcheck(hadithFeedResponse(null, null)['status'] === 404, 'a missing record gives 404');
$json = $ok['body'] . json_encode($entries) . json_encode(hadithFeedRecord($db, 'mh:nawawi-6'));
hcheck(!str_contains($json, 'mh:nawawi-35') && !str_contains($json, 'mh:nawawi-41'), 'no draft identifier appears in any feed answer');

// 5. A book the owner hides is neither listed, readable online, nor downloadable; its content is untouched.
$id = hadithItem($db, 'book', FIXTURE_BOOK);
$saved = hadithSave($db, 'book', hbook(FIXTURE_BOOK, ['title' => ['ar' => 'الأربعون النووية (اختبار)', 'en' => 'Forty Hadith (fixture)'],
    'author' => ['ar' => 'مؤلف اختبار', 'en' => 'Fixture author'], 'expectedCount' => 42, 'visibility' => 'hidden']), (int) $id['revision'], 'user:1');
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'book', FIXTURE_BOOK, $step, $saved['revision']);
hcheck(hadithFeedBooks($db)['books'] === [], 'a hidden book leaves the online catalogue');
hcheck(hadithFeedDailyIds($db)['ids'] === [], 'a hidden book leaves the daily pool');
hcheck(hadithFeedBook($db, FIXTURE_BOOK) === null && hadithFeedEntries($db, FIXTURE_BOOK, null, 0, 10) === null, 'a hidden book cannot be read online');
hcheck(hadithManifest($db)['packages'] === [], 'a hidden book is not offered for download');
hcheck(hadithPackageRow($db, FIXTURE_BOOK, $next['built'][0]['version']) === null, 'a hidden book cannot be downloaded even by address');

// 6. The original content and the editorial records are never touched by building, syncing or reading.
$db = hdb();
lbook($db);
for ($i = 1; $i <= 5; $i++) lhadith($i, true);
$snapshot = static fn (): string => hash('sha256', json_encode([
    $db->query('SELECT * FROM hadith_revisions ORDER BY kind, id, revision')->fetchAll(),
    $db->query('SELECT * FROM hadith_items ORDER BY kind, id')->fetchAll(),
    $db->query('SELECT name FROM sqlite_master WHERE name LIKE "hadith_review%" ORDER BY name')->fetchAll(),
]));
hadithReviewMigrate($db);
$reviews = static fn (): string => hash('sha256', json_encode($db->query('SELECT * FROM hadith_reviews')->fetchAll()));
$before = [$snapshot(), $reviews()];
hadithBuildPackages($db, $reviewer);
hadithFeedBooks($db);
hadithFeedSearch($db, 'الأعمال', null, 0, 10);
hadithPipeline($db);
hadithPackagePlan($db);
hcheck($before === [$snapshot(), $reviews()], 'building, syncing, searching and reporting never change a hadith revision or an editorial review');

// Eligible records from two visible books enter the pool once, even if shared.
hpublish($db, 'book', hbook('second-book'));
$entry = ['bookId' => 'second-book', 'number' => '1', 'order' => 1];
hpublish($db, 'hadith', hhadith('mh:shared', ['entries' => [
    ['bookId' => FIXTURE_BOOK, 'number' => '6', 'order' => 6], $entry,
]]));
hadithSave($db, 'source', hsource('second-source'), 0, 'user:1');
hpublish($db, 'hadith', hhadith('mh:second-only', [
    'entries' => [array_replace($entry, ['number' => '2', 'order' => 2])],
    'sources' => ['text' => 'second-source', 'translation' => 'second-source', 'explanation' => 'test-source'],
]));
$daily = hadithFeedDailyIds($db)['ids'];
hcheck(count($daily) === 7 && in_array('mh:second-only', $daily, true), 'the daily pool includes both books and deduplicates shared records');
$sourceRevision = (int) hadithItem($db, 'source', 'second-source')['revision'];
hadithSave($db, 'source', hsource('second-source', 'restricted'), $sourceRevision, 'user:1');
hcheck(!in_array('mh:second-only', hadithFeedDailyIds($db)['ids'], true), 'a source that loses redistribution rights leaves the daily pool');

// 7. Concurrent migration safety: two connections to one file migrate together without duplicate work or errors.
$file = tempnam(sys_get_temp_dir(), 'hl');
$a = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$b = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$a->exec('PRAGMA busy_timeout = 5000');
$b->exec('PRAGMA busy_timeout = 5000');
hadithPackageMigrate($a);
hadithPackageMigrate($b);
hadithFeedMigrate($a);
hadithFeedMigrate($b);
hcheck((int) $a->query('SELECT COUNT(*) FROM hadith_migrations WHERE version = 3')->fetchColumn() === 1, 'the package migration is recorded once');
hcheck((int) $a->query('SELECT COUNT(*) FROM hadith_migrations WHERE version = 4')->fetchColumn() === 1, 'the feed migration is recorded once');
unset($a, $b);
@unlink($file);

echo "hadith library: ok\n";
