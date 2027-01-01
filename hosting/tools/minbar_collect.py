"""Collect public Friday texts only. No database or deployment credentials."""
import argparse
import json
import re
import sys
from datetime import date, timedelta
from pathlib import Path
from urllib.parse import urljoin, urlsplit

from bs4 import BeautifulSoup

ROOT = {'eg': 'https://awkafonline.gov.eg', 'ae': 'https://www.awqaf.gov.ae'}
ARCHIVE = {'eg': '/friday-sermon', 'ae': '/khutba-archive'}
PATH = {'eg': r'/friday-sermon/post/[0-9]+/[0-9]+/[^/?#]+', 'ae': r'/friday-khutba-details/[0-9]+'}
MONTHS = 'يناير فبراير مارس أبريل مايو يونيو يوليو أغسطس سبتمبر أكتوبر نوفمبر ديسمبر'.split()
HEADINGS = ('الخطبة الأولى', 'الخطبة الثانية')


def clean(value):
    return ' '.join(value.split())


def paragraph_text(node):
    for el in node.select('script,style,noscript,[hidden]'):
        el.decompose()
    for el in node.select('br,p,li,h3,h4,h5,h6,div'):
        el.insert_before('\u2029')
        el.insert_after('\u2029')
    return '\n\n'.join(filter(None, (clean(p) for p in node.get_text().split('\u2029'))))


def discover(source, html):
    matches = []
    for el in BeautifulSoup(html, 'html.parser').select('a[href]'):
        if source == 'eg' and not clean(el.get_text()).startswith('خطبة الجمعة'):
            continue
        url = urljoin(ROOT[source], el['href'])
        if url.startswith(ROOT[source] + '/') and re.fullmatch(PATH[source], urlsplit(url).path):
            matches.append(urlsplit(url).path)
    paths = list(dict.fromkeys(matches))
    if not paths:
        raise ValueError('archive')
    return [ROOT[source] + path for path in paths[:2]]


def extract(source, url, html):
    main = BeautifulSoup(html, 'html.parser').select_one('main')
    if not main or not main.h1:
        raise ValueError('missing heading')
    title = clean(main.h1.get_text())
    if source == 'eg':
        if not title.startswith('خطبة الجمعة') or 'زاد الأئمة' in title:
            raise ValueError('guide')
        title = title.removeprefix('خطبة الجمعة').lstrip(' :ـ-')
        # The current Friday card uses a span instead of the archive's time tag.
        stamps = main.select('.sermon-card__date-with-label .details__pages-date')
        if not stamps:
            stamps = main.select('time')
        dates = {
            tuple(map(int, match))
            for stamp in stamps
            for match in re.findall(r'(?<!\d)(\d{1,2})\s*-\s*(\d{1,2})\s*-\s*(\d{4})(?!\d)',
                                    stamp.get_text(' ', strip=True))
        }
        if len(dates) != 1:
            raise ValueError('ambiguous or missing sermon date')
        day, month, year = dates.pop()
        parts = []
        for block in main.select('.sub-article__details__content--container > div'):
            if block.h2 and clean(block.h2.get_text()).rstrip(' :') in HEADINGS:
                if len(parts) >= 2 or clean(block.h2.get_text()).rstrip(' :') != HEADINGS[len(parts)]:
                    raise ValueError('sequence')
                parts.append(paragraph_text(block.select_one('.sub-article__details__content--content')))
    else:
        day, month, year = re.search(r'(\d{1,2})\s+(\w+)\s+(\d{4})', main.get_text(' ', strip=True)).groups()
        day, month, year = int(day), MONTHS.index(month) + 1, int(year)
        body = paragraph_text(main.select_one('.khutba > div:last-child > div[lang^="ar"]'))
        segments = re.split(r'(?m)^(?:الخطبة الأولى|الخطبة الثانية)[ \t]*:?[\t ]*$', body)
        if len(segments) != 3 or segments[0].strip() or not body.startswith(HEADINGS[0]) or HEADINGS[1] not in body:
            raise ValueError('parts')
        parts = [part.strip() for part in segments[1:]]
    friday = date(year, month, day)
    if (friday.weekday() != 4 or not title or len(parts) != 2 or
            any(len(re.findall('[ء-ي]', p)) < 100 or '�' in p for p in parts)):
        raise ValueError('incomplete')
    return dict(source=source, url=url, title=title, friday=friday.isoformat(),
                first_part=parts[0], second_part=parts[1])


def collect(source, read):
    result = {'records': [], 'errors': []}
    try:
        urls = discover(source, read(ROOT[source] + ARCHIVE[source], True))
    except Exception:
        result['errors'].append('archive')
        return result
    for url in urls:
        try:
            html = read(url, False)
        except Exception:
            result['errors'].append('download')
            continue
        try:
            item = extract(source, url, html)
            if not date.today()-timedelta(days=21) <= date.fromisoformat(item['friday']) <= date.today()+timedelta(days=7):
                raise ValueError('date')
            result['records'].append(item)
        except (ValueError, AttributeError, IndexError):
            result['errors'].append('format')
    return result


def egypt(url, listing):
    import requests
    from requests.adapters import HTTPAdapter
    from urllib3.util.retry import Retry
    with requests.Session() as session:
        session.mount('https://', HTTPAdapter(max_retries=Retry(
            total=2, backoff_factor=1, status_forcelist=(502, 503, 504),
            respect_retry_after_header=False)))
        try:
            response = session.get(url, timeout=(12, 30), allow_redirects=False)
        except requests.RequestException as exc:
            print('Egypt request failed', type(exc).__name__, file=sys.stderr)
            raise
    print('Egypt archive' if listing else 'Egypt detail', response.status_code,
          response.headers.get('Content-Type', '')[:60], len(response.content), file=sys.stderr)
    if response.status_code != 200:
        raise ValueError('download')
    return response.content.decode('utf-8')


def emirates(channel):
    from playwright.sync_api import sync_playwright
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=channel)
        page = browser.new_page(locale='ar', service_workers='block')
        page.route('**/*', lambda r: r.abort() if r.request.resource_type in
                   ('media','image','font') else r.continue_())

        def read(url, listing):
            page.goto(url, wait_until='domcontentloaded', timeout=45000)
            if listing:
                page.wait_for_function("Array.from(document.links).some(a => /^[/]friday-khutba-details[/][0-9]+$/.test(a.pathname))")
            else:
                page.locator('.khutba div[lang^="ar"]').first.wait_for(state='attached')
            if urlsplit(page.url).netloc != urlsplit(url).netloc or urlsplit(page.url).path != urlsplit(url).path:
                raise ValueError('redirect')
            return page.content()

        return collect('ae', read)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('output', type=Path)
    parser.add_argument('--channel', default=None)
    parser.add_argument('--sources', nargs='*', default=['eg','ae'], choices=ROOT)
    args = parser.parse_args()
    results = {}
    for key in args.sources:
        try:
            results[key] = collect('eg', egypt) if key == 'eg' else emirates(args.channel)
        except Exception:
            results[key] = {'records': [], 'errors': ['archive']}
        print(key, [r['friday'] for r in results[key]['records']], results[key]['errors'], file=sys.stderr)
    args.output.write_text(json.dumps(results, ensure_ascii=False), encoding='utf-8')
