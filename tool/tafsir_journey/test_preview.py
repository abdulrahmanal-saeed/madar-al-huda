import json
import tempfile
import unittest
from hashlib import sha256
from http.server import ThreadingHTTPServer
from pathlib import Path
from threading import Thread
from urllib.error import HTTPError
from urllib.request import Request, urlopen

from tool.tafsir_journey.preview import handler_for, question_projection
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


    def test_title_index_is_limited_to_same_origin_and_omits_lesson_text(self):
        with tempfile.TemporaryDirectory() as work:
            title = {"ar": "الهداية والعبادة", "en": "Guidance and Worship"}
            units = {"QTJ-001": json.dumps({"title": title, "lessons": "draft text"}).encode()}
            handler = handler_for(Path(work), units)
            with ThreadingHTTPServer(("127.0.0.1", 0), handler) as server:
                origin = f"http://127.0.0.1:{server.server_port}"
                route = f"{origin}/__qtj_preview/titles.json"
                thread = Thread(target=server.serve_forever, daemon=True)
                thread.start()
                try:
                    with urlopen(Request(route, headers={"Origin": origin})) as response:
                        self.assertEqual(response.headers["Cache-Control"], "no-store")
                        self.assertEqual(json.load(response), {"version": 1, "titles": {"QTJ-001": title}})
                    with self.assertRaises(HTTPError) as failure:
                        urlopen(Request(route, headers={"Origin": "https://example.test"}))
                    self.assertEqual(failure.exception.code, 403)
                    failure.exception.close()
                finally:
                    server.shutdown()
                    thread.join()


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
