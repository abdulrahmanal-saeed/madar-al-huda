# Public related content

`GET /admin/?feed=related&type=<content type>&id=<original id>` — read only, ETag, no sign-in.

## Feature registration
- **Identity and access:** feature `related-content`; public; Arabic and English; publisher is the relationship engine.
- **Routes:** this JSON feed only. No new page, sitemap entry or structured data.
- **Provider and rights:** returns a relationship only when the owner's switch is on, it is published and current, and both ends are published by their own store at the recorded content revision. One item per neighbour: relationship ids, side, relation types, neighbour type and id, published title and description, and what holds it (`parent`, `variant`). No evidence, actor, review or blocker fields.
- **Lifecycle:** withdrawing, archiving or superseding the relationship, or unpublishing either end, removes it on the next request.
- **Evidence:** `hosting/tests/relationships_public_test.php`.

## Owner switch
Dashboard → Relationships → "عرض العلاقات للمستخدم / Public display" (owner only). **Off until turned on.** It hides universal relationships from the feed and changes no row. The hadith and academy screens' own legacy lists do not depend on it. "Check what would be shown" counts, read only: shown, shown without a stored revision, stale, non-canonical Quran type, unpublished end, and pairs with several types or links in both directions.

## Content revisions
A stored `sourceRevision`/`targetRevision` is compared with the published revision of hadith, fiqh issues, academy content and Ramadan sessions; a mismatch hides the relationship. A relationship with no stored revision is shown and counted separately. Other types have no content revision, so nothing is compared.

## Quran compatibility
Legacy hadith rows keep writing a range as `quran_verse`; the feed describes an end by its id (`2:255` verse, `2:183-185` range) and reaches a range from any verse inside it. A universal row whose type does not match its id is left out until it is repaired. Stored rows, ids and older feeds are unchanged.

## In the app and the website
The website is the Flutter web build of the same app. "Related content" (Arabic and English) is a list under the content, or a button that appears only when there is something to show:

| Content | Where it is shown | Opening a link to it |
|---|---|---|
| Verse, surah, tafsir book | verse sheet in the Mushaf | the verse; the tafsir in that book |
| Tafsir Journey unit | unit panel | that unit |
| Hadith; book; chapter | reader; button on book and chapter | that hadith, book or chapter |
| Fiqh issue; category | issue page; selected category | that issue or category |
| Dhikr, Hisn topic, merit | their pages | that entry |
| Daily dua; Quran dua | button on the dua | that dua; its verse |
| Name of Allah, article, lesson, quiz | their pages | that item |
| Prophet story and episode | button on series and episode | that series or episode |
| Seerah, companions, library seasons and episodes | button on season (not companions) and episode | that season or episode |
| Ramadan session | session page | that session, only while the journey is in season |
| Academy level, track, lesson | level and track button; lesson page | that level, track or lesson |
| Academy assessment, activity, flashcard, question | their lesson | exam or quiz; otherwise the lesson |

An item this device cannot open is not listed, or says it is unavailable; it never opens some other page. The hadith and academy screens keep their own list for legacy links, so the section adds only universal ones there.

## Not covered
- `tafsir_media_episode` and `future_journey_session` have no published reader and return nothing.
- Tafsir Journey units are published through the owner's own staging step, which the server does not read, so links to them are currently not returned.
- A companions series as a whole has no engine type; its episodes do.
- The crawlable `public-web` pages are only the two hubs.
- Related content needs a connection; it is not stored with offline packages.
- The new section reaches installed apps only with a new app release.
