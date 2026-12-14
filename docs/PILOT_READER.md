# Pilot lesson reader (device trial)

A separate entry point, `apps/mobile/lib/main_pilot.dart`, draws private lessons with the app's own lesson view. The app never imports it.

- Access: whoever holds the APK and the private lesson file. No internet permission, no key, no lesson text in the APK, and none of the app's links (its own manifest, `android/app/src/pilot`).
- Installs beside the app as `com.abdulrahmanalsaeed.madaralhuda.pilot`; app data is not shared or touched.
- Lessons: copy `pilot-lessons.json` (`{"lessons":[{"id","version","ar","en"}]}`) to the path the empty screen shows (`Android/data/<package>/files/`), then press reload.
- Offers Arabic/English, dark mode, text size, footnotes, saved reading position and a done mark.
- It does not exercise the Ramadan or khatma journey screens, sync, or server feeds.

Build:

```
MADAR_CHANNEL=pilot flutter build apk --release -t lib/main_pilot.dart --target-platform android-arm64
```

Signed with the local debug key; for the owner's trial only, never published.
