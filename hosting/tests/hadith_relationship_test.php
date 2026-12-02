<?php
declare(strict_types=1);
// Verified relationships between hadiths and other content: validation, target resolution, duplicates, the review lifecycle, packaging,
// the online record, and the MCP tools (draft-only). All data is synthetic.
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/hadith-feed.php';
require_once __DIR__ . '/../admin/hadith-pipeline.php';

$db = hdb();
$key = ['id' => 7, 'label' => 'synthetic', 'key_hash' => str_repeat('a', 64)];
$reviewer = huser('reviewer');
$call = static fn (string $tool, array $args = []): array => hadithAgentCall($db, $key, $tool, $args);

// A published library with one of each target the app can open, plus a draft-only article.
$db->exec('CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)');
$title = static fn (string $ar, string $en): array => ['ar' => $ar, 'en' => $en];
$published = ['adhkar' => ['daily' => ['entries' => [['id' => 'morning-1', 'title' => $title('ذكر الصباح', 'Morning')]]], 'merits' => [['id' => 'merit-1', 'title' => $title('فضل', 'Merit')]],
        'hisn' => ['topics' => [['id' => 'daily', 'title' => $title('حصن', 'Hisn')]]]],
    'library' => ['articles' => [['id' => 'article-1', 'title' => $title('مقال', 'Article')]], 'names' => [['id' => 'name-1', 'title' => $title('الرحمن', 'The Merciful')]],
        'lessons' => [['id' => 'lesson-1', 'title' => $title('درس', 'Lesson'), 'questions' => [['q' => 'x']]], ['id' => 'lesson-2', 'title' => $title('درس بلا اختبار', 'Lesson without quiz'), 'questions' => []]]],
    'appearance' => ['sections' => [
        ['id' => 'seerah', 'kind' => 'links', 'visible' => true, 'contentType' => 'seerah', 'seasons' => [['id' => 's1', 'episodes' => [['id' => 'ep-1', 'title' => $title('حلقة', 'Episode')]]]]],
        ['id' => 'sahaba', 'kind' => 'links', 'visible' => true, 'contentType' => 'companions', 'seasons' => [['id' => 's1', 'episodes' => [['id' => 'st-1', 'title' => $title('قصة', 'Story')]]]]],
        ['id' => 'untyped', 'kind' => 'links', 'visible' => true, 'seasons' => [['id' => 's1', 'episodes' => [['id' => 'ep-9', 'title' => $title('حلقة', 'Episode')]]]]],
        ['id' => 'hidden-seerah', 'kind' => 'links', 'visible' => false, 'contentType' => 'seerah', 'seasons' => [['id' => 's1', 'episodes' => [['id' => 'ep-5', 'title' => $title('مخفية', 'Hidden')]]]]],
        ['id' => 'names', 'kind' => 'builtin', 'visible' => true]]]];
$draft = $published;
$draft['library']['articles'][] = ['id' => 'article-draft', 'title' => $title('مسودة', 'Draft article')];
$db->prepare('INSERT INTO library(id, draft, revision, published) VALUES (1, ?, 1, ?)')->execute([json_encode($draft), json_encode($published)]);

// The hadiths: two published (one in a book), one draft.
hadithSave($db, 'source', hsource(), 0, 'user:1');
hpublish($db, 'topic', ['id' => 'topic-1', 'title' => ['ar' => 'موضوع', 'en' => 'Topic'], 'sortOrder' => 1]);
hpublish($db, 'book', hbook('rel-book', ['expectedCount' => 3]));
foreach (['mh:rel-1', 'mh:rel-2'] as $n => $stable) {
    hpublish($db, 'hadith', hhadith($stable, ['entries' => [['bookId' => 'rel-book', 'chapterId' => null, 'number' => (string) ($n + 1), 'order' => $n + 1, 'edition' => '']]]));
}
hadithSave($db, 'hadith', hhadith('mh:rel-draft', ['entries' => [['bookId' => 'rel-book', 'chapterId' => null, 'number' => '3', 'order' => 3, 'edition' => '']]]), 0, 'user:1');

$rel = static fn (array $extra = []): array => $extra + ['sourceHadithId' => 'mh:rel-1', 'targetType' => 'article', 'targetId' => 'article-1', 'relationType' => 'thematic',
    'description' => ['ar' => 'يوضح المقال معنى النية', 'en' => 'The article explains intention'],
    'evidence' => [['sourceId' => 'test-source', 'reference' => 'مقال ١', 'note' => ['ar' => '', 'en' => '']]]];
$withId = static function (array $record): array {
    $record['id'] = hadithRelationshipId($record['sourceHadithId'], $record['targetType'], $record['targetId'], $record['relationType']);
    return $record;
};

// 1. Structure: ids, targets, relation types.
hcheck(hadithRelationshipValidate($withId($rel())) === [], 'a well-formed relationship is valid');
hcheck($withId($rel())['id'] === $withId($rel())['id'] && str_starts_with($withId($rel())['id'], 'rel-'), 'the id is stable and derived');
hcheck($withId($rel())['id'] !== $withId($rel(['relationType' => 'supporting_evidence']))['id'], 'another relation type is another link');
$bad = static fn (array $change, string $needle) => hcheck(array_filter(hadithRelationshipValidate($withId($change) ), static fn (string $e): bool => str_contains($e, $needle)) !== [], 'rejects: ' . $needle . ' (' . implode(' | ', hadithRelationshipValidate($withId($change))) . ')');
$bad($rel(['targetType' => 'video']), 'targetType');
$bad($rel(['relationType' => 'similar_wording']), 'relationType');
$bad($rel(['relationType' => 'exact_narration']), 'links a narration');
$bad($rel(['relationType' => 'excerpt', 'targetType' => 'lesson', 'targetId' => 'lesson-1']), 'links a narration');
foreach (['adhkar' => 'morning-1', 'hisn' => 'daily', 'merit' => 'merit-1', 'hadith' => 'mh:rel-2'] as $narrated => $narratedId) {
    foreach (['exact_narration', 'excerpt', 'related_narration'] as $narration) {
        hcheck(hadithRelationshipValidate($withId($rel(['targetType' => $narrated, 'targetId' => $narratedId, 'relationType' => $narration]))) === [], $narration . ' is allowed for ' . $narrated);
    }
}
$bad($rel(['targetType' => 'quran_verse', 'targetId' => '2:300']), 'targetId');
$bad($rel(['targetType' => 'quran_verse', 'targetId' => '115:1']), 'targetId');
$bad($rel(['targetType' => 'quran_verse', 'targetId' => '2:255-250']), 'targetId');
$bad($rel(['targetType' => 'hadith', 'targetId' => 'mh:rel-1', 'relationType' => 'related_narration']), 'itself');
$bad($rel(['description' => ['ar' => '', 'en' => '']]), 'description');
$bad($rel(['sourceHadithId' => 'not a hadith']), 'sourceHadithId');
$bad($rel(['evidence' => [['reference' => 'x', 'extra' => 1]]]), 'unknown field');
$wrong = $withId($rel());
$wrong['id'] = 'rel-' . str_repeat('0', 24);
hcheck(array_filter(hadithRelationshipValidate($wrong), static fn (string $e): bool => str_contains($e, 'id: for this link')) !== [], 'a hand-made id that is not the derived one is refused');
hcheck(hadithRelationshipTargetId('quran_verse', '2:255') === '2:255' && hadithRelationshipTargetId('quran_verse', '2:255-257') === '2:255-257', 'verse formats');
hcheck(hadithRelationshipTargetId('quran_verse', '2:5-5') === '2:5', 'a one-verse range is written as one verse');
hcheck(hadithRelationshipTargetId('tafsir', 'ar-tafsir-ibn-kathir:2:255') === 'ar-tafsir-ibn-kathir:2:255' && hadithRelationshipTargetId('tafsir', 'ar-tafsir-ibn-kathir:2:999') === null, 'tafsir ids check the verse');
hcheck(hadithRelationshipTargetId('tafsir', 'ibn-kathir:2:255') === null && hadithRelationshipTargetId('tafsir', 'ar-tafsir-made-up:2:255') === null, 'a well-formed tafsir id that is not in the trusted registry is not verified');
$bad($rel(['targetType' => 'tafsir', 'targetId' => 'ar-tafsir-made-up:2:255', 'relationType' => 'supporting_evidence']), 'targetId');

// 2. Targets are resolved before a draft is saved: a broken link is never stored.
$save = static fn (array $record): array => hadithSave($db, 'relationship', $withId($record), 0, 'user:1');
foreach ([['article', 'article-1'], ['article', 'article-draft'], ['lesson', 'lesson-1'], ['quiz', 'lesson-1'], ['name_of_allah', 'name-1'], ['adhkar', 'morning-1'], ['merit', 'merit-1'],
    ['hisn', 'daily'], ['seerah_episode', 'seerah/ep-1'], ['companion_story', 'sahaba/st-1'], ['quran_verse', '2:255'], ['tafsir', 'ar-tafsir-ibn-kathir:2:255'], ['hadith', 'mh:rel-2']] as [$type, $id]) {
    $relation = $type === 'hadith' ? 'related_narration' : 'thematic';
    $saved = $save($rel(['targetType' => $type, 'targetId' => $id, 'relationType' => $relation]));
    hcheck($saved['created'] && $saved['revision'] === 1, 'saves a draft pointing at ' . $type);
}
hreject(fn () => $save($rel(['targetType' => 'article', 'targetId' => 'no-such-article'])), 'was not found');
hreject(fn () => $save($rel(['targetType' => 'quiz', 'targetId' => 'lesson-2'])), 'was not found'); // a lesson without questions is not a quiz
hreject(fn () => $save($rel(['targetType' => 'seerah_episode', 'targetId' => 'seerah/missing'])), 'was not found');
// The actual section type counts: a seerah episode is not a companion story, and a series nobody classified is neither.
hreject(fn () => $save($rel(['targetType' => 'companion_story', 'targetId' => 'seerah/ep-1'])), 'was not found');
hreject(fn () => $save($rel(['targetType' => 'seerah_episode', 'targetId' => 'sahaba/st-1'])), 'was not found');
hreject(fn () => $save($rel(['targetType' => 'seerah_episode', 'targetId' => 'untyped/ep-9'])), 'was not found');
hreject(fn () => $save($rel(['targetType' => 'fiqh_issue', 'targetId' => 'issue-1'])), 'was not found');
hreject(fn () => $save($rel(['targetType' => 'hadith', 'targetId' => 'mh:missing', 'relationType' => 'excerpt'])), 'was not found');
hreject(fn () => $save($rel(['sourceHadithId' => 'mh:missing'])), 'does not exist');
hreject(fn () => $save($rel(['targetId' => 'lesson-2', 'targetType' => 'lesson', 'evidence' => [['sourceId' => 'ghost-source', 'reference' => '']]])), 'unknown source');

// 3. Duplicates: the same hadith, target and relation type is one record.
hreject(fn () => $save($rel()), 'already exists');
$again = hadithSave($db, 'relationship', $withId($rel()), 1, 'user:1');
hcheck(!$again['changed'] && $again['revision'] === 1, 're-saving identical content saves nothing');
$edited = hadithSave($db, 'relationship', $withId($rel(['description' => ['ar' => 'وصف أدق', 'en' => '']])), 1, 'user:1');
hcheck($edited['changed'] && $edited['revision'] === 2, 'a change is a new immutable revision');
hcheck(hadithRevisionBody($db, 'relationship', $withId($rel())['id'], 1)['description']['ar'] === 'يوضح المقال معنى النية', 'the earlier revision is kept');

// 4. The review lifecycle: a draft is never visible; only a person's approval and publication make it so.
$articleId = $withId($rel())['id'];
$rev = (int) hadithItem($db, 'relationship', $articleId)['revision'];
hreject(fn () => hadithTransition($db, $reviewer, 'relationship', $articleId, 'publish', $rev), 'approved');
hcheck(hadithPublishedRelationships($db) === [], 'a draft relationship is not published');
hadithTransition($db, $reviewer, 'relationship', $articleId, 'submit', $rev);
hcheck(hadithPublishedRelationships($db) === [], 'a relationship under review is not published');
hadithTransition($db, $reviewer, 'relationship', $articleId, 'approve', $rev);
hcheck(hadithPublishedRelationships($db) === [], 'an approved relationship is not published until a person publishes it');
hadithTransition($db, $reviewer, 'relationship', $articleId, 'publish', $rev);
$out = hadithPublishedRelationships($db, ['mh:rel-1']);
hcheck(count($out['mh:rel-1']) === 1 && $out['mh:rel-1'][0]['targetLabel']['en'] === 'Article' && $out['mh:rel-1'][0]['revision'] === 2, 'once published it is shown, with the target\'s title and the published revision');

// 5. Publication gates: target not published, no evidence, source hadith not published.
$draftArticle = $withId($rel(['targetId' => 'article-draft']));
$r = (int) hadithItem($db, 'relationship', $draftArticle['id'])['revision'];
foreach (['submit', 'approve'] as $step) hadithTransition($db, $reviewer, 'relationship', $draftArticle['id'], $step, $r);
hreject(fn () => hadithTransition($db, $reviewer, 'relationship', $draftArticle['id'], 'publish', $r), 'is not published');
$noEvidence = $rel(['targetType' => 'lesson', 'targetId' => 'lesson-1', 'evidence' => []]);
hadithSave($db, 'relationship', $withId($noEvidence), 1, 'user:1');
$r = (int) hadithItem($db, 'relationship', $withId($noEvidence)['id'])['revision'];
foreach (['submit', 'approve'] as $step) hadithTransition($db, $reviewer, 'relationship', $withId($noEvidence)['id'], $step, $r);
hreject(fn () => hadithTransition($db, $reviewer, 'relationship', $withId($noEvidence)['id'], 'publish', $r), 'evidence is required');
$fromDraft = $withId($rel(['sourceHadithId' => 'mh:rel-draft']));
hadithSave($db, 'relationship', $fromDraft, 0, 'user:1');
$r = 1;
foreach (['submit', 'approve'] as $step) hadithTransition($db, $reviewer, 'relationship', $fromDraft['id'], $step, $r);
hreject(fn () => hadithTransition($db, $reviewer, 'relationship', $fromDraft['id'], 'publish', $r), 'is not published');
hcheck(hadithPublishedRelationships($db, ['mh:rel-draft']) === [], 'a link from an unpublished hadith is never shown');

// 6. Package and the online record carry published relationships only, and follow their targets.
$build = hadithBuildPackages($db, $reviewer);
hcheck($build['errors'] === [] && $build['built'][0]['hadiths'] === 2, 'the book builds');
$pkg = json_decode((string) gzdecode((string) hadithPackageRow($db, 'rel-book', $build['built'][0]['version'])['body']), true);
hcheck(count($pkg['relationships']) === 1 && $pkg['relationships'][0]['hadithId'] === 'mh:rel-1' && $pkg['relationships'][0]['targetId'] === 'article-1', 'the package holds the one published relationship');
hcheck($pkg['package']['counts']['relationships'] === 1, 'and says so');
hcheck(!str_contains(json_encode($pkg), 'article-draft') && !str_contains(json_encode($pkg), 'mh:rel-draft'), 'no draft target or draft hadith appears in the package');
$record = hadithFeedRecord($db, 'mh:rel-1');
hcheck(count($record['relationships']) === 1 && $record['relationships'][0]['relationType'] === 'thematic', 'the online record carries it too');
hcheck(hadithFeedRecord($db, 'mh:rel-2')['relationships'] === [], 'a hadith without a published relationship has none');
hcheck(hadithBuildPackages($db, $reviewer)['unchanged'] === ['rel-book'], 'nothing changed, nothing rebuilt');
// A second link, published: the plan says a new version would be built, and the new package differs.
$verse = $withId($rel(['targetType' => 'quran_verse', 'targetId' => '2:255', 'relationType' => 'supporting_evidence']));
$save($verse);
$r = (int) hadithItem($db, 'relationship', $verse['id'])['revision'];
foreach (['submit', 'approve', 'publish'] as $step) hadithTransition($db, $reviewer, 'relationship', $verse['id'], $step, $r);
hcheck(hadithPackagePlan($db)[0]['action'] === 'build', 'a newly published relationship changes the package');
hcheck(count(hadithFeedRecord($db, 'mh:rel-1')['relationships']) === 2, 'the online record shows both');
// When a target stops being published, the relationship disappears from what users receive (the record itself is untouched).
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode(array_merge($published, ['library' => array_merge($published['library'], ['articles' => []])]))]);
$ids = array_column(hadithFeedRecord($db, 'mh:rel-1')['relationships'], 'targetType');
hcheck($ids === ['quran_verse'], 'a link to an article that is no longer published is not shown (' . implode(',', $ids) . ')');
hcheck((int) hadithItem($db, 'relationship', $articleId)['published_revision'] === 2, 'its record stays as it was');
$db->prepare('UPDATE library SET published = ? WHERE id = 1')->execute([json_encode($published)]);
hadithTransition($db, $reviewer, 'hadith', 'mh:rel-1', 'archive', (int) hadithItem($db, 'hadith', 'mh:rel-1')['revision']);
hcheck(hadithPublishedRelationships($db, ['mh:rel-1']) === [], 'withdrawing the hadith withdraws its links');

// 7. MCP tools: list, validate, preview, commit. Drafts only; the owner and the token are needed; nothing is approved or published.
$batch = ['schemaVersion' => 1, 'relationships' => [
    ['sourceHadithId' => 'mh:rel-2', 'targetType' => 'quran_verse', 'targetId' => '1:1-7', 'relationType' => 'supporting_evidence', 'description' => ['ar' => 'استدلال', 'en' => ''],
        'evidence' => [['reference' => 'الفاتحة']]],
    ['sourceHadithId' => 'mh:rel-2', 'targetType' => 'hadith', 'targetId' => 'mh:rel-draft', 'relationType' => 'excerpt', 'description' => ['ar' => 'جزء من حديث', 'en' => '']],
]];
$before = (int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind = 'relationship'")->fetchColumn();
$validated = $call('hadith_validate_relationships', ['payload' => $batch]);
hcheck($validated['valid'] === true && $validated['saved'] === false && $validated['results'][0]['id'] === hadithRelationshipId('mh:rel-2', 'quran_verse', '1:1-7', 'supporting_evidence'), 'validate fills in the derived id and saves nothing');
hcheck($validated['results'][1]['publishBlockers'] !== [] && $validated['results'][0]['publishBlockers'] === [], 'it names what would block publication (no evidence on the second)');
$brokenBatch = ['schemaVersion' => 1, 'relationships' => [$batch['relationships'][0], ['sourceHadithId' => 'mh:rel-2', 'targetType' => 'article', 'targetId' => 'ghost', 'relationType' => 'thematic', 'description' => ['ar' => 'x', 'en' => '']],
    $batch['relationships'][0]]];
$broken = $call('hadith_validate_relationships', ['payload' => $brokenBatch]);
hcheck($broken['valid'] === false && $broken['results'][1]['errors'] !== [] && str_contains(implode(' ', $broken['results'][2]['errors']), 'duplicate'), 'a broken link and a duplicate in the batch are reported');
$preview = $call('hadith_preview_relationships', ['payload' => $batch]);
hcheck($preview['saved'] === false && is_string($preview['confirmation']) && $preview['summary']['created'] === 2, 'preview shows what would be created');
hcheck((int) $db->query("SELECT COUNT(*) FROM hadith_items WHERE kind = 'relationship'")->fetchColumn() === $before, 'a preview saves nothing');
hreject(fn () => $call('hadith_commit_relationships', ['payload' => $batch, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => false]), 'owner confirmation');
hreject(fn () => $call('hadith_commit_relationships', ['payload' => $batch, 'confirmation' => str_repeat('0', 64), 'ownerConfirmed' => true]), 'stale');
$done = $call('hadith_commit_relationships', ['payload' => $batch, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => true]);
hcheck($done['saved'] === true && $done['published'] === false && $done['summary']['created'] === 2, 'commit saves the previewed drafts');
$list = $call('hadith_list_relationships', ['hadithId' => 'mh:rel-2', 'status' => 'draft']);
hcheck($list['total'] === 2 && $list['relationships'][0]['publishedRevision'] === null, 'they are drafts, none published');
hcheck($call('hadith_list_relationships', ['targetType' => 'quran_verse'])['total'] >= 2, 'list filters by target type');
hcheck(hadithPublishedRelationships($db, ['mh:rel-2']) === [], 'a committed relationship is not visible until a person publishes it');
hreject(fn () => $call('hadith_commit_relationships', ['payload' => $batch, 'confirmation' => $preview['confirmation'], 'ownerConfirmed' => true]), 'stale'); // the batch is no longer "created"

// 8. Nothing in all of this touched a hadith revision.
hcheck((int) hadithItem($db, 'hadith', 'mh:rel-2')['revision'] === 1 && (int) hadithItem($db, 'hadith', 'mh:rel-draft')['revision'] === 1, 'no hadith gained a revision');

echo "hadith relationship checks passed\n";
