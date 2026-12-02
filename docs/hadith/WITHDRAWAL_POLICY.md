# Withdrawal policy: what happens to content that stops being publishable

## Eligibility (the one rule)
Users may receive a hadith only while it is **published** and every source it cites **allows redistribution**; its book must be published and visible. Every public path applies this rule to the *current* state, never to what was true when something was built:

| Path | How |
|---|---|
| Catalogue counts, per-chapter counts, entry lists, positions, search results and snippets, online record | the published index (`hadith_published_index.eligible`), refreshed on every request and re-derived for all rows whenever any source's right changes |
| Relationships | source hadith eligible, target published (and, for a hadith target, eligible), evidence sources still allowed |
| Package manifest and download | a stored package is judged by `hadithPackageWithdrawal()` on every request (see below) |

## Packages that were already built
Each package records which hadiths (`hadith_package_members`), sources (`source_ids`), embedded relationships (`hadith_package_relationships`) and the sources their evidence cites (`rel_source_ids`) it holds. **Every stored valid version is judged on its own**, by book *and* version. A version is withdrawn — not downloadable even by its exact URL — when:

| Reason | Meaning |
|---|---|
| `book_unavailable` | its book is no longer published or is hidden |
| `hadith_withdrawn` | a hadith it holds is no longer published (unpublished, archived) |
| `rights_changed` | a source it relies on no longer allows redistribution |
| `relationship_withdrawn` | a relationship written into it is no longer publishable: its record was unpublished, its hadith or target is no longer eligible/published, or a source its evidence cites no longer allows redistribution |

A withdrawn package is judged afresh each time: restoring the right or republishing makes the same file eligible again. A corrected (re-published) hadith revision does *not* withdraw a package; the dashboard flags `package_out_of_date` and a person rebuilds. Package downloads are served `Cache-Control: private, no-cache` (revocable), not immutable.

The manifest lists **every withdrawn version** under `withdrawn: [{id, version, reason}]` (served even when no package is listed) and offers, in `packages`, the **newest eligible** version of each book. A newer eligible version therefore never hides a withdrawn older one: a device holding 1.0.0 is told it is withdrawn while 1.0.1 is offered as the replacement. The dashboard shows `package_withdrawn` and `rights_blocked` warnings; a rebuild stays blocked by the licence gate until the cause is fixed.

## Previously installed offline content (policy)
1. **Online**: the next time the app fetches the manifest (opening the Books tab) and it names the *installed version* of a book as withdrawn, the app **removes that package and its stored files from the device** — even if a newer eligible version exists; a different installed version is left alone and shows a notice («“X” was withdrawn by the publisher and removed from this device. Your favorites and progress are kept.», plus «A corrected version is available to download.» when a replacement is listed; the Books tab offers it). A version the manifest lists again is never removed.
2. **Offline**: nothing can be known, so an installed book stays readable until the next check. This is the only window in which withdrawn content can still be read, and it ends at the first successful manifest fetch.
3. A withdrawn **bundled** version is not reinstalled from the app assets (`withdrawn.json`, kept as `id@version`) until the server lists that same version again.
4. Favorites, reading positions and progress are never deleted (they live in `user.sqlite`, keyed by stable id).
5. Rationale: a single withdrawn hadith removes its whole book from the device until the rebuilt package is available — deliberately conservative, because a package is verified as a unit (SHA-256) and cannot be edited on the device. A rebuilt package (same book, new version) replaces it by the normal update path.
