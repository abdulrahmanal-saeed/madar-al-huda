<?php
declare(strict_types=1);
require_once __DIR__.'/articles-model.php';
function articlePublicCatalog(PDO $db):array {
    $state=library($db);
    $published=is_string($state['published'])?json_decode($state['published'],true,64,JSON_THROW_ON_ERROR):null;
    $lib=articleVisiblePayload($published??['library'=>[]])['library'];
    return ['schemaVersion'=>1,'kind'=>'published_articles','contentVersion'=>hash('sha256',$state['published']??''),
        'categories'=>$lib['articleCategories'],'articles'=>array_map(fn($r)=>array_replace($r,['status'=>'published','sharePage'=>true]),$lib['articles'])];
}
function serveArticleFeed(PDO $db):never {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-cache');
    if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) { header('Allow: GET, HEAD');http_response_code(405);exit; }
    $body=encode(articlePublicCatalog($db));
    if (strlen($body)>FEED_MAX_BYTES) { http_response_code(503);exit; }
    $etag='"'.hash('sha256',$body).'"';header('ETag: '.$etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH']??'')===$etag) { http_response_code(304);exit; }
    if (($_SERVER['REQUEST_METHOD']??'GET')==='GET') echo $body;
    exit;
}
function serveArticlePage(PDO $db,mixed $id,mixed $lang):never {
    if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) { http_response_code(405);exit; }
    if (!articleId($id)||!in_array($lang,['ar','en'],true)) { http_response_code(404);exit; }
    $row=array_column(articlePublicCatalog($db)['articles'],null,'id')[$id]??null;
    if ($row===null) { http_response_code(404);exit; }
    header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-cache');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
    if (($_SERVER['REQUEST_METHOD']??'GET')==='HEAD') exit;
    $esc=fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $title=$esc($row['title'][$lang]??'');
    echo '<!doctype html><html lang="'.$lang.'" dir="'.($lang==='ar'?'rtl':'ltr').'"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.$title.'</title><main><h1>'.$title.'</h1>';
    foreach (['description','body','references'] as $field) {
        $text=$esc($row[$field][$lang]??'');
        if ($text!=='') echo '<p>'.nl2br($text,false).'</p>';
    }
    if (articleUrl($row['source']??null)&&!empty($row['source'])) echo '<a rel="noopener noreferrer" href="'.$esc($row['source']).'">'.($lang==='ar'?'المصدر':'Source').'</a>';
    echo '<p>مدار الهدى | Madar Al-Huda</p></main></html>';exit;
}
