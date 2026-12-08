<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';
require_once __DIR__ . '/library-sync.php';
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-relations.php';
require_once __DIR__ . '/academy-exam-runtime.php';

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

function academyPublicQuestion(array $body, int $revision): array
{
    $options = array_map(static fn (array $o): array => ['id' => $o['id'], 'text' => $o['text']], (array) ($body['options'] ?? []));
    return array_filter(['id' => $body['id'], 'revision' => $revision, 'type' => $body['type'] ?? null,
        'skill' => $body['skill'] ?? null, 'objective' => $body['objective'] ?? null,
        'prompt' => $body['prompt'] ?? null, 'options' => $options], static fn (mixed $v): bool => $v !== null);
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

/** Published lessons with their lesson quiz, grouped level/track. */
function academyFeedSections(PDO $db): Generator
{
    $lessons = $db->query("SELECT id, level, track, published_revision, content_hash FROM academy_items WHERE kind = 'lesson' AND published_revision IS NOT NULL ORDER BY level, track, sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    $groups = [];
    foreach ($lessons as $row) $groups[$row['level']][$row['track']][] = $row;
    $catalog = ['schema' => ACADEMY_FEED_SCHEMA, 'levels' => [], 'planned' => ACADEMY_LEVELS];
    $sections = [];
    foreach ($groups as $level => $tracks) {
        foreach ($tracks as $track => $rows) {
            $lessonMap = [];
            $keys = [];
            foreach ($rows as $row) {
                $body = academyRevisionBody($db, 'lesson', $row['id'], (int) $row['published_revision']);
                if ($body === null) continue;
                // Internal: source ids, reviewer and recording notes, recording scripts.
                unset($body['sourceDocuments'], $body['internal'], $body['scripts'], $body['extraction']);
                $entry = ['revision' => (int) $row['published_revision'], 'lesson' => $body];
                $media = academyMediaForLesson($db, (string) $row['id']);
                if ($media !== []) $entry['media'] = $media;
                $links = academyRelationsForLesson($db, (string) $row['id']);
                if ($links !== []) $entry['links'] = $links;
                foreach (['flashcard' => 'cards', 'activity' => 'activities'] as $kind => $field) {
                    $ids = $db->prepare("SELECT id, published_revision FROM academy_items WHERE kind = ? AND published_revision IS NOT NULL AND id LIKE ? ORDER BY id");
                    $ids->execute([$kind, $row['id'] . '-%']);
                    foreach ($ids->fetchAll(PDO::FETCH_ASSOC) as $published) {
                        $part = academyRevisionBody($db, $kind, $published['id'], (int) $published['published_revision']);
                        if ($part === null) continue;
                        // Delivery notes are for the app team, provenance for the dashboard: neither reaches learners.
                        $part = $kind === 'activity' ? academyActivityPublic($part) : array_diff_key($part, ['sourceDocuments' => 1, 'delivery' => 1, 'extraction' => 1]);
                        $entry[$field][] = ['revision' => (int) $published['published_revision']] + $part;
                    }
                }
                $quiz = academyPublishedBody($db, 'quiz', $row['id'] . '-QUIZ');
                if ($quiz !== null) {
                    $questions = [];
                    foreach ((array) ($quiz['questionIds'] ?? []) as $qid) {
                        $qid = academyServedQuestionId($db, $quiz, (string) $qid);
                        $qItem = academyItem($db, 'question', $qid);
                        $qBody = academyPublishedBody($db, 'question', $qid);
                        if ($qBody === null) continue;
                        $questions[] = academyPublicQuestion($qBody, (int) $qItem['published_revision']);
                        $keys[(string) $qid] = ['revision' => (int) $qItem['published_revision']] + academyQuestionKey($qBody);
                    }
                    $entry['quiz'] = ['id' => $quiz['id'], 'passMark' => $quiz['passMark'] ?? null, 'questions' => $questions];
                }
                $lessonMap[$row['id']] = $entry;
            }
            $catalog['levels'][$level][$track] = array_keys($lessonMap);
            $sections[] = [['lessons', $level, $track], $lessonMap];
            if ($keys !== []) $sections[] = [['quizKeys', $level, $track], $keys];
        }
    }
    $exams = [];
    foreach ($db->query("SELECT id FROM academy_items WHERE kind = 'exam' AND published_revision IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $body = academyPublishedBody($db, 'exam', (string) $id);
        if ($body !== null) $exams[$id] = array_diff_key($body, ['notes' => 1, 'sourceDocuments' => 1]);
    }
    yield [['catalog'], $catalog];
    yield [['exams'], $exams];
    foreach ($sections as $section) yield $section;
}

function academyFeedSectionId(array $path): string
{
    return hash('sha256', libraryV2Json($path));
}

function academyFeedManifest(PDO $db): array
{
    $sections = [];
    $bytes = 0;
    foreach (academyFeedSections($db) as [$path, $data]) {
        $encoded = libraryV2Json($data);
        $hashes = [];
        for ($offset = 0, $length = strlen($encoded); $offset < $length; $offset += LIBRARY_V2_PART_BYTES) {
            $hashes[] = hash('sha256', substr($encoded, $offset, LIBRARY_V2_PART_BYTES));
        }
        $bytes += strlen($encoded);
        if ($bytes > LIBRARY_V2_MAX_BYTES || count($sections) >= LIBRARY_V2_MAX_SECTIONS * 4) throw new LengthException('Academy feed exceeds modular feed limits');
        $sections[] = ['id' => academyFeedSectionId($path), 'path' => $path, 'bytes' => strlen($encoded),
            'hash' => hash('sha256', $encoded), 'parts' => $hashes];
    }
    return ['protocol' => 2, 'schema' => ACADEMY_FEED_SCHEMA, 'partBytes' => LIBRARY_V2_PART_BYTES, 'bytes' => $bytes, 'sections' => $sections];
}

/** A part only when it matches the requested hash in the current published projection. */
function academyFeedPart(PDO $db, string $id, int $part, string $hash): ?string
{
    if (preg_match('/^[0-9a-f]{64}$/D', $id) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1 || $part < 0 || $part >= LIBRARY_V2_MAX_PARTS) return null;
    foreach (academyFeedSections($db) as [$path, $data]) {
        if (academyFeedSectionId($path) !== $id) continue;
        $encoded = libraryV2Json($data);
        $offset = $part * LIBRARY_V2_PART_BYTES;
        if ($offset >= strlen($encoded)) return null;
        $chunk = substr($encoded, $offset, LIBRARY_V2_PART_BYTES);
        return hash_equals($hash, hash('sha256', $chunk)) ? $chunk : null;
    }
    return null;
}

// Exams are built and graded by academy-exam-runtime.php.

// ---------- HTTP ----------

const ACADEMY_EXAM_RATE_WINDOW = 600;
const ACADEMY_EXAM_RATE_MAX = ['academy-exam' => 20, 'academy-grade' => 30];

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
        error_log('academy feed: ' . $error->getMessage());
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
