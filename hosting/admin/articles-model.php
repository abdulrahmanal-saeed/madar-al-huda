<?php
declare(strict_types=1);
require_once __DIR__.'/articles-lifecycle.php';

/** Articles extend the existing library draft and published snapshot.
 * No additional database, no automatic content generation or publication. */
function articleDefaultCategories():array {
    return json_decode('[{"id":"repentance","title":{"ar":"التوبة والاستغفار","en":"Repentance & Forgiveness"},"order":0,"visible":true},{"id":"patience","title":{"ar":"الصبر والابتلاء","en":"Patience & Trials"},"order":1,"visible":true},{"id":"provision","title":{"ar":"الرزق والتوكل","en":"Provision & Reliance on Allah"},"order":2,"visible":true},{"id":"heart","title":{"ar":"إصلاح القلب","en":"Purification of the Heart"},"order":3,"visible":true},{"id":"family","title":{"ar":"الأسرة وتربية الأبناء","en":"Family & Parenting"},"order":4,"visible":true},{"id":"finance","title":{"ar":"المعاملات المالية","en":"Islamic Financial Transactions"},"order":5,"visible":true},{"id":"occasions","title":{"ar":"المناسبات الدينية","en":"Islamic Occasions"},"order":6,"visible":true}]',true,32,JSON_THROW_ON_ERROR);
}
function articleCategories(array $payload):array {
    return $payload['library']['articleCategories']??articleDefaultCategories();
}
function articleId(mixed $id):bool {
    return is_string($id)&&preg_match('/^[a-z0-9][a-z0-9_-]{0,95}$/D',$id)===1;
}
function articlePair(mixed $pair,int $max=180000,bool $required=false,array $need=['ar','en']):bool {
    if (!is_array($pair)||array_diff(array_keys($pair),['ar','en'])!==[]) return false;
    foreach (['ar','en'] as $lang) {
        $text=$pair[$lang]??'';
        if (!is_string($text)||strlen($text)>$max||($required&&in_array($lang,$need,true)&&trim($text)==='')) return false;
    }
    return true;
}
function articleUrl(mixed $value):bool {
    if ($value===null||$value==='') return true;
    if (!is_string($value)||strlen($value)>2048||preg_match('/[\x00-\x20]/',$value)) return false;
    $p=parse_url($value);
    return is_array($p)&&($p['scheme']??null)==='https'&&!empty($p['host'])&&!isset($p['user'])&&!isset($p['pass']);
}
function articleCheckCategory(array $row):void {
    if (array_diff(array_keys($row),['id','title','order','visible'])!==[]
        ||!articleId($row['id']??null)||!articlePair($row['title']??null,500,true)
        ||!is_int($row['order']??null)||$row['order']<0||!is_bool($row['visible']??null))
        throw new InvalidArgumentException('Invalid article category');
}
function articleValidate(array $row,array $categories,bool $publish=false):void {
    $fields=['id','categoryId','title','description','body','references','source','tags','relatedIds','order','featured','createdAt','updatedAt','coverImage','lifecycle'];
    if (array_diff(array_keys($row),$fields)!==[]||!articleId($row['id']??null))
        throw new InvalidArgumentException('Invalid article fields or ID');
    articleLifecycleValidate($row['lifecycle']??null);
    $need=articleNeededLocales($row);
    foreach (['title'=>1000,'description'=>5000,'body'=>180000,'references'=>24000] as $field=>$max)
        if (!articlePair($row[$field]??[],$max,$publish&&$field!=='description',$need))
            throw new InvalidArgumentException($row['id'].': invalid or missing '.$field.' (ar/en)');
    $category=$row['categoryId']??null;
    if ($category!==null&&(!articleId($category)||!in_array($category,array_column($categories,'id'),true)))
        throw new InvalidArgumentException('Unknown category');
    if ($publish&&$category===null) throw new InvalidArgumentException($row['id'].': category required');
    foreach (['source','coverImage'] as $field)
        if (!articleUrl($row[$field]??null)) throw new InvalidArgumentException('Invalid HTTPS '.$field);
    $tags=$row['tags']??[];
    if (!is_array($tags)||array_diff(array_keys($tags),['ar','en'])!==[]) throw new InvalidArgumentException('Invalid tags');
    foreach ($tags as $list) {
        if (!is_array($list)||!array_is_list($list)||count($list)>40) throw new InvalidArgumentException('Invalid tag list');
        foreach ($list as $tag) if (!is_string($tag)||trim($tag)===''||strlen($tag)>200) throw new InvalidArgumentException('Invalid tag');
    }
    $ids=$row['relatedIds']??[];
    if (!is_array($ids)||!array_is_list($ids)||count($ids)>50) throw new InvalidArgumentException('Invalid related IDs');
    foreach ($ids as $id) if (!articleId($id)||$id===$row['id']) throw new InvalidArgumentException('Invalid related ID');
    if (count(array_unique($ids))!==count($ids)) throw new InvalidArgumentException('Duplicate related ID');
    foreach (['order','createdAt','updatedAt'] as $field)
        if (isset($row[$field])&&(!is_int($row[$field])||$row[$field]<0)) throw new InvalidArgumentException('Invalid '.$field);
    if (isset($row['featured'])&&!is_bool($row['featured'])) throw new InvalidArgumentException('Invalid featured flag');
}
/** Explicit create/update patch, preserving omitted fields and historical ID. */
function articleApply(array $payload,array $operations,int $now):array {
    if (!array_is_list($operations)||count($operations)<1||count($operations)>50) throw new InvalidArgumentException('Expected 1–50 operations');
    $existing=$payload['library']['articles']??[];
    $rows=array_column($existing,null,'id');
    if (count($rows)!==count($existing)) throw new InvalidArgumentException('Existing article IDs need repair; no rows overwritten');
    $categories=articleCategories($payload);
    $cats=array_column($categories,null,'id');
    $seen=[];
    foreach ($operations as $op) {
        if (!is_array($op)||array_diff(array_keys($op),['kind','operation','record'])!==[]||!is_array($op['record']??null))
            throw new InvalidArgumentException('Invalid import operation');
        $record=$op['record'];$id=$record['id']??null;$kind=$op['kind']??null;$action=$op['operation']??null;
        if (!articleId($id)||!in_array($kind,['article','category'],true)||!in_array($action,['create','update'],true)||isset($seen[$kind.':'.$id]))
            throw new InvalidArgumentException('Invalid or duplicate operation');
        $seen[$kind.':'.$id]=true;
        if ($kind==='category') {
            if (($action==='create')===isset($cats[$id])) throw new InvalidArgumentException('Category exists or is missing: '.$id);
            $next=array_replace($cats[$id]??['order'=>count($cats),'visible'=>true],$record);
            articleCheckCategory($next);$cats[$id]=$next;
        } else {
            if (($action==='create')===isset($rows[$id])) throw new InvalidArgumentException('Article exists or is missing: '.$id);
            if (isset($record['createdAt'])||isset($record['updatedAt'])) throw new InvalidArgumentException('Dates are server managed');
            if (array_key_exists('lifecycle',$record)) throw new InvalidArgumentException('Lifecycle is managed from the dashboard');
            $previous=$rows[$id]??['createdAt'=>$now];
            $next=array_replace($previous,$record);
            foreach (['title','body','description','references','tags'] as $field) {
                if (isset($record[$field])&&is_array($record[$field])&&is_array($previous[$field]??null))
                    $next[$field]=array_replace($previous[$field],$record[$field]);
            }
            if ($next!==$previous) $next['updatedAt']=$now;
            $rows[$id]=$next;
        }
    }
    foreach ($seen as $key=>$_) {
        if (!str_starts_with($key,'article:')) continue;
        $row=$rows[substr($key,8)];
        articleValidate($row,array_values($cats));
        foreach ($row['relatedIds']??[] as $id) if (!isset($rows[$id])) throw new InvalidArgumentException('Unknown related article: '.$id);
    }
    $payload['library']['articles']=array_values($rows);
    $payload['library']['articleCategories']=array_values($cats);
    $payload['library']['articleSchemaVersion']=1;
    return $payload;
}
/** Unchanged legacy publications survive unrelated publishes; never fabricate references.
 * New/edited articles must have bilingual textual references. */
function articleValidatePublication(array $draft,?array $published):void {
    $cats=articleCategories($draft);
    $seen=[];
    foreach ($cats as $cat) {
        articleCheckCategory($cat);
        if (isset($seen[$cat['id']])) throw new InvalidArgumentException('Duplicate category');
        $seen[$cat['id']]=true;
    }
    $old=array_column($published['library']['articles']??[],null,'id');
    $seen=[];
    foreach ($draft['library']['articles']??[] as $row) {
        $id=$row['id']??'';
        if (!articleId($id)||isset($seen[$id])) throw new InvalidArgumentException('Duplicate or invalid article ID');
        $seen[$id]=true;
        // Only pre-upgrade, unchanged legacy rows are grandfathered.
        if (isset($old[$id])&&$old[$id]===$row&&!isset($row['updatedAt'])) continue;
        // M4-04: a draft, in-review or withdrawn article is not going live, so an unfinished one never blocks the publication.
        articleValidate($row,$cats,articleLifecycleOf($row)['state']==='approved');
    }
}
/** Existing general publish path, optimistic revision check and preview token. */
function articleBatch(PDO $db,array $ops,int $revision,?string $token,string $actor):array {
    if (strlen(encode($ops))>1024*1024) throw new InvalidArgumentException('Article batch exceeds 1 MiB');
    return locked($db,function()use($db,$ops,$revision,$token,$actor):array {
        $state=library($db);
        if ((int)$state['revision']!==$revision) throw new InvalidArgumentException('Stale library revision');
        $draft=json_decode($state['draft'],true,64,JSON_THROW_ON_ERROR);
        $next=articleApply($draft,$ops,time());
        $body=encode($next);
        if (strlen($body)>FEED_MAX_BYTES) throw new InvalidArgumentException('Library exceeds content limit');
        $hash=hash('sha256',encode([$revision,$actor,$ops]));
        $after=array_column($next['library']['articles']??[],null,'id');
        $preview=[];
        foreach ($ops as $op) {
            $id=$op['record']['id'];
            $row=$op['kind']==='article'?$after[$id]:array_column(articleCategories($next),null,'id')[$id];
            $missing=[];
            if ($op['kind']==='article') {
                try { articleValidate($row,articleCategories($next),true); }
                catch (InvalidArgumentException $e) { $missing[]=$e->getMessage(); }
            }
            $preview[]=['kind'=>$op['kind'],'operation'=>$op['operation'],'record'=>$row,'publicationWarnings'=>$missing];
        }
        if ($token!==null) {
            if (!hash_equals($hash,$token)) throw new InvalidArgumentException('Preview confirmation mismatch');
            $db->prepare('UPDATE library SET draft=?, revision=revision+1 WHERE id=1')->execute([$body]);
        }
        return ['saved'=>$token!==null,'published'=>false,'revision'=>$revision+($token!==null?1:0),'confirmation'=>$hash,'operations'=>$ops,'preview'=>$preview];
    });
}
function articleVisiblePayload(array $payload,?int $now=null,int $reader=1):array {
    $now??=time();
    $cats=articleCategories($payload);
    $visible=array_values(array_filter($cats,fn($c)=>($c['visible']??true)===true));
    $ids=array_column($visible,'id');
    $rows=array_filter($payload['library']['articles']??[],fn($r)=>!isset($r['categoryId'])||in_array($r['categoryId'],$ids,true));
    // M4-04: only what is eligible at this moment; a withdrawn, embargoed or unapproved article is not in any feed.
    $payload['library']['articles']=array_values(array_filter(array_map(fn($r)=>articleFeedRow($r,$now,$reader),$rows)));
    $payload['library']['articleCategories']=$visible;
    $payload['library']['articleSchemaVersion']=1;
    return $payload;
}

function articleExport(array $draft,int $revision):array {
    $ops=[];
    foreach (articleCategories($draft) as $category)
        $ops[]=['kind'=>'category','operation'=>'update','record'=>$category];
    foreach ($draft['library']['articles']??[] as $row) {
        unset($row['createdAt'],$row['updatedAt']);
        $ops[]=['kind'=>'article','operation'=>'update','record'=>$row];
    }
    return ['schemaVersion'=>1,'revision'=>$revision,'operations'=>$ops];
}
function articleChangesPending(array $draft,?array $published):bool {
    foreach (['articles','articleCategories','articleSchemaVersion'] as $field)
        if (($draft['library'][$field]??null)!==($published['library'][$field]??null)) return true;
    return false;
}
