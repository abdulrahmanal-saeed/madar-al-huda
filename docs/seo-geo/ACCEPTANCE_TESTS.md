# Acceptance tests

| Area | Required evidence |
|---|---|
| Registry | A new fixture adapter works without core changes. Unknown routes, invalid policies and draft, withdrawn, restricted, private and unlicensed records are denied. |
| Metadata | Same-origin canonical, real reciprocal translations, direction, language, localized heads and parseable script-safe JSON-LD derived from visible facts. |
| HTTP | Apache staging verifies rollout flag, Flutter fallback, existing app routes, real 404, redirect/method behavior and exact content types. |
| Discovery | Parse XML, test growth and withdrawal, compare each URL against live canonical status and verify robots training settings. |
| Admin and release | Verify auth, roles, CSRF, revisions, external redirect rejection, cache invalidation, database safety, backup and rollback. |
| App and quality | Existing CI, Android App Links/deep links, privacy/APK/playback, RTL/LTR, keyboard and mobile layout. Capture lab and field metrics independently. |

Use synthetic data and representative catalogs. Production data stays outside CI.
