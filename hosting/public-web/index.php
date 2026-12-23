<?php
declare(strict_types=1);

use Madar\PublicWeb\Articles;
use Madar\PublicWeb\Engine;
use Madar\PublicWeb\Hub;
use Madar\PublicWeb\Registry;
use Madar\PublicWeb\Renderer;
use Madar\PublicWeb\Seo;
use Madar\PublicWeb\Shared;
use Madar\PublicWeb\Site;
use Madar\PublicWeb\Sitemap;

ini_set('display_errors', '0');

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/Hub.php';
require __DIR__ . '/src/Renderer.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
[$path, $query] = array_pad(explode('?', $_SERVER['REQUEST_URI'] ?? '', 2), 2, null);
$arabic = $path === '/ar' || str_starts_with($path, '/ar/');

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");

function respond(int $status, string $type, string $body): never
{
    http_response_code($status);
    header('Content-Type: ' . $type . '; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $body;
    }
    exit;
}

function respondError(int $status, bool $arabic): never
{
    header('X-Robots-Tag: noindex');
    respond($status, 'text/html', Renderer::error($status, $arabic));
}

// The switch lives beside the deployed folders, so a deployment never turns the site on or off.
$root = dirname(__DIR__);
/** The language a visitor asked for first: Arabic when it is Arabic or not said, English for every other one. */
function siteLanguage(string $accept): string
{
    $best = null;
    foreach (explode(',', $accept) as $part) {
        if (preg_match('/^\s*([A-Za-z]{2,3})(?:-[A-Za-z0-9-]+)?\s*(?:;\s*q=([01](?:\.\d{1,3})?))?\s*$/D', $part, $m) !== 1) {
            continue;
        }
        $q = isset($m[2]) ? (float) $m[2] : 1.0;
        if ($q > 0 && ($best === null || $q > $best[1])) {
            $best = [strtolower($m[1]), $q];
        }
    }
    return $best === null || $best[0] === 'ar' ? 'ar' : 'en';
}

if (!is_file($root . '/.madar-site-on') || is_link($root . '/.madar-site-on')) {
    respondError(404, $arabic);
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    respondError(405, $arabic);
}

// «/» only chooses a language. With anything in its query it is an address of the app, and never reaches this file.
if ($path === '/' || $path === '/index.html') {
    header('Vary: Accept-Language');
    header('Location: /' . siteLanguage((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) . '/', true, 302);
    exit;
}

try {
    $registry = new Registry();
    $private = dirname($root) . '/.madar-admin';
    $site = Site::read($private . '/site', Shared::file($private . '/library.sqlite3'), Engine::version(__DIR__), $root);
    $site === null ? Hub::register($registry) : $site->register($registry);
    $seo = new Seo($registry);
    $sitemap = new Sitemap($registry, $seo);
    // The app's articles are read only for their own addresses and the map. Without them the rest of the site is as it was.
    $rules = $root . '/admin/articles-model.php';
    if ($site !== null && $site->articles() !== [] && preg_match('#^/(?:(?:ar|en)/articles(?:/|$)|sitemap)#D', $path) === 1 && is_file($rules)) {
        try {
            require_once $rules;
            foreach (['ReviewedCatalog', 'PublishedLibrary', 'EditorialFeeds'] as $file) {
                require_once __DIR__ . "/src/Catalog/$file.php";
            }
            require_once __DIR__ . '/src/Articles.php';
            Articles::register($registry, $site->articles(), (string) $site->shared?->snapshot(), time());
        } catch (Throwable $exception) {
            error_log('Madar public web articles: ' . $exception::class);
        }
    }

    // The old download address leads to the page of that name once there is one. Until then it stays the page it was.
    if ($path === '/download' || $path === '/download/') {
        header('Vary: Accept-Language');
        $language = siteLanguage((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        foreach ([$language, $language === 'ar' ? 'en' : 'ar'] as $locale) {
            $to = $site?->href('site:/download/', $locale);
            if ($to !== null && $to !== '/download/') {
                header('Location: ' . $to, true, 302);
                exit;
            }
        }
        $old = is_file($root . '/download/index.html') ? file_get_contents($root . '/download/index.html') : false;
        $old === false ? respondError(404, true) : respond(200, 'text/html', $old);
    }

    if ($path === '/robots.txt') {
        // What the owner published comes first; before that, the server's own settings.
        respond(200, 'text/plain', Seo::robots($site?->crawlers() ?? ['GPTBot' => getenv('MADAR_GPTBOT') === 'allow', 'Google-Extended' => getenv('MADAR_GOOGLE_EXTENDED') === 'allow']));
    }
    if ($path === '/sitemap.xml' || preg_match(Sitemap::CHILD_ROUTE, $path, $section)) {
        $body = $path === '/sitemap.xml' ? $sitemap->index($site?->otherSitemaps() ?? []) : $sitemap->section($section[1], $section[2]);
        if ($body === null) {
            respondError(404, $arabic);
        }
        respond(200, 'application/xml', $body);
    }

    $resolved = $seo->resolve($path);
    if ($resolved === null) {
        $moved = $site?->redirect($path);
        if ($moved !== null) {
            header('Location: ' . $moved, true, 301);
            exit;
        }
        respondError(404, $arabic);
    }
    // The one question a page answers: a search in the help page. Its answer is never kept by search engines.
    if ($site !== null && $path === $resolved->page->path && $path === $site->href('site:/help/', substr($path, 1, 2)) && preg_match('/^q=([^&]{1,900})$/D', (string) $query, $asked) === 1) {
        $words = urldecode($asked[1]);
        $site->search = mb_check_encoding($words, 'UTF-8') ? mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $words) ?? ''), 0, 80) : '';
        if ($site->search !== '') {
            header('X-Robots-Tag: noindex, follow');
            $query = null;
        }
    }
    if ($path === $site?->href('site:/help/', substr($path, 1, 2))) {
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    }
    if ($path !== $resolved->page->path || $query !== null) {
        header('Location: ' . $resolved->page->path, true, 308);
        exit;
    }
    if (!$resolved->indexable()) {
        header('X-Robots-Tag: noindex, follow');
    }
    respond(200, 'text/html', (new Renderer($seo, $site))->page($resolved));
} catch (Throwable $exception) {
    error_log('Madar public web: ' . $exception::class);
    respondError(503, $arabic);
}
