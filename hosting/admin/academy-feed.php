<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';
require_once __DIR__ . '/library-sync.php';
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-relations.php';
require_once __DIR__ . '/academy-exam-runtime.php';
require_once __DIR__ . '/academy-text-clean.php';

/*
 * Published Academy feed. Only records with a published revision appear, at
 * that revision; drafts, archived records, internal document ids and reviewer
 * data never do.
 *
 * Answer keys: a lesson quiz works offline, so the key of a question that sits
 * in a published lesson quiz ships in the separate "quizKeys" section (the
 * explanations are shown after submission anyway). A question that is NOT in a
 * lesson quiz is an exam question: its prompt reaches a learner only inside a
 * built exam (academyExamBuild) and its key never leaves the server; exams are
 * graded online by academyExamGrade, once per attempt (academy-exam-runtime.php).
 */

const ACADEMY_FEED_SCHEMA = 1;
const ACADEMY_EXAM_MAX_ANSWERS = 300;

/** Body of an item's published revision, or null when it is not published. */
function academyPublishedBody(PDO $db, string $kind, string $id): ?array
{
    $item = academyItem($db, $kind, $id);
    if ($item === null || $item['published_revision'] === null) return null;
    return academyRevisionBody($db, $kind, $id, (int) $item['published_revision']);
}

function academyPublicQuestion(array $body, int $revision, bool $clean = true): array
{
    $options = array_map(static fn (array $o): array => ['id' => $o['id'], 'text' => $o['text']], (array) ($body['options'] ?? []));
    $public = array_filter(['id' => $body['id'], 'revision' => $revision, 'type' => $body['type'] ?? null,
        'skill' => $body['skill'] ?? null, 'objective' => $body['objective'] ?? null,
        'prompt' => $body['prompt'] ?? null, 'options' => $options], static fn (mixed $v): bool => $v !== null);
    // A lesson cleans its questions with the rest of its text, which needs every letter it cites still in place.
    return $clean ? academyCleanTree($public, []) : $public;
}

function academyQuestionKey(array $body): array
{
    return array_filter(['answer' => $body['answer'] ?? null, 'feedback' => $body['feedback'] ?? null, 'evidence' => $body['evidence'] ?? null],
        static fn (mixed $v): bool => $v !== null);
}

/**
 * The item served in a quiz slot. An item that needs a media asset (`media`) is served only once its media is marked
 * approved (`mediaReady` true); until then its written alternative (`alternatives`, e.g. Q05 → Q05-T) takes the slot,
 * so an attempt keeps its count and never holds both.
 */
function academyServedQuestionId(PDO $db, array $quiz, string $qid): string
{
    $alternative = $quiz['alternatives'][$qid] ?? null;
    if (!is_string($alternative)) return $qid;
    $body = academyPublishedBody($db, 'question', $qid);
    if ($body !== null && (!isset($body['media']) || ($body['mediaReady'] ?? false) === true)) return $qid;
    return $alternative;
}

/** The published projection's version: changes whenever anything published changes (two small queries). */
function academyFeedVersion(PDO $db): array
{
    // Count, newest timestamp and the sums of the revision counters: an edit inside the same second still moves the
    // version, and a draft that was never published does not (its published_revision is null and is not counted).
    $row = $db->query("SELECT COUNT(*) AS n, COALESCE(MAX(updated_at), 0) AS u, COALESCE(SUM(revision), 0) AS r,
        COALESCE(SUM(published_revision), 0) AS p, COALESCE(SUM(sort_order), 0) AS s
        FROM academy_items WHERE published_revision IS NOT NULL")->fetch(PDO::FETCH_ASSOC);
    $counts = [];
    foreach ($db->query("SELECT kind, COUNT(*) AS n, COALESCE(SUM(revision), 0) AS r FROM academy_items WHERE published_revision IS NOT NULL GROUP BY kind ORDER BY kind")->fetchAll(PDO::FETCH_ASSOC) as $group) {
        $counts[(string) $group['kind']] = [(int) $group['n'], (int) $group['r']];
    }
    $seed = 'academy-v3|t' . ACADEMY_TEXT_CLEAN_VERSION . '|' . implode('|', [(int) $row['n'], (int) $row['u'], (int) $row['r'], (int) $row['p'], (int) $row['s']]) . '|' . libraryV2Json($counts);
    return ['version' => substr(hash('sha256', $seed), 0, 32), 'updatedAt' => (int) $row['u'], 'counts' => $counts];
}

/**
 * The complete published entry of one lesson, the shape protocol 2 used, plus its own lesson-quiz keys.
 *
 * @return array{0: ?array, 1: array<string, array<string, mixed>>} the entry and the keys of its quiz questions
 */
function academyFeedLessonEntry(PDO $db, array $item): array
{
    $id = (string) $item['id'];
    $body = academyRevisionBody($db, 'lesson', $id, (int) $item['published_revision']);
    if ($body === null) return [null, []];
    // Internal: source ids, reviewer and recording notes, recording scripts.
    unset($body['sourceDocuments'], $body['internal'], $body['scripts'], $body['extraction']);
    $entry = ['revision' => (int) $item['published_revision'], 'lesson' => $body];
    $media = academyMediaForLesson($db, $id);
    if ($media !== []) $entry['media'] = $media;
    $links = academyRelationsForLesson($db, $id);
    if ($links !== []) $entry['links'] = $links;
    $keys = [];
    foreach (['flashcard' => 'cards', 'activity' => 'activities'] as $kind => $field) {
        $stmt = $db->prepare('SELECT id, published_revision FROM academy_items WHERE kind = ? AND published_revision IS NOT NULL AND id LIKE ? ORDER BY id');
        $stmt->execute([$kind, $id . '-%']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $published) {
            $part = academyRevisionBody($db, $kind, (string) $published['id'], (int) $published['published_revision']);
            if ($part === null) continue;
            // Delivery notes are for the app team, provenance for the dashboard: neither reaches learners.
            $part = $kind === 'activity' ? academyActivityPublic($part) : array_diff_key($part, ['sourceDocuments' => 1, 'delivery' => 1, 'extraction' => 1]);
            $entry[$field][] = ['revision' => (int) $published['published_revision']] + $part;
        }
    }
    $quiz = academyPublishedBody($db, 'quiz', $id . '-QUIZ');
    if ($quiz !== null) {
        $questions = [];
        foreach ((array) ($quiz['questionIds'] ?? []) as $qid) {
            $qid = academyServedQuestionId($db, $quiz, (string) $qid);
            $qItem = academyItem($db, 'question', $qid);
            $qBody = $qid === '' ? null : academyPublishedBody($db, 'question', $qid);
            if ($qBody === null || $qItem === null) continue;
            $questions[] = academyPublicQuestion($qBody, (int) $qItem['published_revision'], false);
            $keys[(string) $qid] = ['revision' => (int) $qItem['published_revision']] + academyQuestionKey($qBody);
        }
        $entry['quiz'] = ['id' => $quiz['id'], 'passMark' => $quiz['passMark'] ?? null, 'questions' => $questions];
    }
    // Authoring codes leave the text here, on the way out; the stored revisions keep them.
    $ambiguous = academyAmbiguousNumbers([$entry, $keys]);
    return [academyCleanTree($entry, $ambiguous), academyCleanTree($keys, $ambiguous)];
}

/**
 * Published lessons with their lesson quiz, grouped level/track, in the order the academy is studied.
 *
 * @return Generator<array{0: list<string>, 1: mixed, 2: string, 3: string, 4: string}>
 */
function academyFeedSections(PDO $db): Generator
{
    $lessons = $db->query("SELECT id, level, track, published_revision, content_hash, updated_at FROM academy_items
        WHERE kind = 'lesson' AND published_revision IS NOT NULL ORDER BY level, track, sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    $order = ['FND' => 0, 'INT' => 1, 'ADV' => 2];
    $groups = [];
    foreach ($lessons as $row) $groups[(string) $row['level']][(string) $row['track']][] = $row;
    uksort($groups, static fn (string $a, string $b): int => ($order[$a] ?? 9) <=> ($order[$b] ?? 9) ?: strcmp($a, $b));
    // The catalogue lists every published lesson; the lesson bodies follow one track at a time, so a large academy
    // is never held in memory at once.
    $catalog = ['schema' => ACADEMY_FEED_SCHEMA, 'levels' => [], 'planned' => ACADEMY_LEVELS];
    $built = [];
    foreach ($groups as $level => $tracks) {
        ksort($tracks);
        foreach ($tracks as $track => $rows) {
            $lessonMap = [];
            $keys = [];
            foreach ($rows as $row) {
                [$entry, $entryKeys] = academyFeedLessonEntry($db, $row);
                if ($entry === null) continue;
                $lessonMap[(string) $row['id']] = $entry;
                $keys += $entryKeys;
            }
            $catalog['levels'][$level][$track] = array_keys($lessonMap);
            $built[] = [['lessons', $level, $track], $lessonMap, 'lessons', (string) $level, (string) $track];
            if ($keys !== []) $built[] = [['quizKeys', $level, $track], $keys, 'quizKeys', (string) $level, (string) $track];
            $lessonMap = [];
            $keys = [];
        }
    }
    $exams = [];
    foreach ($db->query("SELECT id FROM academy_items WHERE kind = 'exam' AND published_revision IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $body = academyPublishedBody($db, 'exam', (string) $id);
        if ($body !== null) $exams[$id] = array_diff_key($body, ['notes' => 1, 'sourceDocuments' => 1]);
    }
    yield [['catalog'], $catalog, 'catalog', '', ''];
    yield [['exams'], $exams, 'exams', '', ''];
    foreach ($built as $section) yield $section;
}

function academyFeedSectionId(array $path): string
{
    return hash('sha256', libraryV2Json($path));
}

/** Everything protocol 2 can send to a client that already shipped: 15.5 MiB of sections plus the catalogue. */
const ACADEMY_FEED_V2_BUDGET = 16252928;

/** Encodes the published projection once per content version; every manifest and part request reads this table. */
function academyFeedCacheBuild(PDO $db, string $version): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->exec('DELETE FROM academy_feed_cache');
        $insert = $db->prepare('INSERT INTO academy_feed_cache(id, ordinal, path, kind, level, track, bytes, hash, parts, body, version, built_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $ordinal = 0;
        $now = time();
        $total = 0;
        foreach (academyFeedSections($db) as [$path, $data, $kind, $level, $track]) {
            $encoded = libraryV2Json($data);
            $essential = in_array($kind, ['catalog', 'exams'], true);
            // Stop once a protocol 2 client's budget is reached; protocol 3 is not affected.
            if (!$essential && $total + strlen($encoded) > ACADEMY_FEED_V2_BUDGET) break;
            $total += strlen($encoded);
            $hashes = [];
            $length = strlen($encoded);
            for ($offset = 0; $offset < $length; $offset += LIBRARY_V2_PART_BYTES) {
                $hashes[] = hash('sha256', substr($encoded, $offset, LIBRARY_V2_PART_BYTES));
                if (count($hashes) > LIBRARY_V2_MAX_PARTS) throw new LengthException('Too many parts in one Academy section');
            }
            $insert->execute([academyFeedSectionId($path), $ordinal++, libraryV2Json($path), $kind, $level, $track, $length,
                hash('sha256', $encoded), libraryV2Json($hashes), $encoded, $version, $now]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

/** Rebuilds the cache when the published projection moved, then returns its rows in delivery order. */
function academyFeedCacheRows(PDO $db): array
{
    $version = academyFeedVersion($db)['version'];
    $current = $db->query('SELECT version FROM academy_feed_cache LIMIT 1')->fetchColumn();
    if ($current !== $version) academyFeedCacheBuild($db, $version);
    return $db->query('SELECT id, ordinal, path, kind, bytes, hash, parts FROM academy_feed_cache ORDER BY ordinal')->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Protocol 2 manifest for the clients that already shipped. The whole academy is larger than the 16 MiB those clients
 * accept, so the catalogue and exams are always included and levels are added (FND, INT, ADV) until the budget is
 * reached; `truncated` says so. New clients read protocol 3 and receive everything.
 */
function academyFeedManifest(PDO $db): array
{
    $sections = [];
    $bytes = 0;
    $listed = 0;
    $cachedTracks = 0;
    $rows = academyFeedCacheRows($db); // builds the cache when the published projection moved
    // The catalogue row is small; the lesson bodies stay on disk until a part asks for one.
    $catalogBody = $db->query("SELECT body FROM academy_feed_cache WHERE kind = 'catalog' LIMIT 1")->fetchColumn();
    $catalogBody = is_string($catalogBody) ? $catalogBody : null;
    foreach ($rows as $row) {
        $size = (int) $row['bytes'];
        $sections[] = ['id' => $row['id'], 'path' => json_decode((string) $row['path'], true, 8, JSON_THROW_ON_ERROR), 'bytes' => $size,
            'hash' => $row['hash'], 'parts' => json_decode((string) $row['parts'], true, 512, JSON_THROW_ON_ERROR)];
        $bytes += $size;
        if ($row['kind'] === 'lessons') $cachedTracks++;
    }
    $truncated = false;
    if ($catalogBody !== null) {
        $catalog = json_decode($catalogBody, true, 512);
        foreach ((array) ($catalog['levels'] ?? []) as $tracks) $listed += count((array) $tracks);
        $truncated = $cachedTracks < $listed;
    }
    $manifest = ['protocol' => 2, 'schema' => ACADEMY_FEED_SCHEMA, 'partBytes' => LIBRARY_V2_PART_BYTES, 'bytes' => $bytes, 'sections' => $sections];
    if ($truncated) {
        $manifest['truncated'] = true;
        $manifest['budgetBytes'] = ACADEMY_FEED_V2_BUDGET;
        error_log('academy feed: protocol 2 truncated to ' . $bytes . ' bytes for a pre-v3 client');
    }
    return $manifest;
}

/** A part only when it matches the requested hash in the current published projection (one indexed read). */
function academyFeedPart(PDO $db, string $id, int $part, string $hash): ?string
{
    if (preg_match('/^[0-9a-f]{64}$/D', $id) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1 || $part < 0 || $part >= LIBRARY_V2_MAX_PARTS) return null;
    academyFeedCacheRows($db); // rebuilds when the projection moved
    $stmt = $db->prepare('SELECT body, bytes FROM academy_feed_cache WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $offset = $part * LIBRARY_V2_PART_BYTES;
    if ($offset >= (int) $row['bytes']) return null;
    $chunk = substr((string) $row['body'], $offset, LIBRARY_V2_PART_BYTES);
    return hash_equals($hash, hash('sha256', $chunk)) ? $chunk : null;
}

// Exams are built and graded by academy-exam-runtime.php.

// ---------- HTTP ----------

const ACADEMY_EXAM_RATE_WINDOW = 600;
const ACADEMY_EXAM_RATE_MAX = ['academy-exam' => 20, 'academy-grade' => 30, 'academy-catalog-exam' => 20, 'academy-catalog-grade' => 30];

/**
 * Counts one request in the visitor's current window. @return int 0 when allowed, otherwise the seconds to wait.
 * The visitor is a salted hash of the address, never the address; rows older than a window are removed.
 */
function academyRateHit(PDO $db, string $feed, string $visitor, ?int $now = null): int
{
    $now ??= time();
    $max = ACADEMY_EXAM_RATE_MAX[$feed] ?? null;
    if ($max === null) return 0;
    $bucket = hash('sha256', 'academy-rate|' . $feed . '|' . $visitor);
    return (int) academyTx($db, static function () use ($db, $bucket, $max, $now): int {
        $db->prepare('DELETE FROM academy_rate_limits WHERE window_start < ?')->execute([$now - ACADEMY_EXAM_RATE_WINDOW]);
        $row = $db->prepare('SELECT window_start, hits FROM academy_rate_limits WHERE bucket = ?');
        $row->execute([$bucket]);
        $r = $row->fetch(PDO::FETCH_ASSOC);
        if ($r === false) {
            $db->prepare('INSERT INTO academy_rate_limits(bucket, window_start, hits) VALUES (?,?,1)')->execute([$bucket, $now]);
            return 0;
        }
        if ((int) $r['hits'] >= $max) return max(1, (int) $r['window_start'] + ACADEMY_EXAM_RATE_WINDOW - $now);
        $db->prepare('UPDATE academy_rate_limits SET hits = hits + 1 WHERE bucket = ?')->execute([$bucket]);
        return 0;
    });
}

/** Writes a refusal with its stable code; [message] is diagnostic text (never a key). */
function academyFeedRefuse(string $code, string $message, ?int $status = null): never
{
    http_response_code($status ?? (ACADEMY_EXAM_ERRORS[$code] ?? 500));
    echo libraryV2Json(['error' => $message, 'code' => $code]);
    exit;
}

function serveAcademyFeed(PDO $db, string $feed, array $query, string $method, ?string $ifNoneMatch, ?string $postBody = null): never
{
    academyMigrate($db);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    $post = $feed === 'academy-grade';
    if (!in_array($method, $post ? ['POST'] : ['GET', 'HEAD'], true)) {
        header('Allow: ' . ($post ? 'POST' : 'GET, HEAD'));
        http_response_code(405);
        exit;
    }
    $etag = true;
    if (isset(ACADEMY_EXAM_RATE_MAX[$feed])) {
        $wait = academyRateHit($db, $feed, (string) ($_SERVER['REMOTE_ADDR'] ?? 'local'));
        if ($wait > 0) {
            header('Retry-After: ' . $wait);
            header('Cache-Control: no-store');
            academyFeedRefuse('RATE_LIMITED', 'Too many exam requests; try again later');
        }
    }
    try {
        if ($feed === 'academy-manifest') {
            $body = libraryV2Json(academyFeedManifest($db));
        } elseif ($feed === 'academy-part') {
            $id = $query['id'] ?? null;
            $part = $query['part'] ?? null;
            $hash = $query['hash'] ?? null;
            if (!is_string($id) || !is_string($part) || preg_match('/^[0-9]{1,3}$/D', $part) !== 1 || !is_string($hash)) { http_response_code(400); exit; }
            $chunk = academyFeedPart($db, $id, (int) $part, $hash);
            if ($chunk === null) { http_response_code(409); exit; }
            $body = libraryV2Json(['data' => base64_encode($chunk)]);
        } elseif ($feed === 'academy-exam') {
            $etag = false;
            header('Cache-Control: no-store');
            $body = libraryV2Json(academyExamBuild($db, (string) ($query['exam'] ?? '')));
        } else {
            header('Cache-Control: no-store');
            $etag = false;
            if ($postBody === null || strlen($postBody) > 65536) academyFeedRefuse('PAYLOAD_TOO_LARGE', 'The attempt is too large');
            $input = json_decode($postBody, true, 8);
            if (!is_array($input) || !is_array($input['answers'] ?? null)) academyFeedRefuse('BAD_REQUEST', 'The attempt is not readable');
            $attemptId = $input['attemptId'] ?? null;
            if ($attemptId !== null && !is_string($attemptId)) academyFeedRefuse('BAD_REQUEST', 'The attempt id is not readable');
            $body = libraryV2Json(academyExamGrade($db, (string) ($input['examId'] ?? ''), $input['answers'], $attemptId));
        }
    } catch (AcademyExamError $error) {
        header('Cache-Control: no-store');
        academyFeedRefuse($error->errorCode, $error->getMessage());
    } catch (InvalidArgumentException $error) {
        academyFeedRefuse('BAD_REQUEST', $error->getMessage());
    } catch (RuntimeException | LengthException $error) {
        academyFeedRefuse('SERVER_ERROR', 'The request could not be completed', 409);
    } catch (Throwable $error) {
        error_log('academy feed: ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
        academyFeedRefuse('SERVER_ERROR', 'The request could not be completed');
    }
    if ($etag) {
        $tag = '"' . hash('sha256', $body) . '"';
        header('ETag: ' . $tag);
        if (trim((string) $ifNoneMatch) === $tag) { http_response_code(304); exit; }
    }
    if ($method !== 'HEAD') echo $body;
    exit;
}
