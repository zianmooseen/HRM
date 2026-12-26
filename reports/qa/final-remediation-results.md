# HRM final remediation results

**NO-GO for production.** The candidate includes the payroll, tenant, storage, and deployment repairs described below. Commercial promotion still requires complete candidate browser evidence, a staging recovery rehearsal, disposition of remaining frontend advisories, and an approved release scope for the open business scenarios.

- Initial GitHub `main` commit `4993e81aa727df8eb1971bfc64589561968da4f2`
- Release code tested `5c8c455e9d1723ba666782fb3085175237334c5f`
- Local branch `fix/hrm-complete-remediation`
- All runtime checks used disposable local fixtures. Production and staging resources were untouched.

## Corrections and limits

| Area | Corrected behavior | Key files and symbols |
| --- | --- | --- |
| Payroll | Recurring items follow their active dates and the employment window. Final settlement payroll uses the outstanding amount and rejects stale draft approvals. The existing duplicate basic-salary fix was verified. | `PayrollCalculator`, `PayrollPeriodController`, `EmployeeTerminationController`, payroll boundary and settlement regressions |
| Compensation and people | Currency precision is validated by the API and forms. The directory uses scoped page limits, manager lookup excludes invalid descendants, and sensitive audit snapshots respect data permissions. | Employee API, Nuxt employee forms, audit controllers and services |
| File and WPS integrity | Tenant-local cleanup records survive transient delete failures. Document and proof operations return controlled errors. WPS transfer and proof state changes serialize and audit atomically. | `DocumentController`, `WpsTransferProofController`, `WpsPayrollBatchController`, tenant cleanup command |
| Billing | Manual subscription and payment writes are transactional. The private invoice download enforces company scope. A payment reference can identify repeated submissions. | `PlatformBillingController`, platform billing ledger and invoice route |
| API and authentication | Production origins and proxy hops are explicit. Sign-in paths share throttling. Laravel 13.49 session password verification runs after tenant selection. | `config/cors.php`, `TrustProxies`, `ResolveClientSession::handle()`, `config/sanctum.php` |
| Release controls | A verified commit produces one release artifact. Manual promotion, preflight and migration guards are implemented. | `.github/workflows/release-qa.yml`, `droplet-release.yml`, `scripts/deploy-production.sh` |

The [defect tracker](../../docs/remediation/master-remediation-tracker.md) records the original dispositions and new findings HRM-050 through HRM-056. HRM-053 reproduced a 401 immediately after successful tenant login with the patched Laravel dependencies and the old middleware order. Both targeted reproduction tests failed. The corrected focused SQLite run passed 26 tests, and 28 relevant PostgreSQL tests passed. [HRM-053 report](../../docs/defects/hrm-053.md).

Independent review also found early subscription supersession and lost paid-invoice references. The three billing regressions failed before changes. The corrected focused runs passed 47 SQLite cases with four skips and all 13 PostgreSQL billing cases. The staging reset success fixture incorrectly declared production and correctly triggered the command guard. The amended staging fixture and unchanged refusal checks all passed on a fresh PostgreSQL database. [HRM-054](../../docs/defects/hrm-054.md) · [HRM-055](../../docs/defects/hrm-055.md) · [HRM-056](../../docs/defects/hrm-056.md).

## Exact candidate verification

| Suite | Total | Passed | Failed | Skipped | Blocked | Evidence |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Laravel SQLite | 734 | 702 | 0 | 32 | 0 | 4,971 assertions |
| Complete Laravel PostgreSQL including concurrency | 734 | — | — | — | — | Exact candidate queued after the prior run |
| Nuxt unit | 38 | 38 | 0 | 0 | 0 | Frontend test runner |
| Nuxt typecheck, lint and production build | 3 | 3 | 0 | 0 | 0 | Lint produced 36 existing style warnings |
| Python automation unit | 23 | 23 | 0 | 0 | 0 | Pytest from the automation directory |
| Python QA evidence reporting and redaction | 6 | 6 | 0 | 0 | 0 | Python unittest discovery |
| Independent decimal fixtures | 13 | 13 | 0 | 0 | 0 | Independent arithmetic fixtures |
| Selenium | 100 | — | — | — | — | Pending full execution |
| Complete Playwright 1 | — | — | — | — | — | Pending full execution |
| Complete Playwright 2 | — | — | — | — | — | Pending full execution |
| Complete Playwright 3 | — | — | — | — | — | Pending full execution |

Separate implementation evidence includes 22 PostgreSQL tests and 198 assertions for concurrency, payroll and directory behavior. The pre-upgrade full PostgreSQL run at `63ec3f15dd6ddfec6487b0a005cf7a3c0826521c` collected 730 tests with 727 passes, one staging-fixture failure, two skips and 6,105 assertions. The staging regression then passed all four tests with 63 assertions on the corrected fixture. The dependency candidate passed 28 PostgreSQL tenant/session tests with 941 assertions. Independent subprocesses contested WPS proof and batch transitions against the same disposable tenant. Proof review produced one success and one 409 response. Conflicting batch decisions produced one success and one 422 response. Both proved a single applicable audit event. The browser cleanup regression exercised rate-limited manual cleanup and independent guarded teardown. The separate browser run at `304bf93b1a5fb16616e9de1243f4a86d61035407` passed all six selected cases, including the sick-pay workflow through the persisted payslip, the scoped invoice download, and both TEN-002 and TEN-003 directions. Earlier Selenium results at `63ec3f1` were 96 passes and four capability skips. The fractional-money browser regression and tenant-scoped invoice download passed in the focused run. These results remain separate from the exact-candidate table.

## Deployment and remaining work

- Apply the platform migration adding the nullable `billing_invoices.payment_reference` and the client migration adding `storage_cleanup_tasks` through the staged deployment path. Reconcile legacy payment references before assuming they exist. Do not re-run finalized payroll to correct historical financial records.
- Rehearse platform and tenant backups, independent tenant restore, queued private-object cleanup, schema compatibility and rollback in disposable staging. Configure the approved HTTPS frontend origin, trusted proxies, environment protection, PostgreSQL, PHP-FPM, scheduler, private S3 and monitoring. See the [staging runbook](../../docs/staging-verification.md) and [backup and recovery](../../docs/backup-and-recovery.md).
- Composer reported zero advisories after the dependency update. The applicable frontend runtime dependency audit still reports 12 findings, including one high-severity archive dependency. Keep the affected dependency review and Linux/GitHub Actions qualification open before production.
- The [443-scenario matrix](scenario-coverage-matrix.csv) contains 277 automated mappings, 120 unimplemented workflows, 27 specification gaps, 12 blockers, six exclusions and one manual case. The current mapping uses candidate browser discovery and PostgreSQL results from `63ec3f1`. Execution outcomes remain tied to that PostgreSQL revision until the exact-candidate report is available. Payment provider integration, subscription entitlements, unfinished payroll and leave workflows, organization policy decisions, and provider-side WPS reconciliation remain outside the verified release scope. See the [remaining business decisions](../../docs/remediation/remaining-business-decisions.md).
- Directory timing and request trace evidence are recorded separately from production capacity in the [performance baseline](performance-baseline.md). The guarded k6 profile is ready for an isolated load host. Capacity, sustained throughput and private provider storage remain unverified.
