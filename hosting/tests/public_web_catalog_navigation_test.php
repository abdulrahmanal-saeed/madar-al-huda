<?php
declare(strict_types=1);

use Madar\PublicWeb\{Registry, Renderer, Seo, Sitemap};
use Madar\PublicWeb\Catalog\{CatalogEntry, ReviewedCatalog, TanzilQuran, WebApprovals};

require __DIR__ . '/../public-web/src/bootstrap.php';
require __DIR__ . '/../public-web/src/Renderer.php';
require __DIR__ . '/../public-web/src/Catalog/ReviewedCatalog.php';
require __DIR__ . '/../public-web/src/Catalog/TanzilQuran.php';

function check(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

$approved = new CatalogEntry('1', 'ar', 'فصل تجريبي', 'وصف تجريبي', ['نص تجريبي أول', 'نص تجريبي ثانٍ'], ['مصدر تجريبي'], numberedVerses: true);
$held = new CatalogEntry('2', 'ar', 'فصل معلّق', 'وصف تجريبي', ['نص معلّق'], ['مصدر تجريبي'], numberedVerses: true);
$invalid = new CatalogEntry('3', 'ar', 'فصل غير صالح', 'وصف تجريبي', [], ['مصدر تجريبي']);
$english = new CatalogEntry('1', 'en', 'Fixture chapter', 'Test description', ['Held translation'], ['Fixture source']);
$catalog = ['ar' => ['title' => 'فهرس السور', 'description' => 'السور المتاحة للقراءة.'],
    'en' => ['title' => 'Chapter index', 'description' => 'Chapters available to read.']];
$records = [$approved, $held, $invalid, $english];

$closed = new Registry();
ReviewedCatalog::register($closed, 'quran', $records, new WebApprovals([]), $catalog);
check($closed->features() === [], 'An index must remain closed when no record is approved');

$decisions = ['quran' => ['ar' => []]];
foreach ([$approved, $invalid] as $entry) {
    $decisions['quran']['ar'][$entry->id] = [
        'state' => 'approved',
        'sha256' => $entry->digest('quran'),
        'reviewReference' => 'synthetic review',
        'webRightsReference' => 'synthetic rights',
    ];
}
$registry = new Registry();
ReviewedCatalog::register($registry, 'quran', $records, new WebApprovals($decisions), $catalog);
$seo = new Seo($registry);
$index = $seo->resolve('/ar/quran/');
check($seo->resolve('/en/quran/') === null, 'Index must not appear for an unapproved language');
check($index !== null && $index->type->schemaType === 'CollectionPage', 'Index needs a collection page');
check($index->page->childPaths === ['/ar/quran/1/'], 'Index exposes a held or invalid entry');
$renderer = new Renderer($seo);
$indexHtml = $renderer->page($index);
check(str_contains($indexHtml, 'href="/ar/quran/1/"'), 'Index is missing the approved chapter link');
check(!str_contains($indexHtml, 'فصل معلّق'), 'Index exposes a held title');
$html = $renderer->page($seo->resolve('/ar/quran/1/'));
check(str_contains($html, '<li id="ayah-1"><p>نص تجريبي أول</p></li>'), 'First verse lacks its stable anchor or exact text');
check(str_contains($html, '<li id="ayah-2"><p>نص تجريبي ثانٍ</p></li>'), 'Second verse lacks its stable anchor or exact text');
check(str_contains($html, 'href="#ayah-2"'), 'Jump list must work without JavaScript');
$sitemap = (new Sitemap($registry, $seo))->section('quran', 'pages');
check($sitemap !== null && str_contains($sitemap, '/ar/quran/</loc>') && str_contains($sitemap, '/ar/quran/1/'), 'Sitemap omits approved index or entry');
check(!str_contains($sitemap, '#ayah-') && !str_contains($sitemap, '/ar/quran/2/') && !str_contains($sitemap, '/en/quran/'),
    'Sitemap exposes verse fragments, unapproved entries or unapproved replicas');

$assets = __DIR__ . '/../../apps/mobile/assets/quran/';
$chapters = iterator_to_array(TanzilQuran::entries($assets . 'uthmani.txt', $assets . 'metadata.xml'), false);
$quranDecisions = [];
foreach ($chapters as $chapter) {
    $quranDecisions['quran']['ar'][$chapter->id] = [
        'state' => 'approved',
        'sha256' => $chapter->digest('quran'),
        'reviewReference' => 'synthetic rendering review',
        'webRightsReference' => 'synthetic rendering rights',
    ];
}
$quranRegistry = new Registry();
ReviewedCatalog::register($quranRegistry, 'quran', $chapters, new WebApprovals($quranDecisions));
$quranSeo = new Seo($quranRegistry);
$quranRenderer = new Renderer($quranSeo);
foreach ($chapters as $chapter) {
    $html = $quranRenderer->page($quranSeo->resolve($chapter->path('quran')));
    $first = $chapter->paragraphs[0];
    if ($chapter->id === '1' || $chapter->id === '9') {
        check(!str_contains($html, 'class="basmala"') && str_contains($html, '<li id="ayah-1"><p>' . $first . '</p>'),
            'Al-Fatihah and At-Tawbah must retain their original numbered first verse');
        continue;
    }
    check(preg_match('~<p class="basmala">([^<]+)</p><ol class="verses"><li id="ayah-1"><p>([^<]+)</p>~u', $html, $parts) === 1
        && $parts[1] . ' ' . $parts[2] === $first,
        'The unnumbered opening and first verse must retain the exact pinned text');
    check(str_starts_with($parts[1], in_array($chapter->id, ['95', '97'], true) ? 'بِّسْمِ ' : 'بِسْمِ '),
        'The opening must retain the edition’s chapter-specific diacritics');
    if ($chapter->id === '2') {
        check($parts[2] === 'الٓمٓ', 'The first ayah of Al-Baqarah must start after the opening');
    }
}

echo "reviewed catalog navigation and stable verse anchors passed\n";
