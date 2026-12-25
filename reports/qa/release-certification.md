# HRM release certification, Phase 2

Review date: 2026-12-25 (New York). The requested baseline and fetched `origin/main` were `12d87f73d44c9a5f5ff869cd94eff4957b2e6edc`.

**NO-GO pending release evidence.** The ten additional regressions passed in a focused browser run. Three full browser passes on the direct-loopback configuration, independent Linux/GitHub Actions execution and staging rehearsal remain release gates.

| Finding | State and evidence |
| --- | --- |
| HRM-023 | Core runtime now uses a dedicated QA profile, portable worker paths and configurable ports. An explicit non-deploying workflow exercises the Ubuntu path. Linux/GitHub Actions execution is not yet verified. |
| HRM-026 | Historic TEN-003 and E2E-001 logs recorded 499s after 13.951 s and 43.560 s. The instrumented Docker Desktop run traced two other deadline failures to the upstream connect phase, before PHP-FPM and Laravel. The QA candidate uses native Nginx and direct loopback connections. The precise reason for the historical connection failures is unconfirmed. No timeout was increased. |
| HRM-005, 006, 007, 008, 009, 014, 015, 016, 017, 018 | All ten Playwright cases passed in `qa/tests/backend-findings.spec.ts`. The tests use authenticated browser contexts and make real HTTP requests through Nginx and Laravel. For HRM-016, the guarded QA front controller forces failure at document metadata creation. The test asserts that both the metadata and stored bytes are absent afterward. |
| SEC-013 | Not applicable to the current cookie-session release. Sanctum middleware is present, but there is no personal-access-token migration, issuance route or revocation route. The two PHPUnit cases remain skips. AUTH-013 covers session expiry separately. |

The [scenario matrix](scenario-coverage-matrix.csv) contains all 443 catalogue entries, with 275 mapped to collected automated assertions, 122 tied to unimplemented capabilities, 27 needing specification, 13 blocked and six not applicable. A mapping identifies an assertion. Certification also requires its result and coverage of every required variant.

The [performance baseline](performance-baseline.md) provides measured durations and reproduction notes. The [staging runbook](../../docs/staging-verification.md) describes the separate deployment rehearsal. The [defect register](../../docs/defects/README.md) records current dispositions.
