# Current defect status

Updated: 2026-12-24. Review baseline: `bf3fa5b`. HRM-001/004/011 are included in this fix change set.

This is the maintained status tracker. `HRM-NNN` corresponds to `QA-DEF-NNN` in the [original QA evidence](../../reports/qa/defects.md). Historical failure reports are evidence from their original run, not the current open-defect list. Planned candidates must be reproduced on the current checkout before edits.

Current totals: **19 fixed findings** (9 verified fixes, 10 backend-verified fixes), **0 partial**, **2 planned**. HRM-001, HRM-004 and HRM-011 are verified and included in this change set; production deployment verification remains pending.

## Status rules

- **Verified fix**: linked regression checks passed for the stated scope; not a certification of every browser, engine or deployment.
- **Backend verified**: the historical backend failure now has passing regression coverage; remaining browser coverage is not implied.
- **In progress**: reproduced; implementation/verification is underway. Never count it as fixed yet.
- **Partial**: one part is fixed; the remaining behavior stays open.
- **Planned**: historical finding/current-code candidate awaiting fresh automated reproduction.

## Register

| ID | Defect | Current status | Evidence / next step |
| --- | --- | --- | --- |
| HRM-001 | Referenced branch deletion; related department/job-title references | **Verified fix** | [Report](hrm-001.md). Full Laravel: 612 passed/27 gated skips; PostgreSQL assignment/deletion races and 2 Chromium regressions passed. Included in this change set; deployment verification pending. |
| HRM-002 | Circular reporting hierarchy | **Verified fix** | `bf3fa5b`; [report](hrm-002.md), PostgreSQL hierarchy race and Chromium passed. |
| HRM-003 | Unauthorized compensation during employee creation | **Verified fix** | `be47fb3`; [report](hrm-003.md). |
| HRM-004 | Attendance defaults to UTC date instead of business date | **Verified fix** | [Report](hrm-004.md). Original browser failure reproduced, then 4 Chromium cases, 29 frontend checks, 30 affected Laravel tests and 5 PostgreSQL checks passed. Included in this change set; deployment verification pending. |
| HRM-005 | Employment-window salary proration | **Backend verified** | `b0efe8a`; `QaIndependentCalculationTest`, `QaCompletionTest`, `DeploymentRegressionTest`. |
| HRM-006 | Emiratisation default cumulative target/contribution fixtures | **Backend verified** | `b0efe8a`; `QaIndependentCalculationTest`, `EmiratisationComplianceTest`, client-upgrade regression. Legal applicability remains separately reviewable. |
| HRM-007 | Duplicate/overlapping pending leave requests | **Backend verified** | `b0efe8a`; `QaIndependentCalculationTest`, rejected-request resubmission regression. This does not certify concurrent submissions. |
| HRM-008 | Sick-pay guaranteed wage basis | **Backend verified** | `b0efe8a`; `QaIndependentCalculationTest`, `SickLeavePayCalculationTest`. |
| HRM-009 | Leave organizational-scope bypass | **Backend verified** | `b0efe8a`; `QaAuthorizationWorkflowTest`, `DeploymentRegressionTest`; transition scope also covered by HRM-010. |
| HRM-010 | Concurrent leave decisions double-modify balances | **Verified fix** | `3e69de4`; [report](hrm-010.md). |
| HRM-011 | Platform plan audit persistence and history visibility | **Verified fix** | Persistence fixed in `b0efe8a`; visibility verified in [report](hrm-011.md). 40 affected Laravel tests, 18 PostgreSQL checks and 3 Chromium cases passed. Read/UI fix included in this change set; deployment verification pending. |
| HRM-012 | Mobile payroll document overflow | **Planned — next** | Reproduce loading and loaded states at narrow viewport using `completion-ui.spec.ts`. |
| HRM-013 | Employee server errors lack field accessibility links | **Planned** | Reproduce duplicate-code error; add field associations and regression assertions. |
| HRM-014 | Duplicate pending attendance correction submission | **Backend verified** | `b0efe8a`; `QaCompletionTest`; preserved by HRM-019. Concurrent approvals are a separate defect. |
| HRM-015 | Correction linked to attendance on a different date | **Backend verified** | `b0efe8a`; `QaCompletionTest`; preserved by HRM-019. |
| HRM-016 | Orphaned document bytes after metadata failure | **Backend verified** | `b0efe8a`; `QaCompletionTest` controlled persistence failure. |
| HRM-017 | Approved unpaid leave missing from payroll | **Backend verified** | `b0efe8a`; `QaCompletionTest`, cross-period `DeploymentRegressionTest`. |
| HRM-018 | Nonrecurring earning missing from payroll | **Backend verified** | `b0efe8a`; `QaCompletionTest`, one-off period regression. |
| HRM-019 | Concurrent attendance correction decisions | **Verified fix** | `bfbe605`; [report](hrm-019.md). |
| HRM-020 | Concurrent payroll generation | **Verified fix** | `6a14fb9`; [report](hrm-020.md). |
| HRM-021 | Employee lost updates | **Verified fix** | `c48f620`; [report](hrm-021.md); original PostgreSQL employee-edit race also passed during HRM-002 verification. |

Most recent broad run: **633 Laravel tests passed, 29 environment-gated skips**, recorded in [HRM-011](hrm-011.md). The new platform-audit integration check was separately executed successfully on PostgreSQL. HRM-001/004 have their separate passing PostgreSQL evidence. This tracker does not turn skipped or unexecuted checks into passes.

## Change log

- 2026-12-24: Reconciled all 21 historical findings with fix commits and regression evidence. Started HRM-001; remaining queue: HRM-004, HRM-011 visibility, HRM-012, HRM-013.
- 2026-12-24: Verified HRM-001 locally after reproducing 7 failures; protected referenced structures and assignment races, made audit atomic and showed UI conflicts. Next: HRM-004. HRM-011 remains partial; HRM-012/013 remain planned.
- 2026-12-24: Verified HRM-004 locally after reproducing the original UAE year-end browser failure and backend metadata/validation failures. HR/self-service defaults now use company timezones; stored/edit/draft dates are preserved. Next: HRM-011 platform audit visibility, then HRM-012/013.
- 2026-12-24: Verified HRM-011 locally: central platform history/list/detail now show existing global events without HR company selection; tenant history, permissions and snapshot redaction retained. PostgreSQL colliding-ID isolation, original metadata browser regression and new platform/client UI cases passed. Next: HRM-012, then HRM-013.

- 2026-12-24: Packaged HRM-001, HRM-004 and HRM-011 with tests, reports and this tracker in the commit titled `Fix HRM-001, HRM-004 and HRM-011 regressions`. Production deployment remains unverified.
