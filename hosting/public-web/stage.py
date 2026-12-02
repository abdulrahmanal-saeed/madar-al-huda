"""Stage the public PHP site and combined rewrite rules in a new local web root."""

from argparse import ArgumentParser
from pathlib import Path
import shutil
import subprocess
import sys

HERE = Path(__file__).resolve().parent
HOSTING = HERE.parent


def main() -> None:
    parser = ArgumentParser(description=__doc__)
    parser.add_argument("destination", type=Path)
    parser.add_argument("--enable", action="store_true", help="enable staged public routes")
    args = parser.parse_args()
    root = args.destination
    root.mkdir(parents=True, exist_ok=False)

    # Reuse the existing branded landing assets and download route.
    subprocess.run([sys.executable, str(HOSTING / "prepare_site.py"), str(root)], check=True)

    package = root / "madar-public"
    package.mkdir()
    shutil.copytree(HERE / "src", package / "src")
    for name in ("index.php", "site.css"):
        shutil.copyfile(HERE / name, package / name)
    shutil.copyfile(HERE / "package.htaccess", package / ".htaccess")
    if args.enable:
        (package / ".enabled").touch()

    flutter = (HOSTING / "web-app" / "root.htaccess").read_text(encoding="utf-8")
    marker = "RewriteEngine On\n"
    if flutter.count(marker) != 1:
        raise SystemExit("Expected one rewrite insertion point in the Flutter rules")
    rules = (HERE / "route-prefix.htaccess").read_text(encoding="utf-8")
    (root / ".htaccess").write_text(flutter.replace(marker, marker + rules), encoding="utf-8")


if __name__ == "__main__":
    main()
