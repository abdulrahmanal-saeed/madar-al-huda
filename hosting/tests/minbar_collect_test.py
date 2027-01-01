import sys
import unittest
from pathlib import Path
from datetime import date, timedelta
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'tools'))
from minbar_collect import discover, extract, collect, HEADINGS, ROOT

BODY = '<p>بداية <b>نص</b> تجريبي</p><p>' + 'اختبار ' * 40 + '</p>'
EG = '<a href="/friday-sermon/post/33/11/guide">زاد الأئمة</a><a href="/friday-sermon/post/33/12/title">خطبة الجمعة: مثال</a>'
AE = '<a href="/friday-khutba-details/"></a><a href="/friday-khutba-details/389"></a>'
FRIDAY = date.today() - timedelta(days=(date.today().weekday()-4)%7)


def eg_page():
    return ('<main><time>الجمعة '+FRIDAY.strftime('%d-%m-%Y')+'م</time><h1>خطبة الجمعة: اختبار</h1>'
            '<div class="sub-article__details__content--container">'+
            ''.join('<div><h2>'+h+'</h2><div class="sub-article__details__content--content">'+BODY+'</div></div>'
                    for h in HEADINGS)+'</div></main>')


class CollectorTest(unittest.TestCase):
    def test_egypt(self):
        html = eg_page().replace(FRIDAY.strftime('%d-%m-%Y'),'٢٥-١٢-٢٠٢٦')
        url, = discover('eg',EG+EG)
        self.assertTrue(url.endswith('/12/title'))
        r = extract('eg',url,html)
        self.assertEqual((r['title'],r['friday']), ('اختبار','2026-12-25'))
        self.assertIn('بداية نص تجريبي\n\n',r['second_part'])
        with self.assertRaises(ValueError):
            extract('eg',url,html.replace('خطبة الجمعة','دليل زاد الأئمة'))

    def test_egypt_current_sermon(self):
        card = ('<div class="sermon-card__date-with-label"><div class="details__pages-date">'
                '<span>الجمعة ٢٣ رجب ١٤٤٨هـ ٠١-٠١-٢٠٢٧م</span></div></div>')
        html = eg_page().replace('<time>', card + '<time>')
        url, = discover('eg', EG)
        self.assertEqual(extract('eg', url, html)['friday'], '2027-01-01')
        page = html[:html.index('<time>')] + html[html.index('</time>')+7:]
        self.assertEqual(extract('eg', url, page)['friday'], '2027-01-01')
        for invalid in ['', '٠٢-٠١-٢٠٢٧', '٠١-٠١-٢٠٢٧ ٠٨-٠١-٢٠٢٧']:
            with self.assertRaises(ValueError):
                extract('eg', url, page.replace('٠١-٠١-٢٠٢٧', invalid))

    def test_emirates(self):
        url, = discover('ae',AE)
        html = ('<main><h1>مثال</h1><span>18 ديسمبر 2026</span><div class="khutba"><div><div lang="ar">'
                '<h3>الخطبة الأولى:</h3>'+BODY+'<p>الخطبة الثانية :</p>'+BODY+'</div></div></div></main>')
        self.assertEqual(extract('ae',url,html)['friday'],'2026-12-18')
        for malformed in [html.replace('الثانية','الأولى'),html.replace('18','19'),html.replace(BODY,'')]:
            with self.assertRaises(ValueError):
                extract('ae',url,malformed)
        with self.assertRaises(ValueError):
            discover('ae',AE.replace('href="/','href="https://example.org/'))

    def test_partial(self):
        archive = EG+EG.replace('12/title','13/other')
        def read(url, listing):
            if listing:
                return archive
            return eg_page() if url.endswith('title') else '<main/>'
        result = collect('eg',read)
        self.assertEqual(len(result['records']),1)
        self.assertEqual(result['errors'],['format'])
        self.assertEqual(collect('ae',lambda *_:'')['errors'],['archive'])
