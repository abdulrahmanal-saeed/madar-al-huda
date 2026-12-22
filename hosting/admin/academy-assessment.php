<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-review.php';
require_once __DIR__ . '/academy-feed.php';
require_once __DIR__ . '/academy-editor.php';
require_once __DIR__ . '/academy-exam-runtime.php';
require_once __DIR__ . '/academy-progression.php';
require_once __DIR__ . '/m4-preview.php';

/*
 * Assessment settings (M4-02 / REQ-046, REQ-048).
 *
 * What the owner can change here is only what every installed reader already understands: the pass mark of a lesson
 * quiz and of an exam. Attempt limits and new prerequisite kinds are not read by any shipped reader, so they are not
 * offered (docs/academy/ASSESSMENT_RULES.md lists them as needing a newer reader).
 *
 *  - A change is a new draft revision of the quiz or exam (immutable revisions, so history and rollback exist already).
 *  - Nothing reaches learners until the owner previews it and confirms with a single-use token bound to the draft, the
 *    questions it will serve, the live revision and the audit of its references (m4-preview.php).
 *  - What a learner earned stays: a stored attempt keeps the verdict it had when it was taken, an exam attempt is pinned
 *    to the revision it started with, and a track remembered as cleared stays cleared. The preview says so.
 *  - The student's view of an attempt never contains answers, feedback or keys.
 */

const ACADEMY_ASSESSMENT_DOMAIN = 'academy.assessment';
const ACADEMY_ASSESSMENT_KINDS = ['quiz', 'exam'];
/** Keys that must never appear in anything shown as "what the student sees". */
const ACADEMY_ASSESSMENT_SECRET_KEYS = ['answer', 'answers', 'key', 'keys', 'feedback', 'evidence', 'correct', 'explanation', 'rationale'];

function academyAssessmentEvent(PDO $db, string $subject, string $event, string $actor, string $detail = ''): void
{
    $db->prepare('INSERT INTO academy_m4_events(domain, subject, event, actor, detail, at) VALUES (?,?,?,?,?,?)')
        ->execute([ACADEMY_ASSESSMENT_DOMAIN, $subject, $event, $actor, mb_substr($detail, 0, 1000), time()]);
}

/** Whether any key anywhere in [value] is one that only the grader may see. */
function academyAssessmentLeaks(mixed $value): bool
{
    if (!is_array($value)) return false;
    foreach ($value as $key => $inner) {
        if (is_string($key) && in_array(strtolower($key), ACADEMY_ASSESSMENT_SECRET_KEYS, true)) return true;
        if (academyAssessmentLeaks($inner)) return true;
    }
    return false;
}

/**
 * Every reference problem across quizzes, exams, questions and activities, as owner-readable lines. Item ids only,
 * never a key. A quiz that names a question that no longer exists is reported here instead of silently serving fewer
 * questions.
 *
 * @return list<array{kind: string, id: string, problem: string}>
 */
function academyAssessmentAudit(PDO $db, ?string $onlyKind = null, ?string $onlyId = null): array
{
    $problems = [];
    $add = static function (string $kind, string $id, string $problem) use (&$problems): void { $problems[] = ['kind' => $kind, 'id' => $id, 'problem' => $problem]; };
    $rows = $db->query("SELECT kind, id, revision, published_revision FROM academy_items WHERE kind IN ('quiz','exam','question','activity') ORDER BY kind, id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $kind = (string) $row['kind'];
        $id = (string) $row['id'];
        if (($onlyKind !== null && $kind !== $onlyKind) || ($onlyId !== null && $id !== $onlyId)) continue;
        $body = academyRevisionBody($db, $kind, $id, (int) $row['revision']);
        if ($body === null) { $add($kind, $id, 'the latest revision is missing'); continue; }
        foreach (array_slice(academyValidate($kind, $body), 0, 4) as $line) $add($kind, $id, $line);
        $lesson = academyLessonOfRecord($id);
        if ($lesson !== null && $kind !== 'exam' && academyItem($db, 'lesson', $lesson) === null) $add($kind, $id, "its lesson {$lesson} does not exist");
        if ($kind === 'quiz') {
            $ids = (array) ($body['questionIds'] ?? []);
            if ($ids === []) $add($kind, $id, 'the quiz has no questions');
            if (count($ids) !== count(array_unique(array_map('strval', $ids)))) $add($kind, $id, 'a question is listed twice');
            if (isset($body['questionCount']) && (int) $body['questionCount'] !== count($ids)) $add($kind, $id, 'questionCount says ' . (int) $body['questionCount'] . ' but ' . count($ids) . ' questions are listed');
            if (isset($body['passMark']) && (!is_int($body['passMark']) || $body['passMark'] < 1 || $body['passMark'] > max(1, count($ids)))) {
                $add($kind, $id, 'passMark must be a whole number between 1 and ' . count($ids));
            }
            foreach ($ids as $qid) {
                $question = is_string($qid) ? academyItem($db, 'question', $qid) : null;
                if ($question === null) { $add($kind, $id, 'the quiz names a missing question ' . (is_string($qid) ? $qid : '?')); continue; }
                if ($row['published_revision'] !== null && $question['published_revision'] === null) $add($kind, $id, "the published quiz names question {$qid}, which is not published, so learners would get fewer questions");
                $qbody = academyRevisionBody($db, 'question', (string) $qid, (int) $question['revision']);
                $uses = (array) ($qbody['eligibleFor'] ?? []);
                if ($uses !== [] && !in_array('lesson_quiz', $uses, true)) $add($kind, $id, "question {$qid} is not marked for lesson quizzes");
            }
        } elseif ($kind === 'exam') {
            foreach (array_slice(academyTechnicalProblems($db, 'exam', $id), 0, 4) as $line) $add($kind, $id, $line);
        }
    }
    $seen = [];
    $unique = [];
    foreach ($problems as $problem) {
        $key = $problem['kind'] . '|' . $problem['id'] . '|' . $problem['problem'];
        if (!isset($seen[$key])) { $seen[$key] = true; $unique[] = $problem; }
    }
    return $unique;
}

/** @return array{kind:string, id:string, revision:int, publishedRevision:?int, body:array, publishedBody:?array, passMark:?int, liveMark:?int, total:int} */
function academyAssessmentCurrent(PDO $db, string $kind, string $id): array
{
    if (!in_array($kind, ACADEMY_ASSESSMENT_KINDS, true)) throw new InvalidArgumentException('Only quizzes and exams have assessment settings.');
    $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found.');
    $body = academyRevisionBody($db, $kind, $id, (int) $item['revision']) ?? throw new InvalidArgumentException('Record not found.');
    $published = $item['published_revision'] === null ? null : academyRevisionBody($db, $kind, $id, (int) $item['published_revision']);
    $total = $kind === 'quiz' ? count((array) ($body['questionIds'] ?? [])) : (int) ($body['questionCount'] ?? 0);
    return ['kind' => $kind, 'id' => $id, 'revision' => (int) $item['revision'], 'publishedRevision' => $item['published_revision'] === null ? null : (int) $item['published_revision'],
        'body' => $body, 'publishedBody' => $published, 'passMark' => isset($body['passMark']) ? (int) $body['passMark'] : null,
        'liveMark' => $published !== null && isset($published['passMark']) ? (int) $published['passMark'] : null, 'total' => $total];
}

/**
 * Saves a new pass mark as a draft revision. Nothing is published. A stale [baseRevision] is refused, as is a pass mark
 * that no score can reach.
 */
function academyAssessmentDraftPassMark(PDO $db, array $user, string $kind, string $id, int $baseRevision, int $passMark): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $kind, $id, $baseRevision, $passMark): array {
        $cur = academyAssessmentCurrent($db, $kind, $id);
        if ($cur['revision'] !== $baseRevision) throw new RuntimeException('This record changed while you were editing (now revision ' . $cur['revision'] . '). Reload and try again.');
        if ($cur['total'] < 1) throw new InvalidArgumentException('This record has no questions, so there is no pass mark to set.');
        if ($passMark < 1 || $passMark > $cur['total']) throw new InvalidArgumentException("The pass mark must be between 1 and {$cur['total']}.");
        $actor = academyActor($user);
        if ($kind === 'exam' && isset($cur['body']['fixedForm'])) {
            $done = academyExamDecide($db, $user, $id, (int) $cur['body']['fixedForm'], [], $passMark);
            $revision = (int) $done['examRevision'];
        } else {
            $saved = academySave($db, $kind, ['passMark' => $passMark] + $cur['body'], $cur['revision'], $actor);
            $revision = (int) $saved['revision'];
        }
        academyAssessmentEvent($db, "{$kind}:{$id}", 'pass-mark-drafted', $actor, "revision {$revision}: pass mark " . ($cur['passMark'] ?? 'none') . ' → ' . $passMark);
        return ['kind' => $kind, 'id' => $id, 'revision' => $revision, 'passMark' => $passMark];
    });
}

/**
 * A new draft revision with the content of an earlier published revision, to be previewed and published like any other
 * change. History is never rewritten: rolling back is writing the old content forward.
 */
function academyAssessmentRollbackDraft(PDO $db, array $user, string $kind, string $id, int $baseRevision, int $toRevision): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $kind, $id, $baseRevision, $toRevision): array {
        $cur = academyAssessmentCurrent($db, $kind, $id);
        if ($cur['revision'] !== $baseRevision) throw new RuntimeException('This record changed while you were editing (now revision ' . $cur['revision'] . '). Reload and try again.');
        if (!academyRevisionWasPublished($db, $kind, $id, $toRevision)) throw new InvalidArgumentException("Revision {$toRevision} was never published, so it is not a version to go back to.");
        $old = academyRevisionBody($db, $kind, $id, $toRevision) ?? throw new InvalidArgumentException('That revision is missing.');
        $saved = academySave($db, $kind, $old, $cur['revision'], academyActor($user));
        academyAssessmentEvent($db, "{$kind}:{$id}", 'rollback-drafted', academyActor($user), "revision {$saved['revision']} carries the content of revision {$toRevision}");
        return ['kind' => $kind, 'id' => $id, 'revision' => (int) $saved['revision'], 'from' => $toRevision];
    });
}

/**
 * The questions a quiz or exam would serve, each pinned to the revision and content hash that learners get now.
 * @return array{pins: list<array{id:string, revision:int, hash:string}>, problems: list<string>}
 */
function academyAssessmentPins(PDO $db, string $kind, string $id): array
{
    $cur = academyAssessmentCurrent($db, $kind, $id);
    $pins = [];
    $problems = [];
    if ($kind === 'quiz') {
        foreach ((array) ($cur['body']['questionIds'] ?? []) as $qid) {
            $item = is_string($qid) ? academyItem($db, 'question', $qid) : null;
            if ($item === null) { $problems[] = 'missing question ' . (is_string($qid) ? $qid : '?'); continue; }
            if ($item['published_revision'] === null) { $problems[] = "question {$qid} is not published"; continue; }
            $body = academyRevisionBody($db, 'question', (string) $qid, (int) $item['published_revision']);
            $pins[] = ['id' => (string) $qid, 'revision' => (int) $item['published_revision'], 'hash' => $body === null ? '' : academyHash($body)];
        }
    } elseif (isset($cur['body']['fixedForm'])) {
        $form = (int) $cur['body']['fixedForm'];
        $row = $db->prepare('SELECT questions FROM academy_exam_forms WHERE exam_id = ? AND revision = ?');
        $row->execute([$id, $form]);
        $questions = $row->fetchColumn();
        if ($questions === false) $problems[] = "the fixed form revision {$form} is not stored";
        else $pins[] = ['id' => $id . '#form', 'revision' => $form, 'hash' => hash('sha256', (string) $questions)];
    }
    return ['pins' => $pins, 'problems' => $problems];
}

/**
 * What a student would see when starting this assessment as drafted: questions and options only. Never a key.
 * @return array{title: string, questionCount: int, passMark: ?int, questions: list<array>}
 */
function academyAssessmentStudentView(PDO $db, string $kind, string $id): array
{
    $cur = academyAssessmentCurrent($db, $kind, $id);
    $questions = [];
    if ($kind === 'quiz') {
        foreach ((array) ($cur['body']['questionIds'] ?? []) as $qid) {
            $item = is_string($qid) ? academyItem($db, 'question', $qid) : null;
            $body = $item === null ? null : academyRevisionBody($db, 'question', (string) $qid, (int) $item['revision']);
            if ($body !== null) $questions[] = academyPublicQuestion($body, (int) $item['revision']);
        }
    } elseif (isset($cur['body']['fixedForm'])) {
        try {
            $form = academyExamFixedForm($db, $id, (int) $cur['body']['fixedForm']);
            foreach ($form['questions'] as $question) $questions[] = academyExamPublicFixedQuestion($question, $form['revision']);
        } catch (AcademyExamError $error) {
            $questions = [];
        }
    }
    return ['title' => $id, 'questionCount' => $cur['total'], 'passMark' => $cur['passMark'], 'questions' => $questions];
}

/**
 * The owner's preview of a pass-mark change: the student's view without answers, the verdict of every score before and
 * after, and the facts about learners that the change does not touch. Synthetic data only; it reads no real progress.
 */
function academyAssessmentSimulate(PDO $db, string $kind, string $id): array
{
    $cur = academyAssessmentCurrent($db, $kind, $id);
    $errors = [];
    $audit = academyAssessmentAudit($db, $kind, $id);
    foreach ($audit as $line) $errors[] = $line['problem'];
    $pins = academyAssessmentPins($db, $kind, $id);
    foreach ($pins['problems'] as $line) $errors[] = $line;
    if ($cur['passMark'] === null && $cur['liveMark'] === null) $errors[] = 'no pass mark is set, so there is nothing to preview';
    $effect = $cur['passMark'] === null || $cur['total'] < 1 ? null : academyPassMarkEffect($cur['liveMark'], $cur['passMark'], $cur['total']);
    $view = academyAssessmentStudentView($db, $kind, $id);
    if (academyAssessmentLeaks($view)) $errors[] = 'the student view would reveal an answer';
    $isChange = $cur['publishedRevision'] === null || $cur['publishedRevision'] !== $cur['revision'];
    if (!$isChange) $errors[] = 'the draft is the published revision; there is nothing to publish';
    return [
        'ok' => $errors === [], 'errors' => array_values(array_unique($errors)), 'kind' => $kind, 'id' => $id,
        'revision' => $cur['revision'], 'publishedRevision' => $cur['publishedRevision'], 'effect' => $effect, 'studentView' => $view, 'pins' => $pins['pins'],
        // Facts about people, true by design and proved by tests (PHP for the attempt pin, Dart for the stored verdict and cleared tracks).
        'learners' => [
            'storedResultsRewritten' => false, 'openExamAttemptsKeepTheirRevision' => true, 'clearedTracksStayCleared' => true,
            'newAttemptsUse' => 'the new pass mark', 'audience' => 'synthetic scores only',
        ],
        'readers' => 'every shipped reader (pass mark is already part of the quiz and exam they read)',
    ];
}

function academyAssessmentPreviewParts(PDO $db, string $kind, string $id): array
{
    $cur = academyAssessmentCurrent($db, $kind, $id);
    $pins = academyAssessmentPins($db, $kind, $id);
    return [
        'revision' => $cur['revision'] . ':' . academyHash($cur['body']),
        'assets' => array_map(static fn (array $p): string => $p['id'] . '@' . $p['revision'] . ':' . $p['hash'], $pins['pins']),
        'dependencies' => ['audit' => hash('sha256', json_encode(academyAssessmentAudit($db, $kind, $id), JSON_UNESCAPED_UNICODE)), 'unpinned' => $pins['problems']],
        'liveBase' => ['publishedRevision' => $cur['publishedRevision'], 'passMark' => $cur['liveMark']],
        'renderer' => m4PreviewRendererDescriptor('academy-assessment/1'),
        'audience' => ['learners' => 'synthetic-scores', 'readers' => 'all-shipped'],
        'schedule' => null,
    ];
}

/** The owner opens the preview. A change that fails the simulation gets no token. */
function academyAssessmentPreview(PDO $db, array $user, string $kind, string $id): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    $simulation = academyAssessmentSimulate($db, $kind, $id);
    $parts = academyAssessmentPreviewParts($db, $kind, $id);
    $publication = m4PreviewPublication(ACADEMY_ASSESSMENT_DOMAIN, 'publish', $parts);
    $confirmation = $simulation['ok'] && $publication['allowed'] ? m4PreviewIssue($db, academyActor($user), ACADEMY_ASSESSMENT_DOMAIN, "{$kind}:{$id}", 'publish', $parts) : null;
    return ['action' => 'publish', 'kind' => $kind, 'id' => $id, 'simulation' => $simulation, 'confirmation' => $confirmation, 'publication' => $publication];
}

/** Publishes the draft after re-checking, now, that nothing moved since the owner confirmed. */
function academyAssessmentPublish(PDO $db, array $user, string $kind, string $id, string $token): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $kind, $id, $token): array {
        $actor = academyActor($user);
        m4PreviewConsume($db, $actor, $token, ACADEMY_ASSESSMENT_DOMAIN, "{$kind}:{$id}", 'publish', academyAssessmentPreviewParts($db, $kind, $id));
        $simulation = academyAssessmentSimulate($db, $kind, $id);
        if (!$simulation['ok']) throw new InvalidArgumentException(implode(' ', $simulation['errors']));
        $cur = academyAssessmentCurrent($db, $kind, $id);
        $result = academyPublish($db, $user, $kind, $id, $cur['revision']);
        $pins = academyAssessmentPins($db, $kind, $id);
        $db->prepare('INSERT OR IGNORE INTO academy_assessment_pins(kind, item_id, revision, pins, pins_hash, actor, at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$kind, $id, $cur['revision'], json_encode($pins['pins'], JSON_UNESCAPED_UNICODE), hash('sha256', json_encode($pins['pins'], JSON_UNESCAPED_UNICODE)), $actor, time()]);
        academyAssessmentEvent($db, "{$kind}:{$id}", 'published', $actor, 'revision ' . $cur['revision']);
        return $result;
    });
}
