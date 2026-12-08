"""Self-test of extract_docs.py with synthetic documents only (no real lesson text)."""
import json
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import extract_docs as x  # noqa: E402

REPO = HERE.parents[1]


def doc(*paragraphs):
    """A Docs API shaped document from (style, text) pairs."""
    body = [{"sectionBreak": {}}]
    for style, text in paragraphs:
        body.append({"paragraph": {"elements": [{"textRun": {"content": text + "\n"}}],
                                   "paragraphStyle": {"namedStyleType": style}}})
    return {"content": {"title": "t", "tabs": [{"documentTab": {"body": {"content": body}}}]}}


def quiz_doc(lid="FND-AQD-01"):
    n = "NORMAL_TEXT"
    return doc(
        ("TITLE", "اختبار | Quiz"), (n, f"{lid}-QUIZ • ٢ أسئلة"),
        ("HEADING_2", "١ • موضوع | Topic"),
        (n, f"{lid}-Q01 • multiple_choice • فهم / comprehension • الهدف: هدف / Goal • eligible_for: lesson_quiz, review"),
        (n, "سؤال اختبار؟ | Test question?"),
        (n, "O01 • أ | A"), (n, "O02 • ب | B"),
        (n, "المفتاح O02. صواب: لأن | Correct: because"),
        (n, "تصحيح: حاول | Try again: retry"),
        (n, f"الدليل {lid}-E03."),
        ("HEADING_2", "٢ • آخر | Other"),
        (n, f"{lid}-Q02 • true_false • مراجعة / check • eligible_for: lesson_quiz"),
        (n, "عبارة؟ | Statement?"),
        (n, "T • صواب / True"), (n, "F • خطأ / False"),
        (n, "المفتاح F. صواب: نعم | Correct: yes"),
        (n, "تصحيح: لا | Try again: no"),
        (n, f"الدليلان {lid}-E01، {lid}-E02."),
        ("HEADING_2", "التصحيح | Scoring"),
        (n, "نقطة للصحيح. النجاح ٢ من ٢ (١٠٠٪)."),
    )


def words_quiz_doc(lid="INT-AQD-01"):
    n = "NORMAL_TEXT"
    return doc(
        ("TITLE", "اختبار الدرس | Quiz"), (n, f"{lid}-QUIZ • بعد الملخص"),
        (n, "نقطة للسؤال، نجاح 1/2، لا خصم."),
        ("HEADING_1", f"{lid}-Q01 | O1 | مباشر • attribution"),
        (n, "سؤال؟"), (n, "Question?"),
        (n, "ALPHA — الأول — First"), (n, "BETA — الثاني — Second"),
        (n, "المفتاح / key: BETA. لأن ذلك. Because of that."),
        (n, "عند الخطأ / retry: أعد. Retry."),
        (n, "الدليل والموضع / source locator: E01/E02 — موضع"),
        ("HEADING_1", f"{lid}-Q02 | O2 | فهم • scope"),
        (n, "سؤال ثان؟"), (n, "Second?"),
        (n, "ONE — واحد — One"), (n, "TWO — اثنان — Two"),
        (n, "المفتاح / key: THREE. خطأ. Wrong."),
    )


def short_quiz_doc(lid="ADV-AQD-01"):
    n = "NORMAL_TEXT"
    return doc(
        ("TITLE", "اختبار | Quiz"), (n, f"{lid}-QUIZ • v0.1 • أسئلة • كل معرف Q يبدأ بـ {lid}-"),
        (n, "النقطة للصحيح. 1 من 2 تحقق حد 50%."),
        ("HEADING_1", "Q01 • OBJ1 • فهم | Terminology • E05/S05"),
        (n, "سؤال؟ Question?"),
        (n, "loc • أين؟ Where?"), (n, "mean • ماذا؟ What?"),
        (n, "المفتاح mean. صواب: لأن. عند الخطأ: أعد. Correct: because. Recheck: again."),
        ("HEADING_1", "Q02 • OBJ2 • تحليل | Text • E01/S01"),
        (n, "سؤال ثان؟ Second?"),
        (n, "a • أول First"), (n, "b • ثان Second"),
        (n, "المفتاح b. صواب: نعم. Correct: yes."),
    )


TRACKER = """\
فهرس الدروس
FND-AQD-01 • عنوان أول
الحالة العامة: مسودة
المقال العربي   https://docs.google.com/document/d/AR1/edit
English article   https://docs.google.com/document/d/EN1/edit
اختبار الدرس ومفتاحه   https://docs.google.com/document/d/QZ1/edit
نشاط التصنيف   https://docs.google.com/document/d/AC1/edit
FND-AQD-02 • عنوان ثان • v1.0
فهرس الملفات التفصيلي https://docs.google.com/document/d/IX2/edit
FND-AQD-03 — عنوان ثالث   |   مسودة • v1.0
FND-AQD-03 | نص التسجيل العربي https://docs.google.com/document/d/SC3/edit
"""


def cards_doc(prefix=True, lid="FND-AQD-01"):
    q, a = ("س: ", "ج: ") if prefix else ("", "")
    texts = [
        f"{lid}-R01 • O1 • E02", f"{q}سؤال أول؟ / First question?", f"{a}جواب أول. / First answer.",
        f"{lid}-R02 • O2 • E03", f"{q}سؤال ثانٍ؟ / Second question?",
        f"{a}جواب فيه / شرطة / second answer / with extra slashes.",
        "مراجعة استرجاعية بعد ١، ٣، ٧، ١٤، ٣٠ يومًا. / Recall after 1, 3, 7, 14 and 30 days.",
    ]
    return doc(("TITLE", "بطاقات المراجعة | Review cards"), *[("NORMAL_TEXT", t) for t in texts])


class Extract(unittest.TestCase):
    def test_flashcards_both_production_layouts(self):
        for prefix in (True, False):
            cards, problems = x.parse_flashcards(x.doc_lines(cards_doc(prefix)), "FND-AQD-01")
            self.assertEqual([c["id"] for c in cards], ["FND-AQD-01-R01", "FND-AQD-01-R02"])
            first = cards[0]
            self.assertEqual(first["front"], {"ar": "سؤال أول؟", "en": "First question?"})
            self.assertEqual(first["back"], {"ar": "جواب أول.", "en": "First answer."})
            self.assertEqual((first["objective"], first["evidence"]), ("O1", ["E02"]))
            # The closing interval note is not card content.
            self.assertNotIn("استرجاعية", json.dumps(cards, ensure_ascii=False))
            # A line that does not split cleanly is kept whole and reported, never guessed.
            self.assertIn("raw", cards[1]["back"])
            self.assertTrue(any("FND-AQD-01-R02: back did not split" in p for p in problems))

    def test_flashcard_problems_are_reported(self):
        lines = x.doc_lines(doc(*[("NORMAL_TEXT", t) for t in (
            "FND-AQD-02-R01 • O1 • E01", "سؤال / Q", "جواب / A",
            "FND-AQD-01-R01", "only a front / line", "FND-AQD-01-R01", "س / Q", "ج / A")]))
        cards, problems = x.parse_flashcards(lines, "FND-AQD-01")
        text = " ".join(problems)
        self.assertIn("does not belong to FND-AQD-01", text)
        self.assertIn("expected a front and a back line", text)
        self.assertIn("appears more than once", text)


    def test_lines_and_tables(self):
        d = doc(("TITLE", "T"), ("NORMAL_TEXT", "a"), ("NORMAL_TEXT", "  "))
        d["content"]["tabs"][0]["documentTab"]["body"]["content"].append({"table": {"tableRows": [{"tableCells": [
            {"content": [{"paragraph": {"elements": [{"textRun": {"content": "x\n"}}]}}]},
            {"content": [{"paragraph": {"elements": [{"textRun": {"content": "y\n"}}]}}]}]}]}})
        self.assertEqual(x.doc_lines(d), [("TITLE", "T"), ("NORMAL_TEXT", "a"), ("TABLE", "x | y")])

    def test_tracker(self):
        t = x.parse_tracker(TRACKER)
        self.assertEqual(sorted(t), ["FND-AQD-01", "FND-AQD-02", "FND-AQD-03"])
        self.assertEqual(t["FND-AQD-01"]["docs"], {"article_ar": "AR1", "article_en": "EN1", "quiz": "QZ1", "activity": "AC1"})
        self.assertEqual(t["FND-AQD-02"]["docs"], {"index": "IX2"})
        self.assertEqual(t["FND-AQD-03"]["docs"], {"script_ar": "SC3"})
        self.assertEqual(t["FND-AQD-01"]["title"], "عنوان أول")

    def test_quiz(self):
        quiz, questions, problems = x.parse_quiz(x.doc_lines(quiz_doc()), "FND-AQD-01")
        self.assertEqual(problems, [])
        self.assertEqual(quiz, {"id": "FND-AQD-01-QUIZ", "lessonId": "FND-AQD-01",
                                "questionIds": ["FND-AQD-01-Q01", "FND-AQD-01-Q02"], "questionCount": 2, "passMark": 2})
        q1, q2 = questions
        self.assertEqual((q1["type"], q1["answer"], q1["evidence"]), ("multiple_choice", "O02", ["FND-AQD-01-E03"]))
        self.assertEqual(q1["eligibleFor"], ["lesson_quiz", "review"])
        self.assertEqual(q1["options"][1], {"id": "O02", "text": {"ar": "ب", "en": "B"}})
        self.assertEqual(q1["feedback"]["correct"], {"ar": "لأن", "en": "because"})
        self.assertEqual(q1["feedback"]["incorrect"]["en"], "retry")
        self.assertEqual(q1["prompt"], {"ar": "سؤال اختبار؟", "en": "Test question?"})
        self.assertEqual((q2["type"], q2["answer"]), ("true_false", "F"))
        self.assertEqual([o["id"] for o in q2["options"]], ["T", "F"])
        self.assertEqual(q2["options"][0]["text"], {"ar": "صواب", "en": "True"})
        self.assertEqual(q2["evidence"], ["FND-AQD-01-E01", "FND-AQD-01-E02"])

    def test_quiz_reports_what_it_cannot_read(self):
        _, _, problems = x.parse_quiz(x.doc_lines(doc(("NORMAL_TEXT", "FND-AQD-01-Q01 • multiple_choice • eligible_for: review"))), "FND-AQD-01")
        self.assertTrue(any("no prompt" in p for p in problems) and any("no answer" in p for p in problems))
        self.assertTrue(any("pass mark" in p for p in problems))

    def test_quiz_count_mismatch_is_reported(self):
        lines = x.doc_lines(quiz_doc())
        lines[1] = ("NORMAL_TEXT", "FND-AQD-01-QUIZ • ٣ أسئلة")
        _, _, problems = x.parse_quiz(lines, "FND-AQD-01")
        self.assertEqual(problems, ["the quiz header declares 3 questions but 2 were read"])

    def test_text_is_never_changed(self):
        text = "قُلْ هُوَ اللَّهُ أَحَدٌ  — “quotes”  tab\tchar"
        title, blocks = x.parse_article(x.doc_lines(doc(("TITLE", "T"), ("HEADING_2", "H"), ("NORMAL_TEXT", text))), "ar")
        self.assertEqual((title, blocks[0]["type"], blocks[0]["level"]), ("T", "heading", 2))
        self.assertEqual(blocks[1]["text"]["ar"], text)

    def test_build_package_and_php_import(self):
        work = Path(tempfile.mkdtemp())
        try:
            docs = work / "docs"
            docs.mkdir()
            (docs / "AR1.json").write_text(json.dumps(doc(("TITLE", "عنوان"), ("NORMAL_TEXT", "فقرة"))), encoding="utf-8")
            (docs / "EN1.json").write_text(json.dumps(doc(("TITLE", "Title"), ("NORMAL_TEXT", "Paragraph"))), encoding="utf-8")
            (docs / "QZ1.json").write_text(json.dumps(quiz_doc()), encoding="utf-8")
            n = "NORMAL_TEXT"
            (docs / "AC1.json").write_text(json.dumps(doc(
                (n, "FND-AQD-01-A01 • مطابقة / Matching"), (n, "N1 • أ | A"), (n, "D1 • ب | B"),
                (n, "المفتاح | Key: N1 → D1."))), encoding="utf-8")
            manifest = x.parse_tracker(TRACKER)
            report = x.build(manifest, docs, work / "out")
            self.assertEqual((report["lessons"], report["questions"]), (1, 2))
            # Lessons known only through an index or script document are reported, never guessed.
            self.assertEqual(report["problems"], ["FND-AQD-02: no article text, lesson record not written", "FND-AQD-03: no article text, lesson record not written"])
            self.assertEqual(report["activities"], 1)
            self.assertTrue(any(m.startswith("FND-AQD-02:article_ar") for m in report["missingDocuments"]))
            package = json.loads((work / "out/package-0001.json").read_text(encoding="utf-8"))
            self.assertEqual([i["kind"] for i in package["items"]], ["lesson", "quiz", "question", "question", "activity"])
            self.assertEqual(package["items"][0]["body"]["title"], {"ar": "عنوان", "en": "Title"})
            # Cross-check with the real PHP importer: every record must be accepted as a draft.
            if shutil.which("php"):
                code = ("require 'hosting/admin/academy-import.php';"
                        "$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);academyMigrate($db);"
                        "$r=academyImport($db,json_decode(file_get_contents($argv[1]),true),'t',true);"
                        "echo json_encode([$r['created'],$r['quarantined']]);")
                run = subprocess.run(["php", "-r", code, str(work / "out/package-0001.json")], cwd=REPO, capture_output=True, text=True)
                self.assertEqual(run.stdout.strip(), "[5,0]", run.stdout + run.stderr)
        finally:
            shutil.rmtree(work)

    def test_chunking_and_cli(self):
        work = Path(tempfile.mkdtemp())
        try:
            (work / "docs").mkdir()
            manifest = {}
            for n in range(1, 61):
                lid = f"FND-AQD-{n:02d}"
                manifest[lid] = {"title": "", "docs": {"article_ar": f"A{n}"}}
                (work / "docs" / f"A{n}.json").write_text(json.dumps(doc(("NORMAL_TEXT", "x"))), encoding="utf-8")
            (work / "m.json").write_text(json.dumps(manifest), encoding="utf-8")
            self.assertEqual(x.main(["build", str(work / "m.json"), str(work / "docs"), str(work / "o")]), 0)
            files = sorted((work / "o").glob("package-*.json"))
            self.assertEqual(len(files), 1)
            report = x.build({**manifest, **{f"INT-AQD-{n:02d}": {"docs": {"article_ar": f"A{n}"}} for n in range(1, 61)}}, work / "docs", work / "o2")
            self.assertEqual([p["items"] for p in report["packages"]], [100, 20])
        finally:
            shutil.rmtree(work)


class Evidence(unittest.TestCase):
    n = "NORMAL_TEXT"

    def test_foundation_headings_and_text_section(self):
        n = self.n
        d = doc(("TITLE", "سجل"), (n, "FND-AQD-04 • v1.0"),
                ("HEADING_2", "FND-AQD-04-E01 • عنوان | Title"),
                (n, "شرح عربي. | English text. <https://example.org/a/1>"),
                ("HEADING_2", "FND-AQD-04-E02 • ثان | Second"), (n, "نص ثان. | Text. <https://example.org/b>"),
                ("HEADING_2", "النصوص ومعلومات التوثيق"),
                (n, "E01 • موضع"), (n, "نص مقتبس حرفي."),
                (n, "FND-AQD-04-E03 • فقرة مستقلة https://example.org/c"),
                (n, "مواضع الاستخدام: E01 وE02."))
        ev, unparsed, problems = x.parse_evidence(x.doc_lines(d), "FND-AQD-04")
        self.assertEqual(problems, [])
        ids = [e["id"] for e in ev["entries"]]
        self.assertEqual(ids, ["FND-AQD-04-E01", "FND-AQD-04-E02", "FND-AQD-04-E03"])
        e1 = ev["entries"][0]
        self.assertEqual(len(e1["parts"]), 2)
        self.assertEqual(e1["parts"][1]["text"], ["نص مقتبس حرفي."])
        self.assertEqual(e1["urls"], ["https://example.org/a/1"])
        self.assertEqual(ev["entries"][2]["urls"], ["https://example.org/c"])

    def test_intermediate_register_and_cross_references(self):
        n = self.n
        d = doc(("TITLE", "أدلة"),
                ("HEADING_1", "الأدلة | Evidence"),
                (n, "INT-AQD-01-E01 • القرآن • SRC-Q4 وSRC-T4"), (n, "نص الدليل. Original explanation: text."),
                ("HEADING_1", "قراءة موجّهة | Guided reading"),
                (n, "INT-AQD-01-S01 • SRC-T4، فقرة. سؤال؟"),
                ("HEADING_1", "دراسة حالة | Case"),
                (n, "INT-AQD-01-C01 • حالة افتراضية."),
                ("HEADING_1", "مواضع المصادر | Source register"),
                (n, "ملاحظة عامة عن الحقوق."),
                (n, "SRC-Q4 — القرآن، النساء. https://example.org/q4"),
                (n, "SRC-T4 — الطبري. https://example.org/t4"),
                ("HEADING_1", "خريطة الإحالات | Cross-reference"),
                (n, "E01 → SRC-Q4/T4 → O1، السؤال Q01."))
        ev, unparsed, problems = x.parse_evidence(x.doc_lines(d), "INT-AQD-01")
        self.assertEqual(problems, [])
        self.assertEqual([r["code"] for r in ev["register"]], ["SRC-Q4", "SRC-T4"])
        self.assertEqual(ev["register"][0]["urls"], ["https://example.org/q4"])
        self.assertEqual([s["id"] for s in ev["studies"]], ["INT-AQD-01-S01", "INT-AQD-01-C01"])
        self.assertEqual(ev["crossReferences"], ["E01 → SRC-Q4/T4 → O1، السؤال Q01."])
        self.assertIn("ملاحظة عامة عن الحقوق.", ev["notes"])
        self.assertEqual(ev["entries"][0]["sourceCodes"], ["SRC-Q4", "SRC-T4"])

    def test_advanced_inline_paragraphs(self):
        n = self.n
        d = doc(("HEADING_1", "ملف الطالب | Source packet"),
                (n, "E01 • قرآن. موضع S01. نص."), (n, "E02 • تفسير، S02. ملخص."),
                ("HEADING_1", "نسبة الأقوال | Attribution"),
                (n, "ADV-AQD-01-O01 • الطبري، E02. ADV-AQD-01-O02 • النووي، E04."),
                ("HEADING_1", "سجل المصادر والإحالات | References"),
                (n, "S01 • المصحف. S02 • الطبري https://example.org/s2"),
                (n, "Mapping: E01/S01, E02/S02. Q01 → E05."))
        ev, unparsed, problems = x.parse_evidence(x.doc_lines(d), "ADV-AQD-01")
        self.assertEqual([e["id"] for e in ev["entries"]], ["ADV-AQD-01-E01", "ADV-AQD-01-E02"])
        self.assertEqual([s["id"] for s in ev["studies"]], ["ADV-AQD-01-O01", "ADV-AQD-01-O02"])
        self.assertEqual([r["code"] for r in ev["register"]], ["S01", "S02"])
        self.assertEqual(ev["entries"][0]["sourceCodes"], ["S01"])
        self.assertEqual(len(ev["crossReferences"]), 1)

    def test_build_flags_citations_the_evidence_file_does_not_define(self):
        work = Path(tempfile.mkdtemp())
        try:
            docs = work / "docs"
            docs.mkdir()
            n = self.n
            (docs / "AR1.json").write_text(json.dumps(doc(("TITLE", "ع"), (n, "ف"))), encoding="utf-8")
            (docs / "QZ1.json").write_text(json.dumps(quiz_doc()), encoding="utf-8")
            (docs / "EV1.json").write_text(json.dumps(doc(("HEADING_2", "FND-AQD-01-E01 • أ | A"), (n, "نص"),
                                                          ("HEADING_2", "FND-AQD-01-E02 • ب | B"), (n, "نص"))), encoding="utf-8")
            manifest = {"FND-AQD-01": {"title": "t", "docs": {"article_ar": "AR1", "quiz": "QZ1", "evidence": "EV1"}}}
            report = x.build(manifest, docs, work / "out")
            self.assertTrue(any("FND-AQD-01-E03 is cited" in p for p in report["problems"]), report["problems"])
            package = json.loads((work / "out/package-0001.json").read_text(encoding="utf-8"))
            lesson = package["items"][0]["body"]
            self.assertEqual([e["id"] for e in lesson["evidence"]["entries"]], ["FND-AQD-01-E01", "FND-AQD-01-E02"])
        finally:
            shutil.rmtree(work)

    def test_empty_is_a_problem(self):
        _, _, problems = x.parse_evidence(x.doc_lines(doc(("NORMAL_TEXT", "x"))), "ADV-AQD-01")
        self.assertTrue(problems)


class Activities(unittest.TestCase):
    n = "NORMAL_TEXT"

    def test_foundation_matching(self):
        n = self.n
        d = doc(("TITLE", "عنوان | Title"),
                (n, "FND-AQD-04-A01 • مطابقة / Matching • دقيقتان | 2 minutes"),
                (n, "هدف • Goal: g"), (n, "اسحب | Match each."),
                (n, "N1 • اسم أول | First name."), (n, "N2 • اسم ثان | Second name."),
                (n, "D1 • طلب أول | First request."), (n, "D2 • طلب ثان | Second request."),
                (n, "المفتاح | Key: N1 → D1, N2 → D2."),
                (n, "إذا أصاب N1: جيد | Good."), (n, "إذا أخطأ N1: أعد | Retry."),
                (n, "يكتمل النشاط بصحة الوصلتين. | Complete both."),
                (n, "الأدلة | Sources: FND-AQD-04-E03، E04."))
        a, unparsed, problems = x.parse_activity(x.doc_lines(d), "FND-AQD-04")
        self.assertEqual(problems, [])
        self.assertEqual(a["type"], "matching")
        self.assertEqual(a["key"], {"N1": ["D1"], "N2": ["D2"]})
        self.assertEqual([i["id"] for i in a["items"]], ["N1", "N2", "D1", "D2"])
        self.assertEqual(a["feedback"]["N1"]["correct"], {"ar": "جيد", "en": "Good."})
        self.assertEqual(a["evidence"], ["FND-AQD-04-E03", "FND-AQD-04-E04"])
        self.assertIn("completion", a)

    def test_intermediate_classification(self):
        n = self.n
        d = doc(("TITLE", "عنوان | Title"),
                (n, "INT-AQD-01-A01 • INT-AQD-01 • O1/O2 • تصنيف / classification • 1 • 5 دقائق / minutes • v1.0"),
                ("HEADING_1", "للمتعلم | For the learner"),
                (n, "تعليمات. Instructions."),
                (n, "TEXT — نص / quoted. CLAIM — دعوى / claim."),
                (n, "INT-AQD-01-A01-I01"), (n, "بطاقة أولى"), (n, "First card."),
                (n, "INT-AQD-01-A01-I02"), (n, "بطاقة ثانية"), (n, "Second card."),
                ("HEADING_1", "مفتاح المعلّم | Key and feedback"),
                (n, "I01 → TEXT | E03"), (n, "صواب: نعم. Correct: yes."), (n, "عند الخطأ: قارن. Compare."),
                (n, "I02 → CLAIM | E01/E02"), (n, "صواب: لا. Correct: no."),
                (n, "الإتمام: تسليم. / Submit."))
        a, unparsed, problems = x.parse_activity(x.doc_lines(d), "INT-AQD-01")
        self.assertEqual(problems, [])
        self.assertEqual(a["type"], "classification")
        self.assertEqual(a["objectives"], ["O1", "O2"])
        self.assertEqual([c["id"] for c in a["categories"]], ["TEXT", "CLAIM"])
        self.assertEqual(a["key"], {"I01": ["TEXT"], "I02": ["CLAIM"]})
        self.assertEqual(a["items"][0]["text"], {"ar": "بطاقة أولى", "en": "First card."})
        self.assertEqual(a["itemEvidence"]["I02"], ["INT-AQD-01-E01", "INT-AQD-01-E02"])
        self.assertEqual(a["feedback"]["I01"]["correct"], {"ar": "نعم.", "en": "yes."})

    def test_advanced_cards(self):
        n = self.n
        d = doc(("TITLE", "عنوان | Title"),
                (n, "ADV-AQD-01-A01 • v0.1 • مسودة • 8 دقائق • OBJ1، OBJ2"),
                ("HEADING_1", "فئات | Categories"),
                (n, "T — تعريف | Identifies."), (n, "U — نتيجة | Beyond."),
                ("HEADING_1", "البطاقات | Cards"),
                (n, "B1 • عبارة أولى. First sentence."), (n, "B2 • عبارة ثانية. Second sentence."),
                ("HEADING_1", "مفتاح | Feedback key"),
                (n, "B1=T، E03. صواب: جيد. عند الخطأ: أعد. Correct: good. Recheck: again."),
                (n, "B2=U، E01/O01. صواب: نعم. Correct: yes."),
                (n, "الخريطة: I01. completion_mode: submit_classification، الترتيب حر."))
        a, unparsed, problems = x.parse_activity(x.doc_lines(d), "ADV-AQD-01")
        self.assertEqual(problems, [])
        self.assertEqual(a["type"], "classification")
        self.assertEqual(a["key"], {"B1": ["T"], "B2": ["U"]})
        self.assertEqual(a["items"][1]["text"], {"ar": "عبارة ثانية.", "en": "Second sentence."})
        self.assertEqual(a["feedback"]["B1"]["incorrect"], {"ar": "أعد.", "en": "again."})

    def test_bad_key_and_missing_parts_are_reported(self):
        n = self.n
        d = doc((n, "FND-AQD-04-A01 • مطابقة / Matching"), (n, "N1 • أ | A"), (n, "المفتاح | Key: N1 → Z9."), (n, "سطر غريب"))
        a, unparsed, problems = x.parse_activity(x.doc_lines(d), "FND-AQD-04")
        self.assertTrue(any("Z9" in p for p in problems))
        self.assertIn("سطر غريب", unparsed)

    def test_no_header(self):
        a, _, problems = x.parse_activity(x.doc_lines(doc(("NORMAL_TEXT", "x"))), "FND-AQD-04")
        self.assertIsNone(a)
        self.assertTrue(problems)


class LabeledCards(unittest.TestCase):
    def test_intermediate_layout(self):
        n = "NORMAL_TEXT"
        d = doc(("TITLE", "بطاقات | Cards"), ("HEADING_1", "INT-AQD-01-R01 | O1 | فرق / distinction"),
                (n, "وجه: سؤال؟"), (n, "Front: Question?"), (n, "ظهر: جواب."), (n, "Back: Answer."),
                (n, "E01 • موضع."),
                ("HEADING_1", "INT-AQD-01-R02 | O2 | دليل / evidence"),
                (n, "وجه: س؟"), (n, "Front: Q?"), (n, "ظهر: ج."), (n, "Back: A."), (n, "E02 / E03 • x"),
                (n, "المراجعة بعد 1 و3 أيام. Review after 1 and 3 days."))
        cards, problems = x.parse_flashcards(x.doc_lines(d), "INT-AQD-01")
        self.assertEqual(problems, [])
        self.assertEqual([c["id"] for c in cards], ["INT-AQD-01-R01", "INT-AQD-01-R02"])
        self.assertEqual(cards[0]["front"], {"ar": "سؤال؟", "en": "Question?"})
        self.assertEqual(cards[0]["evidence"], ["INT-AQD-01-E01"])
        self.assertEqual(cards[1]["evidence"], ["INT-AQD-01-E02", "INT-AQD-01-E03"])

    def test_advanced_layout(self):
        n = "NORMAL_TEXT"
        d = doc(("HEADING_1", "R01 • OBJ1 • مصطلح | Term"),
                (n, "أمام: سؤال؟ Front: Question?"), (n, "خلف: جواب. Back: Answer. E05/S05."),
                (n, "مراجعة بعد 1 و3 يومًا. Practice scheduling."))
        cards, problems = x.parse_flashcards(x.doc_lines(d), "ADV-AQD-01")
        self.assertEqual(problems, [])
        self.assertEqual(cards[0]["id"], "ADV-AQD-01-R01")
        self.assertEqual(cards[0]["back"], {"ar": "جواب.", "en": "Back: Answer."})
        self.assertEqual(cards[0]["evidence"], ["ADV-AQD-01-E05"])

    def test_incomplete_card_is_reported(self):
        d = doc(("HEADING_1", "R01 • OBJ1 • x | y"), ("NORMAL_TEXT", "أمام: فقط"))
        cards, problems = x.parse_flashcards(x.doc_lines(d), "ADV-AQD-01")
        self.assertEqual(cards, [])
        self.assertTrue(problems)


class WordsQuiz(unittest.TestCase):
    def test_reads_word_coded_options_without_renaming(self):
        quiz, qs, problems = x.parse_quiz(x.doc_lines(words_quiz_doc()), "INT-AQD-01")
        self.assertEqual([q["id"] for q in qs], ["INT-AQD-01-Q01", "INT-AQD-01-Q02"])
        self.assertEqual(qs[0]["answer"], "BETA")
        self.assertEqual([o["id"] for o in qs[0]["options"]], ["ALPHA", "BETA"])
        self.assertEqual(qs[0]["evidence"], ["INT-AQD-01-E01", "INT-AQD-01-E02"])
        self.assertEqual(qs[0]["prompt"], {"ar": "سؤال؟", "en": "Question?"})
        self.assertEqual(quiz["passMark"], 1)

    def test_short_id_layout(self):
        quiz, qs, problems = x.parse_quiz(x.doc_lines(short_quiz_doc()), "ADV-AQD-01")
        self.assertEqual([q["id"] for q in qs], ["ADV-AQD-01-Q01", "ADV-AQD-01-Q02"])
        self.assertEqual([o["id"] for o in qs[0]["options"]], ["loc", "mean"])
        self.assertEqual(qs[0]["answer"], "mean")
        self.assertEqual(qs[0]["objective"], "OBJ1")
        self.assertEqual(qs[0]["sourceCodes"], ["E05", "S05"])
        self.assertEqual(qs[0]["feedback"]["correct"], {"ar": "لأن.", "en": "because."})
        self.assertEqual(qs[0]["feedback"]["incorrect"], {"ar": "أعد.", "en": "again."})
        self.assertEqual(qs[0]["options"][0]["text"], {"ar": "أين؟", "en": "Where?"})
        self.assertEqual(qs[0]["prompt"], {"ar": "سؤال؟", "en": "Question?"})
        self.assertEqual(quiz["passMark"], 1)
        self.assertEqual(problems, [])

    def test_key_outside_options_is_reported(self):
        _, _, problems = x.parse_quiz(x.doc_lines(words_quiz_doc()), "INT-AQD-01")
        self.assertTrue(any("THREE" in p for p in problems))

    def test_empty_quiz_is_a_problem(self):
        _, qs, problems = x.parse_quiz(x.doc_lines(doc(("NORMAL_TEXT", "nothing"))), "INT-AQD-01")
        self.assertEqual(qs, [])
        self.assertTrue(any("no questions" in p for p in problems))


class ProductionLayouts2026(unittest.TestCase):
    """The December 2026 document layouts (synthetic wording), from tool/academy/parity_dump.py."""

    def case(self, name):
        import parity_dump
        return next(c for c in parity_dump.cases() if c["name"] == name)

    def test_headed_cards_keep_r_ids_and_report_every_missing_card(self):
        e = self.case("cards headed")["expected"]
        self.assertEqual([c["id"] for c in e["cards"]], ["FND-AQD-07-R01", "FND-AQD-07-R02"])
        first = e["cards"][0]
        self.assertEqual(first["title"], {"ar": "عنوان أول", "en": "First title"})
        self.assertEqual(first["front"], {"ar": "سؤال أول؟", "en": "First question?"})
        self.assertEqual(first["skill"], {"ar": "مهارة أولى", "en": "First skill."})
        self.assertEqual(first["evidence"], ["FND-AQD-07-E03"])
        self.assertTrue(any("F02: same card number" in p for p in e["problems"]))
        self.assertTrue(any("R03: back is missing" in p for p in e["problems"]))

    def test_zero_cards_is_never_success(self):
        self.assertIn("no review cards were read from this document", self.case("cards declared only")["expected"]["problems"])

    def test_activity_categories_key_feedback_evidence_and_strings(self):
        a = self.case("activity headed")["expected"]
        act = a["activity"]
        self.assertEqual(a["problems"], [])
        self.assertEqual(a["unparsed"], [])
        self.assertEqual([c["id"] for c in act["categories"]], ["C1", "C2"])
        self.assertEqual([i["id"] for i in act["items"]], ["I1", "I2"])
        self.assertEqual(act["key"], {"I1": ["C1"], "I2": ["C2"]})
        self.assertEqual(act["feedback"]["I1"]["incorrect"], {"ar": "أعد.", "en": "Look again."})
        self.assertEqual(act["itemEvidence"]["I2"], ["FND-AQD-07-E04", "FND-AQD-07-E06"])
        self.assertEqual(act["instructions"], {"ar": "اقرأ البطاقات.", "en": "Read the cards."})
        self.assertEqual(act["objective"], {"ar": "هدف النشاط.", "en": "The goal."})
        self.assertEqual(act["strings"]["check"], {"ar": "تحقّق", "en": "Check."})

    def test_full_key_is_cross_checked_and_validated(self):
        self.assertTrue(any("does not agree" in p for p in self.case("activity full key disagrees")["expected"]["problems"]))
        only = self.case("activity full key only")["expected"]
        self.assertTrue(any("C9 is not a category" in p for p in only["problems"]))
        self.assertTrue(only["activity"]["private"])

    def test_evidence_compares_declared_ids_and_keeps_rights_and_links(self):
        e = self.case("evidence headed")["expected"]
        self.assertIn("FND-AQD-07-E04: declared in the document but not extracted", e["problems"])
        self.assertIn("FND-AQD-07-E03: entry has a heading but no text", e["problems"])
        first = e["evidence"]["entries"][0]
        self.assertEqual(first["quotes"], ["﴿نص مشكول﴾"])
        self.assertEqual(first["title"], {"ar": "غاية", "en": "Purpose"})
        self.assertEqual(len(e["evidence"]["rightsNotes"]), 2)
        self.assertEqual(e["evidence"]["internalLinks"][0]["refs"], ["hadeethenc:123"])

    def test_review_log_metadata_and_internal_notes(self):
        e = self.case("review log")["expected"]
        card = e["card"]
        self.assertEqual((card["trackOrder"], card["trackSize"], card["levelOrder"], card["levelSize"]), (7, 10, 47, 80))
        self.assertEqual(card["prerequisites"], ["FND-AQD-06"])
        self.assertEqual(card["internal"]["review"], ["ملاحظة مراجع داخلية."])
        self.assertEqual(card["assets"], [{"label": "المقال", "fileId": "AbC_1-x"}])
        self.assertEqual(len(self.case("review log empty")["expected"]["problems"]), 5)


class CompactQuizRegression(unittest.TestCase):
    def test_letter_ids_and_inline_feedback(self):
        l = "FND-AQD-04"
        n = "NORMAL_TEXT"
        rows = [(n, "النجاح ١ من ١"),
                (n, l + "-Q01 • فهم | Understanding • سهل • الدرس/المسار"),
                (n, "سؤال؟ | Question?"), (n, "A • أ | A"), (n, "B • ب | B"),
                (n, "المفتاح B. شرح. | Key B. Explanation. • E01، E02")]
        quiz, qs, problems = x.parse_quiz(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(quiz["passMark"], 1)
        self.assertEqual(qs[0]["answer"], "B")
        self.assertEqual(qs[0]["eligibleFor"], ["lesson_quiz", "course_exam"])
        self.assertEqual(qs[0]["feedback"]["correct"]["en"], "Explanation.")
        self.assertEqual(qs[0]["evidence"], [l + "-E01", l + "-E02"])

    def test_compact_word_codes(self):
        for sep, key, header in [(" • ", "المفتاح TWO. شرح. / Explanation.", "النجاح المقترح ١/١"),
                                 (" · ", "TWO ✓ شرح. / Explanation.", "١/١ للنجاح المقترح")]:
            l = "FND-AQD-05"
            n = "NORMAL_TEXT"
            rows = [(n, header), (n, "Q01 • O1 • فهم / Understanding • E01"),
                    (n, "سؤال؟ / Question?"), (n, "ONE أ / One" + sep + "TWO ب / Two"),
                    (n, key)]
            quiz, qs, problems = x.parse_quiz(rows, l)
            self.assertEqual(problems, [])
            self.assertEqual(qs[0]["answer"], "TWO")
            self.assertEqual(qs[0]["options"][1]["text"]["en"], "Two")
            self.assertEqual(quiz["questionCount"], 1)
            self.assertTrue(x.parse_quiz(rows[:-1], l)[2])


class SplitLayoutRegression(unittest.TestCase):
    def test_split_question_heading(self):
        l = "FND-AQD-02"
        n = "NORMAL_TEXT"
        rows = [("HEADING_2", l + "-Q01 • موضوع / Topic"),
                (n, "multiple_choice • فهم / comprehension • eligible_for: lesson_quiz"),
                (n, "سؤال؟"), (n, "Question?"),
                (n, "O01 • أ / A"), (n, "O02 • ب / B"),
                (n, "المفتاح O01. الصواب / Correct: نعم / Yes"),
                (n, "تصحيح الخطأ / Try again: أعد / Retry"),
                ("HEADING_2", "التصحيح | Scoring"), (n, "النجاح ١ من ١")]
        quiz, questions, problems = x.parse_quiz(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(quiz["passMark"], 1)
        self.assertEqual(questions[0]["type"], "multiple_choice")
        self.assertEqual(questions[0]["prompt"], {"ar": "سؤال؟", "en": "Question?"})
        self.assertEqual(questions[0]["feedback"]["correct"], {"ar": "نعم", "en": "Yes"})

    def test_unlabeled_card_sides(self):
        l = "FND-AQD-03"
        cards, problems = x.parse_flashcards([
            ("HEADING_2", l + "-R01 • عنوان | Title"),
            ("NORMAL_TEXT", "سؤال؟ / Question?"),
            ("NORMAL_TEXT", "جواب / Answer • " + l + "-E01"),
            ("NORMAL_TEXT", "اعرض السؤال قبل الجواب. / Reveal the answer.")], l)
        self.assertEqual(problems, [])
        self.assertEqual(cards[0]["front"], {"ar": "سؤال؟", "en": "Question?"})
        self.assertEqual(cards[0]["evidence"], [l + "-E01"])


class OpenPracticeRegression(unittest.TestCase):
    def test_explicit_unguided_grade_is_not_required(self):
        l = "FND-AQD-03"
        n = "NORMAL_TEXT"
        rows = [("TITLE", "تدريب | Practice"),
                (n, l + "-A01 • open_task • ٢–٤ دقائق • هدف: هدف / Goal."),
                (n, "فكر. / Think."), (n, "P1 • سؤال؟ / Question?"),
                (n, "M1 • نموذج. / Model. • " + l + "-E01"),
                (n, "فحص ذاتي: راجع. / Self-check: Review."),
                (n, "يكتمل التدريب بالمراجعة. لا تصحيح آلي. / Complete by reviewing. No auto grading.")]
        activity, unparsed, problems = x.parse_activity(rows, l)
        self.assertEqual((unparsed, problems), ([], []))
        self.assertTrue(activity["private"])
        self.assertEqual(activity["type"], "reflection")
        self.assertEqual(activity["key"], {})
        self.assertEqual(activity["items"][0]["id"], "P1")
        self.assertEqual(activity["feedback"]["P1"]["correct"]["en"], "Model.")
        self.assertEqual(activity["itemEvidence"]["P1"], [l + "-E01"])
        self.assertTrue(x.parse_activity(rows[:-1], l)[2])

    def test_compact_review(self):
        l = "FND-AQD-03"
        n = "NORMAL_TEXT"
        rows = [("TITLE", "بطاقة"), (n, l + " • v1.0 • مسودة"),
                (n, "عنوان | Title"),
                (n, "التأسيس / Foundation • العقيدة / Creed • مدخل / Introduction • ٣ من ١٠ في المسار، و٣ من ٨٠ في المستوى. لا متطلب إلزاميًا."),
                (n, "الوصف: وصف. | Description."), (n, "الهدف: هدف. | Goal. مؤشرا الاختبار: فهم."),
                ("HEADING_2", "دورة الدرس والمدة"), (n, "مقدمة ثم قراءة."),
                ("HEADING_2", "المراجعة"), (n, "مسودة للمراجعة.")]
        card, problems = x.parse_review_log(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(card["description"], {"ar": "وصف.", "en": "Description."})
        self.assertEqual(card["trackOrder"], 3)
        self.assertEqual(card["levelSize"], 80)
        self.assertEqual(card["track"]["en"], "Creed")
        self.assertEqual(card["objective"]["en"], "Goal.")
        self.assertEqual(card["internal"]["recording"], ["مقدمة ثم قراءة."])


class ProseLessonCardRegression(unittest.TestCase):
    def test_split_file_index_and_prose(self):
        l = "FND-AQD-04"
        n = "NORMAL_TEXT"
        rows = [("TITLE", "بطاقة | Record"), (n, l + " • عنوان | Title"),
                (n, "المستوى التأسيسي، المسار العقيدة، وحدة مدخل، الدرس ٤ من ١٠. الإصدار 1.0، مسودة. يوصى بسبق درس سابق. | Foundation, Creed, Introduction unit, lesson 4 of 10."),
                (n, "يتعلم الطالب مفهومًا. | Learners explain a concept."),
                (n, "مدة المحتوى المتوقعة ٥–٨ دقائق لكل لغة، ملاحظة."),
                (n, "المحتوى التعليمي والمفاتيح: ملاحظة."),
                (n, "فهرس الملفات | File index"), (n, "درس عربي"), (n, "https://docs.google.com/document/d/AbC_4/edit")]
        card, problems = x.parse_review_log(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(card["title"], {"ar": "عنوان", "en": "Title"})
        self.assertEqual(card["trackOrder"], 4)
        self.assertEqual(card["objective"], card["description"])
        self.assertEqual(card["assets"], [{"label": "درس عربي", "fileId": "AbC_4"}])
        self.assertTrue(x.parse_review_log(rows[:-1], l)[1])


class CompactMatchingRegression(unittest.TestCase):
    def test_compact_matching(self):
        l = "FND-AQD-05"
        n = "NORMAL_TEXT"
        rows = [("TITLE", "مطابقة | Matching"), (n, l + "-A01 • O2 • matching • 3 دقائق / minutes"),
                (n, "صل. / Match."), (n, "L1 — عبارة / Statement"), (n, "S1 — دليل / Passage"),
                (n, "المفتاح | Key • L1–S1 (E03)."), (n, "التغذية الراجعة / Feedback"),
                (n, "L1 ✓ صحيح. / Correct. ↺ راجع. / Retry."), (n, "الإتمام بالمطابقة. / Complete by matching.")]
        act, unparsed, problems = x.parse_activity(rows, l)
        self.assertEqual((unparsed, problems), ([], []))
        self.assertEqual(act["key"], {"L1": ["S1"]})
        self.assertEqual(act["itemEvidence"], {"L1": [l + "-E03"]})
        self.assertEqual(act["feedback"]["L1"]["incorrect"]["en"], "Retry.")
        self.assertTrue(x.parse_activity(rows[:5] + rows[6:], l)[2])

    def test_study_cards(self):
        l = "FND-AQD-06"
        n = "NORMAL_TEXT"
        rows = [("TITLE", "بطاقات | Cards"), (n, l + "-A01 • بطاقات تعليمية / Study cards • O1 • 3–5 min"),
                (n, "راجع. / Study."), (n, "الوجوه / Fronts"), (n, "ONE أول / First"),
                (n, "الأظهر / Backs"), (n, "TWO ثان / Second"), (n, "مفتاح التقليب والتغذية الراجعة / Flip to check"),
                (n, "ONE أول / First — TWO ثان / Second • E02 • دليل / Reference"),
                (n, "صحيح: اقرأ. / Correct: read."), (n, "الإتمام بالمراجعة. / Complete by reviewing.")]
        act, unparsed, problems = x.parse_activity(rows, l)
        self.assertEqual((unparsed, problems), ([], []))
        self.assertEqual(act["type"], "study_cards")
        self.assertEqual(act["key"], {"ONE": ["TWO"]})
        self.assertEqual(act["feedback"]["ONE"]["correct"]["en"], "Reference")
        rows[8] = (n, "ONE آخر / Different — TWO ثان / Second • E02 • دليل / Reference")
        self.assertTrue(x.parse_activity(rows, l)[2])

    def test_outcome_cards_and_reference(self):
        n = "NORMAL_TEXT"
        l = "FND-AQD-05"
        rows = [("TITLE", "بطاقة"), (n, "التأسيس • العقيدة • الدرس الخامس | Foundation • Creed • Lesson 5"),
                (n, "عنوان | Title • v1.0 • مسودة"), (n, "يتعلم الطالب مفهومًا. / Learners explain a concept."),
                (n, "O1 هدف / Outcome"), (n, "للمراجعة السابقة: FND-AQD-02."), (n, "خريطة 03: نص."),
                (n, "Editorial checks completed.")]
        card, problems = x.parse_review_log(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(card["trackOrder"], 5)
        self.assertEqual(card["indicators"]["en"], "O1 Outcome")
        self.assertEqual(card["prerequisites"], ["FND-AQD-02"])
        self.assertTrue(x.parse_review_log(rows[:4] + rows[5:], l)[1])
        l = "FND-AQD-06"
        cards, problems = x.parse_flashcards([(n, l + "-R01 • O1 • E01"), (n, "سؤال؟ / Question?"),
                                              (n, "جواب. / Answer. مرجع / Reference.")], l)
        self.assertEqual(problems, [])
        self.assertEqual(cards[0]["back"], {"ar": "جواب. مرجع", "en": "Answer. Reference."})


class AssignedEvidenceMetadataRegression(unittest.TestCase):
    def test_assigned_ids(self):
        l = "INT-SAL-08"
        n = "NORMAL_TEXT"
        rows = [(n, "E01 = " + l + "-E01 | دليل | SRC-X. نص المصدر."),
                (n, "https://example.org/source"), (n, "المقارنة الفقهية | Comparative framework"), (n, "ملاحظة.")]
        e, un, problems = x.parse_evidence(rows, l)
        self.assertEqual((un, problems), ([], []))
        self.assertEqual(e["entries"][0]["parts"][0]["text"][0], "SRC-X. نص المصدر.")
        self.assertEqual(e["entries"][0]["urls"], ["https://example.org/source"])
        self.assertIn("ملاحظة.", e["notes"])
        rows[0] = (n, "E01 = " + l + "-E02 | دليل | SRC-X. نص.")
        self.assertTrue(x.parse_evidence(rows, l)[2])

    def test_inline_metadata(self):
        l = "INT-SAL-08"
        n = "NORMAL_TEXT"
        rows = [(n, "المستوى INT، المسار SAL، الوحدة الثانية، الترتيب 8/15. عنوان / Title. v0.1، تاريخ."),
                (n, "وصف AR: وصف. EN: Description. هدف المنهج: هدف. O1 نتيجة / Outcome. O2 تطبيق / Apply. المحاور: نص. المتطلبات المنهجية INT-SAL-03/04/06، ملاحظة."),
                (n, "المقال AR 1000 كلمة."), (n, "الحالة: مسودة.")]
        c, problems = x.parse_review_log(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(c["trackOrder"], 8)
        self.assertEqual(c["title"]["en"], "Title")
        self.assertEqual(c["prerequisites"], ["INT-SAL-03", "INT-SAL-04", "INT-SAL-06"])
        self.assertEqual(len(c["internal"]["review"]), 4)


class SharedLayoutRegression(unittest.TestCase):
    def test_letter_keys_and_aggregate(self):
        l = "INT-AQD-07"
        n = "NORMAL_TEXT"
        rows = [(n, "النجاح 1/1"), (n, l + "-Q01 | O1 | MCQ | فهم / comprehension | tags: example"),
                (n, "سؤال؟ / Question?"), (n, "A جواب / Answer"), (n, "B بديل / Alternative"),
                (n, "Key A. صحيح: شرح. Correct: Explanation. خطأ: راجع. Retry: Review. E01 SRC-X."),
                (n, "Aggregate key: Q01 A.")]
        quiz, qs, problems = x.parse_quiz(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(qs[0]["answer"], "A")
        self.assertEqual(qs[0]["evidence"], [l + "-E01"])
        self.assertEqual(qs[0]["feedback"]["incorrect"]["en"], "Review.")
        rows[-1] = (n, "Aggregate key: Q01 B.")
        self.assertIn("aggregate key does not agree", " ".join(x.parse_quiz(rows, l)[2]))

    def test_explicit_four_side_cards(self):
        l = "INT-AQD-07"
        n = "NORMAL_TEXT"
        rows = [(n, l + "-R01 | O1/O2 | دليل / evidence"), (n, "Front AR: سؤال؟"), (n, "Back AR: جواب."),
                (n, "Front EN: Question?"), (n, "Back EN: Answer."), (n, "Evidence: E01 SRC-X.")]
        cards, problems = x.parse_flashcards(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(cards[0]["front"]["en"], "Question?")
        self.assertEqual(cards[0]["evidence"], [l + "-E01"])
        self.assertTrue(x.parse_flashcards(rows[:4] + rows[5:], l)[1])

    def test_evidence_header_variants(self):
        l = "ADV-AQD-07"
        n = "NORMAL_TEXT"
        evidence, unparsed, problems = x.parse_evidence([(n, "E01/SRC01 | دليل. نص المصدر."),
                                                       (n, "E02 — دليل آخر. نص آخر.")], l)
        self.assertEqual((unparsed, problems), ([], []))
        self.assertEqual([e["id"] for e in evidence["entries"]], [l + "-E01", l + "-E02"])
        self.assertIn("SRC01", evidence["entries"][0]["sourceCodes"])


class SharedCategoryActivityRegression(unittest.TestCase):
    def test_explicit_category_keys_and_ranges(self):
        l = "INT-AQD-08"
        n = "NORMAL_TEXT"
        rows = [(n, l + "-A01 | تصنيف / Classification | v0.1"),
                (n, "اقرأ العبارات. Read the statements."),
                (n, "الفئات / Categories: A نص / Text؛ B شرح / Commentary."),
                (n, "I01 — عبارة / Statement. Key A, E01–E03. صحيح: نص. Correct: Text."),
                (n, "I02 — شرح / Explanation. Key B; E04. صحيح: شرح. Correct: Commentary."),
                (n, "التغذية الراجعة: راجع المصدر. مفتاح A/B.")]
        act, unparsed, problems = x.parse_activity(rows, l)
        self.assertEqual((unparsed, problems), ([], []))
        self.assertEqual(act["key"], {"I01": ["A"], "I02": ["B"]})
        self.assertEqual(act["itemEvidence"]["I01"], [l + "-E01", l + "-E02", l + "-E03"])
        self.assertEqual(act["feedback"]["I02"]["correct"]["en"], "Commentary.")
        rows[-1] = (n, "مفتاح B/A.")
        self.assertIn("aggregate activity key disagrees", " ".join(x.parse_activity(rows, l)[2]))
        rows[-1] = (n, "مفتاح A/B.")
        rows[4] = (n, "I02 — شرح / Explanation. Key Z; E04. صحيح: شرح. Correct: Commentary.")
        self.assertIn("unknown category Z", " ".join(x.parse_activity(rows, l)[2]))


class FlashcardEvidenceRangeRegression(unittest.TestCase):
    def test_explicit_ranges(self):
        l = "INT-AQD-13"
        n = "NORMAL_TEXT"
        rows = [(n, l + "-R01 | O1 | دليل / evidence"), (n, "Front AR: سؤال؟"), (n, "Front EN: Question?"),
                (n, "Back AR: جواب."), (n, "Back EN: Answer."), (n, "Evidence E01–E03; E05 SRC-X.")]
        cards, problems = x.parse_flashcards(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(cards[0]["evidence"], [l + "-" + code for code in ("E01", "E02", "E03", "E05")])
        self.assertEqual(cards[0]["locator"], "Evidence E01–E03; E05 SRC-X.")
        rows[-1] = (n, "Evidence E03–E01.")
        self.assertIn("invalid evidence range", " ".join(x.parse_flashcards(rows, l)[1]))


class InlineWordLayoutRegression(unittest.TestCase):
    def test_explicit_key_and_numeric_option(self):
        l = "INT-SAL-07"
        n = "NORMAL_TEXT"
        rows = [(n, "اجتياز 1/1"), (n, l + "-Q01 | O1 | فهم / comparison"),
                (n, "سؤال؟ / Question?"), (n, "ONE — 1"), (n, "TWO — اثنان / Two"),
                (n, "Key TWO. صواب: صحيح. خطأ: راجع. / Correct: Right. Retry: Review. E01/E02."),
                (n, "التوزيع: مثال.")]
        quiz, qs, problems = x.parse_quiz(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(quiz["passMark"], 1)
        self.assertEqual(qs[0]["answer"], "TWO")
        self.assertEqual(qs[0]["options"][0]["text"], {"ar": "1", "en": "1"})
        self.assertEqual(qs[0]["feedback"]["incorrect"], {"ar": "راجع.", "en": "Review."})
        self.assertEqual(qs[0]["evidence"], [l + "-E01", l + "-E02"])
        rows[5] = (n, rows[5][1].replace("Key TWO", "Key MISSING"))
        self.assertIn("missing or invalid key/options", " ".join(x.parse_quiz(rows, l)[2]))
        rows[5] = (n, rows[5][1].replace("Key MISSING", "Key TWO"))
        self.assertTrue(x.parse_quiz(rows[:5], l)[2])

    def test_inline_card_sides(self):
        l = "INT-SAL-07"
        n = "NORMAL_TEXT"
        sides = "وجه: سؤال؟ ظهر: جواب. Front: Question? Back: Answer. E01/E02."
        rows = [(n, l + "-R01 | O1: " + sides),
                (n, l + "-R02 | O2 | دليل / evidence"), (n, sides)]
        cards, problems = x.parse_flashcards(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(len(cards), 2)
        self.assertEqual(cards[0]["front"]["en"], "Question?")
        self.assertEqual(cards[1]["evidence"], [l + "-E01", l + "-E02"])
        self.assertTrue(x.parse_flashcards(rows[:-1], l)[1])


def scenario_classification_doc(lid="INT-SAL-08"):
    n = "NORMAL_TEXT"
    return doc(
        (n, lid + "-A01 — تصنيف | Classification"),
        (n, "lesson_id " + lid + " | O1 | scenario_classification | draft"),
        (n, "التعليمات: صنف."), (n, "Instructions: Classify."),
        (n, lid + "-A01-I01 | O1"), (n, "حالة أولى / First case"),
        (n, "YES — نعم / Yes"), (n, "NO — لا / No"),
        (n, "Key YES. صواب: صحيح. خطأ: راجع. / Correct: Right. Retry: Review. E01/E02."),
        (n, lid + "-A01-I02 | O1"), (n, "حالة ثانية / Second case"),
        (n, "NO — لا / No"), (n, "YES — نعم / Yes"),
        (n, "Key NO. صواب: صحيح. خطأ: راجع. / Correct: Right. Retry: Review. E02."),
        (n, "الإتمام: انتهى."))


class ScenarioClassificationRegression(unittest.TestCase):
    def test_explicit_reordered_categories(self):
        l = "INT-SAL-08"
        rows = x.doc_lines(scenario_classification_doc(l))
        a, un, problems = x.parse_activity(rows, l)
        self.assertEqual((un, problems), ([], []))
        self.assertEqual(a["type"], "classification")
        self.assertEqual(a["key"], {"I01": ["YES"], "I02": ["NO"]})
        self.assertEqual(a["itemEvidence"]["I01"], [l + "-E01", l + "-E02"])
        self.assertEqual(a["feedback"]["I02"]["incorrect"]["en"], "Review.")
        bad = [(style, text.replace("Key NO.", "Key UNKNOWN.")) for style, text in rows]
        self.assertTrue(x.parse_activity(bad, l)[2])
        bad = [(style, text.replace("NO — لا / No", "NO — مختلف / Different") if idx == 11 else text)
               for idx, (style, text) in enumerate(rows)]
        self.assertTrue(x.parse_activity(bad, l)[2])


def audio_text_matching_doc(lid="INT-SAL-07"):
    n = "NORMAL_TEXT"
    return doc(
        (n, lid + "-A01 — مطابقة | Match"),
        (n, "lesson_id " + lid + " | O1 | audio_text_matching | draft"),
        (n, "تعليمات: طابق."), (n, "Instructions: Match."),
        (n, "بنك الأوصاف / Description bank:"),
        (n, "D01 — أول / First"), (n, "D02 — ثان / Second"),
        (n, "بطاقات المادة / Stimulus cards:"),
        (n, "M02"), (n, "نص ثان."), (n, "M01"), (n, "نص أول."), (n, "سطر آخر."),
        (n, "مفاتيح المطابقة / Matching keys:"),
        (n, lid + "-A01-I01 | M01 → D01 | E01. صواب: أول / First. خطأ: راجع. / Correct: أول / First. Retry: Review."),
        (n, lid + "-A01-I02 | M02 → D02 | E02. صواب: ثان / Second. خطأ: راجع. / Correct: ثان / Second. Retry: Review."),
        (n, lid + "-A01-I03 | O1 | تطبيق / application"), (n, "سؤال؟ / Question?"),
        (n, "YES — نعم / Yes"), (n, "NO — لا / No"),
        (n, "Key YES. صواب: صحيح. خطأ: راجع. / Correct: Right. Retry: Review. E01/E02."),
        (n, "الإتمام: انتهى."))


class AudioTextMatchingRegression(unittest.TestCase):
    def test_explicit_mixed_choices(self):
        l = "INT-SAL-07"
        rows = x.doc_lines(audio_text_matching_doc(l))
        a, un, problems = x.parse_activity(rows, l)
        self.assertEqual((un, problems), ([], []))
        self.assertEqual(a["key"], {"I01": ["D01"], "I02": ["D02"], "I03": ["YES"]})
        self.assertEqual(a["items"][0]["text"]["ar"], "نص أول.\nسطر آخر.")
        self.assertEqual(a["items"][0]["text"]["en"], a["items"][0]["text"]["ar"])
        self.assertEqual(a["feedback"]["I01"]["correct"]["en"], "First.")
        self.assertEqual([o["id"] for o in a["items"][2]["options"]], ["YES", "NO"])
        self.assertTrue(x.parse_activity([(s, t.replace("M01 → D01", "M99 → D01")) for s, t in rows], l)[2])


def compact_word_quiz_doc(lid="INT-SAL-08"):
    n = "NORMAL_TEXT"
    return doc(
        (n, "اجتياز 1/1"),
        (n, lid + "-Q01 | O1 | فهم / comparison"),
        (n, "سؤال؟ / Question?"),
        (n, "ONE — أول / First"), (n, "TWO — ثان / Second"),
        (n, "Key TWO. شرح. / Explanation. E01/E02."),
        (n, "التوزيع: مثال."))


class CompactWordQuizRegression(unittest.TestCase):
    def test_source_has_one_explanation_only(self):
        l = "INT-SAL-08"
        rows = x.doc_lines(compact_word_quiz_doc(l))
        quiz, qs, problems = x.parse_quiz(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(quiz["passMark"], 1)
        self.assertEqual(qs[0]["answer"], "TWO")
        self.assertEqual(qs[0]["feedback"], {"correct": {"ar": "شرح.", "en": "Explanation."}})
        self.assertEqual(qs[0]["evidence"], [l + "-E01", l + "-E02"])
        self.assertTrue(x.parse_quiz([(s, t.replace("Key TWO.", "Key WRONG.")) for s, t in rows], l)[2])


def combined_back_cards_doc(lid="INT-SAL-15"):
    n = "NORMAL_TEXT"
    return doc(
        (n, lid + "-R01 | O2/O3 | فرق / Distinction"),
        (n, "وجه: سؤال؟"), (n, "Front: Question?"),
        (n, "ظهر / Back: جواب. / Answer."),
        (n, "المصدر / evidence: E01,E02؛ يتوقف على إقرار المقارنة"),
        (n, "لا تُفعّل قبل الإقرار."))


class CombinedBackCardsRegression(unittest.TestCase):
    def test_explicit_combined_back(self):
        l = "INT-SAL-15"
        rows = x.doc_lines(combined_back_cards_doc(l))
        cards, problems = x.parse_flashcards(rows, l)
        self.assertEqual(problems, [])
        self.assertEqual(cards[0]["objective"], "O2/O3")
        self.assertEqual(cards[0]["back"], {"ar": "جواب.", "en": "Answer."})
        self.assertEqual(cards[0]["evidence"], [l + "-E01", l + "-E02"])
        self.assertIn("يتوقف على إقرار المقارنة", cards[0]["locator"])
        self.assertTrue(x.parse_flashcards([(s, t) for s, t in rows if not t.startswith("Front:")], l)[1])


def draft_metadata_doc(lid="INT-SAL-13"):
    n = "NORMAL_TEXT"
    return doc(
        (n, "v0.1 | مسودة."),
        (n, "البيانات: عنوان | Title. level=INT، course_code=SAL، order=13/15. الوحدة تحتاج مطابقة. وصف: وصف. Description: Description."),
        (n, "هدف المنهج: هدف. O1 نتيجة؛ O2 تطبيق. المحاور بالترتيب: نص. متطلبات مساندة: INT-SAL-01؛ لا رابط."),
        (n, "القراءة: تقديرية."))


def unitless_metadata_doc():
    n = "NORMAL_TEXT"
    return doc(
        (n, "المستوى INT، المسار SAL، الترتيب 10/15. عنوان / Title. v0.1، تاريخ."),
        (n, "وصف AR: وصف. EN: Description. هدف المنهج: هدف. O1 نتيجة / Outcome. المحاور: نص."))


class ReviewVariantsRegression(unittest.TestCase):
    def test_unitless(self):
        c, problems = x.parse_review_log(x.doc_lines(unitless_metadata_doc()), "INT-SAL-10")
        self.assertEqual(problems, [])
        self.assertEqual(c["trackOrder"], 10)
        self.assertNotIn("unit", c)
        self.assertEqual(c["title"]["en"], "Title")

    def test_arabic_only_outcomes(self):
        c, problems = x.parse_review_log(x.doc_lines(draft_metadata_doc()), "INT-SAL-13")
        self.assertEqual(problems, [])
        self.assertEqual(c["objective"]["en"], "")
        self.assertNotIn("unit", c)
        self.assertEqual(c["prerequisites"], ["INT-SAL-01"])
        self.assertIn("requires human review", c["internal"]["review"][-1])
        self.assertTrue(x.parse_review_log(x.doc_lines(draft_metadata_doc()), "INT-SAL-14")[1])


def variable_scenario_doc(lid="INT-SAL-09", mode="branching_decision_chart"):
    n = "NORMAL_TEXT"
    return doc(
        (n, lid + "-A01 — حالات | Cases"),
        (n, "lesson_id " + lid + " | O1 | " + mode + " | draft"),
        (n, "تعليمات: اختر."), (n, "Instructions: Choose."),
        (n, lid + "-A01-I01 | O1 | P01"), (n, "حالة أولى / First case"),
        (n, "YES — نعم / Yes"), (n, "NO — لا / No"),
        (n, "Key YES. صواب: صحيح. خطأ: راجع. / Correct: Right. Retry: Review. E01/E02."),
        (n, lid + "-A01-I02 | O1 | P02"), (n, "حالة ثانية / Second case"),
        (n, "REFER — إحالة / Refer"), (n, "NO — لا / No"),
        (n, "Key REFER. صواب: صحيح. خطأ: راجع. / Correct: Right. Retry: Review. E02."),
        (n, "حالة المحاكاة: الإتمام 2/2."))


class VariableScenarioRegression(unittest.TestCase):
    def test_per_item_choices(self):
        for mode in ("branching_decision_chart", "branching scenario + single choice", "scenario_classification"):
            l = "INT-SAL-09"
            rows = x.doc_lines(variable_scenario_doc(l, mode))
            a, un, problems = x.parse_activity(rows, l)
            self.assertEqual((un, problems), ([], []))
            self.assertEqual(a["type"], "scenario")
            self.assertEqual(a["categories"], [])
            self.assertEqual([o["id"] for o in a["items"][0]["options"]], ["YES", "NO"])
            self.assertEqual([o["id"] for o in a["items"][1]["options"]], ["REFER", "NO"])
            self.assertEqual(a["key"], {"I01": ["YES"], "I02": ["REFER"]})
            self.assertTrue(x.parse_activity([(s, t.replace("Key REFER.", "Key YES.")) for s, t in rows], l)[2])


def keyed_matching_doc():
    l = "INT-SAL-15"
    n = "NORMAL_TEXT"
    return doc((n, l + "-A01 | طابق | Match"),
               (n, "lesson_id=" + l + "؛ type=matching؛ draft"),
               (n, "طابق الحالة. Match each case."),
               (n, "A = أول / First؛ B = ثان / Second."),
               (n, l + "-A01-I01 | C01 | O1"), (n, "حالة أولى."), (n, "First case."),
               (n, "key=A; evidence=E01,E02"),
               (n, "صحيح: صواب. Correct: Right. عند الخطأ: راجع. Retry: Review."),
               (n, "مفتاح المطابقة: I01=A؛ لا بدائل."))


def private_plan_doc():
    l = "INT-SAL-14"
    n = "NORMAL_TEXT"
    return doc((n, l + "-A01 | خطة | Plan"),
               (n, "lesson_id=" + l + "؛ activity_type=open_task؛ draft"),
               (n, "التعليمات: اختر نموذجًا. Choose a model."),
               (n, "فرضيات: حالة خيالية. Fictional case."),
               (n, "الخيارات المرجعية: F01 مثال E01؛ F02 مثال E02."),
               (n, "C01 | I01 | O1/O3 — مثال. Example."),
               (n, "نموذج: جواب. Model: Answer. F01. تلميح: راجع. Hint: Review."),
               (n, "قالب الجدول الخاص | Private plan template"),
               (n, "اليوم الافتراضي / Fictional day | وقت الصلاة / Prayer window."),
               (n, "معايير مراجعة ذاتية: مثال. Self-review: Example."),
               (n, "تغذية راجعة: راجع. If the choice matches, revise. البدائل الصحيحة: أي خطة. Completion mode: optional. No automated grading, no tracking."))


class MatchingPrivatePlanRegression(unittest.TestCase):
    def test_explicit_aggregate_matching(self):
        rows = x.doc_lines(keyed_matching_doc())
        a, un, problems = x.parse_activity(rows, "INT-SAL-15")
        self.assertEqual((un, problems), ([], []))
        self.assertEqual(a["key"], {"I01": ["A"]})
        self.assertEqual(a["feedback"]["I01"]["incorrect"]["en"], "Review.")
        self.assertEqual(a["itemEvidence"]["I01"], ["INT-SAL-15-E01", "INT-SAL-15-E02"])
        self.assertTrue(x.parse_activity([(s, t.replace("I01=A", "I01=B")) for s, t in rows], "INT-SAL-15")[2])

    def test_private_plan_never_graded_or_tracked(self):
        rows = x.doc_lines(private_plan_doc())
        a, un, problems = x.parse_activity(rows, "INT-SAL-14")
        self.assertEqual((un, problems), ([], []))
        self.assertTrue(a["private"])
        self.assertFalse(a["trackCompletion"])
        self.assertEqual(a["key"], {})
        self.assertIn("Hint: Review.", a["feedback"]["I01"]["correct"]["en"])
        self.assertIn("F01", a["instructions"]["en"])
        self.assertTrue(x.parse_activity([(s, t.replace("no tracking", "tracking")) for s, t in rows], "INT-SAL-14")[2])


def case_study_doc():
    l = "INT-SAL-12"
    n = "NORMAL_TEXT"
    return doc((n, l + "-A01 | حالات | Cases"),
               (n, "lesson_id=" + l + " | case_study | draft"),
               (n, "التعليمات: اختر. Choose."),
               (n, "C01 | O1 | مذهب | حالة."),
               (n, "A case."),
               (n, "A: نعم / Yes. B: لا / No."),
               (n, "Key A (مشروط بإقرار المختص). شرح / Explanation. عند الخطأ راجع / Review. E01,E02."),
               (n, "completion_mode=بعد الإقرار"),
               (n, "حالة المراجعة: معلق."))


def decision_tree_doc():
    l = "INT-SAL-13"
    n = "NORMAL_TEXT"
    return doc((n, l + "-A01 | مخطط | Chart"),
               (n, "lesson_id=" + l + "; activity_type=decision_tree; draft"),
               (n, "اختر. Choose."),
               (n, l + "-A01-I01 | C01 | O1"),
               (n, "حالة."), (n, "A case."),
               (n, "A: نعم / Yes"), (n, "B: لا / No"),
               (n, "المفتاح: A (T01+T02). صحيح: نعم / Yes؛ شرح. Correct: Yes; explanation. عند الخطأ: راجع. Retry: Review. E01.."),
               (n, "completion_mode=بعد الإقرار"))


class CaseDecisionRegression(unittest.TestCase):
    def test_inline_case_options_and_pending_key(self):
        rows = x.doc_lines(case_study_doc())
        a, un, problems = x.parse_activity(rows, "INT-SAL-12")
        self.assertEqual((un, problems), ([], []))
        self.assertEqual(a["key"], {"C01": ["A"]})
        self.assertEqual(a["items"][0]["keyQualifier"], "مشروط بإقرار المختص")
        self.assertIn("معلق", a["reviewNote"])
        self.assertEqual(a["feedback"]["C01"]["incorrect"]["en"], "Review.")
        self.assertTrue(x.parse_activity([(s, t.replace("Key A", "Key C")) for s, t in rows], "INT-SAL-12")[2])

    def test_decision_tree_text_fallback(self):
        rows = x.doc_lines(decision_tree_doc())
        a, un, problems = x.parse_activity(rows, "INT-SAL-13")
        self.assertEqual((un, problems), ([], []))
        self.assertEqual(a["items"][0]["keyQualifier"], "T01+T02")
        self.assertEqual(a["key"], {"I01": ["A"]})
        self.assertEqual(a["itemEvidence"]["I01"], ["INT-SAL-13-E01"])
        self.assertEqual(a["feedback"]["I01"]["incorrect"]["en"], "Review.")


def numbered_quiz_doc(lid="INT-SAL-13", inline=False):
    n = "NORMAL_TEXT"
    header = [(n, "النجاح 1/1"), (n, lid + "-Q01 | O1 | فهم / Understanding | tags=test"),
              (n, "سؤال؟"), (n, "Question?")]
    if inline:
        body = [(n, "O01 نعم / Yes"), (n, "O02 لا / No"),
                (n, "key=O01. صحيح: جواب. Correct: Answer."),
                (n, "عند الخطأ: راجع. Retry: Review. E01/SRC-X؛ مصدر.")]
    else:
        body = [(n, "O01: نعم / Yes"), (n, "O02: لا / No"), (n, "key=O01"),
                (n, "صحيح / correct: جواب. / Answer."),
                (n, "عند الخطأ / retry: راجع. / Review."),
                (n, "التوثيق / source: E01؛ مصدر.")]
    return doc(*(header + body + [(n, "المفاتيح: Q01 O01؛ لا تفعيل قبل الإقرار.")]))


class NumberedQuizRegression(unittest.TestCase):
    def test_both_numbered_formats(self):
        for inline in (True, False):
            l = "INT-SAL-13"
            rows = x.doc_lines(numbered_quiz_doc(l, inline))
            quiz, qs, problems = x.parse_quiz(rows, l)
            self.assertEqual(problems, [])
            self.assertEqual(quiz["passMark"], 1)
            self.assertEqual(qs[0]["answer"], "O01")
            self.assertEqual(qs[0]["feedback"]["incorrect"]["en"], "Review.")
            self.assertEqual(qs[0]["evidence"], [l + "-E01"])
            self.assertTrue(x.parse_quiz([(s, t.replace("Q01 O01", "Q01 O02")) for s, t in rows], l)[2])


def fasting_variant_docs():
    n = "NORMAL_TEXT"
    l = "INT-FST-06"
    quiz = numbered_quiz_doc(l)
    # Construct the original punctuation variant, rather than normalizing the input.
    quiz = doc(*[(s, t.replace("المفاتيح:", "المفاتيح")) for s, t in x.doc_lines(quiz)])
    cards = doc((n, l + "-R01 | O1 | دليل / evidence"),
                (n, "وجه: سؤال؟"), (n, "Front: Question?"),
                (n, "ظهر / Back: جواب / Answer"),
                (n, "المصدر / evidence: E01"),
                (n, "R01 بعد إقرار المقارنة. لا تفعيل قبل المراجعة."))
    review = doc((n, "v0.1 | مسودة"),
                 (n, "البيانات: الصيام | Fasting. level=INT؛ course_code=FST؛ order=6/10. اسم الوحدة يطابق مع المنهج قبل إدخال البيانات؛ لا معرف مخترع. وصف: وصف. Description: Description."),
                 (n, "هدف المنهج: يميز. O1 يفرق؛ O2 يقارن؛ O3 يحدد. محاور المنهج: العذر؛ الخلاف."))
    return quiz, cards, review


class FastingLayoutRegression(unittest.TestCase):
    def test_quiz_without_colon(self):
        quiz, _, _ = fasting_variant_docs()
        q, qs, problems = x.parse_quiz(x.doc_lines(quiz), "INT-FST-06")
        self.assertEqual(problems, [])
        self.assertEqual(qs[0]["answer"], "O01")
        self.assertIn("لا تفعيل", q["sourceReview"])

    def test_preserve_card_review_note(self):
        _, cards, _ = fasting_variant_docs()
        out, problems = x._parse_flashcards_combined_back(x.doc_lines(cards), "INT-FST-06")
        self.assertEqual(problems, [])
        self.assertIn("لا تفعيل", out[0]["sourceText"][-1])

    def test_metadata_variants(self):
        _, _, review = fasting_variant_docs()
        for heading in ("المحاور", "المحاور حسب المنهج", "محاور المنهج"):
            rows = [(s, t.replace("محاور المنهج", heading)) for s, t in x.doc_lines(review)]
            card, problems = x._parse_draft_metadata_card(rows, "INT-FST-06")
            self.assertEqual(problems, [])
            self.assertEqual(card["trackOrder"], 6)
            self.assertEqual(card["objective"]["en"], "")


def shared_case_doc(lid="INT-FST-08", separate=False):
    n = "NORMAL_TEXT"
    header = [(n, lid + "-A01 — حالات | Cases"),
              (n, "lesson_id=" + lid + "؛ type=classification؛ order=1؛ مسودة."),
              (n, "اقرأ الحالات. Read the cases."),
              (n, "A: نعم / Yes؛ B: لا / No.")]
    body = []
    for i, opt in enumerate(("A", "B"), 1):
        body += [(n, f"{lid}-A01-I{i:02d} | C{i:02d} | O1"),
                 (n, "حالة."), (n, "Case."), (n, "key=" + opt)]
        body += ([(n, "صحيح: جواب."), (n, "Correct: Answer."),
                  (n, "عند الخطأ: راجع. / Retry: Review.")] if separate else
                 [(n, "صحيح / Correct: جواب. / Answer."),
                  (n, "عند الخطأ / Retry: راجع. / Review.")])
        body += [(n, "Evidence: E01,E02")]
    return doc(*(header + body + [(n, "المفاتيح A/B؛ لا تفعيل قبل المراجعة. completion_mode=practice only after review.")]))

class SharedCaseBankRegression(unittest.TestCase):
    def test_shared_bank_and_ordered_summary(self):
        for separate in (True, False):
            rows = x.doc_lines(shared_case_doc(separate=separate))
            a, un, pr = x.parse_activity(rows, "INT-FST-08")
            self.assertEqual((un, pr), ([], []))
            self.assertEqual(a["key"], {"I01": ["A"], "I02": ["B"]})
            self.assertEqual(a["feedback"]["I01"]["correct"]["en"], "Answer.")
            self.assertEqual(a["itemEvidence"]["I02"], ["INT-FST-08-E01", "INT-FST-08-E02"])
            self.assertIn("لا تفعيل", a["completion"])
            self.assertTrue(x.parse_activity([(s, t.replace("المفاتيح A/B", "المفاتيح B/A")) for s, t in rows], "INT-FST-08")[2])


def compact_fasting_doc():
    n = "NORMAL_TEXT"
    l = "INT-FST-03"
    return doc((n, l + "-A01 | مخطط | Timeline"),
               (n, "type=timeline؛ 6–8 دقائق؛ use text fallback."),
               (n, "I01 | C01 | O1: سؤال؟ / Question?"),
               (n, "A نعم / Yes؛ B لا / No. key=A. صحيح: جواب. Retry: Review. E01,E02."),
               (n, "I02 | O2: نقطتان؟ / Two points?"),
               (n, "A T02/T03؛ B T04/T09. key=B. جواب. Correct: Answer. E03–E05."),
               (n, "المفاتيح A/B؛ لا تفعيل قبل المراجعة."))


def fasting_private_plan_doc():
    n = "NORMAL_TEXT"
    return doc((n, "INT-FST-09-A01 — خطة | Plan"),
               (n, "lesson_id=INT-FST-09؛ type=self_plan؛ completion_mode=self_review_only."),
               (n, "سياق افتراضي. / Fictional context."),
               (n, "I01 | O1 | سؤال / Question. نموذج: مثال."),
               (n, "نموذج كامل AR: نموذج."), (n, "Model EN: Model."),
               (n, "معايير المراجعة الذاتية / self-check: E01–E03؛ لا تخزين."))


class CompactFastingRegression(unittest.TestCase):
    def test_compact_choices_and_partial_feedback(self):
        rows = x.doc_lines(compact_fasting_doc())
        a, un, pr = x.parse_activity(rows, "INT-FST-03")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["key"], {"I01": ["A"], "I02": ["B"]})
        self.assertEqual(a["feedback"]["I01"]["correct"]["en"], "")
        self.assertEqual(a["feedback"]["I01"]["incorrect"]["en"], "Review.")
        self.assertEqual(a["itemEvidence"]["I02"], ["INT-FST-03-E03", "INT-FST-03-E04", "INT-FST-03-E05"])

    def test_private_plan_never_tracks_completion(self):
        a, un, pr = x.parse_activity(x.doc_lines(fasting_private_plan_doc()), "INT-FST-09")
        self.assertEqual((un, pr), ([], []))
        self.assertTrue(a["private"])
        self.assertFalse(a["trackCompletion"])
        self.assertEqual(a["key"], [])
        self.assertEqual(a["feedback"]["fullModel"]["correct"]["en"], "Model.")


def tagged_option_quiz_doc(ordered=False, wrong=False):
    n, lid = "NORMAL_TEXT", "INT-ZAK-04"
    summary = "المفتاح Q01–02 O02/O01." if ordered else "مفتاح Q01:O02 Q02:O01."
    if wrong:
        summary = summary.replace("O02", "O01", 1)
    return doc((n, lid + "-QUIZ | اختبار | Quiz"), (n, "النجاح 2/2."),
               (n, lid + "-Q01 | O1 | فهم/understanding | tag: example"),
               (n, "سؤال؟ / Question?"), (n, "O01 أ / A"), (n, "O02 ب / B"),
               (n, "المفتاح O02. الصواب: جواب. Correct: Answer. الخطأ: راجع. Retry: Review. E01/E02؛ S01."),
               (n, lid + "-Q02 | O1/O2 | تطبيق/application | tag: example"),
               (n, "مثال؟ / Example?"), (n, "O01 أ / A"), (n, "O02 ب / B"),
               (n, "key O01. الصواب: جواب. Correct: Answer. الخطأ: راجع. Retry: Review. E03–E05."),
               (n, summary))


class TaggedOptionQuizRegression(unittest.TestCase):
    def test_explicit_option_ids_feedback_and_compound_objectives(self):
        for ordered in (False, True):
            rows = x.doc_lines(tagged_option_quiz_doc(ordered=ordered))
            q, qs, problems = x.parse_quiz(rows, "INT-ZAK-04")
            self.assertEqual(problems, [])
            self.assertEqual(q["passMark"], 2)
            self.assertEqual([v["answer"] for v in qs], ["O02", "O01"])
            self.assertEqual(qs[1]["objective"], "O1/O2")
            self.assertEqual(qs[0]["feedback"]["incorrect"], {"ar": "راجع.", "en": "Review."})
            self.assertEqual(qs[1]["evidence"], ["INT-ZAK-04-E03", "INT-ZAK-04-E04", "INT-ZAK-04-E05"])
            self.assertEqual(qs[0]["locator"], "E01/E02؛ S01.")

    def test_conflicting_or_missing_key_is_not_inferred(self):
        rows = x.doc_lines(tagged_option_quiz_doc(wrong=True))
        self.assertIn("aggregate key does not match individual keys", x.parse_quiz(rows, "INT-ZAK-04")[2])
        rows = [(s, t) for s, t in x.doc_lines(tagged_option_quiz_doc()) if not t.startswith("key O01.")]
        self.assertIn("INT-ZAK-04-Q02: missing or invalid answer", x.parse_quiz(rows, "INT-ZAK-04")[2])


def one_paragraph_cards_doc(labelled=False, ambiguous=False):
    n, lid = "NORMAL_TEXT", "INT-ETH-01"
    if labelled:
        row = "R01 O1 فرق / distinction: سؤال؟ / Question? ظهر / Back: جواب. / Answer. E01/E02؛ S01."
    elif ambiguous:
        row = f"R01 {lid}-R01 | O1 | E01/E02 | سؤال؟ / Question without marker جواب. / Answer."
    else:
        row = f"R01 {lid}-R01 | O1 | E01/E02 | سؤال؟ / Question? جواب. / Answer."
    return doc((n, lid + " | Cards"), (n, row), (n, "مراجعة 1 و3 و7 يومًا."))


class OneParagraphCardsRegression(unittest.TestCase):
    def test_explicit_and_unambiguous_card_boundaries(self):
        for labelled in (False, True):
            cards, problems = x.parse_flashcards(x.doc_lines(one_paragraph_cards_doc(labelled)), "INT-ETH-01")
            self.assertEqual(problems, [])
            self.assertEqual(cards[0]["id"], "INT-ETH-01-R01")
            self.assertEqual(cards[0]["front"], {"ar": "سؤال؟", "en": "Question?"})
            self.assertEqual(cards[0]["back"], {"ar": "جواب.", "en": "Answer."})
            self.assertEqual(cards[0]["evidence"], ["INT-ETH-01-E01", "INT-ETH-01-E02"])
        rows = [("NORMAL_TEXT", "INT-HAJ-07-R01 | O1 | مصطلح | E05 | سؤال؟ / Question? جواب. / Answer.")]
        cards, problems = x.parse_flashcards(rows, "INT-HAJ-07")
        self.assertEqual(problems, [])
        self.assertEqual(cards[0]["id"], "INT-HAJ-07-R01")
        self.assertEqual(cards[0]["kind"], {"ar": "مصطلح", "en": ""})

    def test_ambiguous_boundary_is_refused(self):
        cards, problems = x.parse_flashcards(x.doc_lines(one_paragraph_cards_doc(ambiguous=True)), "INT-ETH-01")
        self.assertEqual(cards, [])
        self.assertIn("INT-ETH-01-R01: ambiguous inline card boundaries", problems)


def source_prefixed_evidence_doc(invalid=False):
    n = "NORMAL_TEXT"
    rows = [(n, "INT-QUR-02 | Evidence"), (n, "ملاحظة أولى."),
            (n, "E01 SRC-TEST-A/SRC-TEST-B — مصدر. «نص تجريبي». / Test explanation. https://example.org/a"),
            (n, "E02/SRC02: نص تجريبي. / Test evidence."),
            (n, "S01: دراسة. / Study."), (n, "Mapping: E01/E02."),
            (n, "تحديث التحقق: ملاحظة أصلية.")]
    if invalid:
        rows.extend([(n, "E02/SRC03: duplicate."), (n, "E03/SRC04:")])
    return doc(*rows)


class SourcePrefixedEvidenceRegression(unittest.TestCase):
    def test_explicit_ids_and_source_text(self):
        rows = x.doc_lines(source_prefixed_evidence_doc())
        evidence, unparsed, problems = x.parse_evidence(rows, "INT-QUR-02")
        self.assertEqual((unparsed, problems), ([], []))
        a, b = evidence["entries"]
        self.assertEqual([a["id"], b["id"]], ["INT-QUR-02-E01", "INT-QUR-02-E02"])
        self.assertEqual(a["sourceCodes"], ["SRC-TEST-A", "SRC-TEST-B"])
        self.assertEqual(a["quotes"], ["«نص تجريبي»"])
        self.assertEqual(a["urls"], ["https://example.org/a"])
        self.assertEqual(a["parts"][0]["label"], "E01 SRC-TEST-A/SRC-TEST-B —")
        self.assertEqual(b["parts"][0]["text"], ["نص تجريبي. / Test evidence."])
        self.assertIn("Mapping: E01/E02.", evidence["notes"])
        self.assertIn("تحديث التحقق: ملاحظة أصلية.", evidence["notes"])

    def test_duplicate_and_empty_entry_are_refused(self):
        rows = x.doc_lines(source_prefixed_evidence_doc(invalid=True))
        evidence, _, problems = x.parse_evidence(rows, "INT-QUR-02")
        self.assertEqual(len(evidence["entries"]), 2)
        self.assertIn("INT-QUR-02-E02: duplicate id or missing evidence text", problems)
        self.assertIn("INT-QUR-02-E03: duplicate id or missing evidence text", problems)


def plain_category_activity_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-ETH-03-A01 | تصنيف أمثلة / Example classification | v0.1 | O1–O3"),
               (n, "اختر الفئة. / Select the category."),
               (n, "F01 فئة أولى / First category"), (n, "F02 فئة ثانية / Second category"),
               (n, "I01 مثال أول. / First example. key F01 E01/E02. صحيح: جواب. Correct: Answer. خطأ: راجع. Incorrect: Review."),
               (n, "I02 مثال ثان. / Second example. key F02 E03–E05. صحيح: جواب. Correct: Answer. خطأ: راجع. Incorrect: Review."),
               (n, "completion formative؛ keys F02/F02." if wrong else "completion formative؛ keys F01/F02. لا درجة."))


class PlainCategoryActivityRegression(unittest.TestCase):
    def test_explicit_category_and_key(self):
        rows = x.doc_lines(plain_category_activity_doc())
        a, un, pr = x.parse_activity(rows, "INT-ETH-03")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["type"], "classification")
        self.assertEqual(a["key"], {"I01": ["F01"], "I02": ["F02"]})
        self.assertEqual(a["itemEvidence"]["I02"], ["INT-ETH-03-E03", "INT-ETH-03-E04", "INT-ETH-03-E05"])
        self.assertEqual(a["feedback"]["I01"]["incorrect"]["en"], "Review.")
        self.assertIn("لا درجة", a["completion"])

    def test_aggregate_mismatch_refused(self):
        rows = x.doc_lines(plain_category_activity_doc(wrong=True))
        self.assertIn("aggregate activity key disagrees with item keys", x.parse_activity(rows, "INT-ETH-03")[2])


def numeric_tagged_quiz_doc(spaced=False, wrong=False):
    n, lid = "NORMAL_TEXT", "INT-ZAK-03"
    opts = "O01 25% O02 2.5% O03 0.25%" if spaced else "O01 25% | O02 2.5% | O03 0.25%"
    return doc((n, lid + "-QUIZ | اختبار | Quiz"), (n, "النجاح 2/2."),
               (n, lid + "-Q01 | O1 | فهم/understanding | tag: example"),
               (n, "سؤال؟ / Question?"), (n, opts),
               (n, "key O02. الصواب: جواب. Correct: Answer. الخطأ: راجع. Retry: Review. E01."),
               (n, lid + "-Q02 | O1 | فهم/understanding | tag: example"),
               (n, "سؤال؟ / Question?"), (n, "O01 أ / A"), (n, "O02 ب / B"),
               (n, "key O01. الصواب: جواب. Correct: Answer. الخطأ: راجع. Retry: Review. E02."),
               (n, "مفتاح الأسئلة: O01/O01." if wrong else "مفتاح الأسئلة: O02/O01."))


def separate_prose_review_doc(pipe=False, wrong=False):
    n = "NORMAL_TEXT"
    ordinal = "3" if wrong else "2"
    placement = f"INT | ZAK | الوحدة الأولى | الدرس {ordinal} من 10 | v0.1 | تاريخ" if pipe else f"المستوى INT، المسار ZAK، الوحدة الأولى، الترتيب {ordinal} من 10؛ v0.1، تاريخ."
    return doc((n, "INT-ZAK-02 | سجل مراجعة الدرس | Review"),
               (n, "عنوان | Title" if pipe else "عنوان — Title"), (n, placement),
               (n, "الهدف المنهجي: هدف. O1 نتيجة؛ O2 تطبيق. وصف: وصف عربي. Description: English description. المتطلب INT-ZAK-01 محفوظ. المحاور: موضوع."),
               (n, "المقالان 100 كلمة."), (n, "الحالة: مسودة غير معتمدة."),
               (n, "ملف — https://docs.google.com/document/d/ExampleFileID/edit"))


class ZakahProseRegression(unittest.TestCase):
    def test_numeric_options_preserve_shared_symbols(self):
        for spaced in (True, False):
            q, qs, problems = x.parse_quiz(x.doc_lines(numeric_tagged_quiz_doc(spaced)), "INT-ZAK-03")
            self.assertEqual(problems, [])
            self.assertEqual(qs[0]["options"][1], {"id": "O02", "text": {"ar": "2.5%", "en": "2.5%"}})
            self.assertEqual(qs[0]["answer"], "O02")
        self.assertIn("aggregate key does not match individual keys", x.parse_quiz(x.doc_lines(numeric_tagged_quiz_doc(wrong=True)), "INT-ZAK-03")[2])

    def test_separate_prose_metadata_preserves_missing_translation(self):
        for pipe in (True, False):
            card, problems = x.parse_review_log(x.doc_lines(separate_prose_review_doc(pipe)), "INT-ZAK-02")
            self.assertEqual(problems, [])
            self.assertEqual(card["title"], {"ar": "عنوان", "en": "Title"})
            self.assertEqual(card["description"], {"ar": "وصف عربي.", "en": "English description."})
            self.assertEqual(card["objective"]["en"], "")
            self.assertEqual(card["trackOrder"], 2)
            self.assertIn("INT-ZAK-01", card["prerequisitesText"])
            self.assertIn("الحالة: مسودة غير معتمدة.", card["internal"]["review"])
        self.assertIn("INT-ZAK-02: placement disagrees with lesson id", x.parse_review_log(x.doc_lines(separate_prose_review_doc(wrong=True)), "INT-ZAK-02")[1])


def prose_category_activity_doc(inline=False, wrong=False):
    n = "NORMAL_TEXT"
    header = [(n, "INT-ZAK-07-A01 | تصنيف حالات | Classification of cases"), (n, "التعليمات: اختر الفئة. / Select the category.")]
    bank = [(n, "الفئات / targets: F01 فئة أولى / First category; F02 فئة ثانية / Second category.")] if inline else [
        (n, "الفئات / Categories:"), (n, "F01 فئة أولى / First category"), (n, "F02 فئة ثانية / Second category.")]
    return doc(*(header + bank + [
        (n, "I01 مثال أول. / First example. key F01. الصواب: جواب. Correct: Answer. الخطأ: راجع. Retry: Review. E01–03."),
        (n, "I02 مثال ثان. / Second example. key F02. صواب: راجع E04. Correct: Answer. خطأ: راجع. Retry: Review."),
        (n, "مفتاح F02/F02. مهمة مفتوحة بلا درجة." if wrong else "مفتاح F01/F02. مهمة مفتوحة بلا درجة.")]))


class ProseCategoryRegression(unittest.TestCase):
    def test_explicit_category_and_evidence_ranges(self):
        for inline in (True, False):
            a, un, pr = x.parse_activity(x.doc_lines(prose_category_activity_doc(inline)), "INT-ZAK-07")
            self.assertEqual((un, pr), ([], []))
            self.assertEqual(a["type"], "classification")
            self.assertEqual(a["key"], {"I01": ["F01"], "I02": ["F02"]})
            self.assertEqual(a["itemEvidence"]["I01"], ["INT-ZAK-07-E01", "INT-ZAK-07-E02", "INT-ZAK-07-E03"])
            self.assertEqual(a["itemEvidence"]["I02"], ["INT-ZAK-07-E04"])
            self.assertIn("مهمة مفتوحة", a["completion"])

    def test_summary_conflict_refused(self):
        self.assertIn("aggregate activity key disagrees with item keys", x.parse_activity(x.doc_lines(prose_category_activity_doc(wrong=True)), "INT-ZAK-07")[2])


def pipe_simulation_activity_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-ZAK-04-A01 | مثال حسابي | Calculation example"),
               (n, "فرضيات: أرقام وهمية. / Fictional numbers."),
               (n, "I01: ما العدد؟ / Which number? O01 2.5 | O02 10,000 | O03 5%. key O02. الصواب: جواب. Correct: Answer. الخطأ: راجع. Retry: Review. E01/E02."),
               (n, "I02 ما التصنيف؟ / Which type? O01 أول / First | O02 ثان / Second | O03 ثالث / Third. key O01. صواب جواب؛ Correct: Answer. خطأ: راجع. Retry: Review. E03–E05."),
               (n, "مهمة مفتوحة: نموذج غير محسوب. / Ungraded example."),
               (n, "المفتاح: O01/O01." if wrong else "المفتاح: O02/O01."))


class PipeSimulationRegression(unittest.TestCase):
    def test_numeric_and_bilingual_options(self):
        a, un, pr = x.parse_activity(x.doc_lines(pipe_simulation_activity_doc()), "INT-ZAK-04")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["type"], "scenario")
        self.assertEqual(a["key"], {"I01": ["O02"], "I02": ["O01"]})
        self.assertEqual(a["items"][0]["options"][1], {"id": "O02", "text": {"ar": "10,000", "en": "10,000"}})
        self.assertEqual(a["items"][1]["options"][0]["text"], {"ar": "أول", "en": "First"})
        self.assertEqual(a["itemEvidence"]["I02"], ["INT-ZAK-04-E03", "INT-ZAK-04-E04", "INT-ZAK-04-E05"])
        self.assertIn("مهمة مفتوحة", a["completion"])

    def test_conflicting_keys_refused(self):
        self.assertIn("aggregate simulation key disagrees with item keys", x.parse_activity(x.doc_lines(pipe_simulation_activity_doc(wrong=True)), "INT-ZAK-04")[2])


def inline_key_comparison_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-ZAK-01-A01 — مقارنة | Comparison"),
               (n, "lesson_id=INT-ZAK-01؛ type=comparison؛ order=1؛"),
               (n, "I01 | O1 | سؤال؟ / Question? key=A؛ A=أول / First; B=ثان / Second. صحيح: جواب. الخطأ: راجع. / Review. E01,E02."),
               (n, "I02 | O2 | مثال؟ / Example? key=B؛ A=أول / First; B=ثان / Second. الصحيح: جواب. / Answer. E03–E05."),
               (n, "مهمة مفتوحة: نموذج غير محسوب. / Model. المفاتيح A/A." if wrong else "مهمة مفتوحة: نموذج غير محسوب. / Model. المفاتيح A/B."))


class InlineKeyComparisonRegression(unittest.TestCase):
    def test_explicit_comparison_keys_and_missing_translation(self):
        a, un, pr = x.parse_activity(x.doc_lines(inline_key_comparison_doc()), "INT-ZAK-01")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["key"], {"I01": ["A"], "I02": ["B"]})
        self.assertEqual(a["feedback"]["I01"]["correct"], {"ar": "جواب.", "en": ""})
        self.assertEqual(a["feedback"]["I01"]["incorrect"]["en"], "Review.")
        self.assertEqual(a["itemEvidence"]["I02"], ["INT-ZAK-01-E03", "INT-ZAK-01-E04", "INT-ZAK-01-E05"])

    def test_summary_conflict_refused(self):
        self.assertIn("aggregate comparison key disagrees with item keys", x.parse_activity(x.doc_lines(inline_key_comparison_doc(wrong=True)), "INT-ZAK-01")[2])


def explicit_card_sides_doc():
    n = "NORMAL_TEXT"
    return doc((n, "INT-ZAK-03-R01 | O3 | مصطلح / term"),
               (n, "وجه: سؤال؟ / Front: Question?"),
               (n, "ظهر: 1/40 = 2.5%. / Back: One fortieth, or 2.5%. E01؛ S01 source."),
               (n, "المراجعة بعد 1 و3 أيام."))


class ExplicitCardSidesRegression(unittest.TestCase):
    def test_numeric_arabic_side_and_locator(self):
        cards, problems = x.parse_flashcards(x.doc_lines(explicit_card_sides_doc()), "INT-ZAK-03")
        self.assertEqual(problems, [])
        self.assertEqual(cards[0]["front"], {"ar": "سؤال؟", "en": "Question?"})
        self.assertEqual(cards[0]["back"], {"ar": "1/40 = 2.5%.", "en": "One fortieth, or 2.5%."})
        self.assertEqual(cards[0]["evidence"], ["INT-ZAK-03-E01"])
        self.assertEqual(cards[0]["locator"], "E01؛ S01 source.")


def shared_prose_cases_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-ZAK-10-A01 | مقارنة | Comparison"),
               (n, "lesson_id INT-ZAK-10 | v0.1 draft."),
               (n, "الحالات / cases: C01 حالة أولى. / First case. C02 حالة ثانية. / Second case."),
               (n, "I01 سؤال؟ / Question? options C01/C02; key C01. صواب: جواب. Correct: Answer. خطأ: راجع. Retry: Review. E01."),
               (n, "I02 مثال؟ / Example? key C02. صواب: جواب. Correct: Answer. خطأ: راجع. Retry: Review. E02/E03."),
               (n, "المفاتيح C01/C01. مهمة مفتوحة بلا درجة." if wrong else "المفاتيح C01/C02. مهمة مفتوحة بلا درجة."))


class SharedProseCasesRegression(unittest.TestCase):
    def test_explicit_bank_and_keys(self):
        a, un, pr = x.parse_activity(x.doc_lines(shared_prose_cases_doc()), "INT-ZAK-10")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["key"], {"I01": ["C01"], "I02": ["C02"]})
        self.assertEqual(a["items"][0]["options"], a["items"][1]["options"])
        self.assertEqual(a["items"][0]["options"][1], {"id": "C02", "text": {"ar": "حالة ثانية.", "en": "Second case."}})
        self.assertEqual(a["itemEvidence"]["I02"], ["INT-ZAK-10-E02", "INT-ZAK-10-E03"])
        self.assertIn("مهمة مفتوحة", a["completion"])

    def test_conflicting_keys_refused(self):
        self.assertIn("aggregate case key disagrees with item keys", x.parse_activity(x.doc_lines(shared_prose_cases_doc(wrong=True)), "INT-ZAK-10")[2])


def prose_matching_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-ZAK-06-A01 | مطابقة | Matching"),
               (n, "lesson_id INT-ZAK-06 | matching | v0.1"),
               (n, "البطاقات / items:"),
               (n, "I01 أول / First"), (n, "I02 ثان / Second"),
               (n, "الفئات / targets:"),
               (n, "T01 فئة أ / Target A"), (n, "T02 فئة ب / Target B"),
               (n, "المفتاح I01:T03 I02:T01." if wrong else "المفتاح I01:T02 I02:T01."),
               (n, "التغذية الراجعة:"),
               (n, "I01 صواب: جواب. Correct: Answer. خطأ: راجع. Retry: Review. E01/E02."),
               (n, "I02 صواب: جواب. Correct: Answer. خطأ: راجع. Retry: Review. E03."),
               (n, "مهمة مفتوحة: تدريب بلا درجة."))


class ProseMatchingRegression(unittest.TestCase):
    def test_explicit_mapping_and_feedback(self):
        a, un, pr = x.parse_activity(x.doc_lines(prose_matching_doc()), "INT-ZAK-06")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["type"], "matching")
        self.assertEqual(a["key"], {"I01": ["T02"], "I02": ["T01"]})
        self.assertEqual(a["categories"][1]["text"]["en"], "Target B")
        self.assertEqual(a["itemEvidence"]["I01"], ["INT-ZAK-06-E01", "INT-ZAK-06-E02"])
        self.assertIn("مهمة مفتوحة", a["completion"])

    def test_unknown_target_refused(self):
        self.assertIn("incomplete matching item I01", x.parse_activity(x.doc_lines(prose_matching_doc(wrong=True)), "INT-ZAK-06")[2])


def space_simulation_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-ZAK-05-A01 | محاكاة | Simulation"),
               (n, "فرضيات: أرقام وهمية. / Fictional numbers."),
               (n, "I01 كم؟ / How much? O01 100 O02 200 O03 300. key O02: 100+100=200. خطأ: راجع. Retry: Review. E01."),
               (n, "I02 أي نوع؟ / Which type? O01 أول / First O02 ثان / Second. key O01. E02؛ جواب. Correct: Answer. خطأ: راجع. Retry: Review."),
               (n, "مفتاح O01/O01. مهمة مفتوحة بلا درجة." if wrong else "مفتاح O02/O01. مهمة مفتوحة بلا درجة."))


class SpaceSimulationRegression(unittest.TestCase):
    def test_numeric_and_bilingual_options(self):
        a, un, pr = x.parse_activity(x.doc_lines(space_simulation_doc()), "INT-ZAK-05")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["key"], {"I01": ["O02"], "I02": ["O01"]})
        self.assertEqual(a["items"][0]["options"][1]["text"], {"ar": "200", "en": "200"})
        self.assertEqual(a["feedback"]["I01"]["correct"], {"ar": "100+100=200.", "en": "100+100=200."})
        self.assertEqual(a["itemEvidence"]["I02"], ["INT-ZAK-05-E02"])
        self.assertEqual(a["feedback"]["I02"]["correct"]["en"], "Answer.")

    def test_summary_conflict_refused(self):
        self.assertIn("aggregate simulation key disagrees with item keys", x.parse_activity(x.doc_lines(space_simulation_doc(wrong=True)), "INT-ZAK-05")[2])


def timeline_choice_banks_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-ZAK-02-A01 | خط زمني | Timeline"),
               (n, "lesson_id INT-ZAK-02 | timeline/classification | v0.1"),
               (n, "C01: مثال. / Example."),
               (n, "خيارات التواريخ T01 محرم/Muharram، T02 رجب/Rajab. فئات F01 أصل/Original، F02 جديد/New."),
               (n, "I01 C01: متى؟ When? T02. صواب: جواب. Correct: Answer. خطأ: راجع. Retry: Review. E01."),
               (n, "I02 C01: أي فئة؟ Which category? F01. صواب: جواب. Correct: Answer. خطأ: راجع. Retry: Review. E02/E03."),
               (n, "مفتاح ثابت I01:T01 I02:F01؛ نموذج." if wrong else "مفتاح ثابت I01:T02 I02:F01؛ نموذج."),
               (n, "مهمة مفتوحة: تدريب بلا درجة."))


class TimelineChoiceBanksRegression(unittest.TestCase):
    def test_explicit_separate_banks(self):
        a, un, pr = x.parse_activity(x.doc_lines(timeline_choice_banks_doc()), "INT-ZAK-02")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["key"], {"I01": ["T02"], "I02": ["F01"]})
        self.assertEqual([o["id"] for o in a["items"][0]["options"]], ["T01", "T02"])
        self.assertEqual([o["id"] for o in a["items"][1]["options"]], ["F01", "F02"])
        self.assertEqual(a["items"][0]["text"]["en"], "C01: When?")
        self.assertEqual(a["itemEvidence"]["I02"], ["INT-ZAK-02-E02", "INT-ZAK-02-E03"])
        self.assertIn("مهمة مفتوحة", a["completion"])

    def test_conflicting_keys_refused(self):
        self.assertIn("aggregate timeline key disagrees with item keys", x.parse_activity(x.doc_lines(timeline_choice_banks_doc(wrong=True)), "INT-ZAK-02")[2])


def multiobjective_cards_doc():
    n = "NORMAL_TEXT"
    return doc((n, "INT-HAJ-01-R01 | O1 | دليل/evidence"),
               (n, "وجه: سؤال؟ / Front: Question?"),
               (n, "ظهر: جواب. / Back: Answer. E01–03."),
               (n, "INT-HAJ-01-R02 | O2/O3 | فرق/distinction"),
               (n, "وجه: مثال؟ / Front: Example?"),
               (n, "ظهر: جواب آخر. / Back: Another answer. E04/E06–08."),
               (n, "المراجعة بعد 1 و3 أيام."))


class MultiobjectiveCardsRegression(unittest.TestCase):
    def test_distinct_cards_and_inclusive_evidence(self):
        cards, problems = x.parse_flashcards(x.doc_lines(multiobjective_cards_doc()), "INT-HAJ-01")
        self.assertEqual(problems, [])
        self.assertEqual([c["id"] for c in cards], ["INT-HAJ-01-R01", "INT-HAJ-01-R02"])
        self.assertEqual(cards[1]["objective"], "O2/O3")
        self.assertEqual(cards[1]["kind"], {"ar": "فرق", "en": "distinction"})
        self.assertEqual(cards[0]["evidence"], ["INT-HAJ-01-E01", "INT-HAJ-01-E02", "INT-HAJ-01-E03"])
        self.assertEqual(cards[1]["evidence"], ["INT-HAJ-01-E04", "INT-HAJ-01-E06", "INT-HAJ-01-E07", "INT-HAJ-01-E08"])
        self.assertEqual(cards[1]["back"]["en"], "Another answer.")


def inline_category_bank_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-HAJ-01-A01 | تصنيف | Classification"),
               (n, "lesson_id INT-HAJ-01 | case_study/classification | draft."),
               (n, "تعليمات: حالات خيالية. Instructions: Fictional cases. الفئات: F01 أول / First؛ F02 ثان / Second."),
               (n, "I01 حالة. / Case. key F01. الصواب: جواب. Correct: Answer. الخطأ: راجع. Retry: Review. E01–03."),
               (n, "I02 مثال. / Example. key F02. الصواب: جواب. Correct: Answer. الخطأ: راجع. Retry: Review. E04."),
               (n, "المفتاح F01/F01، مهمة مفتوحة بلا درجة." if wrong else "المفتاح F01/F02، مهمة مفتوحة بلا درجة."))


class InlineCategoryBankRegression(unittest.TestCase):
    def test_instruction_bank_and_arabic_comma(self):
        a, un, pr = x.parse_activity(x.doc_lines(inline_category_bank_doc()), "INT-HAJ-01")
        self.assertEqual((un, pr), ([], []))
        self.assertEqual(a["key"], {"I01": ["F01"], "I02": ["F02"]})
        self.assertEqual(a["categories"][0]["text"], {"ar": "أول", "en": "First"})
        self.assertEqual(a["itemEvidence"]["I01"], ["INT-HAJ-01-E01", "INT-HAJ-01-E02", "INT-HAJ-01-E03"])
        self.assertIn("Instructions: Fictional cases.", a["instructions"]["en"])
        self.assertIn("مهمة مفتوحة", a["completion"])

    def test_summary_conflict_refused(self):
        self.assertIn("aggregate activity key disagrees with item keys", x.parse_activity(x.doc_lines(inline_category_bank_doc(wrong=True)), "INT-HAJ-01")[2])


def short_category_bank_doc(label="العقد "):
    n = "NORMAL_TEXT"
    return doc((n, "INT-HAJ-02-A01 | تصنيف | Classification"),
               (n, "lesson_id INT-HAJ-02 | draft."),
               (n, "السياق: حالات خيالية. EN: Fictional cases."),
               (n, label + "F01 أول / First؛ F02 ثان / Second."),
               (n, "I01 حالة. / Case. key F01. صواب: جواب. Correct: Answer. خطأ: راجع. Retry: Review. E01؛ بعد الإقرار."),
               (n, "I02 مثال. / Example. key F02. صواب: جواب. Correct: Answer. خطأ: راجع. Retry: Review. E02–03."),
               (n, "المفتاح F01/F02؛ مهمة مفتوحة بلا درجة."))


class ShortCategoryBankRegression(unittest.TestCase):
    def test_short_bank_variations(self):
        for label in ("العقد ", "فئات ", ""):
            with self.subTest(label=label):
                a, un, pr = x.parse_activity(x.doc_lines(short_category_bank_doc(label)), "INT-HAJ-02")
                self.assertEqual((un, pr), ([], []))
                self.assertEqual(a["key"], {"I01": ["F01"], "I02": ["F02"]})
                self.assertEqual(len(a["categories"]), 2)
                self.assertEqual(a["itemEvidence"]["I02"], ["INT-HAJ-02-E02", "INT-HAJ-02-E03"])
                self.assertIn("بعد الإقرار", a["feedback"]["I01"]["incorrect"]["en"])


def header_evidence_quiz_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-HAJ-06-QUIZ | v0.1 | مسودة"),
               (n, "اختيار واحد، 2/2 للنجاح."),
               (n, "Q01 | INT-HAJ-06-Q01 | O1 | معرفة / recall | E01–E03"),
               (n, "سؤال؟ / Question?"), (n, "O01 أول / First"), (n, "O02 ثان / Second"),
               (n, "key O03. صحيح: جواب. Correct: Answer. خطأ: راجع. Incorrect: Review." if wrong else "key O01. صحيح: جواب. Correct: Answer. خطأ: راجع. Incorrect: Review."),
               (n, "Q02 INT-HAJ-06-Q02 | O2 | فهم | E04/E05"),
               (n, "مثال؟ / Example?"), (n, "O01 أول / First"), (n, "O02 ثان / Second"),
               (n, "key O02. الصحيح: جواب. Correct: Answer. الخطأ: راجع. Incorrect: Review."),
               (n, "مرجع الأدلة: ملف08."))


class HeaderEvidenceQuizRegression(unittest.TestCase):
    def test_explicit_header_references_and_keys(self):
        q, questions, problems = x.parse_quiz(x.doc_lines(header_evidence_quiz_doc()), "INT-HAJ-06")
        self.assertEqual(problems, [])
        self.assertEqual(q["passMark"], 2)
        self.assertEqual([v["answer"] for v in questions], ["O01", "O02"])
        self.assertEqual(questions[0]["evidence"], ["INT-HAJ-06-E01", "INT-HAJ-06-E02", "INT-HAJ-06-E03"])
        self.assertEqual(questions[1]["feedback"]["incorrect"]["en"], "Review.")
        self.assertIn("مرجع الأدلة: ملف08.", q["sourceText"])

    def test_unknown_answer_refused(self):
        self.assertIn("INT-HAJ-06-Q01: missing or invalid answer", x.parse_quiz(x.doc_lines(header_evidence_quiz_doc(wrong=True)), "INT-HAJ-06")[2])


def header_evidence_cards_doc(wrong=False):
    n = "NORMAL_TEXT"
    return doc((n, "INT-HAJ-06 | Flashcards | v0.1"),
               (n, "R02 | INT-HAJ-06-R01 | O1 | مصطلح | E01–E03" if wrong else "R01 | INT-HAJ-06-R01 | O1 | مصطلح | E01–E03"),
               (n, "وجه: سؤال؟ / Front: Question?"),
               (n, "ظهر: جواب. / Back: Answer."),
               (n, "R02 | INT-HAJ-06-R02 | O2 | فرق | E04/E05"),
               (n, "وجه: مثال؟ / Example?"),
               (n, "ظهر: جواب آخر. / Another answer."),
               (n, "سياق مشترك، المراجعة 1 و3 أيام."))


class HeaderEvidenceCardsRegression(unittest.TestCase):
    def test_header_ids_and_evidence(self):
        cards, problems = x.parse_flashcards(x.doc_lines(header_evidence_cards_doc()), "INT-HAJ-06")
        self.assertEqual(problems, [])
        self.assertEqual([v["id"] for v in cards], ["INT-HAJ-06-R01", "INT-HAJ-06-R02"])
        self.assertEqual(cards[0]["evidence"], ["INT-HAJ-06-E01", "INT-HAJ-06-E02", "INT-HAJ-06-E03"])
        self.assertEqual(cards[1]["front"], {"ar": "مثال؟", "en": "Example?"})
        self.assertEqual(cards[1]["back"]["en"], "Another answer.")
        self.assertEqual(cards[1]["kind"], {"ar": "فرق", "en": ""})

    def test_conflicting_ids_refused(self):
        self.assertIn("INT-HAJ-06-R01: card header codes disagree", x.parse_flashcards(x.doc_lines(header_evidence_cards_doc(wrong=True)), "INT-HAJ-06")[1])


def english_only_review_doc(unit=True):
    n = "NORMAL_TEXT"
    placement = "المستوى INT، المسار HAJ، " + ("الوحدة الأولى (01–03)، " if unit else "") + "الترتيب 2 من 10؛ v0.1، تاريخ."
    return doc((n, "INT-HAJ-02 | بيانات الدرس وسجل المراجعة | Review"),
               (n, "عنوان — Title"), (n, placement),
               (n, "الهدف المنهجي: هدف. O1 نتيجة؛ O2 تطبيق. Description: English description. المتطلب INT-HAJ-01 محفوظ. المحاور: موضوع."),
               (n, "المقالان 100 كلمة."), (n, "الحالة: مسودة غير معتمدة."),
               (n, "ملف — https://docs.google.com/document/d/ExampleFileID/edit"))


class IncompleteReviewMetadataRegression(unittest.TestCase):
    def test_extract_without_inventing_missing_description(self):
        for unit in (True, False):
            with self.subTest(unit=unit):
                card, problems = x.parse_review_log(x.doc_lines(english_only_review_doc(unit)), "INT-HAJ-02")
                self.assertEqual(problems, ["INT-HAJ-02: missing ar description"])
                self.assertEqual(card["title"], {"ar": "عنوان", "en": "Title"})
                self.assertEqual(card["description"], {"ar": "", "en": "English description."})
                self.assertEqual(card["unit"]["ar"], "الوحدة الأولى (01–03)" if unit else "")
                self.assertEqual(card["objective"], {"ar": "هدف. O1 نتيجة؛ O2 تطبيق.", "en": ""})
                self.assertIn("Source description is English-only; Arabic description requires human review.", card["internal"]["review"])
                self.assertIn("الحالة: مسودة غير معتمدة.", card["internal"]["review"])
                self.assertEqual(card["assets"][0]["fileId"], "ExampleFileID")


def locale_prose_review_doc(objective_first=False, wrong=False):
    n = "NORMAL_TEXT"
    title = f"المستوى INT، مسار HAJ فقه الحج والعمرة، ترتيب {'8' if wrong else '7'}/10. العنوان AR عنوان؛ EN Title. "
    obj = "هدف المنهج: هدف. O1 نتيجة؛ O2 تطبيق. "
    desc = "وصف AR: وصف عربي. EN: English description. "
    rest = "الوحدة/المعرف الداخلي غير مثبت. المتطلبات المقترحة: INT-HAJ-06 مثبت. المحاور بالترتيب: موضوع."
    meta = title + (obj + desc if objective_first else desc + obj) + rest
    return doc((n, "INT-HAJ-07 — بيانات الدرس وسجل المراجعة | v0.1 | تاريخ"),
               (n, meta), (n, "المقالان 100 كلمة."), (n, "الحالة: مسودة غير معتمدة."),
               (n, "ملف — https://docs.google.com/document/d/ExampleFileID/edit"))


class LocaleProseReviewRegression(unittest.TestCase):
    def test_explicit_locale_metadata_both_orders(self):
        for first in (True, False):
            with self.subTest(objective_first=first):
                card, problems = x.parse_review_log(x.doc_lines(locale_prose_review_doc(first)), "INT-HAJ-07")
                self.assertEqual(problems, [])
                self.assertEqual(card["title"], {"ar": "عنوان", "en": "Title"})
                self.assertEqual(card["description"], {"ar": "وصف عربي.", "en": "English description."})
                self.assertEqual(card["objective"], {"ar": "هدف. O1 نتيجة؛ O2 تطبيق.", "en": ""})
                self.assertEqual(card["trackOrder"], 7)
                self.assertNotIn("unit", card)
                self.assertIn("الحالة: مسودة غير معتمدة.", card["internal"]["review"])
                self.assertEqual(card["assets"][0]["fileId"], "ExampleFileID")
        self.assertIn("INT-HAJ-07: placement disagrees with lesson id", x.parse_review_log(x.doc_lines(locale_prose_review_doc(wrong=True)), "INT-HAJ-07")[1])


def tagged_header_evidence_doc(wrong=False, footer="لا اختبار على حكم شخص معين."):
    n, lid = "NORMAL_TEXT", "INT-ETH-03"
    return doc((n, lid + "-QUIZ | v0.1 | مسودة"),
               (n, "اختيار واحد، النجاح 2/2."),
               (n, lid + "-Q01 | O1 | معرفة / recall | E01/E02 | tag: love"),
               (n, "سؤال؟ / Question?"), (n, "O01 أول / First"), (n, "O02 ثان / Second"),
               (n, "key O03. صحيح: جواب. Correct: Answer. خطأ: راجع. Incorrect: Review." if wrong else "key O01. صحيح: جواب. Correct: Answer. خطأ: راجع. Incorrect: Review."),
               (n, lid + "-Q02 | O2/O3 | فهم الدليل / understanding evidence | E03–E05 | tag: hope-repentance"),
               (n, "مثال؟ / Example?"), (n, "O01 أول / First"), (n, "O02 ثان / Second"),
               (n, "key O02. الصحيح: جواب. Correct: Answer. الخطأ: راجع. Incorrect: Review."),
               (n, footer))


class TaggedHeaderEvidenceRegression(unittest.TestCase):
    def test_tagged_header_preserves_evidence_and_keys(self):
        q, questions, problems = x.parse_quiz(x.doc_lines(tagged_header_evidence_doc()), "INT-ETH-03")
        self.assertEqual(problems, [])
        self.assertEqual(q["passMark"], 2)
        self.assertEqual([v["answer"] for v in questions], ["O01", "O02"])
        self.assertEqual(questions[0]["evidence"], ["INT-ETH-03-E01", "INT-ETH-03-E02"])
        self.assertEqual(questions[1]["evidence"], ["INT-ETH-03-E03", "INT-ETH-03-E04", "INT-ETH-03-E05"])
        self.assertEqual(questions[1]["tag"], "hope-repentance")
        self.assertEqual(questions[1]["objective"], "O2/O3")
        self.assertIn("لا اختبار على حكم شخص معين.", q["sourceText"])
        self.assertIn("INT-ETH-03-Q01: missing or invalid answer", x.parse_quiz(x.doc_lines(tagged_header_evidence_doc(wrong=True)), "INT-ETH-03")[2])


def separate_locale_review_title_doc(wrong=False):
    n = "NORMAL_TEXT"
    ordinal = "7" if wrong else "6"
    return doc((n, "INT-HAJ-06 — بيانات الدرس وسجل المراجعة | v0.1 | تاريخ"),
               (n, "العنوان: عنوان | Title."),
               (n, f"INT، HAJ، الدرس {ordinal}/10؛ اسم الوحدة ومعرفها الداخلي يحتاجان مقابلة سجل المنهج الفعلي. هدف المنهج: هدف. O1 نتيجة؛ O2 تطبيق. وصف AR: وصف عربي. EN: English description. المتطلبات المقترحة: INT-HAJ-03 وINT-HAJ-05، مثبت وجودهما."),
               (n, "محاور المنهج بالترتيب: موضوع؛ موضوع آخر. النشاط ترتيب. المقالان 100 كلمة. السكريبتان 120 كلمة."),
               (n, "الملفات: 01 المقال العربي، 02 المقال الإنجليزي."),
               (n, "الحالة: مسودة غير معتمدة."))


class SeparateLocaleReviewTitleRegression(unittest.TestCase):
    def test_explicit_title_line_and_metadata(self):
        card, problems = x.parse_review_log(x.doc_lines(separate_locale_review_title_doc()), "INT-HAJ-06")
        self.assertEqual(problems, [])
        self.assertEqual(card["title"], {"ar": "عنوان", "en": "Title"})
        self.assertEqual(card["description"], {"ar": "وصف عربي.", "en": "English description."})
        self.assertEqual(card["objective"], {"ar": "هدف. O1 نتيجة؛ O2 تطبيق.", "en": ""})
        self.assertEqual(card["trackOrder"], 6)
        self.assertNotIn("unit", card)
        self.assertIn("INT-HAJ-03", card["prerequisitesText"])
        self.assertEqual(card["outline"], "محاور المنهج بالترتيب: موضوع؛ موضوع آخر.")
        self.assertIn("السكريبتان 120 كلمة.", card["internal"]["recording"][0])
        self.assertIn("الحالة: مسودة غير معتمدة.", card["internal"]["review"])
        self.assertIn("Source does not establish a unit; curriculum placement requires human review.", card["internal"]["review"])
        self.assertIn("INT-HAJ-06: placement disagrees with lesson id", x.parse_review_log(x.doc_lines(separate_locale_review_title_doc(True)), "INT-HAJ-06")[1])


class EthicsQuizFooterRegression(unittest.TestCase):
    def test_explicit_scope_footers_preserved(self):
        for footer in (
            "لا سؤال عن نية حقيقية أو مرض أو صحة عبادة. المراجعتان معلقتان.",
            "لا أسئلة على نص غير مقابل مباشرة. المراجعات معلقة.",
            "لا فتوى فردية في النفقة أو الزيارة. المراجعات معلقة.",
        ):
            with self.subTest(footer=footer):
                q, questions, problems = x.parse_quiz(x.doc_lines(tagged_header_evidence_doc(footer=footer)), "INT-ETH-03")
                self.assertEqual(problems, [])
                self.assertEqual([v["answer"] for v in questions], ["O01", "O02"])
                self.assertIn(footer, q["sourceText"])
        self.assertTrue(x.parse_quiz(x.doc_lines(tagged_header_evidence_doc(footer="نص غير مصنف.")), "INT-ETH-03")[2])


def ethics_letter_cases_doc(labelled=False, wrong=False):
    n = "NORMAL_TEXT"
    lid = "INT-ETH-05" if labelled else "INT-ETH-01"
    title = "Comparing fictional spending decisions" if labelled else "Fictional case analysis"
    rows = [(n, f"{lid}-A01 | حالات / {title} | v0.1 | O1"), (n, "اقرأ المثال. Read the example.")]
    keys = ["A", "B", "A", "B", "A"]
    for i, key in enumerate(keys, 1):
        prefix = f"I{i:02d} | مبدأ / Principle | " if labelled else f"I{i:02d} "
        rows.extend([(n, prefix + "سؤال / Question"), (n, "A أول / First"), (n, "B ثان / Second")])
        if labelled:
            rows.append((n, f"key {key} E01/E02. صحيح: شرح؛ خطأ: راجع. Correct: Answer; incorrect: Review."))
        else:
            rows.append((n, f"key {key} | E01/E02. صحيح: شرح. Correct: Answer. خطأ: راجع. Incorrect: Review."))
    rows.append((n, "I06 مفتوح غير محسوب: مثال / Example. نموذج: جواب. Model: Answer. E01."))
    rows.append((n, "completion formative؛ I01–05 مفاتيح " + ("B/B/A/B/A" if wrong else "A/B/A/B/A") + "؛ I06 نموذج مفتوح."))
    return doc(*rows)


class EthicsLetterCasesRegression(unittest.TestCase):
    def test_explicit_cases_and_open_task(self):
        for labelled in (False, True):
            lid = "INT-ETH-05" if labelled else "INT-ETH-01"
            act, unparsed, problems = x.parse_activity(x.doc_lines(ethics_letter_cases_doc(labelled)), lid)
            self.assertEqual(problems, [])
            self.assertEqual(unparsed, [])
            self.assertEqual(len(act["items"]), 5)
            self.assertEqual(act["key"]["I02"], ["B"])
            self.assertEqual(act["items"][0]["text"]["en"], "Principle | Question" if labelled else "Question")
            self.assertEqual(act["itemEvidence"]["I01"], [lid + "-E01", lid + "-E02"])
            self.assertIn("I06 مفتوح غير محسوب", act["completion"])
            self.assertNotIn("I06", act["key"])
            self.assertIn("incomplete or inconsistent case sequence", x.parse_activity(x.doc_lines(ethics_letter_cases_doc(labelled, True)), lid)[2])


def separated_classification_doc(wrong=False):
    n, lid = "NORMAL_TEXT", "INT-ETH-07"
    return doc((n, lid + "-A01 | تصنيف / Social competition classification | v0.1 | O1"),
               (n, "صنف المثال. Classify the example."),
               (n, "F01 فئة أ / Category A"), (n, "F02 فئة ب / Category B"),
               (n, "I01 مثال أول / First example"),
               (n, "key F01 | E01/E02. صحيح: شرح. Correct: Answer. خطأ: راجع. Incorrect: Review."),
               (n, "I02 مثال ثان / Second example"),
               (n, "key F02 | E03. صحيح: شرح. Correct: Answer. خطأ: راجع. Incorrect: Review."),
               (n, "I03 مفتوح غير محسوب: مثال / Example. نموذج: جواب / Answer. E01."),
               (n, "التغذية الراجعة والتلميح: راجع. / Review. completion formative؛ keys " + ("F02/F02" if wrong else "F01/F02") + "؛ I03 اختياري بلا درجة."))


class SeparatedClassificationRegression(unittest.TestCase):
    def test_explicit_category_keys_and_ungraded_model(self):
        act, unparsed, problems = x.parse_activity(x.doc_lines(separated_classification_doc()), "INT-ETH-07")
        self.assertEqual(problems, [])
        self.assertEqual(unparsed, [])
        self.assertEqual([v["id"] for v in act["categories"]], ["F01", "F02"])
        self.assertEqual(act["key"], {"I01": ["F01"], "I02": ["F02"]})
        self.assertEqual(act["itemEvidence"]["I01"], ["INT-ETH-07-E01", "INT-ETH-07-E02"])
        self.assertIn("I03 مفتوح غير محسوب", act["completion"])
        self.assertIn("incomplete or inconsistent classification sequence", x.parse_activity(x.doc_lines(separated_classification_doc(True)), "INT-ETH-07")[2])


def quran_inline_cards_doc(piped=False, wrong=False):
    n = "NORMAL_TEXT"
    lid = "INT-QUR-12" if piped else "INT-QUR-10"
    refs = "E03–E01" if wrong else "E01–E03"
    if piped:
        row = f"R01 O1/O2 {refs} | سؤال؟ / Question? | جواب / Answer."
    else:
        row = f"R01 O1/O2: سؤال؟ / Question? ظهر: جواب. / Answer. {refs}. تنبيه تعليمي."
    return doc((n, lid + " | v0.1 | AR/EN"), (n, row),
               (n, "مراجعة أيام 1،3،7،14،30؛ حتى خمس بطاقات."))


class QuranInlineCardsRegression(unittest.TestCase):
    def test_explicit_sides_and_inclusive_range(self):
        for piped in (False, True):
            lid = "INT-QUR-12" if piped else "INT-QUR-10"
            cards, problems = x.parse_flashcards(x.doc_lines(quran_inline_cards_doc(piped)), lid)
            self.assertEqual(problems, [])
            self.assertEqual(len(cards), 1)
            self.assertEqual(cards[0]["id"], lid + "-R01")
            self.assertEqual(cards[0]["front"]["en"], "Question?")
            self.assertEqual(cards[0]["objective"], "O1/O2")
            self.assertEqual(cards[0]["evidence"], [lid + "-E01", lid + "-E02", lid + "-E03"])
            self.assertIn("مراجعة أيام", cards[0]["sourceText"][1])
            if not piped:
                self.assertIn("تنبيه تعليمي", cards[0]["locator"])
            self.assertIn(lid + "-R01: reversed evidence range", x.parse_flashcards(x.doc_lines(quran_inline_cards_doc(piped, True)), lid)[1])


def quran_compact_quiz_doc(wrong=False, reversed_range=False):
    n, lid = "NORMAL_TEXT", "INT-QUR-01"
    refs = "E03–E01" if reversed_range else "E01–E03"
    return doc((n, lid + "-QUIZ | v0.1 | AR/EN"),
               (n, "اختيار واحد؛ نجاح 1/2. / Single choice, pass 1/2."),
               (n, "Q01 | O1/O2 | فهم / comparison"),
               (n, "سؤال؟ / Question?"),
               (n, "A أول / First؛ B ثان / Second؛ C ثالث / Third."),
               (n, f"Key A. {refs},E05. صحيح: شرح. / Answer. خطأ: راجع. / Review."),
               (n, "Q02 | O2 | معرفة / recall"),
               (n, "مثال؟ / Example?"),
               (n, "A أول / First؛ B ثان / Second؛ C ثالث / Third."),
               (n, "Key B. E02. صحيح: شرح. / Answer. خطأ: راجع. / Review."),
               (n, "المفتاح " + ("B,B" if wrong else "A,B") + ". لا بدائل إضافية."))


class QuranCompactQuizRegression(unittest.TestCase):
    def test_explicit_option_keys_and_evidence(self):
        q, questions, problems = x.parse_quiz(x.doc_lines(quran_compact_quiz_doc()), "INT-QUR-01")
        self.assertEqual(problems, [])
        self.assertEqual(q["passMark"], 1)
        self.assertEqual([v["answer"] for v in questions], ["A", "B"])
        self.assertEqual(questions[0]["evidence"], ["INT-QUR-01-E01", "INT-QUR-01-E02", "INT-QUR-01-E03", "INT-QUR-01-E05"])
        self.assertEqual(questions[0]["options"][1]["text"]["en"], "Second")
        self.assertEqual(questions[0]["eligibleFor"], ["lesson_quiz"])
        self.assertIn("Quran aggregate key disagrees with question keys", x.parse_quiz(x.doc_lines(quran_compact_quiz_doc(True)), "INT-QUR-01")[2])
        self.assertIn("INT-QUR-01-Q01: reversed evidence range", x.parse_quiz(x.doc_lines(quran_compact_quiz_doc(False, True)), "INT-QUR-01")[2])


def numbered_ethics_cases_doc(variant=4, wrong=False):
    n = "NORMAL_TEXT"
    title = {4: "Scenario with loss or hardship and support", 8: "Dialogue simulation under provocation", 9: "Resolving conflicting family commitments", 10: "Safe family communication scenario"}[variant]
    lid = f"INT-ETH-{variant:02d}"
    count = 4 if variant == 4 else 6 if variant == 10 else 5
    a, b = ("A", "B") if variant == 4 else ("O01", "O02")
    rows = [(n, f"{lid}-A01 | حالات / {title} | v0.1 | O1"), (n, "اختر المثال. Choose the example.")]
    keys = [a if i % 2 else b for i in range(1, count+1)]
    for i, key in enumerate(keys, 1):
        note = {8: "؛ تطبيق سلامة عام", 9: " (إحالة أولية؛ لا سؤال على المذاهب)", 10: "؛ تطبيق حماية عام"}.get(variant, "") if i == 2 else ""
        rows.extend([(n, f"I{i:02d} سؤال / Question"), (n, f"{a} أول / First"), (n, f"{b} ثان / Second"),
                     (n, f"key {key} E01/E02{note}. صحيح: شرح. Correct: Answer. خطأ: راجع. Incorrect: Review.")])
    rows.append((n, f"I{count+1:02d} مفتوح غير محسوب: مثال / Example. نموذج: جواب / Answer. E01."))
    summary = "/".join(([b] + keys[1:]) if wrong else keys)
    prefix = "مفتاح " if variant == 9 else "" if variant == 10 else "completion formative؛ "
    label = "" if variant == 9 else "keys " if variant == 10 else "مفاتيح "
    rows.append((n, f"{prefix}I01–{count:02d} {label}{summary}. تلميح: يمكن تجاوز المثال؛ لا بيانات شخصية."))
    return doc(*rows)


class NumberedEthicsCasesRegression(unittest.TestCase):
    def test_explicit_option_ids_and_variable_counts(self):
        for variant in (4, 8, 9, 10):
            lid = f"INT-ETH-{variant:02d}"
            act, unparsed, problems = x.parse_activity(x.doc_lines(numbered_ethics_cases_doc(variant)), lid)
            self.assertEqual(problems, [])
            self.assertEqual(unparsed, [])
            self.assertEqual(len(act["items"]), 4 if variant == 4 else 6 if variant == 10 else 5)
            self.assertEqual(act["key"]["I02"], ["B" if variant == 4 else "O02"])
            self.assertIn("لا بيانات شخصية", act["completion"])
            self.assertIn("incomplete or inconsistent case sequence", x.parse_activity(x.doc_lines(numbered_ethics_cases_doc(variant, True)), lid)[2])


def quran_review_metadata_doc(wrong=False):
    n, lid = "NORMAL_TEXT", "INT-QUR-01"
    return doc((n, lid + " | علوم القرآن | Quran Sciences"),
               (n, "v0.1 | 5 ديسمبر 2026 | level INT | QUR | " + ("2" if wrong else "1") + " من 12 | وحدة الوحي والنقل (01–05)؛ لا معرف داخلي للوحدة مثبت."),
               (n, "الوصف: تعلم المعنى. / Learn the meaning. O1 الفهم؛ O2 التطبيق؛ O3 التمييز. المحاور الخمسة حسب المنهج. لا متطلب سابق داخل مسار QUR؛ روابط الطالب غير متحققة."),
               (n, "المقالان 1015/1345 كلمة؛ لا أزمنة تسجيل مقيسة."),
               (n, "الحالة: مسودة تحتاج مراجعة بشرية."),
               (n, "01 - Lesson AR — https://docs.google.com/document/d/abc123/edit"),
               (n, "تحديث التحقق: لا اعتماد أو نشر."))


class QuranReviewMetadataRegression(unittest.TestCase):
    def test_explicit_metadata_and_internal_review(self):
        card, problems = x.parse_review_log(x.doc_lines(quran_review_metadata_doc()), "INT-QUR-01")
        self.assertEqual(problems, [])
        self.assertEqual(card["title"]["en"], "Quran Sciences")
        self.assertEqual(card["description"]["en"], "Learn the meaning.")
        self.assertEqual(card["objective"], {"ar": "O1 الفهم؛ O2 التطبيق؛ O3 التمييز.", "en": ""})
        self.assertNotIn("unit", card)
        self.assertEqual(card["trackOrder"], 1)
        self.assertIn("لا متطلب سابق", card["prerequisitesText"])
        self.assertEqual(card["assets"][0]["fileId"], "abc123")
        self.assertIn("تحديث التحقق: لا اعتماد أو نشر.", card["internal"]["review"])
        self.assertIn("لا أزمنة تسجيل مقيسة", card["internal"]["recording"][0])
        self.assertIn("INT-QUR-01: placement disagrees with lesson id", x.parse_review_log(x.doc_lines(quran_review_metadata_doc(True)), "INT-QUR-01")[1])


if __name__ == "__main__":
    unittest.main()
