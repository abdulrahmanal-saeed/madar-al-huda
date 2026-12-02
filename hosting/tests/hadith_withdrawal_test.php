<?php
declare(strict_types=1);
// Draft information never leaks, and content that stops being publishable (unpublished, archived, a source that stops allowing redistribution,
// a hidden book or library section) stops reaching users from EVERY public path: counts, entries, search, records, relationships and packages.
// Synthetic data only.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-feed.php';
require_once __DIR__ . '/../admin/hadith-pipeline.php';

$db = hdb();
$reviewer = huser('reviewer');
$title = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];

// The library: the PUBLISHED article is called "Published title"; the DRAFT one has been renamed to something secret.
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$payload = static fn (string $articleTitle, bool $articlesVisible = true): array => ['library' => ['articles' => [['id' => 'article-1', 'title' => $title($articleTitle, $articleTitle)]]],
    'appearance' => ['sections' => [['id' => 'articles', 'kind' => 'builtin', 'visible' => $articlesVisible]]]];
$setLibrary = static function (array $published, array $draft) use ($db): void {
    $db->exec('DELETE FROM library');
    $db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($draft), json_encode($published)]);
};
$setLibrary($payload('Published title'), $payload('SECRET DRAFT TITLE'));

hadithSave($db, 'source', hsource('test-source', 'allowed', 'allowed'), 0, 'user:1');
hadithSave($db, 'source', hsource('other-source', 'allowed', 'allowed'), 0, 'user:1');
hpublish($db, 'topic', ['id' => 'topic-1', 'title' => $title('موضوع', 'Topic'), 'sortOrder' => 1]);
hpublish($db, 'book', hbook('wd-book', ['expectedCount' => 2]));
$entry = static fn (int $n): array => [['bookId' => 'wd-book', 'chapterId' => null, 'number' => (string) $n, 'order' => $n, 'edition' => '']];
hpublish($db, 'hadith', hhadith('mh:wd-1', ['title' => $title('عنوان منشور ١', 'Published one'), 'entries' => $entry(1)]));
$second = hhadith('mh:wd-2', ['title' => $title('عنوان منشور ٢', 'Published two'), 'text' => $title('نص ثان منشور', 'Second published text'), 'entries' => $entry(2)]);
$second['sources'] = ['text' => 'other-source', 'translation' => 'other-source', 'explanation' => 'other-source'];
$second['benefits'][0]['sourceId'] = 'other-source';
$second['words'][0]['sourceId'] = 'other-source';
hpublish($db, 'hadith', $second);

$rel = static function (array $record) use ($db, $reviewer): string {
    $record['id'] = hadithRelationshipId($record['sourceHadithId'], $record['targetType'], $record['targetId'], $record['relationType']);
    hpublish($db, 'relationship', $record);
    return $record['id'];
};
$base = ['sourceHadithId' => 'mh:wd-1', 'description' => $title('وصف', 'Description'), 'evidence' => [['sourceId' => 'test-source', 'reference' => 'Ref', 'note' => $title('', '')]]];
$toHadith = $rel($base + ['targetType' => 'hadith', 'targetId' => 'mh:wd-2', 'relationType' => 'related_narration']);
$toArticle = $rel($base + ['targetType' => 'article', 'targetId' => 'article-1', 'relationType' => 'thematic']);

$labels = static function (array $relationships): array {
    $out = [];
    foreach ($relationships as $r) $out[$r['targetType']] = $r['targetLabel']['en'] ?? null;
    ksort($out);
    return $out;
};
$count = static fn (): int => hadithFeedBooks($GLOBALS['db'])['books'][0]['hadithCount'] ?? 0;

// 1. DRAFT LEAKAGE: a draft edit of the target hadith, or a renamed draft article, is never visible through a published link.
$before = hadithFeedRecord($db, 'mh:wd-1');
hcheck($labels($before['relationships']) === ['article' => 'Published title', 'hadith' => 'Published two'], 'labels come from what is published');
$rev = (int) hadithItem($db, 'hadith', 'mh:wd-2')['revision'];
$edited = $second;
$edited['title'] = $title('عنوان مسودة سري', 'SECRET DRAFT HADITH TITLE');
$edited['text'] = $title('نص مسودة سري', 'SECRET DRAFT TEXT');
hadithSave($db, 'hadith', $edited, $rev, 'user:1');
$after = hadithFeedRecord($db, 'mh:wd-1');
hcheck($labels($after['relationships']) === ['article' => 'Published title', 'hadith' => 'Published two'], 'a draft edit changes no label');
hcheck(!str_contains(json_encode($after, JSON_UNESCAPED_UNICODE), 'SECRET') && !str_contains(json_encode(hadithFeedRecord($db, 'mh:wd-2'), JSON_UNESCAPED_UNICODE), 'SECRET'), 'no draft wording in the records');
hcheck(!str_contains(json_encode(hadithFeedSearch($db, 'SECRET', null, 0, 20)), 'wd-'), 'draft wording is not searchable');
hcheck(hadithFeedRecord($db, 'mh:wd-2')['hadiths'][0]['updatedAt'] === hadithFeedRecord($db, 'mh:wd-2')['hadiths'][0]['updatedAt'] && hadithFeedRecord($db, 'mh:wd-2')['hadiths'][0]['text']['en'] === 'Second published text', 'the record is the published revision');
$built = hadithBuildPackages($db, $reviewer);
hcheck($built['errors'] === [] && $built['built'][0]['hadiths'] === 2, 'the book builds');
$version = $built['built'][0]['version'];
$package = json_decode((string) gzdecode((string) hadithPackageRow($db, 'wd-book', $version)['body']), true);
hcheck(!str_contains(json_encode($package, JSON_UNESCAPED_UNICODE), 'SECRET'), 'no draft wording in the package');
hcheck($labels($package['relationships']) === ['article' => 'Published title', 'hadith' => 'Published two'], 'package labels are the published ones');

// 2. EVERY public path agrees on what is eligible.
$paths = static function () use ($db, $version): array {
    $books = hadithFeedBooks($db)['books'];
    $entries = hadithFeedEntries($db, 'wd-book', null, 0, 50);
    return ['count' => $books[0]['hadithCount'] ?? 0, 'entries' => $entries['total'] ?? 0, 'search' => hadithFeedSearch($db, 'published', null, 0, 20)['total'] ?? 0,
        'record2' => hadithFeedRecord($db, 'mh:wd-2') !== null, 'links' => count(hadithFeedRecord($db, 'mh:wd-1')['relationships'] ?? []),
        'listed' => count(hadithManifest($db)['packages']), 'served' => hadithPackageRow($db, 'wd-book', $version) !== null];
};
hcheck($paths() === ['count' => 2, 'entries' => 2, 'search' => 2, 'record2' => true, 'links' => 2, 'listed' => 1, 'served' => true], 'baseline: everything is available');

// A source stops allowing redistribution: the second hadith leaves every path at once, and the package built earlier is withdrawn.
$sourceRev = (int) hadithItem($db, 'source', 'other-source')['revision'];
hadithSave($db, 'source', hsource('other-source', 'restricted', 'allowed'), $sourceRev, 'user:1');
hcheck($paths() === ['count' => 1, 'entries' => 1, 'search' => 1, 'record2' => false, 'links' => 1, 'listed' => 0, 'served' => false], 'a rights change withdraws the hadith everywhere');
$manifest = hadithManifest($db);
hcheck($manifest['withdrawn'] === [['id' => 'wd-book', 'version' => $version, 'reason' => 'rights_changed']], 'the manifest says why (so an installed copy can be removed)');
$pipeline = hadithPipeline($db);
hcheck(array_intersect(['package_withdrawn', 'rights_blocked'], array_column($pipeline['warnings'], 'code')) === ['package_withdrawn', 'rights_blocked'] || count(array_intersect(['package_withdrawn', 'rights_blocked'], array_column($pipeline['warnings'], 'code'))) === 2, 'the dashboard warns');
hcheck($labels(hadithFeedRecord($db, 'mh:wd-1')['relationships']) === ['article' => 'Published title'], 'a link to a hadith that is no longer eligible is not shown');
hcheck(hadithBuildPackages($db, $reviewer)['errors']['wd-book'] !== [] , 'and a rebuild is refused until the right is fixed');
// The right comes back: the same package is eligible again (judged by what is true now).
$sourceRev = (int) hadithItem($db, 'source', 'other-source')['revision'];
hadithSave($db, 'source', hsource('other-source', 'allowed', 'allowed'), $sourceRev, 'user:1');
hcheck($paths() === ['count' => 2, 'entries' => 2, 'search' => 2, 'record2' => true, 'links' => 2, 'listed' => 1, 'served' => true], 'a restored right restores everything');

// A relationship whose EVIDENCE cites a source that no longer allows redistribution is not shown.
$sourceRev = (int) hadithItem($db, 'source', 'test-source')['revision'];
hadithSave($db, 'source', hsource('test-source', 'unknown', 'allowed'), $sourceRev, 'user:1');
hcheck($paths() === ['count' => 1, 'entries' => 1, 'search' => 1, 'record2' => true, 'links' => 0, 'listed' => 0, 'served' => false] && hadithManifest($db)['withdrawn'][0]['reason'] === 'rights_changed', 'when the first hadith\'s source is withdrawn only it leaves (and its links); the package is withdrawn');
$sourceRev = (int) hadithItem($db, 'source', 'test-source')['revision'];
hadithSave($db, 'source', hsource('test-source', 'allowed', 'allowed'), $sourceRev, 'user:1');
hcheck($paths()['count'] === 2 && $paths()['served'] === true, 'and returns with the right');

// A library section the owner hides takes the links into it away (and shows them again when it is visible).
$setLibrary($payload('Published title', false), $payload('SECRET DRAFT TITLE', false));
hcheck(array_keys($labels(hadithFeedRecord($db, 'mh:wd-1')['relationships'])) === ['hadith'], 'a hidden library section is not a place a published link may lead to');
$setLibrary($payload('Published title'), $payload('SECRET DRAFT TITLE'));
hcheck(array_keys($labels(hadithFeedRecord($db, 'mh:wd-1')['relationships'])) === ['article', 'hadith'], 'visible again, the link is back');

// 3. WITHDRAWAL: unpublishing (archiving) a hadith withdraws every package that holds it, old versions included.
hadithTransition($db, $reviewer, 'hadith', 'mh:wd-2', 'archive', (int) hadithItem($db, 'hadith', 'mh:wd-2')['revision'], 'withdrawn for review');
hcheck($paths() === ['count' => 1, 'entries' => 1, 'search' => 1, 'record2' => false, 'links' => 1, 'listed' => 0, 'served' => false], 'an unpublished hadith leaves every path');
hcheck(hadithManifest($db)['withdrawn'][0]['reason'] === 'hadith_withdrawn', 'the reason is hadith_withdrawn');
$rebuilt = hadithBuildPackages($db, $reviewer);
hcheck(count($rebuilt['built']) === 1 && $rebuilt['built'][0]['hadiths'] === 1, 'a controlled rebuild produces a package without it');
$newVersion = $rebuilt['built'][0]['version'];
hcheck(hadithManifest($db)['packages'][0]['version'] === $newVersion && hadithManifest($db)['withdrawn'] === [], 'the new package is listed and nothing is withdrawn');
hcheck(hadithPackageRow($db, 'wd-book', $version) === null && hadithPackageRow($db, 'wd-book', $newVersion) !== null, 'the old file stays unreachable even by its exact address');
$resp = hadithPackageResponse(hadithPackageRow($db, 'wd-book', $newVersion), null);
hcheck(str_contains($resp['headers']['Cache-Control'], 'no-cache') && !str_contains($resp['headers']['Cache-Control'], 'immutable'), 'a downloadable package can be revoked, so caches must revalidate');

// A hidden book, and an unpublished book, are withdrawn too.
$bookRev = (int) hadithItem($db, 'book', 'wd-book')['revision'];
$hidden = hadithSave($db, 'book', hbook('wd-book', ['expectedCount' => 2, 'visibility' => 'hidden']), $bookRev, 'user:1');
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'book', 'wd-book', $step, $hidden['revision']);
hcheck($paths()['listed'] === 0 && hadithManifest($db)['withdrawn'][0]['reason'] === 'book_unavailable' && hadithFeedBooks($db)['books'] === [], 'a hidden book is withdrawn everywhere');

hadithTransition($db, $reviewer, 'book', 'wd-book', 'archive', (int) hadithItem($db, 'book', 'wd-book')['revision'], 'withdrawn');
hcheck(hadithFeedBooks($db)['books'] === [] && hadithFeedRecord($db, 'mh:wd-1') === null, 'an unpublished book serves nothing');

// The legacy-row migration fills members from the stored file for packages built before this existed.
$legacy = hdb();
hadithSave($legacy, 'source', hsource('test-source', 'allowed', 'allowed'), 0, 'user:1');
hpublish($legacy, 'topic', ['id' => 'topic-1', 'title' => $title('موضوع', 'Topic'), 'sortOrder' => 1]);
hpublish($legacy, 'book', hbook('lg-book'));
hpublish($legacy, 'hadith', hhadith('mh:lg-1', ['entries' => [['bookId' => 'lg-book', 'chapterId' => null, 'number' => '1', 'order' => 1, 'edition' => '']]]));
$built = hadithBuildPackages($legacy, $reviewer);
$legacy->exec('DELETE FROM hadith_package_members');
$legacy->exec('UPDATE hadith_packages SET members_ready = 0, source_ids = \'[]\'');
$fresh = new PDO('sqlite::memory:');
unset($fresh);
// A new connection to the same data would run the ensure step; here the step is called directly.
hadithPackageEnsureMembers($legacy);
hcheck((int) $legacy->query('SELECT COUNT(*) FROM hadith_package_members')->fetchColumn() === 1 && json_decode((string) $legacy->query('SELECT source_ids FROM hadith_packages')->fetchColumn()) === ['test-source'], 'old packages get their members and sources from the stored file');
hcheck(count(hadithManifest($legacy)['packages']) === 1, 'and stay listed while eligible');

echo "hadith withdrawal checks passed\n";
