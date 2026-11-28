<?php
declare(strict_types=1);
require __DIR__.'/../admin/storage.php';
require __DIR__.'/../admin/agent.php';
require __DIR__.'/../admin/articles-public.php';
require __DIR__.'/../admin/governance.php';
function aa(bool $ok,string $msg):void { if (!$ok) throw new RuntimeException($msg); }
function arReject(callable $f):void { try {$f();} catch (InvalidArgumentException|AgentError) {return;} throw new RuntimeException('Expected rejection'); }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE library(id INTEGER PRIMARY KEY,draft TEXT,revision INTEGER,published TEXT)');
$initial=encode(['library'=>['articles'=>[]]]);
$db->prepare('INSERT INTO library VALUES(1,?,1,?)')->execute([$initial,$initial]);
$key=['id'=>1,'label'=>'synthetic'];
$other=['id'=>2,'label'=>'synthetic'];
$ops=[['kind'=>'article','operation'=>'create','record'=>['id'=>'synthetic','categoryId'=>'heart','title'=>['ar'=>'اختبار','en'=>'Synthetic'],'body'=>['ar'=>'اختبار','en'=>'Synthetic']]]];
$preview=articleAgentCall($db,$key,'article_preview_import',['operations'=>$ops,'revision'=>1]);
aa(!$preview['saved']&&library($db)['draft']===$initial,'preview no write');
$args=['operations'=>$ops,'revision'=>1,'confirmation'=>$preview['confirmation'],'ownerConfirmed'=>true];
arReject(fn()=>articleAgentCall($db,$other,'article_commit_import',$args));
arReject(fn()=>articleAgentCall($db,$key,'article_commit_import',array_replace($args,['ownerConfirmed'=>false])));
aa(articleAgentCall($db,$key,'article_commit_import',$args)['saved'],'commit draft');
aa(articlePublicCatalog($db)['articles']===[],'draft private');
arReject(fn()=>articleAgentCall($db,$key,'article_commit_import',$args));
arReject(fn()=>articleAgentCall($db,$key,'article_publish',[]));
arReject(fn()=>agentCall($db,$key,'publish',['summary'=>'synthetic']));
$row=articleAgentCall($db,$key,'article_get',['id'=>'synthetic'])['article'];
aa($row['title']['en']==='Synthetic','get draft');
arReject(fn()=>articleValidatePublication(json_decode(library($db)['draft'],true),json_decode($initial,true)));
$ops=[['kind'=>'article','operation'=>'update','record'=>['id'=>'synthetic','title'=>['ar'=>'اختبار معدل'],'references'=>['ar'=>'Synthetic test','en'=>'Synthetic test']]]];
$preview=articleAgentCall($db,$key,'article_preview_import',['operations'=>$ops,'revision'=>2]);
articleAgentCall($db,$key,'article_commit_import',['operations'=>$ops,'revision'=>2,'confirmation'=>$preview['confirmation'],'ownerConfirmed'=>true]);
$draft=json_decode(library($db)['draft'],true,64,JSON_THROW_ON_ERROR);
articleValidatePublication($draft,json_decode($initial,true));
aa($draft['library']['articles'][0]['title']['en']==='Synthetic','other language preserved');
aa(articleChangesPending($draft,json_decode($initial,true)),'pending article changes');
aa(articleAgentCall($db,$key,'article_export',[])['revision']===3,'export');
$db->exec('UPDATE library SET published=draft');
aa(articlePublicCatalog($db)['articles'][0]['status']==='published','published only');
echo "Article draft and MCP integration checks passed\n";
