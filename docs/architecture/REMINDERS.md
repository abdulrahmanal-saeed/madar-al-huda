# Reminders and notifications: feature registration

Registration per [the feature template](../seo-geo/FEATURE_TEMPLATE.md).

- **Identity and access.**
  - Feature ID: `reminders` (`apps/mobile/lib/features/reminders`).
  - Classification: **private**. Reminders are planned and stored on the device only, and nothing is sent to a server.
  - Locales: Arabic and English. Every notification text is an ARB key in both languages.
- **Routes and languages.**
  - The feature has no public route, adapter or canonical URL.
  - Notification actions open existing in-app routes through the app's deep link (`/app` + route). These routes are prayer times, the Mushaf, reading, review, adhkar and hadith.
- **Provider and rights.**
  - Prayer-based times come from the on-device prayer schedule.
  - Seasons are computed with the civil Hijri calendar (`civil_hijri_date.dart`). The calendar can differ by a day from local moon sighting.
  - Verse-of-the-day text is read from the bundled Mushaf edition, never typed in. The list of references is `dailyVerseRefs` in `reminder_sync.dart`, and it needs the owner's editorial approval before release (see `CONTENT_GOVERNANCE.md`).
  - Hadith of the day uses installed hadith books only.
  - Friday, night and seasonal texts are short neutral prompts with no attributed quotes.
- **Discovery.** None. The feature is not indexed and is not in the sitemap. It has no structured data and no GEO surface.
- **Lifecycle.**
  - Every reminder is opt-in. The plan covers 32 days and is replaced whenever settings, prayer location, reading progress or review queues change.
  - «لاحقًا» re-adds a reminder once, two hours later.
  - Turning a switch off removes its future events on the next re-plan.
  - Android notification channels are per family: prayer, adhkar, Quran, learning, dua and fasting. Users of the old single channel keep their importance and sound settings when they move to the new channels.
- **Evidence.**
  - `apps/mobile/test/features/reminders/reminder_plan_test.dart` covers each kind's time, the skip and quiet-hour rules, the Hijri season dates, the actions, and that every verse reference resolves in the Mushaf.
  - `apps/mobile/test/app/` covers the first-run reminders step.

## Home-screen widgets

Registration per [the feature template](../seo-geo/FEATURE_TEMPLATE.md). This section covers the Android widgets in `MadarWidgets.kt`, which are written by `prayer_widget_sync.dart`.

- **Identity and access.**
  - The widgets are **private**: they are drawn on the device from data the app writes locally.
  - Available in Arabic and English. Their layout direction follows the app language.
- **Routes and languages.**
  - The widgets have no public route.
  - Taps open in-app routes through the deep link: prayer times, Mushaf, Qibla, adhkar, academy, and the verse of the day.
- **Provider and rights.**
  - Prayer times come from the on-device schedule.
  - The verse text is read from the bundled Mushaf, using the same reference list as the verse-of-the-day reminder, which still needs editorial approval.
  - The dates come from the civil Hijri calendar.
- **Discovery.** None.
- **Lifecycle.**
  - The app writes nine days of data, from yesterday to a week ahead, so the widgets keep moving while the app stays closed.
  - A non-waking alarm redraws the widgets and the countdown notice each minute, but only while the screen is on.
  - Users choose the style in Settings: violet, or light and dark with the system.
- **Evidence.** `apps/mobile/test/features/prayer/prayer_widget_test.dart` covers the day, timeline and verse data.

## Dashboard content for the reading widget and Home

- **Identity and access.** The owner manages «محتوى الويدجت» in the dashboard. The Android Verse of the Day widget and the Home Hadith of the Day placement have separate lists. Saving changes the revisioned draft. The Madar MCP can append confirmed content to either or both lists using a key that can write drafts. Publishing the library delivers the selected lists on the existing app feed.
- **Display and fallback.** Each list takes Arabic and English copy, an optional title and source in each language, and an optional HTTPS link. An empty published list restores the original verse or hadith. Quoted material follows the existing editorial review and attribution rules.
- **Privacy and discovery.** The feed carries the public editorial copy and its source label. It carries no widget instance, prayer location, or reader data. There is no public content adapter, canonical page, structured data, SEO or GEO entry, or sitemap entry. The app's text detail page is also the target for taps on the Android widget.
- **Rotation and lifecycle.** A placement can pin its first item, advance at local midnight, or advance every 1–23 hours using fixed-duration slots that continue across midnight. Existing daily settings keep their midnight behavior. Android redraws on the existing widget schedule, which the OS may delay. Removing a row and publishing withdraws it after the app refreshes its library feed. Open the app to download published edits to the local widget snapshot.
- **Evidence.** `hosting/tests/widget_content_test.php` exercises owner access, draft saves, safe links, MCP write confirmation and idempotent append. `apps/mobile/test/features/home/widget_content_test.dart` covers locale fallback, hourly and daily rotation, the native snapshot and both in-app entry points.
