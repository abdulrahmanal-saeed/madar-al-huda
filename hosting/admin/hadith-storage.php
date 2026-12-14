<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-model.php';
require_once __DIR__ . '/hadith-publication.php';

/*
 * Hadith encyclopedia storage (SQLite, same file as the rest of the admin).
 *
 *  - Records live as immutable revisions; the item row points at the latest
 *    one and, separately, at the revision that is published.
 *  - Saves need the exact latest revision (optimistic concurrency).
 *  - Review and publication are separate human steps. The MCP tools and
 *    bulk import only ever write drafts.
 *  - Every step is logged to hadith_events, and revisions are never removed,
 *    so a rollback is a new published revision, not a deletion.
 */

const HADITH_ROLES_EDIT = ['owner', 'reviewer', 'editor'];
const HADITH_ROLES_REVIEW = ['owner', 'reviewer'];

function hadithMigrate(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS hadith_migrations(version INTEGER PRIMARY KEY, applied_at INTEGER NOT NULL)');
    if ($db->query('SELECT 1 FROM hadith_migrations WHERE version = 1')->fetchColumn()) return;
    $db->exec('BEGIN IMMEDIATE');
    try {
        // Several PHP processes can arrive together on a new database: the one that gets the lock upgrades, the others find it done.
        if ($db->query('SELECT 1 FROM hadith_migrations WHERE version = 1')->fetchColumn()) {
            $db->exec('COMMIT');
            return;
        }
        foreach ([
            "CREATE TABLE hadith_items(
                kind TEXT NOT NULL, id TEXT NOT NULL, revision INTEGER NOT NULL, status TEXT NOT NULL,
                published_revision INTEGER, approved_hash TEXT, content_hash TEXT NOT NULL,
                legacy_id TEXT, text_key TEXT, sort_order INTEGER NOT NULL DEFAULT 0,
                updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL,
                PRIMARY KEY(kind, id))",
            "CREATE UNIQUE INDEX hadith_legacy_unique ON hadith_items(legacy_id) WHERE kind = 'hadith' AND legacy_id IS NOT NULL",
            "CREATE INDEX hadith_status ON hadith_items(kind, status)",
            "CREATE INDEX hadith_text_key ON hadith_items(text_key) WHERE text_key IS NOT NULL",
            "CREATE TABLE hadith_revisions(
                kind TEXT NOT NULL, id TEXT NOT NULL, revision INTEGER NOT NULL, body TEXT NOT NULL,
                content_hash TEXT NOT NULL, actor TEXT NOT NULL, created_at INTEGER NOT NULL,
                PRIMARY KEY(kind, id, revision))",
            "CREATE TRIGGER hadith_revisions_no_update BEFORE UPDATE ON hadith_revisions
                BEGIN SELECT RAISE(ABORT, 'hadith revisions are immutable'); END",
            "CREATE TRIGGER hadith_revisions_no_delete BEFORE DELETE ON hadith_revisions
                BEGIN SELECT RAISE(ABORT, 'hadith revisions are immutable'); END",
            "CREATE TABLE hadith_events(
                id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, item_id TEXT NOT NULL,
                revision INTEGER NOT NULL, event TEXT NOT NULL, actor TEXT NOT NULL, note TEXT NOT NULL DEFAULT '',
                at INTEGER NOT NULL)",
            "CREATE INDEX hadith_events_item ON hadith_events(kind, item_id, id)",
            "CREATE TRIGGER hadith_events_no_update BEFORE UPDATE ON hadith_events
                BEGIN SELECT RAISE(ABORT, 'hadith events are immutable'); END",
            "CREATE TRIGGER hadith_events_no_delete BEFORE DELETE ON hadith_events
                BEGIN SELECT RAISE(ABORT, 'hadith events are immutable'); END",
            "CREATE TABLE hadith_entry_index(
                book_id TEXT NOT NULL, edition TEXT NOT NULL, number TEXT NOT NULL, stable_id TEXT NOT NULL,
                PRIMARY KEY(book_id, edition, number))",
            "CREATE INDEX hadith_entry_hadith ON hadith_entry_index(stable_id)",
            "CREATE TABLE hadith_packages(
                id TEXT NOT NULL, version TEXT NOT NULL, sha256 TEXT NOT NULL, bytes INTEGER NOT NULL,
                body BLOB NOT NULL, content_hash TEXT NOT NULL, hadith_count INTEGER NOT NULL,
                built_by TEXT NOT NULL, built_at INTEGER NOT NULL,
                PRIMARY KEY(id, version))",
        ] as $statement) {
            $db->exec($statement);
        }
        $db->prepare('INSERT INTO hadith_migrations(version, applied_at) VALUES (1, ?)')->execute([time()]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

/** Rolls a transaction back while carrying a result out of it (used by previews). */
final class HadithRollback extends Exception
{
    public function __construct(public readonly array $result)
    {
        parent::__construct('rollback');
    }
}

/**
 * Runs [$work] atomically; nested calls become savepoints. PDO does not see
 * a raw BEGIN, so the nesting depth is tracked here.
 */
function hadithTx(PDO $db, callable $work): mixed
{
    static $depth = [];
    $key = spl_object_id($db);
    if (($depth[$key] ?? 0) > 0) {
        $name = 'hadith_' . bin2hex(random_bytes(4));
        $db->exec('SAVEPOINT ' . $name);
        $depth[$key]++;
        try {
            $result = $work();
            $db->exec('RELEASE ' . $name);
            return $result;
        } catch (Throwable $error) {
            $db->exec('ROLLBACK TO ' . $name);
            $db->exec('RELEASE ' . $name);
            throw $error;
        } finally {
            $depth[$key]--;
        }
    }
    $db->exec('BEGIN IMMEDIATE');
    $depth[$key] = 1;
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (HadithRollback $preview) {
        $db->exec('ROLLBACK');
        return $preview->result;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    } finally {
        $depth[$key] = 0;
    }
}

function hadithActor(array $user): string
{
    return 'user:' . (int) $user['id'];
}

/** Review steps need a signed-in person; MCP keys are not people. */
function hadithAssertHuman(array $user, array $roles): void
{
    if (!is_int($user['id'] ?? null) && !(is_string($user['id'] ?? null) && ctype_digit($user['id']))) {
        throw new InvalidArgumentException('This step needs a signed-in reviewer');
    }
    if (!in_array($user['role'] ?? '', $roles, true)) {
        throw new InvalidArgumentException('This role may not take this step');
    }
}

function hadithItem(PDO $db, string $kind, string $id): ?array
{
    $row = $db->prepare('SELECT * FROM hadith_items WHERE kind = ? AND id = ?');
    $row->execute([$kind, $id]);
    return $row->fetch(PDO::FETCH_ASSOC) ?: null;
}

function hadithRevisionBody(PDO $db, string $kind, string $id, int $revision): ?array
{
    $row = $db->prepare('SELECT body FROM hadith_revisions WHERE kind = ? AND id = ? AND revision = ?');
    $row->execute([$kind, $id, $revision]);
    $body = $row->fetchColumn();
    return $body === false ? null : json_decode((string) $body, true, 64, JSON_THROW_ON_ERROR);
}

function hadithLatestBody(PDO $db, string $kind, string $id): ?array
{
    $item = hadithItem($db, $kind, $id);
    return $item === null ? null : hadithRevisionBody($db, $kind, $id, (int) $item['revision']);
}

function hadithPublishedBody(PDO $db, string $kind, string $id): ?array
{
    $item = hadithItem($db, $kind, $id);
    return $item === null || $item['published_revision'] === null
        ? null : hadithRevisionBody($db, $kind, $id, (int) $item['published_revision']);
}

/** Source id → latest normalised source record. */
function hadithSources(PDO $db): array
{
    $sources = [];
    foreach ($db->query("SELECT id FROM hadith_items WHERE kind = 'source' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $sources[$id] = hadithLatestBody($db, 'source', (string) $id);
    }
    return $sources;
}

function hadithEvent(PDO $db, string $kind, string $id, int $revision, string $event, string $actor, string $note = ''): void
{
    $db->prepare('INSERT INTO hadith_events(kind, item_id, revision, event, actor, note, at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$kind, $id, $revision, $event, $actor, mb_substr($note, 0, 1000), time()]);
}

function hadithEvents(PDO $db, string $kind, string $id, int $limit = 100): array
{
    $rows = $db->prepare('SELECT * FROM hadith_events WHERE kind = ? AND item_id = ? ORDER BY id DESC LIMIT ?');
    $rows->bindValue(1, $kind);
    $rows->bindValue(2, $id);
    $rows->bindValue(3, $limit, PDO::PARAM_INT);
    $rows->execute();
    return $rows->fetchAll(PDO::FETCH_ASSOC);
}

/** Key used to notice the same Arabic wording saved under two ids. */
function hadithTextKey(array $body): ?string
{
    $text = hadithText($body['text'] ?? null, 'ar');
    if ($text === '') return null;
    $text = preg_replace('/[\p{M}\x{0640}]/u', '', $text) ?? $text;
    $text = preg_replace('/[أإآٱ]/u', 'ا', $text) ?? $text;
    $text = preg_replace('/[^\p{L}\p{N}]/u', '', $text) ?? $text;
    return $text === '' ? null : hash('sha256', $text);
}

/**
 * Saves a draft revision. [$expected] is 0 to create, otherwise the exact
 * latest revision. Identical content saves nothing ("unchanged").
 *
 * @param array{newSourceVersion?: bool} $options
 * @return array{id: string, kind: string, revision: int, created: bool, changed: bool}
 */
function hadithSave(PDO $db, string $kind, array $body, int $expected, string $actor, array $options = []): array
{
    if (!in_array($kind, HADITH_KINDS, true)) throw new InvalidArgumentException('Unknown kind');
    $errors = hadithValidate($kind, $body);
    if ($errors !== []) throw new InvalidArgumentException(implode('; ', array_slice($errors, 0, 8)));
    $body = hadithNormalize($kind, $body);
    $id = (string) hadithItemId($kind, $body);
    return hadithTx($db, function () use ($db, $kind, $id, $body, $expected, $actor, $options): array {
        $item = hadithItem($db, $kind, $id);
        if ($item === null && $expected !== 0) throw new InvalidArgumentException('Record "' . $id . '" does not exist; create it with revision 0');
        if ($item !== null && $expected === 0) throw new InvalidArgumentException('Record "' . $id . '" already exists; send its current revision');
        if ($item !== null && (int) $item['revision'] !== $expected) {
            throw new RuntimeException('Revision conflict for "' . $id . '": it is now at revision ' . $item['revision']);
        }
        $hash = hadithHash($body);
        if ($item !== null && $item['content_hash'] === $hash) {
            return ['id' => $id, 'kind' => $kind, 'revision' => (int) $item['revision'], 'created' => false, 'changed' => false];
        }
        if ($kind === 'relationship') hadithRelationshipAssertDraftable($db, $body);
        if ($kind === 'hadith') {
            if ($item !== null) {
                $errors = hadithProtectedChanges(hadithLatestBody($db, 'hadith', $id) ?? [], $body, hadithSources($db),
                    (bool) ($options['newSourceVersion'] ?? false));
                if ($errors !== []) throw new InvalidArgumentException(implode('; ', $errors));
            }
            hadithIndexEntries($db, $id, $body['entries']);
        }
        $revision = $item === null ? 1 : (int) $item['revision'] + 1;
        $db->prepare('INSERT INTO hadith_revisions(kind,id,revision,body,content_hash,actor,created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$kind, $id, $revision, hadithJson($body), $hash, $actor, time()]);
        $status = $kind === 'source' ? 'published' : 'draft';
        $legacy = $kind === 'hadith' ? $body['legacyId'] : null;
        $order = (int) ($body['sortOrder'] ?? 0);
        try {
            if ($item === null) {
                $db->prepare('INSERT INTO hadith_items(kind,id,revision,status,content_hash,legacy_id,text_key,sort_order,updated_at,updated_by)
                    VALUES (?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$kind, $id, $revision, $status, $hash, $legacy, $kind === 'hadith' ? hadithTextKey($body) : null,
                        $order, time(), $actor]);
            } else {
                $db->prepare('UPDATE hadith_items SET revision=?, status=?, approved_hash=NULL, content_hash=?, legacy_id=?, text_key=?,
                    sort_order=?, updated_at=?, updated_by=? WHERE kind=? AND id=?')
                    ->execute([$revision, $status, $hash, $legacy, $kind === 'hadith' ? hadithTextKey($body) : null,
                        $order, time(), $actor, $kind, $id]);
            }
        } catch (PDOException $error) {
            if (str_contains($error->getMessage(), 'legacy_id')) {
                throw new InvalidArgumentException('legacyId "' . $legacy . '" already belongs to another hadith');
            }
            throw $error;
        }
        hadithEvent($db, $kind, $id, $revision, 'draft_saved', $actor);
        // Editorial reviews about content that just changed become stale (reviews of other fields are left alone).
        if ($kind === 'hadith') hadithReviewOnHadithSaved($db, $id, $body, $revision);
        if ($kind === 'source') hadithReviewOnSourceSaved($db, $id);
        return ['id' => $id, 'kind' => $kind, 'revision' => $revision, 'created' => $item === null, 'changed' => true];
    });
}

/** Keeps (book, edition, number) unique across hadiths, so numbering is never ambiguous. */
function hadithIndexEntries(PDO $db, string $stableId, array $entries): void
{
    $db->prepare('DELETE FROM hadith_entry_index WHERE stable_id = ?')->execute([$stableId]);
    $check = $db->prepare('SELECT stable_id FROM hadith_entry_index WHERE book_id = ? AND edition = ? AND number = ?');
    $insert = $db->prepare('INSERT INTO hadith_entry_index(book_id, edition, number, stable_id) VALUES (?,?,?,?)');
    foreach ($entries as $entry) {
        $check->execute([$entry['bookId'], $entry['edition'], $entry['number']]);
        $other = $check->fetchColumn();
        if ($other !== false) {
            throw new InvalidArgumentException('Number ' . $entry['number'] . ' in book "' . $entry['bookId'] . '" already belongs to ' . $other);
        }
        $insert->execute([$entry['bookId'], $entry['edition'], $entry['number'], $stableId]);
    }
}

function hadithLookup(PDO $db): callable
{
    return static function (string $what, string $key) use ($db): mixed {
        if ($what === 'source') return hadithLatestBody($db, 'source', $key);
        if ($what === 'target') {
            [$type, $targetId] = explode('|', $key, 2);
            return hadithRelationshipResolver($db)($type, $targetId);
        }
        [$kind, $id] = explode(':', $key, 2);
        $item = hadithItem($db, $kind, $id);
        if ($what === 'exists') return $item !== null;
        return $item !== null && $item['published_revision'] !== null;
    };
}

/**
 * One review or publication step on the exact latest revision.
 * Actions: submit, approve, reject, publish, archive.
 */
function hadithTransition(PDO $db, array $user, string $kind, string $id, string $action, int $expected, string $note = ''): array
{
    if (!in_array($kind, HADITH_REVIEWED_KINDS, true)) throw new InvalidArgumentException('This kind has no review steps');
    hadithAssertHuman($user, $action === 'submit' ? HADITH_ROLES_EDIT : HADITH_ROLES_REVIEW);
    $actor = hadithActor($user);
    return hadithTx($db, function () use ($db, $kind, $id, $action, $expected, $note, $actor): array {
        $item = hadithItem($db, $kind, $id);
        if ($item === null) throw new InvalidArgumentException('Record "' . $id . '" not found');
        if ((int) $item['revision'] !== $expected) {
            throw new RuntimeException('Revision conflict for "' . $id . '": it is now at revision ' . $item['revision']);
        }
        $status = (string) $item['status'];
        $revision = (int) $item['revision'];
        $body = hadithRevisionBody($db, $kind, $id, $revision) ?? throw new RuntimeException('Revision missing');
        $set = static function (string $newStatus, array $extra = []) use ($db, $kind, $id, $actor): void {
            $columns = ['status = ?', 'updated_at = ?', 'updated_by = ?'];
            $values = [$newStatus, time(), $actor];
            foreach ($extra as $column => $value) {
                $columns[] = $column . ' = ?';
                $values[] = $value;
            }
            $db->prepare('UPDATE hadith_items SET ' . implode(', ', $columns) . ' WHERE kind = ? AND id = ?')
                ->execute([...$values, $kind, $id]);
        };
        switch ($action) {
            case 'submit':
                if (!in_array($status, ['draft', 'rejected'], true)) throw new InvalidArgumentException('Only a draft can be sent for review');
                $set('pending_review');
                break;
            case 'approve':
                if ($status !== 'pending_review') throw new InvalidArgumentException('Only a record pending review can be approved');
                $set('approved', ['approved_hash' => $item['content_hash']]);
                break;
            case 'reject':
                if (!in_array($status, ['pending_review', 'approved'], true)) throw new InvalidArgumentException('Only a record under review can be rejected');
                if (trim($note) === '') throw new InvalidArgumentException('A note explaining the rejection is required');
                $set('rejected', ['approved_hash' => null]);
                break;
            case 'publish':
                if ($status !== 'approved' || $item['approved_hash'] !== $item['content_hash']) {
                    throw new InvalidArgumentException('Only the approved revision can be published');
                }
                if ($kind === 'hadith') {
                    $issues = hadithEditorialBlockers($db, $id);
                    if (!hadithEditorialReady($db, $id, $revision, $issues)) {
                        throw new InvalidArgumentException('Record a scholarly publication readiness decision for the current material issues first');
                    }
                }
                if ($kind === 'hadith' && hadithPublicationManaged($db, $body)) {
                    $decisions = hadithPublicationDecisions($db, $item, $body, hadithPublicationSourceVersions($db));
                    foreach ($decisions as $axis => $decision) {
                        if ($decision['state'] !== 'approved') throw new InvalidArgumentException('Current editorial ' . $axis . ' approval is required');
                    }
                    $rightsErrors = hadithPublicationRightsErrors($body, hadithSources($db));
                    if ($rightsErrors !== []) throw new InvalidArgumentException(implode(' · ', $rightsErrors));
                    hadithEvent($db, $kind, $id, $revision, 'editorial_release', $actor);
                }
                if ($kind === 'hadith') {
                    foreach (array_unique(array_column($body['entries'], 'bookId')) as $bookId) {
                        $check = hadithCompletenessCheck($db, $bookId, $id, $revision, $body, $issues, hadithCompletenessPolicy($db, $bookId));
                        if ($check['blocking'] !== []) {
                            throw new InvalidArgumentException('Editorial completeness for ' . $bookId . ': ' . implode(', ', array_keys($check['blocking'])));
                        }
                    }
                }
                $errors = hadithPublishErrors($kind, $body, hadithLookup($db));
                if ($errors !== []) throw new InvalidArgumentException('Cannot publish: ' . implode('; ', array_slice($errors, 0, 8)));
                $set('published', ['published_revision' => $revision]);
                break;
            case 'publish_direct':
                if ($item['published_revision'] !== null && (int) $item['published_revision'] === $revision) {
                    throw new InvalidArgumentException('The current revision is already published');
                }
                $errors = hadithDirectPublicationErrors($db, $kind, $body);
                if ($errors !== []) throw new InvalidArgumentException(implode(' · ', $errors));
                $set('published', ['published_revision' => $revision, 'approved_hash' => null]);
                if ($kind === 'hadith') hadithEvent($db, $kind, $id, $revision, 'direct_release', $actor);
                break;
            case 'archive':
                if ($item['published_revision'] === null) throw new InvalidArgumentException('Only a published record can be withdrawn');
                $set('archived', ['published_revision' => null, 'approved_hash' => null]);
                break;
            default:
                throw new InvalidArgumentException('Unknown step');
        }
        hadithEvent($db, $kind, $id, $revision, $action === 'submit' ? 'submitted' : ($action === 'approve' ? 'approved'
            : ($action === 'reject' ? 'rejected' : (in_array($action, ['publish', 'publish_direct'], true) ? 'published' : 'archived'))), $actor, $note);
        return ['id' => $id, 'kind' => $kind, 'revision' => $revision, 'status' => hadithItem($db, $kind, $id)['status']];
    });
}

/**
 * Publishes an earlier revision again as a new revision. Only a revision
 * that was published before can be restored, so rollback never skips review.
 */
function hadithRollback(PDO $db, array $user, string $kind, string $id, int $toRevision, int $expected, string $note = '', bool $direct = false): array
{
    hadithAssertHuman($user, HADITH_ROLES_REVIEW);
    $actor = hadithActor($user);
    return hadithTx($db, function () use ($db, $user, $kind, $id, $toRevision, $expected, $note, $actor, $direct): array {
        $was = $db->prepare("SELECT 1 FROM hadith_events WHERE kind=? AND item_id=? AND revision=? AND event='published'");
        $was->execute([$kind, $id, $toRevision]);
        if (!$was->fetchColumn()) throw new InvalidArgumentException('Only a revision that was published can be restored');
        $body = hadithRevisionBody($db, $kind, $id, $toRevision) ?? throw new InvalidArgumentException('Revision not found');
        $saved = hadithSave($db, $kind, $body, $expected, $actor, ['newSourceVersion' => true]);
        $revision = $saved['revision'];
        if (!$saved['changed']) {
            // The latest revision already has this content: just publish it.
            $item = hadithItem($db, $kind, $id);
            if ($item['status'] === 'published') throw new InvalidArgumentException('That revision is already published');
        }
        $text = 'restored revision ' . $toRevision . ($note !== '' ? ': ' . $note : '');
        $revision = (int) hadithItem($db, $kind, $id)['revision'];
        if ($direct) return hadithTransition($db, $user, $kind, $id, 'publish_direct', $revision, $text);
        foreach (['submit', 'approve', 'publish'] as $step) {
            $current = hadithItem($db, $kind, $id);
            if ($step === 'submit' && !in_array($current['status'], ['draft', 'rejected'], true)) continue;
            if ($step === 'approve' && $current['status'] !== 'pending_review') continue;
            if ($step === 'publish' && $current['status'] !== 'approved') continue;
            hadithTransition($db, $user, $kind, $id, $step, $revision, $text);
        }
        return ['id' => $id, 'kind' => $kind, 'revision' => $revision, 'status' => hadithItem($db, $kind, $id)['status']];
    });
}

/** Revision numbers with their authors and events, newest first, for the History view. */
function hadithRevisions(PDO $db, string $kind, string $id): array
{
    $rows = $db->prepare('SELECT revision, content_hash, actor, created_at FROM hadith_revisions WHERE kind=? AND id=? ORDER BY revision DESC');
    $rows->execute([$kind, $id]);
    $published = $db->prepare("SELECT DISTINCT revision FROM hadith_events WHERE kind=? AND item_id=? AND event='published'");
    $published->execute([$kind, $id]);
    $wasPublished = array_map('intval', $published->fetchAll(PDO::FETCH_COLUMN));
    return array_map(static fn (array $r): array => $r + ['wasPublished' => in_array((int) $r['revision'], $wasPublished, true)],
        $rows->fetchAll(PDO::FETCH_ASSOC));
}

/** Whether a hadith body passes the filters that look inside a record. */
function hadithMatchesAdvanced(array $body, array $f): bool
{
    $has = static fn (mixed $v): bool => is_array($v) ? trim(implode('', array_filter($v, 'is_scalar'))) !== '' : trim((string) $v) !== '';
    if (isset($f['narrator'])) {
        if (!str_contains(hadithEditorialTermKey(hadithEditorialNarratorText($body)), hadithEditorialTermKey($f['narrator']))) return false;
    }
    if (isset($f['source']) && !in_array($f['source'], array_values($body['sources'] ?? []), true)) {
        $items = array_merge($body['benefits'] ?? [], $body['words'] ?? [], $body['gradings'] ?? []);
        if (!in_array($f['source'], [...array_column($items, 'sourceId'), ...hadithEditorialSources($body)], true)) return false;
    }
    if (isset($f['topic']) && !in_array($f['topic'], $body['topics'] ?? [], true)) return false;
    if (isset($f['chapter']) && !in_array($f['chapter'], array_column($body['entries'] ?? [], 'chapterId'), true)) return false;
    if (isset($f['text'])) {
        $hay = mb_strtolower(hadithText($body['text'] ?? [], 'ar') . ' ' . hadithText($body['text'] ?? [], 'en') . ' ' . hadithText($body['title'] ?? [], 'ar') . ' ' . hadithText($body['title'] ?? [], 'en'));
        if (!str_contains($hay, mb_strtolower($f['text']))) return false;
    }
    if (isset($f['missing'])) {
        $missing = match ($f['missing']) {
            'translation' => !$has($body['text']['en'] ?? ''), 'explanation' => !$has($body['explanation'] ?? []), 'takhrij' => !$has($body['takhrij'] ?? []),
            'grading' => ($body['gradings'] ?? []) === [], 'narrator' => !$has($body['narrator']['ar'] ?? '') && !$has($body['narrator']['en'] ?? ''),
            'benefits' => ($body['benefits'] ?? []) === [], 'words' => ($body['words'] ?? []) === [], 'reference' => ($body['references'] ?? []) === [],
            default => false,
        };
        if (!$missing) return false;
    }
    return true;
}

/**
 * Items of one kind in their order. Filters: status, bookId, query (id prefix), and, for hadiths, what is inside
 * a record: narrator, source, topic, chapter, text, missing (see hadithMatchesAdvanced).
 *
 * @return array{rows: array<int, array>, total: int}
 */
function hadithList(PDO $db, string $kind, array $filters = [], int $limit = 50, int $offset = 0): array
{
    $where = ['i.kind = :kind'];
    $params = [':kind' => $kind];
    $books = $kind === 'hadith' ? ($filters['bookIds'] ?? []) : [];
    if ($books !== []) {
        $bookParams = [];
        foreach ($books as $index => $bookId) {
            $name = ':selectedBook' . $index;
            $params[$name] = $bookId;
            $bookParams[] = $name;
        }
        $where[] = 'i.id IN (SELECT stable_id FROM hadith_entry_index WHERE book_id IN (' . implode(',', $bookParams) . '))';
    }
    if (($filters['lifecycle'] ?? null) === 'draft') {
        $where[] = "i.status NOT IN ('archived', 'published')";
    } elseif (isset($filters['status']) && in_array($filters['status'], HADITH_STATUSES, true)) {
        $where[] = 'i.status = :status';
        $params[':status'] = $filters['status'];
    }
    if (isset($filters['bookId']) && hadithId($filters['bookId']) && $kind === 'hadith') {
        $where[] = 'i.id IN (SELECT stable_id FROM hadith_entry_index WHERE book_id = :book)';
        $params[':book'] = $filters['bookId'];
    }
    if (isset($filters['query']) && is_string($filters['query']) && $filters['query'] !== '') {
        $where[] = "i.id LIKE :query ESCAPE '\\'";
        $params[':query'] = addcslashes(mb_substr($filters['query'], 0, 64), '%_\\') . '%';
    }
    $advanced = array_filter(array_intersect_key($filters, array_flip(['narrator', 'source', 'topic', 'chapter', 'text', 'missing'])),
        static fn (mixed $v): bool => is_string($v) && $v !== '');
    if ($advanced !== [] && $kind === 'hadith') {
        // Filters on what is inside a record (narrator, source, topic, chapter, wording, missing fields) read the
        // latest revision of every record that passed the cheap filters above.
        $all = $db->prepare('SELECT i.*, r.body AS body FROM hadith_items i JOIN hadith_revisions r ON r.kind = i.kind AND r.id = i.id AND r.revision = i.revision
            WHERE ' . implode(' AND ', $where) . ' ORDER BY i.sort_order, i.id');
        $all->execute($params);
        $hits = [];
        while ($row = $all->fetch(PDO::FETCH_ASSOC)) {
            $body = json_decode((string) $row['body'], true) ?: [];
            unset($row['body']);
            if (hadithMatchesAdvanced($body, $advanced)) $hits[] = $row;
        }
        return ['rows' => array_slice($hits, max(0, $offset), $limit === 0 ? null : max(1, min(200, $limit))), 'total' => count($hits)];
    }
    $count = $db->prepare('SELECT COUNT(*) FROM hadith_items i WHERE ' . implode(' AND ', $where));
    $count->execute($params);
    $rows = $db->prepare('SELECT i.* FROM hadith_items i WHERE ' . implode(' AND ', $where)
        . ' ORDER BY i.sort_order, i.id' . ($limit === 0 ? '' : ' LIMIT :limit OFFSET :offset'));
    foreach ($params as $key => $value) $rows->bindValue($key, $value);
    if ($limit !== 0) {
        $rows->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $rows->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
    }
    $rows->execute();
    return ['rows' => $rows->fetchAll(PDO::FETCH_ASSOC), 'total' => (int) $count->fetchColumn()];
}

/** Counts for the dashboard and the coverage tool. Counted from stored data only. */
function hadithCoverage(PDO $db): array
{
    $count = static fn (string $sql, array $args = []): int => (function () use ($db, $sql, $args): int {
        $q = $db->prepare($sql);
        $q->execute($args);
        return (int) $q->fetchColumn();
    })();
    $byStatus = [];
    foreach (HADITH_STATUSES as $status) {
        $byStatus[$status] = $count("SELECT COUNT(*) FROM hadith_items WHERE kind='hadith' AND status=?", [$status]);
    }
    $books = [];
    $translationGaps = 0;
    $explanationGaps = 0;
    $perBook = [];
    foreach ($db->query("SELECT id FROM hadith_items WHERE kind='hadith'")->fetchAll(PDO::FETCH_COLUMN) as $stableId) {
        $item = hadithItem($db, 'hadith', (string) $stableId);
        $body = hadithRevisionBody($db, 'hadith', (string) $stableId, (int) $item['revision']);
        if ($body === null) continue;
        $hasEn = hadithText($body['text'], 'en') !== '';
        $hasExplanation = hadithText($body['explanation'], 'ar') !== '' || hadithText($body['explanation'], 'en') !== '';
        $hasGrading = $body['gradings'] !== [];
        $translationGaps += $hasEn ? 0 : 1;
        $explanationGaps += $hasExplanation ? 0 : 1;
        foreach ($body['entries'] as $entry) {
            $b = &$perBook[$entry['bookId']];
            $b ??= ['hadiths' => 0, 'published' => 0, 'withTranslation' => 0, 'withExplanation' => 0, 'withGrading' => 0];
            $b['hadiths']++;
            $b['published'] += $item['published_revision'] !== null ? 1 : 0;
            $b['withTranslation'] += $hasEn ? 1 : 0;
            $b['withExplanation'] += $hasExplanation ? 1 : 0;
            $b['withGrading'] += $hasGrading ? 1 : 0;
            unset($b);
        }
    }
    foreach ($db->query("SELECT id, status, published_revision FROM hadith_items WHERE kind='book' ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $book = hadithLatestBody($db, 'book', $row['id']);
        $stats = $perBook[$row['id']] ?? ['hadiths' => 0, 'published' => 0, 'withTranslation' => 0, 'withExplanation' => 0, 'withGrading' => 0];
        $expected = $book['expectedCount'] ?? null;
        $books[] = ['id' => $row['id'], 'title' => $book['title'], 'status' => $row['status'],
            'isPublished' => $row['published_revision'] !== null, 'expectedCount' => $expected,
            'complete' => $expected !== null && $stats['hadiths'] === $expected && $stats['published'] === $expected] + $stats;
    }
    $packages = $db->query('SELECT id, MAX(built_at) AS built_at, COUNT(*) AS versions FROM hadith_packages GROUP BY id ORDER BY id')
        ->fetchAll(PDO::FETCH_ASSOC);
    return [
        'hadiths' => array_sum($byStatus), 'hadithsByStatus' => $byStatus, 'published' => $byStatus['published'],
        'drafts' => $byStatus['draft'], 'needReview' => $byStatus['pending_review'],
        'books' => $count("SELECT COUNT(*) FROM hadith_items WHERE kind='book'"),
        'chapters' => $count("SELECT COUNT(*) FROM hadith_items WHERE kind='chapter'"),
        'topics' => $count("SELECT COUNT(*) FROM hadith_items WHERE kind='topic'"),
        'sources' => $count("SELECT COUNT(*) FROM hadith_items WHERE kind='source'"),
        'missingTranslation' => $translationGaps, 'missingExplanation' => $explanationGaps,
        'perBook' => $books, 'packages' => $packages,
        'lastUpdate' => (int) $db->query('SELECT COALESCE(MAX(updated_at), 0) FROM hadith_items')->fetchColumn(),
    ];
}

require_once __DIR__ . '/hadith-review.php';

/**
 * The stable ids behind a printed book number, with what a reader needs to
 * confirm the match. It reads the book entry index and never guesses: a
 * lettered entry (2577a) or a combined one ("1991, 1992") counts for its
 * number, and several candidates are all returned.
 */
function hadithResolveNumber(PDO $db, mixed $bookId, mixed $number, mixed $excerpt = null): array
{
    if (!is_string($bookId) || !hadithId($bookId)) throw new InvalidArgumentException('Invalid bookId');
    if (!is_string($number) || preg_match('/^\d{1,6}[a-z]?$/D', $number) !== 1) throw new InvalidArgumentException('Invalid number');
    if ($excerpt !== null && (!is_string($excerpt) || mb_strlen($excerpt) > 100)) throw new InvalidArgumentException('Invalid excerpt');
    $rows = $db->prepare('SELECT edition, number, stable_id FROM hadith_entry_index WHERE book_id = ? AND number LIKE ? ORDER BY stable_id');
    $rows->execute([$bookId, '%' . $number . '%']);
    $wanted = '/^' . $number . (ctype_digit($number) ? '[a-z]?' : '') . '$/D';
    $needle = $excerpt === null ? '' : hadithMatchFold($excerpt);
    $candidates = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (preg_grep($wanted, array_map('trim', explode(',', (string) $row['number']))) === []) continue;
        $id = (string) $row['stable_id'];
        $item = hadithItem($db, 'hadith', $id);
        if ($item === null) continue;
        $body = hadithLatestBody($db, 'hadith', $id) ?? [];
        $haystack = hadithMatchFold(($body['text']['ar'] ?? '') . ' ' . ($body['text']['en'] ?? ''));
        $candidates[] = ['stableId' => $id, 'entryNumber' => (string) $row['number'], 'edition' => (string) $row['edition'],
            'status' => $item['status'], 'revision' => (int) $item['revision'], 'narrator' => $body['narrator'] ?? null,
            'gradings' => array_map(static fn (array $g): array => $g['grade'] ?? [], $body['gradings'] ?? []),
            'textSource' => $body['sources']['text'] ?? null,
            'excerptMatches' => $needle === '' ? null : str_contains($haystack, $needle)];
        if (count($candidates) === 20) break;
    }
    return ['bookId' => $bookId, 'number' => $number, 'numbering' => 'book entry numbers', 'candidates' => $candidates];
}

/** Matching only: harakat, tatweel, alef forms, punctuation and case are ignored; stored text is never changed. */
function hadithMatchFold(string $text): string
{
    $text = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{0640}\x{200C}-\x{200F}]/u', '', $text) ?? $text;
    $text = str_replace(['أ', 'إ', 'آ', 'ٱ'], 'ا', $text);
    $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
    return trim(mb_strtolower($text));
}
