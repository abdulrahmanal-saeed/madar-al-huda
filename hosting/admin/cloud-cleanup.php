<?php
declare(strict_types=1);

/**
 * Deliberately limited local cleanup: only complete old deployment snapshots.
 * No cloud deletion, no story/academy/media cleanup, no automatic approval.
 */
function cloudCleanupGroups(): array
{
    $root = storage().'/backups';
    if (!is_dir($root) || is_link($root)) return [];
    $groups = [];
    foreach (['admin-ci','web-app-ci'] as $type) {
        $items = [];
        foreach (glob($root.'/'.$type.'.*', GLOB_ONLYDIR) ?: [] as $path) {
            $name = basename($path);
            if (is_link($path) || !preg_match('/\A(?:admin-ci|web-app-ci)\.[A-Za-z0-9]+\z/D',$name)) continue;
            $items[] = ['name'=>$name,'mtime'=>(int)filemtime($path)];
        }
        usort($items, static fn(array $a,array $b): int => ($b['mtime'] <=> $a['mtime']) ?: strcmp($b['name'],$a['name']));
        foreach ($items as $i=>$item) {
            $item['retained'] = $i < 3 || $item['mtime'] > time()-86400;
            $groups[$item['name']] = $item;
        }
    }
    return $groups;
}

/** Fail closed if any file is absent from the verified manifest. No hash or network I/O in preview. */
function cloudCleanupPlan(PDO $db,string $name): array
{
    clearstatcache();
    $group = cloudCleanupGroups()[$name] ?? null;
    if ($group === null || $group['retained']) throw new InvalidArgumentException('Snapshot not eligible: retained, recent, or absent');
    $account = cloudRequireReady();
    $root = storage().'/backups/'.$name;
    $files = []; $dirs = []; $bytes = 0;
    $st = $db->prepare("SELECT * FROM cloud_manifests WHERE kind='backup_admin' AND source_path=? AND size_plain=? AND source_mtime=? AND status='verified' ORDER BY verified_at DESC");
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $entry) {
        $path = $entry->getPathname();
        $rel = substr($path,strlen($root)+1);
        if ($entry->isLink() || $entry->getMTime() > time()-86400) throw new InvalidArgumentException('Snapshot has a link or recently changed entry');
        if ($entry->isDir()) { $dirs[]=$rel; continue; }
        if (!$entry->isFile()) throw new InvalidArgumentException('Snapshot contains an unsupported entry');
        $source = 'backups/'.$name.'/'.$rel;
        if (cloudMigrationSource($source) !== $path) throw new InvalidArgumentException('Snapshot contains an invalid source path');
        $size = (int)$entry->getSize();
        $mtime = (int)$entry->getMTime();
        $st->execute([$source,$size,$mtime]);
        $selected = null;
        while ($m=$st->fetch(PDO::FETCH_ASSOC)) {
            $meta=json_decode((string)$m['meta_json'],true) ?: [];
            $sha=(string)$m['sha256_plain'];
            if (preg_match('/\A[0-9a-f]{64}\z/D',$sha) && (int)$m['verified_at']>0 &&
                (string)$m['drive_file_id']!=='' && (string)$m['drive_parent_id']!=='' &&
                (int)$m['size_cipher']>0 && hash_equals($sha,(string)($meta['verified_remote_sha256_plain']??'')) &&
                hash_equals($account,(string)($meta['account_email']??''))) { $selected=$m; break; }
        }
        $st->closeCursor();
        if ($selected===null) throw new InvalidArgumentException('Not every file has a verified cloud copy: '.$rel);
        $files[$rel]=['source'=>$source,'id'=>$selected['id'],'drive_id'=>$selected['drive_file_id'],'parent'=>$selected['drive_parent_id'],
            'name'=>$selected['source_name'].'.madarbox','sha'=>$selected['sha256_plain'],'size'=>$size,'mtime'=>$mtime,'cipher_size'=>(int)$selected['size_cipher']];
        $bytes+=$size;
    }
    if (!$files) throw new InvalidArgumentException('Empty snapshot is not eligible');
    ksort($files,SORT_STRING); sort($dirs,SORT_STRING);
    $plan=['group'=>$name,'account'=>$account,'files'=>$files,'dirs'=>$dirs,'bytes'=>$bytes];
    $plan['digest']=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    return $plan;
}

function cloudCleanupPreview(PDO $db): array
{
    $out=[];
    foreach (cloudCleanupGroups() as $name=>$group) {
        $row=['name'=>$name,'retained'=>$group['retained'],'eligible'=>false,'bytes'=>0,'count'=>0,'digest'=>'','reason'=>''];
        if ($group['retained']) $row['reason']='Recent / one of latest three';
        else {
            try {
                $plan=cloudCleanupPlan($db,$name);
                $row['eligible']=true;
                $row['bytes']=$plan['bytes'];
                $row['count']=count($plan['files']);
                $row['digest']=$plan['digest'];
            } catch (Throwable $e) { $row['reason']=$e->getMessage(); }
        }
        $out[]=$row;
    }
    return $out;
}

function cloudCleanupQueue(PDO $db,string $name,string $digest,string $actor): string
{
    $p=cloudCleanupPlan($db,$name);
    if (!hash_equals($p['digest'],$digest)) throw new InvalidArgumentException('Preview changed; reload before approving');
    $pending=(int)$db->query("SELECT COUNT(*) FROM cloud_jobs WHERE kind='cleanup_deploy' AND status IN ('queued','retry','running')")->fetchColumn();
    if ($pending) throw new InvalidArgumentException('A cleanup job is already pending');
    $id=cloudEnqueue($db,'cleanup_deploy',['group'=>$name,'digest'=>$digest,'actor'=>$actor,'max_attempts'=>1]);
    cloudAudit($db,$actor,'cleanup_approved',$name.' '.$digest);
    return $id;
}

/** Freshly download, authenticate/decrypt and hash the exact cloud object before any local removal. */
function cloudCleanupVerifyRemote(array $file): void
{
    $remote=cloudDriveFileMetadata($file['drive_id']);
    if ($remote===null || !empty($remote['trashed']) ||
        ($remote['id']??'')!==$file['drive_id'] || ($remote['name']??'')!==$file['name'] ||
        !in_array($file['parent'],$remote['parents']??[],true) ||
        ($remote['appProperties']['manifest']??'')!==$file['id'] ||
        ($remote['appProperties']['sha256_plain']??'')!==$file['sha'] ||
        (int)($remote['size']??-1)!==$file['cipher_size']) {
        throw new RuntimeException('Cloud identity or metadata mismatch; no local cleanup');
    }
    $base=cloudTmpDir().'/cleanup-check-'.bin2hex(random_bytes(12));
    $enc=$base.'.madarbox'; $plain=$base.'.out';
    try {
        cloudDriveDownload($file['drive_id'],$enc);
        if (filesize($enc)!==$file['cipher_size']) throw new RuntimeException('Cloud encrypted size mismatch');
        $result=cloudDecryptFile($enc,$plain);
        if (filesize($plain)!==$file['size'] || !hash_equals($file['sha'],(string)$result['sha256_plain']) ||
            !hash_equals($file['sha'],cloudSha256File($plain))) throw new RuntimeException('Cloud content verification failed');
    } finally {
        if (is_file($enc)) @unlink($enc);
        if (is_file($plain)) @unlink($plain);
    }
}

function cloudCleanupCheckLocal(string $path,array $file): void
{
    clearstatcache(true,$path);
    if (!is_file($path) || is_link($path) || filesize($path)!==$file['size'] ||
        filemtime($path)!==$file['mtime'] || !hash_equals($file['sha'],cloudSha256File($path))) {
        throw new RuntimeException('Local snapshot changed; cleanup refused');
    }
}

/** Called only after every cloud object is freshly verified. A private receipt precedes atomic quarantine. */
function cloudCleanupApply(PDO $db,array $plan,string $actor): void
{
    $current=cloudCleanupPlan($db,$plan['group']);
    if (!hash_equals($plan['digest'],$current['digest'])) throw new RuntimeException('Snapshot inventory changed; no local cleanup');
    foreach ($current['files'] as $file) cloudCleanupCheckLocal(cloudMigrationSource($file['source']),$file);
    $tag=bin2hex(random_bytes(12));
    $receipt=cloudConfigPath('cleanup-'.$tag.'.json');
    $quarantine=cloudStorageDir().'/quarantine-'.$tag;
    $record=['state'=>'prepared','at'=>time(),'quarantine'=>basename($quarantine),'plan'=>$current];
    cloudWriteJsonAtomic($receipt,$record);
    cloudAudit($db,$actor,'cleanup_verified',$plan['group'].' receipt='.basename($receipt));
    $root=storage().'/backups/'.$plan['group'];
    if (file_exists($quarantine) || !rename($root,$quarantine)) throw new RuntimeException('Could not quarantine snapshot; no files removed');
    $record['state']='quarantined'; cloudWriteJsonAtomic($receipt,$record);
    // Exact paths only; no recursive wildcard deletion. If interrupted, the receipt identifies the remaining quarantine.
    foreach ($current['files'] as $rel=>$file) {
        $path=$quarantine.'/'.$rel;
        $real=realpath($path);
        if ($real!==$path || !str_starts_with($real,$quarantine.'/')) throw new RuntimeException('Unexpected quarantine path; stop');
        cloudCleanupCheckLocal($path,$file);
        if (!unlink($path)) throw new RuntimeException('Cleanup interrupted; verified copies and receipt retained');
    }
    $dirs=$current['dirs'];
    usort($dirs,static fn(string $a,string $b): int=>substr_count($b,'/')<=>substr_count($a,'/'));
    foreach ($dirs as $dir) {
        $path=$quarantine.'/'.$dir;
        if (is_link($path) || !rmdir($path)) throw new RuntimeException('Unexpected quarantine contents; stop');
    }
    if (!rmdir($quarantine)) throw new RuntimeException('Quarantine is not empty; stop');
    $record['state']='complete'; $record['completed_at']=time();
    cloudWriteJsonAtomic($receipt,$record);
    cloudAudit($db,$actor,'cleanup_complete',$plan['group'].' bytes='.$plan['bytes']);
}

function cloudRunCleanupJob(PDO $db,array $job): void
{
    $p=json_decode((string)$job['payload'],true,512,JSON_THROW_ON_ERROR);
    $plan=cloudCleanupPlan($db,(string)($p['group']??''));
    if (!hash_equals($plan['digest'],(string)($p['digest']??''))) throw new RuntimeException('Approved preview changed; no local cleanup');
    $about=cloudDriveAbout();
    if (!hash_equals($plan['account'],(string)($about['user']['emailAddress']??''))) throw new RuntimeException('Google account changed; no local cleanup');
    foreach ($plan['files'] as $file) {
        cloudCleanupCheckLocal(cloudMigrationSource($file['source']),$file);
        cloudCleanupVerifyRemote($file);
    }
    cloudCleanupApply($db,$plan,(string)($p['actor']??'owner'));
}
