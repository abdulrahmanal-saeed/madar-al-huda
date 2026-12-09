<?php
declare(strict_types=1);
require __DIR__.'/../admin/cloud-admin.php';
function storage(): string {
    static $path;
    if ($path===null) { $path=sys_get_temp_dir().'/madar-migration-'.bin2hex(random_bytes(6)); mkdir($path,0700,true); }
    return $path;
}
function ensure(bool $condition,string $message): void { if (!$condition) throw new RuntimeException($message); }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
cloudSaveConfig(['account_email'=>'synthetic@example.test']);
cloudSaveOauth(['refresh_token'=>'synthetic-test-only']);
cloudWrapDek('synthetic-passphrase-1234');
foreach (['backups/admin-ci.a','backups/admin-ci.b','academy-backups','stories-archive'] as $dir) mkdir(storage().'/'.$dir,0700,true);
foreach (['backups/admin-ci.a/library.sqlite3','backups/admin-ci.b/library.sqlite3','academy-backups/academy-old.sqlite3','stories-archive/old.mp3','backups/admin-ci.a/.hidden','backups/admin-ci.a/test.partial','backups/admin-ci.a/fresh.txt'] as $file) {
    file_put_contents(storage().'/'.$file,'synthetic');
    if (!str_ends_with($file,'fresh.txt')) touch(storage().'/'.$file,time()-7200);
}
ensure(cloudWithWorkerLock(fn()=>cloudScanExistingBackups($db,'test',2))===2,'bounded first scan');
ensure(cloudWithWorkerLock(fn()=>cloudScanExistingBackups($db,'test',50))===2,'scan resumes and skips temp');
ensure(cloudWithWorkerLock(fn()=>cloudScanExistingBackups($db,'test',50))===0,'idempotent scan');
ensure((int)$db->query("SELECT COUNT(*) FROM cloud_manifests WHERE protected=1 AND pinned=1")->fetchColumn()===4,'protected historical manifests');
ensure(cloudManifestFolder('backup_admin','backups/admin-ci.a/library.sqlite3')===['Madar Al Huda Cloud Storage','Backups','Admin','admin-ci.a'],'original folder preserved');
ensure(cloudManifestFolder('backup_admin','backups/admin-ci.b/library.sqlite3')!==cloudManifestFolder('backup_admin','backups/admin-ci.a/library.sqlite3'),'same basename separate folders');
try { cloudMigrationSource('backups/../secret'); throw new LogicException('unsafe source accepted'); } catch (InvalidArgumentException) {}
try { cloudWithWorkerLock(fn()=>cloudWithWorkerLock(fn()=>true)); throw new LogicException('concurrent worker accepted'); } catch (InvalidArgumentException) {}
$j=cloudJobLeaseNext($db,'dead',1);
$db->exec("UPDATE cloud_jobs SET next_run_at=".(time()+300)." WHERE status='queued'");
$db->exec("UPDATE cloud_jobs SET lease_until=0 WHERE id=".$db->quote($j['id']));
$r=cloudJobLeaseNext($db,'new',600);
ensure($r!==null && $r['id']===$j['id'],'expired running job recovered');
cloudJobFail($db,$r['id'],'dead','stale lease');
ensure(cloudJobGet($db,$r['id'])['status']==='running','old worker cannot fail new lease');
ensure(cloudScheduleDatabase($db),'schedule due');
ensure(!cloudScheduleDatabase($db),'no duplicate scheduled job');
ensure(is_file(storage().'/backups/admin-ci.a/library.sqlite3'),'source still present');
echo "cloud migration safety checks passed\n";
