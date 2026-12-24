<?php
declare(strict_types=1);

require_once __DIR__ . '/books.php';

/*
 * What the app asks for (M7-06), all of it read only:
 *
 *   ?feed=books                        the published books
 *   ?feed=book&id=ID&v=SHA256          the file of one of them, whole or in parts
 *   ?feed=book-cover&id=ID&v=16HEX     its cover
 *
 * A file is given only while its book is published, its permission still runs and the version asked for is the one readers have. Drafts, the
 * proof of the right and every other file stay here. Nothing about who asked is written down.
 */

const BOOK_FEEDS = ['books', 'book', 'book-cover'];

function booksPublicBody(PDO $db, ?int $now = null): string
{
    return catalogJson(booksPayload($db, $now));
}

/** The file behind a public address, or null. @return array{path: string, sha256: string, type: string}|null */
function booksPublicFile(PDO $db, string $feed, string $id, string $version, ?int $now = null): ?array
{
    if (preg_match('/^bk-[a-f0-9]{12}$/D', $id) !== 1 || preg_match('/^[a-f0-9]{16}(?:[a-f0-9]{48})?$/D', $version) !== 1) return null;
    $body = booksLive($db)[$id]['body'] ?? null;
    if ($body === null || bookOver($body, $now)) return null;
    $want = $feed === 'book' ? $body['file'] : $body['cover'];
    if ($want === null || !hash_equals($feed === 'book' ? $want['sha256'] : substr($want['sha256'], 0, 16), $version)) return null;
    $path = mediaPrivateFolder('files') . '/' . $want['sha256'] . '.' . ($feed === 'book' ? 'pdf' : $want['ext']);
    // The size is looked at here; the app checks the whole digest of what it got.
    if (is_link($path) || !is_file($path) || filesize($path) !== $want['bytes']) return null;
    return ['path' => $path, 'sha256' => $want['sha256'], 'type' => $feed === 'book' ? 'application/pdf' : ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$want['ext']]];
}

/** [from, to] of a Range header, null when there is none, false when it cannot be met. */
function booksRange(string $header, int $size): array|false|null
{
    if (preg_match('/^bytes=(\d{0,15})-(\d{0,15})$/D', $header, $m) !== 1 || $m[1] . $m[2] === '') return null;
    [$from, $to] = $m[1] === '' ? [max(0, $size - (int) $m[2]), $size - 1] : [(int) $m[1], $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2])];
    return $from > $to || $from >= $size ? false : [$from, $to];
}

function serveBooksFeed(PDO $db, string $feed, array $query): never
{
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-cache');
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['GET', 'HEAD'], true)) { header('Allow: GET, HEAD'); http_response_code(405); exit; }
    try {
        if ($feed === 'books') {
            $body = booksPublicBody($db);
            $etag = '"' . hash('sha256', $body) . '"';
            header('Content-Type: application/json; charset=utf-8');
            header('ETag: ' . $etag);
            if (in_array($etag, [$_SERVER['HTTP_IF_NONE_MATCH'] ?? '', $_SERVER['HTTP_X_IF_NONE_MATCH'] ?? ''], true)) { http_response_code(304); exit; }
            if ($method === 'GET') echo $body;
            exit;
        }
        $file = booksPublicFile($db, $feed, is_string($query['id'] ?? null) ? $query['id'] : '', is_string($query['v'] ?? null) ? $query['v'] : '');
    } catch (Throwable $error) {
        error_log('Madar books feed: ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
        http_response_code(503);
        exit;
    }
    header('X-Robots-Tag: noindex, nofollow');
    if ($file === null) { http_response_code(404); exit; }
    $size = (int) filesize($file['path']);
    [$from, $to] = [0, $size - 1];
    header('Content-Type: ' . $file['type']);
    header('ETag: "' . $file['sha256'] . '"');
    if ($feed === 'book') {
        header('Accept-Ranges: bytes');
        header('Content-Disposition: attachment; filename="book.pdf"');   // never a page of this site
        $range = booksRange((string) ($_SERVER['HTTP_RANGE'] ?? ''), $size);
        if ($range === false) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        if ($range !== null) { [$from, $to] = $range; http_response_code(206); header("Content-Range: bytes $from-$to/$size"); }
    }
    header('Content-Length: ' . ($to - $from + 1));
    if ($method === 'HEAD') exit;
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    while (ob_get_level() > 0) ob_end_clean();
    $in = fopen($file['path'], 'rb');
    if ($in === false) exit;
    fseek($in, $from);
    for ($left = $to - $from + 1; $left > 0 && !feof($in) && !connection_aborted(); $left -= strlen($part)) {
        $part = (string) fread($in, min(1048576, $left));
        if ($part === '') break;
        echo $part;
        flush();
    }
    fclose($in);
    exit;
}
