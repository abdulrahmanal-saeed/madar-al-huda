<?php
declare(strict_types=1);
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-feed.php';
require_once __DIR__ . '/../admin/hadith-admin.php';

$db = hdb();
hlibrary($db);
hadithReviewMigrate($db);
$owner = huser('owner', 1);
$editor = huser('editor', 3);
$reviewer = huser();
$book = HADITH_EDITORIAL_PILOT_BOOK;
hpublish($db, 'book', hbook($book, ['expectedCount' => 40]));
$hadithId = 'mh:pilot-test-1';
for ($n = 1; $n <= 40; $n++) {
    $id = 'mh:pilot-test-' . $n;
    $input = hhadith($id, ['text' => ['ar' => 'اختبار کلمة فارسیة ' . $n, 'en' => 'Synthetic record ' . $n],
        'entries' => [['bookId' => $book, 'number' => (string) $n, 'order' => $n]]]);
    hadithSave($db, 'hadith', $input, 0, 'user:3');
}
$workspace = hadithWorkspaceBook($db, $book, 0);
hcheck(count($workspace['rows']) === 40 && $workspace['totals']['published'] === 0 && $workspace['totals']['scholarly'] === 0, 'all 40 candidates are available to staff');
hcheck($workspace['totals']['relationshipBlocks'] === 3 && $workspace['rows']['mh:pilot-test-4']['links'][0]['status'] === 'candidate',
    'three known blocked candidates appear separately from stored relationships');
hcheck(hadithFeedRecord($db, $hadithId) === null && hadithWorkspaceOffline($db, $book) === null, 'the pilot is absent from delivery channels');

$makeReview = static fn (string $id, string $suggestion, ?string $source = null): array => [
    'op' => 'create', 'hadithId' => $id, 'fieldPath' => 'text.en', 'category' => 'text', 'language' => 'en',
    'issueType' => 'mistranslation', 'severity' => 'high', 'originalExcerpt' => 'Synthetic record', 'suggestedText' => ['en' => $suggestion],
    'sourceId' => $source, 'reason' => ['en' => 'Synthetic private rationale'],
];
$review = hadithReviewSave($db, $editor, $makeReview($hadithId, 'Private fixture proposal'))['id'];
$other = hadithReviewSave($db, $editor, $makeReview('mh:pilot-test-2', 'Another private fixture proposal'))['id'];
$thirdParty = hadithReviewSave($db, $editor, $makeReview('mh:pilot-test-3', 'Fixture third-party proposal', 'test-source'))['id'];
hreject(fn () => hadithReviewBatchPlan($db, $owner, [$thirdParty => 1], 'rights', 'permitted', 'third_party_adapted', 'Fixture basis'), 'modification');
hreject(fn () => hadithReviewBatchPlan($db, $reviewer, [$review => 1], 'rights', 'permitted', 'madar_original', 'Fixture basis'), 'role');
hreject(fn () => hadithReviewBatchPlan($db, $owner, [$review => 1], 'rights', 'permitted', 'madar_original', ' '), 'documented');
$preview = static function (array $items, string $operation, string $decision, string $origin, array $user) use ($db): array {
    $note = 'Documented synthetic basis';
    return compact('items', 'operation', 'decision', 'origin', 'note')
        + ['hash' => hadithHash(hadithReviewBatchPlan($db, $user, $items, $operation, $decision, $origin, $note))];
};
$batch = $preview([$review => 1, $other => 1], 'rights', 'permitted', 'madar_original', $owner);
hcheck(hadithReviewRow($db, $review)['rights_status'] === 'pending', 'rights preview makes no changes');
$source = hsource() + ['license' => 'Synthetic updated licence'];
hadithSave($db, 'source', $source, 1, 'user:1');
hreject(fn () => hadithReviewBatchCommit($db, $owner, $batch), 'source permissions changed');
hcheck(hadithReviewRow($db, $other)['rights_status'] === 'pending', 'source conflict commits none');
hadithReviewBatchCommit($db, $owner, $preview([$review => 1, $other => 1], 'rights', 'permitted', 'madar_original', $owner));
hcheck(hadithReviewRow($db, $review)['status'] === 'draft' && hadithReviewRow($db, $other)['rights_status'] === 'permitted', 'rights changes alone do not approve reviews');
hcheck(hadithReviewHistory($db, $review)[0]['after']['origin'] === 'madar_original', 'individual history records origin');
hadithReviewBatchCommit($db, $editor, $preview([$review => 2, $other => 2], 'review', 'in_review', '', $editor));
hadithReviewBatchCommit($db, $reviewer, $preview([$review => 3], 'review', 'approved', '', $reviewer));
hcheck(hadithWorkspaceBook($db, $book, 0)['totals']['scholarly'] === 0, 'a human-approved private suggestion still is not scholarly approval');

$original = hadithLatestBody($db, 'hadith', $hadithId);
$ref = ['sourceId' => 'test-source', 'citation' => 'Synthetic source page'];
$row = static fn (string $id, string $type, string $ar, string $en): array => [
    'id' => $id, 'type' => $type, 'text' => compact('ar', 'en'), 'origin' => 'madar_original', 'references' => [$ref],
];
$enrichment = [
    $row('explanation-a', 'explanation', 'شرح تجريبي', 'Published fixture explanation'),
    $row('benefit-a', 'benefit', 'فائدة تجريبية', 'Synthetic benefit'),
    $row('parallel-a', 'parallel_narration', 'رواية تجريبية', 'Synthetic parallel')
        + ['narrators' => [['ar' => 'راوي موازٍ', 'en' => 'Parallel fixture narrator']]],
    $row('takhrij-a', 'takhrij', 'تخريج تجريبي', 'Synthetic takhrij'),
    $row('chain-a', 'grading', 'حكم تجريبي', 'Synthetic collection judgement')
        + ['scope' => 'collection_chain', 'scholar' => ['ar' => 'باحث تجريبي', 'en' => 'Fixture researcher']],
    $row('grade-a', 'grading', 'حكم مواز تجريبي', 'Synthetic parallel judgement')
        + ['scope' => 'parallel_narration', 'parallelId' => 'parallel-a', 'scholar' => ['ar' => 'باحث تجريبي', 'en' => 'Fixture researcher']],
    $row('clarification-a', 'translation_clarification', 'إيضاح تجريبي', 'Synthetic clarification'),
];
$input = ['hadithId' => $hadithId, 'expectedRevision' => 1, 'reviewIds' => [$review], 'editorialEnrichment' => $enrichment];
$bad = $input;
$bad['editorialEnrichment'][5]['parallelId'] = 'missing';
hreject(fn () => hadithEditorialDraftPlan($db, ['items' => [$bad]]), 'Unresolved parallel narration');
$bad = $input + ['isnad' => 'Changed fixture chain'];
hreject(fn () => hadithEditorialDraftPlan($db, ['items' => [$bad]]));
$payload = ['items' => [$input]];
$plan = hadithEditorialDraftPlan($db, $payload);
hcheck($plan[$hadithId]['before'] === [] && isset($plan[$hadithId]['after']['editorialEnrichment']), 'before and after show only structured changes');
hcheck(hadithEditorialCommit($db, $editor, $payload, hadithHash($plan))[0]['revision'] === 2, 'confirmation commits an independent draft');
hreject(fn () => hadithEditorialCommit($db, $editor, $payload, hadithHash($plan)), 'revision changed');
$draft = hadithLatestBody($db, 'hadith', $hadithId);
hcheck(array_diff_key($draft, ['editorialEnrichment' => true]) === $original, 'protected Arabic, English, sources and related fields stay byte-identical');

$selection = static function (string $id, string $axis) use ($db): array {
    $item = hadithItem($db, 'hadith', $id);
    return [$id => ['revision' => (int) $item['revision']] + hadithPublicationDecisions(
        $db, $item, hadithLatestBody($db, 'hadith', $id), hadithPublicationSourceVersions($db))[$axis]];
};
$decision = static function (string $id, string $axis, array $user) use ($db, $book, $selection): void {
    hadithPublicationRecordDecisions($db, $user, $book, $selection($id, $axis), $axis, 'approved', 'Private fixture approval basis');
};
$withUnclearedUse = $draft;
$withUnclearedUse['editorialEnrichment'][0]['origin'] = 'third_party';
$withUnclearedUse['editorialEnrichment'][0]['usage'] = 'adapted';
$withUnclearedUse['editorialEnrichment'][0]['materialSourceIds'] = ['test-source'];
hcheck(str_contains(implode(' ', hadithPublicationRightsErrors($withUnclearedUse, hadithSources($db))), 'modification'),
    'an owner cannot clear adaptation against a source that forbids modification');
$batchSelection = $selection($hadithId, 'scholarly') + $selection('mh:pilot-test-2', 'scholarly');
$decision('mh:pilot-test-2', 'scholarly', $reviewer);
hreject(fn () => hadithPublicationRecordDecisions($db, $reviewer, $book, $batchSelection, 'scholarly', 'approved', 'Fixture batch'), 'decision changed');
hcheck($selection($hadithId, 'scholarly')[$hadithId]['state'] === 'pending', 'a conflicting later row rolls back the book decision batch');

hadithTransition($db, $editor, 'hadith', $hadithId, 'submit', 2);
hadithTransition($db, $reviewer, 'hadith', $hadithId, 'approve', 2);
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $hadithId, 'publish', 2), 'publication readiness');
$issues = hadithEditorialBlockers($db, $hadithId);
hadithEditorialRecordReadiness($db, $reviewer, $hadithId, 2, hadithEditorialReadinessHash($issues), 'Fixture disposition of open issues');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $hadithId, 'publish', 2), 'scholarly approval');
hreject(fn () => $decision($hadithId, 'scholarly', $editor), 'role');
$decision($hadithId, 'scholarly', $reviewer);
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $hadithId, 'publish', 2), 'language approval');
$decision($hadithId, 'language', $reviewer);
hreject(fn () => $decision($hadithId, 'rights', $reviewer), 'role');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $hadithId, 'publish', 2), 'rights approval');
$decision($hadithId, 'rights', $owner);
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $hadithId, 'publish', 2), 'Editorial completeness');
$check = hadithWorkspaceBook($db, $book, 0)['rows'][$hadithId]['completeness'];
hcheck(array_keys($check['blocking']) === ['benefits', 'glossary', 'warning:translation_discrepancy'], 'missing bilingual benefit, glossary and necessary warning block publication');
hreject(fn () => hadithCompletenessRecordException($db, $editor, $book, $hadithId, 2, $check['basis'], ['benefits'], true, 'Fixture reason'), 'role');
hadithCompletenessRecordException($db, $reviewer, $book, $hadithId, 2, $check['basis'], array_keys($check['blocking']), true, 'Fixture scholarly rationale for each listed omission');
hadithCompletenessRecordException($db, $reviewer, $book, $hadithId, 2, $check['basis'], ['glossary'], false, 'Fixture reconsideration');
hreject(fn () => hadithTransition($db, $reviewer, 'hadith', $hadithId, 'publish', 2), 'glossary');
hadithCompletenessRecordException($db, $reviewer, $book, $hadithId, 2, $check['basis'], ['glossary'], true, 'Fixture glossary exception reviewed again');
hcheck(hadithWorkspaceBook($db, $book, 0)['totals']['eligible'] === 1 && hadithFeedRecord($db, $hadithId) === null, 'eligibility precedes public delivery');
hadithTransition($db, $reviewer, 'hadith', $hadithId, 'publish', 2);
$online = hadithFeedRecord($db, $hadithId)['hadiths'][0];
hcheck($online['text'] === $original['text'], 'public Arabic uses the original Persian code points');
hcheck(hadithFeedSearch($db, 'كلمة فارسية', $book, 0, 10)['total'] === 1, 'online search matches standard Arabic characters');
hcheck(hadithFeedSearch($db, 'published fixture explanation', $book, 0, 10)['total'] === 1, 'published enrichment is indexed');
hcheck(hadithFeedSearch($db, 'private fixture proposal', $book, 0, 10)['total'] === 0, 'private suggestions are outside search');
hadithBuildPackages($db, $reviewer);
$offline = hadithWorkspaceOffline($db, $book);
hcheck($online === $offline['hadiths'][0], 'online and downloadable snapshots have identical public fields');
foreach (['Private fixture approval basis', 'Private fixture proposal', $review] as $private) {
    hcheck(!str_contains(hadithJson([$online, $offline]), $private), 'delivery omits private decisions, review IDs and proposals');
}

$stale = $selection($hadithId, 'rights');
$source['license'] = 'Synthetic licence revised again';
hadithSave($db, 'source', $source, 2, 'user:1');
hcheck(hadithFeedRecord($db, $hadithId) === null && hadithWorkspaceOffline($db, $book) === null, 'a licence revision takes the record and package out of delivery');
hcheck(hadithFeedSearch($db, 'published fixture explanation', $book, 0, 10) === null, 'search no longer returns a book with withdrawn clearance');
hreject(fn () => hadithPublicationRecordDecisions($db, $owner, $book, $stale, 'rights', 'approved', 'Stale evidence'), 'sources changed');
$decision($hadithId, 'rights', $owner);
hcheck(hadithFeedRecord($db, $hadithId) !== null && hadithWorkspaceOffline($db, $book) !== null, 'documented renewed clearance restores existing released snapshot');

$next = $draft;
$next['editorialEnrichment'][0]['text']['en'] = 'Unapproved replacement fixture';
hadithSave($db, 'hadith', $next, 2, 'user:3');
hcheck(hadithWorkspaceBook($db, $book, 0)['rows'][$hadithId]['decisions']['scholarly']['state'] === 'pending', 'a new revision requires its own scholarly approval');
hcheck(hadithFeedRecord($db, $hadithId)['hadiths'][0] === $online && hadithWorkspaceOffline($db, $book)['hadiths'][0] === $online,
    'public delivery stays pinned to the approved published revision');
hcheck(hadithFeedSearch($db, 'unapproved replacement fixture', $book, 0, 10)['total'] === 0, 'later draft enrichment never enters public search');
hreject(fn () => hadithPublicationRecordDecisions($db, $owner, $book, $stale, 'rights', 'approved', 'Old revision'), 'revision changed');

hreject(fn () => hadithPublicationEnroll($db, $reviewer, 'test-book', 1), 'role');
hadithPublicationEnroll($db, $owner, 'test-book', 1);
hcheck(hadithPublicationBookEnrolled($db, 'test-book'), 'the owner can enroll another collection');
hcheck(hadithFeedRecord($db, 'hadeethenc:9001') !== null, 'enrollment preserves the currently published legacy revision');

define('MADAR_ADMIN', true);
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function controls(string $action, ?int $revision = null): void
{
    echo '<input name="csrf" value="synthetic"><input name="action" value="' . e($action) . '">';
    if ($revision !== null) echo '<input name="revision" value="' . e($revision) . '">';
}
$render = static function (string $view = '', string $lang = 'ar') use ($db, $owner, $book): string {
    $_GET = ['tab' => 'workspace', 'book' => $book, 'view' => $view, 'lang' => $lang];
    $active = true;
    $error = null;
    $user = $owner;
    ob_start();
    try {
        require __DIR__ . '/../admin/hadith-admin-view.php';
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
};
set_error_handler(static function (int $level, string $message, string $file, int $line): never { throw new ErrorException($message, 0, $level, $file, $line); });
$readinessHtml = $render();
hcheck(str_contains($readinessHtml, 'hadith_workspace_preview') && str_contains($readinessHtml, 'ep-8bfe17e323d8bd40'), 'dashboard exposes revision selection and candidate locators');
$draftHtml = $render('draft', 'ar');
hcheck(str_contains($draftHtml, 'mh:pilot-test-40') && str_contains($draftHtml, 'اختبار کلمة فارسیة 1'), 'Arabic candidate preview renders all 40 with preserved text');
foreach (['online', 'offline'] as $view) {
    $publicHtml = $render($view, 'en');
    hcheck(str_contains($publicHtml, 'Published fixture explanation') && !str_contains($publicHtml, 'Unapproved replacement fixture')
        && !str_contains($publicHtml, 'mh:pilot-test-40'), 'public channel previews render only their actual published snapshots');
}
restore_error_handler();

echo "Hadith Phase 06 workflow checks passed\n";

require __DIR__ . '/hadith_phase06_collection.php';
