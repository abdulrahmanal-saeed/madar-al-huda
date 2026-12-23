<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

interface SitemapProvider extends ContentProvider
{
    /** Stable partition IDs. Each partition must stay below the protocol limits. */
    public function sitemapPartitions(): iterable;

    /** Yield bounded canonical paths. The engine rechecks their current eligibility. */
    public function sitemapPaths(string $partition): iterable;
}

final class Sitemap
{
    private const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const MAX_ENTRIES = 50_000;
    private const MAX_BYTES = 52_428_800;
    private const PARTITION_PATTERN = '[a-z0-9][a-z0-9-]{0,63}';
    public const CHILD_ROUTE = '~\A/sitemap-(' . self::PARTITION_PATTERN . ')\.(' . self::PARTITION_PATTERN . ')\.xml\z~';

    public function __construct(private readonly Registry $registry, private readonly Seo $seo)
    {
    }

    /** @param list<string> $also full addresses of sitemaps this site keeps elsewhere */
    public function index(array $also = []): ?string
    {
        $xml = self::document('sitemapindex');
        $count = 0;
        foreach ($this->registry->features() as $feature) {
            if (!($feature->provider instanceof SitemapProvider)) {
                continue;
            }
            foreach ($this->partitions($feature->provider) as $partition) {
                if (!$this->pages($feature, $partition)->valid()) {
                    continue;
                }
                self::checkLimits(++$count);
                $xml->startElement('sitemap');
                $xml->writeElement('loc', Seo::ORIGIN . '/sitemap-' . $feature->id . '.' . $partition . '.xml');
                $xml->endElement();
            }
        }

        foreach ($also as $address) {
            self::checkLimits(++$count);
            $xml->startElement('sitemap');
            $xml->writeElement('loc', $address);
            $xml->endElement();
        }

        return $count === 0 ? null : self::finish($xml);
    }

    public function section(string $featureId, string $partition): ?string
    {
        $feature = $this->registry->features()[$featureId] ?? null;
        if ($feature === null || !($feature->provider instanceof SitemapProvider)
            || !in_array($partition, $this->partitions($feature->provider), true)) {
            return null;
        }

        $xml = self::document('urlset');
        $count = 0;
        foreach ($this->pages($feature, $partition) as $page) {
            $xml->startElement('url');
            $xml->writeElement('loc', Seo::ORIGIN . $page->path);
            if ($page->modifiedAt !== null) {
                $xml->writeElement('lastmod', $page->modifiedAt->format(DATE_ATOM));
            }
            $xml->endElement();
            ++$count;
        }

        return $count === 0 ? null : self::finish($xml);
    }

    /** @return list<string> */
    private function partitions(SitemapProvider $provider): array
    {
        $seen = [];
        $count = 0;
        foreach ($provider->sitemapPartitions() as $partition) {
            self::checkLimits(++$count);
            if (!is_string($partition) || !preg_match('~\A' . self::PARTITION_PATTERN . '\z~', $partition)
                || isset($seen[$partition])) {
                throw new \UnexpectedValueException('Invalid or repeated sitemap partition');
            }
            $seen[$partition] = $partition;
        }
        return array_values($seen);
    }

    /** @return \Generator<int, Page> */
    private function pages(Feature $feature, string $partition): \Generator
    {
        $provider = $feature->provider;
        if (!($provider instanceof SitemapProvider)) {
            return;
        }
        $seen = [];
        $count = 0;
        foreach ($provider->sitemapPaths($partition) as $path) {
            self::checkLimits(++$count);
            if (!is_string($path) || PublicPath::normalize($path) !== $path || isset($seen[$path])) {
                continue;
            }

            $resolved = $this->seo->resolve($path);
            if ($resolved !== null && $resolved->feature === $feature && $resolved->inSitemap()) {
                $seen[$path] = true;
                yield $resolved->page;
            }
        }
    }

    private static function checkLimits(int $count): void
    {
        if ($count > self::MAX_ENTRIES) {
            throw new \LengthException('Sitemap entry limit exceeded. Split the partition.');
        }
    }

    private static function document(string $element): \XMLWriter
    {
        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, $element, self::NS);
        return $xml;
    }

    private static function finish(\XMLWriter $xml): string
    {
        $xml->endElement();
        $xml->endDocument();
        $body = $xml->outputMemory();
        if (strlen($body) > self::MAX_BYTES) {
            throw new \LengthException('Sitemap byte limit exceeded. Split the partition.');
        }
        return $body;
    }
}
