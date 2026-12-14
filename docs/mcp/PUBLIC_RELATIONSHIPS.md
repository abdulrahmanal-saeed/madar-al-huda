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

## Not covered yet
- `tafsir_media_episode` and `future_journey_session` have no published reader and return nothing.
- The app and the website do not call this feed yet.
- A published relationship is not compared with the current content revision.
