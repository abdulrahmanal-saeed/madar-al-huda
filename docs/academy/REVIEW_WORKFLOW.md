# Academy review and publication gates

Code: `hosting/admin/academy-review.php`. Policy: `docs/CONTENT_GOVERNANCE.md`.

`draft → source_verified → scholarly_reviewed → language_reviewed → approved → published` (or `withdrawn`).

## Rules enforced in code

- A review is one named person's verdict (`approve` / `changes_requested`) for one role on one **exact revision and content hash**. A stale read is refused.
- Roles per kind: lesson = sources, rights, scholarly, language (+ media once a media file exists); question and quiz = sources, scholarly, language, assessment; exam = scholarly, language, assessment; source = sources, rights; activity and flashcard = scholarly, language.
- Status follows the reviews: sources and rights → `source_verified`, then scholarly, then language, then every remaining role → `approved`. A `changes_requested` keeps the record in draft until a later approving review replaces it.
- Scholarly and language reviews must state the reviewer's qualification; every review stores the reviewer's name next to the signed-in account. One person may hold several roles (governance allows it) but each event names who is responsible.
- Only signed-in owners and reviewers record reviews. Only the owner publishes or withdraws. MCP keys, imports and editors never can (tested: the agent file never references these functions and has no such tool).
- Any new revision returns the record to draft and clears the approval; a published record keeps serving its published revision until the new one is approved and published.
- Publishing needs status `approved`, an approval that matches the current hash, and no blockers. Withdrawal needs a reason, hides the record at once and clears approval, so republishing needs fresh review.
- Reviews, publication log and events are immutable (triggers).

## Not in this slice

Dashboard screens for reviews (ACA-09), the published feed (ACA-08), and listing the reviewers' qualifications on the public page. Finishing code or passing tests approves nothing: all content stays draft until named reviewers act.
