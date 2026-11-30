# Hadith encyclopedia — release readiness

**Task:** `P05H-13` · **Status:** not released. Nothing here publishes anything. The release needs the human steps below.

## What is ready in code
- Offline repository, packages (SHA-256, resumable, atomic), search, learning and review, links between sections, dashboard and the 11 draft-only MCP tools.
- Several books with shared hadiths: links are never dropped by an import; removing a book removes only its links; the reader's own data is separate and survives (tests in `hadith_multibook_test.*`).
- Performance on host: 20,000 records install and search within bounds (app); 10,000 records in 3 books import, review and build in under 10 s (server). Numbers are in [QA_REPORT.md](QA_REPORT.md).
- Compatibility: older app builds keep `hadith.favorites.v1` and the online API; ids are never changed (see [MIGRATION.md](MIGRATION.md)).

## What blocks a release
| Blocker | Owner | Tracker |
|---|---|---|
| Scholarly and language review of the Forty (16 wordings to match with a printed edition; reference edition; cut-off takhrij) | reviewer | `P05H-04a`–`f` |
| An authorized, structured source and a reference edition for the five other books | owner | `P05H-04h`–`l` |
| Proof of HadeethEnc's approval kept privately; confirmation that it covers content files in a public repository | owner | `P05H-04g`, `P05H-01b` |
| Checks on a real device: airplane mode, notifications, RTL/LTR, light/dark, TalkBack, a real upgrade with favorites | owner / QA | `P05H-12a`–`f` |
| Web build check of the day generator | engineering | `P05H-12d` |
| Companions' stories link, links inside articles and lessons, reviewed quizzes | later | `P05H-11a`, `11b`, `10a` |

## Steps to release (all human)
1. The owner registers the source and imports the Forty drafts (see `docs/content/hadith/nawawi40/README.md`).
2. The reviewer reviews and publishes; the owner builds the package.
3. QA runs the device checklist in QA_REPORT.md.
4. Release notes below are finalised and approved, then the app is promoted through the usual channels. No Play or production publish is done by an assistant.

## Release notes (draft, not approved, not published)
**English.** Hadith encyclopedia: browse installed books offline, search Arabic and English without diacritics, follow your reading, memorize with spaced review, and see the hadith of the day. Books are downloaded from inside the app and updated without a new app version. Your favorites and progress stay on your device.

**العربية.** موسوعة الحديث: تصفّح الكتب المثبّتة دون إنترنت، وابحث بالعربية والإنجليزية دون تشكيل، وتابع قراءتك، واحفظ بالمراجعة المتباعدة، واطّلع على حديث اليوم. تُنزَّل الكتب من داخل التطبيق وتُحدَّث دون إصدار جديد. تبقى مفضلتك وتقدّمك على جهازك.

_No book is claimed in these notes: which books are offered depends on what has been reviewed and published._
