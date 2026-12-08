# Isolated PostgreSQL automation

This setup uses PostgreSQL 16 on **127.0.0.1:55433**. It does not use the application's PostgreSQL service on port 5433. The `hrm-qa` Compose project has a separate volume. Credentials in this configuration are public synthetic local credentials, and the port binds only to loopback.

For actual PostgreSQL tenant connections, overlapping requests under Nginx/PHP-FPM, and same-process cleanup, see the focused [TEN-001 regression](ten001-tenant-isolation.md). Its evidence distinguishes PostgreSQL tenants from the existing SQLite tenant fixtures.

## Start PostgreSQL and run backend tests

```sh
docker compose -f docker-compose.testing.yml -p hrm-qa up -d --wait postgres
cd backend
php vendor/bin/phpunit -c phpunit.postgres.xml --log-junit /private/tmp/hrm-postgres-junit.xml
```

The test configuration overrides database settings and has a startup guard requiring `hrm_phpunit_test` on loopback port 55433. Backend feature tests reset this disposable database. The hosted-reset integration test also creates and cleans up uniquely named temporary PostgreSQL databases; its test account needs database-creation privileges. Never substitute an existing app database.

## Prepare and start the browser app

From the repository root, in separate terminals:

```sh
python3 scripts/postgres-qa.py setup
python3 scripts/postgres-qa.py api
python3 scripts/postgres-qa.py frontend
```

Setup creates `hrm_browser_test`, seeds three isolated clients, and adds synthetic branch-manager, custom-role, unlinked-employee and passport fixtures. It refuses to reseed an occupied client registry. To rebuild only the account contracts after an intentional fixture change, use `setup --refresh-accounts`; this does not reset databases. Expectation lists come from fixture company/branch/department assignments, not the authorization service under test.

The API runs on `localhost:8002`; Nuxt runs on `localhost:3002`. Runtime state, the generated app key, session files, synthetic documents, account contracts and the Nuxt build directory live under `/private/tmp/hrm-postgres-qa`. No existing `.env` file is changed. Use the same hostname for both URLs so Sanctum cookies work. This local synthetic instance enables debug output and logs mail locally.

After the first login page compilation finishes:

```sh
python3 scripts/postgres-qa.py browser --environment 'Isolated PostgreSQL 16; frontend localhost:3002/API:8002'
```

All nine configured account levels are included. The added synthetic logins/passwords are `qa.branch`, `qa.custom`, and `qa.unlinked`; existing levels use the credentials in `docs/local-test-data.md`. Write journeys are enabled only against this fixture environment. The runner retains its 20-second minimum case-start interval to respect API throttling. A complete browser run can take more than 30 minutes. Screenshots and generated reports remain gitignored under `automation/artifacts/`.

## Combine evidence

The runner accepts `--backend-config /absolute/path/backend/phpunit.postgres.xml` for an explicit backend configuration. Without that option its backend mode retains the default SQLite configuration. To combine separately executed PostgreSQL and browser runs:

```sh
cd automation
.venv/bin/python -m hrm_automation.run --suite report \
  --backend-junit /private/tmp/hrm-postgres-junit.xml \
  --results artifacts/BROWSER_RUN_ID/results.json \
  --environment 'PostgreSQL 16; isolated backend and browser databases'
```

Inspect execution counts, skipped checks, blockers and failures separately. Passing mapped checks represent partial coverage, not acceptance of every catalogue scenario. Do not combine intermediate blocked attempts with a later completed run as though they were independent test cases.

Stop the API and frontend with Ctrl+C in their terminals. Stop only the isolated database service with:

```sh
docker compose -f docker-compose.testing.yml -p hrm-qa stop postgres
```

This preserves the synthetic data for review. No cleanup command here removes database volumes or changes the running application's data.

## Executed backend validation — 15 November 2026

The complete PostgreSQL 16 run passed **479 tests and 3,918 assertions with no failures or skips**. Runtime was approximately 15 minutes. This includes `ResetHostedTestDataTest::test_postgres_reset_archives_legacy_data_and_rebuilds_three_separate_clients`, which skipped in the SQLite run. Saved JUnit and the backend log are under the gitignored `automation/artifacts/postgresql-20261115/` directory.
