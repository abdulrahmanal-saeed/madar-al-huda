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

$range = $put('quran_verse_range', '2:183-185', 'published', ['relationType' => 'mentioned_in']);
$second = $put('quran_verse', '2:255', 'published', ['relationType' => 'related_story']);

$ids = static fn (array $result): array => array_column($result['items'], 'id');
hcheck(relatedPublic($db, 'hadith', 'hadeethenc:9001') === ['schemaVersion' => 1, 'enabled' => false, 'contentType' => 'hadith',
    'contentId' => 'hadeethenc:9001', 'items' => [], 'truncated' => false], 'nothing is shown until the owner turns it on');
relatedPublicSetEnabled($db, true, 'owner');
$db->exec("UPDATE hadith_items SET published_revision = NULL WHERE kind = 'hadith' AND id = 'hadeethenc:9001'");
hcheck(relatedPublic($db, 'hadith', 'hadeethenc:9001')['items'] === [], 'an unpublished hadith shows nothing');
hcheck(relatedPublic($db, 'quran_verse', '2:255')['items'] === [], 'and is not shown as a neighbour');
$db->exec("UPDATE hadith_items SET published_revision = revision WHERE kind = 'hadith' AND id = 'hadeethenc:9001'");
$hadith = relatedPublic($db, 'hadith', 'hadeethenc:9001');
hcheck($ids($hadith) === ['2:183-185', '2:255'] || $ids($hadith) === ['2:255', '2:183-185'], 'only published links to published content: ' . json_encode($ids($hadith)));
$byId = array_column($hadith['items'], null, 'id');
hcheck($byId['2:183-185']['type'] === 'quran_verse_range' && $byId['2:255']['type'] === 'quran_verse', 'a range is told apart from a verse');
hcheck($byId['2:183-185']['relationshipIds'] === [$range['id']], 'the mistyped universal row is left out');
$types = $byId['2:255']['relationTypes'];
sort($types);
hcheck($types === ['related_story', 'thematic'] && count($byId['2:255']['relationshipIds']) === 2, 'one entry for one content item: ' . json_encode($types));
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
hcheck(relatedPublic($db, 'hadith', 'hadeethenc:9001')['items'][0]['relationshipIds'] !== []
    && !in_array($verse['id'], array_merge(...array_column(relatedPublic($db, 'hadith', 'hadeethenc:9001')['items'], 'relationshipIds')), true), 'superseded links are not shown');

// Content revisions: only a difference hides a link; a missing number does not.
$published = (int) $db->query("SELECT published_revision FROM hadith_items WHERE kind = 'hadith' AND id = 'hadeethenc:9001'")->fetchColumn();
$revision = static function (string $id, ?int $value) use ($db): void {
    $db->prepare('UPDATE relationship_records SET source_revision = ? WHERE id = ?')->execute([$value, $id]);
    relationshipCacheClear($db);
};
$revision($range['id'], null);
$revision($second['id'], $published + 1);
$shown = array_merge(...array_column(relatedPublic($db, 'hadith', 'hadeethenc:9001')['items'], 'relationshipIds'));
hcheck(in_array($range['id'], $shown, true) && !in_array($second['id'], $shown, true), 'changed revision hides, unrecorded does not');
$revision($second['id'], $published);
$report = relatedPublicReport($db);
hcheck($report['counts']['non_canonical'] === 1 && $report['counts']['unrecorded'] === 1 && $report['counts']['unavailable'] === 1,
    'the owner report tells the reasons apart: ' . json_encode($report['counts']));
$revision($second['id'], $published + 1);
hcheck(relatedPublicReport($db)['counts']['stale'] === 1, 'and counts changed revisions');
relatedPublicSetEnabled($db, false, 'owner');
hcheck(relatedPublic($db, 'hadith', 'hadeethenc:9001')['items'] === [], 'turning it off hides everything');
hcheck((int) $db->query('SELECT COUNT(*) FROM relationship_records')->fetchColumn() === 7, 'and changes no relationship');
relatedPublicSetEnabled($db, true, 'owner');

foreach (['article', 'name_of_allah', 'fiqh_issue', 'ramadan_session', 'academy_lesson', 'seerah_episode', 'future_journey_session', 'tafsir_media_episode'] as $type) {
    hcheck(relatedPublic($db, $type, 'no-such-record')['items'] === [], 'unknown or unpublished content yields nothing: ' . $type);
}
// Library sections and daily duas, from both ends of each link.
$library = ['dailyDuas' => [['id' => 'day-dua-001', 'title' => ['ar' => 'دعاء', 'en' => 'Dua']]],
    'library' => ['articles' => [['id' => 'art-1', 'title' => ['ar' => 'مقال', 'en' => 'Article']]]],
    'appearance' => ['sections' => [
        ['id' => 's-seerah', 'kind' => 'links', 'contentType' => 'seerah', 'seasons' => [['id' => 'season-1', 'title' => ['ar' => 'موسم', 'en' => 'Season'],
            'episodes' => [['id' => 'ep-1', 'number' => 1, 'title' => ['ar' => 'عام الفيل', 'en' => 'The Elephant']]]]]],
        ['id' => 's-companions', 'kind' => 'links', 'contentType' => 'companions', 'seasons' => [['id' => 'season-1', 'title' => ['ar' => 'موسم', 'en' => 'Season'],
            'episodes' => [['id' => 'ep-9', 'number' => 1, 'title' => ['ar' => 'عثمان', 'en' => 'Uthman']]]]]],
    ]]];
$db->exec('CREATE TABLE IF NOT EXISTS library (id INTEGER PRIMARY KEY, draft TEXT, published TEXT)');
$db->exec('DELETE FROM library');
$db->prepare('INSERT INTO library(id, draft, published) VALUES (1, ?, ?)')->execute([catalogJson($library), catalogJson($library)]);
catalogCacheClear($db);
$link = static function (string $a, string $b, string $c, string $d, string $relation, string $direction) use ($db): void {
    $record = ['sourceType' => $a, 'sourceId' => $b, 'targetType' => $c, 'targetId' => $d, 'relationType' => $relation, 'direction' => $direction,
        'description' => ['ar' => 'وصف', 'en' => 'Why']];
    $record = relationshipNormalizeRecord($record);
    $saved = relationshipStore($db, ['id' => relationshipExpectedId($record)] + $record, 'seed', false);
    $db->prepare("UPDATE relationship_records SET publication_status = 'published' WHERE id = ?")->execute([$saved['id']]);
    relationshipCacheClear($db);
};
$pairs = [
    ['quran_verse', '105:1', 'seerah_episode', 's-seerah/ep-1', 'historical_context', 'directed'],
    ['companion_story', 's-companions/ep-9', 'quran_verse', '4:100', 'thematic', 'symmetric'],
    ['article', 'art-1', 'dua', 'day-dua-001', 'related_dua', 'symmetric'],
    ['seerah_season', 's-seerah/season-1', 'article', 'art-1', 'further_reading', 'directed'],
];
foreach ($pairs as [$a, $b, $c, $d, $relation, $direction]) {
    $link($a, $b, $c, $d, $relation, $direction);
    $from = array_column(relatedPublic($db, $a, $b)['items'], 'side', 'id');
    $to = array_column(relatedPublic($db, $c, $d)['items'], 'side', 'id');
    hcheck(($from[$d] ?? null) === 'outgoing' && ($to[$b] ?? null) === 'incoming', "both ends of $a → $c: " . json_encode([$from, $to]));
}
$link('dua', 'day-dua-001', 'article', 'art-1', 'related_article', 'symmetric');
hcheck(count(relatedPublic($db, 'article', 'art-1')['items']) === 2, 'a pair linked both ways is one entry');
$groups = relatedPublicReport($db)['groups'];
hcheck($groups['bothDirections'] === 1 && $groups['manyTypes'] === 1, 'and the owner report names it: ' . json_encode($groups));
echo "Public related feed checks passed\n";
