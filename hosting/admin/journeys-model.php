<?php
declare(strict_types=1);

/*
 * Journeys on the server: definitions, session drafts, per-session review
 * and the media manifest. Everything here is private draft storage. Nothing
 * in this file publishes, and no function moves a journey or a session to
 * a published state. Approval records an owner's decision on one exact
 * revision; publishing stays a separate, owner-run release step.
 *
 * The Tafsir Journey keeps its own tables (qtj_*) and is read through an
 * adapter, so this migration only adds tables and never changes existing ones.
 */

require_once __DIR__ . '/tafsir-journey-import.php';

const JRN_SCHEMA_VERSION = 1;
const JRN_TAFSIR_ID = 'quran-tafsir';
const JRN_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D';
const JRN_MAX_DEFINITION_BYTES = 2 * 1024 * 1024;
const JRN_MAX_SESSIONS = 1000;
const JRN_MAX_NOTE = 500;
const JRN_MEDIA_HOST = 'quran.abdulrahmanalsaeed.com';
const JRN_MEDIA_MAX_BYTES = 100 * 1024 * 1024;
const JRN_TABLES = ['journey_events', 'journey_releases', 'journey_settings', 'journey_imports', 'journey_reviews', 'journey_media', 'journey_session_heads', 'journey_session_revisions',
    'journey_definition_heads', 'journey_definition_revisions', 'journey_schema'];

const JRN_STRATEGIES = ['sequential' => false, 'fixed-duration' => false, 'flexible' => false,
    'calendar-anchored' => true, 'recurring-annual' => true, 'conditional-calendar' => true];
const JRN_CATEGORIES = ['quran', 'season', 'worship', 'learning', 'character'];
/** A definition saved here is never published; the dashboard and MCP accept only these states. */
const JRN_DRAFT_STATES = ['draft', 'in-review'];
const JRN_EVENTS = ['ramadan-start', 'eid-al-fitr', 'dhul-hijjah-start'];
const JRN_UNLOCKS = ['day-start', 'eve', 'maghrib'];
const JRN_CONDITIONS = ['month-has-30-days'];
/** Reference kinds and the catalog type each resolves through; null means it is not resolved here. */
const JRN_REFERENCE_TYPES = [
    'quran-range' => 'quran_verse_range', 'tafsir' => 'tafsir', 'recitation' => null,
    'hadith' => 'hadith', 'fiqh' => 'fiqh_issue', 'adhkar' => 'adhkar', 'hisn' => 'hisn', 'dua' => 'dua',
    'names-of-allah' => 'name_of_allah', 'article' => 'article', 'story' => 'prophet_story',
    'seerah' => 'seerah_episode', 'companion-story' => 'companion_story',
    'academy-lesson' => 'academy_lesson', 'academy-activity' => 'academy_activity',
    'academy-assessment' => 'academy_assessment', 'journey-session' => null,
    'tafsir-journey-unit' => null, 'media' => null,
];

/** Additive migration. Re-running it is safe; it never alters or drops a table. */
function jrnMigrate(PDO $db, string $actor = 'system'): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS journey_schema (
        version INTEGER PRIMARY KEY, applied_at INTEGER NOT NULL, applied_by TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS journey_definition_revisions (
        journey_id TEXT NOT NULL, revision INTEGER NOT NULL, previous_revision INTEGER NOT NULL,
        body TEXT NOT NULL, body_hash TEXT NOT NULL, actor TEXT NOT NULL, created_at INTEGER NOT NULL,
        PRIMARY KEY(journey_id, revision))');
    $db->exec('CREATE TABLE IF NOT EXISTS journey_definition_heads (
        journey_id TEXT PRIMARY KEY, revision INTEGER NOT NULL, last_revision INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS journey_session_revisions (
        journey_id TEXT NOT NULL, session_id TEXT NOT NULL, revision INTEGER NOT NULL,
        previous_revision INTEGER NOT NULL, import_digest TEXT NOT NULL,
        body TEXT NOT NULL, body_hash TEXT NOT NULL, PRIMARY KEY(journey_id, session_id, revision))');
    $db->exec('CREATE TABLE IF NOT EXISTS journey_session_heads (
        journey_id TEXT NOT NULL, session_id TEXT NOT NULL, revision INTEGER NOT NULL,
        last_revision INTEGER NOT NULL, PRIMARY KEY(journey_id, session_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS journey_media (
        journey_id TEXT NOT NULL, media_id TEXT NOT NULL, session_id TEXT NOT NULL,
        body TEXT NOT NULL, body_hash TEXT NOT NULL, actor TEXT NOT NULL, updated_at INTEGER NOT NULL,
        PRIMARY KEY(journey_id, media_id))');
    // Decisions are appended, never edited: the history of who approved what stays.
    $db->exec("CREATE TABLE IF NOT EXISTS journey_reviews (
        id INTEGER PRIMARY KEY AUTOINCREMENT, journey_id TEXT NOT NULL,
        target TEXT NOT NULL CHECK (target IN ('session', 'media')), target_id TEXT NOT NULL,
        revision INTEGER NOT NULL, body_hash TEXT NOT NULL,
        decision TEXT NOT NULL CHECK (decision IN ('approved', 'changes_requested')),
        note TEXT NOT NULL DEFAULT '', reviewer TEXT NOT NULL, decided_at INTEGER NOT NULL)");
    $db->exec('CREATE INDEX IF NOT EXISTS journey_reviews_target ON journey_reviews(journey_id, target, target_id, id)');
    // Each package import, so it can be listed and rolled back as one batch.
    $db->exec('CREATE TABLE IF NOT EXISTS journey_imports (
        digest TEXT PRIMARY KEY, journey_id TEXT NOT NULL, package_id TEXT NOT NULL, actor TEXT NOT NULL,
        committed_at INTEGER NOT NULL, result TEXT NOT NULL, rolled_back_at INTEGER, rolled_back_by TEXT)');
    // How a journey is offered once released. Saving settings publishes nothing.
    $db->exec('CREATE TABLE IF NOT EXISTS journey_settings (
        journey_id TEXT PRIMARY KEY, body TEXT NOT NULL, actor TEXT NOT NULL, updated_at INTEGER NOT NULL)');
    // Owner release decisions: an exact snapshot of approved revisions. Appended, never edited.
    $db->exec("CREATE TABLE IF NOT EXISTS journey_releases (
        id INTEGER PRIMARY KEY AUTOINCREMENT, journey_id TEXT NOT NULL,
        action TEXT NOT NULL CHECK (action IN ('release', 'withdraw')),
        snapshot TEXT NOT NULL, actor TEXT NOT NULL, decided_at INTEGER NOT NULL)");
    // An append-only history of owner and import actions on journeys.
    $db->exec('CREATE TABLE IF NOT EXISTS journey_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT, journey_id TEXT NOT NULL, action TEXT NOT NULL,
        detail TEXT NOT NULL, actor TEXT NOT NULL, at INTEGER NOT NULL)');
    $db->prepare('INSERT OR IGNORE INTO journey_schema(version, applied_at, applied_by) VALUES (?, ?, ?)')
        ->execute([JRN_SCHEMA_VERSION, time(), $actor]);
}

/** Row counts of the journey tables; absent tables count as null. */
function jrnTableCounts(PDO $db): array
{
    $counts = [];
    foreach (JRN_TABLES as $table) {
        $exists = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $exists->execute([$table]);
        $counts[$table] = $exists->fetchColumn() === false
            ? null : (int) $db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }
    return $counts;
}

/** Everything the journey tables hold, for an export before a rollback. */
function jrnExport(PDO $db): array
{
    $out = ['schemaVersion' => JRN_SCHEMA_VERSION, 'exportedAt' => gmdate(DATE_ATOM), 'tables' => []];
    foreach (jrnTableCounts($db) as $table => $count) {
        if ($count !== null) {
            $out['tables'][$table] = $db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    return $out;
}

/**
 * Undo the migration by dropping only the tables it added. The Tafsir
 * tables and every other table are untouched. A store that holds drafts,
 * media or decisions is only dropped after the caller exported it.
 */
function jrnRollbackSchema(PDO $db, bool $exported): array
{
    $counts = jrnTableCounts($db);
    $held = array_sum(array_map(static fn (?int $n): int => $n ?? 0,
        array_diff_key($counts, ['journey_schema' => true])));
    if ($held > 0 && !$exported) {
        throw new InvalidArgumentException("The journey tables hold $held rows. Export them before rolling back.");
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        $dropped = [];
        foreach (JRN_TABLES as $table) {
            if ($counts[$table] !== null) {
                $db->exec("DROP TABLE $table");
                $dropped[] = $table;
            }
        }
        $db->exec('COMMIT');
        return $dropped;
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

function jrnIsId(mixed $value): bool
{
    return is_string($value) && preg_match(JRN_ID_PATTERN, $value) === 1;
}

function jrnText(mixed $raw): ?array
{
    return is_array($raw) && is_string($raw['ar'] ?? null) && is_string($raw['en'] ?? null)
        ? ['ar' => $raw['ar'], 'en' => $raw['en']] : null;
}

/**
 * Read a definition the way the app does: all or nothing. Returns the
 * normalized definition, or throws naming the first malformed part.
 */
function jrnParseDefinition(mixed $raw): array
{
    $fail = static fn (string $where): never => throw new InvalidArgumentException("Malformed journey definition: $where");
    if (!is_array($raw) || array_is_list($raw)) $fail('root');
    $publication = $raw['publication'] ?? 'draft';
    if (!jrnIsId($raw['id'] ?? null)) $fail('id');
    if (!is_int($raw['version'] ?? null) || $raw['version'] < 1) $fail('version');
    $title = jrnText($raw['title'] ?? null) ?? $fail('title');
    if (!in_array($raw['category'] ?? null, JRN_CATEGORIES, true)) $fail('category');
    if (!in_array($publication, ['draft', 'in-review', 'published', 'withdrawn'], true)) $fail('publication');
    if (isset($raw['icon']) && (!is_string($raw['icon']) || preg_match('/^[a-z0-9_]{1,64}$/D', $raw['icon']) !== 1)) $fail('icon');
    if (!is_array($raw['plans'] ?? null) || !array_is_list($raw['plans'])) $fail('plans');
    if (!is_array($raw['phases'] ?? null) || !array_is_list($raw['phases'])) $fail('phases');
    $def = ['id' => $raw['id'], 'version' => $raw['version'], 'title' => $title];
    if (isset($raw['description'])) $def['description'] = jrnText($raw['description']) ?? $fail('description');
    $def += ['category' => $raw['category']] + (isset($raw['icon']) ? ['icon' => $raw['icon']] : [])
        + ['publication' => $publication, 'plans' => [], 'phases' => []];
    foreach ($raw['plans'] as $i => $plan) {
        $where = "plans[$i]";
        if (!is_array($plan) || !jrnIsId($plan['id'] ?? null) || !isset(JRN_STRATEGIES[$plan['strategy'] ?? ''])) $fail($where);
        foreach (['perDay', 'hijriYear'] as $field) {
            if (isset($plan[$field]) && (!is_int($plan[$field]) || $plan[$field] < 1)) $fail("$where.$field");
        }
        if (isset($plan['open']) && !is_bool($plan['open'])) $fail("$where.open");
        // «open» (every session opens in any order) is kept only when it is on, so older definitions keep their bytes.
        $def['plans'][] = array_intersect_key($plan, array_flip(['id', 'strategy', 'perDay', 'hijriYear']))
            + (($plan['open'] ?? false) ? ['open' => true] : []);
    }
    $sessions = 0;
    foreach ($raw['phases'] as $p => $phase) {
        $where = "phases[$p]";
        if (!is_array($phase) || !jrnIsId($phase['id'] ?? null) || !is_array($phase['sessions'] ?? null)
            || !array_is_list($phase['sessions'])) $fail($where);
        $normalized = ['id' => $phase['id']] + (jrnText($phase['title'] ?? null) !== null ? ['title' => jrnText($phase['title'])] : [])
            + ['sessions' => []];
        foreach ($phase['sessions'] as $s => $session) {
            $at = "$where.sessions[$s]";
            if (++$sessions > JRN_MAX_SESSIONS) $fail('too many sessions');
            $normalized['sessions'][] = jrnParseSession($session, $at, $fail);
        }
        $def['phases'][] = $normalized;
    }
    return $def;
}

function jrnParseSession(mixed $session, string $at, callable $fail): array
{
    $optional = is_array($session) ? $session['optional'] ?? false : null;
    $prerequisites = is_array($session) ? $session['prerequisites'] ?? [] : null;
    $blocks = is_array($session) ? $session['blocks'] ?? [] : null;
    if (!is_array($session) || !jrnIsId($session['id'] ?? null) || !is_bool($optional)
        || (isset($session['minutes']) && (!is_int($session['minutes']) || $session['minutes'] < 1))
        || !is_array($prerequisites) || !array_is_list($prerequisites)
        || array_filter($prerequisites, static fn ($id): bool => !jrnIsId($id)) !== []
        || !is_array($blocks) || !array_is_list($blocks)) {
        $fail($at);
    }
    $out = ['id' => $session['id']];
    if (jrnText($session['title'] ?? null) !== null) $out['title'] = jrnText($session['title']);
    if (isset($session['minutes'])) $out['minutes'] = $session['minutes'];
    if ($optional) $out['optional'] = true;
    if ($prerequisites !== []) $out['prerequisites'] = $prerequisites;
    foreach ($blocks as $b => $block) {
        $required = is_array($block) ? $block['required'] ?? true : null;
        if (!is_array($block) || !jrnIsId($block['id'] ?? null) || !is_string($block['type'] ?? null)
            || $block['type'] === '' || !is_bool($required)) $fail("$at.blocks[$b]");
        $item = ['id' => $block['id'], 'type' => $block['type']] + ($required ? [] : ['required' => false]);
        if (isset($block['ref'])) {
            $ref = $block['ref'];
            if (!is_array($ref) || !is_string($ref['kind'] ?? null) || $ref['kind'] === ''
                || !is_string($ref['id'] ?? null) || $ref['id'] === ''
                || (isset($ref['revision']) && !is_string($ref['revision']))) $fail("$at.blocks[$b].ref");
            $item['ref'] = array_intersect_key($ref, array_flip(['kind', 'id', 'revision']));
        }
        $out['blocks'][] = $item;
    }
    if (isset($session['anchor'])) {
        $anchor = $session['anchor'];
        $offset = is_array($anchor) ? $anchor['offsetDays'] ?? 0 : null;
        if (!is_array($anchor) || !in_array($anchor['event'] ?? null, JRN_EVENTS, true)
            || !is_int($offset) || abs($offset) > 120
            || !in_array($anchor['unlock'] ?? 'day-start', JRN_UNLOCKS, true)
            || (isset($anchor['condition']) && !in_array($anchor['condition'], JRN_CONDITIONS, true))) {
            $fail("$at.anchor");
        }
        $out['anchor'] = array_intersect_key($anchor, array_flip(['event', 'offsetDays', 'unlock', 'condition']));
    }
    return $out;
}

/** Every session in order, across phases. */
function jrnSessions(array $def): array
{
    $out = [];
    foreach ($def['phases'] as $phase) {
        foreach ($phase['sessions'] as $session) {
            $out[$session['id']] = $session + ['phaseId' => $phase['id']];
        }
    }
    return $out;
}

/** The same structural checks as the app's JourneyDefinition.validate(). */
function jrnValidateDefinition(array $def): array
{
    $issues = [];
    if (trim($def['title']['ar']) === '' || trim($def['title']['en']) === '') {
        $issues[] = 'title: Arabic and English are both required';
    }
    if ($def['plans'] === []) $issues[] = 'plans: at least one plan is required';
    $planIds = [];
    $calendar = $selfPaced = $conditionalPlan = false;
    foreach ($def['plans'] as $plan) {
        if (isset($planIds[$plan['id']])) $issues[] = "plans: duplicate id {$plan['id']}";
        $planIds[$plan['id']] = true;
        if ($plan['strategy'] === 'fixed-duration' && !isset($plan['perDay'])) $issues[] = "plans: {$plan['id']} needs perDay";
        if (isset($plan['hijriYear']) && $plan['strategy'] !== 'calendar-anchored') {
            $issues[] = "plans: {$plan['id']} names a year but is not calendar-anchored";
        }
        if (JRN_STRATEGIES[$plan['strategy']]) {
            $calendar = true;
        } else {
            $selfPaced = true;
        }
        $conditionalPlan = $conditionalPlan || $plan['strategy'] === 'conditional-calendar';
    }
    if ($calendar && $selfPaced) $issues[] = 'plans: calendar and self-paced plans cannot be mixed';
    $required = 0;
    $conditional = false;
    $phaseIds = $seen = [];
    foreach ($def['phases'] as $phase) {
        if (isset($phaseIds[$phase['id']])) $issues[] = "phases: duplicate id {$phase['id']}";
        $phaseIds[$phase['id']] = true;
        if ($phase['sessions'] === []) $issues[] = "phase {$phase['id']}: no sessions";
        foreach ($phase['sessions'] as $session) {
            $id = $session['id'];
            if (isset($seen[$id])) $issues[] = "sessions: duplicate id $id";
            $seen[$id] = true;
            $isConditional = isset($session['anchor']['condition']);
            $conditional = $conditional || $isConditional;
            if (empty($session['optional']) && !$isConditional) $required++;
            if ($calendar && !isset($session['anchor'])) $issues[] = "session $id: a calendar journey needs a date";
            if (!$calendar && isset($session['anchor'])) $issues[] = "session $id: has a date but no calendar plan";
            foreach ($session['prerequisites'] ?? [] as $before) {
                if (!isset($seen[$before]) || $before === $id) $issues[] = "session $id: prerequisite $before must come earlier";
            }
            $blockIds = [];
            foreach ($session['blocks'] ?? [] as $block) {
                if (isset($blockIds[$block['id']])) $issues[] = "session $id: duplicate block {$block['id']}";
                $blockIds[$block['id']] = true;
                if (isset($block['ref']) && !array_key_exists($block['ref']['kind'], JRN_REFERENCE_TYPES)) {
                    $issues[] = "session $id: unknown reference kind {$block['ref']['kind']}";
                }
            }
        }
    }
    if ($conditional && !$conditionalPlan) $issues[] = 'plans: conditional sessions need a conditional-calendar plan';
    if ($required === 0) $issues[] = 'sessions: at least one required session is needed';
    return $issues;
}

/** The Tafsir Journey as a definition, matching the app's tafsirJourneyDefinition. */
function jrnTafsirDefinition(): array
{
    $plans = [];
    foreach (QTJ_PLAN_TARGETS as $id => $target) {
        $plans[] = ['id' => $id] + ($target === null ? ['strategy' => 'flexible'] : ['strategy' => 'fixed-duration', 'perDay' => $target]);
    }
    $phases = [];
    foreach (array_chunk(array_keys(qtjMushaf()['units']), 4) as $i => $ids) {
        $phases[] = ['id' => sprintf('juz-%02d', $i + 1), 'sessions' => array_map(static fn (string $id): array => [
            'id' => $id, 'blocks' => [['id' => 'unit', 'type' => 'tafsir-journey-unit', 'ref' => ['kind' => 'tafsir-journey-unit', 'id' => $id]]],
        ], $ids)];
    }
    return ['id' => JRN_TAFSIR_ID, 'version' => 1, 'title' => ['ar' => 'رحلة مع القرآن', 'en' => 'Quran Tafsir Journey'],
        'description' => ['ar' => 'ختمة التفسير في ١٢٠ وحدة', 'en' => 'The Quran with tafsir in 120 units'],
        'category' => 'quran', 'icon' => 'menu_book', 'publication' => 'draft', 'plans' => $plans, 'phases' => $phases];
}

/** The current definition draft of a journey, or null. The Tafsir Journey is built in. */
function jrnDefinition(PDO $db, string $journeyId): ?array
{
    if ($journeyId === JRN_TAFSIR_ID) {
        return ['definition' => jrnTafsirDefinition(), 'revision' => 0, 'builtIn' => true];
    }
    jrnMigrate($db);
    $query = $db->prepare('SELECT r.revision, r.body FROM journey_definition_heads h
        JOIN journey_definition_revisions r ON r.journey_id = h.journey_id AND r.revision = h.revision
        WHERE h.journey_id = ?');
    $query->execute([$journeyId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null
        : ['definition' => qtjReadJson($row['body']), 'revision' => (int) $row['revision'], 'builtIn' => false];
}

/** Built-in journeys first, then saved drafts by id. */
function jrnList(PDO $db): array
{
    jrnMigrate($db);
    $ids = [JRN_TAFSIR_ID];
    foreach ($db->query('SELECT journey_id FROM journey_definition_heads WHERE revision > 0 ORDER BY journey_id') as $row) {
        $ids[] = $row['journey_id'];
    }
    $out = [];
    foreach ($ids as $id) {
        $entry = jrnDefinition($db, $id);
        if ($entry === null) continue;
        $def = $entry['definition'];
        $out[] = ['id' => $id, 'title' => $def['title'], 'category' => $def['category'],
            'publication' => $def['publication'], 'definitionRevision' => $entry['revision'],
            'builtIn' => $entry['builtIn'], 'sessions' => count(jrnSessions($def))];
    }
    return $out;
}

/**
 * Check a definition before it is saved as a draft. The id of a built-in
 * journey is reserved, and a draft can never be stored as published.
 */
function jrnDefinitionPayload(string $json): array
{
    if (strlen($json) > JRN_MAX_DEFINITION_BYTES) throw new InvalidArgumentException('Journey definition exceeds the size limit.');
    $def = jrnParseDefinition(json_decode($json, true, 64, JSON_THROW_ON_ERROR));
    $issues = jrnValidateDefinition($def);
    if ($def['id'] === JRN_TAFSIR_ID) $issues[] = 'id: quran-tafsir is built in and cannot be replaced';
    if (!in_array($def['publication'], JRN_DRAFT_STATES, true)) {
        $issues[] = 'publication: a saved definition stays draft or in-review; publishing is a separate owner step';
    }
    $body = catalogJson($def);
    return ['definition' => $def, 'issues' => $issues, 'body' => $body, 'hash' => hash('sha256', $body)];
}

function jrnPreviewDefinition(PDO $db, array $payload, int $keyId, ?int $baseRevision): array
{
    jrnMigrate($db);
    $current = jrnDefinition($db, $payload['definition']['id']);
    $head = $current === null ? 0 : $current['revision'];
    $unchanged = $current !== null && hash('sha256', catalogJson($current['definition'])) === $payload['hash'];
    $outcome = match (true) {
        $unchanged => 'unchanged',
        ($baseRevision ?? 0) !== $head => 'conflict',
        $head === 0 => 'created',
        default => 'updated',
    };
    $report = ['journeyId' => $payload['definition']['id'], 'revision' => $head, 'outcome' => $outcome,
        'issues' => $payload['issues'], 'sessions' => count(jrnSessions($payload['definition'])), 'saved' => false];
    if ($payload['issues'] === [] && in_array($outcome, ['created', 'updated'], true)) {
        $report['confirmation'] = relationshipToken($db, $keyId, 'journeys', 'definition_draft',
            hash('sha256', catalogJson([$payload['hash'], $head])));
    }
    return $report;
}

/** Save a definition draft. Needs the preview's token and the owner's explicit confirmation. */
function jrnSaveDefinition(PDO $db, array $payload, int $keyId, string $actor, ?int $baseRevision,
    string $confirmation, bool $ownerConfirmed): array
{
    if (!$ownerConfirmed || $payload['issues'] !== []) {
        throw new InvalidArgumentException('This journey definition is blocked from saving.');
    }
    jrnMigrate($db);
    relationshipTables($db);
    $id = $payload['definition']['id'];
    $db->exec('BEGIN IMMEDIATE');
    try {
        $heads = $db->prepare('SELECT revision, last_revision FROM journey_definition_heads WHERE journey_id = ?');
        $heads->execute([$id]);
        $head = $heads->fetch(PDO::FETCH_ASSOC) ?: ['revision' => 0, 'last_revision' => 0];
        $token = relationshipTokenCheck($db, $confirmation, $keyId, 'journeys', 'definition_draft',
            hash('sha256', catalogJson([$payload['hash'], $baseRevision ?? 0])));
        if ($token['ok'] && $token['replayed'] && is_array($token['result'])) {
            $db->exec('COMMIT');
            return $token['result'] + ['replayed' => true];
        }
        if (!$token['ok'] || ($baseRevision ?? 0) !== (int) $head['revision']) {
            throw new InvalidArgumentException($token['ok'] ? 'REVISION_CONFLICT' : $token['code']);
        }
        $next = (int) $head['last_revision'] + 1;
        $db->prepare('INSERT INTO journey_definition_revisions(journey_id, revision, previous_revision, body, body_hash, actor, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$id, $next, (int) $head['revision'], $payload['body'], $payload['hash'], $actor, time()]);
        $db->prepare('INSERT INTO journey_definition_heads(journey_id, revision, last_revision) VALUES (?, ?, ?)
            ON CONFLICT(journey_id) DO UPDATE SET revision = excluded.revision, last_revision = excluded.last_revision')
            ->execute([$id, $next, $next]);
        $result = ['saved' => true, 'journeyId' => $id, 'revision' => $next, 'publication' => $payload['definition']['publication']];
        relationshipTokenUse($db, $confirmation, $result);
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/**
 * Current session drafts of a journey: id => [revision, hash, body].
 * The Tafsir Journey reads its own draft tables; others read journey_session_*.
 */
function jrnSessionHeads(PDO $db, string $journeyId, bool $withBody = false): array
{
    jrnMigrate($db);
    if ($journeyId === JRN_TAFSIR_ID) {
        qtjMigrate($db);
        $query = $db->query('SELECT h.id AS session_id, h.revision, r.body_hash' . ($withBody ? ', r.body' : '') . '
            FROM qtj_unit_heads h JOIN qtj_unit_revisions r ON r.id = h.id AND r.revision = h.revision
            WHERE h.revision > 0');
    } else {
        $query = $db->prepare('SELECT h.session_id, h.revision, r.body_hash' . ($withBody ? ', r.body' : '') . '
            FROM journey_session_heads h JOIN journey_session_revisions r
              ON r.journey_id = h.journey_id AND r.session_id = h.session_id AND r.revision = h.revision
            WHERE h.journey_id = ? AND h.revision > 0');
        $query->execute([$journeyId]);
    }
    $out = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[$row['session_id']] = ['revision' => (int) $row['revision'], 'hash' => $row['body_hash']]
            + ($withBody ? ['body' => $row['body']] : []);
    }
    return $out;
}

/** The latest decision for each target of a journey. */
function jrnLatestDecisions(PDO $db, string $journeyId, string $target): array
{
    $query = $db->prepare('SELECT r.target_id, r.revision, r.body_hash, r.decision, r.note, r.reviewer, r.decided_at
        FROM journey_reviews r JOIN (SELECT target_id, MAX(id) AS id FROM journey_reviews
            WHERE journey_id = ? AND target = ? GROUP BY target_id) latest ON latest.id = r.id');
    $query->execute([$journeyId, $target]);
    return $query->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

/**
 * Where a draft stands. A decision counts only for the exact content it
 * was made on: any later change makes an approval stale.
 */
function jrnReviewState(?array $decision, ?string $currentHash): string
{
    if ($currentHash === null) return 'no_draft';
    if ($decision === null) return 'pending';
    if (!hash_equals($decision['body_hash'], $currentHash)) return $decision['decision'] === 'approved' ? 'stale' : 'pending';
    return $decision['decision'];
}

/** Every session of a journey with its draft revision and review state, in order. */
function jrnSessionRows(PDO $db, string $journeyId): array
{
    $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    $heads = jrnSessionHeads($db, $journeyId);
    $decisions = jrnLatestDecisions($db, $journeyId, 'session');
    $rows = [];
    foreach (jrnSessions($entry['definition']) as $id => $session) {
        $head = $heads[$id] ?? null;
        $decision = $decisions[$id] ?? null;
        $rows[] = ['id' => $id, 'phaseId' => $session['phaseId'], 'optional' => !empty($session['optional']),
            'draftRevision' => $head['revision'] ?? 0, 'review' => jrnReviewState($decision, $head['hash'] ?? null),
            'decidedAt' => $decision === null ? null : (int) $decision['decided_at']];
    }
    return $rows;
}

/** One session's draft for preview. Its text is source content, shown escaped and never executed. */
function jrnSessionDraft(PDO $db, string $journeyId, string $sessionId): array
{
    $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    $session = jrnSessions($entry['definition'])[$sessionId] ?? throw new InvalidArgumentException('NOT_FOUND: Unknown session.');
    $head = jrnSessionHeads($db, $journeyId, true)[$sessionId] ?? null;
    $decision = jrnLatestDecisions($db, $journeyId, 'session')[$sessionId] ?? null;
    $out = ['journeyId' => $journeyId, 'session' => $session, 'draftRevision' => $head['revision'] ?? 0,
        'hash' => $head['hash'] ?? null, 'review' => jrnReviewState($decision, $head['hash'] ?? null),
        'decision' => $decision === null ? null : array_intersect_key($decision, array_flip(['decision', 'note', 'reviewer', 'decided_at', 'revision']))];
    if ($head !== null) {
        $body = qtjReadJson($head['body']);
        $out['title'] = jrnText($body['title'] ?? null);
        $out['documents'] = array_values(array_filter(array_map(static fn ($doc): ?array => is_array($doc)
            && is_string($doc['plainText'] ?? null) ? ['kind' => $doc['kind'] ?? null,
                'title' => is_string($doc['title'] ?? null) ? $doc['title'] : null, 'plainText' => $doc['plainText']] : null,
            is_array($body['documents'] ?? null) ? $body['documents'] : [])));
    }
    return $out;
}

/**
 * Record an owner's decision on one exact draft revision. It refuses when
 * the draft changed after the reviewer opened it. It never publishes.
 */
function jrnRecordDecision(PDO $db, string $journeyId, string $target, string $targetId, int $revision,
    string $hash, string $decision, string $note, string $reviewer): array
{
    if (!in_array($target, ['session', 'media'], true) || !in_array($decision, ['approved', 'changes_requested'], true)) {
        throw new InvalidArgumentException('Unknown review decision.');
    }
    $note = trim($note);
    if (mb_strlen($note) > JRN_MAX_NOTE || ($decision === 'changes_requested' && $note === '')) {
        throw new InvalidArgumentException('A request for changes needs a short note (up to ' . JRN_MAX_NOTE . ' characters).');
    }
    jrnMigrate($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($target === 'session') {
            $current = jrnSessionHeads($db, $journeyId)[$targetId] ?? null;
        } else {
            $current = jrnMediaRows($db, $journeyId)[$targetId] ?? null;
            $current = $current === null ? null : ['revision' => 0, 'hash' => $current['hash']];
        }
        if ($current === null || $current['revision'] !== $revision || !hash_equals($current['hash'], $hash)) {
            throw new InvalidArgumentException('This draft changed after it was opened. Open it again before deciding.');
        }
        $db->prepare('INSERT INTO journey_reviews(journey_id, target, target_id, revision, body_hash, decision, note, reviewer, decided_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$journeyId, $target, $targetId, $revision, $hash, $decision, $note, $reviewer, time()]);
        $db->exec('COMMIT');
        if ($journeyId === 'ramadan-v2') catalogCacheClear($db);
        return ['journeyId' => $journeyId, 'target' => $target, 'id' => $targetId, 'decision' => $decision, 'published' => false];
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/** Saved media of a journey: media id => row. */
function jrnMediaRows(PDO $db, string $journeyId): array
{
    jrnMigrate($db);
    $query = $db->prepare('SELECT media_id, session_id, body, body_hash FROM journey_media WHERE journey_id = ? ORDER BY session_id, media_id');
    $query->execute([$journeyId]);
    $out = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[$row['media_id']] = ['sessionId' => $row['session_id'], 'item' => qtjReadJson($row['body']), 'hash' => $row['body_hash']];
    }
    return $out;
}

/** The first-party media folder a journey's files are served from. */
function jrnMediaFolder(string $journeyId): string
{
    return $journeyId === JRN_TAFSIR_ID ? '/tafsir-journey-media/' : '/journey-media/' . $journeyId . '/';
}

/** Check proposed media items. Returns [normalized items, problems]. Saves nothing. */
function jrnValidateMedia(PDO $db, string $journeyId, mixed $items): array
{
    $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    $sessions = jrnSessions($entry['definition']);
    if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > 200) {
        return [[], [['index' => null, 'code' => 'ITEMS', 'message' => 'Send 1 to 200 media items.']]];
    }
    $folder = jrnMediaFolder($journeyId);
    $out = $problems = $seen = [];
    foreach ($items as $i => $item) {
        $bad = static function (string $code) use (&$problems, $i): void { $problems[] = ['index' => $i, 'code' => $code]; };
        if (!is_array($item)) { $bad('ITEM'); continue; }
        $url = is_string($item['url'] ?? null) ? parse_url($item['url']) : false;
        $path = is_array($url) ? $url['path'] ?? '' : '';
        $file = substr($path, strlen($folder));
        $format = $item['format'] ?? null;
        $extension = ['audio' => 'mp3', 'video' => 'mp4'][$format] ?? null;
        $before = count($problems);
        if (!jrnIsId($item['mediaId'] ?? null) || isset($seen[$item['mediaId']])) $bad('MEDIA_ID');
        if (!is_string($item['sessionId'] ?? null) || !isset($sessions[$item['sessionId']])) $bad('UNKNOWN_SESSION');
        if (!is_string($item['title'] ?? null) || trim($item['title']) === '' || mb_strlen($item['title']) > 160) $bad('TITLE');
        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') !== JRN_MEDIA_HOST
            || isset($url['port']) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || !str_starts_with($path, $folder) || $extension === null
            || preg_match('/^[A-Za-z0-9_-]{1,120}\.' . $extension . '$/D', $file) !== 1) $bad('URL');
        if (!in_array($item['language'] ?? null, ['ar', 'en'], true)) $bad('LANGUAGE');
        if (!is_int($item['bytes'] ?? null) || $item['bytes'] < 1 || $item['bytes'] > JRN_MEDIA_MAX_BYTES) $bad('BYTES');
        if (!is_string($item['sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $item['sha256']) !== 1) $bad('SHA256');
        if (!in_array($item['rights'] ?? null, ['cleared', 'pending'], true)) $bad('RIGHTS');
        if (!is_bool($item['offlineLicensed'] ?? false)) $bad('OFFLINE_LICENSE');
        if (count($problems) > $before) continue;
        $seen[$item['mediaId']] = true;
        $out[] = ['mediaId' => $item['mediaId'], 'sessionId' => $item['sessionId'], 'title' => trim($item['title']),
            'url' => $item['url'], 'format' => $format, 'language' => $item['language'], 'bytes' => $item['bytes'],
            'sha256' => $item['sha256'], 'rights' => $item['rights'], 'offlineLicensed' => $item['offlineLicensed'] ?? false];
    }
    return [$out, $problems];
}

function jrnMediaPayloadHash(string $journeyId, array $items): string
{
    return hash('sha256', catalogJson([$journeyId, $items]));
}

function jrnPreviewMedia(PDO $db, string $journeyId, mixed $items, int $keyId): array
{
    [$valid, $problems] = jrnValidateMedia($db, $journeyId, $items);
    $existing = jrnMediaRows($db, $journeyId);
    $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
    foreach ($valid as $item) {
        $hash = hash('sha256', catalogJson($item));
        $counts[match (true) {
            !isset($existing[$item['mediaId']]) => 'created',
            $existing[$item['mediaId']]['hash'] === $hash => 'unchanged',
            default => 'updated',
        }]++;
    }
    $report = ['journeyId' => $journeyId, 'problems' => $problems, 'counts' => $counts, 'saved' => false];
    if ($problems === [] && $counts['created'] + $counts['updated'] > 0) {
        $report['confirmation'] = relationshipToken($db, $keyId, 'journeys', 'media_draft', jrnMediaPayloadHash($journeyId, $valid));
    }
    return $report;
}

/** Save media items as unreviewed drafts. A changed item loses its earlier approval. */
function jrnSaveMedia(PDO $db, string $journeyId, mixed $items, int $keyId, string $actor,
    string $confirmation, bool $ownerConfirmed): array
{
    [$valid, $problems] = jrnValidateMedia($db, $journeyId, $items);
    if (!$ownerConfirmed || $problems !== []) throw new InvalidArgumentException('These media items are blocked from saving.');
    relationshipTables($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $token = relationshipTokenCheck($db, $confirmation, $keyId, 'journeys', 'media_draft', jrnMediaPayloadHash($journeyId, $valid));
        if ($token['ok'] && $token['replayed'] && is_array($token['result'])) {
            $db->exec('COMMIT');
            return $token['result'] + ['replayed' => true];
        }
        if (!$token['ok']) throw new InvalidArgumentException($token['code']);
        $save = $db->prepare('INSERT INTO journey_media(journey_id, media_id, session_id, body, body_hash, actor, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT(journey_id, media_id) DO UPDATE SET
            session_id = excluded.session_id, body = excluded.body, body_hash = excluded.body_hash,
            actor = excluded.actor, updated_at = excluded.updated_at');
        foreach ($valid as $item) {
            $body = catalogJson($item);
            $save->execute([$journeyId, $item['mediaId'], $item['sessionId'], $body, hash('sha256', $body), $actor, time()]);
        }
        $result = ['saved' => true, 'journeyId' => $journeyId, 'items' => count($valid)];
        relationshipTokenUse($db, $confirmation, $result);
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/**
 * The media manifest, in the shape the app's media reader and the release
 * staging tool expect. Every item is marked unpublished: the manifest is a
 * private review artifact, and only the separate release step publishes.
 */
function jrnMediaManifest(PDO $db, string $journeyId): array
{
    jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    $decisions = jrnLatestDecisions($db, $journeyId, 'media');
    $items = [];
    foreach (jrnMediaRows($db, $journeyId) as $id => $row) {
        $state = jrnReviewState($decisions[$id] ?? null, $row['hash']);
        $items[] = $row['item'] + ['editorial' => $state === 'approved' ? 'approved' : 'pending',
            'review' => $state, 'publicationStatus' => 'unpublished'];
    }
    return ['version' => 1, 'journeyId' => $journeyId, 'folder' => jrnMediaFolder($journeyId), 'items' => $items];
}

/** Resolve one block reference. Unknown or unresolvable references are reported, never guessed. */
function jrnResolveReference(PDO $db, string $journeyId, array $ref): array
{
    $kind = $ref['kind'];
    $base = ['kind' => $kind, 'id' => $ref['id']];
    if (!array_key_exists($kind, JRN_REFERENCE_TYPES)) return $base + ['status' => 'unknown_kind'];
    if ($kind === 'tafsir-journey-unit') {
        if (!isset(qtjMushaf()['units'][$ref['id']])) return $base + ['status' => 'not_found'];
        return $base + ['status' => isset(jrnSessionHeads($db, JRN_TAFSIR_ID)[$ref['id']]) ? 'draft' : 'no_draft'];
    }
    if ($kind === 'media') {
        return $base + ['status' => isset(jrnMediaRows($db, $journeyId)[$ref['id']]) ? 'draft' : 'not_found'];
    }
    if ($kind === 'journey-session') {
        $entry = jrnDefinition($db, $journeyId);
        return $base + ['status' => $entry !== null && isset(jrnSessions($entry['definition'])[$ref['id']]) ? 'ok' : 'not_found'];
    }
    $type = JRN_REFERENCE_TYPES[$kind];
    if ($type === null) return $base + ['status' => 'not_checked'];
    try {
        $result = catalogResolveOne($db, $ref['id'], $type, null, true);
    } catch (Throwable) {
        return $base + ['status' => 'not_checked'];
    }
    if ($result['success']) return $base + ['status' => 'ok', 'canonicalId' => $result['record']['canonicalId'] ?? null];
    return $base + ['status' => strtolower((string) $result['code'])];
}

/** Every reference of a journey with its status. */
function jrnReferences(PDO $db, string $journeyId): array
{
    $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    $out = [];
    foreach (jrnSessions($entry['definition']) as $id => $session) {
        foreach ($session['blocks'] ?? [] as $block) {
            if (isset($block['ref'])) {
                $out[] = ['sessionId' => $id, 'blockId' => $block['id']] + jrnResolveReference($db, $journeyId, $block['ref']);
            }
        }
    }
    return $out;
}

/**
 * Pictures the stories of a journey name that are not in its media folder yet. A story is never released without them.
 *
 * @return list<string>
 */
function jrnMissingPictures(PDO $db, string $journeyId): array
{
    require_once __DIR__ . '/journeys-imports.php';
    $query = $db->prepare('SELECT r.body FROM journey_session_heads h JOIN journey_session_revisions r
        ON r.journey_id = h.journey_id AND r.session_id = h.session_id AND r.revision = h.revision
        WHERE h.journey_id = ? AND r.body LIKE \'%"kind":"story"%\'');
    $query->execute([$journeyId]);
    $folder = (defined('ROOT') ? ROOT : dirname(__DIR__)) . '/journey-media/' . $journeyId . '/';
    $missing = [];
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $body) {
        foreach (qtjReadJson($body)['documents'] ?? [] as $doc) {
            if (($doc['kind'] ?? null) !== JRN_STORY) continue;
            foreach (jrnStoryPictures($doc['plainText']) as $file) if (!is_file($folder . $file)) $missing[$file] = true;
        }
    }
    return array_keys($missing);
}

/** What still stands between a journey and a release. A report only; it changes nothing. */
function jrnReadiness(PDO $db, string $journeyId): array
{
    $entry = jrnDefinition($db, $journeyId) ?? throw new InvalidArgumentException('NOT_FOUND: Unknown journey.');
    $reviews = ['no_draft' => 0, 'pending' => 0, 'changes_requested' => 0, 'stale' => 0, 'approved' => 0];
    foreach (jrnSessionRows($db, $journeyId) as $row) $reviews[$row['review']]++;
    $references = [];
    foreach (jrnReferences($db, $journeyId) as $ref) {
        $references[$ref['status']] = ($references[$ref['status']] ?? 0) + 1;
    }
    $media = ['approved' => 0, 'pending' => 0, 'rightsPending' => 0];
    foreach (jrnMediaManifest($db, $journeyId)['items'] as $item) {
        $media[$item['editorial'] === 'approved' ? 'approved' : 'pending']++;
        if ($item['rights'] !== 'cleared') $media['rightsPending']++;
    }
    $issues = jrnValidateDefinition($entry['definition']);
    $sessions = count(jrnSessions($entry['definition']));
    $missingPictures = jrnMissingPictures($db, $journeyId);
    return ['journeyId' => $journeyId, 'definitionIssues' => $issues, 'sessions' => $sessions,
        'reviews' => $reviews, 'references' => $references, 'media' => $media, 'missingPictures' => $missingPictures,
        'readyForRelease' => $issues === [] && $reviews['approved'] === $sessions && $media['pending'] === 0
            && $media['rightsPending'] === 0 && $missingPictures === [] && array_diff(array_keys($references), ['ok', 'draft']) === [],
        'published' => false];
}
