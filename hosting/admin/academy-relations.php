<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-import.php';
require_once __DIR__ . '/academy-review.php';

/*
 * Academy relationships: typed references from a lesson to something the app
 * already has (a Quran verse, a hadith, a fiqh issue, a remembrance group, an
 * article, a story episode). There is no new engine: the target keeps living
 * in its own store, and the app opens it through its own screen.
 *
 * A reference enters as "unresolved". Only a person marks it resolved after
 * checking the target in its own section; the exception is a Quran verse,
 * whose grammar (surah 1-114, ayah >= 1) is the whole check. Only resolved
 * references of a published lesson reach the feed, one level deep: a target is
 * never expanded into its own links.
 */

const ACADEMY_RELATION_STATUSES = ['unresolved', 'resolved', 'rejected'];
/** Surah => ayah count, to refuse verses that do not exist. */
const ACADEMY_QURAN_AYAT = [7, 286, 200, 176, 120, 165, 206, 75, 129, 109, 123, 111, 43, 52, 99, 128, 111, 110, 98, 135, 112, 78, 118, 64, 77, 227, 93, 88, 69, 60, 34, 30, 73, 54, 45, 83, 182, 88, 75, 85, 54, 53, 89, 59, 37, 35, 38, 29, 18, 45, 60, 49, 62, 55, 78, 96, 29, 22, 24, 13, 14, 11, 11, 18, 12, 12, 30, 52, 52, 44, 28, 28, 20, 56, 40, 31, 50, 40, 46, 42, 29, 19, 36, 25, 22, 17, 19, 26, 30, 20, 15, 21, 11, 8, 8, 19, 5, 8, 8, 11, 11, 8, 3, 9, 5, 4, 7, 3, 6, 3, 5, 4, 5, 6];

/** The reference in its stored form, or null when its grammar is wrong for the type. */
function academyRelationRef(string $type, string $ref): ?string
{
    $ref = trim($ref);
    switch ($type) {
        case 'quran_verse':
            if (!preg_match('/\A([1-9][0-9]{0,2}):([1-9][0-9]{0,2})\z/', $ref, $m)) return null;
            $surah = (int) $m[1];
            return $surah <= 114 && (int) $m[2] <= ACADEMY_QURAN_AYAT[$surah - 1] ? "{$surah}:" . (int) $m[2] : null;
        case 'hadith':
        case 'fiqh_issue':
        case 'adhkar':
        case 'article':
        case 'seerah_episode':
            return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,63}\z/', $ref) === 1 ? $ref : null;
    }
    return null;
}

/** Status a new reference starts with: verses are fully checkable, the rest need a person. */
function academyRelationInitialStatus(string $type): string
{
    return $type === 'quran_verse' ? 'resolved' : 'unresolved';
}

/**
 * Whether the target exists in its own store on this server. true/false when the server can tell (hadith and fiqh
 * issues live in this database), null when it cannot (adhkar, articles and story episodes are not checkable here, or
 * the store has not been created on this host). A published-only check is deliberately not made: the person marking a
 * link resolved judges whether the target is ready for learners.
 */
function academyRelationTargetExists(PDO $db, string $type, string $ref): ?bool
{
    $has = static fn (string $table): bool => (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $db->quote($table))->fetchColumn();
    if ($type === 'hadith') {
        if (!$has('hadith_items')) return null;
        $q = $db->prepare("SELECT 1 FROM hadith_items WHERE kind = 'hadith' AND (id = ? OR legacy_id = ?) LIMIT 1");
        $q->execute([$ref, $ref]);
        return (bool) $q->fetchColumn();
    }
    if ($type === 'fiqh_issue') {
        if (!$has('fiqh_issues')) return null;
        $q = $db->prepare('SELECT 1 FROM fiqh_issues WHERE id = ? OR number = ? OR slug = ? LIMIT 1');
        $q->execute([$ref, $ref, $ref]);
        return (bool) $q->fetchColumn();
    }
    return null;
}

function academyRelationSet(PDO $db, array $user, int $id, string $status, string $note = ''): array
{
    academyAssertHuman($user, ACADEMY_ROLES_EDIT);
    if (!in_array($status, ACADEMY_RELATION_STATUSES, true)) throw new InvalidArgumentException('حالة الرابط غير صالحة.');
    $note = trim($note);
    if (mb_strlen($note) > 300) throw new InvalidArgumentException('الملاحظة أطول من 300 حرف.');
    return academyTx($db, function () use ($db, $user, $id, $status, $note): array {
        $row = $db->prepare('SELECT * FROM academy_relationships WHERE id = ?');
        $row->execute([$id]);
        $link = $row->fetch(PDO::FETCH_ASSOC);
        if (!$link) throw new InvalidArgumentException('الرابط غير موجود.');
        if ($status === 'resolved' && academyRelationTargetExists($db, (string) $link['target_type'], (string) $link['target_ref']) === false) {
            throw new InvalidArgumentException('الهدف غير موجود في مخزنه على هذا الخادم، فلا يمكن اعتماد الرابط. صحّح المرجع أو ارفض الرابط.');
        }
        if (($link['status'] === 'resolved') !== ($status === 'resolved')) m1AttachmentAssert($db, (string) $link['from_id']);
        $db->prepare('UPDATE academy_relationships SET status = ?, note = ? WHERE id = ?')->execute([$status, $note, $id]);
        if (function_exists('audit') && function_exists('auditTable')) {
            auditTable($db);
            audit($db, academyActor($user), 'academy_relation_set', 'academy', "{$link['from_id']} {$link['target_type']} {$link['target_ref']} => {$status}");
        }
        return ['id' => $id, 'from' => $link['from_id'], 'status' => $status];
    });
}

/** What the feed says about a lesson's links: resolved ones only. */
function academyRelationsForLesson(PDO $db, string $lessonId): array
{
    $rows = $db->prepare("SELECT target_type, target_ref FROM academy_relationships WHERE from_id = ? AND status = 'resolved' ORDER BY id");
    $rows->execute([$lessonId]);
    return array_map(static fn (array $r): array => ['targetType' => $r['target_type'], 'targetRef' => $r['target_ref']], $rows->fetchAll(PDO::FETCH_ASSOC));
}

function academyRelationList(PDO $db, ?string $status, int $limit = 200): array
{
    $sql = 'SELECT id, from_id, target_type, target_ref, status, note FROM academy_relationships';
    $args = [];
    if ($status !== null) { $sql .= ' WHERE status = ?'; $args[] = $status; }
    $stmt = $db->prepare($sql . ' ORDER BY from_id, id LIMIT ' . max(1, min(500, $limit)));
    $stmt->execute($args);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
