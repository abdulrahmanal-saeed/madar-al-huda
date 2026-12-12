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
putenv('MADAR_JOURNEYS_ADMIN');
echo "review selection tests passed\n";
