# HRM Selenium automation

Python 3.9+ framework (Python 3.11+ with OpenSSL is recommended for browser-driver downloads) for real-browser workflows, role/scope access contracts, Laravel JUnit import and per-run Excel reports. The 326-story catalogue remains authoritative. Automated checks represent **partial** story coverage; this framework does not turn the catalogue into 326 implemented tests.

## Feature flow

1. Load reviewed account permissions, tenant/scope fixtures and URLs from local configuration.
2. Run each browser case with an isolated session, or run/import the existing Laravel tests.
3. Execute supported UI journeys and API assertions, collecting actual outcomes and optional failure screenshots.
4. Classify failures, errors, blocked prerequisites and skipped checks separately.
5. Map results to catalogue stories as partial coverage; leave unmapped stories visible.
6. Save a timestamped Excel workbook, machine-readable results and run-history counts.

## Install

From the repository root:

```sh
python3 -m venv automation/.venv
automation/.venv/bin/python -m pip install -r automation/requirements.txt
cp automation/accounts.example.json automation/accounts.local.json
```

Use Chrome by default; Firefox and Edge are supported through `--browser`. Selenium Manager resolves local drivers and may need internet access. `--remote http://localhost:4444` uses an existing Selenium Grid. Pin dependency versions in your deployment's lock/constraints file after validating its Python/browser combination.

## Configure a disposable environment

Start the existing Nuxt frontend and Laravel API using the repository instructions. Prepare synthetic clients using [local test data](../docs/local-test-data.md); the runner never resets databases, creates accounts or auto-seeds tenants. Match the API URL, CORS origins and Sanctum stateful domains to the browser frontend URL. Avoid mixing localhost and 127.0.0.1 in cookie-based setups.

Edit `accounts.local.json` with your URLs, usernames, exact company display names and reviewed expected roles. Credentials stay in environment variables; account JSON contains only each variable's name. Example for the existing public synthetic account:

```sh
export HRM_QA_COMPANY_ADMIN_PASSWORD='com.admin'
export HRM_QA_EMPLOYEE_PASSWORD='employee.demo'
```

Set the corresponding `HRM_QA_<LEVEL>_PASSWORD` variable for every other configured account. Never use production employee data. Logs, private-page screenshots and downloaded reports are confidential test artifacts; keep them access-controlled. Generated artifacts and local credentials/config are gitignored. Screenshots are opt-in (`--screenshots`) and are not captured on the login page. No page HTML, cookies or full API payloads are dumped into the report.

The example includes all nine levels: platform admin, company admin, HR manager, payroll manager, branch manager, department manager, employee, custom role, unlinked employee. Existing seeds do not provide every level: **branch manager/custom/unlinked need dedicated fixtures**. Missing accounts or scope data are reported **Blocked**, not Pass. Default read contracts follow the checked-in role seeder, not grants returned by the system under test. Review them if your test fixture intentionally changes permissions. `salary_fields_visible` independently defines salary-key visibility for accounts with employee-list access; null marks that check N/A.

For branch/department/self scope, configure both accessible and inaccessible real resources per account:

```json
"scope_checks": [
  {"path": "/employees/101", "status": 200},
  {"path": "/employees/202", "status": 404},
  {"path": "/employees", "status": 200, "ids_path": "data.employees", "expected_ids": [101]}
],
"foreign_company_id": 456
```

These IDs are illustrative: replace them with fixture IDs and the exact reviewed response statuses. A list check with `expected_ids` catches overbroad results. A denied detail check alone does not prove list isolation. Use another actual company's ID for the foreign-company selector test. Overlapping employee IDs across **separate tenant databases** can legitimately resolve a local employee; do not mistake this for foreign access. Laravel's tenancy tests supplement the browser scope tests.

For the optional write journey, add `leave_fixture` to the employee account, with `type_id`, `start_date`, `end_date`. Select an available annual/unpaid type, valid unused dates with at least one chargeable working day and enough balance. Dates must match the fixture's employment eligibility. The employee submits through My Leave and company admin approves the exact request. Repeated runs need fresh dates/entitlement. Successful write tests retain uniquely labelled `QA-...` employees and `QA-LEAVE-...` requests plus audit history for review; they do not silently delete evidence.

## Run

From `automation/`, with the environment variables set:

```sh
# Harness unit tests: no browser or running application needed
.venv/bin/python -m pytest

# Browser checks across all account levels (read-only by default)
.venv/bin/python -m hrm_automation.run --accounts accounts.local.json

# UI writes against the configured disposable synthetic environment
.venv/bin/python -m hrm_automation.run --accounts accounts.local.json --allow-writes

# Focused smoke check, visible browser, screenshot evidence on failure
.venv/bin/python -m hrm_automation.run --accounts accounts.local.json --headed --screenshots -k 'login_every_level or unauthenticated'

# Existing Laravel suite and browser checks in one workbook
.venv/bin/python -m hrm_automation.run --suite all --accounts accounts.local.json

# Existing Laravel suite alone
.venv/bin/python -m hrm_automation.run --suite backend

# Import independently produced Laravel JUnit; no browser needed
.venv/bin/python -m hrm_automation.run --suite report --backend-junit /absolute/path/backend-junit.xml

# Regenerate a workbook from a previous run's results
.venv/bin/python -m hrm_automation.run --suite report --results artifacts/RUN_ID/results.json
```

`--allow-writes` enables the two write journeys and the revoked-session write-rejection case. Without it they appear Blocked, making excluded write coverage explicit. A focused `-k` run exercises only selected cases; inspect User levels rather than interpreting it as all-role sign-off. The original browser collection contains 63 cases; the expanded screen/editor/identification/navigation suite adds 31 more, and five session/CSRF cases cover cookie replay, revoked-session form submission and three authorized user levels. Use pytest collection output as the current executable case count.

The backend command runs the existing PHPUnit configuration (in-memory SQLite by default); this is not real PostgreSQL provisioning/locking certification. Use a dedicated PostgreSQL testing configuration for those integrations. The runner never points backend tests at the browser application's database. Existing PHPUnit environment configuration is unchanged.

For the dedicated PostgreSQL configuration and isolated browser app, see [PostgreSQL automation](../docs/testing/postgresql-automation.md). The runner supports `--backend-config` and records an explicit `--environment` label in workbook metadata.

The focused [TEN-001 isolation runner](../docs/testing/ten001-tenant-isolation.md) additionally provisions its own disposable fixtures, exercises overlapping requests through Nginx/PHP-FPM, and imports same-process PostgreSQL cleanup checks into this report format. That opt-in runner owns and cleans up only its uniquely allocated test databases.

## Report and exit status

Each run creates `artifacts/<UTC timestamp>-<unique ID>/report.xlsx`, `results.json` and available JUnit files. Browser runs also save `browser-results.json`. Keep the entire run folder together for relative screenshot links. `artifacts/history.jsonl` supplies subsequent run-history rows; do not run concurrent processes against the same artifact root without external serialization.

Workbook tabs:

- **Summary:** environment/commit (including dirty-tree flag), counts and executed pass rate.
- **Story coverage:** all 326 stories, with Not automated, Not run (implemented), Passing checks (partial), Failing checks, Blocked checks or Incomplete checks.
- **Test results:** test/variant, mapped stories, account level, scope, browser, layer, result, duration, expected/actual and evidence.
- **Needs attention:** failed/error/blocked/skipped rows.
- **User levels:** result counts for every expected level, even if not exercised.
- **Run history:** previous runs in the artifact root, with counts and commit.

Pass rate = Pass / (Pass + Fail + Error). Blocked and skipped cases are excluded from that denominator but remain visible. No executed cases means a blank pass rate. Unmapped backend tests are included as results without claiming story coverage. Review `backend-story-map.json` when adding mappings. Existing execution-log.csv is never overwritten, preserving manual QA entries.

Exit 0: no recorded failures/blockers and all invoked commands succeeded. Exit 1: recorded Fail/Error. Exit 2: blocked prerequisites or runner command failure. Collection/configuration failure creates a visible infrastructure result when the runner can continue. Always inspect counts: report-only mode may legitimately contain no executed tests.

## Extend coverage

Add browser cases under `tests/browser/` and mark relevant catalogue IDs with `@pytest.mark.story(...)`. Test cases should use isolated browsers, explicit waits, stable `data-testid` selectors, exact fixture oracles and readable assertions. Do not use arbitrary sleeps or choose the first company offered at login. Use reviewed endpoint expectations, never infer expected authorization from `/me` permissions. Assertions for financial rules, concurrency and storage belong in Laravel/integration tests; map their JUnit names to stories for combined reporting.

Before release, fill missing account/scope fixtures, resolve legal/product rule gaps and execute the remaining catalogue scenarios. A green partial run does not certify every user level, every feature, UAE legal compliance, banking delivery or the 326-story backlog.

## Expanded suites and coverage audit

The backend now includes dedicated story suites for write-validation boundaries, organization CRUD, onboarding/leave transitions, all nine isolated role fixtures, document upload/privacy boundaries, payroll rollback/reruns, contracts/account creation, temporary-worker ledgers, self-pay history, compliance snapshots and dated rules, WPS proof/access rules, and calculation boundaries. Test-only branch/custom/unlinked roles are created inside disposable PHPUnit transactions; no live client users or production role defaults are changed.

The browser suite additionally checks module screens against reviewed headings and independent API envelopes, inline settings Cancel behavior, identification-only document types and unsupported employee menu links. Read-screen tests are **partial UI coverage**, not proof of every feature workflow. All original write journeys still require `--allow-writes`.

`min_case_interval` in account configuration defaults to 20 seconds between browser starts. This respects the app's 60-request/minute API budget without disabling application throttling. Adjust it for the actual page request budget or a dedicated testing environment. The interval is request-budget pacing, not a replacement for explicit element/hydration waits. Setting it to zero is useful only when your target's budget supports the resulting request rate. The suite does not silently retry failed financial writes.

PHPUnit emits dotted class names; the importer normalizes them to PHP namespaces before story lookup. `backend-dataset-tests.json` is an explicit allowlist of methods whose named datasets begin with a reviewed story ID. Unregistered datasets never gain story coverage merely from a matching name. Register new pure data providers there and verify their IDs in the catalogue. `backend-test-actors.json` records reviewed fixture actors so branch/department/security failures appear under the correct user level rather than an undifferentiated backend row.

Regenerate the implementation inventory with:

```sh
.venv/bin/python -m hrm_automation.inventory
```

This creates [automation-inventory.md](../docs/testing/automation-inventory.md) and its JSON companion, retaining all 326 stories and real assertion references. The audit invokes only explicitly registered pure PHPUnit providers; it does not boot Laravel or connect to an application database. Partial automation, absent product features, and scenarios with no assertions remain distinct. Use this inventory instead of assuming that a module's test-file presence means complete story coverage.

New regression tests intentionally remain failing when they expose a product defect. Do not weaken assertions or mark them skipped to make a run green. Review the test's setup and expected rule first; fix production behavior in a separately reviewed change when authorized. The `Rechecks` workbook sheet, when supplied, keeps targeted reruns separate from original totals so retries cannot erase failures.

Confirmed acceptance rules for negative-net payroll, no carry-forward, January 1 year boundaries, split cross-year leave and overlapping-rule rejection are documented in [automation-policies.md](../docs/testing/automation-policies.md). Tests assert those rules without changing production behavior.
