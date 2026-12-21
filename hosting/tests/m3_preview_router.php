<?php
declare(strict_types=1);

// Router for `php -S` in the local private-preview E2E. Serves the real admin
// index at /admin/ and a staged Flutter Web build at / (like root.htaccess).
$root = __DIR__;
$uri = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

$mime = static function (string $path): string {
    return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
        'html' => 'text/html; charset=utf-8',
        'js', 'mjs' => 'application/javascript; charset=utf-8',
        'json', 'map' => 'application/json; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'png' => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'wasm' => 'application/wasm',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ico' => 'image/x-icon',
        'txt' => 'text/plain; charset=utf-8',
        default => 'application/octet-stream',
    };
};

if ($uri === '/admin' || $uri === '/admin/' || str_starts_with($uri, '/admin/index.php')) {
    require $root . '/admin/index.php';
    return true;
}
if (str_starts_with($uri, '/madar-web/')) {
    $candidate = $root . '/madar-web/' . substr($uri, strlen('/madar-web/'));
    if (is_file($candidate) && !str_contains($candidate, '..')) {
        header('Content-Type: ' . $mime($candidate));
        readfile($candidate);
        return true;
    }
    http_response_code(404);
    return true;
}
if (str_starts_with($uri, '/Prophet Stories/')) {
    $candidate = $root . '/Prophet Stories/' . substr($uri, strlen('/Prophet Stories/'));
    if (is_file($candidate) && str_ends_with($candidate, '.php') && !str_contains($candidate, '..')) {
        require $candidate;
        return true;
    }
    if (is_file($candidate) && !str_contains($candidate, '..')) {
        header('Content-Type: ' . $mime($candidate));
        readfile($candidate);
        return true;
    }
    http_response_code(404);
    return true;
}
if (str_starts_with($uri, '/admin/')) {
    $candidate = $root . '/admin/' . substr($uri, strlen('/admin/'));
    if (is_file($candidate) && !str_contains($candidate, '..')) {
        header('Content-Type: ' . $mime($candidate));
        readfile($candidate);
        return true;
    }
    http_response_code(404);
    return true;
}

// The real Flutter Web build is served at /; /app/ is reserved for the shared
// link page and must never serve the app in this test. Web-app responses never
// emit a Referer (the preview token must not leak), matching app.htaccess.
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
if ($uri === '/app' || str_starts_with($uri, '/app/')) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><title>Shared link landing</title><p>Open in the app</p>';
    return true;
}
$relative = ltrim($uri, '/');
$candidate = $root . '/web-app/' . $relative;
if ($relative !== '' && is_file($candidate) && !str_contains($candidate, '..')) {
    header('Content-Type: ' . $mime($candidate));
    readfile($candidate);
    return true;
}
header('Content-Type: text/html; charset=utf-8');
readfile($root . '/web-app/index.html');
return true;
