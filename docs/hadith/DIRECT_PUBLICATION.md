# Direct publication and private editorial conversion

## Implementation

The direct dashboard flow supersedes the mandatory approval steps introduced by
[#149](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/149),
[#157](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/157) and
[#160](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/160). The hadith
page contains the bilingual editor, structured lists, related content and
revision history. The archive is read-only and available to publishers. Historical
release markers continue to govern historical snapshots. Direct release records an
audit event and continues to recheck current source rights on public delivery.

A publication preview evaluates the exact selected revisions in dependency
order. The confirmation is tied to the account, revisions, source revisions,
warnings and blockers. It releases only eligible records, updates the public
catalogue, reading and search indexes, and versions changed packages in the same
operation. The report identifies any package build errors. Drafts and archive
records stay private. Bulk withdrawal uses the same preview and confirmation.
Restore a formerly published revision from the editor's history.

## MCP draft contract

1. Read the schema with `hadith_import_contract` and retrieve the latest
   record and revision using `hadith_get_items` or `hadith_get_item`.
2. Pass `hadith_preview_import` an envelope with `schemaVersion: 1` and up to
   200 items. Use `create` for a new record or `patch` with the exact
   `expectedRevision` for existing hadiths, books or relationships.
3. Pass the identical payload and the returned token to `hadith_commit_import`
   with `confirmDraft: true`. The batch writes atomically to drafts. Existing
   clients can keep sending `ownerConfirmed: true` for compatibility.
4. Use the relationship validation, preview and commit tools for draft
   relationships when a derived ID is needed. Check targets and any blockers
   in the preview. The commit accepts the same draft confirmation flag.

A patch applies only supplied fields, merges members of bilingual objects and
replaces only explicitly supplied lists. Include the existing list entries you
want to keep. Stable IDs, imported wording, source versions and book numbering
use the source-import path. Books can patch bilingual author and description.
Use `editorialNarrators`, `editorialGlossary` and `editorialWarnings` for
cited structured entries. `editorialEnrichment` accepts independent
explanations, attributed scholarly opinions within explanations, benefits,
takhrij, scoped gradings, parallel narrations and translation clarifications.
Set `origin: madar_original` for independently authored explanations and cite
registered evidence. For third-party wording, declare `origin: third_party`,
`usage` and `materialSourceIds`. A source that forbids redistribution blocks
publication. Adaptation also requires modification permission.

Example item for the `items` list

~~~json
{
  "kind": "hadith",
  "operation": "patch",
  "expectedRevision": 7,
  "record": {
    "stableId": "mh:example",
    "title": {"en": "Updated English title"},
    "editorialEnrichment": [{
      "id": "translation-note-1",
      "type": "translation_clarification",
      "text": {"ar": "توضيح مستقل", "en": "Independent clarification"},
      "origin": "madar_original",
      "references": [{"sourceId": "registered-source-id", "citation": "Verified locator"}]
    }]
  }
}
~~~

## Migration plan and dry run

There is no automatic conversion at dashboard boot. Run the following only
against a private copy for review. The CLI report contains unpublished editorial
text and is intended for staff storage.

~~~bash
umask 077
sqlite3 /private/admin.sqlite ".backup /private/hadith-review-copy.sqlite"
php hosting/hadith-review-migration.php --db=/private/hadith-review-copy.sqlite > /private/hadith-preview.json
~~~

The read-only preview scans all collections, including Nawawi, Qudsi, Dehlawi
and unassigned archival rows when present. For each original review ID it
shows the proposal, references, destination field and normalized candidate,
revision, conversion outcome and reason. It lists per-collection counts and
expected before/after totals. One record can appear in multiple collection
totals. Conversion saves safely attributable bilingual content. Scholarly
claims and proposed grading or narrator research become clearly marked notes
when attributable. Rejected, ambiguous, stale, restricted or unverifiable
proposals remain accessible in the private archive. Resolving a conflict can
be done in the ordinary editor against a new preview. A repeated conversion
recognizes its prior outputs and existing equivalent entries.

To rehearse on the copy, pass the exact token returned by the dry run and a
fresh backup destination. The command verifies the backup before committing,
checks the plan from the same transaction, and returns actual after counts.

~~~bash
php hosting/hadith-review-migration.php --db=/private/hadith-review-copy.sqlite   --apply=PREVIEW_CONFIRMATION --backup=/private/hadith-before-conversion.sqlite   > /private/hadith-apply.json
~~~

Compare published revision pointers, package inventory, original review IDs
and inspection counts against the backup. Re-run the preview to verify there
are no further eligible writes. Share only aggregate results. Repeat against
an approved database only after separate authorization and a fresh preview. The
command creates draft revisions, keeps every original review and inspection, and
writes the review IDs into a private conversion audit event.

### Synthetic migration preview

The 40-hadith test fixture uses the Dehlawi collection ID and models 334
observations and 560 inspections. No production snapshot was used.

| Outcome | Count |
| --- | ---: |
| Convertible to draft | 291 |
| Preserved privately as proposed wording corrections | 40 |
| Source not cleared | 2 |
| Conflicting glossary proposal | 1 |

The 291 conversions include 40 explanations, 80 benefits, 89 glossary terms
and 82 labeled research warnings. One application creates 40 draft revisions,
moving the total from 44 to 84, and records 40 audit events. The 334 private
review records, 334 review history entries and 560 inspections remain. A
second dry run proposes zero draft writes. Reviewers can generate the full
per-observation preview from an authorized private copy before applying it.

### Seerah and Companions

The public library currently exposes both series with empty `contentType`.
The supported **Library sections** action can classify the existing sections
`s-9ca73c08c3bd` as `seerah` and `s-01a2e7096093` as `companions` while
preserving their stable IDs. Validate the expected episodes against the library
draft and publish the library metadata only after authorization. The relationship
dashboard's preflight distinguishes a missing target, a draft-only target and a
target available for publication. [Public library catalogue](https://quran.abdulrahmanalsaeed.com/admin/?feed=library)

## Rollback

For a conversion rehearsal, keep the post-run copy and restore the checked
pre-run backup to a separate path. For an authorized live recovery, freeze
writes, retain a fresh backup of the current state and restore the pre-conversion
backup only if subsequent writes can also be recovered. If later edits must be
preserved, use the `editorial_draft_migrated` audit events and revision history
to identify affected IDs, then save a new draft with the preceding content only
when the latest revision matches the expected state. This retains the audit log.

After a release, use Withdraw or restore an earlier published revision through
the dashboard. If rebuilding database-derived indexes is necessary, run the
documented [online index recovery](ONLINE_READING.md) and use the dashboard's
package build retry. Validate the online book, search results, manifest and
offline package revision before reopening writes.


## MCP schema and production migration follow-up

The MCP server advertises `patch` in both import tools. If a connected client
still rejects it before sending the request, refresh its registered tool
definitions (or reconnect the client) and compare tool discovery against
`hadith_import_contract`. The server continues accepting `ownerConfirmed`
for existing draft confirmation callers.

The actual Dehlawi phase-4 and phase-5 groups are different from the original
synthetic fixture: the first-party glossary proposals pack matched Arabic and
English headword lines; benefits pack two bilingual items; explanations use two
language-specific reviews. The converter now recognizes only those known
first-party groups on the 40 stable Dehlawi IDs, requires current non-restricted
proposals and a registered modifiable, redistributable internal source, and
preserves both original review IDs for combined explanations. Ambiguous,
restricted, conflicting and unverifiable proposals stay in the private archive.
The independent editorial citation describes authorship, not a verified external
scholarly authority. Unverified research without registered material provenance
is not converted into public grading or narrator facts.

GitHub Actions workflow **Preview or apply Hadith editorial draft migration**
runs a read-only production preview on a relevant main-branch update. It may also
be run manually on main with `mode=preview`. Its log contains only aggregate
counts and the confirmation hash; the full report is private on Hostinger.
The `apply` mode requires the exact reviewed preview hash, uses the existing
verified SSH connection, creates and checks a fresh private SQLite backup before
the draft-only conversion, and refuses a changed preview. It then reruns the
preview for idempotency. No production migration is performed on a pull request,
and neither mode publishes a hadith, relationship, or package. The production
preview, not the synthetic fixture, determines actual conversion counts.
