"""M1-R03 regression checks: media delivery/digest caching, cloud error presentation and cloud migration paths.
All content is synthetic and isolated in a disposable prepared site; no production paths or network beyond loopback.
"""
import concurrent.futures
import hashlib
import http.client
import json
import os
from pathlib import Path
import re
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.parse

ROOT = Path(__file__).resolve().parents[2]
SIZE = 8 * 1024 * 1024
NEW_NAME = "Library-" + "e" * 32 + ".mp3"
LEGACY_NAME = "Library-" + "f" * 32 + ".mp3"


def check(ok, reason):
    if not ok:
        raise AssertionError(reason)


def main():
    with tempfile.TemporaryDirectory(prefix="madar-m1-r03-") as tmp:
        root = Path(tmp)
        site = root / "site"
        admin = site / "admin"
        subprocess.run([sys.executable, str(ROOT / "hosting/prepare_admin.py"),
                        str(admin), str(root / "setup.txt")], check=True, stdout=subprocess.DEVNULL)
        private = root / ".madar-admin"
        env = dict(os.environ, MADAR_M1="1", MADAR_M1_DUAL_REVIEW="0")
        pattern = b"MadarR03SyntheticNewMedia-"
        payload = (pattern * ((SIZE // len(pattern)) + 1))[:SIZE]
        assert len(payload) == SIZE
        legacy_pattern = b"MadarR03LegacyMedia-"
        legacy_size = 2 * 1024 * 1024
        legacy_payload = (legacy_pattern * ((legacy_size // len(legacy_pattern)) + 1))[:legacy_size]
        sha = hashlib.sha256(payload).hexdigest()
        legacy_sha = hashlib.sha256(legacy_payload).hexdigest()
        media_dir = private / "library-media"
        media_dir.mkdir(parents=True, exist_ok=True)
        new_path = media_dir / NEW_NAME
        legacy_path = media_dir / LEGACY_NAME
        new_path.write_bytes(payload)
        legacy_path.write_bytes(legacy_payload)

        def php(source, *args):
            result = subprocess.run(["php", "-d", "log_errors=1", "-r", source, *args],
                                    cwd=admin, env=env, capture_output=True)
            check(not result.returncode and not result.stderr,
                  (result.stderr or result.stdout).decode(errors="replace")[:600])
            return result.stdout

        # Age media metadata before the first validation so the second-resolution cache can warm predictably.
        time.sleep(1.2)
        php("""
        require_once 'storage.php';
        require_once 'episode-texts.php';
        require_once 'account.php';
        require_once 'governance.php';
        require_once 'cloud-admin.php';
        $db = database();
        $db->prepare('INSERT INTO admin VALUES(1,?)')->execute([password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
        usersTable($db); auditTable($db); m1Boot($db);
        $db->exec("UPDATE users SET totp_secret='TESTONLY' WHERE id=1");
        $empty = encode(['dailyDuas' => []]);
        $db->prepare('INSERT INTO library VALUES(1,?,1,?)')->execute([$empty, $empty]);
        cloudEnsureTables($db);
        mkdir(storage().'/sessions', 0700);
        session_save_path(storage().'/sessions');
        session_name('MADARADMIN'); session_id('m1r03fixture'); session_start();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'signed_at'=>time(),'seen_at'=>time(),
                   'mfa_at'=>time(),'csrf'=>'test-only'];
        session_write_close();
        """)

        marker_hist = "SYNTHETIC_HIST_CLOUD_SECRET_R03"
        marker_spoof = "SYNTHETIC_SPOOF_SECRET_R03"
        marker_new = "SYNTHETIC_NEW_CLOUD_SECRET_R03"
        now = int(time.time())
        job_cols = ("INSERT INTO cloud_jobs(id,kind,status,payload,cursor_json,attempts,max_attempts,"
                    "next_run_at,lease_owner,lease_until,last_error,created_at,updated_at,completed_at) "
                    "VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        with sqlite3.connect(private / "library.sqlite3") as db:
            for row in [
                ("cj_hist_r03", "upload_manifest", "failed", "{}", "{}", 3, 3, 0, "", 0,
                 marker_hist + " token=synthetic-refresh-marker", now, now, 0),
                ("cj_known_r03", "upload_manifest", "failed", "{}", "{}", 3, 3, 0, "", 0,
                 "Google Drive is not connected", now, now, 0),
                ("cj_spoof_r03", "upload_manifest", "failed", "{}", "{}", 3, 3, 0, "", 0,
                 "RuntimeException at " + marker_spoof + ".php:99", now, now, 0),
            ]:
                db.execute(job_cols, row)
            db.commit()
        db.close()

        new_ref = {"file": NEW_NAME, "bytes": SIZE, "sha256": sha}
        legacy_ref = {"file": LEGACY_NAME, "bytes": len(legacy_payload)}
        body_new = json.dumps({"dailyDuas": [{"recording": new_ref}, {"recording": new_ref}]}, separators=(",", ":"))
        body_legacy = json.dumps({"dailyDuas": [{"recording": legacy_ref}, {"recording": legacy_ref}]}, separators=(",", ":"))
        body_empty = json.dumps({"dailyDuas": []}, separators=(",", ":"))

        def set_library(draft, published, revision):
            with sqlite3.connect(private / "library.sqlite3") as db:
                db.execute("UPDATE library SET draft=?, published=?, revision=? WHERE id=1", (draft, published, revision))
                db.commit()
            db.close()

        # New worker failure error must be class/location only, and historical rows must stay untouched.
        new_done = json.loads(php("""
        require_once 'storage.php';
        require_once 'cloud-backup.php';
        $db = database(); cloudEnsureTables($db); m1Boot($db);
        cloudEnqueue($db, 'SYNTHETIC_NEW_JOB_KIND_R03', []);
        echo json_encode(cloudWorkerTickUnlocked($db, 1));
        """))
        check(new_done and new_done[0]['status'] in ('retry', 'failed'), 'new cloud job failure fixture')
        check(marker_new not in json.dumps(new_done), 'new cloud job response leaked marker')
        with sqlite3.connect(private / "library.sqlite3") as db:
            new_row = db.execute("SELECT id,last_error FROM cloud_jobs WHERE kind='SYNTHETIC_NEW_JOB_KIND_R03'").fetchone()
            check(new_row and marker_new not in new_row[1] and
                  re.match(r"^RuntimeException at cloud-backup\.php:[0-9]+$", new_row[1]), 'new job error not class/location')
            check(db.execute("SELECT last_error FROM cloud_jobs WHERE id='cj_hist_r03'").fetchone()[0] ==
                  marker_hist + " token=synthetic-refresh-marker", 'historical error row changed')
        db.close()

        cloud_html = php("""
        $_COOKIE['MADARADMIN']='m1r03fixture';
        http_response_code(200);
        $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/admin/'; $_SERVER['SCRIPT_NAME']='/admin/index.php';
        $_GET=['section'=>'cloud'];
        require 'index.php';
        """)
        check(marker_hist.encode() not in cloud_html and marker_spoof.encode() not in cloud_html
              and marker_new.encode() not in cloud_html, 'historical/new cloud error marker leaked in cloud view')
        check('Google Drive'.encode() in cloud_html and 'فشل غير مصنّف'.encode() in cloud_html,
              'safe cloud labels missing from cloud view')
        overview = php("""
        require_once 'storage.php'; require_once 'cloud-admin.php';
        echo json_encode(cloudAdminOverview(database()), JSON_UNESCAPED_UNICODE);
        """)
        check(marker_hist.encode() not in overview and marker_spoof.encode() not in overview
              and marker_new.encode() not in overview, 'cloud overview response leaked marker')
        invalid_diag = php("""
        require_once 'storage.php'; require_once 'cloud-admin.php';
        echo cloudOauthDiagnostic('TEST', new InvalidArgumentException($argv[1]));
        """, marker_hist)
        check(marker_hist.encode() not in invalid_diag, 'InvalidArgumentException diagnostic leaked marker')

        # HTTP media delivery: new digest-bearing reference, ranges, HEAD, missing/replaced and legacy.
        set_library(body_new, body_new, 1)

        sock = socket.socket()
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
        sock.close()
        server = subprocess.Popen(["php", "-d", "log_errors=1", "-S", f"127.0.0.1:{port}", "-t", str(site)],
                                  cwd=admin, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            for _ in range(50):
                try:
                    probe = socket.create_connection(("127.0.0.1", port), timeout=0.2)
                    probe.close()
                    break
                except OSError:
                    time.sleep(0.1)

            def request(method, media_name, headers=None):
                conn = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
                target = "/admin/?library_media=" + media_name
                conn.request(method, target, headers=headers or {})
                response = conn.getresponse()
                body = response.read()
                result = (response.status, {k.lower(): v for k, v in response.getheaders()}, body)
                conn.close()
                return result

            t0 = time.perf_counter()
            status, headers, body = request("GET", NEW_NAME)
            first_get_ms = (time.perf_counter() - t0) * 1000
            check(status == 200 and body == payload, 'full GET mismatch')
            check(headers.get("content-type") == "audio/mpeg" and headers.get("accept-ranges") == "bytes" and
                  headers.get("cache-control") == "no-store" and headers.get("content-length") == str(SIZE),
                  'full GET headers')

            with sqlite3.connect(private / "library.sqlite3") as db:
                row = db.execute("SELECT bytes,sha256,validated_at FROM m1_media_cache WHERE file=?", (NEW_NAME,)).fetchone()
                check(row and row[0] == SIZE and row[1] == sha, 'media validation cache not populated')
                marker_ts = now + 86400
                db.execute("UPDATE m1_media_cache SET validated_at=? WHERE file=?", (marker_ts, NEW_NAME))
                db.commit()
            db.close()

            status, headers, body = request("HEAD", NEW_NAME)
            check(status == 200 and body == b"" and headers.get("content-length") == str(SIZE), 'HEAD mismatch')
            status, headers, body = request("GET", NEW_NAME, {"Range": "bytes=0-1023"})
            check(status == 206 and body == payload[:1024] and
                  headers.get("content-range") == f"bytes 0-1023/{SIZE}" and
                  headers.get("content-length") == "1024", 'prefix Range mismatch')
            status, headers, body = request("GET", NEW_NAME, {"Range": "bytes=-512"})
            check(status == 206 and body == payload[-512:] and
                  headers.get("content-range") == f"bytes {SIZE - 512}-{SIZE - 1}/{SIZE}", 'suffix Range mismatch')
            seek_start = 4 * 1024 * 1024
            t0 = time.perf_counter()
            for _ in range(4):
                status, headers, body = request("GET", NEW_NAME, {"Range": f"bytes={seek_start}-{seek_start + 255}"})
                check(status == 206 and body == payload[seek_start:seek_start + 256], 'repeated seek mismatch')
            repeated_seek_ms = (time.perf_counter() - t0) * 1000
            with sqlite3.connect(private / "library.sqlite3") as db:
                after_hits = db.execute("SELECT validated_at FROM m1_media_cache WHERE file=?", (NEW_NAME,)).fetchone()[0]
                check(after_hits == marker_ts, 'repeated HTTP requests rehashed media cache')
            db.close()
            status, headers, body = request("HEAD", NEW_NAME, {"Range": "bytes=0-1023"})
            check(status == 206 and body == b"" and headers.get("content-length") == "1024", 'HEAD range mismatch')
            for bad_range in ["bytes=999999999-", "bytes=20-10", "bytes=0-1,5-6"]:
                status, headers, body = request("GET", NEW_NAME, {"Range": bad_range})
                check(status == 416 and headers.get("content-range") == f"bytes */{SIZE}" and body == b"",
                      'invalid range response mismatch')

            partial = new_path.with_suffix(".partial")
            new_path.rename(partial)
            status, headers, body = request("GET", NEW_NAME)
            check(status == 404 and body == b"", 'missing media served')
            status, headers, body = request("HEAD", NEW_NAME)
            check(status == 404 and body == b"", 'missing HEAD served')
            partial.unlink()
            new_path.write_bytes(payload)
            changed = bytearray(payload)
            changed[1024] ^= 0xFF
            new_path.write_bytes(bytes(changed))
            status, headers, body = request("GET", NEW_NAME)
            check(status == 404 and body == b"", 'same-length changed media served')
            status, headers, body = request("HEAD", NEW_NAME)
            check(status == 404, 'same-length changed HEAD served')
            new_path.write_bytes(payload)
            status, headers, body = request("GET", NEW_NAME)
            check(status == 200 and body == payload, 'restored media not served')

            set_library(body_new, body_legacy, 2)
            status, headers, body = request("GET", LEGACY_NAME)
            check(status == 200 and body == legacy_payload, 'legacy media not served')
            status, headers, body = request("GET", LEGACY_NAME, {"Range": "bytes=-128"})
            check(status == 206 and body == legacy_payload[-128:], 'legacy range mismatch')
            legacy_stats = json.loads(php("""
            require_once 'storage.php'; require_once 'library-media.php';
            $db=database(); libraryMediaValidationStats(true);
            $path=storage().'/library-media/'.$argv[1];
            $ok=libraryMediaFileValid(['file'=>$argv[1],'bytes'=>(int)$argv[2]],$path,$db,$argv[1]);
            echo json_encode(['ok'=>$ok,'stats'=>libraryMediaValidationStats()]);
            """, LEGACY_NAME, str(len(legacy_payload))))
            check(legacy_stats['ok'] and legacy_stats['stats']['hash_calls'] == 0,
                  'legacy validation unexpectedly hashed')
            legacy_partial = legacy_path.with_suffix(".partial")
            legacy_path.rename(legacy_partial)
            status, headers, body = request("GET", LEGACY_NAME)
            check(status == 404, 'missing legacy media served')
            legacy_partial.unlink()
            legacy_path.write_bytes(legacy_payload)
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()

        # Digest caching: duplicate references and draft/published sharing one file hash once per request.
        multi_draft = json.dumps({"dailyDuas": [{"recording": new_ref} for _ in range(3)]}, separators=(",", ":"))
        multi_pub = json.dumps({"dailyDuas": [{"recording": new_ref} for _ in range(2)]}, separators=(",", ":"))
        set_library(multi_draft, multi_pub, 4)
        with sqlite3.connect(private / "library.sqlite3") as db:
            db.execute("DELETE FROM m1_media_cache")
            db.commit()
        db.close()
        # Ensure media metadata is older than validation time so the persistent row is trusted on the next request.
        time.sleep(1.2)
        digest_same_process = json.loads(php("""
        require_once 'storage.php'; require_once 'm1.php';
        $db=database(); libraryMediaValidationStats(true);
        $t0=hrtime(true); $d1=m1Digest($db,library($db)); $ms1=(hrtime(true)-$t0)/1e6; $s1=libraryMediaValidationStats();
        libraryMediaValidationStats(true);
        $t0=hrtime(true); $d2=m1Digest($db,library($db)); $ms2=(hrtime(true)-$t0)/1e6; $s2=libraryMediaValidationStats();
        echo json_encode(['d1'=>$d1,'d2'=>$d2,'ms1'=>$ms1,'ms2'=>$ms2,'s1'=>$s1,'s2'=>$s2]);
        """))
        check(digest_same_process['d1'] == digest_same_process['d2'], 'digest changed between calls')
        check(digest_same_process['s1']['hash_calls'] == 1 and digest_same_process['s1']['hash_bytes'] == SIZE,
              'digest hashed same media more than once')
        check(digest_same_process['s2']['hash_calls'] == 0, 'second digest in request rehashed media')
        digest_next_process = json.loads(php("""
        require_once 'storage.php'; require_once 'm1.php';
        $db=database(); libraryMediaValidationStats(true);
        $t0=hrtime(true); $d=m1Digest($db,library($db)); $ms=(hrtime(true)-$t0)/1e6;
        echo json_encode(['d'=>$d,'ms'=>$ms,'stats'=>libraryMediaValidationStats()]);
        """))
        check(digest_next_process['stats']['hash_calls'] == 0 and digest_next_process['stats']['cache_hits'] >= 1,
              'persistent media cache not reused across processes')

        # Missing and same-length corrupted media are rejected at validation; restore before publication tests.
        validate_body = json.dumps({"dailyDuas": [{"recording": new_ref}, {"recording": new_ref}]}, separators=(",", ":"))
        valid = php("""
        require_once 'storage.php'; require_once 'm1.php'; $db=database();
        try { m1ValidateFiles(json_decode($argv[1], true, 64, JSON_THROW_ON_ERROR), $db); echo 'ok'; }
        catch (InvalidArgumentException) { echo 'blocked'; }
        """, validate_body)
        check(valid == b"ok", 'valid media rejected')
        validation_partial = new_path.with_suffix(".partial")
        new_path.rename(validation_partial)
        missing = php("""
        require_once 'storage.php'; require_once 'm1.php'; $db=database();
        try { m1ValidateFiles(json_decode($argv[1], true, 64, JSON_THROW_ON_ERROR), $db); echo 'ok'; }
        catch (InvalidArgumentException) { echo 'blocked'; }
        """, validate_body)
        check(missing == b"blocked", 'missing media accepted in validation')
        validation_partial.unlink()
        new_path.write_bytes(bytes(changed))
        corrupted = php("""
        require_once 'storage.php'; require_once 'm1.php'; $db=database();
        try { m1ValidateFiles(json_decode($argv[1], true, 64, JSON_THROW_ON_ERROR), $db); echo 'ok'; }
        catch (InvalidArgumentException) { echo 'blocked'; }
        """, validate_body)
        check(corrupted == b"blocked", 'same-length corrupted media accepted in validation')
        new_path.write_bytes(payload)

        # Candidate binding and audit-failure rollback through m1Review.
        set_library(multi_draft, body_empty, 5)
        candidate = php("""
        require_once 'storage.php'; require_once 'm1.php'; $db=database();
        echo m1Digest($db, library($db));
        """).decode()
        check(len(candidate) == 64, 'candidate digest generation')
        new_path.write_bytes(bytes(changed))
        stale = php("""
        require_once 'storage.php'; require_once 'episode-texts.php'; require_once 'account.php'; require_once 'governance.php';
        $db=database();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'mfa_at'=>time(),'csrf'=>'test-only'];
        try { locked($db, fn()=>m1Review($db, 'daily', $argv[1], true)); echo 'ok'; }
        catch (Throwable $e) { echo 'blocked'; }
        """, candidate)
        check(stale == b"blocked", 'media change between candidate and review accepted')
        with sqlite3.connect(private / "library.sqlite3") as db:
            published_before = db.execute("SELECT published FROM library WHERE id=1").fetchone()[0]
            check(published_before == body_empty, 'stale review changed published library')
            publish_logs_before = db.execute("SELECT COUNT(*) FROM m1_log WHERE event='library.publish'").fetchone()[0]
        db.close()
        new_path.write_bytes(payload)
        time.sleep(1.1)
        candidate = php("""
        require_once 'storage.php'; require_once 'm1.php'; $db=database();
        echo m1Digest($db, library($db));
        """).decode()
        accepted = php("""
        require_once 'storage.php'; require_once 'episode-texts.php'; require_once 'account.php'; require_once 'governance.php';
        $db=database();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'mfa_at'=>time(),'csrf'=>'test-only'];
        try { locked($db, fn()=>m1Review($db, 'daily', $argv[1], true)); echo 'ok'; }
        catch (Throwable $e) { echo 'blocked'; }
        """, candidate)
        check(accepted == b"ok", 'sole owner valid media publication check failed')
        with sqlite3.connect(private / "library.sqlite3") as db:
            logs_after_ok = db.execute("SELECT COUNT(*) FROM m1_log WHERE event='library.publish'").fetchone()[0]
            check(logs_after_ok == publish_logs_before + 1, 'publish audit row missing')
        db.close()
        audit_failed = php("""
        require_once 'storage.php'; require_once 'episode-texts.php'; require_once 'account.php'; require_once 'governance.php';
        $db=database();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'mfa_at'=>time(),'csrf'=>'test-only'];
        $db->exec("CREATE TEMP TRIGGER fail_r03_audit BEFORE INSERT ON m1_log WHEN NEW.event='library.publish' BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
        try { locked($db, fn()=>m1Review($db, 'daily', $argv[1], true)); echo 'ok'; }
        catch (Throwable $e) { echo 'blocked'; }
        """, candidate)
        check(audit_failed == b"blocked", 'audit-failed publication was not rolled back')
        with sqlite3.connect(private / "library.sqlite3") as db:
            check(db.execute("SELECT COUNT(*) FROM m1_log WHERE event='library.publish'").fetchone()[0] == logs_after_ok,
                  'failed audit left publish log')
            check(db.execute("SELECT published FROM library WHERE id=1").fetchone()[0] == body_empty,
                  'failed audit changed published library')
        db.close()

        # Actual publisher path, including two concurrent attempts against one revision: exactly one wins.
        publisher = """
        require_once 'content.php'; require_once 'bulk.php'; require_once 'advanced.php'; require_once 'appearance.php';
        require_once 'sections.php'; require_once 'library-media.php'; require_once 'storage.php'; require_once 'stories.php';
        require_once 'apk-signature.php'; require_once 'releases.php'; require_once 'account.php'; require_once 'diff.php';
        require_once 'manage.php'; require_once 'governance.php'; require_once 'agent.php'; require_once 'catalog-admin.php';
        require_once 'fiqh-admin.php'; require_once 'fiqh-public.php'; require_once 'articles-public.php'; require_once 'fiqh-web.php';
        require_once 'hadith-admin.php'; require_once 'academy-admin.php'; require_once 'cloud-admin.php'; require_once 'tafsir-admin.php';
        require_once 'journeys-admin.php';
        $db=database();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'mfa_at'=>time(),'csrf'=>'test-only'];
        $_POST=['candidate'=>$argv[1],'revision'=>$argv[2],'confirmed'=>'yes'];
        // M4-09: each attempt confirms its own preview; only one may still win.
        $_POST['m4_token']=libraryM4Preview($db, userById($db, 1))['confirmation']['token'] ?? '';
        try { updateLibrary($db, 'publish', [], 'daily', '', userById($db, 1)); echo 'ok'; }
        catch (Throwable $e) { echo 'blocked'; }
        """
        jobs = [subprocess.Popen(["php", "-d", "log_errors=1", "-r", publisher, candidate, "5"],
                                 cwd=admin, env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
                for _ in range(2)]
        outcomes = []
        for job in jobs:
            out, err = job.communicate(timeout=60)
            outcomes.append(out.decode().strip())
        check(sorted(outcomes) == ["blocked", "ok"], f"concurrent publication outcome {outcomes}")
        with sqlite3.connect(private / "library.sqlite3") as db:
            check(db.execute("SELECT COUNT(*) FROM publications WHERE revision=5").fetchone()[0] == 1,
                  'concurrent publication history mismatch')
            check(db.execute("SELECT published FROM library WHERE id=1").fetchone()[0] == multi_draft,
                  'concurrent publication did not store candidate')
        db.close()

        # A publication reads the media it adds; media that is live and untouched is not read again, and a changed live file still
        # stops it. (Reading the whole library on each confirmation outlived the web server's time limit.)
        next_draft = json.dumps({"dailyDuas": [{"recording": new_ref}], "note": 1}, separators=(",", ":"))
        review_stats = """
        require_once 'storage.php'; require_once 'episode-texts.php'; require_once 'account.php'; require_once 'governance.php';
        $db=database();
        $_SESSION=['user'=>1,'generation'=>m1Epoch($db,1),'mfa_at'=>time(),'csrf'=>'test-only'];
        libraryMediaValidationStats(true);
        try { $db->exec('BEGIN IMMEDIATE'); m1Review($db, 'daily', $argv[1], true); $out='ok'; } catch (Throwable $e) { $out='blocked'; }
        $db->exec('ROLLBACK');
        echo json_encode(['out'=>$out,'hashed'=>libraryMediaValidationStats()['hash_calls']]);
        """
        digest_source = "require_once 'storage.php'; require_once 'm1.php'; $db=database(); echo m1Digest($db, library($db));"
        time.sleep(1.2)
        set_library(next_draft, body_empty, 6)
        added = json.loads(php(review_stats, php(digest_source).decode()))
        check(added == {'out': 'ok', 'hashed': 1}, f'added media not read in full once: {added}')
        set_library(next_draft, multi_draft, 7)
        live_digest = php(digest_source).decode()
        untouched = json.loads(php(review_stats, live_digest))
        check(untouched == {'out': 'ok', 'hashed': 0}, f'live untouched media read again: {untouched}')
        new_path.write_bytes(bytes(changed))
        tampered = json.loads(php(review_stats, live_digest))
        check(tampered['out'] == 'blocked' and tampered['hashed'] >= 1, f'changed live media accepted: {tampered}')
        new_path.write_bytes(payload)

        print(f"M1-R03 media/cloud checks passed (first_get_ms={first_get_ms:.1f}, repeated_seek_4_ms={repeated_seek_ms:.1f})")


if __name__ == "__main__":
    main()
