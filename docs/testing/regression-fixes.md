# Regression fixes — 15 November 2026

The 13 assertions recorded in `expanded-automation-findings.md` now have production fixes. That document and its workbook remain historical evidence from the earlier run.

- Employee detail, update, deletion and list results enforce the permission-bearing role's company, branch, department or self scope. Out-of-scope employee records return 404. Unlinked self-service accounts receive 403 for attendance and leave access.
- Changes to basic salary or monthly salary require `payroll.run`, matching the existing salary-component write authority. The employee edit form hides and omits these fields for other users.
- Payroll rejects negative net pay inside its transaction, restoring earlier payslips and leaving the period unchanged on failure.
- Approved stored leave-pay deductions become auditable payslip items. Assignment to a payroll period happens within the run transaction; rerunning that period reproduces the deduction, while another period cannot consume it again. Unassigned items are collected in the period containing the leave request's end date.
- New carry-forward credits require an enabled company policy and respect its configured limit. Existing recorded credits remain unchanged by annual accrual, preserving historical entries.
- New leave calculations snapshot chargeable days by calendar year. Reservation, approval, rejection and approval balance checks use those yearly allocations. January 1 uses the new year's balance; holiday and weekend exclusions continue to apply.
- Legal rule selection filters effective start/end dates for the calculation date and rejects overlapping active UAE private-sector versions. Gratuity uses the termination date and sick leave uses the request start date.
- Company audit events record the company's own ID. CSV exports prefix formula-like text with an apostrophe.

Additional regression checks cover an insufficient second-year leave balance and attempting to consume a stored deduction from another payroll period. The older balance-configuration test explicitly enables carry-forward in its fixture when testing that optional configuration.

Existing approved payroll and historical leave balances are not rewritten by these changes. Previously recorded cross-year leave balances require review before correcting historical accounting entries. This work does not certify PostgreSQL concurrency or complete the unmapped scenarios in the automation inventory.

## Validation

Final complete backend run: **478 passed, 1 skipped, 0 failed** (3,863 assertions). The skipped PostgreSQL integration check runs in deployment CI. All 13 original failing assertions are included and pass. PHP Pint, ESLint for the changed employee edit page, and `git diff --check` pass. Selenium was not rerun for this backend repair; earlier browser reports remain historical.

Subsequent [PostgreSQL and Selenium validation](postgresql-results-20261115.md) passed all 479 backend tests without skips. The browser run exposed two separate unresolved findings, recorded with original attempts and rechecks in the combined workbook.
