<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

final class ResolvedPage
{
    public function __construct(
        public readonly Feature $feature,
        public readonly ContentType $type,
        public readonly Page $page,
    ) {
    }

    public function indexable(): bool
    {
        return $this->type->allowIndexing && $this->page->allowIndexing;
    }

    public function inSitemap(): bool
    {
        return $this->indexable() && $this->type->includeInSitemap;
    }
}

final class Seo
{
    public const ORIGIN = 'https://quran.abdulrahmanalsaeed.com';

    public function __construct(private readonly Registry $registry)
    {
    }

    /** Accept a canonical path or its slashless form. */
    public function resolve(string $path): ?ResolvedPage
    {
        $canonical = PublicPath::normalize($path);
        $match = $canonical === null ? null : $this->registry->match($canonical);
        if ($match === null) {
            return null;
        }

        [$feature, $type] = $match;
        $page = $feature->provider?->find($canonical);
        if ($page === null || $page->path !== $canonical || $page->type !== $type->id
            || $page->access !== Access::Public
            || $page->publication !== Publication::Published || !$page->approved || !$page->licensedForWeb
            || !self::hasText([$page->id, $page->title, $page->description])
            || (!self::hasText($page->paragraphs)
                && ($page->paragraphs !== [] || $type->schemaType !== 'CollectionPage' || $page->childPaths === []))
            || ($page->sources !== []
                ? !self::hasText($page->sources)
                : ($type->requiresSources && $page->sourceLink === null))) {
            return null;
        }

        return new ResolvedPage($feature, $type, $page);
    }

    /**
     * @return array{language: string, direction: string, title: string, description: string, canonical: string,
     *               indexable: bool, alternates: array<string, string>, structuredData: array}
     */
    public function metadata(ResolvedPage $resolved): array
    {
        $page = $resolved->page;
        $language = PublicPath::locale($page->path);
        $brand = $language === 'ar' ? 'مدار الهدى' : 'Madar Al-Huda';
        $name = $page->headTitle ?? $page->title;
        $title = $name === $brand ? $brand : $name . ' · ' . $brand;
        $canonical = self::ORIGIN . $page->path;
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => $resolved->type->schemaType,
            'name' => $page->title,
            'description' => $page->description,
            'url' => $canonical,
            'inLanguage' => $language,
        ] + ($resolved->type->schemaType === 'Article' ? ['headline' => $page->title] : []) + $page->facts;
        if ($page->publishedAt !== null) {
            $schema['datePublished'] = $page->publishedAt->format(DATE_ATOM);
        }
        if ($page->modifiedAt !== null) {
            $schema['dateModified'] = $page->modifiedAt->format(DATE_ATOM);
        }

        return [
            'language' => $language,
            'direction' => $language === 'ar' ? 'rtl' : 'ltr',
            'title' => $title,
            'description' => $page->description,
            'canonical' => $canonical,
            'indexable' => $resolved->indexable(),
            'alternates' => $this->alternates($resolved, $language),
            'structuredData' => $schema,
        ];
    }

    private function alternates(ResolvedPage $resolved, string $language): array
    {
        if (!$resolved->indexable()) {
            return [];
        }

        $page = $resolved->page;
        $links = [$language => self::ORIGIN . $page->path];
        foreach (PublicPath::LOCALES as $locale) {
            $path = $page->translations[$locale] ?? null;
            if ($locale === $language || !is_string($path) || PublicPath::locale($path) !== $locale) {
                continue;
            }

            $other = $this->resolve($path);
            if ($other !== null && $other->indexable() && $other->page->path === $path
                && $other->feature === $resolved->feature && $other->type === $resolved->type
                && $other->page->id === $page->id && ($other->page->translations[$language] ?? null) === $page->path) {
                $links[$locale] = self::ORIGIN . $path;
            }
        }
        return $links;
    }

    /** @param array<string, bool> $allowed crawlers that may train on the site; everyone else's search is open. A page kept out of search says so itself, so it is not named here. */
    public static function robots(array $allowed): string
    {
        $body = "User-agent: *\nDisallow:\n";
        foreach (['GPTBot', 'Google-Extended'] as $agent) {
            if (($allowed[$agent] ?? false) !== true) {
                $body .= "\nUser-agent: $agent\nDisallow: /\n";
            }
        }
        return $body . "\nSitemap: " . self::ORIGIN . "/sitemap.xml\n";
    }

    public static function hasText(array $items): bool
    {
        if ($items === [] || !array_is_list($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (!is_string($item) || preg_match('/[^\p{Z}\p{C}]/u', $item) !== 1) {
                return false;
            }
        }
        return true;
    }
}
