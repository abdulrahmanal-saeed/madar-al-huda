"""The production import pack builder, on runs made by the real match_book from invented editions."""
import json
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
sys.path.insert(0, str(HERE.parent / "collections"))
import make_import_pack as pack  # noqa: E402
import match_book as mb  # noqa: E402

PROV = {"sourceId": "sunnahsource", "author": "x", "editor": "x", "publisher": "x", "edition": "x", "year": "x", "numbering": "x", "url": "https://example.test/", "licence": "recorded approval: test",
        "dataVersion": "snapshot", "sha256": "a" * 64, "extractedAt": "2026-12-01", "redistribution": "allowed", "modification": "forbidden", "name": {"ar": "م", "en": "S"}}


def edition(book_id, n=3):
    return {"provenance": {"text": dict(PROV), "structure": dict(PROV)},
            "book": {"id": book_id, "title": {"ar": "كتاب", "en": book_id}, "author": {"ar": "", "en": ""}, "edition": "e", "sortOrder": 1},
            "chapters": [{"id": f"{book_id}-k1", "title": {"ar": "باب", "en": "K"}, "sortOrder": 1}],
            "entries": [{"number": str(i), "recordKey": f"t:{book_id}:{i}", "chapterId": f"{book_id}-k1", "order": i, "text": f"نص اختبار طويل بما يكفي رقم {i} {book_id}"} for i in range(1, n + 1)]}


class Pack(unittest.TestCase):
    def setUp(self):
        self.d = Path(tempfile.mkdtemp())

    def run_for(self, book_id, folder):
        path = self.d / f"{book_id}.json"
        path.write_text(json.dumps(edition(book_id), ensure_ascii=False), encoding="utf-8")
        self.assertEqual(mb.main(["build", "--edition", str(path), "--private-dir", str(folder), "--report-dir", str(self.d / "rep")]), 0)
        return sorted((folder / book_id).iterdir())[-1]

    def inputs(self):
        riyad = self.run_for("riyad-as-salihin", self.d / "riyad")
        self.run_for("bulugh-al-maram", self.d / "runs")
        nawawi = self.d / "nawawi.json"
        nawawi.write_text(json.dumps({"schemaVersion": 1, "items": [{"kind": "book", "operation": "upsert", "record": {"id": "nawawi-40", "title": {"ar": "ن", "en": "N"}, "author": {"ar": "", "en": ""}, "sortOrder": 1}}]}), encoding="utf-8")
        source = self.d / "nawawi.source.json"
        source.write_text(json.dumps({"id": "hadeethenc", "redistribution": "allowed", "modification": "forbidden", "version": "1"}), encoding="utf-8")
        return riyad, nawawi, source

    def test_the_pack_is_ordered_hashed_and_counts_what_it_holds(self):
        riyad, nawawi, source = self.inputs()
        out = self.d / "pack"
        plan = pack.build(self.d / "runs", riyad, nawawi, source, out, only=["bulugh"])
        self.assertEqual([f["book"] for f in plan["files"]][:2], ["nawawi-40", "riyad-as-salihin"])
        self.assertEqual(plan["files"][-1]["book"], "bulugh-al-maram")
        self.assertEqual(plan["expected"]["books"]["bulugh-al-maram"], {"appearances": 3, "chapters": 1})
        self.assertEqual(plan["expected"]["hadithRecords"], 6)
        self.assertEqual(set(plan["sources"]), {"hadeethenc", "sunnahsource"})
        sums = (out / "SHA256SUMS").read_text().splitlines()
        self.assertTrue(any("plan.json" in line for line in sums))
        for f in plan["files"]:
            self.assertEqual(pack.sha256(out / f["path"]), f["sha256"])

    def test_the_latest_run_is_used_and_a_changed_file_is_refused(self):
        riyad, nawawi, source = self.inputs()
        folder = self.d / "runs" / "bulugh-al-maram"
        first = sorted(folder.iterdir())[-1]
        (self.d / "bulugh-al-maram.json").write_text(json.dumps(edition("bulugh-al-maram", 4), ensure_ascii=False), encoding="utf-8")
        self.assertEqual(mb.main(["build", "--edition", str(self.d / "bulugh-al-maram.json"), "--ids", str(first), "--private-dir", str(self.d / "runs"),
                                  "--report-dir", str(self.d / "rep")]), 0)
        newest = sorted(folder.iterdir())[-1]
        self.assertNotEqual(first, newest)
        plan = pack.build(self.d / "runs", riyad, nawawi, source, self.d / "packA", only=["bulugh"])
        self.assertEqual(plan["expected"]["books"]["bulugh-al-maram"]["appearances"], 4)          # the latest run, not the first
        victim = next(newest.glob("*.import.*.json"))
        victim.write_bytes(victim.read_bytes() + b" ")
        with self.assertRaises(pack.PackError) as caught:
            pack.build(self.d / "runs", riyad, nawawi, source, self.d / "packB", only=["bulugh"])
        self.assertIn("SHA-256", str(caught.exception))

    def test_a_pack_is_never_built_over_another_and_hisn_is_refused(self):
        riyad, nawawi, source = self.inputs()
        out = self.d / "pack3"
        pack.build(self.d / "runs", riyad, nawawi, source, out, only=["bulugh"])
        with self.assertRaises(pack.PackError):
            pack.build(self.d / "runs", riyad, nawawi, source, out, only=["bulugh"])
        hisn_run = self.run_for("hisn-al-muslim", self.d / "hisn")
        with self.assertRaises(pack.PackError) as caught:
            pack.build(self.d / "runs", hisn_run, nawawi, source, self.d / "pack4", only=["bulugh"])
        self.assertIn("Hisn", str(caught.exception))


if __name__ == "__main__":
    unittest.main()
