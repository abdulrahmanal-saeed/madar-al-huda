<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/relationships-v2.php';
require_once __DIR__ . '/topics.php';

/*
 * Import and export of content-catalog and relationship packages (MCP V2).
 *
 * A package is never trusted because it names a file: the manifest, schema
 * version and each record are validated. Relationships that already exist
 * (including the legacy hadith and academy stores) are reported as
 * duplicates, never inserted a second time. Unknown identifiers go to the
 * unresolved queue; no placeholder content is created.
 *
 * A confirmed import saves drafts only. It never publishes and never changes
 * a draft into a published record.
 */

const CATALOG_IMPORT_SCHEMA_VERSION = 2;
const CATALOG_IMPORT_MAX_RECORDS = 1000;
const CATALOG_IMPORT_MAX_BYTES = 4194304;

function catalogImportContract(): array
{
    return [
        'schemaVersion' => CATALOG_IMPORT_SCHEMA_VERSION,
        'maxRecordsPerFile' => CATALOG_IMPORT_MAX_RECORDS,
        'maxRequestBytes' => CATALOG_IMPORT_MAX_BYTES,
        'acceptedFiles' => [
            'import-manifest.json' => 'manifest: schemaVersion, packageId, source, generatedAt, counts, files with sha256 (optional)',
            'content-catalog.json' => 'records: contentType, originalId, descriptive fields only',
            'relationship-types.json' => 'registry check; the code registry is authoritative',
            'relationships-master.json' => 'relationships: schemaVersion 2 records',
            'topics-taxonomy.json' => 'topics: id, title.ar/en, parentTopicId, synonyms, relatedTopics, reviewStatus',
            'content-topic-mappings.json' => 'mappings: contentType, originalId, topicId',
            'existing-relationships.json' => 'relationships already in a store; matched, never re-created',
            'new-relationships.json' => 'new draft proposals',
            'relationship-update-proposals.json' => 'updates with expectedRevision',
            'unresolved-identifiers.json' => 'references that could not be resolved',
            'validation-report.json' => 'read only; not applied',
            'scientific-review-queue.json' => 'read only; not applied',
            'content-sequences.json' => 'sequenceOrder and prerequisites applied as catalog metadata',
            'content-duration-metadata.json' => 'reading/audio/video durations applied as catalog metadata (never estimated)',
            'eghtanem-waqtak-content-pool.json' => 'publicEligibility and descriptive fields applied as catalog metadata',
            'eghtanem-waqtak-eligibility.json' => 'publicEligibility and descriptive fields applied as catalog metadata',
            'duplicate-relationships.json' => 'read-only report; never imported as relationships',
            'scientific-review-queue.json' => 'read-only report; review decisions stay human',
            'validation-report.json' => 'read-only report; never applied',
        ],
        'rules' => [
            'Supported content types come from catalog_list_types; unknown types are refused.',
            'A record of a locally owned type must resolve in its own store; a package cannot create phantom content.',
            'Package-owned types (Ramadan, Tafsir Journey, future journeys) may be defined by content-catalog.json metadata.',
            'A relationship is saved only when both ends resolve and the relation type allows the pair.',
            'A record whose end does not resolve goes to the unresolved queue, not to the graph.',
            'Existing relationships (universal or legacy) are reported as duplicates; nothing is written twice.',
            'Publication state is never imported as published: imports are drafts.',
            'No AI output is treated as evidence. The package must carry its own references.',
        ],
    ];
}

/** Packages may shape a file as a list, {records: []}, or {relationships: []}. */
function catalogImportList(array $package, array $keys): array
{
    foreach ($keys as $key) {
        $value = $package[$key] ?? null;
        if (is_array($value) && array_is_list($value)) return $value;
        if (is_array($value)) {
            foreach (['records', 'items', 'relationships', 'topics', 'mappings', 'types'] as $inner) {
                if (isset($value[$inner]) && is_array($value[$inner]) && array_is_list($value[$inner])) return $value[$inner];
            }
        }
    }
    return [];
}

/** The import id: a hash of the semantic package, so a retried upload is the same import. */
function catalogImportHash(array $package): string
{
    unset($package['importManifest']['generatedAt'], $package['importManifest']['uploadedAt']);
    return hash('sha256', json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function catalogImportStatus(PDO $db): array
{
    relationshipTables($db);
    $rows = $db->query('SELECT * FROM relationship_imports ORDER BY created_at DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    $imports = [];
    foreach ($rows as $r) {
        $chunks = $db->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN state = \'committed\' THEN 1 ELSE 0 END) AS committed FROM relationship_import_chunks WHERE import_id = ?');
        $chunks->execute([(string) $r['id']]);
        $chunkStats = $chunks->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'committed' => 0];
        $imports[] = [
            'id' => $r['id'], 'packageHash' => $r['package_hash'], 'schemaVersion' => (int) $r['schema_version'],
            'state' => $r['state'], 'manifest' => json_decode((string) $r['manifest'], true) ?: [],
            'created' => (int) $r['created'], 'updated' => (int) $r['updated'], 'unchanged' => (int) $r['unchanged'],
            'duplicates' => (int) $r['duplicates'], 'unresolved' => (int) $r['unresolved'], 'invalid' => (int) $r['invalid'],
            'chunks' => (int) $chunkStats['total'], 'chunksCommitted' => (int) $chunkStats['committed'],
            'at' => (int) $r['created_at'], 'updatedAt' => (int) $r['updated_at'], 'actor' => $r['actor'],
        ];
    }
    return ['imports' => $imports];
}

/** Whether a relationship id already exists anywhere (universal or legacy). */
function catalogImportExistingIds(PDO $db): array
{
    $ids = [];
    foreach (relationshipAll($db) as $row) $ids[$row['id']] = $row;
    return $ids;
}

/** The universal record with the same logical link and relation type, if any. */
function catalogImportUniversalMatch(PDO $db, array $record): ?array
{
    relationshipTables($db);
    $query = $db->prepare('SELECT * FROM relationship_records WHERE relation_type = ? AND
        ((source_type = ? AND source_id = ? AND target_type = ? AND target_id = ?)
         OR (direction = \'symmetric\' AND source_type = ? AND source_id = ? AND target_type = ? AND target_id = ?)) LIMIT 1');
    $query->execute([$record['relationType'], $record['sourceType'], $record['sourceId'], $record['targetType'], $record['targetId'],
        $record['targetType'], $record['targetId'], $record['sourceType'], $record['sourceId']]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : relationshipFromRow($row);
}

/** The existing record with the same logical link, whatever its id or store. */
function catalogImportLogicalMatch(array $existing, array $record): ?array
{
    foreach ($existing as $other) {
        if ($other['relationType'] !== $record['relationType']) continue;
        $same = $other['sourceType'] === $record['sourceType'] && $other['sourceId'] === $record['sourceId']
            && $other['targetType'] === $record['targetType'] && $other['targetId'] === $record['targetId'];
        $reverse = $other['direction'] === 'symmetric' && $other['sourceType'] === $record['targetType']
            && $other['sourceId'] === $record['targetId'] && $other['targetType'] === $record['sourceType'] && $other['targetId'] === $record['sourceId'];
        if ($same || $reverse) return $other;
    }
    return null;
}

/**
 * Validate a package without saving.
 *
 * @return array{
 *   success: bool, valid: bool, packageHash: string, counts: array<string,int>,
 *   catalog: list<array>, relationships: list<array>, topics: list<array>, mappings: list<array>,
 *   unresolved: list<array>, errors: list<string>, warnings: list<string>
 * }
 */
function catalogImportValidate(PDO $db, array $package): array
{
    relationshipTables($db);
    $errors = [];
    $warnings = [];
    $manifest = $package['importManifest'] ?? $package['manifest'] ?? [];
    if (!is_array($manifest)) $manifest = [];
    $schema = (int) ($manifest['schemaVersion'] ?? $package['schemaVersion'] ?? 0);
    if ($schema !== CATALOG_IMPORT_SCHEMA_VERSION) $errors[] = 'manifest.schemaVersion must be ' . CATALOG_IMPORT_SCHEMA_VERSION;
    if (is_array($manifest['files'] ?? null)) {
        foreach ($manifest['files'] as $name => $facts) {
            if (is_array($facts) && isset($facts['sha256']) && is_string($facts['sha256']) && preg_match('/^[a-f0-9]{64}$/', $facts['sha256']) !== 1) {
                $warnings[] = 'manifest.files.' . $name . '.sha256 is not a sha256; not verified here';
            }
        }
    }
    $packageHash = catalogImportHash($package);
    $counts = ['catalog' => 0, 'relationships' => 0, 'updated' => 0, 'topics' => 0, 'mappings' => 0, 'unresolved' => 0, 'invalid' => 0, 'duplicates' => 0, 'unchanged' => 0];
    $catalog = [];
    $catalogRecords = catalogImportList($package, ['contentCatalog', 'content-catalog', 'catalog']);
    foreach ($catalogRecords as $index => $record) {
        if (!is_array($record) || array_is_list($record)) { $catalog[] = ['index' => $index, 'outcome' => 'invalid', 'errors' => ['object required']]; $counts['invalid']++; continue; }
        $type = $record['contentType'] ?? null;
        $id = $record['originalId'] ?? $record['id'] ?? null;
        $recordErrors = [];
        if (!is_string($type) || catalogType($type) === null) $recordErrors[] = 'contentType: unsupported';
        if (!is_string($id) || $id === '') $recordErrors[] = 'originalId: required';
        if ($recordErrors === []) {
            $definition = catalogType($type);
            $existing = catalogResolveOne($db, $id, $type);
            if (!$definition['extensible'] && !$existing['success']) $recordErrors[] = 'content: not in the local store; the package cannot create it';
            $meta = $record;
            $meta['originalId'] = $id;
            $metaErrors = catalogValidateMetadata($meta);
            if ($metaErrors !== [] && $existing['success']) $recordErrors = array_merge($recordErrors, $metaErrors);
            if ($metaErrors === []) {
                $revisions = catalogRevisions($db, $type, $id);
                $currentMeta = $revisions === [] ? null : (int) $revisions[0]['revision'];
                if ($currentMeta !== null && !is_int($record['expectedRevision'] ?? null)) {
                    $recordErrors[] = 'expectedRevision: metadata already exists at revision ' . $currentMeta;
                } elseif ($currentMeta !== null && (int) $record['expectedRevision'] !== $currentMeta) {
                    $recordErrors[] = 'expectedRevision: metadata is at revision ' . $currentMeta;
                }
            }
        }
        $outcome = $recordErrors === [] ? 'accepted' : 'invalid';
        if ($outcome === 'invalid') $counts['invalid']++;
        $catalog[] = ['index' => $index, 'canonicalId' => is_string($type) && is_string($id) ? catalogCanonicalId($type, $id) : null,
            'outcome' => $outcome, 'errors' => $recordErrors, 'record' => $record];
        $counts['catalog']++;
    }
    // Descriptive files that are safe to apply: sequences, duration metadata and Eghtanem pool eligibility.
    $extraSources = [
        'content-sequences' => ['content-sequences', 'contentSequences'],
        'content-duration-metadata' => ['content-duration-metadata', 'contentDurationMetadata'],
        'eghtanem-waqtak-content-pool' => ['eghtanem-waqtak-content-pool', 'eghtanemWaqtakContentPool'],
        'eghtanem-waqtak-eligibility' => ['eghtanem-waqtak-eligibility', 'eghtanemWaqtakEligibility'],
    ];
    foreach ($extraSources as $source => $keys) {
        foreach (catalogImportList($package, $keys) as $record) {
            if (!is_array($record) || array_is_list($record)) { $counts['invalid']++; continue; }
            $type = $record['contentType'] ?? null;
            $id = $record['originalId'] ?? $record['id'] ?? null;
            if (!is_string($type) || catalogType($type) === null || !is_string($id) || $id === '') {
                $catalog[] = ['index' => count($catalog), 'contentType' => $type, 'originalId' => $id, 'outcome' => 'invalid',
                    'errors' => [$source . ': contentType and originalId are required'], 'record' => $record];
                $counts['invalid']++;
                continue;
            }
            $meta = ['contentType' => $type, 'originalId' => $id];
            foreach (catalogEditableFields() as $field) if (array_key_exists($field, $record)) $meta[$field] = $record[$field];
            $metaErrors = catalogValidateMetadata($meta);
            $resolved = catalogResolveOne($db, $id, $type);
            if (!$resolved['success'] && !(catalogType($type)['extensible'] ?? false)) $metaErrors[] = 'content: not found in its own store';
            $existingRevisions = catalogRevisions($db, $type, $id);
            if ($existingRevisions !== []) {
                $current = (int) $existingRevisions[0]['revision'];
                $expected = $record['expectedRevision'] ?? null;
                if (!is_int($expected)) $metaErrors[] = 'expectedRevision: metadata already exists at revision ' . $current;
                elseif ($expected !== $current) $metaErrors[] = 'expectedRevision: metadata is at revision ' . $current . ', not ' . $expected;
            }
            if ($metaErrors !== []) {
                $catalog[] = ['index' => count($catalog), 'contentType' => $type, 'originalId' => $id, 'outcome' => 'invalid',
                    'errors' => $metaErrors, 'record' => $record];
                $counts['invalid']++;
                continue;
            }
            $merged = false;
            foreach ($catalog as &$item) {
                if (($item['outcome'] ?? '') === 'accepted' && ($item['record']['contentType'] ?? null) === $type
                    && ($item['record']['originalId'] ?? null) === $id) {
                    $item['record'] = array_merge($item['record'], $meta);
                    $item['sourceFiles'][] = $source;
                    $merged = true;
                    break;
                }
            }
            unset($item);
            if (!$merged) {
                $catalog[] = ['index' => count($catalog), 'canonicalId' => catalogCanonicalId($type, $id), 'outcome' => 'accepted',
                    'errors' => [], 'record' => $meta, 'sourceFiles' => [$source]];
                $counts['catalog']++;
            }
        }
    }
    // Package-owned records resolve inside the same package during preview, as drafts.
    if (count($catalogRecords) > CATALOG_IMPORT_MAX_RECORDS) $errors[] = 'contentCatalog: at most ' . CATALOG_IMPORT_MAX_RECORDS . ' records per package';
    $proposedContent = [];
    foreach ($catalog as $item) {
        if (($item['outcome'] ?? '') !== 'accepted') continue;
        $record = $item['record'];
        if (is_string($record['contentType'] ?? null) && is_string($record['originalId'] ?? null)) {
            $proposedContent[$record['contentType'] . ':' . $record['originalId']] = ['publicationStatus' => $record['publicationStatus'] ?? 'draft'];
        }
    }
    $relationshipInput = [];
    $relationshipFromExisting = [];
    $relationshipFromUpdate = [];
    foreach (['relationshipsMaster', 'relationships-master', 'newRelationships', 'new-relationships', 'existingRelationships', 'existing-relationships', 'relationshipUpdateProposals', 'relationship-update-proposals'] as $key) {
        $isExistingFile = str_contains($key, 'existing');
        $isUpdateFile = str_contains($key, 'update');
        foreach (catalogImportList($package, [$key]) as $record) {
            if (is_array($record)) {
                $relationshipInput[] = $record;
                $relationshipFromExisting[] = $isExistingFile;
                $relationshipFromUpdate[] = $isUpdateFile;
            }
        }
    }
    $relationships = [];
    $unresolved = [];
    $legacyExisting = array_merge(relationshipLegacyHadith($db), relationshipLegacyAcademy($db));
    $seen = [];
    foreach ($relationshipInput as $index => $record) {
        $isUpdate = ($relationshipFromUpdate[$index] ?? false) === true;
        $check = relationshipCheck($db, $record, $isUpdate, $proposedContent);
        $id = is_string($record['id'] ?? null) ? $record['id'] : relationshipExpectedId($check['record']);
        $outcome = 'accepted';
        if ($check['errors'] !== []) {
            $unresolvedCodes = ['UNRESOLVED_SOURCE', 'UNRESOLVED_TARGET', 'NOT_FOUND', 'UNSUPPORTED_TYPE'];
            $isUnresolved = array_filter($check['errors'], static fn (array $e): bool => in_array($e['code'], $unresolvedCodes, true)) !== [];
            $outcome = $isUnresolved ? 'unresolved' : 'invalid';
            if ($isUnresolved) {
                $unresolved[] = ['index' => $index, 'id' => $id, 'payload' => $record, 'reason' => implode('; ', array_column($check['errors'], 'message'))];
                $counts['unresolved']++;
            } else {
                $counts['invalid']++;
            }
        } elseif ($isUpdate) {
            $existing = $id !== null ? relationshipRow($db, $id) : null;
            if ($existing === null) {
                $check['errors'][] = ['code' => 'NOT_FOUND', 'message' => 'no existing relationship for this update proposal'];
                $outcome = 'invalid';
                $counts['invalid']++;
            } elseif ($existing['readOnly']) {
                $check['errors'][] = ['code' => 'LEGACY_READ_ONLY', 'message' => 'legacy relationships are updated in their own store'];
                $outcome = 'conflicts';
                $counts['conflicts']++;
            } elseif (relationshipRemediationLock($db, (string) $id) === 'superseded') {
                $check['errors'][] = ['code' => 'SUPERSEDED', 'message' => 'this relationship was replaced or retired; see its lineage'];
                $outcome = 'conflicts';
                $counts['conflicts']++;
            } elseif ($existing['publicationStatus'] === 'published') {
                $check['errors'][] = ['code' => 'PUBLISHED_IMMUTABLE', 'message' => 'published relationships are not updated by an import'];
                $outcome = 'conflicts';
                $counts['conflicts']++;
            } elseif (!is_int($record['expectedRevision'] ?? null)) {
                $check['errors'][] = ['code' => 'MISSING_REVISION', 'message' => 'expectedRevision is required for an update proposal'];
                $outcome = 'invalid';
                $counts['invalid']++;
            } elseif ((int) $record['expectedRevision'] !== $existing['revision']) {
                $check['errors'][] = ['code' => 'REVISION_MISMATCH', 'message' => 'relationship revision is ' . $existing['revision'] . ', not ' . (int) $record['expectedRevision']];
                $outcome = 'conflicts';
                $counts['conflicts']++;
            } else {
                $counts['updated']++;
            }
        } elseif ($id !== null && relationshipRow($db, $id) !== null) {
            $outcome = 'duplicate';
            $counts['duplicates']++;
        } elseif (($match = catalogImportUniversalMatch($db, $check['record']) ?? catalogImportLogicalMatch($legacyExisting, $check['record'])) !== null) {
            $outcome = 'duplicate';
            $counts['duplicates']++;
            $check['warnings'][] = 'the same link already exists as ' . ($match['sourceStore'] ?? 'universal') . ' relationship ' . $match['id'];
        } elseif ($id !== null && isset($seen[$id])) {
            $outcome = 'duplicate';
            $counts['duplicates']++;
        } elseif (($relationshipFromExisting[$index] ?? false) === true) {
            // A file of existing relationships is a census, not a create list: never insert one as new.
            $outcome = 'duplicate';
            $counts['duplicates']++;
            $check['warnings'][] = 'listed under existing-relationships but not found on this server; not created';
        } else {
            $counts['relationships']++;
        }
        if ($id !== null) $seen[$id] ??= $index;
        $relationships[] = ['index' => $index, 'id' => $id, 'operation' => $isUpdate ? 'update' : 'create',
            'outcome' => $outcome, 'errors' => $check['errors'], 'warnings' => $check['warnings'],
            'blockers' => $check['blockers'], 'record' => $check['record'], 'expectedRevision' => $record['expectedRevision'] ?? null];
    }
    foreach (catalogImportList($package, ['unresolvedIdentifiers', 'unresolved-identifiers']) as $row) {
        if (!is_array($row)) continue;
        $unresolved[] = ['index' => count($unresolved), 'id' => is_string($row['id'] ?? null) ? $row['id'] : null, 'payload' => $row,
            'reason' => (string) ($row['reason'] ?? 'reported by the package')];
        $counts['unresolved']++;
    }
    $topics = [];
    $topicInput = catalogImportList($package, ['topicsTaxonomy', 'topics-taxonomy', 'topics']);
    if ($topicInput !== []) {
        try {
            $topics = topicsValidateBatch($db, ['topics' => $topicInput]);
            foreach ($topics as $topic) if ($topic['errors'] !== []) $counts['invalid']++;
            $counts['topics'] = count(array_filter($topics, static fn (array $t): bool => $t['errors'] === []));
        } catch (InvalidArgumentException $error) { $errors[] = $error->getMessage(); }
    }
    $mappings = [];
    $mappingInput = catalogImportList($package, ['contentTopicMappings', 'content-topic-mappings', 'mappings']);
    if ($mappingInput !== []) {
        try {
            $mappings = topicMappingsValidateBatch($db, ['mappings' => $mappingInput]);
            $proposedTopics = [];
            foreach ($topics as $topic) if ($topic['errors'] === [] && is_string($topic['record']['id'] ?? null)) $proposedTopics[$topic['record']['id']] = true;
            // A mapping may point at content/topics defined earlier in the same package.
            foreach ($mappings as &$mapping) {
                if ($mapping['errors'] === []) continue;
                $ref = $mapping['mapping'];
                $remaining = [];
                foreach ($mapping['errors'] as $error) {
                    $isTopic = str_contains($error, 'topicId') && isset($proposedTopics[(string) ($ref['topicId'] ?? '')]);
                    $isContent = str_contains($error, 'content') && isset($proposedContent[(string) ($ref['contentType'] ?? '') . ':' . (string) ($ref['originalId'] ?? '')]);
                    if (!$isTopic && !$isContent) $remaining[] = $error;
                }
                $mapping['errors'] = $remaining;
                $mapping['outcome'] = $remaining === [] ? 'mapped' : 'invalid';
            }
            unset($mapping);
            foreach ($mappings as $mapping) if ($mapping['errors'] !== []) $counts['invalid']++;
            $counts['mappings'] = count(array_filter($mappings, static fn (array $m): bool => $m['errors'] === []));
        } catch (InvalidArgumentException $error) { $errors[] = $error->getMessage(); }
    }
    // Report files are evidence for the owner, not data to import.
    $reports = [];
    foreach (['duplicate-relationships', 'duplicateRelationships', 'scientific-review-queue', 'scientificReviewQueue',
        'validation-report', 'validationReport'] as $key) {
        $value = $package[$key] ?? null;
        if ($value === null) continue;
        $reports[$key] = is_array($value) ? count($value) : 1;
    }
    $typeReport = ['checked' => 0, 'unknown' => [], 'missing' => []];
    $typeInput = catalogImportList($package, ['relationship-types', 'relationshipTypes']);
    if ($typeInput !== []) {
        $known = array_keys(relationshipTypes());
        $seenTypes = [];
        foreach ($typeInput as $row) {
            $code = is_array($row) ? (string) ($row['code'] ?? $row['id'] ?? '') : (is_string($row) ? $row : '');
            if ($code === '') continue;
            $typeReport['checked']++;
            $seenTypes[$code] = true;
            if (!in_array($code, $known, true)) $typeReport['unknown'][] = $code;
        }
        foreach ($known as $code) if (!isset($seenTypes[$code])) $typeReport['missing'][] = $code;
        if ($typeReport['unknown'] !== []) $warnings[] = 'relationship-types contains unknown codes: ' . implode(', ', $typeReport['unknown']);
    }
    return ['success' => $errors === [], 'valid' => $errors === [] && $counts['invalid'] === 0,
        'packageHash' => $packageHash, 'manifest' => $manifest, 'counts' => $counts, 'catalog' => $catalog,
        'relationships' => $relationships, 'topics' => $topics, 'mappings' => $mappings, 'unresolved' => $unresolved,
        'reports' => $reports, 'relationshipTypes' => $typeReport,
        'errors' => $errors, 'warnings' => array_values(array_unique($warnings)),
        'note' => 'Nothing was saved. A valid package may still contain unresolved references; those are queued, not linked.'];
}

/**
 * Preview (no token) or commit (token + ownerConfirmed) a package.
 */
function catalogImportRun(PDO $db, array $package, array $context, ?string $confirmation = null): array
{
    relationshipTables($db);
    $validation = catalogImportValidate($db, $package);
    if ($context['preparesOnly'] ?? false) catalogRefuseDecisions(array_column($validation['catalog'], 'record'), $validation['topics']);
    $hash = $validation['packageHash'];
    if ($confirmation === null) {
        $token = relationshipToken($db, (int) $context['keyId'], 'catalog_import', 'import', $hash);
        return $validation + ['saved' => false, 'published' => false, 'confirmationRequired' => true,
            'confirmation' => $token, 'expiresInSeconds' => RELATIONSHIP_TOKEN_TTL];
    }
    if (($context['ownerConfirmed'] ?? false) !== true) throw new InvalidArgumentException('Explicit owner confirmation is required');
    $token = relationshipTokenCheck($db, $confirmation, (int) $context['keyId'], 'catalog_import', 'import', $hash);
    if (!$token['ok']) throw new InvalidArgumentException($token['code'] . ': ' . $token['message']);
    if ($token['replayed']) return ($token['result'] ?? []) + ['replayed' => true];
    if (!$validation['valid']) throw new InvalidArgumentException('The package is not valid; nothing was imported.');
    // Idempotency/resume by package hash: a retried upload is the same import.
    $previous = $db->prepare('SELECT * FROM relationship_imports WHERE package_hash = ?');
    $previous->execute([$hash]);
    $previousImport = $previous->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($previousImport !== null && $previousImport['state'] === 'committed') {
        return ['success' => true, 'saved' => true, 'alreadyImported' => true, 'importId' => $previousImport['id'],
            'note' => 'This exact package was already imported; nothing was written again.'];
    }
    $importId = $previousImport['id'] ?? ('imp-' . substr($hash, 0, 16));
    $resume = $previousImport !== null;
    $actor = (string) $context['actor'];
    $now = time();
    $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'duplicates' => 0, 'invalid' => 0, 'unresolved' => 0,
        'topics' => 0, 'mappings' => 0, 'chunksCommitted' => 0];
    // First part: catalog metadata, unresolved queue, topics and mappings. It runs once per package.
    if (!$resume) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            foreach ($validation['catalog'] as $item) {
                if ($item['outcome'] !== 'accepted') { $counts['invalid']++; continue; }
                $record = $item['record'];
                $record['originalId'] = $record['originalId'] ?? $record['id'];
                $saved = catalogSaveMetadata($db, $actor . ' (import ' . $importId . ')', $record, true);
                if (($saved['saved'] ?? false) === true) $counts['created']++;
            }
            foreach ($validation['unresolved'] as $item) {
                $db->prepare('INSERT INTO relationship_unresolved (payload, reason, import_id, status, created_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([catalogJson($item['payload']), $item['reason'], $importId, 'open', $now]);
                $counts['unresolved']++;
            }
            if ($validation['topics'] !== []) {
                $result = topicsCommit($db, ['topics' => array_map(static fn (array $t): array => $t['record'], array_filter($validation['topics'], static fn (array $t): bool => $t['errors'] === []))], $actor, false);
                $counts['topics'] = $result['created'] + $result['updated'];
            }
            if ($validation['mappings'] !== []) {
                $result = topicMappingsCommit($db, ['mappings' => array_map(static fn (array $m): array => $m['mapping'], array_filter($validation['mappings'], static fn (array $m): bool => $m['errors'] === []))], $actor, false);
                $counts['mappings'] = $result['mapped'];
            }
            $db->prepare('INSERT INTO relationship_imports (id, package_hash, schema_version, state, manifest, created, updated, unchanged, duplicates, unresolved, invalid, created_at, updated_at, actor)
                VALUES (?, ?, ?, ?, ?, 0, 0, 0, 0, 0, 0, ?, ?, ?)')
                ->execute([$importId, $hash, CATALOG_IMPORT_SCHEMA_VERSION, 'partial', catalogJson($validation['manifest']), $now, $now, $actor]);
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            catalogRollback($db);
            throw $error;
        }
    }
    // Relationships are chunked (200 each) so a large package is resumable and each chunk is atomic.
    $accepted = array_values(array_filter($validation['relationships'], static fn (array $r): bool => $r['outcome'] === 'accepted'));
    $chunks = array_chunk($accepted, RELATIONSHIP_MAX_BATCH);
    if ($resume) {
        $prior = $db->prepare('SELECT COALESCE(SUM(created), 0) AS created, COALESCE(SUM(updated), 0) AS updated
            FROM relationship_import_chunks WHERE import_id = ? AND state = \'committed\'');
        $prior->execute([$importId]);
        $prior = $prior->fetch(PDO::FETCH_ASSOC) ?: ['created' => 0, 'updated' => 0];
        $counts['created'] = max(0, (int) $previousImport['created'] - (int) $prior['created']);
        $counts['updated'] = max(0, (int) $previousImport['updated'] - (int) $prior['updated']);
        $counts['duplicates'] = (int) $previousImport['duplicates'];
        $counts['unresolved'] = (int) $previousImport['unresolved'];
        $counts['invalid'] = (int) $previousImport['invalid'];
    } else {
        $counts['duplicates'] = $validation['counts']['duplicates'] ?? 0;
        $counts['unresolved'] = $validation['counts']['unresolved'] ?? 0;
        $counts['invalid'] = $validation['counts']['invalid'] ?? 0;
    }
    foreach ($chunks as $chunkIndex => $items) {
        $chunkHash = hash('sha256', catalogJson(array_map(static fn (array $r): array => ['id' => $r['id'], 'record' => $r['record']], $items)));
        $row = $db->prepare('SELECT * FROM relationship_import_chunks WHERE import_id = ? AND chunk_index = ?');
        $row->execute([$importId, $chunkIndex]);
        $chunkRow = $row->fetch(PDO::FETCH_ASSOC);
        if ($chunkRow !== false && $chunkRow['state'] === 'committed' && $chunkRow['chunk_hash'] === $chunkHash) {
            $counts['created'] += (int) $chunkRow['created'];
            $counts['updated'] += (int) $chunkRow['updated'];
            $counts['chunksCommitted']++;
            continue;
        }
        $db->exec('BEGIN IMMEDIATE');
        try {
            $chunkCreated = 0; $chunkUpdated = 0;
            foreach ($items as $item) {
                $record = $item['record'];
                $record['id'] = $item['id'];
                $isUpdate = ($item['operation'] ?? 'create') === 'update';
                relationshipStore($db, $record, $actor, $isUpdate, $importId);
                if ($isUpdate) $chunkUpdated++; else $chunkCreated++;
            }
            $db->prepare('INSERT INTO relationship_import_chunks (import_id, chunk_index, chunk_hash, state, created, updated, skipped, detail, at)
                VALUES (?, ?, ?, \'committed\', ?, ?, 0, \'\', ?)
                ON CONFLICT(import_id, chunk_index) DO UPDATE SET chunk_hash = excluded.chunk_hash, state = \'committed\',
                    created = excluded.created, updated = excluded.updated, at = excluded.at')
                ->execute([$importId, $chunkIndex, $chunkHash, $chunkCreated, $chunkUpdated, time()]);
            $db->exec('COMMIT');
            $counts['created'] += $chunkCreated;
            $counts['updated'] += $chunkUpdated;
            $counts['chunksCommitted']++;
        } catch (Throwable $error) {
            catalogRollback($db);
            $db->prepare('INSERT INTO relationship_import_chunks (import_id, chunk_index, chunk_hash, state, created, updated, skipped, detail, at)
                VALUES (?, ?, ?, \'failed\', 0, 0, 0, ?, ?)
                ON CONFLICT(import_id, chunk_index) DO UPDATE SET state = \'failed\', detail = excluded.detail, at = excluded.at')
                ->execute([$importId, $chunkIndex, $chunkHash, mb_substr($error->getMessage(), 0, 300), time()]);
            $db->prepare("UPDATE relationship_imports SET state = 'partial', updated_at = ? WHERE id = ?")->execute([time(), $importId]);
            throw new InvalidArgumentException('Import stopped at chunk ' . $chunkIndex . ': ' . $error->getMessage()
                . '. Committed chunks are kept; retry the same package to resume.');
        }
    }
    $db->prepare("UPDATE relationship_imports SET state = 'committed', created = ?, updated = ?, unchanged = ?, duplicates = ?, unresolved = ?, invalid = ?, updated_at = ? WHERE id = ?")
        ->execute([$counts['created'], $counts['updated'], $counts['unchanged'], $counts['duplicates'], $counts['unresolved'], $counts['invalid'], time(), $importId]);
    if (function_exists('audit')) audit($db, $actor, 'catalog_import_commit', 'catalog_import', $importId . ' · ' . $counts['created'] . ' created · ' . count($chunks) . ' chunks');
    $out = ['success' => true, 'saved' => true, 'published' => false, 'importId' => $importId,
        'counts' => $counts, 'resumable' => true, 'chunks' => count($chunks),
        'note' => 'Imported as drafts in atomic 200-relationship chunks. Existing relationships were matched, not duplicated. Publication remains a human step.'];
    relationshipTokenUse($db, $confirmation, $out);
    return $out;
}

/** A person closes one queued reference: resolved or rejected. Nothing is linked automatically. */
function catalogUnresolvedSet(PDO $db, int $id, string $status, string $actor): array
{
    relationshipTables($db);
    if (!in_array($status, ['resolved', 'rejected'], true)) throw new InvalidArgumentException('status must be resolved or rejected');
    $row = $db->prepare('SELECT * FROM relationship_unresolved WHERE id = ?');
    $row->execute([$id]);
    $item = $row->fetch(PDO::FETCH_ASSOC);
    if ($item === false) throw new InvalidArgumentException('Unresolved reference not found');
    $db->prepare('UPDATE relationship_unresolved SET status = ?, resolved_at = ?, resolved_by = ? WHERE id = ?')->execute([$status, time(), $actor, $id]);
    if (function_exists('audit')) audit($db, $actor, 'catalog_unresolved_' . $status, 'catalog_import', (string) $id);
    return ['id' => $id, 'status' => $status];
}

function catalogImportUnresolved(PDO $db, ?string $status = 'open', int $limit = 50): array
{
    relationshipTables($db);
    $sql = 'SELECT * FROM relationship_unresolved' . ($status !== null ? ' WHERE status = ?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit));
    $rows = $db->prepare($sql);
    $rows->execute($status !== null ? [$status] : []);
    return ['items' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'payload' => json_decode((string) $r['payload'], true),
        'reason' => $r['reason'], 'importId' => $r['import_id'], 'status' => $r['status'], 'createdAt' => (int) $r['created_at']],
        $rows->fetchAll(PDO::FETCH_ASSOC))];
}

/** Roll back the draft relationships one import created. Published rows are never touched. */
function catalogImportRollback(PDO $db, string $importId, array $context, ?string $confirmation = null): array
{
    relationshipTables($db);
    $row = $db->prepare('SELECT * FROM relationship_imports WHERE id = ?');
    $row->execute([$importId]);
    $import = $row->fetch(PDO::FETCH_ASSOC);
    if ($import === false) throw new InvalidArgumentException('Import not found');
    $count = (int) $db->query('SELECT COUNT(*) FROM relationship_records WHERE import_id = ' . $db->quote($importId))->fetchColumn();
    $published = (int) $db->query("SELECT COUNT(*) FROM relationship_records WHERE import_id = " . $db->quote($importId) . " AND publication_status = 'published'")->fetchColumn();
    $hash = hash('sha256', 'rollback' . $importId . $count . $published);
    if ($confirmation === null) {
        return ['success' => true, 'operation' => 'rollback', 'importId' => $importId, 'wouldDelete' => $count,
            'publishedUntouched' => $published, 'saved' => false,
            'confirmation' => relationshipToken($db, (int) $context['keyId'], 'catalog_import', 'rollback', $hash),
            'expiresInSeconds' => RELATIONSHIP_TOKEN_TTL, 'note' => 'Nothing was deleted.'];
    }
    if (($context['ownerConfirmed'] ?? false) !== true) throw new InvalidArgumentException('Explicit owner confirmation is required');
    $token = relationshipTokenCheck($db, $confirmation, (int) $context['keyId'], 'catalog_import', 'rollback', $hash);
    if (!$token['ok']) throw new InvalidArgumentException($token['code'] . ': ' . $token['message']);
    if ($token['replayed']) return ($token['result'] ?? []) + ['replayed' => true];
    $db->exec('BEGIN IMMEDIATE');
    try {
        // Records that take part in a replacement keep their history even when their import is rolled back.
        $ids = $db->query("SELECT id FROM relationship_records WHERE import_id = " . $db->quote($importId) . " AND publication_status <> 'published'
            AND id NOT IN (SELECT old_id FROM relationship_supersessions)
            AND id NOT IN (SELECT new_id FROM relationship_supersessions WHERE new_id IS NOT NULL)")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $db->prepare('DELETE FROM relationship_revisions WHERE relationship_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM relationship_records WHERE id = ?')->execute([$id]);
        }
        $db->prepare("UPDATE relationship_imports SET state = 'rolled_back', updated_at = ? WHERE id = ?")->execute([time(), $importId]);
        $db->prepare("UPDATE relationship_import_chunks SET state = 'rolled_back', at = ? WHERE import_id = ?")->execute([time(), $importId]);
        $db->prepare("UPDATE relationship_unresolved SET status = 'rolled_back', resolved_at = ?, resolved_by = ? WHERE import_id = ?")
            ->execute([time(), $context['actor'], $importId]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    $out = ['success' => true, 'saved' => true, 'importId' => $importId, 'deleted' => count($ids), 'publishedUntouched' => $published];
    relationshipTokenUse($db, $confirmation, $out);
    return $out;
}

/** Export the catalog, graph and taxonomy in a re-importable package shape. */
function catalogExport(PDO $db, array $filters = [], int $limit = 500): array
{
    $limit = max(1, min(2000, $limit));
    $records = catalogRecords($db);
    $export = [];
    foreach ($records as $record) {
        if (isset($filters['contentType']) && $filters['contentType'] !== '' && $record['contentType'] !== $filters['contentType']) continue;
        if (isset($filters['sectionId']) && $filters['sectionId'] !== '' && $record['sectionId'] !== $filters['sectionId']) continue;
        if (isset($filters['publicationStatus']) && $filters['publicationStatus'] !== '' && $record['publicationStatus'] !== $filters['publicationStatus']) continue;
        $export[] = $record;
        if (count($export) >= $limit) break;
    }
    $relationships = array_values(array_filter(relationshipAll($db), static function (array $row) use ($filters): bool {
        if (isset($filters['relationshipType']) && $filters['relationshipType'] !== '' && $row['relationType'] !== $filters['relationshipType']) return false;
        if (isset($filters['relationshipStatus']) && $filters['relationshipStatus'] !== '' && $row['publicationStatus'] !== $filters['relationshipStatus']) return false;
        return true;
    }));
    $topics = topicsExport($db);
    return ['schemaVersion' => CATALOG_IMPORT_SCHEMA_VERSION, 'exportedAt' => time(),
        'catalog' => $export, 'relationships' => array_slice($relationships, 0, $limit),
        // Said out loud: this package is bounded; relationships_export reads all of them in pages.
        'relationshipsTotal' => count($relationships), 'relationshipsTruncated' => count($relationships) > $limit, 'topics' => $topics['topics'], 'mappings' => $topics['mappings'],
        'note' => 'Read-only export. Relationship records from legacy stores are included with readOnly=true and their original ids.'];
}

/** What would stop this package from being imported. */
function catalogImportReadiness(PDO $db): array
{
    $validation = catalogImportValidate($db, ['schemaVersion' => CATALOG_IMPORT_SCHEMA_VERSION, 'importManifest' => ['schemaVersion' => CATALOG_IMPORT_SCHEMA_VERSION]]);
    return ['ready' => true, 'schemaVersion' => CATALOG_IMPORT_SCHEMA_VERSION,
        'existingCatalog' => (int) (catalogOverview($db)['total'] ?? 0), 'existingRelationships' => count(relationshipAll($db)),
        'unresolvedOpen' => (int) $db->query("SELECT COUNT(*) FROM relationship_unresolved WHERE status = 'open'")->fetchColumn(),
        'imports' => catalogImportStatus($db)['imports'],
        'checks' => ['schema' => $validation['success'], 'storage' => true]];
}
