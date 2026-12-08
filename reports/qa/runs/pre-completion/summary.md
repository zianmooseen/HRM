# HRM quality assurance report

Production recommendation: **NO-GO**.
Commit: `18ab18533b7bc55bfc3fd313f27b74f3c562dc27`; uncommitted QA additions: True.
UTC run: 2026-12-07T02:31:36Z; environment: Synthetic local PostgreSQL, Nginx/native PHP-FPM; isolated Nuxt production build.
Primary full browser runtime including setup/cleanup: 1176.424 seconds; focused rerun: 162.508 seconds.
PHP/FPM 8.5.7, PostgreSQL 16.14, nginx version: nginx/1.28.3; browser versions {'chromium': '159.0.8154.6', 'firefox': '159.0', 'webkit': '27.2'}.

## Counts and denominators

Baseline: 352. Expanded catalogue: 443. Baseline statuses: {'PASS': 116, 'FLAKY': 2, 'NOT_IMPLEMENTED': 118, 'NEEDS_SPECIFICATION': 27, 'NOT_RUN': 62, 'NOT_APPLICABLE': 5, 'FAIL': 9, 'BLOCKED': 13}.
Baseline execution coverage: 127/352 (36.08%). Pass rate among executed baseline scenarios: 91.34%.
Requirement acceptance: 116/352 (32.95%).
Playwright instances: 311 {'PASS': 306, 'FAIL': 4, 'BLOCKED': 1}. Distinct backend cases: 513 {'PASS': 504, 'FAIL': 9}. Backend execution/recheck counts are in backend-runs.json; these are not scenario counts.

## Readiness and limits

112 required critical scenarios are not clean passes. 10 observed defect roots are recorded separately from absent features and unavailable prerequisites.
No business logic was modified to make tests pass. Missing features and critical unknowns prevent release acceptance even when related legacy regressions pass.
Actual PHP-FPM/browser evidence does not certify Octane or persistent queue workers. The synchronized same-tenant leave race uses two independent PHP CLI Laravel application processes and actual PostgreSQL tenants, separately from PHP-FPM. Local storage/mail sinks are not real S3/email/payment integrations.
Calculation jurisdiction, effective rules, independent decimal fixtures and unresolved conventions are in qa/fixtures/calculations.json and qa/legal-review.md.
Browser failure screenshots, traces, videos and reproduction attachments are linked from raw reports/HTML. Backend failures have exact PHPUnit rerun names and JUnit assertion output; no browser screenshot is fabricated for a pure backend calculation.

## Per-module coverage

| Module | Results |
| --- | --- |
| Attendance | {'NOT_IMPLEMENTED': 12, 'PASS': 3, 'FAIL': 1, 'NOT_APPLICABLE': 1} |
| Attendance corrections | {'PASS': 3, 'NOT_IMPLEMENTED': 3, 'NOT_RUN': 4} |
| Authentication | {'PASS': 7, 'FLAKY': 2, 'NOT_IMPLEMENTED': 4, 'NEEDS_SPECIFICATION': 1, 'NOT_RUN': 1} |
| Company and organization | {'PASS': 8, 'FAIL': 2, 'NEEDS_SPECIFICATION': 2, 'NOT_RUN': 1, 'NOT_IMPLEMENTED': 1} |
| Cross-module workflows | {'PASS': 2, 'NEEDS_SPECIFICATION': 3, 'NOT_IMPLEMENTED': 4, 'BLOCKED': 1} |
| Discovered API | {'PASS': 32} |
| Discovered regression | {'PASS': 5, 'FAIL': 4} |
| Discovered role projection | {'PASS': 6} |
| Discovered screen | {'PASS': 44} |
| Documents and S3 | {'BLOCKED': 3, 'PASS': 7, 'NOT_RUN': 2, 'NOT_IMPLEMENTED': 1} |
| Emiratisation | {'PASS': 2, 'NOT_RUN': 7, 'NOT_IMPLEMENTED': 3, 'NEEDS_SPECIFICATION': 1, 'FAIL': 1} |
| Employee records | {'PASS': 7, 'NOT_RUN': 1, 'NEEDS_SPECIFICATION': 3, 'NOT_IMPLEMENTED': 4} |
| Employee self service | {'PASS': 4, 'NOT_IMPLEMENTED': 2, 'NOT_RUN': 2} |
| End of service and offboarding | {'NOT_IMPLEMENTED': 5, 'NOT_RUN': 3, 'PASS': 6, 'NEEDS_SPECIFICATION': 3} |
| Integration and resilience | {'PASS': 1, 'NOT_APPLICABLE': 1, 'NOT_IMPLEMENTED': 2, 'BLOCKED': 3, 'NOT_RUN': 1, 'NEEDS_SPECIFICATION': 1} |
| Leave requests | {'PASS': 8, 'NOT_IMPLEMENTED': 4, 'FAIL': 3, 'NEEDS_SPECIFICATION': 3} |
| Leave rules and balances | {'NOT_IMPLEMENTED': 10, 'NEEDS_SPECIFICATION': 3, 'PASS': 6, 'NOT_RUN': 2} |
| Notifications | {'NOT_IMPLEMENTED': 9, 'NOT_RUN': 1} |
| Onboarding | {'NOT_IMPLEMENTED': 7, 'PASS': 3, 'NOT_RUN': 1} |
| Payroll | {'PASS': 9, 'FAIL': 2, 'NOT_RUN': 7, 'NOT_IMPLEMENTED': 11, 'NEEDS_SPECIFICATION': 1} |
| Platform administration | {'PASS': 5, 'NEEDS_SPECIFICATION': 3, 'NOT_IMPLEMENTED': 3, 'NOT_RUN': 1} |
| Reports | {'NOT_RUN': 6, 'BLOCKED': 1, 'PASS': 5, 'NEEDS_SPECIFICATION': 1} |
| Roles and permissions | {'NOT_IMPLEMENTED': 5, 'PASS': 7} |
| Schedules | {'NOT_IMPLEMENTED': 10} |
| Security and audit | {'PASS': 10, 'NOT_RUN': 4} |
| Subscriptions | {'NOT_IMPLEMENTED': 16, 'NEEDS_SPECIFICATION': 1} |
| Tenant isolation | {'PASS': 9, 'NOT_RUN': 2, 'NOT_IMPLEMENTED': 1, 'NOT_APPLICABLE': 1, 'NEEDS_SPECIFICATION': 1} |
| UI accessibility and localization | {'NOT_RUN': 12, 'NOT_APPLICABLE': 2} |
| Wage protection system | {'PASS': 4, 'NOT_RUN': 4, 'BLOCKED': 5, 'NOT_IMPLEMENTED': 1} |

## Prior attempts and harness triage

The first complete browser attempt executed 158 instances with 15 native failures. Reports, source snapshots and evidence remain in reports/qa/prior-runs/first.
1 primary workflow locator failure remains as BLOCKED and is excluded from acceptance after the corrected focused rerun. Native raw results are unchanged.
Contract/readiness/session-fixture corrections are documented in qa/reporting-notes.json. AUTH-007 and AUTH-013 remain FLAKY after their final passes because prior navigation timeouts occurred without an application fix. Critical flaky results do not qualify for release.
Backend fixture corrections and every raw execution/recheck are retained in backend-runs.json. Primary fixture definitions and environment are retained in runs/primary/; root environment.json and fixtures.json describe the focused rerun.

## Concurrency and persisted-data evidence

PHP-FPM 8.5.7: six synchronized A/B request pairs (three reads, three updates; 12 requests), distinct worker PIDs, actual PDO PostgreSQL drivers, expected physical databases, successful responses and restored central contexts. Independent PDO reads confirmed each final marker only in its intended tenant; the central platform had no employee table or test markers. No cross-company leak was observed in these attempts.
Same-process cleanup: the dedicated PostgresClientTenancyTest cases passed in the backend run, including repeated A/B/A, exception then B, and identity mismatch without callback execution. Existing SQLite-tenant tests are separate evidence. Queue workers are NOT APPLICABLE because tenant-aware jobs are absent.
A separate same-tenant race failed: two PHP CLI Laravel processes approved the same one-day leave, each returned 200, and persisted used_days=2 with two approval events. This is not a PHP-FPM race result. See concurrency-evidence.json for barrier times, database checks and runtime labels.
The Dubai midnight UI default date differed from the expected business date; no mutation was submitted. Other persisted-data defects are described in defects.md; screen-load passes do not establish financial correctness.

## Evidence and rerun

See qa/README.md for full, module and one-ID commands. Raw Playwright reports are under raw/, HTML under playwright-html/, and failure attachments under test-results/. Full outcomes: scenario-results.csv / scenario-results.json; inventory: implementation-inventory.json; backend-junit.xml; environment.json; defects.md.
Every catalogue scenario has exactly one aggregate status. No skipped instance is counted as a pass. Required browser variants aggregate conservatively.