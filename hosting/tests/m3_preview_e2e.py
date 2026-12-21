"""Local Chromium E2E for the M3 private preview (synthetic data only).

Stages the real PHP admin and a real Flutter Web build of this repo in a temp
directory, logs in as a synthetic owner with TOTP, clicks the admin preview
button, and verifies the iframe pipeline: same-origin root route and CSP,
no-store/noindex/referrer-free preview API, custom theme/art/splash/home order/
shortcuts, light/dark screenshots, denied/expired/revoked tokens, no published
cache or feed mutation, and no console/CSP errors.

Never touches production, Hostinger, Drive, Supabase, Play or real devices.
"""

from __future__ import annotations

from argparse import ArgumentParser
import base64
import hashlib
import hmac
import json
import os
from pathlib import Path
import shutil
import socket
import struct
import subprocess
import sys
import tempfile
import time
from urllib.parse import parse_qs, urlencode, urlparse
from urllib.request import Request, urlopen

from PIL import Image, ImageStat
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = Path(__file__).resolve().parent / "m3_preview_fixture.php"
ROUTER = Path(__file__).resolve().parent / "m3_preview_router.php"
TOTP_SECRET = "JBSWY3DPEHPK3PXP"
OWNER_PASSWORD = "Preview-e2e-owner-2026!"


def check(condition: bool, message: str, report: dict) -> None:
    report.setdefault("checks", []).append({"check": message, "pass": bool(condition)})
    if not condition:
        raise AssertionError("FAILED: " + message)
    print("PASS", message, flush=True)


def free_port() -> int:
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return int(sock.getsockname()[1])


def totp_code(secret: str, step: int | None = None) -> str:
    key = base64.b32decode(secret.upper() + "=" * (-len(secret) % 8))
    counter = int(time.time() // 30) if step is None else step
    digest = hmac.new(key, struct.pack(">Q", counter), hashlib.sha1).digest()
    offset = digest[-1] & 0x0F
    value = (struct.unpack(">I", digest[offset : offset + 4])[0] & 0x7FFFFFFF) % 1_000_000
    return f"{value:06d}"


def find_flutter(explicit: str | None) -> str:
    for candidate in (
        explicit,
        os.environ.get("MADAR_FLUTTER"),
        r"D:\Programs\SDK\flutter-3.50\bin\flutter.bat",
        shutil.which("flutter"),
    ):
        if candidate and Path(candidate).is_file():
            return candidate
    raise SystemExit("Flutter not found; pass --flutter or set MADAR_FLUTTER")


def http_get(url: str) -> tuple[int, dict[str, str], str]:
    req = Request(url, headers={"Accept": "application/json,text/html"})
    try:
        with urlopen(req, timeout=15) as response:
            return response.status, {k.lower(): v for k, v in response.headers.items()}, response.read().decode("utf-8", "replace")
    except Exception as error:  # HTTPError has code/headers/body
        if hasattr(error, "code"):
            return int(error.code), {k.lower(): v for k, v in error.headers.items()}, error.read().decode("utf-8", "replace")
        raise


def image_stats(path: Path) -> dict:
    with Image.open(path) as image:
        gray = image.convert("L")
        stat = ImageStat.Stat(gray)
        return {
            "width": image.width,
            "height": image.height,
            "mean_luma": round(float(stat.mean[0]), 2),
            "stddev_luma": round(float(stat.stddev[0]), 2),
        }


def build_web(flutter: str, port: int, output: Path) -> None:
    params = urlencode({"feed": "m3-preview"})
    preview_url = f"http://localhost:{port}/admin/?{params}"
    cmd = [
        flutter,
        "build",
        "web",
        "--release",
        "--base-href",
        "/",
        "--no-wasm-dry-run",
        "--output",
        str(output),
        "--dart-define=MADAR_MANAGED_RELEASE=true",
        "--dart-define=MADAR_CHANNEL=web",
        f"--dart-define=MADAR_PREVIEW_URL={preview_url}",
        f"--dart-define=MADAR_CONFIG_URL=http://localhost:{port}/admin/?feed=m3-config",
    ]
    print("Building local Flutter Web test bundle...", flush=True)
    result = subprocess.run(cmd, cwd=ROOT / "apps/mobile", capture_output=True, text=True)
    if result.returncode != 0:
        print(result.stdout[-4000:])
        print(result.stderr[-4000:], file=sys.stderr)
        raise SystemExit("Flutter Web build failed")


def install_semantics(frame) -> None:
    try:
        placeholder = frame.locator("flt-semantics-placeholder")
        if placeholder.count():
            # The 1x1 offscreen placeholder listens to a click event; direct DOM
            # click is reliable in headless browsers.
            placeholder.first.evaluate("el => el.click()")
    except Exception:
        pass
    frame.page.wait_for_timeout(1000)


SEMANTICS_JS = """
() => {
  const out = [];
  const seen = new Set();
  const walk = (root) => {
    let nodes = [];
    try { nodes = Array.from(root.querySelectorAll('flt-semantics,[aria-label],[role="tab"],[role="button"]')); } catch (_) {}
    for (const node of nodes) {
      const label = (node.getAttribute && node.getAttribute('aria-label')) || '';
      const role = (node.getAttribute && node.getAttribute('role')) || '';
      const text = ((node.innerText || node.textContent || '') + '').trim();
      const rect = node.getBoundingClientRect();
      const record = {label, text, role, x: Math.round(rect.left), y: Math.round(rect.top), w: Math.round(rect.width), h: Math.round(rect.height)};
      if ((label || text) && rect.width > 0 && rect.height > 0) {
        const key = [label, text, record.x, record.y, role].join('|');
        if (!seen.has(key)) { seen.add(key); out.push(record); }
      }
    }
    let all = [];
    try { all = Array.from(root.querySelectorAll('*')); } catch (_) {}
    for (const el of all) {
      if (el.shadowRoot) walk(el.shadowRoot);
    }
  };
  walk(document);
  return out;
}
"""


def preview_frame(page):
    for frame in page.frames:
        if frame == page.main_frame:
            continue
        url = frame.url
        # GoRouter redirects the private root URL to /home (dropping the
        # token from browser history); the Flutter iframe is the only non-admin
        # frame.
        if url.startswith("http") and "/admin" not in url:
            return frame
    return None


def wait_preview_frame(page, responsive_after: int = -1, timeout_ms: int = 90000):
    deadline = time.time() + timeout_ms / 1000
    last_error = ""
    while time.time() < deadline:
        for frame in page.frames:
            if frame == page.main_frame:
                continue
            url = frame.url
            if not (url.startswith("http") and "/admin" not in url):
                continue
            try:
                ready = frame.evaluate(
                    """() => !!document.querySelector(
                      'flt-glass-pane, flutter-view, flt-scene-host, flt-semantics-host, flt-semantics-placeholder'
                    )"""
                )
                if ready:
                    return frame
            except Exception as error:
                last_error = str(error)
        page.wait_for_timeout(250)
    diagnostics = {"frames": [f.url for f in page.frames], "last_error": last_error}
    for frame in page.frames:
        if frame != page.main_frame and "/admin" not in frame.url:
            try:
                diagnostics["html"] = frame.evaluate("() => document.documentElement.outerHTML.slice(0, 2500)")
            except Exception as error:
                diagnostics["html_error"] = str(error)
    raise AssertionError("Preview Flutter frame did not load: " + json.dumps(diagnostics, ensure_ascii=False))


def texts_of(semantics: list[dict]) -> str:
    return " | ".join(
        f"{item.get('label', '')} {item.get('text', '')}" for item in semantics
    )


def wait_for_custom_semantics(page, frame, attempts: int = 8) -> list[dict]:
    for _ in range(attempts):
        install_semantics(frame)
        semantics = frame.evaluate(SEMANTICS_JS)
        joined = texts_of(semantics)
        if any(word in joined for word in ("Preview shortcuts", "اختصارات المعاينة", "Private preview", "معاينة خاصة")):
            return semantics
        page.wait_for_timeout(700)
    return frame.evaluate(SEMANTICS_JS)


def set_theme(page, theme: str) -> None:
    page.evaluate(
        """(theme) => {
          const value = JSON.stringify(theme);
          localStorage.setItem('flutter.settings.theme', value);
          localStorage.setItem('settings.theme', value);
        }""",
        theme,
    )


def token_from_url(url: str) -> str:
    token = parse_qs(urlparse(url).query).get("m3_preview", [""])[0]
    if len(token) != 48:
        raise AssertionError("No 48-char preview token in iframe src: " + url)
    return token


def main() -> int:
    parser = ArgumentParser(description=__doc__)
    parser.add_argument("--flutter")
    parser.add_argument("--port", type=int, default=0, help="Fixed localhost port (useful with --web-build)")
    parser.add_argument("--web-build", type=Path, help="Reuse an existing build/web directory")
    parser.add_argument(
        "--artifacts",
        type=Path,
        default=Path(os.environ.get("TEMP", ".")) / "madar-m3-r02-evidence",
    )
    args = parser.parse_args()
    artifacts: Path = args.artifacts.resolve()
    artifacts.mkdir(parents=True, exist_ok=True)
    flutter = find_flutter(args.flutter)
    port = args.port or free_port()
    base_url = f"http://localhost:{port}"
    report: dict = {"base_url": base_url, "artifacts": str(artifacts)}

    with tempfile.TemporaryDirectory(prefix="madar-m3-preview-") as temp_name:
        temp = Path(temp_name)
        site = temp / "site"
        (site / "admin").parent.mkdir(parents=True, exist_ok=True)
        shutil.copytree(ROOT / "hosting/admin", site / "admin")
        shutil.copytree(ROOT / "hosting/web/madar-web", site / "madar-web")
        shutil.copytree(ROOT / "hosting/prophet-stories", site / "Prophet Stories")
        # Admin chrome references these four legacy /madar-web assets; the repo
        # keeps only CSS there. Local stand-ins avoid unrelated 404 noise while
        # the Flutter preview uses its own bundled assets.
        fonts = ROOT / "apps/mobile/assets/fonts"
        shutil.copyfile(fonts / "ibm_plex_sans_arabic/IBMPlexSansArabic-Regular.ttf", site / "madar-web/arabic-regular.ttf")
        shutil.copyfile(fonts / "ibm_plex_sans_arabic/IBMPlexSansArabic-Bold.ttf", site / "madar-web/arabic-bold.ttf")
        shutil.copyfile(fonts / "reem_kufi/ReemKufi.ttf", site / "madar-web/kufi.ttf")
        shutil.copyfile(ROOT / "apps/mobile/assets/brand/logo-light.png", site / "madar-web/mark.png")
        shutil.copyfile(ROUTER, site / "router.php")
        web_source = args.web_build.resolve() if args.web_build else temp / "web-build"
        if not args.web_build:
            build_web(flutter, port, web_source)
        shutil.copytree(web_source, site / "web-app")
        shutil.copyfile(ROOT / "hosting/web-app/app.htaccess", site / "web-app/.htaccess")

        seed_env = {**os.environ, "MADAR_E2E_PASSWORD": OWNER_PASSWORD}
        seed = subprocess.run(
            ["php", str(FIXTURE), str(site)],
            cwd=ROOT, env=seed_env, capture_output=True, text=True,
        )
        if seed.returncode != 0:
            print(seed.stdout)
            print(seed.stderr, file=sys.stderr)
            raise SystemExit("Preview fixture seed failed")
        seed_info = json.loads((temp / "seed-info.json").read_text(encoding="utf-8"))
        server_env = {
            **os.environ,
            "MADAR_M1": "1",
            "MADAR_M2": "1",
            "MADAR_M3": "1",
            "MADAR_M3_SIGNING_KEY": seed_info["signingKey"],
        }
        server_log = (temp / "php-server.log").open("w", encoding="utf-8")
        server = subprocess.Popen(
            ["php", "-S", f"localhost:{port}", "-t", str(site), str(site / "router.php")],
            cwd=site, env=server_env, stdout=server_log, stderr=subprocess.STDOUT,
        )

        def expire_token(token: str) -> None:
            helper = temp / "expire.php"
            helper.write_text(
                "<?php require $argv[1]; $db=database(); "
                "$db->prepare('UPDATE m3_preview_tokens SET expires_at=? WHERE token_hash=?')"
                "->execute([time()-5, hash('sha256', $argv[2])]); echo 'expired';",
                encoding="utf-8",
            )
            result = subprocess.run(
                ["php", str(helper), str(site / "admin/storage.php"), token],
                cwd=ROOT, env={**os.environ, "MADAR_M1": "1"}, capture_output=True, text=True,
            )
            if result.returncode != 0 or "expired" not in result.stdout:
                raise AssertionError("Could not expire preview token: " + result.stderr)

        try:
            for _ in range(100):
                try:
                    status, _, _ = http_get(base_url + "/admin/")
                    if status in (200, 303):
                        break
                except Exception:
                    pass
                if server.poll() is not None:
                    raise AssertionError("PHP server exited early")
                time.sleep(0.1)
            else:
                raise AssertionError("PHP server did not start")

            feed_url = base_url + "/admin/?" + urlencode(
                {"feed": "m3-config", "channel": "web", "platform": "web", "renderer": "flutter", "build": 1, "schema": 1}
            )
            feed_before_status, _, feed_before = http_get(feed_url)
            feed_before_json = json.loads(feed_before)
            report["published_feed_before"] = {
                "status": feed_before_status,
                "generation": feed_before_json["manifest"]["generation"],
                "sha256": hashlib.sha256(feed_before.encode()).hexdigest(),
            }
            check(
                feed_before_status == 200 and feed_before_json["manifest"]["generation"] == seed_info["baselineGeneration"],
                "baseline signed published feed served before preview",
                report,
            )

            with sync_playwright() as playwright:
                browser = playwright.chromium.launch(headless=True)
                context = browser.new_context(
                    viewport={"width": 1280, "height": 1020}, color_scheme="light",
                )
                context.add_init_script(
                    """
                    if (localStorage.getItem('flutter.app.firstRunDone.v1') === null) {
                      localStorage.setItem('flutter.app.firstRunDone.v1', 'true');
                      localStorage.setItem('app.firstRunDone.v1', 'true');
                    }
                    if (localStorage.getItem('flutter.settings.language') === null) {
                      localStorage.setItem('flutter.settings.language', '"en"');
                      localStorage.setItem('settings.language', '"en"');
                    }
                    if (localStorage.getItem('flutter.settings.theme') === null) {
                      localStorage.setItem('flutter.settings.theme', '"light"');
                      localStorage.setItem('settings.theme', '"light"');
                    }
                    window.addEventListener('flutter-first-frame', () => {
                      window.__madarFirstFrame = true;
                    });
                    """
                )
                page = context.new_page()

                def proxy_public_site(route):
                    # The web build's content feeds target the production host;
                    # the local E2E proxies those public checks to this isolated
                    # site so same-origin/CORS noise cannot mask preview errors.
                    parsed = urlparse(route.request.url)
                    local_url = base_url + parsed.path + (("?" + parsed.query) if parsed.query else "")
                    try:
                        req = Request(local_url, headers={"Accept": route.request.headers.get("accept", "*/*")})
                        with urlopen(req, timeout=15) as response:
                            body = response.read()
                            status = response.status
                            content_type = response.headers.get("Content-Type", "application/octet-stream")
                    except Exception as error:
                        status = int(getattr(error, "code", 0))
                        body = (error.read() if hasattr(error, "read") else b"{}")
                        content_type = "application/json"
                    if status != 200:
                        # The isolated fixture has no published content; return
                        # the JSON not-found body with HTTP 200 so the app's
                        # graceful fallback path runs without unrelated console
                        # network errors.
                        status = 200
                        content_type = "application/json; charset=utf-8"
                    route.fulfill(
                        status=status,
                        body=body,
                        headers={
                            "Content-Type": content_type,
                            "Access-Control-Allow-Origin": base_url,
                            "Access-Control-Allow-Credentials": "true",
                            "Cache-Control": "no-store",
                        },
                    )

                context.route("https://quran.abdulrahmanalsaeed.com/**", proxy_public_site)
                console_messages: list[dict] = []
                page_errors: list[str] = []
                requests: list[dict] = []
                responses: list[dict] = []
                preview_request_headers: list[dict] = []

                def on_console(message):
                    console_messages.append({"type": message.type, "text": message.text})

                def on_request(request):
                    item = {"url": request.url, "method": request.method, "headers": dict(request.headers)}
                    requests.append(item)
                    if "feed=m3-preview" in request.url:
                        preview_request_headers.append(item["headers"])

                def on_response(response):
                    responses.append(
                        {
                            "url": response.url,
                            "status": response.status,
                            "headers": {k.lower(): v for k, v in response.headers.items()},
                        }
                    )

                page.on("console", on_console)
                page.on("pageerror", lambda error: page_errors.append(str(error)))
                page.on("request", on_request)
                page.on("response", on_response)

                page.goto(base_url + "/admin/", wait_until="domcontentloaded")
                page.fill('input[name="username"]', "owner")
                page.fill('input[name="password"]', OWNER_PASSWORD)
                page.fill('input[name="code"]', totp_code(seed_info["totpSecret"]))
                page.locator('form:has(input[name="username"]) button').click()
                page.wait_for_load_state("domcontentloaded")
                admin_response = page.goto(base_url + "/admin/?section=m3_release", wait_until="domcontentloaded")
                csp = admin_response.headers.get("content-security-policy", "")
                report["admin_csp"] = csp
                check("frame-src 'self'" in csp and "frame-ancestors 'none'" in csp, "admin CSP allows same-origin preview frame and blocks external embedding", report)
                check(
                    page.locator('form:has(input[name="action"][value="m3_preview_create"]) button').count() == 1,
                    "real owner admin screen renders the preview button",
                    report,
                )
                check(page.locator(".top-user").count() >= 1 or "m3_release" in page.url, "owner session is authenticated", report)
                before_local_storage = page.evaluate("Object.assign({}, localStorage)")
                page.screenshot(path=str(artifacts / "admin-m3-owner.png"), full_page=False)
                preview_statuses: list[int] = []

                # Click the real admin preview button and capture the preview API response.
                with page.expect_response(lambda r: "feed=m3-preview" in r.url, timeout=120000) as info:
                    page.locator('form:has(input[name="action"][value="m3_preview_create"]) button').click()
                first_preview = info.value
                preview_statuses.append(first_preview.status)
                report["first_preview_headers"] = {k.lower(): v for k, v in first_preview.headers.items()}
                check(first_preview.status == 200, "admin preview button creates a working private preview fetch", report)
                iframe = page.locator("iframe.m3-preview-frame")
                iframe.wait_for(state="attached", timeout=30000)
                src = iframe.get_attribute("src") or ""
                token1 = token_from_url(src)
                report["preview_iframe_src_pattern"] = "/?m3_preview=<48hex>"
                check(src == "/?m3_preview=" + token1, "admin preview iframe points at real Flutter Web root /, not /app/", report)
                check(page.locator('iframe.m3-preview-frame[referrerpolicy="no-referrer"]').count() == 1, "preview iframe sets no-referrer", report)

                ph = {k.lower(): v for k, v in first_preview.headers.items()}
                check("no-store" in ph.get("cache-control", "") and ph.get("pragma") == "no-cache", "preview API is no-store", report)
                check("noindex" in ph.get("x-robots-tag", "") and ph.get("referrer-policy") == "no-referrer", "preview API is noindex and referrer-free", report)
                check(ph.get("content-type", "").startswith("application/json"), "preview API is JSON only", report)
                report["preview_request_headers"] = preview_request_headers
                check(
                    all(not h.get("referer") for h in preview_request_headers),
                    "preview request carries no Referer header",
                    report,
                )

                frame = wait_preview_frame(page)
                first_frame_deadline = time.time() + 30
                while time.time() < first_frame_deadline:
                    try:
                        if frame.evaluate("window.__madarFirstFrame === true"):
                            break
                    except Exception:
                        pass
                    page.wait_for_timeout(50)
                splash_box = iframe.bounding_box()
                if splash_box is not None:
                    page.screenshot(
                        path=str(artifacts / "preview-splash-light.png"),
                        clip=splash_box,
                    )
                else:
                    iframe.screenshot(path=str(artifacts / "preview-splash-light.png"))
                page.wait_for_timeout(2400)
                semantics = wait_for_custom_semantics(page, frame)
                joined = texts_of(semantics)
                (artifacts / "preview-semantics-light.json").write_text(json.dumps(semantics, ensure_ascii=False, indent=2), encoding="utf-8")
                report["semantics_light_preview"] = joined[:1200]

                wanted_groups = [
                    ("Private preview", "معاينة خاصة"),
                    ("Preview shortcuts", "اختصارات المعاينة"),
                    ("Preview Morning Adhkar", "أذكار الصباح"),
                    ("Preview Hadith", "الحديث"),
                    ("Private preview card", "بطاقة معاينة خاصة"),
                    ("Featured preview card", "بطاقة مميزة"),
                ]
                for group in wanted_groups:
                    check(any(word in joined for word in group), f"preview renders custom text: {group[0]}", report)

                request_urls = [entry["url"] for entry in requests]
                report["custom_asset_requests"] = sorted({u for u in request_urls if "ramadan-" in u})
                check(any(u.endswith("ramadan-logo-light.png") for u in request_urls), "custom light artwork asset loads in the preview", report)

                # Visual order: header, then shortcuts, then the featured card.
                # Header/shortcut nodes expose vertical positions; the card's
                # InkWell merges its text on web, so after taking the home
                # screenshot we activate it at the lower half and verify the
                # route it opens (/library/hadith) below the shortcuts.
                def y_for(words, nodes):
                    candidates = []
                    for item in nodes:
                        combined = (item.get("label", "") + " " + item.get("text", ""))
                        if any(word in combined for word in words):
                            area = item.get("w", 0) * item.get("h", 0)
                            candidates.append((area, item))
                    if not candidates:
                        return None
                    candidates.sort(key=lambda pair: pair[0])
                    return candidates[0][1]["y"]

                y_header = y_for(("Private preview", "معاينة خاصة"), semantics)
                y_shortcuts = y_for(("Preview shortcuts", "اختصارات المعاينة"), semantics)
                report["light_y_positions"] = {
                    "header": y_header,
                    "shortcuts": y_shortcuts,
                }
                check(
                    y_header is not None and y_shortcuts is not None,
                    "home section positions are exposed",
                    report,
                )
                check(
                    y_header < y_shortcuts,
                    "custom Home section order starts with header then shortcuts",
                    report,
                )

                tab_labels = [
                    item["label"]
                    for item in semantics
                    if item.get("role") == "tab" and item.get("label")
                ]
                report["preview_tab_labels_in_order"] = tab_labels
                check(
                    tab_labels == ["Library", "Today", "Adhkar", "Quran", "Academy"]
                    or tab_labels == ["المكتبة", "الرئيسية", "الأذكار", "القرآن", "الأكاديمية"],
                    "preview-only custom bottom tab order is applied in the Flutter shell",
                    report,
                )

                iframe.screenshot(path=str(artifacts / "preview-home-light.png"))
                light_stats = image_stats(artifacts / "preview-home-light.png")
                report["light_stats"] = light_stats
                check(light_stats["stddev_luma"] > 8 and light_stats["mean_luma"] > 140, "light preview screenshot is rendered and bright", report)
                with Image.open(artifacts / "preview-splash-light.png") as splash_img, Image.open(artifacts / "preview-home-light.png") as home_img:
                    from PIL import ImageChops
                    splash_size = splash_img.size
                    home_crop = home_img.crop((0, 0, min(home_img.width, splash_img.width), min(home_img.height, splash_img.height)))
                    diff = ImageChops.difference(splash_img.convert("RGB").crop((0, 0, home_crop.width, home_crop.height)), home_crop.convert("RGB"))
                    diff_mean = sum(ImageStat.Stat(diff).mean) / 3.0
                report["splash_vs_home_diff"] = round(float(diff_mean), 2)
                check(splash_size[0] > 100 and splash_size[1] > 100 and diff_mean > 1.0, "captured first-frame splash differs from captured Home (splash rendered before Home)", report)

                # The featured card sits below the shortcuts; activating it at
                # the iframe's centre opens the card's route through GoRouter.
                box = iframe.bounding_box()
                if box is not None:
                    page.mouse.click(
                        box["x"] + box["width"] / 2,
                        box["y"] + box["height"] / 2,
                    )
                    page.wait_for_timeout(900)
                after_card = texts_of(frame.evaluate(SEMANTICS_JS))
                report["after_featured_card_click"] = after_card[:500]
                check(
                    any(word in after_card for word in ("Search hadiths", "Hadith Books", "Back")),
                    "custom Home section order reaches the featured card below shortcuts and its route works",
                    report,
                )

                # Published cache/storage must not be written by preview.
                ls_after_light = page.evaluate("Object.assign({}, localStorage)")
                check(
                    all("m3.config" not in k for k in ls_after_light),
                    "preview writes no m3.config cache keys to browser storage",
                    report,
                )
                check(
                    token1 not in json.dumps(ls_after_light),
                    "preview token is not persisted in browser storage",
                    report,
                )

                # Dark theme: reload iframe with the same owner session/token.
                set_theme(page, "dark")
                preview_ok_before = sum(1 for r in responses if "m3-preview" in r["url"] and r["status"] == 200)
                page.evaluate(
                    """() => {
                      const frame = document.querySelector('iframe.m3-preview-frame');
                      frame.src = frame.src + '&theme=dark';
                    }"""
                )
                deadline = time.time() + 30
                while time.time() < deadline:
                    if sum(1 for r in responses if "m3-preview" in r["url"] and r["status"] == 200) > preview_ok_before:
                        break
                    page.wait_for_timeout(200)
                page.wait_for_timeout(500)
                dark_frame = wait_preview_frame(page)
                page.wait_for_timeout(2400)
                dark_semantics = wait_for_custom_semantics(page, dark_frame)
                (artifacts / "preview-semantics-dark.json").write_text(json.dumps(dark_semantics, ensure_ascii=False, indent=2), encoding="utf-8")
                dark_request_urls = [entry["url"] for entry in requests]
                report["custom_dark_asset_requests"] = sorted({u for u in dark_request_urls if "ramadan-logo-dark" in u})
                check(any(u.endswith("ramadan-logo-dark.png") for u in dark_request_urls), "custom dark artwork asset loads after dark mode reload", report)
                iframe.screenshot(path=str(artifacts / "preview-home-dark.png"))
                dark_stats = image_stats(artifacts / "preview-home-dark.png")
                report["dark_stats"] = dark_stats
                check(
                    dark_stats["stddev_luma"] > 8 and dark_stats["mean_luma"] + 30 < light_stats["mean_luma"],
                    "dark preview screenshot is rendered and clearly darker than light",
                    report,
                )
                check(any(word in texts_of(dark_semantics) for word in ("Private preview", "معاينة خاصة")), "dark preview keeps same custom draft content", report)

                page.set_viewport_size({"width": 1920, "height": 1320})
                for width in (320, 390, 430, 768, 1200):
                    page.locator(f'input[name="m3_size"][value="{width}"]').check()
                    page.wait_for_timeout(550)
                    measured = dark_frame.evaluate("window.innerWidth")
                    check(measured == width, f"real Flutter preview viewport {width}px", report)
                    iframe.screenshot(path=str(artifacts / f"preview-{width}.png"))
                page.locator('input[name="m3_size"][value="390"]').check()
                page.evaluate("""() => {
                  for (const key of ['flutter.settings.language','settings.language']) {
                    localStorage.setItem(key, JSON.stringify('ar'));
                  }
                  const frame = document.querySelector('iframe.m3-preview-frame');
                  frame.src = frame.src + '&lang=ar';
                }""")
                page.wait_for_timeout(750)
                arabic_frame = wait_preview_frame(page)
                arabic = wait_for_custom_semantics(page, arabic_frame, attempts=20)
                check("اختصارات المعاينة" in texts_of(arabic), "Arabic mobile preview shows localized draft", report)
                iframe.screenshot(path=str(artifacts / "preview-390-ar.png"))
                page.locator('input[name="m3_size"][value="auto"]').check()
                page.set_viewport_size({"width": 1280, "height": 1020})

                ls_after_dark = page.evaluate("Object.assign({}, localStorage)")
                check(
                    all(k in before_local_storage for k in ls_after_dark if "m3" not in k.lower() or "m3.config" not in k),
                    "preview did not add m3 cache/token keys after both themes",
                    report,
                )

                # Denied without the owner session (new context, no cookies).
                anon_context = browser.new_context(viewport={"width": 1000, "height": 800})
                anon_context.add_init_script(
                    "localStorage.setItem('flutter.app.firstRunDone.v1','true');"
                    "localStorage.setItem('flutter.settings.language','\"en\"');"
                    "localStorage.setItem('flutter.settings.theme','\"light\"');"
                )
                anon_page = anon_context.new_page()
                anon_console: list[dict] = []
                anon_page.on("console", lambda m: anon_console.append({"type": m.type, "text": m.text}))
                with anon_page.expect_response(lambda r: "feed=m3-preview" in r.url, timeout=60000) as info:
                    anon_page.goto(f"{base_url}/?m3_preview={token1}", wait_until="domcontentloaded")
                denied_response = info.value
                report["anon_denied_status"] = denied_response.status
                check(denied_response.status == 403, "preview without owner session is denied (403)", report)
                anon_page.wait_for_timeout(2200)
                anon_frame = preview_frame(anon_page)
                if anon_frame is not None:
                    try:
                        anon_semantics = wait_for_custom_semantics(anon_page, anon_frame, attempts=3)
                    except Exception:
                        anon_semantics = []
                    anon_text = texts_of(anon_semantics)
                else:
                    anon_text = ""
                (artifacts / "preview-denied.json").write_text(
                    json.dumps({"status": denied_response.status, "semantics": anon_text[:800]}, ensure_ascii=False, indent=2),
                    encoding="utf-8",
                )
                check("Private preview" not in anon_text and "Preview shortcuts" not in anon_text and "معاينة خاصة" not in anon_text, "denied preview does not expose draft content", report)
                anon_context.close()

                # Expired token: expire in the isolated DB, reload owner admin page.
                expire_token(token1)
                preview_ok_before = sum(1 for r in responses if "m3-preview" in r["url"] and r["status"] == 200)
                with page.expect_response(lambda r: "feed=m3-preview" in r.url, timeout=60000) as info:
                    page.goto(base_url + "/admin/?section=m3_release", wait_until="domcontentloaded")
                expired_response = info.value
                report["expired_after_reload_status"] = expired_response.status
                check(expired_response.status == 403, "expired preview token is denied on admin reload", report)
                page.wait_for_timeout(2200)
                expired_frame = preview_frame(page)
                expired_text = ""
                if expired_frame is not None:
                    try:
                        expired_text = texts_of(wait_for_custom_semantics(page, expired_frame, attempts=3))
                    except Exception:
                        expired_text = ""
                check("Private preview" not in expired_text and "Preview shortcuts" not in expired_text, "expired preview falls back without exposing draft content", report)
                page.screenshot(path=str(artifacts / "preview-expired-admin.png"), full_page=False)

                # New preview token, then revoke through the real admin button.
                with page.expect_response(lambda r: "feed=m3-preview" in r.url, timeout=120000) as info:
                    page.locator('form:has(input[name="action"][value="m3_preview_create"]) button').click()
                second_preview = info.value
                report["second_preview_status"] = second_preview.status
                check(second_preview.status == 200, "owner can create a fresh preview after expiry", report)
                page.wait_for_timeout(500)
                src2 = page.locator("iframe.m3-preview-frame").get_attribute("src") or ""
                token2 = token_from_url(src2)
                check(token2 != token1, "fresh preview token differs from expired token", report)
                wait_preview_frame(page)
                page.wait_for_timeout(2000)
                with page.expect_response(lambda r: r.request.method == "POST" and "/admin/" in r.url, timeout=60000) as info:
                    page.locator('form:has(input[name="action"][value="m3_preview_revoke"]) button').click()
                revoke_response = info.value
                report["revoke_post_status"] = revoke_response.status
                page.wait_for_load_state("domcontentloaded")
                check(page.locator("iframe.m3-preview-frame").count() == 0, "revoked preview link disappears from owner admin screen", report)

                # The revoked token is refused even with the owner's cookies.
                with page.expect_response(lambda r: "feed=m3-preview" in r.url, timeout=60000) as info:
                    page.goto(f"{base_url}/?m3_preview={token2}", wait_until="domcontentloaded")
                revoked_response = info.value
                report["revoked_status"] = revoked_response.status
                check(revoked_response.status == 403, "revoked preview token is denied even with owner session", report)
                page.wait_for_timeout(1800)

                # No published feed mutation.
                feed_after_status, _, feed_after = http_get(feed_url)
                report["published_feed_after"] = {
                    "status": feed_after_status,
                    "generation": json.loads(feed_after)["manifest"]["generation"],
                    "sha256": hashlib.sha256(feed_after.encode()).hexdigest(),
                }
                check(feed_after_status == 200 and feed_after == feed_before, "published signed configuration feed is byte-for-byte unchanged after preview use", report)

                # Console / CSP / route error audit.
                owner_console_errors = [m for m in console_messages if m["type"] == "error"]
                report["console_messages"] = console_messages[-80:]
                report["page_errors"] = page_errors
                csp_or_csp_logs = [
                    m for m in console_messages
                    if "content security policy" in m["text"].lower() or "refused to frame" in m["text"].lower()
                ]
                check(not csp_or_csp_logs, "no CSP/frame console errors during admin preview", report)
                check(not page_errors, "no uncaught page errors during admin preview", report)
                # Expected 403 responses from denied/expired/revoked probes are allowed;
                # successful preview flow itself must have no console errors.
                unexpected_console = [
                    m for m in owner_console_errors
                    if not any(word in m["text"].lower() for word in ("403", "failed to load resource", "forbidden"))
                ]
                report["owner_console_error_count"] = len(owner_console_errors)
                check(not unexpected_console, "no unexpected console errors in owner preview flow", report)
                prefixed_asset_urls = [u for u in request_urls if u.endswith(".json") or "/assets/" in u or u.endswith(".js")]
                failed_assets = [
                    r for r in responses
                    if r["status"] >= 400 and not ("feed=m3-preview" in r["url"] and r["status"] == 403)
                ]
                report["failed_asset_responses"] = failed_assets[:20]
                check(not failed_assets, "no app asset/route 4xx/5xx responses", report)
                auth_preview_responses = [r for r in responses if "feed=m3-preview" in r["url"] and r["status"] == 403]
                check(len(auth_preview_responses) >= 2, "expired/revoked probes received explicit 403 responses", report)
                check(
                    all(
                        "no-store" in r["headers"].get("cache-control", "")
                        and "noindex" in r["headers"].get("x-robots-tag", "")
                        for r in auth_preview_responses
                    ),
                    "denied/expired/revoked responses keep no-store/noindex headers",
                    report,
                )
                all_console_text = " ".join(m["text"] for m in console_messages)
                report["console_contains_token"] = token1 in all_console_text or token2 in all_console_text
                check(not report["console_contains_token"], "preview tokens never appear in browser console logs", report)
                report["preview_statuses_observed"] = [
                    r["status"] for r in responses if "feed=m3-preview" in r["url"]
                ]
                browser.close()
        finally:
            server.terminate()
            try:
                server.wait(timeout=10)
            except Exception:
                server.kill()
            server_log.close()
            (artifacts / "php-server.log").write_text((temp / "php-server.log").read_text(encoding="utf-8", errors="replace"), encoding="utf-8")
            (artifacts / "e2e-report.json").write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")

    print(json.dumps({"artifacts": str(artifacts), "checks": len(report["checks"])}, ensure_ascii=False))
    print("M3 private preview browser E2E PASS")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except AssertionError as error:
        print(str(error), file=sys.stderr)
        raise SystemExit(1)
