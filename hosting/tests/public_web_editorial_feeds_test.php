<?php
declare(strict_types=1);

use Madar\PublicWeb\{Registry, Renderer, Seo, Sitemap, SourceLink};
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
$currentArticles = $libraryData;
$currentArticles['library']['articleCategories'] = $articleFeed['categories'];
$currentArticles['library']['articles'] = $articleFeed['articles'];
$articleLibrary = PublishedLibrary::fromPublishedJson(json_encode($currentArticles, JSON_THROW_ON_ERROR));
$hiddenArticles = [
    'appearance' => ['sections' => [['id' => 'articles', 'visible' => false]]],
] + $currentArticles;
$articles = entries(EditorialFeeds::articles($articleFeed, $articleLibrary));
check(array_column($articles, 'id') === ['first-article', 'first-article'], 'A hidden, held or invalid article was projected');
check(entries(EditorialFeeds::articles($articleFeed, PublishedLibrary::fromPublishedJson(json_encode($hiddenArticles, JSON_THROW_ON_ERROR)))) === [],
    'Articles must respect published library visibility');
check(entries(EditorialFeeds::articles(['kind' => 'draft_articles'] + $articleFeed, $articleLibrary)) === [], 'Accepted a draft envelope');
// M4-04: a language the publisher's feed does not list gets no page, and a withdrawn row in the snapshot is not a public row.
$oneLanguage = ['locales' => ['ar'], 'localeFallback' => ['en' => 'ar']] + $article;
$localeFeed = ['articles' => [$oneLanguage]] + $articleFeed;
$localePages = entries(EditorialFeeds::articles($localeFeed, $articleLibrary));
check(count($localePages) === 1 && $localePages[0]->locale === 'ar', 'A language withdrawn in the feed must not have a page');
$withdrawn = $currentArticles;
$withdrawn['library']['articles'][0]['lifecycle'] = ['state' => 'withdrawn'];
check(entries(EditorialFeeds::articles($articleFeed, PublishedLibrary::fromPublishedJson(json_encode($withdrawn, JSON_THROW_ON_ERROR)))) === [], 'A withdrawn article stayed a public row');
$approved = $currentArticles;
$approved['library']['articles'][0]['lifecycle'] = ['state' => 'approved'];
check(array_column(entries(EditorialFeeds::articles($articleFeed, PublishedLibrary::fromPublishedJson(json_encode($approved, JSON_THROW_ON_ERROR)))), 'id') === ['first-article', 'first-article'], 'An approved lifecycle must stay public');
check(SourceLink::fromHttps(" \u{200B}", 'https://example.org/reference') === null, 'A source link must have a visible label');

$position = [
    'ruling' => languages('Ruling'),
    'conditions' => [languages('Condition')],
    'exceptions' => [languages('Exception')],
    'alternativeOpinions' => [languages('Alternative')],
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
check($fiqh[1]->paragraphs[0] === 'Existing disclaimer EN'
    && in_array("Hanafi\nRuling EN\nConditions\nCondition EN\nExceptions\nException EN\nOther opinions\nAlternative EN", $fiqh[1]->paragraphs, true)
    && in_array("الحنفي\nRuling AR\nالشروط\nCondition AR\nالاستثناءات\nException AR\nأقوال أخرى\nAlternative AR", $fiqh[0]->paragraphs, true)
    && $fiqh[1]->sources[0] === 'Hanafi · Fiqh source EN · Edition 2 · Volume 1, page 2 EN',
    'Fiqh lost the disclaimer, qualification or locator');

$hadith = [
    'stableId' => 'fixture:Edition.01', 'reviewStatus' => 'published', 'title' => languages('Hadith'),
    'text' => languages('Hadith wording'), 'narrator' => languages('Narrator'),
    'sources' => ['text' => 'original', 'translation' => 'translation'],
    'sourceVersion' => 'Imported release',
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
check($hadiths[0]->sources[0] === 'Original credit AR · Imported release · Fixture terms',
    'Hadith credited the current source version instead of the imported release');
$bilingualHadith = array_replace($hadith, ['sources' => ['text' => 'original', 'translation' => 'original']]);
$sameSource = entries(EditorialFeeds::hadithRecord(['hadiths' => [$bilingualHadith]] + $hadithFeed));
check($sameSource[1]->sources[0] === 'Original credit EN · Imported release · Fixture terms',
    'A translation from the same source lost the imported release');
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

$edited = $currentArticles;
$edited['library']['articles'][0]['references']['ar'] = 'Updated reference';
$removed = $currentArticles;
array_shift($removed['library']['articles']);
$hiddenCategory = $currentArticles;
$hiddenCategory['library']['articleCategories'][0]['visible'] = false;
foreach ([$edited, $removed, $hiddenCategory] as $snapshot) {
    $latest = PublishedLibrary::fromPublishedJson(json_encode($snapshot, JSON_THROW_ON_ERROR));
    $withdrawn = new Registry();
    ReviewedCatalog::register($withdrawn, 'articles', EditorialFeeds::articles($articleFeed, $latest), $approvals, schemaType: 'Article');
    $withdrawnSeo = new Seo($withdrawn);
    check($withdrawnSeo->resolve('/ar/articles/first-article/') === null
        && (new Sitemap($withdrawn, $withdrawnSeo))->section('articles', 'pages') === null,
        'An old public feed retained a stale article route or sitemap entry');
}

echo "published editorial feed projections and approval isolation passed\n";
