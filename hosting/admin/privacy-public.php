<?php
if (!defined('MADAR_ADMIN')) {
    http_response_code(404);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; font-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
header('Strict-Transport-Security: max-age=31536000');
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    exit;
}
require_once __DIR__ . '/privacy-page.php';
// The versions the owner approved. This address never fails for want of them: the built policy is always there.
$level = ob_get_level();
try {
    $site = Madar\PublicWeb\Store::read(dirname(__DIR__, 2) . '/.madar-admin/site');
    echo privacyPageHtml(is_array($site['legal']['privacy'] ?? null) ? $site['legal']['privacy'] : []);
} catch (Throwable $exception) {
    error_log('Madar privacy page: ' . $exception::class);
    while (ob_get_level() > $level) ob_end_clean();
    echo privacyPageHtml([]);
}
exit;
