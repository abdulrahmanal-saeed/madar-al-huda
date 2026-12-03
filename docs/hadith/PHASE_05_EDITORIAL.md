# Hadith Phase 05 editorial enrichment

This document records a historical workflow. The active editor and draft conversion are described in [Direct publication](DIRECT_PUBLICATION.md).

## Revision and wire format

The three optional lists live in each immutable hadith revision. A legacy revision without these fields keeps its current hash and meaning. A draft replaces only the specified editorial lists. An explicit empty list clears that list in the new draft. Imported `narrator`, `isnad`, `words`, wording, translations, source versions, citations and credits retain the existing protections. Notes in `editorNote.ar` and `editorNote.en` remain separate from imported wording, graded assessments, explanations and structured warnings.

| Field | Shape |
|---|---|
| `editorialNarrators` | `id`, bilingual `name`, `role` (`companion` or `transmitter`), optional `variantId`, and `sourceReferences`. Reuse an existing narrator ID. A narrator can appear once per variant, including the unspecified variant. |
| `editorialGlossary` | `id`, `word`, bilingual `meaning`, `sourceId`, and `references`. Keep the existing ID when editing a term. Duplicate IDs and normalized duplicate terms in one hadith are rejected. |
| `editorialWarnings` | `id`, bilingual `note`, `references`, and `type`. Types are `disputed_authenticity`, `attribution_discrepancy`, `translation_discrepancy`, and `qudsi_classification_unverified`. |

Every reference contains a registered `sourceId` and a human-verified `citation`. Publication requires redistribution permission for the sources the new metadata cites. The reader displays the recorded attribution and still displays each imported grading separately. Arabic and English narrator names are indexed in published search. The narrator filter can also search by stable ID. Dashboard and MCP searches of editable records can include the latest draft.

## Dashboard workflow

1. In **Hadith → Editorial metadata**, select one hadith from its record page or paste up to 50 items into one batch. Supply `hadithId`, `expectedRevision` and the lists to replace.
2. For a glossary review, inspect the private suggestions, choose the terms, author the structured rows with traceable sources and add the selected review IDs in `reviewIds`. A review must point at this hadith, remain current and have permitted rights. The owner can record rights in the existing reviews tab. No review text is automatically copied and no review status is changed by this step.
3. Preview the before and after, then confirm to save the exact batch as drafts. The preview expires after 15 minutes and is tied to the actor. Commit checks current hadith revisions and selected review revisions again and writes atomically. Revision history retains the authored changes and the private audit records the selected review IDs.
4. Submit, approve and publish through the existing hadith review steps. Unresolved high or critical material issues, including drafts, require a reviewer or owner to record a documented readiness decision before publication of that exact revision. Style observations do not require a decision. Changing the revision or the material observations invalidates a previous decision. Decisions do not resolve private reviews or publish anything.
5. Build packages through the existing human-controlled task after publication. Existing packages and published snapshots continue to be served under the existing publication and rights rules.

The generic source import and MCP write contract do not write these structured lists. The MCP import contract points writers to the dashboard path. Privately stored observations, readiness rationales and review IDs are absent from public records and offline packages.

### Before and after (synthetic example)

The published record at revision 4 already has a protected `narrator` and `words`. A dashboard preview for a draft at revision 5 can contain:

```json
{
  "items": [{
    "hadithId": "mh:fixture",
    "expectedRevision": 4,
    "editorialNarrators": [{
      "id": "fixture-narrator",
      "name": {"ar": "اسم تجريبي", "en": "Fixture narrator"},
      "role": "transmitter",
      "variantId": "fixture-route",
      "sourceReferences": [{"sourceId": "fixture-source", "citation": "Fixture citation"}]
    }],
    "editorialGlossary": [{
      "id": "fixture-term",
      "word": "مصطلح",
      "meaning": {"ar": "معنى تجريبي", "en": "Fixture meaning"},
      "sourceId": "fixture-source",
      "references": [{"sourceId": "fixture-source", "citation": "Fixture citation"}]
    }]
  }]
}
```

The public reader remains on revision 4 until the new revision is approved and published. Once released, the authored attribution and glossary appear in separately labelled sections. Qudsi 27 needs distinct Companion and subsequent-transmitter entries. Qudsi 30 needs distinct variant IDs for its two attributions. These are editorial review tasks rather than preloaded values. The 40 glossary reviews and their suggested terms are likewise left for selection and rights review.

## Section declarations and verified targets

The public library feed showed both listed series as visible `links` sections without a `contentType`. The Sections dashboard already allows explicit editing of `contentType`. The additional **تهيئة نوع السيرة وقصص الصحابة في المسودة** action sets the two known types in the library draft by their stable IDs. It is idempotent, rejects missing sections or conflicting existing types and preserves the exact section, season, episode and media structure. No titles are used as input.

| Qudsi # | Section ID | Season ID | Stable episode ID (number) |
|---|---|---|---|
| 7, 10 | `s-9ca73c08c3bd` | `season-4a2846d58545027e` | `ep-88742de8ee7e6313` (34) |
| 9 | `s-9ca73c08c3bd` | `season-b5720679e5d0feea` | `ep-7d5ca005829e2b3c` (26) |
| 27 | `s-9ca73c08c3bd` | `season-e30d3c5ee67e9257` | `ep-eeed55cd2ad27066` (42) |
| 29 | `s-9ca73c08c3bd` | `season-8de5f01d67f06b8f` | `ep-17354f9f37da904b` (63) |
| 33 | `s-9ca73c08c3bd` | `season-feb9c764ea03de2f` | `ep-899270f7977e0b09` (58) |
| 18 | `s-01a2e7096093` | `season-cef89e896674376b` | `ep-6de4186cc635bdf0` (8) |
| 17 | `s-01a2e7096093` | `season-93bcac7be6300da8` | `ep-2314c67c3be59aa4` (21) |
| 11 | `s-01a2e7096093` | `season-8a64fbb2dee6378e` | `ep-f32377d3e6a363cf` (31) |

Source hadith IDs were also checked through the public entry feed. Synthetic tests use these exact ID pairs and exercise draft and publication validation. A draft-only declaration allows drafting a link, while publication requires a visible episode in the published library. No links were saved to the production database.

### Previously blocked Nawawi relationships

The Phase 08 review recorded four Seerah candidates and one Companions candidate. The published Nawawi entry and library feeds confirm these IDs, including the season locators for each episode.

| Nawawi # | Source hadith ID | Target type | Target ID | Season ID | Episode # |
|---|---|---|---|---|---|
| 1 | `hadeethenc:66511` | `seerah_episode` | `s-9ca73c08c3bd/ep-7ba39623dd5b9f6c` | `season-4a2846d58545027e` | 29 |
| 3 | `hadeethenc:66512` | `seerah_episode` | `s-9ca73c08c3bd/ep-7d5ca005829e2b3c` | `season-b5720679e5d0feea` | 26 |
| 20 | `hadeethenc:66523` | `companion_story` | `s-01a2e7096093/ep-9d085008ce69c477` | `season-8a64fbb2dee6378e` | 32 |
| 35 | `hadeethenc:4706` | `seerah_episode` | `s-9ca73c08c3bd/ep-a1759a4017bb1ef0` | `season-8de5f01d67f06b8f` | 64 |
| 42 | `hadeethenc:5456` | `seerah_episode` | `s-9ca73c08c3bd/ep-899270f7977e0b09` | `season-feb9c764ea03de2f` | 58 |

In the regression fixture all five pairs were rejected with untyped sections, could be saved as drafts after explicit draft typing, and passed publication validation once the typed sections were also present in the fixture's published library. The live feed still showed both sections as untyped during verification. This test verifies identity, visibility and target resolution. The proposals remain subject to editorial review.

## Migration and rollback review

- Back up the hosted SQLite database and stored package files before deploying approved code. Server migration 5 adds a narrator search column and rebuilds only the derived published index on demand. It reads existing published revisions and leaves hadiths, rights, reviews and library snapshots intact. The existing derived index recovery command can rebuild again if interrupted.
- The app's content-only database upgrade adds one optional JSON column. Earlier offline packages without these fields remain readable. No user progress tables are migrated. Package wire schema remains version 1 with optional keys.
- Library typing is a separate, manual dashboard draft operation. First inspect the draft for unrelated changes. Publish the library only through its normal review and publication procedure when authorized. To roll back the declarations, use the existing section Type dropdown to revert the draft and review the effect on published relationships before publishing it.
- If the Phase 05 app must be rolled back, the previous reader ignores the optional wire keys. Its disposable content cache may need to be rebuilt from retained package files when downgrading. Restore a server backup only as an authorized recovery action. For a content-level undo after new editorial publication, prepare an ordinary draft that removes or restores the editorial fields and use the current review and readiness gates.
- The independent Qudsi package entry-ID fix is tracked in PR #156. It is not incorporated into this branch. The new metadata and review workflow make no assumptions about which suggested terms, narrators or warnings should be approved. Confirm the intended sources are registered and permitted before publishing any converted drafts.
