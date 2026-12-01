# Hadith sources and licences — المصادر والتراخيص

**Verified on:** 2026-11-30 · **Task:** `P05H-01` (extends `P03-01`) · **Parent register:** [../CONTENT_SOURCES.md](../CONTENT_SOURCES.md)

This register records what each source's own published terms say. It is **not** legal advice and **not** an approval to publish. Free availability online does not imply a licence to redistribute. No bulk download or scraping was performed while preparing this register.

## Status values
- **Approved** — the publisher's published terms allow republication under conditions we meet, and the publisher approved the use we requested in writing. Content is still subject to scholarly review before it is published in the app.
- **Conditional** — published terms allow republication under conditions we can meet, but written confirmation of the intended use is missing.
- **Blocked** — terms are missing or unclear. No data from this source is imported; the code paths stay generic.
- **Not evaluated** — not reviewed for this phase; do not import.

## Summary

| Source | Content | Status | Import allowed now |
|---|---|---|---|
| HadeethEnc (موسوعة الأحاديث النبوية) | Hadith text, translations, explanation, benefits, word meanings, grade, takhrij | **Approved** (2026-11-30, owner-reported written approval) | Yes: unmodified, with the publisher and version named, as drafts that need scholarly review before publication. |
| Riyad as-Salihin Encyclopedia (riyadh.islamenc.com) | Riyad as-Salihin text, chapters, explanation, guidance, benefits (Arabic and English) | **Approved** (2026-12-01, owner-reported; scope questions open) | Yes, extracted from the official site into private storage, as drafts needing review. |
| SunnahSource API (sunnahsource.org) | 18 collections (Arabic + English text, books, chapters, numbering; some gradings) | **Verified live; owner-approved for private download; terms unpublished** (2026-12-01) | Private storage, comparison and coverage reports only. **No import** until the vendor's written terms are recorded (`P05H-16a`). |
| Sunnah.com | Collections, numbering, English translations | **Not evaluated** (API needs a key and acceptance of terms; see `P03-01`; its terms page returned HTTP 403 from the build environment on 2026-11-30, so it could not be read) | No |
| الدرر السنية (dorar.net) | Gradings index, takhrij | **Not evaluated** (its pages returned HTTP 403 from the build environment on 2026-11-30) | No |
| المكتبة الشاملة (shamela.ws) | Classical books | **Not evaluated** | No |
| Printed / heritage editions (Bukhari, Muslim, Nawawi, Umdah, Bulugh) | Classical texts | **Not evaluated per edition** | No |

---

## HadeethEnc — موسوعة الأحاديث النبوية

| Field | Value |
|---|---|
| Official URL | https://hadeethenc.com/ar/ · https://hadeethenc.com/en/ |
| Rights holder | Not named as a legal entity on the site. The terms name **HadeethEnc.com** as publisher and source; footer: "HadeethEnc.com © 2026". |
| Content type | Arabic hadith text, translations (~70 languages), explanation (شرح), benefits (فوائد), word meanings (معاني الكلمات), grade (الدرجة), takhrij (التخريج), topic categories with numeric IDs. |
| Licence | Republication permitted under the publisher's published conditions (below). No named open licence. |
| Terms location | Modal "تنزيل محتوى الموسوعة" on the home page (no standalone URL; `/ar/home/terms` returns 404). |
| Official data files | Excel, CSV and SQLite exports per language, e.g. `https://hadeethenc.com/ar/browse/download/ar/csv`; PDF parts for ar/en/fr/es/id/ur/ru. Not downloaded for this register. |
| API | `https://hadeethenc.com/api/v1/` (categories/list, hadeeths/list, hadeeths/one), used by the current app. Developer docs are linked from the site footer; no separate API licence text was found. |
| Local storage | Approved in writing for the use requested (see «Written approval»). The published terms alone do not address storage. |
| Redistribution | Permitted under the conditions below. |
| Translation / modification | **Not permitted**: "عدم التعديل أو الإضافة أو الحذف على المحتوى" / "No modification, addition, or deletion of the content." |
| Data version | Official CSV notices: **Arabic 1.8.0, English 1.25.0** (recorded for adhkar in `docs/content/adhkar/`). The live API reports no version; packages must record the version of the export they came from. |
| Verified on | 2026-11-30 |
| Status | **Approved** — see «Written approval» |

### Written approval
- **What:** the project owner reported on 2026-11-30 that HadeethEnc's management replied by email approving the use that was requested.
- **Use requested and therefore covered:** storing HadeethEnc's content (Arabic text, translations, explanations, benefits, word meanings, grades and takhrij) on users' devices for offline reading, distributed as updatable data packages inside the free Madar Al-Huda app, without modification and with the publisher and version credited as the published conditions below require.
- **Still binding:** the seven published conditions below. The approval does not allow modifying the content, hiding the credit, adding advertising, or using it outside that app.
- **Evidence:** the email is held by the project owner and is **not in this repository**. Its date, sender and exact wording are not recorded here. The owner keeps the copy **outside the public repository** (tracked as `P05H-04g`) and records only its date, sender and scope here, without publishing its text. If it limits the scope (languages, versions, duration, or fields), this register and `docs/hadith/OFFLINE_PACKAGES.md` must be updated to match.
- **How the scope was matched:** against the use that blocker B-HE-1 asked for, as written above. The assistant that prepared this change did not see the email itself.
- **Official files used for the first collection:** Arabic `v1.8.0` (updated 2026-10-14 00:00:55, SHA-256 `81d58b15f67efe56a8e12dd274953019ad643e13b28500978c33bd6ecdcfed74`) and English `v1.25.0` (updated 2026-05-10 17:43:35, SHA-256 `a65e73317685f69cee26e56d2376516e375557b2e48a1d109a7eff5a6f07f48a`), from `https://hadeethenc.com/{ar,en}/browse/download/{ar,en}/csv`. The publisher's version header in each file is kept in the import record's `sourceVersion`.

### Published conditions (quoted)
Arabic: «يتاح تنزيل محتوى الترجمات وإعادة نشره، بالشروط والضوابط التالية» — English: "Contents of the translations can be downloaded and republished under the following terms":

1. «عدم التعديل أو الإضافة أو الحذف على المحتوى.» — No modification, addition, or deletion of the content.
2. «الإشارة بوضوح للناشر وللمصدر (HadeethEnc.com).» — Clearly refer to the publisher and source (HadeethEnc.com).
3. «ذكر رقم الإصدار عند إعادة نشر الترجمة.» — Mention the version number when republishing the translation.
4. «إبقاء معلومات نسخة الترجمة الموجودة داخل المستند.» — Keep the translation version information inside the document.
5. «إفادة المصدر (HadeethEnc.com) بأي ملاحظة على الترجمة.» — Notify the source of any note on the translation.
6. «تطوير الترجمات وفق النسخ الجديدة الصادرة من المصدر (HadeethEnc.com).» — Update translations according to the latest version issued by the source.
7. «عدم تضمين إعلانات لا تليق بمحتوى الأحاديث النبوية وترجماتها عند العرض.» — Do not include inappropriate advertisements when displaying the content.

"تنزيل الملفات يتضمن الموافقة على هذه الشروط والسياسات" — "Downloading files indicates acceptance of the Terms and Policies."

### How Madar Al-Huda meets each condition
| # | Condition | Implementation |
|---|---|---|
| 1 | No modification | Imported fields are stored and shown verbatim; the importer trims only leading and trailing whitespace and treats the file's "nothing here" placeholders as empty. Search uses separate normalised index columns. The dashboard rejects manual edits of imported wording, and the server test proves each package field equals the imported one. Editorial notes by Madar are stored in separate fields and labelled. |
| 2 | Credit publisher and source | Owner decision (2026-11-30): a small muted line under the explanation, benefits, word meanings and translation: «الشرح والفوائد ومعاني الكلمات: موسوعة الأحاديث النبوية (HadeethEnc.com)» / "Explanation, benefits and translation: Encyclopedia of Translated Prophetic Hadiths (HadeethEnc.com)"; also on the app's licences page. The «المصدر / التخريج» field shows the classical sources only. |
| 3, 4 | Version number | Every package records `sources[].version`; the credit line will show it once content comes from packages (PR 4). |
| 5 | Report notes | The "report an error" action (PR 4) routes translation notes to the admin, who forwards them to the publisher. |
| 6 | Follow updates | Per-package versions; the admin compares exports when the publisher releases a new version (PR 3). |
| 7 | No inappropriate ads | The app has no ads (policy D-12 / `tool/policy_checks.sh`). |

### Blockers
- **B-HE-4 — open (`P05H-01b`):** the GitHub repository is **public**. The approval reported by the owner covers offline packaging in the app. It is not yet confirmed that it also covers publishing content files in a public repository. Until that is confirmed in writing, new content files are kept out of the repository (private storage); only code, tests with synthetic text and aggregate coverage reports (counts, no wording) are committed.
- **B-HE-1 — closed 2026-11-30:** written confirmation that offline packaging inside a free app is within the permitted use. Closed on the owner's report; evidence to be filed (see «Written approval»).
- **B-HE-2 — open:** scholarly review of each record before it is published (D-21; [REVIEW_POLICY.md](REVIEW_POLICY.md)).
- **B-HE-3 — open, minor:** report to HadeethEnc (condition 5) what the first import found: a long English takhrij that is cut off in the official file, and the placeholder word meanings. See `docs/content/hadith/nawawi40/coverage_report.md`.

---

## Riyad as-Salihin Encyclopedia — موسوعة رياض الصالحين

| Field | Value |
|---|---|
| Official URLs | https://riyadh.islamenc.com/ar · https://riyadh.islamenc.com/en (first chapter: `/ar/page/5`) |
| Title of the work | «رَوْحٌ وَرَيَاحِينُ شَرْح رِيَاضِ الصَّالحِينَ» / "Rawh wa Rayāhīn Sharh Riyād Al-Sālihīn": Riyad as-Salihin with an explanation of unfamiliar words, guidance and benefits |
| Rights holder | Footer: "By IslamHouse.com - IslamEnc.com". No copyright statement on the pages. The commentary's authors and any editor are **not named** in the pages that were read. |
| Published terms | none on the site (`robots.txt` allows everything) |
| **Written approval** | **Approved (owner-reported, 2026-12-01).** The owner reported that the encyclopedia's management approved the requested use and that data may be taken directly from the official site within the approval, so a database file is not required. |
| Scope used by the tools | Reading the official pages (Arabic and English) politely and storing the extracted text in **private** storage for offline use inside the free Madar Al-Huda app, shown unmodified with the encyclopedia credited and the snapshot date recorded. |
| Evidence | The correspondence is held by the owner and is **not in this repository**. Its date, sender and exact wording were not seen by the assistant that prepared this change. The owner files it privately and records date, sender and scope here (`P05H-04g`). If it limits languages, fields, versions or duration, this register and the tools must be narrowed to match. |
| Open scope questions (`B-RS-1`) | whether the approval covers (a) publishing extracted files in a public repository (assumed **no**: files stay private, as for HadeethEnc), (b) re-extraction after the site changes, (c) the English text and the explanation/guidance/benefits as well as the hadith text, (d) any required credit wording. Until answered, every part is treated as `redistribution: allowed` (in the app only) and `modification: forbidden`. |
| Data version | The site publishes none. Each extraction records a snapshot: the date and the SHA-256 of every page fetched. |
| Status | **Approved for the use above; imported content is draft only** |
| Conduct of the extraction | One request at a time at least 1.5 s apart, an identifying User-Agent, `robots.txt` obeyed, timeouts and back-off, and a hard stop on HTTP 401/403/429/451 with no attempt to get around a restriction. Pages are kept byte for byte in private storage. |

## SunnahSource API — SunnahSource.org

| Field | Value |
|---|---|
| Official URLs | https://sunnahsource.org · API: `https://sunnahsource.org/hadithapis/api/` (public sample file `…/data/json/hadith-22-books.json`, 21 books) |
| Operator | The public pages name **Hafiz Developers** as the operator of the commercial API. The owner reported that access came from "the Sunnah team" through contact on GitHub; **whether these are the same party is not established** (`P05H-16a`). |
| Access | Per-book API keys (18 books) held privately by the owner; the endpoint, the `X-API-Key` header, `book`/`page`/`per_page` (max 50) and the response schema were **verified live on 2026-12-01** ([API_VERIFIED](../content/hadith/sunnahsource/API_VERIFIED.md)). |
| Published terms | **none found** on permanent storage, caching, offline redistribution, translations, gradings, rate limits or attribution. |
| What was done with the keys | Read-only requests (about 1,000, one at a time, 1.5 s apart, no restriction met) downloading all 18 collections into **private storage outside the repository** for verification, comparison and coverage reports, on the owner's explicit instruction. Nothing was committed or imported; the repository holds counts and numbers only. |
| Verified books | All 18 counts equal the vendor panel (bukhari 7278, muslim 7459, abudawud 5276, tirmidhi 4053, nasai 5768, ibnmajah 4345, malik 1985, ahmad 1374, riyadussalihin 1896, adab 1326, bulugh 1767, mishkat 5319, shamail 402, hisn 268, nawawi40 42, qudsi40 40, shahwaliullah40 40, virtues 93). Bulugh al-Maram **is available** (1,767 hadiths, 16 books). Ahmad's 1,374 differs from the 28,000 of the public sample: this key serves a part of the Musnad (the vendor is asked). |
| Umdat al-Ahkam | Not among the 18 keys nor the public sample's list; availability is asked of the vendor (`P05H-16d`). |
| What a key means | **A key is a credential, not a licence.** It authorises requests, not storage in our database, redistribution as offline packages, or reuse of its translations and gradings. |
| Local storage / redistribution | **Approved (owner-reported, 2026-12-01):** the owner reported that SunnahSource granted API access and approved **storage and redistribution** (request: https://github.com/sunnah-com/api/issues/4501). The vendor's text was not seen by the assistant and is to be filed privately by the owner; it is referred to by `SUNNAHSOURCE_TERMS_REF`, the gate for building import files, which the owner's instruction opened on 2026-12-01. The open scope questions (translations, gradings, attribution, rate limits) stay in `P05H-16a`. |
| Translation / modification | Unknown; treated as **not permitted** (`modification: forbidden`). |
| Data version | The API publishes none; each fetch records the date, the record count and the SHA-256 of every page. |
| Grades | Present only for Abu Dawud, Tirmidhi, Nasa'i, Ibn Majah, Shama'il, Mishkat, Ahmad (and 2 hadiths each in Bulugh and Virtues), with the grader inside the grade text; empty elsewhere and left empty. |
| Status | **Approved (owner-reported) for download, storage, comparison and import as drafts.** Imported content is draft only: nothing is reviewed, approved or published. |

**Role among the three approved sources:** SunnahSource — texts, books, chapters, numbering and translations; HadeethEnc — explanations, benefits, word meanings and gradings, joined only after a documented strict match; Riyadh Islamic Encyclopedia — the detailed Riyad content. SunnahSource never replaces the encyclopedia's Riyad content or the Hisn al-Muslim data already in the app (comparison only, never a second copy), and is compared with our 42 Nawawi drafts before any edit.

**Questions for the vendor (to be answered in writing):** (1) permanent storage in our own database, (2) redistribution inside the free app as offline, updatable packages without an APK release, (3) rights over each translation, (4) rights over gradings and their scholars, (5) rate limits and per-book key scope, (6) attribution wording, (7) the data versions and editions behind each book's numbering, (8) whether Umdat al-Ahkam is available, (9) who the operator is, (10) why Ahmad has 1,374 records, and the duplicate/empty sunnah.com numbers (Bulugh, Tirmidhi, Malik, Mishkat) and the 126 records without Arabic text (Malik 125, Bukhari 1).

**Safeguards in the repository:** `.env.example` holds names only; keys live in a private env file outside the repository; the CI guard fails on key-shaped text; raw responses only in a private folder (owner-only permissions); no redirect is followed; the adapter stops on HTTP 401/403/429/451; checkpoints are SHA-256 verified; the edition and the import need `SUNNAHSOURCE_TERMS_REF`. Keys pasted into a chat should be rotated if the chat may be shared.

## Sunnah.com

| Field | Value |
|---|---|
| Official URL | https://sunnah.com |
| Rights holder | Sunnah.com; translations belong to their translators/publishers. |
| Content type | Collections with book/chapter numbering, Arabic text, English translations, gradings. |
| Licence / terms | API access requires a key and acceptance of its terms (`P03-01`). Not evaluated for redistribution. |
| Status | **Not evaluated** — not imported. Useful later for verifying numbering. |

## الدرر السنية — Dorar

| Field | Value |
|---|---|
| Official URL | https://dorar.net |
| Content type | Hadith gradings encyclopedia, takhrij. |
| Status | **Not evaluated** — not imported. Gradings must never be copied from it without permission; a reviewer may use it as a reference when grading. |

## المكتبة الشاملة — Shamela

| Field | Value |
|---|---|
| Official URL | https://shamela.ws |
| Content type | Digital copies of classical works, edition-specific. |
| Status | **Not evaluated** — the classical texts are old, but digital editions, verification (تحقيق) and numbering belong to their editors and publishers. Not imported. |

## Classical collections and editions (Bukhari, Muslim, Nawawi's Forty, Umdat al-Ahkam, Bulugh al-Maram)

| Field | Value |
|---|---|
| Rights holder | Classical texts are centuries old. Modern editions (تحقيق), numbering systems, translations and commentaries have their own rights holders. |
| Status | **Not evaluated per edition.** Each collection added in PR 5/PR 7 must name the exact edition, its numbering, and the licence of every translation or commentary it uses. |
| Rule | Never present a numbering without naming its edition. Never attribute a modern selection (e.g. "Selected hadiths from the two Sahihs") to a heritage book. |

---

## What HadeethEnc does not cover (measured 2026-11-30, PR 7)
HadeethEnc's official files and API are organised by topic. They have no book, chapter or number columns, no record names Riyad as-Salihin, Umdat al-Ahkam or Bulugh al-Maram, and there is no Qudsi category. The approval above therefore gives no order, chapters or numbering for these books, and none of them can be built from HadeethEnc alone. Details: [docs/content/hadith/collections](../content/hadith/collections/README.md).

## Rules for every source
1. A source enters a package only if its `redistribution` status is `allowed`. The package installer rejects anything else (`P05H-03`).
2. Each field group records its `source_id`, so attribution and protection follow the data.
3. If a licence is unclear, stop importing that source and continue the engineering work without its content.
4. Never fill missing data with generated content. Missing fields are hidden in the UI.
