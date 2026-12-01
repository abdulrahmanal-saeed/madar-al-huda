#!/usr/bin/env python3
"""The public coverage report for the Riyad as-Salihin extraction: counts, numbers and statuses only.

  python3 -I riyad_report.py --edition <private>/riyad-edition.json --alignment <private>/alignment_report.json \
        --match <report folder>/match_riyad-as-salihin.json --structure <private>/structure_report.json --out .

It refuses to write a report that would contain any of the edition's wording.
"""
import argparse
import json
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent / "collections"))
from match_book import assert_no_wording  # noqa: E402


def build(edition, alignment, match, structure) -> dict:
    entries = edition["entries"]
    chapters = edition["chapters"]
    headings = [c for c in chapters if c["id"].startswith("riyad-book-")]
    real = [c for c in chapters if c["id"].startswith("riyad-ch-")]
    count = lambda f: sum(1 for e in entries if f(e))
    anomalies = alignment["numberAnomalies"]
    gaps = {lang: sorted(n for a in anomalies if a["lang"] == lang and not a["resolved"] for n in a["numbersAbsentBefore"]) for lang in ("ar", "en")}
    slips = {lang: [{"page": a["page"], "printed": a["printed"], "used": a["used"]} for a in anomalies if a["lang"] == lang and a["resolved"]] for lang in ("ar", "en")}
    cov = match["coverage"]
    prov = edition["provenance"]["text"]
    return {
        "book": "riyad-as-salihin",
        "source": {"id": prov["sourceId"], "url": prov["url"], "dataVersion": prov["dataVersion"], "extractedAt": prov["extractedAt"],
                   "corpusSha256": prov["sha256"], "licence": prov["licence"], "redistribution": prov["redistribution"], "modification": prov["modification"]},
        "structure": {"mainBookHeadings": len(headings), "chapters": len(real), "chaptersUnderAHeading": sum(1 for c in real if c.get("parentId")),
                      "chaptersWithIntroduction": sum(1 for c in real if c.get("intro", {}).get("ar") or c.get("intro", {}).get("en")),
                      "chaptersWithQuranReferences": sum(1 for c in real if c.get("quranRefs")),
                      "quranReferences": sum(len(c.get("quranRefs", [])) for c in real),
                      "chaptersWithVerseGuidanceOrNotes": sum(1 for c in real if c.get("description", {}).get("ar") or c.get("description", {}).get("en"))},
        "hadiths": {
            "extracted": len(entries), "highestPrintedNumber": max(int(e["number"]) for e in entries),
            "numbersAbsentFromTheSourceArabic": gaps["ar"], "numbersAbsentFromTheSourceEnglish": len(gaps["en"]),
            "printedNumbersRepaired": slips, "expectedCount": None,
            "note": "No count is imposed. The numbering printed by the site runs to the highest number above; the listed numbers are absent from the site's Arabic text itself.",
            "arabicText": count(lambda e: e["text"]), "englishTranslation": count(lambda e: e.get("translation")),
            "narratorArabic": count(lambda e: e.get("narrator", {}).get("ar")), "narratorEnglish": count(lambda e: e.get("narrator", {}).get("en")),
            "takhrijArabic": count(lambda e: e.get("takhrij", {}).get("ar")), "takhrijEnglish": count(lambda e: e.get("takhrij", {}).get("en")),
            "withExplanationNotes": count(lambda e: e.get("explanation")), "withWordMeanings": count(lambda e: e.get("words")),
            "withBenefitsOrGuidance": count(lambda e: e.get("benefits")), "withVariantWordings": structure["pages"]["ar"]["variants"],
            "structuredGradings": 0, "gradingStatementsStayInTakhrij": True},
        "shared": {"repeatedAppearancesGrouped": cov["repeatedHadiths"], "repeatCandidatesForReview": len(cov["repeatCandidates"]),
                   "repeatCandidatesIgnoringDiacritics": len(cov["repeatCandidatesIgnoringFormatting"]),
                   "appearancesInRepeatCandidatesIgnoringDiacritics": sum(len(g) for g in cov["repeatCandidatesIgnoringFormatting"]),
                   "appearancesInRepeatCandidates": sum(len(g) for g in cov["repeatCandidates"]),
                   "candidatesInHadeethEncNotLinked": len(cov["notLinkedForReview"]), "linkedToHadeethEnc": cov["sharedWithHadeethenc"],
                   "sectionsSharedByARunOfHadiths": alignment["sharedSections"]},
        "alignment": {"alignedChapterPages": alignment["alignedPages"], "chapterPages": alignment["chapterPages"],
                      "pagesWhereEnglishHasFewerHadiths": alignment["countMismatch"], "chapterNumberMismatch": alignment["chapterNumberMismatch"],
                      "hadithsWithoutAnEnglishCounterpart": sum(1 for n in alignment["numberMismatch"] if "arabicNumberWithoutEnglish" in n),
                      "numberMismatchDetails": alignment["numberMismatch"], "wordListsOfDifferentLength": alignment["wordItemsUnpaired"]},
        "structureReport": {"unmappedHeadingsKeptAsBenefitSections": structure["pages"]["ar"]["unmappedHeadings"],
                            "ambiguousSectionScopes": structure["pages"]["ar"]["ambiguousScope"], "oddWordItems": structure["oddWordItems"],
                            "unattachedBlocks": structure["unattached"], "unknownHtmlTags": structure["unknownTags"]},
        "review": {"scholarly": "not started", "language": "not started", "status": "drafts only: nothing approved or published"},
    }


def markdown(r) -> str:
    h, s, sh, al, st = r["hadiths"], r["structure"], r["shared"], r["alignment"], r["source"]
    lines = [
        "# رياض الصالحين — تقرير التغطية / Riyad as-Salihin coverage report", "",
        f"**Source:** {st['url']} · snapshot {st['extractedAt']} (SHA-256 of the pages `{st['corpusSha256'][:16]}…`) · redistribution `{st['redistribution']}`, modification `{st['modification']}`.",
        "**Status:** drafts only; nothing approved or published. Counts and numbers only; no wording.", "",
        "## Structure",
        f"- Main-book headings: **{s['mainBookHeadings']}** · chapters: **{s['chapters']}** ({s['chaptersUnderAHeading']} under a heading).",
        f"- Chapters with an introduction: {s['chaptersWithIntroduction']} · with Quran references: {s['chaptersWithQuranReferences']} ({s['quranReferences']} references, all checked against the surah list) · with verse guidance or notes: {s['chaptersWithVerseGuidanceOrNotes']}.", "",
        "## Hadiths",
        f"- Extracted: **{h['extracted']}**; the site's numbering runs to {h['highestPrintedNumber']}. Numbers absent from the site's Arabic text: {', '.join(map(str, h['numbersAbsentFromTheSourceArabic'])) or 'none'}. No expected count is imposed.",
        f"- Printed numbers repaired (evident slips, recorded in each hadith's editorial note): Arabic {len(h['printedNumbersRepaired']['ar'])}, English {len(h['printedNumbersRepaired']['en'])}.",
        f"- Arabic text: {h['arabicText']} · English translation: {h['englishTranslation']} · narrator (ar/en): {h['narratorArabic']}/{h['narratorEnglish']} · takhrij (ar/en): {h['takhrijArabic']}/{h['takhrijEnglish']}.",
        f"- With explanatory notes: {h['withExplanationNotes']} · with word meanings: {h['withWordMeanings']} · with guidance or benefits: {h['withBenefitsOrGuidance']} · variant wordings in Arabic: {h['withVariantWordings']}.",
        "- Structured gradings: 0. Grade statements stay inside the takhrij text; none is read out of free text.", "",
        "## Shared and repeated",
        f"- Appearances grouped as one narration: {sh['repeatedAppearancesGrouped']} (grouping needs identical whole text or an explicit decision).",
        f"- Repeat candidates for the reviewer (identical quoted words in different surroundings): {sh['repeatCandidatesForReview']} groups, {sh['appearancesInRepeatCandidates']} appearances. Not grouped.",
        f"- The same, ignoring spacing, brackets and diacritics: {sh['repeatCandidatesIgnoringDiacritics']} groups, {sh['appearancesInRepeatCandidatesIgnoringDiacritics']} appearances. Not grouped.",
        f"- Candidates in HadeethEnc (quoted words equal or formatting-only): {sh['candidatesInHadeethEncNotLinked']}. Linked: {sh['linkedToHadeethEnc']}. The Forty are untouched.",
        f"- Guidance sections shared by a run of consecutive hadiths: {sh['sectionsSharedByARunOfHadiths']}.", "",
        "## Arabic and English alignment (checked, not assumed)",
        f"- Chapter pages: {al['chapterPages']}; aligned without a difference: {al['alignedChapterPages']}.",
        f"- Pages where the English has fewer hadiths: {len(al['pagesWhereEnglishHasFewerHadiths'])} ({', '.join(str(p['page']) for p in al['pagesWhereEnglishHasFewerHadiths'])}); hadiths without an English counterpart: {al['hadithsWithoutAnEnglishCounterpart']}.",
        f"- Chapter number differs between languages on pages: {', '.join(map(str, al['chapterNumberMismatch'])) or 'none'}.",
        f"- Hadiths whose Arabic and English word lists differ in length (kept as separate items, never paired by position): {al['wordListsOfDifferentLength']}.", "",
        "## Reading notes",
        f"- Headings that are not one of the known section labels were kept as benefit sections with their own wording: {r['structureReport']['unmappedHeadingsKeptAsBenefitSections']}.",
        f"- A singular section label after a run of hadiths could belong to any of them: {r['structureReport']['ambiguousSectionScopes']} such sections (Arabic) are attached to **no** hadith and kept apart for a reviewer; blocks that could not be attached anywhere: {r['structureReport']['unattachedBlocks']}.", "",
        "## Review", "Scholarly review: not started. Language review: not started. Drafts only.", ""]
    return "\n".join(lines)


def main(argv) -> int:
    p = argparse.ArgumentParser()
    for name in ("edition", "alignment", "match", "structure"):
        p.add_argument(f"--{name}", required=True, type=Path)
    p.add_argument("--out", required=True, type=Path)
    a = p.parse_args(argv)
    load = lambda path: json.loads(path.read_text(encoding="utf-8"))
    edition = load(a.edition)
    report = build(edition, load(a.alignment), load(a.match), load(a.structure))
    text = json.dumps(report, ensure_ascii=False, indent=1) + "\n"
    md = markdown(report)
    assert_no_wording(text + md, edition)
    a.out.mkdir(parents=True, exist_ok=True)
    (a.out / "coverage_riyad-as-salihin.json").write_text(text, encoding="utf-8")
    (a.out / "coverage_riyad-as-salihin.md").write_text(md, encoding="utf-8")
    print(md)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
