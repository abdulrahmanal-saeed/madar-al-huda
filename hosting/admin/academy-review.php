<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';

/*
 * Academy publication (docs/academy/LIFECYCLE.md). Owner decision 2026-12-08: three states only.
 *
 *   draft      everything imported or edited; never served
 *   published  the owner published the exact current revision; served
 *   archived   taken out of use by the owner; never served, kept with its history
 *
 * There are no review, approval or verification stages. Technical problems (a quiz that names a missing question, an exam
 * question without a valid key) block publishing because the content would not work; scholarly or editorial warnings
 * are shown to the owner and never block. Publishing is the owner's decision and is not a scholarly approval.
 * Legacy reviews (academy_reviews) and legacy states (academy_legacy_statuses) stay readable as notes.
 * MCP keys and imports never publish, unpublish or archive.
 */

const ACADEMY_PUBLISH_ROLES = ['owner'];

function academyAssertHuman(array $user, array $roles): void
{
    $id = $user['id'] ?? null;
    if (!is_int($id) && !(is_string($id) && ctype_digit($id))) throw new InvalidArgumentException('This step needs a signed-in person');
    if (!in_array($user['role'] ?? '', $roles, true)) throw new InvalidArgumentException('This role may not take this step');
}

/**
 * What would stop the current revision from working once published. Errors only: a non-empty list blocks publishing.
 * Never includes answer keys.
 */
function academyTechnicalProblems(PDO $db, string $kind, string $id): array
{
    $body = academyLatestBody($db, $kind, $id);
    if ($body === null) return ['record not found'];
    $problems = academyValidate($kind, $body);
    if ($kind === 'exam' && isset($body['fixedForm'])) {
        $problems = array_merge($problems, academyExamFormProblems($db, $id, (int) $body['fixedForm']));
    }
    if ($kind === 'quiz') {
        foreach ((array) ($body['questionIds'] ?? []) as $qid) {
            if (!is_string($qid) || academyItem($db, 'question', $qid) === null) $problems[] = 'the quiz names a missing question ' . (is_string($qid) ? $qid : '?');
        }
    }
    return array_values(array_unique($problems));
}

/**
 * Problems of a stored fixed exam form that make it unusable: held items, questions without a key, keys that name no
 * option of their question, counts that disagree. Item ids only, never the keys.
 */
function academyExamFormProblems(PDO $db, string $examId, int $revision): array
{
    $row = $db->prepare('SELECT question_count, pass_mark, pass_total, questions, keys FROM academy_exam_forms WHERE exam_id = ? AND revision = ?');
    $row->execute([$examId, $revision]);
    $form = $row->fetch(PDO::FETCH_ASSOC);
    if ($form === false) return ["the fixed form revision {$revision} is not stored"];
    $questions = json_decode((string) $form['questions'], true);
    $keys = json_decode((string) $form['keys'], true);
    if (!is_array($questions) || !is_array($keys)) return ['the fixed form is unreadable'];
    $questions = array_values(array_filter($questions, static fn (mixed $q): bool => is_array($q) && empty($q['excluded'])));
    $problems = [];
    if (count($questions) !== (int) $form['question_count']) $problems[] = 'the form holds ' . count($questions) . ' questions but declares ' . $form['question_count'];
    $held = $unkeyed = $badKey = [];
    foreach ($questions as $q) {
        $qid = (string) ($q['id'] ?? '');
        if (!empty($q['held'])) $held[] = $qid;
        $answer = $keys[$qid]['answer'] ?? null;
        if (!is_string($answer) || $answer === '') { $unkeyed[] = $qid; continue; }
        if (in_array($q['type'] ?? 'single_choice', ['single_choice', 'multiple_choice', 'true_false', 'scenario', 'multiple_select', 'ordering'], true)) {
            $options = array_map(static fn (array $o): string => (string) ($o['id'] ?? ''), (array) ($q['options'] ?? []));
            foreach (preg_split('/\s*[,،;]\s*/u', trim($answer)) ?: [] as $one) if (!in_array(trim($one), $options, true)) { $badKey[] = $qid; break; }
        }
    }
    if ($held !== []) $problems[] = 'held for a decision in the source documents: ' . implode(', ', $held);
    if ($unkeyed !== []) $problems[] = 'no answer key: ' . implode(', ', $unkeyed);
    if ($badKey !== []) $problems[] = 'the key names an option the question does not have: ' . implode(', ', $badKey);
    return $problems;
}

/** Notes for the owner that never block: warnings carried by the record and legacy review notes. */
function academyContentWarnings(PDO $db, string $kind, string $id): array
{
    $body = academyLatestBody($db, $kind, $id) ?? [];
    $warnings = [];
    foreach (['warnings', 'validationWarnings'] as $field) {
        foreach ((array) ($body[$field] ?? []) as $w) if (is_string($w) && trim($w) !== '') $warnings[] = $w;
    }
    $legacy = $db->prepare('SELECT legacy_status FROM academy_legacy_statuses WHERE kind = ? AND item_id = ?');
    $legacy->execute([$kind, $id]);
    if (($state = $legacy->fetchColumn()) !== false) $warnings[] = 'legacy state before the three-state model: ' . $state;
    $notes = $db->prepare("SELECT role, reviewer_name, note, revision FROM academy_reviews WHERE kind = ? AND item_id = ? AND verdict = 'changes_requested' ORDER BY id DESC LIMIT 10");
    $notes->execute([$kind, $id]);
    foreach ($notes->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $warnings[] = "earlier {$n['role']} note by {$n['reviewer_name']} on revision {$n['revision']}: {$n['note']}";
    }
    return $warnings;
}

function academyPublicationLog(PDO $db, string $kind, string $id, int $revision, string $hash, string $action, string $actor, string $reason): void
{
    $db->prepare('INSERT INTO academy_publications(kind, item_id, revision, content_hash, action, actor, reason, at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$kind, $id, $revision, $hash, $action, $actor, mb_substr($reason, 0, 1000), time()]);
}

/** Publish the exact current revision on the signed-in owner's decision. Only technical problems block it. */
function academyPublish(PDO $db, array $user, string $kind, string $id, int $revision): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $kind, $id, $revision): array {
        $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found');
        academyAssertNotOptionalUnit($db, $id);
        if ((int) $item['revision'] !== $revision) throw new RuntimeException('The record is now at revision ' . $item['revision'] . '; reload before publishing');
        if ((int) ($item['published_revision'] ?? 0) === $revision && $item['status'] === 'published') {
            return ['id' => $id, 'kind' => $kind, 'publishedRevision' => $revision, 'status' => 'published'];
        }
        $problems = academyTechnicalProblems($db, $kind, $id);
        if ($problems !== []) throw new InvalidArgumentException("{$id} cannot work as it is: " . implode('; ', array_slice($problems, 0, 5)));
        $actor = academyActor($user);
        $db->prepare("UPDATE academy_items SET status = 'published', published_revision = ?, approved_hash = NULL WHERE kind = ? AND id = ?")->execute([$revision, $kind, $id]);
        academyEvent($db, $kind, $id, $revision, 'published', $actor);
        academyPublicationLog($db, $kind, $id, $revision, (string) $item['content_hash'], 'publish', $actor, '');
        return ['id' => $id, 'kind' => $kind, 'publishedRevision' => $revision, 'status' => 'published'];
    });
}

/** Current lesson and its own components, never other lessons or course exams. */
function academyPublicationBundle(PDO $db, string $lessonId): array
{
    if (!academyIdValid('lesson', $lessonId)) throw new InvalidArgumentException('Invalid lesson id');
    $lesson = academyItem($db, 'lesson', $lessonId) ?? throw new InvalidArgumentException('Record not found');
    $q = $db->prepare("SELECT * FROM academy_items WHERE kind IN ('quiz','question','activity','flashcard') AND id LIKE ? ORDER BY kind, id");
    $q->execute([$lessonId . '-%']);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $byId = array_column($rows, null, 'id');
    $quiz = academyLatestBody($db, 'quiz', $lessonId . '-QUIZ');
    if ($quiz !== null) foreach ((array) ($quiz['questionIds'] ?? []) as $id) {
        if (!is_string($id) || !isset($byId[$id]) || $byId[$id]['kind'] !== 'question') {
            throw new InvalidArgumentException('Quiz references a missing or unrelated question');
        }
    }
    $bundle = array_map(static fn(array $r): array => [
        'kind' => (string) $r['kind'], 'id' => (string) $r['id'], 'revision' => (int) $r['revision'],
        'hash' => (string) $r['content_hash'], 'published' => $r['published_revision'] === null ? null : (int) $r['published_revision'],
    ], array_merge([$lesson], $rows));
    if (getenv('MADAR_M1') === '1') {
        // Bind the existing selection token to the served media and resolved links too.
        $deps = [];
        foreach ([
            "SELECT id,file,sha256,bytes,status,duration_seconds FROM academy_media WHERE lesson_id=? ORDER BY id",
            "SELECT id,target_type,target_ref,status FROM academy_relationships WHERE from_id=? ORDER BY id",
            "SELECT media_id,path,sha256,status FROM academy_media_variants WHERE lesson_id=? AND is_active=1 ORDER BY media_id",
        ] as $sql) {
            $query = $db->prepare($sql);
            $query->execute([$lessonId]);
            $deps[] = $query->fetchAll(PDO::FETCH_NUM);
        }
        $bundle[0]['dependencies'] = hash('sha256', json_encode($deps, JSON_THROW_ON_ERROR));
    }
    return $bundle;
}

function academyPublicationSnapshot(array $bundle): string
{
    return hash('sha256', json_encode($bundle, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
}

/** Publish exactly the selected lesson bundles, atomically, rejecting stale component revisions. */
function academyPublishLessons(PDO $db, array $user, array $selected): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if ($selected === [] || count($selected) > array_sum(ACADEMY_LEVELS)) throw new InvalidArgumentException('Select one or more lessons');
    return academyTx($db, function () use ($db, $user, $selected): array {
        $bundles = [];
        foreach ($selected as $value) {
            if (!is_string($value) || preg_match('/^((?:FND|INT|ADV)-[A-Z]{3}-\d{2,3}):([a-f0-9]{64})$/D', $value, $m) !== 1) throw new InvalidArgumentException('Invalid publication selection');
            if (isset($bundles[$m[1]])) throw new InvalidArgumentException('Duplicate lesson selection');
            $bundle = academyPublicationBundle($db, $m[1]);
            if (!hash_equals(academyPublicationSnapshot($bundle), $m[2])) throw new RuntimeException('Lesson or its components changed; reload before publishing: ' . $m[1]);
            $bundles[$m[1]] = $bundle;
        }
        $count = 0;
        foreach ($bundles as $bundle) foreach ($bundle as $record) {
            academyPublish($db, $user, $record['kind'], $record['id'], $record['revision']);
            $count++;
        }
        return ['lessons' => count($bundles), 'records' => $count];
    });
}

/** The records an unpublish or archive of [$id] acts on: a lesson with its own components, anything else alone. */
function academyLifecycleTargets(PDO $db, string $kind, string $id): array
{
    $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found');
    if ($kind !== 'lesson') return [$item];
    $q = $db->prepare("SELECT * FROM academy_items WHERE kind IN ('quiz','question','activity','flashcard') AND id LIKE ? ORDER BY kind, id");
    $q->execute([$item['id'] . '-%']);
    return array_merge([$item], $q->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Moves [$id] (a lesson together with its components) to [$to]: 'draft' takes it off the app and keeps it editable,
 * 'archived' takes it out of use. Nothing is deleted; every revision and event stays.
 */
function academySetLifecycle(PDO $db, array $user, string $kind, string $id, string $to, string $reason): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (!in_array($to, ['draft', 'archived'], true)) throw new InvalidArgumentException('Unknown state');
    if ($to === 'archived' && mb_strlen(trim($reason)) < 3) throw new InvalidArgumentException('Archiving needs a reason');
    return academyTx($db, function () use ($db, $user, $kind, $id, $to, $reason): array {
        $targets = academyLifecycleTargets($db, $kind, $id);
        if ($to === 'draft' && $targets[0]['published_revision'] === null && $targets[0]['status'] !== 'archived') {
            throw new InvalidArgumentException('Only a published or archived record can be moved back to draft');
        }
        $actor = academyActor($user);
        $changed = 0;
        foreach ($targets as $t) {
            if ($t['status'] === $to && $t['published_revision'] === null) continue;
            $db->prepare('UPDATE academy_items SET status = ?, published_revision = NULL, approved_hash = NULL WHERE kind = ? AND id = ?')->execute([$to, $t['kind'], $t['id']]);
            $event = $to === 'archived' ? 'archived' : ($t['published_revision'] !== null ? 'unpublished' : 'restored');
            academyEvent($db, $t['kind'], $t['id'], (int) ($t['published_revision'] ?? $t['revision']), $event, $actor, $reason);
            if ($t['published_revision'] !== null) {
                academyPublicationLog($db, $t['kind'], $t['id'], (int) $t['published_revision'], (string) $t['content_hash'], $to === 'archived' ? 'archive' : 'unpublish', $actor, $reason);
            }
            $changed++;
        }
        return ['id' => $targets[0]['id'], 'kind' => $kind, 'status' => $to, 'records' => $changed];
    });
}

function academyUnpublish(PDO $db, array $user, string $kind, string $id, string $reason = ''): array
{
    return academySetLifecycle($db, $user, $kind, $id, 'draft', $reason);
}

function academyArchive(PDO $db, array $user, string $kind, string $id, string $reason): array
{
    return academySetLifecycle($db, $user, $kind, $id, 'archived', $reason);
}

/** Earlier name of archiving a published record, kept for callers written before the three-state model. */
function academyWithdraw(PDO $db, array $user, string $kind, string $id, string $reason): array
{
    $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found');
    if ($item['published_revision'] === null) throw new InvalidArgumentException('Only a published record can be withdrawn');
    return academyArchive($db, $user, $kind, $id, $reason);
}

/** Records not published in their current revision (drafts and archived), with their technical problems. */
function academyDraftList(PDO $db, ?string $level = null, int $limit = 50): array
{
    $rows = $db->prepare("SELECT kind, id, status FROM academy_items WHERE status <> 'published'" . ($level === null ? '' : ' AND level = ?') . ' ORDER BY level, track, sort_order, id LIMIT ?');
    $n = 1;
    if ($level !== null) $rows->bindValue($n++, $level);
    $rows->bindValue($n, max(1, min(200, $limit)), PDO::PARAM_INT);
    $rows->execute();
    return array_map(static fn (array $r): array => $r + ['problems' => academyTechnicalProblems($db, $r['kind'], $r['id'])], $rows->fetchAll(PDO::FETCH_ASSOC));
}
