#!/usr/bin/env python3
"""Writes parity cases for the PHP port: each case is {name, kind, lessonId, doc, expected}, where `expected`
is what this (reference) extractor produces. hosting/tests/academy_extract_parity_test.php replays the
documents through hosting/admin/academy-extract.php and requires identical results. Synthetic documents only."""
import json
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import extract_docs as x  # noqa: E402
import test_extract as t  # noqa: E402

N = "NORMAL_TEXT"
doc = t.doc


def cases():
    out = []

    def add(name, kind, lid, d):
        lines = x.doc_lines(d)
        if kind == "quiz":
            q, qs, pr = x.parse_quiz(lines, lid)
            exp = {"quiz": q, "questions": qs, "problems": pr}
        elif kind == "cards":
            c, pr = x.parse_flashcards(lines, lid)
            exp = {"cards": c, "problems": pr}
        elif kind == "activity":
            a, un, pr = x.parse_activity(lines, lid)
            exp = {"activity": a, "unparsed": un, "problems": pr}
        elif kind == "evidence":
            e, un, pr = x.parse_evidence(lines, lid)
            exp = {"evidence": e, "unparsed": un, "problems": pr}
        elif kind == "activity_generic":
            acts, warns = x.generic_activities(lines, lid)
            exp = {"activities": acts, "warnings": warns}
        elif kind == "split":
            exp = {"split": x.split_bilingual_article(lines, lid)}
        elif kind == "review":
            card, pr = x.parse_review_log(lines, lid)
            exp = {"card": card, "problems": pr}
        else:
            title, blocks = x.parse_article(lines, "ar", lid)
            exp = {"title": title, "blocks": blocks}
        out.append({"name": name, "kind": kind, "lessonId": lid, "doc": d, "lines": lines, "expected": exp})

    add("header evidence cards", "cards", "INT-HAJ-06", t.header_evidence_cards_doc())
    add("header evidence cards conflicting IDs", "cards", "INT-HAJ-06", t.header_evidence_cards_doc(wrong=True))
    add("tagged header evidence quiz", "quiz", "INT-ETH-03", t.tagged_header_evidence_doc())
    add("ethics quiz no-question footer", "quiz", "INT-ETH-03", t.tagged_header_evidence_doc(footer="لا سؤال عن نية حقيقية. المراجعتان معلقتان."))
    add("ethics quiz no-questions footer", "quiz", "INT-ETH-03", t.tagged_header_evidence_doc(footer="لا أسئلة على نص غير مقابل. المراجعات معلقة."))
    add("ethics quiz no-individual-fatwa footer", "quiz", "INT-ETH-03", t.tagged_header_evidence_doc(footer="لا فتوى فردية في النفقة. المراجعات معلقة."))
    add("ethics quiz unknown footer refused", "quiz", "INT-ETH-03", t.tagged_header_evidence_doc(footer="نص غير مصنف."))
    add("tagged header evidence invalid answer", "quiz", "INT-ETH-03", t.tagged_header_evidence_doc(wrong=True))
    add("header evidence quiz", "quiz", "INT-HAJ-06", t.header_evidence_quiz_doc())
    add("header evidence quiz invalid answer", "quiz", "INT-HAJ-06", t.header_evidence_quiz_doc(wrong=True))
    add("short category bank nodes", "activity", "INT-HAJ-02", t.short_category_bank_doc())
    add("short category bank bare", "activity", "INT-HAJ-02", t.short_category_bank_doc(""))
    add("inline category bank in instructions", "activity", "INT-HAJ-01", t.inline_category_bank_doc())
    add("inline category bank key conflict", "activity", "INT-HAJ-01", t.inline_category_bank_doc(wrong=True))
    add("separate timeline banks", "activity", "INT-ZAK-02", t.timeline_choice_banks_doc())
    add("timeline key conflict", "activity", "INT-ZAK-02", t.timeline_choice_banks_doc(wrong=True))
    add("space simulation options", "activity", "INT-ZAK-05", t.space_simulation_doc())
    add("space simulation conflict", "activity", "INT-ZAK-05", t.space_simulation_doc(wrong=True))
    add("prose matching sections", "activity", "INT-ZAK-06", t.prose_matching_doc())
    add("prose matching unknown target", "activity", "INT-ZAK-06", t.prose_matching_doc(wrong=True))
    add("shared prose cases", "activity", "INT-ZAK-10", t.shared_prose_cases_doc())
    add("shared prose cases conflict", "activity", "INT-ZAK-10", t.shared_prose_cases_doc(wrong=True))
    add("inline key comparison", "activity", "INT-ZAK-01", t.inline_key_comparison_doc())
    add("inline key comparison conflict", "activity", "INT-ZAK-01", t.inline_key_comparison_doc(wrong=True))
    add("pipe simulation activity", "activity", "INT-ZAK-04", t.pipe_simulation_activity_doc())
    add("pipe simulation conflicting keys", "activity", "INT-ZAK-04", t.pipe_simulation_activity_doc(wrong=True))
    add("prose category activity", "activity", "INT-ZAK-07", t.prose_category_activity_doc())
    add("prose category inline bank", "activity", "INT-ZAK-07", t.prose_category_activity_doc(inline=True))
    add("prose category conflicting keys", "activity", "INT-ZAK-07", t.prose_category_activity_doc(wrong=True))
    add("plain category activity", "activity", "INT-ETH-03", t.plain_category_activity_doc())
    add("plain category activity conflicting keys", "activity", "INT-ETH-03", t.plain_category_activity_doc(wrong=True))
    add("source prefixed evidence", "evidence", "INT-QUR-02", t.source_prefixed_evidence_doc())
    add("source prefixed duplicate and empty", "evidence", "INT-QUR-02", t.source_prefixed_evidence_doc(invalid=True))
    add("assigned evidence ids", "evidence", "INT-SAL-08", doc(
        (N, "E01 = INT-SAL-08-E01 | دليل | SRC-X. نص المصدر."),
        (N, "https://example.org/source"), (N, "المقارنة الفقهية | Comparative framework"), (N, "ملاحظة.")))
    add("inline metadata and numbered outcomes", "review", "INT-SAL-08", doc(
        (N, "المستوى INT، المسار SAL، الوحدة الثانية، الترتيب 8/15. عنوان / Title. v0.1، تاريخ."),
        (N, "وصف AR: وصف. EN: Description. هدف المنهج: هدف. O1 نتيجة / Outcome. O2 تطبيق / Apply. المحاور: نص. المتطلبات المنهجية INT-SAL-03/04/06، ملاحظة."),
        (N, "المقال AR 1000 كلمة."), (N, "الحالة: مسودة.")))
    add("quiz tagged keyed summary", "quiz", "INT-ZAK-04", t.tagged_option_quiz_doc())
    add("quiz tagged ordered summary", "quiz", "INT-ZAK-04", t.tagged_option_quiz_doc(ordered=True))
    add("quiz tagged conflicting summary", "quiz", "INT-ZAK-04", t.tagged_option_quiz_doc(wrong=True))
    add("numeric tagged quiz pipe", "quiz", "INT-ZAK-03", t.numeric_tagged_quiz_doc())
    add("numeric tagged quiz spaces", "quiz", "INT-ZAK-03", t.numeric_tagged_quiz_doc(spaced=True))
    add("numeric tagged quiz conflicting keys", "quiz", "INT-ZAK-03", t.numeric_tagged_quiz_doc(wrong=True))
    add("separate locale review title", "review", "INT-HAJ-06", t.separate_locale_review_title_doc())
    add("separate locale review title mismatch", "review", "INT-HAJ-06", t.separate_locale_review_title_doc(True))
    add("locale prose review", "review", "INT-HAJ-07", t.locale_prose_review_doc())
    add("locale prose review objective first", "review", "INT-HAJ-07", t.locale_prose_review_doc(True))
    add("locale prose review mismatch", "review", "INT-HAJ-07", t.locale_prose_review_doc(wrong=True))
    add("English-only review metadata", "review", "INT-HAJ-02", t.english_only_review_doc())
    add("English-only unitless review metadata", "review", "INT-HAJ-02", t.english_only_review_doc(False))
    add("separate prose review", "review", "INT-ZAK-02", t.separate_prose_review_doc())
    add("separate prose review pipe", "review", "INT-ZAK-02", t.separate_prose_review_doc(pipe=True))
    add("separate prose review mismatch", "review", "INT-ZAK-02", t.separate_prose_review_doc(wrong=True))
    add("quiz foundation", "quiz", "FND-AQD-01", t.quiz_doc())
    add("quiz words", "quiz", "INT-AQD-01", t.words_quiz_doc())
    add("quiz short", "quiz", "ADV-AQD-01", t.short_quiz_doc())
    add("quiz empty", "quiz", "FND-AQD-01", doc(("TITLE", "x"), (N, "nothing")))
    add("cards paragraph pipe", "cards", "INT-ETH-01", t.one_paragraph_cards_doc())
    add("cards paragraph labelled", "cards", "INT-ETH-01", t.one_paragraph_cards_doc(labelled=True))
    add("cards paragraph ambiguous", "cards", "INT-ETH-01", t.one_paragraph_cards_doc(ambiguous=True))
    add("multiple objectives and inclusive card evidence", "cards", "INT-HAJ-01", t.multiobjective_cards_doc())
    add("explicit labelled card with numeric Arabic answer", "cards", "INT-ZAK-03", t.explicit_card_sides_doc())
    add("cards foundation", "cards", "FND-AQD-01", t.cards_doc(True))
    add("cards foundation plain", "cards", "FND-AQD-01", t.cards_doc(False))
    add("cards intermediate", "cards", "INT-AQD-01", doc(
        ("TITLE", "بطاقات | Cards"), ("HEADING_1", "INT-AQD-01-R01 | O1 | فرق / distinction"),
        (N, "وجه: سؤال؟"), (N, "Front: Question?"), (N, "ظهر: جواب."), (N, "Back: Answer."), (N, "E01 • موضع."),
        ("HEADING_1", "INT-AQD-01-R02 | O2 | دليل / evidence"),
        (N, "وجه: س؟"), (N, "Front: Q?"), (N, "ظهر: ج."), (N, "Back: A."), (N, "E02 / E03 • x"),
        (N, "المراجعة بعد 1 و3 أيام. Review after 1 and 3 days.")))
    add("cards advanced", "cards", "ADV-AQD-01", doc(
        ("HEADING_1", "R01 • OBJ1 • مصطلح | Term"), (N, "أمام: سؤال؟ Front: Question?"),
        (N, "خلف: جواب. Back: Answer. E05/S05."), (N, "مراجعة بعد 1 و3 يومًا. Practice scheduling.")))
    add("cards incomplete", "cards", "ADV-AQD-01", doc(("HEADING_1", "R01 • OBJ1 • x | y"), (N, "أمام: فقط")))
    add("activity foundation", "activity", "FND-AQD-04", doc(
        ("TITLE", "عنوان | Title"), (N, "FND-AQD-04-A01 • مطابقة / Matching • دقيقتان | 2 minutes"),
        (N, "هدف • Goal: g"), (N, "اسحب | Match each."), (N, "N1 • اسم أول | First name."), (N, "N2 • اسم ثان | Second name."),
        (N, "D1 • طلب أول | First request."), (N, "D2 • طلب ثان | Second request."),
        (N, "المفتاح | Key: N1 → D1, N2 → D2."), (N, "إذا أصاب N1: جيد | Good."), (N, "إذا أخطأ N1: أعد | Retry."),
        (N, "يكتمل النشاط بصحة الوصلتين. | Complete both."), (N, "الأدلة | Sources: FND-AQD-04-E03، E04.")))
    add("activity intermediate", "activity", "INT-AQD-01", doc(
        ("TITLE", "عنوان | Title"),
        (N, "INT-AQD-01-A01 • INT-AQD-01 • O1/O2 • تصنيف / classification • 1 • 5 دقائق / minutes • v1.0"),
        ("HEADING_1", "للمتعلم | For the learner"), (N, "تعليمات. Instructions."),
        (N, "TEXT — نص / quoted. CLAIM — دعوى / claim."),
        (N, "INT-AQD-01-A01-I01"), (N, "بطاقة أولى"), (N, "First card."),
        (N, "INT-AQD-01-A01-I02"), (N, "بطاقة ثانية"), (N, "Second card."),
        ("HEADING_1", "مفتاح المعلّم | Key and feedback"),
        (N, "I01 → TEXT | E03"), (N, "صواب: نعم. Correct: yes."), (N, "عند الخطأ: قارن. Compare."),
        (N, "I02 → CLAIM | E01/E02"), (N, "صواب: لا. Correct: no."), (N, "الإتمام: تسليم. / Submit.")))
    add("activity advanced", "activity", "ADV-AQD-01", doc(
        ("TITLE", "عنوان | Title"), (N, "ADV-AQD-01-A01 • v0.1 • مسودة • 8 دقائق • OBJ1، OBJ2"),
        ("HEADING_1", "فئات | Categories"), (N, "T — تعريف | Identifies."), (N, "U — نتيجة | Beyond."),
        ("HEADING_1", "البطاقات | Cards"), (N, "B1 • عبارة أولى. First sentence."), (N, "B2 • عبارة ثانية. Second sentence."),
        ("HEADING_1", "مفتاح | Feedback key"),
        (N, "B1=T، E03. صواب: جيد. عند الخطأ: أعد. Correct: good. Recheck: again."),
        (N, "B2=U، E01/O01. صواب: نعم. Correct: yes."),
        (N, "الخريطة: I01. completion_mode: submit_classification، الترتيب حر.")))
    add("activity broken", "activity", "FND-AQD-04", doc(
        (N, "FND-AQD-04-A01 • مطابقة / Matching"), (N, "N1 • أ | A"), (N, "المفتاح | Key: N1 → Z9."), (N, "سطر غريب")))
    add("evidence foundation", "evidence", "FND-AQD-04", doc(
        ("TITLE", "سجل"), (N, "FND-AQD-04 • v1.0"),
        ("HEADING_2", "FND-AQD-04-E01 • عنوان | Title"), (N, "شرح عربي. | English text. <https://example.org/a/1>"),
        ("HEADING_2", "FND-AQD-04-E02 • ثان | Second"), (N, "نص ثان. | Text. <https://example.org/b>"),
        ("HEADING_2", "النصوص ومعلومات التوثيق"), (N, "E01 • موضع"), (N, "نص مقتبس حرفي."),
        (N, "FND-AQD-04-E03 • فقرة مستقلة https://example.org/c"), (N, "مواضع الاستخدام: E01 وE02.")))
    add("evidence intermediate", "evidence", "INT-AQD-01", doc(
        ("TITLE", "أدلة"), ("HEADING_1", "الأدلة | Evidence"),
        (N, "INT-AQD-01-E01 • القرآن • SRC-Q4 وSRC-T4"), (N, "نص الدليل. Original explanation: text."),
        ("HEADING_1", "قراءة موجّهة | Guided reading"), (N, "INT-AQD-01-S01 • SRC-T4، فقرة. سؤال؟"),
        ("HEADING_1", "دراسة حالة | Case"), (N, "INT-AQD-01-C01 • حالة افتراضية."),
        ("HEADING_1", "مواضع المصادر | Source register"), (N, "ملاحظة عامة عن الحقوق."),
        (N, "SRC-Q4 — القرآن، النساء. https://example.org/q4"), (N, "SRC-T4 — الطبري. https://example.org/t4"),
        ("HEADING_1", "خريطة الإحالات | Cross-reference"), (N, "E01 → SRC-Q4/T4 → O1، السؤال Q01.")))
    add("evidence advanced", "evidence", "ADV-AQD-01", doc(
        ("HEADING_1", "ملف الطالب | Source packet"), (N, "E01 • قرآن. موضع S01. نص."), (N, "E02 • تفسير، S02. ملخص."),
        ("HEADING_1", "نسبة الأقوال | Attribution"), (N, "ADV-AQD-01-O01 • الطبري، E02. ADV-AQD-01-O02 • النووي، E04."),
        ("HEADING_1", "سجل المصادر والإحالات | References"), (N, "S01 • المصحف. S02 • الطبري https://example.org/s2"),
        (N, "Mapping: E01/S01, E02/S02. Q01 → E05.")))
    add("evidence empty", "evidence", "ADV-AQD-01", doc((N, "x")))
    # Layouts of the 2026 production documents (synthetic wording).
    add("cards headed", "cards", "FND-AQD-07", doc(
        ("TITLE", "بطاقات | Cards"), (N, "FND-AQD-07 • وحدة • v1.0"),
        ("HEADING_2", "FND-AQD-07-R01 • عنوان أول | First title"),
        (N, "الوجه: سؤال أول؟ | First question?"), (N, "الظهر: جواب أول. | First answer."),
        (N, "المهارة: مهارة أولى / First skill. الدليل FND-AQD-07-E03."),
        ("HEADING_2", "FND-AQD-07-R02 • عنوان ثان | Second title"),
        (N, "س: سؤال ثان؟ / Second question?"), (N, "ج: جواب ثان. / Second answer."),
        (N, "المهارة: مهارة / Skill. الدليلان FND-AQD-07-E01 وFND-AQD-07-E02."),
        ("HEADING_2", "FND-AQD-07-F02 • مكرر | Duplicate"), (N, "Front: سؤال | Q"), (N, "Back: جواب | A"),
        ("HEADING_2", "FND-AQD-07-R03 • ناقص | Incomplete"), (N, "الوجه: فقط | Only"), (N, "سطر حر"),
        ("HEADING_2", "مواعيد العرض | Schedule"), (N, "بعد يوم ثم ٣ أيام.")))
    add("cards declared only", "cards", "FND-AQD-07", doc(("TITLE", "x"), (N, "FND-AQD-07-R01"), (N, "FND-AQD-07-R02 • O1")))
    add("activity headed", "activity", "FND-AQD-07", doc(
        ("TITLE", "عنوان النشاط؟"), (N, "Activity title?"),
        (N, "FND-AQD-07-A01 • classification • ترتيب العرض ١ • ٢–٤ دقائق • v1.0"),
        (N, "الهدف: هدف النشاط. | Objective: The goal."),
        ("HEADING_2", "تعليمات المتعلم | Instructions"), (N, "اقرأ البطاقات."), (N, "Read the cards."),
        ("HEADING_2", "الفئات | Categories"), (N, "C1 • فئة أولى. | First group."), (N, "C2 • فئة ثانية. | Second group."),
        ("HEADING_2", "البطاقات | Cards"), (N, "I1 • بطاقة أولى. | First card."), (N, "I2 • بطاقة ثانية. | Second card."),
        ("HEADING_2", "مفتاح التصحيح والتغذية الراجعة | Key and feedback"),
        (N, "I1 → C1 • صواب: جيد. | Correct: Good."),
        (N, "عند الخطأ: أعد. | Try again: Look again. • FND-AQD-07-E05"),
        (N, "I2 → C2 • صواب: نعم. | Correct: Yes."),
        (N, "عند الخطأ: راجع. | Try again: Recheck. • FND-AQD-07-E04، FND-AQD-07-E06"),
        ("HEADING_2", "التشغيل | Delivery"),
        (N, "المعرّفات محلية. المفتاح الكامل I1=C1، I2=C2. تتاح الإعادة."), (N, "IDs are local."),
        (N, "زر التحقق: تحقّق / Check. زر الإعادة: أعد / Retry. رسالة الإتمام: اكتمل. / Done.")))
    add("activity full key disagrees", "activity", "FND-AQD-07", doc(
        (N, "FND-AQD-07-A01 • matching"), ("HEADING_2", "الفئات | Categories"), (N, "C1 • أ | A"), (N, "C2 • ب | B"),
        ("HEADING_2", "البطاقات"), (N, "I1 • س | Q"), ("HEADING_2", "المفتاح | Key"), (N, "I1 → C1 • صواب: نعم | Correct: yes"),
        ("HEADING_2", "التشغيل | Delivery"), (N, "المفتاح الكامل I1=C2.")))
    add("activity full key only", "activity", "FND-AQD-07", doc(
        (N, "FND-AQD-07-A01 • تأمل / reflection"), ("HEADING_2", "الفئات | Categories"), (N, "C1 • أ | A"),
        ("HEADING_2", "البطاقات"), (N, "I1 • س | Q"), ("HEADING_2", "التشغيل | Delivery"), (N, "المفتاح الكامل I1=C9.")))
    add("evidence headed", "evidence", "FND-AQD-07", doc(
        ("TITLE", "سجل"), (N, "FND-AQD-07 • v1.0"), (N, "تمهيد عام."),
        ("HEADING_2", "FND-AQD-07-E01 • غاية | Purpose"), (N, "مصدر، الآية ١. ﴿نص مشكول﴾"),
        (N, "المعنى التعليمي: معنى. | Meaning text. <https://example.org/1/1>"),
        ("HEADING_2", "FND-AQD-07-E02 • رواية | Report"), (N, "راو. كتاب، باب، رقم ٥."), (N, "«متن» وجه الاستفادة. https://example.org/h/5"),
        ("HEADING_2", "FND-AQD-07-E03 • بلا نص | Empty"),
        ("HEADING_2", "النصوص والحقوق | Text and permissions"), (N, "ملاحظة حقوق أولى."), (N, "ملاحظة حقوق ثانية."),
        ("HEADING_2", "الربط داخل مدار الهدى | In-app reading"), (N, "سجل hadeethenc:123، منشور. | Open it. https://example.org/x"),
        ("HEADING_2", "سجل المصادر | Source register"), (N, "FND-AQD-07-E04 • مذكور في السجل فقط")))
    add("review log", "review", "FND-AQD-07", doc(
        ("TITLE", "بطاقة الدرس وسجل المراجعة"), (N, "FND-AQD-07 • v1.0 • ٤ ديسمبر • مسودة"),
        ("HEADING_2", "بيانات الدرس | Lesson metadata"), (N, "العنوان: عنوان؟"), (N, "English title: Title?"),
        (N, "التأسيس / Foundation • العقيدة / Creed (AQD) • الوحدة / Unit • الترتيب: ٧ من ١٠ في المسار، و٤٧ من ٨٠ في المستوى. متطلبات سابقة: FND-AQD-06."),
        (N, "الوصف: وصف."), (N, "Description: Text."), (N, "الهدف المعتمد: هدف. | Goal."),
        (N, "مؤشرات الفهم: مؤشر. | Indicator."), (N, "المدة: ٥ دقائق."),
        ("HEADING_2", "مواد الإنتاج | Lesson assets"), (N, "المقال   https://docs.google.com/document/d/AbC_1-x/edit"), (N, "رابط مفقود"),
        ("HEADING_2", "ملاحظات التسجيل | Recording notes"), (N, "ملاحظة تسجيل."),
        ("HEADING_2", "سجل المراجعة | Review record"), (N, "ملاحظة مراجع داخلية."), ("HEADING_2", "أخرى"), (N, "سطر حر")))
    # FND-AQD-02-style layouts: branches and cards without bullets, "K1 → B2. صحيح: … / Correct: … عند الخطأ: …",
    # a closing review-schedule note, evidence at the end of a card side, and a compact lesson card.
    add("activity branches", "activity", "FND-AQD-08", doc(
        ("TITLE", "ارسم خريطة | Build a map"),
        (N, "FND-AQD-08-A01 • matching • 3–4 دقائق • هدف التدريب: تمييز / Distinguish."),
        (N, "ارسم الأفرع."), (N, "Draw the branches."),
        ("HEADING_2", "أسماء الأفرع | Branch labels"),
        (N, "B1 فرع أول / First • سؤال؟ / Question?"), (N, "B2 فرع ثان / Second • سؤال آخر؟ / Another?"),
        ("HEADING_2", "البطاقات | Cards"), (N, "K1 بطاقة أولى. / First card."), (N, "K2 بطاقة ثانية. / Second card."),
        ("HEADING_2", "المفتاح والتغذية الراجعة | Answer key and feedback"),
        (N, "K1 → B2. صحيح: لأن. / Correct: Because. عند الخطأ: راجع «كلمة». / Try again: Read “word”. • FND-AQD-08-E02"),
        (N, "K2 → B1. صحيح: نعم. / Correct: Yes. • FND-AQD-08-E01، FND-AQD-08-E03"),
        ("HEADING_2", "الإتمام | Completion"), (N, "يكتمل عند المطابقة."), (N, "Complete when matched.")))
    add("cards with schedule note", "cards", "FND-AQD-08", doc(
        ("TITLE", "بطاقات | Recall cards"), (N, "FND-AQD-08 • v1.0 • تُعرض الإجابة. / Reveal."),
        ("HEADING_2", "FND-AQD-08-R01 • استرجاع | Recall"), (N, "س: سؤال؟ / Question?"), (N, "ج: جواب. / Answer. • FND-AQD-08-E01"),
        ("HEADING_2", "FND-AQD-08-R02 • تمييز | Recognise"), (N, "س: سؤال آخر؟ / Another?"), (N, "ج: جواب آخر. / Other answer."),
        (N, "مواعيد المراجعة: بعد ١ و٣ أيام. / Review after 1 and 3 days.")))
    add("review log compact", "review", "FND-AQD-08", doc(
        ("TITLE", "بطاقة الدرس وسجل المراجعة"), (N, "FND-AQD-08 • الإصدار 1.0 • ٤ ديسمبر • مسودة"),
        (N, "عنوان: فرعي | Title: sub"),
        (N, "التأسيس • العقيدة (AQD) • الوحدة الأولى • ٨ من ١٠ في المسار و٨ من ٨٠ في المستوى. يوصى بـ FND-AQD-07. | Foundation • Creed • Lesson 8."),
        (N, "وصف: وصف قصير. | Short description."), (N, "الهدف المعتمد: هدف. | Goal."), (N, "المؤشرات: مؤشر."),
        ("HEADING_2", "زمن التعلم والوسائط"), (N, "خمس دقائق."),
        ("HEADING_2", "فهرس ملفات المسودة"), (N, "المقال   <https://docs.google.com/document/d/AbC_2-y/edit>"),
        ("HEADING_2", "المراجعة"), (N, "بانتظار مراجع.")))
    add("review log prose", "review", "INT-AQD-09", doc(
        ("TITLE", "بيانات الدرس وسجل المراجعة"), (N, "INT-AQD-09 | عنوان تجريبي | Sample title"),
        ("HEADING_1", "الهوية والتعلم"),
        (N, "المستوى INT، المسار AQD مسار تجريبي، الوحدة الثالثة «وحدة» (09–12)، الترتيب 9 من 15 في المسار. v1.0، ٤ ديسمبر. الجمهور طالب تجريبي. المتطلب المساند FND-AQD-02 من منهج التأسيس."),
        (N, "وصف: وصف عربي قصير. Description: A short description."),
        (N, "الهدف المنهجي: هدف عام. O1 أول / First. O2 ثان / Second. محاور الدرس: أ، ب."),
        ("HEADING_1", "القراءة والصوت والوسيط"), (N, "زمن تقديري."),
        ("HEADING_1", "تحقق تحريري"), (N, "ملاحظة مراجع."),
        ("HEADING_1", "ملفات الحزمة"), (N, "01 - Lesson AR — https://docs.google.com/document/d/AbC_3-z/edit?usp=drivesdk")))
    add("review log heading card", "review", "ADV-AQD-09", doc(
        ("TITLE", "مراجعة مسودة عنوان تجريبي"),
        (N, "ADV-AQD-09 • Sample Title • ADV • AQD • وحدة تجريبية، ترتيب 9 من 20 في المسار • v0.1 • ٤ ديسمبر"),
        ("HEADING_1", "الوصف والأهداف"), (N, "وصف عربي قصير للدرس. A short English description."),
        (N, "الهدف المنهجي: هدف عام. OBJ1 أول. OBJ2 ثان. In English: a general goal."),
        (N, "المحاور: أ، ب. مراجعة مساعدة: FND-AQD-02."),
        ("HEADING_1", "تحقق تحريري"), (N, "ملاحظة."), ("HEADING_1", "وسائط الدرس"), (N, "لم يبدأ التسجيل."),
        ("HEADING_1", "ملفات المراجعة"), (N, "ADV-AQD-09 - 01 - Lesson AR https://docs.google.com/document/d/AbC_4/edit")))
    add("evidence one-line entries", "evidence", "ADV-AQD-09", doc(
        ("TITLE", "ملف الأدلة | Evidence"), (N, "ADV-AQD-09 • v0.1 • مسودة"),
        ("HEADING_1", "المسألة | ADV-AQD-09-I01"), (N, "سؤال المسألة؟ Question?"),
        ("HEADING_1", "ملف الطالب | Source packet"),
        (N, "E01 • قرآن، موضع. نص الشاهد «مثال» والإحالة S01."), (N, "E02 • شرح، S02. ملخص أصلي. Summary."),
        ("HEADING_1", "خريطتا الاستدلال | Two maps"), (N, "الموضع. E01 ← سؤال ← E02."),
        ("HEADING_1", "سجل المصادر | References"), (N, "S01 • مصدر. S02 • مصدر آخر. https://example.org/a"),
        (N, "Mapping: E01/S01, E02/S02.")))
    add("explicit ungraded open task", "activity", "FND-AQD-03", doc(
        ("TITLE", "تدريب | Practice"), (N, "FND-AQD-03-A01 • open_task • ٢–٤ دقائق • هدف: هدف / Goal."),
        (N, "فكر. / Think."), (N, "P1 • سؤال؟ / Question?"),
        (N, "M1 • نموذج. / Model. • FND-AQD-03-E01"),
        (N, "فحص ذاتي: راجع. / Self-check: Review."),
        (N, "إذا اكتمل المعنى: تابع. / If clear: Continue. إذا غاب شيء: راجع. / If missing: Review."),
        (N, "يكتمل التدريب بالمراجعة. لا تصحيح آلي. / Complete by reviewing. No auto grading.")))
    add("compact bilingual review", "review", "FND-AQD-03", doc(
        ("TITLE", "بطاقة"), (N, "FND-AQD-03 • v1.0 • مسودة"),
        (N, "عنوان | Title"), (N, "التأسيس / Foundation • العقيدة / Creed • مدخل / Introduction • ٣ من ١٠ في المسار، و٣ من ٨٠ في المستوى. لا متطلب إلزاميًا."),
        (N, "الوصف: وصف. | Description."), (N, "الهدف: هدف. | Goal. مؤشرا الاختبار: فهم."),
        ("HEADING_2", "دورة الدرس والمدة"), (N, "مقدمة ثم قراءة."),
        ("HEADING_2", "المراجعة"), (N, "مسودة للمراجعة.")))
    add("prose lesson card with split file index", "review", "FND-AQD-04", doc(
        ("TITLE", "بطاقة | Record"), (N, "FND-AQD-04 • عنوان | Title"),
        (N, "المستوى التأسيسي، المسار العقيدة، وحدة مدخل، الدرس ٤ من ١٠. الإصدار 1.0، مسودة. يوصى بسبق درس سابق. | Foundation, Creed, Introduction unit, lesson 4 of 10."),
        (N, "يتعلم الطالب مفهومًا. | Learners explain a concept."),
        (N, "مدة المحتوى المتوقعة ٥–٨ دقائق لكل لغة، ملاحظة."),
        (N, "المحتوى التعليمي والمفاتيح: ملاحظة."),
        (N, "فهرس الملفات | File index"), (N, "درس عربي"), (N, "https://docs.google.com/document/d/AbC_4/edit")))
    add("compact matching with passage keys", "activity", "FND-AQD-05", doc(
        ("TITLE", "مطابقة | Matching"), (N, "FND-AQD-05-A01 • O2 • matching • 3 دقائق / minutes"),
        (N, "صل. / Match."), (N, "L1 — عبارة / Statement"), (N, "S1 — دليل / Passage"),
        (N, "المفتاح | Key • L1–S1 (E03)."), (N, "التغذية الراجعة / Feedback"),
        (N, "L1 ✓ صحيح. / Correct. ↺ راجع. / Retry."), (N, "الإتمام بالمطابقة. / Complete by matching.")))
    add("compact study cards with evidence", "activity", "FND-AQD-06", doc(
        ("TITLE", "بطاقات | Cards"), (N, "FND-AQD-06-A01 • بطاقات تعليمية / Study cards • O1 • 3–5 min"),
        (N, "راجع. / Study."), (N, "الوجوه / Fronts"), (N, "ONE أول / First"),
        (N, "الأظهر / Backs"), (N, "TWO ثان / Second"), (N, "مفتاح التقليب والتغذية الراجعة / Flip to check"),
        (N, "ONE أول / First — TWO ثان / Second • E02 • دليل / Reference"),
        (N, "صحيح: اقرأ. / Correct: read."), (N, "الإتمام بالمراجعة. / Complete by reviewing.")))
    add("ordinal outcome card", "review", "FND-AQD-05", doc(
        ("TITLE", "بطاقة"), (N, "التأسيس • العقيدة • الدرس الخامس | Foundation • Creed • Lesson 5"),
        (N, "عنوان | Title • v1.0 • مسودة"), (N, "يتعلم الطالب مفهومًا. / Learners explain a concept."),
        (N, "O1 هدف / Outcome"), (N, "للمراجعة السابقة: FND-AQD-02."), (N, "خريطة 03: نص."), (N, "Editorial checks completed.")))
    add("code-header outcome card", "review", "FND-AQD-06", doc(
        ("TITLE", "بطاقة"), (N, "FND-AQD-06 • العقيدة / Creed • التأسيس / Foundation • 6 • v1.0 • 4 Dec 2026"),
        (N, "عنوان / Title"), (N, "وصف: وصف. / Description."), (N, "O1 هدف / Outcome"),
        (N, "مراجعة سابقة: FND-AQD-02."), (N, "المادة البصرية: نص."), (N, "Human scholarly and language approval pending.")))
    add("recall answer and separate bilingual reference", "flashcards", "FND-AQD-06", doc(
        ("TITLE", "بطاقات"), (N, "FND-AQD-06-R01 • O1 • E01"), (N, "سؤال؟ / Question?"),
        (N, "جواب. / Answer. مرجع / Reference.")))
    add("review log empty", "review", "FND-AQD-07", doc(("TITLE", "x")))
    add("compact Foundation letter options", "quiz", "FND-AQD-04", doc(
        (N, "النجاح ١ من ١"), (N, "FND-AQD-04-Q01 • فهم | Understanding • سهل • الدرس/المسار"),
        (N, "سؤال؟ | Question?"), (N, "A • أ | A"), (N, "B • ب | B"),
        (N, "المفتاح B. شرح. | Key B. Explanation. • E01، E02")))
    add("compact Foundation word options", "quiz", "FND-AQD-06", doc(
        (N, "١/١ للنجاح المقترح"), (N, "Q01 • O1 • فهم / Understanding • E01"),
        (N, "سؤال؟ / Question?"), (N, "ONE أ / One · TWO ب / Two"),
        (N, "TWO ✓ شرح. / Explanation.")))
    add("letter key MCQ with aggregate", "quiz", "INT-AQD-07", doc(
        (N, "النجاح 1/1"), (N, "INT-AQD-07-Q01 | O1 | MCQ | فهم / comprehension | tags: example"),
        (N, "سؤال؟ / Question?"), (N, "A جواب / Answer"), (N, "B بديل / Alternative"),
        (N, "Key A. صحيح: شرح. Correct: Explanation. خطأ: راجع. Retry: Review. E01 SRC-X."),
        (N, "Aggregate key: Q01 A.")))
    add("four separately labelled card sides", "flashcards", "INT-AQD-07", doc(
        (N, "INT-AQD-07-R01 | O1/O2 | دليل / evidence"), (N, "Front AR: سؤال؟"), (N, "Back AR: جواب."),
        (N, "Front EN: Question?"), (N, "Back EN: Answer."), (N, "Evidence: E01 SRC-X.")))
    add("dash and paired source evidence", "evidence", "ADV-AQD-07", doc(
        (N, "E01/SRC01 | دليل. نص المصدر."), (N, "E02 — دليل آخر. نص آخر.")))
    add("shared letter classification", "activity", "INT-AQD-08", doc(
        (N, "INT-AQD-08-A01 | تصنيف / Classification | v0.1"),
        (N, "اقرأ العبارات. Read the statements."),
        (N, "الفئات / Categories: A نص / Text؛ B شرح / Commentary."),
        (N, "I01 — عبارة / Statement. Key A, E01–E03. صحيح: نص. Correct: Text."),
        (N, "I02 — شرح / Explanation. Key B; E04. صحيح: شرح. Correct: Commentary."),
        (N, "التغذية الراجعة: راجع المصدر. مفتاح A/B.")))
    add("inline word quiz with explicit feedback", "quiz", "INT-SAL-07", doc(
        (N, "اجتياز 1/1"), (N, "INT-SAL-07-Q01 | O1 | فهم / comparison"),
        (N, "سؤال؟ / Question?"), (N, "ONE — 1"), (N, "TWO — اثنان / Two"),
        (N, "Key TWO. صواب: صحيح. خطأ: راجع. / Correct: Right. Retry: Review. E01/E02."),
        (N, "التوزيع: مثال.")))
    add("inline card sides with one and two line headers", "cards", "INT-SAL-07", doc(
        (N, "INT-SAL-07-R01 | O1: وجه: سؤال؟ ظهر: جواب. Front: Question? Back: Answer. E01/E02."),
        (N, "INT-SAL-07-R02 | O2 | دليل / evidence"),
        (N, "وجه: سؤال؟ ظهر: جواب. Front: Question? Back: Answer. E01/E02.")))
    add("scenario classification with repeated categories", "activity", "INT-SAL-08", t.scenario_classification_doc())
    add("audio text matching and application", "activity", "INT-SAL-07", t.audio_text_matching_doc())
    add("compact word key with one explanation", "quiz", "INT-SAL-08", t.compact_word_quiz_doc())
    add("combined bilingual card back and source locator", "cards", "INT-SAL-15", t.combined_back_cards_doc())
    add("unitless inline metadata", "review", "INT-SAL-10", t.unitless_metadata_doc())
    add("draft metadata with Arabic-only outcomes", "review", "INT-SAL-13", t.draft_metadata_doc())
    add("variable branching decision choices", "activity", "INT-SAL-09", t.variable_scenario_doc())
    add("variable scenario classification choices", "activity", "INT-SAL-11", t.variable_scenario_doc("INT-SAL-11", "scenario_classification"))
    add("keyed matching bank and aggregate", "activity", "INT-SAL-15", t.keyed_matching_doc())
    add("private untracked plan", "activity", "INT-SAL-14", t.private_plan_doc())
    add("inline case study choices", "activity", "INT-SAL-12", t.case_study_doc())
    add("decision tree text choices", "activity", "INT-SAL-13", t.decision_tree_doc())
    add("numbered quiz inline key", "quiz", "INT-SAL-12", t.numbered_quiz_doc("INT-SAL-12", True))
    add("numbered quiz separated key and feedback", "quiz", "INT-SAL-13", t.numbered_quiz_doc())
    fq, fc, fr = t.fasting_variant_docs()
    add("fasting quiz footer without colon", "quiz", "INT-FST-06", fq)
    add("fasting card review footer", "cards", "INT-FST-06", fc)
    add("fasting metadata punctuation", "review", "INT-FST-06", fr)
    add("shared case bank split feedback", "activity", "INT-FST-08", t.shared_case_doc(separate=True))
    add("shared case bank combined feedback", "activity", "INT-FST-08", t.shared_case_doc())
    add("compact fasting timeline", "activity", "INT-FST-03", t.compact_fasting_doc())
    add("private fasting self review", "activity", "INT-FST-09", t.fasting_private_plan_doc())
    add("generic one-line quiz", "quiz", "INT-HAD-01", doc(
        (N, "INT-HAD-01-QUIZ | 2 × 1 | نجاح 2/2 بلا تقريب | v0.1"), (N, "Single choice; stable option IDs A/B/C."),
        (N, "Q01 O1 | recall | E01 | ما الفكرة؟ What is the idea? A فكرة أ / idea a; B فكرة ب / idea b; C فكرة ج / idea c. Key A. السبب. Reason."),
        (N, "Q02 O2 | analysis | E02/E04 | ما الإجراء؟ A post says something. What should you do? A تحقق / verify; B انشر / share. Key A. لا. No."),
        (N, "عند الخطأ راجع الدليل. Review the evidence.")))
    add("generic option-line quiz with summary key", "quiz", "ADV-AQD-09", doc(
        (N, "ADV-AQD-09-QUIZ | 2 single-choice questions | 2/2 passes, no rounding."),
        (N, "Q01 | O1 | understanding | E01/E02. ما المعنى؟ / What is the meaning?"),
        (N, "a: الأول / the first. b: الثاني / the second. c: الثالث / the third."),
        (N, "Key a. صواب: حددت. خطأ: راجع. Correct: identified; reread."),
        (N, "Q02 | O2/O3 | application | E04–E06. ما الأنسب؟ / Which fits?"), (N, "a: هذا / this. b: ذاك / that."),
        (N, "Key b. صواب: نعم. خطأ: لا. Correct: yes."), (N, "Full key a,b.")))
    add("generic quiz summary key conflict", "quiz", "ADV-AQD-09", doc(
        (N, "2/2 passes"), (N, "Q01 | O1 | x | E01. س؟ / Q?"), (N, "a: أ / a. b: ب / b."), (N, "Key a."),
        (N, "Q02 | O1 | x | E01. س؟ / Q?"), (N, "a: أ / a. b: ب / b."), (N, "Key b."), (N, "Full key a,a.")))
    add("generic lettered option lines", "quiz", "INT-USL-01", doc(
        (N, "INT-USL-01-QUIZ | 1 × 1 | النجاح 1/1 بلا تقريب"), (N, "INT-USL-01-Q01 | O1 | recall | E01/E02"),
        (N, "أي علم؟ / Which discipline?"), (N, "A — علم أ / Discipline a"), (N, "B — علم ب / Discipline b"),
        (N, "answer\\_key=B"), (N, "التفسير / Correct: لأنه كذلك. / Because it is so."),
        (N, "عند الخطأ / Incorrect: راجع المقال. Revisit the article.")))
    add("generic key evidence and Arabic-only option", "quiz", "INT-QUR-09", doc(
        (N, "خمسة أسئلة؛ نجاح 1/1 دون خصم."), (N, "Q01 | O3 | معرفة / recall"), (N, "أي مما يلي النص؟ / Which is the text?"),
        (N, "A ﴿نص مقتبس﴾؛ B شرح عربي / Arabic explanation؛ C شرح آخر / another explanation."),
        (N, "Key A. E01,E09. صحيح: هذا هو النص. / This is the text. خطأ: الشرح غير النص. / Commentary is not the text."),
        (N, "المفتاح A. لا اختبار على غير ذلك.")))
    add("generic pipe cards", "cards", "INT-HAD-01", doc(
        (N, "INT-HAD-01 | Flashcards | v0.1"), (N, "R01 O1 E01 | ما هذا؟ / What is this? | شيء / a thing."),
        (N, "R02 O2 E03/E05 | ما ذاك؟ / What is that? | آخر / another."), (N, "مراجعة 1،3،7 يومًا. No grades.")))
    add("generic labelled cards", "cards", "ADV-AQD-09", doc(
        (N, "FLASHCARDS | review after 1,3,7 days."), (N, "R01 | O1 | E01 | principle. أمام: ما الأصل؟ / What principle? خلف: أصل / a principle."),
        (N, "All short IDs prefixed.")))
    add("generic front and back lines", "cards", "INT-USL-01", doc(
        (N, "بطاقات المراجعة | Retrieval cards"), (N, "INT-USL-01-R01 | O1 | مصطلح / term | E01"),
        (N, "وجه / Front: ما هذا؟ / What is it?"), (N, "ظهر / Back: هو كذا. / It is so."), (N, "المراجعة بعد 1 و3 أيام.")))
    add("generic card without back", "cards", "INT-USL-01", doc((N, "R01 | O1 | E01 | أمام: سؤال فقط / question only")))
    add("article title beside the lesson id", "article", "INT-AQD-06", doc((N, "عنوان الدرس — INT-AQD-06"), ("HEADING_1", "مقدمة"), (N, "نص.")))
    add("article without title", "article", "INT-AQD-06", doc((N, "مقدمة بلا معرف"), (N, "نص.")))
    add("article", "article", "FND-AQD-01", doc(("TITLE", "عنوان"), ("HEADING_2", "قسم"), (N, "قُلْ هُوَ  — “quotes”\tx"), ("HEADING_3", "فرعي")))
    add("fictional ethics letter cases", "activity", "INT-ETH-01", t.ethics_letter_cases_doc())
    add("labelled ethics spending choices", "activity", "INT-ETH-05", t.ethics_letter_cases_doc(True))
    add("inconsistent ethics summary", "activity", "INT-ETH-05", t.ethics_letter_cases_doc(True, True))
    add("separated ethics category keys", "activity", "INT-ETH-07", t.separated_classification_doc())
    add("inconsistent separated category keys", "activity", "INT-ETH-07", t.separated_classification_doc(True))
    add("Quran compact labelled cards", "cards", "INT-QUR-10", t.quran_inline_cards_doc())
    add("Quran compact piped cards", "cards", "INT-QUR-12", t.quran_inline_cards_doc(True))
    add("Quran reversed card evidence range", "cards", "INT-QUR-12", t.quran_inline_cards_doc(True, True))
    add("Quran compact quiz", "quiz", "INT-QUR-01", t.quran_compact_quiz_doc())
    add("Quran compact quiz inconsistent key", "quiz", "INT-QUR-01", t.quran_compact_quiz_doc(True))
    add("Quran compact quiz reversed evidence range", "quiz", "INT-QUR-01", t.quran_compact_quiz_doc(False, True))
    add("generic semicolon and bare-number options", "quiz", "ADV-ZAK-08", doc(
        (N, "ADV-ZAK-08-QUIZ — 3 أسئلة، نجاح 2/3؛ خيارات A/B/C."),
        (N, "Q01 OBJ1 E03 — هل الأول هو الثاني؟ / Is the first the second? A لا no؛ B نعم yes؛ C أحيانًا sometimes. Key A. صواب: مختلفان / distinct. خطأ: راجع / revisit."),
        (N, "Q02 OBJ3 C06 — 60−10؟ / Model base? A 60 B 50 C 70. Key B. صواب: حسم / deduction."),
        (N, "Q03 OBJ2 understanding E01: ما العلامة؟ / Which sign? a الأولى / first; b الثانية / second; c الثالثة / third. Key a. صحيح: هي. Correct: it is. خطأ: راجع. Incorrect: review.")))
    # One paragraph per question: full id in brackets, `ar | en` skill, options closed by full stops, the key repeated
    # for the English feedback, the pass mark in the closing note (`النجاح 2 من 2`).
    add("generic paragraph quiz with closing pass mark", "quiz", "INT-AQD-04", doc(
        (N, "INT-AQD-04-QUIZ • v0.1 • سؤالان | Two questions • Option IDs remain stable."),
        (N, "Q01 (INT-AQD-04-Q01) • O1 • معرفة | Recall • E01. ما اللون الأول؟ Which colour is first? A الأحمر / red. B الأزرق / blue. C الأخضر / green. المفتاح A. الأحمر أولًا. Key A. Red comes first."),
        (N, "Q02 (INT-AQD-04-Q02) • O2 • فهم | Interpret • E01/E02. أي ترتيب صحيح؟ Which order is right? A من الصغير / from small. B من الكبير / from large. المفتاح B يبدأ بالأكبر. Key B starts with the largest."),
        (N, "نقطة للصحيح، النجاح 2 من 2. One point each. Pass at two of two.")))
    add("generic paragraph quiz keys disagree and bracket id", "quiz", "INT-AQD-04", doc(
        (N, "pass 1/1"),
        (N, "Q01 (INT-AQD-04-Q02) • O1 • معرفة | Recall • E01. ما الأول؟ Which first? A أ / a. B ب / b. المفتاح A. نص. Key B. Text.")))
    # English written before Arabic in options, a topic tag after the skill, evidence and its source closing the feedback.
    add("generic English-first options and closing evidence", "quiz", "INT-ETH-11", doc(
        (N, "INT-ETH-11-QUIZ | 1 items | pass 1/1"),
        (N, "Q01 | O1 | معرفة / recall | shapes"), (N, "ما الشكل المستدير؟ / Which shape is round?"),
        (N, "A circle / دائرة"), (N, "B square / مربع"),
        (N, "Key A. Correct: الدائرة مستديرة. / A circle is round. Incorrect: راجع الأشكال. / Review the shapes. E02, Book 12."),
        (N, "مراجعة المفاتيح: A. / No other answers.")))
    add("generic Key Q01-B and final key", "quiz", "INT-ETH-12", doc(
        (N, "INT-ETH-12-QUIZ | v0.1"), (N, "نقطة واحدة، 2/2 للنجاح. / pass 2/2."),
        (N, "Q01 O1 | معرفة / recall | terms"), (N, "ما العدد الزوجي؟ / Which number is even?"),
        (N, "A ثلاثة / three؛ B أربعة / four؛ C خمسة / five."),
        (N, "Key Q01-B. E03. صحيح: الأربعة زوجية. / Four is even. خطأ: راجع القسمة. / Review division."),
        (N, "Q02 O2 | فهم / comparison | order"), (N, "أيهما أكبر؟ / Which is larger?"),
        (N, "A عشرة / ten; B واحد / one."),
        (N, "Key Q02-A. E01,E02. صحيح: العشرة أكبر. / Ten is larger. خطأ: قارن. / Compare."),
        (N, "مفتاح نهائي B,A. لا أسئلة أخرى. / No other questions.")))
    # A written alternative (`Q02-T`) of an item that needs approved media: never counted with it.
    add("generic written alternative of a media item", "quiz", "INT-QUR-10", doc(
        (N, "INT-QUR-10-QUIZ | v0.1"), (N, "سؤالان؛ 2/2 نجاح. Q02-T بديل نصي. / Two items, pass 2/2."),
        (N, "Q01 | O1 | معرفة / recall"), (N, "كم ضلعًا للمثلث؟ / How many sides has a triangle?"), (N, "A 3؛ B 4؛ C 5."),
        (N, "Key A. E01. صحيح: ثلاثة. / Three. خطأ: عدّ الأضلاع. / Count the sides."),
        (N, "Q02 | O2 | تطبيق / listening recognition (disabled pending approval)"),
        (N, "يستمع المتعلم إلى المقطع ثم يختار الصوت. / Listen to the clip and choose the sound."), (N, "A أ؛ B ب."),
        (N, "Key B. E02; media asset CLIP-01; do not activate without approval. صحيح: هذه العينة. / This sample. خطأ: أعد الاستماع. / Replay."),
        (N, "Q02-T | O2 | تطبيق بديل / written fallback"),
        (N, "لا يتوفر تسجيل. ما الخطوة المناسبة؟ / No recording is available. What is the right step?"),
        (N, "A التخمين / guessing؛ B سؤال المعلم / asking the teacher."),
        (N, "Key B. E03. صحيح: اسأل. / Ask. خطأ: لا تخمن. / Do not guess."),
        (N, "المفتاح A,B في أي نسخة. / Same keys in either version.")))
    add("generic prompt without English", "quiz", "INT-HAD-02", doc(
        (N, "INT-HAD-02-QUIZ | 1 × 1 | النجاح 1/1 بلا تقريب"),
        (N, "Q01 O1 | recall | E01 | ما الأول؟ A أ / a; B ب / b. Key A. لأنه أول. First. Retry: count."),
        (N, "التفسير بعد الإجابة. No other notes.")))
    add("generic bare key letter", "quiz", "ADV-FST-01", doc(
        (N, "Quiz 2 objective questions Q01–Q02; 1 point each; pass proposed 2/2 after approval."),
        (N, "Q01 O1 E01: ما الحالة؟ / What is the case? a إكمال / completion؛ b 31؛ c زيادة / addition. a؛ في النص."),
        (N, "Q02 O2 E02: هل يكفي؟ / Is it enough? a نعم؛ b لا؛ c لا أعلم. b.")))
    add("generic bare letter that is not an option", "quiz", "ADV-FST-01", doc((N, "pass 1/1"), (N, "Q01 O1: س؟ / Q? a أ / a؛ b ب / b. d؛ شرح.")))
    add("generic plain lettered lines", "quiz", "ADV-HAD-02", doc(
        (N, "ADV-HAD-02-QUIZ | v0.1 | 1 questions"), (N, "النجاح 1/1 بعد الاعتماد."),
        (N, "Q01 OBJ1 understanding E01: من المتكلم؟ / Who speaks?"), (N, "a الشيخ / teacher"), (N, "b الطالب / student"),
        (N, "Key a. صواب: هو. خطأ: راجع. Correct: it is."), (N, "المفتاح a.")))
    add("generic question-id options and Answer", "quiz", "ADV-ETH-02", doc(
        (N, "ADV-ETH-02-QUIZ | v0.1 | 10 أسئلة"), (N, "اختيار واحد؛ النجاح 1/1."),
        (N, "ADV-ETH-02-Q01 | OBJ1 | فهم Understanding | E01,E02 | skill: comparison | tags X,Y | single\\_choice"), (N, "ما المعنى؟ / What is meant?"),
        (N, "ADV-ETH-02-Q01-A: الأول / the first"), (N, "ADV-ETH-02-Q01-B: الثاني / the second"),
        (N, "Answer: ADV-ETH-02-Q01-B | alternatives: none"), (N, "Correct feedback: نعم. / Yes."), (N, "Incorrect feedback: لا. / No."),
        (N, "review\\_status: draft"), (N, "Blueprint: 1 فهم. المفتاح: 01=B")))
    add("generic Answer key with Evidence line", "quiz", "ADV-QUR-02", doc(
        (N, "ADV-QUR-02-QUIZ | draft v0.1 | 1 questions, 1 point each, pass 1/1 proposed."),
        (N, "ADV-QUR-02-Q01 | OBJ1 | فهم | Understanding"), (N, "ما الموضوع؟"), (N, "What is the subject?"),
        (N, "a: الأول | the first"), (N, "b: الثاني | the second"), (N, "Answer key: a"),
        (N, "Correct: لأنه كذا. | Because so."), (N, "Incorrect: راجع. | Review."), (N, "Evidence: E01/E02")))
    add("generic mastery pass mark", "quiz", "ADV-USL-02", doc((N, "USL quiz | 1 questions single choice | 1/1 proposed mastery."), (N, "Q01 O1: س؟ / Q? a أ / a; b ب / b. Key b.")))
    add("generic back label only", "cards", "ADV-HAD-02", doc((N, "R01 OBJ1 E01: ما السماع؟ / Hearing? خلف: الشيخ يحدث. / Teacher speaks."), (N, "جدولة 1 و3 أيام.")))
    add("generic question-answer cards", "cards", "ADV-ETH-02", doc(
        (N, "R01 | OBJ1 | E01,E02 | مفهوم | ما الإخلاص؟ / What is it? — توجيه القصد. / Directing intent."),
        (N, "R02 E01: ما القسمة؟ / Model share? 50÷10=5 U."), (N, "R03 OBJ1: الحكم؟ / Ruling? ليس كذلك / not so."), (N, "معرف كامل ADV-ETH-02-Rxx؛ draft.")))
    add("generic cards after a layout read one card", "cards", "INT-ETH-09", doc(
        (N, "INT-ETH-09 | v0.1 | مراجعة"),
        (N, "R01 O1 قاعدة: ما الأول؟ / What is first? ظهر / Back: الأول هنا. / The first here. E01."),
        (N, "R02 O1 فرق: ما الثاني؟ / What is second? ظهر: الثاني هنا. / The second here. E01,E02."),
        (N, "المراجعة بعد 1،3 أيام. / Review at 1,3 days.")))
    add("generic unlabelled cards closed by question marks", "cards", "INT-QUR-08", doc(
        (N, "INT-QUR-08 | Flashcards | v0.1"),
        (N, "R01 O1 E01: وجه: ما الحرف؟ Front: which letter? ظهر: ب. Back: ba."),
        (N, "R02 O1 E02: ما الصفة؟ Which feature? صفة أولى. First feature."),
        (N, "R03 O2 E03: متى؟ When? عند الوقف / when stopping."),
        (N, "المراجعة بعد 1،3 أيام؛ Review 1,3 days.")))
    add("evidence with source codes after the id", "evidence", "ADV-HAD-02", doc(
        (N, "ملف الأدلة | Evidence & Sources"), (N, "ADV-HAD-02 | v0.1"), (N, "I01: سؤال؟"), (N, "S01: مصدر أول https://example.org/a"),
        (N, "E01/S01 — نص الدليل الأول. EN: first."), (N, "E02/S01/S02 — نص الثاني."), (N, "O01: ملاحظة E01."), (N, "حالات C01: حالة.")))
    add("one document holding both articles", "split", "INT-ETH-09", doc(
        (N, "عنوان الدرس"), (N, "INT-ETH-09 | البناء العلمي | مسودة"), ("HEADING_2", "مقدمة"), (N, "نص عربي أول."), (N, "نص عربي ثان."),
        (N, "Lesson title"), (N, "INT-ETH-09 | Intermediate | Draft"), ("HEADING_2", "Introduction"), (N, "First English text."), (N, "Second English text.")))
    # Generic open activities: kept as written, never graded; synthetic wording only.
    add("generic research project with prompts and model answers", "activity_generic", "ADV-AQD-02", doc(
        ("TITLE", "النشاط | Activity"),
        (N, "ADV-AQD-02-A01 • مشروع بحثي / Research project • O1/O2 • 20 دقيقة • هدف: مقارنة مصدرين / Compare two sources"),
        (N, "اقرأ النصين ثم أجب. Read both texts, then answer."),
        (N, "1. ما الفكرة المشتركة؟ / What idea do they share? E01"),
        (N, "2) ما الفرق في المنهج؟ / How does the method differ? E02–E03"),
        ("HEADING_2", "الإجابة النموذجية | Model answer"),
        (N, "1. كلاهما يذكر المبدأ نفسه. / Both state the same principle."),
        (N, "2. أحدهما يبدأ بالنص والآخر بالقاعدة. / One starts from the text, the other from the rule."),
        (N, "الأدلة | Sources: E01، E02"),
        ("HEADING_2", "التشغيل | Delivery"),
        (N, "زر التحقق: تحقق"),
        (N, "completion_mode: mark_complete"),
        ("HEADING_2", "الإتمام | Completion"),
        (N, "يكتمل التدريب بعد عرض الإجابة النموذجية."),
    ))
    add("generic declared matching without a readable key", "activity_generic", "INT-HAD-05", doc(
        (N, "INT-HAD-05-A01 • مطابقة / Matching • هدف: ربط المصطلح بتعريفه"),
        (N, "صل كل مصطلح بتعريفه."),
        (N, "- مصطلح أول"),
        (N, "- مصطلح ثان"),
        (N, "Match each term to its definition."),
    ))
    add("generic activity without an id line", "activity_generic", "ADV-USL-03", doc(
        ("HEADING_1", "تأمل ذاتي / Self reflection"),
        (N, "اكتب ما تعلمته في سطرين."),
        (N, "Write what you learned in two lines."),
    ))
    add("generic two activities, a repeated id and an empty one", "activity_generic", "ADV-HAD-07", doc(
        (N, "ADV-HAD-07-A01 • دراسة حالة / Case study"),
        (N, "Q1: ما الحكم الذي تستنتجه؟ What would you conclude?"),
        (N, "Q1: سؤال مكرر"),
        (N, "المفتاح: الإجابة تعتمد على الدليل المذكور."),
        (N, "ADV-HAD-07-A02 • unknown label"),
        (N, "نص للدراسة فقط."),
        (N, "ADV-HAD-07-A02 • مكرر"),
        (N, "ADV-HAD-07-A03"),
        (N, "التشغيل: لا شيء"),
    ))

    add("two id lines in one language are not split", "split", "INT-ETH-09", doc(
        (N, "عنوان"), (N, "INT-ETH-09 | أول"), (N, "نص عربي."), (N, "INT-ETH-09 | ثان"), (N, "نص عربي آخر.")))
    add("full-id evidence with hyphenated source codes and a lead-in", "evidence", "INT-AQD-09", doc(
        (N, "INT-AQD-09 • عنوان | Title • v0.1"),
        (N, "INT-AQD-09-E01 / SRC-Q1-2 — نص أول. https://example.org/a"),
        (N, "INT-AQD-09-S01 • قراءة موجّهة | Guided reading • E01"), (N, "اقرأ النص."),
        (N, "استكمال • 4 ديسمبر • INT-AQD-09-E02 / SRC-X-9. نص ثان. https://example.org/b"),
        (N, "https://example.org/c"), (N, "ملاحظة ختامية.")))
    add("source-prefixed evidence with a status note", "evidence", "ADV-PUR-02", doc((N, "E11/SRC07 (معلق): نص."), (N, "E05 SRC-Q831–3/T831–3 — نص آخر.")))
    return out


if __name__ == "__main__":
    json.dump(cases(), sys.stdout, ensure_ascii=False)
