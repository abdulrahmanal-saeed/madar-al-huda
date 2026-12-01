# Evaluation of candidate sources for the remaining collections

**Task:** `P05H-01`, `P05H-04i`–`l` · **Date:** 2026-12-01 · **Method:** published pages and repository files were read; no dataset was downloaded or imported. A code licence (MIT) or a data licence (CC0, CC BY) on a repository is **not** taken as proof of the rights in the texts, translations or editors' work inside it.

For the three open-data repositories, only their `README`, licence files and provenance statements were read (public raw files). Pages that returned HTTP 403 to the build environment (Sunnah.com) were not read and nothing was done to get around that.

| Source | Where the data really comes from | Licence as published | Rights not covered by that licence | Local storage / redistribution | Edition and numbering | Books we need | Decision |
|---|---|---|---|---|---|---|---|
| **HadeethEnc** (hadeethenc.com) | Its own encyclopedia of translated hadiths | Republication allowed unmodified with credit and version; written approval (owner-reported) for offline use in the app | Scope for a public repository not confirmed (`P05H-01b`) | Yes in the app, unmodified | By topic; no book, chapter or number | none of the five as a book; supplements only (explanation, translation, benefits, grade, takhrij) | **Used only to complete records proven to be the same narration** |
| **Riyad as-Salihin Encyclopedia** (riyadh.islamenc.com) | IslamHouse; Riyad as-Salihin with explanation, guidance and benefits, Arabic and English | none published; management's written approval (owner-reported, 2026-12-01) | Commentary authors and editor are not named on the pages read; scope questions open (`B-RS-1`) | Private storage; in the app as packages | Printed «local/global» numbering, chapters and main books | Riyad as-Salihin | **Approved for the stated use; extraction engine built** |
| **Shamela** (shamela.ws) | Digitised editions of printed books; each entry states author, **muhaqqiq**, publisher, edition and whether the numbering matches the print | no licence or terms found on the pages read | the printed editions' editors and publishers (tahqiq, vocalisation, numbering, footnotes) | not stated | edition-specific; the site says when the numbering equals the printed one | possibly all, per edition | **Not authorized.** Useful as a reference to *name* an edition. Needs written permission per edition before any text is taken |
| **Turath** (turath.io) | A reader built on Shamela's library | no licence or terms found on the pages read | same as Shamela | not stated | same | same | **Not authorized**, same as Shamela |
| **samt-qa/open-hadith-data** | Texts from Shamela via Turath, collated against a second edition; 27 collections | code MIT; its own data work CC BY 4.0 (`LICENSE-DATA.md`) | The licence file says plainly that modern editors' notes, grades, vocalisation and numbering belong to them and that **it grants no rights over them**; the source files are not redistributed | MIT code only; texts' rights are the editions' | named per book in its docs | **none of the five** (it has the Nine Books, Muwatta, Musnad, Tabarani, etc.) | **Not usable for these books**; a good model for provenance and collation |
| **Jaguar16/open-hadith-data** | "extracting data from sunnah.com" (its README) | no licence file found | everything: Sunnah.com's rights and the translators' | none stated | Sunnah.com's | 17 collections (Kutub al-Sittah etc.); not our five | **Rejected**: a scrape of Sunnah.com without a data licence |
| **AhmedBaset/hadith-json** | "scraped from Sunnah.com" (its README) | no licence file found | everything: Sunnah.com's rights and the translators' | none stated | Sunnah.com's | includes Riyad as-Salihin, Bulugh al-Maram, the Forty of Nawawi and the Forty Qudsi | **Rejected**: a scrape of Sunnah.com without a data licence; its own README warns the format changes |
| **Sunnah.com** | Its own collections and translators' work | API needs a key and acceptance of terms; the terms page and the developer page returned HTTP 403 here | translators and publishers | unknown | the site's own numbering, edition-specific | Riyad, Bulugh, Forty Qudsi and others exist there | **Not evaluated** (could not be read). The owner may request a key and read the terms |

## What this means for each book
| Book | Best available route now |
|---|---|
| Riyad as-Salihin | The encyclopedia (approved). |
| Umdat al-Ahkam | No authorized, structured source yet. Needs the owner to choose an edition and obtain permission for it (Shamela/Sunnah.com terms, or a publisher). Suggested for comparison: the edition edited by Mahmoud al-Arna'ut. |
| Bulugh al-Maram | Same. Suggested for comparison: the edition edited by Samir ibn Amin al-Zuhayri. |
| Selected hadiths from the two Sahihs | An editorial collection of Madar Al-Huda (see `docs/content/hadith/collections/editorial/`), built from candidates and reviewed, not from a printed selection. |
| Qudsi hadiths | An editorial collection as above. |

The two suggested editions are **proposals for scholarly comparison, not permission to republish modern editions**. Their publisher, year, editor's full name and numbering must be verified from the printed books before an edition is named in a register (`P05H-04b`).

## Rule going forward
A source is added only when (1) its owner's permission covers what we do, (2) the edition, editor and numbering are named, (3) the file is kept private, and (4) every part (text, structure, translation, explanation, benefits, gradings) has its own provenance row (see `docs/content/hadith/collections/README.md`).
