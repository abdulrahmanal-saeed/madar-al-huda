<?php
declare(strict_types=1);
require __DIR__ . '/../admin/fiqh-web.php';
require __DIR__ . '/../admin/fiqh-admin.php';
function fbCheck(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function fbReject(callable $work): void { try { $work(); } catch (Exception) { return; } throw new RuntimeException('Expected rejection'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, disabled INTEGER)');
$db->exec("INSERT INTO users VALUES (1,'synthetic-owner','owner',0),(2,'synthetic-editor','editor',0)");
$seed=json_decode(file_get_contents(__DIR__.'/../../docs/content/fiqh/seed.json'),true,64,JSON_THROW_ON_ERROR);
fiqhMigration($db,$seed); fiqhMetadataMigration($db); fiqhReviewMigration($db); fiqhPermissionMigration($db); fiqhDirectMigration($db);
$bi=['ar'=>'اختبار اصطناعي فقط','en'=>'Synthetic test only'];
$complete=static function (string $id, int $n) use ($bi): array {
    $issue=['id'=>$id,'number'=>'FIQH-'.(900+$n),'slug'=>$id,'categoryId'=>'taharah','title'=>$bi];
    foreach(['summary','introduction','scope','scholarlySummary'] as $key) $issue[$key]=$bi;
    return $issue;
};
fiqhSaveDraft($db,$complete('bulk-a',1),0,'user:2');
fiqhSaveDraft($db,$complete('bulk-b',2),0,'user:2');
fiqhSaveDraft($db,['id'=>'bulk-c','number'=>'FIQH-903','slug'=>'bulk-c','categoryId'=>'taharah','title'=>$bi],0,'user:2');

$ready=array_column(fiqhReadyToPublish($db),'id');
fbCheck(in_array('bulk-a',$ready,true)&&in_array('bulk-b',$ready,true),'complete issues are ready');
fbCheck(!in_array('bulk-c',$ready,true),'incomplete issue is not ready');

// Editors cannot publish, in bulk or otherwise.
$stateA=fiqhPublishState($db,'bulk-a');
$editor=fiqhPublishBulk($db,2,[$stateA]);
fbCheck($editor['published']===[]&&isset($editor['skipped']['bulk-a']),'editor bulk publish refused');
fbCheck(fiqhPublishedRevision($db,'bulk-a')===null,'nothing published by editor');

// Selected rows: a stale revision is skipped without blocking the others.
$stateB=fiqhPublishState($db,'bulk-b');
$stateC=fiqhPublishState($db,'bulk-c');
$stale=['id'=>'bulk-b','revision'=>$stateB['revision']+5,'event'=>$stateB['event']];
$result=fiqhPublishBulk($db,1,[$stateA,$stale,$stateC]);
fbCheck($result['published']===['bulk-a'],'only the valid issue is published');
fbCheck(isset($result['skipped']['bulk-b'],$result['skipped']['bulk-c']),'stale and incomplete issues reported');
fbCheck(fiqhPublishState($db,'bulk-a')['published'],'bulk-a public');

// Publish everything ready: bulk-b goes out, bulk-a is already public.
$all=fiqhPublishBulk($db,1,fiqhReadyToPublish($db));
fbCheck($all['published']===['bulk-b'],'all-ready publishes the rest');
fbCheck(fiqhReadyToPublish($db)===[],'nothing left ready');
fbCheck(fiqhPublishBulk($db,1,[fiqhPublishState($db,'bulk-a')])['skipped']['bulk-a']==='منشورة بالفعل','republish is a no-op');

// Form parsing and limits.
fbCheck(fiqhAdminBulkItems(['bulk-a|2|7'])===[['id'=>'bulk-a','revision'=>2,'event'=>7]],'row parsing');
fbReject(fn()=>fiqhAdminBulkItems(['../x|1|1']));
fbReject(fn()=>fiqhAdminBulkItems(array_fill(0,FIQH_BULK_PUBLISH_MAX+1,'bulk-a|1|1')));
fbReject(fn()=>fiqhPublishBulk($db,1,[]));
echo "fiqh bulk publish: ok\n";
