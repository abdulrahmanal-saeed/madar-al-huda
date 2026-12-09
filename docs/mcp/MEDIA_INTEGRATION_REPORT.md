# Academy Media Integration Report

## Confirmed production example

`ADV-AQD-01` had:

- Arabic audio 1,487 s
- English audio 1,492 s
- Arabic and English subtitles ready

The catalog returned `availableMedia: []` and null durations, and `catalog_overview` counted zero academy lessons with media.

## Root cause

The catalog read `academy_items` and `academy_revisions` only. It never read:

- `academy_media` — the served slot per lesson/language/type (status `ready`, file present);
- `academy_media_variants` — the active verified file (`is_active=1`, status `ready`).

## Implemented

`catalogAcademyMediaIndex()` builds, per lesson:

- `audio` / `video`: language → duration in seconds (only from ready slots or the active variant; never estimated);
- `subtitles`: language → `ready`;
- `activeVariants`: active media id, language, type, variant, version, duration;
- `revision`: latest media update time;
- `readiness`: `ready` (audio/video), `subtitles_only`, or `none`.

`catalogApplyAcademyMedia()` adds:

- `availableMedia`: `audio`, `video`, `subtitle` as present;
- `actualAudioDuration`: Arabic slot when present, otherwise the first active language; this is a compatibility field, not a sum;
- `actualVideoDuration`: same rule for video;
- `estimatedReadingDuration`: **null**, never derived from audio/video;
- `mediaDetails`: per-language durations, subtitle readiness, active variants, revision, public eligibility.

Alternative media versions are not counted as separate media. Only the active verified file is exposed.

## Catalog tools affected

- `catalog_overview` — `withMedia` now counts lessons with ready media.
- `catalog_get_item` / `catalog_get_items` — full `mediaDetails`.
- `catalog_search` / `catalog_list_items` — `media` filter includes `subtitle`; summaries carry `mediaSummary`.
- `catalog_get_media_availability` — durations and `mediaDetails`.
- `catalog_search_by_duration` — active per-language audio/video minutes; reading time only from `estimatedReadingDuration`.
- `catalog_get_eligible_content` — language-specific listening/watching durations.
- `catalog_get_content_pool_coverage` — adds subtitle availability.

## Library media

`adhkar`, `duas`, `merits`, `hisn`, seerah and companion rows keep using the existing library media fields. The catalog does not invent a duration if the library does not store one. File-backed prophet stories expose audio/video presence only.

## Verification

`catalog_test.php` creates a synthetic academy media slot/variant and verifies:

- audio, video and subtitle availability;
- Arabic 1,487 s and English 1,492 s;
- video 300 s;
- only the active variant;
- null reading duration.
