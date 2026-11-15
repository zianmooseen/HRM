# Live automation findings — 14 November 2026

Target: `http://localhost:3000` with API `http://localhost:8000/api`, Chrome headless, documented synthetic Demo UAE Company accounts. The run retained a uniquely labelled draft employee and approved QA leave request as test evidence; no database reset was performed.

## Results

| Layer | Passed | Failed | Blocked | Skipped |
| --- | ---: | ---: | ---: | ---: |
| Selenium browser checks | 37 | 2 | 21 | 3 |
| Laravel suite | 153 | 0 | 0 | 1 |
| Combined original run | 190 | 2 | 21 | 4 |

Two targeted rechecks both failed again. They are shown separately in the workbook and do not inflate original-run totals. Fifteen framework/report tests also passed; those framework checks are not included in the application acceptance totals.

## Findings requiring review

1. **Department access boundary (high priority).** A user seeded as `department.manager` with department-scoped assignment successfully read a fixture employee outside that department through `GET /api/employees/25` (HTTP 200; expected inaccessible). The fixture's expected department membership was determined from company-admin records and the seeded role assignment, independently of the tested response. This repeated on targeted recheck. Investigate backend department authorization for detail and list routes. This observation concerns departments inside one tenant; it is not evidence of cross-tenant access.
2. **HR-manager sign-out (high priority).** The browser logout check timed out. On recheck, clicking Sign out left the browser on `/`; a subsequent cookie-authenticated `GET /api/me` returned HTTP 200. The check passed for the other available account levels. Investigate the UI event/session flow; the tests do not establish the underlying cause.

## Incomplete coverage

Branch-manager, custom-role and unlinked-employee accounts are not configured (18 blocked cases). Platform/HR/payroll resource-scope fixtures remain missing (3 blocked cases). Three browser checks are explicitly N/A. This run does not complete the full 326-story backlog or all user levels.

## Evidence

Original run: `automation/artifacts/20261114T131136Z-b14173eb/`.

Targeted recheck: `automation/artifacts/20261114T131739Z-789def96/`.

The original folder contains the formatted workbook, original machine-readable results/JUnit, screenshots, and copied `rechecks/` evidence. Keep the folder together so Excel screenshot hyperlinks remain usable. Generated artifacts are gitignored.

## Test harness correction

The initial exploratory sign-in attempt ran before Nuxt hydration completed. The browser helper now waits for the Vue app mount before interacting with SSR-rendered controls. This was a harness timing correction, not an application acceptance pass. The formatted report uses wrapped cells, adaptive row heights, Calibri body text, alternating row shading, status colors, filters, frozen headers and readable scenario labels.
