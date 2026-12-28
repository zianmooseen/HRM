<template>
  <section class="page">
    <header>
      <div>
        <h1>{{ $t("Leave") }}</h1>
        <p class="muted">{{ $t("Submit requests, review approvals, and monitor employee leave balances.") }}</p>
      </div>
    </header>

    <ActionFormPanel v-if="auth.hasPermission('leave.create') || editingId" v-model:open="forms.leave" :action-label="$t('New leave request')" :title="editingId ? $t(&quot;Edit upcoming leave&quot;) : undefined" :busy="saving" @create="resetForm" @cancel="resetForm">
      <form class="form-grid" @submit.prevent="submit">
        <label>
          {{ $t("Employee") }}
          <select v-model.number="form.employee_id" :disabled="Boolean(editingId)" required>
            <option disabled :value="0">{{ $t("Select employee") }}</option>
            <option v-for="employee in employees" :key="employee.id" :value="employee.id">
              {{ employee.display_name }} ({{ employee.employee_code }})
            </option>
          </select>
        </label>
        <label>
          {{ $t("Leave type") }}
          <select v-model.number="form.leave_type_id" required>
            <option disabled :value="0">{{ $t("Select leave type") }}</option>
            <option v-for="leaveType in leaveTypes" :key="leaveType.id" :value="leaveType.id">
              {{ leaveType.name }}
            </option>
          </select>
        </label>
        <label>
          {{ $t("Start date") }}
          <input ref="leaveStartInput" v-model="form.start_date" type="date" required>
        </label>
        <label>
          {{ $t("End date") }}
          <input v-model="form.end_date" type="date" required>
        </label>
        <section v-if="dayCalculation" class="day-preview">
          <strong>{{ dayCalculation.working_days }} {{ $t("balance days") }}</strong>
          <span>{{ dayCalculation.total_days }} {{ $t("calendar days") }}</span>
          <span v-if="dayCalculation.public_holidays_count > 0">
            {{ dayCalculation.public_holidays_count }} {{ $t("public holiday") }}{{ dayCalculation.public_holidays_count === 1 ? '' : 's' }} {{ $t("excluded") }}
          </span>
        </section>
        <p v-if="dayCalculationError" class="error full">{{ $t(dayCalculationError) }}</p>
        <ul v-if="excludedPublicHolidays.length > 0" class="holiday-list full">
          <li v-for="holiday in excludedPublicHolidays" :key="holiday.date">
            {{ holiday.date }} · {{ holiday.name }}
          </li>
        </ul>
        <label v-if="selectedLeaveType?.code === 'sick_leave' || selectedLeaveType?.requires_document">
          {{ $t("Medical certificate") }}
          <select v-model="form.medical_certificate_document_id">
            <option value="">{{ $t("Select uploaded certificate") }}</option>
            <option v-for="document in medicalCertificates" :key="document.id" :value="String(document.id)">
              {{ document.title }} · {{ document.original_file_name }}
            </option>
          </select>
        </label>
        <label class="full">
          {{ $t("Reason") }}
          <textarea v-model="form.reason" rows="3" />
        </label>
        <p v-if="error" class="error">{{ $t(error) }}</p>
        <button type="submit" :disabled="saving">{{ saving ? $t("Saving...") : editingId ? $t("Save changes") : $t("Submit leave request") }}</button>
      </form>
    </ActionFormPanel>

    <section>
      <h2>{{ $t("Pending approvals") }}</h2>
      <p v-if="pendingRequests.length === 0" class="muted">{{ $t("No leave requests are waiting for approval.") }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredPendingRequests" :label="$t('Pending leave requests')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Employee") }}</th>
            <th>{{ $t("Type") }}</th>
            <th>{{ $t("Dates") }}</th>
            <th>{{ $t("Requested") }}</th>
            <th>{{ $t("Available before approval") }}</th>
            <th></th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="pendingColumnFilters.employee" :label="$t('Filter pending employee')" /></th>
            <th><TableColumnFilter v-model="pendingColumnFilters.type" :label="$t('Filter pending leave type')" /></th>
            <th><TableColumnFilter v-model="pendingColumnFilters.dates" :label="$t('Filter pending dates')" /></th>
            <th><TableColumnFilter v-model="pendingColumnFilters.requested" :label="$t('Filter requested days')" /></th>
            <th><TableColumnFilter v-model="pendingColumnFilters.available" :label="$t('Filter available balance')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="request in pageRows" :key="`pending-${request.id}`">
            <td>{{ request.employee?.display_name || '-' }}</td>
            <td>{{ request.leave_type?.name || '-' }}</td>
            <td>{{ request.start_date }} {{ $t("to") }} {{ request.end_date }}</td>
            <td>{{ request.working_days }} {{ $t("days") }}</td>
            <td>{{ availableBeforeApproval(request) }}</td>
            <td class="table-actions">
              <button
                v-if="auth.hasPermission('leave.approve')"
                :data-testid="`leave-approve-${request.id}`"
                type="button"
                class="secondary"
                @click="approve(request)"
              >
                {{ $t("Approve") }}
              </button>
              <button
                v-if="auth.hasPermission('leave.reject')"
                type="button"
                class="danger"
                @click="reject(request)"
              >
                {{ $t("Reject") }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>

    <section>
      <h2>{{ $t("Requests") }}</h2>
      <section class="filters">
        <label>
          {{ $t("Employee") }}
          <select v-model.number="filters.employee_id" @change="loadRequests">
            <option :value="0">{{ $t("All employees") }}</option>
            <option v-for="employee in employees" :key="employee.id" :value="employee.id">
              {{ employee.display_name }}
            </option>
          </select>
        </label>
        <label>
          {{ $t("Status") }}
          <select v-model="filters.status" @change="loadRequests">
            <option value="">{{ $t("All statuses") }}</option>
            <option value="pending">{{ $t("Pending") }}</option>
            <option value="cancelled">{{ $t("Cancelled") }}</option>
            <option value="approved">{{ $t("Approved") }}</option>
            <option value="rejected">{{ $t("Rejected") }}</option>
          </select>
        </label>
      </section>

      <p v-if="actionError" class="error">{{ $t(actionError) }}</p>
      <p v-if="loading">{{ $t("Loading leave requests...") }}</p>
      <p v-else-if="loadError" class="error">{{ $t(loadError) }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredRequests" :label="$t('Leave requests')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Employee") }}</th>
            <th>{{ $t("Type") }}</th>
            <th>{{ $t("Dates") }}</th>
            <th>{{ $t("Days") }}</th>
            <th>{{ $t("Status") }}</th>
            <th>{{ $t("Latest note") }}</th>
            <th></th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="requestColumnFilters.employee" :label="$t('Filter request employee')" /></th>
            <th><TableColumnFilter v-model="requestColumnFilters.type" :label="$t('Filter request leave type')" /></th>
            <th><TableColumnFilter v-model="requestColumnFilters.dates" :label="$t('Filter request dates')" /></th>
            <th><TableColumnFilter v-model="requestColumnFilters.days" :label="$t('Filter request days')" /></th>
            <th><TableColumnFilter v-model="requestColumnFilters.status" :label="$t('Filter request status')" /></th>
            <th><TableColumnFilter v-model="requestColumnFilters.note" :label="$t('Filter latest note')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="request in pageRows" :key="request.id">
            <td>{{ request.employee?.display_name || '-' }}</td>
            <td>{{ request.leave_type?.name || '-' }}</td>
            <td>{{ request.start_date }} {{ $t("to") }} {{ request.end_date }}</td>
            <td>{{ request.working_days }} {{ $t("working /") }} {{ request.total_days }} {{ $t("total") }}</td>
            <td>{{ $t(label(request.status)) }}</td>
            <td>{{ latestNote(request) }}</td>
            <td class="table-actions">
              <button
                v-if="request.status === 'approved' && request.start_date > today() && canAmendApproved"
                type="button"
                class="secondary"
                :disabled="saving"
                @click="editApproved(request)"
              >{{ $t("Edit upcoming leave") }}</button>
              <button
                v-if="request.leave_type?.code === 'sick_leave'"
                type="button"
                class="secondary"
                @click="previewSickPay(request)"
              >
                {{ $t("Preview pay") }}
              </button>
              <button
                v-if="request.status === 'pending' && auth.hasPermission('leave.approve')"
                type="button"
                class="secondary"
                @click="approve(request)"
              >
                {{ $t("Approve") }}
              </button>
              <button
                v-if="request.status === 'pending' && auth.hasPermission('leave.reject')"
                type="button"
                class="danger"
                @click="reject(request)"
              >
                {{ $t("Reject") }}
              </button>
            </td>
          </tr>
          <tr v-if="filteredRequests.length === 0">
            <td colspan="7">{{ $t("No leave requests found.") }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>

    <section v-if="sickPayPreview" class="pay-preview">
      <header>
        <div>
          <h2>{{ $t("Sick Pay Preview") }}</h2>
          <p class="muted">
            {{ $t("Request #") }}{{ sickPayPreview.requestId }} · {{ sickPayPreview.calculation.eligible ? $t("Eligible") : sickPayPreview.calculation.reason }}
          </p>
        </div>
      </header>

      <PagedTable v-slot="{ pageRows }" :rows="filteredPayItems" :label="$t('Leave pay items')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Tier") }}</th>
            <th>{{ $t("Days") }}</th>
            <th>{{ $t("Pay %") }}</th>
            <th>{{ $t("Daily wage") }}</th>
            <th>{{ $t("Gross pay") }}</th>
            <th>{{ $t("Deduction") }}</th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="payColumnFilters.tier" :label="$t('Filter pay tier')" /></th>
            <th><TableColumnFilter v-model="payColumnFilters.days" :label="$t('Filter pay days')" /></th>
            <th><TableColumnFilter v-model="payColumnFilters.percentage" :label="$t('Filter pay percentage')" /></th>
            <th><TableColumnFilter v-model="payColumnFilters.dailyWage" :label="$t('Filter daily wage')" /></th>
            <th><TableColumnFilter v-model="payColumnFilters.gross" :label="$t('Filter gross pay')" /></th>
            <th><TableColumnFilter v-model="payColumnFilters.deduction" :label="$t('Filter deduction')" /></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in pageRows" :key="`${sickPayPreview.requestId}-${item.pay_tier}`">
            <td>{{ $t(label(item.pay_tier)) }}</td>
            <td>{{ item.days }}</td>
            <td>{{ item.pay_percentage }}</td>
            <td>{{ money(item.daily_wage) }}</td>
            <td>{{ money(item.gross_pay_amount) }}</td>
            <td>{{ money(item.deduction_amount) }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>

    <section>
      <h2>{{ $t("Balances") }}</h2>
      <p v-if="balances.length === 0" class="muted">{{ $t("Balances appear after leave requests are submitted.") }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredBalances" :label="$t('Leave balances')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Employee") }}</th>
            <th>{{ $t("Type") }}</th>
            <th>{{ $t("Year") }}</th>
            <th>{{ $t("Used") }}</th>
            <th>{{ $t("Pending") }}</th>
            <th>{{ $t("Closing") }}</th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="balanceColumnFilters.employee" :label="$t('Filter balance employee')" /></th>
            <th><TableColumnFilter v-model="balanceColumnFilters.type" :label="$t('Filter balance leave type')" /></th>
            <th><TableColumnFilter v-model="balanceColumnFilters.year" :label="$t('Filter balance year')" /></th>
            <th><TableColumnFilter v-model="balanceColumnFilters.used" :label="$t('Filter used balance')" /></th>
            <th><TableColumnFilter v-model="balanceColumnFilters.pending" :label="$t('Filter pending balance')" /></th>
            <th><TableColumnFilter v-model="balanceColumnFilters.closing" :label="$t('Filter closing balance')" /></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="balance in pageRows" :key="balance.id">
            <td>{{ balance.employee?.display_name || '-' }}</td>
            <td>{{ balance.leave_type?.name || '-' }}</td>
            <td>{{ balance.leave_year }}</td>
            <td>{{ balance.used_days }}</td>
            <td>{{ balance.pending_days }}</td>
            <td>{{ balance.closing_balance }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface EmployeeOption {
  id: number
  employee_code: string
  display_name: string
}

interface LeaveType {
  id: number
  name: string
  code: string
  requires_document: boolean
}

interface LeaveRequestRow {
  id: number
  employee_id: number
  leave_type_id: number
  start_date: string
  end_date: string
  total_days: string
  working_days: string
  public_holidays_count: string
  day_calculation: DayCalculationSnapshot | null
  status: string
  reason: string | null
  approval_note: string | null
  rejection_reason: string | null
  medical_certificate_document_id: number | null
  employee?: EmployeeOption | null
  leave_type?: LeaveType | null
  pay_calculation_items?: LeavePayCalculationItem[]
  status_events?: LeaveStatusEvent[]
}

interface LeaveStatusEvent {
  id: number
  status: string
  actor_user_id: number | null
  note: string | null
  created_at: string
}

interface LeavePayCalculationItem {
  pay_tier: string
  days: string | number
  pay_percentage: string | number
  daily_wage: string | number
  gross_pay_amount: string | number
  deduction_amount: string | number
  calculation_basis?: string
}

interface DayCalculation {
  total_days: number
  working_days: number
  public_holidays_count: number
  day_calculation_json: DayCalculationSnapshot
}

interface DayCalculationSnapshot {
  weekend_days_excluded: boolean
  public_holidays_count_as_annual_leave: boolean | null
  excluded_public_holidays: Array<{ date: string, name: string }>
}

interface SickPayPreview {
  requestId: number
  calculation: {
    eligible: boolean
    reason: string
    previously_used_days: number
    items: LeavePayCalculationItem[]
  }
  stored_items: LeavePayCalculationItem[]
}

interface EmployeeDocument {
  id: number
  employee_id: number
  document_type: string
  title: string
  original_file_name: string
  expiry_date: string | null
}

interface LeaveBalance {
  id: number
  employee_id: number
  leave_type_id: number
  leave_year: number
  opening_balance: string
  accrued_days: string
  used_days: string
  pending_days: string
  carried_forward_days: string
  encashed_days: string
  adjusted_days: string
  closing_balance: string
  employee?: EmployeeOption | null
  leave_type?: LeaveType | null
}

const auth = useAuthStore()
const { today } = useCompanyDate()
const editingId = ref<number | null>(null)
const leaveStartInput = ref<HTMLInputElement | null>(null)
const canAmendApproved = computed(() => auth.hasPermission('leave.approve') &&
  (auth.hasRole('company_admin') || auth.hasRole('super_admin')))
const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const employees = ref<EmployeeOption[]>([])
const leaveTypes = ref<LeaveType[]>([])
const requests = ref<LeaveRequestRow[]>([])
const balances = ref<LeaveBalance[]>([])
const medicalCertificates = ref<EmployeeDocument[]>([])
const loading = ref(true)
const saving = ref(false)
const error = ref('')
const loadError = ref('')
const actionError = ref('')
const dayCalculationError = ref('')
const sickPayPreview = ref<SickPayPreview | null>(null)
const dayCalculation = ref<DayCalculation | null>(null)
const form = reactive({
  employee_id: 0,
  leave_type_id: 0,
  start_date: new Date().toISOString().slice(0, 10),
  end_date: new Date().toISOString().slice(0, 10),
  medical_certificate_document_id: '',
  reason: '',
})
const filters = reactive({
  employee_id: 0,
  status: '',
})
const selectedLeaveType = computed(() => leaveTypes.value.find((leaveType) => leaveType.id === form.leave_type_id) || null)
const pendingRequests = computed(() => requests.value.filter((request) => request.status === 'pending'))
const payItems = computed(() => sickPayPreview.value?.calculation.items || [])
const { filters: pendingColumnFilters, filteredRows: filteredPendingRequests } = useTableColumnFilters(
  pendingRequests,
  [
    { key: 'employee', value: request => request.employee?.display_name },
    { key: 'type', value: request => request.leave_type?.name },
    { key: 'dates', value: request => `${request.start_date} to ${request.end_date}` },
    { key: 'requested', value: request => `${request.working_days} days` },
    { key: 'available', value: request => availableBeforeApproval(request) },
  ],
)
const { filters: requestColumnFilters, filteredRows: filteredRequests } = useTableColumnFilters(
  requests,
  [
    { key: 'employee', value: request => request.employee?.display_name },
    { key: 'type', value: request => request.leave_type?.name },
    { key: 'dates', value: request => `${request.start_date} to ${request.end_date}` },
    { key: 'days', value: request => `${request.working_days} working / ${request.total_days} total` },
    { key: 'status', value: request => label(request.status) },
    { key: 'note', value: request => latestNote(request) },
  ],
)
const { filters: payColumnFilters, filteredRows: filteredPayItems } = useTableColumnFilters(
  payItems,
  [
    { key: 'tier', value: item => label(item.pay_tier) },
    { key: 'days', value: item => item.days },
    { key: 'percentage', value: item => item.pay_percentage },
    { key: 'dailyWage', value: item => money(item.daily_wage) },
    { key: 'gross', value: item => money(item.gross_pay_amount) },
    { key: 'deduction', value: item => money(item.deduction_amount) },
  ],
)
const { filters: balanceColumnFilters, filteredRows: filteredBalances } = useTableColumnFilters(
  balances,
  [
    { key: 'employee', value: balance => balance.employee?.display_name },
    { key: 'type', value: balance => balance.leave_type?.name },
    { key: 'year', value: balance => balance.leave_year },
    { key: 'used', value: balance => balance.used_days },
    { key: 'pending', value: balance => balance.pending_days },
    { key: 'closing', value: balance => balance.closing_balance },
  ],
)
const excludedPublicHolidays = computed(() => dayCalculation.value?.day_calculation_json.excluded_public_holidays || [])

onMounted(async () => {
  await Promise.all([loadSetup(), loadRequests(), loadBalances()])
})

watch(
  () => [form.employee_id, form.leave_type_id],
  async () => {
    form.medical_certificate_document_id = ''
    if ((selectedLeaveType.value?.code === 'sick_leave' || selectedLeaveType.value?.requires_document) && form.employee_id) {
      await loadMedicalCertificates()
    } else {
      medicalCertificates.value = []
    }
  },
)

watch(
  () => [form.employee_id, form.leave_type_id, form.start_date, form.end_date],
  () => {
    void loadDayCalculation()
  },
)

async function loadSetup() {
  const [employeeResponse, leaveTypeResponse] = await Promise.all([
    api.get<{ employees: EmployeeOption[] }>('/employees'),
    api.get<{ leave_types: LeaveType[] }>('/leave-types'),
  ])
  employees.value = employeeResponse.data.employees
  leaveTypes.value = leaveTypeResponse.data.leave_types
}

async function loadRequests() {
  loading.value = true
  loadError.value = ''

  const query = new URLSearchParams()
  if (filters.employee_id) query.set('employee_id', String(filters.employee_id))
  if (filters.status) query.set('status', filters.status)

  try {
    const suffix = query.toString() ? `?${query.toString()}` : ''
    const response = await api.get<{ leave_requests: LeaveRequestRow[] }>(`/leave-requests${suffix}`)
    requests.value = response.data.leave_requests
  } catch {
    loadError.value = 'Unable to load leave requests.'
  } finally {
    loading.value = false
  }
}

async function loadBalances() {
  const response = await api.get<{ leave_balances: LeaveBalance[] }>('/leave-balances')
  balances.value = response.data.leave_balances
}

async function loadMedicalCertificates() {
  const query = new URLSearchParams({
    employee_id: String(form.employee_id),
    document_type: 'medical_certificate',
  })
  const response = await api.get<{ documents: EmployeeDocument[] }>(`/documents?${query.toString()}`)
  medicalCertificates.value = response.data.documents
}

async function loadDayCalculation() {
  dayCalculationError.value = ''
  dayCalculation.value = null

  if (!form.employee_id || !form.leave_type_id || !form.start_date || !form.end_date || form.end_date < form.start_date) {
    return
  }

  const query = new URLSearchParams({
    employee_id: String(form.employee_id),
    leave_type_id: String(form.leave_type_id),
    start_date: form.start_date,
    end_date: form.end_date,
  })

  try {
    const response = await api.get<{ calculation: DayCalculation }>(`/leave-requests/day-count?${query.toString()}`)
    dayCalculation.value = response.data.calculation
  } catch (err) {
    dayCalculationError.value = apiErrorMessage(err, 'Unable to calculate leave days.')
  }
}

async function submit() {
  saving.value = true
  error.value = ''

  try {
    const { employee_id, ...fields } = form
    const payload = {
      ...fields,
      medical_certificate_document_id: form.medical_certificate_document_id
        ? Number(form.medical_certificate_document_id)
        : null,
      reason: form.reason || null,
    }
    if (editingId.value) {
      await api.put(`/leave-requests/${editingId.value}`, payload)
    } else {
      await api.post('/leave-requests', { ...payload, employee_id })
    }
    resetForm()
    await Promise.all([loadRequests(), loadBalances()])
    forms.leave = false
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to submit leave request.')
  } finally {
    saving.value = false
  }
}

async function editApproved(request: LeaveRequestRow) {
  editingId.value = request.id
  error.value = ''
  Object.assign(form, {
    employee_id: request.employee_id,
    leave_type_id: request.leave_type_id,
    start_date: request.start_date,
    end_date: request.end_date,
    reason: request.reason || '',
  })
  forms.leave = true
  await nextTick()
  form.medical_certificate_document_id = request.medical_certificate_document_id ? String(request.medical_certificate_document_id) : ''
  leaveStartInput.value?.scrollIntoView({ block: 'center' })
  leaveStartInput.value?.focus({ preventScroll: true })
}

async function approve(request: LeaveRequestRow) {
  const approvalNote = window.prompt('Approval note (optional)') || ''
  actionError.value = ''

  try {
    await api.post(`/leave-requests/${request.id}/approve`, { approval_note: approvalNote || null })
    await Promise.all([loadRequests(), loadBalances()])
    if (request.leave_type?.code === 'sick_leave') {
      await previewSickPay(request)
    }
  } catch (err) {
    actionError.value = apiErrorMessage(err, 'Unable to approve leave request.')
  }
}

async function reject(request: LeaveRequestRow) {
  const reason = window.prompt('Rejection reason')
  if (!reason) {
    return
  }

  actionError.value = ''

  try {
    await api.post(`/leave-requests/${request.id}/reject`, { rejection_reason: reason })
    await Promise.all([loadRequests(), loadBalances()])
  } catch (err) {
    actionError.value = apiErrorMessage(err, 'Unable to reject leave request.')
  }
}

async function previewSickPay(request: LeaveRequestRow) {
  actionError.value = ''

  try {
    const response = await api.get<Omit<SickPayPreview, 'requestId'>>(`/leave-requests/${request.id}/sick-pay`)
    sickPayPreview.value = { requestId: request.id, ...response.data }
  } catch (err) {
    actionError.value = apiErrorMessage(err, 'Unable to calculate sick leave pay.')
  }
}

function resetForm() {
  editingId.value = null
  forms.leave = false
  error.value = ''
  form.employee_id = 0
  form.leave_type_id = 0
  form.start_date = new Date().toISOString().slice(0, 10)
  form.end_date = new Date().toISOString().slice(0, 10)
  form.medical_certificate_document_id = ''
  form.reason = ''
  dayCalculation.value = null
  dayCalculationError.value = ''
}

function label(value: string) {
  return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function money(value: string | number) {
  return Number(value).toFixed(2)
}

function balanceFor(request: LeaveRequestRow) {
  const year = new Date(request.start_date).getFullYear()

  return balances.value.find((balance) => (
    balance.employee_id === request.employee_id
    && balance.leave_type_id === request.leave_type_id
    && balance.leave_year === year
  ))
}

function availableBeforeApproval(request: LeaveRequestRow) {
  const balance = balanceFor(request)

  if (!balance) return 'No balance configured'

  const requestedDays = Number(request.working_days)
  const pendingDays = Math.max(0, Number(balance.pending_days) - requestedDays)
  const entitlement = Number(balance.opening_balance)
    + Number(balance.accrued_days)
    + Number(balance.carried_forward_days)
    + Number(balance.adjusted_days)

  if (entitlement <= 0) return 'Not configured'

  return (entitlement - Number(balance.used_days) - pendingDays - Number(balance.encashed_days)).toFixed(2)
}

function latestNote(request: LeaveRequestRow) {
  const eventNote = request.status_events?.slice().reverse().find((event) => event.note)?.note

  return eventNote || request.approval_note || request.rejection_reason || '-'
}
</script>

<style scoped>
.muted {
  margin: 6px 0 0;
  color: var(--color-muted);
}

.full {
  grid-column: 1 / -1;
}

.filters {
  display: grid;
  grid-template-columns: repeat(2, minmax(160px, 1fr));
  gap: 12px;
  max-width: 520px;
  margin-bottom: 16px;
}

.filters label {
  display: grid;
  gap: 6px;
}

.filters select {
  min-height: 40px;
  border: 1px solid var(--color-input-border);
  border-radius: 6px;
  padding: 8px 10px;
}

section h2 {
  margin: 0 0 12px;
}

.day-preview {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  min-height: 40px;
  color: #35444c;
}

.day-preview strong {
  color: var(--color-text);
}

.holiday-list {
  margin: 0;
  padding-left: 18px;
  color: var(--color-muted);
}

@media (max-width: 760px) {
  .filters {
    grid-template-columns: 1fr;
  }
}
</style>
