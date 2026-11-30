"""Stage the Flutter web build for /web-app/ with its .htaccess.

Usage: python3 hosting/web-app/prepare_web_app.py <flutter build/web> <destination>
"""

from argparse import ArgumentParser
from pathlib import Path
import re
import shutil

HERE = Path(__file__).resolve().parent
REQUIRED = ("index.html", "main.dart.js", "flutter_bootstrap.js", "manifest.json")
SAFE = re.compile(r"^[A-Za-z0-9._/@+-]+$")


def main() -> None:
    parser = ArgumentParser(description=__doc__)
    parser.add_argument("build", type=Path)
    parser.add_argument("destination", type=Path)
    args = parser.parse_args()
    build = args.build.resolve()
    for name in REQUIRED:
        if not (build / name).is_file():
            raise SystemExit(f"missing {name} in {build}")
    index = (build / "index.html").read_text(encoding="utf-8")
    if '<base href="/">' not in index:
        raise SystemExit("index.html must be built with --base-href /")
    for path in build.rglob("*"):
        relative = path.relative_to(build).as_posix()
        if path.is_symlink() or not SAFE.match(relative):
            raise SystemExit(f"unexpected file name: {relative}")
    target = args.destination / "web-app"
    shutil.copytree(build, target)
    shutil.copyfile(HERE / "app.htaccess", target / ".htaccess")
    shutil.copyfile(HERE / "root.htaccess", args.destination / "root.htaccess")
    shutil.copyfile(HERE / "install-htaccess.php", args.destination / "install-htaccess.php")


if __name__ == "__main__":
    main()
