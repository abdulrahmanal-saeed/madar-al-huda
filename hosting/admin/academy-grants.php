<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-drive-import.php';

/*
 * Scoped bulk-import grants. The owner creates one in the dashboard to let an MCP key import within limits
 * without confirming every call: which Drive folders, which levels, which kinds of document, whether it may
 * create and/or update drafts, how many lessons per commit, and until when. It can be revoked at once.
 *
 * A grant only waives the per-call owner confirmation on academy_drive_import_commit (and, when it says so, on the
 * media download, the choice of the active media version and the import of fixed exam forms as drafts). It never allows
 * approving, publishing, withdrawing or deleting, never overwrites a person's edits (force is refused), and the
 * preview, its token and every other commit check still apply. Every creation, use, refusal and revocation is
 * written to an append-only log.
 */

const ACADEMY_GRANT_MAX_DAYS = 30;
const ACADEMY_GRANT_MAX_LESSONS = 400;

/** Document kinds a grant can name, mapped to the import parts they cover. */
const ACADEMY_GRANT_KINDS = [
    // The lesson card and the recording scripts belong to the lesson record, which the article kind already writes.
    'article' => ['article_ar', 'article_en', 'review', 'script_ar', 'script_en'], 'quiz' => ['quiz'], 'flashcards' => ['flashcards'],
    'activity' => ['activity'], 'evidence' => ['evidence'],
];

function academyGrantLog(PDO $db, string $grant, string $event, string $actor, string $detail = ''): void
{
    $db->prepare('INSERT INTO academy_grant_log(grant_id, event, actor, detail, at) VALUES (?,?,?,?,?)')
        ->execute([$grant, $event, $actor, mb_substr($detail, 0, 500), time()]);
}

/**
 * @param array{label: string, keyId?: ?int, folders: list<string>, levels: list<string>, kinds: list<string>,
 *   allowCreate?: bool, allowUpdate?: bool, allowMedia?: bool, allowMediaSelect?: bool, allowExams?: bool, maxLessons?: int, days?: int} $in
 * @return string grant id
 */
function academyGrantCreate(PDO $db, array $owner, array $in): string
{
    if (($owner['role'] ?? '') !== 'owner') throw new InvalidArgumentException('Only the owner can create an import grant');
    $label = trim((string) ($in['label'] ?? ''));
    if (mb_strlen($label) < 3 || mb_strlen($label) > 120) throw new InvalidArgumentException('Give the grant a name of 3-120 characters');
    $folders = array_values(array_unique(array_map('strval', (array) ($in['folders'] ?? []))));
    if ($folders === [] || count($folders) > 20) throw new InvalidArgumentException('Name 1-20 Drive folders');
    foreach ($folders as $f) if (!academyDriveId($f)) throw new InvalidArgumentException('Invalid Drive folder id');
    $levels = array_values(array_unique(array_map('strval', (array) ($in['levels'] ?? []))));
    if ($levels === [] || array_diff($levels, array_keys(ACADEMY_LEVELS)) !== []) throw new InvalidArgumentException('Choose one or more levels');
    $kinds = array_values(array_unique(array_map('strval', (array) ($in['kinds'] ?? []))));
    if ($kinds === [] || array_diff($kinds, array_keys(ACADEMY_GRANT_KINDS)) !== []) throw new InvalidArgumentException('Choose one or more document kinds');
    $create = !empty($in['allowCreate']);
    $update = !empty($in['allowUpdate']);
    if (!$create && !$update) throw new InvalidArgumentException('Allow creating drafts, updating drafts, or both');
    $max = (int) ($in['maxLessons'] ?? 50);
    if ($max < 1 || $max > ACADEMY_GRANT_MAX_LESSONS) throw new InvalidArgumentException('Lessons per commit must be 1-' . ACADEMY_GRANT_MAX_LESSONS);
    $days = (int) ($in['days'] ?? 7);
    if ($days < 1 || $days > ACADEMY_GRANT_MAX_DAYS) throw new InvalidArgumentException('Duration must be 1-' . ACADEMY_GRANT_MAX_DAYS . ' days');
    $keyId = isset($in['keyId']) && $in['keyId'] !== null ? (int) $in['keyId'] : null;
    if ($keyId !== null && $keyId < 1) throw new InvalidArgumentException('Invalid key');
    $id = 'gr-' . bin2hex(random_bytes(6));
    $now = time();
    $db->prepare('INSERT INTO academy_import_grants(id, label, key_id, folders, levels, kinds, allow_create, allow_update, allow_media, allow_media_select, allow_exams, max_lessons, expires_at, created_by, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id, $label, $keyId, json_encode($folders), json_encode($levels), json_encode($kinds),
        $create ? 1 : 0, $update ? 1 : 0, !empty($in['allowMedia']) ? 1 : 0, !empty($in['allowMediaSelect']) ? 1 : 0, !empty($in['allowExams']) ? 1 : 0,
        $max, $now + $days * 86400, academyActor($owner), $now]);
    $extras = array_keys(array_filter(['media' => !empty($in['allowMedia']), 'media-choice' => !empty($in['allowMediaSelect']), 'exams' => !empty($in['allowExams'])]));
    academyGrantLog($db, $id, 'created', academyActor($owner), sprintf('%s; %d folder(s), levels %s, kinds %s%s, up to %d lessons, %d day(s)',
        $label, count($folders), implode('/', $levels), implode('/', $kinds), $extras === [] ? '' : ' + ' . implode('/', $extras), $max, $days));
    return $id;
}

function academyGrantRevoke(PDO $db, array $user, string $id): void
{
    if (($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException('Only the owner can revoke an import grant');
    $stmt = $db->prepare('UPDATE academy_import_grants SET revoked_at = ?, revoked_by = ? WHERE id = ? AND revoked_at IS NULL');
    $stmt->execute([time(), academyActor($user), $id]);
    if ($stmt->rowCount() === 0) throw new InvalidArgumentException('Grant not found or already revoked');
    academyGrantLog($db, $id, 'revoked', academyActor($user));
}

/** @return list<array<string, mixed>> newest first, with a computed state: active | expired | revoked */
function academyGrantList(PDO $db, int $limit = 50): array
{
    $rows = $db->query('SELECT * FROM academy_import_grants ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(200, $limit)))->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        foreach (['folders', 'levels', 'kinds'] as $f) $r[$f] = json_decode((string) $r[$f], true) ?: [];
        $r['state'] = $r['revoked_at'] !== null ? 'revoked' : ((int) $r['expires_at'] <= time() ? 'expired' : 'active');
    }
    return $rows;
}

function academyGrantLogLines(PDO $db, string $id, int $limit = 100): array
{
    $stmt = $db->prepare('SELECT event, actor, detail, at FROM academy_grant_log WHERE grant_id = ? ORDER BY id DESC LIMIT ?');
    $stmt->execute([$id, max(1, min(500, $limit))]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Decides whether the grant covers committing the finished dry-run $preview with this key. Throws with the reason
 * (and logs the refusal); on success logs the use and returns the grant row.
 */
function academyGrantAuthorise(PDO $db, string $grantId, int $keyId, array $preview): array
{
    $actor = 'mcp-key:' . $keyId;
    $refuse = static function (string $why) use ($db, $grantId, $actor): never {
        academyGrantLog($db, $grantId, 'refused', $actor, $why);
        throw new InvalidArgumentException('The grant does not cover this import: ' . $why);
    };
    $row = $db->prepare('SELECT * FROM academy_import_grants WHERE id = ?');
    $row->execute([$grantId]);
    $g = $row->fetch(PDO::FETCH_ASSOC);
    if (!is_array($g)) throw new InvalidArgumentException('Grant not found');
    if ($g['revoked_at'] !== null) $refuse('it was revoked');
    if ((int) $g['expires_at'] <= time()) $refuse('it expired');
    if ($g['key_id'] !== null && (int) $g['key_id'] !== $keyId) $refuse('it belongs to another key');
    $scope = $preview['scope'];
    if (!empty($scope['force'])) $refuse('force is never allowed under a grant');
    $lessons = academyDriveImportSelection($db, $scope);
    if ($lessons === []) $refuse('the preview selects no lessons');
    if (count($lessons) > (int) $g['max_lessons']) $refuse(count($lessons) . ' lessons exceed the limit of ' . $g['max_lessons']);
    $levels = json_decode((string) $g['levels'], true);
    foreach ($lessons as $lesson) if (!in_array(explode('-', $lesson)[0], $levels, true)) $refuse("{$lesson} is outside the allowed levels");
    $allowedParts = [];
    foreach (json_decode((string) $g['kinds'], true) as $kind) array_push($allowedParts, ...ACADEMY_GRANT_KINDS[$kind]);
    $marks = implode(',', array_fill(0, count($lessons), '?'));
    $files = $db->prepare("SELECT DISTINCT root_id, part, lesson_id FROM academy_drive_files WHERE removed = 0 AND lesson_id IN ({$marks})");
    $files->execute($lessons);
    $folders = json_decode((string) $g['folders'], true);
    foreach ($files->fetchAll(PDO::FETCH_ASSOC) as $f) {
        if (!in_array($f['root_id'], $folders, true)) $refuse("{$f['lesson_id']} comes from a folder the grant does not name");
        if (in_array($f['part'], ACADEMY_IMPORT_PARTS, true) && !in_array($f['part'], $allowedParts, true)) $refuse("{$f['lesson_id']} has a {$f['part']} document, a kind the grant does not allow");
    }
    if ((int) ($preview['counts']['created'] ?? 0) > 0 && !(int) $g['allow_create']) $refuse('it does not allow creating drafts');
    if ((int) ($preview['counts']['updated'] ?? 0) > 0 && !(int) $g['allow_update']) $refuse('it does not allow updating existing drafts');
    $db->prepare('UPDATE academy_import_grants SET uses = uses + 1 WHERE id = ?')->execute([$grantId]);
    academyGrantLog($db, $grantId, 'used', $actor, sprintf('%d lesson(s) from preview %s', count($lessons), $preview['id']));
    return $g;
}

/**
 * Whether the grant covers downloading the media files a dry run listed (items with fileId and slot). Same checks as
 * academyGrantAuthorise, plus allow_media; kinds and create/update do not apply to media.
 */
function academyGrantAuthoriseMedia(PDO $db, string $grantId, int $keyId, array $dryReport): array
{
    $actor = 'mcp-key:' . $keyId;
    $refuse = static function (string $why) use ($db, $grantId, $actor): never {
        academyGrantLog($db, $grantId, 'refused', $actor, 'media: ' . $why);
        throw new InvalidArgumentException('The grant does not cover this media import: ' . $why);
    };
    $row = $db->prepare('SELECT * FROM academy_import_grants WHERE id = ?');
    $row->execute([$grantId]);
    $g = $row->fetch(PDO::FETCH_ASSOC);
    if (!is_array($g)) throw new InvalidArgumentException('Grant not found');
    if ($g['revoked_at'] !== null) $refuse('it was revoked');
    if ((int) $g['expires_at'] <= time()) $refuse('it expired');
    if ($g['key_id'] !== null && (int) $g['key_id'] !== $keyId) $refuse('it belongs to another key');
    if (!(int) $g['allow_media']) $refuse('it does not allow media');
    $items = array_filter($dryReport['items'], static fn (array $i): bool => in_array($i['outcome'], ['attached', 'imported', 'inProgress'], true));
    if ($items === []) {
        academyGrantLog($db, $grantId, 'used', $actor, 'media: nothing to download');
        return $g;
    }
    $levels = json_decode((string) $g['levels'], true);
    $folders = json_decode((string) $g['folders'], true);
    $lessons = [];
    foreach ($items as $i) {
        $lesson = isset($i['mediaId']) ? explode('.', (string) $i['mediaId'])[0] : (string) preg_replace('/-(AR|EN)\.(mp3|mp4)$/', '', (string) $i['slot']);
        $lessons[$lesson] = true;
        if (!in_array(explode('-', $lesson)[0], $levels, true)) $refuse("{$lesson} is outside the allowed levels");
        $root = $db->prepare('SELECT root_id FROM academy_drive_files WHERE file_id = ?');
        $root->execute([$i['fileId']]);
        if (!in_array($root->fetchColumn(), $folders, true)) $refuse("{$i['file']} comes from a folder the grant does not name");
    }
    if (count($lessons) > (int) $g['max_lessons']) $refuse(count($lessons) . ' lessons exceed the limit of ' . $g['max_lessons']);
    $db->prepare('UPDATE academy_import_grants SET uses = uses + 1 WHERE id = ?')->execute([$grantId]);
    academyGrantLog($db, $grantId, 'used', $actor, sprintf('media: %d file(s), %d lesson(s)', count($items), count($lessons)));
    return $g;
}

/** Loads a grant for a key and refuses (logged) when it is revoked, expired or bound to another key. */
function academyGrantUsable(PDO $db, string $grantId, int $keyId, string $what): array
{
    $actor = 'mcp-key:' . $keyId;
    $row = $db->prepare('SELECT * FROM academy_import_grants WHERE id = ?');
    $row->execute([$grantId]);
    $g = $row->fetch(PDO::FETCH_ASSOC);
    if (!is_array($g)) throw new InvalidArgumentException('Grant not found');
    $why = $g['revoked_at'] !== null ? 'it was revoked' : ((int) $g['expires_at'] <= time() ? 'it expired'
        : ($g['key_id'] !== null && (int) $g['key_id'] !== $keyId ? 'it belongs to another key' : null));
    if ($why !== null) {
        academyGrantLog($db, $grantId, 'refused', $actor, "{$what}: {$why}");
        throw new InvalidArgumentException("The grant does not cover this {$what}: {$why}");
    }
    return $g;
}

/** Whether the grant lets this key choose the active version of one media file: allow_media_select, its level and folder. */
function academyGrantAuthoriseSelect(PDO $db, string $grantId, int $keyId, array $variant): array
{
    $actor = 'mcp-key:' . $keyId;
    $g = academyGrantUsable($db, $grantId, $keyId, 'media choice');
    $refuse = static function (string $why) use ($db, $grantId, $actor): never {
        academyGrantLog($db, $grantId, 'refused', $actor, 'media choice: ' . $why);
        throw new InvalidArgumentException('The grant does not cover this media choice: ' . $why);
    };
    if (!(int) $g['allow_media_select']) $refuse('it does not allow choosing the active media version');
    $lesson = (string) $variant['lesson_id'];
    if (!in_array(explode('-', $lesson)[0], json_decode((string) $g['levels'], true), true)) $refuse("{$lesson} is outside the allowed levels");
    $root = $db->prepare('SELECT root_id FROM academy_drive_files WHERE file_id = ?');
    $root->execute([(string) $variant['drive_file_id']]);
    if (!in_array($root->fetchColumn(), json_decode((string) $g['folders'], true), true)) $refuse("{$variant['media_id']} comes from a folder the grant does not name");
    $db->prepare('UPDATE academy_import_grants SET uses = uses + 1 WHERE id = ?')->execute([$grantId]);
    academyGrantLog($db, $grantId, 'used', $actor, 'media choice: ' . $variant['media_id']);
    return $g;
}

/**
 * Whether the grant lets this key store a fixed exam form as a draft: allow_exams, the exam's level (the academy final
 * needs all three levels) and the folders of its documents.
 */
function academyGrantAuthoriseExam(PDO $db, string $grantId, int $keyId, string $examId): array
{
    $actor = 'mcp-key:' . $keyId;
    $g = academyGrantUsable($db, $grantId, $keyId, 'exam import');
    $refuse = static function (string $why) use ($db, $grantId, $actor): never {
        academyGrantLog($db, $grantId, 'refused', $actor, 'exam: ' . $why);
        throw new InvalidArgumentException('The grant does not cover this exam import: ' . $why);
    };
    if (!(int) $g['allow_exams']) $refuse('it does not allow exams');
    $levels = json_decode((string) $g['levels'], true);
    $needed = str_starts_with($examId, 'ACADEMY-') ? array_keys(ACADEMY_LEVELS) : [explode('-', $examId)[0]];
    if (array_diff($needed, $levels) !== []) $refuse("{$examId} is outside the allowed levels");
    $folders = json_decode((string) $g['folders'], true);
    $docs = $db->prepare("SELECT DISTINCT root_id FROM academy_drive_files WHERE removed = 0 AND part LIKE 'exam\_%' ESCAPE '\' AND name LIKE ?");
    $docs->execute(['%' . $examId . '%']);
    $roots = $docs->fetchAll(PDO::FETCH_COLUMN);
    if ($roots === []) $refuse("no Drive documents of {$examId} are in the inventory");
    foreach ($roots as $r) if (!in_array($r, $folders, true)) $refuse("{$examId} comes from a folder the grant does not name");
    $db->prepare('UPDATE academy_import_grants SET uses = uses + 1 WHERE id = ?')->execute([$grantId]);
    academyGrantLog($db, $grantId, 'used', $actor, 'exam: ' . $examId);
    return $g;
}

/**
 * The grants a key can use (its own and those for any key), with what each allows and until when. Read-only: there is
 * no way to create, widen or extend a grant from here. Holds no secret.
 */
function academyGrantStatus(PDO $db, int $keyId): array
{
    $stmt = $db->prepare('SELECT * FROM academy_import_grants WHERE key_id IS NULL OR key_id = ? ORDER BY created_at DESC LIMIT 50');
    $stmt->execute([$keyId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $state = $g['revoked_at'] !== null ? 'revoked' : ((int) $g['expires_at'] <= time() ? 'expired' : 'active');
        $out[] = ['grantId' => $g['id'], 'label' => $g['label'], 'state' => $state, 'boundToThisKey' => $g['key_id'] !== null,
            'folders' => json_decode((string) $g['folders'], true), 'levels' => json_decode((string) $g['levels'], true), 'kinds' => json_decode((string) $g['kinds'], true),
            'allows' => ['createDrafts' => (bool) $g['allow_create'], 'updateDrafts' => (bool) $g['allow_update'], 'media' => (bool) $g['allow_media'],
                'chooseMediaVersion' => (bool) ($g['allow_media_select'] ?? 0), 'exams' => (bool) ($g['allow_exams'] ?? 0),
                'force' => false, 'approve' => false, 'publish' => false],
            'maxLessonsPerCommit' => (int) $g['max_lessons'], 'expiresAt' => gmdate('c', (int) $g['expires_at']), 'uses' => (int) $g['uses']];
    }
    return ['grants' => $out, 'active' => count(array_filter($out, static fn (array $g): bool => $g['state'] === 'active')),
        'note' => 'Grants are created and revoked by the owner in the dashboard only. A grant never allows approving, publishing or overwriting a person\'s edits.'];
}
