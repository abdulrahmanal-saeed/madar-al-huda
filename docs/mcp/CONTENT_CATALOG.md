# Universal Content Catalog

Implementation: `hosting/admin/catalog.php`, exposed by `catalog_*` tools in `catalog-agent.php`.

## 1. Principle

The catalog is a **reference index**. It does not hold a second copy of any content. Each record is assembled at read time from the store that owns it:

| Content | Owning store |
|---|---|
| `quran_surah`, `quran_verse`, `quran_verse_range` | Tanzil metadata + verse grammar (`quran-surahs.php`) |
| `tafsir` | trusted work registry (the app opens it through the Quran service) |
| `hadith_book`, `hadith_chapter`, `hadith` | `hadith_items` + `hadith_revisions` |
| `fiqh_category`, `fiqh_issue` | `fiqh_categories`, `fiqh_issues`, `fiqh_revisions` |
| `adhkar`, `hisn`, `dua`, `merit`, `name_of_allah`, `article`, `lesson`, `quiz`, library series/episodes | library draft/published JSON |
| `academy_*` | `academy_items` + `academy_revisions` |
| `ramadan_session`, `tafsir_journey_unit`, `tafsir_media_episode`, `future_journey_session` | package metadata overlay only (no local store yet) |

Adding a content type is a registry entry plus a source adapter. The relationship engine reads `catalogTypes()` and needs no redesign.

## 2. Supported types

`catalog_list_types` returns the live registry. The list includes every type in the brief and two extension types for undeclared library series (`library_series`, `library_episode`). The mapping from the brief's names:

- `seerah_season` / `seerah_episode` → library sections whose owner declared `contentType: seerah`.
- `companion_story` / `companion_episode` → library sections declared `companions`. `companion_story` keeps the existing `<section>/<episode>` id used by hadith relationships.
- `prophet_story` / `prophet_episode` → declared `prophets` or `prophet_stories`.
- `quiz` → a lesson that has questions (same source row, distinct content type).
- `academy_assessment` → academy `quiz` and `exam` items.
- `ramadan_session`, `tafsir_journey_unit`, `tafsir_media_episode`, `future_journey_session` → only imported package metadata; resolving one before import returns `NOT_FOUND`, not a fake record.

## 3. Record shape

Every record has the fields required by the brief:

`canonicalId`, `originalId`, `contentType`, `sectionId`, `parentId`, `title.ar/en`, `description.ar/en`, `topics`, `keywords`, `difficultyLevel`, `learningObjectives`, `sequenceOrder`, `prerequisites`, `availableLanguages`, `availableMedia`, `estimatedReadingDuration`, `actualAudioDuration`, `actualVideoDuration`, `sourceReferences`, `contentRevision`, `publicationStatus`, `scientificReviewStatus`, `linguisticReviewStatus`, `rightsStatus`, `publicationBlockers`, `publicEligibility`, `sourceLocation`, `lastVerifiedAt`.

Unknown is `null` (or `[]` for lists). The catalog never guesses:

- no duration for a record whose store has none;
- no language unless a bilingual field is actually populated;
- no review status for an unreviewed draft (`not_reviewed`);
- no rights status unless known (`null`).

`originalId` is preserved exactly. `canonicalId` is `<contentType>:<originalId>` (for example `hadith:mh:nawawi-1`, `academy_lesson:FND-AQD-01`, `seerah_episode:seerah/s1/ep1`). The prefix makes the type explicit; it is not a new operational id inside the source store.

## 4. Metadata overlay

Table `catalog_metadata` (`content_type`, `original_id`) stores descriptive corrections: section/parent, titles, descriptions, topics, keywords, difficulty, objectives, sequence, prerequisites, languages, media, durations, source references, linguistic review, rights, source location, verification time, plus publication/review labels when an import legitimately carries them.

- Source text (`body`, `wording`, `text`, fiqh answer, hadith text) is **not** an editable field. Sending it fails validation with `unknown field`.
- `catalog_preview_metadata_updates` validates and returns a token; `catalog_commit_metadata_updates` writes all updates in one transaction.
- An existing metadata row requires its `expectedRevision`; the preview reports a conflict instead of overwriting silently.
- An imported `publicationStatus` never promotes locally owned content: the owning store decides publication. For package-owned types the overlay is the only source, so its status is accepted as catalog metadata (still not an app publication).
- `contentRevision` of the overlay is the metadata revision; the source record keeps its own `contentRevision`/revision.
- A package may define records only for package-owned types (`extensible: true`). For a locally owned type, the record must already resolve in its store.

## 5. Search

`catalog_search` matches title, description, topic, keyword, original/canonical id in Arabic and English.

Arabic matching folds tashkeel, tatweel, alef/ya/ta-marbuta variants and case **for the comparison only**. Stored text is never modified. `catalog_test.php` verifies `الصباح` and `الصَّبَاح` find the same record.

Filters: content type, section, language, publication status, scientific review status, media availability, max duration, difficulty, parent id, free query. Results are summaries (no text) by default; `catalog_get_item(includeText: true)` returns the source text when the caller needs it.

## 6. Pagination and size

- `limit` ≤ 50, `offset` or `cursor`; answers include `pagination.nextCursor` when more rows exist.
- Batch reads/resolution ≤ 50 ids.
- Answers larger than 262,144 bytes are refused with a request for a smaller page.
- `catalog_get_items` reports `missing` separately; it never synthesizes an item.

## 7. Publication and review states

`publicationStatus` is one of `draft`, `pending_review`, `approved`, `published`, `rejected`, `withdrawn`, `archived`, `unavailable`, or `null` when the source cannot tell. Library presence in the published payload is the criterion for `published`; hadith/fiqh/academy use their own status and `published_revision`.

`scientificReviewStatus` is one of `not_reviewed`, `pending`, `in_review`, `approved`, `changes_requested`, `rejected`. A structural success is not a scholarly approval; the reports keep them separate.

## 8. Eghtanem Waqtak reads

Implemented in `catalogAgentPoolCall()`:

- `catalog_get_eligible_content` — published + publicly eligible + language/topic/difficulty/mode + available minutes.
- `catalog_search_by_duration` — only records with a known duration; returns the basis (`estimatedReadingDuration`, audio seconds/60, video seconds/60).
- `catalog_search_by_topic`, `catalog_get_learning_sequence`, `catalog_get_prerequisites`, `catalog_get_related_learning_items`.
- `catalog_get_media_availability`, `catalog_get_content_pool_coverage` (auditable ratios).

Drafts are excluded unless `includeDrafts: true` is explicitly requested for preparation. No duration is estimated from word count or invented.

## 9. Coverage

`catalog_get_coverage` / `knowledge_graph_*` return per-section and per-type buckets:

- `unreviewed`
- `reviewed_with_relationships`
- `reviewed_without_relationships`
- `has_proposed_relationships` (draft relations)
- `has_unresolved_references`
- `published`, `with_media`, `with_relationships`

Every ratio includes numerator, denominator, value and calculation. The reports explicitly say that a reviewed record without relationships does not automatically need one.

## Lesson pilot additions

- `hadith_resolve_number` (read): printed number in a book to stable record ids, with an optional wording check. The digits inside a stable id are not the printed number.
