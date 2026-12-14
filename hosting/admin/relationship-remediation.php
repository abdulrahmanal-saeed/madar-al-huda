<?php
declare(strict_types=1);
require_once __DIR__ . '/relationships-v2.php';
require_once __DIR__ . '/catalog-import.php';

/*
 * Relationship remediation: refresh, correct, replace, merge and retire
 * existing universal relationships, with preview, confirmation and rollback.
 *
 * It is part of the universal engine, not a second one: it writes the same
 * relationship_records / relationship_revisions / relationship_reviews tables.
 *
 * Guarantees:
 * - Every operation is planned by one function. Preview plans and writes
 *   nothing to relationships; commit re-plans inside BEGIN IMMEDIATE and
 *   refuses when anything the preview saw has changed. All stores live in one
 *   SQLite file, so one transaction covers one operation (or one whole batch
 *   when atomicity is "batch").
 * - Authority comes from the server context, never from the payload. A
 *   connector key ("draft") cannot change a published or archived record,
 *   publish anything, or record a scientific approval.
 * - Legacy hadith/academy relationships are never written.
 * - Nothing is deleted. Rollback restores the earlier state as a new revision.
 */

const REMEDIATION_TYPES = ['REFRESH_CONTENT_REVISION', 'UPDATE_EVIDENCE', 'REPLACE_RELATIONSHIP', 'LINK_EXISTING_REPLACEMENT',
    'FINALIZE_REPLACEMENT', 'MERGE_RELATIONSHIPS', 'RETIRE_RELATIONSHIP', 'LEGACY_REMEDIATION_PROPOSAL'];
const REMEDIATION_TTL = 900;
const REMEDIATION_MAX_BATCH = 100;
const REMEDIATION_MAX_MERGE = 10;
const REMEDIATION_REPLACEMENT_FIELDS = ['sourceType', 'sourceId', 'targetType', 'targetId', 'relationType', 'direction',
    'description', 'evidence', 'references', 'topics', 'confidenceLevel', 'priority', 'displayMode', 'displayOrder'];

final class RemediationError extends InvalidArgumentException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($errorCode . ': ' . $message);
    }
}

function remediationTables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    relationshipTables($db);
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_operations (
        operation_id TEXT PRIMARY KEY, kind TEXT NOT NULL, type TEXT NOT NULL, batch_id TEXT,
        principal TEXT NOT NULL, authority TEXT NOT NULL, token_hash TEXT, request_hash TEXT NOT NULL,
        state_hash TEXT NOT NULL, request TEXT NOT NULL, status TEXT NOT NULL, idempotency_key TEXT,
        relationship_id TEXT NOT NULL DEFAULT \'\', result TEXT, expires_at INTEGER NOT NULL,
        created_at INTEGER NOT NULL, executed_at INTEGER, executed_by TEXT
    )');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS relationship_operations_token ON relationship_operations(token_hash) WHERE token_hash IS NOT NULL');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS relationship_operations_idempotency ON relationship_operations(principal, idempotency_key) WHERE idempotency_key IS NOT NULL');
    // The before/after record of every executed change. Append-only.
    $db->exec('CREATE TABLE IF NOT EXISTS relationship_operation_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT, operation_id TEXT NOT NULL, event TEXT NOT NULL,
        actor TEXT NOT NULL, at INTEGER NOT NULL, body TEXT NOT NULL
    )');
    $db->exec('CREATE TRIGGER IF NOT EXISTS relationship_operation_events_no_update BEFORE UPDATE ON relationship_operation_events
        BEGIN SELECT RAISE(ABORT, \'operation events are append-only\'); END');
    $db->exec('CREATE TRIGGER IF NOT EXISTS relationship_operation_events_no_delete BEFORE DELETE ON relationship_operation_events
        BEGIN SELECT RAISE(ABORT, \'operation events are append-only\'); END');
    $done[$db] = true;
}

/* ------------------------------------------------------------------ reads */

/** A universal or legacy record by id, or null. */
function remediationFind(PDO $db, string $id): ?array
{
    $row = relationshipRow($db, $id);
    if ($row !== null) return $row;
    foreach (array_merge(relationshipLegacyHadith($db), relationshipLegacyAcademy($db)) as $legacy) if ($legacy['id'] === $id) return $legacy;
    return null;
}

/** Replacement chain around one relationship, with the reviews of its predecessors kept apart. */
function relationshipLineage(PDO $db, string $id): array
{
    relationshipTables($db);
    $query = $db->prepare('SELECT * FROM relationship_supersessions WHERE old_id = ? OR new_id = ? ORDER BY id');
    $seen = [];
    $queue = [$id];
    $links = [];
    while ($queue !== [] && count($seen) < 200) {
        $current = array_shift($queue);
        if (isset($seen[$current])) continue;
        $seen[$current] = true;
        $query->execute([$current, $current]);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $links[(int) $row['id']] = ['oldRelationshipId' => $row['old_id'], 'newRelationshipId' => $row['new_id'],
                'replacementOperationId' => $row['operation_id'], 'replacementType' => $row['kind'], 'replacementReason' => $row['reason'],
                'state' => $row['state'], 'previousRevision' => (int) $row['previous_revision'],
                'resultingRevision' => (int) $row['resulting_revision'], 'replacedBy' => $row['replaced_by'], 'replacedAt' => (int) $row['replaced_at']];
            $queue[] = (string) $row['old_id'];
            $queue[] = (string) $row['new_id'];
        }
    }
    ksort($links);
    $history = [];
    foreach ($links as $link) {
        if ($link['state'] !== 'active' || $link['oldRelationshipId'] === $id) continue;
        foreach (relationshipReviews($db, $link['oldRelationshipId']) as $review) {
            $history[] = ['relationshipId' => $link['oldRelationshipId'], 'appliesToCurrentVersion' => false] + $review;
        }
    }
    return ['relationshipId' => $id, 'links' => array_values($links), 'predecessorReviews' => $history];
}

/* --------------------------------------------------------------- planning */

function remediationEndpoint(PDO $db, string $type, string $id): array
{
    $found = catalogResolveOne($db, $id, $type);
    if (!$found['success']) return ['ok' => false, 'code' => $found['code'], 'canonical' => false, 'revision' => null, 'published' => false];
    $record = $found['record'];
    // Resolving is not enough: a range id stored as quran_verse still resolves. The type and id must be the canonical ones.
    $canonical = $record['contentType'] === $type && $record['originalId'] === $id;
    $grammar = in_array($type, ['quran_surah', 'quran_verse', 'quran_verse_range'], true);
    return ['ok' => true, 'code' => 'OK', 'canonical' => $canonical, 'canonicalType' => $record['contentType'], 'canonicalId' => $record['originalId'],
        'revision' => $record['contentRevision'], 'published' => $grammar || $record['publicationStatus'] === 'published'];
}

/** Why a record may not be published right now; empty means it may. */
function remediationPublicationProblems(PDO $db, array $record): array
{
    $problems = [];
    foreach (['source', 'target'] as $end) {
        $point = remediationEndpoint($db, $record[$end . 'Type'], $record[$end . 'Id']);
        if (!$point['ok']) { $problems[] = 'the ' . $end . ' does not resolve'; continue; }
        if (!$point['canonical']) $problems[] = 'the ' . $end . ' type or id is not canonical';
        if (!$point['published']) $problems[] = 'the ' . $end . ' is not published';
        if ($point['revision'] !== null && $record[$end . 'Revision'] !== null && $point['revision'] !== $record[$end . 'Revision']) {
            $problems[] = 'the ' . $end . ' revision is stale';
        }
    }
    $definition = relationshipType($record['relationType']);
    if ($definition === null || !relationshipTypeAllows($record['relationType'], $record['sourceType'], $record['targetType'])) $problems[] = 'the relation type does not allow this pair';
    elseif ($definition['requiresEvidence'] && $record['evidence'] === []) $problems[] = 'evidence is required for ' . $record['relationType'];
    $stored = array_diff($record['blockers'] ?? [], ['the source is not published', 'the target is not published']);
    return array_values(array_unique(array_merge($problems, $stored)));
}

function remediationEvidenceKey(array $entry): string
{
    return catalogJson([$entry['sourceId'] ?? null, $entry['reference'] ?? '', $entry['note']['ar'] ?? '', $entry['note']['en'] ?? '']);
}

/** Old evidence that the new version drops, each with the stated reason (null when no reason was given). */
function remediationDroppedEvidence(array $old, array $new, array $request): array
{
    $kept = array_flip(array_map('remediationEvidenceKey', $new));
    $reasons = [];
    foreach (is_array($request['excludedEvidence'] ?? null) ? $request['excludedEvidence'] : [] as $excluded) {
        if (!is_array($excluded) || !is_string($excluded['reason'] ?? null) || trim($excluded['reason']) === '') continue;
        $reasons[(string) ($excluded['sourceId'] ?? '') . "\0" . (string) ($excluded['reference'] ?? '')] = trim($excluded['reason']);
    }
    $dropped = [];
    foreach ($old as $entry) {
        if (isset($kept[remediationEvidenceKey($entry)])) continue;
        $dropped[] = ['evidence' => $entry, 'reason' => $reasons[(string) ($entry['sourceId'] ?? '') . "\0" . (string) ($entry['reference'] ?? '')] ?? null];
    }
    return $dropped;
}

/** Column values for the content fields of a normalized record. */
function remediationContentColumns(array $record): array
{
    return ['source_revision' => $record['sourceRevision'], 'target_revision' => $record['targetRevision'],
        'description_ar' => $record['description']['ar'], 'description_en' => $record['description']['en'],
        'evidence' => catalogJson($record['evidence']), 'references_json' => catalogJson($record['references']),
        'topics' => catalogJson($record['topics']), 'confidence_level' => $record['confidenceLevel'], 'priority' => $record['priority'],
        'display_mode' => $record['displayMode'], 'display_order' => $record['displayOrder']];
}

const REMEDIATION_ARCHIVED = ['publication_status' => 'archived', 'editorial_status' => 'archived'];
const REMEDIATION_PUBLISHED = ['publication_status' => 'published', 'editorial_status' => 'published',
    'scientific_review_status' => 'approved', 'blockers' => '[]'];

function remediationLink(string $oldId, ?string $newId, string $kind, string $state): array
{
    return ['action' => 'link', 'oldId' => $oldId, 'newId' => $newId, 'kind' => $kind, 'state' => $state];
}

/** The staged or active replacement of a record, or null. */
function remediationCurrentLink(PDO $db, string $oldId): ?array
{
    $query = $db->prepare("SELECT * FROM relationship_supersessions WHERE old_id = ? AND state IN ('staged', 'active')");
    $query->execute([$oldId]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The two content records a link joins, ignoring direction and the verse/range mislabel. */
function remediationContentPair(array $record): array
{
    $pair = [];
    foreach (['source', 'target'] as $end) {
        $type = $record[$end . 'Type'];
        $pair[] = ($type === 'quran_verse' || $type === 'quran_verse_range' ? 'quran' : $type) . ':' . $record[$end . 'Id'];
    }
    sort($pair);
    return $pair;
}

/**
 * Work out what one request would do. Reads only.
 *
 * @return array{preview: array, writes: list<array>, state: string}
 */
function remediationPlan(PDO $db, array $request, array $context): array
{
    $type = is_string($request['type'] ?? null) ? $request['type'] : '';
    $owner = ($context['authority'] ?? '') === 'owner';
    $blockers = [];
    $warnings = [];
    $conflicts = [];
    $writes = [];
    $involved = [];
    $needsOwner = false;
    $classification = 'INVALID';
    $old = null;
    $proposed = null;
    $existingEquivalent = null;
    $dropped = [];
    $publication = 'unchanged';
    $review = 'unchanged';

    $block = static function (string $class, string $code, string $message) use (&$blockers): void {
        $blockers[] = ['class' => $class, 'code' => $code, 'message' => $message];
    };
    $finish = function () use (&$blockers, &$warnings, &$conflicts, &$writes, &$involved, &$needsOwner, &$classification, &$old, &$proposed,
        &$existingEquivalent, &$dropped, &$publication, &$review, $type, $owner, $db, $request): array {
        // The most specific refusal names the preview.
        foreach (['INVALID', 'BLOCKED_LEGACY', 'BLOCKED_CONFLICT', 'BLOCKED_PUBLICATION', 'BLOCKED_REVIEW'] as $class) {
            if (array_filter($blockers, static fn (array $b): bool => $b['class'] === $class)) { $classification = $class; break; }
        }
        $blocked = $blockers !== [] && $type !== 'LEGACY_REMEDIATION_PROPOSAL';
        // For a proposal, being legacy is the reason it exists; every other refusal still blocks it.
        if ($type === 'LEGACY_REMEDIATION_PROPOSAL') $blocked = (bool) array_filter($blockers, static fn (array $b): bool => $b['class'] !== 'BLOCKED_LEGACY');
        if ($blocked) $writes = [];
        $state = [];
        $affected = [];
        foreach ($involved as $id => $_) {
            $record = remediationFind($db, (string) $id);
            $link = remediationCurrentLink($db, (string) $id);
            $ends = [];
            if ($record !== null) {
                foreach (['source', 'target'] as $end) {
                    $ends[$end] = remediationEndpoint($db, $record[$end . 'Type'], $record[$end . 'Id']);
                    $affected[$record[$end . 'Type'] . ':' . $record[$end . 'Id']] = true;
                }
            }
            // Clock values are left out: a batch preview simulates earlier operations, and their times differ on commit.
            $state[$id] = [$record === null ? null : array_diff_key($record, ['createdAt' => 1, 'updatedAt' => 1]),
                $link === null ? null : array_intersect_key($link, array_flip(['old_id', 'new_id', 'kind', 'state'])), $ends];
        }
        if ($proposed !== null) {
            foreach (['source', 'target'] as $end) {
                $state['proposed-' . $end] = remediationEndpoint($db, $proposed[$end . 'Type'], $proposed[$end . 'Id']);
                $affected[$proposed[$end . 'Type'] . ':' . $proposed[$end . 'Id']] = true;
            }
        }
        $pick = static fn (?array $r, array $keys): ?array => $r === null ? null : array_intersect_key($r, array_flip($keys));
        $preview = [
            'operationType' => $type, 'classification' => $classification, 'committable' => !$blocked && $writes !== [] && ($owner || !$needsOwner),
            'authorizationRequired' => $needsOwner ? 'owner' : 'draft_write',
            'oldRelationshipId' => $old['id'] ?? null, 'oldRevision' => $old['revision'] ?? null,
            'oldPublicationStatus' => $old['publicationStatus'] ?? null,
            'oldSource' => $old === null ? null : ['type' => $old['sourceType'], 'id' => $old['sourceId'], 'revision' => $old['sourceRevision']],
            'oldTarget' => $old === null ? null : ['type' => $old['targetType'], 'id' => $old['targetId'], 'revision' => $old['targetRevision']],
            'oldRecord' => $old,
            'proposedSource' => $proposed === null ? null : ['type' => $proposed['sourceType'], 'id' => $proposed['sourceId'], 'revision' => $proposed['sourceRevision']],
            'proposedTarget' => $proposed === null ? null : ['type' => $proposed['targetType'], 'id' => $proposed['targetId'], 'revision' => $proposed['targetRevision']],
            'proposedRelationType' => $proposed['relationType'] ?? null, 'proposedDirection' => $proposed['direction'] ?? null,
            'proposedDescription' => $proposed['description'] ?? null, 'proposedEvidence' => $proposed['evidence'] ?? null,
            'proposedReferences' => $proposed['references'] ?? null, 'proposedTopics' => $proposed['topics'] ?? null,
            'replacementRelationshipId' => $proposed['id'] ?? null, 'existingEquivalentRelationshipId' => $existingEquivalent,
            'expectedNewStatus' => ['old' => null, 'replacement' => null],
            'preservationPlan' => ['history' => 'the current state is stored in an append-only operation event and in relationship_revisions',
                'oldRecordDeleted' => false, 'excludedEvidence' => $dropped,
                'removedReferences' => $old === null || $proposed === null ? [] : array_values(array_diff($old['references'], $proposed['references'])),
                'removedTopics' => $old === null || $proposed === null ? [] : array_values(array_diff($old['topics'], $proposed['topics']))],
            'publicationImpact' => $publication, 'reviewImpact' => $review,
            'affectedContent' => array_keys($affected), 'conflicts' => $conflicts,
            'blockers' => $blockers, 'warnings' => $warnings,
            'rollbackAvailability' => $writes === [] ? 'not applicable' : 'available while the affected records are unchanged',
        ];
        foreach ($writes as $write) {
            if ($write['action'] === 'update' && isset($write['columns']['publication_status'])) {
                $preview['expectedNewStatus'][($old['id'] ?? null) === $write['id'] ? 'old' : 'replacement'] = $write['columns']['publication_status'];
            }
            if ($write['action'] === 'insert') $preview['expectedNewStatus']['replacement'] ??= $write['columns']['publication_status'] ?? 'draft';
        }
        return ['preview' => $preview, 'writes' => $writes, 'state' => hash('sha256', catalogJson([$request, $state]))];
    };

    $allowed = ['type', 'relationshipId', 'expectedRevision', 'reason', 'replacement', 'replacementId', 'replacementExpectedRevision',
        'publicationPlan', 'sourceRevision', 'targetRevision', 'evidenceVerification', 'changes', 'excludedEvidence', 'scientificApproval',
        'merge', 'mergeApproved', 'acknowledgeContentRemoval', 'allowArchived'];
    foreach (array_keys($request) as $key) if (!in_array($key, $allowed, true)) $block('INVALID', 'UNSUPPORTED_FIELD', 'unknown field: ' . $key);
    if (!in_array($type, REMEDIATION_TYPES, true)) { $block('INVALID', 'UNSUPPORTED_OPERATION', 'type is one of ' . implode(', ', REMEDIATION_TYPES)); return $finish(); }
    $reason = is_string($request['reason'] ?? null) ? trim($request['reason']) : '';
    if ($reason === '' || mb_strlen($reason) > 1000) $block('INVALID', 'MISSING_REASON', 'reason is required (at most 1000 characters)');
    $plan = $request['publicationPlan'] ?? 'stage';
    if (!in_array($plan, ['stage', 'switch'], true)) $block('INVALID', 'INVALID_PUBLICATION_PLAN', 'publicationPlan is stage or switch');
    $approval = is_array($request['scientificApproval'] ?? null) && ($request['scientificApproval']['confirmed'] ?? null) === true
        ? trim((string) ($request['scientificApproval']['note'] ?? '')) : null;
    if ($approval !== null) {
        $needsOwner = true;
        if ($approval === '') $block('INVALID', 'MISSING_APPROVAL_NOTE', 'scientificApproval.note is required');
    }

    $id = is_string($request['relationshipId'] ?? null) ? $request['relationshipId'] : '';
    $old = $id === '' ? null : remediationFind($db, $id);
    if ($old === null) { $block('INVALID', 'NOT_FOUND', 'relationship not found'); return $finish(); }
    $involved[$id] = true;
    if (($request['expectedRevision'] ?? null) !== $old['revision']) {
        $block('BLOCKED_CONFLICT', 'REVISION_CONFLICT', 'the relationship is at revision ' . $old['revision'] . '; preview again with that expectedRevision');
        $conflicts[] = ['relationshipId' => $id, 'currentRevision' => $old['revision']];
    }

    if ($old['readOnly']) {
        $block('BLOCKED_LEGACY', 'LEGACY_PROTECTED', 'legacy ' . $old['sourceStore'] . ' relationships are read-only here');
        if ($type !== 'LEGACY_REMEDIATION_PROPOSAL') return $finish();
    } elseif ($type === 'LEGACY_REMEDIATION_PROPOSAL') {
        $block('INVALID', 'NOT_LEGACY', 'a legacy proposal is only for legacy relationships');
        return $finish();
    }
    $link = remediationCurrentLink($db, $id);
    if ($link !== null && !($type === 'FINALIZE_REPLACEMENT' && $link['state'] === 'staged')) {
        $block('BLOCKED_CONFLICT', $link['state'] === 'staged' ? 'REPLACEMENT_ALREADY_STAGED' : 'ALREADY_SUPERSEDED',
            'this relationship already has a replacement: ' . $link['new_id'] . ' (' . $link['state'] . ', operation ' . $link['operation_id'] . ')');
    }
    $published = $old['publicationStatus'] === 'published';
    // A proposal changes nothing, and staging a draft replacement leaves the published record as it is,
    // so neither needs more than write access.
    $staging = $plan === 'stage' && in_array($type, ['REPLACE_RELATIONSHIP', 'LINK_EXISTING_REPLACEMENT'], true);
    if ($published && !$staging && $type !== 'LEGACY_REMEDIATION_PROPOSAL') $needsOwner = true;
    if ($old['publicationStatus'] === 'archived' && $type !== 'LEGACY_REMEDIATION_PROPOSAL') {
        if (($request['allowArchived'] ?? null) !== true) $block('BLOCKED_PUBLICATION', 'ARCHIVED_RELATIONSHIP', 'changing an archived relationship needs allowArchived=true');
        $needsOwner = true;
    }

    // Builds the proposed record from the old one plus the requested fields, then validates it like any other record.
    $propose = function (array $changes) use ($db, $old, $block, &$warnings): ?array {
        foreach (array_keys($changes) as $key) {
            if (!in_array($key, REMEDIATION_REPLACEMENT_FIELDS, true)) { $block('INVALID', 'UNSUPPORTED_FIELD', 'unknown replacement field: ' . $key); return null; }
        }
        $input = array_intersect_key($old, array_flip(REMEDIATION_REPLACEMENT_FIELDS));
        $input = array_replace($input, $changes);
        // Content revisions are always the live ones; a caller cannot pin an old revision on a new version.
        $input = array_filter($input, static fn (mixed $value): bool => $value !== null);
        $check = relationshipCheck($db, $input);
        foreach ($check['errors'] as $error) $block('INVALID', $error['code'], $error['message']);
        $record = $check['record'];
        if ($check['errors'] !== []) return null;
        foreach (['source', 'target'] as $end) {
            $point = remediationEndpoint($db, $record[$end . 'Type'], $record[$end . 'Id']);
            if (!$point['canonical']) {
                $block('INVALID', 'INVALID_CANONICAL_TYPE', 'the ' . $end . ' must be written as ' . $point['canonicalType'] . ':' . $point['canonicalId']);
                return null;
            }
        }
        $record['id'] = relationshipExpectedId($record);
        $record['blockers'] = [];
        $warnings = array_merge($warnings, $check['blockers']);
        return $record;
    };

    $dropCheck = static function (array $oldEvidence, array $newEvidence) use (&$dropped, $request, $block): void {
        $dropped = remediationDroppedEvidence($oldEvidence, $newEvidence, $request);
        foreach ($dropped as $entry) {
            if ($entry['reason'] === null) {
                $block('INVALID', 'EVIDENCE_EXCLUSION_REASON_REQUIRED', 'evidence "' . $entry['evidence']['reference'] . '" would be dropped; list it in excludedEvidence with a reason');
            }
        }
    };

    switch ($type) {
        case 'REFRESH_CONTENT_REVISION': {
            $classification = 'WOULD_REFRESH';
            $verification = $request['evidenceVerification'] ?? null;
            $note = is_array($verification) && ($verification['confirmed'] ?? null) === true ? trim((string) ($verification['note'] ?? '')) : '';
            if ($note === '') $block('BLOCKED_REVIEW', 'EVIDENCE_VERIFICATION_REQUIRED', 'evidenceVerification {confirmed: true, note} is required: the content changed');
            $proposed = $old;
            foreach (['source', 'target'] as $end) {
                $point = remediationEndpoint($db, $old[$end . 'Type'], $old[$end . 'Id']);
                if (!$point['ok']) { $block('INVALID', 'UNRESOLVED_' . strtoupper($end), 'the ' . $end . ' does not resolve: ' . $point['code']); continue; }
                if (!$point['canonical']) $block('INVALID', 'INVALID_CANONICAL_TYPE', 'the ' . $end . ' type is wrong; use REPLACE_RELATIONSHIP');
                if ($published && !$point['published']) $block('BLOCKED_PUBLICATION', 'PUBLICATION_BLOCKED', 'the ' . $end . ' is not published');
                if ($point['revision'] !== null) {
                    if (($request[$end . 'Revision'] ?? null) !== $point['revision']) {
                        $block('BLOCKED_CONFLICT', 'REVISION_CONFLICT', $end . 'Revision must be the current content revision ' . $point['revision']);
                    }
                    $proposed[$end . 'Revision'] = $point['revision'];
                }
            }
            if ($proposed['sourceRevision'] === $old['sourceRevision'] && $proposed['targetRevision'] === $old['targetRevision'] && $blockers === []) {
                $classification = 'NO_CHANGE';
                break;
            }
            $review = 'approval status is kept; an evidence re-verification entry is recorded for the new revision';
            $writes[] = ['action' => 'update', 'id' => $id, 'columns' => ['source_revision' => $proposed['sourceRevision'],
                'target_revision' => $proposed['targetRevision']] + ($published ? ['blockers' => '[]'] : []), 'reason' => 'remediation: content revision refresh'];
            $writes[] = ['action' => 'review', 'id' => $id, 'decision' => 'evidence_reverified', 'note' => $note];
            break;
        }
        case 'UPDATE_EVIDENCE': {
            $classification = 'WOULD_UPDATE';
            $changes = is_array($request['changes'] ?? null) ? $request['changes'] : [];
            if (array_diff(array_keys($changes), ['evidence', 'references', 'topics', 'description', 'confidenceLevel']) !== []) {
                $block('INVALID', 'UNSUPPORTED_FIELD', 'changes may hold evidence, references, topics, description and confidenceLevel');
                break;
            }
            $proposed = $propose($changes);
            if ($proposed === null) break;
            if ($proposed['id'] !== $id) { $block('INVALID', 'ID_MISMATCH', 'this record does not carry its canonical id; use REPLACE_RELATIONSHIP'); break; }
            $dropCheck($old['evidence'], $proposed['evidence']);
            if (relationshipComparable($proposed) === relationshipComparable($old)) { if ($blockers === []) $classification = 'NO_CHANGE'; break; }
            $columns = remediationContentColumns($proposed);
            if ($published) {
                if ($approval === null) $block('BLOCKED_REVIEW', 'SCIENTIFIC_REVIEW_REQUIRED', 'changing published evidence or wording needs scientificApproval for the new version');
                foreach (remediationPublicationProblems($db, $proposed) as $problem) $block('BLOCKED_PUBLICATION', 'PUBLICATION_BLOCKED', $problem);
                $columns['blockers'] = '[]';
                $review = 'a new approval by the owner is recorded for the new version';
            } else {
                $columns['scientific_review_status'] = $approval === null ? 'not_reviewed' : 'approved';
                $review = $approval === null ? 'the new version needs review; earlier reviews stay as history' : 'a new approval is recorded';
            }
            $writes[] = ['action' => 'update', 'id' => $id, 'columns' => $columns, 'reason' => 'remediation: evidence update'];
            if ($approval !== null) $writes[] = ['action' => 'review', 'id' => $id, 'decision' => 'approved', 'note' => $approval];
            break;
        }
        case 'REPLACE_RELATIONSHIP': {
            $classification = 'WOULD_CREATE_REPLACEMENT';
            if (!is_array($request['replacement'] ?? null) || $request['replacement'] === []) { $block('INVALID', 'MISSING_REPLACEMENT', 'replacement is required'); break; }
            $proposed = $propose($request['replacement']);
            if ($proposed === null) break;
            $newId = (string) $proposed['id'];
            if ($newId === $id) { $block('INVALID', 'SELF_REPLACEMENT', 'the replacement is the same link; use UPDATE_EVIDENCE or REFRESH_CONTENT_REVISION'); break; }
            $dropCheck($old['evidence'], $proposed['evidence']);
            $existing = relationshipRow($db, $newId);
            $involved[$newId] = true;
            $revive = false;
            if ($existing !== null) {
                $revive = $existing['publicationStatus'] === 'archived' && remediationCreatedThenRolledBack($db, $newId);
                if (!$revive) {
                    $existingEquivalent = $newId;
                    $classification = 'WOULD_REUSE_EXISTING';
                    $block('BLOCKED_CONFLICT', 'DUPLICATE_DETECTED', 'the canonical link already exists as ' . $newId . '; use LINK_EXISTING_REPLACEMENT');
                    break;
                }
            }
            $legacy = catalogImportLogicalMatch(array_merge(relationshipLegacyHadith($db), relationshipLegacyAcademy($db)), $proposed);
            if ($legacy !== null && $legacy['id'] !== $id) {
                $existingEquivalent = $legacy['id'];
                $block('BLOCKED_CONFLICT', 'DUPLICATE_DETECTED', 'the same link exists as legacy relationship ' . $legacy['id']);
                break;
            }
            $switch = $published && $plan === 'switch';
            if ($approval !== null && !$switch && $published) $warnings[] = 'the approval applies to the staged draft only; nothing is published';
            $columns = ['scientific_review_status' => $approval === null ? 'not_reviewed' : 'approved'];
            if ($switch) {
                if ($approval === null) $block('BLOCKED_REVIEW', 'SCIENTIFIC_REVIEW_REQUIRED', 'a new relationship is not approved by the old approval; pass scientificApproval, or stage it and review it first');
                foreach (remediationPublicationProblems($db, $proposed) as $problem) $block('BLOCKED_PUBLICATION', 'PUBLICATION_BLOCKED', $problem);
                $columns = REMEDIATION_PUBLISHED;
                $publication = 'the replacement is published and the old relationship archived in the same transaction';
            } elseif ($published) {
                $publication = 'the old relationship stays published; the replacement is a draft until FINALIZE_REPLACEMENT';
            }
            $writes[] = $revive
                ? ['action' => 'update', 'id' => $newId, 'columns' => remediationContentColumns($proposed) + $columns, 'reason' => 'remediation: revived replacement']
                : ['action' => 'insert', 'record' => $proposed, 'columns' => $columns];
            if ($approval !== null) $writes[] = ['action' => 'review', 'id' => $newId, 'decision' => 'approved', 'note' => $approval];
            $review = $approval === null ? 'the replacement needs its own review; old reviews remain as history of the old record' : 'a new approval is recorded for the replacement';
            if ($published && !$switch) {
                $writes[] = remediationLink($id, $newId, 'replace', 'staged');
            } else {
                $writes[] = ['action' => 'update', 'id' => $id, 'columns' => REMEDIATION_ARCHIVED, 'reason' => 'remediation: superseded by ' . $newId];
                $writes[] = remediationLink($id, $newId, 'replace', 'active');
            }
            break;
        }
        case 'LINK_EXISTING_REPLACEMENT':
        case 'FINALIZE_REPLACEMENT': {
            $classification = 'WOULD_REUSE_EXISTING';
            $finalize = $type === 'FINALIZE_REPLACEMENT';
            if ($finalize) {
                if ($link === null || $link['state'] !== 'staged') { $block('BLOCKED_CONFLICT', 'NOTHING_STAGED', 'there is no staged replacement for this relationship'); break; }
                $newId = (string) $link['new_id'];
                $needsOwner = true;
            } else {
                $newId = is_string($request['replacementId'] ?? null) ? $request['replacementId'] : '';
            }
            if ($newId === $id) { $block('INVALID', 'SELF_REPLACEMENT', 'a relationship cannot replace itself'); break; }
            $new = $newId === '' ? null : remediationFind($db, $newId);
            if ($new === null) { $block('INVALID', 'NOT_FOUND', 'replacement relationship not found'); break; }
            $involved[$newId] = true;
            $existingEquivalent = $newId;
            $proposed = $new;
            if (($request['replacementExpectedRevision'] ?? null) !== $new['revision']) {
                $block('BLOCKED_CONFLICT', 'REVISION_CONFLICT', 'the replacement is at revision ' . $new['revision'] . '; pass it as replacementExpectedRevision');
            }
            if (remediationCurrentLink($db, $newId) !== null) $block('BLOCKED_CONFLICT', 'REPLACEMENT_CHAIN_CONFLICT', 'the replacement is itself superseded');
            if ($new['publicationStatus'] === 'archived') $block('BLOCKED_PUBLICATION', 'PUBLICATION_BLOCKED', 'the replacement is archived');
            $pair = 'remediationContentPair';
            if ($pair($old) !== $pair($new)) $block('BLOCKED_CONFLICT', 'NOT_EQUIVALENT', 'the replacement links different content');
            foreach (['source', 'target'] as $end) {
                $point = remediationEndpoint($db, $new[$end . 'Type'], $new[$end . 'Id']);
                if (!$point['ok'] || !$point['canonical']) $block('INVALID', 'INVALID_CANONICAL_TYPE', 'the replacement ' . $end . ' is not canonical');
            }
            $missing = remediationDroppedEvidence($old['evidence'], $new['evidence'], $request);
            $dropped = $missing;
            foreach ($missing as $entry) {
                if ($entry['reason'] === null) $block('INVALID', 'EVIDENCE_EXCLUSION_REASON_REQUIRED', 'the replacement lacks evidence "' . $entry['evidence']['reference'] . '"; give a reason in excludedEvidence, or add it first');
            }
            if (!$finalize && $published && $plan !== 'switch') {
                $publication = 'the old relationship stays published; finalize to switch';
                $writes[] = remediationLink($id, $newId, 'link', 'staged');
                break;
            }
            if ($published && $new['publicationStatus'] !== 'published') {
                if ($new['readOnly']) { $block('BLOCKED_PUBLICATION', 'PUBLICATION_BLOCKED', 'the legacy replacement is not published'); break; }
                if ($approval === null && $new['scientificReviewStatus'] !== 'approved') $block('BLOCKED_REVIEW', 'SCIENTIFIC_REVIEW_REQUIRED', 'the replacement is not approved');
                foreach (remediationPublicationProblems($db, $new) as $problem) $block('BLOCKED_PUBLICATION', 'PUBLICATION_BLOCKED', $problem);
                $writes[] = ['action' => 'update', 'id' => $newId, 'columns' => REMEDIATION_PUBLISHED, 'reason' => 'remediation: publish replacement of ' . $id];
                if ($approval !== null) { $writes[] = ['action' => 'review', 'id' => $newId, 'decision' => 'approved', 'note' => $approval]; $review = 'a new approval is recorded for the replacement'; }
                $publication = 'the replacement is published and the old relationship archived in the same transaction';
            } else {
                $publication = $published ? 'the old relationship is archived; the replacement is already published' : 'unchanged';
                if ($approval !== null) $block('INVALID', 'APPROVAL_NOT_APPLICABLE', 'no new version is published by this operation');
            }
            $writes[] = ['action' => 'update', 'id' => $id, 'columns' => REMEDIATION_ARCHIVED, 'reason' => 'remediation: superseded by ' . $newId];
            $writes[] = $finalize ? ['action' => 'activate', 'oldId' => $id] : remediationLink($id, $newId, 'link', 'active');
            break;
        }
        case 'MERGE_RELATIONSHIPS': {
            // relationshipId is the surviving record; merge lists the ones folded into it.
            $classification = 'WOULD_MERGE';
            if (($request['mergeApproved'] ?? null) !== true) $block('BLOCKED_REVIEW', 'MERGE_NOT_APPROVED', 'mergeApproved=true is required: a shared pair alone never merges');
            $items = is_array($request['merge'] ?? null) && array_is_list($request['merge']) ? $request['merge'] : [];
            if ($items === [] || count($items) > REMEDIATION_MAX_MERGE) { $block('INVALID', 'INVALID_MERGE', 'merge lists 1-' . REMEDIATION_MAX_MERGE . ' records'); break; }
            if ($old['publicationStatus'] === 'archived') $block('BLOCKED_PUBLICATION', 'ARCHIVED_RELATIONSHIP', 'the surviving record is archived');
            $pair = static function (array $r): array { $p = [$r['sourceType'] . ':' . $r['sourceId'], $r['targetType'] . ':' . $r['targetId']]; sort($p); return $p; };
            $evidence = $old['evidence'];
            $references = $old['references'];
            $topics = $old['topics'];
            $offered = [];
            $seen = [$id => true];
            $losers = [];
            foreach ($items as $item) {
                $loserId = is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : '';
                if ($loserId === '' || isset($seen[$loserId])) { $block('INVALID', 'INVALID_MERGE', 'each merged id is different from the survivor and listed once'); continue; }
                $seen[$loserId] = true;
                $loser = remediationFind($db, $loserId);
                if ($loser === null) { $block('INVALID', 'NOT_FOUND', 'relationship not found: ' . $loserId); continue; }
                $involved[$loserId] = true;
                if ($loser['readOnly']) { $block('BLOCKED_LEGACY', 'LEGACY_PROTECTED', $loserId . ' is a legacy record'); continue; }
                if (($item['expectedRevision'] ?? null) !== $loser['revision']) $block('BLOCKED_CONFLICT', 'REVISION_CONFLICT', $loserId . ' is at revision ' . $loser['revision']);
                if (remediationCurrentLink($db, $loserId) !== null) $block('BLOCKED_CONFLICT', 'ALREADY_SUPERSEDED', $loserId . ' already has a replacement');
                if ($loser['publicationStatus'] === 'archived') $block('BLOCKED_PUBLICATION', 'ARCHIVED_RELATIONSHIP', $loserId . ' is already archived');
                if ($pair($loser) !== $pair($old)) $block('BLOCKED_CONFLICT', 'NOT_EQUIVALENT', $loserId . ' does not link the same two records');
                if ($loser['publicationStatus'] === 'published') {
                    $needsOwner = true;
                    if (!$published) $block('BLOCKED_PUBLICATION', 'PUBLICATION_BLOCKED', $loserId . ' is published but the survivor is not; publish the survivor first');
                }
                $offered = array_merge($offered, $loser['evidence']);
                $references = array_merge($references, $loser['references']);
                $topics = array_merge($topics, $loser['topics']);
                $losers[] = $loserId;
            }
            // Excluded entries are left out with their reason; identical ones are kept once.
            $excluded = [];
            foreach (is_array($request['excludedEvidence'] ?? null) ? $request['excludedEvidence'] : [] as $entry) {
                if (is_array($entry) && trim((string) ($entry['reason'] ?? '')) !== '') {
                    $excluded[(string) ($entry['sourceId'] ?? '') . "\0" . (string) ($entry['reference'] ?? '')] = trim((string) $entry['reason']);
                }
            }
            $keys = array_flip(array_map('remediationEvidenceKey', $evidence));
            foreach ($offered as $entry) {
                $key = remediationEvidenceKey($entry);
                if (isset($keys[$key])) continue;
                $why = $excluded[(string) ($entry['sourceId'] ?? '') . "\0" . (string) ($entry['reference'] ?? '')] ?? null;
                if ($why !== null) { $dropped[] = ['evidence' => $entry, 'reason' => $why]; continue; }
                $keys[$key] = true;
                $evidence[] = $entry;
            }
            if (count($evidence) > RELATIONSHIP_MAX_EVIDENCE) $block('INVALID', 'TOO_MUCH_EVIDENCE', 'the merged evidence exceeds ' . RELATIONSHIP_MAX_EVIDENCE . ' entries');
            $proposed = ['evidence' => $evidence, 'references' => array_values(array_unique($references)), 'topics' => array_values(array_unique($topics))] + $old;
            $changed = relationshipComparable($proposed) !== relationshipComparable($old);
            if ($changed) {
                $columns = remediationContentColumns($proposed);
                if ($published) {
                    $needsOwner = true;
                    if ($approval === null) $block('BLOCKED_REVIEW', 'SCIENTIFIC_REVIEW_REQUIRED', 'the merge changes a published record; pass scientificApproval or exclude the added evidence with reasons');
                } else {
                    $columns['scientific_review_status'] = $approval === null ? 'not_reviewed' : 'approved';
                }
                $writes[] = ['action' => 'update', 'id' => $id, 'columns' => $columns, 'reason' => 'remediation: merge'];
                if ($approval !== null) $writes[] = ['action' => 'review', 'id' => $id, 'decision' => 'approved', 'note' => $approval];
                $review = $approval === null ? 'the survivor needs review again' : 'a new approval is recorded for the merged version';
            }
            foreach ($losers as $loserId) {
                $writes[] = ['action' => 'update', 'id' => $loserId, 'columns' => REMEDIATION_ARCHIVED, 'reason' => 'remediation: merged into ' . $id];
                $writes[] = remediationLink($loserId, $id, 'merge', 'active');
            }
            $publication = 'the merged records are archived; only the survivor remains';
            break;
        }
        case 'RETIRE_RELATIONSHIP': {
            $classification = 'WOULD_RETIRE';
            if ($old['publicationStatus'] === 'archived') { if ($blockers === []) $classification = 'NO_CHANGE'; break; }
            if ($published) {
                if (($request['acknowledgeContentRemoval'] ?? null) !== true) {
                    $block('BLOCKED_PUBLICATION', 'PUBLICATION_BLOCKED', 'retiring a published relationship removes it for users; pass acknowledgeContentRemoval=true');
                }
                $publication = 'the relationship disappears for users and has no replacement';
                $warnings[] = 'no replacement is created';
            }
            $writes[] = ['action' => 'update', 'id' => $id, 'columns' => REMEDIATION_ARCHIVED, 'reason' => 'remediation: retired'];
            break;
        }
        case 'LEGACY_REMEDIATION_PROPOSAL': {
            // A stored plan only: the legacy record and every read of it stay exactly as they are.
            $classification = 'BLOCKED_LEGACY';
            if (!is_array($request['replacement'] ?? null) || $request['replacement'] === []) { $block('INVALID', 'MISSING_REPLACEMENT', 'replacement is required'); break; }
            foreach (array_keys($request['replacement']) as $key) {
                if (!in_array($key, REMEDIATION_REPLACEMENT_FIELDS, true)) $block('INVALID', 'UNSUPPORTED_FIELD', 'unknown replacement field: ' . $key);
            }
            $proposed = relationshipNormalizeRecord(array_replace(array_intersect_key($old, array_flip(REMEDIATION_REPLACEMENT_FIELDS)), $request['replacement']));
            foreach (['source', 'target'] as $end) {
                $point = remediationEndpoint($db, $proposed[$end . 'Type'], $proposed[$end . 'Id']);
                if (!$point['ok'] || !$point['canonical']) $block('INVALID', 'INVALID_CANONICAL_TYPE', 'the proposed ' . $end . ' is not a canonical reference');
            }
            $writes[] = ['action' => 'proposal'];
            $publication = 'none: the legacy record is not touched';
            break;
        }
    }
    return $finish();
}

/** True when this relationship exists only because an operation that was later rolled back created it. */
function remediationCreatedThenRolledBack(PDO $db, string $id): bool
{
    $query = $db->prepare("SELECT e.body FROM relationship_operation_events e JOIN relationship_operations o ON o.operation_id = e.operation_id
        WHERE e.event = 'executed' AND o.status = 'rolled_back' AND instr(e.body, ?) > 0");
    $query->execute([$id]);
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $body) {
        if (in_array($id, json_decode((string) $body, true)['inserted'] ?? [], true)) return true;
    }
    return false;
}

/* -------------------------------------------------------------- execution */

function remediationRawRow(PDO $db, string $id): ?array
{
    $query = $db->prepare('SELECT * FROM relationship_records WHERE id = ?');
    $query->execute([$id]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Change columns of one record, as a new revision with its history row. */
function remediationUpdateRow(PDO $db, string $id, array $columns, string $actor, string $reason): int
{
    $current = remediationRawRow($db, $id);
    if ($current === null) throw new RemediationError('NOT_FOUND', 'relationship disappeared: ' . $id);
    $columns['revision'] = (int) $current['revision'] + 1;
    $columns['updated_at'] = time();
    $columns['updated_by'] = $actor;
    $set = implode(', ', array_map(static fn (string $name): string => $name . ' = ?', array_keys($columns)));
    $db->prepare('UPDATE relationship_records SET ' . $set . ' WHERE id = ? AND revision = ?')
        ->execute([...array_values($columns), $id, (int) $current['revision']]);
    $db->prepare('INSERT INTO relationship_revisions (relationship_id, revision, body, actor, at, reason) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, $columns['revision'], catalogJson(relationshipRow($db, $id)), $actor, time(), $reason]);
    return $columns['revision'];
}

/** Apply planned writes. The caller holds the transaction. */
function remediationApply(PDO $db, string $operationId, array $request, array $writes, array $context): array
{
    $actor = (string) $context['actor'];
    $before = [];
    $after = [];
    $inserted = [];
    $links = [];
    foreach ($writes as $write) {
        $touched = match ($write['action']) {
            'update', 'review' => [$write['id']], 'insert' => [$write['record']['id']],
            'link', 'activate' => [$write['oldId']], default => [],
        };
        foreach ($touched as $id) if (!array_key_exists($id, $before)) $before[$id] = remediationRawRow($db, $id);
        switch ($write['action']) {
            case 'insert':
                $id = (string) $write['record']['id'];
                relationshipStore($db, ['origin' => $context['origin'] ?? 'mcp'] + $write['record'], $actor, false);
                // A state beyond a plain unreviewed draft gets its own revision, so history never shows the wrong state.
                if ($write['columns'] !== ['scientific_review_status' => 'not_reviewed']) {
                    remediationUpdateRow($db, $id, $write['columns'], $actor, 'remediation: replacement state');
                }
                $inserted[] = $id;
                break;
            case 'update':
                remediationUpdateRow($db, $write['id'], $write['columns'], $actor, $write['reason']);
                break;
            case 'review':
                $db->prepare('INSERT INTO relationship_reviews (relationship_id, revision, decision, note, reviewer, at) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$write['id'], (int) remediationRawRow($db, $write['id'])['revision'], $write['decision'], $write['note'], $actor, time()]);
                break;
            case 'link':
                $previous = (int) ($before[$write['oldId']]['revision'] ?? 0);
                $db->prepare('INSERT INTO relationship_supersessions (old_id, new_id, operation_id, kind, reason, state, previous_revision, resulting_revision, replaced_by, replaced_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$write['oldId'], $write['newId'], $operationId, $write['kind'], trim((string) $request['reason']),
                    $write['state'], $previous, (int) remediationRawRow($db, $write['oldId'])['revision'], $actor, time()]);
                $links[] = ['id' => (int) $db->lastInsertId(), 'previousState' => null];
                break;
            case 'activate':
                $staged = remediationCurrentLink($db, $write['oldId']);
                $db->prepare("UPDATE relationship_supersessions SET state = 'active', resulting_revision = ?, replaced_by = ?, replaced_at = ? WHERE id = ?")
                    ->execute([(int) remediationRawRow($db, $write['oldId'])['revision'], $actor, time(), $staged['id']]);
                $links[] = ['id' => (int) $staged['id'], 'previousState' => 'staged'];
                break;
        }
    }
    foreach (array_keys($before) as $id) $after[$id] = remediationRawRow($db, $id);
    relationshipCacheClear($db);
    return ['before' => $before, 'after' => $after, 'inserted' => $inserted, 'links' => $links];
}

/* ------------------------------------------------------ preview / commit */

function remediationContext(array $context): array
{
    foreach (['actor', 'principal', 'authority'] as $key) {
        if (!is_string($context[$key] ?? null) || $context[$key] === '') throw new RemediationError('PERMISSION_DENIED', 'no ' . $key . ' in this session');
    }
    if (!in_array($context['authority'], ['draft', 'owner'], true)) throw new RemediationError('PERMISSION_DENIED', 'unknown authority');
    return $context;
}

/** A batch is {atomicity, operations[], sha256?}; anything else is one operation. */
function remediationRequests(array $request): array
{
    if (!array_key_exists('operations', $request)) return ['atomicity' => 'batch', 'operations' => [$request], 'batch' => false];
    if (array_diff(array_keys($request), ['operations', 'atomicity', 'sha256']) !== []) throw new RemediationError('UNSUPPORTED_FIELD', 'a batch holds operations, atomicity and sha256');
    $operations = $request['operations'];
    if (!is_array($operations) || !array_is_list($operations) || $operations === [] || count($operations) > REMEDIATION_MAX_BATCH) {
        throw new RemediationError('INVALID_BATCH', 'operations: 1-' . REMEDIATION_MAX_BATCH);
    }
    foreach ($operations as $operation) if (!is_array($operation)) throw new RemediationError('INVALID_BATCH', 'each operation is an object');
    $atomicity = $request['atomicity'] ?? null;
    if (!in_array($atomicity, ['batch', 'per_operation'], true)) throw new RemediationError('INVALID_BATCH', 'atomicity must be stated: batch or per_operation');
    if (isset($request['sha256']) && !hash_equals(catalogPayloadHash($operations), (string) $request['sha256'])) {
        throw new RemediationError('MANIFEST_HASH_MISMATCH', 'sha256 does not match the operations');
    }
    // Records created by a replacement exist before later operations that point at them.
    $order = array_keys($operations);
    usort($order, static function (int $a, int $b) use ($operations): int {
        $rank = static fn (array $o): int => ($o['type'] ?? '') === 'REPLACE_RELATIONSHIP' ? 0 : 1;
        return [$rank($operations[$a]), $a] <=> [$rank($operations[$b]), $b];
    });
    return ['atomicity' => $atomicity, 'operations' => $operations, 'batch' => true, 'order' => $order];
}

/** The same record may not be changed by two operations of one batch. */
function remediationBatchOverlaps(array $plans, array $requests): array
{
    $owners = [];
    foreach ($requests as $index => $request) {
        // What the request names is checked too: a blocked second operation plans no writes.
        foreach ([$request, ...(is_array($request['merge'] ?? null) ? $request['merge'] : [])] as $item) {
            $id = is_array($item) ? ($item['relationshipId'] ?? $item['id'] ?? null) : null;
            if (is_string($id) && $id !== '') $owners[$id][$index] = true;
        }
    }
    foreach ($plans as $index => $plan) {
        foreach ($plan['writes'] as $write) {
            $id = match ($write['action']) { 'update', 'review' => $write['id'], 'insert' => $write['record']['id'],
                'link', 'activate' => $write['oldId'], default => null };
            if ($id !== null) $owners[$id][$index] = true;
        }
    }
    $conflicts = [];
    foreach ($owners as $id => $indexes) if (count($indexes) > 1) $conflicts[] = ['relationshipId' => $id, 'operations' => array_keys($indexes)];
    return $conflicts;
}

/**
 * Plan every operation in execution order inside a transaction that is rolled
 * back, so a later operation sees what an earlier one would have done.
 *
 * @return array<int, array> plans by operation index
 */
function remediationSimulate(PDO $db, array $parsed, array $context): array
{
    $plans = [];
    catalogCacheClear($db);
    relationshipCacheClear($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach ($parsed['order'] as $index) {
            $plans[$index] = remediationPlan($db, $parsed['operations'][$index], $context);
            if ($plans[$index]['preview']['committable']) remediationApply($db, 'simulation', $parsed['operations'][$index], $plans[$index]['writes'], $context);
        }
    } finally {
        catalogRollback($db);
        relationshipCacheClear($db);
    }
    ksort($plans);
    return $plans;
}

function relationshipRemediationPreview(PDO $db, array $request, array $context): array
{
    remediationTables($db);
    $context = remediationContext($context);
    $parsed = remediationRequests($request);
    if ($parsed['batch']) {
        $plans = remediationSimulate($db, $parsed, $context);
    } else {
        catalogCacheClear($db);
        relationshipCacheClear($db);
        $plans = [remediationPlan($db, $parsed['operations'][0], $context)];
    }
    $overlaps = $parsed['batch'] ? remediationBatchOverlaps($plans, $parsed['operations']) : [];
    foreach ($overlaps as $overlap) {
        foreach ($overlap['operations'] as $index) {
            $plans[$index]['preview']['committable'] = false;
            $plans[$index]['preview']['classification'] = 'BLOCKED_CONFLICT';
            $plans[$index]['preview']['blockers'][] = ['class' => 'BLOCKED_CONFLICT', 'code' => 'BATCH_OVERLAP',
                'message' => $overlap['relationshipId'] . ' is changed by more than one operation of this batch'];
        }
    }
    $committable = array_filter($plans, static fn (array $p): bool => $p['preview']['committable']);
    // An atomic batch is all or nothing; a resumable one may carry blocked items that are skipped.
    $ready = $overlaps === [] && ($parsed['atomicity'] === 'batch' ? count($committable) === count($plans) : $committable !== []);
    $expires = time() + REMEDIATION_TTL;
    $token = $ready ? 'rm1.' . $expires . '.' . bin2hex(random_bytes(16)) : null;
    $batchId = $parsed['batch'] ? 'rmb-' . bin2hex(random_bytes(10)) : null;
    $parentId = $batchId ?? 'rmo-' . bin2hex(random_bytes(10));
    $insert = $db->prepare('INSERT INTO relationship_operations (operation_id, kind, type, batch_id, principal, authority, token_hash, request_hash, state_hash,
        request, status, relationship_id, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $previews = [];
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($parsed['batch']) {
            $insert->execute([$batchId, 'batch', 'BATCH', null, $context['principal'], $context['authority'], $token === null ? null : hash('sha256', $token),
                catalogPayloadHash($request), '', catalogJson($request), 'previewed', '', $expires, time()]);
        }
        foreach ($plans as $index => $plan) {
            $operationId = $parsed['batch'] ? $batchId . '-' . $index : $parentId;
            $one = $parsed['operations'][$index];
            $insert->execute([$operationId, 'operation', (string) ($one['type'] ?? ''), $batchId, $context['principal'], $context['authority'],
                $parsed['batch'] || $token === null ? null : hash('sha256', $token), catalogPayloadHash($one), $plan['state'], catalogJson($one),
                'previewed', (string) ($one['relationshipId'] ?? ''), $expires, time()]);
            $previews[$index] = ['operationId' => $operationId] + $plan['preview'];
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        throw $error;
    }
    $out = ['success' => true, 'saved' => false, 'committable' => $ready, 'confirmation' => $token, 'expiresInSeconds' => $token === null ? 0 : REMEDIATION_TTL,
        'note' => 'No relationship was changed. Show the owner this preview; commit needs the same request, this token, an idempotencyKey and ownerConfirmed=true.'];
    if (!$parsed['batch']) return $out + $previews[0];
    return $out + ['batchId' => $batchId, 'atomicity' => $parsed['atomicity'], 'sha256' => catalogPayloadHash($parsed['operations']),
        'manifest' => ['operationIds' => array_column($previews, 'operationId'), 'executionOrder' => $parsed['order'], 'overlaps' => $overlaps],
        'operations' => array_values($previews)];
}

/** Execute one previewed operation. The caller holds the transaction. */
function remediationExecute(PDO $db, array $row, array $request, array $context): array
{
    $plan = remediationPlan($db, $request, $context);
    $preview = $plan['preview'];
    if (!hash_equals((string) $row['state_hash'], $plan['state'])) {
        throw new RemediationError('REVISION_CONFLICT', 'something the preview relied on has changed; preview again');
    }
    if ($preview['authorizationRequired'] === 'owner' && $context['authority'] !== 'owner') {
        throw new RemediationError('PERMISSION_DENIED', 'this operation needs the owner in the dashboard');
    }
    if (!$preview['committable']) {
        $first = $preview['blockers'][0] ?? ['code' => 'NO_CHANGE', 'message' => 'there is nothing to change'];
        throw new RemediationError($first['code'], $first['message']);
    }
    $operationId = (string) $row['operation_id'];
    $now = time();
    if ($request['type'] === 'LEGACY_REMEDIATION_PROPOSAL') {
        $status = 'proposal_recorded';
        $changes = ['before' => [], 'after' => [], 'inserted' => [], 'links' => [], 'proposal' => $preview];
    } else {
        $status = 'committed';
        $changes = remediationApply($db, $operationId, $request, $plan['writes'], $context);
    }
    $db->prepare('INSERT INTO relationship_operation_events (operation_id, event, actor, at, body) VALUES (?, ?, ?, ?, ?)')
        ->execute([$operationId, 'executed', $context['actor'], $now, catalogJson($changes + ['request' => $request])]);
    $records = [];
    foreach ($changes['after'] as $id => $_) {
        $record = relationshipRow($db, (string) $id);
        $records[] = ['id' => (string) $id, 'revision' => $record['revision'], 'publicationStatus' => $record['publicationStatus']];
    }
    $result = ['operationId' => $operationId, 'operationType' => $request['type'], 'status' => $status,
        'relationships' => $records, 'executedAt' => $now, 'executedBy' => $context['actor']];
    $db->prepare('UPDATE relationship_operations SET status = ?, result = ?, executed_at = ?, executed_by = ? WHERE operation_id = ?')
        ->execute([$status, catalogJson($result), $now, $context['actor'], $operationId]);
    if (function_exists('audit')) audit($db, (string) $context['actor'], 'relationship_remediation', 'relationships', $request['type'] . ' ' . $operationId);
    return $result;
}

/** Shared checks of a confirmation: issued here, to this principal, for this exact request. */
function remediationConfirmation(PDO $db, string $confirmation, string $idempotencyKey, array $request, array $context, string $kind): array
{
    if (($context['ownerConfirmed'] ?? false) !== true) throw new RemediationError('OWNER_CONFIRMATION_REQUIRED', 'explicit owner confirmation is required');
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{7,99}$/D', $idempotencyKey) !== 1) {
        throw new RemediationError('INVALID_IDEMPOTENCY_KEY', 'idempotencyKey: 8-100 letters, digits, _ . : -');
    }
    $hash = catalogPayloadHash($request);
    $prior = $db->prepare('SELECT * FROM relationship_operations WHERE principal = ? AND idempotency_key = ?');
    $prior->execute([$context['principal'], $idempotencyKey]);
    if ($prior = $prior->fetch(PDO::FETCH_ASSOC)) {
        if (!hash_equals((string) $prior['request_hash'], $hash)) throw new RemediationError('IDEMPOTENCY_KEY_REUSED', 'this key was used for a different request');
        // An unfinished resumable batch continues; a finished request returns its stored result.
        if ($prior['status'] !== 'partial') return ['replay' => json_decode((string) $prior['result'], true), 'row' => $prior];
        return ['replay' => null, 'row' => $prior];
    }
    if (preg_match('/^rm1\.\d{9,12}\.[a-f0-9]{32}$/D', $confirmation) !== 1) throw new RemediationError('TOKEN_INVALID', 'confirmation token is missing or malformed');
    $query = $db->prepare('SELECT * FROM relationship_operations WHERE token_hash = ?');
    $query->execute([hash('sha256', $confirmation)]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if ($row === false) throw new RemediationError('TOKEN_INVALID', 'confirmation token was not issued here');
    if ($row['principal'] !== $context['principal'] || $row['authority'] !== $context['authority'] || $row['kind'] !== $kind) {
        throw new RemediationError('TOKEN_MISMATCH', 'this token was issued for another session or action');
    }
    if (!hash_equals((string) $row['request_hash'], $hash)) throw new RemediationError('TOKEN_PAYLOAD_MISMATCH', 'the confirmed request is not the previewed one');
    if ($row['status'] !== 'previewed') throw new RemediationError('OPERATION_ALREADY_COMPLETED', 'this preview was already executed as ' . $row['operation_id']);
    if ((int) $row['expires_at'] < time()) throw new RemediationError('TOKEN_EXPIRED', 'the preview expired; preview again');
    return ['replay' => null, 'row' => $row];
}

function relationshipRemediationCommit(PDO $db, array $request, string $confirmation, string $idempotencyKey, array $context): array
{
    remediationTables($db);
    $context = remediationContext($context);
    $parsed = remediationRequests($request);
    $kind = $parsed['batch'] ? 'batch' : 'operation';
    $claim = static function (string $operationId) use ($db, $idempotencyKey): void {
        $db->prepare('UPDATE relationship_operations SET idempotency_key = ? WHERE operation_id = ?')->execute([$idempotencyKey, $operationId]);
    };

    if (!$parsed['batch'] || $parsed['atomicity'] === 'batch') {
        catalogCacheClear($db);
        relationshipCacheClear($db);
        $db->exec('BEGIN IMMEDIATE');
        try {
            // Checked under the write lock, so two retries cannot both execute.
            $checked = remediationConfirmation($db, $confirmation, $idempotencyKey, $request, $context, $kind);
            if ($checked['replay'] !== null) {
                $db->exec('ROLLBACK');
                return $checked['replay'] + ['success' => true, 'replayed' => true];
            }
            $row = $checked['row'];
            if (!$parsed['batch']) {
                $result = ['success' => true, 'saved' => true] + remediationExecute($db, $row, $parsed['operations'][0], $context);
                $db->prepare('UPDATE relationship_operations SET result = ? WHERE operation_id = ?')->execute([catalogJson($result), $row['operation_id']]);
            } else {
                $results = [];
                foreach ($parsed['order'] as $index) {
                    $child = remediationOperationRow($db, $row['operation_id'] . '-' . $index);
                    $results[$index] = remediationExecute($db, $child, $parsed['operations'][$index], $context);
                }
                ksort($results);
                $result = ['success' => true, 'saved' => true, 'batchId' => $row['operation_id'], 'atomicity' => 'batch', 'status' => 'committed', 'results' => array_values($results)];
                $db->prepare("UPDATE relationship_operations SET status = 'committed', result = ?, executed_at = ?, executed_by = ? WHERE operation_id = ?")
                    ->execute([catalogJson($result), time(), $context['actor'], $row['operation_id']]);
            }
            $claim($row['operation_id']);
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            catalogRollback($db);
            relationshipCacheClear($db);
            throw $error;
        }
        relationshipCacheClear($db);
        return $result;
    }

    // Resumable batch: each operation is its own transaction, never presented as batch-atomic.
    $checked = remediationConfirmation($db, $confirmation, $idempotencyKey, $request, $context, $kind);
    if ($checked['replay'] !== null) return $checked['replay'] + ['success' => true, 'replayed' => true];
    $batch = $checked['row'];
    $claim($batch['operation_id']);
    $db->prepare("UPDATE relationship_operations SET status = 'partial' WHERE operation_id = ?")->execute([$batch['operation_id']]);
    $results = [];
    foreach ($parsed['order'] as $index) {
        catalogCacheClear($db);
        relationshipCacheClear($db);
        $db->exec('BEGIN IMMEDIATE');
        // Read under the lock, so a concurrent retry cannot run the same operation twice.
        $child = remediationOperationRow($db, $batch['operation_id'] . '-' . $index);
        if ($child['status'] !== 'previewed') {
            $db->exec('ROLLBACK');
            $results[$index] = json_decode((string) $child['result'], true) + ['resumed' => true];
            continue;
        }
        try {
            $results[$index] = remediationExecute($db, $child, $parsed['operations'][$index], $context);
            $db->exec('COMMIT');
        } catch (RemediationError $error) {
            catalogRollback($db);
            $results[$index] = ['operationId' => $child['operation_id'], 'status' => 'failed', 'code' => $error->errorCode, 'message' => $error->getMessage()];
        } catch (Throwable $error) {
            catalogRollback($db);
            $results[$index] = ['operationId' => $child['operation_id'], 'status' => 'failed', 'code' => 'STORE_ERROR', 'message' => 'the operation was not saved'];
        }
        relationshipCacheClear($db);
    }
    ksort($results);
    $failed = count(array_filter($results, static fn (array $r): bool => $r['status'] === 'failed'));
    $result = ['success' => true, 'saved' => $failed < count($results), 'batchId' => $batch['operation_id'], 'atomicity' => 'per_operation',
        'status' => $failed === 0 ? 'committed' : 'partial', 'failed' => $failed, 'results' => array_values($results)];
    $db->prepare('UPDATE relationship_operations SET status = ?, result = ?, executed_at = ?, executed_by = ? WHERE operation_id = ?')
        ->execute([$result['status'], catalogJson($result), time(), $context['actor'], $batch['operation_id']]);
    return $result;
}

/* --------------------------------------------------------------- rollback */

function remediationOperationRow(PDO $db, string $operationId): ?array
{
    $query = $db->prepare('SELECT * FROM relationship_operations WHERE operation_id = ?');
    $query->execute([$operationId]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** What undoing one committed operation would do, and whether it is still safe. */
function remediationRollbackPlan(PDO $db, string $operationId, array $context): array
{
    $row = remediationOperationRow($db, $operationId);
    if ($row === null || $row['kind'] !== 'operation') throw new RemediationError('NOT_FOUND', 'operation not found');
    if ($row['status'] !== 'committed') throw new RemediationError('ROLLBACK_CONFLICT', 'only a committed operation can be rolled back; this one is ' . $row['status']);
    $event = $db->prepare("SELECT body FROM relationship_operation_events WHERE operation_id = ? AND event = 'executed'");
    $event->execute([$operationId]);
    $changes = json_decode((string) $event->fetchColumn(), true);
    $conflicts = [];
    $restore = [];
    $needsOwner = false;
    foreach ($changes['before'] as $id => $before) {
        $expected = $changes['after'][$id];
        $current = remediationRawRow($db, (string) $id);
        $staged = false;
        foreach ($changes['links'] as $link) {
            $state = $db->query('SELECT state FROM relationship_supersessions WHERE id = ' . (int) $link['id'])->fetchColumn();
            $staged = $staged || $state === 'staged';
        }
        // A review of a still-unpublished staged draft does not stop cancelling the stage; any content or status change does.
        // Records the operation only read (the published side of a stage) are neither checked nor restored.
        if ($before !== null && (int) $before['revision'] === (int) $expected['revision']) continue;
        $same = $current !== null && ((int) $current['revision'] === (int) $expected['revision']
            || ($staged && $current['publication_status'] === 'draft'
                && relationshipComparable(relationshipFromRow($current)) === relationshipComparable(relationshipFromRow($expected))));
        if (!$same) { $conflicts[] = ['relationshipId' => (string) $id, 'expectedRevision' => (int) $expected['revision'], 'currentRevision' => $current['revision'] ?? null]; continue; }
        if ($before === null) {
            $restore[(string) $id] = REMEDIATION_ARCHIVED;
        } else {
            $columns = array_diff_key($before, array_flip(['id', 'revision', 'created_at', 'created_by', 'updated_at', 'updated_by', 'import_id', 'schema_version']));
            $restore[(string) $id] = $columns;
        }
        if ($current['publication_status'] === 'published' || ($before['publication_status'] ?? '') === 'published') $needsOwner = true;
    }
    foreach ($changes['links'] as $link) {
        $supersession = $db->query('SELECT * FROM relationship_supersessions WHERE id = ' . (int) $link['id'])->fetch(PDO::FETCH_ASSOC);
        // A later operation built on this replacement (finalize, or a further replacement) must be undone first.
        if ($link['previousState'] === null && $supersession['state'] === 'active' && $supersession['operation_id'] === $operationId) {
            $finalized = $db->prepare("SELECT COUNT(*) FROM relationship_operations WHERE type = 'FINALIZE_REPLACEMENT' AND status = 'committed' AND relationship_id = ? AND executed_at >= ?");
            $finalized->execute([$supersession['old_id'], (int) $row['executed_at']]);
            if ((int) $finalized->fetchColumn() > 0) $conflicts[] = ['relationshipId' => $supersession['old_id'], 'reason' => 'roll back the finalize operation first'];
        }
        if (remediationCurrentLink($db, (string) $supersession['new_id']) !== null) {
            $conflicts[] = ['relationshipId' => $supersession['new_id'], 'reason' => 'the replacement was itself replaced later'];
        }
    }
    $state = [];
    foreach (array_keys($changes['before']) as $id) $state[$id] = [remediationRawRow($db, (string) $id), remediationCurrentLink($db, (string) $id)];
    $preview = ['operationId' => $operationId, 'operationType' => $row['type'], 'committable' => $conflicts === [] && ($context['authority'] === 'owner' || !$needsOwner),
        'authorizationRequired' => $needsOwner ? 'owner' : 'draft_write', 'conflicts' => $conflicts,
        'restores' => array_map(static fn (string $id): array => ['relationshipId' => $id,
            'publicationStatus' => $restore[$id]['publication_status'] ?? null,
            'action' => in_array($id, $changes['inserted'], true) ? 'archive the replacement this operation created' : 'restore the earlier state as a new revision'],
            array_keys($restore)),
        'publicationImpact' => $needsOwner ? 'what users see changes back' : 'none'];
    return ['preview' => $preview, 'restore' => $restore, 'links' => $changes['links'], 'state' => hash('sha256', catalogJson($state))];
}

function relationshipRemediationRollbackPreview(PDO $db, string $operationId, array $context): array
{
    remediationTables($db);
    $context = remediationContext($context);
    $plan = remediationRollbackPlan($db, $operationId, $context);
    $token = null;
    if ($plan['preview']['committable']) {
        $expires = time() + REMEDIATION_TTL;
        $token = 'rm1.' . $expires . '.' . bin2hex(random_bytes(16));
        $request = ['rollback' => $operationId];
        $db->prepare("INSERT INTO relationship_operations (operation_id, kind, type, principal, authority, token_hash, request_hash, state_hash, request, status, relationship_id, expires_at, created_at)
            VALUES (?, 'rollback', 'ROLLBACK', ?, ?, ?, ?, ?, ?, 'previewed', '', ?, ?)")
            ->execute(['rmr-' . bin2hex(random_bytes(10)), $context['principal'], $context['authority'], hash('sha256', $token),
                catalogPayloadHash($request), $plan['state'], catalogJson($request), $expires, time()]);
    }
    return ['success' => true, 'saved' => false, 'confirmation' => $token] + $plan['preview'];
}

function relationshipRemediationRollback(PDO $db, string $operationId, string $reason, string $confirmation, string $idempotencyKey, array $context): array
{
    remediationTables($db);
    $context = remediationContext($context);
    $reason = trim($reason);
    if ($reason === '') throw new RemediationError('MISSING_REASON', 'a rollback reason is required');
    catalogCacheClear($db);
    relationshipCacheClear($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $checked = remediationConfirmation($db, $confirmation, $idempotencyKey, ['rollback' => $operationId], $context, 'rollback');
        if ($checked['replay'] !== null) {
            $db->exec('ROLLBACK');
            return $checked['replay'] + ['success' => true, 'replayed' => true];
        }
        $plan = remediationRollbackPlan($db, $operationId, $context);
        if ($plan['preview']['authorizationRequired'] === 'owner' && $context['authority'] !== 'owner') {
            throw new RemediationError('PERMISSION_DENIED', 'this rollback needs the owner in the dashboard');
        }
        if (!$plan['preview']['committable'] || !hash_equals((string) $checked['row']['state_hash'], $plan['state'])) {
            throw new RemediationError('ROLLBACK_CONFLICT', 'the records changed after the operation or after this preview');
        }
        $records = [];
        // Links first: a restored record must not stay marked as superseded.
        foreach ($plan['links'] as $link) {
            $db->prepare('UPDATE relationship_supersessions SET state = ? WHERE id = ?')->execute([$link['previousState'] ?? 'rolled_back', (int) $link['id']]);
        }
        foreach ($plan['restore'] as $id => $columns) {
            $revision = remediationUpdateRow($db, (string) $id, $columns, (string) $context['actor'], 'remediation rollback of ' . $operationId . ': ' . $reason);
            $records[] = ['id' => (string) $id, 'revision' => $revision, 'publicationStatus' => relationshipRow($db, (string) $id)['publicationStatus']];
        }
        $db->prepare('INSERT INTO relationship_operation_events (operation_id, event, actor, at, body) VALUES (?, ?, ?, ?, ?)')
            ->execute([$operationId, 'rolled_back', $context['actor'], time(), catalogJson(['reason' => $reason, 'rollbackId' => $checked['row']['operation_id'], 'relationships' => $records])]);
        $db->prepare("UPDATE relationship_operations SET status = 'rolled_back' WHERE operation_id = ?")->execute([$operationId]);
        $result = ['success' => true, 'saved' => true, 'operationId' => $operationId, 'rollbackId' => $checked['row']['operation_id'], 'status' => 'rolled_back',
            'relationships' => $records, 'executedBy' => $context['actor'], 'executedAt' => time(), 'reason' => $reason];
        $db->prepare("UPDATE relationship_operations SET status = 'committed', result = ?, idempotency_key = ?, executed_at = ?, executed_by = ? WHERE operation_id = ?")
            ->execute([catalogJson($result), $idempotencyKey, time(), $context['actor'], $checked['row']['operation_id']]);
        if (function_exists('audit')) audit($db, (string) $context['actor'], 'relationship_remediation_rollback', 'relationships', $operationId);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        catalogRollback($db);
        relationshipCacheClear($db);
        throw $error;
    }
    relationshipCacheClear($db);
    return $result;
}

/* ---------------------------------------------------------------- history */

function relationshipRemediationGet(PDO $db, string $operationId): array
{
    remediationTables($db);
    $row = remediationOperationRow($db, $operationId);
    if ($row === null) throw new RemediationError('NOT_FOUND', 'operation not found');
    $events = $db->prepare('SELECT event, actor, at, body FROM relationship_operation_events WHERE operation_id = ? ORDER BY id');
    $events->execute([$operationId]);
    return ['operationId' => $row['operation_id'], 'operationType' => $row['type'], 'status' => $row['status'], 'batchId' => $row['batch_id'],
        'request' => json_decode((string) $row['request'], true), 'requestHash' => $row['request_hash'],
        'result' => $row['result'] === null ? null : json_decode((string) $row['result'], true),
        'createdAt' => (int) $row['created_at'], 'executedAt' => $row['executed_at'] === null ? null : (int) $row['executed_at'],
        'executedBy' => $row['executed_by'],
        'events' => array_map(static fn (array $e): array => ['event' => $e['event'], 'actor' => $e['actor'], 'at' => (int) $e['at'],
            'body' => json_decode((string) $e['body'], true)], $events->fetchAll(PDO::FETCH_ASSOC))];
}

/** Executed operations, newest first; unused previews are not history. */
function relationshipRemediationList(PDO $db, int $limit = 20, int $offset = 0, ?string $relationshipId = null): array
{
    remediationTables($db);
    $where = "kind = 'operation' AND status <> 'previewed'";
    $args = [];
    if ($relationshipId !== null && $relationshipId !== '') { $where .= ' AND relationship_id = ?'; $args[] = $relationshipId; }
    $count = $db->prepare('SELECT COUNT(*) FROM relationship_operations WHERE ' . $where);
    $count->execute($args);
    $query = $db->prepare('SELECT operation_id, type, status, batch_id, relationship_id, executed_at, executed_by FROM relationship_operations WHERE '
        . $where . ' ORDER BY executed_at DESC, operation_id LIMIT ? OFFSET ?');
    $query->execute([...$args, max(1, min(100, $limit)), max(0, $offset)]);
    return ['items' => array_map(static fn (array $r): array => ['operationId' => $r['operation_id'], 'operationType' => $r['type'],
        'status' => $r['status'], 'batchId' => $r['batch_id'], 'relationshipId' => $r['relationship_id'],
        'executedAt' => (int) $r['executed_at'], 'executedBy' => $r['executed_by']], $query->fetchAll(PDO::FETCH_ASSOC)),
        'total' => (int) $count->fetchColumn()];
}
