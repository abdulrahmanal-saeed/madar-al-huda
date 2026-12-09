# Academy media manager (ACA-16)

Files live on the Hostinger private storage (`.madar-admin/academy-media/`), never in the app or GitHub.

## Slots and names
A slot is created by the import package (`media: [{lessonId, language, type}]`) and is named like the production file: `FND-AQD-01-AR.mp3`, `FND-AQD-01-EN.mp4`. A file fills a slot only when its name equals the slot id (case is folded). Nothing is matched on a partial name, a Drive id or a folder.

## Ways in
- **Staging folder** (`.madar-admin/academy-media-staging/`, filled by FTP or the file manager): the dashboard's «ربط الملفات» previews, then (with the confirmation box) attaches. Matches fill slots; no-slot or bad names go to the **unmatched queue**; two files for one slot are **ambiguous** and attach nothing; identical content already in the slot is a **duplicate**. Staged files are never deleted.
- **Chunked upload** (JSON, session-authenticated, CSRF, roles owner/reviewer/editor): `academy_media_start` (slot, bytes, sha256) → `academy_media_chunk` (uploadId, offset, binary ≤ 8 MiB, in order) → `academy_media_finish` (optional duration). The size, the SHA-256 and the content type (sniffed, not trusted from the name) are verified before the slot changes; a failed finish removes the partial file. One open upload per slot; sessions expire after 24 h.

## Safety
- Free-space check before every upload and attach, with a 512 MiB reserve; 1 KiB – 1.5 GiB per file.
- Stored under random names, mode 0600, never overwritten: a replaced file stays on disk and shows as «unreferenced» in the dashboard. Nothing is deleted automatically.
- Attaching is audited. Attaching never approves or publishes; a lesson with a file needs the `media` review role.

## Reaching learners
- The lesson entry in the Academy feed gains `media: [{id, language, type, bytes, sha256, durationSeconds?}]` for ready slots (never the private file name).
- `GET ?feed=academy-media&id=FND-AQD-01-AR.mp3` serves the file with byte ranges, only while its lesson is published and the file still has the recorded size. Draft, withdrawn or unknown ids give 404.

## Drive versions, subtitles and images (production import fixes)
- **Names are read, never required:** `FND-AQD-01_AR.mp3`, `FND-AQD-01 AR illustrated v2.mp4` and a file inside `03 - Voiceover AR` are all understood (`-`, `_` or space; language from the name or the folder; `illustrated`/`plain`; `vN`, default v1). The original Drive name is kept.
- **Canonical id per version:** `<lesson>.<AR|EN>.<audio|video|subtitle|image>.<variant>.v<n>`; a pre-existing `FND-AQD-01-AR.mp3` slot maps to `plain.v1`.
- **Active version:** chosen by a person in «الاستيراد من Drive» or by `academy_media_select_active` (audited). Only a slot with a single candidate is filled automatically; otherwise it shows «اختيار مطلوب». v3 is never assumed.
- **Download:** byte ranges of 16 MiB into a private `.part-<sha256>` file (the name is a hash, never taken from Drive), resumed after a timeout, then size, MIME (sniffed) and SHA-256 are checked before the file is stored. Duration is read from MP3 frames / MP4 `mvhd` (no ffmpeg) and from the last subtitle cue.
- **Subtitles:** SRT/VTT up to 2 MiB, cues parsed, SRT converted to VTT; served as `FND-AQD-01-AR.vtt` only while the lesson is published. The app shows them as captions on the video and saves them with the offline copy.
- **Conflicts and leftovers:** two Drive files that claim one canonical id are `conflict`; failed checks are `rejected`; both appear in the error report with the action to take. Nothing is dropped silently.

## Not done
- No browser upload page (the dashboard blocks scripts); the chunk endpoints are for a script or tool.
- Durations of chunk uploads are still typed in; Drive versions get theirs from the file.
- App side (done, tested without a player): the lesson reads `media`, lists files with the learner's language first, saves/removes an offline copy through `LearningFiles` (size-checked, `.part` file; the SHA-256 in the feed is not re-checked on the device). **Playback itself (just_audio / video_player) is reused from the stories screens and was not run here.** Direct Drive import needs the owner's service account.
- Rights/licence per file stays a human review (`rights`, `media` roles).
- Not looked at in a browser or on the live host; tested with synthetic files only.

## Storage quota and recovery

The default logical academy quota is 32 GiB (32,768 MiB); override with the server-side `ACADEMY_MEDIA_QUOTA` constant or positive integer `ACADEMY_MEDIA_QUOTA_BYTES` environment variable. This is not the hosting account quota: check actual account headroom, physical media copies and backups before increasing it. The 512 MiB filesystem reserve remains enforced. `academy_media_status` and import reports expose logical usage, reserved uploads, remaining quota and filesystem free space.

For recovery, first preview a scoped import with `retry: true` and optional `types: ["audio", "subtitle"]`; then run with owner confirmation (or an existing allowed grant). Ready variants are not downloaded again. Stop on `capacityError`, correct capacity, then resume; blocked files keep their existing status. Rejected files still require explicit retry; inspect actual content failures rather than repeatedly retrying them. Producer-marked DON'T USE files remain visible in inventory but cannot be newly downloaded or selected; existing files and active slots are not deleted or silently replaced. True ambiguity between eligible variants still requires a choice.

Before deployment, verify an independent backup and real account quota. After deployment recover INT in scoped batches, verify 242 audio and subtitle slots, then ADV (318 each); do not change publication state. No schema migration or bulk deletion is required.

## Storage management (dedup, garbage collection, restore)

The Academy stores each lesson file once. A served slot (`academy_media.file`) may point either at a slot copy
(`Academy-<32hex>.<ext>`, the older layout) or directly at the verified variant (`variants/V-<32hex>.<ext>`), which is
what a new fill records. Both are resolved by `academyMediaStoredPath()`; the served size is always the size of the
file on disk.

Why two copies existed: the old `academyMediaFillSlot()` tried `link()` first and fell back to `copy()`. Hostinger
disables `link()` for PHP (`function_exists('link')` is false), so every fill duplicated the whole file. The fix is to
stop copying: the slot points at the variant, and the pointer switch is the atomic replacement (the file itself is
never written in place, so a hard link can never be corrupted by a later update).

`hosting/admin/academy-media-gc.php` is the collector:

- `academyGcScan()` reads the folder and the database, classifies every file as active, required (verified but not
  selected), duplicate, temporary or orphan, and counts hard links once.
- `academyGcPlan()` lists the safe actions. Only two are produced by default: `repoint_slot` (a served copy that is
  byte-identical to the selected variant; the slot is re-pointed and the copy removed) and `temp` (a `.part` that no
  session owns). `archive` appears only when asked for by the owner.
- `academyGcRun()` previews by default; `apply => true` copies every removed file to
  `<storage>/academy-media-quarantine/<run>/`, verifies size and SHA-256, then removes the original.
- `academyGcRestore()` puts a run's files back and re-points the slot.
- `academyGcAssertIdle()` refuses to run while an import holds a live lease, an upload is open or a download is in
  flight. Every action re-checks the database row and the file hash immediately before it runs.

Dashboard: `?section=academy&tab=storage` shows total, active, superseded, duplicate, temporary and reclaimable bytes,
gives Scan, Preview and Apply buttons (Apply needs the owner's confirmation box), lists the cleaning history and
offers a restore per run. Nothing is ever deleted automatically.

Command line (dry run by default):

```
php hosting/tools/academy-media-gc.php --mode=scan    --media=/path/academy-media --db=/path/library.sqlite3
php hosting/tools/academy-media-gc.php --mode=preview --media=... --db=... --admin-dir=/path/public_html/admin
php hosting/tools/academy-media-gc.php --mode=apply   --media=... --db=... --admin-dir=... --confirm=yes
php hosting/tools/academy-media-gc.php --mode=verify  --media=... --db=...
php hosting/tools/academy-media-gc.php --mode=restore --media=... --db=... --run=12 --confirm=yes
```

`--mode=apply` also accepts `--actions=temp,repoint_slot,archive` and `--include-superseded` for a deliberate archive
of verified variants that are not selected. Job rows that stopped without finishing are closed as `stale`
(migration 12 adds `academy_import_jobs.closed_at`); the history stays.
