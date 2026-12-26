# Current defect status

Updated: 2026-12-25. Phase 2 starts from `12d87f73d44c9a5f5ff869cd94eff4957b2e6edc`. See the [release certification](../../reports/qa/release-certification.md) for the candidate and release decision.

This is the maintained status tracker. `HRM-NNN` corresponds to `QA-DEF-NNN` in the [original QA evidence](../../reports/qa/defects.md). Historical failure reports are evidence from their original run, not the current open-defect list. Planned candidates must be reproduced on the current checkout before edits.

The 21 original findings have passing regression checks within their documented scopes. The HRM-029 fix passed its focused Chromium run on `f4840cd`. Production certification remains **NO-GO** pending three clean full Playwright runs on the latest candidate, independent Linux and GitHub Actions verification for HRM-023, and the staging rehearsal. The historical trigger for HRM-026 remains unconfirmed.

## Status rules

- **Verified fix**: linked regression checks passed for the stated scope; not a certification of every browser, engine or deployment.
- **Backend verified**: the historical backend failure now has passing regression coverage; remaining browser coverage is not implied.
- **In progress**: reproduced; implementation/verification is underway. Never count it as fixed yet.
- **Partial**: one part is fixed; the remaining behavior stays open.
- **Planned**: historical finding/current-code candidate awaiting fresh automated reproduction.

## Register

| ID | Defect | Current status | Evidence / next step |
| --- | --- | --- | --- |
| HRM-001 | Referenced branch deletion; related department/job-title references | **Verified fix** | `6602c78`; [report](hrm-001.md). Full Laravel: 612 passed/27 gated skips; PostgreSQL assignment/deletion races and 2 Chromium regressions passed. Deployment verification pending. |
| HRM-002 | Circular reporting hierarchy | **Verified fix** | `bf3fa5b`; [report](hrm-002.md), PostgreSQL hierarchy race and Chromium passed. |
| HRM-003 | Unauthorized compensation during employee creation | **Verified fix** | `be47fb3`; [report](hrm-003.md). |
| HRM-004 | Attendance defaults to UTC date instead of business date | **Verified fix** | `6602c78`; [report](hrm-004.md). Original browser failure reproduced, then 4 Chromium cases, 29 frontend checks, 30 affected Laravel tests and 5 PostgreSQL checks passed. Deployment verification pending. |
| HRM-005 | Employment-window salary proration | **Verified fix** | `b0efe8a`; `QaIndependentCalculationTest`, `QaCompletionTest`, `DeploymentRegressionTest`. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-006 | Emiratisation default cumulative target/contribution fixtures | **Verified fix** | `b0efe8a`; `QaIndependentCalculationTest`, `EmiratisationComplianceTest`, client-upgrade regression. Legal applicability remains separately reviewable. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-007 | Duplicate/overlapping pending leave requests | **Verified fix** | `b0efe8a`; `QaIndependentCalculationTest`, rejected-request resubmission regression. This does not certify concurrent submissions. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-008 | Sick-pay guaranteed wage basis | **Verified fix** | `b0efe8a`; `QaIndependentCalculationTest`, `SickLeavePayCalculationTest`. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-009 | Leave organizational-scope bypass | **Verified fix** | `b0efe8a`; `QaAuthorizationWorkflowTest`, `DeploymentRegressionTest`; transition scope also covered by HRM-010. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-010 | Concurrent leave decisions double-modify balances | **Verified fix** | `3e69de4`; [report](hrm-010.md). |
| HRM-011 | Platform plan audit persistence and history visibility | **Verified fix** | Persistence: `b0efe8a`; visibility: `6602c78`, [report](hrm-011.md). 40 affected Laravel tests, 18 PostgreSQL checks and 3 Chromium cases passed. Deployment verification pending. |
| HRM-012 | Mobile payroll document overflow | **Verified fix** | `adad98a`; [report](hrm-012.md). Reproduced before edits; all 9 Chromium cases, 29 frontend checks and 13 affected Laravel tests passed. Document fits loading/loaded widths from 320px through desktop; local table scrolling and form access verified. |
| HRM-013 | Employee server errors lack field accessibility links | **Verified fix** | Included in this change set; [report](hrm-013.md). Original duplicate-code regression failed before edits. Final run: 12 Chromium cases, 35 frontend checks, 44 affected Laravel tests passed; lint/build passed. Create/edit messages, focus, hint/draft preservation and version conflicts verified. |
| HRM-014 | Duplicate pending attendance correction submission | **Verified fix** | `b0efe8a`; `QaCompletionTest`; preserved by HRM-019. Concurrent approvals are a separate defect. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-015 | Correction linked to attendance on a different date | **Verified fix** | `b0efe8a`; `QaCompletionTest`; preserved by HRM-019. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-016 | Orphaned document bytes after metadata failure | **Verified fix** | `b0efe8a`; `QaCompletionTest` controlled persistence failure. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-017 | Approved unpaid leave missing from payroll | **Verified fix** | `b0efe8a`; `QaCompletionTest`, cross-period `DeploymentRegressionTest`. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-018 | Nonrecurring earning missing from payroll | **Verified fix** | `b0efe8a`; `QaCompletionTest`, one-off period regression. Focused Playwright browser HTTP regression passed in Phase 2. |
| HRM-019 | Concurrent attendance correction decisions | **Verified fix** | `bfbe605`; [report](hrm-019.md). |
| HRM-020 | Concurrent payroll generation | **Verified fix** | `6a14fb9`; [report](hrm-020.md). |
| HRM-021 | Employee lost updates | **Verified fix** | `c48f620`; [report](hrm-021.md); original PostgreSQL employee-edit race also passed during HRM-002 verification. |
| HRM-022 | Regression environment startup blockers | **Verified fix** | Dedicated QA PostgreSQL and direct PHPUnit runs completed in the [final audit](../../reports/qa/final-regression-audit.md). |
| HRM-023 | Machine-specific QA infrastructure | **In progress** | Shared QA profile, portable temporary roots and non-deploying CI workflow implemented. macOS runs and independent Linux/GitHub Actions verification tracked separately. |
| HRM-024 | Test-created draft altered later exact employee lists | **Verified fix** | `12d87f7`; admin cleanup and exact seed-based lists passed. |
| HRM-025 | Race scenario dropped employee version | **Verified fix** | `12d87f7`; per-tenant versioned writes passed three barrier rounds. |
| HRM-026 | Intermittent browser navigation timeouts | **Partial** | Two instrumented failures on Docker Desktop stopped during the upstream connection. With native loopback Nginx, both directions of TEN-003 and E2E-001 passed in all three Phase 2 runs and again on `f4840cd`. The precise cause of the historical waits remains unconfirmed. [Timing evidence](../../reports/qa/performance-baseline.md). |
| HRM-027 | TEN-007 fixture reuses a payroll period ID in both tenants | **Verified fix** | A company A payroll test created period 8 before the company B isolation fixture obtained the same ID. The new reserved B-only record preserved both A denials and B ownership in all three full attempts. |
| HRM-028 | Playwright errors leak disposable session headers into QA evidence | **Verified fix** | The redaction regression passed for formatted headers in text and nested JSON. A scan of the exploratory run's sanitized text found no unredacted formatted auth headers. |
| HRM-029 | Rate-limited Playwright teardown leaves an extra employee | **Verified fix** | `f4840cd` tracks UI-created drafts and removes them through guarded tenant fixture cleanup. UI-010, TEN-002 and the affected QA-RBAC checks passed on fresh isolated PostgreSQL tenants. Nginx recorded zero employee API DELETE requests in the focused run. [Cleanup test](../../qa/tests/completion-ui.spec.ts#L65) and [original reproduction](../../reports/qa/release-certification.md#hrm-029-rate-limited-fixture-cleanup). |
| HRM-030 | Payroll counts basic salary twice when a legacy `BASIC` earning mirrors the employee profile | **Verified fix** | The payroll run API reproduced AED 28,350 gross on an AED 16,350 payslip fixture. Generation now uses a recorded profile basic salary once, includes eligible allowances, and retains the legacy earning when the profile amount is absent. Both seeders stopped assigning the duplicate. Existing draft payslips require regeneration. [Payroll regression](../../backend/tests/Feature/PayrollBoundaryStoryTest.php#L38) and [API behavior](../api-contracts.md#payroll-foundation). |

Phase 2 full runs on `73c0ac5` recorded 633 SQLite passes and 30 skips, and 661 PostgreSQL passes and two skips. The three Playwright attempts recorded 367, 363 and 367 passes, with four failures in the second attempt. See the [release certification](../../reports/qa/release-certification.md) for the release decision.

Focused follow-up on `f4840cd` passed 15 Chromium cases, 80 targeted Laravel tests with 409 assertions, and 35 frontend unit tests. All three runs reported zero failures or skips.

The [remediation tracker](../remediation/master-remediation-tracker.md) records HRM-031 through HRM-056.

## Change log

- 2026-12-24: Reconciled all 21 historical findings with fix commits and regression evidence. Started HRM-001; remaining queue: HRM-004, HRM-011 visibility, HRM-012, HRM-013.
- 2026-12-24: Verified HRM-001 locally after reproducing 7 failures; protected referenced structures and assignment races, made audit atomic and showed UI conflicts. Next: HRM-004. HRM-011 remains partial; HRM-012/013 remain planned.
- 2026-12-24: Verified HRM-004 locally after reproducing the original UAE year-end browser failure and backend metadata/validation failures. HR/self-service defaults now use company timezones; stored/edit/draft dates are preserved. Next: HRM-011 platform audit visibility, then HRM-012/013.
- 2026-12-24: Verified HRM-011 locally: central platform history/list/detail now show existing global events without HR company selection; tenant history, permissions and snapshot redaction retained. PostgreSQL colliding-ID isolation, original metadata browser regression and new platform/client UI cases passed. Next: HRM-012, then HRM-013.

- 2026-12-24: Packaged HRM-001, HRM-004 and HRM-011 with tests, reports and this tracker in the commit titled `Fix HRM-001, HRM-004 and HRM-011 regressions`. Production deployment remains unverified.
- 2026-12-24: Verified HRM-012 locally against `6602c78`: original mobile navigation and deterministic loading/loaded tests failed before edits, then all 9 Chromium checks passed after scoped payroll grid/table containment. Frontend checks, lint/build and affected payroll tests also passed. Changes remain uncommitted. Next: HRM-013.
- 2026-12-24: Packaged HRM-012 with its regression tests and report in the commit titled `Fix HRM-012 mobile payroll overflow`. Next: HRM-013.
- 2026-12-24: Pushed HRM-012 as `adad98a`. Reproduced HRM-013 with the unchanged original `UI-009` case before editing application code; implementing create/edit field-level error associations and focus. One finding remains in progress.
- 2026-12-24: Verified HRM-013 locally: final 12-case Chromium run passed with no retries/skips after correcting readiness in two new tests; 35 frontend checks, 44 affected Laravel tests, lint and build also passed. All 21 tracked findings now have fix evidence within their recorded scope. HRM-013 remains uncommitted; deployment and broader coverage remain separate checks.
- 2026-12-24: Packaged HRM-013 with its regression tests and report in the commit titled `Fix HRM-013 employee validation accessibility`. No open findings remain in this register under its documented verification scopes; production deployment remains unverified.
- 2026-12-25: Verified HRM-029 in a focused Chromium run on `f4840cd`. Exact employee lists passed after UI-010. Both directions of TEN-003 and E2E-001 also passed.
- 2026-12-25: Verified HRM-030 locally. The regression covers original generation, regeneration, an explicit zero profile salary, and the fallback for a missing profile salary.
- 2026-12-25: Tracked recurring component proration as HRM-050, previously paid final settlements as HRM-051, and atomic manual billing as HRM-052. See the [master remediation tracker](../remediation/master-remediation-tracker.md) for the local verification scope and remaining release gates.
