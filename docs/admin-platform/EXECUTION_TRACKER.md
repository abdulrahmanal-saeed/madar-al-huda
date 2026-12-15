# Administrative Control Platform — execution tracker

Owner: ChatGPT (engineering baseline); independent review: pending.
Source: owner-supplied ADMIN_PANEL_UPGRADE_MASTER_PLAN.md, 2026-12-15, consolidated roadmap §14 and Phase 0 acceptance criteria.
Scope approved: incremental start at Phase 0 only. This is a public-safe handoff; live operational figures and private inventories must remain in owner-controlled storage, not this public repository.

## Phase 0 / ADM-00 — Baseline and recovery readiness (P0)

Status: IN_PROGRESS — gate not passed. No application changes, production writes, migration, deployment or release.

| ID | Task | Status | Evidence / next action |
|---|---|---|---|
| ADM-00-01 | Repository and CI baseline | DONE | Main 7302afdfa53198ddc85dbab5f52266c740e96c4f; Git tree non-truncated, 1,410 blobs; 169 admin PHP files, 311 Dart lib files (313 files including other extensions in prior audit), 120 PHP tests matching _test.php and 152 Dart tests. Existing Mobile CI run 49384884165 succeeded for this SHA; no fresh local tests run. |
| ADM-00-02 | Production read-only inventory | IN_PROGRESS | Authenticated MCP section discovery, catalog and relationships overviews, and Academy overview returned successfully. Catalog counts/statuses captured in owner conversation, not public Git. IDs, hashes, deployed feature flags and complete reconciliation still required. |
| ADM-00-03 | Schema and hosting baseline | IN_PROGRESS | Live storage diagnostics returned SQLite WAL and successful quick_check. Latest available Academy snapshot quick_check also succeeded. Host filesystem free-space figure is not account quota; quota/inodes, runtime limits, actual deployed schema diff and traffic remain to verify. |
| ADM-00-04 | Recovery readiness | BLOCKED | [Recovery evidence and isolated restore checklist](RECOVERY_READINESS.md). Deployment job 151968075652 confirms a newer deployment snapshot on 2026-12-14 UTC and passing synthetic Academy backup tests; real restore, remote receipts, active media coverage and off-server key recovery remain unverified. No live probe, deletion or restore. See #257 and #261; do not merge as a shortcut. |
| ADM-00-05 | Authority and effective MCP policy | IN_PROGRESS | Repository governance and read-only connector discovery reviewed; effective key scope/role matrix, publisher authority, MFA, scheduler rights and rights/identity clearance remain unverified. No publish calls. |
| ADM-00-06 | Client compatibility / design baseline | TODO | Map six profiles, token consumers, schema versions, existing feature gates, supported Android/Web builds, startup/cache benchmarks and legacy feed compatibility. Include unresolved Academy sync regression #268; verify actual device. |
| ADM-00-07 | Independent gate review | TODO | Obtain independent review of private evidence and reconcile IDs/counts/hashes; owner-approved isolated restoration. Phase 1 must not start until gate passes or the owner explicitly revises the plan. |

## Subsequent phases — not started

| Phase | Scope | Status |
|---|---|---|
| 1 | Safety and religious integrity | BLOCKED by Phase 0 |
| 2 | Unified CMS and Studio shell | TODO |
| 3 | Remote design foundation and compatible client release | TODO |
| 4 | Academy, Quran and worship | TODO |
| 5 | Media, scheduling and layout | TODO |
| 6 | Website, notifications and support | TODO |
| 7 | Productivity and operations | TODO |

## Evidence and safety rules

- Preserve published religious texts, identifiers, revisions, learner data, personal data and existing client contracts. Follow AGENTS.md and AI_BRIDGE; no content approval by automation.
- Keep production inventory (including detailed storage paths, counts, source hashes and private data) out of public Git. Use separate private evidence storage.
- Record each task owner, base/head, CI run, actual tests, review decision, blockers and next action. No self-certification of independent review.
- Use small scoped branches and draft PRs; no merge or deployment during baseline verification. A successful historical CI run is not proof of runtime behavior.
- Next action: obtain owner-side cloud/storage status and authorized isolated recovery evidence using RECOVERY_READINESS.md. Continue source-only schema, effective permissions and client contract mapping within Phase 0 while recovery is blocked.
