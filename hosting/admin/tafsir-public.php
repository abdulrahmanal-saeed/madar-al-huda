<?php
declare(strict_types=1);

/**
 * First-party read API for the website.
 *
 * The website is the Flutter web build, so it cannot read SQLite locally. It
 * asks these endpoints instead, and they read the same published, versioned
 * data the mobile app downloads. No external tafsir provider is involved.
 *
 *   ?feed=tafsir-manifest
 *   ?feed=tafsir&book=ar-ibn-kathir&ayah=2:255
 *   ?feed=tafsir-search&book=ar-ibn-kathir&q=رحمة
 *
 * Only published versions are served; import files and the dashboard stay
 * private.
 */

function tafsirPublicBook(string $value): string
{
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/', $value)) {
        throw new InvalidArgumentException('book');
    }
    return $value;
}

function tafsirPublicRespond(int $status, array $payload, ?string $etag = null,
    int $maxAge = 300): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=' . $maxAge);
    if ($etag !== null) {
        header('ETag: "' . $etag . '"');
        $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), " \t\"");
        if ($ifNoneMatch !== '' && hash_equals($etag, $ifNoneMatch)) {
            http_response_code(304);
            exit;
        }
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo encode($payload);
    }
    exit;
}

function tafsirPublicFail(int $status, string $code, string $message): never
{
    tafsirPublicRespond($status, ['error' => $code, 'message' => $message], null, 0);
}

function tafsirServeManifest(PDO $db): never
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        tafsirPublicFail(405, 'method_not_allowed', 'GET only');
    }
    $path = tafsirPublicRoot() . '/manifest.json';
    if (is_file($path) && !is_link($path)) {
        $body = (string) file_get_contents($path);
        $decoded = json_decode($body, true);
        if (is_array($decoded) && isset($decoded['books'])) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: public, max-age=60');
            $etag = hash('sha256', $body);
            header('ETag: "' . $etag . '"');
            if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), " \t\"") === $etag) {
                http_response_code(304);
                exit;
            }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
                echo $body;
            }
            exit;
        }
    }
    // No published file yet: describe what the dashboard has published.
    $manifest = tafsirManifest($db);
    if ($manifest['books'] === []) {
        tafsirPublicFail(404, 'no_publication', 'No tafsir is published yet.');
    }
    tafsirPublicRespond(200, $manifest, hash('sha256', encode($manifest)), 60);
}

function tafsirServeAyah(PDO $db): never
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        tafsirPublicFail(405, 'method_not_allowed', 'GET only');
    }
    $allowed = ['feed', 'book', 'ayah'];
    foreach (array_keys($_GET) as $key) {
        if (!in_array($key, $allowed, true)) {
            tafsirPublicFail(400, 'invalid_parameters', 'Unexpected parameter.');
        }
    }
    try {
        $bookId = tafsirPublicBook((string) ($_GET['book'] ?? ''));
    } catch (InvalidArgumentException) {
        tafsirPublicFail(400, 'invalid_parameters', 'book must be a known id.');
    }
    $ayah = (string) ($_GET['ayah'] ?? '');
    if (!tafsirValidAyah($ayah)) {
        tafsirPublicFail(400, 'invalid_parameters', 'ayah must be surah:ayah.');
    }
    try {
        $result = tafsirRead($db, $bookId, $ayah);
    } catch (Throwable $failure) {
        error_log('Madar tafsir feed: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
        tafsirPublicFail(503, 'unavailable', 'The tafsir could not be read.');
    }
    if ($result === null) {
        tafsirPublicFail(404, 'not_found', 'No published tafsir for that book and ayah.');
    }
    $etag = hash('sha256', encode($result));
    tafsirPublicRespond(200, $result, $etag);
}

function tafsirServeSearch(PDO $db): never
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        tafsirPublicFail(405, 'method_not_allowed', 'GET only');
    }
    $allowed = ['feed', 'book', 'q'];
    foreach (array_keys($_GET) as $key) {
        if (!in_array($key, $allowed, true)) {
            tafsirPublicFail(400, 'invalid_parameters', 'Unexpected parameter.');
        }
    }
    try {
        $bookId = tafsirPublicBook((string) ($_GET['book'] ?? ''));
        $result = tafsirSearch($db, $bookId, (string) ($_GET['q'] ?? ''));
    } catch (InvalidArgumentException $failure) {
        tafsirPublicFail(400, 'invalid_parameters', $failure->getMessage());
    } catch (Throwable $failure) {
        error_log('Madar tafsir search: ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine());
        tafsirPublicFail(503, 'unavailable', 'The search could not run.');
    }
    tafsirPublicRespond(200, $result, hash('sha256', encode($result)), 60);
}
