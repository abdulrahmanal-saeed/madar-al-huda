"""python tool/lab_apk/test_build.py"""

import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location("lab_build", Path(__file__).with_name("build.py"))
lab = importlib.util.module_from_spec(spec)
spec.loader.exec_module(lab)

# Not a key anybody holds: a well-formed public modulus.
PUBLIC = {"kid": "lab-check-01", "kty": "RSA", "n": "v" + "A" * 341, "e": "AQAB", "alg": "RS256", "use": "sig", "channels": ["preview"]}


class LabBuild(unittest.TestCase):
    def test_production_values_stop_it(self):
        for name in ("MADAR_SIGNING_STORE_FILE", "MADAR_SUPABASE_ANON_KEY", "MADAR_QURAN_API_URL", "MADAR_FIREBASE_APP_ID", "MADAR_BUILD"):
            with self.assertRaises(SystemExit):
                lab.refuse_production({name: "x"})
        lab.refuse_production({"PATH": "x", "MADAR_SIGNING_STORE_FILE": ""})

    def test_defines_are_local_and_public(self):
        with tempfile.TemporaryDirectory() as work:
            values = lab.defines(json.dumps([PUBLIC]), Path(work))
            self.assertEqual(values["MADAR_CHANNEL"], "preview")
            self.assertTrue(values["MADAR_CONFIG_URL"].startswith("http://127.0.0.1:58941/"))
            self.assertNotIn("MADAR_BUILD", values)
            for bad in ({**PUBLIC, "d": "AQAB"}, {**PUBLIC, "channels": ["play"]}):
                with self.assertRaises(Exception):
                    lab.defines(json.dumps([bad]), Path(work))


if __name__ == "__main__":
    unittest.main()
