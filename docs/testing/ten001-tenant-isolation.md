# TEN-001: database-per-company regression

This focused suite tests the current `TenantDatabaseManager` without changing application behavior. It supplements the existing tenancy tests, whose tenant fixtures use SQLite even when their central database uses PostgreSQL. The task identifier TEN-001 here refers to the requested regression, rather than complete acceptance of the similarly numbered catalogue story.

See the [6 December 2026 execution report](ten001-results-2026-12-06.md) for per-check outcomes, runtime, overlap evidence, prior attempts and limitations.

## Runtime and fixtures

Use the disposable `hrm-qa` PostgreSQL service on **127.0.0.1:55433**. The fixture helper refuses other hosts, ports, users, production environments and database identifiers. Each execution creates a uniquely named `hrm_ten001_<16 hex characters>` central database and provisions two ready clients through the existing provisioning service. Their physical PostgreSQL databases are different, but both contain employee **7001**. Company-admin accounts, employee names and phone markers are synthetic. Passwords and the app key are generated per run; passwords are excluded from reports.

The browser runner uses the existing Selenium tooling because this checkout has no suitable Playwright setup. It builds Nuxt into an isolated temporary directory, serves it through a loopback Nginx container, and routes ordinary API requests to a native PHP-FPM pool with four workers. It uses the normal sign-in form, cookies, CSRF checks, middleware, authorization and employee endpoints. Application `.env` files, production data and existing Nuxt output are not modified.

Two independent browser sessions issue paired `GET /api/employees/7001` and `PUT /api/employees/7001` requests. A guarded test-only front controller waits at the first real employee query. The coordinator releases both requests only after both arrival files exist, or records an unproven overlap if the deadline expires. Evidence includes distinct FPM PIDs, actual PDO drivers, `current_database()`, active client/company IDs, arrival/release/finish timestamps, response fields and restored context. The instrumentation is outside the application's public directory and refuses non-test environments.

The default run performs ten rounds: **20 request pairs / 40 requests**. Each update sets a different harmless phone marker in A and B. Independent PDO connections inspect both physical databases after every round, scan for the other company's marker, and scan all central public-table rows for either test marker. Initial and final employee screens, company selectors, `/me` and `/company` are checked against the fixture and database results. Final UI checks follow normal Nuxt links away from and back to the employee to force a new read.

PHPUnit separately executes ten A → B → A cycles in one Laravel application process, ten controlled A-exception → B-recovery cycles, and a deliberately corrupted tenant-identity rejection followed by B. Assertions inside each callback verify both Laravel and PDO drivers are PostgreSQL, the active database and tenant, and the expected employee. Each operation must restore the central connection and empty tenant context. The identity-mismatch callback must never run. A controlled exception is a context-cleanup check, not a transaction rollback assertion.

## Rerun

Prerequisites: Docker, PHP with `pdo_pgsql`, native `php-fpm` on PATH or the supported Homebrew path, installed Composer/frontend dependencies, Node, Chrome and the existing automation virtual environment. Ports 18085, 18086 and 19085 must be available. This runner's Docker-to-host networking uses `host.docker.internal`, as provided by Docker Desktop on the recorded macOS runtime.

From the repository root:

```sh
docker compose -f docker-compose.testing.yml -p hrm-qa up -d --wait postgres
docker pull nginx:1.28-alpine
cd backend
php vendor/bin/phpunit -c phpunit.postgres.xml \
  --filter 'ClientTenancyTest|AuthenticationTest|PlatformSchemaTest' \
  --log-junit /private/tmp/hrm-ten001-junit.xml --colors=never
cd ../automation
PYTHONPYCACHEPREFIX=/private/tmp/hrm-ten001-pycache .venv/bin/python \
  -m hrm_automation.tenant_isolation \
  --backend-junit /private/tmp/hrm-ten001-junit.xml --attempts 10 --interval 6
```

The filter includes `PostgresClientTenancyTest` as well as `ClientTenancyTest`. To run only the new process checks, use `--filter PostgresClientTenancyTest`. Ordinary SQLite runs skip this class explicitly. The six-second cadence keeps the existing API rate limits enabled.

Each browser run writes a gitignored `automation/artifacts/ten001-<UTC timestamp>-<id>/` folder containing the existing Excel report format, JSON results, JUnit, CSV, a Markdown summary, redacted fixture definitions, browser/request/database evidence and synthetic screenshots. Use repeated `--prior-run artifacts/PREVIOUS_RUN` arguments to retain earlier attempts in `prior-attempts/` and the workbook's Rechecks sheet; their counts are separate from final-run totals. Exit codes are 0 for completed passing checks, 1 for failures/errors, and 2 for blocked prerequisites.

The runner stops only its own Nginx, FPM and Node processes and drops only databases registered in its uniquely allocated disposable central database. `--keep-fixtures` retains that run's databases for review. Private runtime state and credentials remain in an access-restricted `/private/tmp/hrm-ten001-<id>/` directory. To stop the QA PostgreSQL service afterward, preserving its volume:

```sh
docker compose -f docker-compose.testing.yml -p hrm-qa stop postgres
```

## Interpretation

Keep the PHP-FPM request result separate from same-process cleanup. A PHP-FPM pass covers the recorded PHP-FPM runtime only; it does not certify Octane, coroutine runtimes or persistent queue workers. No tenant-aware queue jobs or `ShouldQueue` implementations currently exist under `backend/app`, so worker coverage is **NOT APPLICABLE**. Any confirmed cross-company read or write is a release blocker. An unproven overlap is **BLOCKED**, and completed sequential evidence must be reported separately.

No application fixes are applied by this suite. Findings and proposed fixes are recorded separately in `defects.json`. Browser infrastructure timeouts are retained as blocked attempts, not silently retried or interpreted as isolation failures.
