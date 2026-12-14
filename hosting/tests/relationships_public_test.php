<?php
declare(strict_types=1);

require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/relationship-remediation.php';
require_once __DIR__ . '/../admin/academy-feed.php';
require_once __DIR__ . '/../admin/relationships-public.php';

$db = hdb();
hlibrary($db);
catalogCacheClear($db);
relationshipCacheClear($db);

// Rows are written straight to the store so every publication state and both Quran shapes can be set up.
$put = static function (string $targetType, string $targetId, string $status = 'published', array $extra = []) use ($db): array {
    $record = relationshipCheck($db, ['sourceType' => 'hadith', 'sourceId' => 'hadeethenc:9001', 'targetType' => 'quran_verse', 'targetId' => '2:255',
        'relationType' => 'thematic', 'direction' => 'directed', 'description' => ['ar' => 'وصف', 'en' => 'Why']])['record'];
    $record = array_replace($record, ['targetType' => $targetType, 'targetId' => $targetId], $extra);
    $saved = relationshipStore($db, ['id' => relationshipExpectedId($record)] + $record, 'seed', false);
    $db->prepare('UPDATE relationship_records SET publication_status = ? WHERE id = ?')->execute([$status, $saved['id']]);
    relationshipCacheClear($db);
    return $saved;
};
$verse = $put('quran_verse', '2:255');
$draft = $put('quran_verse', '2:256', 'draft');
$archived = $put('quran_verse', '2:257', 'archived');
$mistyped = $put('quran_verse', '2:183-185');
$missing = $put('article', 'no-such-article');

$ids = static fn (array $result): array => array_column($result['items'], 'id');
$db->exec("UPDATE hadith_items SET published_revision = NULL WHERE kind = 'hadith' AND id = 'hadeethenc:9001'");
hcheck(relatedPublic($db, 'hadith', 'hadeethenc:9001')['items'] === [], 'an unpublished hadith shows nothing');
hcheck(relatedPublic($db, 'quran_verse', '2:255')['items'] === [], 'and is not shown as a neighbour');
$db->exec("UPDATE hadith_items SET published_revision = revision WHERE kind = 'hadith' AND id = 'hadeethenc:9001'");
$hadith = relatedPublic($db, 'hadith', 'hadeethenc:9001');
hcheck($ids($hadith) === ['2:183-185', '2:255'] || $ids($hadith) === ['2:255', '2:183-185'], 'only published links to published content: ' . json_encode($ids($hadith)));
$byId = array_column($hadith['items'], null, 'id');
hcheck($byId['2:183-185']['type'] === 'quran_verse_range' && $byId['2:255']['type'] === 'quran_verse', 'a range is told apart from a verse');
hcheck($db->query("SELECT target_type FROM relationship_records WHERE id = " . $db->quote($mistyped['id']))->fetchColumn() === 'quran_verse', 'the stored row is untouched');
hcheck(!str_contains(json_encode($hadith), 'actor') && !isset($byId['2:255']['evidence']) && !isset($byId['2:255']['createdBy']), 'no internal fields');

$inRange = relatedPublic($db, 'quran_verse', '2:184');
hcheck($ids($inRange) === ['hadeethenc:9001'] && $inRange['items'][0]['via']['id'] === '2:183-185' && $inRange['items'][0]['side'] === 'incoming', 'a verse is reached through its range');
hcheck(relatedPublic($db, 'quran_verse', '2:186')['items'] === [], 'outside the range');
hcheck(relatedPublic($db, 'quran_verse', '2:256')['items'] === [], 'a draft link stays hidden');
hcheck($ids(relatedPublic($db, 'quran_verse_range', '2:183-185')) === ['hadeethenc:9001'], 'the range itself');

// A superseded published link is no longer current.
$db->prepare("INSERT INTO relationship_supersessions(old_id, operation_id, kind, reason, state, previous_revision, resulting_revision, replaced_by, replaced_at) VALUES (?, 'op', 'replace', 'test', 'active', 1, 2, 'seed', ?)")->execute([$verse['id'], time()]);
relationshipCacheClear($db);
hcheck($ids(relatedPublic($db, 'hadith', 'hadeethenc:9001')) === ['2:183-185'], 'superseded links are not shown');

foreach (['article', 'name_of_allah', 'fiqh_issue', 'ramadan_session', 'academy_lesson', 'seerah_episode', 'future_journey_session', 'tafsir_media_episode'] as $type) {
    hcheck(relatedPublic($db, $type, 'no-such-record')['items'] === [], 'unknown or unpublished content yields nothing: ' . $type);
}
echo "Public related feed checks passed\n";
