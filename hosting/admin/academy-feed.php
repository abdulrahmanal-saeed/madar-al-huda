<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';
require_once __DIR__ . '/library-sync.php';
require_once __DIR__ . '/academy-media.php';
require_once __DIR__ . '/academy-relations.php';

/*
 * Published Academy feed. Only records with a published revision appear, at
 * that revision; drafts, withdrawn records, internal document ids and reviewer
 * data never do.
 *
 * Answer keys: a lesson quiz works offline, so the key of a question that sits
 * in a published lesson quiz ships in the separate "quizKeys" section (the
 * explanations are shown after submission anyway). A question that is NOT in a
 * lesson quiz is an exam question: its prompt reaches a learner only inside a
 * built exam (academyExamBuild) and its key never leaves the server; exams are
 * graded online, statelessly, by academyExamGrade. Nothing is stored.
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
                unset($body['sourceDocuments'], $body['internal'], $body['scripts']);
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
                        unset($part['sourceDocuments'], $part['delivery']); // delivery notes are for the app team, not learners
                        $entry[$field][] = ['revision' => (int) $published['published_revision']] + $part;
                    }
                }
                $quiz = academyPublishedBody($db, 'quiz', $row['id'] . '-QUIZ');
                if ($quiz !== null) {
                    $questions = [];
                    foreach ((array) ($quiz['questionIds'] ?? []) as $qid) {
                        $qItem = academyItem($db, 'question', (string) $qid);
                        $qBody = academyPublishedBody($db, 'question', (string) $qid);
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

// ---------- Exams: built and graded online, nothing stored ----------

/** Published questions that an exam may draw on, with their published revision and body. */
function academyExamPool(PDO $db, string $examId): array
{
    $use = academyIdValid('track_exam', $examId) ? 'course_exam' : 'final_exam';
    $rows = $db->query("SELECT i.id, i.level, i.track, i.published_revision FROM academy_items i WHERE i.kind = 'question' AND i.published_revision IS NOT NULL ORDER BY i.level, i.track, i.id")->fetchAll(PDO::FETCH_ASSOC);
    [$examLevel, $examTrack] = academyParts($examId);
    $pool = [];
    foreach ($rows as $row) {
        $lesson = (string) preg_replace('/-Q\d{2}$/', '', $row['id']);
        if ((academyItem($db, 'lesson', $lesson)['published_revision'] ?? null) === null) continue;
        $body = academyRevisionBody($db, 'question', $row['id'], (int) $row['published_revision']);
        if ($body === null || !in_array($use, (array) ($body['eligibleFor'] ?? []), true)) continue;
        if (academyIdValid('track_exam', $examId) && ($row['level'] !== $examLevel || $row['track'] !== $examTrack)) continue;
        if (academyIdValid('level_final', $examId) && $row['level'] !== $examLevel) continue;
        $pool[] = ['id' => $row['id'], 'level' => $row['level'], 'track' => $row['track'], 'revision' => (int) $row['published_revision'], 'body' => $body];
    }
    return $pool;
}

function academyExamBlueprint(PDO $db, string $examId): array
{
    if (!in_array(academyKindOf($examId), ['exam'], true)) throw new InvalidArgumentException('Unknown exam');
    $blueprint = academyPublishedBody($db, 'exam', $examId) ?? throw new InvalidArgumentException('This exam is not published');
    return $blueprint;
}

/**
 * One exam attempt: questions without keys, options in a fresh order (ids kept).
 * Never partial: a pool that cannot fill the blueprint is refused.
 */
function academyExamBuild(PDO $db, string $examId): array
{
    $blueprint = academyExamBlueprint($db, $examId);
    // A fixed form read from Drive is answered as written: its own questions, in its own order, never drawn from the pool.
    if (isset($blueprint['fixedForm'])) {
        $form = academyExamFixedForm($db, $examId, (int) $blueprint['fixedForm']);
        return ['examId' => $examId, 'examRevision' => (int) academyItem($db, 'exam', $examId)['published_revision'],
            'questionCount' => (int) $blueprint['questionCount'], 'passMark' => (int) $blueprint['passMark'],
            'questions' => array_map(static fn (array $q): array => array_filter(['id' => $q['id'], 'revision' => $form['revision'],
                'skill' => $q['skill'] ?? null, 'prompt' => $q['prompt'],
                'options' => array_map(static fn (array $o): array => ['id' => (string) $o['id'], 'text' => $o['text']], $q['options'])],
                static fn (mixed $v): bool => $v !== null), $form['questions'])];
    }
    $pool = academyExamPool($db, $examId);
    $rules = $blueprint['distribution'] ?? [['count' => $blueprint['questionCount']]];
    $chosen = [];
    foreach ($rules as $rule) {
        $match = array_values(array_filter($pool, static fn (array $q): bool => !isset($chosen[$q['id']])
            && (!isset($rule['level']) || $q['level'] === $rule['level']) && (!isset($rule['track']) || $q['track'] === $rule['track'])));
        if (count($match) < $rule['count']) {
            throw new RuntimeException('The exam pool is incomplete: need ' . $rule['count'] . ' ' . json_encode(array_diff_key($rule, ['count' => 1])) . ', have ' . count($match));
        }
        shuffle($match);
        foreach (array_slice($match, 0, $rule['count']) as $q) $chosen[$q['id']] = $q;
    }
    $questions = array_values($chosen);
    shuffle($questions);
    return ['examId' => $examId, 'examRevision' => (int) academyItem($db, 'exam', $examId)['published_revision'],
        'questionCount' => (int) $blueprint['questionCount'], 'passMark' => (int) $blueprint['passMark'],
        'questions' => array_map(static function (array $q): array {
            $public = academyPublicQuestion($q['body'], $q['revision']);
            $options = $public['options'];
            shuffle($options);
            $public['options'] = $options;
            return $public;
        }, $questions)];
}

/**
 * The stored fixed form of an exam at [revision], with its keys (server-side only). A form with items held for review is
 * not administered or scored until they are approved, so it is refused as a whole.
 * @return array{revision: int, questions: list<array>, keys: array<string, array>}
 */
function academyExamFixedForm(PDO $db, string $examId, int $revision): array
{
    $row = $db->prepare('SELECT revision, question_count, questions, keys FROM academy_exam_forms WHERE exam_id = ? AND revision = ?');
    $row->execute([$examId, $revision]);
    $form = $row->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('The fixed form of this exam is not stored');
    $questions = json_decode((string) $form['questions'], true);
    $keys = json_decode((string) $form['keys'], true);
    if (!is_array($questions) || !is_array($keys) || count($questions) !== (int) $form['question_count']) {
        throw new RuntimeException('The fixed form of this exam is unreadable');
    }
    foreach ($questions as $q) {
        if (!empty($q['held'])) throw new RuntimeException('The fixed form has items held for review');
        if (!isset($keys[$q['id']]['answer'])) throw new RuntimeException('The fixed form has an unkeyed question');
    }
    return ['revision' => (int) $form['revision'], 'questions' => array_values($questions), 'keys' => $keys];
}

/** Grades an attempt at a fixed form: exactly its questions, at the form revision shown, against the stored key. */
function academyExamGradeFixedForm(PDO $db, string $examId, array $blueprint, array $answers): array
{
    if (count($answers) > ACADEMY_EXAM_MAX_ANSWERS) throw new InvalidArgumentException('Too many answers');
    $form = academyExamFixedForm($db, $examId, (int) $blueprint['fixedForm']);
    $byId = [];
    foreach ($form['questions'] as $q) $byId[$q['id']] = $q;
    if (count($answers) !== count($byId)) throw new InvalidArgumentException('An attempt must contain exactly ' . count($byId) . ' questions');
    [$examLevel, $examTrack] = academyParts($examId);
    $seen = [];
    $score = 0;
    $breakdown = ['level' => [], 'track' => []];
    $review = [];
    foreach ($answers as $entry) {
        $id = is_array($entry) ? (string) ($entry['id'] ?? '') : '';
        $revision = is_array($entry) ? ($entry['revision'] ?? null) : null;
        if (!isset($byId[$id]) || isset($seen[$id])) throw new InvalidArgumentException('Invalid or repeated question in the attempt');
        // The form changed since the attempt began: it is graded against what was shown, or not at all.
        if ($revision !== $form['revision']) throw new RuntimeException('The exam form changed during the attempt');
        $seen[$id] = true;
        $key = $form['keys'][$id];
        $given = $entry['answer'] ?? null;
        $given = is_string($given) ? $given : null;
        $correct = $given !== null && $given === (string) $key['answer'];
        $score += $correct ? 1 : 0;
        [$level, $track] = academyParts((string) ($byId[$id]['lessonId'] ?? ''));
        foreach (['level' => $level ?? $examLevel, 'track' => $track ?? $examTrack] as $dimension => $value) {
            if ($value === null) continue;
            $breakdown[$dimension][$value]['correct'] = ($breakdown[$dimension][$value]['correct'] ?? 0) + ($correct ? 1 : 0);
            $breakdown[$dimension][$value]['total'] = ($breakdown[$dimension][$value]['total'] ?? 0) + 1;
        }
        // Feedback as written in the key: the note for a wrong choice when there is one, else the explanation.
        $wrongNote = array_filter((array) ($key['incorrect'] ?? []), static fn (mixed $t): bool => is_string($t) && trim($t) !== '');
        $explanation = array_filter((array) ($key['explanation'] ?? []), static fn (mixed $t): bool => is_string($t) && trim($t) !== '');
        $review[] = ['id' => $id, 'revision' => $form['revision'], 'given' => $given, 'correct' => $correct, 'answer' => (string) $key['answer'],
            'feedback' => (!$correct && $wrongNote !== []) ? $wrongNote : ($explanation !== [] ? $explanation : null)];
    }
    return ['examId' => $examId, 'score' => $score, 'total' => count($answers), 'passMark' => (int) $blueprint['passMark'],
        'passed' => $score >= (int) $blueprint['passMark'], 'breakdown' => $breakdown, 'review' => $review];
}

/** Whether this exact revision of a question was ever published (attempts stay pinned to what the learner saw). */
function academyRevisionWasPublished(PDO $db, string $kind, string $id, int $revision): bool
{
    $row = $db->prepare("SELECT 1 FROM academy_publications WHERE kind = ? AND item_id = ? AND revision = ? AND action = 'publish' LIMIT 1");
    $row->execute([$kind, $id, $revision]);
    return (bool) $row->fetchColumn();
}

/**
 * Grades one attempt: one point per correct answer, zero otherwise, no
 * negative marking, no rounding. Explanations come back with the result.
 *
 * @param list<array{id: string, revision: int, answer: ?string}> $answers
 */
function academyExamGrade(PDO $db, string $examId, array $answers): array
{
    $blueprint = academyExamBlueprint($db, $examId);
    if (isset($blueprint['fixedForm'])) return academyExamGradeFixedForm($db, $examId, $blueprint, $answers);
    if (count($answers) > ACADEMY_EXAM_MAX_ANSWERS) throw new InvalidArgumentException('Too many answers');
    if (count($answers) !== (int) $blueprint['questionCount']) throw new InvalidArgumentException('An attempt must contain exactly ' . $blueprint['questionCount'] . ' questions');
    $poolIds = array_column(academyExamPool($db, $examId), 'id');
    $seen = [];
    $score = 0;
    $breakdown = ['level' => [], 'track' => []];
    $review = [];
    foreach ($answers as $entry) {
        $id = is_array($entry) ? (string) ($entry['id'] ?? '') : '';
        $revision = is_array($entry) ? ($entry['revision'] ?? null) : null;
        if (!academyIdValid('question', $id) || !is_int($revision) || isset($seen[$id])) throw new InvalidArgumentException('Invalid or repeated question in the attempt');
        $seen[$id] = true;
        if (!in_array($id, $poolIds, true) || !academyRevisionWasPublished($db, 'question', $id, $revision)) {
            throw new InvalidArgumentException('Question ' . $id . ' is not part of this exam');
        }
        $body = academyRevisionBody($db, 'question', $id, $revision) ?? throw new InvalidArgumentException('Unknown question revision');
        $given = $entry['answer'] ?? null;
        $given = is_string($given) ? $given : null;
        $correct = $given !== null && $given === ($body['answer'] ?? null);
        $score += $correct ? 1 : 0;
        [$level, $track] = academyParts($id);
        foreach (['level' => $level, 'track' => $track] as $dimension => $value) {
            $breakdown[$dimension][$value]['correct'] = ($breakdown[$dimension][$value]['correct'] ?? 0) + ($correct ? 1 : 0);
            $breakdown[$dimension][$value]['total'] = ($breakdown[$dimension][$value]['total'] ?? 0) + 1;
        }
        $review[] = ['id' => $id, 'revision' => $revision, 'given' => $given, 'correct' => $correct, 'answer' => $body['answer'] ?? null,
            'feedback' => $body['feedback'] ?? null, 'evidence' => $body['evidence'] ?? []];
    }
    return ['examId' => $examId, 'score' => $score, 'total' => count($answers), 'passMark' => (int) $blueprint['passMark'],
        'passed' => $score >= (int) $blueprint['passMark'], 'breakdown' => $breakdown, 'review' => $review];
}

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
            http_response_code(429);
            echo libraryV2Json(['error' => 'Too many exam requests; try again later']);
            exit;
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
            if ($postBody === null || strlen($postBody) > 65536) { http_response_code(413); exit; }
            $input = json_decode($postBody, true, 8);
            if (!is_array($input) || !is_array($input['answers'] ?? null)) { http_response_code(400); exit; }
            $body = libraryV2Json(academyExamGrade($db, (string) ($input['examId'] ?? ''), $input['answers']));
        }
    } catch (InvalidArgumentException $error) {
        http_response_code(400);
        echo libraryV2Json(['error' => $error->getMessage()]);
        exit;
    } catch (RuntimeException | LengthException $error) {
        http_response_code(409);
        echo libraryV2Json(['error' => $error->getMessage()]);
        exit;
    }
    if ($etag) {
        $tag = '"' . hash('sha256', $body) . '"';
        header('ETag: ' . $tag);
        if (trim((string) $ifNoneMatch) === $tag) { http_response_code(304); exit; }
    }
    if ($method !== 'HEAD') echo $body;
    exit;
}
