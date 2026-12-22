"""M1 packaged admin smoke and isolated recovery. No HTTP, live credentials or live paths."""
import hashlib
import os
import re
import json
from pathlib import Path
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import time


def check(ok, reason):
    if not ok:
        raise AssertionError(reason)


def main():
    with tempfile.TemporaryDirectory(prefix="madar-m1-recovery-") as tmp:
        root = Path(tmp)
        admin = root / "site/admin"
        subprocess.run([sys.executable, str(Path(__file__).resolve().parents[1] / "prepare_admin.py"),
                        str(admin), str(root / "setup.txt")], check=True, stdout=subprocess.DEVNULL)
        private = root / ".madar-admin"
        env = dict(os.environ, MADAR_M1="1", MADAR_M1_DUAL_REVIEW="0")

        def php(source, *args):
            result = subprocess.run(["php", "-d", "log_errors=1", "-r", source, *args],
                                    cwd=admin, env=env, capture_output=True)
            check(not result.returncode and not result.stderr, result.stderr.decode(errors="replace")[:500])
            return result.stdout

        php("""
        require_once 'storage.php';
        require_once 'episode-texts.php';
        require_once 'account.php';
        require 'governance.php';
        $db=database();
        $db->prepare('INSERT INTO admin VALUES(1,?)')->execute([password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
        usersTable($db);
        auditTable($db);
        m1Boot($db);
        $db->exec("UPDATE users SET totp_secret='TESTONLY' WHERE id=1");
        $initial=encode((require 'seed.php')['library']);
        $db->prepare('INSERT INTO library VALUES(1,?,1,?)')->execute([$initial,$initial]);
        episodeTextSave($db,'series',1,'one','two','fixture');
        episodeTextsPublish($db);
        episodeTextSave($db,'series',1,'draft','','fixture');
        if (!m1Inventory()) exit(1);
        mkdir(storage().'/sessions',0700);
        session_save_path(storage().'/sessions');
        session_name('MADARADMIN');
        session_id('m1syntheticfixture');
        session_start();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'signed_at'=>time(),'seen_at'=>time(),
                   'mfa_at'=>time(),'csrf'=>'test-only'];
        session_write_close();
        """)
        request = """
        $_COOKIE['MADARADMIN']='m1syntheticfixture';
        http_response_code(200);
        $_SERVER['REQUEST_METHOD']='GET';
        $_SERVER['REQUEST_URI']='/admin/';
        $_SERVER['SCRIPT_NAME']='/admin/index.php';
        $_GET=['section'=>$argv[1]];
        require 'index.php';
        """
        for section, marker in [('users','user_add'), ('audit','uthmani.txt'),
                                ('episode_texts','episode_texts'), ('chatgpt','ChatGPT'),
                                ('daily','candidate')]:
            html = php(request, section)
            check(marker.encode() in html, section + ' did not render')
            check(b'TESTONLY' not in html and b'agent_key_create' not in html and
                  b'name="action" value="m1_review"' not in html, 'unexpected credential or action')
        candidate = re.search(rb'name="candidate" value="([a-f0-9]{64})"', html)[1].decode()
        post = request.replace("require 'index.php';", """
        $_SERVER['REQUEST_METHOD']='POST';
        $_SERVER['HTTP_ACCEPT']='application/json';
        $_POST=['csrf'=>$argv[2],'action'=>'publish','confirmed'=>'yes',
                'revision'=>'1','candidate'=>$argv[3],'m4_token'=>$argv[4] ?? ''];
        require 'index.php';
        """)
        check(not json.loads(php(post, "daily", "wrong", candidate))['ok'], 'csrf accepted')
        # M4-09: without a confirmation the answer is a preview and nothing goes live.
        asked = json.loads(php(post, "daily", "test-only", candidate))
        check(not asked['ok'] and asked['preview'], 'published without a preview')
        with sqlite3.connect(private / "library.sqlite3") as db:
            check(db.execute("SELECT COUNT(*) FROM publications").fetchone()[0] == 0, 'preview published')
        db.close()
        token = asked['m4_token'] or '0'*48
        check(not json.loads(php(post, "daily", "test-only", "0"*64, token))['ok'], 'stale accepted')
        check(json.loads(php(post, "daily", "test-only", candidate, token))['ok'], 'sole owner publish failed')
        check(not json.loads(php(post, "daily", "test-only", candidate, token))['ok'], 'replay accepted')
        php("require_once 'storage.php'; require_once 'episode-texts.php'; $db=database(); m1Boot($db);"
            "episodeTextSave($db,'series',1,'after','','fixture');")
        media = private / "library-media" / ("Library-" + "a"*32 + ".mp3")
        media.parent.mkdir()
        media.write_bytes(os.urandom(2048))
        reference = {"recording": {"file": media.name, "bytes": 2048}}
        body = json.dumps({"dailyDuas": [reference]})
        with sqlite3.connect(private / "library.sqlite3") as db:
            db.execute("UPDATE library SET draft=?,revision=2", (body,))
            db.execute("INSERT INTO publications(revision,body,published_at) VALUES(0,?,0)", (body,))
        db.close()
        check_files = """require 'storage.php'; $db=database(); $state=library($db);
            $body=json_decode($state['draft'],true);
            try {m1ValidateFiles($body);} catch(InvalidArgumentException) {echo 'blocked'; exit;}
            echo json_encode(m1DependencyCounts($db));"""
        counts = json.loads(php(check_files))
        check(counts['draft']==1 and counts['retained']==1, 'missing retained reference')
        saved = media.read_bytes()
        media.write_bytes(saved[:12])
        check(php(check_files) == b'blocked','truncation accepted')
        media.rename(media.with_suffix('.partial'))
        check(php(check_files) == b'blocked','missing media accepted')
        media.write_bytes(saved)
        digest = hashlib.sha256(media.read_bytes()).digest()
        projection = "require 'library-sync.php'; echo json_encode(libraryV2Manifest(['app'=>['features'=>['radio'=>true]]]));"
        # Snapshot SQLite through its backup API while preserving the published and draft states.
        with sqlite3.connect(private / "library.sqlite3") as db:
            db.execute("UPDATE library SET published=? WHERE id=1",
                       ('{"app":{"features":{"radio":true}}}',))
            db.commit()
            expected = db.execute("SELECT * FROM m1_log ORDER BY id").fetchall()
            check(expected, 'audit missing')
            backup = root / "backup"
            backup.mkdir()
            with sqlite3.connect(backup / "snapshot.db") as snapshot:
                db.backup(snapshot)
            snapshot.close()
        db.close()
        shutil.copytree(media.parent, backup / "library-media", ignore=shutil.ignore_patterns("*.partial"))
        restored = root / "restore"
        shutil.copytree(backup, restored)
        with sqlite3.connect((restored / "snapshot.db").as_uri() + "?mode=ro", uri=True) as db:
            check(db.execute("PRAGMA integrity_check").fetchone() == ("ok",), 'integrity')
            check(not db.execute("PRAGMA foreign_key_check").fetchall(), 'relations')
            check(db.execute("SELECT * FROM m1_log ORDER BY id").fetchall() == expected, 'audit mismatch')
            check(db.execute("SELECT draft_ar,published_ar FROM episode_texts").fetchone() ==
                  ("after", "draft"), 'publication mismatch')
            published = db.execute("SELECT published FROM library").fetchone()[0]
        db.close()
        check(php(projection) == php("require 'library-sync.php'; echo json_encode(libraryV2Manifest(json_decode($argv[1],true)));", published),
              'projection mismatch')
        check(hashlib.sha256((restored / "library-media" / media.name).read_bytes()).digest() == digest, 'media mismatch')
        check(not list(restored.rglob("*.partial")), 'incomplete transfer restored')
        # Mutate only a disposable assembled copy. Never require the altered asset.
        (admin / "quran-uthmani.php").write_bytes(b"invalid fixture")
        check(php("require 'm1.php'; try {m1Inventory();} catch(RuntimeException $e) {echo 'rejected';}") == b'rejected',
              'source drift undetected')

        # M1-R02: a second disposable site exercises media binding, export/credential checks,
        # sanitized worker errors and representative isolated recovery without touching real paths.
        r02 = root / "r02"
        admin2 = r02 / "site" / "admin"
        subprocess.run([sys.executable, str(Path(__file__).resolve().parents[1] / "prepare_admin.py"),
                        str(admin2), str(r02 / "setup.txt")], check=True, stdout=subprocess.DEVNULL)
        private2 = r02 / ".madar-admin"
        env2 = dict(os.environ, MADAR_M1="1", MADAR_M1_DUAL_REVIEW="0")

        def php2(source, *args):
            result = subprocess.run(["php", "-d", "log_errors=1", "-r", source, *args],
                                    cwd=admin2, env=env2, capture_output=True)
            check(not result.returncode and not result.stderr,
                  (result.stderr or result.stdout).decode(errors="replace")[:500])
            return result.stdout

        php2("""
        require_once 'storage.php';
        require_once 'episode-texts.php';
        require_once 'account.php';
        require_once 'governance.php';
        require_once 'cloud-admin.php';
        $db=database();
        $db->prepare('INSERT INTO admin VALUES(1,?)')->execute([password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
        usersTable($db); auditTable($db); m1Boot($db);
        $db->exec("UPDATE users SET totp_secret='TESTONLY' WHERE id=1");
        $initial=encode((require 'seed.php')['library']);
        $db->prepare('INSERT INTO library VALUES(1,?,1,?)')->execute([$initial,$initial]);
        cloudSaveConfig([
            'client_id'=>'123456789012-'.str_repeat('a',32).'.apps.googleusercontent.com',
            'client_secret'=>'SYNTHETIC_CLIENT_SECRET_R02',
            'redirect_uri'=>'https://quran.abdulrahmanalsaeed.com/admin/?cloud_oauth=callback',
        ]);
        mkdir(storage().'/sessions',0700);
        session_save_path(storage().'/sessions');
        session_name('MADARADMIN');
        session_id('m1syntheticr02');
        session_start();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'signed_at'=>time(),'seen_at'=>time(),
                   'mfa_at'=>time(),'csrf'=>'test-only'];
        session_write_close();
        """)
        request2 = """
        $_COOKIE['MADARADMIN']='m1syntheticr02';
        http_response_code(200);
        $_SERVER['REQUEST_METHOD']='GET';
        $_SERVER['REQUEST_URI']='/admin/';
        $_SERVER['SCRIPT_NAME']='/admin/index.php';
        $_GET=['section'=>$argv[1]];
        require 'index.php';
        """
        for section, marker in [('account', 'current_password'), ('cloud', 'client_id'), ('chatgpt', 'ChatGPT')]:
            html = php2(request2, section)
            check(marker.encode() in html, 'R02 ' + section + ' did not render')
            check(b'SYNTHETIC_CLIENT_SECRET_R02' not in html and b'TESTONLY' not in html,
                  'credential exposed in ' + section)
            if section == 'chatgpt':
                check(b'agent_key_create' not in html, 'connector key creation visible under M1')
        export_request = """
        $_COOKIE['MADARADMIN']='m1syntheticr02';
        http_response_code(200);
        $_SERVER['REQUEST_METHOD']='GET';
        $_SERVER['REQUEST_URI']='/admin/';
        $_SERVER['SCRIPT_NAME']='/admin/index.php';
        $_GET=['section'=>'hadith_editor','hadith_export'=>'json','kind'=>'hadith'];
        require 'index.php';
        """
        allowed_export = php2(export_request)
        check(allowed_export.lstrip().startswith((b'{', b'[')), 'M1 export did not render for owner')
        with sqlite3.connect(private2 / "library.sqlite3") as db:
            db.execute("INSERT OR IGNORE INTO m1_denials VALUES(1,'hadith_export')")
            db.commit()
        db.close()
        denied_export = php2(export_request)
        check(not denied_export.lstrip().startswith((b'{', b'[')) and len(denied_export) > 0,
              'denied export was not blocked')
        with sqlite3.connect(private2 / "library.sqlite3") as db:
            db.execute("DELETE FROM m1_denials WHERE uid=1 AND action='hadith_export'")
            db.commit()
        db.close()
        config_file = private2 / "cloud" / "config.json"
        check(config_file.is_file(), 'cloud config missing')
        if os.name != "nt":
            check((config_file.stat().st_mode & 0o777) == 0o600, 'cloud config permissions')
        logfile = r02 / "error.log"
        php2("""ini_set('log_errors','1'); ini_set('error_log',$argv[1]); require_once 'cloud-admin.php';
            $safe=cloudOauthDiagnostic('TEST', new RuntimeException('SYNTHETIC_LEAK_MARKER'));
            if (str_contains($safe,'SYNTHETIC_LEAK_MARKER')) exit(2);
            echo $safe;""", str(logfile))
        check(logfile.stat().st_size > 0 and b'SYNTHETIC_LEAK_MARKER' not in logfile.read_bytes(),
              'raw error text leaked to log')

        worker = subprocess.run(["php", "cloud-worker.php"], cwd=admin2, env=env2, capture_output=True)
        check(worker.returncode == 2 and b'"ok":false' in worker.stdout and
              b'SYNTHETIC_CLIENT_SECRET_R02' not in worker.stdout + worker.stderr,
              'CLI worker auth/failure fixture')
        with sqlite3.connect(private2 / "library.sqlite3") as db:
            check(db.execute("SELECT COUNT(*) FROM m1_log WHERE event='cloud.worker'").fetchone()[0] >= 1,
                  'worker invocation not audited')
        db.close()
        cloud_done = json.loads(php2("""
        require_once 'storage.php';
        require_once 'cloud-backup.php';
        $db=database();
        cloudEnsureTables($db);
        m1Boot($db);
        cloudEnqueue($db,'SYNTHETIC_SECRET_JOB_KIND',[]);
        echo json_encode(cloudWorkerTickUnlocked($db,1));
        """))
        check(cloud_done and cloud_done[0]['status'] in ('retry', 'failed'), 'worker failure fixture')
        rendered_done = json.dumps(cloud_done)
        check('SYNTHETIC_SECRET_JOB_KIND' not in rendered_done and 'Unknown cloud job kind' not in rendered_done,
              'raw worker error in output')
        with sqlite3.connect(private2 / "library.sqlite3") as db:
            job = db.execute("SELECT last_error FROM cloud_jobs WHERE kind='SYNTHETIC_SECRET_JOB_KIND'").fetchone()
            check(job and 'SYNTHETIC_SECRET_JOB_KIND' not in job[0] and 'Unknown cloud job kind' not in job[0],
                  'raw worker error stored')
            check(db.execute("SELECT COUNT(*) FROM m1_log WHERE event='cloud_jobs.INSERT'").fetchone()[0] >= 1,
                  'cloud job insert audit missing')
            check(db.execute("SELECT COUNT(*) FROM m1_log WHERE event='cloud_jobs.UPDATE'").fetchone()[0] >= 1,
                  'cloud job update audit missing')
        db.close()

        # M1-REV-01: file-backed media binding, atomic rejection and legacy compatibility.
        started = time.perf_counter()
        media_name = "Library-" + "b" * 32 + ".mp3"
        media2 = private2 / "library-media" / media_name
        media2.parent.mkdir(parents=True, exist_ok=True)
        payload = b"A" * 4096
        sha_a = hashlib.sha256(payload).hexdigest()
        media2.write_bytes(payload)
        set_draft = """
        require_once 'storage.php';
        $db=database();
        $state=library($db);
        $body=json_decode($state['draft'],true,64,JSON_THROW_ON_ERROR);
        $ref=['file'=>$argv[1],'bytes'=>(int)$argv[2]];
        if ($argv[3] !== '') $ref['sha256']=$argv[3];
        $body['dailyDuas']=[['id'=>'synthetic-r02','title'=>['ar'=>'تجربة','en'=>'Test'],'wording'=>['ar'=>'نص تجربة','en'=>'Test text'],'source'=>['ar'=>'مصدر تجربة','en'=>'Test source'],'recording'=>$ref]];
        // The item is approved as on its page (M4-07): an unapproved one may not go live.
        foreach (array_keys(worshipItems($body)) as $key) if (str_ends_with($key,'synthetic-r02')) $body=worshipApprove($body,$key,'fixture',time());
        $rev=(int)$state['revision']+1;
        $db->prepare('UPDATE library SET revision=?,draft=? WHERE id=1')->execute([$rev,encode($body)]);
        echo json_encode(['revision'=>$rev,'digest'=>m1Digest($db,library($db))]);
        """
        post2 = request2.replace("require 'index.php';", """
        $_SERVER['REQUEST_METHOD']='POST';
        $_SERVER['HTTP_ACCEPT']='application/json';
        $_POST=['csrf'=>$argv[2],'action'=>'publish','confirmed'=>'yes',
                'revision'=>$argv[4],'candidate'=>$argv[3],'m4_token'=>$argv[5] ?? ''];
        require 'index.php';
        """)

        def post_publish(candidate, revision):
            # As on the page: the preview first, then its confirmation.
            answer = json.loads(php2(post2, "daily", "test-only", candidate, str(revision)))
            if not answer.get('preview'):
                return answer
            check(not answer['ok'], 'published without a confirmation')
            return json.loads(php2(post2, "daily", "test-only", candidate, str(revision), answer['m4_token'] or '0'*48))

        def pub_state():
            with sqlite3.connect(private2 / "library.sqlite3") as db:
                row = db.execute("SELECT published FROM library WHERE id=1").fetchone()[0]
                pubs = db.execute("SELECT COUNT(*),COALESCE(MAX(revision),0) FROM publications").fetchone()
                logs = db.execute("SELECT COUNT(*) FROM m1_log WHERE event='library.publish'").fetchone()[0]
            db.close()
            return row, pubs, logs

        draft2 = json.loads(php2(set_draft, media_name, str(len(payload)), sha_a))
        check(draft2['revision'] == 2, 'media draft revision')
        check(post_publish(draft2['digest'], 2)['ok'], 'new media publication failed')
        with sqlite3.connect(private2 / "library.sqlite3") as db:
            published = json.loads(db.execute("SELECT published FROM library WHERE id=1").fetchone()[0])
            check(published['dailyDuas'][0]['recording']['sha256'] == sha_a, 'new reference lost digest')
        db.close()
        check(hashlib.sha256(media2.read_bytes()).hexdigest() == sha_a, 'publish rewrote media')
        stable = pub_state()
        media2.rename(media2.with_suffix('.partial'))
        missing = php2("""require_once 'storage.php'; $db=database();
            try {m1ValidateFiles(json_decode(library($db)['draft'],true)); echo 'accepted';}
            catch (InvalidArgumentException) {echo 'blocked';}""")
        check(missing == b'blocked', 'missing new media accepted')
        media2.write_bytes(payload[:20])
        truncated = php2("""require_once 'storage.php'; $db=database();
            try {m1ValidateFiles(json_decode(library($db)['draft'],true)); echo 'accepted';}
            catch (InvalidArgumentException) {echo 'blocked';}""")
        check(truncated == b'blocked', 'truncated new media accepted')
        media2.write_bytes(payload)
        media2.write_bytes(b"B" * len(payload))
        digest_changed = php2("require_once 'storage.php'; $db=database(); echo m1Digest($db,library($db));")
        rejected = post_publish(digest_changed, 2)
        check(not rejected['ok'], 'same-length changed content accepted')
        check(pub_state() == stable, 'failed media publication changed state')
        media2.write_bytes(payload)

        legacy = json.loads(php2(set_draft, media_name, str(len(payload)), ""))
        check(legacy['revision'] == 3, 'legacy draft revision')
        media2.write_bytes(b"B" * len(payload))
        rejected = post_publish(legacy['digest'], 3)
        check(not rejected['ok'], 'changed dependency after approval accepted')
        check(pub_state() == stable, 'stale media approval changed state')
        media2.write_bytes(payload)
        check(post_publish(legacy['digest'], 3)['ok'], 'compatible legacy publication failed')
        with sqlite3.connect(private2 / "library.sqlite3") as db:
            legacy_published = json.loads(db.execute("SELECT published FROM library WHERE id=1").fetchone()[0])
            check(legacy_published['dailyDuas'][0]['recording'] == {'file': media_name, 'bytes': len(payload)},
                  'legacy publication reference changed')
        db.close()
        served = php2("""$_SERVER['REQUEST_METHOD']='GET'; $_GET=['library_media'=>$argv[1]]; require 'index.php';""",
                      media_name)
        check(served == payload, 'compatible legacy media not served')
        stored = json.loads(php2("""require_once 'storage.php';
            if (!defined('MAX_STORY_BYTES')) define('MAX_STORY_BYTES', 1536 * 1024 * 1024);
            require_once 'library-media.php';
            $tmp=tempnam(sys_get_temp_dir(),'mp3');
            file_put_contents($tmp,str_repeat("\\xFF\\xFB\\x90\\x64",1024));
            $r=storeLibraryMedia($tmp,'audio',false);
            if (!isset($r['sha256']) || !hash_equals($r['sha256'],hash_file('sha256',storage().'/library-media/'.$r['file']))) exit(2);
            echo json_encode($r);"""))
        check(len(stored['sha256']) == 64 and (private2 / "library-media" / stored['file']).is_file(),
              'new upload reference lacks explicit sha256')

        # M1-REV-03/04: representative synthetic fixture before backup, including Academy media,
        # relationships, queued/failed jobs, retained history and owner account.
        acad_dir = private2 / "academy-media"
        lesson_file = acad_dir / "lessons" / "synthetic-lesson.bin"
        lesson_bytes = b"C" * 3000
        lesson_file.parent.mkdir(parents=True, exist_ok=True)
        lesson_file.write_bytes(lesson_bytes)
        lesson_sha = hashlib.sha256(lesson_bytes).hexdigest()
        variant_file = acad_dir / "variants" / "synthetic-variant.bin"
        variant_bytes = b"D" * 2500
        variant_file.parent.mkdir(parents=True, exist_ok=True)
        variant_file.write_bytes(variant_bytes)
        variant_sha = hashlib.sha256(variant_bytes).hexdigest()
        (private2 / "library-media" / "incomplete.partial").write_bytes(b"partial")
        now = int(time.time())
        with sqlite3.connect(private2 / "library.sqlite3") as db:
            db.executescript("""
            CREATE TABLE IF NOT EXISTS academy_media(id TEXT PRIMARY KEY,file TEXT,sha256 TEXT);
            CREATE TABLE IF NOT EXISTS academy_media_variants(media_id TEXT PRIMARY KEY,path TEXT,sha256 TEXT);
            CREATE TABLE IF NOT EXISTS academy_relationships(from_id TEXT,target_type TEXT,target_ref TEXT);
            INSERT OR REPLACE INTO academy_media VALUES('r02-slot','lessons/synthetic-lesson.bin','%s');
            INSERT OR REPLACE INTO academy_media_variants VALUES('r02-slot','variants/synthetic-variant.bin','%s');
            INSERT INTO academy_relationships VALUES('FND-AQD-01','test','fixture');
            """ % (lesson_sha, variant_sha))
            db.execute("""INSERT OR REPLACE INTO cloud_jobs(id,kind,status,payload,cursor_json,attempts,max_attempts,
                next_run_at,lease_owner,lease_until,last_error,created_at,updated_at,completed_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                ("cj_recovery_queued", "backup_db", "queued", '{"synthetic":true}', "{}", 0, 10, now, "", 0, "", now, now, 0))
            db.execute("""INSERT OR REPLACE INTO cloud_jobs(id,kind,status,payload,cursor_json,attempts,max_attempts,
                next_run_at,lease_owner,lease_until,last_error,created_at,updated_at,completed_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                ("cj_recovery_failed", "upload_manifest", "failed", '{"synthetic":true}', "{}", 3, 3, 0, "", 0,
                 "RuntimeException at fixture:1", now, now, 0))
            db.execute("""INSERT OR REPLACE INTO cloud_manifests(id,kind,source_path,source_name,source_mtime,
                size_plain,sha256_plain,size_cipher,drive_file_id,drive_parent_id,drive_path,status,protected,pinned,
                note,meta_json,created_at,updated_at,verified_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                ("cm_recovery", "backup_db", "library.sqlite3", "synthetic.sqlite3", now, len(payload), sha_a, 0, "",
                 "", "", "local_ready", 0, 0, "fixture", "{}", now, now, 0))
            db.commit()
            expected_log = db.execute("SELECT * FROM m1_log ORDER BY id").fetchall()
            expected_jobs = db.execute("SELECT id,status,last_error FROM cloud_jobs WHERE id LIKE 'cj_recovery_%' ORDER BY id").fetchall()
            expected_manifest = db.execute("SELECT id,status,sha256_plain FROM cloud_manifests WHERE id='cm_recovery'").fetchall()
            expected_academy = db.execute("SELECT id,file,sha256 FROM academy_media WHERE id='r02-slot'").fetchall()
            expected_variant = db.execute("SELECT media_id,path,sha256 FROM academy_media_variants WHERE media_id='r02-slot'").fetchall()
            expected_rel = db.execute("SELECT from_id,target_type,target_ref FROM academy_relationships").fetchall()
            expected_pubs = db.execute("SELECT revision,body FROM publications ORDER BY revision").fetchall()
            expected_users = db.execute("SELECT id,username,role,disabled FROM users ORDER BY id").fetchall()
            expected_library = db.execute("SELECT draft,published FROM library WHERE id=1").fetchone()
            backup = r02 / "backup"
            backup.mkdir(parents=True)
            snapshot = sqlite3.connect(backup / "snapshot.db")
            try:
                db.backup(snapshot)
            finally:
                snapshot.close()
        db.close()
        shutil.copytree(private2 / "library-media", backup / "library-media", ignore=shutil.ignore_patterns("*.partial"))
        shutil.copytree(acad_dir, backup / "academy-media", ignore=shutil.ignore_patterns("*.partial"))
        restored = r02 / "restore"
        shutil.copytree(backup, restored)
        with sqlite3.connect((restored / "snapshot.db").as_uri() + "?mode=ro", uri=True) as db:
            check(db.execute("PRAGMA integrity_check").fetchone() == ("ok",), 'R02 integrity')
            check(not db.execute("PRAGMA foreign_key_check").fetchall(), 'R02 relations')
            check(db.execute("SELECT * FROM m1_log ORDER BY id").fetchall() == expected_log, 'R02 audit mismatch')
            check(db.execute("SELECT id,status,last_error FROM cloud_jobs WHERE id LIKE 'cj_recovery_%' ORDER BY id").fetchall() == expected_jobs, 'R02 jobs mismatch')
            check(db.execute("SELECT id,status,sha256_plain FROM cloud_manifests WHERE id='cm_recovery'").fetchall() == expected_manifest, 'R02 manifest mismatch')
            check(db.execute("SELECT id,file,sha256 FROM academy_media WHERE id='r02-slot'").fetchall() == expected_academy, 'R02 academy media mismatch')
            check(db.execute("SELECT media_id,path,sha256 FROM academy_media_variants WHERE media_id='r02-slot'").fetchall() == expected_variant, 'R02 variant mismatch')
            check(db.execute("SELECT from_id,target_type,target_ref FROM academy_relationships").fetchall() == expected_rel, 'R02 relationships mismatch')
            check(db.execute("SELECT revision,body FROM publications ORDER BY revision").fetchall() == expected_pubs, 'R02 retained history mismatch')
            check(db.execute("SELECT id,username,role,disabled FROM users ORDER BY id").fetchall() == expected_users, 'R02 users mismatch')
            check(db.execute("SELECT draft,published FROM library WHERE id=1").fetchone() == expected_library, 'R02 library mismatch')
            check(db.execute("SELECT COUNT(*) FROM users WHERE role='owner' AND disabled=0").fetchone()[0] == 1,
                  'R02 sole owner')
        db.close()
        check(hashlib.sha256((restored / "library-media" / media_name).read_bytes()).hexdigest() == sha_a, 'R02 library media mismatch')
        check(hashlib.sha256((restored / "academy-media" / "lessons" / "synthetic-lesson.bin").read_bytes()).hexdigest() == lesson_sha,
              'R02 academy media mismatch')
        check(hashlib.sha256((restored / "academy-media" / "variants" / "synthetic-variant.bin").read_bytes()).hexdigest() == variant_sha,
              'R02 variant media mismatch')
        check(not list(restored.rglob("*.partial")), 'R02 incomplete transfer restored')

        # Recover into a disposable site and prove the sole owner can still publish.
        rec = r02 / "recovery"
        rec_admin = rec / "site" / "admin"
        shutil.copytree(admin2, rec_admin)
        rec_private = rec / ".madar-admin"
        rec_private.mkdir(parents=True)
        shutil.copy2(restored / "snapshot.db", rec_private / "library.sqlite3")
        shutil.copytree(restored / "library-media", rec_private / "library-media")
        shutil.copytree(restored / "academy-media", rec_private / "academy-media")
        rec_plan = json.loads(subprocess.check_output(["php", "-d", "log_errors=1", "-r", """
        require_once 'storage.php';
        require_once 'episode-texts.php';
        require_once 'account.php';
        require 'governance.php';
        $db=database();
        $owner=userById($db,1);
        if (!$owner || $owner['role']!=='owner' ||
            (int)$db->query("SELECT COUNT(*) FROM users WHERE role='owner' AND disabled=0")->fetchColumn()!==1) exit(2);
        mkdir(storage().'/sessions',0700);
        session_save_path(storage().'/sessions');
        session_name('MADARADMIN'); session_id('m1recoveryr02'); session_start();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'signed_at'=>time(),'seen_at'=>time(),
                   'mfa_at'=>time(),'csrf'=>'recovery-only'];
        session_write_close();
        $db->exec("UPDATE library SET revision=revision+1 WHERE id=1");
        $state=library($db);
        echo json_encode(['digest'=>m1Digest($db,$state),'revision'=>(int)$state['revision'],
            'before'=>(int)$db->query('SELECT COALESCE(MAX(revision),0) FROM publications')->fetchColumn(),
            'mfa'=>!empty($owner['totp_secret'])]);
        """], cwd=rec_admin, env=env2, stderr=subprocess.PIPE))
        check(rec_plan['mfa'] and rec_plan['before'] >= 3, 'recovered owner MFA/history')
        post_rec = """
        $_COOKIE['MADARADMIN']='m1recoveryr02';
        http_response_code(200);
        $_SERVER['REQUEST_METHOD']='POST';
        $_SERVER['REQUEST_URI']='/admin/';
        $_SERVER['SCRIPT_NAME']='/admin/index.php';
        $_SERVER['HTTP_ACCEPT']='application/json';
        $_GET=['section'=>'daily'];
        $_POST=['csrf'=>$argv[2],'action'=>'publish','confirmed'=>'yes','revision'=>$argv[4],'candidate'=>$argv[3],'m4_token'=>$argv[5] ?? ''];
        require 'index.php';
        """

        def recovered_publish(*token):
            return subprocess.run(["php", "-d", "log_errors=1", "-r", post_rec, "daily", "recovery-only",
                                   rec_plan['digest'], str(rec_plan['revision']), *token],
                                  cwd=rec_admin, env=env2, capture_output=True)

        # The preview first here too: a recovered site keeps the same gate.
        rec_asked = json.loads(recovered_publish().stdout)
        check(rec_asked.get('preview') and not rec_asked['ok'], 'recovered site published without a preview')
        rec_result = recovered_publish(rec_asked['m4_token'] or '0'*48)
        check(not rec_result.returncode and not rec_result.stderr and json.loads(rec_result.stdout)['ok'],
              'recovered sole owner could not publish')
        with sqlite3.connect(rec_private / "library.sqlite3") as db:
            check(db.execute("SELECT MAX(revision) FROM publications").fetchone()[0] == rec_plan['before'] + 1,
                  'recovered publication not recorded')
        db.close()
        with sqlite3.connect((restored / "snapshot.db").as_uri() + "?mode=ro", uri=True) as db:
            check(db.execute("SELECT COALESCE(MAX(revision),0) FROM publications").fetchone()[0] == rec_plan['before'],
                  'read-only restore fixture changed')
        db.close()
        elapsed = time.perf_counter() - started
        print(f"M1-R02 media, credential, worker and isolated recovery checks passed ({elapsed:.2f}s)")
        print('M1 assembled views, integrity and isolated restore passed')


if __name__ == "__main__":
    main()
