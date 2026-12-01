"""Self-test of tool/private_archive.py with invented files."""
import json
import subprocess
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path

TOOL = Path(__file__).resolve().parent / "private_archive.py"


def run(*args):
    return subprocess.run([sys.executable, str(TOOL), *args], capture_output=True, text=True)


class Archive(unittest.TestCase):
    def setUp(self):
        self.root = Path(tempfile.mkdtemp())
        self.src = self.root / "src"
        (self.src / "raw").mkdir(parents=True)
        (self.src / "raw" / "page-1.json").write_text('{"x": 1}', encoding="utf-8")
        (self.src / "checkpoint.json").write_text("{}", encoding="utf-8")
        self.dest = self.root / "dest"

    def test_create_and_verify_round_trip(self):
        r = run("create", "--dest", str(self.dest), "--group", f"one={self.src}")
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(run("verify", "--dest", str(self.dest)).returncode, 0)
        manifest = json.loads(next(self.dest.glob("MANIFEST-*.json")).read_text())
        self.assertEqual({e["path"] for e in manifest["groups"]["one"]["entries"]}, {"raw/page-1.json", "checkpoint.json"})

    def test_a_changed_archive_is_detected(self):
        run("create", "--dest", str(self.dest), "--group", f"one={self.src}")
        archive = next(self.dest.glob("one-*.zip"))
        archive.write_bytes(archive.read_bytes() + b"x")
        self.assertEqual(run("verify", "--dest", str(self.dest)).returncode, 2)

    def test_keys_and_env_files_are_never_archived(self):
        secret = "hapi_" + "0123456789abcdef" * 2
        (self.src / "notes.txt").write_text("k=" + secret, encoding="utf-8")
        r = run("create", "--dest", str(self.dest), "--group", f"one={self.src}")
        self.assertEqual(r.returncode, 2)
        self.assertNotIn(secret, r.stdout + r.stderr)
        (self.src / "notes.txt").unlink()
        (self.src / "sunnahsource.env").write_text("x=1", encoding="utf-8")
        self.assertEqual(run("create", "--dest", str(self.dest), "--group", f"one={self.src}").returncode, 2)

    def test_a_destination_inside_a_git_checkout_is_refused(self):
        repo = self.root / "repo"
        (repo / ".git").mkdir(parents=True)
        self.assertEqual(run("create", "--dest", str(repo / "backup"), "--group", f"one={self.src}").returncode, 2)

    def test_an_extra_file_in_the_archive_is_detected(self):
        run("create", "--dest", str(self.dest), "--group", f"one={self.src}")
        archive = next(self.dest.glob("one-*.zip"))
        with zipfile.ZipFile(archive, "a") as bundle:
            bundle.writestr("extra.txt", "x")
        self.assertEqual(run("verify", "--dest", str(self.dest)).returncode, 2)


if __name__ == "__main__":
    unittest.main()
