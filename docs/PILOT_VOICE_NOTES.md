# Pilot Review — voice notes

Private voice feedback for the Pilot Review reader (`apps/mobile/lib/main_pilot.dart`) and the owner dashboard section «مراجعة الدروس التجريبية». Voice notes never publish a lesson, never count as scholarly/language approval, and never reach the public feeds or app.

## Mobile

- Entry point: `lib/main_pilot.dart` only. The public app never imports the Pilot code and its manifest has no `RECORD_AUDIO`.
- Recorder: `android/.../PilotAudioRecorder.kt` via `MethodChannel('madar/pilot_audio')`. Foreground-only AAC-LC mono 44.1 kHz at 64 kbps in an MPEG-4/M4A container. Pause/resume/stop, elapsed time, size/duration stop limits, and stop on activity pause (backgrounding, incoming call).
- Permission: requested only when the tester taps «تسجيل ملاحظة صوتية». Handles granted, denied, permanently denied (Open Settings), unavailable microphone, recorder busy/errors.
- UI: `lib/pilot/pilot_voice_composer.dart`. Optional written note, record/pause/resume/stop/cancel, preview before sending, delete/re-record, upload progress, retry with the same idempotency key, restored pending draft after restart, stale-version warning. Previously submitted personal voice notes are played from the lesson review list via `PilotServerAudioPlayer` with the `X-Pilot-Key` header.
- Offline: a stopped or failed upload draft stays in private app support storage (`pilot-audio/pending/<idempotency>.m4a`) and its metadata in preferences. It is deleted only after a successful upload or explicit Delete/Cancel. A stale draft (lesson version/hash changed) cannot be submitted.
- Limits advertised by `/admin/?feed=pilot-lessons` (`audioLimits`), defaults 10 minutes and 15 MB. Old APKs ignore the new optional keys and keep sending written notes.

## API (all under `/admin/`)

- `GET ?feed=pilot-lessons` — existing payload; adds optional `audioLimits` and, on the signed-in tester's own reviews only, `reviews[].audio` metadata `{id,mime,format,bytes,durationMs,createdAt}`. Other testers never receive audio metadata; audio-only entries from others are omitted.
- `POST ?feed=pilot-audio` — `multipart/form-data`, header `X-Pilot-Key`. Fields: `audio` (M4A), `lessonId`, `version`, `hash`, `idempotencyKey` (`[A-Za-z0-9_-]{8,80}`), optional `notes`. Creates one append-only `lesson_reviews` note row and one `pilot_audio_notes` row. Errors: `400 missing_audio/interrupted/upload_failed`, `401 unauthorized`, `409 lesson_changed/idempotency_conflict`, `410 attachment_removed`, `413 too_large`, `422 invalid_audio/duration_too_long/duration_invalid`, `507 quota_exceeded`, `503 storage_error/unavailable`.
- `GET|HEAD ?feed=pilot-audio-play&id=<attachmentId>` — reviewer playback with `X-Pilot-Key`. Only the owner of the attachment (same reviewer key id), active key, still-assigned lesson. Supports `Range`/`206`, `Accept-Ranges`, `Cache-Control: no-store`. Unknown/foreign ids return `404`.
- `GET|HEAD ?feed=pilot-audio-owner&id=<attachmentId>[&download=1]` — owner dashboard playback/download, authenticated by the admin session and owner role (`403` otherwise). `download=1` sets `Content-Disposition: attachment`.

## Data model (automatic backward-compatible migration)

`pilot_audio_notes`:

- `id`, `attachment_id` (`pa_<32 hex>`), `review_id` (FK to append-only `lesson_reviews.id`)
- `lesson_id`, `lesson_version`, `content_hash`
- `reviewer_key_id`, `reviewer_name` (derived only from the authenticated key; client-supplied identity ignored)
- `format` (`m4a`), `mime` (`audio/mp4`), `bytes`, `duration_ms`, `sha256`
- `storage_name` (`pa_<32 hex>.m4a`, relative name only), `upload_status` (`ready`/`deleted`)
- `idempotency_key` (unique per reviewer key), `created_at`, `deleted_at`, `deleted_by`

Existing `lesson_reviews` rows are untouched; new audio submissions add note rows with `notes = NULL` for audio-only or the written text for combined. `pilot_settings` stores configurable limits (`audio_max_duration_seconds`, `audio_max_bytes`, `audio_quota_bytes`). No BLOBs/Base64 audio in SQLite.

## Private storage

- Location: `storage() . '/pilot-audio'` = `<document root parent>/.madar-admin/pilot-audio` on Hostinger, outside `public_html`.
- Files: server-generated `pa_<32 hex>.m4a`, `0600`; directories `0700`; symlinks refused. Temporary staged files live in `pilot-audio/tmp/*.part` and older than one hour are cleaned up on upload.
- Validation: real MP4 structure (`ftyp`, `moov/mvhd` duration, audio handler `soun`), allowed MIME, size limit, duration limit, quota; PHP/executable payloads are rejected. Actual playback id resolution uses only a regex-checked id and the metadata row; never a client-supplied path.
- Never exposed through public feeds. Never included in APK or GitHub.

## Dashboard

Section «مراجعة الدروس التجريبية» now includes:
- Statistics: written notes, voice notes, combined reviews, total duration, audio storage used, quota usage, deleted count.
- Configurable limits: max duration (seconds), max file size (MB), storage quota (MB).
- Filters: review type (all/written/voice/combined), reviewer, lesson, lesson version, date from/to.
- Review history with lesson id/title, version, reviewer, date/time, type, written note, audio duration/size, native `<audio controls preload="none">` player (loads only on play), download link, and owner delete (keeps the review and metadata row with `upload_status='deleted'`, `deleted_at`, `deleted_by`; removes the file).
- CSP adds `media-src 'self'`; dashboard session auth protects owner audio route.

## Required Hostinger deployment steps (after owner merges)

1. Merge the PR / push to `main`; workflow `hostinger-admin-deploy` copies `hosting/admin/*.php` including `pilot-audio.php`. Do not deploy before owner approval.
2. SSH to Hostinger and create/verify private folders (never inside `public_html`):
   ```bash
   root="$HOME/domains/quran.abdulrahmanalsaeed.com"
   install -d -m 700 "$root/.madar-admin/pilot-audio" "$root/.madar-admin/pilot-audio/tmp"
   # ensure the PHP user owns both and only owner has access
   ```
3. Database migration is automatic on the first Pilot request (`pilotAudioMigrate`: `CREATE TABLE IF NOT EXISTS pilot_audio_notes` + indexes). Back up `library.sqlite3` first:
   ```bash
   php "$root/public_html/admin/tools/library-backup.php" \
     "$root/.madar-admin/library.sqlite3" \
     "$root/.madar-admin/backups/pre-pilot-voice-$(date +%Y%m%d-%H%M%S).sqlite3"
   ```
   (Use the existing backup workflow; a WAL-safe SQLite backup must include `-wal`/`-shm` or use the backup tool.)
4. PHP upload limits must allow the configured max audio file plus multipart overhead, e.g. `upload_max_filesize=16M`, `post_max_size=20M` for the 15 MB default. If Hostinger's limit is lower, reduce «أقصى حجم للملف» from the dashboard or raise the PHP limits.
5. Smoke test: create a temporary synthetic test note on a test key (not production lessons), verify playback/download and owner delete; revoke the temporary key.
6. If rolling back code: remove the PR code; `pilot_audio_notes` extra table and private files are harmless until restored. Never delete `pilot-audio/` without a backup.

## Backup & restore

- **Database**: back up `.madar-admin/library.sqlite3` (WAL-safe) after every Pilot review session. This holds review text, identity metadata, attachment metadata, checksums and audit history.
- **Audio files**: back up `.madar-admin/pilot-audio/` (excluding `tmp/`) together with the database. Preserve `0700/0600`. The file and metadata are a pair; restoring metadata without files shows missing attachments (served as 404), restoring files without metadata leaves unreferenced files.
- **Restore**: stop writes, restore both the SQLite backup and `pilot-audio/` into `.madar-admin`, verify permissions (`chmod 700` dirs, `chmod 600` files), run a Pilot feed request and owner playback on a test attachment. Never restore audio into `public_html`.
- No automatic deletion of submitted voice notes. Owner-authorized deletion removes only the file and marks the metadata row `deleted` while preserving review/audit history.

## Known limitations

- M4A validation checks container structure and duration; it does not decode audio waveforms server-side.
- Recording uses Android `MediaRecorder` (API 24+); iOS/web recording is out of scope for the Android Pilot APK.
- Automatic background retry without user action is not implemented; pending drafts are kept and retried explicitly (safe idempotent retry). 
- Owner deletion is permanent for the audio file (no built-in undo), by design with audit metadata retained.
- A recorded draft is bound to the exact lesson version/hash; if the lesson changes it must be re-recorded (never silently reattached).
