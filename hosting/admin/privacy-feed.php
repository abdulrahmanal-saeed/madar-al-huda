<?php
declare(strict_types=1);

/* The policy in force, as words the app draws on its own screen. The page at /privacy/ stays the full one, with the request form. */
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
require_once __DIR__ . '/privacy-page.php';
// Like the page, this never fails for want of the approved versions: the built policy is always there.
try {
    $site = Madar\PublicWeb\Store::read(dirname(__DIR__, 2) . '/.madar-admin/site');
    $policy = privacyInForce(is_array($site['legal']['privacy'] ?? null) ? $site['legal']['privacy'] : [], Madar\PublicWeb\Legal::today());
} catch (Throwable $exception) {
    error_log('Madar privacy feed: ' . $exception::class);
    $policy = require __DIR__ . '/privacy-text.php';
}
$body = json_encode([
    'version' => 1,
    'effective' => $policy['effective'],
    'text' => ['ar' => $policy['text']['ar'], 'en' => $policy['text']['en']],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$etag = '"' . hash('sha256', $body) . '"';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('Access-Control-Allow-Origin: *');
header('ETag: ' . $etag);
// The tag comes twice: some shared-hosting caches drop If-None-Match.
if (in_array($etag, [$_SERVER['HTTP_IF_NONE_MATCH'] ?? '', $_SERVER['HTTP_X_IF_NONE_MATCH'] ?? ''], true)) {
    http_response_code(304);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    echo $body;
}
exit;
