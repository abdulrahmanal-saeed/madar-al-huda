<?php
declare(strict_types=1);
// Atomic relationship remediation: replacement, refresh, merge, legacy protection, concurrency,
// idempotency, failure injection and rollback. Synthetic data only; no production record is used.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-pipeline.php';
require_once __DIR__ . '/../admin/relationship-remediation.php';
require_once __DIR__ . '/../admin/catalog-agent.php';
require_once __DIR__ . '/../admin/review-selection.php';
require_once __DIR__ . '/../admin/catalog-admin.php';
require_once __DIR__ . '/../admin/relationships-export.php';

if (!function_exists('e')) { function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('controls')) { function controls(string $action, ?int $revision = null): void { echo '<input type="hidden" name="action" value="' . e($action) . '">'; } }

const OWNER = ['actor' => 'user:1', 'principal' => 'user:1', 'authority' => 'owner', 'ownerConfirmed' => true, 'origin' => 'dashboard'];
const CONNECTOR = ['actor' => 'MCP · synthetic', 'principal' => 'mcp:7', 'authority' => 'draft', 'ownerConfirmed' => true, 'origin' => 'mcp'];

function world(): PDO
{
    $db = hdb();
    hlibrary($db);
    catalogCacheClear($db);
    relationshipCacheClear($db);
    return $db;
}

function evidence(string $reference = 'entry 1'): array
{
    return ['sourceId' => 'test-source', 'reference' => $reference, 'note' => ['ar' => 'سبب الربط', 'en' => 'Why it links']];
}

/** Create one draft relationship through the ordinary preview/commit path and optionally publish it. */
function make(PDO $db, array $extra = [], bool $publish = false): array
{
    $record = array_replace(['sourceType' => 'hadith', 'sourceId' => 'hadeethenc:9001', 'targetType' => 'quran_verse', 'targetId' => '2:255',
        'relationType' => 'thematic', 'direction' => 'directed', 'description' => ['ar' => 'وصف اختبار', 'en' => 'Test description'],
        'evidence' => [evidence()], 'references' => ['ref-1'], 'topics' => ['topic-1']], $extra);
    $context = ['actor' => 'seed', 'keyId' => 1, 'scope' => 'draft_write', 'ownerConfirmed' => true];
    $payload = ['schemaVersion' => 2, 'relationships' => [$record]];
    $check = relationshipCheck($db, $record);
    if (array_column($check['errors'], 'code') === ['INVALID_CANONICAL_TYPE']) {
        // The write paths refuse this now; rows stored before that rule still exist and are what remediation repairs.
        $saved = relationshipStore($db, ['id' => relationshipExpectedId($check['record'])] + $check['record'], 'seed', false);
    } else {
        $preview = relationshipRun($db, $payload, 'create', $context);
        hcheck($preview['valid'], 'seed record is valid: ' . catalogJson($preview['results'][0]['errors']));
        $saved = relationshipRun($db, $payload, 'create', $context, $preview['confirmation'])['relationships'][0];
    }
    if ($publish) {
        reviewRelationshipSelection($db, [$saved['id'] . '|' . $saved['revision']], true, 'user:1', 'seed approval');
        $saved = row($db, $saved['id']);
        hcheck($saved['publicationStatus'] === 'published', 'seed record is published');
    }
    return $saved;
}

function row(PDO $db, string $id): array
{
    relationshipCacheClear($db);
    return relationshipRow($db, $id) ?? throw new RuntimeException('missing ' . $id);
}

/** A replacement request for a record. */
function replacing(array $old, array $changes, array $extra = []): array
{
    return $extra + ['type' => 'REPLACE_RELATIONSHIP', 'relationshipId' => $old['id'], 'expectedRevision' => $old['revision'],
        'reason' => 'synthetic correction', 'replacement' => $changes];
}

const APPROVAL = ['confirmed' => true, 'note' => 'reviewed the new version'];

function key_(): string
{
    static $n = 0;
    return 'test-key-' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT);
}

function preview(PDO $db, array $request, array $context = OWNER): array
{
    return relationshipRemediationPreview($db, $request, $context);
}

function commit(PDO $db, array $request, array $context = OWNER): array
{
    $plan = preview($db, $request, $context);
    hcheck($plan['committable'], 'committable: ' . catalogJson($plan['blockers'] ?? $plan['operations'] ?? []));
    return relationshipRemediationCommit($db, $request, (string) $plan['confirmation'], key_(), $context);
}

function rollback(PDO $db, string $operationId, array $context = OWNER): array
{
    $plan = relationshipRemediationRollbackPreview($db, $operationId, $context);
    hcheck($plan['committable'], 'rollback is committable: ' . catalogJson($plan['conflicts']));
    return relationshipRemediationRollback($db, $operationId, 'synthetic rollback', (string) $plan['confirmation'], key_(), $context);
}

function codes(array $preview): array
{
    return array_column($preview['blockers'], 'code');
}

/** Everything a failed or preview-only call must leave untouched. */
function snapshot(PDO $db): string
{
    $out = [];
    foreach (['relationship_records', 'relationship_revisions', 'relationship_reviews', 'relationship_supersessions'] as $table) {
        $out[$table] = $db->query('SELECT * FROM ' . $table . ' ORDER BY 1, 2')->fetchAll(PDO::FETCH_ASSOC);
    }
    return catalogJson($out);
}

function shown(PDO $db, string $type, string $id, ?string $status = null): array
{
    relationshipCacheClear($db);
    $sides = relationshipForContent($db, $type, $id, $status);
    return array_column(array_merge($sides['outgoing'], $sides['incoming']), 'id');
}

function bumpHadith(PDO $db, string $stableId): int
{
    $current = (int) $db->query("SELECT revision FROM hadith_items WHERE kind = 'hadith' AND id = " . $db->quote($stableId))->fetchColumn();
    $body = hhadith($stableId, ['legacyId' => '9001', 'title' => ['ar' => 'عنوان معدل ' . $current, 'en' => 'Edited title ' . $current]]);
    $revision = hadithSave($db, 'hadith', $body, $current, hadithActor(huser()))['revision'];
    foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, huser(), 'hadith', $stableId, $step, $revision);
    catalogCacheClear($db);
    relationshipCacheClear($db);
    return $revision;
}

$range = ['targetType' => 'quran_verse_range'];

// 1, 9, 10, 11: a verse-typed range becomes a range. The content id stays, the old record is kept.
$db = world();
$old = make($db, ['targetType' => 'quran_verse', 'targetId' => '2:183-185'], true);
$request = replacing($old, $range, ['publicationPlan' => 'switch', 'scientificApproval' => APPROVAL]);
$before = snapshot($db);
$plan = preview($db, $request);
hcheck(snapshot($db) === $before, 'a preview changes nothing');
hcheck($plan['classification'] === 'WOULD_CREATE_REPLACEMENT' && $plan['committable'], 'preview classifies the replacement');
hcheck($plan['proposedTarget']['type'] === 'quran_verse_range' && $plan['proposedTarget']['id'] === '2:183-185', 'only the content type changes');
hcheck($plan['expectedNewStatus'] === ['old' => 'archived', 'replacement' => 'published'], 'preview states the resulting statuses');
foreach (['operationId', 'oldRelationshipId', 'oldRevision', 'oldPublicationStatus', 'oldSource', 'oldTarget', 'proposedSource', 'proposedRelationType',
    'proposedDirection', 'proposedDescription', 'proposedEvidence', 'proposedReferences', 'proposedTopics', 'existingEquivalentRelationshipId',
    'preservationPlan', 'publicationImpact', 'reviewImpact', 'affectedContent', 'conflicts', 'warnings', 'authorizationRequired', 'rollbackAvailability'] as $field) {
    hcheck(array_key_exists($field, $plan), 'preview shows ' . $field);
}
$done = relationshipRemediationCommit($db, $request, $plan['confirmation'], key_(), OWNER);
$newId = $plan['replacementRelationshipId'];
hcheck($done['status'] === 'committed' && $newId !== $old['id'], 'the replacement has its own canonical id');
$new = row($db, $newId);
$gone = row($db, $old['id']);
hcheck($new['targetType'] === 'quran_verse_range' && $new['publicationStatus'] === 'published' && $gone['publicationStatus'] === 'archived', 'switched');
foreach (['evidence', 'references', 'topics', 'description'] as $field) hcheck($new[$field] === $old[$field] && $gone[$field] === $old[$field], $field . ' is preserved');
hcheck(count(relationshipReviews($db, $old['id'])) === 1, 'the old review history is kept');
$reviews = relationshipReviews($db, $newId);
hcheck(count($reviews) === 1 && $reviews[0]['note'] === APPROVAL['note'], 'the old approval is not copied; only the new one is recorded');
$lineage = relationshipLineage($db, $newId);
hcheck($lineage['links'][0]['oldRelationshipId'] === $old['id'] && $lineage['links'][0]['state'] === 'active'
    && $lineage['predecessorReviews'][0]['appliesToCurrentVersion'] === false, 'lineage is traceable and old reviews are marked');
$annotated = relationshipAnnotate($db, [row($db, $old['id'])])[0];
hcheck($annotated['supersededByRelationshipId'] === $newId && $annotated['superseded'] === true, 'the old record says what replaced it');
// 26, 27: nothing is lost and no second copy is shown.
hcheck(shown($db, 'hadith', 'hadeethenc:9001') === [$newId], 'retrieval shows exactly the replacement');
hcheck(shown($db, 'quran_verse_range', '2:183-185') === [$newId] && shown($db, 'quran_verse', '2:183-185') === [], 'and from the other end');
hcheck(count(relationshipAllCurrent($db)) === 1 && count(relationshipAll($db)) === 2, 'reports count the current record, the store keeps both');
hcheck(relationshipNeighbors($db, 'hadith', 'hadeethenc:9001')[0]['id'] === $newId, 'graph traversal uses the replacement');
hcheck(relationshipList($db, [], 50, 0)['total'] === 2, 'the administrative list still shows both');

// 2: a range-typed single verse becomes a verse; and the canonical check refuses the wrong direction.
$db = world();
$old = make($db, ['targetType' => 'quran_verse_range', 'targetId' => '2:255']);
$plan = preview($db, replacing($old, ['targetType' => 'quran_verse_range', 'relationType' => 'seasonal_relevance']), CONNECTOR);
hcheck(in_array('INVALID_CANONICAL_TYPE', codes($plan), true) && !$plan['committable'], 'a single verse is never a range');
$done = commit($db, replacing($old, ['targetType' => 'quran_verse']), CONNECTOR);
hcheck(row($db, $old['id'])['publicationStatus'] === 'archived', 'the wrong draft is archived, not deleted');
hcheck(count(shown($db, 'quran_verse', '2:255')) === 1, 'one current draft');
$new = row($db, $done['relationships'][1]['id'] === $old['id'] ? $done['relationships'][0]['id'] : $done['relationships'][1]['id']);
hcheck($new['targetType'] === 'quran_verse' && $new['publicationStatus'] === 'draft' && $new['scientificReviewStatus'] === 'not_reviewed', 'a draft replacement needs its own review');

// 3, 4, 25: staged replacement of a published record, then finalize.
$db = world();
$old = make($db, ['targetId' => '2:183-185'], true);
$request = replacing($old, $range);
$plan = preview($db, $request);
hcheck($plan['expectedNewStatus']['replacement'] === 'draft' && str_contains($plan['publicationImpact'], 'stays published'), 'stage keeps the old one live');
hcheck(!preview($db, replacing($old, $range, ['publicationPlan' => 'switch']))['committable'], 'no switch without a new approval');
$connectorStage = commit($db, $request, CONNECTOR);
$newId = relationshipLineage($db, $old['id'])['links'][0]['newRelationshipId'];
hcheck(row($db, $old['id'])['publicationStatus'] === 'published' && row($db, $newId)['publicationStatus'] === 'draft', 'the old record stays published');
hcheck(array_column(array_merge(...array_values(relationshipForContent($db, 'hadith', 'hadeethenc:9001', 'published'))), 'id') === [$old['id']], 'no visibility gap');
hcheck(array_column(relationshipPublic($db, 'hadith', 'hadeethenc:9001'), 'id') === [$old['id']], 'the public never sees the draft');
// The ordinary publish and archive paths cannot break the staged pair.
$draft = row($db, $newId);
reviewRelationshipSelection($db, [$newId . '|' . $draft['revision']], true, 'user:1', 'approve staged');
hcheck(row($db, $newId)['publicationStatus'] === 'draft', 'the review queue approves but does not publish a staged replacement');
$draft = row($db, $newId);
$archive = relationshipArchive($db, ['relationships' => [['id' => $newId, 'expectedRevision' => $draft['revision']]]], 'archive',
    ['actor' => 'seed', 'keyId' => 1, 'scope' => 'draft_write']);
hcheck($archive['valid'] === false, 'a staged replacement is cancelled by rollback, not archived alone');
$finalize = ['type' => 'FINALIZE_REPLACEMENT', 'relationshipId' => $old['id'], 'expectedRevision' => row($db, $old['id'])['revision'],
    'replacementExpectedRevision' => $draft['revision'], 'reason' => 'finalize'];
hcheck(preview($db, $finalize, CONNECTOR)['committable'] === false, 'a connector cannot finalize');
$final = commit($db, $finalize);
hcheck(row($db, $newId)['publicationStatus'] === 'published' && row($db, $old['id'])['publicationStatus'] === 'archived', 'finalized');
hcheck(shown($db, 'hadith', 'hadeethenc:9001') === [$newId], 'one copy after finalize');
// 24: the chain cannot loop back.
$new = row($db, $newId);
$loop = preview($db, ['type' => 'LINK_EXISTING_REPLACEMENT', 'relationshipId' => $newId, 'expectedRevision' => $new['revision'], 'reason' => 'loop',
    'replacementId' => $old['id'], 'replacementExpectedRevision' => row($db, $old['id'])['revision']]);
hcheck(!$loop['committable'] && in_array('REPLACEMENT_CHAIN_CONFLICT', codes($loop), true), 'no circular replacement');
$self = preview($db, ['type' => 'LINK_EXISTING_REPLACEMENT', 'relationshipId' => $newId, 'expectedRevision' => $new['revision'], 'reason' => 'self',
    'replacementId' => $newId, 'replacementExpectedRevision' => $new['revision']]);
hcheck(in_array('SELF_REPLACEMENT', codes($self), true), 'no self replacement');
// The superseded record is closed to every ordinary write path.
$check = relationshipValidateBatch($db, ['schemaVersion' => 2, 'relationships' => [array_intersect_key(row($db, $old['id']),
    array_flip(['sourceType', 'sourceId', 'targetType', 'targetId', 'relationType', 'direction', 'description', 'evidence']))]]);
hcheck($check['results'][0]['errors'][0]['code'] === 'INVALID_CANONICAL_TYPE', 'the mistyped superseded link cannot be written again');
// 21 (staged chain): finalize is undone first, then the stage.
rollback($db, $final['operationId']);
hcheck(row($db, $old['id'])['publicationStatus'] === 'published' && row($db, $newId)['publicationStatus'] === 'draft', 'finalize undone, stage restored');
hcheck(shown($db, 'hadith', 'hadeethenc:9001', 'published') === [$old['id']], 'the old record is back');
rollback($db, $connectorStage['operationId']);
hcheck(row($db, $newId)['publicationStatus'] === 'archived' && relationshipLineage($db, $old['id'])['links'][0]['state'] === 'rolled_back', 'stage cancelled, history kept');
hcheck(commit($db, replacing(row($db, $old['id']), $range), CONNECTOR)['status'] === 'committed', 'a rolled-back replacement can be staged again');

// 4: a replacement that cannot be published leaves the old record live.
$db = world();
$old = make($db, [], true);
hpublish($db, 'topic', ['id' => 'topic-2', 'title' => ['ar' => 'موضوع ٢', 'en' => 'Topic 2'], 'sortOrder' => 2]);
hadithSave($db, 'hadith', hhadith('mh:test-draft', ['entries' => [['bookId' => 'test-book', 'chapterId' => null, 'number' => '3', 'order' => 3, 'edition' => '']]]), 0, 'user:1');
catalogCacheClear($db);
$before = snapshot($db);
$plan = preview($db, replacing($old, ['sourceId' => 'mh:test-draft'], ['publicationPlan' => 'switch', 'scientificApproval' => APPROVAL]));
hcheck($plan['classification'] === 'BLOCKED_PUBLICATION' && $plan['confirmation'] === null && snapshot($db) === $before, 'publication blockers are not bypassed');

// 5, 6: reuse an existing equivalent instead of creating a twin.
$db = world();
$old = make($db, ['targetId' => '2:183-185'], true);
$existing = make($db, ['targetType' => 'quran_verse_range', 'targetId' => '2:183-185'], true);
$plan = preview($db, replacing($old, $range));
hcheck(!$plan['committable'] && $plan['existingEquivalentRelationshipId'] === $existing['id'] && in_array('DUPLICATE_DETECTED', codes($plan), true), 'no duplicate is created');
commit($db, ['type' => 'LINK_EXISTING_REPLACEMENT', 'relationshipId' => $old['id'], 'expectedRevision' => $old['revision'], 'reason' => 'reuse',
    'publicationPlan' => 'switch', 'replacementId' => $existing['id'], 'replacementExpectedRevision' => $existing['revision']]);
hcheck(shown($db, 'hadith', 'hadeethenc:9001') === [$existing['id']] && (int) $db->query('SELECT COUNT(*) FROM relationship_records')->fetchColumn() === 2, 'reused');

// 7, 8: content revision refresh keeps the id and needs a verified, current revision.
$db = world();
$old = make($db, [], true);
$revision = bumpHadith($db, 'hadeethenc:9001');
$refresh = ['type' => 'REFRESH_CONTENT_REVISION', 'relationshipId' => $old['id'], 'expectedRevision' => $old['revision'], 'reason' => 'stale',
    'sourceRevision' => $revision, 'evidenceVerification' => ['confirmed' => true, 'note' => 'the evidence still holds']];
hcheck(in_array('EVIDENCE_VERIFICATION_REQUIRED', codes(preview($db, array_diff_key($refresh, ['evidenceVerification' => 1]))), true), 'evidence is verified first');
$plan = preview($db, $refresh);
hcheck($plan['classification'] === 'WOULD_REFRESH' && $plan['committable'], 'refresh preview');
$later = bumpHadith($db, 'hadeethenc:9001');
hreject(static fn () => relationshipRemediationCommit($db, $refresh, $plan['confirmation'], key_(), OWNER), 'REVISION_CONFLICT');
hcheck(row($db, $old['id'])['sourceRevision'] === $old['sourceRevision'], 'data changed after preview: nothing is applied');
commit($db, ['sourceRevision' => $later] + $refresh);
$new = row($db, $old['id']);
hcheck($new['sourceRevision'] === $later && $new['publicationStatus'] === 'published' && $new['scientificReviewStatus'] === 'approved', 'same id, new content revision');
hcheck(relationshipReviews($db, $old['id'])[0]['decision'] === 'evidence_reverified', 'the verification is recorded');
hcheck(relationshipStale($db) === [], 'no longer stale');

// 12, 13: merge keeps independent evidence, keeps identical evidence once, and needs approval.
$db = world();
$keep = make($db, ['relationType' => 'seasonal_relevance'], true);
$lose = make($db, ['evidence' => [evidence(), evidence('entry 2')], 'topics' => ['topic-1'], 'references' => ['ref-2']], true);
$merge = ['type' => 'MERGE_RELATIONSHIPS', 'relationshipId' => $keep['id'], 'expectedRevision' => $keep['revision'], 'reason' => 'semantic duplicate',
    'merge' => [['id' => $lose['id'], 'expectedRevision' => $lose['revision']]], 'mergeApproved' => true, 'scientificApproval' => APPROVAL];
hcheck(in_array('MERGE_NOT_APPROVED', codes(preview($db, array_diff_key($merge, ['mergeApproved' => 1]))), true), 'a shared pair alone never merges');
hcheck(preview($db, $merge, CONNECTOR)['committable'] === false, 'a connector cannot merge published records');
hcheck(preview($db, array_diff_key($merge, ['scientificApproval' => 1]))['classification'] === 'BLOCKED_REVIEW', 'new evidence on a published record needs approval');
$done = commit($db, $merge);
$merged = row($db, $keep['id']);
hcheck(array_column($merged['evidence'], 'reference') === ['entry 1', 'entry 2'] && $merged['references'] === ['ref-1', 'ref-2'], 'independent kept, identical once');
hcheck(row($db, $lose['id'])['publicationStatus'] === 'archived' && shown($db, 'hadith', 'hadeethenc:9001') === [$keep['id']], 'one remains');
rollback($db, $done['operationId']);
hcheck(row($db, $keep['id'])['evidence'] === $keep['evidence'] && row($db, $lose['id'])['publicationStatus'] === 'published', 'merge undone');

// Evidence is never dropped without a stated reason.
$db = world();
$old = make($db, ['evidence' => [evidence(), evidence('entry 2')]]);
$update = ['type' => 'UPDATE_EVIDENCE', 'relationshipId' => $old['id'], 'expectedRevision' => $old['revision'], 'reason' => 'fix',
    'changes' => ['evidence' => [evidence()]]];
hcheck(in_array('EVIDENCE_EXCLUSION_REASON_REQUIRED', codes(preview($db, $update, CONNECTOR)), true), 'a reason is required');
$first = commit($db, $update + ['excludedEvidence' => [['sourceId' => 'test-source', 'reference' => 'entry 2', 'reason' => 'wrong page']]], CONNECTOR);

// 14, 15, 16, 17: revision conflict, tampering, expiry, idempotent retry.
$db = world();
$old = make($db);
$request = replacing($old, ['targetId' => '2:256']);
$conflict = preview($db, ['expectedRevision' => $old['revision'] + 5] + $request, CONNECTOR);
hcheck(!$conflict['committable'] && in_array('REVISION_CONFLICT', codes($conflict), true), 'expected revision conflict');
$plan = preview($db, $request, CONNECTOR);
$token = $plan['confirmation'];
$key = key_();
hreject(static fn () => relationshipRemediationCommit($db, replacing($old, ['targetId' => '2:257']), $token, key_(), CONNECTOR), 'TOKEN_PAYLOAD_MISMATCH');
hreject(static fn () => relationshipRemediationCommit($db, $request, 'rm1.9999999999.' . str_repeat('a', 32), key_(), CONNECTOR), 'TOKEN_INVALID');
hreject(static fn () => relationshipRemediationCommit($db, $request, $token, key_(), OWNER), 'TOKEN_MISMATCH');
hreject(static fn () => relationshipRemediationCommit($db, $request, $token, key_(), ['ownerConfirmed' => false] + CONNECTOR), 'OWNER_CONFIRMATION_REQUIRED');
hreject(static fn () => relationshipRemediationCommit($db, $request, $token, 'short', CONNECTOR), 'INVALID_IDEMPOTENCY_KEY');
$db->prepare('UPDATE relationship_operations SET expires_at = ? WHERE token_hash = ?')->execute([time() - 1, hash('sha256', $token)]);
hreject(static fn () => relationshipRemediationCommit($db, $request, $token, key_(), CONNECTOR), 'TOKEN_EXPIRED');
$plan = preview($db, $request, CONNECTOR);
$once = relationshipRemediationCommit($db, $request, $plan['confirmation'], $key, CONNECTOR);
$state = snapshot($db);
$twice = relationshipRemediationCommit($db, $request, $plan['confirmation'], $key, CONNECTOR);
hcheck($twice['replayed'] === true && $twice['operationId'] === $once['operationId'] && snapshot($db) === $state, 'a retry returns the stored result');
hreject(static fn () => relationshipRemediationCommit($db, replacing($old, ['targetId' => '2:257']), $plan['confirmation'], $key, CONNECTOR), 'IDEMPOTENCY_KEY_REUSED');
hreject(static fn () => relationshipRemediationCommit($db, $request, $plan['confirmation'], key_(), CONNECTOR), 'OPERATION_ALREADY_COMPLETED');

// 18, 19, 20: a failure at any step leaves everything as it was.
foreach (['BEFORE INSERT ON relationship_records', "BEFORE UPDATE ON relationship_records WHEN NEW.publication_status = 'archived'",
    'BEFORE INSERT ON relationship_supersessions'] as $n => $moment) {
    $db = world();
    $old = make($db, ['targetId' => '2:183-185'], true);
    $request = replacing($old, $range, ['publicationPlan' => 'switch', 'scientificApproval' => APPROVAL]);
    $plan = preview($db, $request);
    $before = snapshot($db);
    $db->exec('CREATE TEMP TRIGGER inject_failure ' . $moment . " BEGIN SELECT RAISE(ABORT, 'injected failure'); END");
    hreject(static fn () => relationshipRemediationCommit($db, $request, $plan['confirmation'], key_(), OWNER), 'injected failure');
    hcheck(snapshot($db) === $before && row($db, $old['id'])['publicationStatus'] === 'published', 'failure ' . $n . ' rolls everything back');
    hcheck((int) $db->query('SELECT COUNT(*) FROM relationship_operation_events')->fetchColumn() === 0, 'no event for a failed operation');
    $db->exec('DROP TRIGGER inject_failure');
    hcheck(relationshipRemediationCommit($db, $request, $plan['confirmation'], key_(), OWNER)['status'] === 'committed', 'the same preview succeeds after the fault');
}

// 21, 22: rollback restores; a later edit blocks it.
$db = world();
$old = make($db, ['targetId' => '2:183-185'], true);
$done = commit($db, replacing($old, $range, ['publicationPlan' => 'switch', 'scientificApproval' => APPROVAL]));
$newId = relationshipLineage($db, $old['id'])['links'][0]['newRelationshipId'];
hreject(static fn () => rollback($db, $done['operationId'], CONNECTOR), 'committable');
rollback($db, $done['operationId']);
hcheck(row($db, $old['id'])['publicationStatus'] === 'published' && row($db, $newId)['publicationStatus'] === 'archived', 'restored');
hcheck(shown($db, 'hadith', 'hadeethenc:9001', 'published') === [$old['id']], 'public state restored');
hcheck(relationshipRemediationGet($db, $done['operationId'])['status'] === 'rolled_back'
    && array_column(relationshipRemediationGet($db, $done['operationId'])['events'], 'event') === ['executed', 'rolled_back'], 'the log keeps both');
$db = world();
$old = make($db);
$first = commit($db, ['type' => 'UPDATE_EVIDENCE', 'relationshipId' => $old['id'], 'expectedRevision' => $old['revision'], 'reason' => 'one',
    'changes' => ['references' => ['ref-9']]], CONNECTOR);
$held = relationshipRemediationRollbackPreview($db, $first['operationId'], CONNECTOR);
$now = row($db, $old['id']);
commit($db, ['type' => 'UPDATE_EVIDENCE', 'relationshipId' => $old['id'], 'expectedRevision' => $now['revision'], 'reason' => 'two',
    'changes' => ['references' => ['ref-10']]], CONNECTOR);
hreject(static fn () => relationshipRemediationRollback($db, $first['operationId'], 'late', $held['confirmation'], key_(), CONNECTOR), 'ROLLBACK_CONFLICT');
hcheck(relationshipRemediationRollbackPreview($db, $first['operationId'], CONNECTOR)['committable'] === false, 'later changes are never overwritten');
hcheck(row($db, $old['id'])['references'] === ['ref-10'], 'the later edit survives');

// 23: legacy records are never written; a proposal is only a stored plan.
$db = world();
hpublish($db, 'relationship', ['id' => hadithRelationshipId('hadeethenc:9001', 'quran_verse', '2:183-185', 'thematic'), 'sourceHadithId' => 'hadeethenc:9001',
    'targetType' => 'quran_verse', 'targetId' => '2:183-185', 'relationType' => 'thematic', 'description' => ['ar' => 'قديم', 'en' => 'Legacy'],
    'evidence' => [evidence()]]);
catalogCacheClear($db);
relationshipCacheClear($db);
relationshipTables($db);
$legacy = relationshipLegacyHadith($db)[0];
$stored = static fn (): string => catalogJson([$db->query("SELECT * FROM hadith_items WHERE kind = 'relationship'")->fetchAll(), snapshot($db)]);
$before = $stored();
$plan = preview($db, replacing($legacy, $range));
hcheck($plan['classification'] === 'BLOCKED_LEGACY' && !$plan['committable'], 'legacy is protected even from the owner');
$proposal = ['type' => 'LEGACY_REMEDIATION_PROPOSAL'] + replacing($legacy, $range);
$done = commit($db, $proposal, CONNECTOR);
hcheck($done['status'] === 'proposal_recorded' && $stored() === $before, 'the proposal changes no record');
hcheck(shown($db, 'hadith', 'hadeethenc:9001') === [$legacy['id']], 'the legacy record is still shown');
hreject(static fn () => relationshipRemediationRollbackPreview($db, $done['operationId'], OWNER), 'ROLLBACK_CONFLICT');

// 28: batches refuse overlap, state their atomicity, and are all-or-nothing or resumable.
$db = world();
$a = make($db);
$b = make($db, ['targetId' => '2:256']);
$item = static fn (array $record, string $reference): array => ['type' => 'UPDATE_EVIDENCE', 'relationshipId' => $record['id'],
    'expectedRevision' => $record['revision'], 'reason' => 'batch', 'changes' => ['references' => [$reference]]];
$overlap = preview($db, ['atomicity' => 'batch', 'operations' => [$item($a, 'x'), $item($a, 'y')]], CONNECTOR);
hcheck(!$overlap['committable'] && in_array('BATCH_OVERLAP', codes($overlap['operations'][1]), true), 'overlapping operations are refused');
hreject(static fn () => preview($db, ['operations' => [$item($a, 'x')]], CONNECTOR), 'atomicity');
hreject(static fn () => preview($db, ['atomicity' => 'batch', 'sha256' => str_repeat('0', 64), 'operations' => [$item($a, 'x')]], CONNECTOR), 'MANIFEST_HASH_MISMATCH');
hreject(static fn () => preview($db, ['atomicity' => 'batch', 'operations' => array_fill(0, REMEDIATION_MAX_BATCH + 1, $item($a, 'x'))], CONNECTOR), 'INVALID_BATCH');
$batch = ['atomicity' => 'batch', 'operations' => [$item($a, 'x'), $item($b, 'y')]];
$plan = preview($db, $batch, CONNECTOR);
$before = snapshot($db);
$db->exec('CREATE TEMP TRIGGER inject_failure BEFORE UPDATE ON relationship_records WHEN OLD.id = ' . $db->quote($b['id']) . " BEGIN SELECT RAISE(ABORT, 'injected failure'); END");
hreject(static fn () => relationshipRemediationCommit($db, $batch, $plan['confirmation'], key_(), CONNECTOR), 'injected failure');
hcheck(snapshot($db) === $before, 'an atomic batch keeps nothing of a partial run');
$db->exec('DROP TRIGGER inject_failure');
$done = relationshipRemediationCommit($db, $batch, $plan['confirmation'], key_(), CONNECTOR);
hcheck($done['atomicity'] === 'batch' && count($done['results']) === 2 && row($db, $b['id'])['references'] === ['y'], 'the batch commits together');
$c = make($db, ['targetId' => '2:257']);
$d = make($db, ['targetId' => '2:258']);
$resumable = ['atomicity' => 'per_operation', 'operations' => [$item($c, 'x'), $item($d, 'y')]];
$plan = preview($db, $resumable, CONNECTOR);
$key = key_();
$db->exec('CREATE TEMP TRIGGER inject_failure BEFORE UPDATE ON relationship_records WHEN OLD.id = ' . $db->quote($d['id']) . " BEGIN SELECT RAISE(ABORT, 'injected failure'); END");
$partial = relationshipRemediationCommit($db, $resumable, $plan['confirmation'], $key, CONNECTOR);
hcheck($partial['status'] === 'partial' && $partial['failed'] === 1 && row($db, $c['id'])['references'] === ['x'], 'per-operation results are reported');
$db->exec('DROP TRIGGER inject_failure');
$resumed = relationshipRemediationCommit($db, $resumable, $plan['confirmation'], $key, CONNECTOR);
hcheck($resumed['status'] === 'committed' && ($resumed['results'][0]['resumed'] ?? false) === true && row($db, $d['id'])['references'] === ['y'], 'the same call resumes safely');
hcheck(row($db, $c['id'])['revision'] === $c['revision'] + 1, 'the finished item is not run twice');
hcheck((relationshipRemediationCommit($db, $resumable, $plan['confirmation'], $key, CONNECTOR)['replayed'] ?? false) === true, 'then it only returns the stored result');

// Retiring a published record needs an explicit acknowledgement.
$db = world();
$old = make($db, [], true);
$retire = ['type' => 'RETIRE_RELATIONSHIP', 'relationshipId' => $old['id'], 'expectedRevision' => $old['revision'], 'reason' => 'harmful link'];
hcheck(preview($db, $retire)['classification'] === 'BLOCKED_PUBLICATION', 'removal is acknowledged');
$done = commit($db, $retire + ['acknowledgeContentRemoval' => true]);
hcheck(shown($db, 'hadith', 'hadeethenc:9001', 'published') === [], 'retired');

// 29: a connector cannot change published records, approve, or borrow authority from the payload.
$db = world();
$old = make($db, ['targetId' => '2:183-185'], true);
foreach ([replacing($old, $range, ['publicationPlan' => 'switch', 'scientificApproval' => APPROVAL]),
    ['type' => 'RETIRE_RELATIONSHIP', 'relationshipId' => $old['id'], 'expectedRevision' => $old['revision'], 'reason' => 'x', 'acknowledgeContentRemoval' => true]] as $request) {
    $plan = preview($db, $request, CONNECTOR);
    hcheck(!$plan['committable'] && $plan['authorizationRequired'] === 'owner' && $plan['confirmation'] === null, 'owner only');
}
hcheck(in_array('UNSUPPORTED_FIELD', codes(preview($db, replacing($old, $range, ['authority' => 'owner']), CONNECTOR)), true), 'authority is not a payload field');
hcheck(in_array('UNSUPPORTED_FIELD', codes(preview($db, replacing($old, $range + ['publicationStatus' => 'published']), CONNECTOR)), true), 'status is not a payload field');

// 30: history is complete and cannot be rewritten.
$done = commit($db, replacing($old, $range), CONNECTOR);
foreach (['UPDATE relationship_operation_events SET actor = \'x\'', 'DELETE FROM relationship_operation_events',
    'UPDATE relationship_revisions SET actor = \'x\'', 'DELETE FROM relationship_reviews'] as $sql) {
    hreject(static fn () => $db->exec($sql));
}
foreach ($db->query('SELECT id, revision FROM relationship_records')->fetchAll() as $record) {
    $revisions = $db->query('SELECT revision FROM relationship_revisions WHERE relationship_id = ' . $db->quote($record['id']) . ' ORDER BY revision')->fetchAll(PDO::FETCH_COLUMN);
    hcheck((int) end($revisions) === (int) $record['revision'], 'every current revision has its history row');
}
$history = relationshipRemediationList($db);
hcheck($history['total'] === 1 && $history['items'][0]['operationId'] === $done['operationId'], 'previews are not listed as history');

// The MCP tools: draft authority, clear error codes, correct annotations.
$db = world();
agentTables($db);
$key = ['id' => 7, 'label' => 'synthetic', 'key_hash' => str_repeat('a', 64)];
$old = make($db, ['targetId' => '2:183-185']);
$tools = array_column(agentTools('dashboard'), null, 'name');
foreach (['preview_remediation', 'get_remediation_operation', 'list_remediation_operations', 'preview_remediation_rollback', 'get_lineage'] as $name) {
    hcheck(($tools['relationships_' . $name]['annotations']['readOnlyHint'] ?? false) === true, $name . ' is read-only');
}
foreach (['commit_remediation', 'commit_remediation_rollback'] as $name) {
    hcheck(($tools['relationships_' . $name]['annotations']['readOnlyHint'] ?? true) === false, $name . ' is a write');
}
$call = static fn (string $tool, array $args = []): array => catalogAgentCall($db, $key, $tool, $args);
$request = replacing($old, $range);
$plan = $call('relationships_preview_remediation', ['request' => $request]);
hreject(static fn () => $call('relationships_commit_remediation', ['request' => $request, 'confirmation' => $plan['confirmation'], 'idempotencyKey' => 'mcp-key-0001']), 'OWNER_CONFIRMATION_REQUIRED');
$done = $call('relationships_commit_remediation', ['request' => $request, 'confirmation' => $plan['confirmation'], 'idempotencyKey' => 'mcp-key-0001', 'ownerConfirmed' => true]);
hcheck($done['success'] && $done['status'] === 'committed', 'MCP commit');
hcheck($call('relationships_get', ['id' => $old['id']])['relationship']['supersededByRelationshipId'] === $plan['replacementRelationshipId'], 'get shows lineage');
hcheck(count($call('relationships_get_lineage', ['relationshipId' => $old['id']])['links']) === 1, 'lineage tool');
hcheck($call('relationships_overview')['total'] === 1, 'overview counts the current record only');
hcheck($call('relationships_list_remediation_operations')['total'] === 1, 'list tool');
hcheck($call('relationships_get_remediation_operation', ['operationId' => $done['operationId']])['status'] === 'committed', 'get operation tool');
$undo = $call('relationships_preview_remediation_rollback', ['operationId' => $done['operationId']]);
$undone = $call('relationships_commit_remediation_rollback', ['operationId' => $done['operationId'], 'reason' => 'test', 'confirmation' => $undo['confirmation'],
    'idempotencyKey' => 'mcp-key-0002', 'ownerConfirmed' => true]);
hcheck($undone['status'] === 'rolled_back' && row($db, $old['id'])['publicationStatus'] === 'draft', 'MCP rollback');

// The owner screen: owner only, preview first, hidden fields cannot be edited, and the page renders in both directions.
$db = world();
$old = make($db, ['targetId' => '2:183-185'], true);
$_SESSION = [];
$admin = ['id' => 1, 'role' => 'owner', 'username' => 'owner'];
$_POST = ['operation_type' => 'REPLACE_RELATIONSHIP', 'id' => $old['id'], 'revision' => (string) $old['revision'], 'reason' => 'screen',
    'sourceType' => 'hadith', 'sourceId' => 'hadeethenc:9001', 'targetType' => 'quran_verse_range', 'targetId' => '2:183-185',
    'relationType' => 'thematic', 'direction' => 'directed', 'publication_plan' => 'switch', 'approval_confirmed' => '1', 'approval_note' => 'checked',
    'description_ar' => $old['description']['ar'], 'description_en' => $old['description']['en'],
    'evidence' => 'test-source | entry 1 | سبب الربط | Why it links', 'references' => 'ref-1', 'topics' => 'topic-1', 'excluded' => ''];
foreach (['reviewer', 'editor'] as $role) {
    hreject(static fn () => catalogAdminChange($db, ['id' => 2, 'role' => $role, 'username' => $role], 'relationships', 'relationship_remediation_preview'), 'Owner only');
}
hreject(static fn () => catalogAdminChange($db, $admin, 'topics', 'relationship_remediation_preview'), 'القسم الخطأ');
$before = snapshot($db);
catalogAdminChange($db, $admin, 'relationships', 'relationship_remediation_preview');
$held = $_SESSION['remediation'];
hcheck($held['preview']['committable'] && $held['request']['replacement'] === ['targetType' => 'quran_verse_range'], 'the form sends only what changed');
hcheck(snapshot($db) === $before, 'the screen preview changes nothing');
$screen = static function () use ($db, $admin): string {
    ob_start();
    catalogAdminView($db, $admin, 'relationships', null);
    return (string) ob_get_clean();
};
$_GET = [];
$html = $screen();
hcheck(str_contains($html, 'dir="rtl"') && str_contains($html, 'relationship_remediation_commit') && str_contains($html, 'quran_verse_range'), 'Arabic comparison renders');
$_GET = ['lang' => 'en'];
hcheck(str_contains($screen(), 'dir="ltr"') && str_contains($screen(), 'Execute'), 'English comparison renders left to right');
$_GET = [];
$_POST = ['request' => catalogJson(['reason' => 'edited'] + $held['request']), 'confirmation' => $held['preview']['confirmation'], 'idempotency_key' => $held['key'], 'owner_confirm' => '1'];
hreject(static fn () => catalogAdminChange($db, $admin, 'relationships', 'relationship_remediation_commit'), 'TOKEN_PAYLOAD_MISMATCH');
$_POST = ['request' => catalogJson($held['request']), 'confirmation' => $held['preview']['confirmation'], 'idempotency_key' => $held['key']];
hreject(static fn () => catalogAdminChange($db, $admin, 'relationships', 'relationship_remediation_commit'), 'OWNER_CONFIRMATION_REQUIRED');
$_POST['owner_confirm'] = '1';
catalogAdminChange($db, $admin, 'relationships', 'relationship_remediation_commit');
catalogAdminChange($db, $admin, 'relationships', 'relationship_remediation_commit');
hcheck(relationshipRemediationList($db)['total'] === 1 && count(shown($db, 'hadith', 'hadeethenc:9001', 'published')) === 1, 'a double submit runs once');
$_POST = ['operation_id' => relationshipRemediationList($db)['items'][0]['operationId'], 'owner_confirm' => '1'];
catalogAdminChange($db, $admin, 'relationships', 'relationship_remediation_rollback_preview');
$_POST += ['confirmation' => $_SESSION['remediation']['rollback']['confirmation'], 'idempotency_key' => $_SESSION['remediation']['key'], 'reason' => 'screen rollback'];
catalogAdminChange($db, $admin, 'relationships', 'relationship_remediation_rollback');
hcheck(shown($db, 'hadith', 'hadeethenc:9001', 'published') === [$old['id']], 'rolled back from the screen');
$_POST = [];

// Export keeps superseded history and says what replaced it, in both reading modes; lists agree.
$db = world();
$old = make($db, ['targetId' => '2:183-185'], true);
$request = replacing($old, ['targetType' => 'quran_verse_range'], ['publicationPlan' => 'switch', 'scientificApproval' => APPROVAL]);
$newId = preview($db, $request)['operations'][0]['replacementRelationshipId'] ?? preview($db, $request)['replacementRelationshipId'];
commit($db, $request);
foreach ([false, true] as $snapshotMode) {
    $page = relationshipExportPage($db, ['mode' => 'compact', 'snapshot' => $snapshotMode]);
    $byId = [];
    foreach ($page['items'] as $item) $byId[((array) $item)['id']] = (array) $item;
    hcheck(($byId[$old['id']]['superseded'] ?? false) === true && $byId[$old['id']]['supersededByRelationshipId'] === $newId, 'export names the replacement');
}
foreach (relationshipList($db, [], 50)['items'] as $item) {
    if ($item['id'] === $old['id']) hcheck($item['superseded'] === true, 'list is annotated');
}
hcheck(shown($db, 'hadith', 'hadeethenc:9001', 'published') === [$newId], 'only the replacement is current');

$db = world();
$gone = make($db);
$done = commit($db, replacing($gone, ['targetId' => '2:256']));
$gone = row($db, $gone['id']);
$check = relationshipValidateBatch($db, ['schemaVersion' => 2, 'relationships' => [['expectedRevision' => $gone['revision']] + array_intersect_key($gone,
    array_flip(['sourceType', 'sourceId', 'targetType', 'targetId', 'relationType', 'direction', 'description', 'evidence']))]], 'update');
hcheck($check['results'][0]['errors'][0]['code'] === 'SUPERSEDED', 'a superseded link cannot be written again');

// Counts reconcile across tools after a replacement: history = current + superseded.
$db = world();
$old = make($db, [], true);
make($db, ['targetId' => '2:257']);
commit($db, replacing($old, ['targetId' => '2:256'], ['publicationPlan' => 'switch', 'scientificApproval' => APPROVAL]));
relationshipCacheClear($db);
$counts = relationshipRecordCounts($db);
hcheck($counts === ['totalRecords' => 3, 'currentRecords' => 2, 'supersededRecords' => 1, 'currentActive' => 2, 'currentArchived' => 0], 'counts: ' . catalogJson($counts));
hcheck(count(relationshipAllCurrent($db)) === $counts['currentRecords'] && relationshipList($db, [], 50)['total'] === $counts['totalRecords'], 'overview and list reconcile');
foreach (['current' => 2, 'superseded' => 1, 'all' => 3] as $state => $expected) {
    hcheck(relationshipList($db, ['recordState' => $state], 50)['total'] === $expected, 'list by ' . $state);
    hcheck(relationshipList($db, ['recordState' => $state, 'query' => 'rel2-'], 50)['total'] === $expected, 'searched list by ' . $state);
    foreach ([false, true] as $snapshotMode) {
        $export = relationshipExportPage($db, ['recordState' => $state, 'snapshot' => $snapshotMode]);
        hcheck(count($export['items']) === $expected, 'export by ' . $state);
        hcheck(((array) $export['meta']['recordCounts'])['totalRecords'] === 3, 'export states the historical total');
    }
}
hreject(static fn () => relationshipList($db, ['recordState' => 'bogus']), 'INVALID_FILTER');
$overview = knowledgeGraphOverview($db)['relationships'];
hcheck($overview['total'] === 2 && $overview['recordCounts'] === $counts, 'the knowledge graph overview says which total it gives');

// Owner batch from the dashboard: one manifest, one confirmation per chunk, decisions come from the owner and never from the file.
$db = world();
$rows = [make($db, ['targetType' => 'quran_verse', 'targetId' => '2:183-185'], true), make($db, ['targetType' => 'quran_verse', 'targetId' => '2:1-3'], true)];
$manifest = ['operations' => array_map(static fn (array $old): array => replacing($old, ['targetType' => 'quran_verse_range'],
    ['publicationPlan' => 'switch', 'scientificApproval' => APPROVAL]), $rows)];
$asConnector = preview($db, ['atomicity' => 'batch'] + $manifest, CONNECTOR);
hcheck(!$asConnector['committable'] && $asConnector['confirmation'] === null, 'a connector cannot run a published batch');
$_SESSION = [];
$run = static fn (string $action): string => catalogAdminChange($db, $admin, 'relationships', 'relationship_remediation_batch_' . $action);
$_POST = ['manifest' => catalogJson($manifest)];
hreject(static fn () => catalogAdminChange($db, ['id' => 2, 'role' => 'editor', 'username' => 'e'], 'relationships', 'relationship_remediation_batch_load'), 'Owner only');
$run('load');
hcheck(!isset($_SESSION['remediation_batch']['operations'][0]['scientificApproval']), 'an approval inside the file is dropped');
$_POST = ['atomicity' => 'batch'];
$run('preview');
hcheck($_SESSION['remediation_batch']['preview']['confirmation'] === null, 'without the owner approval the chunk is blocked');
$_POST = ['atomicity' => 'batch', 'approval_confirmed' => '1', 'approval_note' => 'reviewed the chunk'];
$before = snapshot($db);
$run('preview');
hcheck(snapshot($db) === $before && $_SESSION['remediation_batch']['preview']['confirmation'] !== null, 'the chunk preview changes nothing');
hcheck(str_contains($screen(), 'confirm_count'), 'the chunk table renders');
$_POST = ['owner_confirm' => '1', 'confirm_count' => '1'];
hreject(static fn () => $run('commit'), 'Type the number');
$_POST = ['confirm_count' => '2'];
hreject(static fn () => $run('commit'), 'OWNER_CONFIRMATION_REQUIRED');
$_POST = ['owner_confirm' => '1', 'confirm_count' => '2'];
$run('commit');
hcheck($_SESSION['remediation_batch']['done'] === 2 && $_SESSION['remediation_batch']['offset'] === 2, 'both ran with one confirmation');
relationshipCacheClear($db);
hcheck(relationshipRecordCounts($db)['supersededRecords'] === 2 && count(shown($db, 'quran_verse_range', '2:183-185', 'published')) === 1, 'published records were replaced');
hreject(static fn () => $run('commit'), 'No open batch');
// A long manifest is taken 100 at a time.
$_POST = ['manifest' => catalogJson(['operations' => array_fill(0, 250, ['type' => 'RETIRE_RELATIONSHIP', 'relationshipId' => 'rel2-none', 'expectedRevision' => 1, 'reason' => 'x'])])];
$run('load');
$_POST = [];
$run('skip');
hcheck($_SESSION['remediation_batch']['offset'] === 100 && count($_SESSION['remediation_batch']['operations']) === 250, 'chunked by the engine limit');
$_POST = ['manifest' => '{"operations": []}'];
hreject(static fn () => $run('load'), '1-2000');
$_SESSION = [];
$_POST = [];

echo "Relationship remediation checks passed\n";
