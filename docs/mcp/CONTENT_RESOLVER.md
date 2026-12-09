# Canonical Content Resolver

Implementation: `catalogResolveOne()` / `catalogResolveMany()` in `hosting/admin/catalog.php`.

## 1. Accepted references

| Form | Example | Resolves to |
|---|---|---|
| Canonical id | `hadith:mh:nawawi-1` | exact record |
| Quran verse | `2:255` | `quran_verse` |
| Quran range | `2:255-257` | `quran_verse_range` (a one-verse range is stored as a verse) |
| Tafsir | `ar-tafsir-ibn-kathir:2:255` | `tafsir` (work must be in the trusted registry and the verse must exist) |
| Hadith | `mh:nawawi-1`, `hadeethenc:4` | `hadith` when it exists in the hadith store |
| Library episode | `seerah/s1/ep1` | `seerah_episode` |
| Companion episode | `sahaba/c1` | `companion_story` |
| Academy lesson | `FND-AQD-01` | `academy_lesson` |
| Surah | `2` | `quran_surah` |
| Any other catalog id | `article:article-1` | the record of that type |

The resolver tries, in order:

1. an explicit `contentType` + `originalId`;
2. a canonical id;
3. an exact original id in any type;
4. the Quran/tafsir grammar (verses are not enumerated in the index);
5. `NOT_FOUND`.

## 2. Ambiguity

If a raw reference matches records of more than one type, the answer is `AMBIGUOUS` with the candidate list. Example: an article and a lesson both carry the id `x-1`; `catalog_resolve_id("x-1")` returns both and asks for `contentType`, while `catalog_resolve_id("x-1", contentType: "lesson")` resolves.

## 3. Result codes

| Code | Meaning |
|---|---|
| `OK` (success) | resolved; `record` returned |
| `NOT_FOUND` | no record and no valid grammar |
| `AMBIGUOUS` | several types match; candidates returned |
| `UNPUBLISHED` | `requirePublished: true` and the record is not published |
| `UNSUPPORTED_TYPE` | unknown content type |
| `REVISION_MISMATCH` | requested revision differs from the record revision |
| `UNRESOLVED` | a relationship/import reference could not be resolved |

A failed resolution **never** creates a placeholder record.

## 4. Revision and publication checks

`catalog_resolve_id` accepts `revision` and `requirePublished`. Used by relationship validation with `sourceRevision`/`targetRevision`:

- if the stored revision is known and differs → `REVISION_MISMATCH`;
- if the target is not published, the relationship may still be saved as a draft, but the preview reports it in `publicationBlockers`. It cannot be published by MCP.

## 5. Language and media

The resolver returns the record's `availableLanguages` and `availableMedia`. It does not promise text in a language the store lacks. `catalog_get_item(includeText: true)` returns the text that exists, or `null`; it never translates or generates.

## 6. Batch resolution

`catalog_resolve_ids` / `catalog_validate_references` accept up to 50 references and return one result per reference plus a `missing` list. The order is preserved.

## 7. Legacy ids

- Hadith legacy ids are found because `catalogHadithSource()` reads the hadith store and preserves `originalId`; the hadith store's own `legacy_id` lookup is used where it exists.
- Academy aliases are the academy ids themselves; `academy-model.php` owns their grammar.
- Library ids are preserved verbatim.
- Imported aliases can be added to `catalog_aliases` (alias, content type, original id, source). No alias is invented by the server.

## 8. What is not resolved

- Ramadan/Tafsir Journey content that has not been imported: `NOT_FOUND`.
- A tafsir work not in the trusted registry: `NOT_FOUND` (a well-formed but untrusted slug is not accepted).
- A hadith id not in the hadith store: `NOT_FOUND`.
- A library episode in a section whose owner did not declare a `contentType`: it is still a `library_episode`, but not a seerah/companion/prophet record.
