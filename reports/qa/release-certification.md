# HRM release certification, Phase 2

Review date: 2026-12-25 (New York). The requested baseline and fetched `origin/main` were `12d87f73d44c9a5f5ff869cd94eff4957b2e6edc`.

**NO-GO pending release evidence.** The ten additional regressions passed in a focused browser run. The underlying cause of HRM-026 remains unconfirmed, independent Linux/GitHub Actions execution needs verification, and no staging environment is available.

| Finding | State and evidence |
| --- | --- |
| HRM-023 | Core runtime now uses a dedicated QA profile, portable worker paths and configurable ports. An explicit non-deploying workflow exercises the Ubuntu path. Linux/GitHub Actions execution is not yet verified. |
| HRM-026 | Existing logs confirm 499 responses after waits of 13.951 s and 43.560 s. A new correlation ID links Nginx, Nuxt and FPM to Laravel request, tenant and PostgreSQL durations. The first 14-case instrumented run passed, including TEN-003 in both directions, E2E-001 and E2E-009, so it did not reproduce the timeout. No timeout was increased. |
| HRM-005, 006, 007, 008, 009, 014, 015, 016, 017, 018 | All ten Playwright cases passed in `qa/tests/backend-findings.spec.ts`. The tests use authenticated browser contexts and make real HTTP requests through Nginx and Laravel. For HRM-016, the guarded QA front controller forces failure at document metadata creation. The test asserts that both the metadata and stored bytes are absent afterward. |
| SEC-013 | Not applicable to the current cookie-session release. Sanctum middleware is present, but there is no personal-access-token migration, issuance route or revocation route. The two PHPUnit cases remain skips. AUTH-013 covers session expiry separately. |

The [performance baseline](performance-baseline.md) provides measured durations and reproduction notes. The [staging runbook](../../docs/staging-verification.md) describes the separate deployment rehearsal. The [defect register](../../docs/defects/README.md) records current dispositions.
