# Expanded automation validation — 14 November 2026

See [regression fixes](regression-fixes.md) for the subsequent production changes. The results below describe the original run.

## Coverage implemented

- 478 executable backend cases (324 added to the previous 154-case suite).
- 99 collected browser cases (36 added to the original 63).
- 23 framework/reporting checks.
- 286 of 326 catalogue stories have mapped **partial** assertions. The [inventory](automation-inventory.md) identifies the remaining 32 unmapped scenarios and eight planned-feature stories. A mapped assertion is not full acceptance of every story variant.

The backend includes isolated fixtures for every supported user level, including branch/custom/unlinked accounts. This does not provision those accounts in the running app. Real PostgreSQL concurrency, restoration/failure drills and absent product workflows remain prerequisites for their respective scenarios.

## Validation executed

The complete backend suite: **464 passed, 13 failed, 1 skipped** (478 total; no test errors).

The new live browser suites: **35 passed, 1 blocked** (31 screen/editor/personal cases plus five session/CSRF cases). The blocked case requires an employee-owned passport document fixture. The original 63 browser cases were not rerun in this validation; their earlier reports remain unchanged.

Framework checks: **23 passed**. PHP Pint and `git diff --check` were also run.

The first unpaced screen attempt recorded HTTP 429 and two sign-in/session check failures. All three passed on targeted recheck; the complete paced 31-case suite subsequently recorded 30 passes and the passport-fixture blocker. Throttling was not disabled. Those intermediate attempts remain in their own artifact folders.

## Failing assertions retained for product fixes

| Area | Observed behavior | Acceptance rule |
| --- | --- | --- |
| CSV exports | Public-holiday text `=1+1` is exported unchanged. | Spreadsheet formulas must not execute from untrusted text. |
| Negative net | Payroll run returns success with deductions exceeding earnings. | Reject the run atomically before publishing negative take-home. |
| Carry-forward | Manual carry-forward credit is accepted while the setting is disabled. | No carry-forward into the following leave year. |
| Cross-year leave | Both days are charged to the first year's balance. | Charge each calendar year's dates to that year's balance. |
| Overlapping rules | Calculation succeeds with two applicable active rule versions. | Stop calculation for configuration review. |
| Future legal rules | A not-yet-effective rule set displaces the current rule set. | Select only currently applicable rules. |
| Company audit | Company-settings audit event has a null company ID. | Sensitive company changes need company-scoped audit evidence. |
| Sick-leave payroll | Stored approved deduction is not included in payroll. | Consume the stored deduction once. |
| Salary authorization | HR profile-edit permission allows salary changes. | Salary changes need salary authority. |
| Unlinked employee — attendance | List endpoint returns HTTP 200 without a linked employee. | Fail closed. |
| Unlinked employee — leave | List endpoint returns HTTP 200 without a linked employee. | Fail closed. |
| Department scope | Out-of-department employee detail is readable. | Deny resources outside the assigned department. |
| Branch role scope | Out-of-branch employee detail is readable. | Deny resources outside the assigned branch. |

These are 13 failed assertions, not 13 independently established root causes. Tests remain failing instead of being weakened or skipped. Production behavior was not changed by the automation expansion. The business-policy expectations are recorded in [automation-policies.md](automation-policies.md).

## Consolidated evidence

`automation/artifacts/expanded-20261114T174642Z/` contains the formatted workbook, combined results, complete backend JUnit and source browser JUnit files. The report preserves missing prerequisites and partial coverage. Backend failure evidence links open the saved JUnit file; screenshots are retained where produced. Generated evidence and local account configuration are gitignored.
