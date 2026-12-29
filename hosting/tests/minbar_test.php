<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
const MADAR_ADMIN=true;
foreach (['content','storage','governance','minbar'] as $file) require_once __DIR__.'/../admin/'.$file.'.php';
function checkMb(bool $ok): void { if (!$ok) throw new RuntimeException('Failed check on line '.debug_backtrace()[0]['line']); }
function rejectMb(callable $fn): void {
    try { $fn(); } catch (InvalidArgumentException|JsonException) { return; }
    throw new RuntimeException('Expected rejection on line '.debug_backtrace()[0]['line']);
}
function e(string|int $v): string {return htmlspecialchars((string)$v,ENT_QUOTES);}
function route(string $section,string $topic='',string $id=''): string {return '?section='.$section.'&edit='.$id;}
function controls(string $action): void {echo '<input type="hidden" name="action" value="'.e($action).'">';}
function renderMb(PDO $db,array $user,string $edit): string {
    $error=$_POST ? 'test failure' : null;
    ob_start();
    require __DIR__.'/../admin/minbar-view.php';
    return ob_get_clean();
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
auditTable($db);
minbarSchema($db);
minbarSchema($db);
checkMb($db->query('SELECT code FROM minbar_sources ORDER BY code')->fetchAll(PDO::FETCH_COLUMN)===['ae','eg','madinah','makkah']);
$owner=['id'=>1,'role'=>'owner','username'=>'owner'];
$editor=['id'=>2,'role'=>'editor','username'=>'editor'];
$reviewer=['id'=>3,'role'=>'reviewer','username'=>'reviewer'];
$save=fn($data)=>minbarChange($db,$editor,'minbar_save',$data);
$row=['source'=>'eg','title'=>'<script>test</script>','url'=>'https://awkafonline.gov.eg/friday-sermon/post/1','friday'=>'2026-12-25','first_part'=>'نص تجريبي','second_part'=>'ثان'];
foreach ([['source'=>'ma'],['source'=>'jo'],['friday'=>'2026-12-24'],['friday'=>'2026-02-30'],['url'=>'https://awkafonline.gov.eg.fake.org/'],['url'=>'javascript:alert(1)'],['title'=>'']] as $invalid)
    rejectMb(fn()=>$save($invalid+$row+['id'=>'0']));
checkMb($save($row+['id'=>'0'])==='1');
rejectMb(fn()=>$save(['url'=>'https://awkafonline.gov.eg/other','id'=>'0']+$row));
$v=['id'=>'1','version'=>'1','checked'=>'yes'];
rejectMb(fn()=>minbarChange($db,$editor,'minbar_approve',$v));
rejectMb(fn()=>minbarChange($db,$reviewer,'minbar_approve',['checked'=>'']+$v));
minbarChange($db,$reviewer,'minbar_approve',$v);
checkMb(minbarFind($db,1)['state']==='approved');
rejectMb(fn()=>$save($v+$row));
$_POST=$v+$row+['action'=>'minbar_save'];
checkMb(str_contains(renderMb($db,$editor,'1'),'name="version" value="-1"'));
$_POST=[];
$save(['version'=>'2','second_part'=>'']+$v+$row);
checkMb(minbarFind($db,1)['state']==='draft');
rejectMb(fn()=>minbarChange($db,$reviewer,'minbar_approve',['version'=>'3']+$v));
minbarChange($db,$owner,'minbar_archive',['version'=>'3']+$v);
checkMb(minbarFind($db,1)['state']==='archived');
checkMb((int)$db->query('SELECT COUNT(*) FROM minbar_history')->fetchColumn()===4);
$import=fn($record)=>minbarChange($db,$editor,'minbar_import',['record'=>json_encode($record)]);
$video=['source'=>'madinah','url'=>'https://haramain.prh.gov.sa/ar/speeches/1','title'=>'اختبار','friday'=>'2026-12-25'];
rejectMb(fn()=>$import(['state'=>'approved']+$video));
checkMb($import($video)==='2');
minbarChange($db,$owner,'minbar_approve',['id'=>'2']+$v);
$off=['source'=>'eg','enabled'=>'0'];
rejectMb(fn()=>minbarChange($db,$editor,'minbar_source',$off));
minbarChange($db,$owner,'minbar_source',$off);
minbarSchema($db);
rejectMb(fn()=>$save(['id'=>'1','version'=>'4']+$row));
rejectMb(fn()=>$save(['id'=>'1','version'=>'4','source'=>'ae','url'=>'https://www.awqaf.gov.ae/friday-khutba-details/275']+$row));
checkMb(!str_contains(renderMb($db,$editor,'sources'),'minbar_source'));
checkMb(str_contains(renderMb($db,$owner,'sources'),'minbar_source'));
checkMb(str_contains(renderMb($db,$owner,'import'),'minbar_file'));
checkMb(str_contains(renderMb($db,$owner,'new'),'minbar_save'));
checkMb(str_contains(renderMb($db,$owner,'1'),'&lt;script&gt;'));
checkMb(!str_contains(renderMb($db,$owner,''),'<script>'));
checkMb((int)$db->query('SELECT count(*) FROM audit')->fetchColumn()===7);
echo "Minbar OK\n";
