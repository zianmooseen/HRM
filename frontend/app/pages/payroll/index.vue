<template>
  <section class="page payroll-page">
    <header>
      <div>
        <h1>{{ $t("Payroll") }}</h1>
        <p class="muted">{{ $t("Set up allowances and deductions, run payroll periods, and review generated payslips.") }}</p>
      </div>
    </header>

    <section class="panel-grid">
      <ActionFormPanel v-model:open="forms.component" footer-cancel-only :action-label="$t('Add allowance or deduction')" :busy="savingComponent" @create="resetComponentDraft" @cancel="resetComponentDraft">
        <form class="form-grid" @submit.prevent="createComponent">
          <label>
            {{ $t("Code") }}
            <input v-model="componentForm.code" required>
          </label>
          <label>
            {{ $t("Name") }}
            <input v-model="componentForm.name" required>
          </label>
          <label>
            {{ $t("Type") }}
            <select v-model="componentForm.type" required>
              <option value="earning">{{ $t("Allowance") }}</option>
              <option value="deduction">{{ $t("Deduction") }}</option>
            </select>
          </label>
          <label>
            {{ $t("Status") }}
            <select v-model="componentForm.status" required>
              <option value="active">{{ $t("Active") }}</option>
              <option value="inactive">{{ $t("Inactive") }}</option>
            </select>
          </label>
          <p v-if="componentError" class="error">{{ $t(componentError) }}</p>
          <button type="submit" :disabled="savingComponent">{{ savingComponent ? $t("Saving...") : $t("Create allowance or deduction") }}</button>
        </form>
      </ActionFormPanel>

      <ActionFormPanel v-model:open="forms.assignment" footer-cancel-only :action-label="$t('Assign pay item')" :busy="savingAssignment" @create="resetAssignmentDraft" @cancel="resetAssignmentDraft">
        <form class="form-grid" @submit.prevent="assignComponent">
          <label>
            {{ $t("Employee") }}
            <select v-model.number="assignmentForm.employee_id" required>
              <option disabled :value="0">{{ $t("Select employee") }}</option>
              <option v-for="employee in employees" :key="employee.id" :value="employee.id">
                {{ employee.display_name }} ({{ employee.employee_code }})
              </option>
            </select>
          </label>
          <label>
            {{ $t("Allowance or deduction") }}
            <select v-model.number="assignmentForm.salary_component_id" required>
              <option disabled :value="0">{{ $t("Select allowance or deduction") }}</option>
              <option v-for="component in components" :key="component.id" :value="component.id">
                {{ component.name }} · {{ component.type === 'deduction' ? $t("Deduction") : $t("Allowance") }}
              </option>
            </select>
          </label>
          <label>
            {{ $t("Amount") }}
            <input v-model.number="assignmentForm.amount" type="number" min="0" step="0.01" max="9999999999.99" required>
          </label>
          <label>
            {{ $t("Effective from") }}
            <input v-model="assignmentForm.effective_from" type="date" required>
          </label>
          <p v-if="assignmentError" class="error">{{ $t(assignmentError) }}</p>
          <button type="submit" :disabled="savingAssignment">{{ savingAssignment ? $t("Saving...") : $t("Assign pay item") }}</button>
        </form>
      </ActionFormPanel>

      <ActionFormPanel v-model:open="forms.period" footer-cancel-only :action-label="$t('Create payroll period')" :busy="savingPeriod" :disabled="Boolean(organizationScope.branchId)" @create="resetPeriodDraft" @cancel="resetPeriodDraft">
        <form class="form-grid" @submit.prevent="createPeriod">
          <label v-if="canViewWpsSettings">
            {{ $t("MoHRE establishment") }}
            <select v-model.number="periodForm.mohre_establishment_id">
              <option :value="0">{{ $t("Use company default") }}</option>
              <option v-for="setting in wpsSettings" :key="setting.mohre_establishment_id" :value="setting.mohre_establishment_id">
                {{ setting.establishment?.establishment_name || $t("Establishment #{0}", [setting.mohre_establishment_id]) }}
              </option>
            </select>
          </label>
          <label v-if="canViewWpsSettings">
            {{ $t("WPS provider") }}
            <select v-model.number="periodForm.wps_provider_id">
              <option :value="0">{{ $t("Use establishment provider") }}</option>
              <option v-for="provider in wpsProviders" :key="provider.id" :value="provider.id">{{ provider.name }}</option>
            </select>
          </label>
          <label>
            {{ $t("Period start") }}
            <input v-model="periodForm.period_start" type="date" required>
          </label>
          <label>
            {{ $t("Period end") }}
            <input v-model="periodForm.period_end" type="date" required>
          </label>
          <label>
            {{ $t("Pay date") }}
            <input v-model="periodForm.pay_date" type="date">
          </label>
          <label v-if="canViewWpsSettings">
            {{ $t("WPS due date") }}
            <input v-model="periodForm.payroll_due_date" type="date">
          </label>
          <p v-if="periodError" class="error">{{ $t(periodError) }}</p>
          <button type="submit" :disabled="savingPeriod || Boolean(organizationScope.branchId)">{{ savingPeriod ? $t("Saving...") : $t("Create period") }}</button>
        </form>
      </ActionFormPanel>
    </section>

    <section>
      <h2>{{ $t("Payroll Periods") }}</h2>
      <p v-if="loading">{{ $t("Loading payroll...") }}</p>
      <p v-else-if="loadError" class="error">{{ $t(loadError) }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredPeriods" :label="$t('Payroll periods')" :focus-index="filteredPeriods.findIndex(period => String(period.id) === route.query.period)">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Period") }}</th>
            <th>{{ $t("Pay date") }}</th>
            <th>{{ $t("Status") }}</th>
            <th>{{ $t("Payslips") }}</th>
            <th></th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="periodColumnFilters.period" :label="$t('Filter payroll period')" /></th>
            <th><TableColumnFilter v-model="periodColumnFilters.payDate" :label="$t('Filter pay date')" type="date" /></th>
            <th><TableColumnFilter v-model="periodColumnFilters.status" :label="$t('Filter payroll status')" /></th>
            <th><TableColumnFilter v-model="periodColumnFilters.payslips" :label="$t('Filter payslip count')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <template v-for="period in pageRows" :key="period.id">
            <tr :class="{ 'period-row-active': selectedPeriod?.id === period.id }">
              <td>{{ period.period_start }} {{ $t("to") }} {{ period.period_end }}</td>
              <td>{{ period.pay_date || '-' }}</td>
              <td>{{ $t(label(period.status)) }}</td>
              <td>{{ period.payslips_count ?? 0 }}</td>
              <td class="table-actions">
                <button type="button" class="secondary" @click="togglePeriod(period)">
                  {{ selectedPeriod?.id === period.id ? $t("Close") : $t("Open") }}
                </button>
                <button
                  v-if="!organizationScope.branchId && period.status !== 'approved'"
                  type="button"
                  class="secondary"
                  @click="runPeriod(period)"
                >
                  {{ $t("Run") }}
                </button>
                <button
                  v-if="!organizationScope.branchId && period.status === 'processed'"
                  type="button"
                  @click="approvePeriod(period)"
                >
                  {{ $t("Approve") }}
                </button>
              </td>
            </tr>
            <tr v-if="selectedPeriod?.id === period.id" class="period-detail-row">
              <td colspan="5">
                <section class="period-detail">
                  <header class="period-detail-heading">
                    <div>
                      <h3>{{ $t("Payslips") }}</h3>
                      <p class="muted">{{ selectedPeriod.period_start }} {{ $t("to") }} {{ selectedPeriod.period_end }}</p>
                    </div>
                    <button
                      v-if="!organizationScope.branchId && selectedPeriod.status === 'approved' && canGenerateSalaryTransfers"
                      type="button"
                      :disabled="generatingWps"
                      @click="generateWps(selectedPeriod)"
                    >
                      {{ generatingWps ? $t("Generating...") : $t("Generate WPS export") }}
                    </button>
                  </header>

                  <section v-if="wpsErrors.length" class="wps-validation">
                    <strong>{{ $t("WPS export cannot be generated yet") }}</strong>
                    <p>{{ $t("Correct the following employee details and try again:") }}</p>
                    <ul>
                      <li v-for="message in wpsErrors" :key="message">{{ $t(message) }}</li>
                    </ul>
                  </section>

                  <PagedTable v-slot="{ pageRows: payslipRows }" :rows="filteredPayslips" :label="$t('Payslips')" :focus-index="filteredPayslips.findIndex(payslip => String(payslip.id) === route.query.payslip)">
                    <table class="payslip-table">
                    <thead>
                      <tr>
                        <th>{{ $t("Employee") }}</th>
                        <th>{{ $t("Gross") }}</th>
                        <th>{{ $t("Deductions") }}</th>
                        <th>{{ $t("Net") }}</th>
                        <th>{{ $t("Status") }}</th>
                        <th>{{ $t("Pay items") }}</th>
                      </tr>
                      <tr class="column-filter-row">
                        <th><TableColumnFilter v-model="payslipColumnFilters.employee" :label="$t('Filter payslip employee')" /></th>
                        <th><TableColumnFilter v-model="payslipColumnFilters.gross" :label="$t('Filter gross pay')" /></th>
                        <th><TableColumnFilter v-model="payslipColumnFilters.deductions" :label="$t('Filter deductions')" /></th>
                        <th><TableColumnFilter v-model="payslipColumnFilters.net" :label="$t('Filter net pay')" /></th>
                        <th><TableColumnFilter v-model="payslipColumnFilters.status" :label="$t('Filter payslip status')" /></th>
                        <th><TableColumnFilter v-model="payslipColumnFilters.items" :label="$t('Filter pay items')" /></th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="payslip in payslipRows" :id="`payslip-${payslip.id}`" :key="payslip.id">
                        <td>
                          <NuxtLink
                            v-if="payslip.employee && auth.hasPermission('employees.view')"
                            :to="{ path: `/employees/${payslip.employee.id}`, query: { payrollPeriod: selectedPeriod.id, payslip: payslip.id } }"
                          >{{ payslip.employee.display_name }}</NuxtLink>
                          <template v-else>{{ payslip.employee?.display_name || '-' }}</template>
                        </td>
                        <td>{{ payslip.gross_pay }}</td>
                        <td>{{ payslip.total_deductions }}</td>
                        <td>{{ payslip.net_pay }}</td>
                        <td>{{ $t(label(payslip.status)) }}</td>
                        <td>
                          <ul class="payslip-items">
                            <li v-for="item in payslip.items || []" :key="item.id">
                              <span>{{ item.label }}</span>
                              <strong>{{ item.type === 'deduction' ? '-' : '+' }}{{ item.amount }}</strong>
                            </li>
                          </ul>
                        </td>
                      </tr>
                      <tr v-if="filteredPayslips.length === 0">
                        <td colspan="6">{{ $t("Run payroll to generate payslips.") }}</td>
                      </tr>
                    </tbody>
                  </table>
                  </PagedTable>
                </section>
              </td>
            </tr>
          </template>
          <tr v-if="filteredPeriods.length === 0">
            <td colspan="5">{{ $t("No payroll periods found.") }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>

    <section v-if="canViewSalaryTransfers">
      <div class="section-heading">
        <div>
          <h2>{{ $t("WPS Exports") }}</h2>
          <p class="muted">{{ $t("Generated payroll files for UAE Wage Protection System submission tracking.") }}</p>
        </div>
        <NuxtLink class="secondary-link" to="/payroll/wps">{{ $t("Open WPS operations") }}</NuxtLink>
      </div>
      <PagedTable v-slot="{ pageRows }" :rows="filteredWpsBatches" :label="$t('WPS exports')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Batch") }}</th>
            <th>{{ $t("Salary month") }}</th>
            <th>{{ $t("Records") }}</th>
            <th>{{ $t("Total") }}</th>
            <th>{{ $t("Status") }}</th>
            <th></th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="wpsColumnFilters.batch" :label="$t('Filter WPS batch')" /></th>
            <th><TableColumnFilter v-model="wpsColumnFilters.month" :label="$t('Filter salary month')" /></th>
            <th><TableColumnFilter v-model="wpsColumnFilters.records" :label="$t('Filter WPS record count')" /></th>
            <th><TableColumnFilter v-model="wpsColumnFilters.total" :label="$t('Filter WPS total')" /></th>
            <th><TableColumnFilter v-model="wpsColumnFilters.status" :label="$t('Filter WPS status')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="batch in pageRows" :key="batch.id">
            <td>{{ batch.batch_number }}</td>
            <td>{{ batch.salary_month }}</td>
            <td>{{ batch.record_count }}</td>
            <td>{{ batch.total_amount }}</td>
            <td>{{ $t(label(batch.status)) }}</td>
            <td v-if="!organizationScope.branchId" class="table-actions">
              <a class="secondary-link" :href="downloadWpsUrl(batch)" target="_blank">{{ $t("Download") }}</a>
              <button v-if="batch.status === 'generated'" type="button" class="secondary" @click="updateWpsStatus(batch, 'submitted')">{{ $t("Mark submitted") }}</button>
              <button v-if="batch.status === 'submitted'" type="button" class="secondary" @click="updateWpsStatus(batch, 'processing')">{{ $t("Mark processing") }}</button>
              <button v-if="['submitted', 'processing'].includes(batch.status)" type="button" class="secondary" @click="updateWpsStatus(batch, 'accepted')">{{ $t("Mark accepted") }}</button>
              <button v-if="['submitted', 'processing'].includes(batch.status)" type="button" class="secondary" @click="updateWpsStatus(batch, 'partially_accepted')">{{ $t("Mark partial") }}</button>
              <button v-if="['submitted', 'processing'].includes(batch.status)" type="button" class="secondary" @click="updateWpsStatus(batch, 'rejected')">{{ $t("Mark rejected") }}</button>
            </td>
            <td v-else>{{ $t("Company-wide actions") }}</td>
          </tr>
          <tr v-if="filteredWpsBatches.length === 0">
            <td colspan="6">{{ $t("No WPS exports generated yet.") }}</td>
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

interface SalaryComponent {
  id: number
  code: string
  name: string
  type: string
  status: string
}

interface PayrollPeriod {
  id: number
  period_start: string
  period_end: string
  pay_date: string | null
  payroll_due_date: string | null
  wps_status: string
  status: string
  payslips_count?: number
}

interface WpsProvider {
  id: number
  name: string
}

interface WpsSetting {
  mohre_establishment_id: number
  establishment?: { establishment_name: string } | null
}

interface WpsPayrollBatch {
  id: number
  batch_number: string
  payroll_period_id: number
  salary_month: string
  record_count: number
  total_amount: string
  status: string
  provider: string
  bank_reference: string | null
}

interface Payslip {
  id: number
  gross_pay: string
  total_deductions: string
  net_pay: string
  status: string
  employee?: EmployeeOption | null
  items?: PayslipItem[]
}

interface PayslipItem {
  id: number
  label: string
  type: string
  amount: string
}

const route = useRoute()
const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const auth = useAuthStore()
const organizationScope = useOrganizationScopeStore()
const employees = ref<EmployeeOption[]>([])
const components = ref<SalaryComponent[]>([])
const periods = ref<PayrollPeriod[]>([])
const payslips = ref<Payslip[]>([])
const wpsBatches = ref<WpsPayrollBatch[]>([])
const wpsSettings = ref<WpsSetting[]>([])
const wpsProviders = ref<WpsProvider[]>([])
const canViewWpsSettings = computed(() => auth.hasPermission('wps_settings.view'))
const canViewSalaryTransfers = computed(() => auth.hasPermission('salary_transfers.view'))
const canGenerateSalaryTransfers = computed(() => auth.hasPermission('salary_transfers.generate'))
const { filters: periodColumnFilters, filteredRows: filteredPeriods } = useTableColumnFilters(
  periods,
  [
    { key: 'period', value: period => `${period.period_start} to ${period.period_end}` },
    { key: 'payDate', value: period => period.pay_date },
    { key: 'status', value: period => label(period.status) },
    { key: 'payslips', value: period => period.payslips_count ?? 0 },
  ],
)
const { filters: payslipColumnFilters, filteredRows: filteredPayslips } = useTableColumnFilters(
  payslips,
  [
    { key: 'employee', value: payslip => payslip.employee?.display_name },
    { key: 'gross', value: payslip => payslip.gross_pay },
    { key: 'deductions', value: payslip => payslip.total_deductions },
    { key: 'net', value: payslip => payslip.net_pay },
    { key: 'status', value: payslip => label(payslip.status) },
    { key: 'items', value: payslip => (payslip.items || []).map(item => `${item.label} ${item.amount}`).join(' ') },
  ],
)
const { filters: wpsColumnFilters, filteredRows: filteredWpsBatches } = useTableColumnFilters(
  wpsBatches,
  [
    { key: 'batch', value: batch => batch.batch_number },
    { key: 'month', value: batch => batch.salary_month },
    { key: 'records', value: batch => batch.record_count },
    { key: 'total', value: batch => batch.total_amount },
    { key: 'status', value: batch => label(batch.status) },
  ],
)
const selectedPeriod = ref<PayrollPeriod | null>(null)
const loading = ref(true)
const loadError = ref('')
const componentError = ref('')
const assignmentError = ref('')
const periodError = ref('')
const wpsErrors = ref<string[]>([])
const savingComponent = ref(false)
const savingAssignment = ref(false)
const savingPeriod = ref(false)
const generatingWps = ref(false)
const today = new Date().toISOString().slice(0, 10)
const componentForm = reactive({
  code: '',
  name: '',
  type: 'earning',
  is_taxable: false,
  is_recurring: true,
  status: 'active',
})
const assignmentForm = reactive({
  employee_id: 0,
  salary_component_id: 0,
  amount: 0,
  effective_from: today,
  effective_to: null as string | null,
  status: 'active',
})
const periodForm = reactive({
  mohre_establishment_id: 0,
  wps_provider_id: 0,
  period_start: today.slice(0, 8) + '01',
  period_end: today,
  pay_date: '',
  payroll_due_date: '',
})

const restoreComponent = createFormReset(componentForm)
const restoreAssignment = createFormReset(assignmentForm)
const restorePeriod = createFormReset(periodForm)

onMounted(async () => {
  await loadAll()
  const period = periods.value.find(item => String(item.id) === route.query.period)
  if (!period) return
  try {
    await openPeriod(period)
    const slip = payslips.value.find(item => String(item.id) === route.query.payslip)
    await nextTick()
    if (slip) document.getElementById(`payslip-${slip.id}`)?.scrollIntoView({ block: 'center' })
  } catch (err) {
    loadError.value = apiErrorMessage(err, 'Unable to reopen the payroll period.')
  }
})

async function loadAll() {
  loading.value = true
  loadError.value = ''

  try {
    const [employeeResponse, componentResponse, periodResponse] = await Promise.all([
      api.get<{ employees: EmployeeOption[] }>('/employees'),
      api.get<{ salary_components: SalaryComponent[] }>('/salary-components'),
      api.get<{ payroll_periods: PayrollPeriod[] }>('/payroll-periods'),
    ])
    employees.value = employeeResponse.data.employees
    components.value = componentResponse.data.salary_components
    periods.value = periodResponse.data.payroll_periods

    if (canViewWpsSettings.value) {
      try {
        const wpsResponse = await api.get<{ wps_settings: WpsSetting[], wps_providers: WpsProvider[] }>('/wps-settings')
        wpsSettings.value = wpsResponse.data.wps_settings
        wpsProviders.value = wpsResponse.data.wps_providers
      } catch (err) {
        wpsErrors.value = apiErrorMessages(err, 'Unable to load WPS settings.')
      }
    }

    if (canViewSalaryTransfers.value) {
      try {
        await loadWpsBatches()
      } catch (err) {
        wpsErrors.value = apiErrorMessages(err, 'Unable to load WPS exports.')
      }
    }
  } catch {
    loadError.value = 'Unable to load payroll data.'
  } finally {
    loading.value = false
  }
}

async function createComponent() {
  savingComponent.value = true
  componentError.value = ''

  try {
    await api.post('/salary-components', componentForm)
    componentForm.code = ''
    componentForm.name = ''
    componentForm.type = 'earning'
    await loadAll()
    forms.component = false
  } catch (err) {
    componentError.value = apiErrorMessage(err, 'Unable to create allowance or deduction.')
  } finally {
    savingComponent.value = false
  }
}

async function assignComponent() {
  savingAssignment.value = true
  assignmentError.value = ''

  try {
    await api.post('/employee-salary-components', assignmentForm)
    assignmentForm.employee_id = 0
    assignmentForm.salary_component_id = 0
    assignmentForm.amount = 0
    forms.assignment = false
  } catch (err) {
    assignmentError.value = apiErrorMessage(err, 'Unable to assign pay item.')
  } finally {
    savingAssignment.value = false
  }
}

async function createPeriod() {
  savingPeriod.value = true
  periodError.value = ''

  try {
    await api.post('/payroll-periods', {
      ...periodForm,
      mohre_establishment_id: periodForm.mohre_establishment_id || null,
      wps_provider_id: periodForm.wps_provider_id || null,
      pay_date: periodForm.pay_date || null,
      payroll_due_date: periodForm.payroll_due_date || null,
    })
    await loadAll()
    forms.period = false
  } catch (err) {
    periodError.value = apiErrorMessage(err, 'Unable to create payroll period.')
  } finally {
    savingPeriod.value = false
  }
}

async function openPeriod(period: PayrollPeriod) {
  const response = await api.get<{ payroll_period: PayrollPeriod, payslips: Payslip[] }>(`/payroll-periods/${period.id}`)
  selectedPeriod.value = response.data.payroll_period
  payslips.value = response.data.payslips
  wpsErrors.value = []

  if (canViewSalaryTransfers.value) {
    await loadWpsBatches(period.id)
  }
}

async function togglePeriod(period: PayrollPeriod) {
  if (selectedPeriod.value?.id === period.id) {
    selectedPeriod.value = null
    payslips.value = []
    wpsErrors.value = []

    return
  }

  await openPeriod(period)
}

async function runPeriod(period: PayrollPeriod) {
  await api.post(`/payroll-periods/${period.id}/run`, {})
  await loadAll()
  await openPeriod(period)
}

async function approvePeriod(period: PayrollPeriod) {
  await api.post(`/payroll-periods/${period.id}/approve`, {})
  await loadAll()
  await openPeriod(period)
}

async function loadWpsBatches(periodId?: number) {
  const query = periodId ? `?payroll_period_id=${periodId}` : ''
  const response = await api.get<{ wps_payroll_batches: WpsPayrollBatch[] }>(`/wps-payroll-batches${query}`)
  wpsBatches.value = response.data.wps_payroll_batches
}

async function generateWps(period: PayrollPeriod) {
  generatingWps.value = true
  wpsErrors.value = []

  try {
    // Feature flow step 4: payroll users generate WPS only from the selected approved payroll period.
    await api.post(`/payroll-periods/${period.id}/wps-export`, {})
    await loadWpsBatches(period.id)
  } catch (err) {
    wpsErrors.value = apiErrorMessages(err, 'Unable to generate WPS export.')
  } finally {
    generatingWps.value = false
  }
}

async function updateWpsStatus(batch: WpsPayrollBatch, status: string) {
  const rejection_reason = status === 'rejected' ? 'Rejected by WPS processor. Review external submission response.' : null
  const bank_reference = status === 'submitted'
    ? window.prompt('Bank submission reference (optional):') || null
    : batch.bank_reference

  await api.post(`/wps-payroll-batches/${batch.id}/status`, { status, rejection_reason, bank_reference })
  await loadWpsBatches(selectedPeriod.value?.id)
}

function downloadWpsUrl(batch: WpsPayrollBatch) {
  return api.url(`/wps-payroll-batches/${batch.id}/download`)
}

function label(value: string) {
  return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function apiErrorMessages(error: unknown, fallback: string) {
  if (error && typeof error === 'object' && 'errors' in error) {
    const errors = (error as { errors?: Record<string, string[]> }).errors
    const messages = errors ? Object.values(errors).flat() : []

    if (messages.length) {
      return messages
    }
  }

  return [apiErrorMessage(error, fallback)]
}

function resetComponentDraft() {
  restoreComponent()
  componentError.value = ''
}

function resetAssignmentDraft() {
  restoreAssignment()
  assignmentError.value = ''
}

function resetPeriodDraft() {
  restorePeriod()
  periodError.value = ''
}
</script>

<style scoped>
.payroll-page {
  grid-template-columns: minmax(0, 1fr);
}

.payroll-page > section {
  min-width: 0;
  max-width: 100%;
}

.panel-grid .form-grid,
.panel-grid label {
  min-width: 0;
}

.panel-grid input,
.panel-grid select {
  width: 100%;
}

.muted {
  margin: 6px 0 0;
  color: var(--color-muted);
}

.panel-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 20px;
}

.payslip-items {
  display: grid;
  gap: 4px;
  min-width: 220px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.payslip-items li {
  display: flex;
  justify-content: space-between;
  gap: 10px;
  color: #41505a;
}

.section-heading {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
}

.period-row-active td {
  padding-top: 24px;
  padding-bottom: 24px;
  border-bottom-color: transparent;
  background: var(--color-accent-soft);
}

.period-detail-row > td {
  padding: 0 18px 24px;
  background: var(--color-accent-soft);
}

.period-detail {
  border: 1px solid var(--color-border);
  border-radius: 10px;
  background: #ffffff;
  padding: 20px;
}

.period-detail-heading {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 16px;
}

.period-detail-heading h3 {
  margin: 0;
  font-size: 1.35rem;
}

.payslip-table {
  margin: 0;
}

.secondary-link {
  color: var(--color-accent);
  font-weight: 600;
  text-decoration: none;
}

.wps-validation {
  margin: 10px 0;
  border: 1px solid #e0a7ac;
  border-radius: 8px;
  background: #fff5f5;
  padding: 14px 16px;
  color: #a52631;
}

.wps-validation p {
  margin: 4px 0 8px;
}

.wps-validation ul {
  margin: 0;
  padding-left: 20px;
}

.form-grid h2,
section h2 {
  margin: 0;
}

@media (max-width: 980px) {
  .panel-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
