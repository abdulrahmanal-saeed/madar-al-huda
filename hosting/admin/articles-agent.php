<?php
declare(strict_types=1);
require_once __DIR__.'/articles-model.php';
function articleAgentTools():array {
    $make=fn($name,$description,$props,$required,$read)=>['name'=>$name,'description'=>$description,
        'inputSchema'=>['type'=>'object','properties'=>$props?:new stdClass(),'required'=>$required,'additionalProperties'=>false],
        'annotations'=>['readOnlyHint'=>$read,'destructiveHint'=>false]];
    $ops=['type'=>'array','minItems'=>1,'maxItems'=>50,'items'=>['type'=>'object']];
    $rev=['type'=>'integer','minimum'=>1];
    return [
        $make('article_list_categories','List categories in draft and library revision.',[],[],true),
        $make('article_export','Export article and category draft update operations with revision.',[],[],true),
        $make('article_list','List article draft IDs, titles, categories and revision.',[],[],true),
        $make('article_get','Get full article draft by stable ID.',['id'=>['type'=>'string']],['id'],true),
        $make('article_preview_import','Preview create/update operations for articles or categories; show actual content to owner.', ['operations'=>$ops,'revision'=>$rev],['operations','revision'],true),
        $make('article_commit_import','Commit exact preview to draft only, after explicit owner confirmation. No publish.', ['operations'=>$ops,'revision'=>$rev,'confirmation'=>['type'=>'string'],'ownerConfirmed'=>['type'=>'boolean','enum'=>[true]]],['operations','revision','confirmation','ownerConfirmed'],false),
    ];
}
function articleAgentCall(PDO $db,array $key,string $tool,array $args):array {
    $state=library($db);$draft=json_decode($state['draft'],true,64,JSON_THROW_ON_ERROR);
    $revision=(int)$state['revision'];
    $rows=$draft['library']['articles']??[];
    $schemas=array_column(articleAgentTools(),'inputSchema','name');
    if (!isset($schemas[$tool])||array_diff(array_keys($args),array_keys((array)$schemas[$tool]['properties']))!==[]||array_diff($schemas[$tool]['required'],array_keys($args))!==[]) throw new AgentError('Invalid article tool arguments');
    try {
        if ($tool==='article_list_categories') return ['categories'=>articleCategories($draft),'revision'=>$revision];
        if ($tool==='article_export') return articleExport($draft,$revision);
        if ($tool==='article_list') return ['revision'=>$revision,'articles'=>array_map(fn($r)=>array_intersect_key($r,array_flip(['id','title','categoryId','featured','order'])),$rows)];
        if ($tool==='article_get') {
            if (!articleId($args['id'])) throw new InvalidArgumentException('Invalid ID');
            $row=array_column($rows,null,'id')[$args['id']]??null;
            if ($row===null) throw new InvalidArgumentException('Article not found');
            return ['article'=>$row,'revision'=>$revision];
        }
        if (!is_int($args['revision'])||!is_array($args['operations'])) throw new InvalidArgumentException('Invalid import');
        $token=null;
        if ($tool==='article_commit_import') {
            if ($args['ownerConfirmed']!==true||!is_string($args['confirmation'])||$args['confirmation']==='') throw new InvalidArgumentException('Owner confirmation required');
            $token=$args['confirmation'];
        }
        $result=articleBatch($db,$args['operations'],$args['revision'],$token,'mcp-key:'.(int)$key['id']);
        if ($token!==null) audit($db,agentActor($key),'save','articles','Batch draft import');
        return $result;
    } catch (InvalidArgumentException $e) { throw new AgentError($e->getMessage()); }
}
