# Editorial and linguistic reviews of hadiths (P05H-24)

A **review** is an observation about one field, or one list element, of a hadith: what is wrong, what is suggested, why, with what reference. It lives in its own tables with its own revision and history. It is **not** a change to the hadith.

| A review can | A review can never |
|---|---|
| say a translation is incomplete, a term is wrong, a character is broken, benefits do not line up | change the Arabic text, translation, explanation, benefits, word meanings, grades, references, editorial note or sources |
| propose bilingual wording | apply that wording, even when approved |
| be approved, rejected, resolved by a person | be published, or reach the app, the public API or the offline packages |
| be created and updated as a **draft** over MCP | be approved, resolved, rejected or given rights over MCP |

Creating or changing a review does **not** raise the hadith's revision, change its publication state, or touch `editorNote`. Test: `hosting/tests/hadith_review_test.php` compares every hadith, revision, event and numbering row byte for byte before and after reviews, approvals and rights changes.

## Where the data lives (migration 2, made once, safe when several PHP processes arrive together)
| Table | What it holds |
|---|---|
| `hadith_reviews` | one row per review: `id`, `hadith_id`, `field_path`, `language` (ar, en, both), `category`, `issue_type`, `severity`, `original_excerpt`, `original_hash`, `suggested_ar/en`, `reason_ar/en`, `refs`, `source_id`, `source_revision` (the hadith revision reviewed), `review_revision` (the review's own), `status`, `group_id`, `alignment`, `rights_status`, `resolution_note`, `dedupe_key` (unique), `created_at/by`, `updated_at`, `reviewed_at/by` |
| `hadith_review_history` | one row per change (created, updated, status, rights, stale): actor, time, from/to status, the old and new values, the note. Immutable (triggers refuse update and delete) |
| `hadith_review_inspections` | "this field was looked at" with the content hash, so a field with **no** finding is also recorded |

Indexes serve the lists and filters: by hadith, status, severity, category and issue, language, group, rights, update time; the book and number filters use the existing numbering index. Lists are paged by a cursor (`seq`), never loaded whole.

## Fields reviewed
`fieldPath` is **not free text**. Only these paths exist; anything else is refused:

- `title.ar|en`, `text.ar|en`, `explanation.ar|en`, `takhrij.ar|en`, `editorNote.ar|en` (category `editorial`), `narrator.ar|en|id`, `isnad`
- a whole list: `benefits`, `words`, `gradings`, `references`
- one element: `benefits[i]`, `words[i]`, `gradings[i]`, `references[i]`, or a part of it: `benefits[i].text.ar|en`, `words[i].word`, `words[i].meaning.ar|en`, `gradings[i].grade|scholar.ar|en`, `references[i].book.ar|en`
- `context` (title, text, narrator and isnad together) for `scholarly_context` or `editorial`

**A list element is named by its index and the hash of its content** (`originalHash`). If the list is reordered the review follows its content; if the element changed or went, the review is stale; two identical elements are never guessed between.

Categories: title, text, narrator, explanation, benefits, words, takhrij, gradings, references, editorial, scholarly_context. Issue types: missing_translation, incomplete_translation, mistranslation, semantic_mismatch, terminology, grammar, spelling, diacritics, punctuation, encoding, alignment, duplicate, attribution, source_verification, scholarly_review_required, style_improvement. Each has a **nature**: `defect` (a confirmed error), `improvement` (style), `scholarly` (needs a scholar), `verification` (check a source).

## Creating a review
1. Read the hadith (`hadith_get_item` / `hadith_get_items`) and copy an **exact excerpt** of the current text. A preview refuses an excerpt that is not, byte for byte, in the current field (a private-use character such as U+F020 is quoted as it is). An empty field has an empty excerpt.
2. Choose path, language, category, issue type, severity; give a reason in Arabic and/or English; optionally a suggestion `{ar,en}`, references, a registered `sourceId`, a `groupId`.
3. The review is anchored to the field's current hash. Sending a different `originalHash` is a conflict that names the current one.

## Preview → owner → commit (MCP)
1. `hadith_review_contract` for the exact shapes and limits.
2. `hadith_preview_reviews` with up to **200** items (`create`, `update`, `inspect`). Nothing is saved; it answers `created`, `updated`, `unchanged`, `duplicate`, `conflict` or `error` per item with warnings, and a **confirmation** if there is no error. The answer never omits a result; if it would be too large it is refused with a request for fewer items.
3. Show the owner the preview.
4. After the owner's explicit yes: `hadith_commit_reviews` with the **same payload**, the confirmation and `ownerConfirmed: true`.

The confirmation is tied to the key, the operation, the exact payload and what the preview decided, and lasts 15 minutes. At commit everything is decided again under one write lock; if a hadith or a review changed since, the commit is refused ("preview again"). All or nothing: one failing item saves none. Sending the same batch again creates nothing twice (`duplicate`); two processes sending it at once create it once. A confirmation cannot be used a second time because the result it vouched for no longer exists.

**The owner's yes saves drafts. It is not a scholarly approval and not a rights decision.**

## Updating
`update` needs the review's `id` and `expectedReviewRevision`. Over MCP only a **draft**, a review that **needs changes** or a **stale** one can be updated; it returns to draft. A stale review is brought back by an update that carries the current `originalHash` (that is the "compare again").

## Review lifecycle (people, in the dashboard)
`draft → in_review → approved → resolved`; also `needs_changes`, `rejected`, `stale`. Allowed moves only (`HADITH_REVIEW_TRANSITIONS`); sending for review is an editor's step, deciding is the reviewer's and the owner's. Rejecting or asking for changes needs a note; **resolving needs a note on how the issue was dealt with**. Approval is the approval of the *observation*: it does not publish, and it does not apply the suggestion. Every step is in the history with who, when and the old and new values.

## Stale reviews
When a hadith is saved (any path: dashboard, import, MCP), the reviews of that hadith whose **own** target changed become `stale` (history entry by `system:stale-detector`); a change to another field does not. They are kept. Staleness is also checked at preview, at commit and at approval, so a change that bypassed the hook is still noticed. A stale review cannot be approved or resolved until it is compared again and updated.

## Source rights
- `rightsStatus`: `pending` (default), `permitted`, `restricted`. MCP can send `pending` or `restricted`, never `permitted`; the **owner** sets `permitted` in the dashboard, with a note on what it rests on. A `restricted` review cannot be approved or resolved. New suggested wording returns rights to `pending`.
- The owner's approval to save a batch is **not evidence of the right to use third-party wording**. Re-wording a protected text is not assumed to be free to use.
- A suggestion for wording from a source whose `modification` is not `allowed` stays a note (warned in the preview); `sourceId` must be a registered source; a source that does not allow redistribution is warned about.
- Reviews are staff-only: not in `?feed=hadith-manifest`, not in packages, not in the app, not in `hadith_get_item`. A future "alternative translation" display is a separate phase after rights and approval are checked.

## Aligning benefits that do not match (Arabic and English)
Benefits have no stable id and often differ between languages (for example 5 Arabic and 4 English records, 9 single-language records). A review records how they relate and proposes a bilingual set; it never merges, removes or fills them, and never matches by order alone:

`alignment: {relation, targets: [{path: "benefits[i]", hash, language}]}`, the first target being the review's own `fieldPath`.

| relation | targets |
|---|---|
| `one-to-one` | one Arabic item, one English item |
| `one-to-many` | one Arabic, two or more English |
| `many-to-one` | two or more Arabic, one English |
| `unmatched` | one item with no counterpart |

Group related observations with `groupId`. The suggestion is a separate bilingual proposal; approving it does not publish it.

## Coverage (`hadith_review_coverage`, and the dashboard)
Three things are counted **apart**: *observations* (reviews; by status, category, language, severity; unresolved critical; stale; rights pending), *inspection* (fields recorded as looked at, with or without a finding), and *human approval* (hadiths with an approved or resolved review). A hadith with one review is **not** review-complete.

To record a field was inspected with no issue: `{"op":"inspect","hadithId":"…","fieldPath":"text.en","note":"…"}` (a whole field, list or `context`; saved with the same preview and confirmation).

## Dashboard (`المراجعات التحريرية | Editorial Reviews`, a tab of the hadith editor)
Statistics; filters by book, hadith number, id, text, language, category, issue type, severity, status and rights; pages of 25 with "next"; a review shows the current text and the suggestion side by side with the differences marked (display only), the reason, references, alignment, hadith revision and review revision, a clear warning when stale, and its history. Editors create and submit; reviewers and the owner decide; only the owner sets rights. Reviewers and the owner export a page of up to 1000 reviews as JSON or CSV (`?hadith_review_export=json|csv&after=<cursor>`; spreadsheet formulas are neutralised). All output is HTML-escaped; every action is a POST with the CSRF token and is audited.

## Limits (reused from the connector)
200 items and 4 MiB per batch; texts 8000 characters, excerpt 500; list pages 50; per-key rate limit, concurrency, `Retry-After` and request-size rules as in [ADMIN_MCP_HANDOFF](ADMIN_MCP_HANDOFF.md). Nothing is cut silently.
