"""Tests for the SunnahSource adapter against an INVENTED in-memory server. No network, no real key, no real text.
Key-shaped strings are built at run time so no key-shaped text sits in this file."""
import io
import json
import os
import stat
import tempfile
import unittest
import urllib.error
from pathlib import Path

import sunnahsource as ss
import sunnahsource_config as cfg

FAKE = "hapi_" + "ab12" * 8          # key-shaped, invented
FAKE2 = "hapi_" + "cd34" * 8
BASE = "https://sunnahsource.org/api"


def env(**extra):
    base = {"SUNNAHSOURCE_BASE_URL": BASE, "SUNNAHSOURCE_HADITH_PATH": "/v1/{book}/hadiths",
            "SUNNAHSOURCE_KEY_NAWAWI40": FAKE, "SUNNAHSOURCE_KEY_BULUGH": FAKE2, "SUNNAHSOURCE_DELAY_SECONDS": "1"}
    base.update(extra)
    return base


MAPPING = {"itemsPath": "data", "totalPath": "meta.total", "nextPath": "links.next",
           "fields": {"number": "n", "arabic": "ar", "translations": "tr", "chapterId": "ch.id", "chapterTitleAr": "ch.ar",
                      "chapterTitleEn": "ch.en", "grade": "grade", "narrator": "who"}}


class Response(io.BytesIO):
    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


class FakeServer:
    """Pages of invented items; records every request so a test can inspect URLs and headers."""

    def __init__(self, total=5, fail=None):
        self.total, self.fail, self.requests = total, list(fail or []), []

    def open(self, request, timeout=30):
        self.requests.append(request)
        if self.fail:
            outcome = self.fail.pop(0)
            if isinstance(outcome, int):
                raise urllib.error.HTTPError(request.full_url, outcome, "x", {}, io.BytesIO(b""))
            raise outcome
        from urllib.parse import parse_qs, urlparse
        q = parse_qs(urlparse(request.full_url).query)
        page, limit = int(q["page"][0]), int(q["limit"][0])
        start = (page - 1) * limit
        rows = [{"n": i, "ar": f"نص اختبار {i}", "tr": {"en": f"Invented text {i}"}, "ch": {"id": str(1 + i // 3), "ar": f"باب {1 + i // 3}", "en": f"Chapter {1 + i // 3}"},
                 "grade": "Sahih" if i % 2 else "", "who": "Invented narrator"} for i in range(start + 1, min(start + limit, self.total) + 1)]
        more = start + limit < self.total
        return Response(json.dumps({"data": rows, "meta": {"total": self.total}, "links": {"next": "x" if more else None}}).encode())


def client(server, **kw):
    sleeps = []
    c = ss.Client(cfg.Settings(env(**kw.pop("extra", {}))), opener=server, sleep=sleeps.append, clock=lambda: 0.0, **kw)
    c.sleeps = sleeps
    return c


class ConfigTests(unittest.TestCase):
    def test_redact_removes_known_and_key_shaped_text(self):
        text = f"failed {FAKE} and {FAKE2} and token=short"
        self.assertNotIn("hapi_", cfg.redact(text, [FAKE]))
        self.assertEqual(cfg.redact("a b", [""]), "a b")

    def test_base_url_must_be_https_and_allowed(self):
        for bad in ("", "http://sunnahsource.org/x", "https://evil.example/x", "https://sunnahsource.org.evil.example/x"):
            with self.assertRaises(cfg.ConfigError, msg=bad):
                cfg.Settings(env(SUNNAHSOURCE_BASE_URL=bad)).base_url
        self.assertEqual(cfg.Settings(env()).base_url, BASE)
        self.assertEqual(cfg.Settings(env(SUNNAHSOURCE_BASE_URL="https://api.sunnahsource.org/")).base_url, "https://api.sunnahsource.org")

    def test_missing_and_unknown_keys(self):
        s = cfg.Settings(env())
        with self.assertRaises(cfg.ConfigError):
            s.key("bukhari")
        with self.assertRaises(cfg.ConfigError):
            s.key("nope")
        self.assertTrue(s.keys_present()["nawawi40"])
        self.assertFalse(s.keys_present()["bukhari"])

    def test_every_book_has_a_key_variable_in_the_example(self):
        text = (Path(__file__).resolve().parents[4] / ".env.example").read_text(encoding="utf-8")
        for book in cfg.BOOKS:
            self.assertIn(cfg.key_name(book) + "=", text)
        self.assertNotRegex(text, cfg.KEY_SHAPE)
        self.assertEqual(sorted(cfg.PRIORITY), sorted(cfg.BOOKS))

    def test_env_file_must_be_private_and_outside_a_tracked_path(self):
        with tempfile.TemporaryDirectory() as d:
            f = Path(d) / "k.env"
            f.write_text(f"SUNNAHSOURCE_KEY_NAWAWI40='{FAKE}'  # note\n# c\nSUNNAHSOURCE_BASE_URL={BASE}\n")
            os.chmod(f, 0o644)
            with self.assertRaises(cfg.ConfigError):
                cfg.Settings({"SUNNAHSOURCE_ENV_FILE": str(f)})
            os.chmod(f, 0o600)
            s = cfg.Settings({"SUNNAHSOURCE_ENV_FILE": str(f)})
            self.assertEqual(s.key("nawawi40"), FAKE)
            self.assertEqual(s.base_url, BASE)

    def test_env_file_inside_the_repository_is_refused(self):
        repo = Path(__file__).resolve().parents[4]
        with tempfile.TemporaryDirectory(dir=repo) as d:   # a tracked-looking folder
            f = Path(d) / "keys.txt"
            f.write_text("SUNNAHSOURCE_BASE_URL=" + BASE)
            os.chmod(f, 0o600)
            with self.assertRaises(cfg.ConfigError):
                cfg.Settings({"SUNNAHSOURCE_ENV_FILE": str(f)})
            with self.assertRaises(cfg.ConfigError):
                cfg.ensure_private_output(Path(d) / "raw")

    def test_delay_never_below_one_second(self):
        self.assertEqual(cfg.Settings(env(SUNNAHSOURCE_DELAY_SECONDS="0.01")).delay, 1.0)


class ClientTests(unittest.TestCase):
    def test_auth_styles_and_key_scope(self):
        server = FakeServer()
        client(server).get_page("nawawi40", {"page": 1, "limit": 2})
        self.assertEqual(server.requests[0].get_header("Authorization"), "Bearer " + FAKE)
        server = FakeServer()
        client(server, extra={"SUNNAHSOURCE_AUTH_STYLE": "header:X-Api-Key"}).get_page("bulugh", {"page": 1, "limit": 2})
        self.assertEqual(server.requests[0].get_header("X-api-key"), FAKE2)      # the key of THAT book only
        self.assertNotIn(FAKE2, server.requests[0].full_url)
        server = FakeServer()
        client(server, extra={"SUNNAHSOURCE_AUTH_STYLE": "query:k"}).get_page("nawawi40", {"page": 1, "limit": 2})
        self.assertIn("k=" + FAKE, server.requests[0].full_url)
        with self.assertRaises(cfg.ConfigError):
            client(FakeServer(), extra={"SUNNAHSOURCE_AUTH_STYLE": "magic"}).get_page("nawawi40", {})

    def test_requests_are_spaced(self):
        c = ss.Client(cfg.Settings(env(SUNNAHSOURCE_DELAY_SECONDS="2")), opener=FakeServer(), sleep=(sl := []).append, clock=lambda: 0.5)
        c.get_page("nawawi40", {"page": 1, "limit": 1})
        c.get_page("nawawi40", {"page": 2, "limit": 1})
        self.assertEqual(sl, [2.0])      # one wait: the second request, spaced by the configured delay

    def test_access_restrictions_stop_and_are_not_retried(self):
        for code in (401, 403, 429, 451):
            server = FakeServer(fail=[code])
            with self.assertRaises(ss.Stop, msg=code):
                client(server).get_page("nawawi40", {"page": 1, "limit": 1})
            self.assertEqual(len(server.requests), 1)

    def test_429_with_short_retry_after_waits_once(self):
        class Opener(FakeServer):
            def open(self, request, timeout=30):
                if not self.requests:
                    self.requests.append(request)
                    raise urllib.error.HTTPError(request.full_url, 429, "x", {"Retry-After": "5"}, io.BytesIO(b""))
                return super().open(request, timeout)
        server = Opener()
        c = client(server)
        c.get_page("nawawi40", {"page": 1, "limit": 1})
        self.assertIn(5, c.sleeps)

    def test_server_errors_and_network_errors_retry_with_backoff_then_stop(self):
        server = FakeServer(fail=[500, urllib.error.URLError("down")])
        c = client(server)
        c.get_page("nawawi40", {"page": 1, "limit": 1})
        self.assertEqual(len(server.requests), 3)
        self.assertEqual([s for s in c.sleeps if s >= 2], [2, 4])
        server = FakeServer(fail=[500] * 9)
        with self.assertRaises(ss.Stop):
            client(server).get_page("nawawi40", {"page": 1, "limit": 1})

    def test_a_key_never_appears_in_an_error(self):
        server = FakeServer(fail=[urllib.error.URLError(f"cannot reach {BASE}?k={FAKE}")] * 9)
        with self.assertRaises(ss.Stop) as caught:
            client(server, extra={"SUNNAHSOURCE_AUTH_STYLE": "query:k"}).get_page("nawawi40", {"page": 1, "limit": 1})
        self.assertNotIn(FAKE, str(caught.exception))
        self.assertNotIn("hapi_", str(caught.exception))

    def test_path_must_name_the_book(self):
        with self.assertRaises(cfg.ConfigError):
            client(FakeServer(), extra={"SUNNAHSOURCE_HADITH_PATH": "/v1/all"}).get_page("nawawi40", {})


class PipelineTests(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.out = Path(self.dir.name)

    def tearDown(self):
        self.dir.cleanup()

    def test_pagination_checkpoint_and_resume(self):
        server = FakeServer(total=7, fail=None)
        state = ss.fetch_book(client(server, extra={"SUNNAHSOURCE_PAGE_SIZE": "3"}), "nawawi40", self.out, MAPPING)
        self.assertTrue(state["done"])
        self.assertEqual(state["items"], 7)
        self.assertEqual(len(list((self.out / "raw" / "nawawi40").glob("page-*.json"))), 3)
        before = len(server.requests)
        again = ss.fetch_book(client(server), "nawawi40", self.out, MAPPING)      # finished: no new request
        self.assertTrue(again["done"])
        self.assertEqual(len(server.requests), before)
        for path in self.out.rglob("*"):
            if path.is_file():
                self.assertNotIn(FAKE.encode(), path.read_bytes())

    def test_interrupted_run_resumes_from_the_checkpoint(self):
        server = FakeServer(total=7)
        c = client(server, extra={"SUNNAHSOURCE_PAGE_SIZE": "3"})
        server.fail = [200 + 0] if False else []
        ss.fetch_book(c, "nawawi40", self.out, MAPPING, limit=3)                       # one page, then stops
        self.assertFalse(json.loads((self.out / "checkpoint.json").read_text())["nawawi40"]["done"])
        server.fail = [403]
        with self.assertRaises(ss.Stop):
            ss.fetch_book(client(server, extra={"SUNNAHSOURCE_PAGE_SIZE": "3"}), "nawawi40", self.out, MAPPING)
        self.assertEqual(json.loads((self.out / "checkpoint.json").read_text())["nawawi40"]["nextPage"], 2)
        ss.fetch_book(client(server, extra={"SUNNAHSOURCE_PAGE_SIZE": "3"}), "nawawi40", self.out, MAPPING)
        records = ss.normalise(ss.load_raw(self.out, "nawawi40", MAPPING), MAPPING)
        self.assertEqual([r["number"] for r in records], [str(i) for i in range(1, 8)])

    def test_wrong_mapping_is_reported_not_guessed(self):
        bad = {**MAPPING, "itemsPath": "results"}
        with self.assertRaises(ss.Stop) as caught:
            ss.fetch_book(client(FakeServer()), "nawawi40", self.out, bad)
        self.assertIn("mapping does not match", str(caught.exception))

    def test_verify_counts_numbering_and_the_panel_figure(self):
        ss.fetch_book(client(FakeServer(total=42), extra={"SUNNAHSOURCE_PAGE_SIZE": "10"}), "nawawi40", self.out, MAPPING)
        records = ss.normalise(ss.load_raw(self.out, "nawawi40", MAPPING), MAPPING)
        report = ss.verify_records("nawawi40", records, 42)
        self.assertTrue(report["matchesPanel"])
        self.assertEqual((report["duplicateCount"], report["numberGapsCount"], report["emptyArabic"]), (0, 0, 0))
        self.assertEqual(report["withTranslation"], {"en": 42})
        self.assertEqual(report["withGrade"], 21)
        broken = records[:9] + records[10:] + [dict(records[0])]       # number 10 missing, number 1 twice
        short = ss.verify_records("nawawi40", broken, None)
        self.assertTrue(short["matchesPanel"])                          # the right count can hide both faults
        self.assertEqual(short["duplicateNumbers"], ["1"])
        self.assertEqual(short["numberGapsFirst"], [10])
        self.assertNotIn("Invented", json.dumps(report))                         # counts only, no wording

    def test_sample_fetch_is_capped_and_a_full_download_needs_the_terms_reference(self):
        map_file = self.out / "m.json"
        map_file.write_text(json.dumps(MAPPING))
        keys = env(SUNNAHSOURCE_MAPPING=str(map_file))
        os.environ.update(keys)
        try:
            raw = self.out / "raw-private"
            # not git-ignored inside the repo would be refused; the temp folder is outside the repository.
            self.assertEqual(ss.main(["fetch", "--book", "nawawi40", "--out", str(raw), "--all"]), 2)
            self.assertFalse(raw.exists())
        finally:
            for k in keys:
                os.environ.pop(k, None)

    def test_edition_refused_without_terms_and_for_compare_only_books(self):
        records = ss.normalise(FakeServer(total=4).open(type("R", (), {"full_url": BASE + "?page=1&limit=4"})).read() and
                               json.loads(FakeServer(total=4).open(type("R", (), {"full_url": BASE + "?page=1&limit=4"})).read())["data"], MAPPING)
        with self.assertRaises(cfg.ConfigError):
            ss.to_edition("nawawi40", records, cfg.Settings(env()), MAPPING)
        s = cfg.Settings(env(SUNNAHSOURCE_TERMS_REF="invented-confirmation-1"))
        with self.assertRaises(cfg.ConfigError):
            ss.to_edition("hisn", records, s, MAPPING)
        edition = ss.to_edition("nawawi40", records, s, MAPPING)
        self.assertEqual(edition["provenance"]["text"]["redistribution"], "allowed")
        self.assertIn("invented-confirmation-1", edition["provenance"]["text"]["licence"])
        self.assertEqual(len(edition["entries"]), 4)
        self.assertEqual({e["chapterId"] for e in edition["entries"]} <= {c["id"] for c in edition["chapters"]}, True)
        self.assertNotIn("hapi_", json.dumps(edition))

    def test_compare_numbered_statuses(self):
        ours = {"1": "نص  واحد", "2": "نص اثنان", "3": "نَصٌّ ثلاثة", "4": "مختلف تماما", "5": "خمسة"}
        theirs = {"1": "نص واحد", "2": "نص اثنان", "3": "نص ثلاثة", "4": "شيء اخر كليا", "9": "تسعة"}
        result = ss.compare_numbered(ours, theirs)
        self.assertEqual(result["counts"]["missing_in_source"], 1)
        self.assertEqual(result["only_in_source"], ["9"])
        self.assertEqual(sum(result["counts"][k] for k in ("exact", "formatting_only", "similar", "different")), 4)
        self.assertIn("4", result["different"])
        self.assertNotIn("نص", json.dumps(result["counts"]))

    def test_edition_command_needs_terms_and_a_finished_download(self):
        map_file = self.out / "m.json"
        map_file.write_text(json.dumps(MAPPING))
        keys = env(SUNNAHSOURCE_MAPPING=str(map_file), SUNNAHSOURCE_PAGE_SIZE="10")
        os.environ.update(keys)
        try:
            raw, edition = self.out / "raw-private", self.out / "private" / "ed.json"
            ss.fetch_book(client(FakeServer(total=4), extra={"SUNNAHSOURCE_PAGE_SIZE": "10"}), "nawawi40", raw, MAPPING)
            args = ["edition", "--book", "nawawi40", "--out", str(raw), "--edition-file", str(edition)]
            self.assertEqual(ss.main(args), 2)                       # no terms reference
            self.assertFalse(edition.exists())
            os.environ["SUNNAHSOURCE_TERMS_REF"] = "invented-confirmation-2"
            self.assertEqual(ss.main(args), 0)
            self.assertEqual(len(json.loads(edition.read_text())["entries"]), 4)
            self.assertNotIn("hapi_", edition.read_text())
        finally:
            for k in list(keys) + ["SUNNAHSOURCE_TERMS_REF"]:
                os.environ.pop(k, None)

    def test_check_config_reports_names_only(self):
        keys = env()
        os.environ.update(keys)
        try:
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
