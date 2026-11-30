# Hadith sources and licences — المصادر والتراخيص

**Verified on:** 2026-11-30 · **Task:** `P05H-01` (extends `P03-01`) · **Parent register:** [../CONTENT_SOURCES.md](../CONTENT_SOURCES.md)

This register records what each source's own published terms say. It is **not** legal advice and **not** an approval to publish. Free availability online does not imply a licence to redistribute. No bulk download or scraping was performed while preparing this register.

## Status values
- **Conditional** — published terms allow republication under conditions we can meet; written confirmation of the offline scope is still requested, and content is still subject to scholarly review before it is published in the app.
- **Blocked** — terms are missing or unclear. No data from this source is imported; the code paths stay generic.
- **Not evaluated** — not reviewed for this phase; do not import.

## Summary

| Source | Content | Status | Import allowed now |
|---|---|---|---|
| HadeethEnc (موسوعة الأحاديث النبوية) | Hadith text, translations, explanation, benefits, word meanings, grade, takhrij | **Conditional** | Only as reviewed, unmodified packages with attribution and version. Offline-scope confirmation pending. |
| Riyad as-Salihin Encyclopedia (riyadh.islamenc.com) | Riyad as-Salihin text, chapters, explanation | **Blocked** | No |
| Sunnah.com | Collections, numbering, English translations | **Not evaluated** (API needs a key and acceptance of terms; see `P03-01`) | No |
| الدرر السنية (dorar.net) | Gradings index, takhrij | **Not evaluated** | No |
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
| Local storage | Not explicitly addressed. Downloads and republication are permitted, which implies stored copies, but this register requests written confirmation (see Blockers). |
| Redistribution | Permitted under the conditions below. |
| Translation / modification | **Not permitted**: "عدم التعديل أو الإضافة أو الحذف على المحتوى" / "No modification, addition, or deletion of the content." |
| Data version | Official CSV notices: **Arabic 1.8.0, English 1.25.0** (recorded for adhkar in `docs/content/adhkar/`). The live API reports no version; packages must record the version of the export they came from. |
| Verified on | 2026-11-30 |
| Status | **Conditional** |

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
| 1 | No modification | Imported fields are stored and shown verbatim. Search uses separate normalised index columns. Admin marks imported fields read-only (PR 3). Editorial notes by Madar are stored in separate fields and labelled. |
| 2 | Credit publisher and source | Owner decision (2026-11-30): a small muted line under the explanation, benefits, word meanings and translation: «الشرح والفوائد ومعاني الكلمات: موسوعة الأحاديث النبوية (HadeethEnc.com)» / "Explanation, benefits and translation: Encyclopedia of Translated Prophetic Hadiths (HadeethEnc.com)"; also on the app's licences page. The «المصدر / التخريج» field shows the classical sources only. |
| 3, 4 | Version number | Every package records `sources[].version`; the credit line will show it once content comes from packages (PR 4). |
| 5 | Report notes | The "report an error" action (PR 4) routes translation notes to the admin, who forwards them to the publisher. |
| 6 | Follow updates | Per-package versions; the admin compares exports when the publisher releases a new version (PR 3). |
| 7 | No inappropriate ads | The app has no ads (policy D-12 / `tool/policy_checks.sh`). |

### Blockers
- **B-HE-1:** Written confirmation from HadeethEnc that offline packaging inside a free app is within "download and republish". Required by the PR template's religious content gate before any HadeethEnc package is published to users.
- **B-HE-2:** Scholarly review of each published record (D-21; [REVIEW_POLICY.md](REVIEW_POLICY.md)).

---

## Riyad as-Salihin Encyclopedia — موسوعة رياض الصالحين

| Field | Value |
|---|---|
| Official URL | https://riyadh.islamenc.com/ar |
| Rights holder | Footer: "By IslamHouse.com - IslamEnc.com". No copyright statement. |
| Content type | Chapter index (372 chapters seen), hadith text, explanation and translations. |
| Licence / terms | **None published** on the site; no terms link in the footer. |
| Local storage / redistribution / modification | Unknown |
| Data version | Unknown |
| Verified on | 2026-11-30 |
| Status | **Blocked** |
| Restrictions | Do not import or link content until IslamHouse/IslamEnc publishes or confirms terms in writing. The book structure (کتب وأبواب) may be modelled generically; no text is copied. |

---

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

## Rules for every source
1. A source enters a package only if its `redistribution` status is `allowed`. The package installer rejects anything else (`P05H-03`).
2. Each field group records its `source_id`, so attribution and protection follow the data.
3. If a licence is unclear, stop importing that source and continue the engineering work without its content.
4. Never fill missing data with generated content. Missing fields are hidden in the UI.
