<?php
declare(strict_types=1);
require __DIR__ . '/journeys_import_test.php';
require_once __DIR__ . '/../admin/review-selection.php';

putenv('MADAR_JOURNEYS_ADMIN=1');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
jiImport($db, jiPackage(['S-01' => 'a', 'S-02' => 'b', 'S-03' => 'c']));
$id = 'synthetic-third';
$owner = ['role' => 'owner', 'id' => 1];
$input = ['kind' => 'journey', 'journey' => $id, 'confirmed' => 'yes', 'stamp' => reviewJourneyStamp($db, $id),
    'picked' => ['S-01'], 'decision' => 'approve', 'note' => 'Test'];
jiRejects(fn () => reviewSelection($db, ['role' => 'editor'], $input), 'المالك');
jiRejects(fn () => reviewSelection($db, $owner, ['confirmed' => ''] + $input), 'المالك');
jiRejects(fn () => reviewSelection($db, $owner, ['picked' => []] + $input), 'حدّد');
jiRejects(fn () => reviewSelection($db, $owner, ['picked' => ['S-01','bad']] + $input), 'جلسة');
jiRejects(fn () => reviewSelection($db, $owner, ['decision' => 'publish'] + $input), 'كل الجلسات');
ji(!jrnLatestDecisions($db, $id, 'session') && !jrnCurrentRelease($db, $id), 'invalid selection or incomplete release rolls back');
reviewSelection($db, $owner, $input);
ji(array_keys(jrnLatestDecisions($db, $id, 'session')) === ['S-01'], 'only the chosen session is approved');
jiRejects(fn () => reviewSelection($db, $owner, $input), 'تغيّرت');
reviewSelection($db, $owner, ['decision' => 'publish', 'stamp' => reviewJourneyStamp($db, $id), 'picked' => ['S-02','S-03']] + $input);
ji(jrnSettings($db, $id)['homeVisible'] && jrnPublicPayload($db, 'journeys', [])['journeys'][0]['id'] === $id, 'approved journey now visible');
ji(jrnLatestDecisions($db, $id, 'session')['S-01']['note'] === 'Test', 'prior approval preserved');
$readOne = static fn () => jrnPublicPayload($db, 'journey-session', ['journey' => $id, 'session' => 'S-01']);
$previous = $readOne();
jiImport($db, jiPackage(['S-01'=>'replacement', 'S-02'=>'second', 'S-03'=>'c'], ['packageId'=>'batch-two']));
reviewSelection($db, $owner, ['stamp'=>reviewJourneyStamp($db, $id)] + $input);
ji($previous !== null && $readOne() === $previous, 'first batch keeps the previous release available');
reviewSelection($db, $owner, ['decision'=>'publish','stamp'=>reviewJourneyStamp($db, $id),'picked'=>['S-02']] + $input);
ji($readOne()['documents'][1]['plainText'] === 'Placeholder replacement', 'final batch replaces the release');

relationshipTables($db);
foreach (['rel1','rel2','blocked'] as $rid) {
    $db->prepare("INSERT INTO relationship_records(id,schema_version,source_type,source_id,target_type,target_id,relation_type,
        created_at,updated_at,created_by,updated_by,blockers) VALUES (?,2,'quran_verse','1:1','quran_verse','1:2','thematic',1,1,'test','test',?)")
        ->execute([$rid, $rid === 'blocked' ? '["blocked"]' : '[]']);
}
$batch = ['kind' => 'relations', 'decision' => 'publish', 'picked' => ['rel1|1','blocked|1']] + $input;
jiRejects(fn () => reviewSelection($db, $owner, $batch), 'مانع');
ji(relationshipRow($db, 'rel1')['revision'] === 1, 'blocked batch rolled back');
reviewSelection($db, $owner, ['picked' => ['rel1|1']] + $batch);
ji(relationshipRow($db, 'rel1')['publicationStatus'] === 'published' && relationshipRow($db, 'rel2')['publicationStatus'] === 'draft', 'only selected relation published');
jiRejects(fn () => reviewSelection($db, $owner, ['picked' => ['rel1|1']] + $batch), 'تغيّرت');
catalogTables($db);
$db->exec("INSERT INTO catalog_metadata(content_type,original_id,canonical_id,body,updated_at,updated_by)
    VALUES ('tafsir_journey_unit','QTJ-093','tafsir_journey_unit:QTJ-093','{}',1,'test'),
    ('ramadan_session','RAM-01','ramadan_session:RAM-01','{}',1,'test')");
$db->exec("INSERT INTO relationship_records(id,schema_version,source_type,source_id,target_type,target_id,relation_type,
    created_at,updated_at,created_by,updated_by,blockers) VALUES
    ('wait',2,'tafsir_journey_unit','QTJ-093','quran_verse','1:2','thematic',1,1,'test','test','[]'),
    ('season',2,'quran_verse','1:2','ramadan_session','RAM-01','thematic',1,1,'test','test','[\"the target is not published\"]')");
$msg = reviewSelection($db, $owner, ['picked' => ['wait|1','rel2|1']] + $batch);
ji(str_contains($msg, 'المصدر QTJ-093 غير منشور') && relationshipRow($db, 'rel2')['publicationStatus'] === 'published', 'pending source does not block its batch');
ji(relationshipRow($db, 'wait')['scientificReviewStatus'] === 'approved' && relationshipRow($db, 'wait')['publicationStatus'] === 'draft', 'no promotion of a draft source');
reviewSelection($db, $owner, ['decision'=>'approve','picked'=>['season|1']] + $batch);
ji(relationshipRow($db,'season')['publicationStatus'] === 'draft', 'approval without publication');
$package = str_replace(['synthetic-third', 'S-0'], ['ramadan-v2', 'RAM-0'], jiPackage(['S-01'=>'a','S-02'=>'b','S-03'=>'c']));
jiImport($db, $package);
ji(!catalogResolveOne($db,'RAM-01','ramadan_session',null,true)['success'], 'draft not promoted');
reviewJourneySelection($db,'ramadan-v2',['RAM-01','RAM-02','RAM-03'],reviewJourneyStamp($db,'ramadan-v2'),'test',true,'test');
ji(catalogResolveOne($db,'RAM-01','ramadan_session',1,true)['success'], 'released edition takes precedence');
ji(!catalogResolveOne($db,'RAM-01','ramadan_session',2,true)['success'], 'revision is still checked');
reviewSelection($db, $owner, ['picked'=>['season|2']] + $batch);
ji(relationshipRow($db,'season')['publicationStatus'] === 'published' && !relationshipRow($db,'season')['blockers'], 'stale endpoint blocker cleared');
ji($db->query("SELECT COUNT(*) FROM relationship_reviews WHERE relationship_id='season'")->fetchColumn() == 1,'no duplicate approval');
jrnWithdraw($db,'ramadan-v2',true,'test');
ji(!catalogResolveOne($db,'RAM-01','ramadan_session',null,true)['success'], 'withdrawal invalidates catalog');
putenv('MADAR_JOURNEYS_ADMIN');
echo "review selection tests passed\n";
