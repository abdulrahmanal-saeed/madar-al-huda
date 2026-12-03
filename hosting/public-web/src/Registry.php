<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

final class PublicPath
{
    public const LOCALES = ['ar', 'en'];
    public const SEGMENT = '[a-z0-9][a-z0-9_-]{0,95}';

    public static function normalize(string $path): ?string
    {
        $canonical = str_ends_with($path, '/') ? $path : $path . '/';
        if (strlen($canonical) > 1024
            || !preg_match('~\A/(ar|en)(?:/' . self::SEGMENT . ')*/\z~', $canonical)) {
            return null;
        }

        return $canonical;
    }

    public static function locale(string $path): string
    {
        return substr($path, 1, 2);
    }
}

final class Route
{
    /** @var list<string> */
    private readonly array $segments;

    public function __construct(public readonly string $type, string $template)
    {
        if ($template !== '' && !preg_match(
            '~\A(?:/(?:' . PublicPath::SEGMENT . '|\{[a-z][a-z0-9]*\}))+\z~',
            $template,
        )) {
            throw new \InvalidArgumentException('Invalid public route template');
        }

        $this->segments = $template === '' ? [] : explode('/', substr($template, 1));
    }

    public function matches(string $canonicalPath): bool
    {
        $value = trim(substr($canonicalPath, 3), '/');
        return $this->compatible($value === '' ? [] : explode('/', $value));
    }

    public function overlaps(self $other): bool
    {
        return $this->compatible($other->segments);
    }

    private function compatible(array $segments): bool
    {
        if (count($segments) !== count($this->segments)) {
            return false;
        }

        foreach ($this->segments as $index => $segment) {
            $other = $segments[$index];
            if ($segment !== $other && $segment[0] !== '{' && $other[0] !== '{') {
                return false;
            }
        }
        return true;
    }
}

final class Feature
{
    /** @var array<string, ContentType> */
    public readonly array $types;

    /**
     * @param list<ContentType> $types
     * @param list<string> $languages
     * @param list<Route> $routes
     */
    public function __construct(
        public readonly string $id,
        public readonly Access $access,
        array $types,
        public readonly array $languages,
        public readonly array $routes,
        public readonly ?ContentProvider $provider,
        public readonly string $policyReference,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $id)
            || $types === [] || trim($policyReference) === ''
            || array_diff($languages, PublicPath::LOCALES) !== []
            || ($access === Access::Public && ($provider === null || $routes === [] || $languages === []))
            || ($access !== Access::Public && ($provider !== null || $routes !== []))) {
            throw new \InvalidArgumentException('Invalid feature policy');
        }

        $byId = [];
        foreach ($types as $type) {
            if (isset($byId[$type->id]) || ($access !== Access::Public && $type->allowIndexing)
                || ($type->includeInSitemap && !($provider instanceof SitemapProvider))) {
                throw new \InvalidArgumentException('Invalid feature content types');
            }
            $byId[$type->id] = $type;
        }

        $routed = [];
        foreach ($routes as $route) {
            if (!isset($byId[$route->type])) {
                throw new \InvalidArgumentException('Public route must name a declared content type');
            }
            $routed[$route->type] = true;
        }
        if ($access === Access::Public && array_diff_key($byId, $routed) !== []) {
            throw new \InvalidArgumentException('Public content types require a route');
        }
        $this->types = $byId;
    }
}

final class Registry
{
    /** @var array<string, Feature> */
    private array $features = [];

    /** @var array<string, list<array{Feature, Route}>> */
    private array $routes = [];

    /** @return array<string, Feature> */
    public function features(): array
    {
        return $this->features;
    }

    public function register(Feature $feature): void
    {
        if (isset($this->features[$feature->id])) {
            throw new \InvalidArgumentException('Duplicate feature ID');
        }

        $next = $this->routes;
        foreach (array_unique($feature->languages) as $locale) {
            foreach ($feature->routes as $route) {
                foreach ($next[$locale] ?? [] as [, $existing]) {
                    if ($route->overlaps($existing)) {
                        throw new \InvalidArgumentException('Overlapping localized public routes');
                    }
                }
                $next[$locale][] = [$feature, $route];
            }
        }

        $this->features[$feature->id] = $feature;
        $this->routes = $next;
    }

    /** @return array{Feature, ContentType}|null */
    public function match(string $canonicalPath): ?array
    {
        if (PublicPath::normalize($canonicalPath) !== $canonicalPath) {
            return null;
        }
        foreach ($this->routes[PublicPath::locale($canonicalPath)] ?? [] as [$feature, $route]) {
            if ($route->matches($canonicalPath)) {
                return [$feature, $feature->types[$route->type]];
            }
        }
        return null;
    }
}
