# HRM Playwright QA

Read `CODEX-QA-PROMPT.md` and the untouched 352-row `scenarios.json` baseline. `scenarios.expanded.json` adds source-linked screen, API, boundary and security cases. Baseline IDs differ from the older automation catalogue: `backend-map.json` is an explicit semantic mapping; no legacy ID is automatically treated as acceptance of a new baseline scenario.

## Install and run

Requires installed backend/frontend dependencies, Node 22.12+, Python 3.9+, PHP 8.5 with PDO PostgreSQL, native PHP-FPM and native Nginx, and Docker for the dedicated PostgreSQL service. Install Nginx using `brew install nginx` on macOS or `sudo apt-get install nginx` on Debian/Ubuntu. There is no need to start the packaged Nginx service. The disposable profile in `qa/runtime.json` defaults to loopback PostgreSQL port 55433 and browser port 18185. Existing application services and `.env` files are not used or reset. Run `bash scripts/check-project.sh --postgres` from the repository root to check PHP, Node, Composer, configuration conventions and the QA database owner before starting a suite.

From repository root:

```sh
docker compose -f docker-compose.testing.yml -p hrm-qa up -d --wait postgres
cd qa
npm ci
npx playwright install chromium firefox webkit
python3 verify-oracles.py
npm run qa
```

For release runs, use fresh evidence directories to keep each run separate from historical reports:

```sh
cd qa
qa_evidence=$(mktemp -d)
for attempt in 1 2 3; do
  npm run qa -- --evidence-dir "$qa_evidence/browser-$attempt"
done
python3 timing-summary.py "$qa_evidence/browser-1"
```

Each invocation provisions its own tenants and records its exit status and source digests in `environment.json`. Keep all three results, including failures, and use the per-stage JSON and JUnit rather than the aggregate dashboard. The `Isolated release QA` workflow can run on GitHub Actions without deploying the candidate.

Set `HRM_QA_PG_PORT` and `HRM_QA_PG_PASSWORD` consistently for the Compose service, browser runner and PHPUnit when overriding the dedicated profile. The host, database names and QA role stay guarded. To change the disposable PostgreSQL password on an existing volume, use a freshly provisioned QA volume or update the QA role on that service. `HRM_QA_HTTP_PORT`, `HRM_QA_NUXT_PORT`, `HRM_QA_FPM_PORT`, `HRM_QA_PHP_FPM`, `HRM_QA_NGINX` and `HRM_QA_TMPDIR` allow separate runtime ports, executables and paths. On both platforms Nginx, Nuxt and PHP-FPM use direct loopback connections. The legacy Selenium runner accepts separate QA ports and a fresh database name matching `hrm_browser_test_<16 hex characters>` through `HRM_QA_SELENIUM_*` variables.

The runner allocates a unique central PostgreSQL database and two independent tenant databases on the separate QA service. It uses real provisioning, reused demo/dashboard fixtures, distinct company markers, overlapping ID 7001, exclusive foreign IDs, Arabic names, private synthetic document bytes, wage/leave histories, active/trial subscriptions, and platform/admin/HR/payroll/department/branch/custom/employee users. Random per-run passwords, app key, storage and session states live in a private temporary directory. The browser instance uses Nginx → native PHP-FPM and an isolated Nuxt production build, with unchanged routes, authorization, CSRF and rate limits. No live billing/email/cloud API is called. Storage is private local disk and mail an array sink: this is not S3/email/payment integration certification.

Smoke runs first on Chromium, Firefox, WebKit and mobile Chromium. Remaining module and cross-module cases run in Chromium. Workers=1 and a shared, condition-based request budget respect the existing API throttle. Retries=0; a failure is retained. Independent tests continue after failures. Every title includes a scenario ID. Browser contexts isolate sessions; role storageState is private and is never committed.

One ID or module (each command provisions fresh fixtures and cleans them afterward):

```sh
npm run qa -- --grep TEN-004
npm run qa -- --grep 'ORG-|EMP-'
npm run qa -- --grep 'PAY-|E2E-'
npm run qa -- --smoke-only
npm run qa -- --project chromium
# Remaining-scenario follow-up (including the four browser-engine variants):
npm run qa -- --grep @completion --stage completion
```

Use `--keep-fixtures` for manual review. The runner prints no credentials. Direct `npm test` requires the guarded `QA_STATE`/`QA_BASE_URL` environment established by the runtime; the suite refuses arbitrary URLs. Fixture cleanup refuses non-QA databases, databases outside the expected role ownership, and seed IDs. Per-test-created employee records are soft-deleted after assertions. The runner tears down its processes and owned databases after normal exit or an interrupt. If a hard process kill interrupts the host, use the private state and guarded cleanup command for that run ID. Source files and production data are never reset. Stop only the test database when finished:

```sh
docker compose -f ../docker-compose.testing.yml -p hrm-qa stop postgres
```

## Backend and calculation evidence

From repository root:

```sh
cd backend
php vendor/bin/phpunit -c phpunit.postgres.xml \
  --log-junit ../reports/qa/raw/backend-rerun.xml --colors=never
# One exact calculation case (expected failures remain failures):
php vendor/bin/phpunit -c phpunit.postgres.xml \
  --filter 'QaIndependentCalculationTest.*PAY-003' --colors=never
# Same-process PostgreSQL tenant cleanup:
php vendor/bin/phpunit -c phpunit.postgres.xml --filter PostgresClientTenancyTest
# Department scope and audit workflows:
php vendor/bin/phpunit -c phpunit.postgres.xml --filter QaAuthorizationWorkflowTest
# Remaining baseline backend checks (expected application failures are retained):
php vendor/bin/phpunit -c phpunit.postgres.xml --filter 'QaCompletionTest|QaCompletionSecurityTest'
# Synchronized correction/payroll/employee conflicts:
php vendor/bin/phpunit -c phpunit.postgres.xml --filter PostgresWorkflowConcurrencyTest
# Synchronized double-approval race (expected application failure):
php vendor/bin/phpunit -c phpunit.postgres.xml --filter PostgresLeaveConcurrencyTest
cd ../qa
npm run report
```

The PostgreSQL process tests create their concurrency evidence directory on demand. Set `HRM_QA_EVIDENCE_DIR` to store the synthetic evidence in a per-run directory. The release workflow places it in the same artifact as the JUnit files. Without an override, the tests write to `reports/qa/raw`.

The backend JUnit is generated independently; browser setup never resets that database. All tests use disposable PostgreSQL central data. Existing legacy feature tests use a combined schema and some tenancy regressions use SQLite tenant fixtures; only the dedicated PostgreSQL tenant classes and real browser fixtures establish actual PostgreSQL tenant evidence. See the previous focused TEN-001 runbook for same-process cleanup scope. The new leave-approval race uses two independent PHP CLI Laravel processes and real PostgreSQL tenants, not FPM or queue workers. No queue-worker coverage is claimed because tenant-aware jobs are absent.

`merge-backend.py` documents the exact original/recheck files used for this report and retains the latest result by exact class/test name. A fresh run should use its own report directory or deliberately update that input list; running `report.py` alone consumes the existing merged `backend-junit.xml` and does not execute PHPUnit. Preserve raw failures when rechecking fixtures. The primary full browser manifest is under `reports/qa/runs/primary/`; root `environment.json` describes the later focused workflow rerun. `concurrency-evidence.json` records the separate FPM and CLI barriers and persisted results.

Review `legal-review.md` and `fixtures/calculations.json` for official sources, jurisdiction, wage basis, effective rules, arithmetic and unresolved specifications. No UAE rule is asserted universally across mainland, DIFC, ADGM, pension/savings or other categories. New calculation assertions deliberately retain discovered defects.

## Reports

`reports/qa/` contains:

- `summary.md`, `coverage.json`, `scenario-results.csv` and JSON: exactly one conservative aggregate status per baseline/discovered scenario, with counts and denominators.
- `defects.md` / JSON: severity, scenario IDs, prerequisites, expected/actual, reproduction steps, evidence and root-cause hypotheses. Missing features/specifications remain visible separately in scenario results.
- `implementation-inventory.json`: source hashes, screens, actual routes, permissions, tables/fields and state-rule references. Source indexing is not semantic proof.
- `backend-junit.xml`, per-stage Playwright JSON/JUnit, list logs and HTML under `playwright-html/`.
- Screenshots, traces, videos and reproduction attachments under `test-results/` for failures. Pure backend failures have JUnit assertion evidence and an exact rerun command, not fabricated browser screenshots.

Open `npm run show-report -- ../reports/qa/playwright-html/modules`, or use `npx playwright show-trace PATH/trace.zip`. `sanitize.py` removes fixture passwords and auth headers/cookies from text and trace entries after execution. Raw evidence and storageState are gitignored; retain private logs with access controls. Reports concern synthetic data only. The runner does not alter app code to make failures pass.

Git includes the QA framework and sanitized summary/coverage/defect reports. Generated Playwright HTML, JUnit, screenshots, traces, videos, logs and report ZIP archives remain local and gitignored; retain them as separate downloadable artifacts. Links to that raw evidence in the results index require the local artifact folders or a restored artifact bundle.

The delivered catalogue contains 443 scenarios (352 baseline + 91 discovered). The follow-up addresses all 62 previously NOT_RUN scenarios: runnable cases have new execution evidence; absent notice/encashment/reminder/classification/token functionality is explicitly classified from source and prerequisite probes. The latest counts are in `summary.md`, with an ID-by-ID before/after reconciliation in `completion-closure.json`. This does not mean every requested feature exists or that blocked integrations passed.

Open `reports/qa/index.html` from the repository root for links to the summary, defect register, CSV/JSON, JUnit and each Playwright HTML phase. Phase metadata under `reports/qa/runs/` separates the primary run, focused workflow, completion run and targeted rechecks. Raw native failures are retained. After sanitization, `python3 audit-results.py` verifies catalogue accounting, evidence paths, current source hashes and credential redaction. Reviewed selector, fault-interception and request-budget errors are excluded from acceptance only by exact raw-report digest, scenario/project and error; future raw reports cannot inherit an exclusion accidentally. Genuine earlier AUTH-007/AUTH-013 navigation instability remains FLAKY. Defect IDs are preserved in `defect-ids.json`; findings and proposed fixes remain separate from application changes.

`coverage-policy.json` records reviewed absent features, missing specifications, optional N/A items and unavailable integration prerequisites. Passing a nearby API smoke or unrelated old regression never upgrades them to PASS. Required browser variants aggregate conservatively. A release recommendation requires clean critical tests and no S1/S2 defects, critical unknowns or flaky critical cases; otherwise the report says NO-GO or INCONCLUSIVE.

## HRM-003 compensation regression

`npm run qa -- --grep HRM-003 --project chromium` runs the employee compensation UI/API regressions with independent PostgreSQL client databases. `backend/tests/Feature/EmployeeCompensationAuthorizationTest.php` covers null/zero/nested payload denials, authorized writes, branch/department restrictions, rehire, component assignment and response redaction. See `docs/defects/hrm-003.md` for root causes, commands, results and deployment considerations. No locking behavior is changed by this authorization fix.

## HRM-020 payroll contention

Run `php vendor/bin/phpunit -c phpunit.postgres.xml --filter='PayrollRunConcurrencyTest|PayrollRunSafetyTest|PostgresWorkflowConcurrencyTest.*PAY-026'` from `backend/`. The guarded PostgreSQL test launches two and five independent HTTP-kernel processes, holds the winner while contenders finish, and checks 200/409 responses, slip/item/audit counts, independent tenant databases and different periods. `PayrollRunSafetyTest` covers rollback, retry and stale-state validation. Rerun the related browser workflow with `npm run qa -- --grep E2E-001 --project chromium` from `qa/`. See `docs/defects/hrm-020.md`.

## HRM-010 leave decision races

From `backend/`, run `php vendor/bin/phpunit -c phpunit.postgres.xml --filter='LeaveTransitionConcurrencyTest|LeaveTransitionRollbackTest|PostgresLeaveConcurrencyTest'`. Independent PostgreSQL HTTP-kernel processes cover double approval, approval/rejection, shared entitlement and single sick-pay persistence. The rollback test fails the final audit and then retries. From `qa/`, run `npm run qa -- --grep HRM-010 --project chromium` for the supplemental PHP-FPM browser scenario. See `docs/defects/hrm-010.md` for lock order, unchanged entitlement semantics and unsupported cancellation.

## HRM-019 attendance correction races

From `backend/`, run `php vendor/bin/phpunit -c phpunit.postgres.xml --filter='CorrectionTransitionConcurrencyTest|CorrectionTransitionRollbackTest|AttendanceCorrectionWorkflowTest|PostgresWorkflowConcurrencyTest.*COR-008'`. Independent PostgreSQL workers cover approve/approve, approve/reject, legacy shared attendance records and missing-record creation. Rollback tests fail after attendance save and after decision update. From `qa/`, run `npm run qa -- --grep HRM-019 --project chromium` for the supplemental PHP-FPM browser test. See `docs/defects/hrm-019.md` for existing unique-index, deleted-entry, scope and deployment behavior.

## HRM-021 employee lost updates

Run `php vendor/bin/phpunit -c phpunit.postgres.xml --filter='EmployeeVersionTest|PostgresWorkflowConcurrencyTest.*INT-006'` from `backend/`. Two independent PostgreSQL HTTP-kernel workers submit the same captured version. All employee update clients must supply `version`; there is no omitted-token fallback. From `qa/`, run `npm run qa -- --grep HRM-021 --project chromium` for stale-form preservation/reload verification. Apply the tenant version migration before using the new backend. See `docs/defects/hrm-021.md`.

## HRM-002 reporting hierarchy cycles

From `backend/`, run `php vendor/bin/phpunit -c phpunit.postgres.xml --filter='ReportingHierarchyTest|ReportingHierarchyConcurrencyTest'`. Independent HTTP-kernel workers assign A→B and B→A with different employee versions, proving the company graph lock rather than same-row optimistic locking. Tests also cover a 71-node valid chain, corrupted ancestry, foreign tenant IDs, organizational scope and the read-only diagnostic. From `qa/`, run `npm run qa -- --grep HRM-002 --project chromium` to verify dropdown filtering and direct API denial. See `docs/defects/hrm-002.md`.

## HRM-001 referenced organization deletion

Use [the current defect tracker](../docs/defects/README.md) for fixed/partial/open statuses; `reports/qa/defects.md` preserves historical failures. From `backend/`, run `php vendor/bin/phpunit -c phpunit.postgres.xml --filter='OrganizationDeletionTest|OrganizationDeletionConcurrencyTest|ReportingHierarchyConcurrencyTest'`. The six organization race variants use independent application processes/connections, synchronize before mutations, and verify one valid outcome, preserved dependencies, deletion audit counts and foreign-tenant isolation. From `qa/`, run `npm run qa -- --grep 'HRM-001|ORG-008' --project chromium` to check the original failure plus visible UI conflict/reassignment. See `docs/defects/hrm-001.md` for historical-reference policy, lock order and deployment limits.

## HRM-004 attendance timezone defaults

From `frontend/`, run `node --experimental-strip-types --test tests/business-date.test.mjs tests/organization-scope.test.mjs tests/audit-explanation.test.mjs tests/leave-calendar.test.ts`, plus lint/build. From `backend/`, run `php vendor/bin/phpunit -c phpunit.postgres.xml --filter='CompanyTimezoneTest|CompanyTimezoneTenancyTest'`. From `qa/`, run `npm run qa -- --grep 'HRM-004|ATT-013' --project chromium`. The browser scenarios cover the original UAE year-end failure, New York browser/Dubai company, reset after midnight, exact saved dates, edit/draft preservation, self-service correction and an in-session company-timezone change. See `docs/defects/hrm-004.md`; no migration is required.

## HRM-011 platform audit visibility

From `backend/`, run `php artisan test --filter='PlatformAuditLogTest|AuditLogManagementTest|PlatformBillingTest|OrganizationScopeTest' --compact` and `php vendor/bin/phpunit -c phpunit.postgres.xml --filter='PlatformAuditLogTest|PlatformAuditTenancyTest'`. The PostgreSQL check deliberately collides event IDs in central storage and two clients, denies client/local-super-admin access and checks central audit query connections. From `frontend/`, run `node --experimental-strip-types --test tests/organization-scope.test.mjs tests/audit-explanation.test.mjs`, lint and build. From `qa/`, run `npm run qa -- --grep 'ADM-011|HRM-011' --project chromium`. The original actor/target/action/timestamp regression now uses `/platform/audit-logs`; new UI cases verify platform filters/detail and preserved client audit behavior. See `docs/defects/hrm-011.md`; plan audit persistence already existed and is regression-tested rather than implemented again.

## HRM-012 mobile payroll layout

From `qa/`, run `npm run qa -- --grep 'UI-00[123] @completion|HRM-012' --project chromium`. `payroll-layout.spec.ts` gates a real payroll-period response to measure loading and loaded document widths at 320, 390, 768, 981 and 1440 pixels. It also checks a real long-name employee/payslip, empty filters, locally scrollable keyboard-focusable tables and open/cancelled forms without financial writes. Original authenticated mobile/tablet/desktop navigation cases are retained. From `frontend/`, run existing Node tests, lint and build; from `backend/`, run `php artisan test --filter='PayrollFoundationTest|PayrollRunSafetyTest|PayrollBoundaryStoryTest|WpsPayrollComplianceTest' --compact`. See `docs/defects/hrm-012.md`. This UI-only fix has no migration or payroll/API changes.

## HRM-013 employee validation accessibility

From `qa/`, run `npm run qa -- --grep 'UI-00[5679] @completion|UI-01[0123] @completion|HRM-013|HRM-021' --project chromium`. The original `UI-009` duplicate-code test remains unchanged. `employee-validation.spec.ts` exercises real server validation for duplicate codes, length/date/IBAN boundaries, multiple field messages, retained hints/draft data, focus and correction/resubmission on create and edit. Existing keyboard, network retry and employee-version conflict checks also run. From `frontend/`, run `node --experimental-strip-types --test tests/form-errors.test.mjs tests/business-date.test.mjs tests/organization-scope.test.mjs tests/audit-explanation.test.mjs tests/leave-calendar.test.ts`, lint and build. From `backend/`, run `php artisan test --filter='EmployeeManagementTest|EmployeeVersionTest|EmployeeCompensationAuthorizationTest|ReportingHierarchyTest' --compact`. See `docs/defects/hrm-013.md`; this rendering/focus fix changes no API, permission, tenant connection or database schema.
