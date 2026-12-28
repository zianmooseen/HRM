<template>
  <section class="page dashboard-page">
    <template v-if="isEmployeeSelfService">
      <header class="dashboard-hero">
        <div>
          <h1>{{ $t("Welcome back,") }} {{ employeeDashboard?.employee.display_name || auth.user?.name }}</h1>
          <p class="muted">{{ $t("Your personal HR workspace.") }}</p>
        </div>
        <div class="hero-actions">
          <NuxtLink class="primary-action" to="/my/leave">{{ $t("Request Leave") }}</NuxtLink>
          <NuxtLink class="ghost-action" to="/my/attendance">{{ $t("My Attendance") }}</NuxtLink>
        </div>
      </header>

      <p v-if="loading" class="loading-state">{{ $t("Loading your dashboard...") }}</p>
      <p v-else-if="error" class="error">{{ $t(error) }}</p>

      <template v-else-if="employeeDashboard">
        <section class="metric-grid employee-metrics">
          <article class="metric-card metric-card-feature">
            <div class="metric-topline">
              <span>{{ $t("Today") }}</span>
              <NuxtLink to="/my/attendance" :aria-label="$t('Open my attendance')">></NuxtLink>
            </div>
            <strong>{{ employeeDashboard.attendance_today ? $t(label(employeeDashboard.attendance_today.status)) : $t("Not recorded") }}</strong>
            <small>
              {{ employeeDashboard.attendance_today?.check_in || '-' }} {{ $t("to") }}
              {{ employeeDashboard.attendance_today?.check_out || '-' }}
            </small>
          </article>

          <article class="metric-card">
            <div class="metric-topline">
              <span>{{ $t("Pending Leave") }}</span>
              <NuxtLink to="/my/leave" :aria-label="$t('Open my leave')">></NuxtLink>
            </div>
            <strong>{{ employeeDashboard.leave.pending_requests }}</strong>
            <small>{{ employeeDashboard.leave.approved_upcoming }} {{ $t("approved upcoming") }}</small>
          </article>

          <article class="metric-card">
            <div class="metric-topline">
              <span>{{ $t("Documents") }}</span>
              <NuxtLink to="/my/documents" :aria-label="$t('Open my documents')">></NuxtLink>
            </div>
            <strong>{{ employeeDashboard.documents.total }}</strong>
            <small>{{ employeeDashboard.documents.expiring_soon }} {{ $t("expiring within 60 days") }}</small>
          </article>

          <article class="metric-card">
            <div class="metric-topline">
              <span>{{ $t("Corrections") }}</span>
              <NuxtLink to="/my/attendance" :aria-label="$t('Open attendance corrections')">></NuxtLink>
            </div>
            <strong>{{ employeeDashboard.pending_attendance_corrections }}</strong>
            <small>{{ $t("Attendance requests pending") }}</small>
          </article>
        </section>

        <section class="employee-dashboard-grid">
          <section class="panel">
            <header>
              <div>
                <h2>{{ $t("My Employment") }}</h2>
                <p class="muted">{{ $t("Your current organization details.") }}</p>
              </div>
              <NuxtLink to="/my/profile">{{ $t("View profile") }}</NuxtLink>
            </header>
            <dl class="employee-summary">
              <dt>{{ $t("Employee code") }}</dt>
              <dd>{{ employeeDashboard.employee.employee_code }}</dd>
              <dt>{{ $t("Status") }}</dt>
              <dd>{{ $t(label(employeeDashboard.employee.status)) }}</dd>
              <dt>{{ $t("Branch") }}</dt>
              <dd>{{ employeeDashboard.employee.branch?.name || '-' }}</dd>
              <dt>{{ $t("Department") }}</dt>
              <dd>{{ employeeDashboard.employee.department?.name || '-' }}</dd>
              <dt>{{ $t("Job title") }}</dt>
              <dd>{{ employeeDashboard.employee.job_title?.title || '-' }}</dd>
              <dt>{{ $t("Hire date") }}</dt>
              <dd>{{ employeeDashboard.employee.hire_date || '-' }}</dd>
            </dl>
          </section>

          <section class="panel">
            <header>
              <div>
                <h2>{{ $t("Recent Leave") }}</h2>
                <p class="muted">{{ $t("Your latest requests.") }}</p>
              </div>
              <NuxtLink to="/my/leave">{{ $t("Manage leave") }}</NuxtLink>
            </header>
            <div v-if="employeeDashboard.leave.recent_requests.length" class="reminder-list">
              <article
                v-for="request in employeeDashboard.leave.recent_requests"
                :key="request.id"
                class="reminder-row"
              >
                <span>
                  <strong>{{ request.type || $t("Leave") }}</strong>
                  <small>{{ request.start_date }} {{ $t("to") }} {{ request.end_date }}</small>
                </span>
                <em>{{ $t(label(request.status)) }}</em>
              </article>
            </div>
            <p v-else class="muted empty-state">{{ $t("No leave requests yet.") }}</p>
          </section>
        </section>
      </template>
    </template>

    <template v-else>
      <header class="dashboard-hero">
      <div>
        <h1>{{ $t("Dashboard") }}</h1>
        <p class="muted">
          {{ dashboardScopeLabel }}
        </p>
      </div>
      <div class="hero-actions">
        <NuxtLink class="primary-action" to="/employees/create">{{ $t("Add Employee") }}</NuxtLink>
        <NuxtLink class="ghost-action" to="/reports/compliance">{{ $t("Compliance Reports") }}</NuxtLink>
      </div>
    </header>

    <p v-if="loading" class="loading-state">{{ $t("Loading dashboard...") }}</p>
    <p v-else-if="error" class="error">{{ $t(error) }}</p>

    <template v-else-if="dashboard">
      <section v-if="!organizationScope.enabled" class="scope-panel">
        <label v-if="dashboard.scope.can_select_company">
          {{ $t("Organization") }}
          <select v-model.number="selectedCompanyId" @change="changeCompany">
            <option v-for="company in dashboard.scope.companies" :key="company.id" :value="company.id">
              {{ company.name }}
            </option>
          </select>
        </label>
        <label>
          {{ $t("Branch") }}
          <select v-model="selectedBranchId" @change="loadDashboard">
            <option value="">{{ $t("All branches") }}</option>
            <option v-for="branch in dashboard.scope.branches" :key="branch.id" :value="String(branch.id)">
              {{ branch.name }} ({{ branch.code }})
            </option>
          </select>
        </label>
      </section>

      <section class="metric-grid">
        <article class="metric-card metric-card-feature">
          <div class="metric-topline">
            <span>{{ $t("Active Employees") }}</span>
            <NuxtLink to="/employees" :aria-label="$t('Open employees')">></NuxtLink>
          </div>
          <strong>{{ dashboard.employee_counts.active }}</strong>
          <small>{{ dashboard.employee_counts.total }} {{ $t("total employee records") }}</small>
        </article>

        <article class="metric-card">
          <div class="metric-topline">
            <span>{{ $t("Onboarding") }}</span>
            <NuxtLink to="/onboarding" :aria-label="$t('Open onboarding')">></NuxtLink>
          </div>
          <strong>{{ dashboard.employee_counts.onboarding }}</strong>
          <small>{{ $t("Employees in setup") }}</small>
        </article>

        <article class="metric-card">
          <div class="metric-topline">
            <span>{{ $t("Pending Leave") }}</span>
            <NuxtLink to="/leave" :aria-label="$t('Open leave')">></NuxtLink>
          </div>
          <strong>{{ dashboard.leave.pending_requests }}</strong>
          <small>{{ $t("Requests awaiting action") }}</small>
        </article>

        <article class="metric-card">
          <div class="metric-topline">
            <span>{{ $t("Attendance Today") }}</span>
            <NuxtLink to="/attendance" :aria-label="$t('Open attendance')">></NuxtLink>
          </div>
          <strong>{{ dashboard.attendance_today.recorded }}</strong>
          <small>{{ dashboard.attendance_today.present }} {{ $t("present,") }} {{ dashboard.attendance_today.late }} {{ $t("late") }}</small>
        </article>
      </section>

      <section class="dashboard-layout">
        <div class="main-column">
          <section class="panel">
            <header>
              <div>
                <h2>{{ $t("Contract Reminders") }}</h2>
                <p class="muted">{{ $t("Fixed-term contracts needing review in the next 60 days.") }}</p>
              </div>
              <NuxtLink to="/employees">{{ $t("View employees") }}</NuxtLink>
            </header>

            <div v-if="dashboard.alerts.contracts_expiring.length > 0" class="reminder-list">
              <NuxtLink
                v-for="employee in dashboard.alerts.contracts_expiring"
                :key="employee.id"
                class="reminder-row"
                :to="`/employees/${employee.id}`"
              >
                <span>
                  <strong>{{ employee.display_name }}</strong>
                  <small>{{ $t("Contract ends") }} {{ employee.contract_end_date }}</small>
                </span>
                <em>{{ employee.days_remaining }} {{ $t("days") }}</em>
              </NuxtLink>
            </div>
            <p v-else class="muted empty-state">{{ $t("No contracts expiring in the next 60 days.") }}</p>
          </section>

          <section class="panel activity-panel">
            <header>
              <div>
                <h2>{{ $t("Recent Activity") }}</h2>
                <p class="muted">{{ $t("Latest company audit events.") }}</p>
              </div>
              <NuxtLink to="/platform/audit-logs">{{ $t("Audit logs") }}</NuxtLink>
            </header>
            <div v-if="dashboard.recent_audit_logs.length > 0" class="activity-list">
              <article v-for="log in dashboard.recent_audit_logs" :key="`${log.action}-${log.auditable_id}-${log.created_at}`" class="activity-row">
                <span class="activity-dot"></span>
                <div>
                  <strong>{{ actionLabel(log.action) }}</strong>
                  <small>{{ log.auditable_type }} #{{ log.auditable_id }} - {{ log.created_at }}</small>
                </div>
              </article>
            </div>
            <p v-else class="muted empty-state">{{ $t("No audit events recorded yet.") }}</p>
          </section>

          <section class="panel qa-panel">
            <header>
              <div>
                <h2>{{ $t("Q&A") }}</h2>
                <p class="muted">{{ $t("Common dashboard questions and the next action to take.") }}</p>
              </div>
            </header>

            <div class="qa-list">
              <details v-for="item in dashboardQuestions" :key="item.question">
                <summary>{{ $t(item.question) }}</summary>
                <p>{{ item.answer }}</p>
                <NuxtLink :to="item.to">{{ $t(item.action) }}</NuxtLink>
              </details>
            </div>
          </section>
        </div>

        <aside class="side-column">
          <section class="panel focus-panel">
            <h2>{{ $t("Payroll") }}</h2>
            <strong>{{ $t(payrollStatus) }}</strong>
            <p class="muted">{{ payrollPeriodLabel }}</p>
            <NuxtLink to="/payroll">{{ $t("Open payroll") }}</NuxtLink>
          </section>

          <section class="panel focus-panel" :class="`wps-${dashboard.wps.compliance_status}`">
            <h2>{{ $t("WPS Readiness") }}</h2>
            <strong>{{ wpsReadinessPercent }}%</strong>
            <p class="muted">
              {{ dashboard.wps.ready_employees }} {{ $t("of") }} {{ dashboard.wps.active_employees }} {{ $t("employees ready") }}
            </p>
            <p v-if="dashboard.wps.employees_missing_details > 0" class="wps-warning">
              {{ dashboard.wps.employees_missing_details }} {{ $t("employee(s) need WPS details.") }}
            </p>
            <p v-if="dashboard.wps.payment_due_date" class="muted">
              {{ $t("Due") }} {{ dashboard.wps.payment_due_date }} · {{ $t(label(dashboard.wps.compliance_status)) }}
            </p>
            <NuxtLink to="/payroll">{{ $t("Open WPS payroll") }}</NuxtLink>
          </section>

          <section class="panel project-list">
            <header>
              <h2>{{ $t("Operations") }}</h2>
              <NuxtLink to="/leave">{{ $t("Review") }}</NuxtLink>
            </header>
            <div class="operation-row">
              <span class="operation-icon icon-leave"></span>
              <div>
                <strong>{{ $t("Approved Leave") }}</strong>
                <small>{{ dashboard.leave.approved_this_month }} {{ $t("this month") }}</small>
              </div>
            </div>
            <div class="operation-row">
              <span class="operation-icon icon-absent"></span>
              <div>
                <strong>{{ $t("Absent Today") }}</strong>
                <small>{{ dashboard.attendance_today.absent }} {{ $t("employee records") }}</small>
              </div>
            </div>
            <div class="operation-row">
              <span class="operation-icon icon-remote"></span>
              <div>
                <strong>{{ $t("Remote Today") }}</strong>
                <small>{{ dashboard.attendance_today.remote }} {{ $t("employee records") }}</small>
              </div>
            </div>
            <div class="operation-row">
              <span class="operation-icon icon-onleave"></span>
              <div>
                <strong>{{ $t("On Leave Today") }}</strong>
                <small>{{ dashboard.attendance_today.on_leave }} {{ $t("employee records") }}</small>
              </div>
            </div>
          </section>

          <section class="compliance-card">
            <h2>{{ $t("Emiratisation") }}</h2>
            <strong>{{ $t(emiratisationStatus) }}</strong>
            <p>{{ emiratisationDetail }}</p>
            <NuxtLink to="/settings/emiratisation">{{ $t("Open compliance") }}</NuxtLink>
          </section>

          <section class="panel document-panel">
            <header>
              <h2>{{ $t("Documents") }}</h2>
              <NuxtLink to="/employees">{{ $t("Files") }}</NuxtLink>
            </header>
            <div v-if="dashboard.alerts.documents_expiring.length > 0" class="document-list">
              <NuxtLink
                v-for="document in dashboard.alerts.documents_expiring.slice(0, 5)"
                :key="document.id"
                class="document-row"
                :to="`/employees/${document.employee_id}`"
              >
                <span>{{ document.title }}</span>
                <small>{{ document.expiry_date }}</small>
              </NuxtLink>
            </div>
            <p v-else class="muted empty-state">{{ $t("No documents expiring soon.") }}</p>
          </section>
        </aside>
      </section>
      </template>
    </template>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })
const { t } = useInterfaceLanguage()

interface DashboardSummary {
  scope: {
    level: 'organization' | 'branch'
    company: {
      id: number
      name: string
    }
    branch: {
      id: number
      name: string
      code: string
    } | null
    companies: Array<{
      id: number
      name: string
    }>
    branches: Array<{
      id: number
      name: string
      code: string
    }>
    can_select_company: boolean
  }
  employee_counts: {
    active: number
    onboarding: number
    terminated: number
    draft: number
    total: number
  }
  attendance_today: {
    date: string
    recorded: number
    present: number
    late: number
    absent: number
    on_leave: number
    remote: number
  }
  leave: {
    pending_requests: number
    approved_this_month: number
  }
  payroll: {
    latest_period: {
      id: number
      period_start: string
      period_end: string
      pay_date: string
      status: string
    } | null
  }
  wps: {
    company_setup_complete: boolean
    missing_company_fields: string[]
    active_employees: number
    ready_employees: number
    employees_missing_details: number
    missing_employees: Array<{
      id: number
      employee_code: string
      display_name: string
      missing_fields: string[]
    }>
    latest_batch_status: string | null
    latest_batch_id: number | null
    payment_due_date: string | null
    days_after_due: number | null
    compliance_status: string
  }
  compliance: {
    latest_emiratisation_snapshot: {
      snapshot_date: string
      compliance_status: string
      required_uae_citizens: number
      missing_uae_citizens: number
      estimated_contribution_amount: string | number
    } | null
  }
  alerts: {
    contracts_expiring: Array<{
      id: number
      display_name: string
      contract_end_date: string
      days_remaining: number
    }>
    documents_expiring: Array<{
      id: number
      employee_id: number
      employee_name: string | null
      title: string
      document_type: string
      expiry_date: string
      days_remaining: number
    }>
  }
  recent_audit_logs: Array<{
    created_at: string
    action: string
    auditable_type: string
    auditable_id: number | null
    actor_user_id: number | null
  }>
}

interface EmployeeDashboardSummary {
  employee: {
    id: number
    employee_code: string
    display_name: string
    status: string
    hire_date: string | null
    branch?: { name: string } | null
    department?: { name: string } | null
    job_title?: { title: string } | null
  }
  attendance_today: {
    status: string
    check_in: string | null
    check_out: string | null
  } | null
  leave: {
    pending_requests: number
    approved_upcoming: number
    recent_requests: Array<{
      id: number
      type: string | null
      start_date: string
      end_date: string
      status: string
    }>
  }
  documents: {
    total: number
    expiring_soon: number
  }
  pending_attendance_corrections: number
}

const auth = useAuthStore()
const organizationScope = useOrganizationScopeStore()
const api = useApiClient()
const dashboard = ref<DashboardSummary | null>(null)
const employeeDashboard = ref<EmployeeDashboardSummary | null>(null)
const loading = ref(true)
const error = ref('')
const selectedCompanyId = ref<number | null>(null)
const selectedBranchId = ref('')
const isEmployeeSelfService = computed(() =>
  auth.hasRole('employee')
  && !['super_admin', 'company_admin', 'hr_manager', 'payroll_manager', 'department_manager']
    .some((role) => auth.hasRole(role)),
)

const dashboardScopeLabel = computed(() => {
  const scope = dashboard.value?.scope

  if (!scope) {
    return 'Plan, prioritize, and manage UAE HR operations with clarity.'
  }

  return scope.branch
    ? `${scope.company.name} · ${scope.branch.name} branch metrics`
    : `${scope.company.name} · organization-wide metrics`
})

const payrollStatus = computed(() => {
  const status = dashboard.value?.payroll.latest_period?.status
  return status ? label(status) : 'Not run'
})
const payrollPeriodLabel = computed(() => {
  const period = dashboard.value?.payroll.latest_period

  return period ? t('{0} to {1}', [period.period_start, period.period_end]) : t('No payroll period yet')
})
const wpsReadinessPercent = computed(() => {
  const wps = dashboard.value?.wps

  if (!wps?.active_employees) {
    return wps?.company_setup_complete ? 100 : 0
  }

  return Math.round((wps.ready_employees / wps.active_employees) * 100)
})
const emiratisationStatus = computed(() => {
  const status = dashboard.value?.compliance.latest_emiratisation_snapshot?.compliance_status
  return status ? label(status) : 'Needs review'
})
const emiratisationDetail = computed(() => {
  const snapshot = dashboard.value?.compliance.latest_emiratisation_snapshot

  if (!snapshot) {
    return t('No saved snapshot')
  }

  return t('{0} missing of {1} required', [snapshot.missing_uae_citizens, snapshot.required_uae_citizens])
})
const dashboardQuestions = computed(() => [
  {
    question: 'What should I set up first?',
    answer: t("Start with company settings, branches, departments, and job titles. After that, create employees and assign onboarding tasks so attendance, leave, and payroll have clean source data."),
    action: 'Open company settings',
    to: '/settings/company',
  },
  {
    question: 'How do I add a new employee?',
    answer: t("Use Add Employee to create the HR profile, assign the branch, department, job title, manager, contract dates, and salary basis before moving into onboarding."),
    action: 'Add employee',
    to: '/employees/create',
  },
  {
    question: 'Who is still in onboarding?',
    answer: t("{0} employee record(s) are currently in onboarding. Open Onboarding to review templates, generated tasks, and case progress.", [dashboard.value?.employee_counts.onboarding ?? 0]),
    action: 'Open onboarding',
    to: '/onboarding',
  },
  {
    question: 'Which employees are missing documents?',
    answer: t("Open employee records and review each employee file. Required document collection is handled through employee documents and onboarding tasks."),
    action: 'View employees',
    to: '/employees',
  },
  {
    question: 'Which contracts are expiring soon?',
    answer: t("{0} contract(s) need review in the next 60 days. Open the employee profile to extend the contract, renew the service period, or prepare termination.", [dashboard.value?.alerts.contracts_expiring.length ?? 0]),
    action: 'Review contracts',
    to: '/employees',
  },
  {
    question: 'Who is absent today?',
    answer: t("{0} employee record(s) are marked absent today. Open Attendance to inspect records by date, employee, or department.", [dashboard.value?.attendance_today.absent ?? 0]),
    action: 'Open attendance',
    to: '/attendance',
  },
  {
    question: 'Who has missing check-out times?',
    answer: t("Use the Attendance page to filter today or a selected date range, then inspect incomplete records and correct them through the manual attendance flow."),
    action: 'Check attendance',
    to: '/attendance',
  },
  {
    question: 'Which branch has the most attendance issues?',
    answer: t("Attendance records are ready for branch-level review. Open Attendance and compare records using employee branch and department filters."),
    action: 'Review attendance',
    to: '/attendance',
  },
  {
    question: 'How do I handle pending leave?',
    answer: t("{0} leave request(s) are waiting for review. Open Leave to approve, reject, or inspect balances before deciding.", [dashboard.value?.leave.pending_requests ?? 0]),
    action: 'Review leave requests',
    to: '/leave',
  },
  {
    question: 'How do I check attendance issues?',
    answer: t("{0} absent, {1} late, and {2} remote record(s) are visible today. Open Attendance to filter or correct records.", [dashboard.value?.attendance_today.absent ?? 0, dashboard.value?.attendance_today.late ?? 0, dashboard.value?.attendance_today.remote ?? 0]),
    action: 'Open attendance',
    to: '/attendance',
  },
  {
    question: 'Who is currently on leave?',
    answer: t("{0} employee record(s) are marked on leave today. Open Leave to review approved requests and balances.", [dashboard.value?.attendance_today.on_leave ?? 0]),
    action: 'Open leave',
    to: '/leave',
  },
  {
    question: 'Who has low annual leave balance?',
    answer: t("Open Leave to review employee balances before approving requests. This helps avoid approving more paid annual leave than the available balance."),
    action: 'Review leave balances',
    to: '/leave',
  },
  {
    question: 'Are public holidays counted correctly in leave?',
    answer: t("Public holiday treatment is controlled by company compliance settings and public holiday records. Review both before running final leave calculations."),
    action: 'Open public holidays',
    to: '/settings/public-holidays',
  },
  {
    question: 'How do I follow up expiring documents?',
    answer: t("{0} document(s) are expiring soon. Open the employee file and upload a replacement document when available.", [dashboard.value?.alerts.documents_expiring.length ?? 0]),
    action: 'Open employee files',
    to: '/employees',
  },
  {
    question: 'Which documents expire in the next 30 days?',
    answer: t("{0} document(s) are listed as expiring soon. Open employee files to replace passports, visas, labor cards, or other tracked documents.", [dashboard.value?.alerts.documents_expiring.length ?? 0]),
    action: 'Review documents',
    to: '/employees',
  },
  {
    question: 'How do I continue payroll work?',
    answer: t("The latest payroll status is {0}. Open Payroll to run, review, approve, or prepare WPS output.", [t(payrollStatus.value)]),
    action: 'Open payroll',
    to: '/payroll',
  },
  {
    question: 'Is payroll ready to run this month?',
    answer: t("The latest payroll period is {0} with status {1}. Check employee salary components and attendance before running payroll.", [payrollPeriodLabel.value, t(payrollStatus.value)]),
    action: 'Open payroll',
    to: '/payroll',
  },
  {
    question: 'Which employees are missing salary components?',
    answer: t("Open Payroll to review salary setup. Basic salary and allowances should be configured before running payslips or final settlement."),
    action: 'Review payroll setup',
    to: '/payroll',
  },
  {
    question: 'Are there unpaid final settlements?',
    answer: t("Open Payroll and review employees with termination records. Final settlement should include gratuity, unused annual leave, deductions, and any pending pay."),
    action: 'Open payroll',
    to: '/payroll',
  },
  {
    question: 'Which payslips are pending approval?',
    answer: t("Use Payroll to inspect the latest payroll period, review generated payslips, and approve or rerun payroll when corrections are needed."),
    action: 'Review payslips',
    to: '/payroll',
  },
  {
    question: 'How do I review Emiratisation risk?',
    answer: t("Current Emiratisation status is {0}. Open Emiratisation to review missing UAE citizen counts and update snapshots.", [t(emiratisationStatus.value)]),
    action: 'Open Emiratisation',
    to: '/settings/emiratisation',
  },
  {
    question: 'Are we compliant with Emiratisation?',
    answer: t("Current Emiratisation status is {0}. {1}. Review the snapshot and mark it for review if company records differ from MoHRE.", [t(emiratisationStatus.value), emiratisationDetail.value]),
    action: 'Review Emiratisation',
    to: '/settings/emiratisation',
  },
  {
    question: 'Which employees are missing UAE labor data?',
    answer: t("Open Employees and review nationality, UAE citizen status, skill level, work permit type, and salary details used by compliance calculations."),
    action: 'Review employees',
    to: '/employees',
  },
  {
    question: 'Are public holidays configured for this year?',
    answer: t("Open Public Holidays and verify this year’s UAE holidays before approving leave or running payroll calculations."),
    action: 'Open public holidays',
    to: '/settings/public-holidays',
  },
  {
    question: 'How do I start a guided tour?',
    answer: t("Use the Guide button in the left sidebar. The tour highlights the current page flow and points you to the controls that matter for that feature."),
    action: 'Stay on dashboard',
    to: '/',
  },
  {
    question: 'Which module needs attention today?',
    answer: t("Start with pending leave, attendance exceptions, expiring contracts, expiring documents, payroll status, and Emiratisation status. Those are the dashboard signals most likely to need action."),
    action: 'Review dashboard',
    to: '/',
  },
])

onMounted(() => {
  if (isEmployeeSelfService.value) {
    loadEmployeeDashboard()
    return
  }

  loadDashboard()
})

async function loadEmployeeDashboard() {
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<{ dashboard: EmployeeDashboardSummary }>('/self/dashboard')
    employeeDashboard.value = response.data.dashboard
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to load your dashboard.')
  } finally {
    loading.value = false
  }
}

async function loadDashboard() {
  loading.value = true
  error.value = ''

  try {
    // Feature flow step 1: the dashboard consumes a single backend summary so module counts stay consistent.
    const params = new URLSearchParams()

    if (!organizationScope.enabled && selectedCompanyId.value) {
      params.set('company_id', String(selectedCompanyId.value))
    }

    if (!organizationScope.enabled && selectedBranchId.value) {
      params.set('branch_id', selectedBranchId.value)
    }

    const query = params.size ? `?${params.toString()}` : ''
    const response = await api.get<{ dashboard: DashboardSummary }>(`/dashboard${query}`)
    dashboard.value = response.data.dashboard
    selectedCompanyId.value = response.data.dashboard.scope.company.id
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to load dashboard.')
  } finally {
    loading.value = false
  }
}

async function changeCompany() {
  selectedBranchId.value = ''
  await loadDashboard()
}

function actionLabel(value: string) {
  return label(value.replace(/\./g, ' '))
}

function label(value: string) {
  return value
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (char) => char.toUpperCase())
}

</script>

<style scoped>
.dashboard-page {
  gap: 24px;
  font-family: var(--font-ui);
}

.scope-panel {
  display: grid;
  grid-template-columns: repeat(2, minmax(220px, 320px)) 1fr;
  align-items: end;
  gap: 16px;
  border: 1px solid var(--color-border);
  border-radius: 10px;
  background: #ffffff;
  padding: 18px;
}

.scope-panel label {
  display: grid;
  gap: 6px;
  color: var(--color-text);
  font-weight: 700;
}

.scope-panel select {
  min-height: 42px;
}

.scope-panel p {
  margin: 0;
}

.employee-dashboard-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 22px;
}

.employee-summary {
  display: grid;
  grid-template-columns: minmax(130px, 0.6fr) 1fr;
  gap: 12px 18px;
  margin: 0;
}

.employee-summary dt {
  color: var(--color-muted);
}

.employee-summary dd {
  margin: 0;
  color: var(--color-text);
  font-weight: 400;
}

.wps-warning {
  color: #8b1830;
  font-weight: 700;
}

.muted {
  margin: 8px 0 0;
  color: var(--color-muted);
  font-size: 1.05rem;
  font-weight: 400;
  line-height: 1.35;
}

.dashboard-hero {
  align-items: flex-start;
}

.dashboard-hero h1 {
  color: var(--color-text);
  font-size: clamp(1.65rem, 2.2vw, 2.25rem);
  font-weight: 700;
  letter-spacing: 0;
  line-height: 1.25;
}

.hero-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 14px;
}

.primary-action,
.ghost-action {
  min-height: 52px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 999px;
  padding: 0 28px;
  font-size: 1rem;
  font-weight: 500;
}

.primary-action {
  background: var(--color-accent);
  color: #ffffff;
}

.ghost-action {
  border: 1px solid var(--color-accent);
  color: var(--color-accent);
}

.metric-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 16px;
}

.metric-card,
.panel {
  display: grid;
  gap: 14px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-card);
  background: #ffffff;
  box-shadow: none;
  padding: 26px;
}

.metric-card-feature {
  background: white;
  color: var(--color-text);
}

.metric-topline {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  color: inherit;
  font-size: 1.05rem;
  font-weight: 500;
}

.metric-topline a {
  width: 42px;
  height: 42px;
  display: grid;
  place-items: center;
  flex: 0 0 auto;
  border: 1px solid currentColor;
  border-radius: 999px;
  background: #ffffff;
  color: var(--color-text);
  font-weight: 800;
}

.metric-card strong {
  color: var(--color-text);
  font-size: clamp(2rem, 3.2vw, 3rem);
  font-weight: 500;
  letter-spacing: 0;
  line-height: 1.2;
}

.metric-card-feature strong { color: var(--color-text); }

.metric-card small {
  color: var(--color-muted);
  font-size: 0.94rem;
  font-weight: 400;
}

.dashboard-layout {
  display: grid;
  grid-template-columns: minmax(0, 1.7fr) minmax(260px, 1fr);
  gap: 18px;
  align-items: start;
}

.main-column,
.side-column {
  display: grid;
  gap: 18px;
}

.panel > header {
  align-items: center;
}

.panel h2,
.compliance-card h2 {
  margin: 0;
  color: var(--color-text);
  font-size: 1.35rem;
  font-weight: 700;
  line-height: 1.15;
}

.panel header a,
.focus-panel a,
.compliance-card a {
  color: var(--color-accent);
  font-size: 0.96rem;
  font-weight: 500;
}

.reminder-list,
.activity-list,
.document-list,
.project-list,
.qa-list {
  display: grid;
  gap: 12px;
}

.qa-list details {
  border-bottom: 1px solid var(--color-border);
  padding-bottom: 12px;
}

.qa-list summary {
  color: var(--color-text);
  cursor: pointer;
  font-size: 1rem;
  font-weight: 500;
  line-height: 1.25;
}

.qa-list p {
  margin: 8px 0 10px;
  color: var(--color-muted);
  font-size: 0.9rem;
  line-height: 1.45;
}

.qa-list a {
  color: var(--color-accent);
  font-size: 0.9rem;
  font-weight: 500;
}

.reminder-row,
.activity-row,
.operation-row,
.document-row {
  display: flex;
  align-items: center;
  gap: 12px;
}

.reminder-row,
.document-row {
  justify-content: space-between;
  border-bottom: 1px solid var(--color-border);
  padding-bottom: 12px;
}

.reminder-row span,
.document-row {
  min-width: 0;
}

.reminder-row strong,
.activity-row strong,
.operation-row strong,
.document-row span {
  display: block;
  color: var(--color-text);
  font-size: 1rem;
  font-weight: 400;
  line-height: 1.25;
}

.reminder-row small,
.activity-row small,
.operation-row small,
.document-row small {
  color: var(--color-muted);
  font-size: 0.86rem;
  font-weight: 400;
}

.reminder-row em {
  border-radius: 999px;
  background: #eef8f1;
  color: #226f47;
  font-size: 0.86rem;
  font-weight: 400;
  font-style: normal;
  padding: 5px 10px;
  white-space: nowrap;
}

.activity-dot,
.operation-icon {
  width: 34px;
  height: 34px;
  flex: 0 0 auto;
  border-radius: 12px;
  background: var(--color-accent);
}

.activity-dot {
  width: 10px;
  height: 10px;
  border-radius: 999px;
}

.operation-icon {
  background: var(--color-accent);
}

.icon-absent {
  background: conic-gradient(from 90deg, #d9a229, #f5d17a, #d9a229);
}

.icon-remote {
  background: conic-gradient(from 90deg, #227b93, #6cd4d6, #227b93);
}

.icon-onleave {
  background: conic-gradient(from 90deg, #5b3f9b, #b9a8ee, #5b3f9b);
}

.focus-panel strong,
.compliance-card strong {
  color: var(--color-accent);
  font-size: 1.85rem;
  font-weight: 500;
  line-height: 1.1;
}

.focus-panel {
  background: #ffffff;
}

.compliance-card {
  display: grid;
  gap: 10px;
  border-radius: var(--radius-card);
  border: 1px solid var(--color-border);
  background: white;
  color: var(--color-text);
  padding: 26px;
  box-shadow: none;
}

.compliance-card h2,
.compliance-card strong,
.compliance-card p,
.compliance-card a {
  color: var(--color-text);
}

.empty-state,
.loading-state {
  border-radius: var(--radius-card);
  background: #ffffff;
  padding: 20px;
}

@media (max-width: 1180px) {
  .metric-grid,
  .dashboard-layout {
    grid-template-columns: 1fr 1fr;
  }

  .main-column {
    grid-column: 1 / -1;
  }
}

@media (max-width: 760px) {
  .dashboard-hero {
    display: grid;
  }

  .hero-actions,
  .metric-grid,
  .dashboard-layout {
    grid-template-columns: 1fr;
  }

  .hero-actions {
    display: grid;
  }

  .scope-panel {
    grid-template-columns: 1fr;
  }

  .employee-dashboard-grid {
    grid-template-columns: 1fr;
  }

}
.metric-card { min-width: 0; min-height: 210px; align-content: start; gap: 22px; }
.metric-card strong { overflow-wrap: anywhere; }
.metric-topline { font-weight: 600; }
.metric-topline a { width: 32px; height: 32px; border: 0; color: var(--color-accent); background: var(--color-accent-soft); }
.panel header a { flex-shrink: 0; }
.compliance-card a { color: var(--color-accent); }
@media (max-width: 600px) { .metric-card { min-height: 180px; } }
</style>
