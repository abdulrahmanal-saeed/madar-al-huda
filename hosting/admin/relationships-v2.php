<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog.php';

/*
 * Universal knowledge-graph relationships (MCP V2).
 *
 * One engine links any supported content type to any other. It never makes
 * hadith the mandatory side. Records written here are always DRAFTS: no tool
 * approves, publishes or withdraws them.
 *
 * Existing hadith relationships stay exactly where they are (hadith_items,
 * kind "relationship") and academy references stay in academy_relationships.
 * Both are exposed here through read-only adapters; nothing is copied, so
 * their ids, evidence, revisions and draft/published states are untouched.
 *
 * Write path: validate -> resolve -> duplicate/revision/evidence checks ->
 * preview with a token -> explicit owner confirmation -> atomic draft commit.
 */

const RELATIONSHIP_SCHEMA_VERSION = 2;
const RELATIONSHIP_MAX_BATCH = 200;
const RELATIONSHIP_TOKEN_TTL = 900;
const RELATIONSHIP_LIST_MAX = 50;
const RELATIONSHIP_MAX_EVIDENCE = 20;
const RELATIONSHIP_MAX_TEXT = 2000;

const RELATIONSHIP_DIRECTIONS = ['directed', 'symmetric'];
const RELATIONSHIP_DISPLAY_MODES = ['inline', 'section', 'hidden'];
const RELATIONSHIP_CONFIDENCE = ['low', 'medium', 'high', 'verified'];
const RELATIONSHIP_ORIGINS = ['mcp', 'import', 'dashboard', 'legacy_hadith', 'legacy_academy'];

/**
 * The relation type registry. Types are not equal: `evidenceLevel` says what
 * the link claims, and `requiresEvidence` is enforced before saving.
 */
function relationshipTypes(): array
{
    static $types = null;
    if ($types !== null) return $types;
    $make = static function (string $ar, string $en, string $description, array $source, array $target,
        string $direction, ?string $inverse, string $evidenceLevel, bool $requiresEvidence, bool $review,
        string $display, string $duplicate): array {
        return ['label' => ['ar' => $ar, 'en' => $en], 'description' => $description,
            'sourceTypes' => $source, 'targetTypes' => $target, 'direction' => $direction, 'inverse' => $inverse,
            'evidenceLevel' => $evidenceLevel, 'requiresEvidence' => $requiresEvidence, 'reviewRequired' => $review,
            'displayBehavior' => $display, 'duplicateRule' => $duplicate];
    };
    $all = array_keys(catalogTypes());
    $narration = ['hadith', 'adhkar', 'hisn', 'merit', 'prophet_story', 'prophet_episode', 'seerah_episode', 'companion_story', 'companion_episode'];
    $types = [
        'exact_narration' => $make('نص مطابق', 'Exact narration', 'The two records carry the same narration.', $narration, $narration, 'symmetric', 'exact_narration', 'direct', true, true, 'inline', 'same pair, either direction'),
        'excerpt' => $make('جزء من النص', 'Excerpt', 'One record quotes part of the other narration.', $narration, $narration, 'directed', 'excerpt_of', 'direct', true, true, 'inline', 'same pair, same direction'),
        'related_narration' => $make('رواية ذات صلة', 'Related narration', 'A related narration, not an identical one.', $narration, $narration, 'symmetric', 'related_narration', 'direct', true, true, 'inline', 'same pair, either direction'),
        'supporting_evidence' => $make('دليل مساند', 'Supporting evidence', 'The source is evidence for the target. Never inferred from thematic similarity.', $all, $all, 'directed', null, 'direct', true, true, 'section', 'same pair, same direction and type'),
        'thematic' => $make('علاقة موضوعية', 'Thematic relation', 'A shared topic only; it is not evidence and must never be promoted automatically.', $all, $all, 'symmetric', 'thematic', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'explanation' => $make('شرح', 'Explanation', 'The source explains the target.', $all, $all, 'directed', 'explained_by', 'thematic', false, true, 'inline', 'same pair, same direction'),
        'tafsir_of' => $make('تفسير لآية', 'Tafsir of', 'This tafsir explains this Quran verse.', ['tafsir'], ['quran_verse', 'quran_verse_range'], 'directed', 'has_tafsir', 'direct', true, true, 'section', 'same pair, same direction'),
        'mentioned_in' => $make('مذكور في', 'Mentioned in', 'The source is mentioned in the target.', $all, $all, 'directed', 'mentions', 'thematic', false, false, 'inline', 'same pair, same direction'),
        'historical_context' => $make('سياق تاريخي', 'Historical context', 'The source supplies historical context for the target.', $all, $all, 'directed', null, 'thematic', false, true, 'section', 'same pair, same direction'),
        'practical_application' => $make('تطبيق عملي', 'Practical application', 'A practical application of the target.', $all, $all, 'directed', null, 'thematic', false, true, 'inline', 'same pair, same direction'),
        'fiqh_ruling' => $make('حكم فقهي', 'Fiqh ruling', 'The source states a ruling on the target issue.', ['fiqh_issue', 'hadith', 'quran_verse', 'quran_verse_range'], ['fiqh_issue', 'hadith', 'quran_verse', 'quran_verse_range'], 'directed', null, 'direct', true, true, 'section', 'same pair, same direction'),
        'biography' => $make('ترجمة', 'Biography', 'A biographical relation.', $all, $all, 'directed', null, 'thematic', false, true, 'inline', 'same pair, same direction'),
        'related_story' => $make('قصة ذات صلة', 'Related story', 'A story related to the topic, not evidence.', $all, $all, 'symmetric', 'related_story', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'prerequisite' => $make('متطلب سابق', 'Prerequisite', 'The target should be learned before the source.', $all, $all, 'directed', 'requires', 'structural', false, true, 'inline', 'same pair, same direction'),
        'next_in_sequence' => $make('التالي في التسلسل', 'Next in sequence', 'The target follows the source in a learning sequence.', $all, $all, 'directed', 'previous_in_sequence', 'structural', false, true, 'inline', 'same pair, same direction'),
        'related_lesson' => $make('درس ذو صلة', 'Related lesson', 'A related lesson; not a prerequisite.', $all, ['lesson', 'academy_lesson'], 'symmetric', 'related_lesson', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'related_article' => $make('مقال ذو صلة', 'Related article', 'A related article.', $all, ['article'], 'symmetric', 'related_article', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'related_activity' => $make('نشاط ذو صلة', 'Related activity', 'A related academy activity.', $all, ['academy_activity'], 'symmetric', 'related_activity', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'related_quiz' => $make('اختبار ذو صلة', 'Related quiz', 'A related quiz or assessment.', $all, ['quiz', 'academy_assessment'], 'symmetric', 'related_quiz', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'further_reading' => $make('قراءة إضافية', 'Further reading', 'Further reading, not a required source.', $all, ['article', 'lesson', 'academy_lesson'], 'directed', null, 'thematic', false, false, 'section', 'same pair, same direction'),
        'related_adhkar' => $make('ذكر ذو صلة', 'Related adhkar', 'A related remembrance.', $all, ['adhkar', 'hisn'], 'symmetric', 'related_adhkar', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'related_dua' => $make('دعاء ذو صلة', 'Related dua', 'A related supplication.', $all, ['dua'], 'symmetric', 'related_dua', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'related_name_of_allah' => $make('اسم ذو صلة', 'Related name of Allah', 'A related name of Allah.', $all, ['name_of_allah'], 'symmetric', 'related_name_of_allah', 'thematic', false, false, 'inline', 'same pair, either direction'),
        'curriculum_alignment' => $make('مواءمة منهجية', 'Curriculum alignment', 'The target aligns with a curriculum item.', ['academy_lesson', 'academy_activity', 'academy_flashcard', 'academy_assessment', 'lesson'], $all, 'directed', null, 'structural', false, true, 'section', 'same pair, same direction'),
        'seasonal_relevance' => $make('مناسبة موسمية', 'Seasonal relevance', 'Relevant to a season such as Ramadan; not evidence.', $all, $all, 'directed', null, 'thematic', false, false, 'inline', 'same pair, same direction'),
    ];
    return $types;
}

function relationshipType(string $code): ?array
{
    return relationshipTypes()[$code] ?? null;
}

function relationshipTables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    catalogTables($db);
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_records (
        id TEXT PRIMARY KEY, schema_version INTEGER NOT NULL,
        source_type TEXT NOT NULL, source_id TEXT NOT NULL, source_revision INTEGER,
        target_type TEXT NOT NULL, target_id TEXT NOT NULL, target_revision INTEGER,
        relation_type TEXT NOT NULL, direction TEXT NOT NULL DEFAULT \'directed\',
        description_ar TEXT NOT NULL DEFAULT \'\', description_en TEXT NOT NULL DEFAULT \'\',
        evidence TEXT NOT NULL DEFAULT \'[]\', references_json TEXT NOT NULL DEFAULT \'[]\',
        topics TEXT NOT NULL DEFAULT \'[]\', origin TEXT NOT NULL DEFAULT \'mcp\',
        confidence_level TEXT, priority INTEGER, display_mode TEXT, display_order INTEGER,
        editorial_status TEXT NOT NULL DEFAULT \'draft\', scientific_review_status TEXT NOT NULL DEFAULT \'not_reviewed\',
        rights_status TEXT, publication_status TEXT NOT NULL DEFAULT \'draft\',
        runtime_verification_status TEXT NOT NULL DEFAULT \'unverified\',
        blockers TEXT NOT NULL DEFAULT \'[]\', import_id TEXT,
        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
        created_by TEXT NOT NULL, updated_by TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS relationship_source ON relationship_records(source_type, source_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS relationship_target ON relationship_records(target_type, target_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS relationship_type_status ON relationship_records(relation_type, publication_status)');
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_revisions (
        relationship_id TEXT NOT NULL, revision INTEGER NOT NULL, body TEXT NOT NULL,
        actor TEXT NOT NULL, at INTEGER NOT NULL, reason TEXT NOT NULL DEFAULT \'\',
        PRIMARY KEY(relationship_id, revision)
    )');
    $db->exec('CREATE TRIGGER IF NOT EXISTS relationship_revisions_no_update BEFORE UPDATE ON relationship_revisions
        BEGIN SELECT RAISE(ABORT, \'relationship revisions are immutable\'); END');
    // Revisions are never edited. Deleting a revision is allowed only as part of
    // rolling back an import that created the whole draft; the audit log keeps
    // the record of the rollback.
    $db->exec('DROP TRIGGER IF EXISTS relationship_revisions_no_delete');
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_confirmations (
        token_hash TEXT PRIMARY KEY, key_id INTEGER NOT NULL, scope TEXT NOT NULL,
        operation TEXT NOT NULL, payload_hash TEXT NOT NULL, expires_at INTEGER NOT NULL,
        used_at INTEGER, result TEXT, created_at INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_reviews (
        id INTEGER PRIMARY KEY AUTOINCREMENT, relationship_id TEXT NOT NULL, revision INTEGER NOT NULL,
        decision TEXT NOT NULL, note TEXT NOT NULL DEFAULT \'\', reviewer TEXT NOT NULL, at INTEGER NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS relationship_reviews_item ON relationship_reviews(relationship_id, id)');
    $db->exec('CREATE TRIGGER IF NOT EXISTS relationship_reviews_no_update BEFORE UPDATE ON relationship_reviews
        BEGIN SELECT RAISE(ABORT, \'relationship reviews are append-only\'); END');
    $db->exec('CREATE TRIGGER IF NOT EXISTS relationship_reviews_no_delete BEFORE DELETE ON relationship_reviews
        BEGIN SELECT RAISE(ABORT, \'relationship reviews are append-only\'); END');
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_unresolved (
        id INTEGER PRIMARY KEY AUTOINCREMENT, payload TEXT NOT NULL, reason TEXT NOT NULL,
        import_id TEXT, status TEXT NOT NULL DEFAULT \'open\', created_at INTEGER NOT NULL,
        resolved_at INTEGER, resolved_by TEXT
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_imports (
        id TEXT PRIMARY KEY, package_hash TEXT NOT NULL, schema_version INTEGER NOT NULL,
        state TEXT NOT NULL, manifest TEXT NOT NULL DEFAULT \'{}\', created INTEGER NOT NULL DEFAULT 0,
        updated INTEGER NOT NULL DEFAULT 0, unchanged INTEGER NOT NULL DEFAULT 0, duplicates INTEGER NOT NULL DEFAULT 0,
        unresolved INTEGER NOT NULL DEFAULT 0, invalid INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL, actor TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_import_chunks (
        import_id TEXT NOT NULL, chunk_index INTEGER NOT NULL, chunk_hash TEXT NOT NULL,
        state TEXT NOT NULL DEFAULT \'pending\', created INTEGER NOT NULL DEFAULT 0,
        updated INTEGER NOT NULL DEFAULT 0, skipped INTEGER NOT NULL DEFAULT 0,
        detail TEXT NOT NULL DEFAULT \'\', at INTEGER NOT NULL,
        PRIMARY KEY(import_id, chunk_index)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_import_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT, import_id TEXT NOT NULL, relationship_id TEXT,
        outcome TEXT NOT NULL, detail TEXT NOT NULL DEFAULT \'\'
    )');
    // Lineage of replaced, merged and retired relationships (relationship-remediation.php writes it).
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_supersessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT, old_id TEXT NOT NULL, new_id TEXT, operation_id TEXT NOT NULL,
        kind TEXT NOT NULL, reason TEXT NOT NULL, state TEXT NOT NULL,
        previous_revision INTEGER NOT NULL, resulting_revision INTEGER NOT NULL,
        replaced_by TEXT NOT NULL, replaced_at INTEGER NOT NULL
    )');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS relationship_supersession_live ON relationship_supersessions(old_id) WHERE state IN (\'staged\', \'active\')');
    $db->exec('CREATE INDEX IF NOT EXISTS relationship_supersession_new ON relationship_supersessions(new_id)');
    $done[$db] = true;
}

/** Deterministic id: the same link cannot be created twice. Titles are never ids. */
function relationshipId(string $sourceType, string $sourceId, string $targetType, string $targetId, string $relationType, string $direction = 'directed'): string
{
    $parts = [$sourceType, $sourceId, $targetType, $targetId, $relationType];
    if ($direction === 'symmetric') { $pair = [[$sourceType, $sourceId], [$targetType, $targetId]]; usort($pair, static fn (array $a, array $b): int => strcmp(implode("\0", $a), implode("\0", $b))); $parts = [$pair[0][0], $pair[0][1], $pair[1][0], $pair[1][1], $relationType]; }
    return 'rel2-' . substr(hash('sha256', implode("\0", $parts)), 0, 24);
}

function relationshipAppliesTo(?array $allowed, string $type): bool
{
    return $allowed === null || in_array($type, $allowed, true);
}

/** The types a relation may connect, per the registry. */
function relationshipTypeAllows(string $code, string $sourceType, string $targetType): bool
{
    $definition = relationshipType($code);
    return $definition !== null && relationshipAppliesTo($definition['sourceTypes'], $sourceType)
        && relationshipAppliesTo($definition['targetTypes'], $targetType);
}

function relationshipNormalizeRecord(array $record): array
{
    $bilingual = static fn (mixed $value): array => ['ar' => is_array($value) && is_string($value['ar'] ?? null) ? $value['ar'] : '',
        'en' => is_array($value) && is_string($value['en'] ?? null) ? $value['en'] : ''];
    return [
        'id' => is_string($record['id'] ?? null) ? $record['id'] : null,
        'schemaVersion' => RELATIONSHIP_SCHEMA_VERSION,
        'sourceType' => (string) ($record['sourceType'] ?? ''),
        'sourceId' => (string) ($record['sourceId'] ?? ''),
        'sourceRevision' => is_int($record['sourceRevision'] ?? null) ? $record['sourceRevision'] : null,
        'targetType' => (string) ($record['targetType'] ?? ''),
        'targetId' => (string) ($record['targetId'] ?? ''),
        'targetRevision' => is_int($record['targetRevision'] ?? null) ? $record['targetRevision'] : null,
        'relationType' => (string) ($record['relationType'] ?? ''),
        'direction' => (string) ($record['direction'] ?? 'directed'),
        'description' => $bilingual($record['description'] ?? null),
        'evidence' => array_values(array_filter(array_map(static fn (mixed $row): array => [
            'sourceId' => is_array($row) && is_string($row['sourceId'] ?? null) ? $row['sourceId'] : null,
            'reference' => is_array($row) && is_string($row['reference'] ?? null) ? $row['reference'] : '',
            'note' => is_array($row) ? $bilingual($row['note'] ?? null) : ['ar' => '', 'en' => ''],
        ], is_array($record['evidence'] ?? null) ? $record['evidence'] : []), static fn (array $row): bool => $row['sourceId'] !== null || $row['reference'] !== '' || $row['note']['ar'] !== '' || $row['note']['en'] !== '')),
        'references' => array_values(array_filter(is_array($record['references'] ?? null) ? $record['references'] : [], 'is_string')),
        'topics' => array_values(array_filter(is_array($record['topics'] ?? null) ? $record['topics'] : [], 'is_string')),
        'confidenceLevel' => is_string($record['confidenceLevel'] ?? null) ? $record['confidenceLevel'] : null,
        'priority' => is_int($record['priority'] ?? null) ? $record['priority'] : null,
        'displayMode' => is_string($record['displayMode'] ?? null) ? $record['displayMode'] : null,
        'displayOrder' => is_int($record['displayOrder'] ?? null) ? $record['displayOrder'] : null,
        'origin' => is_string($record['origin'] ?? null) ? $record['origin'] : 'mcp',
    ];
}

/** The id a record must carry, when it already names one. */
function relationshipExpectedId(array $record): ?string
{
    if (!relationshipType((string) ($record['relationType'] ?? ''))) return null;
    return relationshipId((string) $record['sourceType'], (string) $record['sourceId'], (string) $record['targetType'],
        (string) $record['targetId'], (string) $record['relationType'], (string) ($record['direction'] ?? 'directed'));
}

/**
 * Structural validation and store resolution. Every problem is a named code
 * so an assistant can correct the request instead of guessing.
 *
 * @return array{errors: list<array{code: string, message: string}>, warnings: list<string>, blockers: list<string>, record: array}
 */
function relationshipCheck(PDO $db, array $input, bool $isUpdate = false, array $proposed = []): array
{
    $record = relationshipNormalizeRecord($input);
    $errors = [];
    $add = static function (string $code, string $message) use (&$errors): void { $errors[] = ['code' => $code, 'message' => $message]; };
    $allowedKeys = ['id', 'sourceType', 'sourceId', 'sourceRevision', 'targetType', 'targetId', 'targetRevision', 'relationType',
        'direction', 'description', 'evidence', 'references', 'topics', 'confidenceLevel', 'priority', 'displayMode',
        'displayOrder', 'expectedRevision', 'origin', 'operation'];
    foreach (array_keys($input) as $key) if (!in_array($key, $allowedKeys, true)) $add('UNSUPPORTED_FIELD', 'unknown field: ' . $key);
    if (catalogType($record['sourceType']) === null) $add('UNSUPPORTED_TYPE', 'sourceType is not a supported content type');
    if (catalogType($record['targetType']) === null) $add('UNSUPPORTED_TYPE', 'targetType is not a supported content type');
    $definition = relationshipType($record['relationType']);
    if ($definition === null) $add('INVALID_RELATION_TYPE', 'relationType is not in the registry');
    if (!in_array($record['direction'], RELATIONSHIP_DIRECTIONS, true)) $add('INVALID_DIRECTION', 'direction is directed or symmetric');
    if ($record['sourceId'] === '') $add('MISSING_SOURCE', 'sourceId is required');
    if ($record['targetId'] === '') $add('MISSING_TARGET', 'targetId is required');
    if ($record['sourceType'] === $record['targetType'] && $record['sourceId'] === $record['targetId']) $add('SELF_REFERENCE', 'a record cannot be related to itself');
    if ($definition !== null && catalogType($record['sourceType']) !== null && catalogType($record['targetType']) !== null
        && !relationshipTypeAllows($record['relationType'], $record['sourceType'], $record['targetType'])) {
        $add('RELATION_TYPE_NOT_ALLOWED', '"' . $record['relationType'] . '" does not allow ' . $record['sourceType'] . ' -> ' . $record['targetType']);
    }
    if ($record['description']['ar'] === '' && $record['description']['en'] === '') $add('MISSING_DESCRIPTION', 'description.ar or description.en is required');
    if (count($record['evidence']) > RELATIONSHIP_MAX_EVIDENCE) $add('TOO_MUCH_EVIDENCE', 'at most ' . RELATIONSHIP_MAX_EVIDENCE . ' evidence entries');
    if ($definition !== null && $definition['requiresEvidence'] && $record['evidence'] === []) {
        $add('MISSING_EVIDENCE', 'this relation type needs evidence: a source, a reference or a note saying why the link holds');
    }
    if ($record['confidenceLevel'] !== null && !in_array($record['confidenceLevel'], RELATIONSHIP_CONFIDENCE, true)) $add('INVALID_CONFIDENCE', 'confidenceLevel is low, medium, high or verified');
    if ($record['displayMode'] !== null && !in_array($record['displayMode'], RELATIONSHIP_DISPLAY_MODES, true)) $add('INVALID_DISPLAY', 'displayMode is inline, section or hidden');
    if ($isUpdate && (!is_int($input['expectedRevision'] ?? null) || $input['expectedRevision'] < 1)) $add('MISSING_REVISION', 'expectedRevision is required to change a relationship');
    if (is_string($input['id'] ?? null) && $errors === []) {
        $expected = relationshipExpectedId($record);
        if ($expected !== null && $input['id'] !== $expected) $add('ID_MISMATCH', 'id must be "' . $expected . '"');
    }
    $warnings = [];
    $blockers = [];
    if ($errors !== []) return ['errors' => $errors, 'warnings' => [], 'blockers' => [], 'record' => $record];
    // Resolve both ends; an unknown id is never replaced by a made-up record.
    $source = catalogResolveOne($db, $record['sourceId'], $record['sourceType']);
    $target = catalogResolveOne($db, $record['targetId'], $record['targetType']);
    // A package may describe its own package-owned content in the same import; it resolves as a draft, never as published.
    $proposedRecord = static fn (string $type, string $id) => $proposed[$type . ':' . $id] ?? null;
    if (!$source['success'] && ($proposedSource = $proposedRecord($record['sourceType'], $record['sourceId'])) !== null) {
        $source = ['success' => true, 'record' => ['contentType' => $record['sourceType'], 'originalId' => $record['sourceId'],
            'contentRevision' => null, 'publicationStatus' => $proposedSource['publicationStatus'] ?? 'draft'], 'resolvedBy' => 'package'];
    }
    if (!$target['success'] && ($proposedTarget = $proposedRecord($record['targetType'], $record['targetId'])) !== null) {
        $target = ['success' => true, 'record' => ['contentType' => $record['targetType'], 'originalId' => $record['targetId'],
            'contentRevision' => null, 'publicationStatus' => $proposedTarget['publicationStatus'] ?? 'draft'], 'resolvedBy' => 'package'];
    }
    // Resolving is not enough for the Quran: a range id typed quran_verse still resolves. Refused, never converted.
    foreach (['source' => $source, 'target' => $target] as $end => $found) {
        $type = $record[$end . 'Type'];
        if (!$found['success'] || !in_array($type, ['quran_surah', 'quran_verse', 'quran_verse_range'], true)) continue;
        $canonical = $found['record'];
        if ($canonical['contentType'] !== $type || $canonical['originalId'] !== $record[$end . 'Id']) {
            $add('INVALID_CANONICAL_TYPE', $end . ' ' . $type . ' "' . $record[$end . 'Id'] . '" is not canonical; write it as '
                . $canonical['contentType'] . ' "' . $canonical['originalId'] . '"');
        }
    }
    if (!$source['success']) {
        $add('UNRESOLVED_SOURCE', 'source ' . $record['sourceType'] . ' "' . $record['sourceId'] . '": ' . $source['code']);
    } else {
        $record['sourceRevision'] ??= $source['record']['contentRevision'];
        if ($record['sourceRevision'] !== null && $source['record']['contentRevision'] !== null && $record['sourceRevision'] !== $source['record']['contentRevision']) {
            $add('REVISION_MISMATCH', 'source is at revision ' . $source['record']['contentRevision'] . ', not ' . $record['sourceRevision']);
        }
    }
    if (!$target['success']) {
        $add('UNRESOLVED_TARGET', 'target ' . $record['targetType'] . ' "' . $record['targetId'] . '": ' . $target['code']);
    } else {
        $record['targetRevision'] ??= $target['record']['contentRevision'];
        if ($record['targetRevision'] !== null && $target['record']['contentRevision'] !== null && $record['targetRevision'] !== $target['record']['contentRevision']) {
            $add('REVISION_MISMATCH', 'target is at revision ' . $target['record']['contentRevision'] . ', not ' . $record['targetRevision']);
        }
        if ($target['record']['publicationStatus'] !== 'published') $blockers[] = 'the target is not published';
    }
    if ($source['success'] && $source['record']['publicationStatus'] !== 'published') $blockers[] = 'the source is not published';
    if ($definition !== null && $definition['requiresEvidence'] && $record['evidence'] === []) $blockers[] = 'evidence is required for ' . $record['relationType'];
    return ['errors' => $errors, 'warnings' => $warnings, 'blockers' => array_values(array_unique($blockers)), 'record' => $record];
}

function relationshipRow(PDO $db, string $id): ?array
{
    relationshipTables($db);
    $row = $db->prepare('SELECT * FROM relationship_records WHERE id = ?');
    $row->execute([$id]);
    $record = $row->fetch(PDO::FETCH_ASSOC);
    return $record === false ? null : relationshipFromRow($record);
}

function relationshipFromRow(array $row): array
{
    return [
        'id' => (string) $row['id'], 'schemaVersion' => (int) $row['schema_version'],
        'sourceType' => (string) $row['source_type'], 'sourceId' => (string) $row['source_id'],
        'sourceRevision' => $row['source_revision'] !== null ? (int) $row['source_revision'] : null,
        'targetType' => (string) $row['target_type'], 'targetId' => (string) $row['target_id'],
        'targetRevision' => $row['target_revision'] !== null ? (int) $row['target_revision'] : null,
        'relationType' => (string) $row['relation_type'], 'direction' => (string) $row['direction'],
        'description' => ['ar' => (string) $row['description_ar'], 'en' => (string) $row['description_en']],
        'evidence' => json_decode((string) $row['evidence'], true) ?: [], 'references' => json_decode((string) $row['references_json'], true) ?: [],
        'topics' => json_decode((string) $row['topics'], true) ?: [], 'origin' => (string) $row['origin'],
        'confidenceLevel' => $row['confidence_level'], 'priority' => $row['priority'] !== null ? (int) $row['priority'] : null,
        'displayMode' => $row['display_mode'], 'displayOrder' => $row['display_order'] !== null ? (int) $row['display_order'] : null,
        'editorialStatus' => (string) $row['editorial_status'], 'scientificReviewStatus' => (string) $row['scientific_review_status'],
        'rightsStatus' => $row['rights_status'], 'publicationStatus' => (string) $row['publication_status'],
        'runtimeVerificationStatus' => (string) $row['runtime_verification_status'],
        'blockers' => json_decode((string) $row['blockers'], true) ?: [], 'createdAt' => (int) $row['created_at'],
        'updatedAt' => (int) $row['updated_at'], 'revision' => (int) $row['revision'],
        'readOnly' => false, 'sourceStore' => 'universal',
    ];
}

/** Existing hadith relationships, unchanged, exposed read-only. */
function relationshipLegacyHadith(PDO $db): array
{
    $has = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'hadith_items'")->fetchColumn();
    if (!$has || !function_exists('hadithRevisionBody')) return [];
    $out = [];
    $rows = $db->query("SELECT id, revision, status, published_revision FROM hadith_items WHERE kind = 'relationship' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $body = hadithRevisionBody($db, 'relationship', (string) $row['id'], (int) $row['revision']);
        if (!is_array($body)) continue;
        $published = $row['published_revision'] !== null;
        $out[] = [
            'id' => (string) $row['id'], 'schemaVersion' => 1,
            'sourceType' => 'hadith', 'sourceId' => (string) ($body['sourceHadithId'] ?? ''), 'sourceRevision' => null,
            'targetType' => (string) ($body['targetType'] ?? ''), 'targetId' => (string) ($body['targetId'] ?? ''), 'targetRevision' => null,
            'relationType' => (string) ($body['relationType'] ?? 'thematic'), 'direction' => 'directed',
            'description' => is_array($body['description'] ?? null) ? $body['description'] : ['ar' => '', 'en' => ''],
            'evidence' => is_array($body['evidence'] ?? null) ? $body['evidence'] : [], 'references' => [], 'topics' => [],
            'origin' => 'legacy_hadith', 'confidenceLevel' => null, 'priority' => null, 'displayMode' => null, 'displayOrder' => null,
            'editorialStatus' => (string) $row['status'], 'scientificReviewStatus' => in_array($row['status'], ['approved', 'published'], true) ? 'approved' : 'not_reviewed',
            'rightsStatus' => null, 'publicationStatus' => $published ? 'published' : (in_array($row['status'], CATALOG_PUBLICATION_STATUSES, true) ? (string) $row['status'] : 'draft'),
            'runtimeVerificationStatus' => 'verified', 'blockers' => [], 'createdAt' => null, 'updatedAt' => null,
            'revision' => (int) $row['revision'], 'readOnly' => true, 'sourceStore' => 'hadith',
        ];
    }
    return $out;
}

/** Existing academy references, unchanged, exposed read-only. */
function relationshipLegacyAcademy(PDO $db): array
{
    $has = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'academy_relationships'")->fetchColumn();
    if (!$has) return [];
    $map = ['quran_verse' => 'quran_verse', 'hadith' => 'hadith', 'fiqh_issue' => 'fiqh_issue', 'adhkar' => 'adhkar', 'article' => 'article', 'seerah_episode' => 'seerah_episode'];
    $out = [];
    foreach ($db->query('SELECT * FROM academy_relationships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $targetType = $map[(string) $row['target_type']] ?? null;
        if ($targetType === null) continue;
        $status = (string) $row['status'];
        $out[] = [
            'id' => 'academy-rel-' . (int) $row['id'], 'schemaVersion' => 1,
            'sourceType' => 'academy_lesson', 'sourceId' => (string) $row['from_id'], 'sourceRevision' => null,
            'targetType' => $targetType, 'targetId' => (string) $row['target_ref'], 'targetRevision' => null,
            'relationType' => 'curriculum_alignment', 'direction' => 'directed',
            'description' => ['ar' => '', 'en' => ''], 'evidence' => [], 'references' => [], 'topics' => [],
            'origin' => 'legacy_academy', 'confidenceLevel' => null, 'priority' => null, 'displayMode' => null, 'displayOrder' => null,
            'editorialStatus' => $status, 'scientificReviewStatus' => $status === 'resolved' ? 'approved' : 'not_reviewed',
            'rightsStatus' => null, 'publicationStatus' => 'draft', 'runtimeVerificationStatus' => $status === 'resolved' ? 'verified' : ($status === 'rejected' ? 'rejected' : 'unverified'),
            'blockers' => [], 'createdAt' => null, 'updatedAt' => null, 'revision' => 1, 'readOnly' => true, 'sourceStore' => 'academy',
        ];
    }
    return $out;
}

/** SQL condition that leaves out records a completed remediation has superseded. */
const RELATIONSHIP_CURRENT_SQL = "id NOT IN (SELECT old_id FROM relationship_supersessions WHERE state = 'active')";

/** Replacement links by old and new id, read once for any number of rows. */
function relationshipLineageLinks(PDO $db): array
{
    relationshipTables($db);
    $old = [];
    $new = [];
    foreach ($db->query("SELECT old_id, new_id, operation_id, state FROM relationship_supersessions WHERE state IN ('staged', 'active') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $link) {
        $old[$link['old_id']] = $link;
        if ($link['new_id'] !== null) $new[$link['new_id']][] = $link;
    }
    return [$old, $new];
}

/** Add lineage fields to a row that takes part in a replacement; other rows are returned unchanged. */
function relationshipApplyLineage(array $row, array $links): array
{
    [$old, $new] = $links;
    if (isset($old[$row['id']])) {
        $link = $old[$row['id']];
        $row['superseded'] = $link['state'] === 'active';
        $row['supersededByRelationshipId'] = $link['new_id'];
        $row['replacementState'] = $link['state'];
        $row['replacementOperationId'] = $link['operation_id'];
    }
    if (isset($new[$row['id']])) {
        $row['supersedesRelationshipId'] = array_column($new[$row['id']], 'old_id');
        $row['replacementState'] ??= $new[$row['id']][0]['state'];
        $row['replacementOperationId'] ??= $new[$row['id']][0]['operation_id'];
    }
    return $row;
}

function relationshipAnnotate(PDO $db, array $rows): array
{
    $links = relationshipLineageLinks($db);
    return array_map(static fn (array $row): array => relationshipApplyLineage($row, $links), $rows);
}

/**
 * Why ordinary write paths must leave this record to the remediation engine, or null.
 * 'superseded': it has been replaced or retired. 'staged_replacement': publishing or
 * archiving it on its own would show both versions or strand the staged one.
 */
function relationshipRemediationLock(PDO $db, string $id): ?string
{
    relationshipTables($db);
    $query = $db->prepare("SELECT old_id, state FROM relationship_supersessions WHERE (old_id = ? AND state = 'active') OR (new_id = ? AND state = 'staged') LIMIT 1");
    $query->execute([$id, $id]);
    $link = $query->fetch(PDO::FETCH_ASSOC);
    if ($link === false) return null;
    return $link['old_id'] === $id && $link['state'] === 'active' ? 'superseded' : 'staged_replacement';
}

/** All relationships except superseded ones: what reports and coverage count. */
function relationshipAllCurrent(PDO $db): array
{
    return array_values(array_filter(relationshipAll($db), static fn (array $row): bool => !($row['superseded'] ?? false)));
}

/** All relationships, universal and legacy. */
function relationshipAll(PDO $db): array
{
    $GLOBALS['relationshipAllCache'] ??= new WeakMap();
    $cache = $GLOBALS['relationshipAllCache'];
    if (isset($cache[$db])) return $cache[$db];
    relationshipTables($db);
    $out = [];
    foreach ($db->query('SELECT * FROM relationship_records ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) $out[] = relationshipFromRow($row);
    foreach (relationshipLegacyHadith($db) as $row) $out[] = $row;
    foreach (relationshipLegacyAcademy($db) as $row) $out[] = $row;
    $out = relationshipAnnotate($db, $out);
    $cache[$db] = $out;
    return $out;
}

function relationshipCacheClear(?PDO $db = null): void
{
    $GLOBALS['relationshipAllCache'] = new WeakMap();
}

const RELATIONSHIP_FILTERS = ['sourceType', 'sourceId', 'targetType', 'targetId', 'relationType', 'publicationStatus',
    'origin', 'contentType', 'contentId', 'query', 'recordState'];
const RELATIONSHIP_SCAN_CHUNK = 500;

/** The filters that apply, in one canonical order; absent and empty ones are dropped. */
function relationshipFilters(array $input): array
{
    $out = [];
    foreach (RELATIONSHIP_FILTERS as $key) {
        $value = $input[$key] ?? null;
        if (is_string($value) && trim($value) !== '') $out[$key] = $key === 'query' ? trim($value) : $value;
    }
    // "all" is the default and is left out, so earlier cursors and export hashes stay valid.
    if (($out['recordState'] ?? null) === 'all') unset($out['recordState']);
    if (isset($out['recordState']) && !in_array($out['recordState'], ['current', 'superseded'], true)) {
        throw new InvalidArgumentException('INVALID_FILTER: recordState is all, current or superseded');
    }
    return $out;
}

/**
 * The single definition of "this record matches", used by list, count and export
 * for every store. contentType and contentId given together name one end.
 */
function relationshipFilterRow(array $row, array $filters): bool
{
    $filters = relationshipFilters($filters);
    foreach (['sourceType', 'sourceId', 'targetType', 'targetId', 'relationType', 'publicationStatus', 'origin'] as $field) {
        if (isset($filters[$field]) && $row[$field] !== $filters[$field]) return false;
    }
    // Needs an annotated row; a row without lineage is current.
    if (isset($filters['recordState']) && ($filters['recordState'] === 'superseded') !== ($row['superseded'] ?? false)) return false;
    $type = $filters['contentType'] ?? null;
    $id = $filters['contentId'] ?? null;
    if ($type !== null || $id !== null) {
        $end = static fn (string $side): bool => ($type === null || $row[$side . 'Type'] === $type) && ($id === null || $row[$side . 'Id'] === $id);
        if (!$end('source') && !$end('target')) return false;
    }
    if (isset($filters['query'])) {
        $haystack = catalogFold(implode(' ', array_filter([$row['id'], $row['sourceId'], $row['targetId'],
            $row['description']['ar'] ?? '', $row['description']['en'] ?? '', ...array_values((array) $row['topics']), $row['relationType']], 'is_string')));
        if (!str_contains($haystack, catalogFold($filters['query']))) return false;
    }
    return true;
}

/**
 * Universal relationship SQL WHERE for the exact-match filters; returns [sql, args].
 * The text query is not expressed in SQL: relationshipFilterRow applies it (with
 * Arabic folding) to every store alike.
 */
function relationshipUniversalWhere(array $filters): array
{
    $filters = relationshipFilters($filters);
    $where = [];
    $args = [];
    foreach (['sourceType' => 'source_type', 'sourceId' => 'source_id', 'targetType' => 'target_type', 'targetId' => 'target_id',
        'relationType' => 'relation_type', 'publicationStatus' => 'publication_status', 'origin' => 'origin'] as $filter => $column) {
        if (isset($filters[$filter])) { $where[] = $column . ' = ?'; $args[] = $filters[$filter]; }
    }
    if (($filters['recordState'] ?? null) === 'current') $where[] = RELATIONSHIP_CURRENT_SQL;
    if (($filters['recordState'] ?? null) === 'superseded') $where[] = 'NOT (' . RELATIONSHIP_CURRENT_SQL . ')';
    $end = [];
    foreach (['source', 'target'] as $side) {
        $clause = [];
        $values = [];
        if (isset($filters['contentType'])) { $clause[] = $side . '_type = ?'; $values[] = $filters['contentType']; }
        if (isset($filters['contentId'])) { $clause[] = $side . '_id = ?'; $values[] = $filters['contentId']; }
        if ($clause !== []) { $end[] = '(' . implode(' AND ', $clause) . ')'; array_push($args, ...$values); }
    }
    if ($end !== []) $where[] = '(' . implode(' OR ', $end) . ')';
    return [$where === [] ? '1=1' : implode(' AND ', $where), $args];
}

/** Matching legacy rows from both read-only stores, in id order. */
function relationshipLegacyMatching(PDO $db, array $filters): array
{
    $rows = array_values(array_filter(array_merge(relationshipLegacyHadith($db), relationshipLegacyAcademy($db)),
        static fn (array $row): bool => relationshipFilterRow($row, $filters)));
    usort($rows, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
    return $rows;
}

/**
 * Every matching relationship of every store, one at a time, in binary id order
 * (the primary key, so there are no ties), starting after $after. Universal rows
 * are read by keyset chunks: there is no ceiling on how far this can go.
 */
function relationshipScan(PDO $db, array $filters, ?string $after = null): Generator
{
    $links = relationshipLineageLinks($db);
    $filters = relationshipFilters($filters);
    $legacy = relationshipLegacyMatching($db, $filters);
    if ($after !== null) $legacy = array_values(array_filter($legacy, static fn (array $row): bool => strcmp($row['id'], $after) > 0));
    $next = 0;
    [$where, $args] = relationshipUniversalWhere($filters);
    $query = $db->prepare('SELECT * FROM relationship_records WHERE (' . $where . ') AND id > ? ORDER BY id LIMIT ' . RELATIONSHIP_SCAN_CHUNK);
    $last = $after ?? '';
    do {
        $query->execute([...$args, $last]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $raw) {
            $row = relationshipFromRow($raw);
            $last = $row['id'];
            while ($next < count($legacy) && strcmp($legacy[$next]['id'], $row['id']) <= 0) yield relationshipApplyLineage($legacy[$next++], $links);
            $row = relationshipApplyLineage($row, $links);
            if (!isset($filters['query']) || relationshipFilterRow($row, $filters)) yield $row;
        }
    } while (count($rows) === RELATIONSHIP_SCAN_CHUNK);
    while ($next < count($legacy)) yield relationshipApplyLineage($legacy[$next++], $links);
}

/** How many records of every store match. */
function relationshipCount(PDO $db, array $filters): int
{
    relationshipTables($db);
    $filters = relationshipFilters($filters);
    if (isset($filters['query'])) return iterator_count(relationshipScan($db, $filters));
    [$where, $args] = relationshipUniversalWhere($filters);
    $count = $db->prepare('SELECT COUNT(*) FROM relationship_records WHERE ' . $where);
    $count->execute($args);
    return (int) $count->fetchColumn() + count(relationshipLegacyMatching($db, $filters));
}

/**
 * How the matching records split between current and superseded, so totals from different tools can be reconciled:
 * totalRecords (list and export) = currentRecords (overview, coverage, graph) + supersededRecords.
 */
function relationshipRecordCounts(PDO $db, array $filters = []): array
{
    unset($filters['recordState']);
    $total = relationshipCount($db, $filters);
    $superseded = relationshipCount($db, $filters + ['recordState' => 'superseded']);
    $current = $total - $superseded;
    $status = relationshipFilters($filters)['publicationStatus'] ?? null;
    $archived = $status !== null ? ($status === 'archived' ? $current : 0)
        : relationshipCount($db, $filters + ['recordState' => 'current', 'publicationStatus' => 'archived']);
    return ['totalRecords' => $total, 'currentRecords' => $current, 'supersededRecords' => $superseded,
        'currentActive' => $current - $archived, 'currentArchived' => $archived];
}

/** A window of the merged, filtered order: by offset, or after a keyset id. */
function relationshipPage(PDO $db, array $filters, int $limit, int $offset = 0, ?string $after = null): array
{
    $limit = max(1, $limit);
    $skip = max(0, $offset);
    $items = [];
    $hasMore = false;
    foreach (relationshipScan($db, $filters, $after) as $row) {
        if ($skip > 0) { $skip--; continue; }
        if (count($items) === $limit) { $hasMore = true; break; }
        $items[] = $row;
    }
    return ['items' => $items, 'total' => relationshipCount($db, $filters), 'hasMore' => $hasMore];
}

/** Relationship records matching filters, paginated by offset. */
function relationshipList(PDO $db, array $filters, int $limit = 20, int $offset = 0): array
{
    $limit = max(1, min(RELATIONSHIP_LIST_MAX, $limit));
    $offset = max(0, $offset);
    $page = relationshipPage($db, $filters, $limit, $offset);
    return ['items' => $page['items'], 'total' => $page['total'], 'nextCursor' => $page['hasMore'] ? (string) ($offset + $limit) : null];
}

function relationshipForContent(PDO $db, string $type, string $id, ?string $status = null): array
{
    relationshipTables($db);
    $sql = 'SELECT * FROM relationship_records WHERE ((source_type = ? AND source_id = ?) OR (target_type = ? AND target_id = ?)) AND ' . RELATIONSHIP_CURRENT_SQL;
    $args = [$type, $id, $type, $id];
    if ($status !== null) { $sql .= ' AND publication_status = ?'; $args[] = $status; }
    $query = $db->prepare($sql . ' ORDER BY id');
    $query->execute($args);
    $universal = array_map('relationshipFromRow', $query->fetchAll(PDO::FETCH_ASSOC));
    $outgoing = [];
    $incoming = [];
    foreach ($universal as $row) {
        if ($row['sourceType'] === $type && $row['sourceId'] === $id) $outgoing[] = $row;
        if ($row['targetType'] === $type && $row['targetId'] === $id) $incoming[] = $row;
    }
    foreach (array_merge(relationshipLegacyHadith($db), relationshipLegacyAcademy($db)) as $row) {
        if ($status !== null && $row['publicationStatus'] !== $status) continue;
        if ($row['sourceType'] === $type && $row['sourceId'] === $id) $outgoing[] = $row;
        if ($row['targetType'] === $type && $row['targetId'] === $id) $incoming[] = $row;
    }
    return ['outgoing' => $outgoing, 'incoming' => $incoming];
}

function relationshipBetween(PDO $db, string $aType, string $aId, string $bType, string $bId): array
{
    relationshipTables($db);
    $query = $db->prepare('SELECT * FROM relationship_records WHERE
        ((source_type = ? AND source_id = ? AND target_type = ? AND target_id = ?)
        OR (source_type = ? AND source_id = ? AND target_type = ? AND target_id = ?)) AND ' . RELATIONSHIP_CURRENT_SQL);
    $query->execute([$aType, $aId, $bType, $bId, $bType, $bId, $aType, $aId]);
    $out = array_map('relationshipFromRow', $query->fetchAll(PDO::FETCH_ASSOC));
    foreach (array_merge(relationshipLegacyHadith($db), relationshipLegacyAcademy($db)) as $row) {
        $forward = $row['sourceType'] === $aType && $row['sourceId'] === $aId && $row['targetType'] === $bType && $row['targetId'] === $bId;
        $backward = $row['sourceType'] === $bType && $row['sourceId'] === $bId && $row['targetType'] === $aType && $row['targetId'] === $aId;
        if ($forward || $backward) $out[] = $row;
    }
    return $out;
}

/** All relationships touching one node, read through the indexes. */
function relationshipNeighbors(PDO $db, string $type, string $id, int $limit = 400): array
{
    relationshipTables($db);
    $query = $db->prepare('SELECT * FROM relationship_records WHERE
        ((source_type = ? AND source_id = ?) OR (target_type = ? AND target_id = ?)) AND ' . RELATIONSHIP_CURRENT_SQL . ' ORDER BY id LIMIT ?');
    $query->execute([$type, $id, $type, $id, max(1, min(1000, $limit))]);
    $out = array_map('relationshipFromRow', $query->fetchAll(PDO::FETCH_ASSOC));
    foreach (array_merge(relationshipLegacyHadith($db), relationshipLegacyAcademy($db)) as $row) {
        if (($row['sourceType'] === $type && $row['sourceId'] === $id) || ($row['targetType'] === $type && $row['targetId'] === $id)) $out[] = $row;
        if (count($out) >= $limit) break;
    }
    return $out;
}

/** A bounded breadth-first slice of the graph; never the whole network. */
function relationshipGraph(PDO $db, string $type, string $id, int $depth = 1, int $maxNodes = 50, int $maxEdges = 100): array
{
    $depth = max(0, min(4, $depth));
    $maxNodes = max(1, min(200, $maxNodes));
    $maxEdges = max(1, min(400, $maxEdges));
    $nodes = [['type' => $type, 'id' => $id, 'depth' => 0]];
    $seen = [$type . ':' . $id => true];
    $frontier = [[$type, $id]];
    $used = [];
    $edges = [];
    $truncated = false;
    for ($level = 1; $level <= $depth && $frontier !== []; $level++) {
        $next = [];
        foreach ($frontier as [$nodeType, $nodeId]) {
            foreach (relationshipNeighbors($db, $nodeType, $nodeId, $maxEdges * 2) as $edge) {
                $other = null;
                if ($edge['sourceType'] === $nodeType && $edge['sourceId'] === $nodeId) $other = ['type' => $edge['targetType'], 'id' => $edge['targetId']];
                elseif ($edge['targetType'] === $nodeType && $edge['targetId'] === $nodeId) $other = ['type' => $edge['sourceType'], 'id' => $edge['sourceId']];
                if ($other === null) continue;
                if (!isset($used[$edge['id']])) {
                    if (count($used) >= $maxEdges) { $truncated = true; break 2; }
                    $used[$edge['id']] = true;
                    $edges[] = $edge;
                }
                $key = $other['type'] . ':' . $other['id'];
                if (!isset($seen[$key])) {
                    if (count($nodes) >= $maxNodes) { $truncated = true; break 2; }
                    $seen[$key] = true;
                    $nodes[] = $other + ['depth' => $level];
                    $next[] = [$other['type'], $other['id']];
                }
            }
        }
        $frontier = $next;
    }
    return ['nodes' => $nodes, 'edges' => $edges, 'depth' => $depth,
        'limits' => ['maxNodes' => $maxNodes, 'maxEdges' => $maxEdges], 'truncated' => $truncated];
}

/** A shortest path within node/depth/length limits. */
function relationshipFindPath(PDO $db, string $fromType, string $fromId, string $toType, string $toId, int $maxDepth = 4, int $maxNodes = 200): array
{
    $maxDepth = max(1, min(6, $maxDepth));
    $maxNodes = max(2, min(500, $maxNodes));
    $goal = $toType . ':' . $toId;
    $start = $fromType . ':' . $fromId;
    $queue = [[$start, []]];
    $seen = [$start => true];
    while ($queue !== [] && count($seen) <= $maxNodes) {
        [$key, $path] = array_shift($queue);
        if ($key === $goal) return ['found' => true, 'path' => $path, 'length' => count($path)];
        if (count($path) >= $maxDepth) continue;
        [$type, $id] = explode(':', $key, 2);
        foreach (relationshipNeighbors($db, $type, $id, 200) as $edge) {
            $other = null;
            if ($edge['sourceType'] === $type && $edge['sourceId'] === $id) $other = $edge['targetType'] . ':' . $edge['targetId'];
            elseif ($edge['targetType'] === $type && $edge['targetId'] === $id) $other = $edge['sourceType'] . ':' . $edge['sourceId'];
            if ($other === null || isset($seen[$other])) continue;
            $seen[$other] = true;
            $queue[] = [$other, array_merge($path, [['from' => $key, 'relationshipId' => $edge['id'], 'to' => $other]])];
        }
    }
    return ['found' => false, 'path' => [], 'length' => null, 'limits' => ['maxDepth' => $maxDepth, 'maxNodes' => $maxNodes]];
}

/** Duplicate candidates: same logical pair, another relation type or another origin. */
function relationshipDuplicates(PDO $db): array
{
    $groups = [];
    foreach (relationshipAllCurrent($db) as $row) {
        $pair = [$row['sourceType'] . ':' . $row['sourceId'], $row['targetType'] . ':' . $row['targetId']];
        if ($row['direction'] === 'symmetric') sort($pair);
        $groups[implode('|', $pair)][] = $row;
    }
    $out = [];
    foreach ($groups as $pair => $rows) {
        $ids = array_column($rows, 'id');
        $types = array_column($rows, 'relationType');
        if (count($rows) > 1 && (count(array_unique($types)) > 1 || count(array_unique($ids)) < count($rows))) {
            $out[] = ['pair' => $pair, 'relationships' => array_map(static fn (array $r): array => ['id' => $r['id'], 'relationType' => $r['relationType'],
                'origin' => $r['origin'], 'publicationStatus' => $r['publicationStatus']], $rows),
                'reason' => count(array_unique($ids)) < count($rows) ? 'same id' : 'same pair under different relation types'];
        }
    }
    return $out;
}

function relationshipBroken(PDO $db): array
{
    $out = [];
    foreach (relationshipAllCurrent($db) as $row) {
        $source = catalogResolveOne($db, $row['sourceId'], $row['sourceType']);
        $target = catalogResolveOne($db, $row['targetId'], $row['targetType']);
        $problems = [];
        if (!$source['success']) $problems[] = 'source: ' . $source['code'];
        if (!$target['success']) $problems[] = 'target: ' . $target['code'];
        if ($source['success'] && $source['record']['contentRevision'] !== null && $row['sourceRevision'] !== null && $source['record']['contentRevision'] !== $row['sourceRevision']) $problems[] = 'source revision changed';
        if ($target['success'] && $target['record']['contentRevision'] !== null && $row['targetRevision'] !== null && $target['record']['contentRevision'] !== $row['targetRevision']) $problems[] = 'target revision changed';
        if ($problems === []) continue;
        $out[] = ['id' => $row['id'], 'problems' => $problems, 'origin' => $row['origin'],
            'relationType' => $row['relationType'], 'publicationStatus' => $row['publicationStatus'],
            'source' => ['type' => $row['sourceType'], 'id' => $row['sourceId'], 'resolved' => $source['success'],
                'code' => $source['success'] ? 'OK' : $source['code'], 'message' => $source['success'] ? null : ($source['message'] ?? null)],
            'target' => ['type' => $row['targetType'], 'id' => $row['targetId'], 'resolved' => $target['success'],
                'code' => $target['success'] ? 'OK' : $target['code'], 'message' => $target['success'] ? null : ($target['message'] ?? null)]];
    }
    return $out;
}

/**
 * Queue broken relationship targets for editorial follow-up. This never edits
 * the relationship itself; it only records that its target needs a decision.
 */
function relationshipBrokenQueue(PDO $db, array $context, ?string $confirmation = null): array
{
    relationshipTables($db);
    $broken = array_values(array_filter(relationshipBroken($db), static fn (array $row): bool => !$row['target']['resolved']));
    $existing = [];
    foreach ($db->query("SELECT payload FROM relationship_unresolved WHERE status = 'open'")->fetchAll(PDO::FETCH_COLUMN) as $payload) {
        $decoded = json_decode((string) $payload, true);
        if (is_array($decoded) && is_string($decoded['relationshipId'] ?? null)) $existing[$decoded['relationshipId']] = true;
    }
    $new = array_values(array_filter($broken, static fn (array $row): bool => !isset($existing[$row['id']])));
    $hash = catalogPayloadHash(array_map(static fn (array $row): string => $row['id'], $broken));
    if ($confirmation === null) {
        return ['success' => true, 'operation' => 'queue_broken', 'saved' => false, 'broken' => count($broken),
            'wouldQueue' => count($new), 'alreadyQueued' => count($broken) - count($new),
            'confirmation' => relationshipToken($db, (int) $context['keyId'], 'relationships', 'queue_broken', $hash),
            'expiresInSeconds' => RELATIONSHIP_TOKEN_TTL, 'items' => $broken];
    }
    if (($context['ownerConfirmed'] ?? false) !== true) throw new InvalidArgumentException('Explicit owner confirmation is required');
    $token = relationshipTokenCheck($db, $confirmation, (int) $context['keyId'], 'relationships', 'queue_broken', $hash);
    if (!$token['ok']) throw new InvalidArgumentException($token['code'] . ': ' . $token['message']);
    if ($token['replayed']) return ($token['result'] ?? []) + ['replayed' => true];
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach ($new as $row) {
            $db->prepare('INSERT INTO relationship_unresolved (payload, reason, import_id, status, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([catalogJson(['relationshipId' => $row['id'], 'source' => $row['source'], 'target' => $row['target'],
                    'relationType' => $row['relationType'], 'publicationStatus' => $row['publicationStatus']]),
                    'broken target ' . $row['target']['code'], null, 'open', time()]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    $out = ['success' => true, 'saved' => true, 'queued' => count($new), 'alreadyQueued' => count($broken) - count($new)];
    relationshipCacheClear($db);
    relationshipTokenUse($db, $confirmation, $out);
    return $out;
}

function relationshipStale(PDO $db): array
{
    return array_values(array_filter(relationshipBroken($db), static fn (array $row): bool => (bool) array_filter($row['problems'], static fn (string $p): bool => str_contains($p, 'revision'))));
}

function relationshipConflicts(PDO $db): array
{
    $out = [];
    foreach (relationshipAllCurrent($db) as $row) {
        $definition = relationshipType($row['relationType']);
        $problems = [];
        if ($definition === null) $problems[] = 'unknown relation type';
        elseif (!relationshipTypeAllows($row['relationType'], $row['sourceType'], $row['targetType'])) $problems[] = 'type does not allow this pair';
        if ($row['publicationStatus'] === 'published' && ($row['runtimeVerificationStatus'] === 'unresolved' || $row['blockers'] !== [])) $problems[] = 'published with unresolved blockers';
        if ($row['relationType'] === 'thematic' && ($row['confidenceLevel'] === 'verified' && $row['evidence'] !== [] && $row['publicationStatus'] === 'published')) $problems[] = 'thematic published as if it were direct evidence; review the type';
        if ($problems !== []) $out[] = ['id' => $row['id'], 'problems' => $problems];
    }
    return $out;
}

/** Confirmation token: bound to key, operation, payload hash and scope; expires. */
function relationshipToken(PDO $db, int $keyId, string $scope, string $operation, string $payloadHash): string
{
    relationshipTables($db);
    $expires = time() + RELATIONSHIP_TOKEN_TTL;
    $raw = 'rt2.' . $expires . '.' . bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO relationship_confirmations (token_hash, key_id, scope, operation, payload_hash, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([hash('sha256', $raw), $keyId, $scope, $operation, $payloadHash, $expires, time()]);
    return $raw;
}

/** @return array{ok: bool, code: string, message: string, replayed: bool, result: ?array} */
function relationshipTokenCheck(PDO $db, string $token, int $keyId, string $scope, string $operation, string $payloadHash): array
{
    relationshipTables($db);
    if (!is_string($token) || preg_match('/^rt2\.\d{9,12}\.[a-f0-9]{32}$/D', $token) !== 1) {
        return ['ok' => false, 'code' => 'TOKEN_INVALID', 'message' => 'Confirmation token is missing or malformed', 'replayed' => false, 'result' => null];
    }
    $row = $db->prepare('SELECT * FROM relationship_confirmations WHERE token_hash = ?');
    $row->execute([hash('sha256', $token)]);
    $confirmation = $row->fetch(PDO::FETCH_ASSOC);
    if ($confirmation === false) return ['ok' => false, 'code' => 'TOKEN_INVALID', 'message' => 'Confirmation token was not issued here', 'replayed' => false, 'result' => null];
    if ((int) $confirmation['key_id'] !== $keyId || $confirmation['scope'] !== $scope || $confirmation['operation'] !== $operation) {
        return ['ok' => false, 'code' => 'TOKEN_MISMATCH', 'message' => 'This token was issued for another key, scope or operation', 'replayed' => false, 'result' => null];
    }
    if (!hash_equals((string) $confirmation['payload_hash'], $payloadHash)) {
        return ['ok' => false, 'code' => 'TOKEN_PAYLOAD_MISMATCH', 'message' => 'The confirmed payload is not the previewed payload', 'replayed' => false, 'result' => null];
    }
    if ((int) $confirmation['expires_at'] < time()) return ['ok' => false, 'code' => 'TOKEN_EXPIRED', 'message' => 'The preview expired; preview again', 'replayed' => false, 'result' => null];
    if ($confirmation['used_at'] !== null) {
        return ['ok' => true, 'code' => 'TOKEN_REPLAY', 'message' => 'This payload was already committed', 'replayed' => true,
            'result' => json_decode((string) ($confirmation['result'] ?? 'null'), true) ?: null];
    }
    return ['ok' => true, 'code' => 'TOKEN_OK', 'message' => '', 'replayed' => false, 'result' => null];
}

function relationshipTokenUse(PDO $db, string $token, array $result): void
{
    $db->prepare('UPDATE relationship_confirmations SET used_at = ?, result = ? WHERE token_hash = ?')
        ->execute([time(), catalogJson($result), hash('sha256', $token)]);
}

/** Parse a `{schemaVersion:2, relationships:[...]}` payload. */
function relationshipPayloadRecords(array $payload): array
{
    if (array_diff(array_keys($payload), ['schemaVersion', 'relationships', 'operation']) !== [] || (int) ($payload['schemaVersion'] ?? 0) !== RELATIONSHIP_SCHEMA_VERSION
        || !is_array($payload['relationships'] ?? null) || !array_is_list($payload['relationships'])
        || count($payload['relationships']) < 1 || count($payload['relationships']) > RELATIONSHIP_MAX_BATCH) {
        throw new InvalidArgumentException('Invalid payload: schemaVersion 2 and 1-' . RELATIONSHIP_MAX_BATCH . ' relationships');
    }
    return $payload['relationships'];
}

/**
 * Validate a whole batch and classify every record. Saves nothing.
 *
 * @return array{valid: bool, results: list<array>, counts: array<string, int>}
 */
function relationshipValidateBatch(PDO $db, array $payload, string $operation = 'create'): array
{
    $records = relationshipPayloadRecords($payload);
    relationshipTables($db);
    $seen = [];
    $results = [];
    $counts = ['valid' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'duplicates' => 0, 'invalid' => 0,
        'unresolved' => 0, 'conflicts' => 0, 'blockedForPublication' => 0, 'warnings' => 0];
    // Legacy stores are small and indexed in memory; universal rows are queried by id/pair.
    $legacy = array_merge(relationshipLegacyHadith($db), relationshipLegacyAcademy($db));
    foreach ($records as $index => $record) {
        if (!is_array($record) || array_is_list($record)) {
            $results[] = ['index' => $index, 'id' => null, 'outcome' => 'invalid', 'errors' => [['code' => 'INVALID_RECORD', 'message' => 'object required']],
                'warnings' => [], 'blockers' => []];
            $counts['invalid']++;
            continue;
        }
        $isUpdate = ($record['operation'] ?? $operation) === 'update';
        $check = relationshipCheck($db, $record, $isUpdate);
        $normalized = $check['record'];
        $id = is_string($record['id'] ?? null) ? $record['id'] : relationshipExpectedId($normalized);
        $outcome = 'created';
        $duplicates = [];
        $existing = null;
        if ($check['errors'] !== []) {
            $outcome = 'invalid';
            $counts['invalid']++;
            foreach ($check['errors'] as $error) if (in_array($error['code'], ['UNRESOLVED_SOURCE', 'UNRESOLVED_TARGET'], true)) $counts['unresolved']++;
            if (array_filter($check['errors'], static fn (array $e): bool => $e['code'] === 'REVISION_MISMATCH')) $counts['conflicts']++;
        } else {
            if ($id !== null && isset($seen[$id])) {
                $check['errors'][] = ['code' => 'DUPLICATE_IN_BATCH', 'message' => 'same relationship as item ' . $seen[$id]];
                $outcome = 'duplicates';
                $counts['duplicates']++;
            }
            if ($id !== null) $seen[$id] ??= $index;
            if ($outcome !== 'duplicates' && $id !== null) $existing = relationshipRow($db, $id);
            // The legacy stores keep their own ids; the same link must be recognised by its pair, not only by the new id.
            if ($outcome !== 'duplicates') {
                foreach ($legacy as $other) {
                    if ($other['relationType'] !== $normalized['relationType']) continue;
                    $samePair = $other['sourceType'] === $normalized['sourceType'] && $other['sourceId'] === $normalized['sourceId']
                        && $other['targetType'] === $normalized['targetType'] && $other['targetId'] === $normalized['targetId'];
                    $reverse = $other['direction'] === 'symmetric' && $other['sourceType'] === $normalized['targetType']
                        && $other['sourceId'] === $normalized['targetId'] && $other['targetType'] === $normalized['sourceType'] && $other['targetId'] === $normalized['sourceId'];
                    if ($samePair || $reverse) {
                        $check['errors'][] = ['code' => 'DUPLICATE_LEGACY', 'message' => 'the same link already exists as ' . $other['sourceStore'] . ' relationship ' . $other['id']];
                        $outcome = 'duplicates';
                        $counts['duplicates']++;
                        break;
                    }
                }
            }
            if ($outcome !== 'duplicates' && $isUpdate && $existing === null) {
                $check['errors'][] = ['code' => 'NOT_FOUND', 'message' => 'there is no relationship with this id to update'];
                $outcome = 'invalid';
                $counts['invalid']++;
            }
            if ($outcome !== 'duplicates' && $existing !== null) {
                if ($existing['readOnly']) {
                    $check['errors'][] = ['code' => 'DUPLICATE_LEGACY', 'message' => 'the same link already exists as ' . $existing['sourceStore'] . ' relationship ' . $existing['id']];
                    $outcome = 'duplicates';
                    $counts['duplicates']++;
                } elseif (relationshipRemediationLock($db, (string) $id) === 'superseded') {
                    $check['errors'][] = ['code' => 'SUPERSEDED', 'message' => 'this relationship was replaced or retired; see its lineage'];
                    $outcome = 'conflicts';
                    $counts['conflicts']++;
                } elseif ($existing['publicationStatus'] === 'published') {
                    $check['errors'][] = ['code' => 'PUBLISHED_IMMUTABLE', 'message' => 'published relationships are not changed by MCP; a person creates a revision in the dashboard'];
                    $outcome = 'conflicts';
                    $counts['conflicts']++;
                } else {
                    $same = relationshipComparable($normalized) === relationshipComparable($existing);
                    if ($isUpdate) {
                        // An update proposal is not a duplicate of its own target.
                        if (!is_int($record['expectedRevision'] ?? null)) {
                            $check['errors'][] = ['code' => 'MISSING_REVISION', 'message' => 'expectedRevision is required to change this relationship'];
                            $outcome = 'invalid';
                            $counts['invalid']++;
                        } elseif ((int) $record['expectedRevision'] !== $existing['revision']) {
                            $check['errors'][] = ['code' => 'REVISION_MISMATCH', 'message' => 'the relationship is at revision ' . $existing['revision'] . ', not ' . (int) $record['expectedRevision']];
                            $outcome = 'conflicts';
                            $counts['conflicts']++;
                        } else {
                            $outcome = $same ? 'unchanged' : 'updated';
                            $counts[$outcome]++;
                        }
                    } elseif ($same) {
                        $outcome = 'unchanged';
                        $counts['unchanged']++;
                    } elseif (!is_int($record['expectedRevision'] ?? null)) {
                        $check['errors'][] = ['code' => 'MISSING_REVISION', 'message' => 'expectedRevision is required to change this relationship'];
                        $outcome = 'invalid';
                        $counts['invalid']++;
                    } elseif ((int) $record['expectedRevision'] !== $existing['revision']) {
                        $check['errors'][] = ['code' => 'REVISION_MISMATCH', 'message' => 'the relationship is at revision ' . $existing['revision'] . ', not ' . (int) $record['expectedRevision']];
                        $outcome = 'conflicts';
                        $counts['conflicts']++;
                    } else {
                        $outcome = 'updated';
                        $counts['updated']++;
                    }
                }
            } elseif ($outcome === 'created') {
                $counts['created']++;
            }
            // The same pair under another type is legitimate, but it is reported so nobody saves a twin by accident.
            $pairQuery = $db->prepare('SELECT * FROM relationship_records WHERE
                (source_type = ? AND source_id = ? AND target_type = ? AND target_id = ?)
                OR (source_type = ? AND source_id = ? AND target_type = ? AND target_id = ?) ORDER BY id LIMIT 20');
            $pairQuery->execute([$normalized['sourceType'], $normalized['sourceId'], $normalized['targetType'], $normalized['targetId'],
                $normalized['targetType'], $normalized['targetId'], $normalized['sourceType'], $normalized['sourceId']]);
            $pairRows = array_map('relationshipFromRow', $pairQuery->fetchAll(PDO::FETCH_ASSOC));
            foreach (array_merge($pairRows, $legacy) as $other) {
                if ($other['id'] === $id || $other['relationType'] === $normalized['relationType']) continue;
                $samePair = $other['sourceType'] === $normalized['sourceType'] && $other['sourceId'] === $normalized['sourceId']
                    && $other['targetType'] === $normalized['targetType'] && $other['targetId'] === $normalized['targetId'];
                $reverse = $other['sourceType'] === $normalized['targetType'] && $other['sourceId'] === $normalized['targetId']
                    && $other['targetType'] === $normalized['sourceType'] && $other['targetId'] === $normalized['sourceId'];
                if ($samePair || ($reverse && $other['direction'] === 'symmetric')) $duplicates[] = $other['id'];
            }
            if ($duplicates !== []) $check['warnings'][] = 'the same pair is already linked by ' . implode(', ', array_slice($duplicates, 0, 5));
            if ($check['blockers'] !== []) $counts['blockedForPublication']++;
            if ($check['warnings'] !== []) $counts['warnings']++;
        }
        if ($check['errors'] === []) $counts['valid']++;
        $results[] = ['index' => $index, 'id' => $id, 'outcome' => $outcome, 'errors' => $check['errors'],
            'warnings' => $check['warnings'], 'blockers' => $check['blockers'], 'record' => $normalized,
            'currentRevision' => $existing['revision'] ?? null];
    }
    $valid = array_filter($results, static fn (array $r): bool => $r['errors'] !== []) === [];
    return ['valid' => $valid && $counts['invalid'] === 0 && $counts['conflicts'] === 0, 'results' => $results, 'counts' => $counts,
        'operation' => $operation, 'note' => 'Publication blockers are not save errors: a draft may exist before its target is published. Saving a draft is not a scholarly approval.'];
}

function relationshipComparable(array $record): array
{
    return array_intersect_key($record, array_flip(['sourceType', 'sourceId', 'sourceRevision', 'targetType', 'targetId', 'targetRevision',
        'relationType', 'direction', 'description', 'evidence', 'references', 'topics', 'confidenceLevel', 'priority', 'displayMode', 'displayOrder']));
}

function relationshipStore(PDO $db, array $record, string $actor, bool $isUpdate, ?string $importId = null): array
{
    $id = $record['id'] ?? relationshipExpectedId($record);
    $now = time();
    $existing = relationshipRow($db, (string) $id);
    $revision = $existing === null ? 1 : $existing['revision'] + 1;
    if ($existing === null) {
        $db->prepare('INSERT INTO relationship_records (id, schema_version, source_type, source_id, source_revision, target_type, target_id, target_revision,
            relation_type, direction, description_ar, description_en, evidence, references_json, topics, origin, confidence_level, priority,
            display_mode, display_order, editorial_status, scientific_review_status, rights_status, publication_status,
            runtime_verification_status, blockers, import_id, created_at, updated_at, revision, created_by, updated_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, RELATIONSHIP_SCHEMA_VERSION, $record['sourceType'], $record['sourceId'], $record['sourceRevision'],
                $record['targetType'], $record['targetId'], $record['targetRevision'], $record['relationType'], $record['direction'],
                $record['description']['ar'], $record['description']['en'], catalogJson($record['evidence']), catalogJson($record['references']),
                catalogJson($record['topics']), $record['origin'] ?? 'mcp', $record['confidenceLevel'], $record['priority'],
                $record['displayMode'], $record['displayOrder'], 'draft', 'not_reviewed', null, 'draft', 'unverified', '[]',
                $importId, $now, $now, 1, $actor, $actor]);
        $revision = 1;
    } else {
        $db->prepare('UPDATE relationship_records SET source_revision = ?, target_revision = ?, description_ar = ?, description_en = ?,
            evidence = ?, references_json = ?, topics = ?, confidence_level = ?, priority = ?, display_mode = ?, display_order = ?,
            updated_at = ?, revision = ?, updated_by = ? WHERE id = ?')
            ->execute([$record['sourceRevision'], $record['targetRevision'], $record['description']['ar'], $record['description']['en'],
                catalogJson($record['evidence']), catalogJson($record['references']), catalogJson($record['topics']), $record['confidenceLevel'],
                $record['priority'], $record['displayMode'], $record['displayOrder'], $now, $revision, $actor, $id]);
    }
    $saved = relationshipRow($db, (string) $id);
    $db->prepare('INSERT INTO relationship_revisions (relationship_id, revision, body, actor, at, reason) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, $revision, catalogJson($saved), $actor, $now, $isUpdate ? 'draft update' : 'draft create']);
    relationshipCacheClear($db);
    return $saved;
}

/**
 * Preview or commit. Nothing is written without a valid preview token.
 *
 * @param array{actor: string, keyId: int, scope: string, ownerConfirmed: bool, importId?: ?string} $context
 */
function relationshipRun(PDO $db, array $payload, string $operation, array $context, ?string $confirmation = null): array
{
    relationshipTables($db);
    $hash = catalogPayloadHash($payload);
    $validation = relationshipValidateBatch($db, $payload, $operation);
    if ($confirmation === null) {
        $token = relationshipToken($db, $context['keyId'], $context['scope'], $operation, $hash);
        return ['success' => true, 'operation' => $operation, 'schemaVersion' => RELATIONSHIP_SCHEMA_VERSION, 'saved' => false,
            'published' => false, 'confirmationRequired' => true, 'confirmation' => $token, 'expiresInSeconds' => RELATIONSHIP_TOKEN_TTL,
            'valid' => $validation['valid'], 'counts' => $validation['counts'], 'results' => $validation['results'],
            'warnings' => $validation['valid'] ? [] : ['Some records are invalid; fix them and preview again.'],
            'note' => 'Nothing was saved. Show the owner this preview, then commit with the token and ownerConfirmed=true.'];
    }
    if (($context['ownerConfirmed'] ?? false) !== true) {
        throw new InvalidArgumentException('Explicit owner confirmation is required before saving drafts');
    }
    $token = relationshipTokenCheck($db, $confirmation, (int) $context['keyId'], (string) $context['scope'], $operation, $hash);
    if (!$token['ok']) throw new InvalidArgumentException($token['code'] . ': ' . $token['message']);
    if ($token['replayed']) {
        return ($token['result'] ?? []) + ['replayed' => true, 'success' => true];
    }
    if (!$validation['valid']) {
        throw new InvalidArgumentException('The batch is not valid; nothing was saved. Preview again after fixing the errors.');
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $duplicates = 0;
        $saved = [];
        foreach ($validation['results'] as $result) {
            if (in_array($result['outcome'], ['invalid', 'conflicts'], true)) {
                throw new InvalidArgumentException('Item ' . $result['index'] . ' is ' . $result['outcome'] . '; nothing was saved.');
            }
            if ($result['outcome'] === 'duplicates') { $duplicates++; continue; }
            if ($result['outcome'] === 'unchanged') { $unchanged++; continue; }
            $saved[] = relationshipStore($db, $result['record'], $context['actor'], $result['outcome'] === 'updated', $context['importId'] ?? null);
            if ($result['outcome'] === 'updated') $updated++; else $created++;
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    if (function_exists('audit')) audit($db, (string) $context['actor'], 'relationship_draft_save', 'relationships',
        $operation . ': ' . $created . ' created, ' . $updated . ' updated');
    $out = ['success' => true, 'operation' => $operation, 'schemaVersion' => RELATIONSHIP_SCHEMA_VERSION, 'saved' => true,
        'published' => false, 'created' => $created, 'updated' => $updated, 'unchanged' => $unchanged, 'duplicates' => $duplicates,
        'confirmationUsed' => true, 'relationships' => $saved,
        'note' => 'Saved as drafts. Publication is a separate human action in the dashboard.'];
    relationshipTokenUse($db, $confirmation, $out);
    return $out;
}

/**
 * A human scientific-review decision on a universal draft. It never publishes.
 * Legacy hadith/academy reviews stay in their own dashboards.
 */
function relationshipReview(PDO $db, string $id, string $decision, string $note, string $reviewer, int $expectedRevision): array
{
    relationshipTables($db);
    $allowed = ['approved', 'changes_requested', 'rejected'];
    if (!in_array($decision, $allowed, true)) throw new InvalidArgumentException('review decision must be approved, changes_requested or rejected');
    if (mb_strlen($note) > 2000) throw new InvalidArgumentException('review note is too long');
    $row = relationshipRow($db, $id);
    if ($row === null) throw new InvalidArgumentException('relationship not found');
    if ($row['readOnly']) throw new InvalidArgumentException('legacy relationships are reviewed in their own section');
    if ($row['publicationStatus'] === 'published') throw new InvalidArgumentException('a published relationship needs the publication revision workflow');
    if (relationshipRemediationLock($db, $id) === 'superseded') throw new InvalidArgumentException('SUPERSEDED: this relationship was replaced or retired');
    if ($row['revision'] !== $expectedRevision) throw new InvalidArgumentException('the relationship changed; refresh before reviewing');
    if ($decision === 'approved' && $row['blockers'] !== []) throw new InvalidArgumentException('cannot approve with publication blockers: ' . implode('; ', $row['blockers']));
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare('UPDATE relationship_records SET scientific_review_status = ?, editorial_status = ?, revision = revision + 1, updated_at = ?, updated_by = ? WHERE id = ?')
            ->execute([$decision === 'approved' ? 'approved' : ($decision === 'rejected' ? 'rejected' : 'changes_requested'),
                $decision, time(), $reviewer, $id]);
        $db->prepare('INSERT INTO relationship_reviews (relationship_id, revision, decision, note, reviewer, at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $expectedRevision, $decision, $note, $reviewer, time()]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    if (function_exists('audit')) audit($db, $reviewer, 'relationship_review_' . $decision, 'relationships', $id);
    relationshipCacheClear($db);
    return ['id' => $id, 'decision' => $decision, 'revision' => $expectedRevision + 1, 'reviewedRevision' => $expectedRevision];
}

/** The review history of one relationship. */
function relationshipReviews(PDO $db, string $id): array
{
    relationshipTables($db);
    $rows = $db->prepare('SELECT revision, decision, note, reviewer, at FROM relationship_reviews WHERE relationship_id = ? ORDER BY id DESC');
    $rows->execute([$id]);
    return $rows->fetchAll(PDO::FETCH_ASSOC);
}

/** Archive drafts only; published relationships need the human publication workflow. */
function relationshipArchive(PDO $db, array $payload, string $operation, array $context, ?string $confirmation = null): array
{
    relationshipTables($db);
    $items = $payload['relationships'] ?? null;
    if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > RELATIONSHIP_MAX_BATCH) {
        throw new InvalidArgumentException('relationships: 1-' . RELATIONSHIP_MAX_BATCH . ' items');
    }
    $hash = catalogPayloadHash($payload);
    $results = [];
    foreach ($items as $index => $item) {
        $id = is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : null;
        $current = $id !== null ? relationshipRow($db, $id) : null;
        if ($current === null) { $results[] = ['index' => $index, 'id' => $id, 'outcome' => 'invalid', 'errors' => [['code' => 'NOT_FOUND', 'message' => 'relationship not found']]]; continue; }
        if ($current['readOnly']) { $results[] = ['index' => $index, 'id' => $id, 'outcome' => 'conflicts', 'errors' => [['code' => 'LEGACY_READ_ONLY', 'message' => 'legacy relationships are archived in their own store']]]; continue; }
        if ($current['publicationStatus'] === 'published') { $results[] = ['index' => $index, 'id' => $id, 'outcome' => 'conflicts', 'errors' => [['code' => 'PUBLISHED_IMMUTABLE', 'message' => 'withdrawing a published relationship is a human step']]]; continue; }
        $lock = relationshipRemediationLock($db, (string) $id);
        if ($lock !== null) { $results[] = ['index' => $index, 'id' => $id, 'outcome' => 'conflicts', 'errors' => [['code' => strtoupper($lock), 'message' => 'this relationship belongs to a replacement; use the remediation preview or its rollback']]]; continue; }
        if (!is_int($item['expectedRevision'] ?? null) || (int) $item['expectedRevision'] !== $current['revision']) {
            $results[] = ['index' => $index, 'id' => $id, 'outcome' => 'conflicts', 'errors' => [['code' => 'REVISION_MISMATCH', 'message' => 'expectedRevision must match revision ' . $current['revision']]]]; continue;
        }
        $results[] = ['index' => $index, 'id' => $id, 'outcome' => 'archived', 'errors' => [], 'currentRevision' => $current['revision']];
    }
    $valid = array_filter($results, static fn (array $r): bool => $r['errors'] !== []) === [];
    if ($confirmation === null) {
        return ['success' => true, 'operation' => $operation, 'saved' => false, 'valid' => $valid, 'results' => $results,
            'confirmation' => relationshipToken($db, (int) $context['keyId'], (string) $context['scope'], $operation, $hash),
            'expiresInSeconds' => RELATIONSHIP_TOKEN_TTL, 'note' => 'Nothing was archived.'];
    }
    if (($context['ownerConfirmed'] ?? false) !== true) throw new InvalidArgumentException('Explicit owner confirmation is required');
    $token = relationshipTokenCheck($db, $confirmation, (int) $context['keyId'], (string) $context['scope'], $operation, $hash);
    if (!$token['ok']) throw new InvalidArgumentException($token['code'] . ': ' . $token['message']);
    if ($token['replayed']) return ($token['result'] ?? []) + ['replayed' => true];
    if (!$valid) throw new InvalidArgumentException('The batch is not valid; nothing was archived.');
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach ($results as $result) {
            $row = relationshipRow($db, (string) $result['id']);
            $db->prepare("UPDATE relationship_records SET publication_status = 'archived', editorial_status = 'archived', revision = revision + 1, updated_at = ?, updated_by = ? WHERE id = ?")
                ->execute([time(), $context['actor'], $result['id']]);
            $db->prepare('INSERT INTO relationship_revisions (relationship_id, revision, body, actor, at, reason) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$result['id'], $row['revision'] + 1, catalogJson(['publicationStatus' => 'archived'] + $row), $context['actor'], time(), 'archive draft']);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    $out = ['success' => true, 'operation' => $operation, 'saved' => true, 'published' => false, 'archived' => count($results), 'results' => $results];
    relationshipCacheClear($db);
    relationshipTokenUse($db, $confirmation, $out);
    return $out;
}

/** A record is public only when it is published AND both ends are published. */
function relationshipPublic(PDO $db, string $type, string $id): array
{
    $out = [];
    foreach (relationshipForContent($db, $type, $id, 'published') as $side => $rows) {
        foreach ($rows as $row) {
            $otherType = $side === 'outgoing' ? $row['targetType'] : $row['sourceType'];
            $otherId = $side === 'outgoing' ? $row['targetId'] : $row['sourceId'];
            $other = catalogResolveOne($db, $otherId, $otherType, null, true);
            if ($other['success']) $out[] = $row + ['neighbor' => ['type' => $otherType, 'id' => $otherId, 'record' => $other['record']]];
        }
    }
    return $out;
}
