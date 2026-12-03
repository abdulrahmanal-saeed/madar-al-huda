# First approved-content adapters

The current web entry point registers the informational hubs. The adapters below are available for isolated testing. Their runtime wiring and the Hostinger deployment remain pending. See the [editorial and web rights handoff](EDITORIAL_APPROVAL_HANDOFF.md) for the evidence needed from the owner and reviewers.

| Feature | Draft adapter scope | Publication evidence still needed |
|---|---|---|
| Quran | Arabic chapter pages at /ar/quran/{chapter}/. The loader verifies the two pinned Tanzil inputs, the chapter and verse counts, and preserves each verse's exact text. The page includes the publisher notice and an attribution link. | Editorial publication decision for each approved chapter. English translations, tafsir and audio need their own edition, review and web rights. [Tanzil terms](https://tanzil.net/docs/Text_License) · [Source register](../CONTENT_SOURCES.md) |
| Adhkar | /{locale}/adhkar/{id}/ for daily entries with direct wording, source credit and any recorded repeat steps. Each locale uses its own text. | Review and web rights for each projected record and locale. Hadith lookup, alternate wordings and verse ranges need dedicated projections. [Adhkar handoff](../content/adhkar/README.md) |
| Names of Allah | /{locale}/names-of-allah/{id}/ for entries with localized meaning, evidence and an HTTPS reference. The page carries the existing Arabic name and transliteration when available, plus localized explanation, impact and supplication. Hiding Names in the published library removes the entire section from the projection. | Review and web rights for each projected record and locale. The route uses the existing ID and makes no claim about a fixed enumeration. |

## How the gate works

1. Pass a read-only SQLite connection to PublishedLibrary::read. It selects only library.published from the existing library. Missing publication or access fields use the legacy snapshot defaults. A supplied status or access value must explicitly permit public publication. The Quran loader reads the two pinned project assets. These adapters never use application preview or draft feeds.
2. Obtain the records with TanzilQuran::entries, PublishedLibrary::adhkar, or PublishedLibrary::names. Each record's digest binds its path, locale, visible text and attribution. The adapter projects only known fields. Source or text changes require a new matching decision.
3. After the relevant human review, obtain private decisions keyed by feature, locale and stable ID. WebApprovals expects the state approved, the record's SHA-256 digest, a reviewReference, and a webRightsReference. Those references identify actual decisions and stay private. Keep the decision input outside the document root and supply it separately from the catalog. There is currently no automatic approval import or production connection.
4. Call ReviewedCatalog::register with the selected feature, its projections and the trusted WebApprovals. Only previously approved, exact records can register a route, a sitemap entry or a localized alternate. Use fresh published content and current decisions on each request when runtime wiring is added. Publish and withdraw through the existing source and approval process.

The audit observed 71 daily adhkar records and 99 Names records in the app's published feed. Neither collection provided explicit web-rights evidence in that feed. Quran source integrity is verified, and the project publication review remains open. The PHP tests read the pinned Quran assets for integrity and use synthetic records for approval and publication tests. [Publication policy](../CONTENT_GOVERNANCE.md)

Pass localized site copy as the optional last argument to ReviewedCatalog::register to build an index at the catalog root. It is generated only for locales with approved, renderable records. The Quran adapter adds stable links such as /ar/quran/2/#ayah-255 and a jump list that works without JavaScript. Sitemaps list the parent chapter URL.
