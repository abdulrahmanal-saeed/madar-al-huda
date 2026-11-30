"""Tests for match_book.py and analyze_sources.py on synthetic files.

Run: python3 -I -m unittest -v test_match_book  (from this folder)
All hadith text below is invented placeholder wording.
"""
import csv
import io
import json
import tempfile
import unittest
from pathlib import Path

import analyze_sources
import match_book

HEADER = "# Translated Prophetic Hadiths\n# Last update: 2026-01-01 00:00:00 (v9.9.9)\n"


def write_csv(path, cols, rows):
    out = io.StringIO()
    w = csv.writer(out)
    w.writerow([HEADER.strip()])
    w.writerow(cols)
    for r in rows:
        w.writerow(r)
    path.write_text(out.getvalue(), encoding="utf-8")


AR_COLS = ["id", "title", "hadith_text", "explanation", "word_meanings", "benefits", "grade", "takhrij", "link"]
EN_COLS = ["id", "title", "hadith_text", "explanation", "benefits", "grade", "takhrij"]


class MatchBook(unittest.TestCase):
    def setUp(self):
        self.dir = Path(tempfile.mkdtemp())
        write_csv(self.dir / "ar.csv", AR_COLS, [
            ["1", "عنوان أول", "نصُّ حديثٍ تجريبي أول طويل بما يكفي للمقارنة", "شرح", "كلمة : معنى", "فائدة أ\nفائدة ب", "صحيح", "رواه مسلم", ""],
            ["2", "عنوان ثان", "نص تجريبي ثان يبدأ بنفس البداية تمامًا ثم يختلف في نهايته كثيرا", "شرح", "...", "فائدة", "حسن", "رواه أبو داود", ""],
            ["3", "عنوان ثالث", "نص تجريبي ثان يبدأ بنفس البداية تمامًا ثم يختلف في نهايته كثيرا مرة أخرى مع زيادة", "", "---", "", "صحيح", "متفق عليه", ""],
        ])
        write_csv(self.dir / "en.csv", EN_COLS, [
            ["1", "First", "First test hadith", "Explanation", "Benefit one", "Authentic", "Muslim"],
        ])
        self.edition = {
            "book": {"id": "test-book", "title": {"ar": "كتاب", "en": "Book"}, "edition": "Test edition 1", "expectedCount": 4, "sortOrder": 1},
            "source": {"name": "private test edition", "licence": "test"},
            "chapters": [{"id": "c1", "title": {"ar": "باب", "en": "Chapter"}, "sortOrder": 1}],
            "entries": [
                {"number": "1", "chapterId": "c1", "order": 1, "text": "نص حديث تجريبي أول طويل بما يكفي للمقارنة"},
                {"number": "2", "chapterId": "c1", "order": 2, "text": "نص تجريبي ثان يبدأ بنفس البداية تمامًا ثم ينتهي بشكل آخر"},
                {"number": "3", "chapterId": "c1", "order": 3, "text": "نص غير موجود في الملفات إطلاقا"},
                {"number": "4", "chapterId": "c1", "order": 4, "text": ""},
            ],
        }
        (self.dir / "edition.json").write_text(json.dumps(self.edition, ensure_ascii=False), encoding="utf-8")

    def run_match(self):
        match_book.main(["--edition", str(self.dir / "edition.json"), "--ar", str(self.dir / "ar.csv"), "--en", str(self.dir / "en.csv"),
                         "--private-dir", str(self.dir / "private"), "--report-dir", str(self.dir / "report")])
        report = json.loads((self.dir / "report" / "match_test-book.json").read_text(encoding="utf-8"))
        envelope = json.loads((self.dir / "private" / "test-book.import.001.json").read_text(encoding="utf-8"))
        return report, envelope

    def test_only_a_whole_text_match_is_linked(self):
        report, envelope = self.run_match()
        status = {r["number"]: r["status"] for r in report["results"]}
        # 1: equal once marks are ignored. 2: same opening only. 3: nothing. 4: empty.
        self.assertEqual(status, {"1": "matched", "2": "needs_matching", "3": "missing", "4": "missing"})
        hadiths = [i for i in envelope["items"] if i["kind"] == "hadith"]
        self.assertEqual([h["record"]["stableId"] for h in hadiths], ["hadeethenc:1"])
        self.assertEqual((report["matched"], report["needMatching"], report["missing"]), (1, 1, 2))

    def test_wording_is_copied_unchanged_and_order_comes_from_the_edition(self):
        _, envelope = self.run_match()
        record = envelope["items"][1]["record"]
        self.assertEqual(record["text"]["ar"], "نصُّ حديثٍ تجريبي أول طويل بما يكفي للمقارنة")
        self.assertEqual(record["text"]["en"], "First test hadith")
        entry = record["entries"][0]
        self.assertEqual((entry["bookId"], entry["number"], entry["order"], entry["chapterId"]), ("test-book", "1", 1, "c1"))
        self.assertEqual(envelope["items"][0]["record"]["expectedCount"], 4)

    def test_benefits_are_never_paired_by_count(self):
        _, envelope = self.run_match()
        benefits = envelope["items"][1]["record"]["benefits"]
        # Two Arabic lines and one English line: each is its own item.
        self.assertEqual(len(benefits), 3)
        self.assertTrue(all(not (b["text"]["ar"] and b["text"]["en"]) for b in benefits))

    def test_a_big_book_is_split_in_files_of_at_most_200_items(self):
        rows, entries = [], []
        for i in range(1, 451):
            text = f"نص تجريبي رقم {'س' * (i % 7 + 1)} {i} " + "كلمة " * 12
            rows.append([str(i), "t", text, "", "", "", "", "", ""])
            entries.append({"number": str(i), "chapterId": "c1", "order": i, "text": text})
        write_csv(self.dir / "ar.csv", AR_COLS, rows)
        write_csv(self.dir / "en.csv", EN_COLS, [])
        self.edition["entries"] = entries
        (self.dir / "edition.json").write_text(json.dumps(self.edition, ensure_ascii=False), encoding="utf-8")
        report, _ = self.run_match()
        files = sorted((self.dir / "private").glob("test-book.import.*.json"))
        self.assertEqual(report["importFiles"], len(files))
        self.assertEqual(len(files), 3)
        sizes = [len(json.loads(f.read_text(encoding="utf-8"))["items"]) for f in files]
        self.assertTrue(all(n <= 200 for n in sizes), sizes)
        self.assertEqual(sum(sizes), 451)
        first = json.loads(files[0].read_text(encoding="utf-8"))["items"][0]
        self.assertEqual(first["kind"], "book")

    def test_duplicate_text_needs_matching(self):
        write_csv(self.dir / "ar.csv", AR_COLS, [
            ["1", "a", "نص مكرر في ملفين", "", "", "", "", "", ""],
            ["2", "b", "نص مكرر في ملفين", "", "", "", "", "", ""],
        ])
        self.edition["entries"] = [{"number": "1", "chapterId": "c1", "order": 1, "text": "نص مكرر في ملفين"}]
        (self.dir / "edition.json").write_text(json.dumps(self.edition, ensure_ascii=False), encoding="utf-8")
        report, _ = self.run_match()
        self.assertEqual(report["results"][0]["status"], "needs_matching")

    def test_the_report_has_no_wording(self):
        self.run_match()
        text = (self.dir / "report" / "match_test-book.json").read_text(encoding="utf-8")
        self.assertNotIn("نص", text)


class Analyze(unittest.TestCase):
    def test_reports_are_aggregate_and_nothing_is_importable(self):
        d = Path(tempfile.mkdtemp())
        write_csv(d / "ar.csv", AR_COLS, [
            ["1", "t", "يقول الله تعالى كلام تجريبي", "هذا حديث قدسي", "", "", "صحيح", "متفق عليه", ""],
            ["2", "t", "نص آخر", "شرح", "", "", "حسن", "رواه مسلم", ""],
        ])
        write_csv(d / "en.csv", EN_COLS, [["1", "t", "x", "y", "", "g", "k"]])
        books = Path(analyze_sources.__file__).with_name("books.json")
        analyze_sources.main(["--ar", str(d / "ar.csv"), "--en", str(d / "en.csv"), "--out-dir", str(d / "out"), "--books", str(books)])
        report = json.loads((d / "out" / "coverage_qudsi.json").read_text(encoding="utf-8"))
        self.assertFalse(report["importable"])
        self.assertEqual(report["candidateIds"], [1])
        self.assertEqual(report["counts"]["matchedToEditionText"], 0)
        self.assertIsNone(report["expectedCount"])
        for name in ("coverage_summary.md", "structure_analysis.json", "coverage_riyad-as-salihin.md"):
            self.assertTrue((d / "out" / name).exists())
            self.assertNotIn("كلام تجريبي", (d / "out" / name).read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
