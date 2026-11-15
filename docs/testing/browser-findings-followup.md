# Browser findings follow-up — 15 November 2026

Both outstanding checks now pass in the isolated PostgreSQL QA environment.

## Error envelopes

Missing Eloquent models and HTTP 404 exceptions now return the API envelope `{"success":false,"message":"Resource not found."}` when JSON is requested. Generic messages avoid revealing model names or record identifiers. Two new PostgreSQL regression cases exercise the unlinked self-profile and a missing employee route binding; the focused run also includes the existing authentication tests. All four passed (16 assertions).

## Logout investigation

Diagnostics showed that native clicks on the HR page generated no DOM click events, despite one non-inert layout and correct hit coordinates. A JavaScript diagnostic click toggled the native account menu; JavaScript clicks are not used by the regression tests. The original broad text selector could fall back to the sidebar when the account menu was closed.

The Selenium helper now targets the account dropdown explicitly, reopening its native details menu while waiting. That change alone did not resolve HR logout. Disabling Chrome's credential service, password manager and password-leak prompts in the disposable automated browser profile resolved the ignored native clicks. This is consistent with browser credential UI intercepting input; it does not establish a server logout defect. No application logout code was changed.

The all-role logout and unlinked-access batch recorded nine passes and an HR failure before the browser-profile correction. The final targeted HR menu and sidebar checks both passed using native WebDriver clicks, navigation to `/login`, and `/me` HTTP 401. Taken together, the latest outcomes for all nine role logout checks, the unlinked access contract, and the added HR sidebar check are passing. Earlier failures remain in the report's Rechecks sheet and source evidence.

## Evidence and limits

The updated workbook is `automation/artifacts/outputs/postgresql-followup-20261115/report.xlsx`. Its 581 unique case rows comprise **577 passing latest outcomes and four not-applicable skips**, with no outstanding failures or blockers. These are the earlier complete PostgreSQL/browser runs updated with the relevant targeted executions, not a fresh full-suite run after the changes. The aggregate includes two new backend cases and one new browser case. The workbook records this selection rule and preserves earlier attempts.

The reporting framework's 23 unit checks pass. PHP Pint and `git diff --check` pass. The broader unmapped automation scenarios and future product features remain outside this follow-up.
