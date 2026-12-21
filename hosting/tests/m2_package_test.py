"""M2-R03-03 prepared-package tests. Synthetic temp data only; no deployment."""
from __future__ import annotations
import base64
import hashlib
import hmac
import http.cookiejar
import json
import os
from pathlib import Path
import re
import shutil
import socket
import sqlite3
import struct
import subprocess
import sys
import tempfile
import time
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
EXPECTED_ASSETS = ["icon-master.svg", "icon-monochrome.svg", "wordmark-ar.svg", "wordmark-en.svg"]
ALLOWLIST = re.compile(r"^[a-zA-Z0-9_-]+\.(php|css|js)$")


def check(cond: bool, message: str) -> None:
    if not cond:
        raise AssertionError("FAILED: " + message)
    print("PASS", message, flush=True)


def run(cmd, **kw):
    return subprocess.run(cmd, cwd=kw.pop("cwd", ROOT), check=kw.pop("check", True), capture_output=True, **kw)


def totp(secret: str) -> str:
    padded = secret + "=" * ((8 - len(secret) % 8) % 8)
    key = base64.b32decode(padded)
    digest = hmac.new(key, struct.pack(">Q", int(time.time() // 30)), hashlib.sha1).digest()
    offset = digest[19] & 0x0F
    value = ((digest[offset] & 0x7F) << 24) | (digest[offset + 1] << 16) | (digest[offset + 2] << 8) | digest[offset + 3]
    return f"{value % 1000000:06d}"


def free_port() -> int:
    s = socket.socket(); s.bind(("127.0.0.1", 0)); p = s.getsockname()[1]; s.close(); return p


def main() -> int:
    with tempfile.TemporaryDirectory(prefix="madar-m2-package-") as tmp:
        base = Path(tmp)
        site = base / "site"; site.mkdir()
        admin = site / "admin"
        # 1) Official --update preparation (no seed/setup code, no design directory supplied).
        res = run([sys.executable, "-B", "-X", "utf8", str(ROOT / "hosting/prepare_admin.py"), str(admin), "--update"])
        check(res.returncode == 0, "--update preparation exits 0")
        check(not (admin / "seed.php").exists() and not (admin / "setup-config.php").exists(), "--update package contains no seed/setup code")
        for name in ["m2.php", "m2-recovery.php", "m2-exchange.php", "m2-design-assets.php", "m2-design.php",
                     "m2-design-view.php", "m2-workspace-view.php", "m2-brand-assets.php", "m2-design.css", "m2-r03.css", "m2-design.js", ".htaccess", "index.php"]:
            check((admin / name).is_file(), f"prepared package includes {name}")
        files = sorted(p for p in admin.rglob("*") if p.is_file())
        bad = []
        for p in files:
            rel = p.relative_to(admin).as_posix()
            if p.is_symlink() or "/" in rel or not (ALLOWLIST.match(rel) or rel == ".htaccess"):
                bad.append(rel)
        check(not bad and len(files) > 100, f"all {len(files)} prepared files match deploy allowlist and are flat regular files")
        check(not (site / "design").exists() and not (admin / "design").exists(), "prepared package does not contain or rely on a design directory")
        # 2) PHP asset lookup inside prepared package, matching authoritative design/brand bytes.
        php = r'''
require "m2.php";
$out = ["assets" => m2ThemeSupportedAssets(), "digest" => M2_BRAND_ASSETS_SOURCE_DIGEST];
foreach (m2ThemeAssetSchema() as $name => $_) {
  $out["raw"][$name] = base64_encode(m2ThemeAssetSvg($name));
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
'''
        lookup = run(["php", "-r", php], cwd=admin)
        data = json.loads(lookup.stdout.decode("utf-8"))
        check(len(data["assets"]) == 4, "prepared package reports four supported assets")
        for name in EXPECTED_ASSETS:
            info = data["assets"][name]
            source = (ROOT / "design/brand" / name).read_bytes()
            raw = base64.b64decode(data["raw"][name])
            check(info["exists"] is True and info["safe"] is True and raw == source
                  and info["sha256"] == hashlib.sha256(source).hexdigest() and info["bytes"] == len(source),
                  f"prepared asset lookup/bytes/hash match design/brand: {name}")
            check("path" not in info and "design/brand" not in json.dumps(info), f"prepared metadata exposes no private path: {name}")
        check(len(data["digest"]) == 64, "prepared package exposes verified source digest")
        # 3) Actual initial installation preparation with synthetic temporary private setup data.
        base2 = base / "initial"; site2 = base2 / "site"; site2.mkdir(parents=True)
        admin2 = site2 / "admin"; code = base2 / "temporary-setup-code.txt"
        res2 = run([sys.executable, "-B", "-X", "utf8", str(ROOT / "hosting/prepare_admin.py"), str(admin2), str(code)])
        check(res2.returncode == 0 and (admin2 / "seed.php").is_file() and (admin2 / "setup-config.php").is_file()
              and (admin2 / "m2-brand-assets.php").is_file(), "initial preparation with synthetic setup data includes generated brand resource")
        check(code.is_file() and len(code.read_text(encoding="utf-8").strip()) >= 20, "temporary setup code generated outside package")
        # 4) Run prepared --update package alone with synthetic private storage; authenticated HTTP preview + rejection.
        storage = base / ".madar-admin"; storage.mkdir()
        password = "Synthetic-M2-R03-Package!2026"
        secret = base64.b32encode(b"package-owner-r03-01").decode().rstrip("=")
        ph = run(["php", "-r", "echo password_hash($argv[1], PASSWORD_DEFAULT);", password]).stdout.decode().strip()
        db = sqlite3.connect(storage / "library.sqlite3")
        db.execute("CREATE TABLE admin (id INTEGER PRIMARY KEY, password TEXT NOT NULL)")
        db.execute("INSERT INTO admin(id,password) VALUES(1,?)", (ph,))
        db.execute("""CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT NOT NULL UNIQUE, password TEXT NOT NULL,
            role TEXT NOT NULL, totp_secret TEXT, totp_last INTEGER NOT NULL DEFAULT 0, disabled INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL)""")
        db.execute("INSERT INTO users(id,username,password,role,totp_secret,totp_last,disabled,created) VALUES(1,'owner',?,'owner',?,0,0,?)", (ph, secret, int(time.time())))
        db.execute("CREATE TABLE library (id INTEGER PRIMARY KEY, draft TEXT NOT NULL, revision INTEGER NOT NULL, published TEXT)")
        db.execute("CREATE TABLE publications (revision INTEGER PRIMARY KEY, body TEXT NOT NULL, published_at INTEGER)")
        draft = {"schemaVersion": 1, "library": {"articles": [], "articleCategories": [], "articleSchemaVersion": 1},
                 "appearance": {"sections": [{"id": x, "kind": "builtin", "visible": True} for x in ["duas", "names", "hadith", "fiqh", "articles", "stories", "radio"]]}}
        db.execute("INSERT INTO library(id,draft,revision,published) VALUES(1,?,1,NULL)", (json.dumps(draft, ensure_ascii=False, separators=(",", ":")),))
        db.commit(); db.close()
        port = free_port()
        env = dict(os.environ, MADAR_M1="1", MADAR_M2="1", MADAR_M1_DUAL_REVIEW="0")
        proc = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(site)], cwd=str(site), env=env,
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            for _ in range(80):
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=0.25):
                        break
                except OSError:
                    time.sleep(0.15)
            base_url = f"http://127.0.0.1:{port}"
            asset_url = base_url + "/admin/?section=design_studio&m2_asset=icon-master.svg"
            # Unauthenticated request must not return the asset.
            try:
                unauth = urllib.request.urlopen(asset_url, timeout=10)
                unauth_body = unauth.read(); unauth_type = unauth.headers.get("Content-Type", "")
            except urllib.error.HTTPError as err:
                unauth_body = err.read(); unauth_type = err.headers.get("Content-Type", "")
            check("image/svg+xml" not in unauth_type and b"<svg" not in unauth_body, "unauthenticated asset preview is rejected (no SVG bytes)")
            # Login with synthetic TOTP account. The admin session cookie is Secure (HTTPS in production);
            # over loopback HTTP we carry its value explicitly, mimicking a TLS termination proxy.
            import http.client
            def http_req(method: str, path: str, data: bytes | None = None, cookie: str = ""):
                conn = http.client.HTTPConnection("127.0.0.1", port, timeout=15)
                headers = {}
                if cookie:
                    headers["Cookie"] = cookie
                if data is not None:
                    headers["Content-Type"] = "application/x-www-form-urlencoded"
                conn.request(method, path, body=data, headers=headers)
                resp = conn.getresponse()
                body = resp.read()
                set_cookie = resp.getheader("Set-Cookie")
                headers_out = dict(resp.getheaders())
                status = resp.status
                conn.close()
                return status, headers_out, body, set_cookie
            status, _, page_bytes, set_cookie = http_req("GET", "/admin/?section=design_studio&lang=ar")
            page = page_bytes.decode("utf-8", "replace")
            check(status == 200 and set_cookie is not None, "login page available in prepared package")
            cookie = set_cookie.split(";", 1)[0]
            csrf = re.search(r'name="csrf" value="([^"]+)"', page)
            check(csrf is not None and 'name="password"' in page, "login form has CSRF and password fields")
            form = urllib.parse.urlencode({"csrf": csrf.group(1), "action": "login", "username": "owner", "password": password, "code": totp(secret)}).encode()
            status, _, body, post_cookie = http_req("POST", "/admin/?section=design_studio", form, cookie)
            if post_cookie:
                cookie = post_cookie.split(";", 1)[0]
            check(status in (302, 303), f"login POST accepted in prepared package (status {status})")
            status, _, authed_bytes, _ = http_req("GET", "/admin/?section=design_studio&lang=ar", None, cookie)
            authed_page = authed_bytes.decode("utf-8", "replace")
            check(status == 200 and "m2_asset=icon-master.svg" in authed_page and "data-m2-phone" in authed_page,
                  "authenticated Design Studio renders packaged asset preview and phone specimen")
            status, headers_out, body, _ = http_req("GET", "/admin/?section=design_studio&m2_asset=icon-master.svg", None, cookie)
            kind = headers_out.get("Content-Type", "")
            source = (ROOT / "design/brand" / "icon-master.svg").read_bytes()
            check(status == 200 and "image/svg+xml" in kind and body == source, "authenticated HTTP asset preview works from prepared package alone")

            # R05: reject the full download before attachment headers, but allow
            # a filtered export when the last category is no longer referenced.
            draft["library"]["articleCategories"] = [
                {"id": f"cat-{i}", "title": {"ar": f"تصنيف {i}", "en": f"Group {i}"},
                 "visible": True, "order": i} for i in range(501)]
            draft["library"]["articles"] = [
                {"id": f"art-{i}", "categoryId": f"cat-{i}", "title": {"ar": "مقال", "en": "Test"},
                 "source": "https://example.invalid/article" if i == 500 else None} for i in range(501)]
            db = sqlite3.connect(storage / "library.sqlite3")
            db.execute("UPDATE library SET draft=?, revision=2 WHERE id=1", (json.dumps(draft),))
            db.commit()
            db.close()
            endpoint = "/admin/?section=bulk_center&m2_bulk_export="
            for lang, term in (("ar", "تصنيف"), ("en", "categories")):
                status, headers_out, body, _ = http_req("GET", endpoint + "all&lang=" + lang, None, cookie)
                check(status == 422 and "Content-Disposition" not in headers_out
                      and headers_out.get("Content-Type", "").startswith("text/plain")
                      and term in body.decode() and b"500" in body, f"no partial download, localized limit ({lang})")
            status, headers_out, body, _ = http_req("GET", endpoint + "rights", None, cookie)
            check(status == 200 and "attachment" in headers_out.get("Content-Disposition", "")
                  and len(json.loads(body)["categories"]) == 500, "filtered export remains downloadable")
        finally:
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except Exception:
                proc.kill()
    print("M2-R03 prepared package checks passed")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
