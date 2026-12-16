# Pilot lesson reader (device trial)

A separate entry point, `apps/mobile/lib/main_pilot.dart`, draws private lessons with the app's own lesson view. The app never imports it.

- Access: a personal review key per person, made and revoked by the owner in the dashboard («مراجعة الدروس التجريبية»). The APK holds no lesson text, no key and no password, and none of the app's links (its own manifest, `android/app/src/pilot`). It has the INTERNET permission for the review channel only. Without a key it still reads the private file below, offline.
- Installs beside the app as `com.abdulrahmanalsaeed.madaralhuda.pilot`; app data is not shared or touched.
- Lessons: copy `pilot-lessons.json` (`{"lessons":[{"id","version","ar","en"}]}`) to the path the empty screen shows (`Android/data/<package>/files/`), then press reload.
- Offers Arabic/English, dark mode, text size, footnotes, saved reading position and a done mark.
- It does not exercise the Ramadan or khatma journey screens, sync, or server feeds.

Build:

```
MADAR_CHANNEL=pilot flutter build apk --release -t lib/main_pilot.dart --target-platform android-arm64
```

Signed with the local debug key; for the owner's trial only, never published.

## Review channel (private, pilot reader only)

Server: `hosting/admin/pilot-review.php`; the public app and the public feeds do not use it and publish nothing.

- Every lesson in the lesson store (newest version) reaches each key holder, limited to the first N lessons when the owner sets a lesson count on the key, or all lessons when left blank: `?feed=pilot-lessons` (ETag, the reader asks every 30 seconds and on resume, and keeps the last answer for offline use).
- Every key is a tester (notes only): there are no scholar/language/translator roles. A note is recorded in the append-only `lesson_reviews` under the person's name and **the hash of the exact text**. A text that changed since the tester read it is refused (409); the new version starts with no notes. Other testers' names are shown as «مراجع آخر» inside the reader; the owner's dashboard sees every name.
- «إضافة درس» in the reader sends lesson JSON (`{"lessons":[{"id","ar","en"}]}`, pasted or from `pilot-add.json`) to `?feed=pilot-add` with a password. The password is set by the owner in the dashboard and only its hash is stored; five wrong tries lock that key for 15 minutes; until it is set the button does nothing. The lessons pass the lesson checks, join the store as private drafts and appear to all testers at once.
- Voice notes (private Pilot reader only): the tester can record AAC/M4A audio (foreground only, microphone permission requested when recording), preview, delete/re-record, add optional written text, upload with progress and retry safely offline; own voice notes can be played back with `X-Pilot-Key`. Audio files live privately under `.madar-admin/pilot-audio/`; metadata is linked to the append-only review row. Other testers never receive audio metadata or playback access. See [PILOT_VOICE_NOTES.md](PILOT_VOICE_NOTES.md) for API, schema, storage, dashboard and backup/deployment details.
- Dashboard: keys with their lesson count, the add-lesson password, audio limits/storage statistics, filters (type, tester, lesson, version, date), the review history with private audio players/downloads and owner-authorized file removal (metadata/audit retained).
- Nothing is created on the server until the owner deploys this branch; the tables are made on first use.
