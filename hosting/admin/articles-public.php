<?php
declare(strict_types=1);
require_once __DIR__.'/articles-model.php';
function articlePublicCatalog(PDO $db,?int $now=null,int $reader=1):array {
    $now??=time();
    $state=library($db);
    $published=is_string($state['published'])?json_decode($state['published'],true,64,JSON_THROW_ON_ERROR):null;
    $lib=articleVisiblePayload($published??['library'=>[]],$now,$reader)['library'];
    // M4-04: the version also covers WHICH articles are eligible now, so an embargo that has just passed changes it.
    $version=hash('sha256',($state['published']??'').'|'.implode(',',array_map(fn($r)=>$r['id'].':'.implode('',$r['locales']??[]),$lib['articles'])));
    return ['schemaVersion'=>1,'kind'=>'published_articles','contentVersion'=>$version,
        'categories'=>$lib['articleCategories'],'articles'=>array_map(fn($r)=>array_replace($r,['status'=>'published','sharePage'=>true]),$lib['articles'])];
}
function serveArticleFeed(PDO $db,?int $now=null,int $reader=1):never {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-cache');
    if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) { header('Allow: GET, HEAD');http_response_code(405);exit; }
    $body=encode(articlePublicCatalog($db,$now,$reader));
    if (strlen($body)>FEED_MAX_BYTES) { http_response_code(503);exit; }
    $etag='"'.hash('sha256',$body).'"';header('ETag: '.$etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH']??'')===$etag) { http_response_code(304);exit; }
    if (($_SERVER['REQUEST_METHOD']??'GET')==='GET') echo $body;
    exit;
}
function serveArticlePage(PDO $db,mixed $id,mixed $lang,?int $now=null):never {
    if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) { http_response_code(405);exit; }
    if (!articleId($id)||!in_array($lang,['ar','en'],true)) { http_response_code(404);exit; }
    $row=array_column(articlePublicCatalog($db,$now,2)['articles'],null,'id')[$id]??null;
    if ($row===null) { http_response_code(404);exit; }
    // M4-04: a language the article does not have right now is a 404, unless another language may stand in for it.
    $served=$lang;$standIn=false;
    if (isset($row['locales'])&&!in_array($lang,$row['locales'],true)) {
        $with=$row['localeFallback'][$lang]??null;
        if ($with===null) { http_response_code(404);exit; }
        $served=$with;$standIn=true;
    }
    header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-cache');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
    if (($_SERVER['REQUEST_METHOD']??'GET')==='HEAD') exit;
    $esc=fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $title=$esc($row['title'][$served]??'');
    // M6-05: once the website is on, an article is listed at one address: its page there. Without one, this page is not listed at all.
    $one=null;
    if (getenv('MADAR_M6')==='1'&&is_file(ROOT.'/.madar-site-on')) {
        require_once __DIR__.'/site-model.php';
        $address=siteSearchArticlePage($db,$id,$served);
        $one=$address===null?'':'<link rel="canonical" href="'.$esc($address).'">';
    }
    echo '<!doctype html><html lang="'.$served.'" dir="'.($served==='ar'?'rtl':'ltr').'"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'.($standIn||$one===''?'<meta name="robots" content="noindex">':'').($one??'').'<title>'.$title.'</title><main><h1>'.$title.'</h1>';
    foreach (['description','body','references'] as $field) {
        $text=$esc($row[$field][$served]??'');
        if ($text!=='') echo '<p>'.nl2br($text,false).'</p>';
    }
    if (articleUrl($row['source']??null)&&!empty($row['source'])) echo '<a rel="noopener noreferrer" href="'.$esc($row['source']).'">'.($served==='ar'?'المصدر':'Source').'</a>';
    echo '<p>مدار الهدى | Madar Al-Huda</p></main></html>';exit;
}
