# Withdrawal policy: what happens to content that stops being publishable

## Eligibility (the one rule)
Users may receive a hadith only while it is **published** and every source it cites **allows redistribution**; its book must be published and visible. Every public path applies this rule to the *current* state, never to what was true when something was built:

| Path | How |
|---|---|
| Catalogue counts, per-chapter counts, entry lists, positions, search results and snippets, online record | the published index (`hadith_published_index.eligible`), refreshed on every request and re-derived for all rows whenever any source's right changes |
| Relationships | source hadith eligible, target published (and, for a hadith target, eligible), evidence sources still allowed |
| Package manifest and download | a stored package is judged by `hadithPackageWithdrawal()` on every request (see below) |

## Packages that were already built
Each package records which hadiths (`hadith_package_members`) and sources (`source_ids`) it holds. It is withdrawn — not listed in `packages`, not downloadable even by its exact URL, old versions included — when:

| Reason | Meaning |
|---|---|
| `book_unavailable` | its book is no longer published or is hidden |
| `hadith_withdrawn` | a hadith it holds is no longer published (unpublished, archived) |
| `rights_changed` | a source it relies on no longer allows redistribution |

A withdrawn package is judged afresh each time: restoring the right or republishing makes the same file eligible again. A corrected (re-published) hadith revision does *not* withdraw a package; the dashboard flags `package_out_of_date` and a person rebuilds. Package downloads are served `Cache-Control: private, no-cache` (revocable), not immutable.

The manifest lists withdrawn books under `withdrawn: [{id, version, reason}]` (it is served even when no package is listed). The dashboard shows `package_withdrawn` and `rights_blocked` warnings; a rebuild stays blocked by the licence gate until the cause is fixed.

## Previously installed offline content (policy)
1. **Online**: the next time the app fetches the manifest (opening the Books tab) and it names an installed package as withdrawn, the app **removes that package and its stored files from the device** and shows a notice («“X” was withdrawn by the publisher and removed from this device. Your favorites and progress are kept.»). A book the manifest lists again is never removed.
2. **Offline**: nothing can be known, so an installed book stays readable until the next check. This is the only window in which withdrawn content can still be read, and it ends at the first successful manifest fetch.
3. A withdrawn **bundled** book is not reinstalled from the app assets (`withdrawn.json`) until the server lists it again.
4. Favorites, reading positions and progress are never deleted (they live in `user.sqlite`, keyed by stable id).
5. Rationale: a single withdrawn hadith removes its whole book from the device until the rebuilt package is available — deliberately conservative, because a package is verified as a unit (SHA-256) and cannot be edited on the device. A rebuilt package (same book, new version) replaces it by the normal update path.
