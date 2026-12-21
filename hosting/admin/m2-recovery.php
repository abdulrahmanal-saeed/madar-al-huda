<?php
declare(strict_types=1);

/*
 * M2 workspace editing, autosave and recovery (M2-R03-01).
 *
 * Recovery copies are keyed by editor + content type + record + draft identity
 * (one random identity per editing page/tab). Base revision/hash and the
 * client edit generation are stored so an older/out-of-order request can
 * never replace a newer recovery copy. Existing R02 rows are migrated
 * additively into the new table and never rewritten or dropped.
 */

const M2_RECOVERY_MAX_COPIES = 50;
const M2_RECOVERY_LEGACY_DRAFT = 'legacy-r02';

function m2RecoveryValidDraftId(string $draftId): bool
{
    return preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $draftId) === 1;
}

/** Additive, idempotent migration of R02 m2_workspace_autosaves rows into the per-draft store. */
function m2RecoveriesMigrate(PDO $db): void
{
    $now = time();
    $db->prepare('INSERT OR IGNORE INTO m2_workspace_recoveries
        (editor, content_type, record_id, draft_id, client_generation, base_revision, base_hash, body, created_at, updated_at)
        SELECT editor, content_type, record_id, ?, 0, base_revision, base_hash, body, COALESCE(updated_at, ?), COALESCE(updated_at, ?)
        FROM m2_workspace_autosaves')->execute([M2_RECOVERY_LEGACY_DRAFT, $now, $now]);
}

function m2RecoveryDecode(array $row, ?array $state): array
{
    $body = json_decode((string) $row['body'], true);
    $stale = $state === null
        || (int) $row['base_revision'] !== (int) $state['libraryRevision']
        || !hash_equals((string) $row['base_hash'], (string) $state['hash']);
    return [
        'draftId' => (string) $row['draft_id'],
        'baseRevision' => (int) $row['base_revision'],
        'baseHash' => (string) $row['base_hash'],
        'clientGeneration' => (int) ($row['client_generation'] ?? 0),
        'createdAt' => (int) ($row['created_at'] ?? $row['updated_at'] ?? 0),
        'updatedAt' => (int) $row['updated_at'],
        'stale' => $stale,
        'body' => is_array($body) ? $body : [],
    ];
}

/** All active recovery copies for this editor/article, newest first. Permissions are revalidated. */
function m2WorkspaceRecoveries(PDO $db, array $user, string $id, ?array $state = null, int $limit = 20): array
{
    m2AssertAllowed($user, 'm2_workspace_autosave', 'workspace');
    m2TypeAuthorized($user, 'article', 'save');
    m2Prepare($db);
    $state ??= m2WorkspaceState($db, $id);
    $limit = max(1, min(M2_RECOVERY_MAX_COPIES, $limit));
    $q = $db->prepare('SELECT * FROM m2_workspace_recoveries WHERE editor=? AND content_type=? AND record_id=?
        ORDER BY updated_at DESC, id DESC LIMIT ' . $limit);
    $q->execute([m2Actor($user), 'article', $id]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $out[] = m2RecoveryDecode($row, $state);
    return $out;
}

function m2WorkspaceSave(PDO $db, array $user, string $id, array $input, int $expectedRevision, string $expectedHash, string $reason = '', ?string $draftId = null): array
{
    m2AssertAllowed($user, 'm2_workspace_save', 'workspace');
    m2TypeAuthorized($user, 'article', 'save');
    if ($draftId !== null && $draftId !== '' && !m2RecoveryValidDraftId($draftId)) {
        throw new InvalidArgumentException(m2L('معرّف مسودة التبويب غير صالح.', 'Invalid tab draft identifier.'));
    }
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $id, $input, $expectedRevision, $expectedHash, $reason, $draftId): array {
        m2AssertAllowed($user, 'm2_workspace_save', 'workspace');
        m2TypeAuthorized($user, 'article', 'save');
        $row = library($db);
        if ((int) $row['revision'] !== $expectedRevision) {
            throw new M2ConflictException(m2L('تعارض: تغيّرت مسودة المكتبة من محرر آخر. لم تُكتب تغييراتك؛ استعد مسودتك ثم قارن قبل الحفظ.', 'Conflict: the library draft changed in another editor. Your changes were not written; recover your draft and compare before saving.'), ['revision' => (int) $row['revision']]);
        }
        $draft = json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR);
        $current = null;
        foreach ($draft['library']['articles'] ?? [] as $article) if (($article['id'] ?? null) === $id) { $current = $article; break; }
        if ($current === null) throw new InvalidArgumentException(m2L('المقال غير موجود في المسودة.', 'Article not found in the library draft.'));
        if (!hash_equals($expectedHash, m2ArticleHash($current))) {
            throw new M2ConflictException(m2L('تعارض: عُدّل هذا المقال منذ فتحه. لم تُكتب التغييرات القديمة.', 'Conflict: this article changed since it was opened. Older changes were not written.'), ['revision' => (int) $row['revision'], 'hash' => m2ArticleHash($current)]);
        }
        $next = m2WorkspaceInput($id, $input, articleCategories($draft), $current);
        $updated = articleApply($draft, [['kind' => 'article', 'operation' => 'update', 'record' => $next]], time());
        $body = encode($updated);
        if (strlen($body) > FEED_MAX_BYTES) throw new InvalidArgumentException(m2L('تجاوزت المكتبة حد الحجم.', 'Library draft exceeds the size limit.'));
        $newRevision = $expectedRevision + 1;
        $db->prepare('UPDATE library SET draft = ?, revision = ? WHERE id = 1')->execute([$body, $newRevision]);
        $saved = null;
        foreach ($updated['library']['articles'] ?? [] as $article) if (($article['id'] ?? null) === $id) { $saved = $article; break; }
        if ($saved === null) throw new RuntimeException(m2L('تعذر قراءة المسودة بعد الحفظ.', 'Unable to read the draft after saving.'));
        $history = (int) $db->query("SELECT COALESCE(MAX(revision),0) FROM m2_workspace_revisions WHERE content_type='article' AND record_id=" . $db->quote($id))->fetchColumn() + 1;
        $db->prepare('INSERT INTO m2_workspace_revisions(content_type, record_id, revision, body, actor, at, reason) VALUES(?,?,?,?,?,?,?)')
            ->execute(['article', $id, $history, encode($saved), m2Actor($user), time(), mb_substr($reason, 0, 200)]);
        // Clear only this editing page/tab's recovery copy (or the legacy single R02 slot).
        $clearDraft = $draftId !== null && $draftId !== '' ? $draftId : M2_RECOVERY_LEGACY_DRAFT;
        $delete = $db->prepare('DELETE FROM m2_workspace_recoveries WHERE editor=? AND content_type=? AND record_id=? AND draft_id=?');
        $delete->execute([m2Actor($user), 'article', $id, $clearDraft]);
        $cleared = $delete->rowCount();
        if ($draftId === null || $draftId === '') {
            // Backward compatibility with R02 direct callers that kept one implicit autosave slot.
            $legacyDelete = $db->prepare('DELETE FROM m2_workspace_autosaves WHERE editor=? AND content_type=? AND record_id=?');
            $legacyDelete->execute([m2Actor($user), 'article', $id]);
        }
        $db->prepare('DELETE FROM m2_workspace_autosaves WHERE editor=? AND content_type=? AND record_id=? AND ?=?')
            ->execute([m2Actor($user), 'article', $id, $clearDraft, M2_RECOVERY_LEGACY_DRAFT]);
        m2Event($db, m2Actor($user), 'm2.workspace.save', 'article', $id,
            'revision=' . $newRevision . ';history=' . $history . ';recovery_cleared=' . $cleared, 'success', $newRevision);
        return ['revision' => $newRevision, 'hash' => m2ArticleHash($saved), 'record' => $saved,
            'historyRevision' => $history, 'recoveryCleared' => $cleared];
    });
}

function m2WorkspaceAutosave(PDO $db, array $user, string $id, array $input, int $baseRevision, string $baseHash, string $draftId = M2_RECOVERY_LEGACY_DRAFT, int $clientGeneration = 0): array
{
    m2AssertAllowed($user, 'm2_workspace_autosave', 'workspace');
    m2TypeAuthorized($user, 'article', 'save');
    if (!m2RecoveryValidDraftId($draftId)) throw new InvalidArgumentException(m2L('معرّف مسودة التبويب غير صالح.', 'Invalid tab draft identifier.'));
    if ($clientGeneration < 0) throw new InvalidArgumentException(m2L('رقم جيل التحرير غير صالح.', 'Invalid edit generation number.'));
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $id, $input, $baseRevision, $baseHash, $draftId, $clientGeneration): array {
        m2AssertAllowed($user, 'm2_workspace_autosave', 'workspace');
        m2TypeAuthorized($user, 'article', 'save');
        $state = m2WorkspaceState($db, $id);
        if ($state === null) throw new InvalidArgumentException(m2L('المقال غير موجود في المسودة.', 'Article not found in the library draft.'));
        if ($baseRevision < 1 || preg_match('/^[a-f0-9]{64}$/D', $baseHash) !== 1) throw new InvalidArgumentException(m2L('بيانات النسخة الأساسية غير صالحة.', 'Invalid base revision metadata.'));
        $next = m2WorkspaceInput($id, $input, $state['categories'], $state['record']);
        $nextBody = encode($next);
        $now = time();
        $editor = m2Actor($user);
        $q = $db->prepare('SELECT * FROM m2_workspace_recoveries WHERE editor=? AND content_type=? AND record_id=? AND draft_id=?');
        $q->execute([$editor, 'article', $id, $draftId]);
        $existing = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $storedBody = null;
        $serverGeneration = $clientGeneration;
        $superseded = false;
        if ($existing !== null) {
            $existingGen = (int) $existing['client_generation'];
            $existingBaseRevision = (int) $existing['base_revision'];
            $existingBaseHash = (string) $existing['base_hash'];
            $existingBody = $existing['body'];
            // Out-of-order / older request protection for the same tab/draft identity.
            if (($clientGeneration > 0 || $existingGen > 0) && $clientGeneration < $existingGen) {
                $superseded = true;
            } elseif (($clientGeneration > 0 || $existingGen > 0) && $clientGeneration === $existingGen) {
                if ($existingBaseRevision !== $baseRevision || !hash_equals($existingBaseHash, $baseHash) || $existingBody !== $nextBody) {
                    $superseded = true;
                } else {
                    $storedBody = $existingBody;
                    $serverGeneration = $existingGen;
                }
            } elseif ($baseRevision < $existingBaseRevision) {
                // An older base must never replace a copy already saved from a newer base.
                $superseded = true;
            }
            if ($superseded) {
                $decodedExisting = json_decode((string) $existingBody, true);
                $stale = $state['libraryRevision'] !== $existingBaseRevision || !hash_equals($existingBaseHash, $state['hash']);
                m2Event($db, $editor, 'm2.workspace.autosave.superseded', 'article', $id,
                    'base=' . $baseRevision . ';draft=' . substr(hash('sha256', $draftId), 0, 12) . ';gen=' . $clientGeneration,
                    'superseded', $state['libraryRevision']);
                return ['saved_at' => (int) $existing['updated_at'], 'stale' => $stale,
                    'record' => is_array($decodedExisting) ? $decodedExisting : [],
                    'body' => is_array($decodedExisting) ? $decodedExisting : [],
                    'draft_id' => $draftId, 'client_generation' => $existingGen,
                    'server_generation' => $existingGen, 'superseded' => true];
            }
        }
        if ($existing !== null && $storedBody !== null) {
            // Idempotent retry of the exact already-stored generation.
            $decodedExisting = json_decode($storedBody, true);
            $stale = $state['libraryRevision'] !== $baseRevision || !hash_equals($baseHash, $state['hash']);
            m2Event($db, $editor, 'm2.workspace.autosave', 'article', $id,
                'base=' . $baseRevision . ';draft=' . substr(hash('sha256', $draftId), 0, 12) . ';gen=' . $clientGeneration . ';retry=1;stale=' . ($stale ? '1' : '0'),
                $stale ? 'stale' : 'success', $state['libraryRevision']);
            return ['saved_at' => $now, 'stale' => $stale, 'record' => is_array($decodedExisting) ? $decodedExisting : [],
                'body' => is_array($decodedExisting) ? $decodedExisting : [],
                'draft_id' => $draftId, 'client_generation' => $clientGeneration,
                'server_generation' => $serverGeneration, 'superseded' => false];
        }
        if ($existing === null) {
            $count = $db->prepare('SELECT COUNT(*) FROM m2_workspace_recoveries WHERE editor=? AND content_type=? AND record_id=?');
            $count->execute([$editor, 'article', $id]);
            if ((int) $count->fetchColumn() >= M2_RECOVERY_MAX_COPIES) {
                throw new InvalidArgumentException(m2L('بلغ حد نسخ الاستعادة المحفوظة لهذا المقال؛ تجاهل النسخ القديمة صراحة ثم أعد المحاولة.', 'Recovery copy limit reached for this article; explicitly discard older copies and retry.'));
            }
            $db->prepare('INSERT INTO m2_workspace_recoveries(editor, content_type, record_id, draft_id, client_generation, base_revision, base_hash, body, created_at, updated_at)
                VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$editor, 'article', $id, $draftId, $clientGeneration, $baseRevision, $baseHash, $nextBody, $now, $now]);
        } else {
            $db->prepare('UPDATE m2_workspace_recoveries SET client_generation=?, base_revision=?, base_hash=?, body=?, updated_at=?
                WHERE editor=? AND content_type=? AND record_id=? AND draft_id=?')
                ->execute([$clientGeneration, $baseRevision, $baseHash, $nextBody, $now, $editor, 'article', $id, $draftId]);
        }
        // Keep the legacy R02 single-slot table in sync for legacy draft only (backward readers/tests).
        if ($draftId === M2_RECOVERY_LEGACY_DRAFT) {
            $db->prepare('INSERT INTO m2_workspace_autosaves(editor, content_type, record_id, base_revision, base_hash, body, updated_at)
                VALUES(?,?,?,?,?,?,?) ON CONFLICT(editor, content_type, record_id) DO UPDATE SET
                base_revision=excluded.base_revision, base_hash=excluded.base_hash, body=excluded.body, updated_at=excluded.updated_at')
                ->execute([$editor, 'article', $id, $baseRevision, $baseHash, $nextBody, $now]);
        }
        $stale = $state['libraryRevision'] !== $baseRevision || !hash_equals($baseHash, $state['hash']);
        m2Event($db, $editor, 'm2.workspace.autosave', 'article', $id,
            'base=' . $baseRevision . ';draft=' . substr(hash('sha256', $draftId), 0, 12) . ';gen=' . $clientGeneration . ';stale=' . ($stale ? '1' : '0'),
            $stale ? 'stale' : 'success', $state['libraryRevision']);
        return ['saved_at' => $now, 'stale' => $stale, 'record' => $next,
            'draft_id' => $draftId, 'client_generation' => $clientGeneration,
            'server_generation' => $serverGeneration, 'superseded' => false];
    });
}

function m2WorkspaceAutosaveGet(PDO $db, array $user, string $id, ?string $draftId = null): ?array
{
    m2AssertAllowed($user, 'm2_workspace_autosave', 'workspace');
    m2TypeAuthorized($user, 'article', 'save');
    m2Prepare($db);
    if ($draftId !== null && $draftId !== '') {
        if (!m2RecoveryValidDraftId($draftId)) throw new InvalidArgumentException(m2L('معرّف مسودة التبويب غير صالح.', 'Invalid tab draft identifier.'));
        $q = $db->prepare('SELECT * FROM m2_workspace_recoveries WHERE editor=? AND content_type=? AND record_id=? AND draft_id=?');
        $q->execute([m2Actor($user), 'article', $id, $draftId]);
    } else {
        $q = $db->prepare('SELECT * FROM m2_workspace_recoveries WHERE editor=? AND content_type=? AND record_id=?
            ORDER BY updated_at DESC, id DESC LIMIT 1');
        $q->execute([m2Actor($user), 'article', $id]);
    }
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $decoded = m2RecoveryDecode($row, m2WorkspaceState($db, $id));
    return ['body' => $decoded['body'], 'baseRevision' => $decoded['baseRevision'],
        'baseHash' => $decoded['baseHash'], 'updatedAt' => $decoded['updatedAt'],
        'stale' => $decoded['stale'], 'draftId' => $decoded['draftId'],
        'clientGeneration' => $decoded['clientGeneration']];
}

function m2WorkspaceRecoveryDiscard(PDO $db, array $user, string $id, string $draftId): array
{
    m2AssertAllowed($user, 'm2_workspace_recovery_discard', 'workspace');
    m2TypeAuthorized($user, 'article', 'save');
    if (!m2RecoveryValidDraftId($draftId)) throw new InvalidArgumentException(m2L('معرّف مسودة التبويب غير صالح.', 'Invalid tab draft identifier.'));
    m2Prepare($db);
    return locked($db, function () use ($db, $user, $id, $draftId): array {
        m2AssertAllowed($user, 'm2_workspace_recovery_discard', 'workspace');
        m2TypeAuthorized($user, 'article', 'save');
        $q = $db->prepare('DELETE FROM m2_workspace_recoveries WHERE editor=? AND content_type=? AND record_id=? AND draft_id=?');
        $q->execute([m2Actor($user), 'article', $id, $draftId]);
        $deleted = $q->rowCount();
        if ($deleted < 1) throw new InvalidArgumentException(m2L('نسخة الاستعادة غير موجودة أو لا تخص هذا الحساب.', 'Recovery copy does not exist or does not belong to this account.'));
        if ($draftId === M2_RECOVERY_LEGACY_DRAFT) {
            $legacy = $db->prepare('DELETE FROM m2_workspace_autosaves WHERE editor=? AND content_type=? AND record_id=?');
            $legacy->execute([m2Actor($user), 'article', $id]);
        }
        $rev = (int) $db->query('SELECT revision FROM library WHERE id=1')->fetchColumn();
        m2Event($db, m2Actor($user), 'm2.workspace.recovery.discard', 'article', $id,
            'draft=' . substr(hash('sha256', $draftId), 0, 12) . ';deleted=' . $deleted, 'success', $rev);
        return ['discarded' => true, 'deleted' => $deleted];
    });
}

/** Fields that may be written back when recovering an explicit copy (never hidden/security fields). */
function m2WorkspaceRecoveryBody(array $body, array $current): array
{
    $allowed = ['categoryId','title','description','body','references','tags','relatedIds','source','coverImage','order','featured'];
    $filtered = array_intersect_key($body, array_flip($allowed));
    return array_replace(m2ArticleBaseRecord($current), $filtered);
}
