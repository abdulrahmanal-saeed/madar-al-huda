<?php
declare(strict_types=1);
// Included by the Phase 06 integration test. All content and approvals here are fixture data.
$db = hdb();
hadithReviewMigrate($db);
$book = HADITH_EDITORIAL_PILOT_BOOK;
$owner = huser('owner', 1);
$editor = huser('editor', 3);
$reviewer = huser();
$internal = 'madar-hadith-glossary';
$external = 'fixture-third-party';
hadithSave($db, 'source', hsource(), 0, 'user:1');
hadithSave($db, 'source', hsource($internal, 'allowed', 'allowed') + ['license' => 'Synthetic internal licence'], 0, 'user:1');
hadithSave($db, 'source', hsource($external) + ['license' => 'Synthetic external licence'], 0, 'user:1');
hpublish($db, 'book', hbook($book, ['expectedCount' => 40]));
$stableId = static fn (int $number): string => 'mh:round-one-fixture-' . $number;
$ids = array_map($stableId, range(1, 40));
$policy = hadithCompletenessPolicy($db, $book);
$rules = $policy['rules'];
$rules['requiredWarnings'][$ids[0]] = ['translation_discrepancy'];
hreject(fn () => hadithCompletenessRecordPolicy($db, $reviewer, $book, 1, $policy['event'], $rules, 'Fixture context'), 'role');
hadithCompletenessRecordPolicy($db, $owner, $book, 1, $policy['event'], $rules, 'Fixture requirements for warning coverage');
hreject(fn () => hadithCompletenessRecordPolicy($db, $owner, $book, 1, $policy['event'], $rules, 'Stale policy preview'), 'policy changed');
$policy = hadithCompletenessPolicy($db, $book);

$inspectionPaths = ['title.ar', 'title.en', 'text.ar', 'text.en', 'narrator.ar', 'narrator.en', 'explanation.ar', 'explanation.en',
    'takhrij.ar', 'takhrij.en', 'benefits', 'words', 'gradings', 'references'];
$originals = $inspections = $byRole = $reviewsByHadith = [];
foreach ($ids as $index => $id) {
    $n = $index + 1;
    hadithSave($db, 'hadith', hhadith($id, [
        'text' => ['ar' => 'لفظ تجريبي ' . $n, 'en' => 'Synthetic imported record ' . $n],
        'explanation' => ['ar' => 'شرح مصدر تجريبي', 'en' => 'Synthetic imported explanation'], 'topics' => [],
        'entries' => [['bookId' => $book, 'number' => (string) $n, 'order' => $n]],
    ]), 0, hadithActor($editor));
    $originals[$id] = hadithLatestBody($db, 'hadith', $id);
    foreach ($inspectionPaths as $path) $inspections[] = ['op' => 'inspect', 'hadithId' => $id, 'fieldPath' => $path];

    $reviewSpecs = [
        ['first', 'words', 'words', 'terminology', $internal],
        ['first', 'benefits', 'benefits', 'grammar', $internal],
        ['first', 'explanation.en', 'explanation', 'grammar', $internal],
        ['external', 'text.en', 'text', 'grammar', $external],
        ['restricted', 'takhrij.en', 'takhrij', 'grammar', $external],
        ['pending', 'narrator.en', 'narrator', 'grammar', null],
        ['pending', 'gradings', 'gradings', 'source_verification', null],
        ['pending', 'references', 'references', 'source_verification', null],
    ];
    if ($n <= 14) $reviewSpecs[] = ['pending', 'context', 'scholarly_context', 'source_verification', null];
    foreach ($reviewSpecs as $indexOfReview => [$group, $path, $category, $issue, $sourceId]) {
        $target = hadithReviewResolve($originals[$id], $path, null);
        $excerpt = is_string($target['value']) ? $target['value'] : '';
        $proposal = ['op' => 'create', 'hadithId' => $id, 'fieldPath' => $path, 'category' => $category, 'language' => 'en',
            'issueType' => $issue, 'severity' => 'low', 'originalExcerpt' => $excerpt, 'sourceId' => $sourceId,
            'suggestedText' => ['en' => 'Private collection proposal ' . $n . '-' . $indexOfReview],
            'reason' => ['en' => 'Private collection rationale'], 'references' => $sourceId === null ? [] : [
                ['sourceId' => $sourceId, 'title' => 'Synthetic editorial reference', 'locator' => (string) $n]
            ]];
        $saved = hadithReviewSave($db, $editor, $proposal);
        hcheck($saved['status'] === 'created', 'each synthetic proposal is independently registered');
        $byRole[$group][] = $saved['id'];
        if (in_array($group, ['first', 'external'], true)) $reviewsByHadith[$id][] = $saved['id'];
    }
}
$ctx = ['actor' => 'mcp-key:1', 'channel' => 'mcp', 'secret' => 'synthetic review confirmation key'];
foreach (array_chunk($inspections, 100) as $chunk) {
    $envelope = ['schemaVersion' => 1, 'items' => $chunk];
    $plan = hadithReviewRun($db, $envelope, $ctx);
    hcheck($plan['confirmation'] !== null, 'inspection batch previews');
    hcheck(hadithReviewRun($db, $envelope, $ctx + ['ownerConfirmed' => true], $plan['confirmation'])['saved'], 'inspection batch commits');
}
$coverage = hadithReviewCoverage($db, $book);
hcheck(hadithReviewStats($db, ['bookId' => $book])['total'] === 334 && $coverage['inspection']['fieldsInspected'] === 560,
    '334 private reviews and 560 recorded inspections match the collection fixture');
hcheck(hadithWorkspaceBook($db, $book, 0)['totals']['reviewed'] === 0 && hadithFeedEntries($db, $book, null, 0, 50) === null,
    'coverage alone cannot clear or expose the collection');

$batchPlan = static function (array $selected, array $user, string $operation, string $decision, string $origin) use ($db): array {
    $items = [];
    foreach ($selected as $id) $items[$id] = (int) hadithReviewRow($db, $id)['review_revision'];
    $note = 'Private collection decision rationale';
    $plan = hadithReviewBatchPlan($db, $user, $items, $operation, $decision, $origin, $note);
    return compact('items', 'operation', 'decision', 'origin', 'note', 'plan') + ['hash' => hadithHash($plan)];
};
$decideReviews = static function (array $ids, array $user, string $operation, string $decision, string $origin = '') use ($db, $batchPlan): void {
    foreach (array_chunk($ids, 40) as $chunk) hadithReviewBatchCommit($db, $user, $batchPlan($chunk, $user, $operation, $decision, $origin));
};

$example = $byRole['first'][0];
$before = hadithReviewAuthored(hadithReviewRow($db, $example));
$preview = $batchPlan([$example], $owner, 'rights', 'permitted', 'madar_original');
$fact = $preview['plan'][$example]['sources'][$internal];
hcheck($fact['provenance'] === 'first_party' && $fact['record']['license'] === 'Synthetic internal licence'
    && $fact['record']['modification'] === 'allowed' && $fact['record']['redistribution'] === 'allowed',
    'registered first-party ID has provenance and both licence facts in the preview');
hreject(fn () => $batchPlan([$byRole['external'][0]], $owner, 'rights', 'permitted', 'madar_original'), 'declared provenance');
hreject(fn () => $batchPlan([$example], $owner, 'rights', 'permitted', 'third_party_verbatim'), 'declared provenance');
$decideReviews($byRole['first'], $owner, 'rights', 'permitted', 'madar_original');
hcheck(hadithReviewAuthored(hadithReviewRow($db, $example)) === array_replace($before, ['rightsStatus' => 'permitted'])
    && count(hadithReviewHistory($db, $example)) === 2, 'clearance preserves the registered ID, text, attribution and prior history');
$decideReviews($byRole['external'], $owner, 'rights', 'permitted', 'third_party_verbatim');
$decideReviews($byRole['restricted'], $owner, 'rights', 'restricted', 'third_party_verbatim');
$chosen = [...$byRole['first'], ...$byRole['external']];
$decideReviews($chosen, $editor, 'review', 'in_review');
$decideReviews($chosen, $reviewer, 'review', 'approved');
hcheck(hadithReviewStats($db, ['bookId' => $book])['rightsStatus'] === ['pending' => 134, 'permitted' => 160, 'restricted' => 40],
    'permitted, pending and restricted reviews coexist');
hcheck(hadithWorkspaceBook($db, $book, 0)['totals']['reviewed'] === 0, 'approved private proposals are separate from revision approval');

$insideRef = ['sourceId' => $internal, 'citation' => 'Synthetic first-party citation'];
$outsideRef = ['sourceId' => $external, 'citation' => 'Synthetic third-party citation'];
$draftItems = [];
foreach ($ids as $index => $id) {
    $n = $index + 1;
    $annotation = static fn (string $rowId, string $type, string $en): array => ['id' => $rowId, 'type' => $type,
        'text' => ['ar' => 'إضافة اختبار ' . $rowId, 'en' => $en], 'origin' => 'madar_original', 'references' => [$insideRef]];
    $glossary = [];
    for ($term = 1; $term <= ($n <= 9 ? 3 : 2); $term++) {
        $glossary[] = ['id' => 'term-' . $term, 'word' => 'لفظ تجريبي ' . $term,
            'meaning' => ['ar' => 'معنى تجريبي ' . $term, 'en' => 'Synthetic fixture meaning ' . $term],
            'sourceId' => $internal, 'references' => [$insideRef]];
    }
    $warning = $n === 1 ? [['id' => 'test-warning', 'type' => 'translation_discrepancy',
        'note' => ['ar' => 'تنبيه اختبار', 'en' => 'Synthetic fixture warning'], 'references' => [$insideRef]]] : [];
    $enrichment = [
        $annotation('explanation', 'explanation', 'Public collection explanation ' . $n),
        $annotation('benefit-one', 'benefit', 'Public fixture benefit one'),
        $annotation('benefit-two', 'benefit', 'Public fixture benefit two'),
        array_replace($annotation('clarification', 'translation_clarification', 'Synthetic attributed public wording'),
            ['origin' => 'third_party', 'usage' => 'verbatim', 'materialSourceIds' => [$external], 'references' => [$outsideRef]]),
    ];
    if ($n !== 40) {
        $enrichment[] = $annotation('grading-research', 'grading', 'Synthetic scoped test statement')
            + ['scope' => 'collection_chain', 'scholar' => ['ar' => 'باحث اختبار', 'en' => 'Synthetic fixture researcher']];
    }
    $draftItems[] = ['hadithId' => $id, 'expectedRevision' => 1, 'reviewIds' => $reviewsByHadith[$id],
        'editorialEnrichment' => $enrichment, 'editorialGlossary' => $glossary, 'editorialWarnings' => $warning];
}
$payload = ['items' => $draftItems];
$plan = hadithEditorialDraftPlan($db, $payload);
hcheck(count(hadithEditorialCommit($db, $editor, $payload, hadithHash($plan))) === 40, 'the approved private selections feed 40 explicitly authored drafts');
hreject(fn () => hadithEditorialCommit($db, $editor, $payload, hadithHash($plan)), 'revision changed');

$relation = static fn (string $from, string $type, string $to): array => [
    'id' => hadithRelationshipId($from, $type, $to, 'thematic'), 'sourceHadithId' => $from, 'targetType' => $type,
    'targetId' => $to, 'relationType' => 'thematic', 'description' => ['ar' => 'ربط تجريبي', 'en' => 'Synthetic relationship draft'],
    'evidence' => [['sourceId' => 'test-source', 'reference' => 'Synthetic evidence']],
];
foreach ($ids as $index => $id) {
    hadithSave($db, 'relationship', $relation($id, 'hadith', $ids[($index + 1) % 40]), 0, hadithActor($editor));
    if ($index < 16) hadithSave($db, 'relationship', $relation($id, 'hadith', $ids[$index + 2]), 0, hadithActor($editor));
}
foreach (HADITH_PILOT_EPISODE_CANDIDATES as $number => [$type, $target]) {
    hreject(fn () => hadithSave($db, 'relationship', $relation($stableId($number), $type, $target), 0, hadithActor($editor)), 'was not found');
}
$workspace = hadithWorkspaceBook($db, $book, 0);
hcheck(count($workspace['rows']) === 40 && $workspace['totals']['readerStructured'] === 0, '40 drafts prepare content without exposing it to the reader');
$linked = array_merge(...array_column($workspace['rows'], 'links'));
hcheck(count(array_filter($linked, static fn (array $row): bool => $row['status'] === 'draft')) === 56
    && count(array_filter($linked, static fn (array $row): bool => $row['status'] === 'candidate' && !$row['targetState']['exists'])) === 3,
    '56 valid relationship drafts and 3 blocked targets are distinguishable');
foreach ($ids as $id) {
    hcheck(array_diff_key(hadithLatestBody($db, 'hadith', $id), array_flip(HADITH_EDITORIAL_FIELDS)) === $originals[$id],
        'the draft path preserves imported and protected fixture fields');
    hadithTransition($db, $editor, 'hadith', $id, 'submit', 2);
    hadithTransition($db, $reviewer, 'hadith', $id, 'approve', 2);
}
$selectionFor = static function (array $list, string $axis, string $target = 'latest') use ($db, $book): array {
    $items = [];
    foreach ($list as $id) {
        $row = hadithItem($db, 'hadith', $id);
        $rev = (int) $row[$target === 'published' ? 'published_revision' : 'revision'];
        $selection = ['revision' => $rev, 'target' => $target];
        [$item, $body] = hadithPublicationSelection($db, $book, $id, $selection);
        $items[$id] = $selection + hadithPublicationDecisions($db, $item, $body, hadithPublicationSourceVersions($db))[$axis];
    }
    return $items;
};
$recordDecision = static function (array $list, string $axis, string $state, string $target = 'latest') use ($db, $owner, $reviewer, $book, $selectionFor): void {
    hadithPublicationRecordDecisions($db, $axis === 'rights' ? $owner : $reviewer, $book, $selectionFor($list, $axis, $target),
        $axis, $state, 'Private revision decision rationale');
};
$stale = $selectionFor($ids, 'scholarly');
$recordDecision([$ids[39]], 'scholarly', 'changes_required');
hreject(fn () => hadithPublicationRecordDecisions($db, $reviewer, $book, $stale, 'scholarly', 'approved', 'Private stale batch rationale'), 'decision changed');
hcheck($selectionFor([$ids[0]], 'scholarly')[$ids[0]]['state'] === 'pending', 'last-row conflict undoes the first 39 decisions');
foreach (HADITH_EDITORIAL_DECISIONS as $axis) $recordDecision($ids, $axis, 'approved');
hcheck(hadithFeedEntries($db, $book, null, 0, 50) === null && hadithWorkspaceOffline($db, $book) === null, 'complete approvals alone publish nothing');

$lastId = $ids[39];
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $lastId, 'publish', 2), 'scopedGrading');
$exception = hadithWorkspaceBook($db, $book, 0)['rows'][$lastId]['completeness'];
hcheck(array_keys($exception['blocking']) === ['scopedGrading'], 'all other fixture content is complete');
$rules['requiredWarnings'][$ids[1]] = [];
hadithCompletenessRecordPolicy($db, $owner, $book, 1, $policy['event'], $rules, 'Fixture versioned policy revision');
hreject(fn () => hadithCompletenessRecordException($db, $reviewer, $book, $lastId, 2, $exception['basis'], ['scopedGrading'], true, 'Outdated exception'), 'requirements or findings changed');
$exception = hadithWorkspaceBook($db, $book, 0)['rows'][$lastId]['completeness'];
hadithCompletenessRecordException($db, $reviewer, $book, $lastId, 2, $exception['basis'], ['scopedGrading'], true,
    'No citable grading found for the fixture collection chain; the private review records the search');
$readiness = hadithWorkspaceBook($db, $book, 0);
hcheck($readiness['totals']['prepared'] === 39 && $readiness['totals']['reviewed'] === 40 && $readiness['totals']['eligible'] === 40
    && $readiness['delivery']['readable'] === 0, 'preparation, review, eligibility and reader availability are independent');
foreach ($ids as $id) hadithTransition($db, $reviewer, 'hadith', $id, 'publish', 2);

$built = hadithBuildPackages($db, $reviewer);
hcheck($built['built'][0]['hadiths'] === 40 && $built['errors'] === [], 'the full approved collection builds a package');
$version = $built['built'][0]['version'];
$offered = hadithPackageRow($db, $book, $version);
$package = json_decode(gzdecode($offered['body']), true, 64, JSON_THROW_ON_ERROR);
$records = array_column($package['hadiths'], null, 'stableId');
hcheck(count($records) === 40 && $package['relationships'] === [], 'all approved records and none of the draft links reach downloads');
$countGlossary = $countBenefits = $countExplanations = 0;
foreach ($ids as $id) {
    $online = hadithFeedRecord($db, $id);
    hcheck($online['hadiths'][0] === $records[$id] && $online['relationships'] === [], 'the reader and package agree for every approved revision');
    $countGlossary += count($records[$id]['editorialGlossary']);
    $types = array_count_values(array_column($records[$id]['editorialEnrichment'], 'type'));
    $countBenefits += $types['benefit'];
    $countExplanations += $types['explanation'];
}
hcheck([$countGlossary, $countBenefits, $countExplanations] === [89, 80, 40], '89 glossary items, 80 bilingual benefits and 40 bilingual explanations are delivered');
hcheck(!in_array('grading', array_column($records[$lastId]['editorialEnrichment'], 'type'), true), 'the unavailable scholarly assessment is not invented');
$public = hadithJson($package);
foreach (['Private collection proposal', 'Private revision decision rationale', 'No citable grading found', $example, 'Synthetic relationship draft'] as $private) {
    hcheck(!str_contains($public, $private), 'private proposals, dispositions and draft relationships stay out of the package');
}
hcheck(hadithFeedSearch($db, 'public collection explanation', $book, 0, 50)['total'] === 40
    && hadithFeedSearch($db, 'private collection proposal', $book, 0, 50)['total'] === 0, 'search exposes only approved published annotation text');

$id = $ids[0];
$draft = hadithLatestBody($db, 'hadith', $id);
$draft['editorialEnrichment'][0]['text']['en'] = 'Future private replacement';
hadithSave($db, 'hadith', $draft, 2, hadithActor($editor));
$recordDecision([$id], 'scholarly', 'changes_required');
hcheck(hadithFeedRecord($db, $id)['hadiths'][0] === $records[$id] && hadithPackageRow($db, $book, $version) !== null,
    'a newer unpublished draft decision does not invalidate an approved release');
foreach (['scholarly', 'language'] as $axis) {
    $recordDecision([$id], $axis, 'changes_required', 'published');
    $manifest = hadithManifest($db);
    hcheck($manifest['packages'] === [] && $manifest['withdrawn'] === [['id' => $book, 'version' => $version, 'reason' => 'editorial_clearance_changed']]
        && hadithPackageResponse(hadithPackageRow($db, $book, $version), null)['status'] === 404, 'revocation withdraws the manifested and directly downloadable package');
    hcheck(hadithFeedBooks($db)['books'][0]['hadithCount'] === 39 && hadithFeedEntries($db, $book, null, 0, 50)['total'] === 39
        && hadithFeedRecord($db, $id) === null && hadithFeedSearch($db, 'public collection explanation', $book, 0, 50)['total'] === 39,
        'revocation removes only the affected record from the catalogue, its entries, search and the online reader');
    $published = hadithWorkspaceBook($db, $book, 0, true);
    hcheck($published['delivery']['published'] === 40 && $published['delivery']['readable'] === 39
        && (int) $published['rows'][$id]['item']['revision'] === 2, 'the held revision stays addressable to staff beside a newer draft');
    $recordDecision([$id], $axis, 'approved', 'published');
    hcheck(hadithFeedRecord($db, $id)['hadiths'][0] === $records[$id] && hadithManifest($db)['withdrawn'] === []
        && hadithPackageRow($db, $book, $version) !== null, 'new clearance restores the exact published snapshot and its package');
}
hcheck(hadithFeedSearch($db, 'future private replacement', $book, 0, 50)['total'] === 0, 'restoration never republishes the newer draft');

$item = hadithItem($db, 'hadith', $id);
$released = hadithWorkspaceBook($db, $book, 0, true)['rows'][$id];
$selector = implode('|', [$id, 2, $released['item']['content_hash'], ...array_column($released['decisions'], 'event'),
    $released['decisions']['rights']['basis'], 'published']);
$_POST = ['axis' => 'language', 'decision' => 'changes_required', 'book' => $book, 'note' => 'Private dashboard withdrawal', 'workspace_items' => [$selector]];
$dashboardPreview = hadithAdminWorkspacePreview($db, $reviewer);
hcheck((int) $item['revision'] === 3 && $dashboardPreview['rows'][$id]['revision'] === 2 && hadithFeedRecord($db, $id) !== null,
    'the dashboard previews the older released revision without withdrawing it');
m1gRun(['workspace_token' => $dashboardPreview['token'], 'hadith_confirm' => 'yes'], static fn (): string => hadithAdminChange($db, $reviewer, 'hadith_workspace_commit'));
hcheck(hadithFeedRecord($db, $id) === null, 'the dashboard confirms a withdrawal on the released revision only');
$recordDecision([$id], 'language', 'approved', 'published');

echo "Hadith Phase 06 complete 40-record workflow passed\n";

// Old restricted rows could carry the former basis hash. It must never act as an implicit owner release.
$restricted = $byRole['restricted'][0];
$restrictedRow = hadithReviewRow($db, $restricted);
$oldBasis = hadithReviewRightsBasis(hadithReviewAuthored($restrictedRow), hadithSources($db));
$db->prepare('UPDATE hadith_reviews SET rights_basis = ? WHERE id = ?')->execute([$oldBasis, $restricted]);
hadithSave($db, 'source', hsource($external) + ['license' => 'Synthetic revised licence'], 1, hadithActor($owner));
hcheck(hadithReviewRow($db, $restricted)['rights_status'] === 'restricted'
    && hadithReviewRow($db, $byRole['external'][0])['rights_status'] === 'pending', 'a source edit invalidates permissions and preserves owner restrictions');
$edit = ['op' => 'update', 'id' => $restricted, 'expectedReviewRevision' => (int) $restrictedRow['review_revision'],
    'suggestedText' => ['en' => 'Private revised wording']];
hreject(fn () => hadithReviewSave($db, $editor, $edit + ['rightsStatus' => 'pending']), 'released only by the owner');
$blockedMcp = hadithReviewRun($db, ['schemaVersion' => 1, 'items' => [$edit + ['rightsStatus' => 'pending']]], $ctx);
hcheck($blockedMcp['confirmation'] === null && str_contains(implode(' ', $blockedMcp['results'][0]['errors']), 'released only by the owner'),
    'the MCP normalization refuses to remove a restriction');
hreject(fn () => $batchPlan([$restricted], $editor, 'rights', 'pending', 'third_party_verbatim'), 'role');
hreject(fn () => hadithReviewSetRights($db, $reviewer, $restricted, 'pending', $edit['expectedReviewRevision'], 'Unauthorized release'), 'role');
$envelope = ['schemaVersion' => 1, 'items' => [$edit]];
$proposal = hadithReviewRun($db, $envelope, $ctx);
hcheck($proposal['confirmation'] !== null
    && hadithReviewRun($db, $envelope, $ctx + ['ownerConfirmed' => true], $proposal['confirmation'])['saved'], 'MCP may edit wording while preserving restriction');
$changed = hadithReviewRow($db, $restricted);
hcheck($changed['rights_status'] === 'restricted' && $changed['suggested_en'] === 'Private revised wording', 'stored restriction survives normalization');
hadithReviewSave($db, $editor, array_replace($edit, ['expectedReviewRevision' => (int) $changed['review_revision'],
    'suggestedText' => ['en' => 'Private dashboard edit']]));
$latest = hadithLatestBody($db, 'hadith', $ids[0]);
$latest['takhrij']['en'] = 'Synthetic updated research field';
hadithSave($db, 'hadith', $latest, 3, hadithActor($editor));
$staled = hadithReviewRow($db, $restricted);
hcheck($staled['status'] === 'stale' && $staled['rights_status'] === 'restricted'
    && hadithReviewHistory($db, $restricted)[0]['after']['rightsStatus'] === 'restricted', 'staleness records provenance without releasing the restriction');
hreject(fn () => hadithReviewSetRights($db, $owner, $restricted, 'pending', (int) $staled['review_revision'], ' '), 'basis');
hadithReviewSetRights($db, $owner, $restricted, 'pending', (int) $staled['review_revision'], 'Documented individual release');
hcheck(hadithReviewHistory($db, $restricted)[0]['before']['rightsStatus'] === 'restricted'
    && hadithReviewHistory($db, $restricted)[0]['note'] === 'Documented individual release', 'individual owner release is audited');
$batchRestricted = $byRole['restricted'][1];
$decideReviews([$batchRestricted], $editor, 'review', 'in_review');
$restrictedRev = (int) hadithReviewRow($db, $batchRestricted)['review_revision'];
hreject(fn () => hadithReviewTransition($db, $reviewer, $batchRestricted, 'approved', $restrictedRev), 'restricted');
hreject(fn () => $batchPlan([$batchRestricted], $reviewer, 'review', 'approved', ''), 'restricted');
$decideReviews([$batchRestricted], $owner, 'rights', 'pending', 'third_party_verbatim');
hcheck(hadithReviewHistory($db, $batchRestricted)[0]['before']['rightsStatus'] === 'restricted'
    && hadithReviewRow($db, $batchRestricted)['rights_status'] === 'pending', 'confirmed owner batch release is audited');

echo "Hadith restricted rights regression checks passed\n";
