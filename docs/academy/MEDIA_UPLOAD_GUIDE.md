# Media upload guide

Audio (`.mp3`) and video (`.mp4`) belong to a **slot** named after the lesson: `FND-AQD-01-AR.mp3`, `FND-AQD-01-EN.mp4`. A file is never attached by its name alone: ambiguous or unmatched files wait in a queue for a person.

## Ways in

1. **Dashboard, one file:** open the lesson's media slot and upload (chunked, resumable). A replacement frees the old file.
2. **Staging folder:** put files on the server in the staging folder, then use the dashboard's folder import. It previews matches before it writes.
3. **From Drive (read-only):** `academy_media_import_from_drive` with `dryRun: true` first. It lists `attached`, `ambiguous`, `unmatched`, `unsupported` and `noLesson`, verifies the file content, takes at most 5 files per call and skips what is already imported. A real run needs the owner's confirmation or a media grant created in the dashboard.

## Rules enforced

- Only mp3 and mp4, content-sniffed (not just the extension); size limits per request; path traversal refused.
- Storage quota `ACADEMY_MEDIA_QUOTA` (default 8 GiB) plus a free-disk reserve; uploads that would exceed either are refused with the reason.
- Verify with `academy_media_verify` (checks the stored file against its recorded size and hash) and see gaps with `academy_media_status` / `academy_list_missing_content`.
- Media is served only for **published** lessons; it is never bundled into the app.

## Before it reaches learners

A media file is reviewed (media and rights roles) against the lesson revision it belongs to. Uploading never approves it.

## Not done

Duration extraction, image/PDF/WebP slots, bulk match-and-upload tools, per-key byte quotas.
