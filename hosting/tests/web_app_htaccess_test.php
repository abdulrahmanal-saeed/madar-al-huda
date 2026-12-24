<?php
declare(strict_types=1);
require __DIR__ . '/../web-app/install-htaccess.php';
function whCheck(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

$block = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../web-app/root.htaccess'));
$hostinger = "# Hostinger\nRewriteEngine On\nRewriteCond %{HTTPS} off\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]\n";

$first = madarMergeHtaccess($hostinger, $block);
whCheck(str_starts_with($first, '# BEGIN Madar web app'), 'block first');
whCheck(str_contains($first, 'RewriteCond %{HTTPS} off'), 'existing rules kept');
whCheck(madarMergeHtaccess($first, $block) === $first, 'idempotent');

$changed = str_replace('download|web-app', 'download|web-app|extra', $block);
whCheck($changed !== $block, 'fixture changes the block');
$second = madarMergeHtaccess($first, $changed);
whCheck(substr_count($second, '# BEGIN Madar web app') === 1, 'one block after update');
whCheck(str_contains($second, 'web-app|extra') && str_contains($second, 'RewriteCond %{HTTPS} off'), 'updated in place');
whCheck(madarMergeHtaccess('', $block) === trim($block) . "\n", 'empty file');
whCheck(str_contains($block, "RewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^tafsir-journey-data/units/QTJ-[0-9]{3}\\.json$ - [R=404,L]"),
    'only missing units return 404, so readers can show the pending review state');
whCheck(strpos($block, 'RewriteRule ^tafsir-journey-(data|media)') < strpos($block, 'RewriteRule ^ /web-app/index.html'),
    'released unit data and media stay outside the SPA fallback');

// M6: the website takes only its own addresses, only while its switch file is there, and never «/» with a query (site_routes_apache.py asks a real Apache).
whCheck(substr_count($block, 'RewriteCond %{DOCUMENT_ROOT}/.madar-site-on -f') === 2 && substr_count($block, '/madar-public/index.php [L]') === 2, 'both website rules wait for the switch');
whCheck(str_contains($block, "RewriteCond %{QUERY_STRING} ^$\nRewriteRule ^(?:index\\.html)?$ /madar-public/index.php [L]"), 'the main address with a query stays the app\'s');
whCheck(strpos($block, 'RewriteRule ^madar-public(?:/|$) - [L]') < strpos($block, '.madar-site-on'), 'the website\'s own folder is not rewritten again');
whCheck(substr_count($block, "RewriteCond %{DOCUMENT_ROOT}/.madar-identity-on -f\nRewriteRule") === 2 && substr_count($block, '/madar-public/app-page.php [L]') === 2, 'the identity waits for its file, and the built page is the last rule without it');
whCheck(strpos($block, 'RewriteRule ^(admin|app|') < strpos($block, 'app-page.php') && str_ends_with(trim(substr($block, 0, (int) strpos($block, '</IfModule>', (int) strpos($block, 'RewriteEngine')))), 'RewriteRule ^ /web-app/index.html [L]'), 'and never touches a server folder');

foreach (['admin', 'app', 'Prophet\sStories', 'privacy', '\.well-known', 'madar-web', 'download'] as $kept) {
    whCheck(str_contains($block, $kept), "excludes $kept");
}
$appHtaccess = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../web-app/app.htaccess'));
whCheck(str_contains($block, 'Header set Referrer-Policy "no-referrer"'), 'root web app forces no-referrer');
whCheck(str_contains($appHtaccess, 'Header set Referrer-Policy "no-referrer"') && !str_contains($appHtaccess, 'strict-origin-when-cross-origin'), 'web-app assets force no-referrer (preview token never leaks)');
whCheck(strpos($block, 'RewriteRule ^(admin|app|') < strpos($block, 'RewriteRule ^ /web-app/index.html'), 'reserved /app/ shared-link landing stays outside SPA fallback');
try { madarMergeHtaccess('', 'RewriteEngine On'); throw new LogicException('accepted a block without markers'); }
catch (InvalidArgumentException) {}
echo "web app htaccess: ok\n";
