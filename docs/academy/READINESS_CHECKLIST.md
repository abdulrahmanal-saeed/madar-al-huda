# Readiness checklist

Use `academy_readiness_report` (MCP) or the «مركز المتابعة» tab for the live numbers. A level is **ready for review**, never "ready to publish": publication is always an owner decision.

## Content (per level)

- [ ] Every lesson id of the level exists (FND 80, INT 121, ADV 159) with Arabic and English article.
- [ ] Every lesson has a quiz, review cards, an activity and sources (`academy_list_missing_content` is empty or accepted).
- [ ] Track exams, level final and `ACADEMY-FINAL` have their blueprints and enough eligible questions.
- [ ] `academy_validate_relationships`: no unresolved or missing-target links that the owner has not accepted.
- [ ] Media slots verified (`academy_media_verify`), or the lesson is explicitly text-only.

## Review (human, per revision hash)

- [ ] Scholarly, language, assessment, media, sources and rights reviewers named and assigned.
- [ ] Each approval is on the exact revision hash that will be published.
- [ ] Withdrawal procedure known and tested on a draft.

## Operations

- [ ] Drive service-account key installed outside the web root; Drive folders shared read-only with it.
- [ ] `ACADEMY_BACKUP_DIR` writable, `ACADEMY_MEDIA_QUOTA` set to the plan; a snapshot exists from the last import.
- [ ] Tests green on the deploy commit; `?feed=academy-manifest` answers when the switch is off (gated) and on.
- [ ] MCP tool list refreshed inside ChatGPT and the new tools respond.
- [ ] Owner switch stays **off** until reviewers finish.

## Honest gaps (still true today)

Never run against real Google; no device or live-host verification; Play bundle not built; no automated restore; no penetration test.
