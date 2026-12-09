<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/relationships-v2.php';
require_once __DIR__ . '/topics.php';
require_once __DIR__ . '/catalog-import.php';

/*
 * Coverage and analysis reports (MCP V2).
 *
 * Every ratio carries its numerator, denominator and how it was calculated.
 * No percentage is invented. Absence of a relationship is reported as
 * absence, never as a requirement: a reviewed record may legitimately need
 * no relationship.
 */

/** A ratio that can be audited. */
function graphRatio(int $numerator, int $denominator, string $calculation): array
{
    return ['numerator' => $numerator, 'denominator' => $denominator,
        'value' => $denominator === 0 ? null : round($numerator / $denominator, 4), 'calculation' => $calculation];
}

/** Counts and ids of every relationship touching one catalog record. */
function graphIndex(PDO $db): array
{
    $byContent = [];
    $unresolved = [];
    foreach (catalogImportUnresolved($db, null, 200)['items'] as $item) {
        $payload = $item['payload'];
        if (!is_array($payload)) continue;
        foreach ([['sourceType', 'sourceId'], ['targetType', 'targetId']] as [$typeKey, $idKey]) {
            if (is_string($payload[$typeKey] ?? null) && is_string($payload[$idKey] ?? null)) $unresolved[$payload[$typeKey] . ':' . $payload[$idKey]] = true;
        }
    }
    foreach (relationshipAll($db) as $row) {
        $byContent[$row['sourceType'] . ':' . $row['sourceId']][] = $row;
        $byContent[$row['targetType'] . ':' . $row['targetId']][] = $row;
    }
    return ['byContent' => $byContent, 'unresolved' => $unresolved];
}

/** Content state buckets used by every coverage report. */
function graphRecordBuckets(PDO $db, array $records): array
{
    $index = graphIndex($db);
    $buckets = ['unreviewed' => 0, 'reviewed_with_relationships' => 0, 'reviewed_without_relationships' => 0,
        'has_proposed_relationships' => 0, 'has_unresolved_references' => 0, 'published' => 0, 'with_media' => 0,
        'with_relationships' => 0];
    $details = [];
    foreach ($records as $record) {
        $key = $record['contentType'] . ':' . $record['originalId'];
        $relations = $index['byContent'][$key] ?? [];
        $reviewed = $record['scientificReviewStatus'] === 'approved';
        $hasDraft = false;
        foreach ($relations as $relation) if ($relation['publicationStatus'] === 'draft') $hasDraft = true;
        $bucket = 'unreviewed';
        if ($reviewed) {
            $bucket = $relations === [] ? 'reviewed_without_relationships' : 'reviewed_with_relationships';
            $buckets[$bucket]++;
        } else {
            $buckets['unreviewed']++;
        }
        if ($relations !== []) $buckets['with_relationships']++;
        if ($hasDraft) $buckets['has_proposed_relationships']++;
        if (isset($index['unresolved'][$key])) $buckets['has_unresolved_references']++;
        if ($record['publicationStatus'] === 'published') $buckets['published']++;
        if ($record['availableMedia'] !== []) $buckets['with_media']++;
        $details[$key] = ['bucket' => $bucket, 'relationships' => count($relations), 'unresolved' => isset($index['unresolved'][$key])];
    }
    return ['buckets' => $buckets, 'details' => $details, 'total' => count($records)];
}

function knowledgeGraphSectionCoverage(PDO $db): array
{
    $records = catalogRecords($db);
    $sections = [];
    foreach ($records as $record) {
        $section = (string) ($record['sectionId'] ?? 'unassigned');
        $sections[$section][] = $record;
    }
    ksort($sections);
    $out = [];
    foreach ($sections as $section => $rows) {
        $buckets = graphRecordBuckets($db, $rows);
        $out[] = ['sectionId' => $section, 'total' => count($rows)] + $buckets['buckets']
            + ['reviewedRatio' => graphRatio($buckets['buckets']['reviewed_with_relationships'] + $buckets['buckets']['reviewed_without_relationships'], count($rows),
                'reviewed / total records in this section (scientificReviewStatus = approved)'),
                'relationshipRatio' => graphRatio($buckets['buckets']['reviewed_with_relationships'], count($rows),
                    'reviewed records with at least one relationship / total records in this section')];
    }
    return ['sections' => $out, 'calculation' => 'counts are per catalog record; relationships are counted once per edge endpoint'];
}

function knowledgeGraphTypeCoverage(PDO $db): array
{
    $records = catalogRecords($db);
    $types = [];
    foreach ($records as $record) $types[$record['contentType']][] = $record;
    ksort($types);
    $out = [];
    foreach ($types as $type => $rows) {
        $buckets = graphRecordBuckets($db, $rows);
        $out[] = ['contentType' => $type, 'label' => catalogType($type)['label'] ?? null, 'total' => count($rows)] + $buckets['buckets']
            + ['reviewedRatio' => graphRatio($buckets['buckets']['reviewed_with_relationships'] + $buckets['buckets']['reviewed_without_relationships'], count($rows),
                'reviewed / total records of this type')];
    }
    return ['types' => $out];
}

function knowledgeGraphTopicCoverage(PDO $db): array
{
    topicsTables($db);
    $records = catalogRecords($db);
    $total = count($records);
    $mapped = [];
    foreach ($db->query('SELECT content_type, original_id, topic_id FROM content_topic_map')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mapped[$row['content_type'] . ':' . $row['original_id']][$row['topic_id']] = true;
    }
    $perTopic = [];
    foreach (topicsList($db) as $topic) {
        $count = 0;
        foreach ($mapped as $key => $topicIds) if (isset($topicIds[$topic['id']])) $count++;
        $perTopic[] = ['id' => $topic['id'], 'title' => $topic['title'], 'content' => $count,
            'ratio' => graphRatio($count, $total, 'content mapped to this topic / all catalog records')];
    }
    $mappedRecords = count($mapped);
    return ['topics' => $perTopic, 'mappedRecords' => $mappedRecords, 'totalRecords' => $total,
        'coverage' => graphRatio($mappedRecords, $total, 'records with at least one topic / all catalog records')];
}

function knowledgeGraphOrphans(PDO $db, ?string $type = null, int $limit = 50): array
{
    $index = graphIndex($db);
    $out = [];
    foreach (catalogRecords($db, $type !== null ? [$type] : null) as $record) {
        $key = $record['contentType'] . ':' . $record['originalId'];
        if (isset($index['byContent'][$key])) continue;
        $out[] = catalogSummary($record);
        if (count($out) >= max(1, min(200, $limit))) break;
    }
    return ['items' => $out, 'total' => count($out),
        'note' => 'A record with no relationship is not automatically incomplete. A reviewed record may need none.'];
}

function knowledgeGraphUnresolved(PDO $db): array
{
    $queue = catalogImportUnresolved($db, 'open', 200);
    $broken = relationshipBroken($db);
    return ['unresolvedQueue' => $queue['items'], 'brokenRelationships' => $broken,
        'counts' => ['openQueue' => count($queue['items']), 'broken' => count($broken)]];
}

function knowledgeGraphReviewStatus(PDO $db): array
{
    $records = catalogRecords($db);
    $status = [];
    foreach ($records as $record) {
        $value = (string) ($record['scientificReviewStatus'] ?? 'unknown');
        $status[$value] = ($status[$value] ?? 0) + 1;
    }
    ksort($status);
    $relationships = relationshipAll($db);
    $relStatus = [];
    foreach ($relationships as $row) $relStatus[$row['publicationStatus']] = ($relStatus[$row['publicationStatus']] ?? 0) + 1;
    ksort($relStatus);
    return ['content' => $status, 'relationships' => $relStatus, 'totalContent' => count($records), 'totalRelationships' => count($relationships)];
}

function knowledgeGraphValidationReport(PDO $db): array
{
    $broken = relationshipBroken($db);
    $conflicts = relationshipConflicts($db);
    $duplicates = relationshipDuplicates($db);
    $unresolved = catalogImportUnresolved($db, 'open', 50);
    return ['broken' => $broken, 'conflicts' => $conflicts, 'duplicates' => $duplicates, 'unresolved' => $unresolved['items'],
        'counts' => ['broken' => count($broken), 'conflicts' => count($conflicts), 'duplicates' => count($duplicates),
            'unresolved' => count($unresolved['items'])],
        'note' => 'A duplicate here is a candidate for review, not an automatic deletion.'];
}

function knowledgeGraphImportReadiness(PDO $db): array
{
    $readiness = catalogImportReadiness($db);
    $relationships = relationshipAll($db);
    $relationshipTotal = count($relationships);
    $relationshipPublished = count(array_filter($relationships, static fn (array $r): bool => $r['publicationStatus'] === 'published'));
    $relationshipReviewed = count(array_filter($relationships, static fn (array $r): bool => $r['scientificReviewStatus'] === 'approved'));
    // Use the stored runtime state for a readiness KPI; the detailed broken scan is a separate report.
    $broken = count(array_filter($relationships, static fn (array $r): bool => in_array($r['runtimeVerificationStatus'], ['unresolved', 'unverified'], true)));
    $records = catalogRecords($db);
    $contentTotal = count($records);
    $contentPublished = count(array_filter($records, static fn (array $r): bool => $r['publicationStatus'] === 'published'));
    $mapped = [];
    foreach ($db->query('SELECT content_type, original_id FROM content_topic_map')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mapped[$row['content_type'] . ':' . $row['original_id']] = true;
    }
    $mappedRecords = count(array_filter($records, static fn (array $r): bool => isset($mapped[$r['contentType'] . ':' . $r['originalId']])));
    return ['importReadiness' => $readiness['ready'], 'schemaVersion' => $readiness['schemaVersion'],
        'existingCatalog' => $readiness['existingCatalog'], 'existingRelationships' => $readiness['existingRelationships'],
        'unresolvedOpen' => $readiness['unresolvedOpen'], 'lastImports' => array_slice($readiness['imports'], 0, 5),
        'stages' => [
            'dataProduction' => ['status' => 'external', 'detail' => 'owner reports progress outside this server; not inferred here',
                'ratio' => null],
            'importReady' => ['status' => $readiness['ready'] ? 'ready' : 'blocked',
                'detail' => 'schema and storage can accept a package; this does not approve its content', 'ratio' => null],
            'scientificApproval' => ['status' => 'human', 'detail' => 'a human decision; draft counts are not approvals',
                'ratio' => graphRatio($relationshipReviewed, $relationshipTotal, 'relationships with scientificReviewStatus=approved / all relationships')],
            'publicationReady' => ['status' => 'human', 'detail' => 'eligible drafts still need the human publication workflow',
                'ratio' => graphRatio($relationshipPublished, $relationshipTotal, 'published relationships (universal + legacy) / all relationships')],
            'actualPublicationCoverage' => ['status' => 'measured',
                'ratio' => graphRatio($relationshipPublished, $relationshipTotal, 'relationships whose publicationStatus=published / all relationships')],
            'contentPublicationCoverage' => ['status' => 'measured',
                'ratio' => graphRatio($contentPublished, $contentTotal, 'published catalog records / all catalog records')],
            'topicMappingCoverage' => ['status' => 'measured',
                'ratio' => graphRatio($mappedRecords, $contentTotal, 'catalog records with at least one topic / all catalog records')],
            'runtimeAvailability' => ['status' => $broken === 0 ? 'available' : 'degraded',
                'detail' => 'a relationship whose source/target no longer resolves is not runtime-available',
                'ratio' => graphRatio($relationshipTotal - $broken, $relationshipTotal, '(all relationships - broken) / all relationships')],
        ]];
}

function knowledgeGraphOverview(PDO $db): array
{
    $records = catalogRecords($db);
    $relationships = relationshipAll($db);
    $buckets = graphRecordBuckets($db, $records);
    $byOrigin = [];
    foreach ($relationships as $row) $byOrigin[$row['origin']] = ($byOrigin[$row['origin']] ?? 0) + 1;
    return [
        'content' => ['total' => count($records), 'sections' => count(array_unique(array_column($records, 'sectionId'))),
            'types' => count(array_unique(array_column($records, 'contentType'))), 'published' => $buckets['buckets']['published']],
        'relationships' => ['total' => count($relationships), 'byOrigin' => $byOrigin,
            'published' => count(array_filter($relationships, static fn (array $r): bool => $r['publicationStatus'] === 'published')),
            'draft' => count(array_filter($relationships, static fn (array $r): bool => $r['publicationStatus'] === 'draft'))],
        'coverage' => ['reviewed' => graphRatio($buckets['buckets']['reviewed_with_relationships'] + $buckets['buckets']['reviewed_without_relationships'], count($records), 'reviewed content / all content'),
            'withRelationships' => graphRatio($buckets['buckets']['with_relationships'], count($records), 'content with at least one relationship / all content'),
            'withDraftProposals' => graphRatio($buckets['buckets']['has_proposed_relationships'], count($records), 'content with at least one draft relationship / all content')],
        'buckets' => $buckets['buckets'],
        'note' => 'Content without relationships is counted, not judged.',
    ];
}
