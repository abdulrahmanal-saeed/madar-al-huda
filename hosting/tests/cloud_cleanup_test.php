<?php
declare(strict_types=1);
require __DIR__.'/../admin/cloud-admin.php';
function storage(): string {
    static $path;
    if ($path===null) { $path=sys_get_temp_dir().'/madar-cleanup-'.bin2hex(random_bytes(6)); mkdir($path,0700,true); }
    return $path;
}
function ensure(bool $condition,string $message): void { if (!$condition) throw new RuntimeException($message); }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
cloudEnsureTables($db);
cloudSaveConfig(['account_email'=>'synthetic@example.test']);
cloudSaveOauth(['refresh_token'=>'synthetic-test-only']);
cloudWrapDek('synthetic-passphrase-1234');
mkdir(storage().'/backups',0700);
foreach (['admin-ci.a','admin-ci.b','admin-ci.c','admin-ci.d'] as $i=>$name) {
    $dir=storage().'/backups/'.$name;
    mkdir($dir,0700);
    file_put_contents($dir.'/library.sqlite3','synthetic-'.$name);
    touch($dir.'/library.sqlite3',time()-172800+$i);
    touch($dir,time()-172800+$i);
}
$path=storage().'/backups/admin-ci.a/library.sqlite3';
$sha=hash_file('sha256',$path);
ensure(cloudCleanupGroups()['admin-ci.d']['retained'],'latest retained');
ensure(!cloudCleanupGroups()['admin-ci.a']['retained'],'old candidate');
ensure(!cloudCleanupPreview($db)[3]['eligible'],'unverified group refused');
cloudManifestUpsert($db,[
  'id'=>'synthetic-manifest','kind'=>'backup_admin','source_path'=>'backups/admin-ci.a/library.sqlite3',
  'source_name'=>'library.sqlite3','source_mtime'=>filemtime($path),'size_plain'=>filesize($path),
  'sha256_plain'=>$sha,'size_cipher'=>100,'drive_file_id'=>'synthetic-drive-id','drive_parent_id'=>'synthetic-parent',
  'status'=>'verified','verified_at'=>time(),'meta'=>['account_email'=>'synthetic@example.test','verified_remote_sha256_plain'=>$sha],
]);
$plan=cloudCleanupPlan($db,'admin-ci.a');
ensure(count($plan['files'])===1 && $plan['bytes']===filesize($path),'complete manifest plan');
try { cloudCleanupPlan($db,'admin-ci.d'); throw new LogicException('latest accepted'); } catch (InvalidArgumentException) {}
try { cloudCleanupPlan($db,'../admin-ci.a'); throw new LogicException('unsafe group accepted'); } catch (InvalidArgumentException) {}
try { cloudCleanupQueue($db,'admin-ci.a','stale','owner'); throw new LogicException('stale preview accepted'); } catch (InvalidArgumentException) {}
$id=cloudCleanupQueue($db,'admin-ci.a',$plan['digest'],'owner');
ensure(cloudJobGet($db,$id)['kind']==='cleanup_deploy','queued for verification');
ensure((int)cloudJobGet($db,$id)['max_attempts']===1,'no automatic destructive retry');
ensure(is_file($path),'preview and queue do not delete');
file_put_contents($path,'changed content');
try { cloudCleanupCheckLocal($path,$plan['files']['library.sqlite3']); throw new LogicException('changed file accepted'); } catch (RuntimeException) {}
ensure(is_file($path),'changed local retained');
// Apply phase on synthetic data only: restore the verified bytes and exercise exact-path deletion.
file_put_contents($path,'synthetic-admin-ci.a');
touch($path,$plan['files']['library.sqlite3']['mtime']);
clearstatcache();
cloudCleanupApply($db,$plan,'synthetic-test');
ensure(!file_exists($path),'synthetic old snapshot removed');
ensure(is_file(storage().'/backups/admin-ci.d/library.sqlite3'),'latest snapshot intact');
$receipts=glob(storage().'/cloud/cleanup-*.json');
ensure(count($receipts)===1,'receipt preserved');
ensure(json_decode(file_get_contents($receipts[0]),true)['state']==='complete','completed receipt');
echo "cloud cleanup safety checks passed\n";
