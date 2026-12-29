<?php
declare(strict_types=1);

// Only in-memory SQLite and synthetic content.
require __DIR__ . '/hadith_support.php';
foreach (['account','governance','manage','appearance','reports','support','lessons-agent','apk-signature','releases','cloud-admin'] as $name) {
    require_once __DIR__ . '/../admin/' . $name . '.php';
}

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec("CREATE TABLE admin (id INTEGER PRIMARY KEY,password TEXT);
    CREATE TABLE auth_attempts(bucket TEXT PRIMARY KEY,started INTEGER,count INTEGER);
    CREATE TABLE library (id INTEGER PRIMARY KEY,draft TEXT,revision INTEGER,published TEXT);
    CREATE TABLE publications (revision INTEGER PRIMARY KEY,body TEXT,published_at INTEGER);
    INSERT INTO library VALUES(1,'{}',1,'{}')");
usersTable($db);
auditTable($db);
agentTables($db);
$secret = 'SYNTHETICOLDCODESECRET';
$password = bin2hex(random_bytes(12));
foreach ([1=>'owner',2=>'reviewer',3=>'editor'] as $id=>$role) {
    $db->prepare('INSERT INTO users(id,username,role,password,totp_secret,created) VALUES(?,?,?,?,?,?)')
        ->execute([$id,$role,$role,password_hash($password,PASSWORD_DEFAULT),$secret,time()]);
}

putenv('MADAR_M1=0');
m1Boot($db);
hcheck(!$db->query("SELECT count(*) FROM sqlite_master WHERE name LIKE 'm1_%'")->fetchColumn(), 'off means no schema');
episodeTextSave($db,'test',1,'before','en','fixture');
episodeTextsPublish($db);
$db->exec("CREATE TABLE academy_media(id TEXT PRIMARY KEY,file TEXT,sha256 TEXT);
    CREATE TABLE academy_media_variants(media_id TEXT PRIMARY KEY,path TEXT,sha256 TEXT);
    INSERT INTO academy_media_variants VALUES('v1','variants/old','old');
    INSERT INTO academy_media VALUES('slot','kept','old');
    CREATE TABLE cloud_jobs(id TEXT PRIMARY KEY,status TEXT);
    CREATE TABLE cloud_manifests(id TEXT PRIMARY KEY,status TEXT);
    CREATE TABLE cloud_audit(id INTEGER PRIMARY KEY,detail TEXT);");
putenv('MADAR_M1=1');
m1Boot($db);
m1Boot($db);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_POST = ['username'=>'owner','password'=>$password];
hcheck(signIn($db)['generation'] === 0 && signIn($db)['generation'] === 0, 'the password is enough, also for an account that once had a code');
$_POST['password'] = 'wrong';
hcheck(signIn($db) === null, 'a wrong password is not');
$login = static function(int $uid) use ($db): void {
    $_SESSION = ['user'=>$uid,'generation'=>m1Epoch($db,$uid)];
};
$login(1);
m1Authorize($db,'publish','daily');
$_SESSION['generation']++;
hreject(fn()=>m1Authorize($db,'publish','daily'));
$_SESSION = [];
hreject(fn()=>m1Authorize($db,'save','daily'));
$login(3);
hreject(fn()=>m1Authorize($db,'publish','daily'));
m1Authorize($db,'save','daily');
$old = $_SESSION;
$login(1);
m1Manage($db,3,'save',true);
$_SESSION = $old;
hcheck(!m1Session($db),'revoked session');
$login(3);
hreject(fn()=>m1Authorize($db,'save','daily'));
$db->exec("UPDATE users SET role='reviewer' WHERE id=3");
hcheck(!m1Session($db),'role change revokes');
$login(3);
hcheck(m1Session($db)!==null,'role change allows fresh login');
$db->exec("UPDATE users SET disabled=1 WHERE id=3");
hcheck(!m1Session($db),'disable revokes');
$db->exec("UPDATE users SET disabled=0 WHERE id=3");
$login(3);
hcheck(m1Session($db)!==null,'re-enabled account needs new session');
$login(1);
m1Manage($db,3,'save',false);
$login(3);
m1Authorize($db,'save','daily');
$login(1);
episodeTextSave($db,'test',1,'after','new','fixture');
episodeTextSave($db,'test',2,'other','','fixture');
m1RestoreText($db,'test',1,1,2);
hreject(fn()=>m1RestoreText($db,'test',1,1,2));
hcheck(episodeTextGet($db,'test',1)['draft_en']==='en' &&
    episodeTextGet($db,'test',2)['published_ar']===null, 'one bilingual draft only');
$digest = fn()=>m1Digest($db,library($db));
$review = fn($d)=>locked($db,fn()=>m1Review($db,'daily',$d,false));
$publish = static function($d) use ($db): void {
    // M4-09: every library publication also carries its own previewed confirmation.
    $_POST = ['candidate'=>$d,'revision'=>'1','m4_token'=>libraryM4Preview($db, m1Session($db))['confirmation']['token'] ?? ''];
    updateLibrary($db,'publish',[],'daily','',m1Session($db));
};
putenv('MADAR_M1_DUAL_REVIEW=0');
hreject(fn()=>$review($digest()));
putenv('MADAR_M1_DUAL_REVIEW=1');
$d = $digest();
$login(2);
$review($d);
hreject(fn()=>$publish($d));
$login(1);
episodeTextSave($db,'test',2,'later','','fixture');
hreject(fn()=>$publish($d));
hreject(fn()=>$publish($digest()));
$login(2);
$review($digest());
$login(1);
m1Manage($db,2,'',false);
hreject(fn()=>$publish($digest()));
$login(2);
$review($digest());
$login(1);
$db->exec("CREATE TEMP TRIGGER fail_audit BEFORE INSERT ON m1_log WHEN NEW.event='library.publish'
    BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
hreject(fn()=>$publish($digest()),'audit unavailable');
hcheck(!episodeTextGet($db,'test',2)['published_ar'] && !count($db->query('SELECT * FROM publications')->fetchAll()),'atomic failure');
$db->exec('DROP TRIGGER fail_audit');
$publish($digest());
hcheck(episodeTextGet($db,'test',2)['published_ar']==='later','authorized publish');
hreject(fn()=>$publish($digest()));
hreject(fn()=>$db->exec("DELETE FROM academy_media"), 'Unresolved');
hreject(fn()=>$db->exec("UPDATE academy_media SET sha256='different'"), 'Unresolved');
hcheck($db->query("SELECT file FROM academy_media")->fetchColumn()==='kept','original slot retained');
hreject(fn()=>m1Authorize($db,'arbitrary_action','daily'));
foreach (['fiqh_export','academy_errors','hadith_export','article_export'] as $download) {
    $section = ['fiqh_export'=>'fiqh_editor','academy_errors'=>'academy','hadith_export'=>'hadith_editor','article_export'=>'articles'][$download];
    hcheck(allowedAction(['id'=>3,'role'=>'editor'], $download, $section), $download . ' role');
    hcheck(!allowedAction(['id'=>3,'role'=>'editor','denied'=>[$download]], $download, $section), $download . ' denial');
}
hcheck(allowedAction(['id'=>2,'role'=>'reviewer'], 'hadith_review_export', 'hadith_editor'), 'review export role');
hcheck(!allowedAction(['id'=>3,'role'=>'editor'], 'hadith_review_export', 'hadith_editor'), 'editor review export');
hcheck(!allowedAction(['id'=>2,'role'=>'reviewer'], 'report_image', 'reports'), 'report image owner only');
$db->exec("INSERT INTO cloud_jobs VALUES('job1','queued')");
hcheck((int)$db->query("SELECT COUNT(*) FROM m1_log WHERE event='cloud_jobs.INSERT'")->fetchColumn() === 1, 'cloud job insert audited');
$db->exec("CREATE TEMP TRIGGER fail_cloud_audit BEFORE INSERT ON m1_log WHEN NEW.event='cloud_jobs.UPDATE'
    BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
hreject(fn()=>$db->exec("UPDATE cloud_jobs SET status='done' WHERE id='job1'"),'audit unavailable');
hcheck($db->query("SELECT status FROM cloud_jobs WHERE id='job1'")->fetchColumn()==='queued','cloud job rollback on audit failure');
$db->exec('DROP TRIGGER fail_cloud_audit');
$db->exec("UPDATE cloud_jobs SET status='done' WHERE id='job1'");
hcheck((int)$db->query("SELECT COUNT(*) FROM m1_log WHERE event='cloud_jobs.UPDATE'")->fetchColumn() === 1, 'cloud job update audited');
foreach (['renderer','quran','mushaf','play','script','location','launcher','bookmarks'] as $field) {
    hreject(fn()=>m1CheckPayload([$field=>'override']));
}
hreject(fn()=>m1CheckPayload(['appearance'=>['sections'=>[['kind'=>'custom-code']]]]));
m1CheckPayload(['appearance'=>['sections'=>defaultSections()]]);
// A retired built-in section that readers already have is carried forward as it is; adding or altering one is refused.
$retired = ['appearance'=>['sections'=>[...defaultSections(), ['id'=>'lessons','kind'=>'builtin','visible'=>true]]]];
m1CheckPayload($retired, $retired);
hreject(fn()=>m1CheckPayload($retired));
hreject(fn()=>m1CheckPayload($retired, ['appearance'=>['sections'=>defaultSections()]]));
$altered = $retired; $altered['appearance']['sections'][count(defaultSections())]['visible'] = false;
hreject(fn()=>m1CheckPayload($altered, $retired));
hreject(fn()=>m1CheckPayload(['appearance'=>['sections'=>[['kind'=>'custom-code']]]], ['appearance'=>['sections'=>[['kind'=>'custom-code']]]]));
hreject(fn()=>$db->exec("UPDATE academy_media_variants SET path='other'"),'Retained');
hreject(fn()=>$db->exec("DELETE FROM academy_media_variants"),'Unresolved');
hreject(fn()=>$db->exec("UPDATE m1_log SET reference=''"),'append-only');
hreject(fn()=>$db->exec("DELETE FROM m1_log"),'append-only');
hreject(fn()=>iterator_count(m1LibraryFiles(['file'=>'Library-../bad'])));
hcheck(m1DependencyCounts($db)['variants'] === 1,'retained variant');
m1Radio('');
m1Radio('https://stream.radiojar.com/8s5u5tpdtwzuv');
hreject(fn()=>m1Radio('https://example.org/stream'));
hreject(fn()=>releaseChannel('play'));
putenv('MADAR_PREVIEW_SIGNER_SHA256');
hcheck(!apkMatchesChannelSigner(__FILE__,'preview'),'no preview pin');
$rawKey = agentKeyCreate($db,'test');
hcheck(strlen($rawKey) === 64 && hash_equals($db->query('SELECT key_hash FROM agent_keys')->fetchColumn(), hash('sha256', $rawKey)), 'MCP key stored hashed only');
hcheck(!str_contains(json_encode($db->query('SELECT * FROM agent_keys')->fetchAll()), $rawKey), 'raw MCP key not stored');
$key = $db->query('SELECT * FROM agent_keys')->fetch();
hreject(fn()=>agentCall($db,$key,'publish',[]),'unavailable');
hreject(fn()=>agentCall($db,$key,'unknown',[]),'unavailable');
$db->exec("UPDATE library SET draft='{\"appearance\":{\"sections\":[{\"kind\":\"links\",\"id\":\"a\",\"seasons\":[{\"id\":\"b\",\"episodes\":[{\"number\":1}]}]}]}}'");
$args = ['series'=>'a-b','episode'=>1,'text_ar'=>'sample'];
agentCall($db,$key,'update_episode_text',$args);
hcheck(episodeTextGet($db,'a-b',1)['published_ar']===null,'draft only');
$db->exec("UPDATE agent_keys SET scope='read_only'");
hreject(fn()=>agentCall($db,$key,'update_episode_text',$args),'permission');
$db->exec("UPDATE agent_keys SET revoked_at=1");
hreject(fn()=>agentCall($db,$key,'list_sections',[]),'unavailable');
require_once __DIR__ . '/../admin/review-selection.php';
foreach (['academy'=>'academy_publish','fiqh'=>'fiqh_publish','tafsir'=>'tafsir_publish',
          'relations'=>'relationship_bulk_publish','journey'=>'jrn_release'] as $kind=>$action) {
    $restricted = ['id'=>1,'role'=>'owner','denied'=>[$action]];
    $decision = ['kind'=>$kind,'confirmed'=>'yes','decision'=>'publish','picked'=>['fixture']];
    hreject(fn()=>reviewSelection($db,$restricted,$decision),'صلاحيات');
}
$log = json_encode($db->query('SELECT * FROM m1_log')->fetchAll(),JSON_THROW_ON_ERROR);
hcheck(!str_contains($log,$secret) && !str_contains($log,$password) && !str_contains($log,$rawKey),'no login or connector material');
$_POST = ['password'=>'SYNTHETIC_PASSWORD_MARKER','new_password'=>'SYNTHETIC_NEW_PASSWORD','confirm_password'=>'SYNTHETIC_NEW_PASSWORD','code'=>'123456'];
hcheck(!str_contains(auditDetail('password_change') . auditDetail('login'), 'SYNTHETIC'), 'credential fields excluded from audit detail');
$marker = 'SYNTHETIC_SECRET_MARKER';
$logPath = tempnam(sys_get_temp_dir(), 'madar-m1-log-');
ini_set('log_errors', '1');
ini_set('error_log', $logPath);
$diagnostic = cloudOauthDiagnostic('TEST', new RuntimeException($marker));
hcheck(!str_contains($diagnostic, $marker), 'OAuth diagnostic must not expose raw error');
$db->exec("CREATE TEMP TRIGGER fail_legacy_audit BEFORE INSERT ON audit BEGIN SELECT RAISE(ABORT,'$marker'); END");
audit($db, 'owner', 'save', 'daily', 'fixture');
$db->exec('DROP TRIGGER fail_legacy_audit');
$histMarker = 'SYNTHETIC_HISTORICAL_ERROR_R03';
$histError = cloudSafeErrorPresentation($marker . ' legacy row');
hcheck($histError['code'] === 'unclassified' && !str_contains($histError['label'], $marker), 'historical cloud error hidden');
$newFailure = cloudFailureText(new RuntimeException($marker . ' new failure'));
hcheck(!str_contains($newFailure, $marker) && str_contains($newFailure, 'RuntimeException at'), 'new cloud error sanitized');
$safeOauth = cloudSafeErrorPresentation('Google OAuth exchange rejected: invalid_grant HTTP 400');
hcheck(str_contains($safeOauth['label'], 'invalid_grant') && str_contains($safeOauth['label'], '400'), 'safe OAuth classification');
$safeKnown = cloudSafeErrorPresentation('Google Drive is not connected');
hcheck(str_contains($safeKnown['label'], 'Google Drive'), 'safe known cloud label');
$invalidDiagnostic = cloudOauthDiagnostic('TEST_INVALID', new InvalidArgumentException($histMarker));
hcheck(!str_contains($invalidDiagnostic, $histMarker), 'InvalidArgumentException diagnostic sanitized');
$logged = (string) file_get_contents($logPath);
hcheck($logged !== '' && !str_contains($logged, $marker) && !str_contains($logged, $histMarker), 'error log must not contain raw exception text');
@unlink($logPath);
putenv('MADAR_M1_DUAL_REVIEW=0');
$db->exec("UPDATE library SET draft='{}', revision=2");
$login(1);
$_POST = ['candidate'=>$digest(),'revision'=>'2'];
hreject(fn()=>updateLibrary($db,'publish',[],'daily','',m1Session($db)), 'معاينة');
$_POST = ['candidate'=>$digest(),'revision'=>'2','m4_token'=>libraryM4Preview($db, m1Session($db))['confirmation']['token'] ?? ''];
updateLibrary($db,'publish',[],'daily','',m1Session($db));
hcheck((int)$db->query('SELECT max(revision) FROM publications')->fetchColumn()===2,'sole owner can publish');
$academy = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
academyMigrate($academy);
m1Boot($academy);
$owner = ['id'=>1, 'role'=>'owner'];
$id = 'FND-AQD-01';
academySave($academy, 'lesson', ['id'=>$id,'title'=>['ar'=>'ع','en'=>'Test'],
    'blocks'=>[['type'=>'paragraph','text'=>['ar'=>'تجربة']]]], 0, 'user:1');
$select = fn()=>[$id . ':' . academyPublicationSnapshot(academyPublicationBundle($academy,$id))];
$selection = $select();
$academy->exec("INSERT INTO academy_relationships(from_id,target_type,target_ref) VALUES('FND-AQD-01','test','fixture')");
hreject(fn()=>academyPublishLessons($academy,$owner,$selection),'changed');
$selection = $select();
$academy->exec("INSERT INTO academy_media(id,lesson_id,language,type,updated_at) VALUES('fixture','FND-AQD-01','ar','audio',1)");
hreject(fn()=>academyPublishLessons($academy,$owner,$selection),'changed');
hcheck(academyPublishLessons($academy,$owner,$select())['lessons'] === 1, 'current lesson publishes');
echo "M1 checks passed\n";
