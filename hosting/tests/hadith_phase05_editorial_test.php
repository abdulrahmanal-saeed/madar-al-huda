<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-feed.php';
require_once __DIR__ . '/../admin/hadith-admin.php';

$db = hdb();
hlibrary($db);
hadithReviewMigrate($db);
$editor = huser('editor', 3);
$reviewer = huser();
$id = 'hadeethenc:9001';
$original = hadithPublishedBody($db, 'hadith', $id);
$ref = ['sourceId' => 'test-source', 'citation' => 'Synthetic citation 42'];
$word = ['id' => 'test-word', 'word' => 'مُصطلح', 'meaning' => ['ar' => 'معنى تجريبي', 'en' => 'Fixture meaning'],
    'sourceId' => 'test-source', 'references' => [$ref]];
$names = [
    ['id' => 'fixture-companion', 'name' => ['ar' => 'صحابي تجريبي', 'en' => 'Fixture companion'],
        'role' => 'companion', 'variantId' => 'route-a', 'sourceReferences' => [$ref]],
    ['id' => 'fixture-transmitter', 'name' => ['ar' => 'ناقل تجريبي', 'en' => 'Fixture transmitter'],
        'role' => 'transmitter', 'sourceReferences' => [$ref]],
    ['id' => 'fixture-companion', 'name' => ['ar' => 'صحابي تجريبي', 'en' => 'Fixture companion'],
        'role' => 'companion', 'variantId' => 'route-b', 'sourceReferences' => [$ref]],
];
$warning = ['id' => 'test-warning', 'type' => 'translation_discrepancy',
    'note' => ['ar' => 'تنبيه تجريبي', 'en' => 'Fixture warning'], 'references' => [$ref]];
$input = ['hadithId' => $id, 'expectedRevision' => 1,
    'editorialNarrators' => $names, 'editorialGlossary' => [$word], 'editorialWarnings' => [$warning]];
$payload = ['items' => [$input]];

$review = hadithReviewSave($db, $editor, ['op' => 'create', 'hadithId' => $id, 'fieldPath' => 'words',
    'category' => 'words', 'language' => 'both', 'issueType' => 'terminology', 'severity' => 'medium',
    'suggestedText' => ['ar' => 'مقترح داخلي', 'en' => 'Private draft observation'],
    'reason' => ['ar' => 'سبب تجريبي', 'en' => 'Fixture reason']]);
$reviewId = $review['id'];
$payload['items'][0]['reviewIds'] = [$reviewId];
hreject(fn () => hadithEditorialDraftPlan($db, $payload), 'permitted');
hadithReviewSetRights($db, huser('owner', 1), $reviewId, 'permitted', 1, 'Synthetic rights basis');
hreject(fn () => hadithEditorialDraftPlan($db, $payload), 'approved');
hadithReviewTransition($db, $editor, $reviewId, 'in_review', 2);
hadithReviewTransition($db, $reviewer, $reviewId, 'approved', 3);
$beforeReview = hadithReviewRow($db, $reviewId);

hreject(fn () => hadithEditorialDraftPlan($db, ['items' => [$input, $input]]), 'Duplicate hadith');
$bad = $input;
$bad['editorialGlossary'][0]['meaning']['en'] = '';
hreject(fn () => hadithEditorialDraftPlan($db, ['items' => [$bad]]), 'meaning.en');
$duplicate = $word;
$duplicate['id'] = 'test-other';
$duplicate['word'] = 'مصطلح';
$bad = $input;
$bad['editorialGlossary'][] = $duplicate;
hreject(fn () => hadithEditorialDraftPlan($db, ['items' => [$bad]]), 'duplicate');
$bad = $input;
$bad['editorialNarrators'][] = $names[0];
hreject(fn () => hadithEditorialDraftPlan($db, ['items' => [$bad]]), 'duplicate stable ID');
$bad = $input;
$bad['text'] = ['ar' => 'محمي', 'en' => 'Protected'];
hreject(fn () => hadithEditorialDraftPlan($db, ['items' => [$bad]]), 'exact expected revision');
$plan = hadithEditorialDraftPlan($db, $payload);
hcheck((int) hadithItem($db, 'hadith', $id)['revision'] === 1, 'preview is read-only');
hreject(fn () => hadithEditorialCommit($db, $editor, $payload, str_repeat('0', 64)), 'preview changed');
$saved = hadithEditorialCommit($db, $editor, $payload, hadithHash($plan));
hcheck($saved[0]['revision'] === 2, 'metadata saves as a new revision');
hcheck((int) hadithItem($db, 'hadith', $id)['published_revision'] === 1, 'public revision stays pinned');
hcheck($original === array_diff_key(hadithLatestBody($db, 'hadith', $id), array_flip(HADITH_EDITORIAL_FIELDS)), 'all imported fields and notes are preserved verbatim');
$afterReview = hadithReviewRow($db, $reviewId);
hcheck($afterReview['status'] === 'approved' && $afterReview['review_revision'] === $beforeReview['review_revision'], 'review status and revision stay private and unchanged');
hcheck(hadithMatchesAdvanced(hadithLatestBody($db, 'hadith', $id), ['narrator' => 'Fixture transmitter']), 'admin English filter reads authored narrator');
hcheck(hadithMatchesAdvanced(hadithLatestBody($db, 'hadith', $id), ['narrator' => 'ناقل تجريبي']), 'admin Arabic filter reads authored narrator');

$private = hadithFeedRecord($db, $id)['hadiths'][0];
hcheck(hadithEditorialFields($private) === [], 'feed does not serve drafts');
hcheck(hadithEditorialFields(hadithAssemble($db, 'test-book')['package']['hadiths'][0]) === [], 'package does not serve drafts');
hcheck(hadithFeedSearch($db, 'Fixture transmitter', 'test-book', 0, 10, true)['total'] === 0, 'draft text is not searchable');

$material = hadithReviewSave($db, $editor, ['op' => 'create', 'hadithId' => $id, 'fieldPath' => 'text.en',
    'category' => 'text', 'language' => 'en', 'originalExcerpt' => 'Test text', 'issueType' => 'mistranslation', 'severity' => 'high',
    'suggestedText' => ['en' => 'Private material concern'], 'reason' => ['en' => 'Fixture reason']]);
hadithReviewSave($db, $editor, ['op' => 'create', 'hadithId' => $id, 'fieldPath' => 'text.en',
    'category' => 'text', 'language' => 'en', 'originalExcerpt' => 'Test text', 'issueType' => 'style_improvement', 'severity' => 'high',
    'suggestedText' => ['en' => 'Private style concern'], 'reason' => ['en' => 'Fixture style reason']]);
$issues = hadithEditorialBlockers($db, $id);
hcheck(count($issues) === 1 && $issues[0]['id'] === $material['id'], 'readiness distinguishes material issues from style');
hadithTransition($db, $editor, 'hadith', $id, 'submit', 2);
hadithTransition($db, $reviewer, 'hadith', $id, 'approve', 2);
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $id, 'publish', 2), 'publication readiness');
hcheck(hadithPublishedBody($db, 'hadith', $id) === $original, 'blocking publication does not change the previous snapshot');
$hash = hadithEditorialReadinessHash($issues);
hreject(fn () => hadithEditorialRecordReadiness($db, $editor, $id, 2, $hash, 'Not authorized'));
hreject(fn () => hadithEditorialRecordReadiness($db, $reviewer, $id, 2, str_repeat('0', 64), 'Stale issues'), 'changed');
hadithEditorialRecordReadiness($db, $reviewer, $id, 2, $hash, 'Synthetic scholarly determination');
hcheck(!hadithEditorialReady($db, $id, 3, $issues), 'readiness is pinned to one revision');
hcheck(!hadithEditorialReady($db, $id, 2, array_replace_recursive($issues, [0 => ['review_revision' => 2]])), 'new review revision invalidates readiness');
hadithTransition($db, $reviewer, 'hadith', $id, 'publish', 2);
$public = hadithFeedRecord($db, $id);
$record = $public['hadiths'][0];
hcheck(count($record['editorialNarrators']) === 3 && hadithHash($record['editorialGlossary'][0]) === hadithHash($word) && $record['editorialWarnings'][0] === $warning, 'public feed publishes reviewed fields, stable IDs and variants');
hcheck(!str_contains(hadithJson($public), 'Private draft observation'), 'private review text never leaks');
hcheck(hadithFeedSearch($db, 'ناقل تجريبي', 'test-book', 0, 10, true)['total'] === 1, 'published Arabic narrator is searchable');
hcheck(hadithFeedSearch($db, 'fixture transmitter', 'test-book', 0, 10, true)['total'] === 1, 'published English narrator is searchable');
hcheck(hadithFeedSearch($db, 'Test text', 'test-book', 0, 10, true)['total'] === 0, 'narrator filter does not search unrelated fields');
hcheck(hadithFeedSearch($db, '1', 'test-book', 0, 10, true)['total'] === 0, 'explicit narrator filter does not match entry numbers');
$offline = hadithAssemble($db, 'test-book')['package'];
hcheck(hadithEditorialFields($offline['hadiths'][0]) === hadithEditorialFields($record), 'offline and online publish identical editorial metadata');
hcheck(hadithRevisionBody($db, 'hadith', $id, 1) === $original, 'old revision can still be read');
for ($i = 0; $i < 2; $i++) hadithFeedMigrate($db);
hcheck((int) $db->query('SELECT COUNT(*) FROM hadith_migrations WHERE version = 5')->fetchColumn() === 1, 'derived migration is idempotent');

$seerah = 's-9ca73c08c3bd';
$companions = 's-01a2e7096093';
// Stable identifiers from the public catalogue. Content and evidence remain synthetic.
$cases = [
    ['mh:forty-hadith-qudsi-7', 'seerah_episode', $seerah, 34, 'ep-88742de8ee7e6313', 'season-4a2846d58545027e'],
    ['mh:forty-hadith-qudsi-9', 'seerah_episode', $seerah, 26, 'ep-7d5ca005829e2b3c', 'season-b5720679e5d0feea'],
    ['mh:forty-hadith-qudsi-10', 'seerah_episode', $seerah, 34, 'ep-88742de8ee7e6313', 'season-4a2846d58545027e'],
    ['mh:forty-hadith-qudsi-27', 'seerah_episode', $seerah, 42, 'ep-eeed55cd2ad27066', 'season-e30d3c5ee67e9257'],
    ['mh:forty-hadith-qudsi-29', 'seerah_episode', $seerah, 63, 'ep-17354f9f37da904b', 'season-8de5f01d67f06b8f'],
    ['mh:forty-hadith-qudsi-33', 'seerah_episode', $seerah, 58, 'ep-899270f7977e0b09', 'season-feb9c764ea03de2f'],
    ['mh:forty-hadith-qudsi-18', 'companion_story', $companions, 8, 'ep-6de4186cc635bdf0', 'season-cef89e896674376b'],
    ['mh:forty-hadith-qudsi-17', 'companion_story', $companions, 21, 'ep-2314c67c3be59aa4', 'season-93bcac7be6300da8'],
    ['mh:forty-hadith-qudsi-11', 'companion_story', $companions, 31, 'ep-f32377d3e6a363cf', 'season-8a64fbb2dee6378e'],
    ['hadeethenc:66511', 'seerah_episode', $seerah, 29, 'ep-7ba39623dd5b9f6c', 'season-4a2846d58545027e'],
    ['hadeethenc:66512', 'seerah_episode', $seerah, 26, 'ep-7d5ca005829e2b3c', 'season-b5720679e5d0feea'],
    ['hadeethenc:66523', 'companion_story', $companions, 32, 'ep-9d085008ce69c477', 'season-8a64fbb2dee6378e'],
    ['hadeethenc:4706', 'seerah_episode', $seerah, 64, 'ep-a1759a4017bb1ef0', 'season-8de5f01d67f06b8f'],
    ['hadeethenc:5456', 'seerah_episode', $seerah, 58, 'ep-899270f7977e0b09', 'season-feb9c764ea03de2f'],
];
foreach (HADITH_PILOT_EPISODE_CANDIDATES as $number => [$type, $target, $season, $episodeNumber]) {
    [$section, $episode] = explode('/', $target);
    $cases[] = ['mh:dehlawi-fixture-' . $number, $type, $section, $episodeNumber, $episode, $season];
}
hcheck(count($cases) === 17, 'three Dehlawi, five Nawawi and nine Qudsi candidates');
$sections = [];
foreach ($cases as [, , $section, $number, $episode, $season]) {
    $sections[$section] ??= ['id' => $section, 'kind' => 'links', 'visible' => true, 'seasons' => []];
    $sections[$section]['seasons'][$season] ??= ['id' => $season, 'episodes' => []];
    $sections[$section]['seasons'][$season]['episodes'][$episode] = ['id' => $episode, 'number' => $number];
}
foreach ($sections as &$section) {
    $section['seasons'] = array_values($section['seasons']);
    foreach ($section['seasons'] as &$season) {
        $season['episodes'] = array_values($season['episodes']);
    }
}
unset($section, $season);
$sections = array_values($sections);
$db->exec('CREATE TABLE library(id INTEGER PRIMARY KEY, draft TEXT NOT NULL, published TEXT)');
$payloadFor = static fn (array $s): string => hadithJson(['appearance' => ['sections' => $s]]);
$db->prepare('INSERT INTO library VALUES(1, ?, ?)')->execute([$payloadFor($sections), $payloadFor($sections)]);
hcheck(!hadithRelationshipResolver($db)('seerah_episode', $seerah . '/ep-88742de8ee7e6313')['exists'], 'untyped production-compatible target fails');
$candidates = [];
foreach ($cases as $index => [$stableId, $type, $section, , $episode]) {
    $fixtureEntryNumber = 100 + $index;
    hpublish($db, 'hadith', hhadith($stableId, [
        'entries' => [['bookId' => 'test-book', 'number' => (string) $fixtureEntryNumber, 'order' => $fixtureEntryNumber]],
    ]));
    $targetId = $section . '/' . $episode;
    $candidate = ['id' => hadithRelationshipId($stableId, $type, $targetId, 'thematic'), 'sourceHadithId' => $stableId,
        'targetType' => $type, 'targetId' => $targetId, 'relationType' => 'thematic',
        'description' => ['ar' => 'ربط تجريبي', 'en' => 'Fixture relationship'],
        'evidence' => [['sourceId' => 'test-source', 'reference' => 'Synthetic reference']]];
    hreject(fn () => hadithSave($db, 'relationship', $candidate, 0, 'user:1'), 'was not found');
    $candidates[] = $candidate;
}
$typed = declareHadithLibrarySectionTypes($sections);
hcheck(declareHadithLibrarySectionTypes($typed) === $typed, 'declarations are idempotent');
hcheck(array_map(static fn ($row) => array_diff_key($row, ['contentType' => true]), $typed) === $sections, 'all stable IDs are preserved');
$conflict = $typed;
$conflict[0]['contentType'] = 'companions';
hreject(fn () => declareHadithLibrarySectionTypes($conflict), 'conflicting');
$db->prepare('UPDATE library SET draft = ?')->execute([$payloadFor($typed)]);
foreach ($candidates as $candidate) {
    $draft = hadithSave($db, 'relationship', $candidate, 0, 'user:1');
    hcheck($draft['created'], $candidate['sourceHadithId'] . ' can draft its exact relationship');
    hcheck(hadithRelationshipPublishErrors(hadithRelationshipNormalize($candidate), hadithLookup($db)) !== [], 'draft-only target is refused by publication validation');
}
$d = hadithRelationshipResolver($db)('seerah_episode', $seerah . '/ep-88742de8ee7e6313');
hcheck($d['exists'] && !$d['published'], 'draft declaration does not publish a target');
$db->prepare('UPDATE library SET published = ?')->execute([$payloadFor($typed)]);
$r = hadithRelationshipResolver($db);
foreach ($candidates as $candidate) {
    hcheck(hadithRelationshipPublishErrors(hadithRelationshipNormalize($candidate), hadithLookup($db)) === [], $candidate['sourceHadithId'] . ' passes publication validation against its public target');
}
foreach ($cases as [$stableId, $type, $section, $number, $episode, $season]) {
    $target = $r($type, $section . '/' . $episode);
    hcheck($target['published'] && $target['locator'] === ['season' => $season, 'episode' => (string) $number], $stableId . ' resolves its exact episode and season');
}
hcheck(!$r('companion_story', $seerah . '/ep-88742de8ee7e6313')['exists'], 'wrong declared type is rejected');
hcheck(!$r('seerah_episode', $seerah . '/34')['exists'], 'episode number alone is not an ID');
$hidden = $typed;
$hidden[0]['seasons'][0]['episodes'][0]['visible'] = false;
$db->prepare('UPDATE library SET published = ?')->execute([$payloadFor($hidden)]);
hcheck(!hadithRelationshipResolver($db)('seerah_episode', $seerah . '/ep-88742de8ee7e6313')['published'], 'hidden episode cannot be a public target');
// Admin notes keep both languages in the existing published wire field.
$second = hadithLatestBody($db, 'hadith', 'mh:test-2');
$second['editorNote'] = ['ar' => 'ملاحظة تجريبية مستقلة', 'en' => 'Independent fixture note'];
hadithSave($db, 'hadith', $second, 1, 'user:3');
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'hadith', 'mh:test-2', $step, 2);
hcheck(hadithFeedRecord($db, 'mh:test-2')['hadiths'][0]['editorNote'] === $second['editorNote'], 'both note languages survive the public record');
$byId = array_column(hadithAssemble($db, 'test-book')['package']['hadiths'], null, 'stableId');
hcheck($byId['mh:test-2']['editorNote'] === $second['editorNote'], 'both note languages survive the offline wire format');
echo "Hadith phase 05 editorial and relationship checks passed\n";
