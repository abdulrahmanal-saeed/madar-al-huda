"""M1-R04 disabled/enabled-mode media validation cache regression and benchmarks.
Uses only a disposable prepared site, synthetic files and loopback HTTP.
"""
import hashlib
import http.client
import json
import os
from pathlib import Path
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
SIZE = 2 * 1024 * 1024
NAME = "Library-" + "1" * 32 + ".mp3"
LEGACY = "Library-" + "2" * 32 + ".mp3"


def check(ok, reason):
    if not ok:
        raise AssertionError(reason)


def main():
    with tempfile.TemporaryDirectory(prefix="madar-m1-r04-") as tmp:
        root = Path(tmp)
        site = root / "site"
        admin = site / "admin"
        subprocess.run([sys.executable, str(ROOT / "hosting/prepare_admin.py"),
                        str(admin), str(root / "setup.txt")], check=True, stdout=subprocess.DEVNULL)
        private = root / ".madar-admin"
        media_dir = private / "library-media"
        media_dir.mkdir(parents=True, exist_ok=True)
        new_path = media_dir / NAME
        legacy_path = media_dir / LEGACY
        pattern = b"MadarR04SyntheticMedia-"
        payload = (pattern * ((SIZE // len(pattern)) + 1))[:SIZE]
        assert len(payload) == SIZE
        legacy_payload = b"MadarR04LegacyMedia-" * 4096
        new_path.write_bytes(payload)
        legacy_path.write_bytes(legacy_payload)
        sha = hashlib.sha256(payload).hexdigest()
        legacy_sha = hashlib.sha256(legacy_payload).hexdigest()
        ref = {"file": NAME, "bytes": SIZE, "sha256": sha}
        legacy_ref = {"file": LEGACY, "bytes": len(legacy_payload)}
        body = json.dumps({"dailyDuas": [{"recording": ref}, {"recording": ref}]}, separators=(",", ":"))
        legacy_body = json.dumps({"dailyDuas": [{"recording": legacy_ref}]}, separators=(",", ":"))
        # Age synthetic files before cache validity checks. ctime/mtime are older than validation.
        time.sleep(1.2)
        env0 = dict(os.environ, MADAR_M1="0", MADAR_M1_DUAL_REVIEW="0")
        env1 = dict(os.environ, MADAR_M1="1", MADAR_M1_DUAL_REVIEW="0")
        php_setup = """
        require_once 'storage.php'; require_once 'episode-texts.php'; require_once 'account.php'; require 'governance.php';
        $db=database();
        $db->prepare('INSERT INTO library VALUES(1,?,1,?)')->execute([$argv[1],$argv[2]]);
        """
        subprocess.run(["php", "-d", "log_errors=1", "-r", php_setup, body, body], cwd=admin, env=env0, check=True)

        def php(env, source, *args):
            result = subprocess.run(["php", "-d", "log_errors=1", "-r", source, *args], cwd=admin, env=env, capture_output=True)
            check(not result.returncode and not result.stderr,
                  (result.stderr or result.stdout).decode(errors="replace")[:600])
            return result.stdout

        validate_source = """
        require_once 'storage.php'; require_once 'library-media.php';
        $db=database(); libraryMediaValidationStats(true);
        $t0=hrtime(true);
        $sha = $argv[3] === '' ? null : $argv[3];
        $ok = libraryMediaFileValid(['file'=>$argv[1],'bytes'=>(int)$argv[2],'sha256'=>$sha], storage().'/library-media/'.$argv[1], $db, $argv[1]);
        $ms=(hrtime(true)-$t0)/1e6;
        echo json_encode(['ok'=>$ok,'ms'=>$ms,'stats'=>libraryMediaValidationStats()]);
        """

        def validate(env, name=NAME, size=SIZE, digest=sha):
            return json.loads(php(env, validate_source, name, str(size), digest))

        def cache_rows():
            with sqlite3.connect(private / "library.sqlite3") as db:
                has = db.execute("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='m1_media_cache'").fetchone()[0]
                rows = db.execute("SELECT file,bytes,sha256,dev,ino,mtime,ctime,validated_at FROM m1_media_cache").fetchall() if has else []
            db.close()
            return has, rows

        # 1/5. M1 disabled creates the additive cache lazily and the next separate process hits it.
        has_before, _ = cache_rows()
        check(has_before == 0, 'cache table existed before first media validation')
        r1 = validate(env0)
        check(r1['ok'] and r1['stats']['hash_calls'] == 1 and r1['stats']['hash_bytes'] == SIZE,
              f"M1-disabled first request stats {r1['stats']}")
        has_after, rows = cache_rows()
        check(has_after == 1 and len(rows) == 1 and rows[0][1] == SIZE and rows[0][2] == sha,
              'M1-disabled lazy cache row missing')
        r2 = validate(env0)
        check(r2['ok'] and r2['stats']['hash_calls'] == 0 and r2['stats']['hash_bytes'] == 0 and
              r2['stats']['cache_hits'] == 1, f"M1-disabled second request stats {r2['stats']}")
        r2b = validate(env0)
        check(r2b['ok'] and r2b['stats']['hash_calls'] == 0 and r2b['stats']['cache_hits'] == 1,
              'M1-disabled repeated separate process rehashed')

        # 3. Disabled -> enabled transition reuses the trusted cache row; 2. enabled request is cached.
        r3 = validate(env1)
        check(r3['ok'] and r3['stats']['hash_calls'] == 0 and r3['stats']['cache_hits'] == 1,
              'disabled->enabled transition rehashed')
        r4 = validate(env1)
        check(r4['ok'] and r4['stats']['hash_calls'] == 0 and r4['stats']['cache_hits'] == 1,
              'M1-enabled repeated request rehashed')

        # 4. Enabled -> disabled transition continues using the cached verification.
        r5 = validate(env0)
        check(r5['ok'] and r5['stats']['hash_calls'] == 0 and r5['stats']['cache_hits'] == 1,
              'enabled->disabled transition rehashed')

        # Metadata-aging guard: validation must occur in a later second than the file metadata.
        with sqlite3.connect(private / "library.sqlite3") as db:
            mtime = db.execute("SELECT mtime FROM m1_media_cache WHERE file=?", (NAME,)).fetchone()[0]
            db.execute("UPDATE m1_media_cache SET validated_at=? WHERE file=?", (mtime, NAME))
            db.commit()
        db.close()
        r_guard = validate(env0)
        check(r_guard['ok'] and r_guard['stats']['hash_calls'] == 1, 'same-second cache guard did not rehash')
        r_after_guard = validate(env0)
        check(r_after_guard['ok'] and r_after_guard['stats']['hash_calls'] == 0,
              'cache did not recover after metadata aging')

        # Missing/unavailable cache table recovers by rehashing and recreating it.
        with sqlite3.connect(private / "library.sqlite3") as db:
            db.execute("DROP TABLE m1_media_cache")
            db.commit()
        db.close()
        r_recreate = validate(env0)
        check(r_recreate['ok'] and r_recreate['stats']['hash_calls'] == 1 and r_recreate['stats']['hash_bytes'] == SIZE,
              'dropped cache table did not recover')
        r_recreated_hit = validate(env0)
        check(r_recreated_hit['ok'] and r_recreated_hit['stats']['hash_calls'] == 0,
              'recreated cache table not used')

        # Failed cache access (read-only DB / no table) must fall back to full hashing, not break serving.
        fail_code = """
        require_once 'storage.php'; require_once 'library-media.php';
        $db=new PDO('sqlite:'.storage().'/cachefail.sqlite3',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA query_only=ON'); libraryMediaValidationStats(true);
        $ok=libraryMediaFileValid(['file'=>$argv[1],'bytes'=>(int)$argv[2],'sha256'=>$argv[3]], storage().'/library-media/'.$argv[1], $db, $argv[1]);
        echo json_encode(['ok'=>$ok,'stats'=>libraryMediaValidationStats()]);
        """
        r_fail = json.loads(php(env0, fail_code, NAME, str(SIZE), sha))
        check(r_fail['ok'] and r_fail['stats']['hash_calls'] == 1 and r_fail['stats']['hash_bytes'] == SIZE,
              'unavailable cache did not fall back to hashing')
        (private / "cachefail.sqlite3").unlink(missing_ok=True)

        # 7/8/9. New digest-bearing and same-length changed/missing media checks in disabled mode.
        changed = bytearray(payload); changed[12345] ^= 0xFF
        new_path.write_bytes(bytes(changed))
        bad = validate(env0)
        check(not bad['ok'] and bad['stats']['hash_calls'] == 1, 'same-length changed media accepted while M1 disabled')
        new_path.write_bytes(payload)
        restored = validate(env0)
        check(restored['ok'] and restored['stats']['hash_calls'] == 1, 'restored media rejected/reused stale hash')
        # A same-second rewrite is deliberately not cached until validation occurs in a later second.
        time.sleep(1.1)
        check(validate(env0)['ok'], 'restored media validation after metadata aging failed')
        check(validate(env0)['stats']['hash_calls'] == 0, 'restored media cache hit missing')
        partial = new_path.with_suffix(".partial")
        new_path.rename(partial)
        missing = validate(env0)
        check(not missing['ok'] and missing['stats']['hash_calls'] == 0, 'missing media accepted')
        partial.unlink(); new_path.write_bytes(payload)
        check(validate(env0)['ok'], 'media after missing recovery failed')
        # Legacy reference validation never creates a cache row or hashes in disabled mode.
        r_legacy = validate(env0, LEGACY, len(legacy_payload), '')
        check(r_legacy['ok'] and r_legacy['stats']['hash_calls'] == 0, 'legacy media hashed or rejected while M1 disabled')
        _, legacy_rows = cache_rows()
        check(not any(row[0] == LEGACY for row in legacy_rows), 'legacy reference wrote a cache row')

        # 10. Disabled-mode HTTP Range responses use the cache across separate PHP requests.
        # Prepare legacy-compatible publication body for direct serving? Keep new digest reference body.
        has_cache, _ = cache_rows()
        check(has_cache == 1, 'cache table missing before HTTP checks')
        sentinel = int(time.time()) + 86400
        with sqlite3.connect(private / "library.sqlite3") as db:
            db.execute("UPDATE m1_media_cache SET validated_at=? WHERE file=?", (sentinel, NAME))
            db.commit()
        db.close()
        sock = socket.socket(); sock.bind(("127.0.0.1", 0)); port = sock.getsockname()[1]; sock.close()
        server = subprocess.Popen(["php", "-d", "log_errors=1", "-S", f"127.0.0.1:{port}", "-t", str(site)],
                                  cwd=admin, env=env0, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            for _ in range(50):
                try:
                    p = socket.create_connection(("127.0.0.1", port), timeout=0.2); p.close(); break
                except OSError:
                    time.sleep(0.1)

            def get_range(start, length):
                conn = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
                conn.request("GET", "/admin/?library_media=" + NAME, headers={"Range": f"bytes={start}-{start + length - 1}"})
                resp = conn.getresponse(); data = resp.read(); status = resp.status; conn.close()
                return status, data

            # Warm PHP request compilation without touching valid media cache.
            warm = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
            warm.request("GET", "/admin/?library_media=Library-invalid.mp3")
            warm_resp = warm.getresponse(); warm_resp.read(); check(warm_resp.status == 404, 'warm-up status'); warm.close()
            t0 = time.perf_counter()
            for offset in [0, 4096, 65536, 4096]:
                status, data = get_range(offset, 512)
                check(status == 206 and data == payload[offset:offset + 512], 'disabled-mode Range response mismatch')
            range_ms = (time.perf_counter() - t0) * 1000
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()
        with sqlite3.connect(private / "library.sqlite3") as db:
            after_http = db.execute("SELECT validated_at FROM m1_media_cache WHERE file=?", (NAME,)).fetchone()[0]
        db.close()
        check(after_http == sentinel, 'disabled-mode HTTP requests rehashed cached media')

        # 12. Existing publication remains intact and validates after cache churn.
        with sqlite3.connect(private / "library.sqlite3") as db:
            published = db.execute("SELECT published FROM library WHERE id=1").fetchone()[0]
        db.close()
        check(published == body, 'existing publication changed during cache checks')
        check(json.loads(published)['dailyDuas'][0]['recording']['sha256'] == sha, 'publication SHA-256 changed')
        check(hashlib.sha256(new_path.read_bytes()).hexdigest() == sha, 'media bytes changed during checks')

        print(json.dumps({
            "status": "passed",
            "size_bytes": SIZE,
            "disabled_first": {"ms": round(r1['ms'], 2), **r1['stats']},
            "disabled_second": {"ms": round(r2['ms'], 2), **r2['stats']},
            "enabled_repeat": {"ms": round(r4['ms'], 2), **r4['stats']},
            "disabled_after_enabled": {"ms": round(r5['ms'], 2), **r5['stats']},
            "same_second_guard": {"ms": round(r_guard['ms'], 2), **r_guard['stats']},
            "cache_table_drop_recovery": {"ms": round(r_recreate['ms'], 2), **r_recreate['stats']},
            "failed_cache_access": {"ok": r_fail['ok'], **r_fail['stats']},
            "range_4_ms": round(range_ms, 2),
        }, ensure_ascii=False))


if __name__ == "__main__":
    main()
