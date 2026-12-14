"""Tests for lesson_tool with invented text only (no real lesson, verse or hadith)."""
import copy
import hashlib
import json
import sqlite3
import tempfile
import unittest
from pathlib import Path

from tool.lesson_tool import lesson_tool as t

# An invented "Mushaf": letters and marks only, so the order of marks can be tested.
# U+064E fatha, U+0651 shadda; the file keeps shadda before fatha (not NFC order).
OPEN = "بسم تجربة"
V11 = OPEN
V12 = "كلمةَّ أولى للتجربة"
V21 = OPEN + " " + "نص ثان للتجربة"
V22 = "جملة ثالثة طويلة للتجربة فقط"
MUSHAF_TEXT = "\n".join(["1|1|" + V11, "1|2|" + V12, "2|1|" + V21, "2|2|" + V22, "# a comment line"]) + "\n"

LESSON_ID = "lesson:test-journey:TST-01"


def markup(lang, verse=V22, extra=""):
    practice, summary = t.PRACTICE[lang], t.SUMMARY[lang]
    word = {"ar": "فقرة", "en": "Paragraph"}[lang]
    return "\n".join([
        f"@title {word} title",
        f"@subtitle {word} subtitle",
        "",
        f"{word} one opens the lesson[^1].",
        "",
        "## " + {"ar": "قسم", "en": "Section"}[lang],
        "",
        "::quran 2:2",
        verse if lang == "ar" else "Invented translation line",
        "",
        "::hadith bukhari:1 | Label",
        "Invented hadith words",
        "",
        f"{word} two with ﴿جملة ثالثة﴾ inside[^2]." if lang == "ar" else f"{word} two with a quote inside[^2].",
        extra,
        "## " + practice,
        "",
        "- step one",
        "- step two",
        "",
        "## " + summary,
        "",
        f"{word} three closes.",
        "",
        "[^1]: Invented note one.",
        "[^2]: Invented note two.",
    ])


def package():
    content = {}
    for lang in ("ar", "en"):
        m = markup(lang)
        word = {"ar": "فقرة", "en": "Paragraph"}[lang]
        content[lang] = {"title": f"{word} title", "subtitle": f"{word} subtitle", "markup": m,
                         "markupSha256": hashlib.sha256(m.encode()).hexdigest(), "readingMinutes": 1, "wordCount": 30}
    lesson = {"schema": t.SCHEMA, "lessonId": LESSON_ID, "journeyId": "test-journey", "sessionId": "TST-01",
              "version": 1, "status": "draft", "visibility": "private",
              "review": {"shari": "not_started", "linguistic": "not_started"},
              "content": content, "related": [{"id": "article:test-1", "title": {"ar": "x", "en": "x"}}]}
    sources = {"lessonId": LESSON_ID, "sources": [
        {"id": "hadith:bukhari:1", "kind": "hadith", "usedInFootnotes": [1]},
        {"id": "quran:2:2", "kind": "quran_verse", "usedInFootnotes": [2]}]}
    comp = {"lessonId": LESSON_ID, "journeyId": "test-journey", "sessionId": "TST-01", "version": 1,
            "visibility": "private", "objective": {"ar": "x", "en": "x"}, "relationshipsUsedAsInputs": [],
            "needsReview": [], "reviewStatus": {"shari": "not_started"}, "unmappedFootnotes": [],
            "generation": {"aiAtReadTime": False}}
    rel = {"lessonId": LESSON_ID, "status": "proposed, files only",
           "relations": [{"from": LESSON_ID, "to": "hadith:bukhari:1", "type": "supporting_evidence"}]}
    return {"lesson.json": lesson, "sources.json": sources, "composition-record.json": comp,
            "proposed-relations.json": rel}


class Base(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name)
        quran = self.dir / "quran.txt"
        quran.write_text(MUSHAF_TEXT, encoding="utf-8")
        self.mushaf = t.Mushaf(quran)

    def tearDown(self):
        self.tmp.cleanup()

    def write(self, files, name=None):
        self.count = getattr(self, "count", 0) + 1
        folder = self.dir / (name or f"TST-{self.count}")
        folder.mkdir()
        for file, value in files.items():
            (folder / file).write_text(json.dumps(value, ensure_ascii=False), encoding="utf-8")
        lesson = files["lesson.json"]
        for lang in ("ar", "en"):
            (folder / f"lesson-{lang}.md").write_text("# " + lesson["content"][lang]["title"] + "\n", encoding="utf-8")
        (folder / "review-report.md").write_text("invented\n", encoding="utf-8")
        (folder / "validation-report.json").write_text("{}", encoding="utf-8")
        return folder

    def check(self, files):
        return t.check_folder(self.write(files), self.mushaf)

    def set_markup(self, files, lang, text):
        c = files["lesson.json"]["content"][lang]
        c["markup"] = text
        c["markupSha256"] = hashlib.sha256(text.encode()).hexdigest()

    def assertError(self, report, phrase):
        self.assertTrue(any(phrase in e for e in report["errors"]), f"no error with {phrase!r}: {report['errors']}")


class MushafTest(Base):
    def test_basmala_is_stripped_except_al_fatiha(self):
        self.assertEqual(self.mushaf.verse(1, 1), OPEN)
        self.assertEqual(self.mushaf.verse(2, 1), "نص ثان للتجربة")

    def test_the_app_mushaf_loads_whole(self):
        mushaf = t.Mushaf(t.DEFAULT_QURAN)
        self.assertEqual(len(mushaf.verses), 6236)
        self.assertEqual(len(mushaf.counts), 114)

    def test_comment_lines_are_ignored(self):
        self.assertEqual(len(self.mushaf.verses), 4)


class FolderTest(Base):
    def test_valid_package_passes(self):
        report = self.check(package())
        self.assertTrue(report["passed"], report["errors"])
        self.assertIn("notCheckedByTool", report)

    def test_verse_text_must_equal_the_mushaf(self):
        files = package()
        self.set_markup(files, "ar", markup("ar", verse=V22 + " زيادة"))
        self.assertError(self.check(files), "differs from the Mushaf")

    def test_marks_in_another_canonical_order_is_a_warning(self):
        files = package()
        reordered = "كلمةَّ أولى للتجربة"
        text = markup("ar").replace("::quran 2:2\n" + V22, "::quran 1:2\n" + reordered)
        text_en = markup("en").replace("::quran 2:2", "::quran 1:2")
        self.set_markup(files, "ar", text)
        self.set_markup(files, "en", text_en)
        files["sources.json"]["sources"][1]["id"] = "quran:1:2"
        report = self.check(files)
        self.assertTrue(report["passed"], report["errors"])
        self.assertTrue(any("NFC" in w for w in report["warnings"]))

    def test_inline_quote_must_be_part_of_a_verse(self):
        files = package()
        self.set_markup(files, "ar", markup("ar").replace("﴿جملة ثالثة﴾", "﴿جملة مخترعة﴾"))
        self.assertError(self.check(files), "inline Qur'an quote")

    def test_unknown_verse(self):
        files = package()
        self.set_markup(files, "ar", markup("ar").replace("::quran 2:2", "::quran 2:9"))
        self.assertError(self.check(files), "no such verse")

    def test_footnotes(self):
        files = package()
        self.set_markup(files, "ar", markup("ar").replace("[^2].", "[^3]."))
        report = self.check(files)
        self.assertError(report, "marker 3 has no note")
        self.assertError(report, "note 2 is not used")
        files = package()
        swapped = markup("ar").replace("lesson[^1]", "lesson[^X]").replace("inside[^2]", "inside[^1]").replace("[^X]", "[^2]")
        self.set_markup(files, "ar", swapped)
        self.assertError(self.check(files), "order of first use")

    def test_placeholders_and_links(self):
        files = package()
        self.set_markup(files, "en", markup("en", extra="TODO add more https://example.org"))
        report = self.check(files)
        self.assertError(report, "placeholder")
        self.assertError(report, "link or a tag")

    def test_practice_and_summary_are_required(self):
        files = package()
        self.set_markup(files, "en", markup("en").replace("## " + t.SUMMARY["en"], "## Other"))
        self.assertError(self.check(files), "no summary section")

    def test_title_not_repeated_and_matches(self):
        files = package()
        files["lesson.json"]["content"]["en"]["title"] = "Another"
        self.assertError(self.check(files), "differs from the markup title")
        files = package()
        self.set_markup(files, "en", markup("en", extra="## Paragraph title"))
        self.assertError(self.check(files), "title is repeated")

    def test_hash_must_match(self):
        files = package()
        files["lesson.json"]["content"]["ar"]["markupSha256"] = "0" * 64
        self.assertError(self.check(files), "markupSha256")

    def test_parity(self):
        files = package()
        self.set_markup(files, "en", markup("en").replace("- step two", "- step two\n- step three"))
        self.assertError(self.check(files), "list item counts differ")
        files = package()
        self.set_markup(files, "en", markup("en").replace("::quran 2:2", "::quran 1:2"))
        self.assertError(self.check(files), "quran blocks differ")

    def test_sources(self):
        files = package()
        files["sources.json"]["sources"][1]["usedInFootnotes"] = [9]
        report = self.check(files)
        self.assertError(report, "note 2 is not mapped")
        self.assertError(report, "points at note 9")
        files = package()
        files["sources.json"]["sources"][0]["id"] = "hadith:muslim:1"
        self.assertError(self.check(files), "has no source record")

    def test_drafts_never_published_or_approved(self):
        files = package()
        files["lesson.json"]["status"] = "published"
        files["lesson.json"]["review"]["shari"] = "approved"
        report = self.check(files)
        self.assertError(report, "status must stay draft")
        self.assertError(report, "claims an approval")

    def test_ids(self):
        files = package()
        files["lesson.json"]["sessionId"] = "TST-02"
        self.assertError(self.check(files), "must match the lesson id")
        files = package()
        files["lesson.json"]["lessonId"] = "Lesson TST"
        self.assertError(self.check(files), "stable lesson id")

    def test_relations_stay_proposals_and_unique(self):
        files = package()
        files["proposed-relations.json"]["status"] = "committed"
        files["proposed-relations.json"]["relations"].append(copy.deepcopy(files["proposed-relations.json"]["relations"][0]))
        report = self.check(files)
        self.assertError(report, "must stay proposals")
        self.assertError(report, "duplicate")

    def test_composition_record(self):
        files = package()
        files["composition-record.json"]["generation"]["aiAtReadTime"] = True
        del files["composition-record.json"]["objective"]
        report = self.check(files)
        self.assertError(report, "aiAtReadTime")
        self.assertError(report, "no objective")

    def test_missing_file(self):
        folder = self.write(package())
        (folder / "sources.json").unlink()
        self.assertError(t.check_folder(folder, self.mushaf), "missing sources.json")

    def test_across_lessons(self):
        folders = []
        for n in range(3):
            files = package()
            folders.append(self.write(files, name=f"L{n}"))
        result = t.check_folders(folders, self.mushaf)
        self.assertFalse(result["passed"])
        self.assertTrue(all(any("same lesson id" in e for e in r["errors"]) for r in result["lessons"]))
        self.assertTrue(any("template sentence" in w for w in result["lessons"][0]["warnings"]))


SCHEMA_SQL = """
CREATE TABLE lesson_items (lesson_id TEXT PRIMARY KEY, journey_id TEXT, session_id TEXT, created_at INTEGER, created_by TEXT);
CREATE TABLE lesson_versions (lesson_id TEXT, version INTEGER, body TEXT, content_hash TEXT, change_reason TEXT,
  source_digest TEXT, created_at INTEGER, created_by TEXT, PRIMARY KEY (lesson_id, version));
CREATE TABLE lesson_reviews (id INTEGER PRIMARY KEY AUTOINCREMENT, lesson_id TEXT, version INTEGER, content_hash TEXT,
  stage TEXT, reviewer_kind TEXT, reviewer TEXT, decision TEXT, notes TEXT, at INTEGER);
CREATE TABLE lesson_publications (id INTEGER PRIMARY KEY AUTOINCREMENT, lesson_id TEXT, action TEXT, version INTEGER,
  content_hash TEXT, reason TEXT, actor TEXT, at INTEGER);
"""


class StoreTest(Base):
    def store(self, gates=True, ai_on_human=False, bad_hash=False):
        path = self.dir / "store.sqlite"
        db = sqlite3.connect(path)
        db.executescript(SCHEMA_SQL)
        for table in ("lesson_versions", "lesson_reviews", "lesson_publications"):
            for op in ("UPDATE", "DELETE"):
                db.execute(f"CREATE TRIGGER {table}_no_{op.lower()} BEFORE {op} ON {table} BEGIN SELECT RAISE(ABORT, 'x'); END")
        body = json.dumps({"schema": t.SCHEMA, "lessonId": LESSON_ID,
                           "content": {lang: {"markup": markup(lang)} for lang in ("ar", "en")}}, ensure_ascii=False)
        digest = hashlib.sha256(body.encode()).hexdigest()
        db.execute("INSERT INTO lesson_items VALUES (?,?,?,0,'t')", (LESSON_ID, "test-journey", "TST-01"))
        db.execute("INSERT INTO lesson_versions VALUES (?,1,?,?,'r',NULL,0,'t')", (LESSON_ID, body, "0" * 64 if bad_hash else digest))
        if gates:
            for stage in t.TOOL_GATES + t.HUMAN_GATES:
                kind = "tool" if stage in t.TOOL_GATES else ("ai" if ai_on_human else "human")
                db.execute("INSERT INTO lesson_reviews(lesson_id,version,content_hash,stage,reviewer_kind,reviewer,decision,at)"
                           " VALUES (?,1,?,?,?,'someone','approved',0)", (LESSON_ID, digest, stage, kind))
        db.execute("INSERT INTO lesson_publications(lesson_id,action,version,content_hash,reason,actor,at) VALUES (?,'publish',1,?,'r','t',0)",
                   (LESSON_ID, digest))
        db.commit()
        db.close()
        return path

    def test_published_with_gates_passes(self):
        report = t.check_store(self.store(), self.mushaf)
        self.assertTrue(report["passed"], report["errors"])

    def test_published_without_gates(self):
        self.assertError(t.check_store(self.store(gates=False), self.mushaf), "published without owner_approval")

    def test_ai_decision_on_a_human_stage(self):
        report = t.check_store(self.store(ai_on_human=True), self.mushaf)
        self.assertError(report, "decision on a human stage")
        self.assertError(report, "published without human_scholarly_review")

    def test_hash_mismatch(self):
        self.assertError(t.check_store(self.store(bad_hash=True), self.mushaf), "does not hash")


class InternalIdTest(unittest.TestCase):
    def test_platform_ids_are_found_in_reader_text(self):
        for text in ("see fiqh-088.", "record hadeethenc:4810", "RAM-HLOOK-13", "(repentance-007)", "mh:sahih-al-bukhari-12"):
            self.assertTrue(t.internal_ids(text), text)

    def test_directives_and_ordinary_references_are_left_alone(self):
        text = "::hadith bukhari:1957 | Label\n::quran 2:184\nSahih Muslim (2577), verses 2:1-5, COVID-19."
        self.assertEqual(t.internal_ids(text), [])


if __name__ == "__main__":
    unittest.main()
