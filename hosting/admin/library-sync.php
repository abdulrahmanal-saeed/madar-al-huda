<?php
declare(strict_types=1);

// This protocol changes transport only; the original library shape is preserved.
const LIBRARY_V2_PART_BYTES = 256 * 1024;
const LIBRARY_V2_MAX_BYTES = 16 * 1024 * 1024;
const LIBRARY_V2_MAX_SECTIONS = 256;
const LIBRARY_V2_MAX_PARTS = 512;

/** Activate larger publications only after the new client has been released. */
function libraryPublishLimit(): int
{
    return getenv('MADAR_LIBRARY_V2_LARGE') === '1'
        ? LIBRARY_V2_MAX_BYTES : FEED_MAX_BYTES;
}

function libraryV2Json(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Separate stable top-level sections and the largest known section groups. */
function libraryV2Sections(array $payload): Generator
{
    foreach ($payload as $key => $value) {
        if (in_array($key, ['library', 'adhkar', 'appearance'], true)
            && is_array($value) && $value !== []
            && count(array_filter(array_keys($value), 'is_string')) === count($value)) {
            foreach ($value as $child => $section) {
                yield [[$key, $child], $section];
            }
        } else {
            yield [[(string) $key], $value];
        }
    }
}

function libraryV2SectionId(array $path): string
{
    return hash('sha256', libraryV2Json($path));
}

function libraryV2Manifest(array $payload): array
{
    $sections = [];
    $bytes = 0;
    $parts = 0;
    foreach (libraryV2Sections($payload) as [$path, $section]) {
        $encoded = libraryV2Json($section);
        $length = strlen($encoded);
        $bytes += $length;
        if ($bytes > LIBRARY_V2_MAX_BYTES || count($sections) >= LIBRARY_V2_MAX_SECTIONS) {
            throw new LengthException('Library exceeds modular feed limits');
        }
        $hashes = [];
        for ($offset = 0; $offset < $length; $offset += LIBRARY_V2_PART_BYTES) {
            $hashes[] = hash('sha256', substr($encoded, $offset, LIBRARY_V2_PART_BYTES));
            if (++$parts > LIBRARY_V2_MAX_PARTS) {
                throw new LengthException('Too many library parts');
            }
        }
        $sections[] = [
            'id' => libraryV2SectionId($path), 'path' => $path, 'bytes' => $length,
            'hash' => hash('sha256', $encoded), 'parts' => $hashes,
        ];
    }
    return ['protocol' => 2, 'partBytes' => LIBRARY_V2_PART_BYTES,
        'bytes' => $bytes, 'sections' => $sections];
}

/** Only serve a part matching the requested content hash in the current public projection. */
function libraryV2Part(array $payload, string $id, int $part, string $hash): ?string
{
    if (!preg_match('/^[0-9a-f]{64}$/D', $id)
        || !preg_match('/^[0-9a-f]{64}$/D', $hash)
        || $part < 0 || $part >= LIBRARY_V2_MAX_PARTS) {
        return null;
    }
    foreach (libraryV2Sections($payload) as [$path, $section]) {
        if (libraryV2SectionId($path) !== $id) continue;
        $encoded = libraryV2Json($section);
        $offset = $part * LIBRARY_V2_PART_BYTES;
        if ($offset >= strlen($encoded)) return null;
        $chunk = substr($encoded, $offset, LIBRARY_V2_PART_BYTES);
        return hash_equals($hash, hash('sha256', $chunk)) ? $chunk : null;
    }
    return null;
}

function serveLibraryV2(PDO $db): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    $published = $db->query('SELECT published FROM library WHERE id = 1')->fetchColumn();
    if (!is_string($published)) {
        http_response_code(404);
        exit;
    }
    $payload = libraryPublicPayload($db, json_decode($published, true, 64, JSON_THROW_ON_ERROR));
    if (($_GET['feed'] ?? '') === 'library-manifest') {
        try {
            $body = libraryV2Json(libraryV2Manifest($payload));
        } catch (LengthException $error) {
            http_response_code(413);
            exit;
        }
    } else {
        $id = $_GET['id'] ?? null;
        $part = $_GET['part'] ?? null;
        $hash = $_GET['hash'] ?? null;
        if (!is_string($id) || !is_string($part) || !preg_match('/^[0-9]{1,3}$/D', $part) || !is_string($hash)) {
            http_response_code(400);
            exit;
        }
        $chunk = libraryV2Part($payload, $id, (int) $part, $hash);
        if ($chunk === null) {
            // Publication changed since the manifest was read; retry next refresh.
            http_response_code(409);
            exit;
        }
        $body = libraryV2Json(['data' => base64_encode($chunk)]);
    }
    $etag = '"' . hash('sha256', $body) . '"';
    header('ETag: ' . $etag);
    if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    if ($method === 'GET') echo $body;
    exit;
}
