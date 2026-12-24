<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-feed.php';

/*
 * Academy delivery, protocol 3.
 *
 * Protocol 2 sent the whole academy in one snapshot: the manifest had to serialize every lesson, quiz, card, activity
 * and exam just to compute the section hashes, the total passed 16 MiB and every part request re-serialized the whole
 * projection to find one chunk. This protocol keeps the same data but delivers it in the shape the reader opens it:
 *
 *   ?feed=academy-manifest&v=3                         what exists (levels, tracks, counts, exams, version) — small
 *   ?feed=academy-manifest&v=3&outline=1               same index with ordered lesson titles and quiz ids
 *   ?feed=academy-track&level=FND&track=AQD&page=0     one page of lesson summaries for a track
 *   ?feed=academy-lesson&id=FND-AQD-01                 one complete lesson (body, media, links, cards, activities, quiz)
 *   ?feed=academy-exam&exam=…                          one built exam (unchanged; keys never leave the server)
 *
 * Nothing unpublished is ever returned; quiz keys ship only for questions inside a published lesson quiz (the same
 * rule protocol 2 uses), and an exam question's key is never part of any response.
 *
 * Every response is reproducible from the published rows alone, carries an ETag and answers If-None-Match with 304,
 * so an app that already holds a lesson asks again with its hash and receives nothing when it did not change.
 */

const ACADEMY_V3_SCHEMA = 3;
const ACADEMY_V3_PAGE_DEFAULT = 25;
const ACADEMY_V3_PAGE_MAX = 50;
const ACADEMY_V3_LESSON_MAX_BYTES = 2 * 1024 * 1024;
const ACADEMY_V3_ETAG_MAX_AGE = 300;

/** The published projection's version (one implementation, in academy-feed.php). */
function academyV3Version(PDO $db): array
{
    return academyFeedVersion($db);
}

/** Published lessons of one level/track, in their stable order. */
function academyV3TrackItems(PDO $db, string $level, string $track): array
{
    $stmt = $db->prepare("SELECT id, revision, published_revision, sort_order, updated_at FROM academy_items
        WHERE kind = 'lesson' AND level = ? AND track = ? AND published_revision IS NOT NULL ORDER BY sort_order, id");
    $stmt->execute([$level, $track]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** One row per published level/track with its lesson count. */
function academyV3Tracks(PDO $db): array
{
    $rows = $db->query("SELECT level, track, COUNT(*) AS n FROM academy_items
        WHERE kind = 'lesson' AND published_revision IS NOT NULL GROUP BY level, track ORDER BY level, track")->fetchAll(PDO::FETCH_ASSOC);
    return $rows;
}

/** Counts of published cards/activities per lesson, from one query per kind. */
function academyV3PartCounts(PDO $db, string $prefix, array $lessonIds): array
{
    $counts = [];
    $stmt = $db->prepare("SELECT id FROM academy_items WHERE kind = ? AND published_revision IS NOT NULL AND id LIKE ? ORDER BY id");
    foreach (['flashcard', 'activity'] as $kind) {
        $stmt->execute([$kind, $prefix . '%']);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            foreach ($lessonIds as $lesson) {
                if (str_starts_with((string) $id, $lesson . '-')) { $counts[$kind][$lesson] = ($counts[$kind][$lesson] ?? 0) + 1; break; }
            }
        }
    }
    return $counts;
}

/** Quiz question counts and the lesson quiz ids for a page of lessons, in one query. */
function academyV3QuizCounts(PDO $db, array $lessonIds): array
{
    if ($lessonIds === []) return [];
    $marks = implode(',', array_fill(0, count($lessonIds), '?'));
    $stmt = $db->prepare("SELECT r.id AS id, r.body AS body FROM academy_items i
        JOIN academy_revisions r ON r.kind = 'quiz' AND r.id = i.id AND r.revision = i.published_revision
        WHERE i.kind = 'quiz' AND i.published_revision IS NOT NULL AND i.id IN (" . implode(',', array_map(static fn (string $id): string => '?', $lessonIds)) . ")");
    $stmt->execute(array_map(static fn (string $id): string => $id . '-QUIZ', $lessonIds));
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $body = json_decode((string) $row['body'], true, 512, JSON_THROW_ON_ERROR);
        $lesson = preg_replace('/-QUIZ$/', '', (string) $row['id']);
        $out[(string) $lesson] = ['id' => (string) $row['id'], 'questions' => count((array) ($body['questionIds'] ?? [])), 'passMark' => $body['passMark'] ?? null];
    }
    return $out;
}

/** Which languages/types a lesson already has ready media for (ids only, never a path). */
function academyV3MediaIndex(PDO $db, array $lessonIds): array
{
    if ($lessonIds === []) return [];
    $marks = implode(',', array_fill(0, count($lessonIds), '?'));
    $stmt = $db->prepare("SELECT lesson_id, language, type FROM academy_media WHERE status = 'ready' AND file IS NOT NULL AND lesson_id IN ({$marks})");
    $stmt->execute(array_values($lessonIds));
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[(string) $row['lesson_id']][] = strtolower((string) $row['language']) . ':' . $row['type'];
    }
    return $out;
}

/** Published exam blueprints for the manifest: id, level, track, question count and pass mark only. */
function academyV3Exams(PDO $db): array
{
    $rows = $db->query("SELECT id, level, track FROM academy_items WHERE kind = 'exam' AND published_revision IS NOT NULL ORDER BY level, track, id")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $body = academyPublishedBody($db, 'exam', (string) $row['id']);
        if ($body === null) continue;
        $out[] = array_filter(['id' => $row['id'], 'level' => $row['level'], 'track' => $row['track'],
            'questionCount' => isset($body['questionCount']) ? (int) $body['questionCount'] : null,
            'passMark' => isset($body['passMark']) ? (int) $body['passMark'] : null], static fn (mixed $v): bool => $v !== null);
    }
    return $out;
}

/** The light manifest: what exists and where to fetch it, never the content itself. */
function academyV3Manifest(PDO $db): array
{
    $version = academyV3Version($db);
    $levels = [];
    foreach (academyV3Tracks($db) as $row) {
        $levels[(string) $row['level']][(string) $row['track']] = (int) $row['n'];
    }
    $out = ['schema' => ACADEMY_V3_SCHEMA, 'protocol' => 3, 'contentVersion' => $version['version'], 'updatedAt' => $version['updatedAt'],
        'planned' => ACADEMY_LEVELS, 'levels' => [], 'counts' => [], 'exams' => academyV3Exams($db),
        'endpoints' => ['track' => 'academy-track', 'lesson' => 'academy-lesson', 'exam' => 'academy-exam'],
        'limits' => ['pageSize' => ACADEMY_V3_PAGE_MAX, 'lessonBytes' => ACADEMY_V3_LESSON_MAX_BYTES]];
    ksort($levels);
    foreach ($levels as $level => $tracks) {
        $out['levels'][] = ['code' => $level, 'planned' => ACADEMY_LEVELS[$level] ?? null, 'lessons' => array_sum($tracks),
            'tracks' => array_map(static fn (string $track, int $n): array => ['code' => $track, 'lessons' => $n], array_keys($tracks), array_values($tracks))];
    }
    $counts = $version['counts'];
    $out['counts'] = ['lessons' => (int) ($counts['lesson'][0] ?? 0), 'quizzes' => (int) ($counts['quiz'][0] ?? 0),
        'questions' => (int) ($counts['question'][0] ?? 0), 'flashcards' => (int) ($counts['flashcard'][0] ?? 0),
        'activities' => (int) ($counts['activity'][0] ?? 0), 'exams' => count($out['exams'])];
    return $out;
}

/** Optional navigation data. Read published revisions in one pass, never draft titles or exam keys. */
function academyV3Outline(PDO $db): array
{
    $manifest = academyV3Manifest($db);
    $rows = $db->query("SELECT i.id, i.level, i.track, i.published_revision, r.body, q.id AS quiz
        FROM academy_items i
        JOIN academy_revisions r ON r.kind = i.kind AND r.id = i.id AND r.revision = i.published_revision
        LEFT JOIN academy_items q ON q.kind = 'quiz' AND q.id = i.id || '-QUIZ' AND q.published_revision IS NOT NULL
        WHERE i.kind = 'lesson' AND i.published_revision IS NOT NULL
        ORDER BY i.level, i.track, i.sort_order, i.id");
    $manifest['outline'] = [];
    while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
        $body = json_decode((string) $row['body'], true, 512, JSON_THROW_ON_ERROR);
        $title = $body['title'] ?? null;
        if (is_array($title)) $title = academyCleanTitle(array_intersect_key($title, ['ar' => true, 'en' => true]));
        $manifest['outline'][] = [
            'id' => $row['id'], 'level' => $row['level'], 'track' => $row['track'],
            'revision' => (int) $row['published_revision'], 'title' => $title, 'quizId' => $row['quiz'],
        ];
    }
    if (count($manifest['outline']) !== $manifest['counts']['lessons']) {
        throw new RuntimeException('Incomplete academy outline');
    }
    return $manifest;
}

/** One page of lesson summaries. Only ids, revisions and counts: the body comes from the lesson endpoint. */
function academyV3Track(PDO $db, string $level, string $track, int $page, int $size): array
{
    $items = academyV3TrackItems($db, $level, $track);
    $total = count($items);
    $pages = $total === 0 ? 0 : (int) ceil($total / $size);
    $slice = array_slice($items, $page * $size, $size);
    $ids = array_map(static fn (array $row): string => (string) $row['id'], $slice);
    $parts = academyV3PartCounts($db, $level . '-' . $track, $ids);
    $quizzes = academyV3QuizCounts($db, $ids);
    $media = academyV3MediaIndex($db, $ids);
    $rows = [];
    foreach ($slice as $row) {
        $id = (string) $row['id'];
        $body = academyRevisionBody($db, 'lesson', $id, (int) $row['published_revision']);
        $title = $body === null ? null : academyCleanTitle($body['title'] ?? null);
        $rows[] = array_filter(['id' => $id, 'revision' => (int) $row['published_revision'], 'title' => $title,
            'updatedAt' => (int) $row['updated_at'], 'sortOrder' => (int) $row['sort_order'],
            'cards' => $parts['flashcard'][$id] ?? 0, 'activities' => $parts['activity'][$id] ?? 0,
            'quiz' => $quizzes[$id]['questions'] ?? 0, 'media' => $media[$id] ?? []],
            static fn (mixed $v): bool => $v !== null);
    }
    return ['schema' => ACADEMY_V3_SCHEMA, 'protocol' => 3, 'level' => $level, 'track' => $track,
        'page' => $page, 'size' => $size, 'total' => $total, 'pages' => $pages, 'items' => $rows];
}

/** One complete lesson, or null when it is not published. */
function academyV3Lesson(PDO $db, string $id): ?array
{
    if (preg_match('/\A[A-Z]{3}-[A-Z]{3}-\d{2,3}\z/', $id) !== 1) return null;
    $item = academyItem($db, 'lesson', $id);
    if ($item === null || $item['published_revision'] === null) return null;
    [$entry, $keys] = academyFeedLessonEntry($db, $item);
    if ($entry === null) return null;
    $out = ['schema' => ACADEMY_V3_SCHEMA, 'protocol' => 3, 'id' => $id, 'level' => $item['level'], 'track' => $item['track']] + $entry;
    if ($keys !== []) $out['quizKeys'] = $keys;
    return $out;
}

/** Sends one JSON document with its ETag, honouring If-None-Match; gzip when the visitor accepts it. */
function academyV3Respond(string $body, ?string $ifNoneMatch, bool $etag = true, ?int $maxAge = null): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: ' . ($maxAge === null ? 'no-cache' : 'private, max-age=' . $maxAge));
    header('X-Content-Type-Options: nosniff');
    header('Vary: Accept-Encoding, If-None-Match');
    if ($etag) {
        $tag = '"' . substr(hash('sha256', $body), 0, 40) . '"';
        header('ETag: ' . $tag);
        // A cache in front of the host may hand the tag back as a weak one ("W/…"); the bytes are the same.
        $given = preg_replace('#^\s*W/#i', '', trim((string) $ifNoneMatch));
        if ($given === $tag) {
            http_response_code(304);
            exit;
        }
    }
    $accept = (string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '');
    if (strlen($body) > 1024 && str_contains($accept, 'gzip') && function_exists('gzencode')) {
        $packed = gzencode($body, 6);
        if ($packed !== false && strlen($packed) < strlen($body)) {
            header('Content-Encoding: gzip');
            header('Content-Length: ' . strlen($packed));
            if ((string) ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') echo $packed;
            exit;
        }
    }
    header('Content-Length: ' . strlen($body));
    if ((string) ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') echo $body;
    exit;
}

/** Routes the protocol 3 feeds. Returns never. */
function serveAcademyV3(PDO $db, string $feed, array $query, string $method, ?string $ifNoneMatch): never
{
    // Some caches in front of shared hosting drop If-None-Match; the app sends the same tag in X-If-None-Match too.
    $ifNoneMatch = $ifNoneMatch ?? ($_SERVER['HTTP_X_IF_NONE_MATCH'] ?? null);
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    try {
        if ($feed === 'academy-manifest') {
            $body = libraryV2Json(($query['outline'] ?? '') === '1' ? academyV3Outline($db) : academyV3Manifest($db));
        } elseif ($feed === 'academy-track') {
            $level = strtoupper((string) ($query['level'] ?? ''));
            $track = strtoupper((string) ($query['track'] ?? ''));
            if (!isset(ACADEMY_LEVELS[$level]) || preg_match('/\A[A-Z]{3}\z/', $track) !== 1) academyFeedRefuse('BAD_REQUEST', 'Unknown level or track');
            $page = isset($query['page']) && preg_match('/\A\d{1,4}\z/', (string) $query['page']) === 1 ? (int) $query['page'] : 0;
            $size = isset($query['size']) && preg_match('/\A\d{1,3}\z/', (string) $query['size']) === 1 ? (int) $query['size'] : ACADEMY_V3_PAGE_DEFAULT;
            $size = max(1, min(ACADEMY_V3_PAGE_MAX, $size));
            $page = max(0, min(1000, $page));
            $body = libraryV2Json(academyV3Track($db, $level, $track, $page, $size));
        } elseif ($feed === 'academy-lesson') {
            $id = strtoupper((string) ($query['id'] ?? ''));
            $lesson = academyV3Lesson($db, $id);
            if ($lesson === null) {
                http_response_code(404);
                academyFeedRefuse('NOT_FOUND', 'Lesson not found', 404);
            }
            $body = libraryV2Json($lesson);
            if (strlen($body) > ACADEMY_V3_LESSON_MAX_BYTES) academyFeedRefuse('TOO_LARGE', 'This lesson exceeds the lesson limit');
        } else {
            academyFeedRefuse('BAD_REQUEST', 'Unknown feed', 400);
        }
    } catch (LengthException $error) {
        academyFeedRefuse('TOO_LARGE', $error->getMessage());
    } catch (Throwable $error) {
        error_log('academy feed v3: ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
        academyFeedRefuse('SERVER_ERROR', 'The request could not be completed', 500);
    }
    academyV3Respond($body, $ifNoneMatch, true, null);
}
