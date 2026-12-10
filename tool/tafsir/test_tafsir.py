"""Tests for the tafsir data pipeline.

The suite builds its own small-but-complete source pair: all 6236 ayah keys,
grouped two at a time, with markup that exercises the sanitizer checks. It
never needs the real QUL files, so it runs anywhere.
"""

from __future__ import annotations

import gzip
import json
import shutil
import sqlite3
import tempfile
import unittest
from pathlib import Path

from .datasets import DATASETS_BY_ID, Dataset
from .release import build_release, verify_release, _gzip_bytes
from .sources import expected_keys, load_sources, surah_ayah_counts
from .validate import validate_dataset


def make_dataset(**overrides) -> Dataset:
    base = dict(
        id="test-tafsir",
        db_file="test.db",
        json_file="test.json",
        name_ar="تفسير اختبار",
        name_en="Test Tafsir",
        author_ar="مؤلف",
        author_en="Author",
        language="ar",
        language_name_ar="العربية",
        language_name_en="Arabic",
        direction="rtl",
        source="QUL",
        source_url="https://qul.tarteel.ai/resources/tafsir",
        resource_page="https://qul.tarteel.ai/resources/tafsir/1",
        qul_version="1",
        qul_updated="2025-01-01",
        qul_json_md5="0" * 32,
        work_ar="عمل",
        work_en="Work",
        edition_verified=False,
        edition_note="not verified in tests",
    )
    base.update(overrides)
    return Dataset(**base)


def group_of(key: str, counts: dict[int, int]) -> tuple[str, list[str]]:
    """Pair each ayah with the next one, never crossing a surah."""

    surah, ayah = (int(part) for part in key.split(":"))
    if ayah % 2 == 1:
        members = [key]
        # The next ayah of the same surah completes the pair when it exists.
        if ayah + 1 <= counts[surah]:
            members.append(f"{surah}:{ayah + 1}")
        return key, members
    return f"{surah}:{ayah - 1}", []


def write_source(folder: Path, dataset: Dataset, *, text=None, corrupt=None) -> None:
    keys = expected_keys()
    counts = {surah: count for surah, count in enumerate(surah_ayah_counts(), 1)}
    groups = {key: group_of(key, counts) for key in keys}
    document = {}
    rows = []
    for key in keys:
        head, members = groups[key]
        if head == key:
            body = text(key) if text else (
                f"<div class=ar lang=ar><p>تفسير {key}</p>"
                f"<h3>عنوان</h3></div>"
            )
            if corrupt == "unsafe" and key == "1:1":
                body += "<script>alert(1)</script>"
            if corrupt == "onclick" and key == "1:1":
                body += '<p onclick="alert(1)">x</p>'
            document[key] = {"text": body, "ayah_keys": members}
            rows.append(
                (key, key, members[0], members[-1], ",".join(members), body)
            )
        else:
            document[key] = head
            rows.append((key, head, "", "", "", ""))

    if corrupt == "missing":
        missing = rows.pop()
        document.pop(missing[0])
    if corrupt == "unresolved":
        rows = [
            (key, "9:9", from_, to, keys_, body)
            if key == "1:2"
            else (key, group, from_, to, keys_, body)
            for key, group, from_, to, keys_, body in rows
        ]
        document["1:2"] = "9:9"
    if corrupt == "cycle":
        rows = [
            (key, "1:2" if key == "1:1" else group, from_, to, keys_, body)
            for key, group, from_, to, keys_, body in rows
        ]
        document["1:1"] = "1:2"

    folder.mkdir(parents=True, exist_ok=True)
    connection = sqlite3.connect(folder / dataset.db_file)
    try:
        connection.execute(
            "CREATE TABLE tafsir (ayah_key TEXT, group_ayah_key TEXT, "
            "from_ayah TEXT, to_ayah TEXT, ayah_keys TEXT, text TEXT)"
        )
        connection.executemany("INSERT INTO tafsir VALUES (?, ?, ?, ?, ?, ?)", rows)
        connection.commit()
    finally:
        connection.close()

    raw = json.dumps(document, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
    if corrupt == "duplicate_json_key":
        raw = raw.replace(b'{"1:1":', b'{"1:1":"1:1","1:1":', 1)
    if corrupt == "bad_utf8":
        raw = raw.replace("تفسير".encode(), b"\xff\xfe", 1)
    (folder / dataset.json_file).write_bytes(raw)


class SourceTests(unittest.TestCase):
    def setUp(self) -> None:
        self.temporary = tempfile.TemporaryDirectory()
        self.root = Path(self.temporary.name)
        self.dataset = make_dataset()

    def tearDown(self) -> None:
        self.temporary.cleanup()

    def test_complete_pair_validates(self) -> None:
        write_source(self.root, self.dataset)
        result, source = validate_dataset(self.dataset, self.root)
        self.assertIsNotNone(source)
        failures = [f"{check.name}: {check.detail}" for check in result.failures]
        self.assertEqual(failures, [])
        self.assertEqual(result.facts["rows"], 6236)
        counts = surah_ayah_counts()
        expected_groups = sum((count + 1) // 2 for count in counts)
        self.assertEqual(result.facts["canonical_texts"], expected_groups)
        self.assertEqual(result.facts["reference_rows"], 6236 - expected_groups)

    def test_missing_ayah_fails(self) -> None:
        write_source(self.root, self.dataset, corrupt="missing")
        result, _ = validate_dataset(self.dataset, self.root)
        self.assertIn("verse_keys", {check.name for check in result.failures})

    def test_unresolved_reference_fails(self) -> None:
        write_source(self.root, self.dataset, corrupt="unresolved")
        result, _ = validate_dataset(self.dataset, self.root)
        self.assertIn("empty_text_references", {check.name for check in result.failures})

    def test_cycle_fails(self) -> None:
        write_source(self.root, self.dataset, corrupt="cycle")
        result, _ = validate_dataset(self.dataset, self.root)
        self.assertIn("circular_references", {check.name for check in result.failures})

    def test_duplicate_json_key_fails(self) -> None:
        write_source(self.root, self.dataset, corrupt="duplicate_json_key")
        result, source = validate_dataset(self.dataset, self.root)
        self.assertIsNone(source)
        self.assertIn("source", {check.name for check in result.failures})

    def test_invalid_utf8_fails(self) -> None:
        write_source(self.root, self.dataset, corrupt="bad_utf8")
        result, source = validate_dataset(self.dataset, self.root)
        self.assertIsNone(source)
        self.assertIn("UTF-8", result.failures[0].detail)

    def test_script_tag_fails(self) -> None:
        write_source(self.root, self.dataset, corrupt="unsafe")
        result, _ = validate_dataset(self.dataset, self.root)
        self.assertIn("html_tags", {check.name for check in result.failures})

    def test_event_handler_fails(self) -> None:
        write_source(self.root, self.dataset, corrupt="onclick")
        result, _ = validate_dataset(self.dataset, self.root)
        self.assertIn("html_attributes", {check.name for check in result.failures})

    def test_json_and_sqlite_text_must_agree(self) -> None:
        write_source(self.root, self.dataset)
        document = json.loads((self.root / self.dataset.json_file).read_text("utf-8"))
        document["1:1"]["text"] = "<p>different</p>"
        (self.root / self.dataset.json_file).write_text(
            json.dumps(document, ensure_ascii=False), encoding="utf-8"
        )
        result, _ = validate_dataset(self.dataset, self.root)
        self.assertIn("json_sqlite_text", {check.name for check in result.failures})


class ReleaseTests(unittest.TestCase):
    def setUp(self) -> None:
        self.temporary = tempfile.TemporaryDirectory()
        self.root = Path(self.temporary.name)
        self.dataset = make_dataset()
        self.source_dir = self.root / "source"
        write_source(self.source_dir, self.dataset)
        self.source = load_sources(self.dataset, self.source_dir)

    def tearDown(self) -> None:
        self.temporary.cleanup()

    def test_gzip_is_deterministic(self) -> None:
        once = _gzip_bytes(b"same bytes" * 100)
        twice = _gzip_bytes(b"same bytes" * 100)
        self.assertEqual(once, twice)
        self.assertEqual(gzip.decompress(once), b"same bytes" * 100)
        # The header carries no file name or time.
        self.assertEqual(once[3] & 0x08, 0)
        self.assertEqual(once[4:8], b"\x00\x00\x00\x00")

    def test_build_and_verify(self) -> None:
        output = self.root / "release"
        manifest = build_release(
            [self.source],
            output,
            version="9.9.9",
            base_url="https://example.test/tafsir-data",
            release_date="2026-01-01",
        )
        self.assertEqual(manifest["dataset_version"], "9.9.9")
        book = manifest["books"][0]
        self.assertEqual(book["id"], "test-tafsir")
        artifact = book["artifact"]
        self.assertRegex(
            book["download_url"],
            r"^https://example\.test/tafsir-data/test-tafsir/9\.9\.9/tafsir-[0-9a-f]{12}\.db\.gz$",
        )
        self.assertIn(artifact["sha256"][:12], book["download_url"])
        self.assertEqual(artifact["uncompressed_sha256"], self.source.db_sha256)
        self.assertGreater(artifact["bytes"], 0)
        data = output / "public_html" / "tafsir-data"
        self.assertTrue((data / artifact["path"]).is_file())
        self.assertTrue((data / "test-tafsir/9.9.9/metadata.json").is_file())
        self.assertTrue((data / ".htaccess").is_file())
        rules = (data / ".htaccess").read_text(encoding="utf-8")
        self.assertIn("Header unset Content-Encoding", rules)
        self.assertIn("application/gzip", rules)
        private = output / "private-import" / "test-tafsir-9.9.9.json.gz"
        self.assertTrue(private.is_file())
        self.assertEqual(verify_release(output), [])

    def test_build_is_reproducible_and_content_addressed(self) -> None:
        first = self.root / "release-a"
        second = self.root / "release-b"
        one = build_release([self.source], first, version="1.0.0")
        two = build_release([self.source], second, version="1.0.0")
        self.assertEqual(one["books"][0]["artifact"]["sha256"], two["books"][0]["artifact"]["sha256"])
        self.assertEqual(one["books"][0]["artifact"]["path"], two["books"][0]["artifact"]["path"])
        name = Path(one["books"][0]["artifact"]["path"]).name
        self.assertRegex(name, r"^tafsir-[0-9a-f]{12}\.db\.gz$")

    def test_manifest_carries_what_the_app_and_site_parse(self) -> None:
        output = self.root / "release"
        manifest = build_release([self.source], output, version="1.0.0")
        book = manifest["books"][0]
        for key in ("id", "name_ar", "name_en", "author_ar", "author_en",
                    "language", "direction", "version", "metadata_path",
                    "download_url", "artifact", "coverage", "order", "enabled"):
            self.assertIn(key, book)
        for key in ("path", "compression", "download_url", "bytes", "sha256",
                    "uncompressed_bytes", "uncompressed_sha256"):
            self.assertIn(key, book["artifact"])
        self.assertTrue(book["download_url"].startswith("https://"))
        self.assertEqual(book["artifact"]["compression"], "gzip")
        self.assertRegex(book["artifact"]["sha256"], r"^[0-9a-f]{64}$")

    def test_verify_detects_a_changed_artifact(self) -> None:
        output = self.root / "release"
        manifest = build_release([self.source], output, version="1.0.0")
        data = output / "public_html" / "tafsir-data"
        target = data / manifest["books"][0]["artifact"]["path"]
        target.write_bytes(target.read_bytes() + b"tampered")
        problems = verify_release(output, deep=False)
        self.assertTrue(any("size" in problem or "SHA-256" in problem for problem in problems))

    def test_build_refuses_to_publish_a_manifest_pointing_nowhere(self) -> None:
        output = self.root / "release"
        build_release([self.source], output, version="1.0.0")
        data = output / "public_html" / "tafsir-data"
        shutil.rmtree(data / "test-tafsir")
        problems = verify_release(output, deep=False)
        self.assertTrue(any("missing" in problem for problem in problems))

    def test_build_does_not_wipe_an_unrelated_folder(self) -> None:
        output = self.root / "precious"
        output.mkdir()
        (output / "keep.txt").write_text("do not delete", encoding="utf-8")
        with self.assertRaises(Exception) as caught:
            build_release([self.source], output, version="1.0.0")
        self.assertIn("refusing to replace", str(caught.exception))
        self.assertTrue((output / "keep.txt").is_file())


class DatasetRegistryTests(unittest.TestCase):
    def test_release_one_has_the_three_expected_ids(self) -> None:
        self.assertEqual(
            set(DATASETS_BY_ID), {"ar-ibn-kathir", "ar-al-tabari", "en-ibn-kathir"}
        )

    def test_every_dataset_names_its_source_and_language(self) -> None:
        for dataset in DATASETS_BY_ID.values():
            self.assertTrue(dataset.source_url.startswith("https://"))
            self.assertTrue(dataset.resource_page.startswith("https://"))
            self.assertIn(dataset.language, {"ar", "en"})
            self.assertIn(dataset.direction, {"rtl", "ltr"})
            metadata = dataset.metadata()
            self.assertIn("licence", metadata)
            self.assertIn("edition_verified", metadata)


if __name__ == "__main__":
    unittest.main()
