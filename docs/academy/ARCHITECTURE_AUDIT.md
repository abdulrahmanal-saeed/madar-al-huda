# Academy — architecture audit (2026-12-07)

What exists, verified from the repository before any Academy code was written.

## Backend and admin
- PHP 8 with a single SQLite file (`.madar-admin/library.sqlite3`) outside the web root. No MySQL. Supabase hosts only the Quran proxy function.
- Schemas are created in code with per-domain migration tables (`hadith_migrations`, `fiqh_migrations`). Rollback is a backup restore; the deploy takes a `VACUUM INTO` snapshot first.
- Roles: owner, reviewer, editor (`hosting/admin/governance.php`). `app_settings` is owner-only. Every change is written to the `audit` table.
- Library content is one JSON draft with revisions and a publication history. Hadith and fiqh use relational tables with immutable revisions and events — the pattern the Academy follows.
- MCP: `hosting/admin/agent.php`. Preview runs the real write in a rolled-back savepoint and returns a 15-minute token; commit needs the token, `ownerConfirmed` and the expected revision. MCP cannot approve or publish.
- Media: files on Hostinger disk through `library-media.php` (MP3/MP4, up to 1.5 GB each, byte-range serving only once published). No chunked upload. Drive import works only for public share links.
- Public PHP web layer (`hosting/public-web`) is tested but not deployed; its test suite already has an `academy-fixture`.

## App
- Flutter 3.50.0, Riverpod 3, go_router. Five tabs; the fourth was Prayer and is now the Academy.
- Feature gating: `ContentStatus`, `AppSection`, `managedReleaseEnabled`; hide-only `AppFeature` switches from the feed.
- Local data: `shared_preferences` behind `KeyValueStore` (allow-list in `main.dart`), `sqflite` for hadith progress and a spaced-repetition schedule.
- No existing academy data model, flashcards, exams or certificates. An unused `libraryAcademy` string existed.

## Constraints that shape the design
- **Real religious content never enters git.** `tool/check_private_content.py` blocks it. Content lives in the admin database; the repository holds code and synthetic fixtures only.
- Progress stays on the device; no accounts (decision D-11).
- Exam answer keys must not ship to the app.
- Source documents are Google Docs, one set of about nine per lesson. Drive listing was unavailable in this session (re-authentication needed); the Docs connector worked.

## Not verified
Intermediate and Advanced documents were not read. Video files were not inspected: the Foundation tracker defers media and the owner reports Level 1 and 2 videos are produced. Hostinger disk space is unknown.
