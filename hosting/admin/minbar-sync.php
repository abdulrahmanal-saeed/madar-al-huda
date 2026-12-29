<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['content','storage','governance','minbar'] as $module) require_once __DIR__.'/'.$module.'.php';

function minbarEnabled(PDO $db): array
{
    return $db->query("SELECT code FROM minbar_sources WHERE enabled=1 AND code IN ('eg','ae') ORDER BY code")->fetchAll(PDO::FETCH_COLUMN);
}

// Only the CLI can call this writer. No session impersonation or publication.
function minbarReceive(PDO $db,string $source,array $raw,DateTimeImmutable $today): string
{
    $pattern = $source==='eg' ? '~^https://awkafonline\.gov\.eg/friday-sermon/post/[0-9]+/[0-9]+/[^/?#]+$~D'
        : '~^https://www\.awqaf\.gov\.ae/friday-khutba-details/[0-9]+$~D';
    $keys=['source','friday','title','url','first_part','second_part'];
    if (array_diff(array_keys($raw),$keys) || ($raw['source']??null)!==$source || !in_array($source,['eg','ae'],true)) {
        throw new InvalidArgumentException('source');
    }
    $fields=minbarFields($raw);
    if (!preg_match($pattern,$fields[4]) || $fields[1]<$today->modify('-21 days')->format('Y-m-d')
        || $fields[1]>$today->modify('+7 days')->format('Y-m-d') || str_contains($fields[2],'زاد الأئمة')) {
        throw new InvalidArgumentException('record');
    }
    foreach ([$fields[6],$fields[7]] as $body) {
        if (preg_match_all('/[ء-ي]/u',$body)<100 || str_contains($body,'�')) throw new InvalidArgumentException('text');
    }
    $digest=hash('sha256',json_encode($fields,JSON_THROW_ON_ERROR));
    $q=$db->prepare('SELECT s.id,s.source,s.friday,s.url,o.digest FROM minbar_sermons s LEFT JOIN minbar_origin o ON o.sermon_id=s.id WHERE (s.source=? AND s.friday=?) OR s.url=?');
    $q->execute([$source,$fields[1],$fields[4]]);
    $matches=$q->fetchAll(PDO::FETCH_ASSOC);
    if ($matches) {
        $row=$matches[0];
        if (count($matches)!==1 || !$row['digest'] || $row['url']!==$fields[4] || $row['friday']!==$fields[1] || $row['source']!==$source) {
            return 'conflict';
        }
        $changed=$digest!==$row['digest'];
        $pending=$changed ? json_encode($raw,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) : null;
        $db->prepare('UPDATE minbar_origin SET pending=? WHERE sermon_id=?')->execute([$pending,$row['id']]);
        return $changed ? 'changed' : 'same';
    }
    $now=time();
    $id=minbarInsertDraft($db,$fields,$now);
    $db->prepare('INSERT INTO minbar_origin(sermon_id,digest) VALUES(?,?)')->execute([$id,$digest]);
    $db->prepare("INSERT INTO minbar_history(sermon_id,revision,actor,action,at,snapshot) VALUES(?,1,0,'minbar_import',?,?)")
        ->execute([$id,$now,json_encode(minbarFind($db,$id),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    audit($db,'minbar-sync','minbar_import','minbar',$id.' auto '.$source);
    return 'added';
}

function minbarSync(PDO $db, array $batch, DateTimeImmutable $today): array
{
    $results=[];
    foreach (['eg','ae'] as $source) {
        if (!array_key_exists($source,$batch)) continue;
        $results[$source]=locked($db,static function () use ($db,$source,$batch,$today): array {
            $report=[];
            $group=$batch[$source];
            if (!in_array($source,minbarEnabled($db),true)) {
                $report[]='disabled';
            } elseif (!is_array($group['records']??null) || count($group['records'])>2 || !is_array($group['errors']??null)) {
                $report[]='format';
            } else {
                foreach (array_slice($group['errors'],0,2) as $code) {
                    $report[]=in_array($code,['archive','download','format'],true)?$code:'format';
                }
                foreach ($group['records'] as $record) {
                    try {
                        $report[]=is_array($record) ? minbarReceive($db,$source,$record,$today) : 'format';
                    } catch (InvalidArgumentException) {
                        $report[]='format';
                    }
                }
                if (!$report) $report[]='archive';
            }
            $db->prepare('INSERT OR REPLACE INTO minbar_sync(source,checked_at,report) VALUES(?,?,?)')
                ->execute([$source,time(),json_encode($report,JSON_THROW_ON_ERROR)]);
            return $report;
        });
    }
    return $results;
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    $mode=$argv[1]??'';
    if (!in_array($mode,['enabled','import','test'],true)) exit(2);
    if ($mode==='test') {
        $db=new PDO('sqlite::memory:');
    } else {
        if (!is_file(storage().'/library.sqlite3')) throw new RuntimeException('Missing admin database');
        $db=database();
    }
    auditTable($db);
    minbarSchema($db);
    if ($mode==='enabled') {
        echo implode(' ',minbarEnabled($db));
        exit;
    }
    $input=stream_get_contents(STDIN,2000001);
    if (strlen($input)>2000000) exit(2);
    $batch=json_decode($input,true,8,JSON_THROW_ON_ERROR);
    if (!is_array($batch) || !$batch || array_diff(array_keys($batch),['eg','ae'])) exit(2);
    $status=minbarSync($db,$batch,new DateTimeImmutable('today',new DateTimeZone('UTC')));
    echo json_encode($status,JSON_THROW_ON_ERROR).PHP_EOL;
    foreach ($status as $codes) {
        if (array_intersect($codes,['archive','download','format','conflict','changed'])) exit(1);
    }
}
