"""Builds the web copy of the app that the dashboard's private screen preview shows (M4-13).

    python tool/screen_app/build.py OUT --flutter flutter.bat --label "F2"
    python tool/screen_app/build.py OUT --flutter flutter.bat --label "v5" --app OLD/apps/mobile --shipped

The result is OUT/<id>/build.json and OUT/<id>/app/. Its id is the hash of the manifest, so a changed file, label or source gives
another id, and the server refuses a file whose bytes are not the ones named (hosting/admin/m4-screen.php). To install it, copy
OUT/<id> into the private store as screen-app/<id>. Nothing here is published, signed or sent anywhere.
"""

from argparse import ArgumentParser
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
SOURCES = ("lib", "assets", "web", "pubspec.yaml", "pubspec.lock")


def sha(path: Path) -> str:
    with path.open("rb") as file:
        return hashlib.file_digest(file, "sha256").hexdigest()


def source_fingerprint(app: Path) -> str:
    """One hash of everything the app is made from, the same for every kind of build of it."""
    whole = hashlib.sha256()
    for name in SOURCES:
        place = app / name
        files = sorted(p for p in place.rglob("*") if p.is_file()) if place.is_dir() else [place]
        for file in files:
            whole.update(f"{file.relative_to(app).as_posix()}\0{sha(file)}\n".encode())
    return whole.hexdigest()


def canonical(value) -> str:
    """The same bytes as m4PreviewCanonical() in PHP: sorted keys, no spaces, plain unicode and slashes."""
    return json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=False)


def write_build(web: Path, out: Path, *, kind: str, label: str, source: str, probe: bool, created: int, tools: dict | None = None) -> str:
    files = {p.relative_to(web).as_posix(): {"sha256": sha(p), "bytes": p.stat().st_size}
             for p in sorted(web.rglob("*")) if p.is_file() and not p.name.startswith(".") and p.suffix != ".symbols"
             and p.name != "flutter_service_worker.js"}
    for needed in ("index.html", "flutter_bootstrap.js", "main.dart.js"):
        if needed not in files:
            raise SystemExit(f"The build has no {needed}")
    manifest = {"schema": 1, "kind": kind, "label": label, "source": source, "createdAt": created, "probe": probe, "files": files}
    if tools:
        manifest["tools"] = tools
    build = hashlib.sha256(canonical(manifest).encode()).hexdigest()[:32]
    place = out / build
    if not place.exists():
        for name in files:
            target = place / "app" / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(web / name, target)
        (place / "build.json").write_text(json.dumps(manifest, ensure_ascii=False, indent=1), encoding="utf-8")
    return build


def main() -> None:
    parser = ArgumentParser(description=__doc__)
    parser.add_argument("out", type=Path)
    parser.add_argument("--flutter", default="flutter")
    parser.add_argument("--label", required=True)
    parser.add_argument("--app", type=Path, default=ROOT / "apps/mobile")
    parser.add_argument("--shipped", action="store_true", help="the reader people have now: shown, never used for a proof")
    args = parser.parse_args()
    app = args.app.resolve()
    before = source_fingerprint(app)
    with tempfile.TemporaryDirectory(prefix="madar-screen-") as work:
        command = [args.flutter, "build", "web", "--release", "--no-pub", "--no-web-resources-cdn", "--no-wasm-dry-run", "-o", work,
                   "-t", "lib/main.dart" if args.shipped else "lib/main_screen.dart",
                   "--dart-define=MADAR_MANAGED_RELEASE=true", "--dart-define=MADAR_CHANNEL=web", "--dart-define=MADAR_JOURNEYS_HOME=true"]
        subprocess.run(command, cwd=app, check=True)
        if source_fingerprint(app) != before:
            raise SystemExit("The app changed while it was being built; build it again")
        version = json.loads(subprocess.run([args.flutter, "--version", "--machine"], capture_output=True, text=True, check=True).stdout)
        tools = {"flutter": version["frameworkVersion"], "dart": version["dartSdkVersion"], "engine": version["engineRevision"],
                 "command": " ".join(["flutter", *command[1:8], "OUT", *command[9:]])}
        build = write_build(Path(work), args.out, kind="shipped" if args.shipped else "next", label=args.label, source=before,
                            probe=not args.shipped, created=int(time.time()), tools=tools)
    print(build)


if __name__ == "__main__":
    sys.exit(main())
