# Broken Legacy Relationships Report

## Before the fix

`knowledge_graph_validation_report` returned **11 broken**, 0 conflicts, 0 duplicates, 0 unresolved. Every row was `legacy_hadith` and every problem was `target: NOT_FOUND`.

All 11 targets were inspected through the live MCP. They are the same root cause:

| Relationship id | Target type/id | Publication |
|---|---|---|
| `rel-2348d7c7c47fc33956cd0952` | `seerah_episode:s-9ca73c08c3bd/ep-9b4f5350c00d0787` | draft |
| `rel-3a97246d2eefac5f69090d1e` | `seerah_episode:s-9ca73c08c3bd/ep-8bfe17e323d8bd40` | draft |
| `rel-3cc66471c4a5792964a6172c` | `seerah_episode:s-9ca73c08c3bd/ep-7d5ca005829e2b3c` | draft |
| `rel-3db0b70d7ad9024192a2a8b2` | `seerah_episode:s-9ca73c08c3bd/ep-a1759a4017bb1ef0` | draft |
| `rel-991ab915fcd78fe04c64dabc` | `seerah_episode:s-9ca73c08c3bd/ep-62bd45dddcc628fa` | draft |
| `rel-b52035b5480a3f4b60616b13` | `seerah_episode:s-9ca73c08c3bd/ep-a1759a4017bb1ef0` | draft |
| `rel-c5adb25d14ab7ce0d22eb346` | `seerah_episode:s-9ca73c08c3bd/ep-730a26daa29d546e` | draft |
| `rel-e0dad274309afdbcdd2e33d9` | `seerah_episode:s-9ca73c08c3bd/ep-9b4f5350c00d0787` | draft |
| `rel-eabcb57bc1e46d86fd36cb92` | `seerah_episode:s-9ca73c08c3bd/ep-a1759a4017bb1ef0` | draft |
| `rel-eb007e72c04ba7a0ca48820d` | `seerah_episode:s-9ca73c08c3bd/ep-8ff32a42171e9c23` | draft |
| `rel-ebca82a1d2b4b8c1521caa62` | `seerah_episode:s-9ca73c08c3bd/ep-62bd45dddcc628fa` | draft |

All are draft; none is published. No relationship row was edited.

## Root cause

The catalog indexed series episodes as `section/season/episode`, while the legacy relationship target was already `section/episode`. The content existed; the index id did not match. The targets are real published library episodes.

## Fix

`catalogLibrarySource()` now uses the stable `section/episode` form for series episodes and keeps the season in `parentId`/`seasonId`. The resolver accepts both forms and the declared section alias. The legacy adapter keeps its ids, evidence, description, revision and draft/published state.

## After the fix (expected)

All 11 targets resolve to the same published `seerah_episode` records; `broken` becomes 0. The code path is covered by `catalog_test.php`. The production value is verified after the authorised deployment by `knowledge_graph_validation_report`, which now also returns source/target details and the error code for any remaining row.

## If a row remains broken

A target that is genuinely absent from the published/draft library is queued with `relationships_preview_broken_queue` / `relationships_commit_broken_queue` (or the graph-page button). Queueing records the missing target for an editor; it does not delete, change, republish or retarget the relationship. Retargeting requires owner confirmation and a new reviewed draft.
