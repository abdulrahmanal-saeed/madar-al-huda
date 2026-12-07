<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-storage.php';

/*
 * Academy review and publication gates (docs/CONTENT_GOVERNANCE.md).
 *
 * draft -> source_verified -> scholarly_reviewed -> language_reviewed -> approved -> published (or withdrawn)
 *
 *  - A review is a named person's verdict on one exact revision hash, for one
 *    role. Any later revision is a new hash and starts over.
 *  - Only signed-in owners and reviewers record reviews; only the owner
 *    publishes or withdraws. MCP keys and imports are never reviewers.
 *  - Passing tests or finishing code approves nothing.
 */

const ACADEMY_REVIEW_ROLES_ALLOWED = ['owner', 'reviewer'];
const ACADEMY_PUBLISH_ROLES = ['owner'];
const ACADEMY_REVIEW_ROLES = ['sources', 'rights', 'scholarly', 'language', 'assessment', 'media'];
const ACADEMY_VERDICTS = ['approve', 'changes_requested'];

/** Roles that must approve the exact revision before it can be approved. */
function academyRequiredRoles(PDO $db, string $kind, string $id): array
{
    $roles = match ($kind) {
        'lesson' => ['sources', 'rights', 'scholarly', 'language'],
        'quiz', 'question' => ['sources', 'scholarly', 'language', 'assessment'],
        'exam' => ['scholarly', 'language', 'assessment'],
        'source' => ['sources', 'rights'],
        default => ['scholarly', 'language'],
    };
    if ($kind === 'lesson') {
        $media = $db->prepare("SELECT COUNT(*) FROM academy_media WHERE lesson_id = ? AND file IS NOT NULL AND file <> ''");
        $media->execute([$id]);
        if ((int) $media->fetchColumn() > 0) $roles[] = 'media';
    }
    return $roles;
}

function academyAssertHuman(array $user, array $roles): void
{
    $id = $user['id'] ?? null;
    if (!is_int($id) && !(is_string($id) && ctype_digit($id))) throw new InvalidArgumentException('This step needs a signed-in person');
    if (!in_array($user['role'] ?? '', $roles, true)) throw new InvalidArgumentException('This role may not take this step');
}

/** Latest verdict per role on the item's current revision and hash. */
function academyCurrentReviews(PDO $db, string $kind, string $id): array
{
    $item = academyItem($db, $kind, $id);
    if ($item === null) return [];
    $rows = $db->prepare('SELECT * FROM academy_reviews WHERE kind = ? AND item_id = ? AND revision = ? AND content_hash = ? ORDER BY id');
    $rows->execute([$kind, $id, (int) $item['revision'], $item['content_hash']]);
    $latest = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) $latest[$row['role']] = $row;
    return $latest;
}

/** What still stands between the current revision and approval or publication. */
function academyBlockers(PDO $db, string $kind, string $id): array
{
    $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found');
    $blockers = [];
    $reviews = academyCurrentReviews($db, $kind, $id);
    foreach (academyRequiredRoles($db, $kind, $id) as $role) {
        $verdict = $reviews[$role]['verdict'] ?? null;
        if ($verdict === null) $blockers[] = "missing {$role} review";
        elseif ($verdict !== 'approve') $blockers[] = "{$role} review asks for changes";
    }
    if ($item['status'] === 'approved' || $item['status'] === 'published') {
        if ($item['approved_hash'] !== $item['content_hash']) $blockers[] = 'approval belongs to an earlier revision';
    }
    return $blockers;
}

/** The status the current reviews support. */
function academyStatusFor(PDO $db, string $kind, string $id): string
{
    $reviews = academyCurrentReviews($db, $kind, $id);
    $ok = static fn (string $role): bool => ($reviews[$role]['verdict'] ?? '') === 'approve';
    $required = academyRequiredRoles($db, $kind, $id);
    foreach ($reviews as $row) {
        if ($row['verdict'] !== 'approve') return 'draft';
    }
    $sourceRoles = array_values(array_intersect(['sources', 'rights'], $required));
    if (array_filter($sourceRoles, static fn (string $r): bool => !$ok($r)) !== []) return 'draft';
    if (in_array('scholarly', $required, true) && !$ok('scholarly')) return $sourceRoles === [] ? 'draft' : 'source_verified';
    if (in_array('language', $required, true) && !$ok('language')) return 'scholarly_reviewed';
    foreach ($required as $role) {
        if (!$ok($role)) return 'language_reviewed';
    }
    return 'approved';
}

/**
 * Records one named review of the item's current revision and moves its status.
 * [$revision] and [$contentHash] are what the reviewer actually read.
 */
function academyReviewRecord(PDO $db, array $user, string $kind, string $id, int $revision, string $contentHash,
    string $role, string $verdict, string $reviewerName, string $qualification = '', string $note = ''): array
{
    academyAssertHuman($user, ACADEMY_REVIEW_ROLES_ALLOWED);
    if (!in_array($role, ACADEMY_REVIEW_ROLES, true)) throw new InvalidArgumentException('Unknown review role');
    if (!in_array($verdict, ACADEMY_VERDICTS, true)) throw new InvalidArgumentException('Unknown verdict');
    $reviewerName = trim($reviewerName);
    if (mb_strlen($reviewerName) < 3) throw new InvalidArgumentException('The responsible reviewer must be named');
    if (in_array($role, ['scholarly', 'language'], true) && mb_strlen(trim($qualification)) < 3) {
        throw new InvalidArgumentException('A scholarly or language review must state the reviewer\'s qualification');
    }
    if ($verdict === 'changes_requested' && mb_strlen(trim($note)) < 3) throw new InvalidArgumentException('Say what must change');
    return academyTx($db, function () use ($db, $user, $kind, $id, $revision, $contentHash, $role, $verdict, $reviewerName, $qualification, $note): array {
        $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found');
        if (!in_array($role, academyRequiredRoles($db, $kind, $id), true)) throw new InvalidArgumentException("A {$kind} needs no {$role} review");
        if ((int) $item['revision'] !== $revision || !hash_equals((string) $item['content_hash'], $contentHash)) {
            throw new RuntimeException('The record changed since it was read; review the current revision');
        }
        $actor = academyActor($user);
        $db->prepare('INSERT INTO academy_reviews(kind, item_id, revision, content_hash, role, reviewer, verdict, note, at, reviewer_name, qualification)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$kind, $id, $revision, $contentHash, $role, $actor, $verdict, mb_substr($note, 0, 1000), time(), $reviewerName, mb_substr(trim($qualification), 0, 300)]);
        academyEvent($db, $kind, $id, $revision, "review:{$role}:{$verdict}", $actor, $reviewerName);
        $status = academyStatusFor($db, $kind, $id);
        if ($item['status'] !== 'published' || $status !== 'approved') {
            $db->prepare('UPDATE academy_items SET status = ?, approved_hash = ? WHERE kind = ? AND id = ?')
                ->execute([$item['status'] === 'published' ? 'published' : $status, $status === 'approved' ? $contentHash : null, $kind, $id]);
        } else {
            $db->prepare('UPDATE academy_items SET approved_hash = ? WHERE kind = ? AND id = ?')->execute([$contentHash, $kind, $id]);
        }
        return ['id' => $id, 'kind' => $kind, 'revision' => $revision, 'status' => $item['status'] === 'published' && $status !== 'approved' ? 'published' : $status,
            'blockers' => academyBlockers($db, $kind, $id)];
    });
}

function academyPublicationLog(PDO $db, string $kind, string $id, int $revision, string $hash, string $action, string $actor, string $reason): void
{
    $db->prepare('INSERT INTO academy_publications(kind, item_id, revision, content_hash, action, actor, reason, at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$kind, $id, $revision, $hash, $action, $actor, mb_substr($reason, 0, 1000), time()]);
}

/** Publishes the approved revision. Only the owner; only when nothing blocks and the approval is for this exact hash. */
function academyPublish(PDO $db, array $user, string $kind, string $id, int $revision): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    return academyTx($db, function () use ($db, $user, $kind, $id, $revision): array {
        $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found');
        if ((int) $item['revision'] !== $revision) throw new RuntimeException('The record is now at revision ' . $item['revision'] . '; publish the revision that was approved');
        if ($item['status'] !== 'approved') throw new InvalidArgumentException('Only an approved record can be published (status: ' . $item['status'] . ')');
        $blockers = academyBlockers($db, $kind, $id);
        if ($blockers !== [] || $item['approved_hash'] !== $item['content_hash']) {
            throw new InvalidArgumentException('Publication is blocked: ' . implode('; ', $blockers ?: ['approval is not for this revision']));
        }
        $actor = academyActor($user);
        $db->prepare("UPDATE academy_items SET status = 'published', published_revision = ? WHERE kind = ? AND id = ?")->execute([$revision, $kind, $id]);
        academyEvent($db, $kind, $id, $revision, 'published', $actor);
        academyPublicationLog($db, $kind, $id, $revision, (string) $item['content_hash'], 'publish', $actor, '');
        return ['id' => $id, 'kind' => $kind, 'publishedRevision' => $revision, 'status' => 'published'];
    });
}

/** Takes a published record down at once. The owner states why; approval is cleared, so republishing needs fresh review. */
function academyWithdraw(PDO $db, array $user, string $kind, string $id, string $reason): array
{
    academyAssertHuman($user, ACADEMY_PUBLISH_ROLES);
    if (mb_strlen(trim($reason)) < 3) throw new InvalidArgumentException('A withdrawal needs a reason');
    return academyTx($db, function () use ($db, $user, $kind, $id, $reason): array {
        $item = academyItem($db, $kind, $id) ?? throw new InvalidArgumentException('Record not found');
        if ($item['published_revision'] === null) throw new InvalidArgumentException('Only a published record can be withdrawn');
        $actor = academyActor($user);
        $db->prepare("UPDATE academy_items SET status = 'withdrawn', published_revision = NULL, approved_hash = NULL WHERE kind = ? AND id = ?")->execute([$kind, $id]);
        academyEvent($db, $kind, $id, (int) $item['published_revision'], 'withdrawn', $actor, $reason);
        academyPublicationLog($db, $kind, $id, (int) $item['published_revision'], (string) $item['content_hash'], 'withdraw', $actor, $reason);
        return ['id' => $id, 'kind' => $kind, 'status' => 'withdrawn'];
    });
}

/** The records a human still has to look at, with what is missing for each. */
function academyReviewQueue(PDO $db, ?string $level = null, int $limit = 50): array
{
    $rows = $db->prepare("SELECT kind, id FROM academy_items WHERE status NOT IN ('approved','published')" . ($level === null ? '' : ' AND level = ?') . ' ORDER BY level, track, sort_order, id LIMIT ?');
    $n = 1;
    if ($level !== null) $rows->bindValue($n++, $level);
    $rows->bindValue($n, max(1, min(200, $limit)), PDO::PARAM_INT);
    $rows->execute();
    return array_map(static fn (array $r): array => $r + ['blockers' => academyBlockers($db, $r['kind'], $r['id'])], $rows->fetchAll(PDO::FETCH_ASSOC));
}
