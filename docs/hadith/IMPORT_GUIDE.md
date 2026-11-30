# Hadith encyclopedia — import guide

**Status:** the device side (package format and validation) is implemented in PR 2. The admin import flow is PR 3; this guide will be completed there.

## Pipeline (admin, PR 3)
1. **Upload** JSON, CSV or a ZIP data package.
2. **Parse** into the canonical model ([DATA_SCHEMA.md](DATA_SCHEMA.md)).
3. **Validate** required fields, ids, links, numbering per edition, and source licence status.
4. **Preview** the records as they would appear, in Arabic and English.
5. **Detect duplicates** by `stable_id`, `legacy_id` and (book, edition, number). Similar wording is reported, never merged automatically.
6. **Show conflicts** against existing drafts and published revisions.
7. **Review changes** field by field.
8. **Commit to draft** with a preview token, so a stale preview cannot be committed.
9. **Scholarly review** ([REVIEW_POLICY.md](REVIEW_POLICY.md)).
10. **Publish**, which builds a new package version.

Imports are repeatable: running the same file twice updates the same records by `stable_id` and creates no duplicates. Nothing is published automatically.

## Rules for imported data
- Keep imported text exactly as published. Never "fix" wording in an imported field; add an editorial note instead.
- Record the source and its version for every field group.
- Do not import from a source whose status in [SOURCES_AND_LICENSES.md](SOURCES_AND_LICENSES.md) is not cleared.
- Leave missing data empty. Never generate hadith text, numbers, takhrij or gradings.

## Building a package from published records
The server builds packages only from published records whose sources allow redistribution, in the format described in [OFFLINE_PACKAGES.md](OFFLINE_PACKAGES.md). The app validates every rule again, so a package that slips past the server is still refused on the device.
