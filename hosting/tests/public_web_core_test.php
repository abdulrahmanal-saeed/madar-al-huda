<?php
declare(strict_types=1);

use Madar\PublicWeb\Access;
use Madar\PublicWeb\ContentProvider;
use Madar\PublicWeb\ContentType;
use Madar\PublicWeb\Feature;
use Madar\PublicWeb\Page;
use Madar\PublicWeb\Publication;
use Madar\PublicWeb\PublicPath;
use Madar\PublicWeb\Registry;
use Madar\PublicWeb\Route;
use Madar\PublicWeb\Seo;
use Madar\PublicWeb\SitemapProvider;

require __DIR__ . '/../public-web/src/bootstrap.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $attempt, string $message): void
{
    try {
        $attempt();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
}

function fixture(string $path, array $overrides = []): Page
{
    return new Page(...array_replace([
        'id' => 'lesson-123',
        'type' => 'lesson',
        'path' => $path,
        'access' => Access::Public,
        'publication' => Publication::Published,
        'approved' => true,
        'licensedForWeb' => true,
        'title' => str_starts_with($path, '/ar/') ? 'درس تجريبي' : 'Sample lesson',
        'description' => 'Test description',
        'paragraphs' => ['Synthetic text'],
        'sources' => ['Verified fixture source'],
    ], $overrides));
}

$provider = new class implements SitemapProvider {
    /** @var array<string, Page> */
    public array $pages = [];

    public function find(string $path): ?Page
    {
        return $this->pages[$path] ?? null;
    }

    public function sitemapPartitions(): iterable
    {
        return ['lessons'];
    }

    public function sitemapPaths(string $partition): iterable
    {
        return array_keys($this->pages);
    }
};

$ar = '/ar/academy/reading/first-lesson/';
$en = '/en/academy/reading/first-lesson/';
$provider->pages[$ar] = fixture($ar, ['translations' => ['en' => $en]]);
$provider->pages[$en] = fixture($en, ['translations' => ['ar' => $ar]]);
$registry = new Registry();
$seo = new Seo($registry);
check($seo->resolve($ar) === null, 'Unregistered paths must fail closed');

$type = new ContentType('lesson', 'LearningResource', true, true, true);
$route = new Route('lesson', '/academy/{course}/{lesson}');
$registry->register(new Feature('academy-fixture', Access::Public, [$type], ['ar', 'en'], [$route], $provider, 'fixture:academy'));
$registry->register(new Feature('student-records', Access::Private, [
    new ContentType('profile', 'WebPage', false, false, false),
], [], [], null, 'fixture:student-records'));

rejects(fn() => $registry->register(new Feature('overlap', Access::Public, [$type], ['ar'], [
    new Route('lesson', '/academy/reading/{lesson}'),
], $provider, 'fixture:overlap')), 'Overlapping path patterns were accepted');
rejects(fn() => new Feature('private-route', Access::Private, [$type], ['ar'], [$route], $provider, 'fixture:private'),
    'Private route was registered');
rejects(fn() => new Feature('missing-type', Access::Public, [$type], ['ar'], [
    new Route('undeclared', '/lessons'),
], $provider, 'fixture:missing'), 'Undeclared route type was accepted');
rejects(fn() => new Feature('missing-route', Access::Public, [
    $type, new ContentType('module', 'LearningResource', true, true, true),
], ['ar'], [$route], $provider, 'fixture:missing'), 'Public type without route was accepted');
rejects(fn() => new Feature('no-sitemap-provider', Access::Public, [$type], ['ar'], [$route],
    new class implements ContentProvider {
        public function find(string $path): ?Page { return null; }
    }, 'fixture:missing-sitemap'), 'Sitemap-enabled type without a sitemap provider was accepted');

$resolved = $seo->resolve(rtrim($ar, '/'));
check($resolved !== null && $resolved->inSitemap(), 'Eligible record must resolve at the canonical path');
$arabic = $seo->metadata($resolved);
$english = $seo->metadata($seo->resolve($en));
check($arabic['direction'] === 'rtl' && $english['direction'] === 'ltr', 'Direction must follow language');
check($arabic['canonical'] === Seo::ORIGIN . $ar && $arabic['title'] === 'درس تجريبي · مدار الهدى', 'Canonical and title');
check($arabic['alternates'] === ['ar' => Seo::ORIGIN . $ar, 'en' => Seo::ORIGIN . $en], 'Missing eligible Arabic pair');
check($english['alternates'] === ['en' => Seo::ORIGIN . $en, 'ar' => Seo::ORIGIN . $ar], 'Missing reciprocal English pair');
check($arabic['structuredData']['@type'] === 'LearningResource', 'Fixture addition must reuse metadata engine');
check(!isset($arabic['structuredData']['dateModified']), 'Unknown dates must be omitted');

foreach ([
    ['publication' => Publication::Draft],
    ['publication' => Publication::Approved],
    ['publication' => Publication::Withdrawn],
    ['publication' => Publication::Archived],
    ['access' => Access::Private],
    ['access' => Access::Restricted],
    ['approved' => false],
    ['licensedForWeb' => false],
    ['sources' => []],
    ['id' => "\u{00A0}"],
    ['title' => "\u{200B}"],
    ['description' => "\u{202F}\u{FEFF}"],
    ['sources' => ["\u{00A0}\u{2060}"]],
    ['paragraphs' => ["\u{200B}\t\n"]],
    ['paragraphs' => [' ']],
    ['path' => $ar],
    ['type' => 'undeclared'],
] as $ineligible) {
    $provider->pages[$en] = fixture($en, $ineligible);
    check($seo->resolve($en) === null, 'Ineligible record leaked through the public engine');
    check(!isset($seo->metadata($seo->resolve($ar))['alternates']['en']), 'Ineligible peer linked through hreflang');
}

foreach ([
    ['id' => 'different-record', 'translations' => ['ar' => $ar]],
    ['translations' => []],
    ['allowIndexing' => false, 'translations' => ['ar' => $ar]],
] as $nonAlternate) {
    $provider->pages[$en] = fixture($en, $nonAlternate);
    check(!isset($seo->metadata($seo->resolve($ar))['alternates']['en']), 'Ineligible alternate was linked');
}
check($seo->resolve($en)?->inSitemap() === false, 'Public noindex page appeared in sitemap membership');

unset($provider->pages[$en]);
check($seo->resolve($en) === null, 'Deletion must apply on subsequent reads');
check($seo->metadata($seo->resolve($ar))['alternates'] === ['ar' => Seo::ORIGIN . $ar], 'Missing Arabic-only self alternate');
check($seo->resolve('/ar/student-records/') === null, 'Private registration must not claim routes');
check($seo->resolve('https://other.example' . $ar) === null, 'A foreign URL must not resolve');
check($seo->resolve($ar . '?other=1') === null, 'The resolver only accepts paths');

$registry->register(new Feature('optional-sources-fixture', Access::Public, [
    new ContentType('tool', 'WebPage', false, true, false),
], ['ar'], [new Route('tool', '/tools/{id}')], $provider, 'fixture:tools'));
$tool = '/ar/tools/sample/';
$provider->pages[$tool] = fixture($tool, ['type' => 'tool', 'sources' => []]);
check($seo->resolve($tool) !== null, 'An optional source list may be empty');
$provider->pages[$tool] = fixture($tool, ['type' => 'tool', 'sources' => [['raw' => 'projection was skipped']]]);
check($seo->resolve($tool) === null, 'Optional sources must still be rendered as verified text');

$maxPath = '/ar/' . str_repeat(str_repeat('a', 96) . '/', 10) . str_repeat('b', 49) . '/';
check(strlen($maxPath) === 1024, 'Canonical path limit fixture');
check(PublicPath::normalize($maxPath) === $maxPath, 'Path at canonical limit must normalize');
check(PublicPath::normalize(rtrim($maxPath, '/')) === $maxPath, 'Maximum path with missing slash must normalize');
check(PublicPath::normalize(substr($maxPath, 0, -1) . 'b') === null, 'Slashless alias beyond canonical limit');

echo "public web registry, access and SEO checks passed\n";
