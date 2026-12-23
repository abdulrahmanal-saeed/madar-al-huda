<?php
declare(strict_types=1);

/*
 * M6-02: the web app's first page and its install file with the published identity. Whatever goes wrong here, the built file is sent as it is:
 * the app must open even when the identity cannot be read.
 */
$root = dirname(__DIR__);
$manifest = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) === '/manifest.json';
$body = @file_get_contents($root . '/web-app/' . ($manifest ? 'manifest.json' : 'index.html'));
if ($body === false) {
    http_response_code(503);
    header('Retry-After: 60');
    exit;
}
try {
    require __DIR__ . '/src/Store.php';
    require __DIR__ . '/src/Shell.php';
    $identity = Madar\PublicWeb\Store::read(dirname($root) . '/.madar-admin/site')['identity'] ?? null;
    if (is_array($identity)) {
        $identity = Madar\PublicWeb\Shell::present($identity, $root);
        $body = $manifest ? Madar\PublicWeb\Shell::manifest($body, $identity) : Madar\PublicWeb\Shell::html($body, $identity);
    }
} catch (Throwable $error) {
    error_log('Web app identity: ' . $error->getMessage());
}
$tag = '"' . substr(hash('sha256', $body), 0, 32) . '"';
header('Content-Type: ' . ($manifest ? 'application/manifest+json' : 'text/html') . '; charset=utf-8');
header('Cache-Control: no-cache');
header('ETag: ' . $tag);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
if (in_array($tag, array_map(static fn (string $t): string => preg_replace('/^W\/|-gzip(?="$)|-br(?="$)/', '', trim($t)), explode(',', (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))), true)) {
    http_response_code(304);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
    echo $body;
}
