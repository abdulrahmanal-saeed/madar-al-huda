<?php
declare(strict_types=1);

use Madar\PublicWeb\{Registry, Renderer, Seo, Sitemap};
use Madar\PublicWeb\Catalog\{EditorialFeeds, PublishedLibrary, ReviewedCatalog, WebApprovals};

require __DIR__ . '/../public-web/src/bootstrap.php';
require __DIR__ . '/../public-web/src/Renderer.php';
require __DIR__ . '/../public-web/src/Catalog/ReviewedCatalog.php';
require __DIR__ . '/../public-web/src/Catalog/PublishedLibrary.php';
require __DIR__ . '/../public-web/src/Catalog/EditorialFeeds.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function languages(string $value): array
{
    return ['ar' => $value . ' AR', 'en' => $value . ' EN'];
}

function entries(iterable $entries): array
{
    return iterator_to_array($entries, false);
}

$lesson = [
    'id' => 'lesson-one', 'title' => languages('Lesson'), 'body' => languages('Topic'),
    'source' => 'https://example.org/lesson', 'questions' => [['answer' => 'HELD quiz answer']],
];
$dua = [
    'id' => 'dua-one', 'title' => languages('Dua'), 'wording' => languages('Dua text'),
    'source' => languages('Dua citation'), 'recording' => 'HELD private media',
];
$libraryData = [
    'dailyDuas' => [$dua, ['id' => 'quran-linked', 'quran' => [['surah' => 1]]] + $dua,
        ['id' => 'held-dua', 'access' => 'private'] + $dua],
    'library' => ['lessons' => [$lesson, ['id' => 'unsafe-source', 'source' => 'http://example.org/'] + $lesson]],
];
$library = PublishedLibrary::fromPublishedJson(json_encode($libraryData, JSON_THROW_ON_ERROR));
$hidden = PublishedLibrary::fromPublishedJson(json_encode([
    'appearance' => ['sections' => [['id' => 'lessons', 'visible' => false], ['id' => 'articles', 'visible' => false]]],
] + $libraryData, JSON_THROW_ON_ERROR));
$lessons = entries($library->lessons());
$duas = entries($library->dailyDuas());
check(array_column($lessons, 'id') === ['lesson-one', 'lesson-one'], 'Unsupported lesson source leaked or a locale was lost');
check(array_column($duas, 'id') === ['dua-one', 'dua-one'], 'Private or Quran-linked dua leaked');
check($lessons[1]->paragraphs === ['Topic EN'] && $lessons[1]->sourceLink?->url === 'https://example.org/lesson', 'Lesson leaked a quiz or lost its source');
check($lessons[1]->hasPublicShape('lessons'), 'A verified lesson link must be sufficient for a source requirement');
check($duas[1]->paragraphs === ['Dua text EN'], 'Daily dua media leaked');
check(entries($hidden->lessons()) === [], 'Hidden lesson section projected content');

$article = [
    'id' => 'first-article', 'categoryId' => 'visible', 'status' => 'published', 'sharePage' => true,
    'title' => languages('Article'), 'description' => languages('Short description'),
    'body' => ['ar' => "AR first line\nAR <second> line", 'en' => 'Held English article'],
    'references' => languages('Bibliography'), 'staffNotes' => 'An unpublished editorial note',
];
$articleFeed = [
    'schemaVersion' => 1, 'kind' => 'published_articles',
    'categories' => [['id' => 'visible', 'visible' => true], ['id' => 'hidden', 'visible' => false]],
    'articles' => [$article, ['id' => 'hidden-article', 'categoryId' => 'hidden'] + $article,
        ['id' => 'held-article', 'sharePage' => false] + $article, ['id' => 'draft-article', 'status' => 'draft'] + $article,
        ['id' => 'unsafe-link', 'source' => 'https://user:password@example.org/reference'] + $article],
];
$articles = entries(EditorialFeeds::articles($articleFeed, $library));
check(array_column($articles, 'id') === ['first-article', 'first-article'], 'A hidden, held or invalid article was projected');
check(entries(EditorialFeeds::articles($articleFeed, $hidden)) === [], 'Articles must respect published library visibility');
check(entries(EditorialFeeds::articles(['kind' => 'draft_articles'] + $articleFeed, $library)) === [], 'Accepted a draft envelope');

$position = [
    'ruling' => languages('Ruling'),
    'conditions' => [languages('Condition')],
    'sourceReferences' => [['sourceId' => 'source-one', 'locator' => languages('Volume 1, page 2')]],
];
$issue = [
    'id' => 'issue-one', 'status' => 'published', 'categoryId' => 'visible',
    'title' => languages('Issue'), 'summary' => languages('Summary'), 'scope' => languages('Scope'),
    'positions' => array_fill_keys(['hanafi', 'maliki', 'shafii', 'hanbali'], $position),
    'sources' => ['source-one' => ['title' => languages('Fiqh source'), 'edition' => 'Edition 2']],
    'editorNote' => 'HELD unpublished evidence note',
];
$sparse = $issue;
$sparse['id'] = 'sparse';
unset($sparse['positions']['maliki']);
$untranslated = $issue;
$untranslated['id'] = 'untranslated-exception';
$untranslated['positions']['hanafi']['exceptions'] = [['ar' => 'Exception AR', 'en' => '']];
$fiqhFeed = [
    'schemaVersion' => 1, 'kind' => 'published_fiqh', 'categories' => [['id' => 'visible']],
    'disclaimer' => languages('Existing disclaimer'),
    'issues' => [$issue, ['id' => 'hidden-fiqh', 'subcategoryId' => 'hidden'] + $issue, $sparse, $untranslated],
];
$fiqh = entries(EditorialFeeds::fiqh($fiqhFeed));
check(array_column($fiqh, 'id') === ['issue-one', 'issue-one', 'untranslated-exception'], 'Hidden, sparse or incompletely translated issue projected');
check($fiqh[2]->locale === 'ar', 'A translated comparison dropped an unreviewed exception');
check($fiqh[1]->paragraphs[0] === 'Existing disclaimer EN' && in_array("Hanafi\nRuling EN\nCondition EN", $fiqh[1]->paragraphs, true)
    && $fiqh[1]->sources[0] === 'Hanafi · Fiqh source EN · Edition 2 · Volume 1, page 2 EN',
    'Fiqh lost the disclaimer, qualification or locator');

$hadith = [
    'stableId' => 'fixture:Edition.01', 'reviewStatus' => 'published', 'title' => languages('Hadith'),
    'text' => languages('Hadith wording'), 'narrator' => languages('Narrator'),
    'sources' => ['text' => 'original', 'translation' => 'translation'],
    'editorNote' => languages('HELD note'), 'gradings' => [['grade' => languages('HELD grading')]],
];
$source = ['id' => 'original', 'redistribution' => 'allowed', 'credit' => languages('Original credit'),
    'version' => '1', 'license' => 'Fixture terms', 'url' => 'https://example.org/edition'];
$hadithFeed = [
    'schemaVersion' => 1, 'kind' => 'hadith_package', 'hadiths' => [$hadith],
    'sources' => [$source, ['id' => 'translation', 'credit' => languages('Translation credit')] + $source],
    'books' => [['id' => 'book', 'title' => languages('Book')]],
    'entries' => [['hadithId' => $hadith['stableId'], 'bookId' => 'book', 'number' => '0', 'edition' => 'E1']],
];
$hadiths = entries(EditorialFeeds::hadithRecord($hadithFeed));
check(count($hadiths) === 2 && $hadiths[0]->id === 'h-' . hash('sha256', $hadith['stableId']), 'Hadith lost stable identifier or locale');
check($hadiths[1]->paragraphs === ['Narrator EN', 'Hadith wording EN']
    && $hadiths[1]->sources === ['Translation credit EN · 1 · Fixture terms', 'Book EN · E1 · 0', $hadith['stableId']],
    'Hadith dropped attribution or leaked non-projected content');
check(entries(EditorialFeeds::hadithRecord(['sources' => [['redistribution' => 'unknown'] + $source]] + $hadithFeed)) === [],
    'Accepted a source with pending redistribution');
check(entries(EditorialFeeds::hadithRecord(['books' => [['id' => 'book', 'visibility' => 'hidden']]] + $hadithFeed)) === [],
    'Accepted a record from a hidden book');

$decision = ['state' => 'approved', 'sha256' => $articles[0]->digest('articles'),
    'reviewReference' => 'fictional review', 'webRightsReference' => 'fictional rights'];
$registry = new Registry();
$approvals = new WebApprovals(['articles' => ['ar' => ['first-article' => $decision]]]);
ReviewedCatalog::register($registry, 'articles', $articles, $approvals, schemaType: 'Article');
ReviewedCatalog::register($registry, 'lessons', $lessons, $approvals);
ReviewedCatalog::register($registry, 'duas', $duas, $approvals);
ReviewedCatalog::register($registry, 'fiqh', $fiqh, $approvals);
ReviewedCatalog::register($registry, 'hadith', $hadiths, $approvals);
$seo = new Seo($registry);
$page = $seo->resolve('/ar/articles/first-article/');
check(array_keys($registry->features()) === ['articles'] && $seo->resolve('/en/articles/first-article/') === null,
    'Unapproved catalog or translation was exposed');
check($page !== null && $page->type->schemaType === 'Article', 'Article metadata missing');
$html = (new Renderer($seo))->page($page);
check(str_contains($html, "AR first line<br>\nAR &lt;second&gt; line") && !str_contains($html, 'unpublished editorial'),
    'Line breaks or text escaping were lost, or editorial fields leaked');

$changed = $articleFeed;
$changed['articles'][0]['references']['ar'] = 'Updated reference';
$withdrawn = new Registry();
ReviewedCatalog::register($withdrawn, 'articles', EditorialFeeds::articles($changed, $library), $approvals, schemaType: 'Article');
$withdrawnSeo = new Seo($withdrawn);
check($withdrawnSeo->resolve('/ar/articles/first-article/') === null
    && (new Sitemap($withdrawn, $withdrawnSeo))->section('articles', 'pages') === null,
    'Changed citation retained a stale route or sitemap entry');

echo "published editorial feed projections and approval isolation passed\n";
