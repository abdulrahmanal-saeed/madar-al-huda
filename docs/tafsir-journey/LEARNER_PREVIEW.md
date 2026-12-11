# Unit reading and playback

The private preview serves original units from the blocked package. It checks
both block flags and payload checksums. Keep the package outside the web
build. The loopback server sends no-store and accepts same-origin requests.
The preview title index returns the Arabic and English editorial titles,
without the lesson text. Learner cards use readable surah names and canonical
ayah spans even when the title index is unavailable.

Build Flutter web with MADAR_TAFSIR_JOURNEY_PREVIEW=true and
MADAR_MANAGED_RELEASE=true. Disable the preview build service worker with
--pwa-strategy=none. From the repository root, run:

    python -m tool.tafsir_journey.preview <private-directory> apps/mobile/build/web --fetch-related

Open http://127.0.0.1:8786/quran/tafsir-journey. The related-text snapshot reads
the first-party published article, fiqh and library feeds. It resolves
existing identifiers, and marks their relationship as a proposal in the draft.

The same endpoint can serve an Android debug build configured with
MADAR_TAFSIR_JOURNEY_LOCAL_PORT=8786 and a test device connected to the
development computer through ADB reverse. The debug-only network policy
permits loopback HTTP.

The selected ayah's explanation, full lesson, related resources, activity
and knowledge checks stay on the unit page. The Academy engine evaluates
the explicit source key locally. Only the published view can mark a unit
studied. Chapter clips on the shared audio player require verified timing
boundaries. The Journey pairs the MP3Quran v4 timing table for a built-in
reciter's r1 edition with that chapter's original audio URL from the same
API. Legacy timing tables are used only when they match the recording's
own folder. When the publisher supplies the ending of the last ayah, the web
player uses it as its cutoff. Native clips stop at the start of the next ayah.
The lesson video player stops the current audio session first.

MADAR_TAFSIR_JOURNEY_RELEASE is a separate disabled build flag. Its fixed
first-party path is /tafsir-journey-data/units/<QTJ-id>.json. The reader
requires published status, editorial and rights clearance, and the exact
local Mushaf range. Published media additionally require a first-party
HTTPS media path, item approval, language, byte length and SHA-256. The
current private package is ineligible.

For a signed Android UI preview, dispatch the Dev release workflow with
`verify_only` and `tafsir_journey_preview` enabled. Its downloadable APK
shows the Journey from the Quran tab. This build can display canonical
verse ranges and does not include the private package or its thematic titles.

On native platforms, download a unit from its page, select a juz from the
index, or choose individual units from Manage Journey downloads. Review the
number of files and size before confirming a group. The optional media
selection includes licensed audio and video in the current language.
Successful files stay available if a transfer is interrupted. Review size
again to retry only missing files. Manage Journey downloads removes saved unit
texts, and the in-unit media controls remove individual media.

Native licensed downloads are installed atomically. Media size and digest
are checked before install and before offline use. On a connection error,
an eligible text download may be read for seven days. Withdrawal, invalid
content or a revoked license clears or invalidates the usable local copy.

A separately reviewed release can be staged locally with:

    python -m tool.tafsir_journey.stage_release <approved-release-directory> <new-local-output>

It accepts a release.json manifest declaring version 1, published visibility,
importAllowed and publishAllowed true, editorial approved, rights cleared,
and a units object that maps unit IDs to SHA-256 digests of units/<id>.json.
Each unit must already carry its publication metadata and exact verse keys.
Referenced media are read from media/ and checked by byte length and SHA-256.
The command stages files for inspection. The blocked package cannot be an input.
