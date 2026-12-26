# HRM release certification, Phase 2

Review date: December 25, 2026 (New York). The requested baseline and fetched `origin/main` were `12d87f73d44c9a5f5ff869cd94eff4957b2e6edc`. The QA candidate was `73c0ac5eb75736c1abf64f01110f227cd10e7dd1`. The candidate adds QA tests, fixture and runtime tooling, evidence handling, CI configuration and documentation. It adds no application migrations or runtime dependencies to the deployed application.

**NO-GO for production.** Staging was unavailable. Tenant upgrade, backup restore, coordinated rollback, deployed session and cache boundaries, private S3, scheduled commands, subscription scope and applicable WPS provider checks remain open. See [the staging verification runbook](../../docs/staging-verification.md).

## Test results

| Suite | Executable instances | Passed | Failed | Skipped | Blocked | Evidence |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Laravel SQLite | 663 | 633 | 0 | 30 | 0 | `candidate-sqlite-isolated/junit.xml`, 4,522 assertions |
| Laravel PostgreSQL 16.14, including concurrency | 663 | 661 | 0 | 2 | 0 | `candidate-pg/junit.xml`, 5,703 assertions |
| Nuxt/Vue unit | 35 | 35 | 0 | 0 | 0 | `candidate-frontend.log` |
| Python automation unit | 23 | 23 | 0 | 0 | 0 | `candidate-python.xml` |
| Python QA reporting and sanitization | 6 | 6 | 0 | 0 | 0 | `python3 -m unittest discover -s qa -p 'test_*.py'` |
| Python independent Decimal fixture checks | 13 | 13 | 0 | 0 | 0 | `python3 qa/verify-oracles.py` |
| Python Selenium live UI | 100 | 96 | 0 | 4 | 0 | `selenium-browser.log`; launched during `c456de1091d73b89f0f5844f706b6b71e39bcb3c` work. The Selenium suite and its served application sources are identical in the candidate. |
| Playwright 1 | 367 | 367 | 0 | 0 | 0 | `candidate-browser-1`, 34m 01s including setup and cleanup |
| Playwright 2 | 367 | 363 | 4 | 0 | 0 | `candidate-browser-2`, 34m 19s. See HRM-029 below. |
| Playwright 3 | 367 | 367 | 0 | 0 | 0 | `candidate-browser-3`, 34m 13s including setup and cleanup |

All three Playwright runs started from the clean candidate and allocated fresh independent PostgreSQL tenants, random session keys and private local storage. Each ran 33 smoke instances across Chromium, Firefox, WebKit and mobile Chromium, then all 334 module instances. That includes all tests discovered for the original regression suite and its additions. Across the three runs, 1,097 of 1,101 instances passed, with four failures and zero skips or retries. Two clean runs do not meet the three-clean-run gate.

The 30 SQLite skips include PostgreSQL-only checks and the two personal-access-token (PAT) cases. PostgreSQL skipped only the PAT expiry and revocation cases. The application uses Sanctum cookie sessions and has no PAT storage migration, issuance endpoint or revocation endpoint. SEC-013 is inapplicable to the current release. AUTH-013 verifies cookie-session expiry. Selenium recorded four explicitly inapplicable account capability combinations. A separate Playwright probe stopped in fixture setup after 300 seconds while the PostgreSQL suite was running. That probe ran no browser assertions. Each acceptance run provisioned successfully once the suites ran in sequence.

Run evidence was retained under `/private/tmp/hrm-phase2.SmnBh6Do`. Each full browser result includes `environment.json`, JUnit, raw Playwright JSON and per-layer timing logs. All three acceptance runs recorded successful cleanup of their owned processes and synthetic databases.

## Findings

| ID | Status | Evidence and affected files |
| --- | --- | --- |
| HRM-023 | Implemented locally, independent platform verification pending | The QA PostgreSQL profile, dedicated role, worker paths and configurable ports live in `qa/runtime.json`, `qa/runtime-profile.php`, `backend/tests/postgres-bootstrap.php` and `qa/run.py`. The direct-loopback proxy works on macOS. The Ubuntu workflow is in `.github/workflows/release-qa.yml`. Linux and GitHub Actions were not executed in this audit. |
| HRM-026 | Local mitigation verified, historical cause unconfirmed | Both TEN-003 directions and E2E-001 passed on all three native-loopback runs. Instrumented failures on the old proxy had no completed upstream connection and never reached PHP-FPM or Laravel. That isolates the observed stall to upstream connection establishment on the Docker Desktop path. The earlier failures lack connection timings. No request timeout was increased. See the [performance baseline](performance-baseline.md) for the traces and quantitative comparison. |
| HRM-027 | Verified QA fixture fix | The exploratory run gave tenant B a payroll ID already used in tenant A. The application returned A's own period. `qa/fixture.php` now seeds a reserved B-only record. `qa/tests/completion-security.spec.ts` verifies the B record, A read denial, A export denial and unchanged B state. TEN-007 passed in all three final runs. |
| HRM-028 | Verified QA evidence fix | Playwright had included disposable auth headers in formatted error output. `qa/sanitize.py` now redacts the headers from both text and structured error messages. `qa/test_reporting.py` exercises both formats and a scan of the affected sanitized text found no remaining header values. |
| HRM-029 | Open, medium severity QA release blocker | UI-010 ignored an HTTP 429 from cleanup. Its retained draft caused four subsequent exact-list failures in run 2. |

### HRM-029 rate-limited fixture cleanup

1. Run the complete module stage on fresh fixtures with the normal shared request budget. In run 2, UI-010 submitted a draft while exercising duplicate-click prevention. The create returned 201.
2. In the run 2 Nginx log, `GET /api/employees/174` verified the new employee. At 14:12:02.707 UTC, `DELETE /api/employees/174` returned 429. `qa/tests/completion-ui.spec.ts:75` awaits the cleanup request but does not check its status. The UI POST also bypasses the creation tracker used by the helper in `qa/support/fixtures.ts`.
3. TEN-002 and the HR manager, payroll manager and read-only role cases in `qa/tests/security.spec.ts` each reported the same extra employee ID 174. Their exact employee-set assertions remained intact. This reproduced a QA state leak within tenant A. There was no observed cross-tenant data exposure.

Register UI-created employees with the guarded fixture cleanup path and verify that each created record is absent before the next fixture-sensitive test. Exercise cleanup when normal API calls receive 429 and preserve the existing assertion that only one employee was created. Then repeat three full isolated runs. HRM-029 was reported for prioritization.

## Coverage and release gates

The [scenario-coverage matrix](scenario-coverage-matrix.csv) records all 443 catalogue scenarios. It maps 275 to automated assertions, with another 122 tied to unimplemented workflows, 27 needing specification, 13 blocked and six inapplicable. Mapped scenarios may still require a browser variant or deployment-level evidence. Review the open and excluded P0 cases against the agreed production scope, especially end-to-end sick-leave payroll and WPS provider workflows.

The added browser regressions cover HRM-005, 006, 007, 008, 009, 014, 015, 016, 017 and 018. All ten passed in each full attempt. They use authenticated browser contexts and real HTTP requests. The document cleanup test injects its failure at metadata persistence through a guarded QA-only front controller and checks both the metadata and stored file.

Before production, close HRM-029, obtain three clean full browser results, verify the Linux and GitHub Actions path, and complete the [staging verification](../../docs/staging-verification.md) with representative tenant databases and cloud storage. See the [defect register](../../docs/defects/README.md) for each of the 21 original findings.

## Remediation branch follow-up

The full regression table above remains historical evidence for `73c0ac5`. The later remediation runtime candidate is `67cfd32c0af11c95c18f7926ee6fd773deda505b`. Complete browser certification uses `291110966ca307a0c951616a29f835cde7ef4243`, which narrows one test locator and carries the latest documentation. Its current disposition is **NO-GO**. See the [candidate results](final-remediation-results.md), [machine-readable evidence](remediation-evidence.json), and [staging rehearsal](../../docs/staging-verification.md).
