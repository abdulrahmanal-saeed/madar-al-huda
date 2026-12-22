<?php
declare(strict_types=1);

/*
 * Academy exam runtime: building an attempt, grading it, and saying exactly why when either cannot be done.
 * Loaded by academy-feed.php.
 *
 *  - An attempt is pinned when it starts. The server signs an attempt id that names the exam and the exact published
 *    exam revision; that revision names the fixed form (questions, option order, keys, pass mark). Grading reads the
 *    pinned revision, so publishing a new version while a learner is answering changes nothing for that attempt; the
 *    next attempt gets the new version.
 *  - Grading is idempotent: an attempt is graded once and its result stored (no learner identity). Sending the same
 *    answers again returns the stored result; different answers for an attempt already graded are refused.
 *  - Keys never leave the server before grading. A question without a valid key is never graded: an exam with held
 *    or unkeyed items cannot start (INVALID_EXAM_CONFIGURATION / INVALID_ANSWER_KEY). Nothing is dropped or re-scored
 *    silently.
 *  - Every refusal carries a stable code (ACADEMY_EXAM_ERRORS); the app shows a matching message in the learner's
 *    language, the dashboard shows the details to the owner.
 */

/** Stable refusal codes and their HTTP status. */
const ACADEMY_EXAM_ERRORS = [
    'EXAM_NOT_FOUND' => 404,
    'EXAM_NOT_PUBLISHED' => 404,
    'EXAM_VERSION_NOT_FOUND' => 409,
    'INVALID_EXAM_CONFIGURATION' => 409,
    'INVALID_QUESTION' => 400,
    'INVALID_ANSWER' => 400,
    'INVALID_ANSWER_KEY' => 409,
    'ATTEMPT_NOT_FOUND' => 404,
    'ATTEMPT_ALREADY_SUBMITTED' => 409,
    'ATTEMPT_EXPIRED' => 410,
    'BAD_REQUEST' => 400,
    'PAYLOAD_TOO_LARGE' => 413,
    'RATE_LIMITED' => 429,
    'SERVER_ERROR' => 500,
];
/** How long an attempt may stay open before it can no longer be graded. */
const ACADEMY_EXAM_ATTEMPT_TTL = 3 * 86400;
/** multiple_choice is one answer (as in lesson quizzes); multiple_select takes several. */
const ACADEMY_EXAM_QUESTION_TYPES = ['single_choice', 'multiple_choice', 'true_false', 'scenario', 'multiple_select', 'ordering', 'matching'];

final class AcademyExamError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return ACADEMY_EXAM_ERRORS[$this->errorCode] ?? 500;
    }
}

// ---------- Exam definitions ----------

/** The published blueprint of an exam, or a precise reason why there is none. */
function academyExamBlueprint(PDO $db, string $examId): array
{
    if (academyKindOf($examId) !== 'exam') throw new AcademyExamError('EXAM_NOT_FOUND', 'Unknown exam id');
    $item = academyItem($db, 'exam', $examId) ?? throw new AcademyExamError('EXAM_NOT_FOUND', 'This exam is not in the Academy');
    if ($item['published_revision'] === null) throw new AcademyExamError('EXAM_NOT_PUBLISHED', 'This exam is not published');
    $body = academyRevisionBody($db, 'exam', $examId, (int) $item['published_revision'])
        ?? throw new AcademyExamError('EXAM_VERSION_NOT_FOUND', 'The published revision of this exam is missing');
    return $body + ['_revision' => (int) $item['published_revision']];
}

/** The blueprint at an exact exam revision that was published at some point (an attempt's pinned version). */
function academyExamBlueprintAt(PDO $db, string $examId, int $revision): array
{
    if (!academyRevisionWasPublished($db, 'exam', $examId, $revision)) {
        throw new AcademyExamError('EXAM_VERSION_NOT_FOUND', "Revision {$revision} of this exam was never published");
    }
    $body = academyRevisionBody($db, 'exam', $examId, $revision) ?? throw new AcademyExamError('EXAM_VERSION_NOT_FOUND', 'This exam revision is missing');
    return $body + ['_revision' => $revision];
}

/** Whether this exact revision of a record was ever published (attempts stay pinned to what the learner saw). */
function academyRevisionWasPublished(PDO $db, string $kind, string $id, int $revision): bool
{
    $row = $db->prepare("SELECT 1 FROM academy_publications WHERE kind = ? AND item_id = ? AND revision = ? AND action = 'publish' LIMIT 1");
    $row->execute([$kind, $id, $revision]);
    if ($row->fetchColumn()) return true;
    $item = academyItem($db, $kind, $id);
    return $item !== null && (int) ($item['published_revision'] ?? 0) === $revision;
}

/**
 * The stored fixed form at [revision], with its keys (server-side only). A form that cannot be graded as written is
 * refused as a whole with the reason: nothing is dropped and no key is guessed.
 * @return array{revision: int, questions: list<array>, keys: array<string, array>}
 */
function academyExamFixedForm(PDO $db, string $examId, int $revision): array
{
    $row = $db->prepare('SELECT revision, question_count, questions, keys FROM academy_exam_forms WHERE exam_id = ? AND revision = ?');
    $row->execute([$examId, $revision]);
    $form = $row->fetch(PDO::FETCH_ASSOC) ?: throw new AcademyExamError('EXAM_VERSION_NOT_FOUND', "The fixed form revision {$revision} of this exam is not stored");
    $questions = json_decode((string) $form['questions'], true);
    $keys = json_decode((string) $form['keys'], true);
    // Questions the owner excluded by decision stay in the stored form as history and are never asked or graded.
    if (is_array($questions)) $questions = array_values(array_filter($questions, static fn (mixed $q): bool => is_array($q) && empty($q['excluded'])));
    if (!is_array($questions) || !is_array($keys) || count($questions) !== (int) $form['question_count']) {
        throw new AcademyExamError('INVALID_EXAM_CONFIGURATION', 'The fixed form of this exam is unreadable or its question count is wrong');
    }
    $held = $unkeyed = [];
    foreach ($questions as $q) {
        if (!empty($q['held'])) $held[] = (string) $q['id'];
        elseif (academyExamKeyProblem($q, $keys[$q['id']] ?? null) !== null) $unkeyed[] = (string) $q['id'];
    }
    if ($held !== []) throw new AcademyExamError('INVALID_EXAM_CONFIGURATION', count($held) . ' question(s) are held for a decision: ' . implode(', ', $held));
    if ($unkeyed !== []) throw new AcademyExamError('INVALID_ANSWER_KEY', count($unkeyed) . ' question(s) have no valid answer key: ' . implode(', ', $unkeyed));
    return ['revision' => (int) $form['revision'], 'questions' => $questions, 'keys' => $keys];
}

/** Why a key cannot grade its question, or null when it can. Never returns the key itself. */
function academyExamKeyProblem(array $question, mixed $key): ?string
{
    $answer = is_array($key) ? ($key['answer'] ?? null) : null;
    if (!is_string($answer) || trim($answer) === '') return 'no key';
    $type = (string) ($question['type'] ?? 'single_choice');
    if (!in_array($type, ACADEMY_EXAM_QUESTION_TYPES, true)) return 'unknown question type';
    $options = array_map(static fn (array $o): string => (string) ($o['id'] ?? ''), (array) ($question['options'] ?? []));
    $normalized = academyExamNormalizeAnswer($question, $answer);
    if ($normalized === null) return 'the key does not fit the question';
    if ($type === 'matching') {
        $right = array_map(static fn (array $o): string => (string) ($o['id'] ?? ''), (array) ($question['matches'] ?? []));
        foreach (explode(',', $normalized) as $pair) {
            [$l, $r] = explode(':', $pair) + [1 => ''];
            if (!in_array($l, $options, true) || !in_array($r, $right, true)) return 'the key names an item the question does not have';
        }
        return count(explode(',', $normalized)) === count($options) ? null : 'the key does not match every item';
    }
    foreach (explode(',', $normalized) as $id) if (!in_array($id, $options, true)) return 'the key names an option the question does not have';
    if ($type === 'ordering' && count(explode(',', $normalized)) !== count($options)) return 'the key does not order every item';
    return null;
}

/**
 * One canonical string per answer so a key and a learner's answer compare exactly:
 *  single_choice / multiple_choice / true_false "b"; multiple_select "a,c" (sorted, distinct); ordering "c,a,b" (as given);
 *  matching "1:b,2:a" (sorted by left item). Accepts a string ("a, c" / "1-b, 2-a") or a list / map from the app.
 * Returns null when the value cannot be an answer to this question.
 */
function academyExamNormalizeAnswer(array $question, mixed $value): ?string
{
    $type = (string) ($question['type'] ?? 'single_choice');
    $split = static function (mixed $v): ?array {
        if (is_string($v)) $v = preg_split('/\s*[,،;]\s*/u', trim($v)) ?: [];
        if (!is_array($v) || !array_is_list($v)) return null;
        $out = [];
        foreach ($v as $x) {
            if (!is_string($x) || ($x = trim($x)) === '' || strlen($x) > 32) return null;
            $out[] = $x;
        }
        return $out === [] ? null : $out;
    };
    switch ($type) {
        case 'single_choice':
        case 'multiple_choice':
        case 'scenario':
        case 'true_false':
            return is_string($value) && trim($value) !== '' && strlen($value) <= 32 && !str_contains($value, ',') ? trim($value) : null;
        case 'multiple_select':
            $ids = $split($value);
            if ($ids === null) return null;
            $ids = array_values(array_unique($ids));
            sort($ids, SORT_STRING);
            return implode(',', $ids);
        case 'ordering':
            $ids = $split($value);
            return $ids === null || count($ids) !== count(array_unique($ids)) ? null : implode(',', $ids);
        case 'matching':
            $pairs = [];
            if (is_array($value) && !array_is_list($value)) {
                foreach ($value as $l => $r) $pairs[] = [(string) $l, is_string($r) ? $r : ''];
            } else {
                $parts = $split($value);
                if ($parts === null) return null;
                foreach ($parts as $p) {
                    if (preg_match('/^(.+?)\s*(?:-|:|=|→|->)\s*(.+)$/u', $p, $m) !== 1) return null;
                    $pairs[] = [trim($m[1]), trim($m[2])];
                }
            }
            $map = [];
            foreach ($pairs as [$l, $r]) {
                if ($l === '' || $r === '' || isset($map[$l])) return null;
                $map[$l] = $r;
            }
            if ($map === []) return null;
            ksort($map, SORT_STRING);
            return implode(',', array_map(static fn (string $l, string $r): string => "{$l}:{$r}", array_keys($map), $map));
    }
    return null;
}

/** Published questions that a pool exam may draw on, with their published revision and body. */
function academyExamPool(PDO $db, string $examId): array
{
    $use = academyIdValid('track_exam', $examId) ? 'course_exam' : 'final_exam';
    $rows = $db->query("SELECT i.id, i.level, i.track, i.published_revision FROM academy_items i WHERE i.kind = 'question' AND i.published_revision IS NOT NULL ORDER BY i.level, i.track, i.id")->fetchAll(PDO::FETCH_ASSOC);
    $pool = [];
    foreach ($rows as $row) {
        $lesson = (string) preg_replace('/-Q\d{2}(?:-T)?$/', '', $row['id']);
        if ((academyItem($db, 'lesson', $lesson)['published_revision'] ?? null) === null) continue;
        $body = academyRevisionBody($db, 'question', $row['id'], (int) $row['published_revision']);
        if ($body === null || !academyQuestionFitsExam($examId, $row['id'], $body, $use)) continue;
        $pool[] = ['id' => $row['id'], 'level' => $row['level'], 'track' => $row['track'], 'revision' => (int) $row['published_revision'], 'body' => $body];
    }
    return $pool;
}

/** Whether a question may appear in [examId] by its own scope (level, track, eligibility). */
function academyQuestionFitsExam(string $examId, string $questionId, array $body, ?string $use = null): bool
{
    $use ??= academyIdValid('track_exam', $examId) ? 'course_exam' : 'final_exam';
    if (!in_array($use, (array) ($body['eligibleFor'] ?? []), true)) return false;
    // An item that needs a media asset is drawn only once that media is marked ready (its written alternative may be).
    if (isset($body['media']) && ($body['mediaReady'] ?? false) !== true) return false;
    [$examLevel, $examTrack] = academyParts($examId);
    [$level, $track] = academyParts($questionId);
    if (academyIdValid('track_exam', $examId)) return $level === $examLevel && $track === $examTrack;
    if (academyIdValid('level_final', $examId)) return $level === $examLevel;
    return true;
}

// ---------- Attempt ids ----------

/** The server's private signing secret for attempt ids, created once. Never sent anywhere. */
function academyExamSecret(PDO $db): string
{
    $get = static fn (): string|false => $db->query("SELECT value FROM academy_settings WHERE key = 'exam_attempt_secret'")->fetchColumn();
    $secret = $get();
    if (is_string($secret) && strlen($secret) === 64) return $secret;
    $db->prepare("INSERT OR IGNORE INTO academy_settings(key, value, updated_at) VALUES ('exam_attempt_secret', ?, ?)")->execute([bin2hex(random_bytes(32)), time()]);
    return (string) $get();
}

function academyExamAttemptId(PDO $db, string $examId, int $examRevision, ?int $now = null): string
{
    $body = implode('.', ['a1', $examId, $examRevision, $now ?? time(), bin2hex(random_bytes(8))]);
    return $body . '.' . substr(hash_hmac('sha256', $body, academyExamSecret($db)), 0, 32);
}

/** @return array{examId: string, examRevision: int, issuedAt: int} */
function academyExamAttemptRead(PDO $db, string $attemptId, ?int $now = null): array
{
    $parts = explode('.', $attemptId);
    if (strlen($attemptId) > 160 || count($parts) !== 6 || $parts[0] !== 'a1' || !ctype_digit($parts[2]) || !ctype_digit($parts[3])) {
        throw new AcademyExamError('ATTEMPT_NOT_FOUND', 'Unknown attempt');
    }
    $mac = array_pop($parts);
    if (!hash_equals(substr(hash_hmac('sha256', implode('.', $parts), academyExamSecret($db)), 0, 32), $mac)) {
        throw new AcademyExamError('ATTEMPT_NOT_FOUND', 'Unknown attempt');
    }
    if (($now ?? time()) - (int) $parts[3] > ACADEMY_EXAM_ATTEMPT_TTL) throw new AcademyExamError('ATTEMPT_NOT_FOUND', 'This attempt has expired; start a new one');
    return ['examId' => $parts[1], 'examRevision' => (int) $parts[2], 'issuedAt' => (int) $parts[3]];
}

// ---------- Build ----------

/** The learner's view of a fixed-form question: no key, no feedback, no lesson link. */
function academyExamPublicFixedQuestion(array $q, int $formRevision): array
{
    $items = static fn (array $list): array => array_map(static fn (array $o): array => ['id' => (string) $o['id'], 'text' => $o['text']], $list);
    return array_filter(['id' => $q['id'], 'revision' => $formRevision, 'type' => $q['type'] ?? 'single_choice',
        'format' => $q['format'] ?? null, 'skill' => $q['skill'] ?? null, 'prompt' => $q['prompt'], 'options' => $items((array) ($q['options'] ?? [])),
        'matches' => isset($q['matches']) ? $items((array) $q['matches']) : null],
        static fn (mixed $v): bool => $v !== null);
}

/**
 * One exam attempt: questions without keys, pinned to the published exam revision by a signed attempt id.
 * A fixed form is served as written (its order); a pool exam draws questions and shuffles option order (ids kept).
 * Never partial: a form or pool that cannot be graded is refused with its reason.
 */
function academyExamBuild(PDO $db, string $examId, ?int $now = null): array
{
    $blueprint = academyExamBlueprint($db, $examId);
    $revision = $blueprint['_revision'];
    $head = ['examId' => $examId, 'examRevision' => $revision, 'attemptId' => academyExamAttemptId($db, $examId, $revision, $now),
        'questionCount' => (int) $blueprint['questionCount'], 'passMark' => (int) $blueprint['passMark']];
    if (isset($blueprint['fixedForm'])) {
        $form = academyExamFixedForm($db, $examId, (int) $blueprint['fixedForm']);
        if (count($form['questions']) !== (int) $blueprint['questionCount']) {
            throw new AcademyExamError('INVALID_EXAM_CONFIGURATION', 'The exam declares ' . $blueprint['questionCount'] . ' questions but its form holds ' . count($form['questions']));
        }
        return $head + ['formRevision' => $form['revision'],
            'questions' => array_map(static fn (array $q): array => academyExamPublicFixedQuestion($q, $form['revision']), $form['questions'])];
    }
    $pool = academyExamPool($db, $examId);
    $rules = $blueprint['distribution'] ?? [['count' => $blueprint['questionCount']]];
    $chosen = [];
    foreach ($rules as $rule) {
        $match = array_values(array_filter($pool, static fn (array $q): bool => !isset($chosen[$q['id']])
            && (!isset($rule['level']) || $q['level'] === $rule['level']) && (!isset($rule['track']) || $q['track'] === $rule['track'])));
        if (count($match) < $rule['count']) {
            throw new AcademyExamError('INVALID_EXAM_CONFIGURATION', 'The exam pool is incomplete: need ' . $rule['count'] . ' ' . json_encode(array_diff_key($rule, ['count' => 1])) . ', have ' . count($match));
        }
        shuffle($match);
        foreach (array_slice($match, 0, $rule['count']) as $q) $chosen[$q['id']] = $q;
    }
    $questions = array_values($chosen);
    shuffle($questions);
    return $head + ['questions' => array_map(static function (array $q): array {
        $public = academyPublicQuestion($q['body'], $q['revision']);
        $options = $public['options'];
        shuffle($options);
        $public['options'] = $options;
        return $public;
    }, $questions)];
}

// ---------- Grade ----------

/**
 * Grades one attempt. With an attempt id, the attempt is graded against the version it began with and only once;
 * without one (apps released before attempt ids), against the form revision each answer names, if it was published.
 * @param list<array{id: string, revision: int, answer: mixed}> $answers
 */
function academyExamGrade(PDO $db, string $examId, array $answers, ?string $attemptId = null, ?int $now = null): array
{
    if (count($answers) > ACADEMY_EXAM_MAX_ANSWERS) throw new AcademyExamError('INVALID_ANSWER', 'Too many answers');
    if (academyKindOf($examId) !== 'exam') throw new AcademyExamError('EXAM_NOT_FOUND', 'Unknown exam id');
    if ($attemptId === null) {
        $blueprint = academyExamBlueprintForLegacyAttempt($db, $examId, $answers);
        return academyExamGradeWith($db, $examId, $blueprint, $answers);
    }
    $attempt = academyExamAttemptRead($db, $attemptId, $now);
    if ($attempt['examId'] !== $examId) throw new AcademyExamError('ATTEMPT_NOT_FOUND', 'This attempt belongs to another exam');
    $sha = hash('sha256', academyCanonical(array_map(static fn (mixed $a): array => is_array($a)
        ? ['id' => $a['id'] ?? null, 'revision' => $a['revision'] ?? null, 'answer' => $a['answer'] ?? null] : [], $answers)));
    $stored = academyExamStoredAttempt($db, $attemptId);
    if ($stored !== null) {
        if (!hash_equals($stored['answers_sha256'], $sha)) throw new AcademyExamError('ATTEMPT_ALREADY_SUBMITTED', 'This attempt was already submitted with other answers');
        return json_decode((string) $stored['result'], true) + ['attemptId' => $attemptId, 'replayed' => true];
    }
    $blueprint = academyExamBlueprintAt($db, $examId, $attempt['examRevision']);
    $result = academyExamGradeWith($db, $examId, $blueprint, $answers) + ['attemptId' => $attemptId, 'examRevision' => $attempt['examRevision']];
    return academyTx($db, static function () use ($db, $attemptId, $examId, $attempt, $blueprint, $sha, $result): array {
        $again = academyExamStoredAttempt($db, $attemptId);
        if ($again !== null) {
            if (!hash_equals($again['answers_sha256'], $sha)) throw new AcademyExamError('ATTEMPT_ALREADY_SUBMITTED', 'This attempt was already submitted with other answers');
            return json_decode((string) $again['result'], true) + ['attemptId' => $attemptId, 'replayed' => true];
        }
        $db->prepare('INSERT INTO academy_exam_attempts(attempt_id, exam_id, exam_revision, form_revision, answers_sha256, result, submitted_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$attemptId, $examId, $attempt['examRevision'], isset($blueprint['fixedForm']) ? (int) $blueprint['fixedForm'] : null, $sha,
                json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time()]);
        return $result + ['replayed' => false];
    });
}

function academyExamStoredAttempt(PDO $db, string $attemptId): ?array
{
    $row = $db->prepare('SELECT answers_sha256, result FROM academy_exam_attempts WHERE attempt_id = ?');
    $row->execute([$attemptId]);
    return $row->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Apps without attempt ids send the form revision with each answer. Grade against the published exam revision whose
 * fixed form that is (current first, then earlier published ones); a pool exam uses the current blueprint.
 */
function academyExamBlueprintForLegacyAttempt(PDO $db, string $examId, array $answers): array
{
    $current = academyExamBlueprint($db, $examId);
    if (!isset($current['fixedForm'])) return $current;
    $shown = is_array($answers[0] ?? null) ? ($answers[0]['revision'] ?? null) : null;
    if (!is_int($shown) || $shown === (int) $current['fixedForm']) return $current;
    $rows = $db->prepare("SELECT DISTINCT revision FROM academy_publications WHERE kind = 'exam' AND item_id = ? AND action = 'publish' ORDER BY revision DESC");
    $rows->execute([$examId]);
    foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $rev) {
        $body = academyRevisionBody($db, 'exam', $examId, (int) $rev);
        if ($body !== null && (int) ($body['fixedForm'] ?? 0) === $shown) return $body + ['_revision' => (int) $rev];
    }
    throw new AcademyExamError('EXAM_VERSION_NOT_FOUND', 'The exam version this attempt was answered against is no longer available; start a new attempt');
}

/** Grades [answers] against [blueprint]: one point per correct answer, no negative marking, no rounding. */
function academyExamGradeWith(PDO $db, string $examId, array $blueprint, array $answers): array
{
    if (isset($blueprint['fixedForm'])) return academyExamGradeFixedForm($db, $examId, $blueprint, $answers);
    if (count($answers) !== (int) $blueprint['questionCount']) throw new AcademyExamError('INVALID_ANSWER', 'An attempt must contain exactly ' . $blueprint['questionCount'] . ' questions');
    $seen = [];
    $score = 0;
    $breakdown = ['level' => [], 'track' => []];
    $review = [];
    foreach ($answers as $entry) {
        $id = is_array($entry) ? (string) ($entry['id'] ?? '') : '';
        $revision = is_array($entry) ? ($entry['revision'] ?? null) : null;
        if (!academyIdValid('question', $id) || !is_int($revision) || isset($seen[$id])) throw new AcademyExamError('INVALID_QUESTION', 'Invalid or repeated question in the attempt');
        $seen[$id] = true;
        if (!academyRevisionWasPublished($db, 'question', $id, $revision)) throw new AcademyExamError('INVALID_QUESTION', 'Question ' . $id . ' is not part of this exam');
        $body = academyRevisionBody($db, 'question', $id, $revision) ?? throw new AcademyExamError('INVALID_QUESTION', 'Unknown question revision');
        if (!academyQuestionFitsExam($examId, $id, $body)) throw new AcademyExamError('INVALID_QUESTION', 'Question ' . $id . ' is not part of this exam');
        $given = $entry['answer'] ?? null;
        $given = $given === null || $given === '' || $given === [] ? null : academyExamNormalizeAnswer($body, $given);
        if ($given === null && $entry['answer'] !== null && $entry['answer'] !== '' && $entry['answer'] !== []) {
            throw new AcademyExamError('INVALID_ANSWER', 'The answer to ' . $id . ' does not fit its question');
        }
        // Both sides go through the same normal form, so an ordering or a matching answer is graded as written and not
        // reduced to "not a string, therefore wrong".
        $key = academyExamNormalizeAnswer($body, $body['answer'] ?? null);
        $correct = $given !== null && $key !== null && $given === $key;
        $score += $correct ? 1 : 0;
        [$level, $track] = academyParts($id);
        foreach (['level' => $level, 'track' => $track] as $dimension => $value) {
            $breakdown[$dimension][$value]['correct'] = ($breakdown[$dimension][$value]['correct'] ?? 0) + ($correct ? 1 : 0);
            $breakdown[$dimension][$value]['total'] = ($breakdown[$dimension][$value]['total'] ?? 0) + 1;
        }
        $review[] = ['id' => $id, 'revision' => $revision, 'given' => $given, 'correct' => $correct, 'answer' => $key,
            'feedback' => $body['feedback'] ?? null, 'evidence' => $body['evidence'] ?? []];
    }
    return academyExamResult($examId, $score, count($answers), (int) $blueprint['passMark'], $breakdown, $review);
}

function academyExamResult(string $examId, int $score, int $total, int $passMark, array $breakdown, array $review): array
{
    return ['examId' => $examId, 'score' => $score, 'total' => $total, 'passMark' => $passMark,
        'percent' => $total > 0 ? round(100 * $score / $total, 1) : 0.0,
        'passed' => $score >= $passMark, 'breakdown' => $breakdown, 'review' => $review];
}

/** Grades an attempt at a fixed form: exactly its questions, at the form revision shown, against the stored key. */
function academyExamGradeFixedForm(PDO $db, string $examId, array $blueprint, array $answers): array
{
    $form = academyExamFixedForm($db, $examId, (int) $blueprint['fixedForm']);
    $byId = [];
    foreach ($form['questions'] as $q) $byId[$q['id']] = $q;
    if (count($answers) !== count($byId)) throw new AcademyExamError('INVALID_ANSWER', 'An attempt must contain exactly ' . count($byId) . ' questions');
    [$examLevel, $examTrack] = academyParts($examId);
    $seen = [];
    $score = 0;
    $breakdown = ['level' => [], 'track' => []];
    $review = [];
    foreach ($answers as $entry) {
        $id = is_array($entry) ? (string) ($entry['id'] ?? '') : '';
        $revision = is_array($entry) ? ($entry['revision'] ?? null) : null;
        if (!isset($byId[$id]) || isset($seen[$id])) throw new AcademyExamError('INVALID_QUESTION', 'Invalid or repeated question in the attempt');
        if ($revision !== $form['revision']) throw new AcademyExamError('EXAM_VERSION_NOT_FOUND', 'An answer names another version of the exam form');
        $seen[$id] = true;
        $question = $byId[$id];
        $key = $form['keys'][$id];
        $raw = $entry['answer'] ?? null;
        $given = $raw === null || $raw === '' || $raw === [] ? null : academyExamNormalizeAnswer($question, $raw);
        if ($raw !== null && $raw !== '' && $raw !== [] && $given === null) throw new AcademyExamError('INVALID_ANSWER', 'The answer to ' . $id . ' does not fit its question');
        $correct = $given !== null && $given === academyExamNormalizeAnswer($question, $key['answer']);
        $score += $correct ? 1 : 0;
        [$level, $track] = academyParts((string) ($question['lessonId'] ?? ''));
        foreach (['level' => $level ?? $examLevel, 'track' => $track ?? $examTrack] as $dimension => $value) {
            if ($value === null) continue;
            $breakdown[$dimension][$value]['correct'] = ($breakdown[$dimension][$value]['correct'] ?? 0) + ($correct ? 1 : 0);
            $breakdown[$dimension][$value]['total'] = ($breakdown[$dimension][$value]['total'] ?? 0) + 1;
        }
        // Feedback as written in the key: the note for a wrong choice when there is one, else the explanation.
        $wrongNote = array_filter((array) ($key['incorrect'] ?? []), static fn (mixed $t): bool => is_string($t) && trim($t) !== '');
        $explanation = array_filter((array) ($key['explanation'] ?? []), static fn (mixed $t): bool => is_string($t) && trim($t) !== '');
        $review[] = ['id' => $id, 'revision' => $form['revision'], 'given' => $given, 'correct' => $correct,
            'answer' => academyExamNormalizeAnswer($question, $key['answer']),
            'feedback' => (!$correct && $wrongNote !== []) ? $wrongNote : ($explanation !== [] ? $explanation : null)];
    }
    return academyExamResult($examId, $score, count($answers), (int) $blueprint['passMark'], $breakdown, $review);
}
