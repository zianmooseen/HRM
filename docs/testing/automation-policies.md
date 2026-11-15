# Confirmed automation acceptance policies

Confirmed by the user on 14 November 2026 while expanding the test suite:

1. Employees must not receive negative-net payroll. The acceptance tests reject the run atomically rather than silently discard deductions or produce a negative payslip.
2. Unused leave does not carry forward into the following leave year. When carry-forward is disabled, the backend must reject manual credit in the dedicated carry-forward bucket.
3. The leave year begins on January 1. A new year's allowance and usage are independent of the previous year's usage. Public-holiday treatment remains a separate calendar rule; this does not override holiday eligibility.
4. Leave spanning December and January is split across the two annual balances, charging each year only for dates in that year.
5. If applicable legal-rule versions overlap on the calculation date, calculation must stop for configuration review. Future rule versions that are not yet applicable must not displace the current version.

These are acceptance rules for the automated company-policy fixtures, not a claim that production behavior already implements them or that the chosen fixtures certify current law. `backend/tests/Feature/CompanyPolicyStoryTest.php` asserts the policies. Existing production behavior is deliberately not changed by the automation work; failing tests identify required follow-up fixes.
