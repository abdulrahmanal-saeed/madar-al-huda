# Verified relationships

A relationship links a hadith to other content. It is its own record (`kind: relationship`) with immutable revisions and the same human lifecycle as every hadith record: **draft → pending review → approved → published**. Nothing is inferred from similar wording and nothing here approves or publishes automatically.

## Record
| Field | Rule |
|---|---|
| `id` | `rel-<24 hex>` derived from (`sourceHadithId`, `targetType`, `targetId`, `relationType`): the same link cannot be saved twice and the id is stable |
| `sourceHadithId` | stable id of the hadith it is shown on; must exist |
| `targetType` | `quran_verse`, `tafsir`, `fiqh_issue`, `adhkar`, `hisn`, `merit`, `article`, `lesson`, `quiz`, `name_of_allah`, `seerah_episode`, `companion_story`, `hadith` |
| `targetId` | verse `2:255` or `2:255-257` (range checked against the surah's real length); tafsir `<tafsir-id>:2:255`; hadith a stable id; seerah/companion `<section-id>/<episode-id>`; the others the library record's id (a quiz is a lesson that has questions) |
| `relationType` | `exact_narration`, `excerpt`, `related_narration` (hadith ↔ hadith only), `supporting_evidence`, `thematic` |
| `description` | bilingual editorial wording (never the hadith's own text); Arabic required to publish |
| `evidence` | up to 10 of `{sourceId, reference, note{ar,en}}`; at least one with a source, reference or note is required to publish |
| revision / review status | the item's revision and status (`draft`, `pending_review`, `approved`, `published`, …) |

## Validation
- **Structure** on every save; **the hadith and the target must exist** before a draft is saved (a broken link is never stored). A tafsir's book id is checked for its shape only (the texts are not on this server); its verse is checked.
- **Publication gates** (`hadithPublishErrors`): the hadith is published, the target is **published** (library published payload, published hadith, published fiqh issue), evidence present. The workflow itself requires approval first: an unapproved relationship cannot be published.
- **Duplicates**: the derived id makes the same link one record; the same pair with another relation type is a different link and is flagged.

## What users receive
Only relationships whose own record is published **and** whose hadith and target are still published. They ride in the book package (`relationships`, counted in `package.counts`, part of the content hash so a rebuild is planned when one is published) and in the online `hadith-record` feed. If a target stops being published, the link disappears from what users receive; the record itself is untouched.

## MCP tools (drafts only)
`hadith_list_relationships`, `hadith_validate_relationships`, `hadith_preview_relationships`, `hadith_commit_relationships` (preview token + `ownerConfirmed`). The generic `hadith_get_item(s)` also reads them. No tool reviews, approves or publishes.

## Dashboard
«العلاقات | Relationships» tab: list by status/hadith, publication blockers per record, the review steps, and a JSON draft form that fills in the derived id.

## App
The hadith page shows «Related content»: description, relation type, target type, evidence. A hadith target opens in the reader (installed or online; disabled with an explanation when neither); a verse opens the Quran at the verse; the other targets open their library section. All of them work offline when the content is on the device.
