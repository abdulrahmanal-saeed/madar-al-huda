<?php
declare(strict_types=1);
require __DIR__.'/../admin/articles-model.php';
function ac(bool $ok):void { if (!$ok) throw new RuntimeException('Assertion failed'); }
function reject(callable $f):void { try {$f();} catch (InvalidArgumentException) {return;} throw new RuntimeException('Expected rejection'); }
$old=['library'=>['articles'=>[['id'=>'legacy','title'=>['ar'=>'Synthetic','en'=>'Synthetic'],'body'=>['ar'=>'Synthetic','en'=>'Synthetic'],'source'=>'https://example.org']]]];
ac(count(articleCategories($old))===7);
articleValidatePublication($old,$old);
$record=['id'=>'synthetic','categoryId'=>'heart','title'=>['ar'=>'Synthetic','en'=>'Synthetic'],'body'=>['ar'=>'Synthetic','en'=>'Synthetic']];
$op=['kind'=>'article','operation'=>'create','record'=>$record];
$draft=articleApply($old,[$op],1);
ac($draft['library']['articles'][0]===$old['library']['articles'][0]);
reject(fn()=>articleValidatePublication($draft,$old));
$update=['kind'=>'article','operation'=>'update','record'=>['id'=>'synthetic','references'=>['ar'=>'Synthetic test reference','en'=>'Synthetic test reference']]];
$draft=articleApply($draft,[$update],2);
articleValidatePublication($draft,$old);
ac(!isset($draft['library']['articles'][1]['source']));
reject(fn()=>articleApply($draft,[$op],3));
reject(fn()=>articleApply($draft,[$update,$update],3));
$hide=['kind'=>'category','operation'=>'update','record'=>['id'=>'heart','visible'=>false]];
$hidden=articleApply($draft,[$hide],3);
ac(count(articleVisiblePayload($hidden)['library']['articles'])===1);
ac(count($hidden['library']['articles'])===2);
echo "Article foundation checks passed\n";
