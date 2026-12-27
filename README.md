# UAE HRM Platform

Monorepo for a UAE-focused Human Resource Management platform. The repository keeps the Nuxt frontend, Laravel API, shared contracts, and documentation together while preserving clear application boundaries.

## Structure

```txt
frontend/   Nuxt 4, Vue 3, TypeScript client
backend/    Laravel API application files
shared/     Shared constants and TypeScript API contracts
docs/       Product, database, API, compliance, and delivery notes
scripts/    Local helper scripts
```

## Local Development

Requirements:

- PHP 8.5
- Composer 2
- Node.js and npm
- Docker Desktop or another Docker Compose-compatible runtime

1. Copy environment examples.

```bash
cp .env.example .env
cp frontend/.env.example frontend/.env
cp backend/.env.example backend/.env
```

2. Start infrastructure.

```bash
docker compose up -d
```

3. Install and run the frontend.

```bash
cd frontend
npm install
npm run dev
```

4. Install and run the backend.

```bash
cd backend
composer install
php artisan migrate
php artisan serve
```

## Scenario Data

Reset a disposable local database and generate three isolated test clients (this deletes central data; see [test data setup](docs/local-test-data.md) before repeating a reset with existing client databases):

```bash
cd backend
php artisan down
php artisan migrate:fresh --force
php artisan db:seed --class=IsolatedDemoClientsSeeder --force
php artisan up
```

The seed creates `demo`, `retail`, and `logistics`, each with its own database and 160 employees. Scenario records cover organization setup, onboarding, attendance, corrections, leave, downloadable synthetic documents, payroll, WPS, compliance, terminations, temporary workers, and audit logs. Billing stays central.

Local seeded accounts use the username as the password:

| Role | Username |
| --- | --- |
| System admin | `sys.admin` |
| Company admin | `com.admin` |
| HR manager | `hr.manager` |
| Payroll manager | `payroll.manager` |
| Department manager | `department.manager` |
| Employee | `employee.demo` |

Sign in using username/email and password. Platform admins sign in directly; the shared client accounts prompt you to choose Demo, Retail or Logistics. These credentials are for local development only. Company-admin credentials can be overridden with `SEED_COMPANY_ADMIN_USERNAME` and `SEED_COMPANY_ADMIN_PASSWORD`.

## Implementation Notes

- Inline create/edit forms open from their action buttons, close on Cancel or a successful save, and stay open on validation errors. Settings keep a read-only summary outside the editor. Dedicated employee create/edit routes remain full-page forms, with Cancel controls at the top and beside Create/Save.
- Backend write operations must use Form Requests, policies, and audit logs.
- Frontend route access can improve UX, but backend authorization is authoritative.
- Compliance, leave, and payroll rules must be configurable and versioned instead of hardcoded into controllers.
- API responses must use the standard success/error envelopes documented in `docs/api-contracts.md`.

## Deployment

DigitalOcean Droplet deployment is documented in `docs/deployment-digitalocean.md`.


## Testing stories

Current fixed, partial and planned bugs are tracked in the [defect status register](docs/defects/README.md); original QA reports retain historical failure evidence.

Use the [feature testing catalogue](docs/testing/feature-stories.md) and [cross-feature matrix](docs/testing/cross-feature-matrix.md) to plan manual QA and automated coverage. Track actual results in the [execution log](docs/testing/execution-log.csv). All stories start as Not run.

Run all automated checks with one script (needs Docker, PHP 8.5, Node 22.12+ and Python 3):

```sh
bash scripts/run-all-tests.sh            # preflight, backend SQLite + PostgreSQL, frontend, Python
bash scripts/run-all-tests.sh --browser  # add one full Playwright browser run
bash scripts/run-all-tests.sh --release  # add three full Playwright runs (release gate)
```

The script starts the disposable QA PostgreSQL container and stops it again if it started it. JUnit files and browser evidence go to a new temporary directory shown at the start and end.

Selenium automation, role/scope configuration and generated Excel reports are documented in [automation/README.md](automation/README.md).
