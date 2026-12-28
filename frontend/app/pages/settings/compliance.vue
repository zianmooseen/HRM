<template>
  <section class="page">
    <header>
      <div>
        <h1>{{ $t("Compliance") }}</h1>
        <p class="muted">{{ $t("UAE legal rule defaults and end-of-service gratuity estimates.") }}</p>
      </div>
    </header>

    <section>
      <h2>{{ $t("Company Compliance Settings") }}</h2>
      <ActionFormPanel v-if="settings" v-model:open="forms.compliance" :action-label="$t('Edit compliance settings')" :busy="savingSettings" :disabled="!auth.hasPermission('settings.update')" @create="resetSettings" @cancel="resetSettings">
        <form class="form-grid" @submit.prevent="saveSettings">
          <label>
            {{ $t("Payroll day divisor") }}
            <select v-model="settingsForm.payroll_day_divisor" required>
              <option value="calendar_30">{{ $t("30-day calendar") }}</option>
              <option value="actual_calendar_days">{{ $t("Actual calendar days") }}</option>
              <option value="working_days">{{ $t("Working days") }}</option>
            </select>
          </label>
          <label>
            {{ $t("Annual leave accrual") }}
            <select v-model="settingsForm.annual_leave_accrual_method" required>
              <option value="monthly">{{ $t("Monthly") }}</option>
              <option value="annual">{{ $t("Annual") }}</option>
              <option value="manual">{{ $t("Manual") }}</option>
            </select>
          </label>
          <label class="checkbox-label">
            <input v-model="settingsForm.annual_leave_carry_forward_allowed" type="checkbox">
            {{ $t("Allow annual leave carry-forward") }}
          </label>
          <label>
            {{ $t("Max carry-forward days") }}
            <input v-model.number="settingsForm.annual_leave_max_carry_forward_days" type="number" min="0" max="365" step="0.5">
          </label>
          <label class="checkbox-label">
            <input v-model="settingsForm.public_holidays_count_as_annual_leave" type="checkbox">
            {{ $t("Count public holidays as annual leave") }}
          </label>
          <label class="checkbox-label">
            <input v-model="settingsForm.sick_leave_requires_medical_certificate" type="checkbox">
            {{ $t("Require medical certificate for sick leave") }}
          </label>
          <label>
            {{ $t("Sick leave notification days") }}
            <input v-model.number="settingsForm.sick_leave_notification_days" type="number" min="0" max="30" required>
          </label>
          <label class="checkbox-label">
            <input v-model="settingsForm.emiratisation_monitoring_enabled" type="checkbox">
            {{ $t("Enable Emiratisation monitoring") }}
          </label>
          <p v-if="settingsError" class="error">{{ $t(settingsError) }}</p>
          <p v-if="settingsSaved" class="muted">{{ $t("Compliance settings saved.") }}</p>
          <button v-if="auth.hasPermission('settings.update')" type="submit" :disabled="savingSettings">
            {{ savingSettings ? $t("Saving...") : $t("Save compliance settings") }}
          </button>
        </form>
      </ActionFormPanel>
      <p v-else-if="loadingSettings">{{ $t("Loading compliance settings...") }}</p>
      <p v-if="settingsSaved" role="status">{{ $t("Compliance settings saved.") }}</p>
      <dl v-if="settings && !forms.compliance" class="detail-list">
        <dt>{{ $t("Payroll divisor") }}</dt><dd>{{ settings.payroll_day_divisor.replaceAll('_', ' ') }}</dd>
        <dt>{{ $t("Leave accrual") }}</dt><dd>{{ settings.annual_leave_accrual_method }}</dd>
        <dt>{{ $t("Carry-forward") }}</dt><dd>{{ settings.annual_leave_carry_forward_allowed ? $t("Allowed") : $t("Not allowed") }}</dd>
        <dt>{{ $t("Maximum carry-forward days") }}</dt><dd>{{ settings.annual_leave_max_carry_forward_days ?? '-' }}</dd>
        <dt>{{ $t("Public holidays count as annual leave") }}</dt><dd>{{ settings.public_holidays_count_as_annual_leave ? $t("Yes") : $t("No") }}</dd>
        <dt>{{ $t("Sick leave medical certificate") }}</dt><dd>{{ settings.sick_leave_requires_medical_certificate ? $t("Required") : $t("Not required") }}</dd>
        <dt>{{ $t("Sick leave notification days") }}</dt><dd>{{ settings.sick_leave_notification_days }}</dd>
        <dt>{{ $t("Emiratisation monitoring") }}</dt><dd>{{ settings.emiratisation_monitoring_enabled ? $t("Enabled") : $t("Disabled") }}</dd>
      </dl>
    </section>

    <section>
      <h2>{{ $t("Gratuity Calculator") }}</h2>
      <form class="form-grid" @submit.prevent="calculate">
        <label>
          {{ $t("Employee") }}
          <select v-model.number="form.employee_id" required>
            <option disabled :value="0">{{ $t("Select employee") }}</option>
            <option v-for="employee in employees" :key="employee.id" :value="employee.id">
              {{ employee.display_name }} ({{ employee.employee_code }})
            </option>
          </select>
        </label>
        <label>
          {{ $t("Termination date") }}
          <input v-model="form.termination_date" type="date" required>
        </label>
        <label>
          {{ $t("Basic salary override") }}
          <input v-model.number="form.basic_salary" type="number" min="0" step="0.01" max="9999999999.99">
        </label>
        <label>
          {{ $t("Unpaid leave days") }}
          <input v-model.number="form.unpaid_leave_days" type="number" min="0" step="0.5">
        </label>
        <p v-if="error" class="error">{{ $t(error) }}</p>
        <button type="submit" :disabled="calculating">{{ calculating ? $t("Calculating...") : $t("Calculate gratuity") }}</button>
      </form>

      <dl v-if="result" class="detail-list">
        <dt>{{ $t("Employee") }}</dt>
        <dd>{{ result.employee.display_name }}</dd>
        <dt>{{ $t("Service") }}</dt>
        <dd>{{ result.gratuity.service_years }} {{ $t("years (") }}{{ result.gratuity.service_days }} {{ $t("days)") }}</dd>
        <dt>{{ $t("Daily wage") }}</dt>
        <dd>{{ result.gratuity.currency }} {{ result.gratuity.daily_wage }}</dd>
        <dt>{{ $t("Gratuity days") }}</dt>
        <dd>{{ result.gratuity.gratuity_days }}</dd>
        <dt>{{ $t("Estimated gratuity") }}</dt>
        <dd>{{ result.gratuity.currency }} {{ result.gratuity.gratuity_amount }}</dd>
        <dt>{{ $t("Maximum cap") }}</dt>
        <dd>{{ result.gratuity.currency }} {{ result.gratuity.maximum_amount }}</dd>
      </dl>
    </section>

    <section>
      <h2>{{ $t("Active Legal Rules") }}</h2>
      <p v-if="loadingRules">{{ $t("Loading legal rules...") }}</p>
      <p v-else-if="!legalRuleSet" class="muted">{{ $t("No active legal rule set found.") }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredLegalRuleItems" :label="$t('Legal rules')">
        <table>
          <thead>
            <tr>
              <th>{{ $t("Rule set") }}</th>
              <th>{{ $t("Rule key") }}</th>
              <th>{{ $t("Value") }}</th>
            </tr>
            <tr class="column-filter-row">
              <th><TableColumnFilter v-model="ruleColumnFilters.ruleSet" :label="$t('Filter legal rule set')" /></th>
              <th><TableColumnFilter v-model="ruleColumnFilters.key" :label="$t('Filter legal rule key')" /></th>
              <th><TableColumnFilter v-model="ruleColumnFilters.value" :label="$t('Filter legal rule value')" /></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in pageRows" :key="item.rule_key">
              <td>{{ legalRuleSet.name }} {{ legalRuleSet.version }}</td>
              <td>{{ item.rule_key }}</td>
              <td>{{ item.value }}</td>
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

interface LegalRuleItem {
  rule_key: string
  value: string | number | boolean
}

interface LegalRuleSet {
  name: string
  version: string
  items: LegalRuleItem[]
}

interface GratuityResult {
  employee: EmployeeOption
  gratuity: {
    service_days: number
    service_years: number
    daily_wage: number
    gratuity_days: number
    gratuity_amount: number
    maximum_amount: number
    currency: string
  }
}

const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const auth = useAuthStore()
const employees = ref<EmployeeOption[]>([])
const legalRuleSet = ref<LegalRuleSet | null>(null)
const legalRuleItems = computed(() => legalRuleSet.value?.items || [])
const { filters: ruleColumnFilters, filteredRows: filteredLegalRuleItems } = useTableColumnFilters(
  legalRuleItems,
  [
    { key: 'ruleSet', value: () => legalRuleSet.value ? `${legalRuleSet.value.name} ${legalRuleSet.value.version}` : '' },
    { key: 'key', value: item => item.rule_key },
    { key: 'value', value: item => item.value },
  ],
)
const settings = ref<ComplianceSettings | null>(null)
const result = ref<GratuityResult | null>(null)
const loadingRules = ref(true)
const loadingSettings = ref(true)
const calculating = ref(false)
const savingSettings = ref(false)
const error = ref('')
const settingsError = ref('')
const settingsSaved = ref(false)
const form = reactive({
  employee_id: 0,
  termination_date: new Date().toISOString().slice(0, 10),
  basic_salary: null as number | null,
  unpaid_leave_days: 0,
})
const settingsForm = reactive({
  payroll_day_divisor: 'calendar_30',
  annual_leave_accrual_method: 'monthly',
  annual_leave_carry_forward_allowed: true,
  annual_leave_max_carry_forward_days: null as number | null,
  public_holidays_count_as_annual_leave: false,
  sick_leave_requires_medical_certificate: true,
  sick_leave_notification_days: 3,
  emiratisation_monitoring_enabled: false,
})

interface ComplianceSettings {
  payroll_day_divisor: string
  annual_leave_accrual_method: string
  annual_leave_carry_forward_allowed: boolean
  annual_leave_max_carry_forward_days: string | null
  public_holidays_count_as_annual_leave: boolean
  sick_leave_requires_medical_certificate: boolean
  sick_leave_notification_days: number
  emiratisation_monitoring_enabled: boolean
}

onMounted(async () => {
  const [employeeResponse, rulesResponse, settingsResponse] = await Promise.all([
    api.get<{ employees: EmployeeOption[] }>('/employees'),
    api.get<{ legal_rule_set: LegalRuleSet | null }>('/compliance/legal-rules'),
    api.get<{ compliance_settings: ComplianceSettings }>('/compliance/settings'),
  ])
  employees.value = employeeResponse.data.employees
  legalRuleSet.value = rulesResponse.data.legal_rule_set
  setSettings(settingsResponse.data.compliance_settings)
  loadingRules.value = false
  loadingSettings.value = false
})

async function calculate() {
  calculating.value = true
  error.value = ''
  result.value = null

  try {
    const response = await api.post<GratuityResult>('/compliance/gratuity', {
      ...form,
      basic_salary: form.basic_salary || null,
    })
    result.value = response.data
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to calculate gratuity.')
  } finally {
    calculating.value = false
  }
}

async function saveSettings() {
  savingSettings.value = true
  settingsError.value = ''
  settingsSaved.value = false

  try {
    const response = await api.put<{ compliance_settings: ComplianceSettings }>('/compliance/settings', {
      ...settingsForm,
      annual_leave_max_carry_forward_days: settingsForm.annual_leave_max_carry_forward_days || null,
    })
    setSettings(response.data.compliance_settings)
    settingsSaved.value = true
    forms.compliance = false
  } catch (err) {
    settingsError.value = apiErrorMessage(err, 'Unable to save compliance settings.')
  } finally {
    savingSettings.value = false
  }
}

function setSettings(nextSettings: ComplianceSettings) {
  settings.value = nextSettings
  settingsForm.payroll_day_divisor = nextSettings.payroll_day_divisor
  settingsForm.annual_leave_accrual_method = nextSettings.annual_leave_accrual_method
  settingsForm.annual_leave_carry_forward_allowed = nextSettings.annual_leave_carry_forward_allowed
  settingsForm.annual_leave_max_carry_forward_days = nextSettings.annual_leave_max_carry_forward_days === null
    ? null
    : Number(nextSettings.annual_leave_max_carry_forward_days)
  settingsForm.public_holidays_count_as_annual_leave = nextSettings.public_holidays_count_as_annual_leave
  settingsForm.sick_leave_requires_medical_certificate = nextSettings.sick_leave_requires_medical_certificate
  settingsForm.sick_leave_notification_days = nextSettings.sick_leave_notification_days
  settingsForm.emiratisation_monitoring_enabled = nextSettings.emiratisation_monitoring_enabled
}

function resetSettings() {
  if (settings.value) setSettings(settings.value)
  settingsError.value = ''
  settingsSaved.value = false
}
</script>

<style scoped>
.muted {
  margin: 6px 0 0;
  color: var(--color-muted);
}

section h2 {
  margin: 0 0 12px;
}
</style>
