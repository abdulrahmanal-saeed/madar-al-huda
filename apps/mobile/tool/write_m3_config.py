"""Bind pinned public M3 config keys to a build channel/environment.

Reads optional MADAR_CONFIG_KEYS (JSON array of public RSA JWKs), validates it
and merges MADAR_CONFIG_KEYS into the --dart-define-from-file JSON. Config
signing private keys never belong in a build environment or in this file.
"""

from __future__ import annotations

from argparse import ArgumentParser
import base64
import json
import os
from pathlib import Path
import re
import sys
import time

CHANNELS = {"play", "dev", "preview", "web"}
KEY_FIELDS = {"kid", "kty", "n", "e", "alg", "use", "channels", "notAfter"}
PRIVATE_FIELDS = {"d", "p", "q", "dp", "dq", "qi", "oth", "privateKeyPem"}
# Synthetic fixture key from the local test suite. It must never ship.
TEST_MODULUS = (
    "3gViVuxdQtYh8nEIbJUKLthXotJl5ASS3AaCO8s64ZgKJQQXeuthfNZt4u2tMB2qXY56UZyKquzpFm3KtWz7bbw9I_LgZOGFT38zrs0DEwx2KsJJ5SRXtgY8JP6EgtyxZjXUuBXlJ91K4aRXe_WZWOkaEsaFXlV-y5j5Blh_k-opH1HB5YZxMkbh_hRl6oGCKGv6CXRL199Nh_gkXMW856FYtprj1VbIGEuO16XswrRx96XJ6J3Cjo4YmewRagDuxn6USVyBkGazaQJ5tbMm4HEt111pHKrSjKzAxzBOunxLwECm44tOYo4vARpaRAyXBWjnlumjhzzAWN7QNlnuJw"
)


def _b64url(value: str, label: str) -> bytes:
    if not isinstance(value, str) or not re.fullmatch(r"[A-Za-z0-9_-]+", value):
        raise ValueError(f"{label} is not unpadded base64url")
    try:
        return base64.urlsafe_b64decode(value + "=" * (-len(value) % 4))
    except Exception as exc:
        raise ValueError(f"{label} is not valid base64url") from exc


def validate_key(key: object) -> dict:
    if not isinstance(key, dict):
        raise ValueError("each MADAR_CONFIG_KEYS entry must be a public JWK object")
    if PRIVATE_FIELDS & key.keys():
        raise ValueError("MADAR_CONFIG_KEYS must contain public keys only")
    extra = set(key) - KEY_FIELDS
    if extra:
        raise ValueError(f"unexpected public JWK fields: {sorted(extra)}")
    kid = key.get("kid")
    if not isinstance(kid, str) or not re.fullmatch(r"[A-Za-z0-9._-]{3,64}", kid):
        raise ValueError("public JWK needs a valid kid")
    if re.match(r"(?i)^(test|synthetic)[-_.]", kid) or key.get("n") == TEST_MODULUS:
        raise ValueError("test/synthetic config keys must never ship in a build")
    if key.get("kty") != "RSA" or key.get("alg", "RS256") != "RS256":
        raise ValueError("only RSA RS256 public JWKs are supported")
    if key.get("use", "sig") != "sig":
        raise ValueError("public JWK use must be sig")
    modulus = _b64url(key.get("n"), "JWK n")
    exponent = _b64url(key.get("e"), "JWK e")
    if not 256 <= len(modulus) <= 512 or modulus[0] == 0:
        raise ValueError("RSA modulus must be 2048-4096 bits")
    if not 1 <= len(exponent) <= 8 or exponent[0] == 0 or exponent[-1] % 2 == 0:
        raise ValueError("invalid RSA public exponent")
    channels = key.get("channels")
    if channels is not None:
        if (
            not isinstance(channels, list)
            or not channels
            or any(not isinstance(c, str) or c not in CHANNELS for c in channels)
        ):
            raise ValueError("public JWK channels must be known release channels")
    not_after = key.get("notAfter")
    if not_after is not None and (not isinstance(not_after, int) or not_after <= 0):
        raise ValueError("public JWK notAfter must be a positive unix timestamp")
    return key


def validate_keys(raw: str, channel: str, required: bool) -> list[dict]:
    if not raw.strip():
        if required:
            raise ValueError(
                "MADAR_CONFIG_KEYS is required for M3/F1-enabled builds; "
                "add public JWKs from the M3 owner screen as a repository variable"
            )
        return []
    try:
        decoded = json.loads(raw)
    except json.JSONDecodeError as exc:
        raise ValueError("MADAR_CONFIG_KEYS must be a JSON array of public JWKs") from exc
    if not isinstance(decoded, list) or not decoded or len(decoded) > 16:
        raise ValueError("MADAR_CONFIG_KEYS must be a non-empty array of at most 16 keys")
    keys = [validate_key(item) for item in decoded]
    ids = [key["kid"] for key in keys]
    if len(ids) != len(set(ids)):
        raise ValueError("MADAR_CONFIG_KEYS contains repeated key ids")
    if channel not in CHANNELS:
        raise ValueError(f"unknown MADAR_CHANNEL for key binding: {channel!r}")
    usable = [
        key
        for key in keys
        if key.get("channels") is None or channel in key["channels"]
    ]
    if not usable:
        raise ValueError(f"no pinned public key accepts build channel {channel!r}")
    live = [key for key in usable if key.get("notAfter", float("inf")) > time.time()]
    if not live:
        raise ValueError("no unexpired public keys for this channel")
    return live


def main() -> int:
    parser = ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()

    channel = os.environ.get("MADAR_CHANNEL", "dev").strip()
    flag = os.environ.get("MADAR_F1_ENABLED", "false").strip().lower() or "false"
    if flag not in ("true", "false"):
        raise ValueError("MADAR_F1_ENABLED must be true or false")
    required = flag == "true"
    keys = validate_keys(os.environ.get("MADAR_CONFIG_KEYS", ""), channel, True) if required else []

    if any(name.lower().endswith("signing_key") for name in os.environ):
        raise SystemExit("private config signing keys must not be present in build environments")
    if any("PRIVATE KEY" in value for value in os.environ.values() if value):
        raise SystemExit("private key material must never enter a build environment")

    config: dict[str, object] = {}
    if args.output.exists() and args.output.stat().st_size:
        existing = json.loads(args.output.read_text(encoding="utf-8"))
        if not isinstance(existing, dict):
            raise SystemExit("existing build config is not a JSON object")
        config.update(existing)
    config.pop("MADAR_CONFIG_KEYS", None)
    config["MADAR_F1_ENABLED"] = flag
    if keys:
        config["MADAR_CONFIG_KEYS"] = json.dumps(keys, separators=(",", ":"), ensure_ascii=True)
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(config, ensure_ascii=True), encoding="utf-8")
    print(
        f"M3 build config: channel={channel} f1={flag} keys={len(keys)} "
        f"public_only=true required={required}"
    )
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except ValueError as error:
        print(f"error: {error}", file=sys.stderr)
        raise SystemExit(1)
