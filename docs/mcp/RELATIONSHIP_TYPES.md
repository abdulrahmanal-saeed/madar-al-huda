# Relationship Types Registry

Implementation: `relationshipTypes()` in `hosting/admin/relationships-v2.php`; read with `relationships_list_types`.

A type is not a synonym for another. The registry records:

- stable `code`, Arabic/English labels, description;
- allowed `sourceTypes` / `targetTypes` (`null` means any catalog type);
- `direction` (`directed` or `symmetric`) and `inverse`;
- `evidenceLevel` (`direct` / `thematic` / `structural`);
- `requiresEvidence` (enforced before saving);
- `reviewRequired`;
- `displayBehavior` (`inline`, `section`, `hidden`);
- `duplicateRule`.

## Existing hadith types (kept)

| Code | Meaning | Notes |
|---|---|---|
| `exact_narration` | same narration | symmetric; narration-bearing types only |
| `excerpt` | one quotes part of the other | directed; narration types |
| `related_narration` | related narration, not identical | symmetric; narration types |
| `supporting_evidence` | source is evidence for target | **requires evidence**; never inferred |
| `thematic` | shared topic only | symmetric; **not evidence**; never auto-promoted |

The hadith tools keep their own stricter rules: narration types may only target a narration-bearing type (hadith, adhkar, hisn, merit). The universal engine preserves the same idea through `sourceTypes`/`targetTypes` on these five codes.

## Universal additions

| Code | Direction | Evidence | Purpose |
|---|---|---|---|
| `explanation` | directed | thematic | source explains target |
| `tafsir_of` | directed | **required** | tafsir → Quran verse/range |
| `mentioned_in` | directed | thematic | source is mentioned in target |
| `historical_context` | directed | thematic | context, not proof |
| `practical_application` | directed | thematic | application of the target |
| `fiqh_ruling` | directed | **required** | ruling-bearing source → issue/verse/hadith |
| `biography` | directed | thematic | biographical link |
| `related_story` | symmetric | thematic | related story |
| `prerequisite` | directed | structural | target is learned before source |
| `next_in_sequence` | directed | structural | sequence order |
| `related_lesson` | symmetric | thematic | related lesson |
| `related_article` | symmetric | thematic | related article |
| `related_activity` | symmetric | thematic | related academy activity |
| `related_quiz` | symmetric | thematic | related quiz/assessment |
| `further_reading` | directed | thematic | optional reading |
| `related_adhkar` | symmetric | thematic | related remembrance |
| `related_dua` | symmetric | thematic | related dua |
| `related_name_of_allah` | symmetric | thematic | related name |
| `curriculum_alignment` | directed | structural | academy/lesson alignment with target |
| `seasonal_relevance` | directed | thematic | Ramadan/season relevance, not proof |

## Semantic guarantees

- `thematic` is **not** evidence. It is never converted to `supporting_evidence`.
- `supporting_evidence`, `exact_narration`, `excerpt`, `related_narration`, `tafsir_of` and `fiqh_ruling` require evidence at save time.
- `curriculum_alignment`, `prerequisite` and `next_in_sequence` are structural: they organize learning, not religious ruling.
- `historical_context`, `seasonal_relevance` and `practical_application` are marked thematic and never count as direct evidence in reports.
- A pair may carry more than one type; the preview warns when the same pair already has another type, but allows it because the meaning differs.

## Inverse behaviour

| Type | Inverse |
|---|---|
| `excerpt` | `excerpt_of` (reserved, not auto-created) |
| `explanation` | `explained_by` (reserved) |
| `tafsir_of` | `has_tafsir` (reserved) |
| `mentioned_in` | `mentions` (reserved) |
| `prerequisite` | `requires` (reserved) |
| `next_in_sequence` | `previous_in_sequence` (reserved) |
| symmetric types | themselves; one record serves both directions |

The engine does not materialise inverse rows automatically; graph reads traverse both directions.

## Duplicate rules

- Deterministic id over the pair + type; symmetric pairs sorted.
- Same pair + same type = duplicate/unchanged; never a second row.
- Same pair + another type = legitimate, warned.
- Same logical pair in a legacy store = `DUPLICATE_LEGACY`; nothing is copied.
