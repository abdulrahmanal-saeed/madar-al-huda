<?php
declare(strict_types=1);

/*
 * Public journey feeds for the app, so a new standard journey reaches the
 * app without an app release.
 *
 *   ?feed=journeys                                  the released catalog
 *   ?feed=journey-session&journey=ID&session=ID     one session's documents
 *
 * Both read only what jrnStageBundle() stages: journeys the owner released
 * and switched on, at their released revision. A journey is listed only when
 * every one of its sessions still has a standing approval, so the title of a
 * session that is not approved is never sent. Drafts, review notes, source
 * ids and anything held back never leave the server.
 */

require_once __DIR__ . '/journeys-imports.php';

const JRN_PUBLIC_ID = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,95}$/D';

/**
 * The body of one public journey feed, or null when there is nothing to
 * serve (an unknown feed, a bad id, or a journey or session that is not
 * released). Reads only; it never writes a public file.
 */
function jrnPublicPayload(PDO $db, string $feed, array $query, ?int $now = null): ?array
{
    $bundle = jrnStageBundle($db, $now);
    $files = $bundle['files'];
    $complete = [];
    foreach (json_decode($files['catalog.json'], true, 64, JSON_THROW_ON_ERROR)['journeys'] as $row) {
        // A journey with any session held back is withheld whole.
        if ($row['staged'] !== $row['sessions']) continue;
        $path = $row['definition'];
        if (!isset($files[$path])) continue;
        $complete[$row['id']] = ['row' => $row, 'definition' => json_decode($files[$path], true, 64, JSON_THROW_ON_ERROR)];
    }
    if ($feed === 'journeys') {
        $journeys = [];
        foreach ($complete as $id => $entry) {
            $row = $entry['row'];
            unset($row['staged']);
            $row['definition'] = $entry['definition'];
            $journeys[] = $row;
        }
        return ['version' => 1, 'journeys' => $journeys];
    }
    if ($feed === 'journey-session') {
        $journey = $query['journey'] ?? null;
        $session = $query['session'] ?? null;
        if (!is_string($journey) || !is_string($session) || preg_match(JRN_PUBLIC_ID, $journey) !== 1
            || preg_match(JRN_PUBLIC_ID, $session) !== 1 || !isset($complete[$journey])) {
            return null;
        }
        $file = $files["$journey/sessions/$session.json"] ?? null;
        return $file === null ? null : json_decode($file, true, 64, JSON_THROW_ON_ERROR);
    }
    return null;
}

/** Serves a public journey feed with an ETag, as the other public feeds do. */
function serveJourneysFeed(PDO $db, string $feed, array $query): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    try {
        $payload = jrnPublicPayload($db, $feed, $query);
    } catch (Throwable $error) {
        error_log('Madar journeys feed: ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
        http_response_code(503);
        exit;
    }
    if ($payload === null) {
        http_response_code(404);
        exit;
    }
    $body = catalogJson($payload);
    if (defined('FEED_MAX_BYTES') && strlen($body) > FEED_MAX_BYTES) {
        http_response_code(503);
        exit;
    }
    $etag = '"' . hash('sha256', $body) . '"';
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    if ($method === 'GET') echo $body;
    exit;
}
