"""M6-01: what every kind of address answers with, on a real Apache, before M6 and after it (website off, then on).

usage: site_routes_apache.py <httpd> <php cgi/module folder> [--before old-root.htaccess] [--out table.md]
Everything is made up and lives in a temporary folder; Apache listens on 127.0.0.1 only.
"""
from argparse import ArgumentParser
from contextlib import closing
from http.client import HTTPConnection
from pathlib import Path
import json, hashlib, shutil, socket, subprocess, sys, time
from tempfile import TemporaryDirectory

HOSTING = Path(__file__).resolve().parents[1]
APP, SITE, REAL, GONE = "app", "site", "file", "404"
# address -> (website off, website on)
ROUTES = {
    "/": (APP, "302 /ar/"), "/index.html": (APP, "302 /ar/"), "/?m3_preview=abc": (APP, APP), "/?code=1&state=2": (APP, APP),
    "/home": (APP, APP), "/quran": (APP, APP), "/quran/read?surah=2": (APP, APP), "/library/fiqh": (APP, APP), "/academy": (APP, APP), "/arabic": (APP, APP), "/english": (APP, APP),
    "/ar/": (APP, SITE), "/en/": (APP, SITE), "/ar": (APP, "308 /ar/"), "/ar/?utm_source=x": (APP, "308 /ar/"), "/ar/missing/": (APP, GONE), "/en/quran/": (APP, GONE),
    "/robots.txt": (APP, SITE), "/sitemap.xml": (APP, SITE), "/sitemap-site.pages.xml": (APP, SITE), "/sitemap-x.y.xml": (APP, GONE),
    "/admin/": (REAL, REAL), "/admin/?feed=library": (REAL, REAL), "/privacy/": (REAL, REAL), "/app/quran": (REAL, REAL), "/download/": (REAL, REAL), "/.well-known/assetlinks.json": (REAL, REAL),
    "/madar-web/brand.css": (REAL, REAL), "/main.dart.js": (REAL, REAL), "/manifest.json": (REAL, REAL), "/flutter_bootstrap.js": (REAL, REAL), "/uploads/m3/a.png": (REAL, REAL),
    "/tafsir-journey-data/units/QTJ-001.json": (GONE, GONE), "/madar-public/site.css": (REAL, REAL), "/madar-public/src/Site.php": ("403", "403"), "/madar-public/.htaccess": ("403", "403"),
}


def write(path: Path, text: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(text, encoding="utf8", newline="\n")


def ask(port: int, path: str, raw: bool = False) -> str:
    with closing(HTTPConnection("127.0.0.1", port, timeout=20)) as c:
        c.request("GET", path, headers={"Host": "127.0.0.1"})
        r = c.getresponse()
        body = r.read().decode("utf8", "replace")
    if raw:
        return body
    if r.status in (301, 302, 308):
        return f"{r.status} {r.getheader('Location')}"
    if r.status != 200:
        return str(r.status)
    return APP if "THE-APP-SHELL" in body else REAL if "REAL-FILE" in body or path.startswith("/madar-") or path == "/manifest.json" else SITE if "abdulrahmanalsaeed.com" in body else "?" + body[:80]


def main() -> None:
    args = ArgumentParser(description=__doc__)
    args.add_argument("httpd", type=Path)
    args.add_argument("php", type=Path)
    args.add_argument("--before", type=Path)
    args.add_argument("--out", type=Path)
    a = args.parse_args()
    with TemporaryDirectory(prefix="madar-routes-") as temp:
        root = Path(temp) / "public_html"
        subprocess.run([sys.executable, str(HOSTING / "public-web/stage.py"), str(root)], check=True)
        for name in ("index.html", "main.dart.js", "manifest.json", "flutter_bootstrap.js"):
            write(root / "web-app" / name, "THE-APP-SHELL\n" + (HOSTING.parent / "apps/mobile/web/index.html").read_text(encoding="utf8") if name == "index.html" else (HOSTING.parent / "apps/mobile/web/manifest.json").read_text(encoding="utf8") if name == "manifest.json" else "REAL-FILE")
        shutil.copyfile(HOSTING / "web-app/app.htaccess", root / "web-app/.htaccess")
        for name in ("admin/index.html", "privacy/index.html", "app/index.html", "download/index.html", ".well-known/assetlinks.json", "uploads/m3/a.png"):
            write(root / name, "REAL-FILE")
        write(root / "app/.htaccess", "RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^ index.html [L]\n")
        page = {"title": {"ar": "عنوان", "en": "Title"}, "description": {"ar": "وصف", "en": "About"}, "slug": "", "locales": ["ar", "en"], "publishedAt": 1, "modifiedAt": 1,
                "blocks": [{"id": "a", "type": "text", "title": {"ar": "عنوان", "en": "Title"}, "text": {"ar": "نص", "en": "Text"}}]}
        body = json.dumps({"schema": 1, "pages": {"home": page}, "menus": {}}, ensure_ascii=False)
        write(Path(temp) / ".madar-admin/site/live.json", json.dumps({"sha256": hashlib.sha256(body.encode()).hexdigest(), "body": body}, ensure_ascii=False))
        with closing(socket.socket()) as s:
            s.bind(("127.0.0.1", 0))
            port = s.getsockname()[1]
        base = a.httpd.resolve().parents[1].as_posix()
        modules = ["authz_core", "authz_host", "dir", "mime", "headers", "rewrite", "alias"]
        module = next(iter(a.php.glob("php*apache2_4.dll")), None)
        assert module is not None, "no PHP module for Apache"
        runtime = [f'LoadFile "{f.resolve().as_posix()}"' for f in sorted(a.php.glob("php*ts.dll")) + sorted(a.php.glob("libsqlite3.dll"))]
        write(Path(temp) / "httpd.conf", "\n".join([
            f'ServerRoot "{base}"', f"Listen 127.0.0.1:{port}", "ServerName 127.0.0.1", *[f"LoadModule {m}_module modules/mod_{m}.so" for m in modules], *runtime,
            f'LoadModule php_module "{module.resolve().as_posix()}"', f'PHPIniDir "{a.php.resolve().as_posix()}"', f'TypesConfig "{base}/conf/mime.types"', "AddHandler application/x-httpd-php .php",
            f'PidFile "{temp}/httpd.pid"'.replace("\\", "/"), f'ErrorLog "{temp}/error.log"'.replace("\\", "/"), f'DocumentRoot "{root.as_posix()}"', "DirectoryIndex index.php index.html",
            f'<Directory "{root.as_posix()}">', "AllowOverride All", "Require all granted", "Options FollowSymLinks", "</Directory>", ""]))
        states = []
        with subprocess.Popen([str(a.httpd), "-X", "-f", str(Path(temp) / "httpd.conf")], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE) as server:
            try:
                for _ in range(80):
                    try:
                        ask(port, "/admin/")
                        break
                    except OSError:
                        if server.poll() is not None:
                            raise SystemExit("Apache did not start: " + server.stderr.read().decode("utf8", "replace"))
                        time.sleep(0.1)
                now = (root / ".htaccess").read_text(encoding="utf8")
                if a.before:
                    write(root / ".htaccess", a.before.read_text(encoding="utf8"))
                    states.append({p: ask(port, p) for p in ROUTES})
                    write(root / ".htaccess", now)
                states.append({p: ask(port, p) for p in ROUTES})
                (root / ".madar-site-on").touch()
                states.append({p: ask(port, p) for p in ROUTES})
                # M6-03: a page of the owner's takes the old download address, and a page that moved keeps its earlier one.
                more = {"schema": 1, "pages": {"home": page, "p-00000001": page | {"slug": "download"}, "p-00000002": page | {"slug": "learn"}, "help": page | {"slug": "help"}}, "menus": {}, "redirects": {"academy": "p-00000002"}}
                more = json.dumps(more, ensure_ascii=False)
                write(Path(temp) / ".madar-admin/site/live.json", json.dumps({"sha256": hashlib.sha256(more.encode()).hexdigest(), "body": more}, ensure_ascii=False))
                pages = {p: ask(port, p) for p in ("/download/", "/ar/download/", "/ar/learn/", "/ar/academy/", "/en/academy", "/academy", "/ar/help/", "/ar/help/?q=a", "/ar/help/?x=a", "/privacy/")}
                write(Path(temp) / ".madar-admin/site/live.json", json.dumps({"sha256": hashlib.sha256(body.encode()).hexdigest(), "body": body}, ensure_ascii=False))
                (root / ".madar-site-on").unlink()
                back = {p: ask(port, p) for p in ROUTES}
                # M6-02: the owner's identity goes into the app's first page and install file, at every address of the app and nowhere else.
                built = {p: ask(port, p, True) for p in ("/", "/home", "/manifest.json", "/main.dart.js", "/admin/")}
                colours = {"background": "#ABCDE1", "ink": "#010101"}
                dressed = json.dumps({"schema": 1, "pages": {}, "menus": {}, "identity": {"theme": "#ABCDEF", "loader": {"light": colours, "dark": colours}}})
                write(Path(temp) / ".madar-admin/site/live.json", json.dumps({"sha256": hashlib.sha256(dressed.encode()).hexdigest(), "body": dressed}))
                quiet = {p: ask(port, p, True) for p in built}
                (root / ".madar-identity-on").touch()
                own = {p: ask(port, p, True) for p in [*built, "/index.html", "/quran/read?surah=2", "/?m3_preview=abc", "/web-app/index.html"]}
                same = {p: ask(port, p) for p in ROUTES}
                (root / ".madar-identity-on").unlink()
                gone = {p: ask(port, p, True) for p in built}
            finally:
                server.terminate()
        errors = (Path(temp) / "error.log").read_text(encoding="utf8", errors="replace")
    off, on = states[-2:]
    head = (["before M6"] if a.before else []) + ["website off", "website on"]
    table = "\n".join(["| address | " + " | ".join(head) + " |", "|---" * (len(head) + 1) + "|", *[f"| `{p}` | " + " | ".join(s[p] for s in states) + " |" for p in ROUTES]])
    print(table)
    if a.out:
        a.out.write_text(table + "\n", encoding="utf8")
    wrong = [f"{p}: off {off[p]!r} on {on[p]!r}, expected {ROUTES[p]}" for p in ROUTES if (off[p], on[p]) != ROUTES[p]]
    # Before M6 the two files of the package were not there: everything else must be what it was.
    changed = [f"{p}: was {states[0][p]!r}, is {off[p]!r} with the website off" for p in ROUTES if a.before and not p.startswith("/madar-public/") and states[0][p] != off[p]]
    assert not wrong and not changed and back == off, "\n".join(wrong + changed + ([] if back == off else ["turning it off did not bring everything back"]))
    assert pages == {"/download/": "302 /ar/download/", "/ar/download/": SITE, "/ar/learn/": SITE, "/ar/academy/": "301 /ar/learn/", "/en/academy": "301 /en/learn/", "/academy": APP, "/ar/help/": SITE, "/ar/help/?q=a": SITE, "/ar/help/?x=a": "308 /ar/help/", "/privacy/": REAL}, pages
    assert quiet == built and gone == built, "without its file the identity changes nothing"
    for p in ("/", "/home", "/index.html", "/quran/read?surah=2", "/?m3_preview=abc"):
        assert 'content="#ABCDEF"' in own[p] and "THE-APP-SHELL" in own[p], f"identity at {p}"
    assert json.loads(own["/manifest.json"])["theme_color"] == "#ABCDEF" and json.loads(own["/manifest.json"])["start_url"] == "/home", "identity in the install file"
    assert own["/main.dart.js"] == built["/main.dart.js"] and own["/admin/"] == built["/admin/"] and "#ABCDEF" not in own["/web-app/index.html"], "and nowhere else"
    assert same == off, "every address still answers with the same thing"
    assert "PHP Fatal" not in errors, errors[-2000:]
    print(f"{len(ROUTES)} addresses on Apache: as expected, and turning the website off brings every one back; the identity reaches the app's page and install file only")


if __name__ == "__main__":
    main()
