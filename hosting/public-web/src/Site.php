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
    private const MAX_BYTES = 4_194_304;
    public const BRAND = ['ar' => 'مدار الهدى', 'en' => 'Madar Al-Huda'];
    /** Addresses of the site that are not pages of the editor. */
    public const FIXED = ['/privacy/', '/download/'];

    public function __construct(private readonly array $body, public readonly ?Shared $shared = null, public readonly string $assetVersion = '')
    {
        if (($body['schema'] ?? null) !== self::SCHEMA || !is_array($body['pages'] ?? null) || !is_array($body['pages']['home'] ?? null)) {
            throw new \UnexpectedValueException('Unknown website projection');
        }
    }

    /** The published projection, or the one before it when the file is damaged. Null: nothing was ever published. */
    public static function read(string $folder, ?Shared $shared = null, string $assetVersion = ''): ?self
    {
        foreach (['live.json', 'previous.json'] as $name) {
            $body = self::open($folder . '/' . $name);
            if ($body === null) {
                continue;
            }
            try {
                return new self($body, $shared, $assetVersion);
            } catch (\UnexpectedValueException) {
            }
        }
        return null;
    }

    /** One envelope: {"sha256": digest of body, "body": "…json…"}. */
    public static function open(string $path): ?array
    {
        if (!is_file($path) || is_link($path) || filesize($path) > self::MAX_BYTES) {
            return null;
        }
        $file = json_decode((string) file_get_contents($path), true, 4);
        if (!is_array($file) || !is_string($file['body'] ?? null) || !is_string($file['sha256'] ?? null)
            || !hash_equals($file['sha256'], hash('sha256', $file['body']))) {
            return null;
        }
        $body = json_decode($file['body'], true, 32);
        return is_array($body) ? $body : null;
    }

    public function register(Registry $registry): void
    {
        $routes = [new Route('hub', '')];
        foreach ($this->body['pages'] as $page) {
            if (($page['slug'] ?? '') !== '') {
                $routes[] = new Route('page', '/' . $page['slug']);
            }
        }
        $types = [new ContentType('hub', 'CollectionPage', false, true, true)];
        if (count($routes) > 1) {
            $types[] = new ContentType('page', 'WebPage', false, true, true);
        }
        $registry->register(new Feature('site', Access::Public, $types, PublicPath::LOCALES, $routes, $this, 'docs/admin-platform/M6_01_WEBSITE_NAVIGATION.md'));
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
            return new Page('site-' . $id, $slug === '' ? 'hub' : 'page', $path, Access::Public, Publication::Published, true, true,
                $page['title'][$locale], $page['description'][$locale], $text === [] ? [$page['description'][$locale]] : $text,
                translations: $translations, publishedAt: $slug === '' ? null : $at('publishedAt'), modifiedAt: $at('modifiedAt'), blocks: $page['blocks']);
        }
        return null;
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
            return in_array(substr($target, 5), self::FIXED, true) ? substr($target, 5) : null;
        }
        return SourceLink::fromHttps('link', $target)?->url;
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

    public function brand(string $locale): string
    {
        return self::BRAND[$locale];
    }
}
