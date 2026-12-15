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

- Every lesson in the lesson store (newest version) reaches every key holder: `?feed=pilot-lessons` (ETag, the reader asks every 30 seconds and on resume, and keeps the last answer for offline use).
- A key has a role: scholar (`human_scholarly_review`), language (`human_language_review`), translator (`translation_review`) or tester (notes only). A decision (sound / needs changes with words / note) is recorded in the append-only `lesson_reviews` under the person's name and **the hash of the exact text**. A text that changed since the reviewer read it is refused (409); the new version needs review again, an unchanged text is never asked again.
- AI reviews are not human reviews: only people with keys can fill the human stages. Publishing stays an owner decision with every gate passed.
- «إضافة درس» in the reader sends lesson JSON (`{"lessons":[{"id","ar","en"}]}`, pasted or from `pilot-add.json`) to `?feed=pilot-add` with a password. The password is set by the owner in the dashboard and only its hash is stored; five wrong tries lock that key for 15 minutes; until it is set the button does nothing. The lessons pass the lesson checks, join the store as private drafts and appear to all reviewers at once.
- Dashboard: keys, the add-lesson password, and a table of every lesson with its stage states and the reviewers' notes.
- Nothing is created on the server until the owner deploys this branch; the tables are made on first use.
