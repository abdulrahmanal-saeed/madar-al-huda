"""Self-test of tool/check_private_content.py and tool/private_content_backup.py on a throw-away repository."""
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

TOOL = Path(__file__).resolve().parent


def git(repo, *args):
    subprocess.run(["git", "-C", str(repo), *args], check=True, capture_output=True)


class Guard(unittest.TestCase):
    def repo(self):
        repo = Path(tempfile.mkdtemp())
        git(repo, "init", "-q")
        (repo / "tool").mkdir()
        for name in ("check_private_content.py", "private_content_backup.py"):
            (repo / "tool" / name).write_text((TOOL / name).read_text(encoding="utf-8"), encoding="utf-8")
        (repo / ".gitignore").write_text("docs/content/hadith/_private/\n", encoding="utf-8")
        (repo / ".github/workflows").mkdir(parents=True)
        (repo / ".github/workflows/ci.yml").write_text("jobs:\n  a:\n    steps:\n      - name: x\n        run: echo hi\n", encoding="utf-8")
        return repo

    def check(self, repo):
        return subprocess.run([sys.executable, str(repo / "tool/check_private_content.py")], capture_output=True, text=True)

    def test_clean_repository_passes(self):
        repo = self.repo()
        git(repo, "add", "-A")
        self.assertEqual(self.check(repo).returncode, 0)

    def test_a_tracked_import_file_fails(self):
        repo = self.repo()
        folder = repo / "docs/content/hadith/riyad"
        folder.mkdir(parents=True)
        (folder / "riyad.import.001.json").write_text("{}", encoding="utf-8")
        git(repo, "add", "-A")
        result = self.check(repo)
        self.assertEqual(result.returncode, 1)
        self.assertIn("allow-list", result.stdout)

    def test_tracked_private_folder_fails_even_if_forced(self):
        repo = self.repo()
        (repo / "docs/content/hadith/_private").mkdir(parents=True)
        (repo / "docs/content/hadith/_private/x.txt").write_text("x", encoding="utf-8")
        git(repo, "add", "-f", "-A")
        self.assertEqual(self.check(repo).returncode, 1)

    def test_a_missing_gitignore_line_fails(self):
        repo = self.repo()
        (repo / ".gitignore").write_text("", encoding="utf-8")
        git(repo, "add", "-A")
        self.assertEqual(self.check(repo).returncode, 1)

    def test_artifact_upload_and_printing_fail(self):
        repo = self.repo()
        (repo / ".github/workflows/ci.yml").write_text(
            "jobs:\n  a:\n    steps:\n      - name: up\n        uses: actions/upload-artifact@v4\n        with:\n          path: docs/content/hadith/\n"
            "      - name: show\n        run: cat docs/content/hadith/x.import.json\n", encoding="utf-8")
        git(repo, "add", "-A")
        result = self.check(repo)
        self.assertEqual(result.returncode, 1)
        self.assertIn("uploads an artifact", result.stdout)
        self.assertIn("prints hadith content", result.stdout)

    def test_a_key_shaped_string_in_a_tracked_file_fails_without_printing_it(self):
        repo = self.repo()
        secret = "hapi_" + "0123456789abcdef" * 2
        (repo / "notes.txt").write_text("key: " + secret + "\n", encoding="utf-8")
        git(repo, "add", "-A")
        result = self.check(repo)
        self.assertEqual(result.returncode, 1)
        self.assertIn("notes.txt", result.stdout)
        self.assertNotIn(secret, result.stdout + result.stderr)
        self.assertNotIn("hapi_", result.stdout + result.stderr)

    def test_the_backup_refuses_a_tracked_destination_and_verifies_a_good_one(self):
        repo = self.repo()
        for rel in ("docs/content/hadith/nawawi40/nawawi40.import.json", "docs/content/hadith/nawawi40/nawawi40.source.json",
                    "docs/content/hadith/nawawi40/coverage_report.json", "docs/content/hadith/nawawi40/coverage_report.md"):
            (repo / rel).parent.mkdir(parents=True, exist_ok=True)
            (repo / rel).write_text("synthetic " + rel, encoding="utf-8")
        git(repo, "add", "-A")
        script = str(repo / "tool/private_content_backup.py")
        tracked = subprocess.run([sys.executable, script, "create", "--dest", str(repo / "backup")], capture_output=True, text=True)
        self.assertNotEqual(tracked.returncode, 0)
        outside = Path(tempfile.mkdtemp())
        self.assertEqual(subprocess.run([sys.executable, script, "create", "--dest", str(outside)], capture_output=True).returncode, 0)
        self.assertEqual(subprocess.run([sys.executable, script, "verify", "--dest", str(outside)], capture_output=True).returncode, 0)
        # A damaged copy is detected.
        copy = next(outside.rglob("nawawi40.import.json"))
        copy.write_text("changed", encoding="utf-8")
        self.assertNotEqual(subprocess.run([sys.executable, script, "verify", "--dest", str(outside)], capture_output=True).returncode, 0)


if __name__ == "__main__":
    unittest.main()
