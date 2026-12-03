<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-review-migration.php';

$db = hdb();
hadithReviewMigrate($db);
$owner = huser('owner', 1);
$editor = huser('editor', 3);
$key = ['id' => 7];
$book = 'forty-hadith-shah-waliullah';
$internal = 'madar-hadith-glossary';
hadithSave($db, 'source', hsource(), 0, 'user:1');
hadithSave($db, 'source', hsource($internal, 'allowed', 'allowed'), 0, 'user:1');
hadithSave($db, 'source', hsource('blocked-source', 'unknown'), 0, 'user:1');
hadithSave($db, 'book', hbook($book, ['expectedCount' => 40]), 0, 'user:3');
$refs = [['sourceId' => $internal, 'title' => 'Synthetic material', 'locator' => '1']];
$paths = ['title.ar', 'title.en', 'text.ar', 'text.en', 'narrator.ar', 'narrator.en', 'explanation.ar', 'explanation.en',
    'takhrij.ar', 'takhrij.en', 'benefits', 'words', 'gradings', 'references'];
$ids = $inspections = [];
foreach (range(1, 40) as $n) {
    $ids[] = $id = 'mh:direct-fixture-' . $n;
    $pair = ['ar' => 'نص اختباري ' . $n, 'en' => 'Synthetic wording ' . $n];
    hadithSave($db, 'hadith', hhadith($id, ['text' => $pair, 'topics' => [],
        'entries' => [['bookId' => $book, 'number' => (string) $n, 'order' => $n]]]), 0, 'user:3');
    foreach ($paths as $path) $inspections[] = ['op' => 'inspect', 'hadithId' => $id, 'fieldPath' => $path];
    $propose = static function (string $category, string $path, string $suffix, string $issue = 'style_improvement', ?string $source = null, ?string $term = null) use ($db, $editor, $id, $refs, $internal): void {
        $target = hadithReviewResolve(hadithLatestBody($db, 'hadith', $id), $path, null);
        $result = hadithReviewSave($db, $editor, [
            'op' => 'create', 'hadithId' => $id, 'fieldPath' => $path, 'category' => $category,
            'language' => str_ends_with($path, '.en') ? 'en' : 'both',
            'originalExcerpt' => is_string($target['value']) ? $target['value'] : '',
            'issueType' => $issue, 'severity' => $issue === 'source_verification' ? 'high' : 'low',
            'suggestedText' => ['ar' => ($term === null ? '' : $term . ': ') . 'اقتراح اصطناعي ' . $suffix, 'en' => 'Synthetic proposal ' . $suffix],
            'reason' => ['ar' => 'سبب اصطناعي', 'en' => 'Synthetic rationale'],
            'sourceId' => $source ?? $internal, 'references' => $refs,
        ]);
        hcheck($result['status'] === 'created', 'fixture review saved: ' . $suffix);
    };
    $propose('explanation', 'explanation.en', 'explanation ' . $n);
    $propose('benefits', 'benefits', 'first benefit ' . $n);
    $propose('benefits', 'benefits', 'second benefit ' . $n);
    $propose('words', 'words', 'first term ' . $n, 'terminology', null, 'الأول');
    $propose('words', 'words', 'second term ' . $n, 'terminology', null, 'الثاني');
    if ($n <= 9) $propose('words', 'words', 'third term ' . $n, 'terminology', null, 'الثالث');
    $propose('narrator', 'narrator.en', 'narrator research ' . $n, 'source_verification');
    $propose('gradings', 'gradings', 'grading research ' . $n, 'source_verification');
    $propose('text', 'text.en', 'protected correction ' . $n, 'style_improvement');
    if ($n <= 2) $propose('benefits', 'benefits', 'restricted ' . $n, 'style_improvement', 'blocked-source');
    if ($n === 3) $propose('words', 'words', 'conflicting term ' . $n, 'terminology', null, 'الأول');
    if ($n <= 2) $propose('references', 'references', 'research reference ' . $n, 'source_verification');
}
$ctx = ['actor' => 'mcp-key:7', 'channel' => 'mcp', 'secret' => 'synthetic confirmation'];
foreach (array_chunk($inspections, 100) as $chunk) {
    $payload = ['schemaVersion' => 1, 'items' => $chunk];
    $staged = hadithReviewRun($db, $payload, $ctx);
    hadithReviewRun($db, $payload, $ctx + ['ownerConfirmed' => true], $staged['confirmation']);
}
$preview = hadithMigrationRun($db);
hcheck($preview['before']['reviews'] === 334 && $preview['before']['inspections'] === 560, 'Dehlawi-scale archive counts');
hcheck($preview['collections'][$book] === ['observations' => 334, 'convert' => 291, 'archive' => 40, 'duplicate' => 0, 'research' => 0, 'restricted' => 2, 'conflict' => 1],
    'all proposals receive a conversion decision: ' . hadithJson($preview['collections']));
hcheck(count($preview['drafts']) === 40 && hadithItem($db, 'hadith', $ids[0])['revision'] === 1, 'preview changes nothing');
$migration = hadithMigrationRun($db, $preview['confirmation']);
foreach (['reviews', 'inspections', 'publishedSnapshots', 'packages'] as $count) {
    hcheck($migration['before'][$count] === $migration['after'][$count], 'migration preserves ' . $count);
}
hcheck(hadithMigrationRun($db)['drafts'] === [], 'running conversion again adds no duplicates');
hreject(fn () => hadithMigrationRun($db, $preview['confirmation']), 'preview changed');
$record = hadithLatestBody($db, 'hadith', $ids[0]);
hcheck($record['text']['en'] === 'Synthetic wording 1' && count($record['editorialEnrichment']) === 3
    && count($record['editorialWarnings']) === 3 && $record['gradings'] === hadithRevisionBody($db, 'hadith', $ids[0], 1)['gradings'],
    'conversion preserves imported wording and grades and labels uncertain research');

// Verify the schema exposed to real MCP clients, not just direct PHP dispatch.
$advertised = array_column(hadithAgentTools(), null, 'name');
foreach (['hadith_preview_import', 'hadith_commit_import'] as $name) {
    hcheck(in_array('patch', $advertised[$name]['inputSchema']['properties']['payload']['properties']['items']['items']['properties']['operation']['enum'], true),
        'MCP discovery advertises patch for ' . $name);
}
hcheck(isset($advertised['hadith_commit_import']['inputSchema']['properties']['confirmDraft']), 'MCP discovery advertises draft confirmation');

// Reproduce the actual archived Dehlawi layout: one-language explanation rows,
// one packed benefits review, and a glossary review with matched headwords.
$legacy = hdb();
hadithReviewMigrate($legacy);
hadithSave($legacy, 'source', hsource(), 0, 'user:1');
hadithSave($legacy, 'source', hsource($internal, 'allowed', 'allowed'), 0, 'user:1');
hadithSave($legacy, 'book', hbook($book), 0, 'user:3');
$legacyId = 'mh:forty-hadith-shah-waliullah-1';
hadithSave($legacy, 'hadith', hhadith($legacyId, ['topics' => [], 'explanation' => ['ar' => '', 'en' => ''], 'benefits' => [], 'words' => [],
    'entries' => [['bookId' => $book, 'number' => '1', 'order' => 1]]]), 0, 'user:3');
$legacyRows = [
    ['explanation', 'explanation.ar', 'ar', 'phase-5-dehlawi', 'شرح اصطناعي', ''],
    ['explanation', 'explanation.en', 'en', 'phase-5-dehlawi', '', 'Synthetic explanation'],
    ['benefits', 'benefits', 'both', 'phase-5-dehlawi', 'أولى؛ ثانية', 'First; Second'],
    ['words', 'words', 'both', 'phase-4-dehlawi', "الأول: معنى أول\nالثاني: معنى ثان", "الأول: First meaning\nالثاني: Second meaning"],
];
foreach ($legacyRows as [$category, $field, $language, $group, $ar, $en]) {
    $result = hadithReviewSave($legacy, $editor, [
        'op' => 'create', 'hadithId' => $legacyId, 'fieldPath' => $field, 'category' => $category,
        'language' => $language, 'originalExcerpt' => '', 'issueType' => 'style_improvement', 'severity' => 'medium',
        'suggestedText' => ['ar' => $ar, 'en' => $en], 'reason' => ['ar' => 'سبب اصطناعي', 'en' => 'Synthetic rationale'],
        'sourceId' => $internal, 'references' => [], 'groupId' => $group,
    ]);
    hcheck($result['status'] === 'created', 'legacy review fixture saved');
}
$legacyPreview = hadithMigrationRun($legacy);
$legacyDraft = $legacyPreview['drafts'][$legacyId];
hcheck(count($legacyDraft['reviewIds']) === 4
    && count($legacyDraft['record']['editorialEnrichment']) === 3
    && count($legacyDraft['record']['editorialGlossary']) === 2, 'legacy layout converts all five bilingual entries and preserves four review IDs');
hcheck(hadithItem($legacy, 'hadith', $legacyId)['revision'] === 1, 'legacy preview is read only');
hadithMigrationRun($legacy, $legacyPreview['confirmation']);
hcheck(hadithMigrationRun($legacy)['drafts'] === [], 'legacy conversion is idempotent');
hcheck(hadithMigrationCounts($legacy)['reviews'] === 4 && hadithFeedRecord($legacy, $legacyId) === null, 'legacy history stays private and no hadith is published');

$patch = ['schemaVersion' => 1, 'items' => [
    ['kind' => 'hadith', 'operation' => 'patch', 'expectedRevision' => 2, 'record' => ['stableId' => $ids[0],
        'title' => ['en' => 'Direct MCP searchable title'], 'editorialEnrichment' => [...$record['editorialEnrichment'], [
            'id' => 'independent-clarification', 'type' => 'translation_clarification',
            'origin' => 'madar_original', 'text' => ['ar' => 'توضيح مستقل', 'en' => 'Independent clarification'],
            'references' => [['sourceId' => $internal, 'citation' => 'Synthetic citation']]]]]],
    ['kind' => 'book', 'operation' => 'patch', 'expectedRevision' => 1, 'record' => ['id' => $book,
        'author' => ['en' => 'Edited author'], 'description' => ['en' => 'Edited description']]],
]];
$staged = hadithAgentCall($db, $key, 'hadith_preview_import', ['payload' => $patch]);
hcheck($staged['errors'] === 0 && hadithLatestBody($db, 'hadith', $ids[0]) === $record, 'MCP preview is private and read only');
$committed = hadithAgentCall($db, $key, 'hadith_commit_import', ['payload' => $patch, 'confirmation' => $staged['confirmation'], 'confirmDraft' => true]);
hcheck($committed['saved'] && !$committed['published']
    && hadithLatestBody($db, 'book', $book)['author']['ar'] === 'مؤلف', 'MCP commits real draft fields and preserves the other language');
hcheck(hadithFeedRecord($db, $ids[0]) === null && hadithManifest($db)['packages'] === [], 'MCP drafts cannot reach public deliveries');
hreject(fn () => hadithAgentCall($db, $key, 'hadith_publish', []), 'Unknown');
$relabel = ['schemaVersion' => 1, 'items' => [['kind' => 'hadith', 'operation' => 'patch', 'expectedRevision' => 3,
    'record' => ['stableId' => $ids[0], 'sources' => ['text' => $internal]]]]];
hcheck(str_contains(hadithAgentCall($db, $key, 'hadith_preview_import', ['payload' => $relabel])['results'][0]['errors'][0], 'provenance'), 'imported provenance cannot be relabelled');
hcheck(hadithAgentCall($db, $key, 'hadith_preview_import', ['payload' => $patch])['results'][0]['status'] === 'conflict', 'stale patch is rejected');

$relation = static function (string $from, string $type, string $to, string $relationType = 'thematic') use ($internal): array {
    return ['id' => hadithRelationshipId($from, $type, $to, $relationType), 'sourceHadithId' => $from, 'targetType' => $type,
        'targetId' => $to, 'relationType' => $relationType, 'description' => ['ar' => 'رابط تجريبي', 'en' => 'Synthetic link'],
        'evidence' => [['sourceId' => $internal, 'reference' => 'Test evidence']]];
};
$good = $relation($ids[0], 'hadith', $ids[1], 'related_narration');
$hiddenBook = hbook('hidden-book', ['visibility' => 'hidden']);
hpublish($db, 'book', $hiddenBook);
hpublish($db, 'hadith', hhadith('mh:hidden-target', ['topics' => [], 'entries' => [['bookId' => 'hidden-book', 'number' => '1', 'order' => 1]]]));
$unavailable = $relation($ids[0], 'hadith', 'mh:hidden-target', 'related_narration');
foreach ([$good, $unavailable] as $link) hadithSave($db, 'relationship', $link, 0, 'mcp-key:7');
$broken = $relation($ids[0], 'hadith', 'mh:missing-target', 'related_narration');
hreject(fn () => hadithSave($db, 'relationship', $broken, 0, 'mcp-key:7'), 'broken link');
$selection = hadithReleaseSelection($db, ['release_scope' => 'books', 'items' => ['book|' . $book . '|2'], 'include_relationships' => 'yes'], 'publish');
$plan = hadithReleaseRun($db, $owner, $selection, 'publish');
hcheck(count($plan['changed']) === 42 && isset($plan['blocked']['relationship:' . $unavailable['id']])
    && $plan['warnings']['hadith:' . $ids[0]][0]['material'], 'book preview includes all hadiths, material warnings and only eligible links');
$delivered = hadithReleaseRun($db, $owner, $selection, 'publish', $plan['confirmation']);
hcheck(count($delivered['packages']['built']) === 1, 'automatically built the published collection');
$online = hadithFeedRecord($db, $ids[0]);
$package = hadithAssemble($db, $book)['package'];
$offline = array_column($package['hadiths'], null, 'stableId')[$ids[0]];
hcheck(str_contains(hadithJson($online), 'Independent clarification') && $online['hadiths'][0]['editorialEnrichment'] === $offline['editorialEnrichment']
    && count($package['relationships']) === 1, 'online and offline carry the same released revision and relationship');
hcheck(hadithFeedSearch($db, 'Direct MCP searchable title', $book, 0, 10)['total'] === 1, 'search index reflects publication');
hcheck(hadithPublicationDecisions($db, hadithItem($db, 'hadith', $ids[0]), $record, hadithPublicationSourceVersions($db))['scholarly']['state'] === 'pending',
    'publication is not scholarly approval');

$after = hadithLatestBody($db, 'hadith', $ids[0]);
$after['title']['en'] = 'Private replacement';
hadithSave($db, 'hadith', $after, 3, 'user:3');
hcheck(!str_contains(hadithJson(hadithFeedRecord($db, $ids[0])), 'Private replacement'), 'a new draft stays private');
$selection = hadithReleaseSelection($db, ['items' => ['hadith|' . $ids[0] . '|4', 'hadith|' . $ids[1] . '|2']], 'withdraw');
$plan = hadithReleaseRun($db, $owner, $selection, 'withdraw');
hadithReleaseRun($db, $owner, $selection, 'withdraw', $plan['confirmation']);
hcheck(hadithFeedRecord($db, $ids[0]) === null && !isset(hadithPublishedRelationships($db)[$ids[0]]) && count(hadithAssemble($db, $book)['package']['hadiths']) === 38,
    'bulk withdrawal refreshes online, links and offline packages');
hadithRollback($db, $owner, 'hadith', $ids[0], 3, 4, 'Restore fixture', true);
hcheck(hadithFeedRecord($db, $ids[0])['hadiths'][0]['title']['en'] === 'Direct MCP searchable title', 'rollback restores exact previously public content');
echo 'Synthetic migration ' . hadithJson(['collection' => $migration['collections'][$book], 'before' => $migration['before'], 'after' => $migration['after']]) . PHP_EOL;

$large = 'large-fixture';
hadithSave($db, 'book', hbook($large, ['expectedCount' => 2100]), 0, 'user:3');
hadithTransition($db, $owner, 'book', $large, 'publish_direct', 1);
hadithTx($db, static function () use ($db, $large): void {
    for ($i = 1; $i <= 2100; $i++) {
        hadithSave($db, 'hadith', hhadith('mh:large-' . $i, [
            'title' => ['ar' => 'عنوان واسع', 'en' => 'Large dataset marker'], 'topics' => [],
            'entries' => [['bookId' => $large, 'number' => (string) $i, 'order' => $i]]]), 0, 'user:3');
    }
});
$filtered = hadithReleaseSelection($db, ['release_scope' => 'filtered', 'release_filter' => ['book' => $large, 'status' => 'draft', 'text' => 'Large dataset marker']], 'publish');
hcheck(count($filtered) === 2100 && count(hadithList($db, 'hadith', ['bookId' => $large])['rows']) === 50, 'all filtered results across pagination');
$plan = hadithReleaseRun($db, $owner, $filtered, 'publish');
$changed = hadithLatestBody($db, 'hadith', 'mh:large-2100');
$changed['title']['en'] = 'Edited after preview';
hadithSave($db, 'hadith', $changed, 1, 'user:3');
hreject(fn () => hadithReleaseRun($db, $owner, $filtered, 'publish', $plan['confirmation']), 'تغيّرت');
hcheck(hadithPublishedBody($db, 'hadith', 'mh:large-1') === null, 'stale confirmation rolls back the whole selection');
$books = hadithReleaseSelection($db, ['release_scope' => 'books', 'items' => ['book|' . $large . '|1', 'book|' . $book . '|2']], 'publish');
$plan = hadithReleaseRun($db, $owner, $books, 'publish');
$report = hadithReleaseRun($db, $owner, $books, 'publish', $plan['confirmation']);
hcheck(count($report['changed']) === 2100 && hadithFeedBook($db, $large)['book']['hadithCount'] === 2100, 'multi-book confirmation publishes the whole large book and excludes withdrawn hadiths');
echo "Hadith direct publication checks passed\n";
