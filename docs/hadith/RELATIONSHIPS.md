# Verified relationships

A relationship links a hadith to other content. It is its own record (`kind: relationship`) with immutable revisions and the same human lifecycle as every hadith record: **draft → pending review → approved → published**. Nothing is inferred from similar wording and nothing here approves or publishes automatically.

## Record
| Field | Rule |
|---|---|
| `id` | `rel-<24 hex>` derived from (`sourceHadithId`, `targetType`, `targetId`, `relationType`): the same link cannot be saved twice and the id is stable |
| `sourceHadithId` | stable id of the hadith it is shown on; must exist |
| `targetType` | `quran_verse`, `tafsir`, `fiqh_issue`, `adhkar`, `hisn`, `merit`, `article`, `lesson`, `quiz`, `name_of_allah`, `seerah_episode`, `companion_story`, `hadith` |
| `targetId` | verse `2:255` or `2:255-257` (range checked against the surah's real length); tafsir `<tafsir-id>:2:255` where `<tafsir-id>` is in the **trusted registry** (`HADITH_TAFSIR_REGISTRY`: `ar-tafsir-ibn-kathir`, `ar-tafsir-al-tabari`); hadith a stable id; seerah/companion `<section-id>/<episode-id>` of a library series **declared** as `seerah` / `companions` (dashboard: section → «نوع القسم») and visible; the others the library record's id (a quiz is a lesson that has questions; a Hisn topic is its **stable id**, never its position — see below) |
| `relationType` | `exact_narration`, `excerpt`, `related_narration` (a hadith, or the wording of a remembrance: `adhkar`, `hisn`, `merit`), `supporting_evidence`, `thematic` |
| `description` | bilingual editorial wording (never the hadith's own text); Arabic required to publish |
| `evidence` | up to 10 of `{sourceId, reference, note{ar,en}}`; at least one with a source, reference or note is required to publish |
| revision / review status | the item's revision and status (`draft`, `pending_review`, `approved`, `published`, …) |

## Hisn al-Muslim topic ids
Topics are reordered, inserted and deleted, so a position can never identify one. The seed's topics already carry ids (`daily`, `relief`…); `hosting/admin/hisn-ids.php` guarantees every topic has one and never changes an existing one: a topic without an id gets `hisn-<10 hex>` derived from its own titles and chapters (a `-2`… suffix only if two different topics would collide). It runs once at deploy over the stored draft **and** published library (so both agree on each topic's id, recorded in `maintenance`), and on every dashboard save/publish for topics added since. Editing a topic (even its title) keeps its id. A bare number is refused as a Hisn target, a deleted topic simply reports a broken link, and `hisn_ids_test.php` / `hadith_relationship_navigation_test.dart` prove a link keeps opening the same topic after reordering, inserting and deleting. The app reads the id (`HisnTopic.id`) and opens the topic by id.

## Validation
- **Structure** on every save; **the hadith and the target must exist** before a draft is saved (a broken link is never stored). A tafsir id must be in the trusted registry (a well-formed name is not verification) and its verse real; a seerah episode / companion story must be in a series of that declared type.
- **Publication gates** (`hadithPublishErrors`): the hadith is published, the target is **published** (library published payload, published hadith, published fiqh issue), evidence present. The workflow itself requires approval first: an unapproved relationship cannot be published.
- **Duplicates**: the derived id makes the same link one record; the same pair with another relation type is a different link and is flagged.

## What users receive (one rule for every public path)
A hadith is *eligible* when it is published **and** every source it cites still allows redistribution. Book counts, entry lists, search results and snippets, the online record, relationships and downloadable packages all use that one rule, evaluated against the current rights (the published index re-derives eligibility whenever any source's right changes). Labels shown with a link (the target's title) come from the **published** revision / published library only, never from a draft.
Only relationships whose own record is published **and** whose hadith and target are still published. They ride in the book package (`relationships`, counted in `package.counts`, part of the content hash so a rebuild is planned when one is published) and in the online `hadith-record` feed. If a target stops being published, the link disappears from what users receive; the record itself is untouched.

## MCP tools (drafts only)
`hadith_list_relationships`, `hadith_validate_relationships`, `hadith_preview_relationships`, `hadith_commit_relationships` (preview token + `ownerConfirmed`). The generic `hadith_get_item(s)` also reads them. No tool reviews, approves or publishes.

## Dashboard
«العلاقات | Relationships» tab: list by status/hadith, publication blockers per record, the review steps, and a JSON draft form that fills in the derived id.

## App
The hadith page shows «Related content»: description, relation type, target type, evidence. Each link opens its **exact item by id**: the article, the lesson (or its quiz), the name of Allah, the dhikr, the Hisn al-Muslim topic (expanded and scrolled into view), the merit, the comparative fiqh issue, the verse (tafsir opens at its verse), the library episode (series + season + episode number, from the server's `targetLocator`), or the hadith in the reader. When this device does not have the item, nothing opens and the reader is told so. A hadith target is disabled with an explanation when it is neither installed nor online.
