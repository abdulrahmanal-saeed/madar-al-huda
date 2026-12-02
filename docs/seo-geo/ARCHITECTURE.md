# Public web and discovery architecture

~~~mermaid
flowchart LR
    Request --> Registry
    Registry --> Adapter
    Adapter --> Store[Existing publication read model]
    Adapter --> Eligibility
    Eligibility --> SEO[Metadata and structured data]
    SEO --> HTML
    Eligibility --> Discovery[Sitemap and internal links]
    Store -. planned publication events .-> Queue[Cache invalidation and IndexNow]
~~~

Declare feature ID, content types, locales, route patterns, adapter, access, metadata/schema defaults, sitemap and source policy, and a reference to licensing and lifecycle policy. A provider returns a typed projection from its existing publication source. Include a stable record ID, canonical path, language, visible facts and claims supported by actual publication, approval and web-rights evidence. The engine enforces matching path, access, publication, approval, rights and sources. Features can choose lower indexability for public pages.

[Feature template](FEATURE_TEMPLATE.md) describes registration and verification. Academy can use paths for Academy → Program → Course → Module → Lesson and add applicable education/media markup once it is visible on the page. Classify student records, progress, certificates with personal data, private assignments and restricted learning separately.

- Use one trusted HTTPS origin, lowercase stable route segments, trailing slashes and current localized projections. Keep historic slugs distinct from stable content IDs.
- Check reciprocal language links for eligible translations of the same stable ID and type. Do not add defaults until a meaningful language-neutral canonical exists.
- Escape HTML and JSON script bodies. Derive metadata and Schema.org facts from public fields. Review Google rich-result eligibility independently. [Schema.org](https://schema.org/), [Google search gallery](https://developers.google.com/search/docs/appearance/structured-data/search-gallery)
- Read sitemap membership and canonical content from the same publisher. Use stable, bounded partitions/cursors for large catalogs and reliable dates. Initially use revalidation or no-store. Honor withdrawals on the next read.
- Later, enqueue publication events transactionally under stable feature/id/locale keys. Recheck current state before notification, bound retries and deduplicate. Keep queue failures independent of publication.
- Preserve production routing until a separately authorized activation. The initial engine has no web entry point.
