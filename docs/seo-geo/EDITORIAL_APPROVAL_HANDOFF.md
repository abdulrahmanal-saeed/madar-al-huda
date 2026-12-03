# Web publication evidence for the first three catalogs

The current controller serves only the informational hubs. This handoff prepares decisions for a later authorized rollout. An inventory entry is a review candidate.

## Required decision record

For each selected feature, stable ID and locale, record the exact SHA-256 from the candidate inventory and two private references:

| Field | Evidence |
|---|---|
| Editorial review reference | A dated decision naming the reviewing person and their role or qualification, the approved text and source edition, the covered IDs or chapter range, and the covered language. Record the language review for Arabic and for each translated locale. A review can cover a batch if the signed record lists its exact candidate hashes. |
| Web rights reference | The rights holder, exact source edition or original-work owner, the official licence link or written permission, and the covered IDs, fields and languages. Record whether it allows public website display, any restrictions on indexing, caching or adaptation, applicable expiry, and required credit. An app-only permission leaves website publication pending. |
| Publisher decision | Record the authorized publisher's decision to include the approved batch in the public website. Keep it separate from the later authorization to activate or deploy the site. |

If an official licence clearly covers the intended website use, record that licence and its conditions. If the scope is unclear, record clarification from the rights holder or leave the rights decision pending. Keep names, correspondence and signed decisions in the private review tracker. Record only references to them in the runtime decision map.

This catalog configuration makes approved pages indexable. Content with display-only rights stays pending until there is a suitable non-indexed configuration.

## What is needed by catalog

- **Arabic Quran.** Confirm the first chapter scope, including whether to review all 114 chapters in one batch. The project already pins Tanzil Uthmani 1.1 text and metadata and records their SHA-256 values. Provide an editorial sign-off on that exact Arabic edition, the selected chapter hashes and the intended presentation. For the Arabic text, record Tanzil's site-use terms, visible attribution link and copyright notice. A translation, tafsir or recording needs its own identified release, reviewer and rights record. [Tanzil terms](https://tanzil.net/docs/Text_License) · [Project source register](../CONTENT_SOURCES.md)
- **Daily adhkar.** Select the stable IDs and approved locales. Provide the exact wording and translation decisions, primary citation, count and variant basis, and grading attribution where the record includes it. Record authorship or rights evidence for each wording, translation and commentary. A source decision may cover multiple entries with the same edition and terms. [Existing adhkar source handoff](../content/adhkar/README.md)
- **Names of Allah.** Reuse evidence locators from the existing published Arabic and English records. A verified source map can supply HTTPS links when the feed has no source URL. Review the Arabic name, transliteration, meaning, proof and all displayed optional explanation, impact or supplication. Record rights for each authored or borrowed explanatory field and translation. A citation link supports source verification. The wording, translation and other displayed fields still require a web rights decision. [Publication governance](../CONTENT_GOVERNANCE.md)

The publisher can approve the entire current published scope as one batch. Record that decision against the exact exported candidates and the published input digest. Preserve existing source flags and qualified reviewer decisions in their original form. Verify published provider terms against the edition and exact wording in use.

## Build an inventory privately

Run from the repository root. Running the tool without an option inventories the pinned Quran. A local public library JSON export adds adhkar and Names candidates.

~~~sh
php hosting/tools/catalog-approval-inventory.php --published-json=/path/to/published-library.json
~~~

For Names with evidence text and no source URL, add `--names-source-map=/path/to/names-source-map.json` after the input option. Supply a trusted local JSON file with `kind: "madar-names-source-mapping"`, `schemaVersion: 1` and an `entries` array. Each entry contains the stable `id`, verified HTTPS `sourceUrl` and `evidenceSha256`, the SHA-256 of the JSON array of the Arabic and English evidence strings encoded without escaping Unicode or slashes. A change to either evidence string makes that link ineligible. Store the audit locally. The map supplies a citation, and web approval remains a separate input.

The operator can instead use a local SQLite copy with `--library-db=FILE`. The tool opens the copy read-only and selects only the published column. Its output includes feature, ID, locale, route and SHA-256. It emits review candidates without decision references or religious wording. Keep database copies private. Share selected candidate IDs, hashes and evidence references through the private review process.

In a trusted publication system, a completed decision is keyed by feature, locale and ID. It contains `state=approved`, the matching `sha256`, a `reviewReference` and a `webRightsReference`. Record a withdrawal or replace the decision when rights change or the public projection changes. Store the actual decisions outside the document root and outside Git.
