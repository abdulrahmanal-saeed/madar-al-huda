"""Tests for the Riyad as-Salihin extraction tools, on invented pages (no real content).

Run: python3 -m unittest -v test_riyad   (from this folder)
"""
import json
import tempfile
import unittest
import urllib.error
from pathlib import Path

import riyad_blocks as rb
import riyad_edition as ed
import riyad_fetch as fetch
import riyad_parse as parse
import riyad_report as report_tool
import riyad_review as review

sys_path_fix = None


def row(tag, text, cls="", inner=None):
    attr = f' class="{cls}"' if cls else ""
    return f'<div class="row page"><div class="col d-flex"><{tag}{attr}>{inner if inner is not None else text}</{tag}></div></div>'


def page(rows, extra=""):
    return ("<html><body><div class=\"mainNavBar\"><h1>site header</h1></div>" + extra +
            '<div class="single-page-inner">' + "".join(rows) + "</div><div class=\"container-paginate\"></div></body></html>")


def chapter_ar(number=1, first_global=1, hadiths=2, label_style="ar", shared=False, with_verse=True):
    rows = [row("h1", "بسم الله")] if number == 1 else []
    rows.append(row("h1", f"{number} ــ باب اختبار {number}", "title"))
    if with_verse:
        rows.append(row("p", "", inner='قال الله: <span class="c2">(آية اختبار)</span> <span class="c5">[البينة: 5]</span>'))
        rows.append(row("h2", "هداية الآيات:"))
        rows.append(row("p", "1) فائدة من الآية."))
    for i in range(hadiths):
        g = first_global + i
        label = f"{i + 1}/{g}" if label_style == "ar" else f"{g}/{i + 1}"
        rows.append(row("p", "", "special", f'{label}ــ وعَنْ أَبِي هُرَيْرَةَ رضي الله عنه قال: <span class="c3">«نص اختبار {g}»</span>. رواه مسلم.'))
        if i == 0:
            rows.append(row("p", "", inner=f'وفي رواية له: <span class="c3">«رواية أخرى {g}»</span>'))
        if not shared or i == hadiths - 1:
            rows.append(row("h2", "غريب الحديث:"))
            rows.append(row("p", f"كلمة{g}: معنى {g}."))
            rows.append(row("h2", "هداية الأحاديث:" if shared else "هداية الحديث:"))
            rows.append(row("p", f"1) هداية {g}."))
    return page(rows)


def chapter_en(number=1, first_global=1, hadiths=2, drop=None):
    rows = [row("h1", f"{number}. Chapter on test {number}", "title")]
    for i in range(hadiths):
        g = first_global + i
        if drop == g:
            continue
        rows.append(row("p", f"{g}/{i + 1}- Abu Hurayrah (may Allah be pleased with him) said: “Test text {g}” Narrated by Muslim."))
        rows.append(row("h2", "Words in the Hadīth:"))
        rows.append(row("p", f"word{g}: meaning {g}."))
        rows.append(row("h2", "Guidance from the Hadīth:"))
        rows.append(row("p", f"1) Guidance {g}."))
    return page(rows)


class Blocks(unittest.TestCase):
    def test_blocks_keep_order_tags_classes_and_spans(self):
        result = rb.parse_blocks(chapter_ar(hadiths=1))
        tags = [b["tag"] for b in result["blocks"]]
        self.assertEqual(tags[:3], ["h1", "h1", "p"])
        self.assertTrue(any("special" in b["classes"] for b in result["blocks"]))
        self.assertTrue(any(s["classes"] == ["c5"] for b in result["blocks"] for s in b["spans"]))
        self.assertNotIn("site header", " ".join(b["text"] for b in result["blocks"]))

    def test_unknown_inline_tags_are_reported(self):
        html = page([row("p", "", inner="a <marquee>moving</marquee> b")])
        self.assertIn("marquee", rb.parse_blocks(html)["unknownTags"])


class Parse(unittest.TestCase):
    def test_arabic_chapter(self):
        out = parse.parse_page("ar", 5, chapter_ar(number=1, hadiths=2))
        self.assertEqual(out["chapterNumber"], 1)
        self.assertEqual(len(out["hadiths"]), 2)
        h = out["hadiths"][0]
        self.assertEqual((h["local"], h["number"]), (1, 1))
        self.assertEqual(h["narrator"], "أَبِي هُرَيْرَةَ")
        self.assertEqual(h["takhrij"], "رواه مسلم.")
        self.assertTrue(h["text"].endswith("»"))
        self.assertEqual(len(h["variants"]), 1)
        self.assertEqual(h["words"], [{"word": "كلمة1", "meaning": "معنى 1."}])
        self.assertEqual(out["quranRefs"], [{"surah": 98, "from": 5, "to": 5}])
        self.assertEqual([(s["kind"], s["items"]) for s in out["chapterSections"]], [("guidance_verses", ["1) فائدة من الآية."])])
        self.assertEqual(out["unmappedHeadings"], [])

    def test_local_and_global_numbers_in_both_orders(self):
        ar = parse.parse_page("ar", 120, chapter_ar(number=116, first_global=774, hadiths=3))
        self.assertEqual([(h["local"], h["number"]) for h in ar["hadiths"]], [(1, 774), (2, 775), (3, 776)])
        en = parse.parse_page("en", 120, chapter_en(number=116, first_global=774, hadiths=3))
        self.assertEqual([(h["local"], h["number"]) for h in en["hadiths"]], [(1, 774), (2, 775), (3, 776)])
        self.assertEqual(en["chapterNumber"], 116)

    def test_english_label_without_a_dash(self):
        html = page([row("h1", "1- Chapter", "title"), row("p", "4/4 Abu Bakr (may Allah be pleased with him) said: “text”")])
        out = parse.parse_page("en", 5, html)
        self.assertEqual(len(out["hadiths"]), 1)
        self.assertEqual(out["hadiths"][0]["narrator"], "Abu Bakr")

    def test_a_shared_section_belongs_to_every_hadith_of_the_run(self):
        out = parse.parse_page("ar", 9, chapter_ar(number=3, first_global=10, hadiths=3, shared=True, with_verse=False))
        self.assertEqual(out["sharedSections"], 1)
        self.assertTrue(all(h["guidance"] and h["guidance"][0]["shared"] for h in out["hadiths"]))
        # The singular words label after a run could belong to any hadith of it: it is counted as ambiguous and attached to NONE of
        # them; it is kept apart, with the size of the run, for a reviewer.
        self.assertEqual(out["ambiguousScope"], 1)
        self.assertEqual([len(h["words"]) for h in out["hadiths"]], [0, 0, 0])
        self.assertEqual([len(h["unassigned"]) for h in out["hadiths"]], [0, 0, 1])
        self.assertEqual(out["hadiths"][2]["unassigned"][0]["candidatesInRun"], 3)

    def test_a_trailing_gloss_is_not_taken_for_a_takhrij(self):
        html = page([row("h1", "1 ــ باب", "title"), row("p", "", "special", '1/1ــ وعن أنس رضي الله عنه: <span class="c3">«نص»</span>. القربة.')])
        h = parse.parse_page("ar", 5, html)["hadiths"][0]
        self.assertEqual(h["takhrij"], "")
        self.assertIn("القربة", h["text"])

    def test_unmapped_headings_are_kept_as_benefit_sections_and_reported(self):
        html = page([row("h1", "1 ــ باب", "title"), row("p", "1/1ــ وعن أنس رضي الله عنه: <span class=\"c3\">«نص»</span>. رواه مسلم."),
                     row("h3", "فائدة نفيسة:"), row("p", "نص الفائدة.")])
        out = parse.parse_page("ar", 5, html)
        self.assertEqual(out["unmappedHeadings"], ["فائدة نفيسة:"])
        self.assertEqual(out["hadiths"][0]["benefits"], [{"label": "فائدة نفيسة:", "items": ["نص الفائدة."], "shared": False}])

    def test_headings_before_the_first_hadith_belong_to_the_chapter(self):
        html = page([row("h1", "1 ــ باب", "title"), row("h2", "غريب الآيات:"), row("p", "كلمة: معنى."), row("h3", "الظلم نوعان:"), row("p", "أول وثان.")])
        out = parse.parse_page("ar", 5, html)
        self.assertEqual([(s["kind"], s["label"]) for s in out["chapterSections"]], [("verse_words", "غريب الآيات:"), ("benefit", "الظلم نوعان:")])

    def test_transition_headings_are_markers_not_content(self):
        html = page([row("h1", "1 ــ باب", "title"), row("h2", "وأما الأحاديث:"), row("p", "1/1ــ وعن أنس رضي الله عنه: <span class=\"c3\">«نص»</span>. رواه مسلم.")])
        out = parse.parse_page("ar", 5, html)
        self.assertEqual((out["markers"], out["unmappedHeadings"], len(out["hadiths"])), (1, [], 1))

    def test_unread_references_are_reported(self):
        html = page([row("h1", "1 ــ باب", "title"),
                     row("p", "", inner='<span class="c5">[سورة وهمية: 5]</span> <span class="c5">[البقرة: 999]</span>')])
        out = parse.parse_page("ar", 5, html)
        self.assertEqual(out["quranRefs"], [])
        self.assertEqual(len(out["unreadRefs"]), 2)

    def test_surah_names_come_from_the_repository_list(self):
        self.assertEqual(parse.surah_number("آل عمران"), 3)
        self.assertEqual(parse.surah_number("الناس"), 114)
        self.assertIsNone(parse.surah_number("لا شيء"))

    def test_empty_marker_headings_are_ignored(self):
        html = page([row("h1", "1- Chapter", "title"), row("p", "1/1- A (may Allah be pleased with him) said: “t”"), row("h2", "--"), row("p", "--")])
        out = parse.parse_page("en", 5, html)
        self.assertEqual(out["unmappedHeadings"], [])
        self.assertEqual(out["hadiths"][0]["words"], [])


class Numbering(unittest.TestCase):
    def pages(self, numbers_by_page):
        return {p: {"hadiths": [{"number": n} for n in nums]} for p, nums in numbers_by_page.items()}

    def test_a_printed_slip_between_two_consistent_numbers_is_repaired_and_recorded(self):
        pages = self.pages({1: [10, 11, 12], 2: [13, 11, 15, 16]})
        anomalies = []
        ed.repair_numbers(pages, "ar", anomalies)
        self.assertEqual([h["number"] for h in pages[2]["hadiths"]], [13, 14, 15, 16])
        self.assertEqual(pages[2]["hadiths"][1]["printedNumber"], 11)
        self.assertEqual(anomalies, [{"lang": "ar", "page": 2, "printed": 11, "used": 14, "resolved": True}])

    def test_a_lost_digit_is_repaired(self):
        pages = self.pages({1: [1132, 1133, 134, 1135]})
        ed.repair_numbers(pages, "ar", [])
        self.assertEqual([h["number"] for h in pages[1]["hadiths"]], [1132, 1133, 1134, 1135])

    def test_a_real_gap_or_an_unclear_break_is_left_as_printed_and_listed(self):
        pages = self.pages({1: [1, 2, 7, 8]})
        anomalies = []
        ed.repair_numbers(pages, "en", anomalies)
        self.assertEqual([h["number"] for h in pages[1]["hadiths"]], [1, 2, 7, 8])
        self.assertEqual(anomalies, [{"lang": "en", "page": 1, "printed": 7, "used": 7, "resolved": False, "numbersAbsentBefore": [3, 4, 5, 6]}])

    def test_clean_numbering_changes_nothing(self):
        pages = self.pages({1: [1, 2, 3], 2: [4, 5]})
        anomalies = []
        ed.repair_numbers(pages, "ar", anomalies)
        self.assertEqual(anomalies, [])
        self.assertTrue(all(h["printedNumber"] == h["number"] for p in pages.values() for h in p["hadiths"]))

    def test_a_repaired_number_gets_a_labelled_editor_note(self):
        a = {"number": 2, "printedNumber": 9, "text": "x", "variants": [], "narrator": "", "takhrij": "", "notes": [], "words": [], "guidance": [], "benefits": []}
        entry = ed.hadith_entry(a, None, "c", False, False)
        self.assertIn("«9»", entry["editorNote"]["ar"])
        self.assertIn("«9»", entry["editorNote"]["en"])


class Fetch(unittest.TestCase):
    class Resp:
        def __init__(self, body, status=200):
            self.body, self.status = body, status

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def read(self, n=-1):
            return self.body

    class Opener:
        def __init__(self, script):
            self.script, self.calls = list(script), []

        def open(self, request, timeout=None):
            self.calls.append(request.full_url)
            item = self.script.pop(0)
            if isinstance(item, int):
                raise urllib.error.HTTPError(request.full_url, item, "err", {"Retry-After": "5"} if item == 429 else {}, None)
            if isinstance(item, Exception):
                raise item
            return Fetch.Resp(item)

    def client(self, script, **kw):
        sleeps = []
        c = fetch.Client(opener=self.Opener(script), sleep=sleeps.append, clock=lambda: 0.0, **kw)
        c.sleeps = sleeps
        return c

    def test_retries_server_errors_with_backoff_then_succeeds(self):
        c = self.client([500, 503, b"<html>ok</html>"])
        self.assertEqual(c.get("https://riyadh.islamenc.com/ar/page/5", check_robots=False), (200, b"<html>ok</html>"))
        self.assertEqual([s for s in c.sleeps if s != 1.5], [2, 4])

    def test_gives_up_after_the_retries(self):
        c = self.client([500] * 10, retries=2)
        with self.assertRaises(fetch.Stop):
            c.get("https://riyadh.islamenc.com/ar/page/5", check_robots=False)

    def test_an_access_restriction_stops_and_is_never_worked_around(self):
        for code in (401, 403, 451):
            c = self.client([code, b"never reached"])
            with self.assertRaises(fetch.Stop) as ctx:
                c.get("https://riyadh.islamenc.com/ar/page/5", check_robots=False)
            self.assertIn("without trying to get around", str(ctx.exception))
            self.assertEqual(len(c.opener.calls), 1)

    def test_429_waits_once_for_retry_after_then_stops(self):
        c = self.client([429, 429, b"x"])
        with self.assertRaises(fetch.Stop):
            c.get("https://riyadh.islamenc.com/ar/page/5", check_robots=False)
        self.assertEqual(c.sleeps.count(5), 1)
        self.assertEqual(len(c.opener.calls), 2)

    def test_network_errors_are_retried(self):
        c = self.client([urllib.error.URLError("down"), TimeoutError(), b"fine"])
        self.assertEqual(c.get("https://riyadh.islamenc.com/en", check_robots=False)[0], 200)

    def test_robots_txt_is_obeyed(self):
        c = self.client([b"User-agent: *\nDisallow: /ar/page/\n"])
        c.load_robots()
        with self.assertRaises(fetch.Stop):
            c.get("https://riyadh.islamenc.com/ar/page/5")
        self.assertTrue(c.allowed("https://riyadh.islamenc.com/ar"))

    def test_requests_are_spaced(self):
        times = iter([0.0, 0.2, 0.2, 5.0, 5.0])
        sleeps = []
        c = fetch.Client(delay=1.5, opener=self.Opener([b"a", b"b"]), sleep=sleeps.append, clock=lambda: next(times))
        c.get("https://x/1", check_robots=False)
        c.get("https://x/2", check_robots=False)
        self.assertEqual(len(sleeps), 1)
        self.assertAlmostEqual(sleeps[0], 1.3, places=3)

    def test_fetch_resumes_from_the_checkpoint_and_logs_failures(self):
        out = Path(tempfile.mkdtemp())
        body = b"<html>" + b"x" * 3000 + b"</html>"
        c = self.client([body, body, 404, body])
        self.assertEqual(fetch.cmd_fetch(c, out, [5, 6], ["ar", "en"]), 0)
        checkpoint = json.loads((out / "checkpoint.json").read_text())
        self.assertEqual(checkpoint["pages"]["ar/5"]["status"], "ok")
        self.assertEqual(checkpoint["pages"]["ar/6"]["status"], "http-404")
        self.assertTrue((out / "failures.jsonl").exists())
        # A second run fetches only what is missing (the 404 page is tried again, intact files are not).
        c2 = self.client([body])
        fetch.cmd_fetch(c2, out, [5, 6], ["ar", "en"])
        self.assertEqual(len(c2.opener.calls), 1)
        # A damaged file is fetched again.
        (out / "raw/ar/page-5.html").write_bytes(b"damaged")
        c3 = self.client([body])
        fetch.cmd_fetch(c3, out, [5], ["ar"])
        self.assertEqual(len(c3.opener.calls), 1)

    def test_a_stop_is_recorded_and_ends_the_run(self):
        out = Path(tempfile.mkdtemp())
        c = self.client([403])
        self.assertEqual(fetch.cmd_fetch(c, out, [5, 6], ["ar", "en"]), 3)
        self.assertIn("403", (out / "failures.jsonl").read_text())

    def test_raw_pages_never_go_to_a_tracked_path(self):
        import subprocess
        repo = Path(tempfile.mkdtemp())
        subprocess.run(["git", "init", "-q", str(repo)], check=True)
        with self.assertRaises(fetch.Stop):
            fetch.ensure_private(repo / "raw")

    def test_the_table_of_contents_is_read_in_both_languages(self):
        for lang, title in (("ar", "1 ــ باب"), ("en", "1- Chapter")):
            html = ('<nav id="book-titles"><ul>'
                    f'<li><a class="nav-link d-flex" href="https://riyadh.islamenc.com/{lang}/page/1"><h1>Book</h1></a>'
                    f'<a class="dropdown-item-edit main-trans tagh1" href="https://riyadh.islamenc.com/{lang}/page/5"><h1> {title} </h1></a>'
                    f'<a class="dropdown-item-edit tagh2" style="direction:ltr" href="https://riyadh.islamenc.com/{lang}/page/5"><h2>Part:</h2></a></li></ul></nav>')
            entries = fetch.parse_toc(html)
            self.assertEqual([e["page"] for e in entries], [1, 5, 5])
            self.assertEqual(entries[1]["level"], "tagh1")
            self.assertEqual(fetch.page_ids(entries), [1, 5])


class Edition(unittest.TestCase):
    def work(self, ar_pages, en_pages, headings=()):
        work = Path(tempfile.mkdtemp())
        for lang, pages in (("ar", ar_pages), ("en", en_pages)):
            (work / "parsed" / lang).mkdir(parents=True)
            for number, html in pages.items():
                (work / "parsed" / lang / f"page-{number}.json").write_text(json.dumps(parse.parse_page(lang, number, html), ensure_ascii=False), encoding="utf-8")
        entries = lambda lang: [{"page": 1, "level": "page", "heading": 1, "title": "كتاب" if lang == "ar" else "Book"}] + [
            {"page": p, "level": "tagh1", "heading": 1, "title": t} for p, t in headings]
        (work / "toc.json").write_text(json.dumps({"ar": {"entries": entries("ar")}, "en": {"entries": entries("en")}}), encoding="utf-8")
        (work / "checkpoint.json").write_text(json.dumps({"pages": {"ar/5": {"status": "ok", "sha256": "a" * 64, "fetchedAt": "2026-12-01T00:00:00+00:00"}}}), encoding="utf-8")
        return work

    def build(self, ar_pages, en_pages, headings=()):
        return ed.build(self.work(ar_pages, en_pages, headings), ed.HERE / "riyad_provenance.json")

    def test_aligned_pages_carry_both_languages(self):
        edition, report = self.build({5: chapter_ar(1, 1, 2)}, {5: chapter_en(1, 1, 2)})
        self.assertEqual(report["alignedPages"], 1)
        first = edition["entries"][0]
        self.assertEqual(first["number"], "1")
        self.assertIn("Test text 1", first["translation"])
        self.assertTrue(first["text"].endswith("»"))
        self.assertEqual(first["narrator"]["en"], "Abu Hurayrah")
        # Arabic and English word items are separate (their counts and order are not known to correspond).
        self.assertEqual([w["meaning"] for w in first["words"]], [{"ar": "معنى 1.", "en": ""}, {"ar": "", "en": "meaning 1."}])
        self.assertTrue(all(not (b["ar"] and b["en"]) for b in first["benefits"]))

    def test_a_missing_english_hadith_is_reported_and_nothing_is_paired_by_position(self):
        edition, report = self.build({5: chapter_ar(1, 1, 3)}, {5: chapter_en(1, 1, 3, drop=2)})
        self.assertEqual(report["countMismatch"], [{"page": 5, "ar": 3, "en": 2}])
        self.assertEqual({e["number"]: ("translation" in e) for e in edition["entries"]}, {"1": True, "2": False, "3": True})
        self.assertIn({"page": 5, "arabicNumberWithoutEnglish": 2}, report["numberMismatch"])

    def test_a_different_chapter_number_leaves_the_english_out(self):
        edition, report = self.build({5: chapter_ar(1, 1, 1)}, {5: chapter_en(2, 1, 1)})
        self.assertEqual(report["chapterNumberMismatch"], [5])
        self.assertNotIn("translation", edition["entries"][0])

    def test_book_headings_become_parents_in_order(self):
        edition, _ = self.build({5: chapter_ar(1, 1, 1), 6: chapter_ar(2, 2, 1), 7: chapter_ar(3, 3, 1)},
                                {5: chapter_en(1, 1, 1), 6: chapter_en(2, 2, 1), 7: chapter_en(3, 3, 1)}, headings=[(6, "كتاب الأدب")])
        by_id = {c["id"]: c for c in edition["chapters"]}
        self.assertEqual(by_id["riyad-ch-1"].get("parentId"), None)
        self.assertEqual(by_id["riyad-ch-2"]["parentId"], "riyad-book-1")
        self.assertEqual(by_id["riyad-ch-3"]["parentId"], "riyad-book-1")
        self.assertEqual(by_id["riyad-book-1"]["title"]["ar"], "كتاب الأدب")

    def test_the_edition_is_valid_for_the_import_tool(self):
        import match_book_loader
        edition, _ = self.build({5: chapter_ar(1, 1, 2), 6: chapter_ar(2, 3, 2, with_verse=False)}, {5: chapter_en(1, 1, 2), 6: chapter_en(2, 3, 2)})
        self.assertEqual(match_book_loader.validate(edition), [])

    def test_shared_sections_get_a_labelled_editor_note(self):
        edition, _ = self.build({5: chapter_ar(1, 1, 3, shared=True, with_verse=False)}, {5: chapter_en(1, 1, 3)})
        self.assertTrue(all("editorNote" in e for e in edition["entries"]))

    def test_provenance_is_complete_and_never_guessed(self):
        edition, _ = self.build({5: chapter_ar(1, 1, 1)}, {5: chapter_en(1, 1, 1)})
        text = edition["provenance"]["text"]
        for key in ("author", "editor", "publisher", "edition", "year", "numbering", "url", "licence", "dataVersion", "sha256", "extractedAt"):
            self.assertTrue(text[key])
        self.assertEqual(text["editor"], "not stated by the source")
        self.assertEqual(text["extractedAt"], "2026-12-01")


class Report(unittest.TestCase):
    def test_the_public_report_has_counts_and_never_wording(self):
        work = Edition().work({5: chapter_ar(1, 1, 3, shared=True), 6: chapter_ar(2, 4, 2, with_verse=False)}, {5: chapter_en(1, 1, 3), 6: chapter_en(2, 4, 2)})
        edition, alignment = ed.build(work, ed.HERE / "riyad_provenance.json")
        edition["chapters"] = [dict(c, id=c["id"]) for c in edition["chapters"]]
        match = {"coverage": {"repeatedHadiths": 0, "repeatCandidates": [["1", "2"]], "repeatCandidatesIgnoringFormatting": [["1", "2"], ["3", "4"]],
                              "notLinkedForReview": [], "sharedWithHadeethenc": 0}}
        structure = {"pages": {"ar": {"variants": 2, "unmappedHeadings": 0, "ambiguousScope": 1}}, "oddWordItems": 0, "unattached": 0, "unknownTags": {}}
        data = report_tool.build(edition, alignment, match, structure)
        self.assertEqual(data["hadiths"]["extracted"], 5)
        self.assertEqual(data["hadiths"]["expectedCount"], None)
        self.assertEqual(data["structure"]["chapters"], 2)
        self.assertEqual(data["shared"]["repeatCandidatesIgnoringDiacritics"], 2)
        self.assertEqual(data["review"]["status"], "drafts only: nothing approved or published")
        text = json.dumps(data, ensure_ascii=False) + report_tool.markdown(data)
        for entry in edition["entries"]:
            self.assertNotIn(entry["text"][:12], text)
        self.assertNotIn("باب اختبار", text)
        import match_book_loader
        with self.assertRaises(Exception):
            match_book_loader.assert_no_wording(text + edition["entries"][0]["text"], {"entries": edition["entries"], "chapters": edition["chapters"]})



class ReportWording(unittest.TestCase):
    def test_the_coverage_report_does_not_say_ambiguous_sections_were_attached(self):
        source = (Path(__file__).parent / "riyad_report.py").read_text(encoding="utf-8")
        self.assertNotIn("was attached to the last one", source)
        self.assertIn("attached to **no** hadith", source)


class ReviewWorksheets(unittest.TestCase):
    def pages(self):
        ar = {9: parse.parse_page("ar", 9, chapter_ar(number=3, first_global=1, hadiths=3, shared=True, with_verse=False)),
              10: parse.parse_page("ar", 10, chapter_ar(number=4, first_global=4, hadiths=2, with_verse=False))}
        en = {9: parse.parse_page("en", 9, chapter_en(number=3, first_global=1, hadiths=3, drop=[1])),
              10: parse.parse_page("en", 10, chapter_en(number=4, first_global=4, hadiths=2))}
        return ar, en

    def test_missing_numbers_missing_english_and_ambiguous_sections_are_listed(self):
        ar, en = self.pages()
        sheets = review.worksheets(ar, en, [])
        self.assertEqual([m["number"] for m in sheets["missingNumbers"]], [])           # 1..5 are continuous
        ar[10]["hadiths"][0]["number"] = 5                                               # a gap at 4 -> one number absent from the source
        gap = review.worksheets(ar, en, [])["missingNumbers"]
        self.assertEqual([(m["number"], m["previousNumber"], m["nextNumber"]) for m in gap], [(4, 3, 5)])
        no_english = review.worksheets(ar, {10: en[10]}, [])["englishMissing"]
        self.assertEqual({(x["page"], x["reason"]) for x in no_english}, {(9, "no English page")})
        # The ambiguous singular label is listed, with the run it could belong to, and attached to no hadith.
        self.assertEqual([(x["section"], x["hadithsInRun"], x["candidateNumbers"]) for x in sheets["ambiguousSections"] if x["lang"] == "ar"],
                         [("words", 3, [1, 2, 3])])
        self.assertTrue(all(not h["words"] for h in ar[9]["hadiths"]))

    def test_nothing_ambiguous_reaches_the_edition(self):
        ar, _ = self.pages()
        entry = ed.hadith_entry(dict(ar[9]["hadiths"][2], printedNumber=ar[9]["hadiths"][2]["number"]), None, "ch", False, False)
        self.assertNotIn("words", entry)                # the singular words section is not attributed by guesswork

    def test_a_section_before_any_hadith_is_listed_as_unattached(self):
        html = page([row("h1", "1 ــ باب", "title"), row("h2", "غريب الحديث:"), row("p", "كلمة: معنى."),
                     row("p", "", "special", "1/1ــ وعن أنس رضي الله عنه: «نص». رواه مسلم.")])
        out = parse.parse_page("ar", 5, html)
        self.assertEqual(out["unattachedAt"], [{"after": 0, "kind": "section"}])
        self.assertEqual(len(out["unattached"]), 1)


if __name__ == "__main__":
    unittest.main()
