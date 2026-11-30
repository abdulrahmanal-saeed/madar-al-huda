# Hadith encyclopedia — migration plan

**Tasks:** `P05H-02`, `P05H-03` · **Rule:** no user data is lost, and older app builds keep working.

## From the current section (≤ build with `hadith.favorites.v1`)

| Data | Today | After PR 2 | Downgrade safety |
|---|---|---|---|
| Favorites | `hadith.favorites.v1`: comma-separated HadeethEnc ids in shared preferences | Also in `user.sqlite` as `hadeethenc:<id>` with `favorite = 1` | `hadith.favorites.v1` is never deleted and stays the source of truth for legacy ids; every toggle writes both. An older build still reads its favorites. |
| Visited hadith cache | JSON files in `<support>/hadeethenc/` | Unchanged; still used as the transition fallback | — |
| Hadith ids | HadeethEnc numeric ids in routes, favorites and adhkar links | Unchanged. Local records keep them in `legacy_id`; `byLegacyId` resolves them | — |

### Favorites import
1. When `user.sqlite` opens and the meta key `legacy_favorites_synced` is missing, every id in `hadith.favorites.v1` is written as `favorite = 1` for `hadeethenc:<id>`.
2. On every later open, the legacy ids in `user.sqlite` are reconciled with `hadith.favorites.v1` (the key wins), so a change made by an older build after a downgrade and upgrade is not lost.
3. The import is idempotent; running it twice changes nothing.

## Stable id mapping
- Records imported from HadeethEnc: `stable_id = "hadeethenc:" + id`, `legacy_id = id`.
- Records created in the Madar admin: `stable_id = "mh:" + <server id>`.
- A stable id is never reassigned. If a record is withdrawn, its id is retired, and user progress that points to it is kept and shown as "no longer available" rather than deleted.

## Schema migrations
- `content.sqlite` and `user.sqlite` each track `PRAGMA user_version`.
- Content: if a migration fails or the file fails `PRAGMA quick_check`, the file is deleted and rebuilt from the package files kept under `<support>/hadith/packages/`.
- User: migrations only add tables or columns. If the file is corrupt, it is renamed to `user.sqlite.corrupt-<timestamp>` (kept for recovery), a new file is created, and favorites are restored from `hadith.favorites.v1`.

## Rollback
- **Content:** an install that fails leaves the previous package rows in place (single transaction). The previous package file is deleted only after the new one is committed.
- **App downgrade:** older builds ignore `<support>/hadith/` and keep using `hadith.favorites.v1` and the online API.
- **Server (PR 3):** published package versions are immutable; rolling back publishes the previous content as a new version, so devices update forward.

## Verification
- Unit tests cover the favorites import, reconciliation, re-running, and user data surviving a content wipe (`apps/mobile/test/features/hadith/`).
- Unit tests do not prove the migration on a real upgrade. Before release, install the current Play/dev build, add favorites, upgrade to the new build, then enable airplane mode and check favorites and installed books. Record the result in [QA_REPORT.md](QA_REPORT.md) (added in PR 2).
