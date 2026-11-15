# PostgreSQL and browser validation — 15 November 2026

The application and tests ran against a separate PostgreSQL 16 container on loopback port 55433. Backend tests used `hrm_phpunit_test`; the browser app used `hrm_browser_test` plus three isolated synthetic client databases. No existing app database was reset. See [setup and commands](postgresql-automation.md).

See [the subsequent follow-up](browser-findings-followup.md) for resolution of the two browser findings. This document retains the original run outcomes.

## Final results

| Layer | Passed | Failed | Skipped | Blocked |
| --- | ---: | ---: | ---: | ---: |
| PostgreSQL backend | 479 | 0 | 0 | 0 |
| Selenium, latest applicable fixture contracts | 93 | 2 | 4 | 0 |
| Combined unique cases | 572 | 2 | 4 | 0 |

The backend completed 3,918 assertions in approximately 15 minutes. The formerly skipped hosted-reset PostgreSQL integration test passed. The full browser run completed 99 cases across all nine configured user levels in approximately 33 minutes. Four skips are not-applicable cases: the platform administrator's foreign-company denial check, and employee-list salary visibility for the platform administrator, employee and unlinked employee. The employee passport fixture and all account credentials were available; no cases were blocked.

The final workbook is `automation/artifacts/outputs/postgresql-20261115/report.xlsx`. Its adjacent JSON, JUnit files, source runs and screenshots preserve the evidence. Reports and local runtime configuration are gitignored. Mapped story checks remain partial coverage; the catalogue's unmapped and planned-feature scenarios are not certified by these results.

## Two unresolved browser findings

1. **HR-manager UI logout:** clicking Sign out leaves the browser on `/` with `/me` returning HTTP 200. It failed in the full run and two independent targeted attempts. A temporary destination-page readiness wait did not resolve it and was removed. No logout request was observed for the failing interaction; the root cause is not established. The existing backend logout assertions passed, so the UI interaction still needs investigation.
2. **Unlinked-profile error envelope:** `/self/profile` denies access with HTTP 404, but the error JSON does not contain the API-standard `success: false` field. The corrected access-contract assertion raises `KeyError: 'success'`. This result does not establish a data leak.

## How the attempts were reconciled

The initial cold-start attempt was blocked before execution. A subsequent 14-case attempt was stopped to complete missing scope-contract controls. Neither partial attempt is included in the final case counts.

The complete browser source run (`20261115T160439Z-77fde836`) recorded 91 passes, four failures and four skips. Three failures involved fixture contracts: the unlinked profile returns 404 rather than 403, and platform support requires explicit client selection rather than an unselected HR request. The platform contract was strengthened to assert a selected client's branch list and an out-of-branch denial, and the unlinked profile status was corrected to 404.

The three corrected-contract rechecks (`20261115T162827Z-6fc230a6`) produced two passes and the separate error-envelope failure described above. Only those three original case results were replaced by their latest applicable-contract outcomes for the 99-case final view. Original attempts remain in the workbook's Rechecks sheet and source JSON/JUnit. The HR logout attempts (`20261115T162213Z-b1561758` and `20261115T162500Z-aff60dff`) remain failing and are also retained. No failing application assertion was weakened or removed to produce the final counts.
