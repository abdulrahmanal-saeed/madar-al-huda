# Route map

| Owner | Existing public families |
|---|---|
| Flutter | /, /home, /quran, /quran/{read,recitations,tafsir}, /worship, /worship/{prayer-times,qibla,adhkar,daily-reading,ramadan,tasbih,cairo-radio}, /worship/adhkar/{morning,listen,quran-duas,group/:id}, /library, /library/{hadith,fiqh,articles,names,lessons,prophet-stories,s/:id}, /learning aliases, /settings, /settings/{reminders,downloads,feedback}, /search, /memorize, /stats, /zakat. [Declared routes](../../apps/mobile/lib/core/routing/app_routes.dart) |
| Android/shared | /app/ and /app/… including query-based verse links, /.well-known/assetlinks.json and optional madar-al-huda://auth/callback |
| Files | Flutter assets via /web-app/, /madar-web/, real root paths and verification files |
| PHP HTML | /admin/fiqh/{ar,en}/ and localized slug pages, /admin/fiqh/sitemap.xml, /admin/?fiqh_page=…, /admin/?article=…&lang=…, /privacy/, /privacy/index.php, /admin/?privacy=1 and /download/ |
| API and media | /admin/?feed=… (library and modular transport, fiqh, articles, hadith, episode text, release and notification families), published media and APK routes, signed or token-checked APIs, /Prophet%20Stories/catalog.php and assets. [Dispatch](../../hosting/admin/index.php) |
| External | Supabase Quran Edge Function /functions/v1/quran/v1 and optional OAuth |

When activated, reserve /ar and /en and children, /robots.txt, /sitemap.xml and designated sitemap children ahead of Flutter fallback. Verify real asset and file ownership before activation. Unknown localized pages receive 404. Existing Flutter, admin, API, legacy, media, privacy and App Link contracts continue independently.

### Existing admin entry-point query routes

| Query family | Role |
|---|---|
| feed=library, library-manifest, library-part, content-news | App transport and updates |
| feed=fiqh, articles | Public publication projections |
| feed=hadith-manifest, hadith-package, hadith-books, hadith-daily-ids, hadith-book, hadith-entries, hadith-record, hadith-position, hadith-search | Public hadith clients and package transport |
| feed=episode-texts, episode-text | Published readable episode text |
| feed=updates, updates, apk | Release feed, public update notes and signed APK delivery |
| library_media | Published media access |
| article with lang, fiqh_page with fiqh_slug, privacy=1 | Legacy public HTML/XML dispatch |
| report, ci=release, mcp and /admin/mcp/… | Submission and separately authorized integration routes, always outside the public metadata layer |

The staged crawler routes are /robots.txt, /sitemap.xml and /sitemap-{feature}.{partition}.xml. The current hub partition is /sitemap-site.pages.xml. Keep child sitemaps at the site root so they can list both localized route trees. [Sitemap location rules](https://www.sitemaps.org/protocol.html#location)

Start with /ar/ and /en/. Later modules include quran, tafsir, recitations, adhkar, hisnul-muslim, duas, names-of-allah, hadith, fiqh, prophets, seerah, companions, prayer-times, articles, lessons, download, about, sources, editorial-policy, corrections and contact. Register actual eligible translations only.

Stage fiqh/article parity and test access, attribution and locales. Switch canonicals on approval, then add verified record-level redirects. An article HTML redirect must preserve article identity and steer clear of API routes.
