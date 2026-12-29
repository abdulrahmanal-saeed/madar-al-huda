<?php
declare(strict_types=1);

// Private editorial records. Never included in the general library payload.
const MINBAR_SOURCES = [
    'eg' => ['وزارة الأوقاف المصرية', 'https://awkafonline.gov.eg/friday-sermon'],
    'ae' => ['أوقاف الإمارات', 'https://www.awqaf.gov.ae/khutba-archive'],
    'makkah' => ['المسجد الحرام', 'https://haramain.prh.gov.sa/ar/speeches'],
    'madinah' => ['المسجد النبوي', 'https://haramain.prh.gov.sa/ar/speeches'],
];
const MINBAR_STATES = ['draft'=>'مسودة', 'approved'=>'معتمدة داخليًا', 'archived'=>'مؤرشفة'];

function minbarSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS minbar_sources (
        code TEXT PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 1 CHECK(enabled IN (0,1))
    );
    CREATE TABLE IF NOT EXISTS minbar_sermons (
        id INTEGER PRIMARY KEY, source TEXT NOT NULL REFERENCES minbar_sources(code),
        friday TEXT NOT NULL, title TEXT NOT NULL, preacher TEXT NOT NULL,
        url TEXT NOT NULL, transcript_url TEXT NOT NULL, first_part TEXT NOT NULL, second_part TEXT NOT NULL,
        state TEXT NOT NULL CHECK(state IN ('draft','approved','archived')),
        revision INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        UNIQUE(source,friday), UNIQUE(url)
    );
    CREATE TABLE IF NOT EXISTS minbar_history (
        sermon_id INTEGER NOT NULL REFERENCES minbar_sermons(id), revision INTEGER NOT NULL,
        actor INTEGER NOT NULL, action TEXT NOT NULL, at INTEGER NOT NULL,
        snapshot TEXT NOT NULL, PRIMARY KEY(sermon_id,revision)
    );
    CREATE INDEX IF NOT EXISTS minbar_dates ON minbar_sermons(friday DESC);
    CREATE TABLE IF NOT EXISTS minbar_releases (
        sermon_id INTEGER PRIMARY KEY REFERENCES minbar_sermons(id), revision INTEGER NOT NULL,
        publisher INTEGER NOT NULL, released_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS minbar_sync (
        source TEXT PRIMARY KEY CHECK(source IN ('eg','ae')), checked_at INTEGER NOT NULL,
        report TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS minbar_origin (
        sermon_id INTEGER PRIMARY KEY REFERENCES minbar_sermons(id), digest TEXT NOT NULL,
        pending TEXT
    );");
    $insert=$db->prepare('INSERT OR IGNORE INTO minbar_sources(code) VALUES (?)');
    foreach (array_keys(MINBAR_SOURCES) as $code) $insert->execute([$code]);
}

function minbarText(array $data, string $key, int $limit = 240): string
{
    $value=$data[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value)>$limit || str_contains($value,chr(0))) {
        throw new InvalidArgumentException('تحقق من صيغة الحقول وطول النص.');
    }
    return trim($value);
}

function minbarFields(array $data): array
{
    $source=minbarText($data,'source');
    $date=minbarText($data,'friday');
    $day=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if (!isset(MINBAR_SOURCES[$source]) || !$day || $day->format('Y-m-d')!==$date || $day->format('N')!=='5') {
        throw new InvalidArgumentException('اختر مصدرًا من القائمة وتاريخ يوم جمعة صحيحًا.');
    }
    $title=minbarText($data,'title');
    if ($title==='') throw new InvalidArgumentException('أدخل عنوان الخطبة.');
    $url=minbarText($data,'url',4096);
    $extra=minbarText($data,'transcript_url',4096);
    foreach ([$url,$extra] as $index=>$link) {
        if ($index===1 && $link==='') continue;
        $parts=parse_url($link);
        $host=strtolower($parts['host'] ?? '');
        $expected=parse_url(MINBAR_SOURCES[$source][1],PHP_URL_HOST);
        if (!preg_match('~^https://[a-zA-Z0-9.-]+/~D',$link) || preg_match('~[\x00-\x20\\\\]~',$link)
            || !str_contains($host,'.') || (!$index && $host!==$expected && $host!==preg_replace('/^www\./','',$expected))) {
            throw new InvalidArgumentException('أدخل رابط HTTPS صحيحًا. رابط الخطبة الأساسي لازم يكون من موقع المصدر المحدد.');
        }
    }
    return [$source,$date,$title,minbarText($data,'preacher'),$url,$extra,
        minbarText($data,'first_part',80000),minbarText($data,'second_part',80000)];
}

function minbarFind(PDO $db,int $id): array
{
    $q=$db->prepare('SELECT * FROM minbar_sermons WHERE id=?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}

function minbarInsertDraft(PDO $db, array $values, int $now): int
{
    $db->prepare("INSERT INTO minbar_sermons(source,friday,title,preacher,url,transcript_url,first_part,second_part,state,revision,updated_at)
        VALUES(?,?,?,?,?,?,?,?,'draft',1,?)")->execute([...$values,$now]);
    return (int)$db->lastInsertId();
}

function minbarChange(PDO $db,array $user,string $action,array $data): string
{
    if (!in_array($action,['minbar_save','minbar_import','minbar_publish','minbar_source','minbar_approve','minbar_archive'],true)
        || !allowedAction($user,$action,'minbar')) throw new InvalidArgumentException('صلاحيات غير كافية.');
    return locked($db,static function () use ($db,$user,$action,$data): string {
        $actor=(string)$user['username'];
        if ($action==='minbar_source') {
            $source=minbarText($data,'source');
            $enabled=minbarText($data,'enabled');
            if (!isset(MINBAR_SOURCES[$source]) || !in_array($enabled,['0','1'],true)) throw new InvalidArgumentException('مصدر غير صالح.');
            $db->prepare('UPDATE minbar_sources SET enabled=? WHERE code=?')->execute([$enabled,$source]);
            audit($db,$actor,$action,'minbar',$source.'='.$enabled);
            return 'sources';
        }
        $id=$action==='minbar_import' ? 0 : integer(minbarText($data,'id'),0,PHP_INT_MAX);
        $old=minbarFind($db,$id);
        if ($id && (!$old || (int)$old['revision']!==integer(minbarText($data,'version'),1,PHP_INT_MAX))) {
            throw new InvalidArgumentException('تغيّرت الخطبة. أعد فتحها قبل الحفظ.');
        }
        $now=time();
        $pending=null;
        if ($id) {
            $query=$db->prepare('SELECT pending FROM minbar_origin WHERE sermon_id=?');
            $query->execute([$id]);
            $pending=$query->fetchColumn();
        }
        if ($action==='minbar_publish') {
            $active=$db->prepare('SELECT enabled FROM minbar_sources WHERE code=?');
            $active->execute([$old['source']??'']);
            if (!$old || $old['state']!=='approved' || !$active->fetchColumn() || $pending || minbarText($data,'rights')!=='yes') {
                throw new InvalidArgumentException('النشر يتطلب نسخة معتمدة وإذنًا بالإتاحة دون تغييرات معلّقة.');
            }
            $db->prepare('UPDATE minbar_sermons SET revision=revision+1,updated_at=? WHERE id=?')->execute([$now,$id]);
            $db->prepare('INSERT OR REPLACE INTO minbar_releases VALUES(?,?,?,?)')->execute([$id,$old['revision']+1,$user['id'],$now]);
        } elseif ($action==='minbar_import' || $action==='minbar_save') {
            if ($action==='minbar_import') {
                $data=json_decode(minbarText($data,'record',400000),true,8,JSON_THROW_ON_ERROR);
                if (!is_array($data) || array_diff(array_keys($data),['title','preacher','source','friday','url','transcript_url','first_part','second_part'])) {
                    throw new InvalidArgumentException('استورد خطبة واحدة بنفس حقول النموذج.');
                }
            }
            $values=minbarFields($data);
            $q=$db->prepare('SELECT enabled FROM minbar_sources WHERE code=?');
            if ($old && $old['source']!==$values[0]) {
                $q->execute([$old['source']]);
                if (!$q->fetchColumn()) throw new InvalidArgumentException('فعّل المصدر السابق قبل تعديل الخطبة.');
            }
            $q->execute([$values[0]]);
            if (!$q->fetchColumn()) throw new InvalidArgumentException('هذا المصدر متوقف.');
            $q=$db->prepare('SELECT id FROM minbar_sermons WHERE id<>? AND ((source=? AND friday=?) OR url=?)');
            $q->execute([$id,$values[0],$values[1],$values[4]]);
            if ($q->fetchColumn()) throw new InvalidArgumentException('الخطبة موجودة. افتح السجل السابق لتعديله.');
            if ($id) {
                if ($old['source']!==$values[0] || $old['friday']!==$values[1] || $old['url']!==$values[4]) {
                    $db->prepare('DELETE FROM minbar_origin WHERE sermon_id=?')->execute([$id]);
                } elseif ($pending && minbarText($data,'review_change')!=='') {
                    if (!hash_equals(hash('sha256',$pending),minbarText($data,'review_change'))) {
                        throw new InvalidArgumentException('تغيّرت النسخة المرسلة. افتح الخطبة مجددًا.');
                    }
                    $digest=hash('sha256',json_encode(minbarFields(json_decode($pending,true,8,JSON_THROW_ON_ERROR)),JSON_THROW_ON_ERROR));
                    $db->prepare('UPDATE minbar_origin SET digest=?, pending=NULL WHERE sermon_id=?')->execute([$digest,$id]);
                }
                $db->prepare("UPDATE minbar_sermons SET source=?,friday=?,title=?,preacher=?,url=?,transcript_url=?,first_part=?,second_part=?,state='draft',revision=revision+1,updated_at=? WHERE id=?")
                    ->execute([...$values,$now,$id]);
            } else {
                $id=minbarInsertDraft($db,$values,$now);
            }
        } else {
            if (!$old || $old['state']==='archived') throw new InvalidArgumentException('اختر خطبة نشطة.');
            $approve=$action==='minbar_approve';
            if ($approve) {
                if ($pending) throw new InvalidArgumentException('راجع تغيير المصدر قبل الاعتماد.');
                $q=$db->prepare('SELECT enabled FROM minbar_sources WHERE code=?');
                $q->execute([$old['source']]);
                if (!$q->fetchColumn() || $old['state']!=='draft' || ($old['first_part']==='')!==($old['second_part']==='')
                    || minbarText($data,'checked')!=='yes') {
                    throw new InvalidArgumentException('تحقق من المصدر وأكمل الجزأين أو اعتمد الرابط وحده.');
                }
            }
            $db->prepare('UPDATE minbar_sermons SET state=?,revision=revision+1,updated_at=? WHERE id=?')
                ->execute([$approve?'approved':'archived',$now,$id]);
        }
        if ($action!=='minbar_publish') $db->prepare('DELETE FROM minbar_releases WHERE sermon_id=?')->execute([$id]);
        $record=minbarFind($db,$id);
        $db->prepare('INSERT INTO minbar_history(sermon_id,revision,actor,action,at,snapshot) VALUES(?,?,?,?,?,?)')
            ->execute([$id,$record['revision'],$user['id'],$action,$now,json_encode($record,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        audit($db,$actor,$action,'minbar',$id.' v'.$record['revision']);
        return (string)$id;
    });
}

// Both mobile feed formats use this projection. Never trust draft payload fields.
function minbarProjection(PDO $db,array $payload): array
{
    unset($payload['library']['minbar']);
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='minbar_releases'")->fetchColumn()) return $payload;
    $remaining=min(1024*1024,FEED_MAX_BYTES-strlen(encode($payload))-1024);
    if ($remaining<=0) return $payload;
    $q=$db->query("SELECT s.source,s.friday,s.title,s.preacher,s.url,s.first_part,s.second_part,'published' AS status
        FROM minbar_releases r JOIN minbar_sermons s ON s.id=r.sermon_id AND s.revision=r.revision
        JOIN minbar_sources m ON m.code=s.source AND m.enabled=1
        LEFT JOIN minbar_origin o ON o.sermon_id=s.id
        WHERE s.state='approved' AND o.pending IS NULL ORDER BY s.friday DESC,s.id DESC LIMIT 104");
    while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
        $remaining-=strlen(encode($row))+1;
        if ($remaining<0) break;
        $payload['library']['minbar'][]=$row;
    }
    return $payload;
}
