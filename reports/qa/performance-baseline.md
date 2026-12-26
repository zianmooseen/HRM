# QA request timing baseline

Local measurement on 2026-12-25. The first instrumented Chromium probe ran 14 cases on the candidate source derived from `12d87f73d44c9a5f5ff869cd94eff4957b2e6edc`. It passed TEN-003 for both tenants, E2E-001, E2E-009 and ten release regressions. The probe used disposable PostgreSQL tenant databases and production-built Nuxt behind Nginx and four native PHP-FPM workers. It ran alongside other local QA activity, so these measurements are diagnostic and are not production latency targets.

| Successful request | Samples | Nginx median / p95 | FPM median / p95 | Laravel median / p95 | PostgreSQL query sum median / p95 | Tenant entry median / p95 | Nuxt median / p95 |
| --- | ---: | --- | --- | --- | --- | --- | --- |
| POST `/api/login` | 9 | 185 / 513 ms | 183.9 / 510.2 ms | 182.4 / 501.3 ms | 138.1 / 292.9 ms | 55.5 / 83.4 ms | — |
| GET `/api/organization-scope` | 10 | 141.5 / 217 ms | 139.2 / 216.3 ms | 137.7 / 214.7 ms | 107.7 / 177.6 ms | 33.8 / 92.8 ms | — |
| GET `/platform/companies` | 1 | 338 / 338 ms | — | — | — | — | 334.9 / 334.9 ms |
| GET `/api/employees/7001` | 6 | 416.5 / 429 ms | 415.6 / 427.2 ms | 412 / 425.2 ms | 127.3 / 149.7 ms | 30.6 / 31.7 ms | — |
| PUT `/api/employees/7001` | 6 | 437 / 444 ms | 436 / 443.7 ms | 433 / 441.2 ms | 147.6 / 181 ms | 29.9 / 36.1 ms | — |

P95 uses the nearest-rank method and is the maximum in these small samples. Laravel's PostgreSQL time sums completed queries. It includes client-observed database round trips and does not measure pure PostgreSQL execution time. Tenant entry overlaps with query time. The employee requests include the intentional Playwright race barrier and should not be compared to ordinary employee-page latency.

Run `python3 qa/timing-summary.py <evidence-dir>` against a fresh `qa/run.py --evidence-dir` invocation. The Nginx access log appends the generated request ID, upstream connection time, upstream header time and upstream status. FPM access entries associate the same ID with a worker PID and request duration. Nuxt and Laravel record arrival and completion with that ID. Laravel records framework boot, tenant entry and restoration, and PostgreSQL query count and duration. No SQL text, credentials, cookies, authorization headers or request bodies are written by the timing hooks.

The previous full run showed TEN-003 stall after login on `/api/organization-scope`, with Nginx 499 and 13.951 seconds upstream. E2E-001 stopped at `/platform/companies`, with Nginx 499 and 43.560 seconds upstream. Those historical logs cannot attribute either wait to a component. The instrumented focused probe did not reproduce either stall. On recurrence, compare the last arrival/completion marker and the upstream connection/header timestamps for the same request ID before attributing the delay or changing application behavior.

### Instrumented macOS Docker Desktop comparison

The first full instrumented run reproduced the connection failure on two different employee calls. Nginx logged HTTP 499 after the browser's existing 15-second request deadline. Both requests show an absent upstream connection time, absent upstream header time, and no corresponding PHP-FPM or Laravel timing entry. The Nginx worker selected the upstream but did not complete the connection before the browser disconnected. Laravel tenant resolution and PostgreSQL never handled those requests.

| Request | Request ID | Nginx elapsed | Upstream connect / header | PHP-FPM / Laravel entry |
| --- | --- | ---: | --- | --- |
| `GET /api/employees/7001` | `8ddcc2cd1ead60e5c00835826f6609ca` | 14.997 s | none / none | none / none |
| `POST /api/employees` | `2c87254d762349d053c285f22d0eceeb` | 14.996 s | none / none | none / none |

The affected path in that run was containerized Nginx to host PHP-FPM through `host.docker.internal`. The direct-loopback candidate removes that forwarding hop from both PHP-FPM and Nuxt connections. The trace establishes where these two stalls occurred. The older failures lack connection timestamps, and the exact reason the old connection failed is still unconfirmed. Browser deadlines, FastCGI read timeout and Nuxt proxy read timeout are unchanged. Short 499s under one second can occur when a browser page closes with background requests still pending. Keep them distinct from test failures and deadline-length aborts.

### Three direct-loopback runs

All three fresh runs used clean commit `73c0ac5eb75736c1abf64f01110f227cd10e7dd1`, PostgreSQL 16.14, PHP 8.5.7 with four FPM workers, and native Nginx 1.31.11. Neither TEN-003 direction nor E2E-001 timed out. Nginx recorded zero HTTP 499 responses lasting five seconds or more across all three suites. The second suite recorded four assertion failures from a rate-limited fixture cleanup. See [HRM-029](release-certification.md#hrm-029-rate-limited-fixture-cleanup).

| Successful route | Samples per run | Nginx p95 by run | Upstream connect p95 by run | Application p95 by run | PostgreSQL query sum p95 by run |
| --- | ---: | --- | --- | --- | --- |
| POST `/api/login` | 78 | 235 / 212 / 280 ms | 1 / 1 / 1 ms | Laravel 234.4 / 210.5 / 267.5 ms | 169 / 171.2 / 181.1 ms |
| GET `/api/organization-scope` | 171 | 165 / 201 / 175 ms | 1 / 1 / 1 ms | Laravel 159.4 / 195.2 / 174.5 ms | 126.8 / 151.6 / 139.9 ms |
| GET `/platform/companies` | 2 | 248 / 276 / 223 ms | under 1 ms in all three | Nuxt 247.2 / 274.7 / 222.3 ms | — |

The result verifies the local mitigation under the observed workloads. The Nginx package and network path both changed, and the historical proxy logs do not contain connect-phase measurements. The exact historical trigger remains unconfirmed. The results provide neither production latency targets nor private storage and staging benchmarks.

## Remediation performance scope

The directory regression verifies representative datasets containing 100, 1,000, 5,000 and 10,000 synthetic employees. The directory uses bounded pages and the manager lookup sends at most 40 matches. The isolated k6 workload in `qa/load` supports a two-user probe and progressive profiles. The full Ubuntu 4-vCPU, 8-GB topology and k6 measurements are pending. Historical proxy timings above apply to the earlier Phase 2 candidate.

### Employee directory and manager lookup

The PostgreSQL 16.14 integration run at `63ec3f15dd6ddfec6487b0a005cf7a3c0826521c` measured actual request handling against a single synthetic company. The directory returned 25 employees and pagination metadata. Manager lookup returned 40 compact options and excluded invalid candidates. Each row is one local observation, including application processing and PostgreSQL round trips.

| Employees | Directory time | Directory bytes | Directory queries | Manager time | Manager bytes | Manager queries |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 100 | 90.64 ms | 24,784 | 7 | 18.11 ms | 2,872 | 2 |
| 1,000 | 69.09 ms | 24,786 | 4 | 21.91 ms | 2,872 | 2 |
| 5,000 | 68.43 ms | 24,787 | 4 | 37.52 ms | 2,872 | 2 |
| 10,000 | 106.38 ms | 24,788 | 4 | 42.70 ms | 2,872 | 2 |

These samples demonstrate bounded responses and query counts for the new endpoint paths. Capacity, tail latency under concurrent traffic, database locks, worker utilization, host memory and private object storage require the isolated staging load rehearsal. The [guarded k6 workload](../../qa/load/README.md) documents its fixture and measurement requirements.
