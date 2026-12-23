<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

/**
 * M6: the website the owner edits in the dashboard. It is built from one projection file that holds published content only, so nothing here can reach a
 * draft, a report or the database's private tables. The dashboard's preview builds the same class from a draft projection.
 */
final class Site implements SitemapProvider
{
    public const SCHEMA = 1;
    public const BRAND = ['ar' => 'مدار الهدى', 'en' => 'Madar Al-Huda'];
    /** Addresses of the site that are not pages of the editor. */
    public const FIXED = ['/privacy/', '/download/', '/help/', '/contact/', '/terms/', '/articles/'];
    /** Those that answer at this very address when the website has no page of the name. */
    private const STANDING = ['/privacy/', '/download/'];
    /** The public page of the app on Google Play. Built here, so that a testing link can never take its place. */
    public const PLAY = 'https://play.google.com/store/apps/details?id=com.abdulrahmanalsaeed.madaralhuda';
    /** First words of an address that belong to the content of the app (docs/seo-geo/ROUTE_MAP.md) or to pages with their own rules. */
    public const RESERVED = ['quran', 'tafsir', 'recitations', 'adhkar', 'hisnul-muslim', 'duas', 'names-of-allah', 'hadith', 'fiqh', 'prophets', 'seerah', 'companions', 'prayer-times', 'articles', 'lessons', 'library', 'search',
        'ar', 'en', 'home', 'admin', 'app', 'privacy', 'terms', 'help', 'support', 'contact', 'faq', 'sitemap', 'robots'];

    private const SCHEMAS = ['hub' => 'CollectionPage', 'page' => 'WebPage', 'help' => 'FAQPage', 'contact' => 'ContactPage'];

    /** What the visitor looks for on the help page. */
    public string $search = '';

    public function __construct(private readonly array $body, public readonly ?Shared $shared = null, public readonly string $assetVersion = '')
    {
        if (($body['schema'] ?? null) !== self::SCHEMA || !is_array($body['pages'] ?? null) || !is_array($body['pages']['home'] ?? null)) {
            throw new \UnexpectedValueException('Unknown website projection');
        }
    }

    /** The published projection, or the one before it when the file is damaged. Null: nothing was ever published. */
    public static function read(string $folder, ?Shared $shared = null, string $assetVersion = '', ?string $root = null): ?self
    {
        foreach (['live.json', 'previous.json'] as $name) {
            $body = Store::open($folder . '/' . $name);
            if ($body === null) {
                continue;
            }
            if ($root !== null && is_array($body['identity'] ?? null)) {
                $body['identity'] = Shell::present($body['identity'], $root);
            }
            try {
                return new self($body, $shared, $assetVersion);
            } catch (\UnexpectedValueException) {
            }
        }
        return null;
    }

    public function register(Registry $registry): void
    {
        $routes = [];
        foreach ($this->body['pages'] as $page) {
            $slug = $page['slug'] ?? '';
            $routes[] = new Route(self::type($page), $slug === '' ? '' : '/' . $slug);
        }
        $types = [];
        foreach (array_unique(array_column($routes, 'type')) as $type) {
            $types[] = new ContentType($type, self::SCHEMAS[$type], false, true, true);
        }
        $registry->register(new Feature('site', Access::Public, $types, PublicPath::LOCALES, $routes, $this, 'docs/admin-platform/M6_01_WEBSITE_NAVIGATION.md'));
    }

    /** What a page is, by its address and its one section. */
    private static function type(array $page): string
    {
        $only = $page['blocks'][0]['type'] ?? '';
        return ($page['slug'] ?? '') === '' ? 'hub' : (in_array($only, ['help', 'contact'], true) ? $only : 'page');
    }

    public function find(string $path): ?Page
    {
        $locale = PublicPath::locale($path);
        $slug = trim(substr($path, 3), '/');
        foreach ($this->body['pages'] as $id => $page) {
            if (($page['slug'] ?? '') !== $slug || !in_array($locale, $page['locales'], true)) {
                continue;
            }
            $translations = [];
            foreach ($page['locales'] as $other) {
                $translations[$other] = self::path($slug, $other);
            }
            $text = Blocks::text($page['blocks'], $locale);
            $at = static fn (string $key): ?\DateTimeImmutable => is_int($page[$key] ?? null) ? new \DateTimeImmutable('@' . $page[$key]) : null;
            $search = $this->body['search'][$id] ?? [];
            return new Page('site-' . $id, self::type($page), $path, Access::Public, Publication::Published, true, true,
                $page['title'][$locale], ($search['description'][$locale] ?? '') ?: $page['description'][$locale], $text === [] ? [$page['description'][$locale]] : $text,
                image: $page['share'] ?? null, translations: $translations, publishedAt: $slug === '' ? null : $at('publishedAt'), modifiedAt: $at('modifiedAt'), blocks: $page['blocks'],
                allowIndexing: ($search['hide'] ?? false) !== true, headTitle: ($search['title'][$locale] ?? '') ?: null, facts: $this->facts($page, $locale));
        }
        return null;
    }

    /** Structured data beyond the page's name, description and dates. Nothing here is written by hand: each value is published on the site itself. */
    private function facts(array $page, string $locale): array
    {
        $out = isset($page['share']['path']) ? ['image' => Seo::ORIGIN . $page['share']['path']] : [];
        foreach ($page['blocks'] as $block) {
            // The answers a visitor is looking at: a search shows some of them only, and is not indexed.
            if ($block['type'] === 'help' && $this->search === '' && $block['items'] !== []) {
                $out['mainEntity'] = array_map(static fn (array $q): array => ['@type' => 'Question', 'name' => $q['title'][$locale], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q['text'][$locale]]], $block['items']);
            } elseif ($block['type'] === 'contact') {
                $out['mainEntity'] = $this->organization();
            } elseif ($block['type'] === 'download') {
                $out['mainEntity'] = ['@type' => 'WebApplication', 'name' => self::BRAND[$locale], 'url' => Seo::ORIGIN . '/home', 'applicationCategory' => 'EducationalApplication', 'operatingSystem' => 'Any', 'isAccessibleForFree' => true]
                    + ($this->play() === null ? [] : ['installUrl' => $this->play()]);
            }
        }
        return $out;
    }

    /** Who publishes the site: its name, its published logo, and the ways to reach it that the contact page shows as working. */
    public function organization(): array
    {
        $out = ['@type' => 'Organization', '@id' => Seo::ORIGIN . '/#organization', 'name' => self::BRAND['en'], 'alternateName' => self::BRAND['ar'], 'url' => Seo::ORIGIN . '/',
            'logo' => Seo::ORIGIN . ($this->identity()['logoLight']['path'] ?? '/madar-web/mark.png')];
        foreach ($this->body['pages'] as $page) {
            foreach (self::type($page) === 'contact' ? $page['blocks'][0]['items'] ?? [] : [] as $way) {
                if (($way['down'] ?? false) === true) {
                    continue;
                }
                if ($way['type'] === 'email' && !isset($out['email'])) {
                    $out['email'] = $way['address'];
                } elseif ($way['type'] === 'link' && SourceLink::fromHttps('link', $way['address']) !== null) {
                    $out['sameAs'][] = $way['address'];
                }
            }
        }
        return $out;
    }

    /** Crawlers the owner lets train on the site, or null when that was never published. @return ?array<string, bool> */
    public function crawlers(): ?array
    {
        return is_array($this->body['crawlers'] ?? null) ? $this->body['crawlers'] : null;
    }

    /** @return array<string, array<string, string>> the articles the owner confirmed, by language */
    public function articles(): array
    {
        return is_array($this->body['articles'] ?? null) ? $this->body['articles'] : [];
    }

    /** Sitemaps kept elsewhere on this site that the owner let in. @return list<string> */
    public function otherSitemaps(): array
    {
        return ($this->body['fiqh'] ?? false) === true && $this->shared?->fiqh() === true ? [Shared::FIQH_SITEMAP] : [];
    }

    public function sitemapPartitions(): iterable
    {
        yield 'pages';
    }

    public function sitemapPaths(string $partition): iterable
    {
        foreach ($partition === 'pages' ? $this->body['pages'] : [] as $page) {
            foreach ($page['locales'] as $locale) {
                yield self::path($page['slug'] ?? '', $locale);
            }
        }
    }

    public static function path(string $slug, string $locale): string
    {
        return '/' . $locale . '/' . ($slug === '' ? '' : $slug . '/');
    }

    /** Where a stored destination leads in [$locale], or null when there is nothing there for the reader now. */
    public function href(string $target, string $locale): ?string
    {
        if (str_starts_with($target, 'page:')) {
            $page = $this->body['pages'][substr($target, 5)] ?? null;
            return $page === null || !in_array($locale, $page['locales'], true) ? null : self::path($page['slug'] ?? '', $locale);
        }
        if (str_starts_with($target, 'app:/')) {
            return substr($target, 4);
        }
        if (str_starts_with($target, 'site:')) {
            $path = substr($target, 5);
            if ($path === '/articles/') {
                return ($this->articles()[$locale] ?? []) === [] ? null : self::path('articles', $locale);
            }
            foreach (in_array($path, self::FIXED, true) ? $this->body['pages'] : [] as $page) {
                if (($page['slug'] ?? '') === trim($path, '/') && in_array($locale, $page['locales'], true)) {
                    return self::path($page['slug'], $locale);
                }
            }
            return in_array($path, self::STANDING, true) ? $path : null;
        }
        return SourceLink::fromHttps('link', $target)?->url;
    }

    /** Where a page that had this address before is now, or null. */
    public function redirect(string $path): ?string
    {
        $path = PublicPath::normalize($path);
        if ($path === null) {
            return null;
        }
        $locale = PublicPath::locale($path);
        $page = $this->body['pages'][$this->body['redirects'][trim(substr($path, 3), '/')] ?? ''] ?? null;
        return $page === null || !in_array($locale, $page['locales'], true) ? null : self::path($page['slug'] ?? '', $locale);
    }

    /** The day the terms are read on: today, or the day a preview is for. */
    public function day(): string
    {
        return is_string($this->body['previewDay'] ?? null) ? $this->body['previewDay'] : Legal::today();
    }

    /** Google Play's address once the owner has published that the app is open to everyone there. */
    public function play(): ?string
    {
        return ($this->body['downloads']['play'] ?? false) === true ? self::PLAY : null;
    }

    /** @return list<array{label: string, href: string, button: bool}> the links of one menu that lead somewhere now */
    public function menu(string $name, string $locale): array
    {
        $out = [];
        foreach ($this->body['menus'][$name] ?? [] as $item) {
            $href = $this->href($item['target'], $locale);
            if ($href !== null && ($item['label'][$locale] ?? '') !== '') {
                $out[] = ['label' => $item['label'][$locale], 'href' => $href, 'button' => ($item['style'] ?? '') === 'button'];
            }
        }
        return $out;
    }

    /** The published logo, icons, colours and share picture, or null: the built ones. */
    public function identity(): ?array
    {
        return is_array($this->body['identity'] ?? null) ? $this->body['identity'] : null;
    }

    public function brand(string $locale): string
    {
        return self::BRAND[$locale];
    }
}
