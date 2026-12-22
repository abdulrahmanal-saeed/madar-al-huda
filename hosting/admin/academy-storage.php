<?php
declare(strict_types=1);
require_once __DIR__ . '/academy-model.php';

/*
 * Academy storage (SQLite, same file as the rest of the admin).
 * Same shape as the hadith and fiqh stores: immutable revisions and events,
 * optimistic concurrency, drafts only from imports and MCP. Review and
 * publication are separate human steps (academy-review). Nothing here
 * publishes or approves.
 */

const ACADEMY_ROLES_EDIT = ['owner', 'reviewer', 'editor'];

const ACADEMY_SCHEMA_VERSION = 16;

/** Version => statements. Versions only ever add. */
const ACADEMY_MIGRATIONS = [
    1 => [
            "CREATE TABLE academy_items(
                kind TEXT NOT NULL, id TEXT NOT NULL, level TEXT, track TEXT, parent_id TEXT,
                revision INTEGER NOT NULL, status TEXT NOT NULL,
                published_revision INTEGER, approved_hash TEXT, content_hash TEXT NOT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL, updated_by TEXT NOT NULL,
                PRIMARY KEY(kind, id))",
            "CREATE INDEX academy_items_tree ON academy_items(kind, level, track, sort_order)",
            "CREATE INDEX academy_items_parent ON academy_items(parent_id)",
            "CREATE INDEX academy_items_status ON academy_items(kind, status)",
            "CREATE TABLE academy_revisions(
                kind TEXT NOT NULL, id TEXT NOT NULL, revision INTEGER NOT NULL, body TEXT NOT NULL,
                content_hash TEXT NOT NULL, actor TEXT NOT NULL, created_at INTEGER NOT NULL,
                PRIMARY KEY(kind, id, revision))",
            "CREATE TRIGGER academy_revisions_no_update BEFORE UPDATE ON academy_revisions
                BEGIN SELECT RAISE(ABORT, 'academy revisions are immutable'); END",
            "CREATE TRIGGER academy_revisions_no_delete BEFORE DELETE ON academy_revisions
                BEGIN SELECT RAISE(ABORT, 'academy revisions are immutable'); END",
            "CREATE TABLE academy_events(
                id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, item_id TEXT NOT NULL,
                revision INTEGER NOT NULL, event TEXT NOT NULL, actor TEXT NOT NULL, note TEXT NOT NULL DEFAULT '',
                at INTEGER NOT NULL)",
            "CREATE INDEX academy_events_item ON academy_events(kind, item_id, id)",
            "CREATE TRIGGER academy_events_no_update BEFORE UPDATE ON academy_events
                BEGIN SELECT RAISE(ABORT, 'academy events are immutable'); END",
            "CREATE TRIGGER academy_events_no_delete BEFORE DELETE ON academy_events
                BEGIN SELECT RAISE(ABORT, 'academy events are immutable'); END",
            // One row per review role and exact revision hash; the gate reads these.
            "CREATE TABLE academy_reviews(
                id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, item_id TEXT NOT NULL,
                revision INTEGER NOT NULL, content_hash TEXT NOT NULL, role TEXT NOT NULL,
                reviewer TEXT NOT NULL, verdict TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL)",
            "CREATE INDEX academy_reviews_item ON academy_reviews(kind, item_id, revision)",
            "CREATE TRIGGER academy_reviews_no_update BEFORE UPDATE ON academy_reviews
                BEGIN SELECT RAISE(ABORT, 'academy reviews are immutable'); END",
            "CREATE TRIGGER academy_reviews_no_delete BEFORE DELETE ON academy_reviews
                BEGIN SELECT RAISE(ABORT, 'academy reviews are immutable'); END",
            "CREATE TABLE academy_media(
                id TEXT PRIMARY KEY, lesson_id TEXT NOT NULL, language TEXT NOT NULL, type TEXT NOT NULL,
                file TEXT, sha256 TEXT, bytes INTEGER, duration_seconds INTEGER, status TEXT NOT NULL DEFAULT 'missing',
                updated_at INTEGER NOT NULL)",
            "CREATE INDEX academy_media_lesson ON academy_media(lesson_id)",
            "CREATE TABLE academy_relationships(
                id INTEGER PRIMARY KEY AUTOINCREMENT, from_id TEXT NOT NULL, target_type TEXT NOT NULL,
                target_ref TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'unresolved', note TEXT NOT NULL DEFAULT '',
                UNIQUE(from_id, target_type, target_ref))",
            "CREATE TABLE academy_import_batches(
                id TEXT PRIMARY KEY, package_hash TEXT NOT NULL, source TEXT NOT NULL, actor TEXT NOT NULL,
                created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, unchanged INTEGER NOT NULL DEFAULT 0,
                quarantined INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL)",
            "CREATE TABLE academy_import_items(
                id INTEGER PRIMARY KEY AUTOINCREMENT, batch_id TEXT NOT NULL, kind TEXT NOT NULL, item_id TEXT NOT NULL,
                outcome TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '')",
            "CREATE INDEX academy_import_items_batch ON academy_import_items(batch_id)",
            "CREATE TABLE academy_settings(key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at INTEGER NOT NULL)",
        ],
    2 => [
        // Reviews name the responsible person; publication steps are logged on their own.
        'ALTER TABLE academy_reviews ADD COLUMN reviewer_name TEXT NOT NULL DEFAULT \'\'',
        'ALTER TABLE academy_reviews ADD COLUMN qualification TEXT NOT NULL DEFAULT \'\'',
        "CREATE TABLE academy_publications(
            id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, item_id TEXT NOT NULL, revision INTEGER NOT NULL,
            content_hash TEXT NOT NULL, action TEXT NOT NULL, actor TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL)",
        "CREATE INDEX academy_publications_item ON academy_publications(kind, item_id, id)",
        "CREATE TRIGGER academy_publications_no_update BEFORE UPDATE ON academy_publications
            BEGIN SELECT RAISE(ABORT, 'academy publications are immutable'); END",
        "CREATE TRIGGER academy_publications_no_delete BEFORE DELETE ON academy_publications
            BEGIN SELECT RAISE(ABORT, 'academy publications are immutable'); END",
    ],
    3 => [
        // Media manager: chunked upload sessions and the queue of files that matched no slot.
        "CREATE TABLE academy_media_uploads(
            id TEXT PRIMARY KEY, slot_id TEXT NOT NULL, bytes INTEGER NOT NULL, sha256 TEXT NOT NULL,
            received INTEGER NOT NULL DEFAULT 0, actor TEXT NOT NULL, created_at INTEGER NOT NULL)",
        "CREATE TABLE academy_media_unmatched(
            id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, sha256 TEXT NOT NULL, bytes INTEGER NOT NULL,
            reason TEXT NOT NULL, at INTEGER NOT NULL)",
        "CREATE INDEX academy_media_unmatched_hash ON academy_media_unmatched(sha256)",
    ],
    4 => [
        // Drive integration: inventory of source files, resumable jobs, per-job log. Read-only mirror; nothing is published.
        "CREATE TABLE academy_drive_files(
            file_id TEXT PRIMARY KEY, root_id TEXT NOT NULL, parent_id TEXT NOT NULL DEFAULT '', name TEXT NOT NULL,
            path TEXT NOT NULL, mime TEXT NOT NULL, modified_time TEXT NOT NULL DEFAULT '', version TEXT NOT NULL DEFAULT '',
            md5 TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0, lesson_id TEXT, part TEXT NOT NULL DEFAULT 'other',
            state TEXT NOT NULL DEFAULT 'new', imported_modified TEXT, imported_sha256 TEXT,
            first_seen INTEGER NOT NULL, last_seen INTEGER NOT NULL, seen_job TEXT NOT NULL DEFAULT '', removed INTEGER NOT NULL DEFAULT 0)",
        "CREATE INDEX academy_drive_files_lesson ON academy_drive_files(lesson_id, part)",
        "CREATE INDEX academy_drive_files_state ON academy_drive_files(state, removed)",
        "CREATE TABLE academy_import_jobs(
            id TEXT PRIMARY KEY, kind TEXT NOT NULL, scope TEXT NOT NULL, status TEXT NOT NULL, cursor TEXT NOT NULL DEFAULT '{}',
            counts TEXT NOT NULL DEFAULT '{}', actor TEXT NOT NULL, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
            finished_at INTEGER, error TEXT NOT NULL DEFAULT '')",
        "CREATE TABLE academy_import_job_items(
            id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT NOT NULL, file_id TEXT NOT NULL, state TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0, error TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '',
            updated_at INTEGER NOT NULL, UNIQUE(job_id, file_id))",
        "CREATE TABLE academy_import_log(
            id INTEGER PRIMARY KEY AUTOINCREMENT, job_id TEXT NOT NULL, level TEXT NOT NULL, message TEXT NOT NULL,
            file_id TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL)",
        "CREATE INDEX academy_import_log_job ON academy_import_log(job_id, id)",
    ],
    5 => [
        // Scoped bulk-import grants (owner-created, revocable) and their append-only use log.
        "CREATE TABLE academy_import_grants(
            id TEXT PRIMARY KEY, label TEXT NOT NULL, key_id INTEGER, folders TEXT NOT NULL, levels TEXT NOT NULL, kinds TEXT NOT NULL,
            allow_create INTEGER NOT NULL DEFAULT 1, allow_update INTEGER NOT NULL DEFAULT 0, allow_media INTEGER NOT NULL DEFAULT 0,
            max_lessons INTEGER NOT NULL, expires_at INTEGER NOT NULL, revoked_at INTEGER, revoked_by TEXT,
            created_by TEXT NOT NULL, created_at INTEGER NOT NULL, uses INTEGER NOT NULL DEFAULT 0)",
        "CREATE TABLE academy_grant_log(
            id INTEGER PRIMARY KEY AUTOINCREMENT, grant_id TEXT NOT NULL, event TEXT NOT NULL, actor TEXT NOT NULL,
            detail TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL)",
        "CREATE TRIGGER academy_grant_log_no_update BEFORE UPDATE ON academy_grant_log BEGIN SELECT RAISE(ABORT, 'grant log is append-only'); END",
        "CREATE TRIGGER academy_grant_log_no_delete BEFORE DELETE ON academy_grant_log BEGIN SELECT RAISE(ABORT, 'grant log is append-only'); END",
    ],
    6 => [
        // Per-visitor request counts for the public exam endpoints. The visitor is stored only as a salted hash and rows expire.
        "CREATE TABLE academy_rate_limits(bucket TEXT PRIMARY KEY, window_start INTEGER NOT NULL, hits INTEGER NOT NULL)",
    ],
    7 => [
        // Path-aware classification (why a file got its part) and parsed media names (language, kind, variant, version).
        "ALTER TABLE academy_drive_files ADD COLUMN reason TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE academy_drive_files ADD COLUMN media_lang TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE academy_drive_files ADD COLUMN media_type TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE academy_drive_files ADD COLUMN media_variant TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE academy_drive_files ADD COLUMN media_version INTEGER NOT NULL DEFAULT 0",
        "ALTER TABLE academy_drive_files ADD COLUMN extract_error TEXT NOT NULL DEFAULT ''",
        // Every media file of a lesson, kept side by side. One per (lesson, lang, type) may be active; none is chosen
        // automatically unless it is the only candidate. The original Drive name is kept as it was.
        "CREATE TABLE academy_media_variants(
            media_id TEXT PRIMARY KEY, lesson_id TEXT NOT NULL, lang TEXT NOT NULL, type TEXT NOT NULL, variant TEXT NOT NULL,
            version INTEGER NOT NULL, ext TEXT NOT NULL, original_name TEXT NOT NULL, drive_file_id TEXT NOT NULL DEFAULT '',
            path TEXT NOT NULL DEFAULT '', drive_modified TEXT NOT NULL DEFAULT '', sha256 TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '', bytes INTEGER NOT NULL DEFAULT 0,
            duration_seconds INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'discovered', is_active INTEGER NOT NULL DEFAULT 0,
            selected_by TEXT NOT NULL DEFAULT '', selected_at INTEGER, error TEXT NOT NULL DEFAULT '',
            created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)",
        "CREATE INDEX academy_media_variants_slot ON academy_media_variants(lesson_id, lang, type)",
        "CREATE UNIQUE INDEX academy_media_variants_active ON academy_media_variants(lesson_id, lang, type) WHERE is_active = 1",
        "CREATE TABLE academy_media_variant_log(
            id INTEGER PRIMARY KEY AUTOINCREMENT, media_id TEXT NOT NULL, event TEXT NOT NULL, actor TEXT NOT NULL,
            detail TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL)",
        "CREATE TRIGGER academy_media_variant_log_no_update BEFORE UPDATE ON academy_media_variant_log BEGIN SELECT RAISE(ABORT, 'media log is append-only'); END",
        "CREATE TRIGGER academy_media_variant_log_no_delete BEFORE DELETE ON academy_media_variant_log BEGIN SELECT RAISE(ABORT, 'media log is append-only'); END",
    ],
    8 => [
        // Fixed exam forms read from Drive (track exams, level finals, the academy final). Questions without keys and
        // the keys are stored apart; keys never leave the server. Every revision is kept (append-only).
        "CREATE TABLE academy_exam_forms(
            exam_id TEXT NOT NULL, revision INTEGER NOT NULL, content_sha256 TEXT NOT NULL, question_count INTEGER NOT NULL,
            pass_mark INTEGER NOT NULL, pass_total INTEGER NOT NULL, questions TEXT NOT NULL, keys TEXT NOT NULL, sources TEXT NOT NULL,
            actor TEXT NOT NULL, created_at INTEGER NOT NULL, PRIMARY KEY (exam_id, revision))",
        "CREATE TRIGGER academy_exam_forms_no_update BEFORE UPDATE ON academy_exam_forms BEGIN SELECT RAISE(ABORT, 'exam forms are append-only'); END",
        "CREATE TRIGGER academy_exam_forms_no_delete BEFORE DELETE ON academy_exam_forms BEGIN SELECT RAISE(ABORT, 'exam forms are append-only'); END",
    ],
    9 => [
        // Grants may also allow choosing the active media version and importing fixed exam forms (as drafts). Off by default.
        "ALTER TABLE academy_import_grants ADD COLUMN allow_media_select INTEGER NOT NULL DEFAULT 0",
        "ALTER TABLE academy_import_grants ADD COLUMN allow_exams INTEGER NOT NULL DEFAULT 0",
    ],
    10 => [
        // Three content states only: draft, published, archived. Each legacy state is copied here before it is mapped,
        // so no review history is lost (academy_reviews and academy_events are untouched).
        "CREATE TABLE academy_legacy_statuses(kind TEXT NOT NULL, item_id TEXT NOT NULL, legacy_status TEXT NOT NULL,
            approved_hash TEXT, revision INTEGER NOT NULL, published_revision INTEGER, migrated_at INTEGER NOT NULL, PRIMARY KEY (kind, item_id))",
        "INSERT INTO academy_legacy_statuses(kind, item_id, legacy_status, approved_hash, revision, published_revision, migrated_at)
            SELECT kind, id, status, approved_hash, revision, published_revision, CAST(strftime('%s','now') AS INTEGER) FROM academy_items
            WHERE status NOT IN ('draft', 'published', 'archived')",
        "UPDATE academy_items SET status = 'archived', approved_hash = NULL WHERE status = 'withdrawn'",
        "UPDATE academy_items SET status = 'draft', approved_hash = NULL WHERE status IN ('source_verified', 'scholarly_reviewed', 'language_reviewed', 'approved')",
        // Exam attempts graded online: the attempt is pinned to the exam and form revision it began with, and a second
        // submission of the same attempt returns the stored result instead of grading it again. No learner identity is kept.
        "CREATE TABLE academy_exam_attempts(attempt_id TEXT PRIMARY KEY, exam_id TEXT NOT NULL, exam_revision INTEGER NOT NULL,
            form_revision INTEGER, answers_sha256 TEXT NOT NULL, result TEXT NOT NULL, submitted_at INTEGER NOT NULL)",
        "CREATE INDEX academy_exam_attempts_time ON academy_exam_attempts(submitted_at)",
        "CREATE TRIGGER academy_exam_attempts_no_update BEFORE UPDATE ON academy_exam_attempts BEGIN SELECT RAISE(ABORT, 'graded attempts are immutable'); END",
    ],
    11 => [
        // One step of a job runs at a time: a step takes a short lease on its job; a second caller is told the job is
        // busy instead of reading the same lesson twice. A lease left by a crashed request expires by itself.
        "ALTER TABLE academy_import_jobs ADD COLUMN lease_until INTEGER NOT NULL DEFAULT 0",
        "ALTER TABLE academy_import_jobs ADD COLUMN lease_owner TEXT NOT NULL DEFAULT ''",
    ],
    12 => [
        // Storage cleaning: one row per scan/clean run and one row per file it touched, so every removed byte can be
        // traced and put back. The rows are append-only except for the restore stamp and the run's own counters.
        "CREATE TABLE academy_media_gc_runs(id INTEGER PRIMARY KEY AUTOINCREMENT, actor TEXT NOT NULL, mode TEXT NOT NULL,
            status TEXT NOT NULL, actions INTEGER NOT NULL DEFAULT 0, bytes_saved INTEGER NOT NULL DEFAULT 0,
            detail TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL, finished_at INTEGER)",
        "CREATE TABLE academy_media_gc_items(id INTEGER PRIMARY KEY AUTOINCREMENT, run_id INTEGER NOT NULL, action TEXT NOT NULL,
            path TEXT NOT NULL, slot_id TEXT NOT NULL DEFAULT '', quarantine TEXT NOT NULL DEFAULT '', sha256 TEXT NOT NULL DEFAULT '',
            bytes INTEGER NOT NULL DEFAULT 0, detail TEXT NOT NULL DEFAULT '', restored_at INTEGER)",
        "CREATE INDEX academy_media_gc_items_run ON academy_media_gc_items(run_id, restored_at)",
        // A job that stopped without finishing can be closed by the owner instead of looking active forever. History stays.
        "ALTER TABLE academy_import_jobs ADD COLUMN closed_at INTEGER",
    ],
    13 => [
        // The published Academy projection, encoded once per content version: the manifest and every part read it
        // instead of re-serializing the whole academy per request. It is derived data and safe to drop at any time;
        // a new content version replaces every row in one transaction.
        "CREATE TABLE academy_feed_cache(id TEXT PRIMARY KEY, ordinal INTEGER NOT NULL, path TEXT NOT NULL, kind TEXT NOT NULL,
            level TEXT NOT NULL DEFAULT '', track TEXT NOT NULL DEFAULT '', bytes INTEGER NOT NULL, hash TEXT NOT NULL,
            parts TEXT NOT NULL, body TEXT NOT NULL, version TEXT NOT NULL, built_at INTEGER NOT NULL)",
        "CREATE INDEX academy_feed_cache_order ON academy_feed_cache(ordinal)",
        "CREATE INDEX academy_feed_cache_version ON academy_feed_cache(version)",
    ],
    14 => [
        // M4-01 (REQ-044): versioned curriculum with optional units. Additive: nothing here is read by the legacy feeds.
        // One open draft and one published version at a time; unit keys are stable and never reused for another subject.
        "CREATE TABLE academy_curriculum_versions(
            version INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL CHECK(status IN ('draft','published','archived')),
            units TEXT NOT NULL, units_hash TEXT NOT NULL, base_hash TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
            note TEXT NOT NULL DEFAULT '', created_by TEXT NOT NULL, created_at INTEGER NOT NULL,
            updated_by TEXT NOT NULL, updated_at INTEGER NOT NULL,
            published_at INTEGER, published_by TEXT, withdrawn_at INTEGER, withdrawn_by TEXT)",
        "CREATE UNIQUE INDEX academy_curriculum_one_draft ON academy_curriculum_versions(status) WHERE status = 'draft'",
        "CREATE UNIQUE INDEX academy_curriculum_one_published ON academy_curriculum_versions(status) WHERE status = 'published'",
        "CREATE TABLE academy_curriculum_events(
            id INTEGER PRIMARY KEY AUTOINCREMENT, version INTEGER NOT NULL, event TEXT NOT NULL, actor TEXT NOT NULL,
            detail TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL)",
        "CREATE INDEX academy_curriculum_events_version ON academy_curriculum_events(version, id)",
        "CREATE TRIGGER academy_curriculum_events_no_update BEFORE UPDATE ON academy_curriculum_events
            BEGIN SELECT RAISE(ABORT, 'academy curriculum events are immutable'); END",
        "CREATE TRIGGER academy_curriculum_events_no_delete BEFORE DELETE ON academy_curriculum_events
            BEGIN SELECT RAISE(ABORT, 'academy curriculum events are immutable'); END",
        "CREATE TABLE academy_unit_keys(
            unit_key TEXT PRIMARY KEY, level TEXT NOT NULL, track TEXT NOT NULL, first_version INTEGER NOT NULL, created_at INTEGER NOT NULL)",
    ],
    15 => [
        // M4-02 (REQ-046/048/049): what an assessment was bound to when it was published, versioned certificate templates and one
        // audit trail for both. Additive: no feed reads these tables.
        "CREATE TABLE academy_assessment_pins(
            kind TEXT NOT NULL, item_id TEXT NOT NULL, revision INTEGER NOT NULL, pins TEXT NOT NULL, pins_hash TEXT NOT NULL,
            actor TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(kind, item_id, revision))",
        "CREATE TRIGGER academy_assessment_pins_no_update BEFORE UPDATE ON academy_assessment_pins
            BEGIN SELECT RAISE(ABORT, 'academy assessment pins are immutable'); END",
        "CREATE TRIGGER academy_assessment_pins_no_delete BEFORE DELETE ON academy_assessment_pins
            BEGIN SELECT RAISE(ABORT, 'academy assessment pins are immutable'); END",
        "CREATE TABLE academy_certificate_templates(
            version INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL CHECK(status IN ('draft','published','archived')),
            body TEXT NOT NULL, body_hash TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
            created_by TEXT NOT NULL, created_at INTEGER NOT NULL, updated_by TEXT NOT NULL, updated_at INTEGER NOT NULL,
            published_at INTEGER, published_by TEXT, withdrawn_at INTEGER, withdrawn_by TEXT)",
        "CREATE UNIQUE INDEX academy_certificate_one_draft ON academy_certificate_templates(status) WHERE status = 'draft'",
        "CREATE UNIQUE INDEX academy_certificate_one_published ON academy_certificate_templates(status) WHERE status = 'published'",
        "CREATE TABLE academy_m4_events(
            id INTEGER PRIMARY KEY AUTOINCREMENT, domain TEXT NOT NULL, subject TEXT NOT NULL, event TEXT NOT NULL, actor TEXT NOT NULL,
            detail TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL)",
        "CREATE INDEX academy_m4_events_subject ON academy_m4_events(domain, subject, id)",
        "CREATE TRIGGER academy_m4_events_no_update BEFORE UPDATE ON academy_m4_events
            BEGIN SELECT RAISE(ABORT, 'academy m4 events are immutable'); END",
        "CREATE TRIGGER academy_m4_events_no_delete BEFORE DELETE ON academy_m4_events
            BEGIN SELECT RAISE(ABORT, 'academy m4 events are immutable'); END",
    ],
    16 => [
        // M4-10 (REQ-044/046): levels, subjects, units, lessons, questions and exams made in the dashboard. Additive: the legacy
        // feeds read none of these tables, and no id in them fits a legacy pattern. Revisions, contents and attempts are immutable.
        "CREATE TABLE academy_catalog_items(
            id TEXT PRIMARY KEY, kind TEXT NOT NULL, parent TEXT NOT NULL DEFAULT '', position INTEGER NOT NULL DEFAULT 0,
            state TEXT NOT NULL CHECK(state IN ('draft','ready','archived')), revision INTEGER NOT NULL, body TEXT NOT NULL, hash TEXT NOT NULL,
            created_by TEXT NOT NULL, created_at INTEGER NOT NULL, updated_by TEXT NOT NULL, updated_at INTEGER NOT NULL)",
        "CREATE INDEX academy_catalog_items_parent ON academy_catalog_items(parent, kind, position)",
        "CREATE TABLE academy_catalog_revisions(
            id TEXT NOT NULL, revision INTEGER NOT NULL, body TEXT NOT NULL, hash TEXT NOT NULL, actor TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(id, revision))",
        "CREATE TABLE academy_catalog_blobs(hash TEXT PRIMARY KEY, body TEXT NOT NULL)",
        "CREATE TABLE academy_catalog_versions(
            version INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT NOT NULL CHECK(status IN ('published','archived')),
            outline TEXT NOT NULL, outline_hash TEXT NOT NULL, pins TEXT NOT NULL, source INTEGER,
            published_at INTEGER NOT NULL, published_by TEXT NOT NULL, withdrawn_at INTEGER, withdrawn_by TEXT)",
        "CREATE UNIQUE INDEX academy_catalog_one_published ON academy_catalog_versions(status) WHERE status = 'published'",
        "CREATE TABLE academy_catalog_attempts(
            attempt_id TEXT PRIMARY KEY, exam_id TEXT NOT NULL, version INTEGER NOT NULL, answers_sha256 TEXT NOT NULL, result TEXT NOT NULL, submitted_at INTEGER NOT NULL)",
        "CREATE TABLE academy_catalog_media(
            id TEXT PRIMARY KEY, lesson_id TEXT NOT NULL, language TEXT NOT NULL, type TEXT NOT NULL, file TEXT, sha256 TEXT, bytes INTEGER,
            duration_seconds INTEGER, actor TEXT NOT NULL, created_at INTEGER NOT NULL, detached_at INTEGER)",
        "CREATE INDEX academy_catalog_media_lesson ON academy_catalog_media(lesson_id)",
        "CREATE TRIGGER academy_catalog_media_fixed BEFORE UPDATE OF id, lesson_id, file, sha256, bytes ON academy_catalog_media WHEN OLD.file IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'a stored lesson file is never replaced'); END",
        "CREATE TRIGGER academy_catalog_media_kept BEFORE DELETE ON academy_catalog_media WHEN OLD.file IS NOT NULL BEGIN SELECT RAISE(ABORT, 'a stored lesson file is never dropped'); END",
        "CREATE TRIGGER academy_catalog_revisions_no_update BEFORE UPDATE ON academy_catalog_revisions BEGIN SELECT RAISE(ABORT, 'academy catalog revisions are immutable'); END",
        "CREATE TRIGGER academy_catalog_revisions_no_delete BEFORE DELETE ON academy_catalog_revisions BEGIN SELECT RAISE(ABORT, 'academy catalog revisions are immutable'); END",
        "CREATE TRIGGER academy_catalog_blobs_no_update BEFORE UPDATE ON academy_catalog_blobs BEGIN SELECT RAISE(ABORT, 'academy catalog contents are immutable'); END",
        "CREATE TRIGGER academy_catalog_blobs_no_delete BEFORE DELETE ON academy_catalog_blobs BEGIN SELECT RAISE(ABORT, 'academy catalog contents are immutable'); END",
        "CREATE TRIGGER academy_catalog_versions_no_change BEFORE UPDATE OF outline, outline_hash, pins, source ON academy_catalog_versions
            BEGIN SELECT RAISE(ABORT, 'academy catalog versions are immutable'); END",
        "CREATE TRIGGER academy_catalog_versions_no_delete BEFORE DELETE ON academy_catalog_versions BEGIN SELECT RAISE(ABORT, 'academy catalog versions are immutable'); END",
        "CREATE TRIGGER academy_catalog_attempts_no_update BEFORE UPDATE ON academy_catalog_attempts BEGIN SELECT RAISE(ABORT, 'academy catalog attempts are immutable'); END",
        "CREATE TRIGGER academy_catalog_attempts_no_delete BEFORE DELETE ON academy_catalog_attempts BEGIN SELECT RAISE(ABORT, 'academy catalog attempts are immutable'); END",
    ],
];

function academyMigrate(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS academy_migrations(version INTEGER PRIMARY KEY, applied_at INTEGER NOT NULL)');
    $applied = static fn (int $v): bool => (bool) $db->query('SELECT 1 FROM academy_migrations WHERE version = ' . $v)->fetchColumn();
    foreach (ACADEMY_MIGRATIONS as $version => $statements) {
        if ($applied($version)) continue;
        $db->exec('BEGIN IMMEDIATE');
        try {
            // Several PHP processes can arrive together: the one that gets the lock upgrades, the others find it done.
            if ($applied($version)) {
                $db->exec('COMMIT');
                continue;
            }
            foreach ($statements as $statement) {
                $db->exec($statement);
            }
            $db->prepare('INSERT INTO academy_migrations(version, applied_at) VALUES (?, ?)')->execute([$version, time()]);
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
}

/** Rolls a transaction back while carrying a result out of it (used by previews). */
final class AcademyRollback extends Exception
{
    public function __construct(public readonly array $result)
    {
        parent::__construct('rollback');
    }
}

/** Atomic work; nested calls become savepoints. */
function academyTx(PDO $db, callable $work): mixed
{
    static $depth = [];
    $key = spl_object_id($db);
    if (($depth[$key] ?? 0) > 0) {
        $name = 'academy_' . bin2hex(random_bytes(4));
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
    } catch (AcademyRollback $preview) {
        $db->exec('ROLLBACK');
        return $preview->result;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    } finally {
        $depth[$key] = 0;
    }
}

function academyActor(array $user): string
{
    return 'user:' . (int) ($user['id'] ?? 0);
}

function academyItem(PDO $db, string $kind, string $id): ?array
{
    $row = $db->prepare('SELECT * FROM academy_items WHERE kind = ? AND id = ?');
    $row->execute([$kind, academyCanonicalId($kind, $id)]);
    return $row->fetch(PDO::FETCH_ASSOC) ?: null;
}

function academyRevisionBody(PDO $db, string $kind, string $id, int $revision): ?array
{
    $row = $db->prepare('SELECT body FROM academy_revisions WHERE kind = ? AND id = ? AND revision = ?');
    $row->execute([$kind, $id, $revision]);
    $body = $row->fetchColumn();
    return $body === false ? null : json_decode((string) $body, true, 64, JSON_THROW_ON_ERROR);
}

function academyLatestBody(PDO $db, string $kind, string $id): ?array
{
    $item = academyItem($db, $kind, $id);
    return $item === null ? null : academyRevisionBody($db, $kind, $id, (int) $item['revision']);
}

function academyEvent(PDO $db, string $kind, string $id, int $revision, string $event, string $actor, string $note = ''): void
{
    $db->prepare('INSERT INTO academy_events(kind, item_id, revision, event, actor, note, at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$kind, $id, $revision, $event, $actor, mb_substr($note, 0, 1000), time()]);
}

/**
 * Saves a draft revision. [$expected] is 0 to create, otherwise the exact
 * latest revision. Identical content saves nothing ("unchanged"). A changed
 * revision always returns the item to draft: earlier approval belonged to the
 * earlier hash.
 *
 * @return array{id: string, kind: string, revision: int, created: bool, changed: bool}
 */
function academySave(PDO $db, string $kind, array $body, int $expected, string $actor): array
{
    $errors = academyValidate($kind, $body);
    if ($errors !== []) throw new InvalidArgumentException(implode('; ', array_slice($errors, 0, 8)));
    // One record per production id: a legacy spelling is stored under the canonical one.
    $body['id'] = $id = academyCanonicalId($kind, (string) $body['id']);
    foreach (array_slice(academyIdAliases($kind, $id), 1) as $legacy) {
        $raw = $db->prepare('SELECT 1 FROM academy_items WHERE kind = ? AND id = ?');
        $raw->execute([$kind, $legacy]);
        if ($raw->fetchColumn()) {
            throw new InvalidArgumentException("Record \"{$id}\" already exists under the legacy id \"{$legacy}\"; rename it before importing");
        }
    }
    [$level, $track, $number] = academyParts($id);
    $parent = match ($kind) {
        'quiz', 'question', 'activity', 'flashcard' => preg_replace('/-(QUIZ|[QARF]\d{2}(?:-T)?)$/', '', $id),
        default => null,
    };
    $hash = academyHash($body);
    return academyTx($db, function () use ($db, $kind, $id, $body, $expected, $actor, $level, $track, $number, $parent, $hash): array {
        $item = academyItem($db, $kind, $id);
        if ($item === null && $expected !== 0) throw new InvalidArgumentException('Record "' . $id . '" does not exist; create it with revision 0');
        if ($item !== null && $expected === 0) throw new InvalidArgumentException('Record "' . $id . '" already exists; send its current revision');
        if ($item !== null && (int) $item['revision'] !== $expected) {
            throw new RuntimeException('Revision conflict for "' . $id . '": it is now at revision ' . $item['revision']);
        }
        if ($item !== null && $item['content_hash'] === $hash) {
            return ['id' => $id, 'kind' => $kind, 'revision' => (int) $item['revision'], 'created' => false, 'changed' => false];
        }
        $revision = $item === null ? 1 : (int) $item['revision'] + 1;
        $db->prepare('INSERT INTO academy_revisions(kind, id, revision, body, content_hash, actor, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$kind, $id, $revision, academyCanonical($body), $hash, $actor, time()]);
        if ($item === null) {
            $db->prepare('INSERT INTO academy_items(kind, id, level, track, parent_id, revision, status, content_hash, sort_order, updated_at, updated_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$kind, $id, $level, $track, $parent, $revision, 'draft', $hash, (int) ($body['sortOrder'] ?? $number ?? 0), time(), $actor]);
        } else {
            // A new revision is a draft until the owner publishes it (the published revision keeps serving meanwhile);
            // an archived record stays archived: only the owner brings it back.
            $db->prepare('UPDATE academy_items SET revision = ?, status = ?, approved_hash = NULL, content_hash = ?, sort_order = ?, updated_at = ?, updated_by = ? WHERE kind = ? AND id = ?')
                ->execute([$revision, $item['status'] === 'archived' ? 'archived' : 'draft', $hash, (int) ($body['sortOrder'] ?? $number ?? $item['sort_order']), time(), $actor, $kind, $id]);
        }
        academyEvent($db, $kind, $id, $revision, $item === null ? 'created' : 'revised', $actor);
        return ['id' => $id, 'kind' => $kind, 'revision' => $revision, 'created' => $item === null, 'changed' => true];
    });
}

function academyCounts(PDO $db): array
{
    $counts = [];
    foreach ($db->query('SELECT kind, status, COUNT(*) AS n FROM academy_items GROUP BY kind, status') as $row) {
        $counts[$row['kind']][$row['status']] = (int) $row['n'];
    }
    return $counts;
}
