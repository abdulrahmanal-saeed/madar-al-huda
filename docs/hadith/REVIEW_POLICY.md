# Hadith encyclopedia — review and publication policy

**Builds on:** [../CONTENT_GOVERNANCE.md](../CONTENT_GOVERNANCE.md), [../../plan/DEFINITION_OF_DONE.md](../../plan/DEFINITION_OF_DONE.md) §2.3, decision D-21.

## Lifecycle

```
draft ──► pending_review ──► approved ──► published
  ▲            │                │            │
  └─ rejected ◄┘                │            ▼
                                └──────► archived (withdrawn)
```

| State | Who sets it | Meaning |
|---|---|---|
| `draft` | editor, import, MCP tools | Work in progress. Never leaves the server. |
| `pending_review` | editor | Ready for scholarly review. |
| `rejected` | reviewer | Returned with notes; becomes a draft again. |
| `approved` | reviewer (human) | Scholarly review passed for this exact revision (content hash). |
| `published` | owner or reviewer (human) | Included in the next package build. |
| `archived` | owner or reviewer | Withdrawn; removed from the next package; history kept. |

## Rules
1. **Import is not review.** Bulk import, MCP tools and AI assistants can only create or update drafts. Nothing is published automatically.
2. **AI never approves or publishes.** No MCP tool can set `approved` or `published`, in any publish mode.
3. **Approval is bound to a revision.** Editing an approved record moves it back to `draft`.
4. **Every published hadith has:** collection and reference, narrator where known, the grade **and who graded it** where the source provides it, and the source licence status `allowed`.
5. **Do not invent.** No generated hadith text, numbering, takhrij or grading. Missing data stays empty and is hidden in the app.
6. **Gradings are not simplified.** If scholars differ, every grading is kept with its scholar. «إسناده صحيح» is a judgement on the chain only. «متفق عليه» is takhrij, not a grade.
7. **Different narrations stay separate.** Similar wording is not merged.
8. **Licences are checked at publish time.** A record whose source is `Blocked` or `restricted` cannot be published.
9. **Audit.** Every transition records who, when, the revision and notes. Rollback publishes an earlier revision as a new one; history is never deleted.

## Editorial reviews
Linguistic and editorial observations about hadith fields follow their own lifecycle and never replace this one: see [EDITORIAL_REVIEWS](EDITORIAL_REVIEWS.md). Approving such a review is not the scholarly approval of a hadith and not publication.

## Required people
- **Scholarly reviewer** (`P00-08`): named and dated on each approval. Per D-21, the full review happens before public release; private test builds may show unreviewed content only behind the existing content gate (`AppSection.hadith` is `awaitingSourceVerification`).
- **Language reviewer** for each translation language.
