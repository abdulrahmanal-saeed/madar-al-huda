<?php
declare(strict_types=1);

use Madar\PublicWeb\Hub;
use Madar\PublicWeb\Registry;
use Madar\PublicWeb\Renderer;
use Madar\PublicWeb\Seo;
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

if (!is_file(__DIR__ . '/.enabled') || is_link(__DIR__ . '/.enabled')) {
    respondError(404, $arabic);
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    respondError(405, $arabic);
}

try {
    $registry = new Registry();
    Hub::register($registry);
    $seo = new Seo($registry);
    $sitemap = new Sitemap($registry, $seo);

    if ($path === '/robots.txt') {
        $body = "User-agent: *\nDisallow:\n";
        foreach (['MADAR_GPTBOT' => 'GPTBot', 'MADAR_GOOGLE_EXTENDED' => 'Google-Extended'] as $setting => $agent) {
            if (getenv($setting) !== 'allow') {
                $body .= "\nUser-agent: $agent\nDisallow: /\n";
            }
        }
        respond(200, 'text/plain', $body . "\nSitemap: " . Seo::ORIGIN . "/sitemap.xml\n");
    }
    if ($path === '/sitemap.xml' || preg_match(Sitemap::CHILD_ROUTE, $path, $section)) {
        $body = $path === '/sitemap.xml' ? $sitemap->index() : $sitemap->section($section[1], $section[2]);
        if ($body === null) {
            respondError(404, $arabic);
        }
        respond(200, 'application/xml', $body);
    }

    $resolved = $seo->resolve($path);
    if ($resolved === null) {
        respondError(404, $arabic);
    }
    if ($path !== $resolved->page->path || $query !== null) {
        header('Location: ' . $resolved->page->path, true, 308);
        exit;
    }
    if (!$resolved->indexable()) {
        header('X-Robots-Tag: noindex, follow');
    }
    respond(200, 'text/html', (new Renderer($seo))->page($resolved));
} catch (Throwable $exception) {
    error_log('Madar public web: ' . $exception::class);
    respondError(503, $arabic);
}
