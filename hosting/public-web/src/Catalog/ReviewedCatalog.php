<?php
declare(strict_types=1);

namespace Madar\PublicWeb\Catalog;

use Madar\PublicWeb\{Access, ContentType, Feature, Page, Publication, PublicPath, Registry, Route, Seo, SitemapProvider, SourceLink};

/** A localized projection from existing source data. It carries no publication authority. */
final class CatalogEntry
{
    /** @param list<string> $paragraphs @param list<string> $sources */
    public function __construct(
        public readonly string $id,
        public readonly string $locale,
        public readonly string $title,
        public readonly string $description,
        public readonly array $paragraphs,
        public readonly array $sources,
        public readonly ?SourceLink $sourceLink = null,
        public readonly bool $numberedVerses = false,
        public readonly ?string $openingBasmala = null,
    ) {
    }

    public function path(string $feature): string
    {
        return '/' . $this->locale . '/' . $feature . '/' . $this->id . '/';
    }

    public function hasPublicShape(string $feature): bool
    {
        $path = $this->path($feature);
        return in_array($this->locale, PublicPath::LOCALES, true)
            && preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $feature) === 1
            && PublicPath::normalize($path) === $path
            && preg_match('~\A' . PublicPath::SEGMENT . '\z~', $this->id) === 1
            && Seo::hasText([$this->title, $this->description])
            && Seo::hasText($this->paragraphs)
            && ($this->sources === [] ? $this->sourceLink !== null : Seo::hasText($this->sources));
    }

    /** Bind the decision to the exact visible text, source, locale and route. */
    public function digest(string $feature): string
    {
        return hash('sha256', json_encode([
            $this->path($feature), $this->title, $this->description, $this->paragraphs, $this->sources,
            $this->sourceLink?->label, $this->sourceLink?->url,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

/**
 * Supply decisions from a trusted private source. The caller must never populate
 * them from the catalog payload, request parameters or a client app feed.
 */
final class WebApprovals
{
    public function __construct(private readonly array $decisions)
    {
    }

    public function permits(string $feature, CatalogEntry $entry): bool
    {
        $decision = $this->decisions[$feature][$entry->locale][$entry->id] ?? null;
        if (!is_array($decision) || ($decision['state'] ?? null) !== 'approved'
            || !is_string($decision['sha256'] ?? null)) {
            return false;
        }
        foreach (['reviewReference', 'webRightsReference'] as $key) {
            if (!is_string($decision[$key] ?? null) || preg_match('/[^\p{Z}\p{C}]/u', $decision[$key]) !== 1) {
                return false;
            }
        }

        return hash_equals($decision['sha256'], $entry->digest($feature));
    }
}

final class ReviewedCatalog implements SitemapProvider
{
    /** @param array<string, Page> $pages */
    private function __construct(private readonly array $pages)
    {
    }

    /**
     * @param iterable<CatalogEntry> $entries
     * @param array<string, array{title: string, description: string}> $indexCopy Reviewed site interface text by locale.
     */
    public static function register(
        Registry $registry,
        string $feature,
        iterable $entries,
        WebApprovals $approvals,
        array $indexCopy = [],
        string $schemaType = 'WebPage',
    ): void {
        $seen = [];
        $approved = [];
        foreach ($entries as $entry) {
            $path = $entry->path($feature);
            if (!$entry->hasPublicShape($feature)) {
                continue;
            }
            if (isset($seen[$path])) {
                throw new \UnexpectedValueException('Duplicate catalog identifier for a language');
            }
            $seen[$path] = true;
            if ($approvals->permits($feature, $entry)) {
                $approved[$entry->id][$entry->locale] = $entry;
            }
        }

        $pages = [];
        $children = [];
        foreach ($approved as $translations) {
            $paths = [];
            foreach ($translations as $locale => $entry) {
                $paths[$locale] = $entry->path($feature);
            }
            foreach ($translations as $locale => $entry) {
                $path = $paths[$locale];
                $pages[$path] = new Page(
                    $entry->id, 'entry', $path, Access::Public, Publication::Published, true, true,
                    $entry->title, $entry->description, $entry->paragraphs, $entry->sources,
                    translations: $paths,
                    sourceLink: $entry->sourceLink,
                    numberedVerses: $entry->numberedVerses,
                    openingBasmala: $entry->openingBasmala,
                );
                $children[$locale][] = $path;
            }
        }

        if ($pages === []) {
            return;
        }
        $types = [new ContentType('entry', $schemaType, true, true, true)];
        $routes = [new Route('entry', '/' . $feature . '/{id}')];
        $indexPaths = [];
        foreach (array_intersect_key($indexCopy, $children) as $locale => $copy) {
            if (Seo::hasText([$copy['title'] ?? null, $copy['description'] ?? null])) {
                $indexPaths[$locale] = '/' . $locale . '/' . $feature . '/';
            }
        }
        if ($indexPaths !== []) {
            $types[] = new ContentType('index', 'CollectionPage', false, true, true);
            $routes[] = new Route('index', '/' . $feature);
        }
        foreach ($indexPaths as $locale => $path) {
            $copy = $indexCopy[$locale];
            $pages[$path] = new Page(
                $feature, 'index', $path, Access::Public, Publication::Published, true, true,
                $copy['title'], $copy['description'], [],
                translations: $indexPaths,
                childPaths: $children[$locale],
            );
        }
        $registry->register(new Feature(
            $feature, Access::Public, $types, array_keys($children), $routes,
            new self($pages), 'docs/seo-geo/CATALOG_ADAPTERS.md',
        ));
    }

    public function find(string $path): ?Page
    {
        return $this->pages[$path] ?? null;
    }

    public function sitemapPartitions(): iterable
    {
        yield 'pages';
    }

    public function sitemapPaths(string $partition): iterable
    {
        if ($partition === 'pages') {
            yield from array_keys($this->pages);
        }
    }
}
