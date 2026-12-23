<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/relationships-v2.php';
require_once __DIR__ . '/relationships-export.php';
require_once __DIR__ . '/topics.php';
require_once __DIR__ . '/catalog-import.php';
require_once __DIR__ . '/catalog-drive-import.php';
require_once __DIR__ . '/graph-analysis.php';
require_once __DIR__ . '/relationship-remediation.php';
require_once __DIR__ . '/lessons-agent.php';

/*
 * MCP tools for the universal content catalog, the knowledge graph, the
 * topics taxonomy and the import/export center.
 *
 * Reads are open to every connector key. Writes create DRAFTS only: no tool
 * publishes, approves, withdraws or changes a source text. A write needs a
 * preview token bound to the key and payload, and explicit owner confirmation.
 */

const CATALOG_RESPONSE_MAX = 262144;

/** A draft store lesson, for a key with the lesson-store grant only. Drafts are never catalog records. */
function catalogAgentDraftLesson(PDO $db, array $args, bool $draftAccess): ?array
{
    if (!$draftAccess) return null;
    $reference = (string) ($args['id'] ?? $args['reference'] ?? '');
    $type = $args['contentType'] ?? null;
    if (str_starts_with($reference, 'journey_lesson:')) { $reference = substr($reference, strlen('journey_lesson:')); $type = 'journey_lesson'; }
    if ($type !== 'journey_lesson') return null;
    require_once __DIR__ . '/catalog-text.php';
    $lessonId = catalogLessonStoreId($reference);
    $read = $lessonId === null ? null : lessonRead($db, $lessonId, 'draft');
    return $read === null ? null : catalogJourneyLessonRecord($read, false);
}

function catalogAgentFail(string $message): never
{
    if (class_exists('AgentError')) throw new AgentError($message);
    throw new InvalidArgumentException($message);
}

/** Status values that decide nothing; every other value of these fields is a person's decision. */
const CATALOG_UNDECIDED = [
    'publicationStatus' => ['draft', 'pending_review'],
    'scientificReviewStatus' => ['not_reviewed', 'pending', 'in_review'],
    'linguisticReviewStatus' => ['not_reviewed', 'pending', 'in_review'],
    'rightsStatus' => ['unknown', 'pending', 'not_reviewed', 'in_review'],
    'reviewStatus' => ['proposed', 'pending'],
];

/**
 * The restricted connector prepares and a person decides: metadata or a topic that arrives already approved, rejected,
 * published or cleared is refused as a whole, at the preview too. An unchanged topic saves nothing, so it passes.
 *
 * @param list<mixed> $records catalog metadata records
 * @param list<array{record: mixed, outcome: string}> $topics results of topicsValidateBatch
 */
function catalogRefuseDecisions(array $records, array $topics = []): void
{
    foreach ($topics as $topic) if (($topic['outcome'] ?? '') !== 'unchanged') $records[] = $topic['record'] ?? null;
    $found = [];
    foreach ($records as $record) {
        if (!is_array($record)) continue;
        foreach (CATALOG_UNDECIDED as $field => $undecided) {
            if (!isset($record[$field]) || in_array($record[$field], $undecided, true)) continue;
            $id = $record['originalId'] ?? $record['id'] ?? '?';
            $found[] = (is_string($id) ? mb_substr($id, 0, 80) : '?') . '.' . $field;
        }
    }
    if ($found === []) return;
    catalogAgentFail('DECISION_NOT_ALLOWED: approval, publication and rights are decided by a person in the dashboard. Leave these fields out: '
        . implode(', ', array_slice($found, 0, 10)) . (count($found) > 10 ? ' and ' . (count($found) - 10) . ' more' : '') . '. Nothing was saved.');
}

function catalogAgentTools(): array
{
    $schema = static fn (array $props, array $required = []): array => ['type' => 'object', 'properties' => $props ?: new stdClass(),
        'required' => $required, 'additionalProperties' => false];
    $read = ['readOnlyHint' => true];
    $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
    $type = ['type' => 'string', 'enum' => array_keys(catalogTypes())];
    $window = ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2000], 'offset' => ['type' => 'integer', 'minimum' => 0]];
    $paging = ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => CATALOG_LIST_MAX],
        'offset' => ['type' => 'integer', 'minimum' => 0], 'cursor' => ['type' => 'string', 'maxLength' => 32]];
    $confirmation = ['type' => 'string', 'pattern' => '^rt2\\.[0-9]{9,12}\\.[a-f0-9]{32}$'];
    $remediationToken = ['type' => 'string', 'pattern' => '^rm1\\.[0-9]{9,12}\\.[a-f0-9]{32}$'];
    $idempotency = ['type' => 'string', 'minLength' => 8, 'maxLength' => 100, 'pattern' => '^[A-Za-z0-9][A-Za-z0-9_.:-]{7,99}$'];
    $relRecord = ['type' => 'object', 'description' => 'sourceType, sourceId, targetType, targetId, relationType, direction, description{ar,en}, evidence[{sourceId,reference,note{ar,en}}], references, topics. id is derived. No publication fields.'];
    $relPayload = ['type' => 'object', 'required' => ['schemaVersion', 'relationships'], 'additionalProperties' => false, 'properties' => [
        'schemaVersion' => ['type' => 'integer', 'enum' => [RELATIONSHIP_SCHEMA_VERSION]],
        'relationships' => ['type' => 'array', 'minItems' => 1, 'maxItems' => RELATIONSHIP_MAX_BATCH, 'items' => $relRecord]]];
    $cron = ['type' => 'string', 'description' => 'One of the content-reference forms: "2:255", "2:255-257", "ar-tafsir-ibn-kathir:2:255", a hadith stable id, "<section>/<episode>", an academy lesson id, or a canonical id "<type>:<id>".'];
    return [
        ['name' => 'catalog_overview', 'description' => 'Counts of the whole catalog: content types, sections, publication states and review states. Read-only.',
            'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'catalog_list_types', 'description' => 'Every supported content type with its owning store, hierarchy, section and whether a package may define it. Start here.',
            'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'catalog_list_sections', 'description' => 'The catalog sections and their content types.',
            'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'catalog_list_items', 'description' => 'List catalog summaries with filters and pagination (max 50 per page, follow nextCursor). Full text is never included here.',
            'inputSchema' => $schema(['contentType' => $type, 'sectionId' => ['type' => 'string', 'maxLength' => 80],
                'publicationStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES],
                'scientificReviewStatus' => ['type' => 'string', 'enum' => CATALOG_REVIEW_STATUSES], 'parentId' => ['type' => 'string', 'maxLength' => 200],
                'language' => ['type' => 'string', 'enum' => ['ar', 'en']], 'media' => ['type' => 'string', 'enum' => ['audio', 'video', 'subtitle']],
                'difficulty' => ['type' => 'string', 'enum' => CATALOG_DIFFICULTY_LEVELS], 'query' => ['type' => 'string', 'maxLength' => 120]] + $paging),
            'annotations' => $read],
        ['name' => 'catalog_search', 'description' => 'Search every section in Arabic and English (diacritics and letter variants are folded for matching only). Filters by title/text/topic/keyword, type, section, language, publication, review, media, duration, difficulty and parent. Text is never changed.',
            'inputSchema' => $schema(['query' => ['type' => 'string', 'maxLength' => 120], 'contentType' => $type, 'sectionId' => ['type' => 'string', 'maxLength' => 80],
                'publicationStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES],
                'scientificReviewStatus' => ['type' => 'string', 'enum' => CATALOG_REVIEW_STATUSES],
                'language' => ['type' => 'string', 'enum' => ['ar', 'en']], 'media' => ['type' => 'string', 'enum' => ['audio', 'video', 'subtitle']],
                'maxDuration' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000],
                'difficulty' => ['type' => 'string', 'enum' => CATALOG_DIFFICULTY_LEVELS], 'parentId' => ['type' => 'string', 'maxLength' => 200]] + $paging),
            'annotations' => $read],
        ['name' => 'catalog_get_item', 'description' => 'One catalog record. Set includeText=true only when the original Arabic/English text is needed; the text comes from the owning store and is never generated.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 200], 'contentType' => $type, 'includeText' => ['type' => 'boolean'],
                'lessonVersion' => ['type' => 'integer', 'minimum' => 1, 'description' => 'journey_lesson only: a stored version. Anything but the live version needs a lesson-store grant.'],
                'view' => ['type' => 'string', 'enum' => ['published', 'draft'], 'description' => 'journey_lesson, ramadan_session and tafsir_journey_unit: "draft" reads the latest store draft and needs a lesson-store grant.']], ['id']), 'annotations' => $read],
        ['name' => 'catalog_get_items', 'description' => 'Resolve up to 50 records in one call. Returns missing ids separately; never invents a record.',
            'inputSchema' => $schema(['ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => CATALOG_BATCH_MAX, 'items' => ['type' => 'string', 'maxLength' => 200]],
                'contentType' => $type, 'includeText' => ['type' => 'boolean']], ['ids']), 'annotations' => $read],
        ['name' => 'catalog_get_children', 'description' => 'The children of a record (lessons of a track, episodes of a season, hadiths of a chapter…).',
            'inputSchema' => $schema(['parentId' => ['type' => 'string', 'maxLength' => 200], 'contentType' => $type] + $paging, ['parentId']), 'annotations' => $read],
        ['name' => 'catalog_resolve_id', 'description' => 'Resolve one id or legacy reference to a canonical catalog record. Codes: NOT_FOUND, AMBIGUOUS, UNPUBLISHED, UNSUPPORTED_TYPE, REVISION_MISMATCH, UNRESOLVED.',
            'inputSchema' => $schema(['reference' => $cron, 'contentType' => $type, 'revision' => ['type' => 'integer', 'minimum' => 0],
                'requirePublished' => ['type' => 'boolean']], ['reference']), 'annotations' => $read],
        ['name' => 'catalog_resolve_ids', 'description' => 'Resolve up to 50 ids in one call, each with its own code.',
            'inputSchema' => $schema(['references' => ['type' => 'array', 'minItems' => 1, 'maxItems' => CATALOG_BATCH_MAX, 'items' => ['type' => 'string', 'maxLength' => 200]],
                'contentType' => $type, 'requirePublished' => ['type' => 'boolean']], ['references']), 'annotations' => $read],
        ['name' => 'catalog_find_by_reference', 'description' => 'Find content by a natural reference: Quran verse/range, tafsir, hadith stable id, book, episode number or lesson id.',
            'inputSchema' => $schema(['reference' => $cron, 'kind' => ['type' => 'string', 'enum' => ['quran', 'tafsir', 'hadith', 'episode', 'lesson']]], ['reference']), 'annotations' => $read],
        ['name' => 'catalog_list_unresolved', 'description' => 'References queued as unresolved during imports. No placeholder record was created.',
            'inputSchema' => $schema(['status' => ['type' => 'string', 'enum' => ['open', 'resolved', 'rejected', 'rolled_back']], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200]]), 'annotations' => $read],
        ['name' => 'catalog_validate_reference', 'description' => 'Check one reference: grammar, existence, publication state and revision. Nothing is written.',
            'inputSchema' => $schema(['reference' => $cron, 'contentType' => $type, 'revision' => ['type' => 'integer', 'minimum' => 0],
                'requirePublished' => ['type' => 'boolean']], ['reference']), 'annotations' => $read],
        ['name' => 'catalog_validate_references', 'description' => 'Check up to 50 references in one call.',
            'inputSchema' => $schema(['references' => ['type' => 'array', 'minItems' => 1, 'maxItems' => CATALOG_BATCH_MAX, 'items' => ['type' => 'string', 'maxLength' => 200]],
                'contentType' => $type, 'requirePublished' => ['type' => 'boolean']], ['references']), 'annotations' => $read],
        ['name' => 'catalog_validate_metadata', 'description' => 'Validate descriptive metadata (title, topics, durations, reviews…) without saving. The original text is not an editable field.',
            'inputSchema' => $schema(['updates' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => ['type' => 'object']]], ['updates']), 'annotations' => $read],
        ['name' => 'catalog_preview_metadata_updates', 'description' => 'Preview metadata changes and get a confirmation token. Nothing is saved.',
            'inputSchema' => $schema(['updates' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => ['type' => 'object']]], ['updates']), 'annotations' => $read],
        ['name' => 'catalog_commit_metadata_updates', 'description' => 'Save exactly the previewed metadata changes as catalog metadata, all or nothing, with ownerConfirmed=true. It cannot change source text or publish.',
            'inputSchema' => $schema(['updates' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => ['type' => 'object']],
                'confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['updates', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'catalog_preview_import', 'description' => 'Validate a content/relationship package and preview every outcome (accepted, duplicate, unresolved, invalid) plus a confirmation token. Nothing is saved.',
            'inputSchema' => $schema(['package' => ['type' => 'object']], ['package']), 'annotations' => $read],
        ['name' => 'catalog_commit_import', 'description' => 'Import exactly the previewed package as drafts, all or nothing. Existing relationships and legacy records are matched, not duplicated. Needs the token and ownerConfirmed=true. Never publishes.',
            'inputSchema' => $schema(['package' => ['type' => 'object'], 'confirmation' => $confirmation,
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['package', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'catalog_export', 'description' => 'Export catalog, relationships and topics as a re-importable package. Read-only.',
            'inputSchema' => $schema(['contentType' => $type, 'sectionId' => ['type' => 'string', 'maxLength' => 80],
                'publicationStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES],
                'relationshipType' => ['type' => 'string', 'enum' => array_keys(relationshipTypes())],
                'relationshipStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2000]]), 'annotations' => $read],
        ['name' => 'catalog_import_status', 'description' => 'Recent imports with counts and state.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'catalog_drive_status', 'description' => 'Whether the existing read-only Google Drive connection is configured for Knowledge Graph package import.',
            'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'catalog_drive_inventory', 'description' => 'List a Drive folder tree (names, ids, MIME types and sizes only) before reading a package.',
            'inputSchema' => $schema(['folder' => ['type' => 'string', 'maxLength' => 512]], ['folder']), 'annotations' => $read],
        ['name' => 'catalog_drive_preview_import', 'description' => 'Read JSON files and Google Docs containing JSON from a Drive folder, validate the package and preview it. Nothing is saved.',
            'inputSchema' => $schema(['folder' => ['type' => 'string', 'maxLength' => 512]], ['folder']), 'annotations' => $read],
        ['name' => 'catalog_drive_commit_import', 'description' => 'Commit exactly the previewed Drive package as drafts with the preview token and ownerConfirmed=true. Drive is read-only; nothing is written back.',
            'inputSchema' => $schema(['folder' => ['type' => 'string', 'maxLength' => 512], 'confirmation' => $confirmation,
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['folder', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'catalog_get_revisions', 'description' => 'Metadata revisions of one record, next to the source content revision.',
            'inputSchema' => $schema(['contentType' => $type, 'originalId' => ['type' => 'string', 'maxLength' => 200]], ['contentType', 'originalId']), 'annotations' => $read],
        ['name' => 'catalog_get_coverage', 'description' => 'Per-section coverage: total, reviewed, with relationships, with draft proposals, unresolved references. Every ratio includes numerator and denominator.',
            'inputSchema' => $schema([]), 'annotations' => $read],
        // Eghtanem Waqtak content-pool reads.
        ['name' => 'catalog_get_eligible_content', 'description' => 'Published, publicly eligible content matching an available time, language, topic, difficulty and mode. Drafts are excluded unless includeDrafts=true is explicitly requested for preparation.',
            'inputSchema' => $schema(['availableMinutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 600],
                'mode' => ['type' => 'string', 'enum' => ['reading', 'listening', 'watching', 'activity', 'quiz', 'flashcard', 'any']],
                'language' => ['type' => 'string', 'enum' => ['ar', 'en']], 'topic' => ['type' => 'string', 'maxLength' => 80],
                'difficulty' => ['type' => 'string', 'enum' => CATALOG_DIFFICULTY_LEVELS],
                'contentType' => $type, 'includeDrafts' => ['type' => 'boolean']] + $paging), 'annotations' => $read],
        ['name' => 'catalog_search_by_duration', 'description' => 'Published content whose known reading/audio/video duration fits a maximum, with the basis of each duration.',
            'inputSchema' => $schema(['maxMinutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 600],
                'basis' => ['type' => 'string', 'enum' => ['reading', 'audio', 'video', 'any']], 'language' => ['type' => 'string', 'enum' => ['ar', 'en']],
                'contentType' => $type] + $paging, ['maxMinutes']), 'annotations' => $read],
        ['name' => 'catalog_search_by_topic', 'description' => 'Published content mapped to a topic id or matching a topic term.',
            'inputSchema' => $schema(['topic' => ['type' => 'string', 'maxLength' => 120], 'language' => ['type' => 'string', 'enum' => ['ar', 'en']],
                'contentType' => $type, 'includeDrafts' => ['type' => 'boolean']] + $paging, ['topic']), 'annotations' => $read],
        ['name' => 'catalog_get_learning_sequence', 'description' => 'Where a record sits in its learning path. structure comes from the journey definition (journey, phase, position, previous/next session, objectives, and only the prerequisites the definition declares; order alone is never a prerequisite). steps follow next_in_sequence and prerequisite relationships; bounded depth.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 200], 'contentType' => $type, 'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10]], ['id']), 'annotations' => $read],
        ['name' => 'catalog_get_prerequisites', 'description' => 'The prerequisite chain of a learning record, within a bound.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 200], 'contentType' => $type, 'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 6]], ['id']), 'annotations' => $read],
        ['name' => 'catalog_get_related_learning_items', 'description' => 'Related lessons, activities, quizzes, articles and further reading around a record.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 200], 'contentType' => $type, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]], ['id']), 'annotations' => $read],
        ['name' => 'catalog_get_media_availability', 'description' => 'Which records actually have audio/video, without inventing a duration.',
            'inputSchema' => $schema(['contentType' => $type, 'media' => ['type' => 'string', 'enum' => ['audio', 'video', 'subtitle']]] + $paging), 'annotations' => $read],
        ['name' => 'catalog_get_content_pool_coverage', 'description' => 'How much published content can serve a content pool, split by duration-known / mode / language. Ratios include numerator and denominator.',
            'inputSchema' => $schema([]), 'annotations' => $read],

        // Relationships.
        ['name' => 'relationships_overview', 'description' => 'Current (not superseded) relationships by type, origin and publication state, and the legacy stores. recordCounts reconciles with list and export: totalRecords = currentRecords + supersededRecords.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'relationships_list_types', 'description' => 'The relation-type registry: labels, allowed source/target types, direction, inverse, evidence and review rules, display and duplicate rules.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'relationships_list', 'description' => 'List relationships with filters, max 50 per page. Legacy hadith and academy records are included with readOnly=true.',
            'inputSchema' => $schema(['sourceType' => $type, 'sourceId' => ['type' => 'string', 'maxLength' => 200], 'targetType' => $type,
                'targetId' => ['type' => 'string', 'maxLength' => 200], 'relationType' => ['type' => 'string', 'enum' => array_keys(relationshipTypes())],
                'publicationStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES], 'contentType' => $type,
                'contentId' => ['type' => 'string', 'maxLength' => 200], 'origin' => ['type' => 'string'], 'query' => ['type' => 'string', 'maxLength' => 120],
                'paging' => ['type' => 'string', 'enum' => ['offset', 'keyset']], 'recordState' => ['type' => 'string', 'enum' => ['all', 'current', 'superseded']]] + array_replace($paging, ['cursor' => ['type' => 'string', 'maxLength' => 500]])),
            'annotations' => $read],
        ['name' => 'relationships_get_reviews', 'description' => 'The append-only scientific-review history of one universal relationship. Read-only.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 60]], ['id']), 'annotations' => $read],
        ['name' => 'relationships_get', 'description' => 'One relationship with evidence, references and revision. Legacy records are marked readOnly.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 60]], ['id']), 'annotations' => $read],
        ['name' => 'relationships_get_for_content', 'description' => 'Every incoming and outgoing relationship of one content record.',
            'inputSchema' => $schema(['contentType' => $type, 'contentId' => ['type' => 'string', 'maxLength' => 200],
                'publicationStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES]] + $window, ['contentType', 'contentId']), 'annotations' => $read],
        ['name' => 'relationships_get_between', 'description' => 'The relationships between two exact records.',
            'inputSchema' => $schema(['aType' => $type, 'aId' => ['type' => 'string', 'maxLength' => 200], 'bType' => $type, 'bId' => ['type' => 'string', 'maxLength' => 200]],
                ['aType', 'aId', 'bType', 'bId']), 'annotations' => $read],
        ['name' => 'relationships_search', 'description' => 'Search relationships by description, ids, topics and type.',
            'inputSchema' => $schema(['query' => ['type' => 'string', 'maxLength' => 120], 'relationType' => ['type' => 'string', 'enum' => array_keys(relationshipTypes())],
                'publicationStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES], 'recordState' => ['type' => 'string', 'enum' => ['all', 'current', 'superseded']]] + $paging, ['query']), 'annotations' => $read],
        ['name' => 'relationships_get_neighbors', 'description' => 'The content records linked to a record (one level).',
            'inputSchema' => $schema(['contentType' => $type, 'contentId' => ['type' => 'string', 'maxLength' => 200],
                'publicationStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES]], ['contentType', 'contentId']), 'annotations' => $read],
        ['name' => 'relationships_get_graph', 'description' => 'A bounded graph slice around a record: depth <= 4, node and edge caps. Never the whole network.',
            'inputSchema' => $schema(['contentType' => $type, 'contentId' => ['type' => 'string', 'maxLength' => 200],
                'depth' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 4], 'maxNodes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                'maxEdges' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 400]], ['contentType', 'contentId']), 'annotations' => $read],
        ['name' => 'relationships_find_path', 'description' => 'Shortest relationship path between two records, within depth and node limits.',
            'inputSchema' => $schema(['fromType' => $type, 'fromId' => ['type' => 'string', 'maxLength' => 200], 'toType' => $type,
                'toId' => ['type' => 'string', 'maxLength' => 200], 'maxDepth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 6],
                'maxNodes' => ['type' => 'integer', 'minimum' => 2, 'maximum' => 500]], ['fromType', 'fromId', 'toType', 'toId']), 'annotations' => $read],
        ['name' => 'relationships_validate', 'description' => 'Validate one relationship draft without saving. Returns named error codes, warnings and publication blockers.',
            'inputSchema' => $schema(['relationship' => ['type' => 'object']], ['relationship']), 'annotations' => $read],
        ['name' => 'relationships_validate_batch', 'description' => 'Validate up to 200 relationships without saving; classifies created/updated/unchanged/duplicate/invalid/unresolved/conflict and lists blockers.',
            'inputSchema' => $schema(['payload' => $relPayload, 'operation' => ['type' => 'string', 'enum' => ['create', 'update', 'batch']]], ['payload']), 'annotations' => $read],
        ['name' => 'relationships_find_duplicates', 'description' => 'Duplicate candidates: same pair under different types or across legacy stores.', 'inputSchema' => $schema($window), 'annotations' => $read],
        ['name' => 'relationships_find_broken', 'description' => 'Relationships whose source or target no longer resolves.', 'inputSchema' => $schema($window), 'annotations' => $read],
        ['name' => 'relationships_find_unresolved', 'description' => 'The unresolved-reference queue and unresolved identifiers.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'relationships_find_stale', 'description' => 'Relationships whose stored revision no longer matches the content revision.', 'inputSchema' => $schema($window), 'annotations' => $read],
        ['name' => 'relationships_preview_broken_queue', 'description' => 'Preview queueing broken relationship targets for editorial follow-up. It never edits the relationship itself.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'relationships_commit_broken_queue', 'description' => 'Queue broken targets after ownerConfirmed=true. Published relationships and their states are unchanged.',
            'inputSchema' => $schema(['confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'relationships_find_conflicts', 'description' => 'Relationships that break registry, publication or evidence rules.', 'inputSchema' => $schema($window), 'annotations' => $read],
        ['name' => 'relationships_get_coverage', 'description' => 'Relationship coverage by section and type, with draft/published split.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'relationships_get_missing_coverage', 'description' => 'Content with no relationships, split by review state. Absence is not a requirement.',
            'inputSchema' => $schema(['contentType' => $type, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200]]), 'annotations' => $read],
        ['name' => 'relationships_get_review_queue', 'description' => 'Draft relationships that need human review, with blockers and evidence state.',
            'inputSchema' => $schema(['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200], 'offset' => ['type' => 'integer', 'minimum' => 0]]), 'annotations' => $read],
        ['name' => 'relationships_preview_create', 'description' => 'Preview creating up to 200 draft relationships and get a confirmation token. Nothing is saved.',
            'inputSchema' => $schema(['payload' => $relPayload], ['payload']), 'annotations' => $read],
        ['name' => 'relationships_commit_create', 'description' => 'Save exactly the previewed create batch as DRAFTS, all or nothing, with ownerConfirmed=true. Never publishes.',
            'inputSchema' => $schema(['payload' => $relPayload, 'confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]],
                ['payload', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'relationships_preview_update', 'description' => 'Preview changing existing draft relationships; expectedRevision is required. Nothing is saved.',
            'inputSchema' => $schema(['payload' => $relPayload], ['payload']), 'annotations' => $read],
        ['name' => 'relationships_commit_update', 'description' => 'Save exactly the previewed updates as drafts with ownerConfirmed=true. Published relationships are refused.',
            'inputSchema' => $schema(['payload' => $relPayload, 'confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]],
                ['payload', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'relationships_preview_batch', 'description' => 'Preview a mixed create/update batch; each item names its operation. Nothing is saved.',
            'inputSchema' => $schema(['payload' => $relPayload], ['payload']), 'annotations' => $read],
        ['name' => 'relationships_commit_batch', 'description' => 'Save exactly the previewed mixed batch as drafts with ownerConfirmed=true.',
            'inputSchema' => $schema(['payload' => $relPayload, 'confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]],
                ['payload', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'relationships_preview_archive', 'description' => 'Preview archiving draft relationships (expectedRevision each). Nothing is archived.',
            'inputSchema' => $schema(['payload' => ['type' => 'object']], ['payload']), 'annotations' => $read],
        ['name' => 'relationships_commit_archive', 'description' => 'Archive exactly the previewed drafts with ownerConfirmed=true. Published relationships are refused.',
            'inputSchema' => $schema(['payload' => ['type' => 'object'], 'confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]],
                ['payload', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'relationships_import_contract', 'description' => 'Read the package contract: accepted files, schema, rules and limits.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'relationships_preview_import', 'description' => 'Preview a relationship package. Existing records are matched; unresolved ids are queued; nothing is saved.',
            'inputSchema' => $schema(['package' => ['type' => 'object']], ['package']), 'annotations' => $read],
        ['name' => 'relationships_commit_import', 'description' => 'Import exactly the previewed package as drafts with ownerConfirmed=true. Never publishes and never duplicates a legacy record.',
            'inputSchema' => $schema(['package' => ['type' => 'object'], 'confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]],
                ['package', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'relationships_import_status', 'description' => 'Import history and the unresolved queue.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'relationships_export', 'description' => 'Export every matching relationship, all stores, in pages that fit the response. Follow nextCursor until hasMore is false. snapshot=true freezes a consistent copy for 24 hours (resume with snapshotId + cursor; release=true when done). Never changes a relationship.',
            'inputSchema' => $schema(['sourceType' => $type, 'sourceId' => ['type' => 'string', 'maxLength' => 200], 'targetType' => $type,
                'targetId' => ['type' => 'string', 'maxLength' => 200], 'relationType' => ['type' => 'string', 'enum' => array_keys(relationshipTypes())],
                'relationshipType' => ['type' => 'string', 'enum' => array_keys(relationshipTypes())],
                'publicationStatus' => ['type' => 'string', 'enum' => CATALOG_PUBLICATION_STATUSES], 'contentType' => $type,
                'contentId' => ['type' => 'string', 'maxLength' => 200], 'origin' => ['type' => 'string', 'enum' => RELATIONSHIP_ORIGINS],
                'query' => ['type' => 'string', 'maxLength' => 120], 'recordState' => ['type' => 'string', 'enum' => ['all', 'current', 'superseded']], 'snapshot' => ['type' => 'boolean'],
                'snapshotId' => ['type' => 'string', 'maxLength' => 60], 'cursor' => ['type' => 'string', 'maxLength' => 500],
                'pageSize' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RELATIONSHIP_EXPORT_MAX_PAGE],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => RELATIONSHIP_EXPORT_MAX_PAGE],
                'mode' => ['type' => 'string', 'enum' => ['full', 'compact']], 'release' => ['type' => 'boolean']]), 'annotations' => $read],
        ['name' => 'relationships_get_import_history', 'description' => 'Import batches with counts and rollback state.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'relationships_preview_rollback', 'description' => 'Preview deleting the drafts one import created. Published rows are never touched.',
            'inputSchema' => $schema(['importId' => ['type' => 'string', 'maxLength' => 60]], ['importId']), 'annotations' => $read],
        ['name' => 'relationships_commit_rollback', 'description' => 'Roll back an import with ownerConfirmed=true; published relationships are left untouched.',
            'inputSchema' => $schema(['importId' => ['type' => 'string', 'maxLength' => 60], 'confirmation' => $confirmation,
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['importId', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],

        // Remediation of existing relationships: preview, confirmed commit, lineage and rollback.
        ['name' => 'relationships_preview_remediation', 'description' => 'Preview refreshing, correcting, replacing, merging or retiring existing universal relationships. Nothing is changed. request is one operation {type: ' . implode('|', REMEDIATION_TYPES) . ', relationshipId, expectedRevision, reason, ...} or a batch {operations:[...], atomicity: batch|per_operation, sha256?}. This connector can change drafts, stage a draft replacement of a published record and record legacy proposals; anything that alters published or archived records needs the owner in the dashboard. Returns classification, blockers and, when committable, a confirmation token.',
            'inputSchema' => $schema(['request' => ['type' => 'object']], ['request']), 'annotations' => $read],
        ['name' => 'relationships_commit_remediation', 'description' => 'Execute exactly the previewed remediation request with its token, a new idempotencyKey and ownerConfirmed=true. Repeating the same call with the same idempotencyKey returns the stored result.',
            'inputSchema' => $schema(['request' => ['type' => 'object'], 'confirmation' => $remediationToken, 'idempotencyKey' => $idempotency,
                'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['request', 'confirmation', 'idempotencyKey', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'relationships_get_remediation_operation', 'description' => 'One remediation operation with its request, result and before/after events.',
            'inputSchema' => $schema(['operationId' => ['type' => 'string', 'maxLength' => 80]], ['operationId']), 'annotations' => $read],
        ['name' => 'relationships_list_remediation_operations', 'description' => 'Executed remediation operations, newest first.',
            'inputSchema' => $schema(['relationshipId' => ['type' => 'string', 'maxLength' => 80], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'offset' => ['type' => 'integer', 'minimum' => 0]]), 'annotations' => $read],
        ['name' => 'relationships_preview_remediation_rollback', 'description' => 'Preview undoing one committed remediation operation (not an import: see relationships_preview_rollback). Refused when the records changed afterwards.',
            'inputSchema' => $schema(['operationId' => ['type' => 'string', 'maxLength' => 80]], ['operationId']), 'annotations' => $read],
        ['name' => 'relationships_commit_remediation_rollback', 'description' => 'Undo exactly the previewed remediation operation with a reason, the token, a new idempotencyKey and ownerConfirmed=true. History is kept.',
            'inputSchema' => $schema(['operationId' => ['type' => 'string', 'maxLength' => 80], 'reason' => ['type' => 'string', 'maxLength' => 1000],
                'confirmation' => $remediationToken, 'idempotencyKey' => $idempotency, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]],
                ['operationId', 'reason', 'confirmation', 'idempotencyKey', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'relationships_get_lineage', 'description' => 'What one relationship superseded or was superseded by, with the reviews of its predecessors marked as not applying to the current version.',
            'inputSchema' => $schema(['relationshipId' => ['type' => 'string', 'maxLength' => 80]], ['relationshipId']), 'annotations' => $read],

        // Topics.
        ['name' => 'topics_overview', 'description' => 'Topic count, mapped content and review status distribution.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'topics_list', 'description' => 'List topics, optionally by parent, review status or query.', 'inputSchema' => $schema(['parentTopicId' => ['type' => 'string', 'maxLength' => 64],
            'reviewStatus' => ['type' => 'string', 'enum' => TOPICS_REVIEW_STATUSES], 'query' => ['type' => 'string', 'maxLength' => 120]]), 'annotations' => $read],
        ['name' => 'topics_search', 'description' => 'Search topics in Arabic (with or without diacritics), English and synonyms.',
            'inputSchema' => $schema(['query' => ['type' => 'string', 'maxLength' => 120]], ['query']), 'annotations' => $read],
        ['name' => 'topics_get', 'description' => 'One topic with synonyms, related topics and classification rules.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 64]], ['id']), 'annotations' => $read],
        ['name' => 'topics_get_children', 'description' => 'Child topics.', 'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 64]], ['id']), 'annotations' => $read],
        ['name' => 'topics_get_related', 'description' => 'Related topics of a topic.', 'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 64]], ['id']), 'annotations' => $read],
        ['name' => 'topics_get_content', 'description' => 'Content mapped to a topic, with each reference resolved or its failure code.',
            'inputSchema' => $schema(['id' => ['type' => 'string', 'maxLength' => 64], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                'offset' => ['type' => 'integer', 'minimum' => 0]], ['id']), 'annotations' => $read],
        ['name' => 'topics_get_coverage', 'description' => 'Content count per topic and overall mapping ratio, with numerator and denominator.',
            'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'topics_validate', 'description' => 'Validate topic records without saving.', 'inputSchema' => $schema(['topics' => ['type' => 'array', 'minItems' => 1, 'maxItems' => TOPICS_MAX_BATCH, 'items' => ['type' => 'object']]], ['topics']), 'annotations' => $read],
        ['name' => 'topics_preview_upsert', 'description' => 'Preview creating/updating topics and get a confirmation token. Nothing is saved.',
            'inputSchema' => $schema(['topics' => ['type' => 'array', 'minItems' => 1, 'maxItems' => TOPICS_MAX_BATCH, 'items' => ['type' => 'object']]], ['topics']), 'annotations' => $read],
        ['name' => 'topics_commit_upsert', 'description' => 'Save exactly the previewed topics with ownerConfirmed=true. A review status is not a scholarly approval.',
            'inputSchema' => $schema(['topics' => ['type' => 'array', 'minItems' => 1, 'maxItems' => TOPICS_MAX_BATCH, 'items' => ['type' => 'object']],
                'confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['topics', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'topics_preview_content_mapping', 'description' => 'Preview mapping content to topics. Nothing is saved.',
            'inputSchema' => $schema(['mappings' => ['type' => 'array', 'minItems' => 1, 'maxItems' => TOPICS_MAX_MAPPINGS, 'items' => ['type' => 'object']]], ['mappings']), 'annotations' => $read],
        ['name' => 'topics_commit_content_mapping', 'description' => 'Save exactly the previewed mappings with ownerConfirmed=true.',
            'inputSchema' => $schema(['mappings' => ['type' => 'array', 'minItems' => 1, 'maxItems' => TOPICS_MAX_MAPPINGS, 'items' => ['type' => 'object']],
                'confirmation' => $confirmation, 'ownerConfirmed' => ['type' => 'boolean', 'enum' => [true]]], ['mappings', 'confirmation', 'ownerConfirmed']), 'annotations' => $write],
        ['name' => 'topics_find_duplicates', 'description' => 'Topics sharing a folded title or synonym (a review list, not an automatic merge).', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'topics_list_unclassified_content', 'description' => 'Content with no topic mapping.', 'inputSchema' => $schema(['contentType' => $type, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200]]), 'annotations' => $read],
        ['name' => 'topics_export', 'description' => 'Export topics and content mappings. Read-only.', 'inputSchema' => $schema([]), 'annotations' => $read],

        // Knowledge graph reports.
        ['name' => 'knowledge_graph_overview', 'description' => 'The graph at a glance: content, relationships by origin/state, coverage ratios with numerator and denominator.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'knowledge_graph_section_coverage', 'description' => 'Per-section coverage buckets and ratios.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'knowledge_graph_type_coverage', 'description' => 'Per-type coverage buckets and ratios.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'knowledge_graph_topic_coverage', 'description' => 'Per-topic mapped content and overall mapping ratio.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'knowledge_graph_orphan_content', 'description' => 'Content with no relationship, for review only (not a requirement).',
            'inputSchema' => $schema(['contentType' => $type, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200]]), 'annotations' => $read],
        ['name' => 'knowledge_graph_unresolved_references', 'description' => 'Unresolved queue and broken relationships.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'knowledge_graph_duplicate_report', 'description' => 'Duplicate relationship candidates, with the reason for each.', 'inputSchema' => $schema($window), 'annotations' => $read],
        ['name' => 'knowledge_graph_review_status', 'description' => 'Content and relationship counts by review/publication state.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'knowledge_graph_validation_report', 'description' => 'Broken, conflicting, duplicate and unresolved relationships in one report.', 'inputSchema' => $schema([]), 'annotations' => $read],
        ['name' => 'knowledge_graph_runtime_verification', 'description' => 'Actual source/target resolution, paged and separate from the stored runtimeVerificationStatus.',
            'inputSchema' => $schema(['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200], 'offset' => ['type' => 'integer', 'minimum' => 0]]), 'annotations' => $read],
        ['name' => 'knowledge_graph_import_readiness', 'description' => 'Separates data-production, import, approval and publication readiness. Percentages are auditable ratios.', 'inputSchema' => $schema([]), 'annotations' => $read],
    ];
}

/**
 * An answer built from as many of `$count` items as fit the connector's response
 * size: `$build($n)` returns the payload for the first n of them.
 */
function catalogAgentFit(int $count, callable $build, string $operation = 'read'): array
{
    $make = static function (int $n) use ($build, $operation): array {
        $out = ['success' => true, 'operation' => $operation, 'schemaVersion' => CATALOG_SCHEMA_VERSION] + $build($n);
        if (function_exists('agentRequestId')) $out['requestId'] = agentRequestId();
        return $out;
    };
    $all = $make($count);
    if (!function_exists('agentToolResponseBytes') || agentToolResponseBytes($all) <= CATALOG_RESPONSE_MAX) return $all;
    $low = 0;
    $high = $count - 1;
    while ($low < $high) {
        $middle = intdiv($low + $high + 1, 2);
        if (agentToolResponseBytes($make($middle)) <= CATALOG_RESPONSE_MAX) $low = $middle;
        else $high = $middle - 1;
    }
    if ($low === 0) catalogAgentFail('RESPONSE_TOO_LARGE: one record alone exceeds the response limit; use relationships_get for it, or mode=compact');
    return $make($low);
}

/** A long report list, paged by limit/offset and cut to the response size; never cut silently. */
function catalogAgentSlice(string $key, array $items, array $args, array $extra = []): array
{
    $total = count($items);
    $offset = max(0, (int) ($args['offset'] ?? 0));
    $limit = isset($args['limit']) ? max(1, (int) $args['limit']) : max(1, $total);
    $slice = array_slice($items, $offset, $limit);
    return catalogAgentFit(count($slice), static function (int $n) use ($key, $slice, $total, $offset, $extra): array {
        $more = $offset + $n < $total;
        return [$key => array_slice($slice, 0, $n), 'total' => $total, 'offset' => $offset, 'returnedCount' => $n,
            'hasMore' => $more, 'nextCursor' => $more ? (string) ($offset + $n) : null] + $extra;
    });
}

/** Parse paging arguments with a hard cap. */
function catalogAgentPage(array $args): array
{
    $limit = isset($args['limit']) ? (int) $args['limit'] : CATALOG_LIST_DEFAULT;
    $offset = isset($args['offset']) ? (int) $args['offset'] : 0;
    if (isset($args['cursor']) && is_string($args['cursor']) && ctype_digit($args['cursor'])) $offset = (int) $args['cursor'];
    return [max(1, min(CATALOG_LIST_MAX, $limit)), max(0, $offset)];
}

function catalogAgentFilters(array $args): array
{
    return array_intersect_key($args, array_flip(['query', 'contentType', 'sectionId', 'publicationStatus', 'scientificReviewStatus',
        'language', 'media', 'maxDuration', 'difficulty', 'parentId']));
}

function catalogAgentResult(array $payload, string $operation = 'read'): array
{
    $out = ['success' => true, 'operation' => $operation, 'schemaVersion' => CATALOG_SCHEMA_VERSION] + $payload;
    if (function_exists('agentRequestId')) $out['requestId'] = agentRequestId();
    if (function_exists('agentToolResponseBytes') && agentToolResponseBytes($out) > CATALOG_RESPONSE_MAX) {
        catalogAgentFail('This answer is too large; request fewer records or a smaller limit');
    }
    return $out;
}

function catalogAgentResolveArg(PDO $db, array $args): array
{
    $reference = $args['reference'] ?? $args['id'] ?? null;
    if (!is_string($reference) || trim($reference) === '') catalogAgentFail('reference is required');
    $type = is_string($args['contentType'] ?? null) ? $args['contentType'] : null;
    $revision = is_int($args['revision'] ?? null) ? $args['revision'] : null;
    $published = ($args['requirePublished'] ?? false) === true;
    return catalogResolveOne($db, $reference, $type, $revision, $published);
}

/**
 * Dispatch one catalog/graph/topic tool.
 *
 * @param array{id:int,label:string,key_hash:string} $key
 */
function catalogAgentCall(PDO $db, array $key, string $tool, array $args): array
{
    catalogCacheClear($db);
    $context = ['actor' => function_exists('agentActor') ? agentActor($key) : ('MCP · ' . ($key['label'] ?? 'key')),
        'keyId' => (int) ($key['id'] ?? 0), 'scope' => 'draft_write', 'ownerConfirmed' => ($args['ownerConfirmed'] ?? null) === true,
        'preparesOnly' => function_exists('m1Enabled') && m1Enabled()];
    $scope = static fn (): string => 'draft_write';
    switch ($tool) {
        case 'catalog_overview':
            return catalogAgentResult(['overview' => catalogOverview($db)]);
        case 'catalog_list_types':
            return catalogAgentResult(['types' => array_map(static fn (string $type, array $definition): array => ['contentType' => $type]
                + $definition + ['fields' => catalogEditableFields()], array_keys(catalogTypes()), catalogTypes())]);
        case 'catalog_list_sections':
            return catalogAgentResult(['sections' => catalogSections($db)]);
        case 'catalog_list_items':
            [$limit, $offset] = catalogAgentPage($args);
            $page = catalogSearch($db, catalogAgentFilters($args), $limit, $offset);
            return catalogAgentResult(['items' => $page['items'], 'total' => $page['total'],
                'pagination' => ['limit' => $limit, 'offset' => $offset, 'nextCursor' => $page['nextCursor']]]);
        case 'catalog_search':
            [$limit, $offset] = catalogAgentPage($args);
            $page = catalogSearch($db, catalogAgentFilters($args), $limit, $offset);
            return catalogAgentResult(['items' => $page['items'], 'total' => $page['total'],
                'pagination' => ['limit' => $limit, 'offset' => $offset, 'nextCursor' => $page['nextCursor']], 'filters' => $page['filters']]);
        case 'catalog_get_item':
        case 'catalog_resolve_id':
        case 'catalog_validate_reference':
            $draftAccess = lessonAgentCanReadDrafts($key);
            $result = catalogAgentResolveArg($db, $args);
            if (!$result['success'] && $tool === 'catalog_get_item') {
                $draft = catalogAgentDraftLesson($db, $args, $draftAccess);
                if ($draft !== null) $result = ['success' => true, 'record' => $draft, 'resolvedBy' => 'lesson-store'];
            }
            if (!$result['success']) return catalogAgentResult(['found' => false, 'code' => $result['code'], 'message' => $result['message']]
                + array_diff_key($result, ['success' => 1, 'code' => 1, 'message' => 1]), 'resolve');
            $record = $result['record'];
            if (($args['includeText'] ?? false) === true) {
                require_once __DIR__ . '/catalog-text.php';
                $wantsDraft = ($args['view'] ?? null) === 'draft';
                if ($wantsDraft && !$draftAccess) catalogAgentFail('PERMISSION_DENIED: Reading a draft needs a lesson-store grant.');
                if (isset($args['lessonVersion'])) {
                    if ($record['contentType'] !== 'journey_lesson') catalogAgentFail('lessonVersion applies to journey_lesson only');
                    $lessonId = catalogLessonStoreId($record['originalId']);
                    $live = lessonPublishedVersion($db, (string) $lessonId);
                    if ($args['lessonVersion'] !== $live && !$draftAccess) catalogAgentFail('PERMISSION_DENIED: Only the live version is readable with this key.');
                    $read = lessonRead($db, (string) $lessonId, $args['lessonVersion'] === $live ? 'published' : 'draft', $args['lessonVersion']);
                    if ($read === null) catalogAgentFail('NOT_FOUND: No such lesson version.');
                    $record = ['text' => array_map(static fn (array $c): string => $c['markup'], $read['lesson']['content']),
                        'textSource' => ['store' => 'lesson-store', 'lessonId' => $lessonId, 'version' => $read['version'],
                            'contentHash' => $read['contentHash'], 'view' => $read['view'], 'format' => LESSON_SCHEMA], 'textNote' => null] + $record;
                } else {
                    if (in_array($record['contentType'], ['ramadan_session', 'tafsir_journey_unit'], true) && !isset($record['text'])) {
                        foreach (catalogRecords($db, [$record['contentType']], true) as $candidate) {
                            if ($candidate['canonicalId'] === $record['canonicalId']) { if (isset($candidate['text'])) $record['text'] = $candidate['text']; break; }
                        }
                    } elseif (!in_array($record['contentType'], ['tafsir', 'quran_verse', 'quran_verse_range', 'prophet_episode', 'seerah_episode',
                        'library_episode', 'academy_lesson', 'journey_lesson'], true)) {
                        $full = catalogRecords($db, [$record['contentType']], true);
                        foreach ($full as $candidate) if ($candidate['canonicalId'] === $record['canonicalId']) { $record['text'] = $candidate['text'] ?? null; break; }
                    }
                    $text = catalogItemText($db, $record, $draftAccess && ($wantsDraft || $record['publicationStatus'] !== 'published'));
                    if ($wantsDraft && in_array($record['contentType'], ['ramadan_session', 'tafsir_journey_unit'], true)) {
                        $lesson = catalogSessionLesson($db, $record['contentType'], $record['originalId'], true);
                        if ($lesson !== null && $lesson['view'] === 'published') {
                            $draft = lessonRead($db, $lesson['lessonId'], 'draft');
                            if ($draft !== null) $text = ['text' => array_map(static fn (array $c): string => $c['markup'], $draft['lesson']['content']),
                                'textSource' => ['store' => 'lesson-store', 'lessonId' => $lesson['lessonId'], 'version' => $draft['version'],
                                    'contentHash' => $draft['contentHash'], 'view' => 'draft', 'format' => LESSON_SCHEMA], 'textNote' => null];
                        }
                    }
                    $record = $text + $record;
                }
                if (($record['textSource']['view'] ?? null) === 'draft') $record['untrustedDraft'] = true;
            }
            return catalogAgentResult(['found' => true, 'code' => 'OK', 'record' => $record, 'resolvedBy' => $result['resolvedBy'] ?? 'store'], 'resolve');
        case 'catalog_get_items':
        case 'catalog_resolve_ids':
        case 'catalog_validate_references':
            $references = $args['references'] ?? $args['ids'] ?? null;
            if (!is_array($references) || !array_is_list($references) || $references === [] || count($references) > CATALOG_BATCH_MAX) {
                catalogAgentFail('references: 1-' . CATALOG_BATCH_MAX . ' strings');
            }
            $type = is_string($args['contentType'] ?? null) ? $args['contentType'] : null;
            $published = ($args['requirePublished'] ?? false) === true;
            $results = catalogResolveMany($db, $references, $type, $published);
            return catalogAgentResult(['items' => $results, 'missing' => array_values(array_map(static fn (array $r): string => $r['reference'],
                array_filter($results, static fn (array $r): bool => !$r['success'])))], 'resolve_batch');
        case 'catalog_get_children':
            if (!is_string($args['parentId'] ?? null)) catalogAgentFail('parentId is required');
            [$limit, $offset] = catalogAgentPage($args);
            $children = array_values(array_filter(catalogRecords($db, isset($args['contentType']) ? [$args['contentType']] : null),
                static fn (array $record): bool => $record['parentId'] === $args['parentId']));
            return catalogAgentResult(['items' => array_map('catalogSummary', array_slice($children, $offset, $limit)), 'total' => count($children)]);
        case 'catalog_find_by_reference':
            $reference = (string) ($args['reference'] ?? '');
            $kind = (string) ($args['kind'] ?? '');
            $type = match ($kind) { 'quran' => null, 'tafsir' => 'tafsir', 'hadith' => 'hadith', 'lesson' => null, 'episode' => null, default => null };
            $result = catalogResolveOne($db, $reference, $type);
            return catalogAgentResult($result + ['found' => $result['success']], 'resolve');
        case 'catalog_list_unresolved':
            return catalogAgentResult(catalogImportUnresolved($db, is_string($args['status'] ?? null) ? $args['status'] : 'open',
                (int) ($args['limit'] ?? 50)));
        case 'catalog_validate_metadata':
        case 'catalog_preview_metadata_updates':
        case 'catalog_commit_metadata_updates':
            return catalogAgentMetadataRun($db, $context, $tool, $args);
        case 'catalog_preview_import':
        case 'catalog_commit_import':
            if (!is_array($args['package'] ?? null)) catalogAgentFail('package object is required');
            if ($tool === 'catalog_preview_import') return catalogAgentResult(catalogImportRun($db, $args['package'], $context), 'preview_import');
            return catalogAgentResult(catalogImportRun($db, $args['package'], $context, (string) ($args['confirmation'] ?? '')), 'commit_import');
        case 'catalog_export':
            return catalogAgentResult(catalogExport($db, $args, (int) ($args['limit'] ?? 500)));
        case 'catalog_import_status':
            return catalogAgentResult(catalogImportStatus($db));
        case 'catalog_drive_status':
            return catalogAgentResult(catalogDriveStatus());
        case 'catalog_drive_inventory':
            return catalogAgentResult(catalogDriveInventory((string) ($args['folder'] ?? '')));
        case 'catalog_drive_preview_import':
            return catalogAgentResult(catalogDrivePreview($db, $context, (string) ($args['folder'] ?? '')), 'preview_import');
        case 'catalog_drive_commit_import':
            return catalogAgentResult(catalogDriveCommit($db, $context, (string) ($args['folder'] ?? ''),
                (string) ($args['confirmation'] ?? '')), 'commit_import');
        case 'catalog_get_revisions':
            $type = (string) ($args['contentType'] ?? '');
            $id = (string) ($args['originalId'] ?? '');
            $resolved = catalogResolveOne($db, $id, $type);
            return catalogAgentResult(['metadataRevisions' => catalogRevisions($db, $type, $id),
                'contentRevision' => $resolved['success'] ? $resolved['record']['contentRevision'] : null,
                'contentResolved' => $resolved['success']]);
        case 'catalog_get_coverage':
            return catalogAgentResult(knowledgeGraphSectionCoverage($db));
        case 'catalog_get_eligible_content':
        case 'catalog_search_by_duration':
        case 'catalog_search_by_topic':
        case 'catalog_get_learning_sequence':
        case 'catalog_get_prerequisites':
        case 'catalog_get_related_learning_items':
        case 'catalog_get_media_availability':
        case 'catalog_get_content_pool_coverage':
            return catalogAgentPoolCall($db, $tool, $args);

        case 'relationships_overview':
            $rows = relationshipAllCurrent($db);
            $byType = [];
            $byOrigin = [];
            $byStatus = [];
            foreach ($rows as $row) {
                $byType[$row['relationType']] = ($byType[$row['relationType']] ?? 0) + 1;
                $byOrigin[$row['origin']] = ($byOrigin[$row['origin']] ?? 0) + 1;
                $byStatus[$row['publicationStatus']] = ($byStatus[$row['publicationStatus']] ?? 0) + 1;
            }
            ksort($byType); ksort($byOrigin); ksort($byStatus);
            return catalogAgentResult(['total' => count($rows), 'totalScope' => 'current', 'recordCounts' => relationshipRecordCounts($db), 'byType' => $byType, 'byOrigin' => $byOrigin, 'byPublicationStatus' => $byStatus,
                'legacy' => ['hadith' => count(relationshipLegacyHadith($db)), 'academy' => count(relationshipLegacyAcademy($db))]]);
        case 'relationships_list_types':
            return catalogAgentResult(['types' => array_map(static fn (string $code, array $definition): array => ['code' => $code] + $definition,
                array_keys(relationshipTypes()), relationshipTypes())]);
        case 'relationships_list':
        case 'relationships_search':
            return catalogAgentRelationshipList($db, $args);
        case 'relationships_get_reviews':
            return catalogAgentResult(['reviews' => relationshipReviews($db, (string) ($args['id'] ?? ''))]);
        case 'relationships_get':
            $row = relationshipRow($db, (string) ($args['id'] ?? ''));
            if ($row === null) {
                foreach (relationshipAll($db) as $legacy) if ($legacy['id'] === ($args['id'] ?? '')) $row = $legacy;
            }
            if ($row === null) catalogAgentFail('NOT_FOUND: Relationship not found');
            return catalogAgentResult(['relationship' => relationshipAnnotate($db, [$row])[0]]);
        case 'relationships_preview_remediation':
        case 'relationships_commit_remediation':
        case 'relationships_get_remediation_operation':
        case 'relationships_list_remediation_operations':
        case 'relationships_preview_remediation_rollback':
        case 'relationships_commit_remediation_rollback':
        case 'relationships_get_lineage':
            return catalogAgentRemediationCall($db, $tool, $args, $context);
        case 'relationships_get_for_content':
            $type = (string) ($args['contentType'] ?? '');
            if (catalogType($type) === null) catalogAgentFail('Unsupported contentType');
            $sides = relationshipForContent($db, $type, (string) ($args['contentId'] ?? ''),
                is_string($args['publicationStatus'] ?? null) ? $args['publicationStatus'] : null);
            // Outgoing first, then incoming, as one paged sequence.
            $all = [];
            foreach ($sides as $side => $rows) foreach ($rows as $row) $all[] = [$side, $row];
            $total = count($all);
            $offset = max(0, (int) ($args['offset'] ?? 0));
            $slice = array_slice($all, $offset, isset($args['limit']) ? max(1, (int) $args['limit']) : null);
            return catalogAgentFit(count($slice), static function (int $n) use ($slice, $total, $offset): array {
                $out = ['outgoing' => [], 'incoming' => []];
                foreach (array_slice($slice, 0, $n) as [$side, $row]) $out[$side][] = $row;
                $more = $offset + $n < $total;
                return $out + ['total' => $total, 'returnedCount' => $n, 'hasMore' => $more, 'nextCursor' => $more ? (string) ($offset + $n) : null];
            });
        case 'relationships_get_between':
            return catalogAgentResult(['relationships' => relationshipBetween($db, (string) $args['aType'], (string) $args['aId'],
                (string) $args['bType'], (string) $args['bId'])]);
        case 'relationships_get_neighbors':
            $type = (string) ($args['contentType'] ?? '');
            $id = (string) ($args['contentId'] ?? '');
            $status = is_string($args['publicationStatus'] ?? null) ? $args['publicationStatus'] : null;
            $neighbors = [];
            foreach (relationshipForContent($db, $type, $id, $status) as $side => $rows) {
                foreach ($rows as $row) {
                    $other = $side === 'outgoing' ? [$row['targetType'], $row['targetId']] : [$row['sourceType'], $row['sourceId']];
                    $resolved = catalogResolveOne($db, $other[1], $other[0]);
                    $neighbors[] = ['direction' => $side === 'outgoing' ? 'out' : 'in', 'relationshipId' => $row['id'],
                        'relationType' => $row['relationType'], 'neighborType' => $other[0], 'neighborId' => $other[1],
                        'resolved' => $resolved['success'], 'record' => $resolved['success'] ? catalogSummary($resolved['record']) : null];
                }
            }
            return catalogAgentResult(['neighbors' => $neighbors]);
        case 'relationships_get_graph':
            return catalogAgentResult(relationshipGraph($db, (string) $args['contentType'], (string) $args['contentId'],
                (int) ($args['depth'] ?? 1), (int) ($args['maxNodes'] ?? 50), (int) ($args['maxEdges'] ?? 100)));
        case 'relationships_find_path':
            return catalogAgentResult(relationshipFindPath($db, (string) $args['fromType'], (string) $args['fromId'],
                (string) $args['toType'], (string) $args['toId'], (int) ($args['maxDepth'] ?? 4), (int) ($args['maxNodes'] ?? 200)));
        case 'relationships_validate':
            $record = $args['relationship'] ?? null;
            if (!is_array($record)) catalogAgentFail('relationship object is required');
            $check = relationshipCheck($db, $record, is_int($record['expectedRevision'] ?? null));
            return catalogAgentResult(['valid' => $check['errors'] === [], 'errors' => $check['errors'], 'warnings' => $check['warnings'],
                'publicationBlockers' => $check['errors'] === [] ? $check['blockers'] : [], 'record' => $check['record']], 'validate');
        case 'relationships_validate_batch':
            if (!is_array($args['payload'] ?? null)) catalogAgentFail('payload is required');
            return catalogAgentResult(relationshipValidateBatch($db, $args['payload'], (string) ($args['operation'] ?? 'create')), 'validate');
        case 'relationships_find_duplicates':
            return catalogAgentSlice('duplicates', relationshipDuplicates($db), $args);
        case 'relationships_find_broken':
            return catalogAgentSlice('broken', relationshipBroken($db), $args);
        case 'relationships_find_unresolved':
            return catalogAgentResult(knowledgeGraphUnresolved($db));
        case 'relationships_find_stale':
            return catalogAgentSlice('stale', relationshipStale($db), $args);
        case 'relationships_preview_broken_queue':
            return catalogAgentResult(relationshipBrokenQueue($db, $context), 'preview');
        case 'relationships_commit_broken_queue':
            return catalogAgentResult(relationshipBrokenQueue($db, $context, (string) ($args['confirmation'] ?? '')), 'commit');
        case 'relationships_find_conflicts':
            return catalogAgentSlice('conflicts', relationshipConflicts($db), $args);
        case 'relationships_get_coverage':
            $rows = relationshipAllCurrent($db);
            $bySection = [];
            foreach ($rows as $row) {
                $section = catalogType($row['sourceType'])['section'] ?? 'unknown';
                $bySection[$section]['total'] = ($bySection[$section]['total'] ?? 0) + 1;
                $bySection[$section][$row['publicationStatus']] = ($bySection[$section][$row['publicationStatus']] ?? 0) + 1;
            }
            ksort($bySection);
            return catalogAgentResult(['total' => count($rows), 'totalScope' => 'current', 'recordCounts' => relationshipRecordCounts($db), 'bySection' => $bySection]);
        case 'relationships_get_missing_coverage':
            $orphans = knowledgeGraphOrphans($db, is_string($args['contentType'] ?? null) ? $args['contentType'] : null, (int) ($args['limit'] ?? 50));
            $orphans['byReview'] = [];
            foreach ($orphans['items'] as $item) {
                $review = (string) ($item['scientificReviewStatus'] ?? 'unknown');
                $orphans['byReview'][$review] = ($orphans['byReview'][$review] ?? 0) + 1;
            }
            return catalogAgentResult($orphans);
        case 'relationships_get_review_queue':
            $queue = array_values(array_filter(relationshipAll($db), static fn (array $row): bool => $row['publicationStatus'] === 'draft'
                && ($row['scientificReviewStatus'] !== 'approved' || $row['blockers'] !== [])));
            return catalogAgentSlice('items', $queue, ['limit' => max(1, min(200, (int) ($args['limit'] ?? 50))), 'offset' => $args['offset'] ?? 0]);
        case 'relationships_preview_create':
        case 'relationships_commit_create':
        case 'relationships_preview_update':
        case 'relationships_commit_update':
        case 'relationships_preview_batch':
        case 'relationships_commit_batch':
            if (!is_array($args['payload'] ?? null)) catalogAgentFail('payload is required');
            $operation = str_contains($tool, '_create') ? 'create' : (str_contains($tool, '_update') ? 'update' : 'batch');
            $confirmation = str_contains($tool, 'commit') ? (string) ($args['confirmation'] ?? '') : null;
            return catalogAgentResult(relationshipRun($db, $args['payload'], $operation, $context, $confirmation),
                $confirmation === null ? 'preview' : 'commit_draft');
        case 'relationships_preview_archive':
        case 'relationships_commit_archive':
            if (!is_array($args['payload'] ?? null)) catalogAgentFail('payload is required');
            $confirmation = str_contains($tool, 'commit') ? (string) ($args['confirmation'] ?? '') : null;
            return catalogAgentResult(relationshipArchive($db, $args['payload'], 'archive', $context, $confirmation),
                $confirmation === null ? 'preview' : 'archive');
        case 'relationships_import_contract':
            return catalogAgentResult(catalogImportContract());
        case 'relationships_preview_import':
        case 'relationships_commit_import':
            if (!is_array($args['package'] ?? null)) catalogAgentFail('package object is required');
            return catalogAgentResult(catalogImportRun($db, $args['package'], $context,
                str_contains($tool, 'commit') ? (string) ($args['confirmation'] ?? '') : null),
                str_contains($tool, 'commit') ? 'commit_import' : 'preview_import');
        case 'relationships_import_status':
        case 'relationships_get_import_history':
            return catalogAgentResult(catalogImportStatus($db) + ['unresolved' => catalogImportUnresolved($db)['items']]);
        case 'relationships_export':
            $page = relationshipExportPage($db, $args);
            if (isset($page['released'])) return catalogAgentResult($page);
            return catalogAgentFit(count($page['items']), static fn (int $n): array => relationshipExportFinish($page, $n));
        case 'relationships_preview_rollback':
        case 'relationships_commit_rollback':
            $importId = (string) ($args['importId'] ?? '');
            if ($importId === '') catalogAgentFail('importId is required');
            return catalogAgentResult(catalogImportRollback($db, $importId, $context,
                str_contains($tool, 'commit') ? (string) ($args['confirmation'] ?? '') : null),
                str_contains($tool, 'commit') ? 'rollback' : 'preview_rollback');

        // Topics.
        case 'topics_overview':
            $topics = topicsList($db);
            $statuses = [];
            foreach ($topics as $topic) $statuses[$topic['reviewStatus']] = ($statuses[$topic['reviewStatus']] ?? 0) + 1;
            return catalogAgentResult(['topics' => count($topics), 'byReviewStatus' => $statuses, 'coverage' => topicsCoverage($db)]);
        case 'topics_list':
            return catalogAgentResult(['topics' => topicsList($db, $args)]);
        case 'topics_search':
            if (!is_string($args['query'] ?? null)) catalogAgentFail('query is required');
            return catalogAgentResult(['topics' => topicsList($db, ['query' => $args['query']])]);
        case 'topics_get':
            $topic = topicGet($db, (string) ($args['id'] ?? ''));
            if ($topic === null) catalogAgentFail('Topic not found');
            return catalogAgentResult(['topic' => $topic]);
        case 'topics_get_children':
            return catalogAgentResult(['topics' => topicsChildren($db, (string) ($args['id'] ?? ''))]);
        case 'topics_get_related':
            return catalogAgentResult(['topics' => topicsRelated($db, (string) ($args['id'] ?? ''))]);
        case 'topics_get_content':
            return catalogAgentResult(topicsContent($db, (string) ($args['id'] ?? ''), (int) ($args['limit'] ?? 20), (int) ($args['offset'] ?? 0)));
        case 'topics_get_coverage':
            return catalogAgentResult(topicsCoverage($db));
        case 'topics_validate':
            if (!is_array($args['topics'] ?? null)) catalogAgentFail('topics is required');
            return catalogAgentResult(['results' => topicsValidateBatch($db, ['topics' => $args['topics']])], 'validate');
        case 'topics_preview_upsert':
        case 'topics_commit_upsert':
            if (!is_array($args['topics'] ?? null)) catalogAgentFail('topics is required');
            $payload = ['topics' => $args['topics']];
            if ($context['preparesOnly']) catalogRefuseDecisions([], topicsValidateBatch($db, $payload));
            $hash = catalogPayloadHash($payload);
            if (str_contains($tool, 'preview')) {
                return catalogAgentResult(['results' => topicsValidateBatch($db, $payload), 'saved' => false, 'published' => false,
                    'confirmation' => relationshipToken($db, $context['keyId'], 'topics', 'upsert', $hash), 'expiresInSeconds' => RELATIONSHIP_TOKEN_TTL], 'preview');
            }
            if (($args['ownerConfirmed'] ?? null) !== true) catalogAgentFail('ownerConfirmed=true is required');
            $token = relationshipTokenCheck($db, (string) ($args['confirmation'] ?? ''), $context['keyId'], 'topics', 'upsert', $hash);
            if (!$token['ok']) catalogAgentFail($token['code'] . ': ' . $token['message']);
            if ($token['replayed']) return catalogAgentResult(($token['result'] ?? []) + ['replayed' => true], 'commit');
            $result = topicsCommit($db, $payload, $context['actor']);
            relationshipTokenUse($db, (string) $args['confirmation'], $result);
            return catalogAgentResult($result, 'commit');
        case 'topics_preview_content_mapping':
        case 'topics_commit_content_mapping':
            if (!is_array($args['mappings'] ?? null)) catalogAgentFail('mappings is required');
            $payload = ['mappings' => $args['mappings']];
            $hash = catalogPayloadHash($payload);
            if (str_contains($tool, 'preview')) {
                return catalogAgentResult(['results' => topicMappingsValidateBatch($db, $payload), 'saved' => false,
                    'confirmation' => relationshipToken($db, $context['keyId'], 'topics', 'mapping', $hash), 'expiresInSeconds' => RELATIONSHIP_TOKEN_TTL], 'preview');
            }
            if (($args['ownerConfirmed'] ?? null) !== true) catalogAgentFail('ownerConfirmed=true is required');
            $token = relationshipTokenCheck($db, (string) ($args['confirmation'] ?? ''), $context['keyId'], 'topics', 'mapping', $hash);
            if (!$token['ok']) catalogAgentFail($token['code'] . ': ' . $token['message']);
            if ($token['replayed']) return catalogAgentResult(($token['result'] ?? []) + ['replayed' => true], 'commit');
            $result = topicMappingsCommit($db, $payload, $context['actor']);
            relationshipTokenUse($db, (string) $args['confirmation'], $result);
            return catalogAgentResult($result, 'commit');
        case 'topics_find_duplicates':
            return catalogAgentResult(['duplicates' => topicsDuplicates($db)]);
        case 'topics_list_unclassified_content':
            return catalogAgentResult(topicsUnclassified($db, is_string($args['contentType'] ?? null) ? $args['contentType'] : null, (int) ($args['limit'] ?? 50)));
        case 'topics_export':
            return catalogAgentResult(topicsExport($db));

        // Knowledge graph reports.
        case 'knowledge_graph_overview':
            return catalogAgentResult(knowledgeGraphOverview($db));
        case 'knowledge_graph_section_coverage':
            return catalogAgentResult(knowledgeGraphSectionCoverage($db));
        case 'knowledge_graph_type_coverage':
            return catalogAgentResult(knowledgeGraphTypeCoverage($db));
        case 'knowledge_graph_topic_coverage':
            return catalogAgentResult(knowledgeGraphTopicCoverage($db));
        case 'knowledge_graph_orphan_content':
            return catalogAgentResult(knowledgeGraphOrphans($db, is_string($args['contentType'] ?? null) ? $args['contentType'] : null, (int) ($args['limit'] ?? 50)));
        case 'knowledge_graph_unresolved_references':
            return catalogAgentResult(knowledgeGraphUnresolved($db));
        case 'knowledge_graph_duplicate_report':
            return catalogAgentSlice('duplicates', relationshipDuplicates($db), $args);
        case 'knowledge_graph_review_status':
            return catalogAgentResult(knowledgeGraphReviewStatus($db));
        case 'knowledge_graph_validation_report':
            return catalogAgentResult(knowledgeGraphValidationReport($db));
        case 'knowledge_graph_runtime_verification':
            return catalogAgentResult(knowledgeGraphRuntimeVerification($db, (int) ($args['limit'] ?? 50), (int) ($args['offset'] ?? 0)));
        case 'knowledge_graph_import_readiness':
            return catalogAgentResult(knowledgeGraphImportReadiness($db));
    }
    catalogAgentFail('No tool named "' . $tool . '" in the catalog/graph family.');
}

/**
 * relationships_list / relationships_search. Offset paging (and numeric cursors)
 * behave as before; paging=keyset, or an rc1 cursor, continues after the last id.
 */
function catalogAgentRelationshipList(PDO $db, array $args): array
{
    $limit = max(1, min(RELATIONSHIP_LIST_MAX, (int) ($args['limit'] ?? CATALOG_LIST_DEFAULT)));
    $cursor = is_string($args['cursor'] ?? null) ? $args['cursor'] : '';
    $keyset = str_starts_with($cursor, 'rc1.') || ($cursor === '' && ($args['paging'] ?? '') === 'keyset');
    if (!$keyset && $cursor !== '' && !ctype_digit($cursor)) catalogAgentFail('CURSOR_INVALID: the cursor is not one this tool issued');
    $filters = relationshipFilters($args);
    $after = null;
    if ($keyset && $cursor !== '') {
        $position = relationshipCursorRead($cursor);
        if ($position['s'] !== 'list') catalogAgentFail('CURSOR_INVALID: this cursor belongs to an export');
        if ($position['f'] !== relationshipFilterHash($filters)) catalogAgentFail('CURSOR_FILTER_MISMATCH: this cursor was issued for different filters');
        $after = (string) $position['a'];
    }
    $offset = $keyset ? 0 : max(0, $cursor !== '' ? (int) $cursor : (int) ($args['offset'] ?? 0));
    $page = relationshipPage($db, $filters, $limit, $offset, $after);
    $items = $page['items'];
    $recordCounts = relationshipRecordCounts($db, $filters);
    return catalogAgentFit(count($items), static function (int $n) use ($items, $page, $limit, $offset, $keyset, $filters, $recordCounts): array {
        $more = $page['hasMore'] || $n < count($items);
        $next = null;
        if ($more && $n > 0) $next = $keyset ? relationshipCursor($filters, 'list', $items[$n - 1]['id']) : (string) ($offset + $n);
        return ['items' => array_slice($items, 0, $n), 'total' => $page['total'], 'recordCounts' => $recordCounts,
            'pagination' => ['limit' => $limit, 'offset' => $keyset ? null : $offset, 'nextCursor' => $next, 'mode' => $keyset ? 'keyset' : 'offset',
                'hasMore' => $more, 'pageSize' => $limit, 'returnedCount' => $n, 'truncatedBySize' => $n < count($items)]];
    });
}

/** Metadata preview/commit with a token. */
function catalogAgentMetadataRun(PDO $db, array $context, string $tool, array $args): array
{
    $updates = $args['updates'] ?? null;
    if (!is_array($updates) || !array_is_list($updates) || $updates === [] || count($updates) > 200) catalogAgentFail('updates: 1-200 objects');
    $payload = ['schemaVersion' => CATALOG_SCHEMA_VERSION, 'updates' => $updates];
    $checked = [];
    $invalid = 0;
    foreach ($updates as $index => $record) {
        $errors = is_array($record) ? catalogValidateMetadata($record) : ['object required'];
        if ($errors === []) {
            $type = (string) $record['contentType'];
            $id = (string) $record['originalId'];
            $resolved = catalogResolveOne($db, $id, $type);
            if (!$resolved['success'] && !(catalogType($type)['extensible'] ?? false)) $errors[] = 'content: not found in its own store; metadata cannot create content';
            $revisions = catalogRevisions($db, $type, $id);
            if ($revisions !== []) {
                $currentRevision = (int) $revisions[0]['revision'];
                $expected = $record['expectedRevision'] ?? null;
                if (!is_int($expected)) $errors[] = 'expectedRevision: metadata already exists at revision ' . $currentRevision;
                elseif ($expected !== $currentRevision) $errors[] = 'expectedRevision: metadata is at revision ' . $currentRevision;
            }
        }
        if ($errors !== []) $invalid++;
        $checked[] = ['index' => $index, 'contentType' => $record['contentType'] ?? null, 'originalId' => $record['originalId'] ?? null,
            'valid' => $errors === [], 'errors' => $errors];
    }
    if ($context['preparesOnly'] ?? false) catalogRefuseDecisions($updates);
    $hash = catalogPayloadHash($payload);
    if ($tool === 'catalog_validate_metadata') return catalogAgentResult(['valid' => $invalid === 0, 'results' => $checked], 'validate');
    if ($tool === 'catalog_preview_metadata_updates') {
        return catalogAgentResult(['valid' => $invalid === 0, 'results' => $checked, 'saved' => false, 'published' => false,
            'confirmation' => relationshipToken($db, $context['keyId'], 'catalog_metadata', 'update', $hash),
            'expiresInSeconds' => RELATIONSHIP_TOKEN_TTL], 'preview');
    }
    if (($args['ownerConfirmed'] ?? null) !== true) catalogAgentFail('ownerConfirmed=true is required');
    $token = relationshipTokenCheck($db, (string) ($args['confirmation'] ?? ''), $context['keyId'], 'catalog_metadata', 'update', $hash);
    if (!$token['ok']) catalogAgentFail($token['code'] . ': ' . $token['message']);
    if ($token['replayed']) return catalogAgentResult(($token['result'] ?? []) + ['replayed' => true], 'commit');
    if ($invalid > 0) catalogAgentFail('Some updates are invalid; nothing was saved.');
    $db->exec('BEGIN IMMEDIATE');
    try {
        $saved = [];
        foreach ($updates as $record) {
            $result = catalogSaveMetadata($db, $context['actor'], $record, true);
            if (($result['saved'] ?? false) !== true) throw new InvalidArgumentException(implode('; ', $result['errors'] ?? ['metadata save failed']));
            $saved[] = $result;
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->exec('ROLLBACK');
        throw $error;
    }
    $out = ['success' => true, 'saved' => true, 'published' => false, 'savedCount' => count($saved), 'results' => $saved,
        'note' => 'Descriptive metadata saved. The original text, publication and scholarly status are unchanged.'];
    relationshipTokenUse($db, (string) $args['confirmation'], $out);
    return catalogAgentResult($out, 'commit');
}

/**
 * A connector key only ever acts with draft authority, whatever the payload says.
 *
 * @param array{actor: string, keyId: int, ownerConfirmed: bool} $context
 */
function catalogAgentRemediationCall(PDO $db, string $tool, array $args, array $context): array
{
    $session = ['actor' => $context['actor'], 'principal' => 'mcp:' . $context['keyId'], 'authority' => 'draft', 'origin' => 'mcp',
        'ownerConfirmed' => $context['ownerConfirmed']];
    $request = is_array($args['request'] ?? null) ? $args['request'] : [];
    $text = static fn (string $name): string => is_string($args[$name] ?? null) ? $args[$name] : '';
    try {
        return match ($tool) {
            'relationships_preview_remediation' => catalogAgentResult(relationshipRemediationPreview($db, $request, $session), 'preview_remediation'),
            'relationships_commit_remediation' => catalogAgentResult(relationshipRemediationCommit($db, $request, $text('confirmation'), $text('idempotencyKey'), $session), 'commit_remediation'),
            'relationships_get_remediation_operation' => catalogAgentResult(relationshipRemediationGet($db, $text('operationId'))),
            'relationships_list_remediation_operations' => catalogAgentResult(relationshipRemediationList($db,
                (int) ($args['limit'] ?? 20), (int) ($args['offset'] ?? 0), $text('relationshipId') ?: null)),
            'relationships_preview_remediation_rollback' => catalogAgentResult(relationshipRemediationRollbackPreview($db, $text('operationId'), $session), 'preview_remediation_rollback'),
            'relationships_commit_remediation_rollback' => catalogAgentResult(relationshipRemediationRollback($db, $text('operationId'), $text('reason'),
                $text('confirmation'), $text('idempotencyKey'), $session), 'commit_remediation_rollback'),
            'relationships_get_lineage' => catalogAgentResult(relationshipLineage($db, $text('relationshipId'))),
        };
    } catch (RemediationError $error) {
        catalogAgentFail($error->getMessage());
    }
}

/** Eghtanem Waqtak content-pool reads. */
function catalogAgentPoolCall(PDO $db, string $tool, array $args): array
{
    if (in_array($tool, ['catalog_get_learning_sequence', 'catalog_get_prerequisites', 'catalog_get_related_learning_items'], true)) {
        // These walk one record's neighbours; they never need the whole catalog in memory.
        return catalogAgentSequenceCall($db, $tool, $args, max(1, min(50, (int) ($args['limit'] ?? 20))));
    }
    $publishedOnly = ($args['includeDrafts'] ?? false) !== true;
    $records = catalogRecords($db);
    $records = array_values(array_filter($records, static fn (array $record): bool => !$publishedOnly
        || ($record['publicationStatus'] === 'published' && $record['publicEligibility'] !== false)));
    $duration = static function (array $record, string $mode, ?string $language = null): array {
        $details = is_array($record['mediaDetails'] ?? null) ? $record['mediaDetails'] : null;
        $audioSeconds = $record['actualAudioDuration'];
        $videoSeconds = $record['actualVideoDuration'];
        if ($details !== null && $language !== null) {
            $audioSeconds = $details['audio'][$language] ?? $audioSeconds;
            $videoSeconds = $details['video'][$language] ?? $videoSeconds;
        }
        $reading = $record['estimatedReadingDuration'];
        $audio = $audioSeconds !== null ? (int) ceil($audioSeconds / 60) : null;
        $video = $videoSeconds !== null ? (int) ceil($videoSeconds / 60) : null;
        return match ($mode) {
            'reading' => ['minutes' => $reading, 'basis' => 'estimatedReadingDuration (minutes)'],
            'listening' => ['minutes' => $audio, 'basis' => 'active ' . ($language ?? 'first') . ' audio duration / 60, rounded up'],
            'watching' => ['minutes' => $video, 'basis' => 'active ' . ($language ?? 'first') . ' video duration / 60, rounded up'],
            default => ['minutes' => $reading ?? $audio ?? $video, 'basis' => $reading !== null ? 'estimatedReadingDuration (minutes)'
                : ($audio !== null ? 'active audio duration / 60, rounded up' : ($video !== null ? 'active video duration / 60, rounded up' : 'unknown'))],
        };
    };
    $mode = (string) ($args['mode'] ?? 'any');
    $limit = max(1, min(50, (int) ($args['limit'] ?? 20)));
    $items = [];
    if ($tool === 'catalog_get_eligible_content') {
        $max = isset($args['availableMinutes']) ? (int) $args['availableMinutes'] : null;
        $topic = is_string($args['topic'] ?? null) ? $args['topic'] : null;
        $topicRecords = [];
        if ($topic !== null) {
            $topicRows = topicsList($db, ['query' => $topic]);
            $topicId = $topicRows[0]['id'] ?? null;
            if ($topicId !== null) foreach (topicsContent($db, $topicId, 500)['items'] as $mapped) if ($mapped['resolved']) $topicRecords[$mapped['contentType'] . ':' . $mapped['originalId']] = true;
        }
        foreach ($records as $record) {
            if (isset($args['contentType']) && $record['contentType'] !== $args['contentType']) continue;
            if (isset($args['language']) && !in_array($args['language'], $record['availableLanguages'], true)) continue;
            if (isset($args['difficulty']) && $record['difficultyLevel'] !== $args['difficulty']) continue;
            if ($topic !== null) {
                $key = $record['contentType'] . ':' . $record['originalId'];
                $inTopics = isset($topicRecords[$key]);
                $inRecord = in_array($topic, $record['topics'], true) || str_contains(catalogFold(implode(' ', $record['topics'])), catalogFold($topic));
                if (!$inTopics && !$inRecord) continue;
            }
            $modeCheck = match ($mode) {
                'reading' => $record['estimatedReadingDuration'] !== null || in_array('article', [$record['contentType']], true),
                'listening' => in_array('audio', $record['availableMedia'], true),
                'watching' => in_array('video', $record['availableMedia'], true),
                'activity' => $record['contentType'] === 'academy_activity',
                'quiz' => in_array($record['contentType'], ['quiz', 'academy_assessment'], true),
                'flashcard' => $record['contentType'] === 'academy_flashcard',
                default => true,
            };
            if (!$modeCheck) continue;
            $d = $duration($record, $mode, is_string($args['language'] ?? null) ? $args['language'] : null);
            if ($max !== null && ($d['minutes'] === null || $d['minutes'] > $max)) continue;
            $items[] = ['record' => catalogSummary($record), 'duration' => $d, 'durationKnown' => $d['minutes'] !== null];
            if (count($items) >= $limit) break;
        }
        $diagnostics = null;
        if ($items === []) {
            $topicId = $topic !== null ? (topicsList($db, ['query' => $topic])[0]['id'] ?? null) : null;
            $mapped = $topicId !== null ? count(topicsContent($db, $topicId, 500)['items']) : 0;
            $matchingFields = count(array_filter($records, static fn (array $r): bool => $topic !== null
                && str_contains(catalogFold(implode(' ', array_merge($r['topics'], $r['keywords']))), catalogFold($topic))));
            $durationKnown = count(array_filter($records, static fn (array $r): bool => $r['estimatedReadingDuration'] !== null
                || $r['actualAudioDuration'] !== null || $r['actualVideoDuration'] !== null));
            $diagnostics = ['reason' => $mapped === 0 && $matchingFields === 0 ? 'no_topic_mapping_or_topic_field'
                : ($durationKnown === 0 ? 'no_known_duration' : 'no_content_matches_all_filters'),
                'topicId' => $topicId, 'mappedContentForTopic' => $mapped, 'contentMatchingTopicField' => $matchingFields,
                'publishedEligibleRecords' => count($records), 'recordsWithKnownDuration' => $durationKnown,
                'note' => 'The query is not widened to unrelated content to make a result appear.'];
        }
        return catalogAgentResult(['items' => $items, 'total' => count($items), 'mode' => $mode, 'diagnostics' => $diagnostics,
            'note' => 'A duration is never estimated here; null means unmeasured. Drafts are excluded unless includeDrafts=true.']);
    }
    if ($tool === 'catalog_search_by_duration') {
        $max = (int) $args['maxMinutes'];
        $basis = (string) ($args['basis'] ?? 'any');
        foreach ($records as $record) {
            $d = $duration($record, $basis === 'audio' ? 'listening' : ($basis === 'video' ? 'watching' : ($basis === 'reading' ? 'reading' : 'any')),
                is_string($args['language'] ?? null) ? $args['language'] : null);
            if ($d['minutes'] === null || $d['minutes'] > $max) continue;
            if (isset($args['contentType']) && $record['contentType'] !== $args['contentType']) continue;
            if (isset($args['language']) && !in_array($args['language'], $record['availableLanguages'], true)) continue;
            $items[] = ['record' => catalogSummary($record), 'duration' => $d];
            if (count($items) >= $limit) break;
        }
        return catalogAgentResult(['items' => $items, 'total' => count($items), 'calculation' => 'duration <= maxMinutes; each item names its basis']);
    }
    if ($tool === 'catalog_search_by_topic') {
        $topic = (string) $args['topic'];
        $topicRows = topicsList($db, ['query' => $topic]);
        $topicId = $topicRows[0]['id'] ?? null;
        $keys = [];
        if ($topicId !== null) foreach (topicsContent($db, $topicId, 500)['items'] as $mapped) if ($mapped['resolved']) $keys[$mapped['contentType'] . ':' . $mapped['originalId']] = true;
        foreach ($records as $record) {
            $key = $record['contentType'] . ':' . $record['originalId'];
            $matches = isset($keys[$key]) || in_array($topic, $record['topics'], true)
                || str_contains(catalogFold(implode(' ', array_merge($record['topics'], $record['keywords']))), catalogFold($topic));
            if (!$matches) continue;
            if (isset($args['contentType']) && $record['contentType'] !== $args['contentType']) continue;
            if (isset($args['language']) && !in_array($args['language'], $record['availableLanguages'], true)) continue;
            $items[] = catalogSummary($record);
            if (count($items) >= $limit) break;
        }
        return catalogAgentResult(['items' => $items, 'total' => count($items), 'topicId' => $topicId]);
    }
    if ($tool === 'catalog_get_media_availability') {
        foreach ($records as $record) {
            if (isset($args['media']) && !in_array($args['media'], $record['availableMedia'], true)) continue;
            if (isset($args['contentType']) && $record['contentType'] !== $args['contentType']) continue;
            $items[] = catalogSummary($record) + ['durations' => ['audio' => $record['actualAudioDuration'], 'video' => $record['actualVideoDuration'],
                'reading' => $record['estimatedReadingDuration']], 'mediaDetails' => $record['mediaDetails'] ?? null];
            if (count($items) >= $limit) break;
        }
        return catalogAgentResult(['items' => $items, 'total' => count($items)]);
    }
    if ($tool === 'catalog_get_content_pool_coverage') {
        $total = count($records);
        $withAnyDuration = count(array_filter($records, static fn (array $r): bool => $r['estimatedReadingDuration'] !== null || $r['actualAudioDuration'] !== null || $r['actualVideoDuration'] !== null));
        $audio = count(array_filter($records, static fn (array $r): bool => in_array('audio', $r['availableMedia'], true)));
        $video = count(array_filter($records, static fn (array $r): bool => in_array('video', $r['availableMedia'], true)));
        $subtitles = count(array_filter($records, static fn (array $r): bool => is_array($r['mediaDetails']['subtitles'] ?? null) && $r['mediaDetails']['subtitles'] !== []));
        $byLanguage = [];
        foreach ($records as $record) foreach ($record['availableLanguages'] as $language) $byLanguage[$language] = ($byLanguage[$language] ?? 0) + 1;
        return catalogAgentResult(['total' => $total, 'byLanguage' => $byLanguage,
            'durationKnown' => graphRatio($withAnyDuration, $total, 'records with any measured/estimated duration / published eligible records'),
            'audioAvailable' => graphRatio($audio, $total, 'records with audio / published eligible records'),
            'videoAvailable' => graphRatio($video, $total, 'records with video / published eligible records'),
            'subtitlesAvailable' => graphRatio($subtitles, $total, 'records with an active subtitle slot / published eligible records'),
            'note' => 'Draft or ineligible content is excluded; a null duration is not estimated.']);
    }
    catalogAgentFail('Unsupported content-pool tool');
}

function catalogAgentSequenceCall(PDO $db, string $tool, array $args, int $limit): array
{
    {
        $type = is_string($args['contentType'] ?? null) && $args['contentType'] !== '' ? $args['contentType'] : null;
        $id = (string) ($args['id'] ?? '');
        $resolved = catalogResolveOne($db, $id, $type);
        if (!$resolved['success']) catalogAgentFail($resolved['code'] . ': ' . $resolved['message']);
        $type = $resolved['record']['contentType']; $id = $resolved['record']['originalId'];
        $rows = relationshipForContent($db, $type, $id);
        if ($tool === 'catalog_get_related_learning_items') {
            $types = ['related_lesson', 'related_activity', 'related_quiz', 'related_article', 'further_reading', 'related_story'];
            $out = [];
            foreach (array_merge($rows['outgoing'], $rows['incoming']) as $row) {
                if (!in_array($row['relationType'], $types, true)) continue;
                $otherType = $row['sourceType'] === $type && $row['sourceId'] === $id ? $row['targetType'] : $row['sourceType'];
                $otherId = $row['sourceType'] === $type && $row['sourceId'] === $id ? $row['targetId'] : $row['sourceId'];
                $other = catalogResolveOne($db, $otherId, $otherType);
                $out[] = ['relationshipId' => $row['id'], 'relationType' => $row['relationType'], 'resolved' => $other['success'],
                    'record' => $other['success'] ? catalogSummary($other['record']) : null];
                if (count($out) >= $limit) break;
            }
            return catalogAgentResult(['items' => $out, 'total' => count($out)]);
        }
        $chain = [];
        $wanted = $tool === 'catalog_get_prerequisites' ? ['prerequisite'] : ['next_in_sequence', 'prerequisite'];
        $current = [$type, $id];
        $seen = [$type . ':' . $id => true];
        $depth = max(1, min(10, (int) ($args['depth'] ?? 4)));
        for ($step = 0; $step < $depth; $step++) {
            $found = null;
            foreach (relationshipAllCurrent($db) as $row) {
                if (!in_array($row['relationType'], $wanted, true)) continue;
                if ($row['sourceType'] === $current[0] && $row['sourceId'] === $current[1] && ($tool !== 'catalog_get_prerequisites' || $row['relationType'] === 'prerequisite')) {
                    $found = [$row['targetType'], $row['targetId'], $row];
                    break;
                }
                if ($tool === 'catalog_get_prerequisites' && $row['targetType'] === $current[0] && $row['targetId'] === $current[1]) {
                    $found = [$row['sourceType'], $row['sourceId'], $row];
                    break;
                }
            }
            if ($found === null) break;
            $key = $found[0] . ':' . $found[1];
            if (isset($seen[$key])) break;
            $seen[$key] = true;
            $next = catalogResolveOne($db, $found[1], $found[0]);
            $chain[] = ['relationshipId' => $found[2]['id'], 'relationType' => $found[2]['relationType'], 'resolved' => $next['success'],
                'record' => $next['success'] ? catalogSummary($next['record']) : null];
            if (!$next['success']) break;
            $current = [$next['record']['contentType'], $next['record']['originalId']];
        }
        $payload = ['start' => catalogCanonicalId($type, $id), 'steps' => $chain, 'length' => count($chain)];
        if ($tool === 'catalog_get_learning_sequence') {
            require_once __DIR__ . '/catalog-sequence.php';
            $payload['structure'] = catalogStructuralSequence($db, $resolved['record']);
        }
        return catalogAgentResult($payload);
    }
}
