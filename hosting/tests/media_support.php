<?php
declare(strict_types=1);

/*
 * M5 media tests: a private copy of the dashboard code beside a synthetic site, so ROOT, storage() and every store are real folders that
 * vanish afterwards. All bytes are made up here.
 */
$mediaTmp = sys_get_temp_dir() . '/madar-media-' . bin2hex(random_bytes(5));
mkdir("$mediaTmp/site/admin", 0700, true);
foreach (glob(__DIR__ . '/../admin/*.{php,css,js}', GLOB_BRACE) as $source) copy($source, "$mediaTmp/site/admin/" . basename($source));
if (is_dir(__DIR__ . '/../admin/data')) mkdir("$mediaTmp/site/admin/data");
register_shutdown_function(static function () use ($mediaTmp): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mediaTmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($mediaTmp);
});
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
foreach (['content', 'bulk', 'sections', 'advanced', 'appearance', 'library-media', 'storage', 'stories', 'account', 'governance', 'manage', 'episode-texts', 'articles-public', 'fiqh-public', 'library-m4', 'm1', 'm2', 'm3', 'journeys-model', 'journeys-imports', 'media-index'] as $file) {
    require_once "$mediaTmp/site/admin/$file.php";
}

function mcheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}

function mrefuse(callable $work, string $contains = ''): string
{
    try { $work(); } catch (InvalidArgumentException | RuntimeException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage() . ' (wanted "' . $contains . '")');
        return $error->getMessage();
    }
    throw new RuntimeException('FAILED: expected a refusal containing "' . $contains . '"');
}

/** A small valid PNG whose bytes depend on [$seed]. */
function mpng(int $seed = 0, int $side = 4): string
{
    $rows = '';
    for ($y = 0; $y < $side; $y++) { $rows .= "\0"; for ($x = 0; $x < $side; $x++) $rows .= chr(($seed * 37 + $x * 11) % 256) . chr(($seed * 91 + $y * 7) % 256) . chr($seed % 256); }
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $side, $side, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress($rows)) . $chunk('IEND', '');
}

/** Bytes that read as an MP3 (an ID3 tag and silent frames). */
function mmp3(int $seed = 0, int $frames = 12): string
{
    return "ID3\x03\0\0\0\0\0\x0aTEST" . str_pad((string) $seed, 6, '0', STR_PAD_LEFT) . str_repeat("\xff\xfb\x90\x00" . str_repeat("\0", 413), $frames);
}

function mput(string $path, string $bytes): string
{
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
    file_put_contents($path, $bytes);
    return $path;
}

/** The synthetic project: a database with a library, one journey with a cover, a design draft, lessons and stories. */
function mproject(array $body): PDO
{
    $db = database();
    $db->prepare('INSERT OR REPLACE INTO library(id, draft, revision, published) VALUES(1, ?, 5, ?)')->execute([encode($body), encode($body)]);
    return $db;
}

function mscan(PDO $db, ?array $readers = null, ?array $sources = null): array
{
    $id = mediaScanStart($db, 'test');
    do $scan = mediaScanStep($db, $id, $readers, $sources); while ($scan['status'] === 'running');
    return $scan;
}
