<?php
declare(strict_types=1);

/*
 * Unified lesson store (decision D-23).
 *
 * One store for finished, composed lessons, whatever journey or section uses
 * them. Relationships and source records are inputs to a lesson; the lesson
 * is the finished text. The store keeps:
 *   - a stable lesson id that never changes (lesson:<journey>:<session>),
 *     with the original journey and session ids;
 *   - append-only versions: the full Arabic and English markup, titles,
 *     objectives, reading time, sources, related content, and the private
 *     composition record, with a change reason and a content hash;
 *   - append-only review decisions per version hash and per stage;
 *   - append-only publication events: publish, withdraw and rollback.
 *
 * Nothing is ever updated in place or deleted. "Current published" is the
 * newest publication event; a newer draft version never changes it. Publishing
 * needs the human gates and the owner's confirmation on the exact version
 * hash. AI review is recorded for the record but never counts as a human
 * gate. No MCP tool calls the write functions in this file.
 *
 * Reader progress is kept per journey session (and per lesson id), never per
 * version, so a new version never resets anyone's place.
 */

require_once __DIR__ . '/journeys-imports.php';

const LESSON_SCHEMA = 'madar.lesson/1';
const LESSON_ID_PATTERN = '/^lesson:([a-z0-9][a-z0-9-]{0,63}):([A-Za-z0-9][A-Za-z0-9._-]{0,63})$/D';
const LESSON_LANGUAGES = ['ar', 'en'];
const LESSON_MAX_MARKUP = 100000;
/** Review stages, in the owner's order (production readiness brief, section 2). */
const LESSON_STAGES = [
    'automated_validation' => ['kinds' => ['tool'], 'gate' => true],
    'ai_editorial_review' => ['kinds' => ['ai'], 'gate' => false],
    'translation_review' => ['kinds' => ['ai', 'human'], 'gate' => 'human'],
    'human_scholarly_review' => ['kinds' => ['human'], 'gate' => 'human'],
    'human_language_review' => ['kinds' => ['human'], 'gate' => 'human'],
    'owner_approval' => ['kinds' => ['human'], 'gate' => 'human'],
];
const LESSON_DECISIONS = ['passed', 'approved', 'changes_requested', 'rejected', 'note'];

function lessonMigrate(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec('CREATE TABLE IF NOT EXISTS lesson_items (
        lesson_id TEXT PRIMARY KEY,
        journey_id TEXT NOT NULL,
        session_id TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        created_by TEXT NOT NULL,
        UNIQUE (journey_id, session_id)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS lesson_versions (
        lesson_id TEXT NOT NULL,
        version INTEGER NOT NULL,
        body TEXT NOT NULL,
        content_hash TEXT NOT NULL,
        change_reason TEXT NOT NULL,
        source_digest TEXT,
        created_at INTEGER NOT NULL,
        created_by TEXT NOT NULL,
        PRIMARY KEY (lesson_id, version)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS lesson_reviews (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lesson_id TEXT NOT NULL,
        version INTEGER NOT NULL,
        content_hash TEXT NOT NULL,
        stage TEXT NOT NULL,
        reviewer_kind TEXT NOT NULL,
        reviewer TEXT NOT NULL,
        decision TEXT NOT NULL,
        notes TEXT,
        at INTEGER NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS lesson_reviews_version ON lesson_reviews(lesson_id, version)');
    $db->exec('CREATE TABLE IF NOT EXISTS lesson_publications (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lesson_id TEXT NOT NULL,
        action TEXT NOT NULL,
        version INTEGER,
        content_hash TEXT,
        reason TEXT NOT NULL,
        actor TEXT NOT NULL,
        at INTEGER NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS lesson_publications_lesson ON lesson_publications(lesson_id, id)');
    // Append-only: refuse in-place edits and deletes at the database level too.
    foreach (['lesson_versions', 'lesson_reviews', 'lesson_publications'] as $table) {
        foreach (['UPDATE', 'DELETE'] as $op) {
            $db->exec("CREATE TRIGGER IF NOT EXISTS {$table}_no_" . strtolower($op) . " BEFORE $op ON $table
                BEGIN SELECT RAISE(ABORT, '$table is append-only'); END");
        }
    }
    $done[$db] = true;
}

function lessonIsId(mixed $value): bool
{
    return is_string($value) && preg_match(LESSON_ID_PATTERN, $value) === 1;
}

/** The stable id for a journey session's lesson. Never derived from a title or a version. */
function lessonIdFor(string $journeyId, string $sessionId): string
{
    return 'lesson:' . $journeyId . ':' . $sessionId;
}

/** Practice and summary sections, read from the markup headings the app knows. */
function lessonSections(string $markup, string $language): array
{
    $index = $language === 'ar' ? 0 : 1;
    $want = ['practice' => JRN_LESSON_PRACTICE[$index], 'summary' => JRN_LESSON_SUMMARY[$index]];
    $out = ['practice' => null, 'summary' => null];
    $current = null;
    $buffer = [];
    $flush = static function () use (&$current, &$buffer, &$out): void {
        if ($current !== null) $out[$current] = trim(implode("\n", $buffer)) ?: null;
        $buffer = [];
    };
    foreach (preg_split('/\R/u', $markup) as $line) {
        if (str_starts_with($line, '## ')) {
            $flush();
            $heading = trim(substr($line, 3));
            $current = array_search($heading, $want, true) ?: null;
            continue;
        }
        if (preg_match('/^\[\^\d{1,3}\]: /u', $line)) { $flush(); $current = null; continue; }
        if ($current !== null) $buffer[] = $line;
    }
    $flush();
    return $out;
}

function lessonFootnotes(string $markup): array
{
    $notes = [];
    foreach (preg_split('/\R/u', $markup) as $line) {
        if (preg_match('/^\[\^(\d{1,3})\]: (.+)$/u', $line, $m)) $notes[] = ['n' => (int) $m[1], 'text' => trim($m[2])];
    }
    return $notes;
}

/**
 * Check and normalise one lesson version. The input is untrusted package
 * data: every field is checked and nothing in it is followed. Returns the
 * body to store, or problems.
 *
 * @return array{body: ?array, problems: list<string>}
 */
function lessonNormalize(array $raw): array
{
    $problems = [];
    if (($raw['schema'] ?? null) !== LESSON_SCHEMA) $problems[] = 'schema must be ' . LESSON_SCHEMA;
    $id = $raw['lessonId'] ?? null;
    if (!lessonIsId($id)) {
        $problems[] = 'lessonId';
        return ['body' => null, 'problems' => $problems];
    }
    preg_match(LESSON_ID_PATTERN, $id, $m);
    if (($raw['journeyId'] ?? null) !== $m[1] || ($raw['sessionId'] ?? null) !== $m[2]) {
        $problems[] = 'journeyId and sessionId must match the lesson id';
    }
    foreach (['status', 'visibility'] as $field) {
        // A package never publishes: publication is an owner decision in the store.
        if (isset($raw[$field]) && !in_array($raw[$field], ['draft', 'private', 'in_review'], true)) $problems[] = "$field must stay draft or private";
    }
    $content = [];
    foreach (LESSON_LANGUAGES as $language) {
        $c = $raw['content'][$language] ?? null;
        if (!is_array($c) || !is_string($c['markup'] ?? null) || trim($c['markup']) === '') {
            $problems[] = "content.$language.markup is missing";
            continue;
        }
        $markup = str_replace("\r\n", "\n", $c['markup']);
        if (mb_strlen($markup) > LESSON_MAX_MARKUP) $problems[] = "content.$language.markup is too long";
        foreach (jrnLessonProblems($markup) as $problem) $problems[] = "content.$language: $problem";
        if (isset($c['markupSha256']) && $c['markupSha256'] !== hash('sha256', $c['markup'])) {
            $problems[] = "content.$language.markupSha256 does not match the markup";
        }
        $title = is_string($c['title'] ?? null) ? trim($c['title']) : '';
        if ($title === '') $problems[] = "content.$language.title";
        if (preg_match('/^@title (.+)$/mu', $markup, $t) && trim($t[1]) !== $title) $problems[] = "content.$language.title differs from the markup title";
        $minutes = $c['readingMinutes'] ?? null;
        if (!is_int($minutes) || $minutes < 1 || $minutes > 180) $problems[] = "content.$language.readingMinutes";
        $sections = lessonSections($markup, $language);
        $content[$language] = [
            'title' => $title,
            'subtitle' => is_string($c['subtitle'] ?? null) ? trim($c['subtitle']) : null,
            'markup' => $markup,
            'readingMinutes' => is_int($minutes) ? $minutes : null,
            'wordCount' => is_int($c['wordCount'] ?? null) ? $c['wordCount'] : null,
            'practice' => $sections['practice'],
            'summary' => $sections['summary'],
            'footnotes' => lessonFootnotes($markup),
        ];
    }
    $objectives = ['ar' => [], 'en' => []];
    $rawObjective = $raw['objectives'] ?? ($raw['composition']['objective'] ?? null);
    foreach (LESSON_LANGUAGES as $language) {
        $value = $rawObjective[$language] ?? null;
        if (is_string($value) && trim($value) !== '') $objectives[$language] = [trim($value)];
        elseif (is_array($value)) $objectives[$language] = array_values(array_filter($value, static fn ($v): bool => is_string($v) && trim($v) !== ''));
    }
    $related = [];
    foreach ((array) ($raw['related'] ?? []) as $item) {
        if (!is_array($item) || !is_string($item['id'] ?? null) || preg_match('/^[a-z_]+:[^\s]{1,200}$/D', $item['id']) !== 1) {
            $problems[] = 'related item id';
            continue;
        }
        $related[] = ['id' => $item['id'], 'title' => ['ar' => (string) ($item['title']['ar'] ?? ''), 'en' => (string) ($item['title']['en'] ?? '')]];
    }
    $sources = [];
    foreach ((array) ($raw['sources'] ?? []) as $source) {
        if (!is_array($source) || !is_string($source['id'] ?? null) || !is_string($source['kind'] ?? null)) {
            $problems[] = 'sources entry needs id and kind';
            continue;
        }
        $sources[] = $source;
    }
    if ($sources === []) $problems[] = 'sources are missing';
    $composition = $raw['composition'] ?? null;
    if (!is_array($composition) || ($composition['lessonId'] ?? null) !== $id) $problems[] = 'composition record is missing or belongs to another lesson';
    if ($problems !== []) return ['body' => null, 'problems' => array_values(array_unique($problems))];
    $body = [
        'schema' => LESSON_SCHEMA,
        'lessonId' => $id,
        'journeyId' => $m[1],
        'sessionId' => $m[2],
        'content' => $content,
        'objectives' => $objectives,
        'sources' => $sources,
        'related' => $related,
        // Private: how the lesson was composed. Never in a public read.
        'composition' => $composition,
    ];
    return ['body' => $body, 'problems' => []];
}

/** The hash a review or a publication is bound to: the whole normalised body. */
function lessonHash(array $body): string
{
    return hash('sha256', catalogJson($body));
}

function lessonLatestVersion(PDO $db, string $lessonId): ?array
{
    lessonMigrate($db);
    $query = $db->prepare('SELECT * FROM lesson_versions WHERE lesson_id = ? ORDER BY version DESC LIMIT 1');
    $query->execute([$lessonId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : lessonVersionRow($row);
}

function lessonVersion(PDO $db, string $lessonId, int $version): ?array
{
    lessonMigrate($db);
    $query = $db->prepare('SELECT * FROM lesson_versions WHERE lesson_id = ? AND version = ?');
    $query->execute([$lessonId, $version]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : lessonVersionRow($row);
}

function lessonVersionRow(array $row): array
{
    return ['lessonId' => $row['lesson_id'], 'version' => (int) $row['version'], 'body' => json_decode($row['body'], true),
        'contentHash' => $row['content_hash'], 'changeReason' => $row['change_reason'], 'sourceDigest' => $row['source_digest'],
        'createdAt' => (int) $row['created_at'], 'createdBy' => $row['created_by']];
}

/** Version history without the texts: number, hash, reason, who and when. */
function lessonVersions(PDO $db, string $lessonId): array
{
    lessonMigrate($db);
    $query = $db->prepare('SELECT lesson_id, version, content_hash, change_reason, source_digest, created_at, created_by FROM lesson_versions WHERE lesson_id = ? ORDER BY version');
    $query->execute([$lessonId]);
    return array_map(static fn (array $r): array => ['version' => (int) $r['version'], 'contentHash' => $r['content_hash'],
        'changeReason' => $r['change_reason'], 'createdAt' => (int) $r['created_at'], 'createdBy' => $r['created_by']],
        $query->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Save a lesson body as a new version, or nothing when the newest version
 * already has the same content. Never touches an existing version.
 *
 * @return array{status: 'created'|'unchanged', lessonId: string, version: int, contentHash: string}
 */
function lessonSaveVersion(PDO $db, array $body, string $changeReason, string $actor, ?string $sourceDigest = null): array
{
    lessonMigrate($db);
    $check = lessonNormalize($body + ['schema' => LESSON_SCHEMA]);
    if ($check['problems'] !== []) throw new InvalidArgumentException('Lesson is not valid: ' . implode('; ', $check['problems']));
    $body = $check['body'];
    if (trim($changeReason) === '') throw new InvalidArgumentException('A version needs a change reason');
    $hash = lessonHash($body);
    $id = $body['lessonId'];
    $db->exec('BEGIN IMMEDIATE');
    try {
        $latest = lessonLatestVersion($db, $id);
        if ($latest !== null && $latest['contentHash'] === $hash) {
            $db->exec('COMMIT');
            return ['status' => 'unchanged', 'lessonId' => $id, 'version' => $latest['version'], 'contentHash' => $hash];
        }
        $now = time();
        $db->prepare('INSERT OR IGNORE INTO lesson_items(lesson_id, journey_id, session_id, created_at, created_by) VALUES (?,?,?,?,?)')
            ->execute([$id, $body['journeyId'], $body['sessionId'], $now, $actor]);
        $version = ($latest['version'] ?? 0) + 1;
        $db->prepare('INSERT INTO lesson_versions(lesson_id, version, body, content_hash, change_reason, source_digest, created_at, created_by) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$id, $version, catalogJson($body), $hash, trim($changeReason), $sourceDigest, $now, $actor]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    if (function_exists('catalogCacheClear')) catalogCacheClear($db);
    return ['status' => 'created', 'lessonId' => $id, 'version' => $version, 'contentHash' => $hash];
}

/**
 * Record one review decision on one version. A human stage takes only a
 * human reviewer, the automated stage only the validation tool, and AI
 * pre-review only an AI reviewer, so an AI review can never stand in for a
 * human one. The caller states who the reviewer is; MCP never calls this.
 */
function lessonRecordReview(PDO $db, string $lessonId, int $version, string $stage, string $reviewerKind, string $reviewer, string $decision, ?string $notes): array
{
    lessonMigrate($db);
    $row = lessonVersion($db, $lessonId, $version);
    if ($row === null) throw new InvalidArgumentException('No such lesson version');
    $spec = LESSON_STAGES[$stage] ?? null;
    if ($spec === null) throw new InvalidArgumentException('Unknown review stage');
    if (!in_array($reviewerKind, $spec['kinds'], true)) throw new InvalidArgumentException("Stage $stage does not take a $reviewerKind reviewer");
    if (!in_array($decision, LESSON_DECISIONS, true)) throw new InvalidArgumentException('Unknown decision');
    if (trim($reviewer) === '') throw new InvalidArgumentException('A review names its reviewer');
    $db->prepare('INSERT INTO lesson_reviews(lesson_id, version, content_hash, stage, reviewer_kind, reviewer, decision, notes, at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$lessonId, $version, $row['contentHash'], $stage, $reviewerKind, trim($reviewer), $decision, $notes, time()]);
    return ['id' => (int) $db->lastInsertId(), 'lessonId' => $lessonId, 'version' => $version, 'stage' => $stage, 'decision' => $decision];
}

function lessonReviews(PDO $db, string $lessonId, ?int $version = null): array
{
    lessonMigrate($db);
    $sql = 'SELECT * FROM lesson_reviews WHERE lesson_id = ?' . ($version === null ? '' : ' AND version = ?') . ' ORDER BY id';
    $query = $db->prepare($sql);
    $query->execute($version === null ? [$lessonId] : [$lessonId, $version]);
    return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'version' => (int) $r['version'], 'contentHash' => $r['content_hash'], 'stage' => $r['stage'],
        'reviewerKind' => $r['reviewer_kind'], 'reviewer' => $r['reviewer'], 'decision' => $r['decision'], 'notes' => $r['notes'], 'at' => (int) $r['at']],
        $query->fetchAll(PDO::FETCH_ASSOC));
}

/** The newest decision per stage for this exact version and hash; "not_started" where none. */
function lessonReviewState(PDO $db, string $lessonId, int $version): array
{
    $row = lessonVersion($db, $lessonId, $version);
    $state = array_fill_keys(array_keys(LESSON_STAGES), ['decision' => 'not_started', 'reviewerKind' => null]);
    if ($row === null) return $state;
    foreach (lessonReviews($db, $lessonId, $version) as $review) {
        if ($review['contentHash'] !== $row['contentHash'] || $review['decision'] === 'note') continue;
        $state[$review['stage']] = ['decision' => $review['decision'], 'reviewerKind' => $review['reviewerKind']];
    }
    return $state;
}

/** What still stands between this version and publication. Empty: it may be published. */
function lessonPublishGaps(PDO $db, string $lessonId, int $version): array
{
    $gaps = [];
    foreach (lessonReviewState($db, $lessonId, $version) as $stage => $state) {
        $gate = LESSON_STAGES[$stage]['gate'];
        if ($gate === false) continue;
        $ok = in_array($state['decision'], ['passed', 'approved'], true) && ($gate !== 'human' || $state['reviewerKind'] === 'human');
        if (!$ok) $gaps[] = $stage;
    }
    return $gaps;
}

/** The newest publication event, or null when the lesson was never published. */
function lessonPublication(PDO $db, string $lessonId): ?array
{
    lessonMigrate($db);
    $query = $db->prepare('SELECT * FROM lesson_publications WHERE lesson_id = ? ORDER BY id DESC LIMIT 1');
    $query->execute([$lessonId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : ['action' => $row['action'], 'version' => $row['version'] === null ? null : (int) $row['version'],
        'contentHash' => $row['content_hash'], 'reason' => $row['reason'], 'actor' => $row['actor'], 'at' => (int) $row['at']];
}

function lessonPublicationHistory(PDO $db, string $lessonId): array
{
    lessonMigrate($db);
    $query = $db->prepare('SELECT action, version, content_hash, reason, actor, at FROM lesson_publications WHERE lesson_id = ? ORDER BY id');
    $query->execute([$lessonId]);
    return array_map(static fn (array $r): array => ['action' => $r['action'], 'version' => $r['version'] === null ? null : (int) $r['version'],
        'contentHash' => $r['content_hash'], 'reason' => $r['reason'], 'actor' => $r['actor'], 'at' => (int) $r['at']], $query->fetchAll(PDO::FETCH_ASSOC));
}

/** The published version number, or null (never published, or withdrawn). */
function lessonPublishedVersion(PDO $db, string $lessonId): ?int
{
    $event = lessonPublication($db, $lessonId);
    return $event !== null && $event['action'] !== 'withdraw' ? $event['version'] : null;
}

/**
 * Publish one exact version. Owner decision in the dashboard only: it needs
 * the owner's confirmation and every gate passed on this version's hash.
 */
function lessonPublish(PDO $db, string $lessonId, int $version, bool $ownerConfirmed, string $actor, string $reason = 'publish', string $action = 'publish'): array
{
    if (!$ownerConfirmed) throw new InvalidArgumentException('Publishing a lesson needs the owner\'s confirmation');
    $row = lessonVersion($db, $lessonId, $version);
    if ($row === null) throw new InvalidArgumentException('No such lesson version');
    $gaps = lessonPublishGaps($db, $lessonId, $version);
    if ($gaps !== []) throw new InvalidArgumentException('Not ready to publish: ' . implode(', ', $gaps));
    $db->prepare('INSERT INTO lesson_publications(lesson_id, action, version, content_hash, reason, actor, at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$lessonId, $action, $version, $row['contentHash'], $reason, $actor, time()]);
    if (function_exists('catalogCacheClear')) catalogCacheClear($db);
    return ['lessonId' => $lessonId, 'action' => $action, 'version' => $version];
}

/** Take a lesson out of public reading. The versions and their reviews stay. */
function lessonWithdraw(PDO $db, string $lessonId, string $reason, bool $ownerConfirmed, string $actor): array
{
    if (!$ownerConfirmed) throw new InvalidArgumentException('Withdrawing a lesson needs the owner\'s confirmation');
    if (trim($reason) === '') throw new InvalidArgumentException('A withdrawal needs a reason');
    if (lessonPublishedVersion($db, $lessonId) === null) throw new InvalidArgumentException('The lesson is not published');
    $db->prepare('INSERT INTO lesson_publications(lesson_id, action, version, content_hash, reason, actor, at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$lessonId, 'withdraw', null, null, trim($reason), $actor, time()]);
    if (function_exists('catalogCacheClear')) catalogCacheClear($db);
    return ['lessonId' => $lessonId, 'action' => 'withdraw'];
}

/** Go back to an earlier version that was published before, as a new event. */
function lessonRollback(PDO $db, string $lessonId, int $version, string $reason, bool $ownerConfirmed, string $actor): array
{
    $published = array_filter(lessonPublicationHistory($db, $lessonId), static fn (array $e): bool => $e['version'] === $version && $e['action'] !== 'withdraw');
    if ($published === []) throw new InvalidArgumentException('Only a version that was published before can be restored');
    if (trim($reason) === '') throw new InvalidArgumentException('A rollback needs a reason');
    return lessonPublish($db, $lessonId, $version, $ownerConfirmed, $actor, trim($reason), 'rollback');
}

/** What a public reader may see of one version: no composition record, no review notes. */
function lessonPublicView(array $body, int $version): array
{
    $out = $body;
    unset($out['composition']);
    $out['version'] = $version;
    foreach ($out['sources'] as &$source) {
        // Internal bookkeeping stays private; the reference and its verification stay.
        unset($source['internalStatus'], $source['note']);
    }
    unset($source);
    return $out;
}

/**
 * Read a lesson. "published" returns only the published version (or null);
 * "draft" returns the newest version, or a named one, and is for authorised
 * readers only: the caller decides who may ask for it.
 */
function lessonRead(PDO $db, string $lessonId, string $view = 'published', ?int $version = null, bool $includeComposition = false): ?array
{
    if (!lessonIsId($lessonId)) return null;
    if ($view === 'published') {
        $published = lessonPublishedVersion($db, $lessonId);
        if ($published === null || ($version !== null && $version !== $published)) return null;
        $row = lessonVersion($db, $lessonId, $published);
        return $row === null ? null : ['view' => 'published', 'version' => $published, 'contentHash' => $row['contentHash'],
            'lesson' => lessonPublicView($row['body'], $published)];
    }
    $row = $version === null ? lessonLatestVersion($db, $lessonId) : lessonVersion($db, $lessonId, $version);
    if ($row === null) return null;
    $lesson = $includeComposition ? $row['body'] + ['version' => $row['version']] : lessonPublicView($row['body'], $row['version']);
    return ['view' => 'draft', 'version' => $row['version'], 'contentHash' => $row['contentHash'], 'changeReason' => $row['changeReason'],
        'publishedVersion' => lessonPublishedVersion($db, $lessonId), 'reviewState' => lessonReviewState($db, $lessonId, $row['version']),
        'lesson' => $lesson];
}

/** All lessons with their newest and published versions. Never text. */
function lessonList(PDO $db, ?string $journeyId = null): array
{
    lessonMigrate($db);
    $sql = 'SELECT i.lesson_id, i.journey_id, i.session_id, MAX(v.version) AS latest FROM lesson_items i JOIN lesson_versions v ON v.lesson_id = i.lesson_id'
        . ($journeyId === null ? '' : ' WHERE i.journey_id = ?') . ' GROUP BY i.lesson_id ORDER BY i.created_at, i.rowid';
    $query = $db->prepare($sql);
    $query->execute($journeyId === null ? [] : [$journeyId]);
    $out = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $latest = lessonVersion($db, $row['lesson_id'], (int) $row['latest']);
        $out[] = ['lessonId' => $row['lesson_id'], 'journeyId' => $row['journey_id'], 'sessionId' => $row['session_id'],
            'latestVersion' => (int) $row['latest'], 'publishedVersion' => lessonPublishedVersion($db, $row['lesson_id']),
            'title' => ['ar' => $latest['body']['content']['ar']['title'] ?? null, 'en' => $latest['body']['content']['en']['title'] ?? null],
            'readingMinutes' => ['ar' => $latest['body']['content']['ar']['readingMinutes'] ?? null, 'en' => $latest['body']['content']['en']['readingMinutes'] ?? null]];
    }
    return $out;
}

/**
 * The session documents a journey package carries for one lesson version:
 * a derived read copy of the store, plus the source fields that point back
 * to it. The store stays the one source of truth: jrnCheckLessonCopies()
 * refuses a package whose copy differs from the version it names.
 */
function lessonJourneyDocuments(PDO $db, string $lessonId, int $version): array
{
    $row = lessonVersion($db, $lessonId, $version);
    if ($row === null) throw new InvalidArgumentException('No such lesson version');
    $documents = [];
    foreach (LESSON_LANGUAGES as $language) {
        $c = $row['body']['content'][$language];
        $documents[] = ['kind' => 'lesson', 'language' => $language, 'title' => $c['title'], 'plainText' => $c['markup']];
    }
    return ['documents' => $documents, 'source' => ['lessonId' => $lessonId, 'lessonVersion' => (string) $version, 'lessonHash' => $row['contentHash']]];
}

/**
 * Problems with the lesson copies in a journey package: a lesson document
 * must name its store version, and its words must equal that version.
 */
function lessonCheckJourneyCopy(PDO $db, string $journeyId, string $sessionId, array $body): array
{
    $docs = array_values(array_filter($body['documents'] ?? [], static fn (array $d): bool => ($d['kind'] ?? null) === 'lesson'));
    $source = $body['source'] ?? [];
    if ($docs === []) return isset($source['lessonId']) ? ["session $sessionId: names a lesson but carries no lesson text"] : [];
    $id = $source['lessonId'] ?? null;
    $version = isset($source['lessonVersion']) && ctype_digit((string) $source['lessonVersion']) ? (int) $source['lessonVersion'] : null;
    if (!lessonIsId($id) || $version === null) return ["session $sessionId: a lesson needs source.lessonId and source.lessonVersion from the lesson store"];
    if ($id !== lessonIdFor($journeyId, $sessionId)) return ["session $sessionId: the lesson id belongs to another session"];
    $row = lessonVersion($db, $id, $version);
    if ($row === null) return ["session $sessionId: lesson $id version $version is not in the lesson store"];
    $problems = [];
    foreach ($docs as $doc) {
        $expected = $row['body']['content'][$doc['language']]['markup'] ?? null;
        if ($expected !== str_replace("\r\n", "\n", (string) $doc['plainText'])) {
            $problems[] = "session $sessionId: the {$doc['language']} lesson text differs from lesson store version $version";
        }
    }
    return $problems;
}
