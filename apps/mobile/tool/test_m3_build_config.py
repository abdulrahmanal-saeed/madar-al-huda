"""Offline checks for the public M3 build-config binding."""

import base64
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parent
SCRIPT = ROOT / "write_m3_config.py"


def key(kid: str = "madar-2026a", channels=None):
    modulus = base64.urlsafe_b64encode(bytes([0x80] + [0x11] * 255)).rstrip(b"=").decode()
    item = {"kid": kid, "kty": "RSA", "alg": "RS256", "use": "sig", "n": modulus, "e": "AQAB"}
    if channels is not None:
        item["channels"] = channels
    return item


class BuildConfig(unittest.TestCase):
    def run_tool(self, temp: Path, keys, channel="play", managed="true", extra=None):
        out = temp / "config.json"
        env = {
            "PATH": os.environ.get("PATH", ""),
            "MADAR_CHANNEL": channel,
            "MADAR_MANAGED_RELEASE": managed,
            "MADAR_F1_ENABLED": managed,
            "MADAR_CONFIG_KEYS": keys if isinstance(keys, str) else json.dumps(keys),
        }
        if extra:
            env.update(extra)
        result = subprocess.run(
            [sys.executable, "-B", "-X", "utf8", str(SCRIPT), str(out)],
            env=env, capture_output=True, text=True,
        )
        return result, out

    def test_managed_build_requires_keys_and_binds_public_keys(self):
        with tempfile.TemporaryDirectory() as tmp:
            temp = Path(tmp)
            result, _ = self.run_tool(temp, "")
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("MADAR_CONFIG_KEYS is required", result.stderr)
            # Current + next rotation keys and a channel-scoped key.
            result, out = self.run_tool(
                temp,
                [key("madar-2026a"), key("madar-2026b", ["play", "dev"])],
            )
            self.assertEqual(result.returncode, 0, result.stderr)
            config = json.loads(out.read_text(encoding="utf-8"))
            self.assertEqual(len(json.loads(config["MADAR_CONFIG_KEYS"])), 2)

    def test_legacy_disabled_builds_keep_working_without_keys(self):
        with tempfile.TemporaryDirectory() as tmp:
            result, out = self.run_tool(Path(tmp), "", managed="false")
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertEqual(json.loads(out.read_text(encoding="utf-8")), {"MADAR_F1_ENABLED":"false"})

    def test_channel_matrix_and_expiration(self):
        with tempfile.TemporaryDirectory() as tmp:
            for channel in ("dev", "web", "preview", "play"):
                result, out = self.run_tool(Path(tmp), "", channel, extra={"MADAR_F1_ENABLED": "false"})
                self.assertEqual(result.returncode, 0)
                self.assertNotIn("MADAR_CONFIG_KEYS", json.loads(out.read_text()))
                for invalid in ("", "bad", [dict(key(), notAfter=1)]):
                    result, _ = self.run_tool(Path(tmp), invalid, channel)
                    self.assertNotEqual(result.returncode, 0)
                result, out = self.run_tool(Path(tmp), [key("current", [channel]),key("next"),dict(key("old"),notAfter=1)],channel)
                self.assertEqual(result.returncode, 0)
                data=json.loads(out.read_text())
                self.assertEqual(data["MADAR_F1_ENABLED"],"true")
                self.assertEqual([k["kid"] for k in json.loads(data["MADAR_CONFIG_KEYS"])],["current","next"])

    def test_private_test_wrong_channel_and_existing_quran_fields_are_handled(self):
        with tempfile.TemporaryDirectory() as tmp:
            temp = Path(tmp)
            private = key()
            private["d"] = "AQAB"
            result, _ = self.run_tool(temp, [private])
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("public keys only", result.stderr)
            result, _ = self.run_tool(temp, [key("test-key-2026a")])
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("test/synthetic", result.stderr)
            result, _ = self.run_tool(temp, [key("madar-next", ["dev"])], channel="play")
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("no pinned public key", result.stderr)
            existing = temp / "config.json"
            existing.write_text(json.dumps({"MADAR_QURAN_API_URL": "https://example.invalid"}), encoding="utf-8")
            result, out = self.run_tool(temp, [key()], extra={"MADAR_QURAN_API_URL": "x"})
            self.assertEqual(result.returncode, 0, result.stderr)
            merged = json.loads(out.read_text(encoding="utf-8"))
            self.assertEqual(merged["MADAR_QURAN_API_URL"], "https://example.invalid")
            self.assertIn("MADAR_CONFIG_KEYS", merged)


if __name__ == "__main__":
    unittest.main()
