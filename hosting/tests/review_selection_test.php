<?php
declare(strict_types=1);
require __DIR__ . '/journeys_import_test.php';
require_once __DIR__ . '/../admin/review-selection.php';
require_once __DIR__ . '/../admin/review-queue-m4.php';

function rsPublish(PDO $db, array $owner, array $post): string
{
    $preview = reviewQueuePreview($db, $owner, $post);
    ji($preview['confirmation'] !== null, 'the queue preview issued a confirmation: ' . implode(' ', $preview['simulation']['errors']));
    return reviewSelection($db, $owner, ['m4_token' => $preview['confirmation']['token']] + $post);
}

require_once __DIR__ . '/m1_publish_support.php';
/** M4-09: publishing relations from the queue shows its preview first, like everything else. */
function rsRelations(PDO $db, array $owner, array $post): string
{
    $before = $db->query("SELECT id, revision, publication_status FROM relationship_records ORDER BY id")->fetchAll();
    $done = m1gRun($post, static function (array $fields) use ($db, $owner, $before): string {
        $live = $db->query("SELECT id, revision, publication_status FROM relationship_records ORDER BY id")->fetchAll();
        ji($live === $before, 'nothing moved before the confirmation');
        return reviewSelection($db, $owner, $fields);
    });
    return $done;
}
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
jiRejects(fn () => reviewSelection($db, $owner, ['decision' => 'publish'] + $input), 'المعاينة مفقودة');
$incomplete = reviewQueuePreview($db, $owner, ['decision' => 'publish'] + $input);
ji($incomplete['confirmation'] === null && str_contains(implode(' ', $incomplete['simulation']['errors']), 'كل الجلسات'), 'an incomplete release gets no confirmation and says why');
ji(!jrnLatestDecisions($db, $id, 'session') && !jrnCurrentRelease($db, $id), 'invalid selection or incomplete release rolls back');
reviewSelection($db, $owner, $input);
ji(array_keys(jrnLatestDecisions($db, $id, 'session')) === ['S-01'], 'only the chosen session is approved');
jiRejects(fn () => reviewSelection($db, $owner, $input), 'تغيّرت');
// M4-R04 item 4: the queue's journey publication is bound to what the owner saw.
$pubPost = ['decision' => 'publish', 'stamp' => reviewJourneyStamp($db, $id), 'picked' => ['S-02','S-03']] + $input;
$rq = reviewQueuePreview($db, $owner, $pubPost);
ji($rq['confirmation'] !== null && isset($rq['simulation']['diff']['journeys'][$id]), 'queue preview lists the journey that would start to appear');
$snapshot = static fn () => [jrnLatestDecisions($db, $id, 'session'), jrnCurrentRelease($db, $id), jrnSettings($db, $id)];
$worldBefore = $snapshot();
ji(!jrnCurrentRelease($db, $id), 'the preview published nothing');
jiRejects(fn () => reviewSelection($db, $owner, ['m4_token' => str_repeat('d', 48)] + $pubPost), 'غير معروفة');
jiRejects(fn () => reviewSelection($db, ['id' => 9] + $owner, ['m4_token' => $rq['confirmation']['token']] + $pubPost), 'مستخدمًا آخر');
jiRejects(fn () => reviewSelection($db, $owner, ['m4_token' => $rq['confirmation']['token'], 'picked' => ['S-02']] + $pubPost), 'المعاينة');
ji($worldBefore === $snapshot(), 'refused confirmations left no partial effect');
ji(jrnControlCancel($db, $owner, $rq['confirmation']['token']) === true, 'the queue preview can be cancelled');
jiRejects(fn () => reviewSelection($db, $owner, ['m4_token' => $rq['confirmation']['token']] + $pubPost), 'أُلغيت');
$rq = reviewQueuePreview($db, $owner, $pubPost);
jiRejects(fn () => reviewSelection($db, $owner, ['m4_token' => $rq['confirmation']['token']] + ['note' => 'a different note'] + $pubPost), 'المعاينة');
$expire = $db->prepare('UPDATE m4_preview_confirmations SET expires_at = 1 WHERE token_hash = ?');
$expire->execute([hash('sha256', $rq['confirmation']['token'])]);
jiRejects(fn () => reviewSelection($db, $owner, ['m4_token' => $rq['confirmation']['token']] + $pubPost), 'انتهت صلاحية');
$rq = reviewQueuePreview($db, $owner, $pubPost);
$db->prepare("INSERT INTO journey_events(journey_id, action, detail, actor, at) VALUES (?, 'settings', '{}', 'other-window', ?)")->execute([$id, time()]);
jiRejects(fn () => reviewSelection($db, $owner, ['m4_token' => $rq['confirmation']['token']] + $pubPost), 'المعاينة');
ji(!jrnCurrentRelease($db, $id), 'a stale, foreign, expired or cancelled confirmation never published the journey');
rsPublish($db, $owner, ['decision' => 'publish', 'stamp' => reviewJourneyStamp($db, $id), 'picked' => ['S-02','S-03']] + $input);
ji(jrnSettings($db, $id)['homeVisible'] && jrnPublicPayload($db, 'journeys', [])['journeys'][0]['id'] === $id, 'approved journey now visible');
ji(jrnLatestDecisions($db, $id, 'session')['S-01']['note'] === 'Test', 'prior approval preserved');
$readOne = static fn () => jrnPublicPayload($db, 'journey-session', ['journey' => $id, 'session' => 'S-01']);
$previous = $readOne();
jiImport($db, jiPackage(['S-01'=>'replacement', 'S-02'=>'second', 'S-03'=>'c'], ['packageId'=>'batch-two']));
reviewSelection($db, $owner, ['stamp'=>reviewJourneyStamp($db, $id)] + $input);
ji($previous !== null && $readOne() === $previous, 'first batch keeps the previous release available');
rsPublish($db, $owner, ['decision'=>'publish','stamp'=>reviewJourneyStamp($db, $id),'picked'=>['S-02']] + $input);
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
rsRelations($db, $owner, ['picked' => ['rel1|1']] + $batch);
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
$msg = rsRelations($db, $owner, ['picked' => ['wait|1','rel2|1']] + $batch);
ji(str_contains($msg, 'المصدر QTJ-093 غير منشور') && relationshipRow($db, 'rel2')['publicationStatus'] === 'published', 'pending source does not block its batch');
ji(relationshipRow($db, 'wait')['scientificReviewStatus'] === 'approved' && relationshipRow($db, 'wait')['publicationStatus'] === 'draft', 'no promotion of a draft source');
reviewSelection($db, $owner, ['decision'=>'approve','picked'=>['season|1']] + $batch);
ji(relationshipRow($db,'season')['publicationStatus'] === 'draft', 'approval without publication');
$package = str_replace(['synthetic-third', 'S-0'], ['ramadan-v2', 'RAM-0'], jiPackage(['S-01'=>'a','S-02'=>'b','S-03'=>'c']));
jiImport($db, $package);
ji(!catalogResolveOne($db,'RAM-01','ramadan_session',null,true)['success'], 'draft not promoted');
rsPublish($db, $owner, ['kind'=>'journey','journey'=>'ramadan-v2','confirmed'=>'yes','decision'=>'publish','note'=>'test','picked'=>['RAM-01','RAM-02','RAM-03'],'stamp'=>reviewJourneyStamp($db,'ramadan-v2')]);
ji(catalogResolveOne($db,'RAM-01','ramadan_session',1,true)['success'], 'released edition takes precedence');
ji(!catalogResolveOne($db,'RAM-01','ramadan_session',2,true)['success'], 'revision is still checked');
rsRelations($db, $owner, ['picked'=>['season|2']] + $batch);
ji(relationshipRow($db,'season')['publicationStatus'] === 'published' && !relationshipRow($db,'season')['blockers'], 'stale endpoint blocker cleared');
ji($db->query("SELECT COUNT(*) FROM relationship_reviews WHERE relationship_id='season'")->fetchColumn() == 1,'no duplicate approval');
jrnWithdraw($db,'ramadan-v2',true,'test');
ji(!catalogResolveOne($db,'RAM-01','ramadan_session',null,true)['success'], 'withdrawal invalidates catalog');
putenv('MADAR_JOURNEYS_ADMIN');
echo "review selection tests passed\n";
