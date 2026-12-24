# HRM final regression and production-readiness audit

Audit date: 2026-12-24

Audited commit: `b371128d2efab7008fe35727c0ba6cdce09527f9` (`Fix HRM-013 employee validation accessibility`). The worktree was clean and `main` matched `origin/main` at the start of the audit. No application code or tests were modified during this audit.

## Rerun after restoring the test environment

The remote `main` still pointed to the audited commit. The rerun used the dedicated `hrm-qa` Docker Compose project on port `55433`, isolated test storage, and the existing Python virtual environment. The table below records the rerun. The initial attempts remain below as historical evidence.

| Suite | Total | Passed | Failed | Skipped | Blocked | Evidence |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Laravel SQLite | 662 | 633 | 0 | 29 | 0 | 4,522 assertions. Direct PHPUnit with a 512 MB limit completed. `/private/tmp/hrm-audit-sqlite.CSgI2EvJ/junit.xml`. |
| Frontend unit tests | 35 | 35 | 0 | 0 | 0 | All five frontend unit test files. |
| Python automation unit tests | 23 | 23 | 0 | 0 | 0 | Existing virtual environment, `pytest -q tests/unit`. |
| Laravel PostgreSQL | 662 | 660 | 0 | 2 | 0 | 5,671 assertions in 25m 20s. Includes the PostgreSQL integration and concurrency tests. `/private/tmp/hrm-audit-pg.gJEu4QBX/junit.xml`. |
| Playwright smoke | 33 | 33 | 0 | 0 | 0 | Chromium, Firefox, WebKit and mobile Chromium. `raw/smoke.json`. |
| Playwright modules | 324 | 319 | 5 | 0 | 0 | 29 minutes. `raw/modules.json` and `modules.log`. |
| Playwright total | 357 | 352 | 5 | 0 | 0 | No retries or flaky results. The runner removed its disposable databases and processes. |

Playwright discovered 357 executable test instances at this commit. The separate QA catalogue lists 443 scenarios, including 352 baseline entries. The executable count includes browser variants and does not establish coverage of every catalogue entry.

The suite execution blockers in HRM-022 were cleared for this rerun. The browser release gate is still failing on the five assertions described below. These results come from the fresh stage JSON files. The dashboard aggregates prior and current artifacts, so its counts differ. The new browser coverage for the ten backend-only findings was outside this execution-only rerun and remains open.

Both PostgreSQL skips were the revoked and expired personal-access-token cases under SEC-013. Token issuance and storage are not implemented. Cookie session coverage ran separately.

### HRM-024 — Shared Playwright employee fixture remains active (Medium, QA)

Run the full module stage with fresh fixtures. The authorized salary scenario in `qa/tests/employee-compensation.spec.ts:6` creates an `HRM003-` draft through the API, then updates its salary. Four later list checks in `qa/tests/security.spec.ts:9` and `:37` received one additional employee ID, 172, compared with their independent seed lists. A read-only check of the disposable tenant A database during the run confirmed that ID 172 was an active fixture row in that same tenant, with an `HRM003-` code and an empty `deleted_at`. Both tenants’ foreign-ID GET, PUT and DELETE checks passed. The four failing assertions did not establish cross-tenant exposure, and three role cases stopped before checking salary projection.

Inspect the cleanup registration and teardown in `qa/support/fixtures.ts` and `qa/fixture.php` (`cleanup-records`). Make teardown verify that the employee is gone from the active query, then rerun the complete suite with the existing exact-ID assertions intact. Evidence is in `modules.log` and `test-results/modules/` for TEN-002 and the three QA-RBAC cases.

### HRM-025 — Browser concurrency scenario omits the required employee version (High, QA release gate)

Run Playwright E2E-009 with the guarded QA runtime. At `qa/tests/security.spec.ts:66`, the test coordinates two tenant sessions over independent FPM workers. The update request built in its PUT loop omits `version`. The full run failed at the HTTP status assertion with 422 instead of 200, before verifying persistence after the write. `backend/app/Http/Requests/Employee/UpdateEmployeeRequest.php` requires a positive version. The completed PHPUnit PostgreSQL run provides separate concurrency evidence.

Build each PUT with the version returned by that tenant’s preceding GET, refresh the versions each round, and retain the barrier, HTTP status and independent persisted-state assertions. Evidence is in `modules.log` and the E2E-009 error context under `test-results/modules/`.

## Initial execution attempt

The initial attempt did not provide enough evidence for a production-readiness claim. Frontend unit tests passed, while the Laravel, PostgreSQL and Playwright attempts encountered the execution problems below. See the rerun above for current results.

| Suite | Requested scope | Result | Classification |
| --- | ---: | ---: | --- |
| Laravel `php artisan test --compact` | Complete suite | Progress stream stopped; run ended with a premature PHP process during `WriteValidationStoryTest` after memory exhaustion. No final PHPUnit totals were emitted. | **Blocked** |
| Laravel retry with `memory_limit=512M` | Complete suite | Same run ended with `Allowed memory size of 134217728 bytes exhausted` and `Premature end of PHP process` while running `WriteValidationStoryTest::test_invalid_write_is_rejected_without_partial_business_changes@TEMP-005...`. | **Blocked** |
| PostgreSQL `php vendor/bin/phpunit -c phpunit.postgres.xml` | 662 scheduled tests | 662 scheduled; 0 trustworthy completed total. The run produced many errors and then exhausted the 128 MB PHPUnit process while printing failures. | **Blocked** |
| PostgreSQL focused tenancy reproduction | 3 tests | 0 passed, 3 errors, 0 assertions. Every case failed connecting to `127.0.0.1:55433` with `SQLSTATE[08006] ... Operation not permitted`. | **Blocked** |
| Frontend unit tests | 35 | **35 passed, 0 failed, 0 skipped**. | Passed |
| Python automation tests | Repository automation suite | Blocked before collection: `No module named pytest`. | **Blocked** |
| Playwright `npm run qa` | Original 252 scenarios plus additions | Blocked during isolated fixture setup: `/private/tmp/hrm-playwright-5809197ab3e14926/qa-fixture.json` was missing. No scenarios from this invocation are counted as passed. | **Blocked** |

The previously generated QA inventory reported `PASS 248`, `FLAKY 2`, `FAIL 25`, `BLOCKED 13`, `NOT_IMPLEMENTED 123`, `NEEDS_SPECIFICATION 27`, and `NOT_APPLICABLE 5`, but it was produced by the failed fixture/setup path and mixed prior artifacts. It is retained as diagnostic context only, not as the result of this audit.

## Original defect status at the initial attempt

The register lists all 21 findings as fixed, but this audit does not upgrade any status merely from that label. Eleven have documented browser or PostgreSQL evidence in their reports; ten remain backend-only because the required full browser/concurrency run was blocked.

| IDs | Status at audit start | Audit conclusion |
| --- | --- | --- |
| HRM-001, HRM-002, HRM-003, HRM-004, HRM-010, HRM-011, HRM-012, HRM-013, HRM-019, HRM-020, HRM-021 | Verified within documented scopes | Prior evidence remains valid for those stated scopes, but this audit could not rerun the complete regression suite. No new browser failure was established. |
| HRM-005, HRM-006, HRM-007, HRM-008, HRM-009, HRM-014, HRM-015, HRM-016, HRM-017, HRM-018 | Backend-only verified | **Not fully production-certified.** Browser-level regressions requested by this audit were not executed because Playwright fixture setup was blocked. |

The ten backend-only findings are employment-window salary proration, Emiratisation defaults, overlapping leave requests, sick-pay wage basis, leave organizational scope, duplicate attendance-correction submission, attendance-date validation, document cleanup, unpaid-leave payroll treatment and nonrecurring earning payroll treatment (HRM-005 through HRM-009 and HRM-014 through HRM-018).

## New findings

### HRM-022 — Complete regression environment cannot execute safely (Severity: Blocker)

Reproduction:

1. Run `php artisan test --compact` from `backend/`; the full run terminates after a PHP memory exhaustion/premature-process failure in `WriteValidationStoryTest` and emits no final totals.
2. Run `php vendor/bin/phpunit -c phpunit.postgres.xml`; the 662-test schedule produces connection errors and PHPUnit exhausts memory while printing them.
3. Run `npm run qa` from `qa/`; the guarded runner fails before the suite because its isolated fixture file is missing.

Impact: release verification cannot establish complete Laravel, PostgreSQL concurrency, tenant isolation or 252-scenario browser results. This is a release-process blocker even where application code may be correct.

Affected files/tools: `qa/run.py`, `automation/hrm_automation/tenancy_runtime.py`, `backend/phpunit.postgres.xml`, `backend/tests/Support/PostgresTenancyFixture.php`, PHPUnit runtime configuration and the local PostgreSQL service at `127.0.0.1:55433`.

Recommended fix: make fixture setup fail with a clear, preflight diagnostic; provision the guarded PostgreSQL service before execution; set a supported PHPUnit memory limit/configuration; and run the complete suites in CI with published machine-readable totals. Do not loosen assertions or classify setup failures as passes.

### HRM-023 — QA tests contain machine-specific infrastructure assumptions (Severity: High for portability, Medium for release operations)

Evidence found during read-only inspection:

- PostgreSQL tests hardcode `127.0.0.1:55433`, database user `hrm_qa`, password `hrm_qa_local_only` and `/private/tmp` worker folders, for example `backend/tests/Support/PostgresTenancyFixture.php` and the concurrency feature tests.
- Browser/runtime code hardcodes `/private/tmp`, `localhost`, `127.0.0.1`, fixed ports and session domains in `automation/hrm_automation/tenancy_runtime.py` and `automation/tenancy_front_controller.php`.
- Automation account configuration correctly uses environment-variable names for passwords in `automation/accounts.example.json`, but several unit/feature fixtures intentionally use literal synthetic passwords (for example `backend/tests/Feature/EmployeeSelfServiceTest.php`).

Impact: tests are tied to one macOS/local layout and cannot be reproduced on standard CI/Linux without the same service topology. The hardcoded values are synthetic and guarded by local-test checks, so no production credential exposure was established.

Recommended fix: centralize host, port, database credentials and temporary-root configuration in CI environment variables; validate that the target database is a disposable test database before connecting; use platform-neutral temporary directories; and retain explicit assertions that production hosts cannot be used.

## Employee write-path review

Reviewed API routes, `EmployeeController`, employee Form Requests, `Employee` model events, reporting hierarchy service, service-period/termination/rehire/onboarding controllers, compensation controllers, seeders and raw-query references.

- API create/update writes use `StoreEmployeeRequest`/`UpdateEmployeeRequest`, `CompanyAccess`, manager validation and the versioned `Employee` model save path.
- The `Employee` model event path invokes reporting-hierarchy validation for manager/company changes and advances version through a conditional update.
- `DemoDataSeeder` uses `updateOrCreate` and then directly updates managers in `setManagers()`. The update still goes through the model event path; no raw `DB::table('employees')->update()` bypass was found in the inspected application/seeders code.
- No bulk employee importer, queued employee job or employee-specific raw SQL writer was found under `backend/app/Jobs`, `backend/app/Imports` or the application write paths. This is a source inspection result, not a concurrency proof.
- Optimistic locking is enforced in `UpdateEmployeeRequest` and the model save/delete paths. Related government profile and service-period writes are separate records and should remain covered by their own authorization/transaction tests.

No new bypass was reproducibly demonstrated during this audit. The requested browser regression for stale employee edits could not be rerun because Playwright fixture setup was blocked.

## Tenant isolation and migration review

`TenantDatabaseManager::run()` switches the default connection, clears the schema resolver and restores both connection and current-client state in `finally`. HTTP middleware and scheduled WPS/client commands use the manager. Document endpoints use the disk/path recorded on the tenant document, but the complete cross-tenant HTTP/storage suite was blocked.

The employee-version migration `backend/database/migrations/client/2026_12_13_000001_add_employee_version.php` adds a non-null default `version` column and is applied through `ProvisionClient::migrate()` using the client connection. Existing rows receive version 1. The migration is not guarded with `Schema::hasColumn`; a partially migrated tenant or a manually re-run migration can fail with “column already exists.” Production rollout must confirm each existing tenant’s migration ledger and schema before enabling version-required updates.

Cache locks use shared cache keys in provisioning/support flows; the audit could not certify cache/session/file isolation end to end because PostgreSQL and Playwright setup were blocked. This remains a manual deployment verification requirement.

## Initial production blockers and follow-up checks

1. Restore/provision the isolated PostgreSQL service at the configured endpoint and rerun the full 662-test PostgreSQL suite, including concurrency tests, with final machine-readable totals.
2. Fix the QA fixture bootstrap so `qa-fixture.json` is always generated before Playwright starts; rerun all 252 original scenarios and all added scenarios on the production-equivalent runtime.
3. Resolve the full Laravel suite’s PHP memory/premature-process failure and publish final pass/fail/skip totals.
4. Decide whether the ten backend-only defects remain acceptable without browser evidence; this audit does not certify them.
5. Verify all existing tenant databases against the employee-version migration before deployment.
6. Run a manual tenant-isolation check across HTTP requests, scheduled commands, queue configuration, cache, sessions and private document storage.

No application or test source was changed during the initial audit or its first rerun. HRM-022 and HRM-023 document the initial environment and portability issues. HRM-024 and HRM-025 document the failures from the first complete browser run.

## Release follow-up for HRM-024 and HRM-025

- `qa/tests/employee-compensation.spec.ts` now deletes both successful employee fixtures in `finally` blocks and checks that each record returns HTTP 404 afterward. The HR form case uses a separate company-admin session for cleanup, while the form and its original permission assertions still run as the HR manager.
- `qa/tests/security.spec.ts` now uses each tenant’s current version from its own barrier GET, waits for both accounts’ request budgets before starting either concurrent request, and checks that both versions advance. The independent PDO and worker assertions are retained.
- `backend/tests/Feature/PostgresClientTenancyTest.php` now rehearses `clients:upgrade` with one pre-version PostgreSQL tenant and one already migrated, paused tenant. It checks that employee data survives, the version migration is recorded once, versioned writes work after upgrading, and the previously paused tenant remains paused. The application maintenance flag is simulated inside the test. The database operations and command execution are real.

The focused PostgreSQL regression run passed 52 of 54 cases with 1,010 assertions. The same two personal-access-token cases were skipped. Coverage included migration compatibility, tenant connection restoration, session isolation and revocation, and document authorization and storage errors. The new two-tenant upgrade rehearsal passed separately with 32 assertions. JUnit evidence: `/private/tmp/hrm-release-pg.pgQ19Zuu/junit.xml` and `/private/tmp/hrm-upgrade-pg.3r1n55kv/junit.xml`.

The first follow-up Playwright run passed 353 of 357 instances, including all three rounds of E2E-009. The other four failures came from the same leftover HR form draft. The isolated nginx log showed that the admin fixture deletion returned 200 (ID 171) and the HR manager's cleanup request returned 403 (ID 172). The HR form test had ignored that response, and its UI-created row was outside the API helper’s automatic cleanup. The final rerun starts with fresh databases. First follow-up evidence: `/private/tmp/hrm-release-browser.1OxxsQwc/modules.json`.

The full run with both cleanup paths corrected passed 355 of 357 instances with no skips or retries. Both HRM-024 and HRM-025 regressions passed, including the four previously failing exact employee-list comparisons, salary visibility assertions, and all three E2E-009 concurrency rounds. The two remaining failures are recorded below. Fresh stage evidence: `/private/tmp/hrm-release-final.YLPiziwF/smoke.json` and `modules.json`.

### HRM-026 — Intermittent browser navigation timeouts (QA release gate)

- `qa/tests/security.spec.ts:17` (TEN-003, tenant A) received the required 404 for the foreign employee. Tenant B's subsequent login returned 200, but navigation stalled while loading `/api/organization-scope`. The second tenant's verification did not complete in that run.
- `qa/tests/workflows.spec.ts:6` (E2E-001) timed out loading `/platform/companies` before the workflow reached payroll.

Both cases passed in the preceding full run. The latest isolated nginx log recorded client disconnects (499) on the stalled scope and page requests. That establishes where the browser stopped waiting. The underlying cause remains unconfirmed. Preserve both full-run failures and rerun against fresh fixtures. If the timeouts recur, compare Nuxt, PHP-FPM and PostgreSQL request timings around those endpoints before adjusting a timeout or changing application behavior.

The focused rerun on fresh fixtures passed all three instances with no skips, covering TEN-003 in both tenant directions and E2E-001 through first payroll. Evidence: `/private/tmp/hrm-release-recheck.keuDMAVs/focused.json`. The full-run result remains 355 passed and 2 failed. Local evidence supports closing HRM-024 and HRM-025. HRM-026 remains an intermittent failure to investigate before production sign-off. These follow-up checks ran against `b371128d2efab7008fe35727c0ba6cdce09527f9` plus the local test changes above.

### Staging rehearsal still required

There is no staging environment available for this follow-up. Use synthetic accounts and sanitized tenant snapshots in a separate environment configured with the production deployment's PHP, PostgreSQL, session, cache and private storage settings.

1. Snapshot the staging platform database, both tenant databases and the staging document store. Confirm that restoration works and record the pre-upgrade migration ledgers and sample employee, payroll and document records.
2. Run the documented deployment sequence against staging. Put the application in maintenance and drain requests and jobs before running `clients:upgrade`. Confirm that both tenant databases record the expected migrations, existing data survives, a pre-paused client stays paused, and old sessions are revoked. Verify that an employee edit with its current version succeeds and a stale version receives HTTP 409. See `docs/deployment-digitalocean.md` and `scripts/deploy-production.sh` for the deployment sequence.
3. Use separate browser sessions for two tenants with overlapping employee IDs. Check sign-in, tenant selection, logout and revoked sessions over HTTPS. Confirm that the configured session and cache stores keep authenticated responses separate for identical URLs.
4. Upload and download a synthetic document using the configured private storage provider and compare the downloaded bytes. Verify that the other tenant and an anonymous session cannot retrieve it, that the object has no public access, and that any signed links expire as configured.
5. Record staging results and any blockers before making a production deployment decision.
