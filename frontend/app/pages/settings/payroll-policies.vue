<template>
  <section class="page">
    <header>
      <div>
        <h1>{{ $t("Payroll Policies") }}</h1>
        <p class="muted">{{ $t("Configure payroll calculation basis used by salary-linked leave and payroll outputs.") }}</p>
      </div>
    </header>

    <ActionFormPanel v-if="settings" v-model:open="forms.payrollPolicy" :action-label="$t('Edit payroll policy')" :busy="saving" :disabled="!auth.hasPermission('settings.update')" @create="resetPolicy" @cancel="resetPolicy">
      <form class="form-grid" @submit.prevent="save">
        <label>
          {{ $t("Daily wage divisor") }}
          <select v-model="form.payroll_day_divisor" required>
            <option value="calendar_30">{{ $t("30-day calendar") }}</option>
            <option value="actual_calendar_days">{{ $t("Actual calendar days") }}</option>
            <option value="working_days">{{ $t("Working days in month") }}</option>
          </select>
        </label>
        <section class="policy-preview">
          <strong>{{ divisorLabel }}</strong>
          <span>{{ divisorDescription }}</span>
        </section>
        <p v-if="error" class="error">{{ $t(error) }}</p>
        <p v-if="saved" class="muted">{{ $t("Payroll policy saved.") }}</p>
        <button v-if="auth.hasPermission('settings.update')" type="submit" :disabled="saving">
          {{ saving ? $t("Saving...") : $t("Save payroll policy") }}
        </button>
      </form>
    </ActionFormPanel>
    <p v-else-if="loading">{{ $t("Loading payroll policy...") }}</p>
    <p v-if="saved" role="status">{{ $t("Payroll policy saved.") }}</p>
    <section v-if="settings && !forms.payrollPolicy" class="policy-preview">
      <strong>{{ divisorLabels[settings.payroll_day_divisor] }}</strong>
      <span>{{ divisorDescriptions[settings.payroll_day_divisor] }}</span>
    </section>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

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

const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const auth = useAuthStore()
const loading = ref(true)
const saving = ref(false)
const saved = ref(false)
const error = ref('')
const settings = ref<ComplianceSettings | null>(null)
const form = reactive({
  payroll_day_divisor: 'calendar_30',
})

const divisorLabel = computed(() => divisorLabels[form.payroll_day_divisor] || divisorLabels.calendar_30)
const divisorDescription = computed(() => divisorDescriptions[form.payroll_day_divisor] || divisorDescriptions.calendar_30)
const divisorLabels: Record<string, string> = {
  calendar_30: 'Basic salary / 30',
  actual_calendar_days: 'Basic salary / actual days in month',
  working_days: 'Basic salary / working days in month',
}
const divisorDescriptions: Record<string, string> = {
  calendar_30: 'Uses a fixed divisor for daily wage calculations.',
  actual_calendar_days: 'Uses 28, 29, 30, or 31 days based on the leave month.',
  working_days: 'Uses weekdays in the leave month and excludes weekends.',
}

onMounted(load)

async function load() {
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<{ compliance_settings: ComplianceSettings }>('/compliance/settings')
    setSettings(response.data.compliance_settings)
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to load payroll policy.')
  } finally {
    loading.value = false
  }
}

async function save() {
  if (!settings.value) return

  saving.value = true
  saved.value = false
  error.value = ''

  try {
    // Feature flow step 1: payroll policy edits preserve the wider compliance settings payload while changing only payroll calculation basis.
    const response = await api.put<{ compliance_settings: ComplianceSettings }>('/compliance/settings', {
      ...settings.value,
      payroll_day_divisor: form.payroll_day_divisor,
      annual_leave_max_carry_forward_days: settings.value.annual_leave_max_carry_forward_days
        ? Number(settings.value.annual_leave_max_carry_forward_days)
        : null,
    })
    setSettings(response.data.compliance_settings)
    saved.value = true
    forms.payrollPolicy = false
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to save payroll policy.')
  } finally {
    saving.value = false
  }
}

function setSettings(nextSettings: ComplianceSettings) {
  settings.value = nextSettings
  form.payroll_day_divisor = nextSettings.payroll_day_divisor
}

function resetPolicy() {
  if (settings.value) setSettings(settings.value)
  error.value = ''
  saved.value = false
}
</script>

<style scoped>
.muted {
  margin: 6px 0 0;
  color: var(--color-muted);
}

.policy-preview {
  display: grid;
  gap: 4px;
  align-self: end;
  color: #35444c;
}

.policy-preview strong {
  color: var(--color-text);
}
</style>
