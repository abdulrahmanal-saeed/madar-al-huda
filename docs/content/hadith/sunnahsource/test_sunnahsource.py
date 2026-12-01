"""Tests for the SunnahSource adapter against an INVENTED in-memory server shaped like the real API
(GET ?book=&page=&per_page=, header X-API-Key, per_page capped at 50). No network, no real key, no real text.
Key-shaped strings are built at run time so no key-shaped text sits in this file."""
import io
import json
import os
import tempfile
import unittest
import urllib.error
from pathlib import Path
from urllib.parse import parse_qs, urlparse

import sunnahsource as ss
import sunnahsource_config as cfg

FAKE = "hapi_" + "ab12" * 8          # key-shaped, invented
FAKE2 = "hapi_" + "cd34" * 8
BASE = "https://sunnahsource.org/hadithapis/api/"


def env(**extra):
    base = {"SUNNAHSOURCE_KEY_NAWAWI40": FAKE, "SUNNAHSOURCE_KEY_BULUGH": FAKE2, "SUNNAHSOURCE_KEY_BUKHARI": FAKE,
            "SUNNAHSOURCE_DELAY_SECONDS": "1"}
    base.update(extra)
    return base


class Response(io.BytesIO):
    def __init__(self, data, url=BASE):
        super().__init__(data)
        self.url = url

    def geturl(self):
        return self.url

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


def invented_hadith(i, kitab=None, heading=None, grade=""):
    kitab = kitab or (1 + (i - 1) // 6)
    return {"id": i if i != 127 else 40751, "hadithNumber": str(i) if i != 7 else "7a", "chapterId": str(kitab), "bookSlug": "x",
            "arabic": {"hadith": f"نص اختبار {i}", "heading": heading(i) if heading else ""},
            "english": {"hadith": f"Invented text {i}", "heading": "", "narrator": f"Narrated invented {i}:"},
            "chapter": {"number": str(kitab), "arabic": f"كتاب {kitab}", "english": f"Book {kitab}"},
            "grading": grade, "gradeArabic": "", "source": "Source: invented", "sunnahRef": f"Invented {i}", "inBookRef": f"Book {kitab}, Hadith {i}"}


class FakeServer:
    """The API as verified live: page/per_page, per_page capped at 50, empty page beyond the end, ids that are keys not positions."""

    def __init__(self, total=5, fail=None, heading=None, grade=""):
        self.total, self.fail, self.requests, self.heading, self.grade = total, list(fail or []), [], heading, grade

    def open(self, request, timeout=30):
        self.requests.append(request)
        if self.fail:
            outcome = self.fail.pop(0)
            if isinstance(outcome, int):
                raise urllib.error.HTTPError(request.full_url, outcome, "x", {}, io.BytesIO(b"{}"))
            raise outcome
        q = parse_qs(urlparse(request.full_url).query)
        page, per = int(q.get("page", ["1"])[0]), min(int(q.get("per_page", ["50"])[0]), 50)
        start = (page - 1) * per
        rows = [invented_hadith(i, heading=self.heading, grade=self.grade) for i in range(start + 1, min(start + per, self.total) + 1)]
        pages = -(-self.total // per)
        body = {"book": {"slug": q["book"][0], "name": "Invented Book", "arabicName": "كتاب اختبار", "languagePair": "arabic_english", "hadithCount": self.total},
                "page": page, "perPage": per, "total": self.total, "totalPages": pages, "hadiths": rows}
        return Response(json.dumps(body).encode(), request.full_url)


def client(server, **extra):
    sleeps = []
    c = ss.Client(cfg.Settings(env(**extra)), opener=server, sleep=sleeps.append, clock=lambda: 0.0)
    c.sleeps = sleeps
    return c


class ConfigTests(unittest.TestCase):
    def test_redact_removes_known_and_key_shaped_text(self):
        text = f"failed {FAKE} and {FAKE2} and token=short"
        self.assertNotIn("hapi_", cfg.redact(text, [FAKE]))

    def test_default_base_url_and_allow_list(self):
        self.assertEqual(cfg.Settings(env()).base_url, BASE)
        for bad in ("http://sunnahsource.org/x", "https://evil.example/x", "https://sunnahsource.org.evil.example/x"):
            with self.assertRaises(cfg.ConfigError, msg=bad):
                cfg.Settings(env(SUNNAHSOURCE_BASE_URL=bad)).base_url

    def test_missing_and_unknown_keys(self):
        s = cfg.Settings(env())
        with self.assertRaises(cfg.ConfigError):
            s.key("muslim")
        with self.assertRaises(cfg.ConfigError):
            s.key("nope")

    def test_every_book_has_a_key_variable_in_the_example_and_an_id_plan(self):
        text = (Path(__file__).resolve().parents[4] / ".env.example").read_text(encoding="utf-8")
        for book in cfg.BOOKS:
            self.assertIn(cfg.key_name(book) + "=", text)
        self.assertNotRegex(text, cfg.KEY_SHAPE)
        self.assertEqual(sorted(cfg.PRIORITY), sorted(cfg.BOOKS))
        planned = set(cfg.NEW_BOOK_IDS) | set(cfg.EXISTING_BOOK_IDS) | cfg.COMPARE_ONLY
        self.assertEqual(planned, set(cfg.BOOKS))
        self.assertEqual(len(set(cfg.NEW_BOOK_IDS.values()) | set(cfg.EXISTING_BOOK_IDS.values())), len(cfg.NEW_BOOK_IDS) + len(cfg.EXISTING_BOOK_IDS))

    def test_env_file_must_be_private_and_outside_a_tracked_path(self):
        with tempfile.TemporaryDirectory() as d:
            f = Path(d) / "k.env"
            f.write_text(f"SUNNAHSOURCE_KEY_NAWAWI40='{FAKE}'  # note\n# c\n")
            os.chmod(f, 0o644)
            with self.assertRaises(cfg.ConfigError):
                cfg.Settings({"SUNNAHSOURCE_ENV_FILE": str(f)})
            os.chmod(f, 0o600)
            self.assertEqual(cfg.Settings({"SUNNAHSOURCE_ENV_FILE": str(f)}).key("nawawi40"), FAKE)

    def test_env_file_and_data_inside_the_repository_are_refused(self):
        repo = Path(__file__).resolve().parents[4]
        with tempfile.TemporaryDirectory(dir=repo) as d:
            f = Path(d) / "keys.txt"
            f.write_text("x")
            os.chmod(f, 0o600)
            with self.assertRaises(cfg.ConfigError):
                cfg.Settings({"SUNNAHSOURCE_ENV_FILE": str(f)})
            with self.assertRaises(cfg.ConfigError):
                cfg.ensure_private_output(Path(d) / "raw")

    def test_private_output_is_tightened_to_owner_only(self):
        with tempfile.TemporaryDirectory() as d:
            folder = Path(d) / "out"
            folder.mkdir()
            os.chmod(folder, 0o755)
            cfg.ensure_private_output(folder)
            self.assertEqual(folder.stat().st_mode & 0o077, 0)

    def test_delay_never_below_one_second(self):
        self.assertEqual(cfg.Settings(env(SUNNAHSOURCE_DELAY_SECONDS="0.01")).delay, 1.0)


class ClientTests(unittest.TestCase):
    def test_request_shape_and_key_scope(self):
        server = FakeServer()
        client(server).get_json("nawawi40", {"page": 1, "per_page": 50})
        request = server.requests[0]
        self.assertEqual(request.get_header("X-api-key"), FAKE)
        self.assertEqual(request.get_header("Authorization"), None)
        self.assertTrue(request.full_url.startswith(BASE + "?book=nawawi40"))
        self.assertNotIn(FAKE, request.full_url)                                       # the key is in a header, never in the URL
        server = FakeServer()
        client(server).get_json("bulugh", {"page": 1, "per_page": 50})
        self.assertEqual(server.requests[0].get_header("X-api-key"), FAKE2)             # the key of THAT book only

    def test_per_page_above_the_cap_is_refused_before_any_request(self):
        server = FakeServer()
        with self.assertRaises(cfg.ConfigError):
            client(server).get_json("nawawi40", {"page": 1, "per_page": 51})
        self.assertEqual(server.requests, [])

    def test_a_redirect_is_never_followed(self):
        for code in (301, 302, 307, 308):
            server = FakeServer(fail=[code])
            with self.assertRaises(ss.Stop, msg=code):
                client(server).get_json("nawawi40", {"page": 1, "per_page": 50})
            self.assertEqual(len(server.requests), 1)

    def test_the_opener_itself_refuses_redirects(self):
        handler = ss._NoRedirect()
        self.assertIsNone(handler.redirect_request(None, None, 302, "Found", {}, "https://evil.example/"))

    def test_an_answer_from_another_address_is_refused(self):
        class Wandering(FakeServer):
            def open(self, request, timeout=30):
                r = super().open(request, timeout)
                r.url = "https://evil.example/hadithapis/api/"
                return r
        with self.assertRaises(ss.Stop):
            client(Wandering()).get_json("nawawi40", {"page": 1, "per_page": 50})

    def test_requests_are_spaced(self):
        c = ss.Client(cfg.Settings(env(SUNNAHSOURCE_DELAY_SECONDS="2")), opener=FakeServer(), sleep=(sl := []).append, clock=lambda: 0.5)
        c.get_json("nawawi40", {"page": 1, "per_page": 5})
        c.get_json("nawawi40", {"page": 2, "per_page": 5})
        self.assertEqual(sl, [2.0])

    def test_access_restrictions_stop_and_are_not_retried(self):
        for code in (401, 403, 429, 451):
            server = FakeServer(fail=[code])
            with self.assertRaises(ss.Stop, msg=code):
                client(server).get_json("nawawi40", {"page": 1, "per_page": 50})
            self.assertEqual(len(server.requests), 1)

    def test_server_errors_and_network_errors_retry_with_backoff_then_stop(self):
        server = FakeServer(fail=[500, urllib.error.URLError("down")])
        c = client(server)
        c.get_json("nawawi40", {"page": 1, "per_page": 50})
        self.assertEqual(len(server.requests), 3)
        self.assertEqual([x for x in c.sleeps if x >= 2], [2, 4])
        with self.assertRaises(ss.Stop):
            client(FakeServer(fail=[500] * 9)).get_json("nawawi40", {"page": 1, "per_page": 50})

    def test_a_key_never_appears_in_an_error(self):
        server = FakeServer(fail=[urllib.error.URLError(f"cannot reach {BASE}?k={FAKE}")] * 9)
        with self.assertRaises(ss.Stop) as caught:
            client(server).get_json("nawawi40", {"page": 1, "per_page": 50})
        self.assertNotIn("hapi_", str(caught.exception))


class PipelineTests(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.out = Path(self.dir.name)

    def tearDown(self):
        self.dir.cleanup()

    def test_full_download_pagination_checkpoint_and_private_files(self):
        server = FakeServer(total=120)
        state = ss.fetch_book(client(server), "nawawi40", self.out)
        self.assertTrue(state["done"])
        self.assertEqual((state["items"], state["total"], len(state["pages"])), (120, 120, 3))
        self.assertEqual([len(json.loads(p.read_text())["hadiths"]) for p in sorted((self.out / "nawawi40" / "raw").glob("page-*.json"))], [50, 50, 20])
        for path in self.out.rglob("*"):
            mode = path.stat().st_mode & 0o077
            self.assertEqual(mode, 0, f"{path} is readable by others")
            if path.is_file():
                self.assertNotIn(FAKE.encode(), path.read_bytes())
        before = len(server.requests)
        ss.fetch_book(client(server), "nawawi40", self.out)                                  # finished: nothing more is requested
        self.assertEqual(len(server.requests), before)

    def test_interrupted_run_resumes_without_repeating_or_skipping(self):
        server = FakeServer(total=120)
        ss.fetch_book(client(server), "nawawi40", self.out, max_pages=1)
        server.fail = [403]
        with self.assertRaises(ss.Stop):
            ss.fetch_book(client(server), "nawawi40", self.out)
        self.assertEqual(json.loads((self.out / "nawawi40" / "checkpoint.json").read_text())["nextPage"], 2)
        ss.fetch_book(client(server), "nawawi40", self.out)
        records = ss.normalise(ss.load_raw(self.out, "nawawi40"))
        self.assertEqual([r["order"] for r in records], list(range(1, 121)))
        self.assertEqual(len({r["id"] for r in records}), 120)

    def test_a_tampered_checkpoint_or_page_is_refused(self):
        ss.fetch_book(client(FakeServer(total=120)), "nawawi40", self.out, max_pages=2)
        cp = self.out / "nawawi40" / "checkpoint.json"
        data = json.loads(cp.read_text())
        data["nextPage"] = 3 + 5
        cp.write_text(json.dumps(data))
        with self.assertRaises(ss.Stop):
            ss.fetch_book(client(FakeServer(total=120)), "nawawi40", self.out)
        ss.save_checkpoint(self.out / "nawawi40", {k: v for k, v in data.items() if k != "checkpointSha256"} | {"nextPage": 3})   # re-sealed, intact
        page = self.out / "nawawi40" / "raw" / "page-00001.json"
        page.write_bytes(page.read_bytes() + b" ")
        with self.assertRaises(ss.Stop) as caught:
            ss.fetch_book(client(FakeServer(total=120)), "nawawi40", self.out)
        self.assertIn("SHA-256", str(caught.exception))

    def test_another_page_size_is_refused_not_mixed(self):
        ss.fetch_book(client(FakeServer(total=120)), "nawawi40", self.out, max_pages=1)
        cp = self.out / "nawawi40" / "checkpoint.json"
        data = json.loads(cp.read_text())
        data["perPage"] = 20
        ss.save_checkpoint(self.out / "nawawi40", data)
        with self.assertRaises(ss.Stop) as caught:
            ss.fetch_book(client(FakeServer(total=120)), "nawawi40", self.out)
        self.assertIn("page size", str(caught.exception))

    def test_a_sample_never_touches_the_full_download(self):
        server = FakeServer(total=120)
        ss.fetch_sample(client(server), "nawawi40", self.out, 5)
        self.assertEqual(len(json.loads((self.out / "sample" / "nawawi40" / "sample.json").read_text())["hadiths"]), 5)
        self.assertFalse((self.out / "nawawi40").exists())
        state = ss.fetch_book(client(server), "nawawi40", self.out)
        self.assertEqual(state["items"], 120)                                               # pages 1.. at 50: no overlap, no gap
        ss.fetch_sample(client(server), "nawawi40", self.out, 99)
        self.assertEqual(len(json.loads((self.out / "sample" / "nawawi40" / "sample.json").read_text())["hadiths"]), 25)

    def test_a_page_that_repeats_or_changes_the_size_stops_the_run(self):
        class Repeating(FakeServer):
            def open(self, request, timeout=30):
                r = super().open(request, timeout)
                body = json.loads(r.read())
                if body["page"] == 2:
                    body["hadiths"][0]["id"] = 1                                           # an id of page 1 again
                return Response(json.dumps(body).encode(), request.full_url)
        with self.assertRaises(ss.Stop):
            ss.fetch_book(client(Repeating(total=120)), "nawawi40", self.out)

        class ShortPage(FakeServer):
            def open(self, request, timeout=30):
                r = super().open(request, timeout)
                body = json.loads(r.read())
                body["hadiths"] = body["hadiths"][:-1]
                return Response(json.dumps(body).encode(), request.full_url)
        with self.assertRaises(ss.Stop) as caught:
            ss.fetch_book(client(ShortPage(total=120)), "bulugh", self.out)
        self.assertIn("expected", str(caught.exception))

    def test_ids_are_keys_not_positions(self):
        ss.fetch_book(client(FakeServer(total=130)), "nawawi40", self.out)                   # id 40751 sits at number 127
        records = ss.normalise(ss.load_raw(self.out, "nawawi40"))
        self.assertEqual(records[126]["id"], 40751)
        self.assertEqual(records[126]["number"], "127")

    def test_normalise_keeps_the_api_fields_and_the_whole_arabic_text(self):
        ss.fetch_book(client(FakeServer(total=3, grade="Sahih (Invented)")), "bulugh", self.out)
        records = ss.normalise(ss.load_raw(self.out, "bulugh"), "bulugh")
        r = records[0]
        self.assertEqual((r["number"], r["arabic"], r["english"], r["grading"]), ("1", "نص اختبار 1", "Invented text 1", "Sahih (Invented)"))
        self.assertEqual((r["sunnahRef"], r["inBookRef"], r["gradeArabic"]), ("Invented 1", "Book 1, Hadith 1", ""))
        self.assertEqual(ss.normalise([{"id": 1}])[0]["arabic"], "")                         # a missing field is empty, never invented

    def test_verify_counts_numbering_and_the_panel_figure(self):
        ss.fetch_book(client(FakeServer(total=42)), "nawawi40", self.out)
        records = ss.normalise(ss.load_raw(self.out, "nawawi40"))
        report = ss.verify_records("nawawi40", records, 42)
        self.assertTrue(report["matchesPanel"] and report["matchesApiTotal"])
        self.assertEqual((report["duplicateCount"], report["emptyArabic"], report["nonNumericNumbers"]), (0, 0, 1))      # "7a"
        self.assertEqual(report["kitabs"], 7)
        broken = records[:9] + records[10:] + [dict(records[0])]
        short = ss.verify_records("nawawi40", broken, None)
        self.assertEqual(short["duplicateNumbers"], ["1"])
        self.assertEqual(short["numberGapsFirst"], [7, 10])      # 7 is "7a"
        self.assertNotIn("Invented", json.dumps(report))                                      # counts only, no wording

    def test_structure_is_collection_book_chapter_hadith_without_invented_chapters(self):
        # kitab 1: hadiths 1-2 under one heading, 3 with none, 4-5 under another; kitab 2 (6..): no headings at all.
        def heading(i):
            return {1: "باب الماء", 2: "باب الماء", 4: "باب الطهارة", 5: "باب الطهارة"}.get(i, "")
        ss.fetch_book(client(FakeServer(total=8, heading=heading)), "bulugh", self.out)
        records = ss.normalise(ss.load_raw(self.out, "bulugh"), "bulugh")
        chapters, per_entry = ss.build_structure("bulugh-x", records)
        kitabs = [c for c in chapters if c["parentId"] is None]
        babs = [c for c in chapters if c["parentId"]]
        self.assertEqual(len(kitabs), 2)
        self.assertEqual(sorted(b["title"]["ar"] for b in babs), sorted(["باب الماء", "باب الطهارة"]))
        by_id = {c["id"]: c for c in chapters}
        self.assertEqual([by_id[c]["title"]["ar"] for c in per_entry[:5]], ["باب الماء", "باب الماء", "كتاب 1", "باب الطهارة", "باب الطهارة"])
        self.assertEqual(per_entry[2], kitabs[0]["id"])                                       # the unheaded hadith is NOT put in the first bab
        self.assertTrue(all(by_id[c]["parentId"] is None for c in per_entry[5:]))             # no heading anywhere: directly under the kitab
        self.assertEqual({c["id"] for c in chapters}.__len__(), len(chapters))

    def test_a_record_without_any_kitab_information_is_not_given_an_invented_chapter(self):
        records = ss.normalise([{"id": 1, "hadithNumber": "1", "arabic": {"hadith": "x"}, "english": {"hadith": "y"}}])
        with self.assertRaises(cfg.ConfigError):
            ss.build_structure("x", records)

    def test_edition_needs_the_terms_and_never_duplicates_or_imports_hisn(self):
        ss.fetch_book(client(FakeServer(total=8, heading=lambda i: "باب" if i < 3 else "", grade="Sahih (Invented)")), "bulugh", self.out)
        records = ss.normalise(ss.load_raw(self.out, "bulugh"), "bulugh")
        info = {"name": "Invented Book", "arabicName": "كتاب اختبار"}
        with self.assertRaises(cfg.ConfigError):
            ss.to_edition("bulugh", records, cfg.Settings(env()), info)
        s = cfg.Settings(env(SUNNAHSOURCE_TERMS_REF="invented-confirmation-1"))
        for blocked in ("hisn", "nawawi40", "riyadussalihin"):
            with self.assertRaises(cfg.ConfigError, msg=blocked):
                ss.to_edition(blocked, records, s, info)
        edition = ss.to_edition("bulugh", records, s, info)
        import match_book as mb
        self.assertEqual(mb.validate_edition(edition), [])                                    # the real validator of the existing pipeline
        self.assertEqual(edition["book"]["id"], "bulugh-al-maram")
        self.assertEqual(edition["provenance"]["text"]["redistribution"], "allowed")
        self.assertEqual(edition["provenance"]["text"]["author"], "not stated by the source")
        self.assertEqual(edition["book"]["author"]["en"], "Ibn Hajar al-Asqalani")           # editorial, from AUTHORS, never from the title
        self.assertEqual(edition["entries"][0]["gradings"][0]["grade"]["en"], "Sahih (Invented)")
        self.assertEqual(edition["entries"][0]["references"][1]["edition"], "sunnahRef: Invented 1")
        self.assertEqual(len(edition["entries"]), 8)
        self.assertNotIn("hapi_", json.dumps(edition))
        pending = ss.to_edition("bulugh", records, cfg.Settings(env()), info, validate_only=True)
        self.assertEqual(pending["provenance"]["text"]["redistribution"], "pending")
        errors = mb.validate_edition(pending)
        self.assertEqual(len(errors), len(pending["provenance"]))         # only the licence parts object
        self.assertTrue(all("redistribution" in e for e in errors))

    def test_an_author_is_never_the_collection_name(self):
        for book, (ar, en) in cfg.AUTHORS.items():
            self.assertNotIn(cfg.BOOKS[book]["name"].lower(), en.lower())
            self.assertNotIn(cfg.BOOKS[book]["ar"], ar)

    def test_the_edition_builds_records_with_the_existing_matcher(self):
        import match_book as mb
        ss.fetch_book(client(FakeServer(total=6, heading=lambda i: "باب" if i <= 3 else "")), "bulugh", self.out)
        records = ss.normalise(ss.load_raw(self.out, "bulugh"), "bulugh")
        edition = ss.to_edition("bulugh", records, cfg.Settings(env(SUNNAHSOURCE_TERMS_REF="invented-confirmation-1")), {})
        built, _ = mb.build_records(edition, None, None)
        self.assertEqual(len(built), 6)
        self.assertTrue(all(r["stableId"].startswith("mh:bulugh-al-maram-") for r in built))
        self.assertEqual(built[0]["text"]["en"], "Invented text 1")

    def test_compare_statuses_bands_and_no_wording(self):
        ours = {"1": "نص  واحد", "2": "نص اثنان", "3": "نَصٌّ ثلاثة", "4": "مختلف تماما", "5": "خمسة", "6": "اثنان"}
        theirs = {"1": "نص واحد", "2": "نص اثنان", "3": "نص ثلاثة", "4": "شيء اخر كليا", "9": "تسعة", "6": "قال اثنان ثم سكت"}
        result = ss.compare_numbered(ours, theirs)
        self.assertEqual(result["counts"]["missing_in_source"], 1)
        self.assertEqual(result["only_in_source"], ["9"])
        self.assertIn("6", result["ours_inside_theirs"])
        self.assertIn("4", result["different"])
        self.assertIn("4", result["bands"]["major_difference_check_numbering_or_text"])
        self.assertNotIn("نص", json.dumps(result["counts"]) + json.dumps(result["bands"]))
        report = ss.coverage_report("nawawi40", [], {"received": 0}, result)
        self.assertNotIn("نص", json.dumps(report, ensure_ascii=False))

    def test_a_shifted_numbering_is_found_by_the_text_not_the_number(self):
        words = ["الصلاة", "الزكاة", "الصيام", "الحج", "البر", "الصدق", "الصبر", "الشكر", "التوبة", "الذكر", "العلم", "الرحمة", "العدل", "الحياء", "الأمانة", "الجهاد"]
        theirs = {str(i): f"حديث عن {words[(i - 1) % 16]} رقم فريد {i * 7919} وكلمات تطول بما يكفي للمقارنة {words[i % 16]}" for i in range(1, 33)}
        ours = {str(i): theirs[str(i)] for i in range(1, 11)}
        ours.update({str(i + 1): theirs[str(i)] for i in range(11, 31)})             # from 12 on, our number is one more than theirs
        result = ss.offset_runs(ours, theirs)
        shifted = [r for r in result["nonZeroRuns"]]
        self.assertEqual(len(shifted), 1)
        self.assertEqual((shifted[0]["from"], shifted[0]["to"], shifted[0]["offset"]), (12, 31, -1))
        self.assertNotIn("حديث", json.dumps(result, ensure_ascii=False))

    def test_the_worksheets_are_checked_by_number_and_english(self):
        review = self.out / "review"
        review.mkdir()
        (review / "missingNumbers.json").write_text(json.dumps([{"number": 3}, {"number": 99}]))
        (review / "englishMissing.json").write_text(json.dumps([{"number": 1}, {"number": 2}]))
        records = ss.normalise([invented_hadith(i) for i in range(1, 6)], "bulugh")
        records[1]["english"] = ""
        result = ss.check_worksheets(records, review)
        self.assertEqual(result["absentNumbers"], {"3": {"inSunnahSource": True, "hasEnglish": True}, "99": {"inSunnahSource": False, "hasEnglish": False}})
        self.assertEqual(result["missingEnglish"], {"hadiths": 2, "sunnahSourceHasEnglish": 1, "sunnahSourceLacksIt": 1})

    def test_structure_validation_runs_the_existing_validator_and_counts(self):
        ss.fetch_book(client(FakeServer(total=8, heading=lambda i: "باب" if i < 3 else "")), "bulugh", self.out)
        records = ss.normalise(ss.load_raw(self.out, "bulugh"), "bulugh")
        result = ss.validate_structure("bulugh", records, cfg.Settings(env()), {})
        self.assertTrue(result["valid"])
        self.assertEqual((result["entries"], result["hadithsInBabs"] + result["hadithsDirectlyUnderKitab"]), (8, 8))

    def test_real_data_quirks_numbers_shared_by_records_and_texts_missing(self):
        raw = [invented_hadith(i) for i in range(1, 7)]
        raw[1]["hadithNumber"] = raw[0]["hadithNumber"]                                   # two records share one sunnah.com number
        raw[3]["hadithNumber"] = ""                                                       # a record without a number
        raw[4]["arabic"]["hadith"] = ""                                                   # a record without its Arabic text
        records = ss.normalise(raw, "bulugh")
        kept, skipped = ss.importable(records)
        self.assertEqual((len(kept), skipped), (5, [5]))
        numbers = ss.entry_numbers(kept)
        self.assertEqual(len(set(numbers)), 5)
        self.assertEqual(numbers[0], "1 · Book 1, Hadith 1")                              # the shared number carries each record's own in-book reference
        self.assertEqual(numbers[1], "1 · Book 1, Hadith 2")
        self.assertEqual(numbers[2], "3")                                                 # a unique number is kept as it is
        self.assertEqual(numbers[3], "Book 1, Hadith 4")                                  # no number: the source's own reference, nothing invented
        for r in kept:
            r["inBookRef"] = ""
            r["sunnahRef"] = ""
        self.assertEqual(ss.entry_numbers(kept)[0], "1 · id 1")                          # last resort: the record id
        info = {"name": "Invented", "arabicName": "اختبار"}
        edition = ss.to_edition("bulugh", records, cfg.Settings(env(SUNNAHSOURCE_TERMS_REF="x-1")), info)
        import match_book as mb
        self.assertEqual(mb.validate_edition(edition), [])
        self.assertEqual(len(edition["entries"]), 5)
        self.assertIn("SunnahSource record id 1", json.dumps(edition["entries"][0]["references"]))

    def test_only_the_pages_the_checkpoint_lists_are_read_and_nothing_is_built_from_half_a_book(self):
        ss.fetch_book(client(FakeServer(total=120)), "nawawi40", self.out, max_pages=2)
        with self.assertRaises(ss.Stop) as caught:
            ss.load_raw(self.out, "nawawi40", require_done=True)
        self.assertIn("not finished", str(caught.exception))
        self.assertEqual(len(ss.load_raw(self.out, "nawawi40")), 100)                         # reading what exists is allowed, building is not
        stray = self.out / "nawawi40" / "raw" / "page-00003.json"
        stray.write_text(json.dumps({"hadiths": [invented_hadith(101)]}))                      # a file the checkpoint does not list
        with self.assertRaises(ss.Stop) as caught:
            ss.load_raw(self.out, "nawawi40")
        self.assertIn("does not list", str(caught.exception))
        with self.assertRaises(ss.Stop):
            ss.fetch_book(client(FakeServer(total=120)), "nawawi40", self.out)                  # and a run does not resume over it
        stray.unlink()
        ss.fetch_book(client(FakeServer(total=120)), "nawawi40", self.out)
        self.assertEqual(len(ss.load_raw(self.out, "nawawi40", require_done=True)), 120)
        page = self.out / "nawawi40" / "raw" / "page-00002.json"
        page.write_bytes(page.read_bytes().replace(b"Invented text 60", b"Invented text XX"))
        with self.assertRaises(ss.Stop):
            ss.load_raw(self.out, "nawawi40", require_done=True)                                # a modified page

    def test_the_total_and_the_ids_are_checked_before_anything_is_built(self):
        ss.fetch_book(client(FakeServer(total=60)), "bulugh", self.out)
        cp = self.out / "bulugh" / "checkpoint.json"
        data = json.loads(cp.read_text())
        data["total"] = 61
        ss.save_checkpoint(self.out / "bulugh", data)                                           # re-sealed, but the figures disagree
        with self.assertRaises(ss.Stop):
            ss.load_raw(self.out, "bulugh", require_done=True)

    def test_identity_is_the_record_key_and_a_shown_number_stays(self):
        import match_book as mb
        raw = [invented_hadith(i) for i in range(1, 4)]
        first = ss.normalise(raw, "bulugh")
        self.assertEqual(first[0]["recordKey"], "sunnahsource:bulugh:1")
        s = cfg.Settings(env(SUNNAHSOURCE_TERMS_REF="x-1"))
        ed1 = ss.to_edition("bulugh", first, s, {"name": "N", "arabicName": "ن", "hadithCount": 3})
        self.assertEqual(ed1["book"]["expectedCount"], 3)
        self.assertEqual([e["recordKey"] for e in ed1["entries"]], ["sunnahsource:bulugh:1", "sunnahsource:bulugh:2", "sunnahsource:bulugh:3"])
        out = self.out / "run1"
        # build the import files, then rebuild after the source renumbered a record and added one that wants a number already shown
        (self.out / "ed1.json").write_text(json.dumps(ed1, ensure_ascii=False))
        self.assertEqual(mb.main(["build", "--edition", str(self.out / "ed1.json"), "--private-dir", str(out), "--report-dir", str(self.out / "rep1")]), 0)
        run = sorted((out / "bulugh-al-maram").iterdir())[-1]
        registry = mb.load_ids(run)
        raw2 = [invented_hadith(i) for i in range(1, 4)]
        raw2[1]["hadithNumber"] = "9"                                                           # the source renumbers record 2
        new = invented_hadith(4)
        new["hadithNumber"] = "2"                                                               # a new record takes the old number 2
        second = ss.normalise(raw2 + [new], "bulugh")
        ed2 = ss.to_edition("bulugh", second, s, {"name": "N", "arabicName": "ن", "hadithCount": 4}, registry=registry)
        numbers = {e["recordKey"].rsplit(":", 1)[1]: e["number"] for e in ed2["entries"]}
        self.assertEqual(numbers["2"], "2")                                                     # record 2 keeps the label it was shown with
        self.assertNotEqual(numbers["4"], "2")                                                  # the new record may not take it
        self.assertEqual(len(set(numbers.values())), 4)
        (self.out / "ed2.json").write_text(json.dumps(ed2, ensure_ascii=False))
        argv = ["build", "--edition", str(self.out / "ed2.json"), "--private-dir", str(out), "--report-dir", str(self.out / "rep2")]
        self.assertEqual(mb.main(argv), 2)                                                      # a rebuild without the registry is refused
        self.assertEqual(mb.main(argv + ["--ids", str(run)]), 0)
        report = json.loads((self.out / "rep2" / "match_bulugh-al-maram.json").read_text(encoding="utf-8"))
        self.assertEqual(report["stableIds"], {"kept": 3, "new": 1, "changed": 0})

    def test_the_edition_command_needs_ids_for_a_book_built_before(self):
        keys = env(SUNNAHSOURCE_TERMS_REF="x-1", SUNNAHSOURCE_PRIVATE_USE="owner")
        os.environ.update(keys)
        try:
            ss.fetch_book(client(FakeServer(total=6)), "bulugh", self.out)
            edition_file = self.out / "ed" / "bulugh.json"
            args = ["edition", "--book", "bulugh", "--out", str(self.out), "--edition-file", str(edition_file)]
            self.assertEqual(ss.main(args), 0)
            self.assertEqual(ss.main(args), 2)                                                  # built before: --ids is mandatory
            import match_book as mb
            private = self.out / "private"
            self.assertEqual(mb.main(["build", "--edition", str(edition_file), "--private-dir", str(private), "--report-dir", str(self.out / "rep")]), 0)
            run = sorted((private / "bulugh-al-maram").iterdir())[-1]
            self.assertEqual(ss.main(args + ["--ids", str(run)]), 0)
        finally:
            for k in keys:
                os.environ.pop(k, None)

    def test_the_four_books_that_exist_keep_their_ids(self):
        for book in ("nawawi40", "riyadussalihin", "hisn"):
            with self.assertRaises(cfg.ConfigError):
                ss.to_edition(book, ss.normalise([invented_hadith(1)], book), cfg.Settings(env(SUNNAHSOURCE_TERMS_REF="x")), {})

    def test_riyad_candidates_are_found_by_text_and_never_applied(self):
        words = ["الصلاة", "الزكاة", "الصيام", "الحج", "البر", "الصدق", "الصبر", "الشكر", "التوبة", "الذكر", "العلم", "الرحمة"]
        theirs_raw = []
        for i in range(1, 13):
            h = invented_hadith(i)
            h["arabic"]["hadith"] = f"حديث عن {words[i - 1]} رقم فريد {i * 7919} وكلمات تطول بما يكفي للمقارنة {words[(i + 3) % 12]}"
            h["english"]["hadith"] = f"English of {i}"
            h["hadithNumber"] = str(i)                                                                 # (the invented 7 is "7a" otherwise)
            theirs_raw.append(h)
        records = ss.normalise(theirs_raw, "riyadussalihin")
        ours = {str(i): theirs_raw[i - 1]["arabic"]["hadith"] for i in range(1, 13) if i != 6}        # we lack 6
        ours = {str(int(n) + (1 if int(n) > 8 else 0)): t for n, t in ours.items()}                    # and our numbers are +1 from 9 on
        review = self.out / "review"
        review.mkdir()
        (review / "missingNumbers.json").write_text(json.dumps([{"number": 6, "previousNumber": 5, "nextNumber": 7}]))
        (review / "englishMissing.json").write_text(json.dumps([{"number": 10, "page": 3, "reason": "x"}, {"number": 99, "page": 4, "reason": "y"}]))
        private, public = ss.riyad_candidates(ours, records, review)
        absent = private["absentNumbers"][0]
        self.assertEqual((absent["number"], absent["status"], absent["inSunnahSource"], absent["positionConsistent"]), (6, "needs_review", True, True))
        english = {t["ourNumber"]: t for t in private["englishTranslations"]}
        self.assertEqual((english[10]["status"], english[10]["theirNumber"], english[10]["numberDiffers"]), ("needs_review", "9", True))   # found by text, not by number
        self.assertEqual(english[99]["status"], "no_candidate")
        self.assertEqual(public["appliedToDrafts"], 0)
        self.assertNotIn("حديث", json.dumps(public, ensure_ascii=False))

    def test_prepare_import_refuses_without_a_recorded_approval(self):
        import subprocess
        import sys as _sys
        r = subprocess.run([_sys.executable, str(Path(__file__).parent / "prepare_import.py"), "--ss", str(self.out), "--he", str(self.out), "--import-dir", str(self.out / "i")],
                           capture_output=True, text=True, env={"PATH": os.environ.get("PATH", "")})
        self.assertEqual(r.returncode, 2)
        self.assertIn("SUNNAHSOURCE_TERMS_REF", r.stderr)
        self.assertFalse((self.out / "i").exists())

    def test_chapter_ids_carry_their_book_so_two_books_never_share_one(self):
        records = ss.normalise([invented_hadith(i) for i in range(1, 8)], "bulugh")
        a, _ = ss.build_structure("book-a", records)
        b, _ = ss.build_structure("book-b", records)
        self.assertFalse({c["id"] for c in a} & {c["id"] for c in b})
        self.assertTrue(all(c["id"].startswith("book-a-") for c in a))

    def test_cli_needs_an_instruction_for_a_full_download_and_the_terms_for_an_edition(self):
        keys = env()
        os.environ.update(keys)
        try:
            raw = self.out / "private"
            self.assertEqual(ss.main(["fetch", "--book", "nawawi40", "--out", str(raw)]), 2)
            self.assertFalse(raw.exists() and any(raw.iterdir()))
            from contextlib import redirect_stdout
            buf = io.StringIO()
            with redirect_stdout(buf):
                self.assertEqual(ss.main(["check-config"]), 0)
            self.assertNotIn(FAKE, buf.getvalue())
            self.assertIn("full download blocked", buf.getvalue())
        finally:
            for k in keys:
                os.environ.pop(k, None)


if __name__ == "__main__":
    unittest.main()
