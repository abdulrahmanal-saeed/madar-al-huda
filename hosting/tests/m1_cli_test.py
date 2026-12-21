"""Disposable CLI checks. No live database, media, users, or network."""
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import tempfile

HOSTING = Path(__file__).resolve().parents[1]


def run(*args, enabled=True):
    return subprocess.run(["php", *map(str, args)], capture_output=True, timeout=60,
                          env=dict(os.environ, MADAR_M1=str(int(enabled))))


def main():
    with tempfile.TemporaryDirectory(prefix="madar-writer-") as td:
        root = Path(td)
        tools = HOSTING / "tools"
        admin = root / "public_html" / "admin"
        admin.mkdir(parents=True)
        for source in (HOSTING / "admin").glob("*.php"):
            if source.name not in {"setup-config.php", "seed.php"}:
                shutil.copyfile(source, admin / source.name)
        private = root / ".madar-admin"
        private.mkdir()
        media = private / "academy-media"
        media.mkdir()
        path = private / "library.sqlite3"
        db = sqlite3.connect(path)
        try:
            cmd = [tools / "journeys-storage.php", "migrate", path]
            assert run(*cmd, enabled=False).returncode == 0
            assert not db.execute("SELECT 1 FROM sqlite_master WHERE name='m1_log'").fetchone()
            assert run(*cmd).returncode == 0
            assert db.execute("SELECT COUNT(*) FROM m1_log WHERE actor=0 AND event='cli.attempt.journeys.migrate'").fetchone()[0] == 1
            assert run(tools / "tafsir-journey-storage.php", "migrate", path).returncode == 0
            migration = [HOSTING / "academy-migrate.php", f"--db={path}"]
            preview = run(*migration)
            assert preview.returncode == 0
            token = json.loads(preview.stdout)["confirmation"]
            assert run(*migration, f"--apply={token}", f"--backup={root / 'before.sqlite'}").returncode == 0
            assert run(tools / "academy-media-gc.php", "--mode=restore", "--confirm=yes",
                       "--run=1", f"--media={media}", f"--db={path}").returncode == 0
            assert run(tools / "lessons-import.php", path, "private-marker", root / "missing").returncode == 1
            assert run(tools / "hadith-rebuild-derived.php", path).returncode == 0
            assert run(admin / "tafsir-register-cli.php", f"--release={root / 'missing'}").returncode == 1
            events = set(r[0] for r in db.execute("SELECT event FROM m1_log WHERE actor=0"))
            for op in ["qtj.migrate", "academy.migrate", "academy.gc.restore", "lessons.import", "hadith.rebuild", "tafsir.register"]:
                assert "cli.attempt." + op in events, op
            assert "private-marker" not in str(db.execute("SELECT * FROM m1_log").fetchall())

            # Run only the snapshot job, with no upload transport or real credentials.
            setup = """
            require $argv[1].'/storage.php';
            require $argv[1].'/cloud-admin.php';
            cloudSaveConfig(['account_email'=>'isolated@example.test']);
            cloudSaveOauth(['refresh_token'=>'synthetic']);
            cloudWrapDek('synthetic-worker-test-only');
            """
            assert run("-r", setup, admin).returncode == 0
            worker = ["-d", "disable_functions=curl_init", admin / "cloud-worker.php", "1", "10", "--schedule"]
            first = run(*worker)
            assert first.returncode == 0 and json.loads(first.stdout)["done"][0]["status"] == "done"
            trace = db.execute("SELECT trace FROM m1_log WHERE actor=0 AND event='cloud.worker'").fetchone()[0]
            recorded = set(r[0] for r in db.execute("SELECT event FROM m1_log WHERE trace=?", (trace,)))
            assert {"cloud_jobs.INSERT", "cloud_jobs.UPDATE", "cloud_manifests.INSERT"} <= recorded
            assert db.execute("SELECT kind,status FROM cloud_jobs WHERE status='queued'").fetchall() == [("upload_manifest", "queued")]

            # Simulate an unavailable audit sink. A CLI rollback must stop before DDL.
            db.execute("""CREATE TRIGGER refuse BEFORE INSERT ON m1_log
                          BEGIN SELECT RAISE(ABORT,'audit unavailable'); END""")
            db.commit()
            assert run(*worker).returncode != 0
            assert db.execute("SELECT status,attempts FROM cloud_jobs WHERE kind='upload_manifest'").fetchall() == [("queued", 0)]
            failed = run(tools / "journeys-storage.php", "rollback", path, "--confirm")
            assert failed.returncode != 0 and b"audit unavailable" in failed.stderr
            assert db.execute("SELECT COUNT(*) FROM journey_schema").fetchone()[0] == 1
            db.execute("DROP TRIGGER refuse")
            db.commit()
            # A second connection must roll back the changed row on outcome-log failure.
            code = """
            require $argv[1];
            $db = new PDO('sqlite:'.$argv[2], null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            m1CliWriter($db, 'journeys.migrate');
            $db->exec("CREATE TEMP TRIGGER refuse_result BEFORE INSERT ON m1_log
                       WHEN NEW.event='journey_schema.UPDATE'
                       BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
            $db->exec("UPDATE journey_schema SET applied_by='must-not-commit'");
            """
            failed = run("-d", "display_errors=stderr", "-r", code, admin / "m1.php", path)
            assert failed.returncode and b"audit unavailable" in failed.stderr
            assert not db.execute("SELECT 1 FROM journey_schema WHERE applied_by='must-not-commit'").fetchone()
        finally:
            db.close()
    print("CLI audit attempts and failure rollback passed")


if __name__ == "__main__":
    main()
