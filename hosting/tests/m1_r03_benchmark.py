"""Isolated R03 media delivery/digest benchmark. Uses a disposable prepared site, synthetic media and loopback only."""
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
SIZE_MB = int(sys.argv[1]) if len(sys.argv) > 1 else 32
SIZE = SIZE_MB * 1024 * 1024
NAME = "Library-" + "d" * 32 + ".mp3"


def main():
    with tempfile.TemporaryDirectory(prefix="madar-m1-r03-bench-") as tmp:
        root = Path(tmp)
        site = root / "site"
        admin = site / "admin"
        subprocess.run([sys.executable, str(ROOT / "hosting/prepare_admin.py"),
                        str(admin), str(root / "setup.txt")], check=True, stdout=subprocess.DEVNULL)
        private = root / ".madar-admin"
        media_dir = private / "library-media"
        media_dir.mkdir(parents=True, exist_ok=True)
        media = media_dir / NAME
        pattern = b"MadarR03SyntheticMedia-"
        data = (pattern * ((SIZE // len(pattern)) + 1))[:SIZE]
        media.write_bytes(data)
        sha = hashlib.sha256(data).hexdigest()
        # Age metadata before first cache warm so the second-resolution validity rule can trust the cache row.
        time.sleep(1.2)
        env = dict(os.environ, MADAR_M1="1", MADAR_M1_DUAL_REVIEW="0")
        ref = {"file": NAME, "bytes": SIZE, "sha256": sha}
        draft = json.dumps({"dailyDuas": [{"recording": ref} for _ in range(3)]}, separators=(",", ":"))
        published = json.dumps({"dailyDuas": [{"recording": ref} for _ in range(2)]}, separators=(",", ":"))
        subprocess.run(["php", "-d", "log_errors=1", "-r", """
        require_once 'storage.php'; require_once 'episode-texts.php'; require_once 'account.php'; require_once 'governance.php';
        $db=database(); usersTable($db); auditTable($db); m1Boot($db);
        $db->prepare('INSERT INTO library VALUES(1,?,1,?)')->execute([$argv[1],$argv[2]]);
        """, draft, published], cwd=admin, env=env, check=True)
        with sqlite3.connect(private / "library.sqlite3") as db:
            db.execute("UPDATE library SET published=? WHERE id=1", (published,))
            db.commit()
        db.close()

        def php(source, *args):
            result = subprocess.run(["php", "-d", "log_errors=1", "-r", source, *args], cwd=admin, env=env, capture_output=True)
            if result.returncode or result.stderr:
                raise RuntimeError((result.stderr or result.stdout).decode(errors="replace")[:500])
            return result.stdout

        valid = json.loads(php("""
        require_once 'storage.php'; require_once 'library-media.php';
        $db=database(); libraryMediaValidationStats(true);
        $path=storage().'/library-media/'.$argv[1];
        $ref=['file'=>$argv[1],'bytes'=>(int)$argv[2],'sha256'=>$argv[3]];
        $start=hrtime(true);
        for($i=0;$i<10;$i++){ if(!libraryMediaFileValid($ref,$path,$db,$argv[1])) exit(2); }
        $ms=(hrtime(true)-$start)/1e6;
        echo json_encode(['ms'=>$ms,'stats'=>libraryMediaValidationStats()]);
        """, NAME, str(SIZE), sha))
        with sqlite3.connect(private / "library.sqlite3") as db:
            if db.execute("SELECT COUNT(*) FROM sqlite_master WHERE name='m1_media_cache'").fetchone()[0]:
                db.execute("DELETE FROM m1_media_cache"); db.commit()
        db.close()
        digest = json.loads(php("""
        require_once 'storage.php'; require_once 'm1.php';
        $db=database(); libraryMediaValidationStats(true);
        $start=hrtime(true);
        for($i=0;$i<8;$i++){ $d=m1Digest($db,library($db)); }
        $ms=(hrtime(true)-$start)/1e6;
        echo json_encode(['ms'=>$ms,'stats'=>libraryMediaValidationStats(),'prefix'=>substr($d,0,8)]);
        """))

        sock = socket.socket(); sock.bind(("127.0.0.1", 0)); port = sock.getsockname()[1]; sock.close()
        server = subprocess.Popen(["php", "-d", "log_errors=1", "-S", f"127.0.0.1:{port}", "-t", str(site)],
                                  cwd=admin, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            for _ in range(50):
                try:
                    probe = socket.create_connection(("127.0.0.1", port), timeout=0.2); probe.close(); break
                except OSError:
                    time.sleep(0.1)

            def req(method, headers=None, name=NAME):
                conn = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
                conn.request(method, "/admin/?library_media=" + name, headers=headers or {})
                response = conn.getresponse(); body = response.read(); status = response.status
                conn.close()
                return status, len(body)

            # Warm the server code path without touching the valid media cache.
            req("GET", name="Library-invalid.mp3")
            def many(method, n, headers=None):
                values = []
                for _ in range(n):
                    t0 = time.perf_counter(); status, length = req(method, headers)
                    if status not in (200, 206): raise RuntimeError("unexpected HTTP status")
                    values.append((time.perf_counter() - t0) * 1000)
                return values

            ranges = many("GET", 4, {"Range": "bytes=0-1023"})
            heads = many("HEAD", 4)
            t0 = time.perf_counter(); status, length = req("GET"); get_ms = (time.perf_counter() - t0) * 1000
            if status != 200 or length != SIZE: raise RuntimeError("full GET mismatch")
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()
        print(json.dumps({
            "size_mb": SIZE_MB,
            "valid_10_ms": round(valid["ms"], 2),
            "valid_stats": valid["stats"],
            "digest_8_ms": round(digest["ms"], 2),
            "digest_stats": digest["stats"],
            "digest_prefix": digest["prefix"],
            "range_4_ms": [round(x, 2) for x in ranges],
            "head_4_ms": [round(x, 2) for x in heads],
            "get_ms": round(get_ms, 2),
        }))


if __name__ == "__main__":
    main()
