# Hadith Phase 06 editorial approval and publication

This document records a historical workflow. The active editor and draft conversion are described in [Direct publication](DIRECT_PUBLICATION.md).

## What was already in place

Phase 05 introduced independent narrator, glossary and warning lists, private field inspections and reviews, a draft preview, a scholarly disposition for unresolved material issues, and explicit Seerah and Companions section types. The regular hadith lifecycle already required submission, approval and an explicit publish action. The feed and package builder already used published revisions. [Phase 05 and PR #157](PHASE_05_EDITORIAL.md)

## Book approval workflow

Open **Hadith → Book approval** and select the book ID. The Forty Hadith of Shah Waliullah Dehlawi uses this workflow by default. An owner can enroll other books for future publications. Revisions with Phase 06 enrichment require the workflow even if their books have yet to be enrolled. Existing legacy publications retain their published snapshots.

1. Inspect coverage by hadith and field, and open the private reviews filtered to the book or record. Use category, severity, language, source ID and group ID to narrow the list. The original field, proposed text and history are on each review.
2. Select the reviews to decide. The batch preview shows the exact review revisions, text, references and registered licence facts. Only an owner can record a rights decision. For proposed wording, declare original Madar authorship, verbatim third-party reuse or adaptation. Set the proposal’s source ID and put citations in references. The explicit first-party source registry recognizes the existing registered `madar-hadith-glossary` ID. The preview shows that classification alongside the licence and permissions. Other registered source IDs are third-party regardless of their display names or licence terms. Confirmation rechecks the selection and writes a documented rights decision to each review’s history. Changed wording, target content or documented licence facts invalidate a permission. An explicit restriction stays attached to the review until the owner records a documented release.
3. In **Editorial metadata**, select the approved, current reviews with permission and author the structured rows. Compare before and after and confirm the exact draft. The selection is recorded privately on the revision. Editing a structured list preserves imported wording, translations, narrator, isnad, grades, citations, source versions and all other original fields. The dashboard previews expire after 15 minutes and are bound to the signed-in actor.
4. In **Book approval**, qualified staff using the reviewer role can record separate scholarly and language decisions for selected exact revisions. The owner records the rights decision after reviewing attribution, licences, allowed uses and the documented evidence. The existing reviewer role is the access control for both review disciplines. Use **Published revision approvals** to select the currently published revision independently of any newer draft. The owner is responsible for assigning qualified reviewers. A field inspection or approval of a private finding does not grant either revision approval. A change to the hadith clears the effective approvals for its new revision. A change to a cited source revision invalidates revision-level rights clearance.
5. For high or critical material findings still open, record a scholarly disposition using the issues shown for the exact revision. A change to that set of findings invalidates the disposition. Complete the ordinary submission and approval steps when ready. Publication still runs the existing checks for references, sources, dependencies and the current approved content hash. The same gate applies to bulk publication and to rollback attempts that would republish a managed revision.
6. Use the private draft preview to read the whole pilot collection in Arabic or English. The online view reads the actual public feed and the offline view reads the latest eligible stored package. They show the delivered revision for each entry. Building packages remains a separate staff action following publication. A revoked scholarly, language or rights clearance removes the affected managed revision from public counts, search and reading. Every stored package containing that revision is withdrawn from the manifest and its download endpoint. Package builds wait for the affected published records to be cleared. A new authorized decision on the same published revision restores delivery when all three clearances are current. A decision on a newer draft leaves delivery of the valid published revision in place. Devices remove withdrawn installed versions at the next successful manifest sync and can download a re-offered version. A disconnected device can retain its copy until it syncs.

The report distinguishes preparation, rights, scholarly and language approval, structured content, relation checks, eligibility and publication. Large books are paged in sets of 50. Relation drafts and candidates have their own readiness and publication decisions.

## Completeness requirements

The Dehlawi policy requires one bilingual editorial explanation, two bilingual benefits, one bilingual glossary term, at least one structured citation and one cited scholarly assessment scoped to the collection chain or a specific parallel report. Reviewers can document that scoped research found insufficient evidence and record a targeted grading exception. This records a human disposition without adding a public grading or attribution.

The owner can configure a book’s minimums, warning types required by particular hadith IDs, and warning types triggered by open high or critical material findings. The default Dehlawi policy requires a translation or attribution warning when a corresponding material finding remains open. The release gate checks each book in which a hadith appears. Other books start with no additional completeness minima.

Qualified reviewers can allow or withdraw exceptions for the exact missing requirements shown for the current revision. Record the research consulted, affected scope and reason for the exception in the audit note. A new revision, change to the book policy or change to the missing requirements invalidates the previous exception. A policy change applies at the next publication. It preserves the currently released snapshot subject to its active clearances.

The report distinguishes meeting the content requirements, scholarly and language approval, annotations available in the actual reader, eligibility of the latest candidate, and completion of the separate publication step.

## Structured content

The three Phase 05 fields continue to work. The optional `editorialEnrichment` list on each hadith revision adds independently authored, bilingual annotations. Each row has a stable `id`, a `type`, `text` with `ar` and `en`, one or more `references` containing `sourceId` and `citation`, and an `origin`.

| Type | Additional fields |
|---|---|
| `explanation`, `benefit`, `takhrij`, `translation_clarification` | Shared fields only. Translation clarification appears separately from the imported translation. |
| `parallel_narration` | Optional `narrators` list of bilingual names associated with this report. |
| `grading` | Bilingual `scholar` and `scope`. Use `collection_chain` for the collection’s own chain. Use `parallel_narration` and a `parallelId` referring to the exact parallel narration row for a judgment of that report. |

Use `madar_original` for original wording supported by citations. Use `third_party` with `usage` of `verbatim` or `adapted` and `materialSourceIds` for reused material. The material sources must be cited. Reuse requires registered redistribution permission. Adaptation also requires registered modification permission. The public wire payload contains the authored annotation and attribution. Review IDs, decision notes, rights evidence and staff history are private.

The draft form accepts an `items` array containing one to 50 objects. This example uses invented fixture data.

```json
{
  "items": [{
    "hadithId": "mh:synthetic-fixture",
    "expectedRevision": 3,
    "editorialEnrichment": [{
      "id": "fixture-clarification",
      "type": "translation_clarification",
      "text": {"ar": "إيضاح تجريبي", "en": "Synthetic clarification"},
      "origin": "madar_original",
      "references": [{"sourceId": "fixture-source", "citation": "Synthetic page reference"}]
    }]
  }]
}
```

An omitted list leaves existing metadata in place. An explicit empty list removes that list in the new draft. Search folds Persian yeh (`ی`) and kaf (`ک`) in derived keys and queries. The existing search equivalence for Arabic ya and alif maqsura is limited to matching. Display, attribution, exports and package text retain the original code points.

## Relationship investigation

A read-only check confirmed all three target IDs and exact season locators. Both series were visible and had no declared `contentType`. The Phase 05 resolver therefore refused them as typed targets. The public Dehlawi entries endpoint returned 404, so the private source records are represented by synthetic hadith fixtures in regression tests. [Public library feed](https://quran.abdulrahmanalsaeed.com/admin/?feed=library)

| Dehlawi hadith | Type | Stable target | Season | Episode |
|---|---|---|---|---|
| 04 | `seerah_episode` | `s-9ca73c08c3bd/ep-8bfe17e323d8bd40` | `season-b5c528af89346d65` | 45 |
| 10 | `seerah_episode` | `s-9ca73c08c3bd/ep-9b4f5350c00d0787` | `season-b5c528af89346d65` | 49 |
| 34 | `companion_story` | `s-01a2e7096093/ep-d0126a374bd79de3` | `season-93bcac7be6300da8` | 20 |

Regression fixtures exercise all three Dehlawi, five Nawawi and nine Qudsi candidates. They test refusal with untyped sections, draft admission after explicit draft typing, continued publication refusal while the target exists only in the library draft, and target resolution against typed, visible published fixtures. Editorial significance remains a human decision. The existing library action is the manual path for typing the two draft sections.

## Migration and rollback

- Server migration 6 rebuilds the derived published search index from published revisions. The approval audit reuses the append-only `hadith_events` table and private rights history reuses `hadith_review_history`. Round 1 refreshes the derived eligibility fingerprint to include the withdrawal policy. Completeness policies and exceptions use the existing append-only audit table. The provenance registry requires no data migration. Existing reviews, underlying revisions, source licences, library declarations and package files are preserved. Take the standard database and package backups before an authorized deployment.
- The app migrates the disposable hadith content database to schema 5 by folding affected search keys. It preserves installed record text and user progress. Package wire schema remains 1 with an optional enrichment key. Older readers can still read the original record and Phase 05 fields.
- To recover the index, use the existing `hosting/tools/hadith-rebuild-derived.php` procedure. For a content rollback, prepare or restore the intended content as a draft and secure the decisions for its new revision before publication. A managed release needs approvals for the new revision. [Online reading and index recovery](ONLINE_READING.md)
- Before reverting the server to code that predates the Phase 06 gates, use the current workflow to withdraw managed releases that the older server should no longer offer. In particular, the older package endpoint cannot enforce the new exact-revision rights decision. Review the manifest and retained backups before switching code. Keep the decision history intact. On app downgrade, rebuild the disposable hadith content cache from eligible package files if necessary.

## Verification

- The Phase 06 workflow test exercises all 40 synthetic Dehlawi records through the publication lifecycle, using 334 private reviews, 560 inspections, 89 glossary terms, 80 bilingual benefits, 40 bilingual explanations, 56 draft relationships and three blocked episode candidates. It verifies first- and third-party provenance, rights states, exceptions, atomic decisions, withdrawal and restoration of a published revision with a newer draft, and the content exposed in online reading, search and downloads.
- The Phase 05 integration test covers all 17 relationship candidates and the legacy editorial paths. The review tests cover dashboard and MCP rights transitions. Flutter tests cover bilingual annotations, published-only package admission, search migration and installed package withdrawal and restoration.
- Verification uses synthetic data and the public library catalogue. The exact reviewed head, final head and check results are recorded in the PR verification section. [PR #160](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/160)
