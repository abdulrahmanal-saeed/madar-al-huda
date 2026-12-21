"""Build the compiled PHP brand-asset resource for M2 Design Studio.

design/brand/*.svg remains the authoritative source. The generated PHP file is
what the prepared Hostinger administration package carries, so the deployed
admin folder never needs the repository's design/ directory on disk.
"""

from __future__ import annotations

import argparse
import base64
import hashlib
import json
from pathlib import Path
import re
import sys

EXPECTED = (
    "icon-master.svg",
    "icon-monochrome.svg",
    "wordmark-ar.svg",
    "wordmark-en.svg",
)
MAX_BYTES = 262144
UNSAFE = re.compile(
    r"<\?php|<script|<!ENTITY|javascript:|\son[a-z]+\s*=|href\s*=\s*[\"']\s*(?:https?:|//)",
    re.IGNORECASE,
)


def read_valid_assets(root: Path) -> list[tuple[str, bytes]]:
    source = root / "design" / "brand"
    out: list[tuple[str, bytes]] = []
    for name in EXPECTED:
        path = source / name
        if path.is_symlink() or not path.is_file():
            raise ValueError(f"Missing approved design asset: design/brand/{name}")
        raw = path.read_bytes()
        if len(raw) < 1 or len(raw) > MAX_BYTES:
            raise ValueError(f"Design asset size out of bounds: {name}")
        text = raw.decode("utf-8")
        if "<svg" not in text.lower() or UNSAFE.search(text):
            raise ValueError(f"Design asset is not a safe local SVG: {name}")
        out.append((name, raw))
    return out


def build_bundle(root: Path) -> tuple[dict, bytes]:
    entries = {}
    digest_parts: list[str] = []
    for name, raw in read_valid_assets(root):
        sha = hashlib.sha256(raw).hexdigest()
        b64 = base64.b64encode(raw).decode("ascii")
        entries[name] = {"bytes": len(raw), "sha256": sha, "base64": b64}
        digest_parts.append(f"{name}:{sha}:{len(raw)}")
    digest = hashlib.sha256("\n".join(digest_parts).encode("ascii")).hexdigest()
    bundle = {"schemaVersion": 1, "source": "design/brand", "sourceDigest": digest, "assets": entries}
    return bundle, render_php(bundle).encode("utf-8")


def php_export(value: object) -> str:
    if isinstance(value, dict):
        items = []
        for key, child in value.items():
            items.append("        " + repr(key) + " => " + php_export(child) + ",")
        return "[\n" + "\n".join(items) + "\n    ]"
    if isinstance(value, int):
        return str(value)
    if isinstance(value, str):
        return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"
    raise TypeError(type(value))


def render_php(bundle: dict) -> str:
    payload = php_export(bundle["assets"])
    return (
        "<?php\n"
        "declare(strict_types=1);\n\n"
        "// AUTO-GENERATED from design/brand by hosting/build_m2_assets.py. Do not edit by hand.\n"
        f"const M2_BRAND_ASSETS_SCHEMA_VERSION = {bundle['schemaVersion']};\n"
        f"const M2_BRAND_ASSETS_SOURCE_DIGEST = '{bundle['sourceDigest']}';\n\n"
        "function m2BrandAssetBundle(): array\n"
        "{\n"
        "    static $bundle = null;\n"
        "    return $bundle ??= [\n"
        f"        'schemaVersion' => {bundle['schemaVersion']},\n"
        "        'source' => 'design/brand',\n"
        f"        'sourceDigest' => '{bundle['sourceDigest']}',\n"
        "        'assets' => " + payload + ",\n"
        "    ];\n"
        "}\n"
    )


def write_bundle(root: Path, target: Path) -> dict:
    bundle, content = build_bundle(root)
    target.parent.mkdir(parents=True, exist_ok=True)
    if not target.exists() or target.read_bytes() != content:
        tmp = target.with_name(target.name + ".tmp")
        tmp.write_bytes(content)
        tmp.replace(target)
    return {
        "path": str(target),
        "sourceDigest": bundle["sourceDigest"],
        "sha256": hashlib.sha256(content).hexdigest(),
        "assets": {name: {"bytes": info["bytes"], "sha256": info["sha256"]} for name, info in bundle["assets"].items()},
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[1])
    parser.add_argument("--output", type=Path)
    parser.add_argument("--check", action="store_true", help="verify output matches source without writing")
    args = parser.parse_args()
    output = args.output or (args.root / "hosting" / "admin" / "m2-brand-assets.php")
    if args.check:
        bundle, content = build_bundle(args.root)
        if not output.is_file() or output.read_bytes() != content:
            print("m2-brand-assets.php is missing or out of date", file=sys.stderr)
            return 1
        print(json.dumps({"ok": True, "sourceDigest": bundle["sourceDigest"]}, ensure_ascii=False))
        return 0
    result = write_bundle(args.root, output)
    print(json.dumps(result, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
