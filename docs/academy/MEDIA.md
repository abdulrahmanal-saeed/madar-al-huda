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

## Not done
- No browser upload page (the dashboard blocks scripts); the chunk endpoints are for a script or tool.
- Durations are not read from the file (no ffprobe); they are entered at finish or left empty.
- App side (done, tested without a player): the lesson reads `media`, lists files with the learner's language first, saves/removes an offline copy through `LearningFiles` (size-checked, `.part` file; the SHA-256 in the feed is not re-checked on the device). **Playback itself (just_audio / video_player) is reused from the stories screens and was not run here.** Direct Drive import needs the owner's service account.
- Rights/licence per file stays a human review (`rights`, `media` roles).
- Not looked at in a browser or on the live host; tested with synthetic files only.
