# Isolated HRM load testing

Use [k6](https://k6.io/) and a disposable QA runtime. The script checks the loopback origin against the runtime marker, disables redirects, and checks the tenant returned by login and the employee listing. It exercises authenticated reads and reuses a session per virtual user. Keep credentials in a private per-run JSON file outside the repository and use distinct synthetic users to preserve the API rate limits.

| Level | Fixture shape to provision | Concurrent users | Duration |
| --- | --- | ---: | --- |
| `probe` | 2 companies with overlapping employee IDs | 2 | 30 s |
| `1` | 5 companies with 50 employees each | 20 | 2 min |
| `2` | 20 companies with 100 employees each | 50 | 3 min |
| `3` | 50 companies with 200 employees each | 100 | 5 min |
| `4` | 100 companies with 500 employees each | 250 | 5 min |

Populate the chosen scenario using synthetic clients and accounts before testing. The fixture provisioner for ordinary Playwright runs creates two tenants. The higher levels require additional synthetic tenants and accounts in the same disposable environment. Each account includes `login`, `password`, `client_code`, `client_id`, and `company_id`.

```sh
BASE_URL=http://localhost:18185 \
HRM_LOAD_RUNTIME_FILE="$qa_state/runtime.json" \
HRM_LOAD_ACCOUNTS_FILE="$qa_accounts" \
LEVEL=probe k6 run qa/load/hrm-load.js
```

Record k6 throughput, p95 and p99, unexpected error rate, and tenant mismatches. Sample PostgreSQL connections and lock waits plus host CPU, memory and PHP-FPM utilization separately. Use the isolated payroll browser and transaction suites to measure payroll generation and verify write consistency. A local read probe cannot certify production capacity or concurrent financially sensitive writes.
