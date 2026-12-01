# Merge plan for #131–#139 (prepared, NOT executed)

**Do not merge before the final approval.** Each PR is a draft stacked on the previous one; the integrated tip (#139) contains all of them and its CI covers the whole.

| Step | PR | Base now | Retarget to `main` after | Notes |
|---|---|---|---|---|
| 1 | #131 matching, identity, verse limits | `main` | – | first |
| 2 | #132 merge integrity | #131's branch | step 1 merged | |
| 3 | #133 private content guard | `main` | – (independent; may go any time after approval) | already contained in #138 |
| 4 | #134 Riyad engine and review worksheets | #132's branch | step 2 merged | |
| 5 | #135 Riyad offline integration | #134's branch | step 4 merged | |
| 6 | #136 admin and MCP read tools | #134's branch | step 4 merged | |
| 7 | #137 editorial worksheets | #134's branch | step 4 merged | |
| 8 | #138 integration of 5–7 and docs | #135's branch | steps 5–7 merged | |
| 9 | #139 SunnahSource adapter, reports, identity, archive tool, full-size test, handoff | #138's branch | step 8 merged | |

Merge in the order 1 → 9 with a **merge commit or squash** (not a rebase: the branches share merge commits). After each merge, retarget the next PRs and let CI run before the next step:
```
gh api -X PATCH repos/abdulrahmanal-saeed/madar-al-huda/pulls/<n> -f base=main
```
Rules kept: no history rewrite, no force-push, no change of repository visibility, no deletion of the Forty files; real content stays in private storage; no keys in any file.
After step 9: run `python3 tool/check_private_content.py`, the PHP hadith tests, `flutter test test/features/hadith`, and the manual device checks (`P05H-12a`–`e`). Nothing is published by merging.
