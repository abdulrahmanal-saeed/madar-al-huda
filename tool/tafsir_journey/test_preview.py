import json
import tempfile
import unittest
from hashlib import sha256
from pathlib import Path

from tool.tafsir_journey.preview import question_projection
from tool.tafsir_journey.stage_release import ROOT, mushaf_index, stage


class PreviewTests(unittest.TestCase):
    def test_preserves_source_options_and_the_key(self):
        question = {"id": "1", "original": "1. Question? A. First; B. Second. Answer B — reason.",
                    "answerSource": "Answer B — reason.", "answerOption": "B"}
        row = question_projection(question)
        self.assertEqual(row["prompt"], "1. Question?")
        self.assertEqual(row["options"][1]["text"], "Second.")
        self.assertEqual(row["answerSource"], question["answerSource"])

    def test_rejects_ambiguous_options(self):
        source = "Q1 | Question?\nA First\nA Repeated\nB Another\nKey B"
        self.assertIsNone(question_projection({"id": "Q1", "original": source,
                       "answerSource": "Key B", "answerOption": "B"}))


class ReleaseStagingTests(unittest.TestCase):
    def test_private_gate_never_creates_a_release_tree(self):
        with tempfile.TemporaryDirectory() as work:
            path = Path(work)
            (path / "release.json").write_text(json.dumps({
                "version": 1, "visibility": "private_staging",
                "importAllowed": False, "publishAllowed": False,
            }), encoding="utf-8")
            with self.assertRaisesRegex(ValueError, "separately approved"):
                stage(path, path / "public-preview", ROOT / "apps/mobile/assets/quran/metadata.xml")
            self.assertFalse((path / "public-preview").exists())

    def test_separately_approved_fixture_uses_exact_canonical_keys(self):
        with tempfile.TemporaryDirectory() as work:
            path = Path(work)
            metadata = ROOT / "apps/mobile/assets/quran/metadata.xml"
            keys = mushaf_index(metadata)["QTJ-001"]
            unit = {
                "version": 1, "id": "QTJ-001", "visibility": "published",
                "editorial": "approved", "rights": "cleared", "revision": "a" * 64,
                "verses": keys, "lessons": {
                    lang: {"text": "fixture", "verses": dict.fromkeys(keys, "fixture")}
                    for lang in ("ar", "en")
                },
            }
            raw = json.dumps(unit).encode()
            (path / "units").mkdir()
            (path / "units/QTJ-001.json").write_bytes(raw)
            (path / "release.json").write_text(json.dumps({
                "version": 1, "visibility": "published",
                "importAllowed": True, "publishAllowed": True, "editorial": "approved",
                "rights": "cleared", "units": {"QTJ-001": sha256(raw).hexdigest()},
            }), encoding="utf-8")
            self.assertEqual(stage(path, path / "local-stage", metadata), (1, 0))
            self.assertEqual((path / "local-stage/tafsir-journey-data/units/QTJ-001.json").read_bytes(), raw)

if __name__ == "__main__":
    unittest.main()
