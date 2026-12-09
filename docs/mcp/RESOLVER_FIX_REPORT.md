# Content Resolver Fix Report

## Before → after

| Reference | Before | After |
|---|---|---|
| `2:255` | OK | OK |
| `2:255-257` | OK | OK |
| `ar-tafsir-ibn-kathir:2:255` | OK | OK |
| `FND-AQD-01` | OK | OK |
| `mh:nawawi-1` | `NOT_FOUND` | resolves through the real Nawawi book entry index to its stable `hadeethenc:*` id |
| `seerah/s1/ep1` | `NOT_FOUND` | remains `NOT_FOUND` (documentation placeholder; `ep1` is not a stored episode) |
| `s-9ca73c08c3bd/ep-9b4f5350c00d0787` | `NOT_FOUND` | OK (the stable two-part series id) |
| `s-9ca73c08c3bd/s1/ep-9b4f5350c00d0787` | `NOT_FOUND` | OK (three-part alias) |
| `seerah/ep-9b4f5350c00d0787` | `NOT_FOUND` | OK (declared-section alias) |
| `QTJ-001` | `NOT_FOUND` | remains `NOT_FOUND` until a Tafsir Journey package is imported |

## Implementation

`catalogLegacyHadithStableIds()`:

- accepts `mh:<collection>-<number>`;
- looks for an exact book id, then a unique book id with that prefix (`nawawi` → `nawawi-40`);
- reads `hadith_entry_index(book_id, number)` and returns the distinct stable ids;
- if several editions map to different ids, the resolver returns ambiguity rather than choosing one.

`catalogEpisodeVariants()` / `catalogSectionAlias()`:

- the stored form is `<section>/<episode>`;
- accepts `<section>/<season>/<episode>`;
- maps a declared type token (`seerah`, `sirah`, `companions`, `sahaba`, `prophets`) to the real stable section id from the published/draft library;
- does not invent a season or episode number.

## Why `seerah/s1/ep1` is still missing

Production's section is `s-9ca73c08c3bd`, its season is not `s1`, and its episodes have stable ids such as `ep-9b4f5350c00d0787`. Treating `s1` as "the first season" or `ep1` as "the first episode" would be a guess and could link the wrong content. The example is documented as illustrative. The real stable id and its aliases resolve.

## Tests

`catalog_test.php` covers:

- stable two-part episode id;
- three-part alias;
- declared-section alias;
- placeholder remains `NOT_FOUND`;
- legacy `mh:<book>-<number>` through the entry index;
- batch and single resolution share the same code path;
- wrong/unknown ids remain `NOT_FOUND`, never fabricated.
