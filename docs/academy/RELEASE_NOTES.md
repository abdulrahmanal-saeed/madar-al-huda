# Academy release notes (draft, for the owner)

## What ships with the code (switch off by default)
- **App:** the Academy replaces the Prayer tab (prayer times and Qibla still open from Home and from old links). Gated page until the switch is on. When on and lessons are published: levels, tracks, lessons (learner language first, text size, resume), lesson quizzes offline, online exams, progress and achievements, local bilingual PDF certificates with share/save, daily review, offline cache management in the download center, lesson audio/video (play, save offline), related links.
- **Learning path:** lessons and tracks open in order; a passed lesson quiz clears the lesson; a track exam passed skips the track and opens the next; a locked track's exam cannot be taken; progress made earlier stays open.
- **Lesson and exam screens (2026-12-08 owner check):** a lesson with a quiz is completed by passing the quiz (no separate «mark complete»; a lesson without a quiz keeps that button); quiz and exam start are one prominent action card; the practice area has its own tinted panel; media shows the interface language only (the other language when it is the only recording), without file sizes; internal codes (lesson and exam ids) are no longer shown, exams have names («Creed track exam», «Foundation: final exam»); imported fixed-form exams can be taken online (they were refused, which the app showed as «the exam changed during your attempt»).
- **Account note:** shown once on Android when Google sign-in is available and nobody is signed in: progress stays on this device; signing in is offered, and the note says that saving progress to an account is not available yet.
- **Dashboard:** Academy section: overview, curriculum tree, review and publication (owner), question bank, import, media (staging-folder import, unmatched queue, disk report), links.
- **MCP:** 13 draft-only/read tools; none can approve, publish or resolve.
- **Feeds:** `academy-manifest/part` (published only), `academy-exam`, `academy-grade`, `academy-media`.

## What is not in it
Activities engine and flashcard screens (no published data format yet), unsupported question types (matching, ordering, short answer are skipped), the placement test, browser upload page, direct Drive import, reminders for reviews, per-item screens for fiqh/articles/stories.

## Owner decisions still open
Interface wording of level/track names and the certificate/disclaimer copy; reviewers; Hostinger disk quota; Google service account; enabling the switch; Play upload.

## Honest verification status
Automated: PHP suites, Flutter analyze/tests (752), policy and private-content checks, CI green on the PR head. Not done: real device, browser, real share sheet, real audio/video playback, live host.
