<?php
declare(strict_types=1);

use Madar\PublicWeb\{Registry, Renderer, Seo, Sitemap};
use Madar\PublicWeb\Catalog\{CatalogEntry, PublishedLibrary, ReviewedCatalog, TanzilQuran, WebApprovals};

require __DIR__ . '/../public-web/src/bootstrap.php';
require __DIR__ . '/../public-web/src/Renderer.php';
require __DIR__ . '/../public-web/src/Catalog/ReviewedCatalog.php';
require __DIR__ . '/../public-web/src/Catalog/PublishedLibrary.php';
require __DIR__ . '/../public-web/src/Catalog/TanzilQuran.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function pair(string $ar, string $en): array
{
    return ['ar' => $ar, 'en' => $en];
}

function decision(string $feature, CatalogEntry $entry): array
{
    return [
        'state' => 'approved',
        'sha256' => $entry->digest($feature),
        'reviewReference' => 'private fixture review',
        'webRightsReference' => 'private fixture rights decision',
    ];
}

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, published TEXT, draft TEXT NOT NULL)');
$statement = $db->prepare('INSERT INTO library (id, draft) VALUES (1, ?)');
$adhkar = [
    'id' => 'fixture-dhikr',
    'title' => pair('عنوان اختباري', 'Fixture heading'),
    'wording' => pair('عبارة تجريبية', 'Synthetic body'),
    'source' => pair('مصدر اختباري', 'Fixture source'),
    'repeat' => [['count' => 3, 'unit' => 'step']],
    'privateNotes' => 'private fixture review notes',
];
$name = [
    'id' => 'fixture-name',
    'title' => pair('عنوان للاختبار', 'Fixture name'),
    'vocalized' => 'عُنوان للاختبار',
    'body' => pair('تعريف تجريبي', 'Synthetic definition'),
    'evidence' => pair('دليل اختباري', 'Fixture evidence'),
    'source' => 'https://example.org/reference',
    'description' => pair('شرح اختباري', 'Synthetic explanation'),
    'privateNotes' => 'private fixture source notes',
];
$draft = ['adhkar' => ['daily' => ['entries' => [$adhkar]]], 'library' => ['names' => [$name]]];
$statement->execute([json_encode($draft, JSON_THROW_ON_ERROR)]);
check(iterator_to_array(PublishedLibrary::read($db)->adhkar()) === [], 'An unpublished draft leaked');

$snapshot = $draft;
$snapshot['adhkar']['daily']['entries'][] = array_replace($adhkar, ['id' => 'fixture-remote', 'hadith' => 1]);
$snapshot['adhkar']['daily']['entries'][] = array_replace($adhkar, ['id' => 'fixture-with-verses', 'quran' => [[1, 1, 1]]]);
$snapshot['adhkar']['daily']['entries'][] = array_replace($adhkar, ['id' => 'fixture-private', 'access' => 'private']);
$unsupportedAdhkar = [
    'fixture-null-hadith' => ['hadith' => null],
    'fixture-malformed-variants' => ['variants' => false],
    'fixture-malformed-verses' => ['quran' => '0'],
    'fixture-null-repeat' => ['repeat' => null],
    'fixture-too-many-steps' => ['repeat' => array_fill(0, 26, ['count' => 3, 'unit' => 'step'])],
    'fixture-too-long-unit' => ['repeat' => [['count' => 3, 'unit' => str_repeat('a', 121)]]],
];
foreach ($unsupportedAdhkar as $id => $fields) {
    $snapshot['adhkar']['daily']['entries'][] = array_replace($adhkar, ['id' => $id], $fields);
}
$snapshot['library']['names'][] = array_replace($name, ['id' => 'fixture-bad-source', 'source' => 'http://example.org/reference']);
$snapshot['library']['names'][] = array_replace($name, [
    'id' => 'fixture-ar-only',
    'evidence' => ['ar' => 'دليل اختباري'],
]);
$statement = $db->prepare('UPDATE library SET published = ? WHERE id = 1');
$statement->execute([json_encode($snapshot, JSON_THROW_ON_ERROR)]);
$published = PublishedLibrary::read($db);
$adhkarEntries = iterator_to_array($published->adhkar(), false);
$nameEntries = iterator_to_array($published->names(), false);
check(count($adhkarEntries) === 2, 'The first adapter only supports direct public wording');
check(array_map(fn (CatalogEntry $entry) => $entry->path('names-of-allah'), $nameEntries) === [
    '/ar/names-of-allah/fixture-name/', '/en/names-of-allah/fixture-name/', '/ar/names-of-allah/fixture-ar-only/',
], 'Names require a safe source link and evidence in the requested locale');

$quranFixture = new CatalogEntry('1', 'ar', 'عنوان تجريبي', 'وصف تجريبي', ['نص تجريبي'], ['مصدر تجريبي']);
$registry = new Registry();
foreach (['quran' => [$quranFixture], 'adhkar' => $adhkarEntries, 'names-of-allah' => $nameEntries] as $feature => $entries) {
    ReviewedCatalog::register($registry, $feature, $entries, new WebApprovals([]));
}
check($registry->features() === [], 'App publication or validated source alone must not create public routes');

$approvals = [
    'quran' => ['ar' => ['1' => decision('quran', $quranFixture)]],
    'adhkar' => [
        'ar' => ['fixture-dhikr' => decision('adhkar', $adhkarEntries[0])],
        'en' => ['fixture-dhikr' => decision('adhkar', $adhkarEntries[1])],
    ],
    'names-of-allah' => [
        'ar' => ['fixture-name' => decision('names-of-allah', $nameEntries[0])],
        'en' => ['fixture-name' => decision('names-of-allah', $nameEntries[1])],
    ],
];
$grants = new WebApprovals($approvals);
ReviewedCatalog::register($registry, 'quran', [$quranFixture], $grants);
ReviewedCatalog::register($registry, 'adhkar', $published->adhkar(), $grants);
ReviewedCatalog::register($registry, 'names-of-allah', $published->names(), $grants);
$seo = new Seo($registry);
$sitemap = new Sitemap($registry, $seo);
check($seo->resolve('/ar/quran/1/')?->inSitemap() === true, 'Approved synthetic Arabic chapter should route and index');
check($seo->resolve('/en/quran/1/') === null, 'A second language requires its own content and approval');
$adhkarPage = $seo->resolve('/en/adhkar/fixture-dhikr/');
check($adhkarPage?->page->paragraphs === ['Synthetic body', 'step × 3'], 'Approved wording and count should survive projection');
check(isset($seo->metadata($adhkarPage)['alternates']['ar']), 'Two approved locales should discover each other');
$namePage = $seo->resolve('/ar/names-of-allah/fixture-name/');
$englishNamePage = $seo->resolve('/en/names-of-allah/fixture-name/');
check($namePage?->page->title === 'عُنوان للاختبار', 'Approved vocalized name should survive projection');
check($englishNamePage?->page->title === 'Fixture name', 'English title must use the existing transliteration');
$html = (new Renderer($seo))->page($namePage);
check(str_contains($html, '<p>Fixture name</p>'), 'Arabic HTML must retain the approved transliteration');
check(str_contains((new Renderer($seo))->page($englishNamePage), '<p>عُنوان للاختبار</p>'),
    'English HTML must retain the approved Arabic name');
check(str_contains($html, 'href="https://example.org/reference"'), 'Verified source should be a visible link');
check(!str_contains($html, 'private fixture'), 'Private notes or approval metadata leaked');
check(str_contains($sitemap->section('adhkar', 'pages'), '/en/adhkar/fixture-dhikr/'), 'Approved locale missing from sitemap');

// Owner visibility changes must be honored even while the text approvals match.
foreach ([false, null] as $hidden) {
    $hiddenSnapshot = $snapshot;
    $hiddenSnapshot['appearance']['sections'] = [['id' => 'names', 'kind' => 'builtin', 'visible' => $hidden]];
    $statement->execute([json_encode($hiddenSnapshot, JSON_THROW_ON_ERROR)]);
    $fresh = new Registry();
    $hiddenLibrary = PublishedLibrary::read($db);
    ReviewedCatalog::register($fresh, 'names-of-allah', $hiddenLibrary->names(), $grants);
    $hiddenSeo = new Seo($fresh);
    check($hiddenSeo->resolve('/ar/names-of-allah/fixture-name/') === null
        && $hiddenSeo->resolve('/en/names-of-allah/fixture-name/') === null, 'Hidden Names section leaked an approved entry');
    check((new Sitemap($fresh, $hiddenSeo))->section('names-of-allah', 'pages') === null, 'Hidden Names appeared in the sitemap');
}

foreach (['status', 'access'] as $key) {
    $malformed = $snapshot;
    $malformed['library']['names'][0][$key] = null;
    $malformed['adhkar']['daily']['entries'][0][$key] = null;
    $statement->execute([json_encode($malformed, JSON_THROW_ON_ERROR)]);
    $fresh = new Registry();
    $malformedLibrary = PublishedLibrary::read($db);
    ReviewedCatalog::register($fresh, 'names-of-allah', $malformedLibrary->names(), $grants);
    ReviewedCatalog::register($fresh, 'adhkar', $malformedLibrary->adhkar(), $grants);
    check($fresh->features() === [], 'Explicit null publication fields must not inherit legacy defaults');
}

$renamed = $snapshot;
$renamed['library']['names'][0]['title']['en'] = 'New transliteration';
$statement->execute([json_encode($renamed, JSON_THROW_ON_ERROR)]);
$fresh = new Registry();
ReviewedCatalog::register($fresh, 'names-of-allah', PublishedLibrary::read($db)->names(), $grants);
check($fresh->features() === [], 'A changed transliteration must invalidate approval in both languages');

$snapshot['adhkar']['daily']['entries'][0]['wording']['ar'] = 'تعديل اختباري';
$statement->execute([json_encode($snapshot, JSON_THROW_ON_ERROR)]);
$approvals['adhkar']['en']['fixture-dhikr']['state'] = 'withdrawn';
unset($approvals['names-of-allah']['ar']['fixture-name']['webRightsReference'],
    $approvals['names-of-allah']['en']['fixture-name']['webRightsReference']);
$fresh = new Registry();
$published = PublishedLibrary::read($db);
ReviewedCatalog::register($fresh, 'adhkar', $published->adhkar(), new WebApprovals($approvals));
ReviewedCatalog::register($fresh, 'names-of-allah', $published->names(), new WebApprovals($approvals));
check($fresh->features() === [], 'Edited, withdrawn or missing rights records must disappear');

$quran = __DIR__ . '/../../apps/mobile/assets/quran/';
$chapters = iterator_to_array(TanzilQuran::entries($quran . 'uthmani.txt', $quran . 'metadata.xml'), false);
check(count($chapters) === 114, 'Expected 114 pinned chapters');
check(array_sum(array_map(fn (CatalogEntry $chapter) => count($chapter->paragraphs), $chapters)) === 6236, 'Expected 6,236 pinned verses');
check($chapters[0]->locale === 'ar' && $chapters[0]->sourceLink?->url === 'https://tanzil.net/', 'Tanzil Arabic edition and attribution');
check(str_contains($chapters[0]->sources[0], 'Copyright (C) 2007-2026 Tanzil Project'), 'The publisher notice is retained');
$unapprovedQuran = new Registry();
ReviewedCatalog::register($unapprovedQuran, 'quran', $chapters, new WebApprovals([]));
check($unapprovedQuran->features() === [], 'Pinned source integrity alone must not publish chapters');
$original = fopen($quran . 'uthmani.txt', 'rb');
$firstLine = fgets($original);
fclose($original);
check(explode('|', rtrim($firstLine, "\r\n"), 3)[2] === $chapters[0]->paragraphs[0], 'Pinned verse text bytes changed');
try {
    iterator_to_array(TanzilQuran::entries($quran . 'metadata.xml', $quran . 'metadata.xml'));
    throw new RuntimeException('Mismatched Quran bytes were accepted');
} catch (UnexpectedValueException) {
}

echo "approved Quran, adhkar and Names adapters passed; fixture publications only\n";
