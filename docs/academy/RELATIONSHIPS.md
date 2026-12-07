# Academy relationships (ACA-17)

A lesson can point to something the app already has. There is no new engine: the target stays in its own store and opens in its own screen.

| Target type | Reference grammar | App opens |
|---|---|---|
| `quran_verse` | `surah:ayah`, checked against the real verse counts (114 surahs, 6236 verses) | the verse in the Mushaf |
| `hadith` | id (`[A-Za-z0-9._:-]`, ≤ 64) | the hadith by id |
| `adhkar` | group id | the remembrance group |
| `fiqh_issue`, `article`, `seerah_episode` | id | the section list (those screens have no per-item link yet) |

## Lifecycle
- Import (`relationships` in the package): a bad grammar is quarantined. A verse enters `resolved` (its grammar is the whole check); everything else enters `unresolved`.
- A person marks a link `resolved` / `rejected` in the dashboard (tab «الروابط», roles owner/reviewer/editor, audited) after checking the target in its own section. MCP can only read (`academy_list_relationships`).
- The feed carries `links: [{targetType, targetRef}]` on a **published** lesson, resolved links only, no notes. Withdrawing the lesson removes them. Depth is one: a target is never expanded into its own links.

## Not done
- Existence is checked on the server only for `hadith` (id or legacy id) and `fiqh_issue` (id, number or slug): marking such a link `resolved` is refused when the target is not in its store, and `academy_validate_relationships` reports a link whose target is gone. `adhkar`, `article` and `seerah_episode` are not stored in this database, so they stay a human check. A store that does not exist on a host counts as unknown, not missing. Whether a target is published is not checked.
- No per-item screens for fiqh issues, articles and story episodes (they open the section).
- Links from quizzes, activities and flashcards (only lessons are linked).
- Not looked at in a browser; app opening of a verse/hadith/group is tested through routes, not on a device.
