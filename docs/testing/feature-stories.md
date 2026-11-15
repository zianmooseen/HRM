# Feature testing stories

This is a manual QA and automation backlog for the repository, not an execution report. No story is marked passed. Coverage is broad but cannot prove every possible input or interleaving. Feature groups reference existing tests as starting points, not proof that each story is automated.

## How to execute

1. Use a disposable environment and synthetic data from [local test data](../local-test-data.md). Never reset a real client database to execute this catalogue. Record commit, environment, seed date and company timezone.
2. Create clients A/B with overlapping numeric record IDs and usernames; in A create branches A1/A2, departments D1/D2 and a shared department. Use distinct private filenames and recognizable synthetic values in each client.
3. Prepare platform admin, company admin, HR manager, payroll manager, branch manager, department manager, employee, unlinked employee and custom permission-limited accounts. Inspect actual seeded grants; role names alone do not guarantee a permission. Create missing fixtures explicitly.
4. Every row is a testing story: **Given** its setup, **When** its action is performed, **Then** verify its expected result in UI, API and persisted data where applicable. Verify unauthorized/invalid writes leave rows, balances, files and business state unchanged.
5. Run listed variants separately. Freeze time for boundaries, preserve decimal precision, and coordinate concurrency with a barrier so requests overlap. Use real PostgreSQL for database provisioning and locking checks; mocked connections or SQLite alone do not verify those behaviors.
6. Apply the reusable checks in [cross-feature-matrix.md](cross-feature-matrix.md) to each applicable group. Record N/A with a reason rather than inventing an endpoint. Use browser checks for UI behavior and direct API calls for authorization/validation.
7. Log each result as Not run, Pass, Fail, Blocked or N/A using [execution-log.csv](execution-log.csv). Attach sanitized evidence and the exact dataset/variant. A row with multiple variants passes only when all applicable variants pass.

Priority defaults: **P0** for AUTH, TEN, SCOPE, PAY, WPS, PROOF and all cross-tenant/sensitive-data checks; **P1** for other implemented feature stories; **P2** for FUT until scheduled. Increase priority when a story affects financial correctness or data loss. Automation guidance: API/integration for writes, permissions and calculations; browser E2E for forms, navigation and rendered privacy; operational integration for provisioning, storage and recovery.

## Source and expected-result rules

Use [API contracts](../api-contracts.md), [implementation plan](../implementation-plan.md), [temporary worker workflow](../temporary-workers.md), [client operations](../client-databases.md), actual routes and tests as the current behavior baseline. A route proves an entry point exists, not that every scenario is implemented. If a story names an unsupported workflow or an unspecified rule, mark Blocked and create a linked requirement/defect; do not change expectations merely to match a bug.

Legal examples below are repository/configuration test fixtures, not a claim about current UAE law. Resolve the exact-six-month annual leave discrepancy between API documentation and legal notes before approving that boundary. Business owners must supply approved rule versions and official/provider file specifications for release acceptance. FUT stories are explicitly planned/gap checks; they are not claims of delivered features.

## Feature index

- [AUTH: Authentication and sessions](#auth) — 16 stories.
- [TEN: Client provisioning and database isolation](#ten) — 12 stories.
- [SCOPE: Roles, permissions and organization scope](#scope) — 12 stories.
- [ORG: Company, branch, department and job title setup](#org) — 10 stories.
- [EMP: Employee records and search](#emp) — 12 stories.
- [SERVICE: Contracts, termination, settlement and rehire](#service) — 12 stories.
- [ONB: Onboarding and login account creation](#onb) — 12 stories.
- [ATT: Attendance records](#att) — 10 stories.
- [COR: Attendance corrections](#cor) — 9 stories.
- [LEAVE: Leave requests and decisions](#leave) — 15 stories.
- [BAL: Leave balances and accrual](#bal) — 10 stories.
- [SICK: Sick leave tiers and payroll deductions](#sick) — 14 stories.
- [CAL: Public holidays and leave calendar](#cal) — 11 stories.
- [PAY: Salary components, payroll and payslips](#pay) — 16 stories.
- [COMP: Compliance settings and rule versioning](#comp) — 10 stories.
- [GRAT: Gratuity calculations](#grat) — 9 stories.
- [EMIR: Emiratisation monitoring](#emir) — 11 stories.
- [DOC: Employee documents and file storage](#doc) — 14 stories.
- [GOV: Government profiles and MoHRE establishments](#gov) — 8 stories.
- [WPS: WPS settings, providers, exports and batches](#wps) — 14 stories.
- [PROOF: WPS transfer proofs, verification and deadlines](#proof) — 9 stories.
- [TEMP: Temporary workers and payment ledger](#temp) — 22 stories.
- [SELF: Employee self-service and pay privacy](#self) — 14 stories.
- [BILL: Platform plans, subscriptions and invoices](#bill) — 10 stories.
- [REPORT: Dashboards, reports and audit history](#report) — 14 stories.
- [OPS: Deployment, maintenance and recovery](#ops) — 12 stories.
- [FUT: Planned requirements and implementation-gap stories](#fut) — 8 stories.

<a id="auth"></a>

## AUTH — Authentication and sessions

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/Auth/AuthenticationTest.php`; `backend/tests/Feature/ClientTenancyTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| AUTH-001 | Valid login | An active account and CSRF cookie exist | Submit valid credentials | Authenticated session is established and /me returns the same user and allowed roles/permissions |
| AUTH-002 | Wrong password | A known username exists | Submit an incorrect password | Generic validation error appears; no session or company choices are disclosed |
| AUTH-003 | Unknown account | No matching account exists | Submit credentials | Same generic failure shape as wrong password; no account enumeration |
| AUTH-004 | Required credentials | Login form is open | Submit missing, blank and malformed fields separately | Field errors appear and no authentication occurs |
| AUTH-005 | Shared credentials | Two ready clients share matching credentials | Log in without client_code and select one offered company | Company choices appear only after password verification and selected client owns the resulting session |
| AUTH-006 | Different passwords | Same username exists in two clients with different passwords | Use one client's password | Only the matching account is eligible; other client is not exposed |
| AUTH-007 | Forged company choice | Credential discovery offered client A only | Submit client B as the selection | No session for client B is created |
| AUTH-008 | Paused client | A client is paused or its account is inactive | Attempt discovery and direct client-code login | Account is unavailable and cannot obtain an HR session |
| AUTH-009 | Unavailable database | An indexed client database cannot be reached | Attempt discovery | Generic 503 is returned without guessing a client or leaking connection details |
| AUTH-010 | Login throttling | Repeated failed discovery requests occur | Cross configured rate limit | 429 is returned; client identity participates in rate-limit keys |
| AUTH-011 | Logout | A user has an authenticated session | Log out then call /me and revisit a protected page | Session no longer authorizes requests and UI returns to sign-in |
| AUTH-012 | Session fixation | A browser has a pre-login session identifier | Authenticate successfully | Session identifier rotates and old unauthenticated identifier cannot authorize access |
| AUTH-013 | Expired session | Session expires while an edit form is open | Submit the form | Authentication error is handled without saving or losing the visible error context |
| AUTH-014 | CSRF enforcement | Browser cookie authentication is active | Submit a write without a valid CSRF token | State-changing request is rejected without side effects |
| AUTH-015 | Client switching attack | A user is logged into client A | Send client_code or scope_company_id for client B | Server-side session retains A; B data cannot be read or changed |
| AUTH-016 | Platform versus tenant | A tenant-local account has a super_admin role | Call /api/platform endpoints | Platform access is denied despite local role name |

<a id="ten"></a>

## TEN — Client provisioning and database isolation

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/ClientTenancyTest.php`; `backend/tests/Feature/PlatformSchemaTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| TEN-001 | Create client | Platform admin and database provisioner are available | Create a client with valid fields | One client registry entry, isolated database and initial admin are created without demo HR data |
| TEN-002 | Automatic code | Client code is omitted or blank | Create clients with repeated names and non-Latin names | Unique valid references fit storage limits and identify the correct databases |
| TEN-003 | Duplicate code | An existing client code is registered | Submit it again | Validation rejects it and no extra database or partial company appears |
| TEN-004 | Provision failure | Database creation or migrations fail | Create a client | Failure is recorded safely; connection returns to central context and no ready client is advertised |
| TEN-005 | Retry provisioning | A client setup failed midway | Retry its setup twice | Same intended database is repaired without duplicate companies, users or registry rows |
| TEN-006 | Database identity mismatch | A registry points to a database with another client identity | Attempt login and support access | Access fails closed and no foreign HR data is returned |
| TEN-007 | Same numeric IDs | Clients A and B contain employees with identical IDs | Read and update ID through each client session | Each operation affects only its own database |
| TEN-008 | Request context reset | One worker handles A then B then platform requests | Run the requests consecutively and after an exception | Connections and scope never persist across requests |
| TEN-009 | Platform support | Platform admin selects a provisioned client | Read and update one employee | Only selected client changes; audit identifies support actor and target |
| TEN-010 | Pause and resume | An authenticated client is put into maintenance | Call HR APIs then resume client | Maintenance revokes existing sessions and a new login is required after resume |
| TEN-011 | Single-client restore | A disposable backup and two clients exist | Restore only A through documented maintenance workflow | A is restored and old A sessions are revoked; B and central billing remain unchanged |
| TEN-012 | Lookup reindex | Account username or status changed and lookup is stale | Reindex then attempt old and new credentials | Only current active account can authenticate; lookup stores no plaintext passwords or identifiers |

<a id="scope"></a>

## SCOPE — Roles, permissions and organization scope

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/OrganizationScopeTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| SCOPE-001 | Company scope | Company admin belongs to A | List organization choices and request B directly | Only authorized choices appear and B cannot be selected |
| SCOPE-002 | Branch scope | Manager has branch A access | List, read and mutate branch B records | All operations deny B including nested records and totals |
| SCOPE-003 | Department scope | Manager has department A scope | Request employees in department B | Only authorized department resources are available |
| SCOPE-004 | Self scope | Employee is linked to one profile | Change employee_id in list and write requests | Only own supported records are accessible |
| SCOPE-005 | Independent permissions | User has view but no create/update/delete permission | Try each write via API | Each unauthorized action fails even when UI is bypassed |
| SCOPE-006 | Salary privacy | HR user lacks employees.view_salary | Inspect employee lists, details, exports and audit snapshots | Salary fields are absent or redacted throughout |
| SCOPE-007 | Multiple roles | User has several scoped role assignments | Exercise each granted permission inside and outside its scope | Permission does not gain a wider scope merely because another role exists |
| SCOPE-008 | Invalid scope | Scope ID is malformed, nonexistent or foreign | Supply each variant separately | Validation/authorization fails without falling back to wider data |
| SCOPE-009 | Selected branch writes | Authorized admin selects branch A | Create a resource with no branch and then explicit B | Defaults follow documented A scope; conflicting B is rejected |
| SCOPE-010 | Shared department | A department has no branch and another belongs to B | List departments while viewing A | Company-wide department is visible and B-only department is excluded |
| SCOPE-011 | Whole-company operations | Admin is viewing one branch | Attempt company payroll run or complete WPS download | Partial view cannot trigger company-wide processing or leak a complete file |
| SCOPE-012 | Permission refresh | A permission is revoked during an active session | Call its API and refresh navigation | Backend denies access and UI reflects updated permissions on refresh |

<a id="org"></a>

## ORG — Company, branch, department and job title setup

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/OrganizationScopeTest.php`; `docs/api-contracts.md`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| ORG-001 | Company summary | Authorized company admin is signed in | Open company settings | Current company details and read-only summary render |
| ORG-002 | Company edit | Valid company details exist | Update legal name, timezone and currency | Allowed values persist and company setting change is audited |
| ORG-003 | Invalid company values | Company editor is open | Submit invalid currency, timezone or malformed contact values | Field errors appear and existing settings remain intact |
| ORG-004 | Create branch | Company admin can manage settings | Create a branch with valid code and address | Branch appears only in current company and authorized branch choices |
| ORG-005 | Duplicate branch | A branch code exists in a company | Create the same code in that company | Duplicate is rejected without overwriting the original |
| ORG-006 | Foreign manager | A manager employee belongs to B | Assign that manager to A's branch or department | Relationship is rejected server-side |
| ORG-007 | Department lifecycle | Authorized admin and a branch exist | Create, edit and delete an unused department | Lists and dropdowns update and mutations are audited |
| ORG-008 | Job title lifecycle | Authorized admin is present | Create, rename and delete an unused job title | Authorized lists reflect changes without cross-company effects |
| ORG-009 | Referenced organization row | Employees reference a branch, department or title | Attempt deletion | Referential behavior is explicit and leaves no orphaned or silently reassigned employee |
| ORG-010 | Cancel editor | A settings form contains unsaved changes | Cancel then reopen | No write occurred; summary still shows persisted values |

<a id="emp"></a>

## EMP — Employee records and search

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/EmployeeManagementTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| EMP-001 | Create draft | HR has employee-create permission | Create a valid profile without a login account | Draft employee is stored with nullable user_id and creation audit |
| EMP-002 | Employee full lifecycle | Authorized HR and a valid employee exist | Read, edit and delete through supported actions | Responses and list state match stored changes and audit records |
| EMP-003 | Required fields | Employee create page is open | Omit each required field separately | Specific validation appears and no partial employee is stored |
| EMP-004 | Duplicate employee code | An employee code exists in the same company | Create another using that code | Uniqueness validation rejects the duplicate |
| EMP-005 | Tenant foreign keys | Branch, department, title or manager belongs to B | Use each in an A employee payload | Every foreign relationship is rejected |
| EMP-006 | Manager hierarchy | An employee is eligible as a manager | Attempt self-management and a reporting cycle | No invalid hierarchy is silently accepted; unsupported cycle prevention is logged as a gap |
| EMP-007 | Salary changes | Authorized payroll user and an existing salary exist | Change basic salary | New value persists and audit captures authorized change without leaking it to other users |
| EMP-008 | Salary tampering | User lacks salary update authority | Add salary fields to an otherwise allowed edit | Unauthorized salary mutation is blocked |
| EMP-009 | Invalid employment dates | Employee form is open | Submit end before start and probation before hire separately | Invalid chronology is rejected or recorded as a requirement gap |
| EMP-010 | Search and filters | Employees span statuses, branches and expiring contracts | Combine supported search/status/expiry filters | Matching scoped rows and pagination totals agree |
| EMP-011 | Employee detail deep link | An employee was deleted or is out of scope | Open its direct URL | Safe unavailable/forbidden state appears with no cached private details |
| EMP-012 | Unicode and long names | Names contain Arabic, apostrophes and maximum-length text | Save then search and render profile | Valid text round-trips without corruption or script execution; over-limit text is rejected |

<a id="service"></a>

## SERVICE — Contracts, termination, settlement and rehire

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/EmployeeManagementTest.php`; `backend/tests/Feature/ComplianceGratuityTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| SERVICE-001 | Extend contract | An active employee has a current contract | Extend with valid later end date and reason | Contract/service history records the extension without replacing prior history |
| SERVICE-002 | Invalid extension | A current contract exists | Extend to an earlier date or omit required reason | No invalid extension is persisted |
| SERVICE-003 | Expiry window | Contracts expire before, on and after the configured window | Filter expiring contracts | Boundary inclusions match the filter definition and terminated records are handled consistently |
| SERVICE-004 | Terminate employee | Authorized HR and an active employee exist | Submit a valid last working date and settlement inputs | Termination and calculation snapshot persist with correct lifecycle change and audit |
| SERVICE-005 | Repeated termination | An employee already has a termination | Submit another termination for the same service period | No duplicate payable settlement is created |
| SERVICE-006 | Invalid termination dates | Employee hire date is known | Terminate before service start | Validation fails and employee remains unchanged |
| SERVICE-007 | Direct settlement paid | An unpaid final settlement exists | Authorized user marks it paid twice | Settlement changes once; duplicate action cannot duplicate payment or audit business effect |
| SERVICE-008 | Payroll settlement | An unpaid termination belongs in a payroll period | Run then approve payroll | Final settlement is included once and paid state follows documented approval behavior |
| SERVICE-009 | Rehire | A terminated employee has completed prior service | Rehire with valid new contract | New active service period is created and prior termination/history remain available |
| SERVICE-010 | Rehire gratuity basis | Employee has old and new service periods | Calculate gratuity during the new period | Only applicable active service is used according to configured rules |
| SERVICE-011 | Post-termination attendance | Last working day is known | Record attendance on that day and the next | Last day is allowed where documented; later attendance is rejected |
| SERVICE-012 | Post-termination leave | Last working day is known | Request leave ending after termination | Request is rejected and balance is unchanged |

<a id="onb"></a>

## ONB — Onboarding and login account creation

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/OnboardingWorkflowTest.php`; `backend/tests/Feature/EmployeeSelfServiceTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| ONB-001 | Create template | HR can manage onboarding | Create template with ordered task types and due offsets | Template and tasks persist in company with correct order and audit |
| ONB-002 | Invalid template | Template form is open | Submit missing task titles, invalid types and invalid offsets | Invalid fields are rejected without partial template tasks |
| ONB-003 | Start onboarding | A draft employee and template exist | Start onboarding | One case and generated tasks exist and employee becomes onboarding |
| ONB-004 | Foreign template | Template belongs to client/company B | Start employee A with B template | No case or tasks are created |
| ONB-005 | Repeated start | Employee already has an open case | Start onboarding again | No duplicate active workflow or duplicated tasks are created |
| ONB-006 | Task states | Case has pending tasks | Move task through supported states | Status, actor and completion timestamp match each supported transition |
| ONB-007 | Required tasks | A required task remains pending or blocked | Complete onboarding | Completion is rejected and employee is not activated |
| ONB-008 | Skipped required task | All required tasks are completed or explicitly skipped | Complete onboarding | Current API contract allows completion and employee becomes active; skip actor remains traceable |
| ONB-009 | Complete once | All required tasks satisfy completion rules | Complete case twice | First completion activates employee; second does not duplicate side effects |
| ONB-010 | Create employee login | Employee has no user account | Authorized admin creates login | One user is linked with self-scoped employee role and correct company |
| ONB-011 | Duplicate account link | Employee already has a user or login is already taken | Create account again | Duplicate is rejected without replacing credentials or linking another person's account |
| ONB-012 | Historical template integrity | A case has generated tasks | Create a different template after start | Existing task content and completion history remain stable |

<a id="att"></a>

## ATT — Attendance records

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/AttendanceManagementTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| ATT-001 | Record attendance | Active employee and authorized HR exist | Save check-in, check-out, break, status and source | One dated record persists and audit identifies creator |
| ATT-002 | Duplicate day | Employee already has a record for a date | Create another for the same date | Duplicate is rejected and original remains unchanged |
| ATT-003 | Edit attendance | An existing record and update permission exist | Change times and notes | New values persist and before/after audit is available |
| ATT-004 | Delete attendance | An existing record and delete permission exist | Delete it | Record disappears through supported deletion behavior and audit remains |
| ATT-005 | Invalid time interval | Attendance form is open | Submit checkout before check-in without supported overnight semantics | Invalid interval is rejected; overnight policy ambiguity is raised for review |
| ATT-006 | Invalid break | Known elapsed interval exists | Submit negative break or break exceeding elapsed interval | Invalid duration is rejected without negative work time |
| ATT-007 | Partial punch | Employee has only check-in information | Submit allowed partial attendance | Supported pending/partial state renders; no fabricated checkout appears |
| ATT-008 | Inactive employee | Employee is draft, onboarding or suspended | Attempt attendance entry for each state | Configured eligibility is enforced; undefined states are logged for product review |
| ATT-009 | Date filters | Records span month/year edges | Filter exact day and inclusive date range | Only matching scoped dates appear with correct totals |
| ATT-010 | Source tampering | Manual attendance API is used | Supply unsupported source or forged import metadata | Only supported validated source values persist |

<a id="cor"></a>

## COR — Attendance corrections

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/AttendanceCorrectionWorkflowTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| COR-001 | Submit correction | Employee has a wrong attendance record | Submit own correction with reason | Pending request appears and original attendance remains unchanged |
| COR-002 | Missing punch correction | Employee has no record that day | Submit correction and approve as authorized manager | Approval creates exactly one attendance record |
| COR-003 | Approve correction | Pending request and original attendance exist | Authorized manager approves | Attendance changes once and request plus application are audited |
| COR-004 | Reject correction | Pending request exists | Reject with required reason | Attendance is unchanged and rejection actor/reason are visible to authorized users |
| COR-005 | Foreign employee | Employee is signed in | Submit correction for a colleague | Request is denied regardless of submitted employee_id |
| COR-006 | Repeated decision | Correction already approved or rejected | Approve/reject it again | No second mutation or conflicting terminal status occurs |
| COR-007 | Concurrent decisions | Two managers load one pending correction | Approve and reject concurrently | Exactly one terminal decision wins and attendance matches that decision |
| COR-008 | Changed source record | Attendance changes after correction was submitted | Approve stale correction | Conflict is surfaced or documented policy applied; silent unreviewed overwrite is a defect |
| COR-009 | Invalid proposed times | Correction form is open | Submit malformed dates, intervals or break values | Validation prevents creation/application of invalid attendance |

<a id="leave"></a>

## LEAVE — Leave requests and decisions

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/LeaveManagementTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| LEAVE-001 | Request annual leave | Employee has sufficient balance and active eligibility | Submit valid annual leave | Pending request and pending balance agree with calculated chargeable days |
| LEAVE-002 | Single day | Start and end are the same valid date | Preview then submit leave | Inclusive day count is one unless excluded by configured policy |
| LEAVE-003 | Invalid dates | Leave form is open | Submit end before start, invalid date and missing endpoints | 422 field errors and no balance mutation |
| LEAVE-004 | Overlap | Existing pending or approved leave overlaps requested range | Submit overlapping leave | Configured overlap rule prevents duplicate entitlement usage; any missing rule is a gap |
| LEAVE-005 | Approve leave | Pending request has enough balance | Authorized approver approves | Status, approver/time, balance movement and audit agree |
| LEAVE-006 | Reject leave | Pending request reserves balance | Reject with reason | Pending days are released once and reason/history persist |
| LEAVE-007 | Insufficient balance | Balance is less than chargeable days | Approve a pending request | Approval fails atomically without negative balance or partial calculation items |
| LEAVE-008 | Repeated approval | Request is approved | Approve again | Used balance and calculation items are not duplicated |
| LEAVE-009 | Concurrent approvals | Two requests compete for the same remaining balance | Approve simultaneously | Combined approved usage cannot exceed allowed balance |
| LEAVE-010 | Foreign type or document | Request uses another company's leave type or another employee's certificate | Submit request | Invalid references are rejected without document disclosure |
| LEAVE-011 | Approval history | Pending request exists | Approve with a note then view detail | Authorized detail displays note, actor, time and correct status history |
| LEAVE-012 | No approval permission | Employee can submit requests | Call approve and reject endpoints directly | Both are denied and request remains pending |
| LEAVE-013 | Non-annual leave types | Company exposes maternity, parental, bereavement, Hajj, study or unpaid types | Submit each available type with its eligibility/document inputs | Available implemented rules apply; absent type-specific rules are tracked as coverage gaps |
| LEAVE-014 | Year crossing | Leave runs across December and January | Preview, submit and approve | Year attribution and balance usage follow explicit policy; unresolved allocation is blocked for product review |
| LEAVE-015 | Preview parity | A day-count preview and policies are stable | Submit exactly the previewed dates/type | Stored totals match server preview and client cannot override totals |

<a id="bal"></a>

## BAL — Leave balances and accrual

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/LeaveManagementTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| BAL-001 | Configure balance | Authorized HR and leave type exist | Save opening, accrued, carried, adjusted and encashed days | Closing balance follows documented formula and change is audited |
| BAL-002 | Balance tampering | Employee has self access only | Attempt manual balance write or annual accrual | Administrative mutation is denied |
| BAL-003 | Under six months | Accrual date is before six completed months | Run annual accrual | Current repository default awards zero days |
| BAL-004 | Six-month boundary | Employees are one day before, on and after six completed months | Run accrual at frozen dates | Results are compared with explicit repository rule; exact-six-month wording conflict is flagged for legal/product review |
| BAL-005 | First-year boundary | Employees have 11 and 12 completed months | Run accrual | Current defaults give 2 days per completed month below 12 and 30 at 12 months |
| BAL-006 | Repeat accrual | Accrual already ran for same employee/year/date | Run again | Entitlement is recalculated/idempotent rather than added twice |
| BAL-007 | Termination cap | Employee was terminated before requested accrual date | Run accrual | Service accrual stops at contract/termination end as documented |
| BAL-008 | Carry-forward boundary | A configured carry limit and remaining balance exist | Roll or calculate next year's entitlement | No unauthorized loss or duplication; unavailable rollover workflow is marked gap |
| BAL-009 | Adjustment authorization | HR makes a positive or negative authorized adjustment | Save and review audit | Balance and reason reconcile without rewriting approved leave usage |
| BAL-010 | Invalid year and numbers | Balance editor is open | Send invalid year, nonnumeric and excessive precision values | Validation rejects unsupported values and existing balance remains |

<a id="sick"></a>

## SICK — Sick leave tiers and payroll deductions

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/SickLeavePayCalculationTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| SICK-001 | Full-pay tier | No prior sick leave and wage AED 300/day | Calculate 15 days | 15 full-pay days produce AED 4500 gross and zero deduction |
| SICK-002 | Cross full to half | 10 prior used days and wage AED 300/day | Calculate 20 new days | 5 full-pay plus 15 half-pay days produce AED 3750 gross and AED 2250 deduction |
| SICK-003 | Half-pay boundary | 15 days already used | Calculate 30 days at AED 300/day | 30 half-pay days produce AED 4500 gross and AED 4500 deduction |
| SICK-004 | Unpaid boundary | 45 days already used | Calculate 45 days at AED 300/day | 45 unpaid days produce zero gross and AED 13500 deduction |
| SICK-005 | Annual ceiling | 90 sick days already used | Request an additional day | Configured entitlement limit is enforced; no extra statutory paid entitlement is invented |
| SICK-006 | Tier off-by-one | Used days are 14, 15, 44, 45, 89 and 90 | Calculate one new day for each fixture | Each result belongs to correct full, half, unpaid or exhausted boundary |
| SICK-007 | Probation | Employee is still in probation | Approve documented sick leave | Current default produces unpaid treatment without full/half-pay leakage |
| SICK-008 | Probation end | Requests fall just before, on and after probation end | Calculate each with frozen dates | Eligibility boundary follows configured rule; crossing-period ambiguity is tracked |
| SICK-009 | Medical certificate | Rule requires documentation | Approve without certificate then with valid own certificate | Missing evidence is rejected; valid evidence allows calculation |
| SICK-010 | Divisor selection | Salary and month length are fixed | Calculate using calendar_30, actual_calendar_days and working_days | Daily wage uses selected supported divisor and snapshot records basis |
| SICK-011 | Prior usage statuses | Previous requests include pending, rejected and approved sick leave | Calculate new approved request | Only usage defined by policy counts; rejected requests cannot consume approved entitlement |
| SICK-012 | Rule snapshot | Approved sick leave has saved calculation items | Change future rule defaults | Existing items retain original tiers, wage basis and rule version |
| SICK-013 | Work injury | Request is marked work-injury-related in a supported workflow | Calculate sick entitlement | Separate injury handling is applied if implemented; missing injury model is recorded as gap |
| SICK-014 | Rounding | Daily wage has more than two decimal digits | Calculate mixed tiers and compare payroll totals | Documented rounding reconciles line totals and does not double-deduct monthly salary |

<a id="cal"></a>

## CAL — Public holidays and leave calendar

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/PublicHolidayManagementTest.php`; `backend/tests/Feature/LeaveCalendarTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| CAL-001 | Holiday CRUD | Company admin can manage holidays | Create, edit and delete a holiday | Company holiday list changes with audit and no cross-company mutation |
| CAL-002 | Duplicate holiday | Same name/date already exists | Create it again | Duplicate is rejected |
| CAL-003 | Import holidays | Import includes new and existing holiday rows | Import then repeat import | New rows are added once and duplicates are reported/skipped |
| CAL-004 | Malformed import | Import contains invalid dates or malformed rows | Submit import | Errors are reported explicitly and partial/atomic behavior is recorded |
| CAL-005 | Holiday treatment | Annual leave includes a configured holiday | Preview with each supported holiday-counting setting | Chargeable days follow selected policy; absence calendar still shows inclusive absence |
| CAL-006 | Approved-only calendar | Month contains pending, rejected and approved requests | Open calendar | Only approved overlapping requests appear |
| CAL-007 | Cross-month range | Approved leave begins before month and ends inside/after it | Open each affected month | Employee appears on each inclusive visible absence date without duplication |
| CAL-008 | Leap month | Approved leave includes 29 February in a leap year | Open February calendar | Leap day displays correctly and impossible non-leap dates are rejected |
| CAL-009 | Calendar privacy | Employee can view company leave calendar | Inspect JSON and daily popovers | Only documented safe identifiers/names/dates appear; no reasons, type, medical or pay fields |
| CAL-010 | Calendar validation | Month is missing, malformed or outside supported years | Call calendar API | 422 is returned rather than defaulting to an unintended month |
| CAL-011 | Crowded day | Many employees are absent on one date | View desktop and narrow mobile calendar | Day list scrolls independently and all names remain reachable |

<a id="pay"></a>

## PAY — Salary components, payroll and payslips

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/PayrollFoundationTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| PAY-001 | Create component | Payroll manager has permission | Create valid earning and deduction components | Components persist with correct type and company scope |
| PAY-002 | Assign component | Employee and component belong to same company | Assign amount and effective dates | Assignment appears on authorized employee payroll view |
| PAY-003 | Invalid component | Component request has invalid type, negative unsupported value or foreign employee | Save each invalid variant | Validation/authorization rejects without partial salary assignment |
| PAY-004 | Create period | Payroll manager provides valid dates and pay date | Create payroll period | Draft period appears with correct company and currency context |
| PAY-005 | Invalid period | Dates are reversed or period is duplicate/overlapping | Create period | Supported conflict policy prevents unintended duplicate payroll; missing overlap policy is flagged |
| PAY-006 | Run payroll | Eligible active employees and salary components exist | Run draft payroll | Payslips and line items reconcile gross, deductions and net salary |
| PAY-007 | Draft exclusion | Company includes draft and onboarding employees | Run payroll | Draft employees receive no payroll; other lifecycle eligibility follows explicit configuration |
| PAY-008 | Leave deductions | Approved mixed-tier sick leave applies in period | Run payroll | Leave deduction appears once and matches stored calculation items |
| PAY-009 | Effective-dated salary | A salary component starts/ends around period boundary | Run payroll on each boundary fixture | Only applicable components are included according to documented proration policy |
| PAY-010 | Rerun unapproved payroll | Calculated period remains unapproved | Run again | Documented rerun behavior creates no duplicate payslips or deductions |
| PAY-011 | Approve payroll | Period is calculated and totals reconcile | Authorized approver approves | Period and released statements enter correct approved states and audit is stored |
| PAY-012 | Approved immutability | Payroll period is approved | Attempt rerun or financial mutation | Approved payroll cannot be silently recalculated |
| PAY-013 | Concurrent run | Two requests run the same draft period | Submit simultaneously | At most one consistent payroll result is committed |
| PAY-014 | Atomic calculation failure | One eligible employee has invalid calculation data | Run payroll | Failure leaves no falsely completed period or partially released payslips |
| PAY-015 | Negative net | Deductions exceed earnings | Run payroll | Explicit product policy blocks or handles negative net; unsupported behavior is logged |
| PAY-016 | Settlement duplication | Termination was paid directly or already included elsewhere | Run another payroll | Settlement is not paid a second time |

<a id="comp"></a>

## COMP — Compliance settings and rule versioning

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/ComplianceGratuityTest.php`; `docs/uae-labor-law-notes.md`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| COMP-001 | Read rules | Authorized admin opens compliance settings | View rule set and sources | Version, effective dates and configured values are visible |
| COMP-002 | Save compliant setting | Company policy meets configured minimum | Save compliance/payroll/leave settings | Values persist with actor and before/after audit |
| COMP-003 | Below minimum | Configured entitlement is below active legal rule value | Save through API | Backend rejects regardless of frontend checks |
| COMP-004 | More generous policy | Requested entitlement exceeds configured minimum | Save then calculate | Allowed generosity persists and applicable calculations use it |
| COMP-005 | Invalid divisor | Payroll policy request uses unknown divisor | Save | Validation rejects without changing existing calculation basis |
| COMP-006 | Effective boundary | Two rule versions meet at an effective-date boundary | Calculate before/on/after boundary | Exactly applicable version is selected and captured in snapshot |
| COMP-007 | No active rule | No rule covers calculation date | Calculate compliance result | Missing configuration is explicit; no fabricated legal result is certified |
| COMP-008 | Overlapping rule versions | Two active rule sets cover same date | Calculate | Ambiguity is surfaced or resolved by documented deterministic policy |
| COMP-009 | Historical reproducibility | Existing approved calculation has rule snapshot | Change settings and view old calculation | Historical result and snapshot remain unchanged |
| COMP-010 | Permission restriction | User has read-only or unrelated HR permission | Submit compliance setting changes | Write is denied and no audit claims successful mutation |

<a id="grat"></a>

## GRAT — Gratuity calculations

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/ComplianceGratuityTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| GRAT-001 | Under one year | Employee has less than one year of eligible service | Calculate gratuity | Current default result is zero |
| GRAT-002 | One-year boundary | Service is one day below, on and above one year | Calculate all fixtures | Eligibility boundary matches configured service rule |
| GRAT-003 | First five years | Rule fixture sets 21 basic-wage days/year and 30-day divisor; salary AED 3000 | Calculate exactly 3 years | Expected fixture result is AED 6300 before other adjustments |
| GRAT-004 | Beyond five years | Rule fixture sets 21 days for first five years and 30 thereafter; salary AED 3000 | Calculate exactly 6 years | Expected fixture result is AED 13500 before other adjustments |
| GRAT-005 | Partial service | Eligible service includes a partial year | Calculate with frozen dates | Configured proration and rounding are reproducible in snapshot |
| GRAT-006 | Basic versus full salary | Employee has allowances in addition to basic salary | Calculate gratuity | Configured basic-salary basis excludes unrelated allowances |
| GRAT-007 | Cap | Fixture has long service reaching configured cap | Calculate below/on/above cap | Configured cap is applied exactly and recorded |
| GRAT-008 | Invalid wage/date | Salary is invalid or end precedes start | Calculate | Validation fails without storing a misleading settlement |
| GRAT-009 | Nonstandard eligibility | Employee has unsupported contract/employment category | Calculate | Unsupported eligibility is explicit and requires review instead of assuming the standard fixture |

<a id="emir"></a>

## EMIR — Emiratisation monitoring

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/EmiratisationComplianceTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| EMIR-001 | Not applicable | Company is not marked applicable | Calculate monitoring | Status is not_applicable without fabricated contribution |
| EMIR-002 | Large employer | Applicable company and dated rule exist | Calculate skilled UAE citizen requirement | Counts, required citizens and missing count match configured rule |
| EMIR-003 | Headcount threshold | Fixtures have 19, 20, 49, 50 and 51 active workers | Calculate each | Correct configured category/sector applicability is used |
| EMIR-004 | Skilled eligibility | Records include skilled/unskilled citizens and noncitizens | Calculate large-company result | Only eligible active skilled citizens satisfy skilled requirement |
| EMIR-005 | Selected sector | 20–49 category includes one configured sector | Calculate matching and nonmatching companies | Sector-specific applicability is respected |
| EMIR-006 | Ceiling behavior | Required percentage yields fractional people | Calculate requirement | Configured whole-person rounding is applied consistently |
| EMIR-007 | Contribution | Configured rule has known missing count and contribution frequency | Calculate exposure | Amount equals configured missing-count/frequency basis and is labelled an estimate |
| EMIR-008 | Period boundary | Annual/semiannual targets differ | Calculate before/on/after effective dates | Period-appropriate rule and version are used |
| EMIR-009 | Snapshot | Authorized admin requests a snapshot | Save then change headcount | Saved snapshot remains historical and current preview may differ |
| EMIR-010 | Branch viewing | Admin selects a branch | View company compliance monitoring | Company obligation is not incorrectly recomputed as a branch obligation |
| EMIR-011 | Manual review | Automated result conflicts with official records | Use manual needs_review override if supported | Override and reason are audited; absent override workflow is recorded as gap |

<a id="doc"></a>

## DOC — Employee documents and file storage

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/DocumentManagementTest.php`; `backend/tests/Feature/EmployeeMenuViewsTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| DOC-001 | Upload document | Authorized user has a valid employee and allowed file | Upload with type and expiry metadata | Metadata and private file persist and upload is audited |
| DOC-002 | Image preview | Stored document is a supported image | Open preview | Authorized image bytes and correct content type render |
| DOC-003 | PDF download | Stored document is a valid PDF | Download | Downloaded bytes match fixture and authorized filename is safe |
| DOC-004 | Disallowed file | File extension and actual MIME differ or type is forbidden | Upload | Server rejects unsafe/unsupported content rather than trusting extension |
| DOC-005 | Size boundary | Configured upload maximum is known | Upload just below, exactly at and above limit | Allowed boundary files work and oversized file is rejected clearly |
| DOC-006 | Path traversal | Filename includes traversal or control characters | Upload and request download | Storage stays within private tenant path and response headers remain safe |
| DOC-007 | Foreign document | A user knows another tenant's document ID/path | Preview, download and delete it | All access is denied without existence/private-path disclosure |
| DOC-008 | Self documents | Employee has a linked profile | List and upload own document then change employee_id | Own supported workflow succeeds and colleague selection is denied |
| DOC-009 | Unlinked employee | Employee-only user has no linked profile | List personal documents | Fails closed rather than listing company files |
| DOC-010 | Delete document | Authorized document-delete user exists | Delete then request file again | Supported deletion removes access and retains audit without exposing old public URL |
| DOC-011 | Storage failure | Private disk/S3 is unavailable during upload | Upload a document | No success or dangling usable metadata is reported; failure is recoverable |
| DOC-012 | Expiry | Documents expire yesterday, today and at warning-window end | View expiry filters/dashboard | Company-local boundary and warning definitions produce consistent results |
| DOC-013 | Identification filter | Employee has passport, visa, labour card, Emirates ID and unrelated file | Open Identification Documents | Only own supported identification types appear |
| DOC-014 | Filename rendering | Filename contains Arabic, HTML and duplicate names | Upload then display/list/download | Text is escaped and duplicates cannot overwrite another private file |

<a id="gov"></a>

## GOV — Government profiles and MoHRE establishments

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/MohreWpsComplianceTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| GOV-001 | Government profile | Authorized HR and own-company employee exist | Save permitted government identifiers | Authorized reads work and sensitive stored identifiers are encrypted |
| GOV-002 | Unauthorized government access | User lacks government-profile authority | Read or update profile directly | Access is denied and identifiers never appear in generic responses |
| GOV-003 | Foreign establishment | Employee belongs to A and establishment belongs to B | Associate them | Cross-company relationship is rejected |
| GOV-004 | Create establishment | Company admin has valid establishment details | Create and update a MoHRE establishment | Validated values persist in correct company with audit |
| GOV-005 | Delete referenced establishment | WPS or employees reference establishment | Attempt delete | Explicit referential policy prevents orphaning compliance data |
| GOV-006 | IBAN normalization | Valid UAE IBAN includes spaces/lowercase | Save government/bank details | Canonical normalized value passes checksum and is encrypted |
| GOV-007 | IBAN validation | IBAN has invalid country, length or checksum | Submit each variant | Specific safe validation appears and old bank data remains intact |
| GOV-008 | Legacy bank encryption | Legacy plaintext IBAN exists in disposable fixture | Run documented readiness path | Legacy field is encrypted as implemented and no plaintext leaks into dashboard |

<a id="wps"></a>

## WPS — WPS settings, providers, exports and batches

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/WpsPayrollComplianceTest.php`; `backend/tests/Feature/MohreWpsComplianceTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| WPS-001 | Provider management | Platform admin exists | Create and update provider configuration | Provider catalog changes centrally with correct validation |
| WPS-002 | Tenant provider restriction | Tenant admin exists | Attempt platform provider writes | Platform authorization denies changes |
| WPS-003 | Company WPS settings | Valid provider and establishment exist | Save company WPS configuration | Settings refer only to authorized compatible records |
| WPS-004 | Generate approved batch | Payroll and slips are approved with valid bank data | Generate WPS export | Batch and file reconcile employee count and salary totals |
| WPS-005 | Unapproved payroll | Payroll is draft or calculated only | Generate WPS export | Export is rejected without a usable bank file |
| WPS-006 | Missing bank data | One included employee lacks required bank fields | Generate batch | Readiness errors identify authorized missing inputs and no incomplete success is claimed |
| WPS-007 | Invalid bank data | Included employee has invalid UAE IBAN | Generate batch | Export is blocked until bank validation passes |
| WPS-008 | Batch download | Authorized company-wide exporter has a generated batch | Download file | Bytes, control totals and formatting match selected provider specification fixture |
| WPS-009 | Branch restriction | Admin is viewing one branch of a company batch | List batch details then download full file | Nested totals respect scope and complete file cannot leak other branches |
| WPS-010 | Status transitions | A batch has a known lifecycle status | Apply each documented allowed transition | Only valid transitions persist and audit captures actor/reason |
| WPS-011 | Invalid transition | Batch has terminal or incompatible state | Submit unsupported transition or reasonless override | Rejected without changing state |
| WPS-012 | Repeat generation | A batch already exists for payroll | Generate again and submit simultaneous generation | Documented version/idempotency rule prevents ambiguous duplicate exports |
| WPS-013 | Export injection | Names/references include separators, quotes and newlines | Generate provider file | Values cannot corrupt file records or control totals |
| WPS-014 | Readiness recovery | Bank/configuration errors blocked export | Correct errors then regenerate | Readiness clears and corrected export is traceable to its source payroll |

<a id="proof"></a>

## PROOF — WPS transfer proofs, verification and deadlines

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/MohreWpsComplianceTest.php`; `backend/tests/Feature/WpsDeadlineMonitorTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| PROOF-001 | Upload proof | Authorized batch and supported proof file exist | Upload transfer evidence | Private proof metadata/file links to correct batch and audit records upload |
| PROOF-002 | Verify proof | An uploaded unverified proof exists | Authorized verifier accepts it | Verification actor/time and batch implications follow documented workflow |
| PROOF-003 | Reject proof | Proof is invalid or mismatched | Use supported rejection workflow with reason | Rejection is traceable and cannot falsely certify payment |
| PROOF-004 | Foreign proof | User knows proof ID from B | Download or verify from A | Denied without returning bytes or changing proof |
| PROOF-005 | Duplicate verification | Proof is already verified | Verify again concurrently | No duplicate completion/payment business effect occurs |
| PROOF-006 | Deadline escalation | Batch crosses configured reminder/deadline thresholds | Run deadline monitor at frozen times | Expected alerts escalate once with correct company/batch association |
| PROOF-007 | Deadline resolution | Open deadline alert exists and batch becomes compliant | Run monitor again | Alert resolves without deleting its history |
| PROOF-008 | Monitor retry | Scheduler runs monitor twice for the same instant | Repeat command | No duplicate active alerts or duplicated notifications |
| PROOF-009 | Platform risk | Several clients have differing WPS risks | Open platform risk view and company filter | Only platform-authorized aggregate/detail data appears with correct company attribution |

<a id="temp"></a>

## TEMP — Temporary workers and payment ledger

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/TemporaryWorkerTest.php`; `docs/temporary-workers.md`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| TEMP-001 | Simple profile | Company admin can manage temporary workers | Create daily worker | No employee, user, onboarding case, payslip or recurring payroll is created |
| TEMP-002 | Daily work | Daily rate is AED 120 | Record quantity 0.5 for today | Earnings are AED 60.00 and days total is 0.5 |
| TEMP-003 | Hourly work | Hourly rate is AED 25 | Record 8 hours | Earnings are AED 200.00 and hours total is 8 |
| TEMP-004 | Half-up rounding | Hourly rate is AED 10.01 | Record quantity 0.5 | Earnings round half-up to AED 5.01 |
| TEMP-005 | Quantity limits | Active daily/hourly worker exists | Submit zero, negative, daily above 1 and hourly above 24 | All invalid quantities are rejected |
| TEMP-006 | Duplicate work date | Worker already has work on a date | Submit another work entry on that date | Duplicate date is rejected |
| TEMP-007 | Future date | Company-local today is frozen | Record work/payment tomorrow then today | Future entries are rejected and valid present entries follow ledger rules |
| TEMP-008 | Partial payment | Unpaid earnings are AED 200 | Record paid amount AED 75 | Paid total is AED 75 and balance AED 125 without initiating a transfer |
| TEMP-009 | Overpayment | Unpaid earnings are AED 125 | Record AED 125 then an extra AED 0.01 | First settles exactly; overpayment/advance is rejected |
| TEMP-010 | Duplicate request UUID | A successful entry_key exists | Retry identical and altered payload using same UUID | Duplicate submission is rejected without an additional ledger entry |
| TEMP-011 | Concurrent payments | Worker balance is AED 100 | Submit two payments of AED 80 simultaneously | Row locking allows no negative unpaid balance |
| TEMP-012 | Rate snapshot | Existing work used daily rate AED 100 | Change rate/basis then enter new work | Old earnings remain unchanged and new work snapshots new rate/basis |
| TEMP-013 | Frozen currency | Worker profile has historical currency | Change company currency | Worker ledger retains original frozen currency |
| TEMP-014 | Void work | Unpaid work entry is erroneous | Void with reason | Original remains traceable, totals exclude voided entry and audit records reason |
| TEMP-015 | Paid work void | Voiding work would reduce earnings below paid amount | Attempt void | Void is rejected until sufficient valid unpaid earnings exist |
| TEMP-016 | Void payment | Recorded payment was entered incorrectly | Void with reason | Ledger balance adjusts; UI does not claim an actual bank transfer reversal |
| TEMP-017 | Cross-worker void | Entry belongs to another worker | Void using a different worker URL | Rejected and both ledgers remain unchanged |
| TEMP-018 | Inactive worker | Worker is inactive with unpaid balance | Record new work then record valid payment | New work is blocked; settlement remains available |
| TEMP-019 | Branch lock | Worker has ledger history in branch A | Move profile to branch B | Branch change is rejected; historical scope remains stable |
| TEMP-020 | Separate permissions | User has view/manage but no pay, then view/pay but no manage | Attempt work and payment entry under each account | Work and payment permissions are independently enforced |
| TEMP-021 | Aggregate units | Worker has historical daily and hourly entries | View totals | Days and hours remain separate; earnings/paid/balance reconcile across nonvoid entries |
| TEMP-022 | Search and counts | Workers span active/inactive and branches | Search and filter list | Rows, pagination and scoped counts agree and foreign wages are excluded |

<a id="self"></a>

## SELF — Employee self-service and pay privacy

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/EmployeeSelfServiceTest.php`; `backend/tests/Feature/EmployeeMenuViewsTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| SELF-001 | Personal dashboard | Employee has own attendance, leave and documents | Open self dashboard | Only own authorized summary data appears |
| SELF-002 | Read-only personal fields | Employee opens personal/profile screens | View contact/job details and attempt direct profile mutation | Displayed fields match profile and unauthorized HR changes are denied |
| SELF-003 | Company office | Employee belongs to a branch | Open My Company | Only whitelisted company/office data appears |
| SELF-004 | Directory search | Same-company active colleagues and foreign/inactive employees exist | Search and paginate directory | Only allowed active colleagues and work contact fields appear |
| SELF-005 | Directory privacy | Colleague has private phone/email, salary and bank data | Inspect directory JSON | Private values and identification fields are absent |
| SELF-006 | Own compensation | Employee has recorded salary and bank account | Open compensation/direct deposit | Own recorded compensation appears and IBAN is masked to last four characters |
| SELF-007 | Approved statements | Employee has slips and periods in mixed approval states | Open pay history | Only slips and periods both approved are released |
| SELF-008 | YTD year | Statements span prior/current/future pay dates | Request a valid year at a frozen company-local date | YTD includes approved scheduled pay dates in year through today only |
| SELF-009 | YTD timezone | UTC and company-local dates cross midnight/year boundary | Load default pay summary | Company-local year/date determines inclusion |
| SELF-010 | Pay pagination | More than twelve released statements exist | Browse history pages | Newest period first, twelve per page, no missing or duplicate statements |
| SELF-011 | Pay privacy tampering | Employee is signed in | Pass another employee/company ID to self pay APIs | Only own records are resolved server-side |
| SELF-012 | Empty/unlinked profile | Employee has no released slips or no linked employee | Open supported self views | Empty statements render safely; unlinked account fails closed |
| SELF-013 | Unsupported menus | Skills, reviews, goals and careers are not implemented | Browse sidebar and direct section parameters | No misleading empty links or unauthorized dynamic content appears |
| SELF-014 | Statement metadata | Approved slip contains internal calculation snapshot | Inspect self pay JSON | Internal metadata/snapshots are excluded and pay summary is not labelled bank payment confirmation |

<a id="bill"></a>

## BILL — Platform plans, subscriptions and invoices

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/PlatformBillingTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| BILL-001 | Create plan | Platform admin has valid plan inputs | Create billing plan | Plan is stored centrally with validated pricing and currency |
| BILL-002 | Assign subscription | Company and plan exist | Assign subscription | Company's current billing summary reflects selected plan and state |
| BILL-003 | Create invoice | Platform admin selects company | Create invoice with valid amounts and dates | Invoice totals reconcile and company sees only own invoice |
| BILL-004 | Mark paid | An unpaid invoice exists | Mark paid then repeat | Paid status is consistent and no duplicate payment effect occurs |
| BILL-005 | Tenant restriction | Company admin exists | Call platform plan/subscription/invoice writes | Writes are denied while own billing summary remains available as authorized |
| BILL-006 | Foreign invoice | A company user knows another company's invoice ID | Attempt view/change | Foreign billing data is not disclosed or modified |
| BILL-007 | Subscription state | Fixtures are trialing, active, suspended and expired | Exercise documented access policy in each state | Access and billing display match defined entitlement rules; undefined cases are flagged |
| BILL-008 | Invalid money/date | Invoice contains negative unsupported totals, currency mismatch or invalid due date | Submit | Validation prevents inconsistent invoice records |
| BILL-009 | Company filter | Platform invoices span clients | Select one company and perform direct invoice action | Lists and actions stay in authorized selected company scope |
| BILL-010 | Central boundary | Platform admin switches HR support context | Create/list billing records | Billing stays in central database and targets intended company |

<a id="report"></a>

## REPORT — Dashboards, reports and audit history

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/DashboardSummaryTest.php`; `backend/tests/Feature/ComplianceReportTest.php`; `backend/tests/Feature/AuditLogManagementTest.php`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| REPORT-001 | Dashboard totals | Known synthetic employees, attendance and leave fixtures exist | Load dashboard | Counts and operational indicators reconcile with fixture records |
| REPORT-002 | Branch dashboard | Fixtures span two branches | Select branch A | Supported metrics and activity filter to A; company obligations keep company meaning |
| REPORT-003 | Dashboard permissions | User lacks required employee-view permission | Call admin dashboard | Access denied without leaking aggregate HR data |
| REPORT-004 | Empty company | Client has no employees or payroll | Open dashboard and reports | Zero/empty states render without NaN, fabricated data or server error |
| REPORT-005 | Compliance summary | Authorized company has dated compliance records | Load report | Summary references correct company, period and rule basis |
| REPORT-006 | CSV exports | Authorized user can export each supported report type | Download and parse CSV | Headers, row scope and totals match authorized JSON/report fixtures |
| REPORT-007 | Unknown export type | User supplies unrecognized type | Request export | Validation fails without arbitrary file access |
| REPORT-008 | CSV formula injection | Export text begins with =, +, - or @ | Export and inspect spreadsheet interpretation | Untrusted text cannot execute a spreadsheet formula; unmet protection is a defect |
| REPORT-009 | Audit sensitive actions | Each sensitive write listed in AGENTS.md is available | Perform each action once | Audit records correct actor, tenant, subject, timestamp and authorized before/after values |
| REPORT-010 | Audit filters | Audit records span actors/actions/dates/branches | Combine supported filters and paginate | Only matching scoped records appear and totals are accurate |
| REPORT-011 | Audit redaction | Viewer has audit permission but lacks salary/document/temp-wage permissions | Open audit list/detail | Sensitive snapshots are redacted consistently with domain permissions |
| REPORT-012 | Audit reference resolution | Snapshots contain old/new, nested/list IDs, missing/deleted employees and malformed IDs | View detail | Safe names resolve within tenant only; missing or malformed references do not leak or crash |
| REPORT-013 | Audit immutability | User can read audit history | Attempt unsupported update/delete calls | Audit history cannot be edited through public API |
| REPORT-014 | Unauthorized event | User submits a denied sensitive write | Inspect business data and successful-change audit | No mutation or misleading success audit exists; security event logging follows configured policy |

<a id="ops"></a>

## OPS — Deployment, maintenance and recovery

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `backend/tests/Feature/PreflightCacheTest.php`; `backend/tests/Feature/PreparePostgresProvisionerTest.php`; `docs/deployment-digitalocean.md`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| OPS-001 | Fresh setup | Disposable environment and documented dependencies exist | Follow README setup | Frontend and backend start and central migrations/seeding produce expected schema |
| OPS-002 | Central schema | Fresh platform database exists | Run default migrations and seeders | Only intended platform tables are installed; HR lives in client databases |
| OPS-003 | Tenant migration | Existing client is paused and backup exists | Run documented client migration | Schema upgrades preserve HR data and customized role assignments |
| OPS-004 | Migration failure | One tenant migration fails | Inspect result and access before resume | Failure is actionable and affected client is not falsely treated as upgraded/ready |
| OPS-005 | Provisioner privilege | Configured PostgreSQL role lacks CREATEDB | Run documented preparation under required maintenance/force conditions | Only required privilege is granted and remote role is not accidentally changed locally |
| OPS-006 | Preflight cache | Configured real cache directory is writable | Run deployment preflight | Nested cache and lock probes succeed without leaving probe values |
| OPS-007 | Broken cache lock | Lock directory is unusable | Run preflight | Deployment stops with actionable error before serving broken runtime |
| OPS-008 | Reset guard | Disposable reset command lacks confirmation or maintenance | Invoke it without required guards | Refuses before reading/changing protected data |
| OPS-009 | Demo data safety | Existing registry/user data exists | Run isolated demo seeder | Seeder refuses overwrite; existing client records remain unchanged |
| OPS-010 | Production errors | Production debug is disabled and a controlled request fails | Inspect response/logs | Response exposes no stack trace or secrets; authorized logs retain useful diagnostics |
| OPS-011 | HTTPS and cookies | Production environment is configured | Inspect login/session response and allowed CORS origins | Secure session/cookie and trusted-origin configuration match deployment requirements |
| OPS-012 | Backup recovery | Disposable client backup and synthetic private files exist | Restore through documented procedure and verify sample records/downloads | Database and private file references reconcile and other clients remain unchanged |

<a id="fut"></a>

## FUT — Planned requirements and implementation-gap stories

As an authorized actor, I want to exercise this feature and its failure paths so that the expected behavior is verifiable.

Traceability: `AGENTS.md`; `docs/product-requirements.md`

| Story | Scenario | Given | When | Then / acceptance criteria |
| --- | --- | --- | --- | --- |
| FUT-001 | Invitation lifecycle | Invitation delivery/acceptance flow is implemented | Accept valid, expired, revoked and reused tokens | Valid token links only intended employee once; other cases fail and token is stored hashed |
| FUT-002 | Role editor | Role-management write UI/API is implemented | Create scoped role, assign/revoke it and attempt privilege escalation | Only authorized grantable permissions/scopes persist and changes are audited |
| FUT-003 | Approval workflow configuration | Configurable multi-step leave approval is implemented | Request, approve partial steps and reject a later step | No final balance/payroll effect occurs before required approvals finish |
| FUT-004 | Leave encashment | Encashment workflow is implemented | Encash eligible unused balance and repeat submission | Correct configured wage basis and entitlement limits apply once with snapshot/audit |
| FUT-005 | Maternity and other statutory rules | Type-specific statutory services are implemented | Exercise each eligibility, paid/unpaid tier and document boundary | Versioned configured rules drive results and preserve employee entitlement |
| FUT-006 | Work-injury leave | Separate injury eligibility and payroll model is implemented | Approve injury-related absence | Dedicated configured rule applies without incorrectly consuming standard sick entitlement |
| FUT-007 | PWA/offline | Offline/PWA behavior is implemented | Disconnect, reopen cached screens and queue/retry allowed actions | Defined offline behavior preserves tenant privacy and prevents duplicate writes |
| FUT-008 | Accounting and POS | Future integrations are implemented | Exchange payroll posting or workforce events and retry delivery | Authorized contracts balance/reconcile and processing is idempotent |
