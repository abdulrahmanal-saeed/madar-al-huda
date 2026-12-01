# Hadith encyclopedia — release readiness

**Task:** `P05H-13` · **Status:** not released. Nothing here publishes anything. The release needs the human steps below.

## What is ready in code
- Offline repository, packages (SHA-256, resumable, atomic), search, learning and review, links between sections, dashboard and the 13 draft-only MCP tools ([ADMIN_MCP_HANDOFF](ADMIN_MCP_HANDOFF.md)).
- Several books with shared hadiths: links are never dropped by an import; removing a book removes only its links; the reader's own data is separate and survives (tests in `hadith_multibook_test.*`).
- Performance on host: 20,000 records install and search within bounds (app); 10,000 records in 3 books import, review and build in under 10 s (server). Numbers are in [QA_REPORT.md](QA_REPORT.md).
- Compatibility: older app builds keep `hadith.favorites.v1` and the online API; ids are never changed (see [MIGRATION.md](MIGRATION.md)).

## What blocks a release
| Blocker | Owner | Tracker |
|---|---|---|
| Scholarly and language review of the Forty (16 wordings to match with a printed edition; reference edition; cut-off takhrij) | reviewer | `P05H-04a`–`f` |
| Scholarly and language review of Riyad as-Salihin (1,892 drafts), its repeat candidates, the 35 HadeethEnc candidates, the numbers absent from the source | reviewer | `P05H-04h`, `04m`–`04o` |
| Written scope of the Riyad approval (public-repository question, English text, credit wording) and filing it privately | owner | `B-RS-1`, `P05H-04g` |
| HadeethEnc's approval kept privately; whether it covers content files in a public repository; the Forty files already in public history (backup, removal, history and visibility decisions) | owner | `P05H-04g`, `P05H-01b`, `P05H-14` |
| Umdat al-Ahkam: no authorized source (not among SunnahSource's 18 keys; asked of the vendor). Bulugh al-Maram and the other 14 new books: available from SunnahSource, import blocked until the approval is recorded (`SUNNAHSOURCE_TERMS_REF`) | owner | `P05H-04i`, `16a`, `16d`, `16f` |
| SunnahSource: scope of the approval (permanent storage, offline redistribution, translations, gradings, attribution); operator; why Ahmad has 1,374 records; 126 records without Arabic text | owner / vendor | `P05H-16a` |
| Riyad numbering (the encyclopedia's 457–855 are +1 against SunnahSource); 4 absent numbers and 17 English texts offered as candidates; 132 ambiguous sections; 14 unattached blocks | reviewer | `P05H-04h`, `16h` |
| The two editorial collections: the reviewer's choices, criteria, order and description | reviewer | `P05H-04k`, `04l` |
| Checks on a real device: airplane mode with the real package, notifications, RTL/LTR, light/dark, TalkBack, a real upgrade with favorites | owner / QA | `P05H-12a`, `12b`, `12c`, `12e` |
| Companions' stories link (needs a stable-id module), links inside articles and lessons, reviewed quizzes, cover upload | later | `P05H-11a`, `11b`, `11c`, `10a`, `15a` |

## Ready for content management
Code, tests, the isolated full-size import (48,033 hadiths in 17 books: import 35 s, unchanged re-import 33 s, 89 MB database) and the handoff ([ADMIN_MCP_HANDOFF](ADMIN_MCP_HANDOFF.md), [MERGE_PLAN](MERGE_PLAN.md)) are done. What remains is human: approvals, reviews and device checks.

## Steps to release (all human)
1. The owner registers the source and imports the Forty drafts (see `docs/content/hadith/nawawi40/README.md`).
2. The reviewer reviews and publishes; the owner builds the package.
3. QA runs the device checklist in QA_REPORT.md.
4. Release notes below are finalised and approved, then the app is promoted through the usual channels. No Play or production publish is done by an assistant.

## Release notes (draft, not approved, not published)
**English.** Hadith encyclopedia: browse installed books offline, search Arabic and English without diacritics, follow your reading, memorize with spaced review, and see the hadith of the day. Books are downloaded from inside the app and updated without a new app version. Your favorites and progress stay on your device.

**العربية.** موسوعة الحديث: تصفّح الكتب المثبّتة دون إنترنت، وابحث بالعربية والإنجليزية دون تشكيل، وتابع قراءتك، واحفظ بالمراجعة المتباعدة، واطّلع على حديث اليوم. تُنزَّل الكتب من داخل التطبيق وتُحدَّث دون إصدار جديد. تبقى مفضلتك وتقدّمك على جهازك.

_No book is claimed in these notes: which books are offered depends on what has been reviewed and published._
