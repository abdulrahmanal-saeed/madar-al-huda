<?php
declare(strict_types=1);

use Madar\PublicWeb\Access;
use Madar\PublicWeb\ContentType;
use Madar\PublicWeb\Feature;
use Madar\PublicWeb\Page;
use Madar\PublicWeb\Publication;
use Madar\PublicWeb\Registry;
use Madar\PublicWeb\Route;
use Madar\PublicWeb\Seo;
use Madar\PublicWeb\Sitemap;
use Madar\PublicWeb\SitemapProvider;

require __DIR__ . '/../public-web/src/bootstrap.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$provider = new class implements SitemapProvider {
    public const SIZE = 60_000;
    public const PAGE_SIZE = 5_000;
    public array $withdrawn = [];

    public function find(string $path): ?Page
    {
        if (!preg_match('~\A/ar/catalog/([1-9][0-9]*)/\z~', $path, $segments)) {
            return null;
        }
        $id = (int) $segments[1];
        if ($id > self::SIZE) {
            return null;
        }
        return new Page((string) $id, 'record', $path, Access::Public,
            isset($this->withdrawn[$id]) ? Publication::Withdrawn : Publication::Published,
            true, true, 'Test ' . $id, 'Fixture description', ['Fixture content'],
            allowIndexing: $id !== 3,
            modifiedAt: $id === 1 ? new DateTimeImmutable('2026-10-01T04:30:00Z') : null);
    }

    public function sitemapPartitions(): iterable
    {
        for ($i = 1; $i <= self::SIZE / self::PAGE_SIZE; ++$i) {
            yield (string) $i;
        }
        yield 'empty';
    }

    public function sitemapPaths(string $partition): iterable
    {
        if ($partition === 'empty') {
            yield '/ar/catalog/missing/';
            return;
        }
        $start = ((int) $partition - 1) * self::PAGE_SIZE + 1;
        for ($i = $start; $i < $start + self::PAGE_SIZE; ++$i) {
            yield '/ar/catalog/' . $i . '/';
        }
        yield '/ar/catalog/' . $start . '/';
        yield '/ar/catalog/' . $start;
    }
};

$registry = new Registry();
$registry->register(new Feature('catalog', Access::Public, [
    new ContentType('record', 'WebPage', false, true, true),
], ['ar'], [new Route('record', '/catalog/{id}')], $provider, 'fixture:catalog'));
$seo = new Seo($registry);
$sitemap = new Sitemap($registry, $seo);

$index = simplexml_load_string($sitemap->index());
check(count($index->sitemap) === 12, 'Large catalog should split into 12 nonempty partitions');
check((string) $index->sitemap[11]->loc === Seo::ORIGIN . '/sitemap-catalog.12.xml', 'Root-level sitemap child');
check(preg_match(Sitemap::CHILD_ROUTE, '/sitemap-feature-name.set-one.xml', $parts) === 1
    && array_slice($parts, 1) === ['feature-name', 'set-one'], 'Feature and partition labels must be unambiguous');
check($sitemap->section('catalog', 'empty') === null, 'Empty sitemap should not serve a document');
check($sitemap->section('catalog', 'unknown') === null, 'Unknown partition should not serve a document');

$count = 0;
for ($i = 1; $i <= 12; ++$i) {
    $section = simplexml_load_string($sitemap->section('catalog', (string) $i));
    $count += count($section->url);
}
check($count === 59_999, 'Each eligible page should occur in its partition once');

$section = simplexml_load_string($sitemap->section('catalog', '1'));
check((string) $section->url[0]->lastmod === '2026-10-01T04:30:00+00:00', 'Reliable lastmod must survive serialization');
check(!isset($section->url[1]->lastmod), 'Invented lastmod');
$provider->withdrawn[1] = true;
check($seo->resolve('/ar/catalog/1/') === null, 'Withdrawn route should disappear');
$fresh = simplexml_load_string($sitemap->section('catalog', '1'));
check((string) $fresh->url[0]->loc === Seo::ORIGIN . '/ar/catalog/2/', 'Withdrawal left a stale sitemap entry');

echo "public web sitemap checks passed for 60,000 synthetic records\n";
