# API Contracts

All API responses use a stable envelope.

## Database context

All users sign in with username/email and password; the server discovers the matching account. Shared credentials return verified company choices before a session is established. HR endpoints always execute inside that client's database; platform support users must select a provisioned company with `scope_company_id`. Missing/unregistered client selection returns a validation error (422), and central non-platform users cannot access HR endpoints (403). Organization filter options only include ready, unpaused clients; WPS platform reports mark unprovisioned/unavailable companies as unavailable without querying central HR tables. Company directory and billing reads remain company-wide and ignore saved HR branch selections. Billing storage is always central, including when accessed through a client session.

## Success

```json
{
  "success": true,
  "message": "Operation completed successfully.",
  "data": {}
}
```

## Validation Error

```json
{
  "success": false,
  "message": "Validation failed.",
  "errors": {}
}
```

## Authorization Error

```json
{
  "success": false,
  "message": "You are not authorized to perform this action."
}
```

## Authentication

### `GET /sanctum/csrf-cookie`

Initializes the Sanctum session cookie for browser clients.

### `POST /api/login`

Request:

```json
{
  "login": "sys.admin",
  "password": "sys.admin"
}
```

Response:

```json
{
  "success": true,
  "message": "Authenticated successfully.",
  "data": {
    "user": {
      "id": 1,
      "name": "System Admin",
      "username": "sys.admin",
      "email": "sys.admin@example.local",
      "roles": ["company_admin"],
      "permissions": ["employees.view", "employees.create"]
    }
  }
}
```

### `POST /api/logout`

Logs out the current session.

### `GET /api/me`

Returns the authenticated user, roles, and permissions.

## Dashboard

### `GET /api/dashboard`

Returns an operational dashboard summary. Requires `employees.view`.

Supported scope parameters:

- `company_id`: available only to `super_admin` users. Company admins cannot override their assigned company.
- `branch_id`: optional branch inside the selected company. Foreign-company branch IDs are rejected.

Role meaning:

- `super_admin` is the SaaS platform operator/system administrator responsible for maintaining the HRM service across customer organizations.
- `company_admin` is a customer administrator restricted to their assigned organization.

Includes:

- Employee counts by lifecycle status.
- Today's attendance counts.
- Pending leave and approved leave this month.
- Latest payroll period status.
- Latest saved Emiratisation snapshot.
- Contract and document expiry reminders for the next 60 days.
- Recent company audit events.
- Available organizations and branches for the dashboard scope selector.

With the universal selector, employee, attendance, leave, contract, document, WPS-readiness, payroll membership, and audit metrics respect the selected branch. Emiratisation remains a company-wide obligation. Legacy dashboard-only query parameters remain available for other manager roles.

## Universal Company and Branch Scope

1. After authentication, system and company admins load `GET /api/organization-scope`. It returns `data.companies`, each with `id`, `name`, `timezone`, and `branches` (`id`, `company_id`, `name`, `code`). System admins can select any company; company admins see only companies where they have a company-scoped admin assignment. Timezones are read from the selected client database, including for platform support, rather than a potentially stale central company copy.
2. The shared layout shows Company → Branch on every protected page. Selection persists in a per-user cookie, is validated against fresh authorized options, and defaults to the first available company and All branches. Changing company resets the branch. Logout clears the saved selection.
3. All business requests and generated download/preview/export URLs carry `scope_company_id` and optional `scope_branch_id`. The auth and scope-options endpoints are independent of selection. Middleware authenticates and validates these IDs before route model binding. Invalid IDs return 422/404; unauthorized companies or non-admin scope selection return 403. Existing endpoint permissions still apply, using permissions assigned in the selected company.
4. `OrganizationScope`, registered centrally for tenant models, filters root queries, nested relations, counts, and route bindings. Employees and their leave, calendar entries, balances, attendance, documents, onboarding, salaries, payslips, service periods and terminations follow their primary branch. Branch records filter by ID. Departments and establishments include the selected branch and shared records with no branch. Filters combine with page search/status/date filters.
5. Payroll periods appear when they contain matching payslips; payslip counts and details are branch-filtered. WPS batches appear when they contain matching employees; their displayed record counts and amounts are recalculated for the visible branch without changing stored company totals. Raw provider responses and validation payloads are omitted in branch views.
6. Company settings, leave/salary definitions, public holidays, billing, and Emiratisation remain company-wide and apply to the selected branch. The layout labels this behavior. Global legal rules, provider definitions and subscription plans remain shared reference data. Company-wide compliance calculations explicitly use the whole selected company, never a branch as a substitute for that company's workforce.
7. Writes cannot reference employees or branches outside the selection. New employees/departments/establishments default to the selected branch. Creating branches, running/approving payroll, changing WPS batches/proofs, saving compliance snapshots and downloading complete bank files/proofs require All branches (422 otherwise). This prevents a branch view from mutating or exporting a partial company payroll.
8. Audit lists/exports match branch IDs in before/after snapshots, employee IDs belonging to the branch, and direct employee/branch events. Company-wide events without a branch association appear under All branches. Refreshing filters remounts the current page to discard old rows, totals and form choices; employee detail pages return to the employee list. Branch mutations refresh filter options.

New tenant models must be added to `OrganizationScope::MODELS` and supplied with appropriate branch mapping. Requests without the explicit universal scope retain existing endpoint authorization; employee self-service does not gain access to the admin selector. No database migration is required.

Verification: `cd backend && php artisan test`; `cd frontend && npm run lint && npm run build`; with Node 22.6+ run `node --experimental-strip-types --test tests/organization-scope.test.mjs tests/leave-calendar.test.ts`.

## Audit Logs

### `GET /api/audit-logs`

Returns paginated company-scoped audit logs. Requires `audit_logs.view`.

Platform administrators use `GET /api/platform/audit-logs` and `GET /api/platform/audit-logs/{id}` for central platform events. These routes require an authenticated central `super_admin` and the existing `audit_logs.view` permission; client sessions are denied. No selected client is required, and HR `scope_company_id`/`scope_branch_id` values do not filter platform history. Explicit optional `company_id` filters central company/billing events; the unfiltered list includes global events such as subscription plans with `company_id:null`. These endpoints never aggregate client HR audit databases.

Platform list filters: `page` (positive integer), `per_page` (1–100), `company_id`, `actor_user_id`, `module`, `action` (substring), `date_from`, `date_to` (`YYYY-MM-DD`, ordered when both supplied). Invalid filters return field-level 422; employee filtering remains on the company endpoint. The response retains `data.audit_logs`, pagination `data.meta` and `data.filters.modules`. List snapshots are hidden. The detail endpoint applies existing sensitive-snapshot permissions and returns `data.audit_log`; missing/malformed/out-of-range IDs return 404. Platform details have empty `employees`/`reference_labels` and do not resolve tenant records. See [HRM-011](defects/hrm-011.md).

Supported filters:

- `module`
- `action`
- `employee_id`
- `actor_user_id`
- `date_from`
- `date_to`
- `page`
- `per_page`

### `GET /api/audit-logs/{auditLog}`

Returns one company-scoped audit log with before/after snapshots when the user has permission to view the affected data. Payroll, salary, and document snapshots are redacted unless the viewer has the matching payroll, salary, or document permission.

## Company Setup

### `GET /api/companies`

Returns companies visible to the current user. Super admins can see all companies; company admins see assigned companies.

### `GET /api/company`

Returns the current company for the authenticated user's active company scope.

### `PUT /api/company`

Updates the current company. Requires `companies.update` and creates an audit log.

### `GET /api/branches`

Returns branches for the current company.

### `POST /api/branches`

Creates a branch for the current company. Requires `companies.update`.

### `PUT /api/branches/{branch}`

Updates a branch only when it belongs to the current company.

### `DELETE /api/branches/{branch}`

Soft deletes a branch and creates an audit log.

### `GET /api/departments`

Returns departments for the current company.

### `POST /api/departments`

Creates a department. Optional `branch_id` must belong to the current company.

### `GET /api/job-titles`

Returns job titles for the current company.

### `POST /api/job-titles`

Creates a job title for the current company.

## Platform Billing

Platform billing is restricted to `super_admin` users for plan management, subscription assignment, invoice creation, and payment recording.

Implemented endpoints:

- `GET /api/billing/current`
- `GET /api/platform/billing/plans`
- `POST /api/platform/billing/plans`
- `GET /api/platform/billing/subscriptions`
- `POST /api/platform/billing/companies/{company}/subscription`
- `GET /api/platform/billing/invoices`
- `POST /api/platform/billing/companies/{company}/invoices`
- `POST /api/platform/billing/invoices/{invoice}/mark-paid`

Create plan request:

```json
{
  "code": "growth",
  "name": "Growth",
  "description": "For growing UAE teams",
  "monthly_price": 499,
  "currency": "AED",
  "employee_limit": 100,
  "features": ["employees", "leave", "payroll"],
  "status": "active"
}
```

Assign subscription request:

```json
{
  "subscription_plan_id": 1,
  "status": "active",
  "billing_interval": "monthly",
  "trial_ends_at": null,
  "current_period_starts_at": "2026-05-01",
  "current_period_ends_at": "2026-05-31"
}
```

Create invoice request:

```json
{
  "company_subscription_id": 1,
  "invoice_number": "INV-2026-0001",
  "issued_at": "2026-05-01",
  "due_at": "2026-05-15",
  "amount": 499,
  "currency": "AED",
  "status": "issued",
  "notes": "May subscription"
}
```

Mark invoice paid request:

```json
{
  "payment_reference": "bank-transfer-123"
}
```

Rules:

- `GET /api/billing/current` returns the authenticated user's current company subscription and latest invoices when the user has `companies.view`.
- `GET /api/billing/invoices/{invoice}/download` returns a private printable HTML invoice for the active company. It includes stored currency and amounts, and the linked subscription period when recorded. A foreign invoice returns 404.
- An effective active or trialing assignment supersedes earlier active or trialing assignments for the same company. Future and historical inactive assignments are recorded without terminating the effective subscription. The current summary excludes future starts, prefers an effective live subscription, and falls back to the latest effective historical record when no live subscription exists. Subscription dates use the company time zone.
- Invoice creation requires the selected subscription to belong to the target company. A paid invoice may include an optional `payment_reference` of up to 255 characters.
- Marking an invoice paid stores `paid_at`, status, and payment reference.
- Subscription assignment, invoice creation, and payment recording create audit logs.

## Employee Management

The employee directory requests stable server pagination with `page` and `per_page` and receives `data.meta`. `per_page` is bounded to 1–200. Directory search and branch, department and status filters run before pagination. Existing requests without pagination parameters and the legacy WPS readiness filter retain their collection response. `GET /api/employees/lookup?search=...&manager_for=...` returns up to 40 scoped employee options with ID, display name and employee code. With `manager_for`, the options exclude the employee and their reports at every depth. Saving still performs the authoritative hierarchy and version checks.

Implemented endpoints:

- `GET /api/employees`
- `POST /api/employees`
- `GET /api/employees/{employee}`
- `PUT /api/employees/{employee}`
- `DELETE /api/employees/{employee}`
- `POST /api/employees/{employee}/account`
- `GET /api/employees/{employee}/service-periods`
- `POST /api/employees/{employee}/service-periods/extend`
- `POST /api/employees/{employee}/service-periods/rehire`
- `GET /api/self/profile`

Rules:

- All employee endpoints are scoped to the authenticated user's company.
- `branch_id`, `department_id`, and `job_title_id` must belong to the current company.
- `manager_employee_id`, when provided, must belong to the current company and cannot point to the same employee on update.
- Employee profile responses include personal details, reporting manager, UAE citizenship/skilled-worker compliance fields, contract dates, and contract expiry status.
- Salary fields are returned only when the user has `employees.view_salary`.
- `GET /api/employees?contract_expiring_days=60` returns active/onboarding/on-leave/suspended employees with contract end dates in the next 60 days.
- Create, update, and delete operations create audit logs.
- Creating an employee account links `employees.user_id`, assigns the `employee` role with `scope = self`, and creates an audit log.
- Creating an employee with a hire date creates the first `employee_service_periods` record.
- Contract extension updates the active service period end date and `employees.contract_end_date`.
- Rehire is allowed only when no active service period exists; it creates a new active period and returns the employee to `active`.
- Self-service users can retrieve their own profile through `/api/self/profile`.

Create employee account request:

```json
{
  "username": "emp.001",
  "email": "employee@example.com",
  "password": "employee1"
}
```

Extend contract request:

```json
{
  "end_date": "2027-12-31",
  "change_reason": "Fixed-term contract renewed"
}
```

Rehire request:

```json
{
  "start_date": "2026-02-01",
  "end_date": "2027-01-31",
  "employment_type": "full_time",
  "contract_type": "fixed_term",
  "basic_salary": 12000,
  "change_reason": "Rehired for new contract"
}
```

## Employee Self-Service

Employee login uses the same authentication endpoints:

- `GET /sanctum/csrf-cookie`
- `POST /api/login`
- `POST /api/logout`
- `GET /api/me`

Employee self-service can use:

- `GET /api/self/profile`
- `GET /api/attendance-records`
- `GET /api/documents`
- `POST /api/documents`
- `GET /api/leave-types`
- `GET /api/leave-requests`
- `POST /api/leave-requests`
- `GET /api/leave-balances`

Self-service restrictions:

- Employee users receive `scope = self`.
- Employee users can only list, view, upload, or submit records tied to their own employee record.
- Employee users cannot approve leave, edit attendance, delete documents, run payroll, or view company employee lists.

Implemented onboarding endpoints:

- `GET /api/onboarding-templates`
- `POST /api/onboarding-templates`
- `GET /api/onboarding-cases`
- `POST /api/employees/{employee}/onboarding/start`
- `POST /api/onboarding-tasks/{task}`
- `POST /api/onboarding-cases/{case}/complete`

Template request:

```json
{
  "name": "Standard hire",
  "description": "Default onboarding checklist.",
  "employment_type": null,
  "is_default": true,
  "tasks": [
    {
      "title": "Upload passport",
      "task_type": "document_upload",
      "assigned_to_role": "hr_manager",
      "required": true,
      "sort_order": 0,
      "due_days_after_start": 2
    }
  ]
}
```

Start onboarding request:

```json
{
  "onboarding_template_id": 1
}
```

Task update request:

```json
{
  "status": "completed"
}
```

Rules:

- Onboarding endpoints are scoped to the authenticated user's company.
- Starting onboarding generates employee onboarding tasks from the selected template.
- Starting onboarding moves employee status to `onboarding`.
- Completing onboarding requires all required tasks to be `completed` or `skipped`.
- Completing onboarding moves employee status to `active`.
- Onboarding template, task, start, and completion events create audit logs.

## Attendance

Implemented endpoints:

- `GET /api/attendance-records`
- `POST /api/attendance-records`
- `GET /api/attendance-records/{attendance_record}`
- `PUT /api/attendance-records/{attendance_record}`
- `DELETE /api/attendance-records/{attendance_record}`
- `GET /api/attendance-correction-requests`
- `POST /api/attendance-correction-requests`
- `POST /api/attendance-correction-requests/{correction}/approve`
- `POST /api/attendance-correction-requests/{correction}/reject`

Supported list filters:

- `employee_id`
- `date_from`
- `date_to`

Create/update request:

```json
{
  "employee_id": 1,
  "date": "2026-05-20",
  "check_in": "09:00",
  "check_out": "18:00",
  "break_minutes": 60,
  "status": "present",
  "source": "manual",
  "notes": "Created by HR."
}
```

Rules:

- All attendance endpoints are scoped to the authenticated user's company.
- `employee_id` must belong to the current company.
- One attendance record is allowed per employee per date.
- Create, update, and delete operations create audit logs.
- Correction requests are submitted as `pending` and do not mutate attendance until approval.
- Employees can submit correction requests for their own attendance through self-service.
- Approving a correction updates the existing attendance record or creates one for missed-punch days.
- Submitting, approving, rejecting, and applying corrections create audit logs.
- Manual attendance entry is ready for future web, mobile, biometric, and import sources.

## Leave Management

### Approved leave calendar

1. Company users open `/leave/calendar` from Time & Leave or My Workspace and select a month.
2. `GET /api/leave-calendar?month=2026-09` requires authentication and `leave.view` in the current company. Employee-only users must have a linked employee in that company.
3. The backend returns approved requests overlapping the month, including requests crossing month/year boundaries. The company is resolved from the authenticated user's company or the validated universal admin scope; selected branches filter the calendar too.
4. Each entry contains only `id`, `employee_id`, `employee_name`, `is_self`, `start_date`, and `end_date`. Reasons, leave types, documents, balances, and pay details are excluded. Existing private leave endpoints retain their access rules.
5. The page displays each employee once per day across the inclusive approved date range, highlights the viewer's own leave, and scrolls each day's list independently. Dates describe the approved absence period, not payroll chargeable days.

Success data: `{ "month": "2026-09", "entries": [...] }`. `month` is required in `YYYY-MM` format (years 1000–9999); invalid values return 422. An empty month returns `entries: []`.

Implemented endpoints:

- `GET /api/leave-types`
- `GET /api/leave-balances`
- `POST /api/leave-balances/accrue-annual`
- `POST /api/leave-balances`
- `GET /api/leave-requests/day-count`
- `GET /api/leave-requests`
- `POST /api/leave-requests`
- `GET /api/leave-requests/{leave_request}`
- `GET /api/leave-requests/{leave_request}/sick-pay`
- `POST /api/leave-requests/{leave_request}/approve`
- `POST /api/leave-requests/{leave_request}/reject`

Supported leave request filters:

- `employee_id`
- `status`

Create request:

```json
{
  "employee_id": 1,
  "leave_type_id": 1,
  "start_date": "2026-05-20",
  "end_date": "2026-05-22",
  "medical_certificate_document_id": null,
  "reason": "Family travel."
}
```

Configure employee leave balance request:

```json
{
  "employee_id": 1,
  "leave_type_id": 1,
  "leave_year": 2026,
  "opening_balance": 0,
  "accrued_days": 30,
  "carried_forward_days": 0,
  "adjusted_days": 0,
  "encashed_days": 0,
  "note": "Initial annual leave entitlement."
}
```

Run UAE annual leave accrual request:

```json
{
  "leave_year": 2026,
  "employee_id": null,
  "accrual_date": "2026-12-31"
}
```

Annual leave accrual uses current UAE defaults:

```txt
Under 6 completed months of service: 0 days
6 to under 12 completed months of service: 2 days per completed month
12 or more completed months of service: 30 days
```

Sick leave pay preview:

```json
{
  "success": true,
  "message": "Sick leave pay calculated.",
  "data": {
    "calculation": {
      "eligible": true,
      "previously_used_days": 10,
      "items": [
        {
          "pay_tier": "full_pay",
          "days": 5,
          "pay_percentage": 100,
          "daily_wage": 300,
          "gross_pay_amount": 1500,
          "deduction_amount": 0,
          "calculation_basis": "basic_salary_30_day_divisor"
        }
      ]
    },
    "stored_items": []
  }
}
```

Approving sick leave stores auditable `leave_pay_calculation_items`. If UAE sick leave rules require medical documentation and the request has no `medical_certificate_document_id`, approval returns a validation error.

Approve request:

```json
{
  "approval_note": "Coverage confirmed with branch manager."
}
```

Reject request:

```json
{
  "rejection_reason": "Insufficient handover coverage."
}
```

Rules:

- All leave endpoints are scoped to the authenticated user's company.
- `employee_id` must belong to the current company.
- `medical_certificate_document_id`, when provided, must be an uploaded `medical_certificate` document for the same employee.
- Leave types can be global statutory types or company-specific active types.
- `GET /api/leave-requests/day-count` previews calendar days, balance-impact days, and excluded public holidays before submission.
- Annual leave excludes active paid public holidays from balance days when company compliance settings say public holidays do not count as annual leave.
- Leave requests persist `public_holidays_count` and `day_calculation` so the balance impact can be audited later.
- Company admins can configure balance entitlement buckets through `POST /api/leave-balances`.
- Balance configuration recalculates closing balance and creates an audit log.
- Company admins can run annual leave accrual for all active/onboarding employees, or one employee, through `POST /api/leave-balances/accrue-annual`.
- New leave requests start as `pending` and reserve `pending_days` on the employee balance.
- Approval moves pending days to used days and stores an optional approval note.
- If a leave balance has configured entitlement, approval is rejected when the request exceeds the available balance.
- Rejection releases pending days and stores a rejection reason.
- Leave request responses include `status_events` when loaded, giving the frontend a request timeline for submission, approval, and rejection notes.
- Create, approve, and reject operations create audit logs.

## Employee Documents

Implemented endpoints:

- `GET /api/documents`
- `POST /api/documents`
- `GET /api/documents/{document}/preview`
- `GET /api/documents/{document}/download`
- `DELETE /api/documents/{document}`

Supported filters:

- `employee_id`
- `document_type`

Upload request uses `multipart/form-data`:

```txt
employee_id=1
document_type=medical_certificate
title=Clinic note
issue_date=2026-05-20
expiry_date=2026-12-31
file=@clinic-note.pdf
```

Allowed document types:

```txt
passport
visa
labor_card
emirates_id
medical_certificate
contract
other
```

Rules:

- Documents are stored through Laravel's configured `FILESYSTEM_DISK`; local storage is the development default.
- Files are private by default and downloaded through the authenticated API.
- Image documents expose an authenticated inline preview URL for thumbnails.
- Document responses include `expiry_status` values: `not_tracked`, `valid`, `expiring_soon`, and `expired`.
- Upload and delete operations create audit logs.
- The employee must belong to the authenticated user's current company.
- Accepted file types are PDF, JPG, PNG, and WebP up to 10 MB.

## Payroll Foundation

Payroll generation uses the employee's recorded basic salary when present, including an explicit zero. An active earning with component code `BASIC` is a legacy base-pay source when the profile basic salary is null. Payroll still applies eligible allowances and deductions. The monthly package estimate does not replace generated earnings. After correcting the salary setup, rerun an unlocked draft or processed period to replace its draft payslips. Review any already approved or paid periods through the payroll correction process.

Recurring components use the inclusive intersection of the payroll period, employment window and the assignment's effective dates. Payroll values a complete calendar month at one monthly amount. For a partial month, divide payable days by the configured divisor and cap the fraction at one. The calculator adds the exact fractions for the assignment before rounding the item to cents, half up. Gross pay and deductions sum those rounded items. Nonrecurring earnings retain their existing effective-date rule.

Implemented endpoints:

- `GET /api/salary-components`
- `POST /api/salary-components`
- `PUT /api/salary-components/{salary_component}`
- `GET /api/employee-salary-components`
- `POST /api/employee-salary-components`
- `PUT /api/employee-salary-components/{employee_salary_component}`
- `GET /api/payroll-periods`
- `POST /api/payroll-periods`
- `GET /api/payroll-periods/{payroll_period}`
- `POST /api/payroll-periods/{payroll_period}/run`
- `POST /api/payroll-periods/{payroll_period}/approve`
- `GET /api/wps-payroll-batches`
- `GET /api/wps-payroll-batches/{batch}`
- `GET /api/wps-payroll-batches/{batch}/download`
- `POST /api/wps-payroll-batches/{batch}/status`
- `POST /api/payroll-periods/{payroll_period}/wps-export`
- `POST /api/wps-payroll-batches/{batch}/proofs`
- `POST /api/wps-transfer-proofs/{proof}/verify`
- `GET /api/wps-transfer-proofs/{proof}/download`
- `GET /api/mohre-establishments`
- `POST /api/mohre-establishments`
- `PUT /api/mohre-establishments/{establishment}`
- `DELETE /api/mohre-establishments/{establishment}`
- `GET /api/wps-settings`
- `POST /api/wps-settings`
- `GET /api/wps-compliance`
- `GET /api/employees/{employee}/government-profile`
- `PUT /api/employees/{employee}/government-profile`
- `GET /api/platform/wps-providers`
- `POST /api/platform/wps-providers`
- `PUT /api/platform/wps-providers/{provider}`
- `GET /api/platform/wps-risk`

Allowance or deduction request:

```json
{
  "code": "HRA",
  "name": "Housing Allowance",
  "type": "earning",
  "is_taxable": false,
  "is_recurring": true,
  "status": "active"
}
```

Employee allowance or deduction assignment request:

```json
{
  "employee_id": 1,
  "salary_component_id": 1,
  "amount": 2000,
  "effective_from": "2026-05-01",
  "effective_to": null,
  "status": "active"
}
```

Payroll period request:

```json
{
  "period_start": "2026-05-01",
  "period_end": "2026-05-31",
  "pay_date": "2026-06-01"
}
```

Rules:

- Payroll endpoints are scoped to the authenticated user's company.
- Salary component codes are unique per company.
- Salary assignments require both the employee and component to belong to the current company.
- Running payroll regenerates draft payslips for active employees and terminated employees with unpaid final settlements inside the period.
- Payslips include employee basic salary plus active recurring salary assignments effective during the period.
- Final settlement payslips include gratuity, leave encashment, notice pay, other earnings, and settlement deductions as auditable payslip items.
- Approving a payroll period marks included final settlement records as paid with `payment_reference = payroll_period:{id}`.
- Deductions reduce net pay; earnings increase gross pay.
- Approved payroll periods cannot be rerun.
- Salary setup, payroll runs, and payroll approvals create audit logs.

WPS export rules:

- WPS export requires `salary_transfers.generate`.
- Only approved payroll periods can be exported.
- A payroll period may select a normalized MoHRE establishment and WPS provider; legacy company WPS fields remain a compatibility fallback.
- Every exported employee must have a work permit or labor card number, a checksum-valid UAE `bank_iban`, `bank_routing_code`, and WPS person identifier.
- Employee government profiles are preferred over legacy employee identifier columns and are encrypted at rest.
- UAE IBANs are normalized to uppercase without spaces during employee writes.
- Export files use the selected provider export profile, include a SHA-256 hash, and download with a `.sif` extension.
- Bundled profiles must be checked against the current template supplied by the selected bank or WPS agent before production submission.
- One WPS batch is stored per payroll period; generated batches may be regenerated until they are submitted or accepted.
- Batch statuses include `generated`, `submitted`, `processing`, `accepted`, `partially_accepted`, `rejected`, `corrected`, `paid`, `partially_paid`, `failed`, `needs_review`, `manual_override`, and `cancelled`.
- Status transitions are validated server-side. A manual override requires a reason and a dedicated permission.
- Status updates may store bank/provider references, failure or rejection reasons, response filenames, and structured response details.
- Proofs may be file uploads or external references. Verification updates the batch proof status.
- WPS generation, status changes, proof actions, government identifiers, and setup changes create audit logs.
- `php artisan wps:monitor-deadlines` persists escalating alerts based on the configured payroll due date and also flags missing proof where applicable.

Update WPS status request:

```json
{
  "status": "submitted",
  "rejection_reason": null,
  "bank_reference": "BANK-REFERENCE-123"
}
```

## Compliance Calculations

Implemented endpoints:

- `GET /api/compliance/legal-rules`
- `GET /api/compliance/settings`
- `PUT /api/compliance/settings`
- `POST /api/compliance/gratuity`
- `GET /api/compliance/emiratisation`
- `POST /api/compliance/emiratisation/snapshot`
- `GET /api/compliance/reports`
- `GET /api/compliance/reports/export?type=settings`
- `GET /api/compliance/reports/export?type=public_holidays`
- `GET /api/compliance/reports/export?type=emiratisation`
- `GET /api/compliance/reports/export?type=audit`
- `GET /api/public-holidays`
- `POST /api/public-holidays`
- `POST /api/public-holidays/import`
- `PUT /api/public-holidays/{public_holiday}`
- `DELETE /api/public-holidays/{public_holiday}`
- `GET /api/employee-terminations`
- `POST /api/employees/{employee}/termination`
- `POST /api/employee-terminations/{termination}/mark-paid`

Gratuity calculation request:

```json
{
  "employee_id": 1,
  "termination_date": "2026-12-31",
  "basic_salary": 12000,
  "unpaid_leave_days": 0
}
```

Rules:

- The employee must belong to the authenticated user's current company.
- Company compliance settings expose payroll day divisor, annual leave accrual/carry-forward, public holiday treatment, sick leave document rules, and Emiratisation monitoring.
- Compliance setting updates require `settings.update` and create audit logs.
- Payroll policy screen uses `payroll_day_divisor` to control daily wage calculations for salary-linked leave pay.
- Emiratisation endpoints calculate active workers, skilled workers, UAE citizens, required UAE citizen count, missing count, estimated contribution exposure, and compliance status.
- Emiratisation snapshots persist the current guidance result and create an audit log.
- Compliance report endpoints require `settings.view`, are scoped to the current company, and expose CSV exports for settings, public holidays, Emiratisation snapshots, and compliance audit history.
- Public holiday reads require `settings.view`; create, update, and delete require `settings.update`.
- Public holiday records are scoped to the authenticated user's current company and are unique by company, date, and name.
- Public holiday import accepts up to 100 rows, creates non-duplicate holidays, skips duplicate company/date/name rows, and returns an import summary.
- Employee `hire_date` and a positive basic salary are required.
- `basic_salary` is optional; if omitted, the employee record value is used.
- Service days exclude submitted unpaid leave days.
- UAE private-sector default gratuity uses 21 days per year for the first 5 years, then 30 days per year after that.
- Gratuity is capped at 24 months of basic salary.
- The response includes the legal rule snapshot used for the estimate.
- Results are compliance guidance and should be reviewed before final settlement.
- Termination records persist the gratuity snapshot, final settlement amount, payment status, and update the employee to `terminated`.
- Termination closes the active employee service period; later gratuity estimates for rehired employees use the latest service period start.
- Termination history follows employee scope. Settlement amounts, the calculation snapshot and payment details require the scoped `employees.view_salary` permission. HR staff with scoped `employees.update` can record a departure using stored compensation. Explicit financial overrides also require scoped salary access.
- A duplicate termination for an already terminated employee returns HTTP 409. Rehire continues to permit a later, separate departure.
- Termination settlement deductions cannot exceed settlement earnings. The API returns a field-level HTTP 422. Legacy unreconciled records return a payroll validation error before an invalid draft is generated.
- Marking a final settlement paid requires scoped `payroll.approve`. `paid_amount` is cumulative. A stale or incompatible payment returns HTTP 409, and an amount above the recorded settlement total returns HTTP 422. An identical replay preserves its original payment date, reference and audit event.
- Termination creation and payment recording create audit logs.

Every write endpoint must validate input, authorize server-side, and write audit logs for sensitive changes.


## Client database provisioning

Platform-only (central `super_admin` session):

- `GET /api/platform/clients`: client code, company, setup status, maintenance flag and latest sanitized attempt.
- `POST /api/platform/clients`: `company_name`, `admin_name`, `admin_username`, `admin_email`, `admin_password` (12–72 characters); optional `country`, `emirate`, `timezone`, `subscription_plan_id`. The server generates `client_code` from the company name and a random suffix (maximum 50 characters); names may repeat. Existing integrations may optionally send a unique lowercase `client_code` containing letters, numbers and hyphens; omitted, null or blank values generate a reference automatically. Returns HTTP 201 with `data.client`, including the reference. Inspect `provisioning_status`: `ready` permits login, `failed` requires repair/retry. Database names and bootstrap credentials are never returned.
- `POST /api/platform/clients/{client}/retry`: retries the existing client's setup; completed setup is idempotent. Returns `data.client`; an active provisioning lock returns 409.

`POST /api/login` normally receives `login` (or legacy `email`) and `password`, without a client code. A unique verified match returns the existing `data.user` response. Multiple verified matches return HTTP 200 with `data.organization_options: [{ "id": "<opaque client UUID or platform>", "name": "Company name" }]` and no `data.user`; this response does not authenticate a session. Resubmit the credentials with the selected `organization_id` to complete sign-in. The selection is revalidated and cannot switch a later authenticated request's database. Incorrect credentials return the generic 422 validation response without company choices. Inactive/paused/support accounts are not offered. Discovery is throttled (429); an unavailable indexed database returns a generic 503 rather than guessing a company. The optional `client_code` parameter remains supported for existing API callers. Client login requires a stateful browser session. `/api/me` and login include `data.user.client_id` (null for platform). The server-side session chooses the database on later requests. Tenant sessions cannot access `/api/platform/*`, even with a tenant-local super-admin role. Client maintenance revokes sessions; sign in again after resume.

Platform admins use the existing `scope_company_id` to open a provisioned client's HR records. Client accounts cannot use that selector to change databases. Platform billing remains in the central database and accepts company-level filters; client creation/listing is independent of the selected company. See [client database operations](client-databases.md).


## Employee self-service navigation

The employee sidebar groups the supported views under Home, Personal, My Company, Job, Pay, Workforce Management and Documents. Sign out stays in the account panel. Personal and pay screens are read-only; changes are requested through HR. Skills, reviews, goals, awards, education, opportunities and career-development modules are not implemented and are not shown as empty links. The personal contact view reflects existing name/email/telephone fields; residential address and emergency contacts need their own data model before becoming menu items.

Feature flow:

1. Employee signs in and chooses a self-service menu item.
2. The backend resolves their employee record from the authenticated user; query parameters cannot select another employee or company.
3. Company and directory views return whitelisted informational fields. Pay views return only that employee's compensation, masked bank account and approved statements.
4. The view renders a loading, error, empty or populated state. Existing leave, attendance and authorized document workflows remain available.

New authenticated read endpoints:

| Endpoint | Response |
| --- | --- |
| `GET /api/self/company` | `company`: current company name/legal name, country, emirate, time zone/currency and the employee's branch office details. |
| `GET /api/self/directory?search=&page=1` | `employees`, `pagination`: active colleagues in the same company; name, position, department, branch, work email and branch office telephone only. Personal phone/email, salaries, bank and identification fields are excluded. |
| `GET /api/self/pay?year=2026` | `currency`, `compensation`, `direct_deposit`, `ytd`, `current_statement`. Bank IBAN is masked to the last four characters. Only statements and periods both marked `approved` are released. |
| `GET /api/self/pay/history?page=1` | `currency`, `statements`, `pagination`: the employee's approved statements and line items, newest period first, twelve per page. Calculation snapshots/internal metadata are excluded. |

YTD sums approved statements by their scheduled `pay_date` in the requested year through today in the company time zone. It is a payroll summary, not evidence of bank payment. Without a year, the backend uses the current company-local year. Current compensation is the recorded basic/monthly salary; no benefits-based total compensation estimate is fabricated.

The directory is intentionally a limited colleague contact view; employees do not gain the `employees.view`, salary-view or payroll administration permissions. Existing generic profile responses still hide salary unless authorized. Identification Documents reuses the authorized document workflow, filtered to passports, visas, labour cards and Emirates IDs. Document lists require a linked profile for employee-only accounts, and the personal document UI always requests the signed-in employee's records.


### Deployment regression fixes (December 2026)

Leave listing, detail, approval and rejection enforce the assigned role's company, branch, department or self scope for the specific permission. Overlapping pending or approved leave returns 422 before a second balance reservation. Rejected requests do not block resubmission. Attendance corrections reject duplicate pending requests for the same employee/date and reject a linked attendance record with a different date.

Document upload rolls back metadata/audit writes and deletes the uploaded object if persistence fails. Subscription-plan creation records an audit event in the same database transaction.

Payroll prorates basic salary and recurring components to employed dates using the configured day divisor; a complete calendar month receives a complete monthly salary. Approved unpaid leave is deducted for dates within the employment/payroll window. Nonrecurring assignments are included only in the period containing their effective start date. Sick leave uses recorded monthly wage, falling back to basic salary when monthly wage is absent.

### HRM-003: employee compensation writes

`POST /employees`, `PUT /employees/{employee}`, and rehire require existing `payroll.run` whenever a salary key is explicitly supplied, including null, zero or malformed/nested submissions. The permission must cover the employee's company, branch or department; create/update permissions are independently enforced. The accepted employee salary fields remain `basic_salary` and `monthly_salary`; rehire accepts `basic_salary`. Unsupported `salary`, `compensation`, `salary_components` and `employee_salary_components` containers/aliases are rejected. Salary-component assignment continues through its dedicated authorized endpoint.

Unauthorized compensation submissions return the standard 403 authorization envelope before any employee/service-period creation. Clients without compensation permission must omit salary keys entirely. Existing employee update/rehire salary writes and employee API/audit salary visibility now enforce organizational scope as well as permission.

Authenticated-user responses add optional `compensation_scopes`: an array of existing payroll grants containing `scope`, `company_id`, `branch_id` and `department_id`. Frontend controls use these grants; server authorization remains authoritative. Existing response envelopes and permission names are unchanged.

### HRM-020: payroll generation contention

`POST /payroll-periods/{id}/run` now locks and revalidates the period on the active client database before replacing payslips. An overlapping PostgreSQL generation lock returns HTTP 409 with `{"success":false,"message":"Payroll generation is already in progress. Retry after it completes."}`. Unlocked draft/processed periods still support legitimate later regeneration (200); approved/locked periods remain ineligible (422). Each successful generation records its run audit inside the same transaction. A failed run rolls back the previous slip replacement, generated items, status and audit changes. Approval also uses the period row lock.

### HRM-010: atomic leave approval and rejection

`POST /leave-requests/{id}/approve` and `/reject` lock the employee, reload/lock the request on the active client database, then revalidate permissions, company/employee scope and pending status. A completed competing transition returns the existing 422 business response without changing balances, pay rows, status events or audits. Balance reservation/consumption/release, sick-pay calculation, the decision event and audit commit or roll back together. Lock order is employee, request, then ascending balance years; entitlement and reservation writers share the employee lock. Cancellation is not currently exposed as an endpoint.

### HRM-019: atomic attendance correction decisions

Approval/rejection of `/attendance-correction-requests/{id}` now re-fetches and locks the correction on its tenant connection, with company/permission/employee-scope and pending-state validation. Lock order is employee, correction, attendance. Attendance mutation/creation, correction decision and their audits commit or roll back together. A repeated/competing decision on the same correction returns the existing 422 business response. Linked attendance company, employee and date are revalidated at approval; deleted logical entries return 422 without recreation or resurrection. The original duplicate-submission and date checks remain. Employee-filtered lists now use the requested employee ID rather than its boolean truth value.

### HRM-021: required employee revision

Employee resources now expose integer `version`. `PUT /employees/{id}` requires the version received when the employee was read. Missing/null/invalid versions return validation 422. An atomic ID/version update increments the stored version; stale submissions return 409 with `success:false`, `code:"employee_version_conflict"` and the message `This employee record has changed. Reload the latest information before saving again.` No employee fields, relationships, salary or update audits change on conflict. Unchanged editor saves also verify/advance the revision. Existing lifecycle model updates advance it, so callers must re-read after account linking, onboarding, contract changes, rehire or termination. Clients must never fetch a fresh token merely to retry an old payload silently.

Apply client migration `2026_12_13_000001_add_employee_version` before serving the new backend; deploy the edit form alongside it. Existing client rows initialize to version 1. The UI preserves the unsaved draft on conflict and offers an explicit reload of the latest information.

### HRM-002: reporting manager validation

Employee create/update manager assignments use a shared domain validator. Self-reporting, cycles of any length, already-corrupt cyclic ancestry and managers outside the same client/company are rejected with 422 and `errors.manager_employee_id`. Selected managers must also be visible under existing employee-view organizational permissions. Manager graph writes serialize inside the tenant transaction before validating ancestry; existing required employee versions still apply to updates. No hierarchy depth cap is imposed. The manager dropdown excludes self/visible descendants/cyclic candidates where possible, but server validation covers the complete company graph. Operators can run read-only `php artisan clients:reporting-cycles CLIENT_SIGN_IN_CODE` to list existing cycles without changing data.

### HRM-001: referenced organization deletion

`DELETE /branches/{id}`, `/departments/{id}` and `/job-titles/{id}` return **409** with `success:false` and `message:"This record is still referenced. Reassign its dependencies before deleting it."` while employee or applicable organizational/policy/role dependencies remain. Historical soft-deleted references also count. Empty structures retain the existing 200 success response; a completed repeated deletion returns 404. Deletion and its audit share a tenant transaction. Employee branch/department/job-title assignments and branch assignments by departments, MoHRE establishments and temporary workers serialize with deletion using tenant-local company locks, then validate availability/company ownership. No automatic reassignment or deletion of dependents occurs. Keep historically referenced structures inactive when reassignment is inappropriate. See [current defect status](defects/README.md) and [HRM-001 report](defects/hrm-001.md).

### HRM-004: attendance business dates

Login and `GET /me` add `timezone` to each authorized `data.user.companies` entry. This lets HR and employee accounts use their company timezone without granting access to the full company-settings endpoint. Existing membership and tenant isolation remain authoritative. `PUT /company` rejects invalid timezone names with field-level 422 validation. Attendance and correction `date` values remain date-only `YYYY-MM-DD` strings; the backend never shifts them as UTC timestamps. HR/self-service form defaults use the selected company's timezone, refresh when opening/resetting a form and preserve explicit draft/edit dates. Missing or legacy invalid timezone metadata falls back to `Asia/Dubai`, never the viewing browser's timezone. See [HRM-004](defects/hrm-004.md).

## Self-service attendance punches

- `GET /api/self/attendance/punch` returns the company-local date, today's attendance record when present, and whether the signed-in employee may punch in or out.
- `POST /api/self/attendance/punch` accepts `action` as `in` or `out`. It derives the employee, company, date and time on the server. The company must enable the feature, and the employee must be active. Repeated punches and attempts to replace an existing attendance record return 409. Punch-out applies to a self-service punch from the same company-local day. Use an attendance correction for overnight or missed punches.
- `PUT /api/company` optionally accepts the boolean `self_service_punch_enabled`. The setting defaults to off in the client migration. A company-wide administrator or platform administrator working in the selected tenant may change it in Company settings.

## Leave amendments and cancellation

- `PUT /api/leave-requests/{id}` takes leave type, date range, optional reason and optional medical document. An employee can amend their own pending request. A company or platform administrator with approval permission can amend an approved request before it starts, provided neither date range has generated payroll. The request keeps its approval and the transaction updates balance allocations, sick-pay calculations, timeline and audit history.
- `POST /api/leave-requests/{id}/cancel` lets the employee cancel their own pending request. Cancellation releases the reserved balance and preserves the request and its timeline. Approval and cancellation serialize on the same employee and request rows.

## Employee email invitations

- `POST /api/employees/{id}/invitations` is available to authorized company administrators and platform support when email invitations are enabled. It sends a single-use, 24-hour link to the employee's saved work email, or personal email when work email is absent. A successful response includes the expiry. Issuing a replacement revokes the previous pending link.
- `POST /api/employee-invitations/accept` takes `client_code`, `token`, `username`, `password` and `password_confirmation`. The token is stored only as a digest in its tenant and can be used once. Account creation sets the employee self scope. Existing administrator-created accounts use the normal account creation endpoint.
