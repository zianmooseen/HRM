# UAE Labor Law Notes

This document is implementation guidance, not legal advice. Legal values must remain configurable through versioned rule tables.

## Sick Leave Defaults

- Maximum sick leave per year: 90 days.
- First 15 days: full pay.
- Next 30 days: half pay.
- Remaining 45 days: unpaid.
- Probation period: no paid sick leave by default.
- Employee notification: within 3 working days.
- Medical report: required.

## Annual Leave Defaults

- After 1 year of service: 30 days annual leave.
- More than 6 months but less than 1 year: 2 days per month.
- Unused leave on termination: paid based on basic salary.
- Annual leave while employed: full wage.

## Implementation Rule

Controllers and frontend screens should not hardcode legal values. They should read company policy, legal rule items, and service calculation snapshots.


### 2026 Emiratisation defaults correction

The 2026 rule now stores `cumulative_target_percent = 10` separately from annual growth (2%) and semiannual growth (1%). The service uses an explicit cumulative target when present; custom legacy rules without one retain their configured growth calculation. This is a year-end target/exposure projection, not a determination of a newly covered establishment's individual MoHRE obligations. The annual contribution estimate for large establishments is AED 120,000 per missing citizen (AED 10,000 monthly).

Source: [MoHRE employer awareness guide](https://www.mohre.gov.ae/assets/download/729beb3a/Awareness%20Guide%20for%20New%20Employers%20Companies%20-%20EN.pdf.aspx), which describes 2% annual growth from 2022 to 10% in 2026 and a monthly contribution starting at AED 6,000 in 2022, increasing AED 1,000 annually through 2026.

Client migration `2026_12_13_000000_add_emiratisation_cumulative_target` adds the target and corrects matching 2026 large-establishment defaults. Existing snapshots remain unchanged. Deployments already run `clients:upgrade --force`; no database reset is required. Custom contribution values are preserved.

Sick-leave wage basis follows full/half wage under Article 31, rather than basic salary alone; see [Federal Decree-Law 33 of 2021](https://u.ae/-/media/Documents-2023/Federal-DecreeLaw-No-33-of-2021-Regarding-the-Regulation-of-Employment-Relationship-and-its-amendmen.pdf).
