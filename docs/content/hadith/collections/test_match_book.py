"""Tests for match_book.py and analyze_sources.py on synthetic files.

Run: python3 -m unittest -v test_match_book  (from this folder)
All hadith text below is invented placeholder wording.
"""
import copy
import csv
import io
import json
import subprocess
import tempfile
import unittest
from pathlib import Path

import analyze_sources
import editorial_candidates as ec
import match_book as mb

HEADER = "# Translated Prophetic Hadiths (hadeethenc.com)\n# Last update: 2026-01-01 00:00:00 (v9.9.9)\n"
AR_COLS = ["id", "title", "hadith_text", "explanation", "word_meanings", "benefits", "grade", "takhrij", "link"]
EN_COLS = ["id", "title", "hadith_text", "explanation", "benefits", "grade", "takhrij"]


def write_csv(path, cols, rows):
    out = io.StringIO()
    w = csv.writer(out)
    w.writerow([HEADER.strip()])
    w.writerow(cols)
    for r in rows:
        w.writerow(r)
    path.write_text(out.getvalue(), encoding="utf-8")


def prov(source="test-edition", **extra):
    row = {"sourceId": source, "author": "مؤلف", "editor": "محقق", "publisher": "ناشر", "edition": "الأولى", "year": "2020",
           "numbering": "ترقيم الطبعة", "url": "https://example.test/book", "licence": "written approval (test)",
           "dataVersion": "1.0.0", "sha256": "a" * 64, "extractedAt": "2026-12-01", "redistribution": "allowed",
           "modification": "forbidden", "name": {"ar": "مصدر", "en": "Source"}}
    row.update(extra)
    return row


def edition(entries=None, chapters=None):
    return {
        "provenance": {"text": prov(), "structure": prov(), "translation": prov("test-translation")},
        "book": {"id": "test-book", "title": {"ar": "كتاب", "en": "Book"}, "author": {"ar": "مؤلف", "en": "Author"},
                 "edition": "طبعة الاختبار", "sortOrder": 1},
        "chapters": chapters or [
            {"id": "c1", "title": {"ar": "باب أول", "en": "One"}, "sortOrder": 1, "intro": {"ar": "مقدمة الباب الأول", "en": ""},
             "quranRefs": [{"surah": 2, "from": 255, "to": 255}]},
            {"id": "c1a", "title": {"ar": "فرع", "en": "Child"}, "sortOrder": 1, "parentId": "c1"},
            {"id": "c2", "title": {"ar": "باب ثان", "en": "Two"}, "sortOrder": 2},
        ],
        "entries": entries or [
            {"number": "1", "chapterId": "c1a", "order": 1, "text": "نصُّ حديثٍ تجريبي أول طويل بما يكفي"},
            {"number": "2", "chapterId": "c2", "order": 2, "text": "نص تجريبي ثان مختلف تماما عن غيره"},
        ],
    }


class Base(unittest.TestCase):
    def setUp(self):
        self.dir = Path(tempfile.mkdtemp())
        write_csv(self.dir / "ar.csv", AR_COLS, [
            ["1", "t1", "نصُّ حديثٍ تجريبي أول طويل بما يكفي", "شرح أول", "كلمة : معنى", "فائدة أ\nفائدة ب", "صحيح", "متفق عليه", ""],
            ["2", "t2", "نص تجريبي ثان مختلف تماما عن غيره", "شرح ثان", "...", "", "حسن", "رواه مسلم", ""],
        ])
        write_csv(self.dir / "en.csv", EN_COLS, [["1", "T1", "First test hadith", "Explanation one", "Benefit one", "Authentic", "Agreed upon"]])

    def build(self, ed, ar=True, expect=0):
        (self.dir / "ed.json").write_text(json.dumps(ed, ensure_ascii=False), encoding="utf-8")
        self.builds = getattr(self, "builds", 0) + 1
        self.private = self.dir / ("private" if self.builds == 1 else f"private-{self.builds}")       # a book is never rebuilt into a folder that holds an earlier run
        argv = ["build", "--edition", str(self.dir / "ed.json"), "--private-dir", str(self.private), "--report-dir", str(self.dir / "report")]
        if ar:
            argv += ["--ar", str(self.dir / "ar.csv"), "--en", str(self.dir / "en.csv")]
        self.assertEqual(mb.main(argv), expect)
        if expect:
            return None, None
        run = sorted((self.private / ed["book"]["id"]).iterdir())[-1]
        items = []
        for name in json.loads((run / "manifest.json").read_text())["importOrder"]:
            items += json.loads((run / name).read_text(encoding="utf-8"))["items"]
        report = json.loads((self.dir / "report" / f"match_{ed['book']['id']}.json").read_text(encoding="utf-8"))
        return items, report, run


class Structure(Base):
    def test_book_then_chapters_then_hadiths_in_order(self):
        items, report, _ = self.build(edition())
        kinds = [i["kind"] for i in items]
        self.assertEqual(kinds, ["book", "chapter", "chapter", "chapter", "hadith", "hadith"])
        chapters = [i["record"] for i in items if i["kind"] == "chapter"]
        # Parent first, its child right after it, then the next top-level chapter.
        self.assertEqual([c["id"] for c in chapters], ["c1", "c1a", "c2"])
        self.assertEqual(chapters[1]["parentId"], "c1")
        self.assertEqual(chapters[0]["intro"]["ar"], "مقدمة الباب الأول")
        self.assertEqual(chapters[0]["quranRefs"], [{"surah": 2, "from": 255, "to": 255}])
        self.assertEqual([c["sortOrder"] for c in chapters], [1, 1, 2])

    def test_every_reference_resolves(self):
        items, _, _ = self.build(edition())
        chapter_ids = {i["record"]["id"] for i in items if i["kind"] == "chapter"}
        for item in items:
            if item["kind"] == "hadith":
                for e in item["record"]["entries"]:
                    self.assertIn(e["chapterId"], chapter_ids)
                    self.assertEqual(e["bookId"], "test-book")

    def test_invalid_editions_write_nothing(self):
        cases = {
            "missing provenance": lambda e: e.pop("provenance"),
            "no editor": lambda e: e["provenance"]["text"].pop("editor"),
            "bad sha": lambda e: e["provenance"]["text"].update(sha256="xyz"),
            "source not cleared": lambda e: e["provenance"]["text"].update(redistribution="unknown"),
            "unknown chapter": lambda e: e["entries"][0].update(chapterId="nope"),
            "duplicate number": lambda e: e["entries"][1].update(number="1"),
            "duplicate order": lambda e: e["entries"][1].update(order=1),
            "parent missing": lambda e: e["chapters"][1].update(parentId="ghost"),
            "cycle": lambda e: (e["chapters"][0].update(parentId="c1a")),
            "bad quran ref": lambda e: e["chapters"][0].update(quranRefs=[{"surah": 200, "from": 1}]),
            "empty text": lambda e: e["entries"][0].update(text=" "),
            "bad book id": lambda e: e["book"].update(id="Bad Id"),
            "no edition name": lambda e: e["book"].update(edition=""),
        }
        for name, change in cases.items():
            with self.subTest(name):
                ed = edition()
                change(ed)
                shutil_rm(self.dir / "private")
                self.build(ed, expect=2)
                self.assertFalse((self.dir / "private").exists(), name)


def shutil_rm(path):
    import shutil
    shutil.rmtree(path, ignore_errors=True)


class Matching(Base):
    def status(self, text, **extra):
        ed = edition(entries=[dict({"number": "1", "chapterId": "c2", "order": 1, "text": text}, **extra)])
        items, report, _ = self.build(ed)
        return report["perEntry"][0], [i["record"] for i in items if i["kind"] == "hadith"][0]

    def test_exact_text_is_linked_and_completed(self):
        entry, record = self.status("نصُّ حديثٍ تجريبي أول طويل بما يكفي")
        self.assertEqual(entry["status"], "exact")
        self.assertEqual(record["stableId"], "hadeethenc:1")
        self.assertEqual(record["text"]["en"], "First test hadith")
        self.assertEqual(record["sources"], {"text": "test-edition", "translation": "hadeethenc", "explanation": "hadeethenc"})
        # Benefits: one item per line and per language, never paired by count.
        self.assertTrue(all(not (b["text"]["ar"] and b["text"]["en"]) for b in record["benefits"]))
        self.assertEqual(len(record["benefits"]), 3)

    def test_diacritics_only_is_formatting_and_not_linked(self):
        entry, record = self.status("نص حديث تجريبي أول طويل بما يكفي")
        self.assertEqual(entry["status"], "formatting_only")
        self.assertTrue(record["stableId"].startswith("mh:"))
        self.assertEqual(record["explanation"], {"ar": "", "en": ""})

    def test_taa_marbuta_and_haa_are_different_letters(self):
        # ة versus ه: a different text, so only "similar", never linked.
        entry, record = self.status("نصُّ حديثٍ تجريبيه أول طويله بما يكفي".replace("تجريبيه", "تجريبية"))
        self.assertNotEqual(entry["status"], "exact")
        entry2, _ = self.status("نصُّ حديثٍ تجريبي أول طويل بما يكفى")  # ى versus ي
        self.assertNotEqual(entry2["status"], "exact")
        self.assertEqual(entry2["status"], "similar")
        self.assertTrue(record["stableId"].startswith("mh:"))

    def test_same_opening_is_not_a_match(self):
        entry, _ = self.status("نصُّ حديثٍ تجريبي أول لكن نهايته مختلفة كليا")
        self.assertEqual(entry["status"], "missing")

    def test_identical_text_with_a_different_takhrij_needs_review(self):
        entry, record = self.status("نصُّ حديثٍ تجريبي أول طويل بما يكفي", takhrij={"ar": "رواه البخاري", "en": ""})
        self.assertEqual(entry["status"], "needs_review")
        self.assertTrue(record["stableId"].startswith("mh:"))
        self.assertEqual(record["takhrij"]["ar"], "رواه البخاري")  # the edition's own value, nothing from the other source
        self.assertEqual(record["explanation"]["ar"], "")

    def test_identical_text_with_a_different_narrator_needs_review(self):
        entry, _ = self.status("نصُّ حديثٍ تجريبي أول طويل بما يكفي", narrator={"ar": "راو غير مذكور"})
        self.assertEqual(entry["status"], "needs_review")

    def test_two_records_with_the_same_text_need_review(self):
        write_csv(self.dir / "ar.csv", AR_COLS, [
            ["1", "a", "نص مكرر عند الناشر", "", "", "", "", "", ""], ["2", "b", "نص مكرر عند الناشر", "", "", "", "", "", ""]])
        ed = edition(entries=[{"number": "1", "chapterId": "c2", "order": 1, "text": "نص مكرر عند الناشر"}])
        _, report, _ = self.build(ed)
        self.assertEqual(report["perEntry"][0]["status"], "needs_review")

    def test_without_the_publisher_files_nothing_is_linked(self):
        items, report, _ = self.build(edition(), ar=False)
        self.assertEqual(report["coverage"]["sharedWithHadeethenc"], 0)
        self.assertEqual(report["coverage"]["matching"]["missing"], 2)


class Repeats(Base):
    def test_one_narration_in_two_chapters_is_one_record_with_two_entries(self):
        same = "نص حديث يتكرر في بابين من الكتاب نفسه"
        ed = edition(entries=[
            {"number": "5", "chapterId": "c1a", "order": 5, "text": same, "narrator": {"ar": "راو"}},
            {"number": "9", "chapterId": "c2", "order": 9, "text": "نص آخر مختلف تماما هنا"},
            {"number": "77", "chapterId": "c2", "order": 77, "text": same, "narrator": {"ar": "راو"}},
        ])
        items, report, _ = self.build(ed)
        hadiths = [i["record"] for i in items if i["kind"] == "hadith"]
        self.assertEqual(len(hadiths), 2)
        repeated = hadiths[0]
        self.assertEqual([(e["number"], e["chapterId"], e["order"]) for e in repeated["entries"]], [("5", "c1a", 5), ("77", "c2", 77)])
        self.assertEqual({e["edition"] for e in repeated["entries"]}, {"طبعة الاختبار"})
        self.assertEqual(report["coverage"]["repeatedHadiths"], 1)
        self.assertEqual(report["coverage"]["appearancesOfRepeated"], 2)
        self.assertEqual(report["coverage"]["entries"], 3)
        # No stable id appears twice.
        ids = [h["stableId"] for h in hadiths]
        self.assertEqual(len(ids), len(set(ids)))

    def test_same_text_with_a_different_narrator_is_not_merged(self):
        same = "نص واحد برواة مختلفين في الكتاب"
        ed = edition(entries=[
            {"number": "1", "chapterId": "c2", "order": 1, "text": same, "narrator": {"ar": "راو أول"}},
            {"number": "2", "chapterId": "c2", "order": 2, "text": same, "narrator": {"ar": "راو ثان"}},
        ])
        items, _, _ = self.build(ed)
        self.assertEqual(len([i for i in items if i["kind"] == "hadith"]), 2)

    def test_a_group_of_different_narrations_needs_documented_verification(self):
        different = [
            {"number": "1", "chapterId": "c2", "order": 1, "text": "رواية أولى طويلة نسبيا", "groupId": "g1"},
            {"number": "2", "chapterId": "c2", "order": 2, "text": "رواية ثانية بلفظ آخر تماما", "groupId": "g1"},
        ]
        self.build(edition(entries=copy.deepcopy(different)), expect=2)                     # refused, nothing written
        for e in different:
            e["groupEvidence"] = "قارنها المراجع فلان بالنسخة المطبوعة (اختبار)"
        items, _, _ = self.build(edition(entries=different))
        self.assertEqual(len([i for i in items if i["kind"] == "hadith"]), 1)
        # A different narrator under the same text is also a different narration: the same rule.
        narr = [{"number": "1", "chapterId": "c2", "order": 1, "text": "نص واحد", "narrator": {"ar": "أ"}, "groupId": "g"},
                {"number": "2", "chapterId": "c2", "order": 2, "text": "نص واحد", "narrator": {"ar": "ب"}, "groupId": "g"}]
        self.build(edition(entries=narr), expect=2)

    def test_an_explicit_group_id_joins_appearances(self):
        ed = edition(entries=[
            {"number": "1", "chapterId": "c2", "order": 1, "text": "رواية أولى طويلة نسبيا", "groupId": "g1"},
            {"number": "2", "chapterId": "c2", "order": 2, "text": "رواية أولى طويلة نسبيا  ", "groupId": "g1"},
        ])
        items, _, _ = self.build(ed)
        hadiths = [i["record"] for i in items if i["kind"] == "hadith"]
        self.assertEqual(len(hadiths), 1)
        self.assertEqual(len(hadiths[0]["entries"]), 2)


class Appearances(Base):
    def test_repeated_narrations_keep_every_appearances_benefits_and_words(self):
        same = "نص حديث يتكرر ومعه فوائد مختلفة لكل باب"
        ed = edition(entries=[
            {"number": "1", "chapterId": "c1a", "order": 1, "text": same, "benefits": [{"ar": "فائدة الباب الأول", "en": ""}], "words": [{"word": "كلمة", "meaning": {"ar": "معنى", "en": ""}}]},
            {"number": "2", "chapterId": "c2", "order": 2, "text": same, "benefits": [{"ar": "فائدة الباب الثاني", "en": ""}, {"ar": "فائدة الباب الأول", "en": ""}]},
        ])
        items, _, _ = self.build(ed)
        record = [i["record"] for i in items if i["kind"] == "hadith"][0]
        self.assertEqual([b["text"]["ar"] for b in record["benefits"]], ["فائدة الباب الأول", "فائدة الباب الثاني"])
        self.assertEqual(len(record["words"]), 1)
        self.assertEqual(len(record["entries"]), 2)

    def test_same_quoted_words_in_different_surroundings_are_listed_not_grouped(self):
        matn = "نص حديث يتكرر بصياغة مختلفة حوله"
        ed = edition(entries=[
            {"number": "1", "chapterId": "c1a", "order": 1, "text": "وعن أنس رضي الله عنه: «" + matn + "». رواه مسلم.", "matchText": matn},
            {"number": "2", "chapterId": "c2", "order": 2, "text": "عن أنس قال: «" + matn + "». متفق عليه.", "matchText": matn},
        ])
        items, report, _ = self.build(ed)
        self.assertEqual(len([i for i in items if i["kind"] == "hadith"]), 2)
        self.assertEqual(report["coverage"]["repeatCandidates"], [["1", "2"]])
        self.assertEqual(report["coverage"]["repeatedHadiths"], 0)

    def test_the_editor_note_travels(self):
        ed = edition(entries=[{"number": "1", "chapterId": "c2", "order": 1, "text": "نص بملاحظة تحريرية", "editorNote": {"ar": "ملاحظة", "en": "Note"}}])
        items, _, _ = self.build(ed)
        record = [i["record"] for i in items if i["kind"] == "hadith"][0]
        self.assertEqual(record["editorNote"], {"ar": "ملاحظة", "en": "Note"})

    def test_quoted_words_alone_give_a_candidate_never_a_link(self):
        matn = "نصُّ حديثٍ تجريبي أول طويل بما يكفي"
        ed = edition(entries=[{"number": "1", "chapterId": "c2", "order": 1, "text": "وعن أبي هريرة رضي الله عنه قال: «" + matn + "». رواه مسلم.", "matchText": matn}])
        items, report, _ = self.build(ed)
        entry = report["perEntry"][0]
        self.assertEqual(entry["status"], "needs_review")
        self.assertEqual(entry["candidateId"], "1")
        record = [i["record"] for i in items if i["kind"] == "hadith"][0]
        self.assertTrue(record["stableId"].startswith("mh:"))


class ReportGuard(Base):
    def test_a_chapter_named_like_the_book_is_not_wording(self):
        ed = edition(chapters=[{"id": "all", "title": {"ar": "كتاب", "en": "Test Book Title Long"}, "sortOrder": 1}],
                     entries=[{"number": "1", "chapterId": "all", "order": 1, "text": "نص تجريبي طويل بما يكفي للمقارنة"}])
        ed["book"]["title"]["en"] = "Test Book Title Long"
        self.build(ed, ar=False)

    def test_a_common_word_as_a_chapter_title_is_not_a_leak_but_a_whole_value_is(self):
        ed = edition(chapters=[{"id": "intro", "title": {"ar": "مقدمة الكتاب", "en": "Introduction"}, "sortOrder": 1}],
                     entries=[{"number": "1", "chapterId": "intro", "order": 1, "text": "نص تجريبي طويل بما يكفي للمقارنة"}])
        mb.assert_no_wording('{"chaptersWithIntro": 0}', ed)
        with self.assertRaises(mb.EditionError):
            mb.assert_no_wording('{"title": "Introduction"}', ed)

    def test_real_wording_in_a_report_is_still_refused(self):
        with self.assertRaises(mb.EditionError):
            mb.assert_no_wording("... نص تجريبي طويل بما يكفي للمقارنة ...", edition(entries=[{"number": "1", "chapterId": "c2", "order": 1, "text": "نص تجريبي طويل بما يكفي للمقارنة"}]))


class ChapterOrder(Base):
    def test_children_may_reuse_the_numbers_of_other_chapters_but_top_level_may_not(self):
        chapters = [
            {"id": "k1", "title": {"ar": "كتاب", "en": ""}, "sortOrder": 1},
            {"id": "k1-b1", "parentId": "k1", "title": {"ar": "باب", "en": ""}, "sortOrder": 1},
            {"id": "k1-b2", "parentId": "k1", "title": {"ar": "باب 2", "en": ""}, "sortOrder": 2},
            {"id": "k2", "title": {"ar": "كتاب 2", "en": ""}, "sortOrder": 2},
            {"id": "k2-b1", "parentId": "k2", "title": {"ar": "باب", "en": ""}, "sortOrder": 1},
        ]
        entries = [{"number": "1", "chapterId": "k1-b1", "order": 1, "text": "نص تجريبي طويل بما يكفي"}]
        self.assertEqual(mb.validate_edition(edition(chapters=chapters, entries=entries)), [])
        chapters[3]["sortOrder"] = 1
        errors = mb.validate_edition(edition(chapters=chapters, entries=entries))
        self.assertEqual(len(errors), 1)
        self.assertIn("unique among the top-level", errors[0])


class PermanentIdentity(Base):
    """The source's own record key decides a record's stable id; the displayed number is only a label that, once shown, stays."""

    def keyed(self, numbers, texts=None):
        texts = texts or {}
        return edition(entries=[{"number": n, "recordKey": f"src:book:{k}", "chapterId": "c2", "order": i, "text": texts.get(k, f"نص تجريبي مستقل رقم {k} بكلمات كافية")}
                                for i, (k, n) in enumerate(numbers, start=1)])

    def build_with(self, ed, ids=None, expect=0, tag="x"):
        (self.dir / "ed.json").write_text(json.dumps(ed, ensure_ascii=False), encoding="utf-8")
        self.n = getattr(self, "n", 0) + 1
        private = self.dir / f"p{self.n}"
        argv = ["build", "--edition", str(self.dir / "ed.json"), "--private-dir", str(private), "--report-dir", str(self.dir / f"r{self.n}")]
        if ids:
            argv += ["--ids", str(ids)]
        self.assertEqual(mb.main(argv), expect)
        if expect:
            return None, None
        run = sorted((private / ed["book"]["id"]).iterdir())[-1]
        items = []
        for name in json.loads((run / "manifest.json").read_text())["importOrder"]:
            items += json.loads((run / name).read_text(encoding="utf-8"))["items"]
        report = json.loads((self.dir / f"r{self.n}" / "match_test-book.json").read_text(encoding="utf-8"))
        return {i["record"]["entries"][0]["number"]: i["record"] for i in items if i["kind"] == "hadith"}, (run, report)

    def test_ids_come_from_the_record_key_not_the_displayed_number(self):
        records, (run, _) = self.build_with(self.keyed([("101", "1"), ("102", "2")]), tag="a")
        self.assertEqual({n: r["stableId"] for n, r in records.items()}, {"1": "mh:test-book-101", "2": "mh:test-book-102"})
        registry = json.loads((run / "ids.json").read_text())
        self.assertEqual(registry["records"]["src:book:101"], {"stableId": "mh:test-book-101", "number": "1"})

    def test_the_source_renumbering_or_adding_records_changes_nothing(self):
        _, (run, _) = self.build_with(self.keyed([("101", "1"), ("102", "2")]))
        # The source now inserts a new record that takes the number 2 and renumbers record 102 as 3. A number already shown stays with its record,
        # so a new record may not take it: the edition must offer another label (the SunnahSource builder does).
        self.build_with(self.keyed([("101", "1"), ("103", "2"), ("102", "3")]), ids=run, expect=2)
        second, (run2, report) = self.build_with(self.keyed([("101", "1"), ("103", "4"), ("102", "3")]), ids=run)
        by_key = {r["stableId"]: r["entries"][0]["number"] for r in second.values()}
        self.assertEqual(by_key["mh:test-book-101"], "1")
        self.assertEqual(by_key["mh:test-book-102"], "2")                               # the number shown before stays with the record
        self.assertEqual(report["numbersKept"]["renumberedBySource"], 1)
        self.assertEqual(report["stableIds"]["changed"], 0)
        self.assertEqual(by_key["mh:test-book-103"], "4")                               # the new record gets its own id and label

    def test_a_rebuild_without_the_registry_is_refused(self):
        ed = self.keyed([("101", "1")])
        (self.dir / "ed.json").write_text(json.dumps(ed, ensure_ascii=False), encoding="utf-8")
        argv = ["build", "--edition", str(self.dir / "ed.json"), "--private-dir", str(self.dir / "same"), "--report-dir", str(self.dir / "rep")]
        self.assertEqual(mb.main(argv), 0)
        self.assertEqual(mb.main(argv), 2)                                              # a second build of the same book: needs --ids
        run = sorted((self.dir / "same" / "test-book").iterdir())[-1]
        self.assertEqual(mb.main(argv + ["--ids", str(run)]), 0)

    def test_a_new_explanation_source_and_a_new_number_keep_the_id(self):
        _, (run, _) = self.build_with(self.keyed([("1", "1")], {"1": "نصُّ حديثٍ تجريبي أول طويل بما يكفي"}))
        ed = self.keyed([("1", "9")], {"1": "نصُّ حديثٍ تجريبي أول طويل بما يكفي"})
        (self.dir / "ed.json").write_text(json.dumps(ed, ensure_ascii=False), encoding="utf-8")
        argv = ["build", "--edition", str(self.dir / "ed.json"), "--ar", str(self.dir / "ar.csv"), "--en", str(self.dir / "en.csv"), "--ids", str(run),
                "--private-dir", str(self.dir / "pz"), "--report-dir", str(self.dir / "rz")]
        self.assertEqual(mb.main(argv), 0)
        run2 = sorted((self.dir / "pz" / "test-book").iterdir())[-1]
        items = [i["record"] for n in json.loads((run2 / "manifest.json").read_text())["importOrder"]
                 for i in json.loads((run2 / n).read_text(encoding="utf-8"))["items"] if i["kind"] == "hadith"]
        self.assertEqual(items[0]["stableId"], "mh:test-book-1")
        self.assertEqual(items[0]["entries"][0]["number"], "1")
        self.assertEqual(items[0]["legacyId"], "1")
        self.assertEqual(items[0]["sources"]["explanation"], "hadeethenc")

    def test_two_entries_may_not_share_a_record_key(self):
        ed = self.keyed([("101", "1"), ("102", "2")])
        ed["entries"][1]["recordKey"] = ed["entries"][0]["recordKey"]
        self.assertTrue(any("used twice" in e for e in mb.validate_edition(ed)))

    def test_existing_ids_of_a_book_built_without_keys_are_kept(self):
        _, (run, _) = self.build_with(edition())                                           # numbers only, as the first books were built
        ed = edition()
        for i, e in enumerate(ed["entries"], start=1):
            e["recordKey"] = f"src:book:{i}"
        records, _ = self.build_with(ed, ids=run)
        self.assertEqual({n: r["stableId"] for n, r in records.items()}, {"1": "mh:test-book-1", "2": "mh:test-book-2"})


class QuranRefs(Base):
    def test_a_verse_beyond_the_surah_is_refused(self):
        def chapters(refs):
            return [{"id": "c1", "title": {"ar": "باب", "en": "One"}, "sortOrder": 1, "quranRefs": refs}]
        ed = edition(chapters=chapters([{"surah": 1, "from": 1, "to": 7}]), entries=[{"number": "1", "chapterId": "c1", "order": 1, "text": "نص تجريبي طويل بما يكفي"}])
        self.assertEqual(mb.validate_edition(ed), [])
        for bad in ([{"surah": 1, "from": 8}], [{"surah": 1, "from": 1, "to": 8}], [{"surah": 114, "from": 7}], [{"surah": 2, "from": 287}]):
            ed["chapters"] = chapters(bad)
            errors = mb.validate_edition(ed)
            self.assertEqual(len(errors), 1, bad)
            self.assertIn("verses", errors[0])
        ed["chapters"] = chapters([{"surah": 2, "from": 286}, {"surah": 114, "from": 6}, {"surah": 9, "from": 129}])
        self.assertEqual(mb.validate_edition(ed), [])

    def test_the_table_is_the_whole_quran(self):
        from quran_verse_counts import VERSE_COUNTS
        self.assertEqual((len(VERSE_COUNTS), sum(VERSE_COUNTS)), (114, 6236))


class StableIds(Base):
    def hadiths(self, items):
        return {h["entries"][0]["number"]: h for h in (i["record"] for i in items if i["kind"] == "hadith")}

    def test_a_new_explanation_source_never_changes_a_stable_id(self):
        ed = edition()
        first_items, _, run = self.build(ed, ar=False)                                      # no publisher files: nothing matched
        self.assertEqual({n: h["stableId"] for n, h in self.hadiths(first_items).items()}, {"1": "mh:test-book-1", "2": "mh:test-book-2"})
        # Later the publisher's files are added and entry 1 is found to be the same narration. Without the registry the id would follow
        # the match; with the earlier run's registry it does not.
        (self.dir / "ed.json").write_text(json.dumps(ed, ensure_ascii=False), encoding="utf-8")
        argv = ["build", "--edition", str(self.dir / "ed.json"), "--ar", str(self.dir / "ar.csv"), "--en", str(self.dir / "en.csv"),
                "--private-dir", str(self.dir / "private2"), "--report-dir", str(self.dir / "report2")]
        self.assertEqual(mb.main(argv + ["--ids", str(run)]), 0)
        run2 = sorted((self.dir / "private2" / "test-book").iterdir())[-1]
        items = []
        for name in json.loads((run2 / "manifest.json").read_text())["importOrder"]:
            items += json.loads((run2 / name).read_text(encoding="utf-8"))["items"]
        kept = self.hadiths(items)
        self.assertEqual({n: h["stableId"] for n, h in kept.items()}, {"1": "mh:test-book-1", "2": "mh:test-book-2"})
        self.assertEqual(kept["1"]["legacyId"], "1")                                        # the match is kept as the legacy id
        self.assertEqual(kept["1"]["sources"]["explanation"], "hadeethenc")                 # and as the source of what it supplies
        self.assertEqual(kept["1"]["sources"]["text"], "test-edition")
        report = json.loads((self.dir / "report2" / "match_test-book.json").read_text(encoding="utf-8"))
        self.assertEqual(report["stableIds"], {"kept": 2, "new": 0, "changed": 0})
        # The first build with the same files and no registry follows the match (documented behaviour for a NEW record).
        self.assertEqual(mb.main(argv[:-4] + ["--private-dir", str(self.dir / "private3"), "--report-dir", str(self.dir / "report3")]), 0)
        run3 = sorted((self.dir / "private3" / "test-book").iterdir())[-1]
        ids3 = json.loads((run3 / "ids.json").read_text())["ids"]
        self.assertEqual(ids3["1"], "hadeethenc:1")

    def test_ids_are_read_from_a_run_made_before_registries_existed(self):
        items, _, run = self.build(edition(), ar=False)
        (run / "ids.json").unlink()
        self.assertEqual(mb.load_ids(run)["ids"], {"1": "mh:test-book-1", "2": "mh:test-book-2"})
        self.assertEqual(mb.load_ids(run)["book"], "test-book")

    def test_a_registry_that_disagrees_with_a_new_match_stops_the_build(self):
        ed = edition()
        (self.dir / "ids.json").write_text(json.dumps({"book": "test-book", "ids": {"1": "hadeethenc:2", "2": "mh:test-book-2"}}), encoding="utf-8")
        (self.dir / "ed.json").write_text(json.dumps(ed, ensure_ascii=False), encoding="utf-8")
        argv = ["build", "--edition", str(self.dir / "ed.json"), "--ar", str(self.dir / "ar.csv"), "--en", str(self.dir / "en.csv"), "--ids", str(self.dir / "ids.json"),
                "--private-dir", str(self.dir / "private"), "--report-dir", str(self.dir / "report")]
        self.assertEqual(mb.main(argv), 2)
        self.assertFalse((self.dir / "private").exists() and any((self.dir / "private").rglob("*.json")))
        (self.dir / "ids.json").write_text(json.dumps({"book": "other-book", "ids": {}}), encoding="utf-8")
        self.assertEqual(mb.main(argv), 2)

    def test_each_appearance_keeps_its_own_wording_and_translation(self):
        same = "نص حديث يتكرر في بابين من الكتاب نفسه"
        ed = edition(entries=[
            {"number": "5", "chapterId": "c1a", "order": 5, "text": same, "translation": "First translation"},
            {"number": "9", "chapterId": "c2", "order": 9, "text": same, "translation": "Another translation of it"},
            {"number": "10", "chapterId": "c2", "order": 10, "text": same, "translation": "First translation"},
        ])
        items, _, _ = self.build(ed, ar=False)
        record = [i["record"] for i in items if i["kind"] == "hadith"][0]
        self.assertEqual(record["text"]["en"], "First translation")
        self.assertEqual([e["text"]["en"] for e in record["entries"]], ["", "Another translation of it", ""])


class Limits(Base):
    def test_files_stay_within_200_items_and_4_mib(self):
        entries = [{"number": str(i), "chapterId": "c2", "order": i, "text": f"نص تجريبي رقم {i} " + "كلمة " * 12} for i in range(1, 451)]
        items, report, run = self.build(edition(entries=entries))
        files = sorted(run.glob("*.import.*.json"))
        self.assertEqual(len(files), 3)
        for f in files:
            self.assertLessEqual(len(json.loads(f.read_text(encoding="utf-8"))["items"]), 200)
            self.assertLessEqual(f.stat().st_size, 4 * 1024 * 1024)
        first = json.loads(files[0].read_text(encoding="utf-8"))["items"]
        self.assertEqual(first[0]["kind"], "book")
        self.assertEqual([i["kind"] for i in first[1:4]], ["chapter"] * 3)
        self.assertEqual(sum(len(json.loads(f.read_text(encoding="utf-8"))["items"]) for f in files), 1 + 3 + 450)

    def test_big_items_split_by_size(self):
        big = "ك" * 700_000
        entries = [{"number": str(i), "chapterId": "c2", "order": i, "text": f"{i} " + big} for i in range(1, 9)]
        _, _, run = self.build(edition(entries=entries))
        files = sorted(run.glob("*.import.*.json"))
        self.assertGreater(len(files), 1)
        for f in files:
            self.assertLessEqual(f.stat().st_size, 4 * 1024 * 1024)

    def test_one_item_over_the_limit_is_refused(self):
        entries = [{"number": "1", "chapterId": "c2", "order": 1, "text": "ك" * 3_000_000}]
        self.build(edition(entries=entries), expect=2)


class Safety(Base):
    def test_private_output_inside_a_tracked_path_is_refused(self):
        repo = self.dir / "repo"
        repo.mkdir()
        subprocess.run(["git", "init", "-q", str(repo)], check=True)
        (self.dir / "ed.json").write_text(json.dumps(edition(), ensure_ascii=False), encoding="utf-8")
        argv = ["build", "--edition", str(self.dir / "ed.json"), "--private-dir", str(repo / "content"), "--report-dir", str(self.dir / "r")]
        self.assertEqual(mb.main(argv), 2)
        self.assertFalse((repo / "content").exists())
        (repo / ".gitignore").write_text("content/\n", encoding="utf-8")
        self.assertEqual(mb.main(argv), 0)

    def test_the_report_never_holds_wording(self):
        items, report, _ = self.build(edition())
        text = json.dumps(report, ensure_ascii=False)
        for word in ("نصُّ حديثٍ", "نص تجريبي ثان", "باب أول", "مقدمة الباب"):
            self.assertNotIn(word, text)
        # And the guard itself fires when it would.
        with self.assertRaises(mb.EditionError):
            mb.assert_no_wording("... نص تجريبي ثان مختلف تماما عن غيره ...", edition())

    def test_stale_and_changed_files_are_detected(self):
        _, _, run = self.build(edition())
        argv = ["verify", "--run-dir", str(run), "--edition", str(self.dir / "ed.json"), "--ar", str(self.dir / "ar.csv"), "--en", str(self.dir / "en.csv")]
        self.assertEqual(mb.main(argv), 0)
        # The edition changed after the run: stale.
        ed = edition()
        ed["entries"][0]["text"] += " زيادة"
        (self.dir / "ed.json").write_text(json.dumps(ed, ensure_ascii=False), encoding="utf-8")
        self.assertEqual(mb.main(argv), 2)
        (self.dir / "ed.json").write_text(json.dumps(edition(), ensure_ascii=False), encoding="utf-8")
        self.assertEqual(mb.main(argv), 0)
        # A file edited by hand, or an extra file left over from an older run.
        (run / "other.import.001.json").write_text("{}", encoding="utf-8")
        self.assertEqual(mb.main(argv), 2)
        (run / "other.import.001.json").unlink()
        victim = next(run.glob("*.import.001.json"))
        victim.write_text(victim.read_text(encoding="utf-8") + " ", encoding="utf-8")
        self.assertEqual(mb.main(argv), 2)

    def test_runs_are_never_overwritten(self):
        _, _, run = self.build(edition())
        self.assertTrue((run / "manifest.json").exists())


class Provenance(Base):
    def test_every_source_is_documented_separately(self):
        _, _, run = self.build(edition())
        sources = {s["id"]: s for s in json.loads((run / "test-book.sources.json").read_text(encoding="utf-8"))}
        self.assertEqual(set(sources), {"test-edition", "test-translation"})
        notes = sources["test-edition"]["notes"]
        for needle in ("author:", "editor:", "publisher:", "edition:", "year:", "numbering:", "url:", "dataVersion:", "sha256:", "extractedAt:"):
            self.assertIn(needle, notes)
        self.assertIn("[text, structure]", notes)
        self.assertEqual(sources["test-edition"]["redistribution"], "allowed")
        self.assertEqual(sources["test-edition"]["modification"], "forbidden")

    def test_the_report_carries_the_provenance_and_file_hashes(self):
        _, report, _ = self.build(edition())
        self.assertEqual(set(report["provenance"]), {"text", "structure", "translation"})
        self.assertEqual(report["files"]["ar"]["version"], "9.9.9")
        self.assertEqual(len(report["files"]["ar"]["sha256"]), 64)


class Editorial(unittest.TestCase):
    def test_worksheets_list_candidates_for_review_and_choose_nothing(self):
        d = Path(tempfile.mkdtemp())
        same = "نص مكرر تماما بين سجلين مختلفين"
        write_csv(d / "ar.csv", AR_COLS, [
            ["1", "t", "نص أول طويل", "شرح", "", "", "صحيح", "متفق عليه", ""],
            ["2", "t", same, "", "", "", "صحيح", "رواه البخاري ومسلم", ""],
            ["3", "t", same, "", "", "", "صحيح", "رواه مسلم", ""],
            ["4", "t", "يقول الله تعالى كلام تجريبي", "هذا حديث قدسي", "", "", "صحيح", "رواه مسلم", ""],
            ["5", "t", "قال الله تعالى نص آخر", "", "", "", "حسن", "رواه أحمد", ""],
            ["6", "t", "نص عادي", "", "", "", "صحيح", "رواه أبو داود", ""],
        ])
        write_csv(d / "en.csv", EN_COLS, [["1", "t", "English one", "", "", "g", "k"]])
        report = ec.build(d / "ar.csv", d / "en.csv", d / "private", d / "report")
        self.assertEqual(report["sahihayn"]["candidates"], 2)
        self.assertEqual(report["sahihayn"]["byAttribution"], {"agreed_upon": 1, "both_named": 1})
        self.assertEqual(report["qudsi"]["candidates"], 2)
        self.assertEqual((report["qudsi"]["namedByPublisher"], report["qudsi"]["formulaOnly"]), (1, 1))
        self.assertEqual(report["chosen"], 0)
        self.assertEqual(report["reviewStatus"], {"scholarly": "not started", "language": "not started"})
        # The public report holds ids and counts, never wording; the private worksheet has the wording and empty decisions.
        public = (d / "report" / "editorial_candidates.json").read_text(encoding="utf-8")
        self.assertNotIn("نص أول", public)
        self.assertNotIn("كلام تجريبي", public)
        rows = list(csv.DictReader(io.StringIO((d / "private" / "sahihayn-candidates.csv").read_text(encoding="utf-8"))))
        self.assertEqual([r["id"] for r in rows], ["1", "2"])
        self.assertTrue(all(r["decision"] == "" for r in rows))
        self.assertIn("نص أول", rows[0]["text"])

    def test_identical_wording_is_marked_as_a_duplicate_group_not_merged(self):
        d = Path(tempfile.mkdtemp())
        same = "نص مكرر تماما بين سجلين مختلفين"
        write_csv(d / "ar.csv", AR_COLS, [["1", "t", same, "", "", "", "صحيح", "متفق عليه", ""], ["2", "t", same, "", "", "", "صحيح", "متفق عليه", ""]])
        write_csv(d / "en.csv", EN_COLS, [])
        report = ec.build(d / "ar.csv", d / "en.csv", d / "private", d / "report")
        self.assertEqual(report["sahihayn"]["candidates"], 2)
        self.assertEqual(report["sahihayn"]["inDuplicateGroups"], 2)
        self.assertEqual(report["sahihayn"]["duplicateGroups"], 1)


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
        self.assertIsNone(report["expectedCount"])
        for name in ("coverage_summary.md", "structure_analysis.json", "coverage_riyad-as-salihin.md"):
            self.assertNotIn("كلام تجريبي", (d / "out" / name).read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
