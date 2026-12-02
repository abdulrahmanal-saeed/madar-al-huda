# Madar Al-Huda development notes

Follow [AI_BRIDGE](AI_BRIDGE/README.md) for scoped branches, evidence and review. Preserve the [editorial policy](docs/CONTENT_GOVERNANCE.md), verified sources and licenses.

For each new content or application feature, document public/restricted/private access, SEO and GEO classification, AR/EN availability, structured-data facts, source attribution, publication and withdrawal, privacy and sitemap eligibility. Use the [feature registration template](docs/seo-geo/FEATURE_TEMPLATE.md).

A public PHP content module must use the shared feature registry and adapter. Keep editorial and licensing gates in the source and verify both accessible and forbidden states in the repository's public-web tests. Private modules remain classified and have no public adapter, route or sitemap membership.
