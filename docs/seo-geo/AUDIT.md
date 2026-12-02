# Phase 0 audit

## Confirmed in the repository

Reviewed main at fe51482bab5b8407ea4175e5d0a0f38ed9cbabc5 on 2026-12-03. Hadith Phase 06 (#160) landed since the brief's baseline. The [AI bridge](../../AI_BRIDGE/README.md) requires scoped branches, test evidence and human scholarly review for content work. The open-PR list contained 17 entries. The nearest were #141 (draft importer) and #143 and #153 (tracker/log changes). Keep import work separate and add new tracker entries without editing theirs. Review #29–38 before touching their stacked mobile previews.

- Flutter builds with base href / into /web-app/. Root Apache preserves server-managed prefixes and real files, serves Flutter assets, then falls back to Flutter. The landing page stages at /download/. Android shared links fall back to /app/.
- PHP serves admin, public projections, APK releases and privacy. The deployed SQLite, private media, admin secrets, session files and backups live outside the document root. Dashboard mutations have role and CSRF checks.
- Fiqh HTML includes localized metadata, canonical and alternate links, sources and a sitemap. Verify independently eligible language pairs before migrating. Article HTML uses published share-enabled records with title and H1 and lacks comprehensive metadata. Its URLs are query-based.
- No root robots or sitemap handler exists. Admin login declares HTML noindex/nofollow. The fiqh feed emits X-Robots-Tag noindex. Audit other public API responses without changing payload contracts.
- Supabase proxies Quran Foundation with server-held credentials and a service-role-only quota function on a private RLS-enabled table. Flutter supports optional Supabase Google sign-in. Initial web work has no Supabase dependency. Live grants, sign-in settings and credentials remain unverified.
- Hostinger workflows share a concurrency group. Flutter backs up its build and Apache file and updates a marked block. Admin stages code, backs up files and SQLite, and has smoke checks and rollback. Matching merges to main trigger deployment.

| Surface | Existing authority | Public web prerequisite |
|---|---|---|
| Adhkar, duas, Hisn, Names, lessons and custom sections | App assets, library draft/published snapshots, revisions and media helpers | Allowlist individual eligible records and verify web rights, attribution and language approval. |
| Articles | Article validator, library publishing and share projection | Keep current shares. Verify web rights and references before new canonicals. |
| Fiqh | Fiqh revisions, review events, activation and public projection | Preserve activation and approved published revision. Reuse four-school and source presentation. |
| Hadith | Explicit approvals, publication, protected fields, feeds/packages and withdrawal | App/offline rights require separate web clearance. See [hadith register](../hadith/SOURCES_AND_LICENSES.md). |
| Episodes and recordings | Episode text draft/published pair, published library/media or hosted catalog | Check text and streaming rights separately. Use transcript markup only for actual approved transcripts. |
| Quran, tafsir, recitations | Pinned Tanzil and Quran Foundation Edge Function resources | Preserve Quran bytes, required notice and attribution. Clear every translation, tafsir and recording. |
| Prayer times | Flutter calculation, city presets and source fixtures | Verify UAE/Egypt against current authorities. Expose date, timezone and method. |

Use the [source register](../CONTENT_SOURCES.md) and [governance policy](../CONTENT_GOVERNANCE.md). An approved revision must record the actual review before public review claims.

## Anonymous production checks

| URL or family | Observed 2026-12-03 |
|---|---|
| HTTP homepage | 301 to HTTPS |
| HTTPS homepage, /home, /quran/read, /library/fiqh | 200 Flutter HTML |
| /ar/, /en/, /robots.txt, /sitemap.xml and a fresh unmatched root path | 200 generic Flutter HTML with no canonical. Robots and sitemap have incorrect representations. |
| /app/ and shared Quran verse | 200 separate shared-link HTML. The verse page declares noindex. |
| /admin/ | 200 login HTML with no-store |
| /admin/fiqh/ and /admin/articles/ | 404. Actual public paths differ. |
| /admin/fiqh/ar/ and /admin/fiqh/en/ | 200 server-rendered HTML |
| /admin/fiqh/sitemap.xml | 200 XML with no-cache |
| Library manifest, fiqh, articles, hadith manifest, episode-texts, dev updates and hosted stories catalog | 200 JSON. Fiqh feed includes X-Robots-Tag noindex. |
| /download/, /privacy/, /.well-known/assetlinks.json | 200, with JSON for Asset Links |

The Flutter shell responded with Cache-Control no-cache and ETag. Direct Google and Bing domain probes returned no interpretable result cards. Index coverage remains unknown. Lighthouse 13.7.0 on the live homepage received HTTP 403 in headless Edge. The unauthenticated PageSpeed API returned quota exceeded. Production lab and field performance remain unmeasured.

## Unverified before rollout

- Hostinger staging access, effective Apache/PHP and CDN behavior, live grants and authenticated operations.
- Web redistribution and editorial evidence for each proposed catalog or media asset.
- Search tools, actual citations, field Core Web Vitals, Android App Links and device behavior.
