# Public related content

`GET /admin/?feed=related&type=<content type>&id=<original id>` — read only, ETag, no sign-in.

## Feature registration
- **Identity and access:** feature `related-content`; public; Arabic and English; publisher is the relationship engine.
- **Routes:** this JSON feed only. No new page, sitemap entry or structured data.
- **Provider and rights:** returns a relationship only when it is published and current and both ends are published by their own store. Fields: relationship id, side, relation type, neighbour type and id, published title, published description. No evidence, actor, review or blocker fields.
- **Lifecycle:** withdrawing, archiving or superseding the relationship, or unpublishing either end, removes it on the next request.
- **Evidence:** `hosting/tests/relationships_public_test.php`.

## Quran compatibility
The legacy hadith contract writes a range as `quran_verse`. The feed describes an end by its id (`2:255` verse, `2:183-185` range) and reaches a range from any verse inside it (`via`). Stored rows, ids and older feeds are unchanged.

## In the app and the website
The website is the Flutter web build of the same app, so one change covers both. A "Related content" section (Arabic and English) appears on: article, fiqh issue, name of Allah, dhikr, merit, Hisn al-Muslim topic, lesson, academy lesson, hadith, prophet story episode (reading tab), Tafsir Journey unit, and behind a button on the Quran verse sheet. Offline or empty, the page is unchanged. A link opens the exact item where the app can, otherwise its section.

The hadith and academy screens keep their own list for legacy links, so the section adds only universal ones there.

## Not covered yet
- No section on: seerah, companion and library episodes (they have no reading page of their own), Ramadan sessions, surahs, academy levels and tracks, hadith books and chapters. Links **to** these still show and open from the other side.
- `tafsir_media_episode` and `future_journey_session` have no published reader and return nothing.
- The crawlable `public-web` pages are only the two hubs; there are no content pages there to add links to.
- A published relationship is not compared with the current content revision.
- Related content needs a connection; it is not stored with offline packages.
- The new section reaches installed apps only with a new app release.
