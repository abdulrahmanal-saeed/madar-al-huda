"""Verify the staged public controller by issuing real HTTP requests."""

from contextlib import closing
from http.client import HTTPConnection
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
from tempfile import TemporaryDirectory
import time
import xml.etree.ElementTree as ET


HOSTING = Path(__file__).resolve().parents[1]
ORIGIN = "https://quran.abdulrahmanalsaeed.com"
NS = {"s": "http://www.sitemaps.org/schemas/sitemap/0.9"}


def request(port, path, method="GET"):
    with closing(HTTPConnection("127.0.0.1", port, timeout=5)) as client:
        client.request(method, path, headers={"Host": "untrusted.example"})
        response = client.getresponse()
        return response.status, dict(response.getheaders()), response.read().decode()


def check(port, allowed_agents):
    status, headers, ar = request(port, "/ar/")
    assert status == 200 and headers["Content-Type"].startswith("text/html")
    assert headers["Cache-Control"] == "no-store"
    assert '<html lang="ar" dir="rtl">' in ar and "<h1>مدار الهدى</h1>" in ar
    assert f'hreflang="en" href="{ORIGIN}/en/"' in ar
    assert '<a lang="en" hreflang="en" href="/en/">' in ar
    assert f'<link rel="canonical" href="{ORIGIN}/ar/">' in ar
    assert re.findall(r'<script([^>]*)>', ar) == [' type="application/ld+json"']

    status, _, en = request(port, "/en/")
    assert status == 200 and '<html lang="en" dir="ltr">' in en
    assert f'hreflang="ar" href="{ORIGIN}/ar/"' in en
    assert '<a lang="ar" hreflang="ar" href="/ar/">' in en
    assert 'href="/download/"' in en and 'href="/home"' in en and 'href="/privacy/"' in en
    for path in ("/ar", "/ar/?utm_source=example"):
        status, headers, _ = request(port, path)
        assert status == 308 and headers["Location"] == "/ar/"
    for path in ("/ar/missing/", "/en/missing/", "/sitemap-site.missing.xml", "/madar-public/index.php"):
        status, headers, _ = request(port, path)
        assert status == 404 and headers["X-Robots-Tag"] == "noindex"
    for locale in ("ar", "en"):
        for feature in ("quran", "adhkar", "names-of-allah", "duas", "articles", "lessons", "fiqh", "hadith"):
            for identifier in ("", "1/" if feature == "quran" else "sample/"):
                status, headers, _ = request(port, f"/{locale}/{feature}/{identifier}")
                assert status == 404 and headers["X-Robots-Tag"] == "noindex"
    status, headers, _ = request(port, "/en/", "POST")
    assert status == 405 and headers["Allow"] == "GET, HEAD"
    status, _, body = request(port, "/ar/", "HEAD")
    assert status == 200 and body == ""

    status, headers, robots = request(port, "/robots.txt")
    assert status == 200 and headers["Content-Type"].startswith("text/plain")
    assert robots.startswith("User-agent: *\nDisallow:\n")
    assert f"Sitemap: {ORIGIN}/sitemap.xml" in robots
    for agent in ("GPTBot", "Google-Extended"):
        assert (f"User-agent: {agent}" in robots) == (agent not in allowed_agents)
    assert "/admin/" not in robots

    status, headers, index = request(port, "/sitemap.xml")
    assert status == 200 and headers["Content-Type"].startswith("application/xml")
    child = "/sitemap-site.pages.xml"
    assert [node.text for node in ET.fromstring(index).findall("s:sitemap/s:loc", NS)] == [f"{ORIGIN}{child}"]
    status, _, sitemap = request(port, child)
    assert status == 200
    assert [node.text for node in ET.fromstring(sitemap).findall("s:url/s:loc", NS)] == [
        f"{ORIGIN}/ar/", f"{ORIGIN}/en/"
    ]


def run(root, allowed_agents):
    with closing(socket.socket()) as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]

    env = {
        **os.environ,
        "MADAR_GPTBOT": "allow" if "GPTBot" in allowed_agents else "block",
        "MADAR_GOOGLE_EXTENDED": "allow" if "Google-Extended" in allowed_agents else "block",
    }
    with subprocess.Popen(
        ["php", "-S", f"127.0.0.1:{port}", "-t", str(root), str(root / "madar-public/index.php")],
        env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    ) as server:
        try:
            for _ in range(50):
                try:
                    request(port, "/robots.txt")
                    break
                except ConnectionRefusedError:
                    if server.poll() is not None:
                        raise RuntimeError("PHP server exited during startup")
                    time.sleep(0.1)
            check(port, allowed_agents)
            (root / "madar-public/.enabled").unlink()
            assert request(port, "/ar/")[0] == 404
        finally:
            server.terminate()


def main():
    with TemporaryDirectory(prefix="madar-public-web-") as temp:
        root = Path(temp) / "site"
        subprocess.run([sys.executable, str(HOSTING / "public-web/stage.py"), str(root), "--enable"], check=True)
        run(root, allowed_agents=set())
        (root / "madar-public/.enabled").touch()
        run(root, allowed_agents={"Google-Extended"})
        (root / "madar-public/.enabled").touch()
        run(root, allowed_agents={"GPTBot"})
    print("public web HTTP checks passed")


if __name__ == "__main__":
    main()
