<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-review.php';
require_once __DIR__ . '/academy-exams.php';

/*
 * The owner's editing inside the Academy dashboard: a record's content (lesson, question, quiz, activity, card, exam)
 * and the owner's decisions on a fixed exam form. Every change is a new draft revision; the owner publishes it
 * separately. Nothing here invents content: the owner types it.
 *
 * Exam decisions (no review queue, no stages): a question held in the source documents, or without a valid key, is
 * resolved by the owner on the exam page in one of two ways, both recorded with the owner's note in a new form
 * revision (forms are append-only, so earlier attempts keep their version):
 *   - key:     the owner states the answer; the question is graded with it.
 *   - exclude: the question is left out of this form by the owner's decision; the question count changes and the
 *              owner states the new pass mark explicitly (never recomputed silently).
 * The held flag of the source is kept on the question as history ("heldInSource").
 */

const ACADEMY_EDITABLE_KINDS = ['lesson', 'quiz', 'question', 'activity', 'flashcard', 'exam', 'source'];

/** Saves the owner's edit of a record body (JSON) as a new draft revision, refusing a stale base. */
function academyOwnerSaveItem(PDO $db, array $user, string $kind, string $id, int $baseRevision, string $json): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (!in_array($kind, ACADEMY_EDITABLE_KINDS, true)) throw new InvalidArgumentException('This kind cannot be edited here');
    try {
        $body = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new InvalidArgumentException('The content is not valid JSON: ' . $e->getMessage());
    }
    if (!is_array($body)) throw new InvalidArgumentException('The content must be a JSON object');
    if ((string) ($body['id'] ?? '') !== $id) throw new InvalidArgumentException('The id cannot be changed (stable ids are permanent)');
    if ($kind === 'exam' && isset($body['fixedForm'])) {
        $stored = academyLatestBody($db, 'exam', $id);
        if (($stored['fixedForm'] ?? null) !== $body['fixedForm']) throw new InvalidArgumentException('The form revision is changed by the exam decisions, not by hand');
    }
    $saved = academySave($db, $kind, $body, $baseRevision, academyActor($user));
    if ($saved['changed']) academyEvent($db, $kind, $id, $saved['revision'], 'edited', academyActor($user), 'owner edit in the dashboard');
    return $saved;
}

/** The latest stored form of an exam (with keys: dashboard only, owner only). */
function academyExamLatestForm(PDO $db, string $examId): ?array
{
    $row = $db->prepare('SELECT * FROM academy_exam_forms WHERE exam_id = ? ORDER BY revision DESC LIMIT 1');
    $row->execute([$examId]);
    $form = $row->fetch(PDO::FETCH_ASSOC);
    if ($form === false) return null;
    $form['questions'] = json_decode((string) $form['questions'], true) ?: [];
    $form['keys'] = json_decode((string) $form['keys'], true) ?: [];
    $form['sources'] = json_decode((string) $form['sources'], true) ?: [];
    return $form;
}

/**
 * Applies the owner's decisions to the latest form of [examId] (based on [baseRevision]) as a new form revision and
 * points the exam draft at it.
 *
 * @param array<string, array{action: string, answer?: string, note?: string}> $decisions by question id
 * @param ?int $passMark required when the question count changes; otherwise optional (the owner may change it)
 */
function academyExamDecide(PDO $db, array $user, string $examId, int $baseRevision, array $decisions, ?int $passMark): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if ($decisions === [] && $passMark === null) throw new InvalidArgumentException('Nothing to change');
    return academyTx($db, function () use ($db, $user, $examId, $baseRevision, $decisions, $passMark): array {
        $form = academyExamLatestForm($db, $examId) ?? throw new InvalidArgumentException('This exam has no stored form');
        if ((int) $form['revision'] !== $baseRevision) throw new RuntimeException('The form is now at revision ' . $form['revision'] . '; reload before deciding');
        $actor = academyActor($user);
        $questions = $form['questions'];
        $keys = $form['keys'];
        $byId = [];
        foreach ($questions as $i => $q) $byId[(string) $q['id']] = $i;
        foreach ($decisions as $qid => $d) {
            if (!isset($byId[$qid])) throw new InvalidArgumentException("{$qid} is not in this form");
            $note = trim((string) ($d['note'] ?? ''));
            if (mb_strlen($note) < 3) throw new InvalidArgumentException("Say why for {$qid}");
            $q = $questions[$byId[$qid]];
            $record = ['action' => (string) ($d['action'] ?? ''), 'by' => $actor, 'at' => time(), 'note' => mb_substr($note, 0, 500), 'formRevision' => (int) $form['revision']];
            if ($record['action'] === 'key') {
                $answer = trim((string) ($d['answer'] ?? ''));
                $normalized = academyExamNormalizeAnswer($q, $answer);
                if ($normalized === null || academyExamKeyProblem($q, ['answer' => $normalized]) !== null) throw new InvalidArgumentException("The answer for {$qid} does not fit the question");
                $keys[$qid] = ['answer' => $normalized] + (is_array($keys[$qid] ?? null) ? $keys[$qid] : []);
                $keys[$qid]['answer'] = $normalized;
                $keys[$qid]['ownerKeyed'] = true;
                $q['excluded'] = false;
            } elseif ($record['action'] === 'exclude') {
                $q['excluded'] = true;
            } elseif ($record['action'] === 'include') {
                $q['excluded'] = false;
            } else {
                throw new InvalidArgumentException("Unknown decision for {$qid}");
            }
            if (!empty($q['held'])) $q['heldInSource'] = true;
            $q['held'] = false;
            $q['ownerDecisions'] = array_merge((array) ($q['ownerDecisions'] ?? []), [$record]);
            if ($record['action'] !== 'exclude') unset($q['excluded']);
            $questions[$byId[$qid]] = $q;
        }
        $active = array_values(array_filter($questions, static fn (array $q): bool => empty($q['excluded'])));
        $count = count($active);
        if ($count < 1) throw new InvalidArgumentException('An exam needs at least one question');
        $countChanged = $count !== (int) $form['question_count'];
        if ($countChanged && $passMark === null) {
            throw new InvalidArgumentException("The exam now has {$count} questions instead of {$form['question_count']}: state the pass mark");
        }
        $pass = $passMark ?? (int) $form['pass_mark'];
        $total = $passMark !== null || $countChanged ? $count : (int) $form['pass_total'];
        if ($pass < 1 || $pass > $count) throw new InvalidArgumentException("The pass mark must be between 1 and {$count}");
        $qJson = json_encode($questions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $kJson = json_encode($keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sha = hash('sha256', $qJson . "\n" . $kJson . "\n" . $pass . '/' . $total);
        $revision = (int) $form['revision'] + 1;
        $db->prepare('INSERT INTO academy_exam_forms(exam_id, revision, content_sha256, question_count, pass_mark, pass_total, questions, keys, sources, actor, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$examId, $revision, $sha, $count, $pass, $total, $qJson, $kJson,
            json_encode($form['sources']), $actor, time()]);
        $blueprint = academyLatestBody($db, 'exam', $examId) ?? ['id' => $examId];
        $blueprint['fixedForm'] = $revision;
        $blueprint['questionCount'] = $count;
        $blueprint['passMark'] = (int) ceil($pass * $count / $total);
        $item = academyItem($db, 'exam', $examId);
        $saved = academySave($db, 'exam', $blueprint, (int) ($item['revision'] ?? 0), $actor);
        academyEvent($db, 'exam', $examId, $saved['revision'], 'exam-decision', $actor,
            'form ' . $revision . ': ' . implode(', ', array_map(static fn (string $id, array $d): string => $id . ' ' . ($d['action'] ?? ''), array_keys($decisions), $decisions)));
        return ['examId' => $examId, 'formRevision' => $revision, 'examRevision' => $saved['revision'], 'questionCount' => $count,
            'passMark' => $blueprint['passMark'], 'problems' => academyExamFormProblems($db, $examId, $revision)];
    });
}

/**
 * Grades the stored key against itself and a blank attempt: proves every key grades and the pass mark is reachable.
 * For the owner's "test grading" button. Returns counts only.
 */
function academyExamSelfTest(PDO $db, string $examId): array
{
    $form = academyExamLatestForm($db, $examId) ?? throw new InvalidArgumentException('This exam has no stored form');
    $problems = academyExamFormProblems($db, $examId, (int) $form['revision']);
    if ($problems !== []) return ['ok' => false, 'problems' => $problems];
    $blueprint = ['fixedForm' => (int) $form['revision'], 'passMark' => (int) ceil($form['pass_mark'] * $form['question_count'] / max(1, $form['pass_total']))];
    $active = array_values(array_filter($form['questions'], static fn (array $q): bool => empty($q['excluded'])));
    $perfect = array_map(static fn (array $q): array => ['id' => $q['id'], 'revision' => (int) $form['revision'], 'answer' => $form['keys'][$q['id']]['answer']], $active);
    $blank = array_map(static fn (array $q): array => ['id' => $q['id'], 'revision' => (int) $form['revision'], 'answer' => null], $active);
    $full = academyExamGradeFixedForm($db, $examId, $blueprint, $perfect);
    $none = academyExamGradeFixedForm($db, $examId, $blueprint, $blank);
    return ['ok' => $full['score'] === $full['total'] && $none['score'] === 0 && $full['passed'] && !$none['passed'],
        'keyScore' => $full['score'] . '/' . $full['total'], 'blankScore' => $none['score'] . '/' . $none['total'], 'passMark' => $full['passMark'], 'problems' => []];
}
