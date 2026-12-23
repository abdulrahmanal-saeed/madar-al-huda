<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

use Madar\PublicWeb\Catalog\{EditorialFeeds, PublishedLibrary, ReviewedCatalog, WebApprovals};

/**
 * M6-05: the app's published articles as pages of the website. An article has a page only while the app's readers have it and the owner confirmed the web
 * rights of these very words: a changed text loses its page until it is confirmed again. The rules of who may read it are the dashboard's own
 * (articles-model.php), so a withdrawn or embargoed article is gone from here at the same moment.
 */
final class Articles
{
    public const COPY = [
        'ar' => ['title' => 'المقالات', 'description' => 'مقالات مدار الهدى المنشورة، ومع كل مقال مراجعه.'],
        'en' => ['title' => 'Articles', 'description' => 'The published articles of Madar Al-Huda, each with its references.'],
    ];

    /** @return list<Catalog\CatalogEntry> what could have a page at [$now], confirmed or not */
    public static function entries(string $published, int $now): array
    {
        $library = json_decode($published, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($library)) {
            return [];
        }
        $visible = \articleVisiblePayload($library, $now, 2)['library'];
        $feed = ['schemaVersion' => 1, 'kind' => 'published_articles', 'categories' => $visible['articleCategories'],
            'articles' => array_map(static fn (array $r): array => ['status' => 'published', 'sharePage' => true] + $r, $visible['articles'])];
        $out = [];
        foreach (EditorialFeeds::articles($feed, PublishedLibrary::fromPublishedJson($published)) as $entry) {
            if ($entry->hasPublicShape('articles')) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /** @param array<string, array<string, string>> $confirmed language => article => digest of the confirmed words */
    public static function register(Registry $registry, array $confirmed, string $published, int $now): void
    {
        $decisions = [];
        foreach ($confirmed as $locale => $rows) {
            foreach ($rows as $id => $sha) {
                // Who confirmed it and on what grounds stays in the dashboard's record.
                $decisions['articles'][$locale][$id] = ['state' => 'approved', 'sha256' => $sha, 'reviewReference' => 'dashboard', 'webRightsReference' => 'dashboard'];
            }
        }
        ReviewedCatalog::register($registry, 'articles', self::entries($published, $now), new WebApprovals($decisions), self::COPY, 'Article');
    }
}
