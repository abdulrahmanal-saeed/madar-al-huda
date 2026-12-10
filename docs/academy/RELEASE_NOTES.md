# Academy release notes (draft, for the owner)

## What ships with the code (switch off by default)
- **App:** when the Academy switch is on and lessons are published, learners can browse levels and tracks, resume lessons, take offline quizzes and online exams, manage offline downloads, and play and save lesson media. An earned certificate appears in the Academy with an in-app preview and PDF export.
- **Learning path:** lessons and tracks open in order; a passed lesson quiz clears the lesson; a track exam passed skips the track and opens the next; a locked track's exam cannot be taken; progress made earlier stays open.
- **Lesson and exam screens (2026-12-08 owner check):** a lesson with a quiz is completed by passing the quiz (no separate «mark complete»; a lesson without a quiz keeps that button); quiz and exam start are one prominent action card; the practice area has its own tinted panel; media shows the interface language only (the other language when it is the only recording), without file sizes; internal codes (lesson and exam ids) are no longer shown, exams have names («Creed track exam», «Foundation: final exam»); imported fixed-form exams can be taken online (they were refused, which the app showed as «the exam changed during your attempt»).
- **Account reminder.** Android guests see an invitation to sign in when Google sign-in is available. It disappears when the account session starts. Academy progress and certificates stay on the device.
- **Dashboard:** Academy section: overview, curriculum tree, review and publication (owner), question bank, import, media (staging-folder import, unmatched queue, disk report), links.
- **MCP:** 13 draft-only/read tools; none can approve, publish or resolve.
- **Feeds:** `academy-manifest/part` (published only), `academy-exam`, `academy-grade`, `academy-media`.

## What is not in it
Activities engine and flashcard screens (no published data format yet), unsupported question types (matching, ordering, short answer are skipped), the placement test, browser upload page, direct Drive import, reminders for reviews, per-item screens for fiqh/articles/stories.

## Owner decisions still open
Interface wording of level/track names and the certificate/disclaimer copy; reviewers; Hostinger disk quota; Google service account; enabling the switch; Play upload.

## Honest verification status
Automated: PHP suites, Flutter analyze/tests (752), policy and private-content checks, CI green on the PR head. Not done: real device, browser, real share sheet, real audio/video playback, live host.
