<?php
declare(strict_types=1);
// The assembled admin application must start: this runs the same files the deploy ships (prepare_admin.py) and requests the dashboard and the
// public hadith feeds. A unit test that loads modules one by one cannot see a file included twice by index.php ("Cannot redeclare ..."), which is
// exactly what a deploy health check hit in production (HTTP 500 on the admin root).
function fail(string $message): never
{
    fwrite(STDERR, 'FAILED: ' . $message . "\n");
    exit(1);
}
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/madar-boot-' . bin2hex(random_bytes(4));
mkdir($tmp . '/site', 0700, true);
exec('python3 ' . escapeshellarg($root . '/hosting/prepare_admin.py') . ' ' . escapeshellarg($tmp . '/site/admin') . ' ' . escapeshellarg($tmp . '/code.txt') . ' 2>&1', $out, $code);
if ($code !== 0) fail('prepare_admin.py: ' . implode("\n", $out));

$request = static function (string $query) use ($tmp): array {
    $script = '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/admin/" . ($argv[1] === "" ? "" : "?" . $argv[1]); $_SERVER["SCRIPT_NAME"] = "/admin/index.php";'
        . ' parse_str($argv[1], $_GET); $_REQUEST = $_GET; chdir(__DIR__); ob_start(); try { require __DIR__ . "/index.php"; } finally { echo ob_get_clean(); }';
    file_put_contents($tmp . '/run.php', '<?php ' . $script);
    // index.php is included from the admin folder, so run the helper from there.
    copy($tmp . '/run.php', $tmp . '/site/admin/zz-boot-run.php');
    exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 -d log_errors=0 ' . escapeshellarg($tmp . '/site/admin/zz-boot-run.php') . ' ' . escapeshellarg($query) . ' 2>&1', $lines, $status);
    @unlink($tmp . '/site/admin/zz-boot-run.php');
    return [$status, implode("\n", $lines)];
};

foreach (['' => 'admin root', 'feed=hadith-manifest' => 'hadith manifest', 'feed=hadith-books' => 'hadith books', 'feed=hadith-search&q=x' => 'hadith search',
    'feed=hadith-position&book=a&id=mh:x-1' => 'hadith position'] as $query => $label) {
    [$status, $output] = $request((string) $query);
    if (preg_match('/Fatal error|Parse error|Cannot redeclare|Uncaught/', $output) === 1) fail($label . ' crashed: ' . substr($output, 0, 400));
    if ($status !== 0) fail($label . ' exited with ' . $status . ': ' . substr($output, 0, 400));
}
echo "admin boot checks passed\n";

// cleanup
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
@rmdir($tmp);
