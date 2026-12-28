<template>
  <section class="page">
    <header>
      <div>
        <h1>{{ $t("Emiratisation") }}</h1>
        <p class="muted">{{ $t("Monitor UAE citizen workforce targets using company category and active employee records.") }}</p>
      </div>
    </header>

    <ActionFormPanel v-if="company && settings" v-model:open="forms.emiratisation" :action-label="$t('Edit Emiratisation settings')" :busy="savingSettings" :disabled="!auth.hasPermission('settings.update')" @create="resetSettings" @cancel="resetSettings">
      <form class="form-grid" @submit.prevent="saveSettings">
        <label class="checkbox-label">
          <input v-model="companyForm.emiratisation_applicable" type="checkbox">
          {{ $t("Emiratisation applies to this company") }}
        </label>
        <label class="checkbox-label">
          <input v-model="settingsForm.emiratisation_monitoring_enabled" type="checkbox">
          {{ $t("Enable monitoring") }}
        </label>
        <label>
          {{ $t("Company category") }}
          <select v-model="companyForm.emiratisation_category">
            <option value="not_applicable">{{ $t("Not applicable") }}</option>
            <option value="large_50_plus">{{ $t("Large company, 50+ workers") }}</option>
            <option value="selected_20_to_49">{{ $t("Selected 20-49 worker company") }}</option>
          </select>
        </label>
        <label>
          {{ $t("Economic sector code") }}
          <input v-model="companyForm.economic_sector_code">
        </label>
        <label>
          {{ $t("MoHRE establishment number") }}
          <input v-model="companyForm.mohre_establishment_number">
        </label>
        <p v-if="settingsError" class="error">{{ $t(settingsError) }}</p>
        <p v-if="settingsSaved" class="muted">{{ $t("Emiratisation settings saved.") }}</p>
        <button v-if="auth.hasPermission('settings.update')" type="submit" :disabled="savingSettings">
          {{ savingSettings ? $t("Saving...") : $t("Save settings") }}
        </button>
      </form>
    </ActionFormPanel>
    <p v-else-if="loading">{{ $t("Loading Emiratisation setup...") }}</p>
    <p v-if="settingsSaved" role="status">{{ $t("Emiratisation settings saved.") }}</p>
    <dl v-if="company && settings && !forms.emiratisation" class="detail-list">
      <dt>{{ $t("Applicable") }}</dt><dd>{{ company.emiratisation_applicable ? $t("Yes") : $t("No") }}</dd>
      <dt>{{ $t("Monitoring") }}</dt><dd>{{ settings.emiratisation_monitoring_enabled ? $t("Enabled") : $t("Disabled") }}</dd>
      <dt>{{ $t("Category") }}</dt><dd>{{ $t(label(company.emiratisation_category)) }}</dd>
      <dt>{{ $t("Economic sector") }}</dt><dd>{{ company.economic_sector_code || '-' }}</dd>
      <dt>{{ $t("MoHRE establishment") }}</dt><dd>{{ company.mohre_establishment_number || '-' }}</dd>
    </dl>

    <section v-if="snapshot" class="metrics-grid">
      <article>
        <span>{{ $t("Compliance status") }}</span>
        <strong>{{ $t(label(snapshot.compliance_status)) }}</strong>
      </article>
      <article>
        <span>{{ $t("Active workers") }}</span>
        <strong>{{ snapshot.total_active_workers }}</strong>
      </article>
      <article>
        <span>{{ $t("Skilled workers") }}</span>
        <strong>{{ snapshot.total_skilled_workers }}</strong>
      </article>
      <article>
        <span>{{ $t("Skilled UAE citizens") }}</span>
        <strong>{{ snapshot.total_skilled_uae_citizens }}</strong>
      </article>
      <article>
        <span>{{ $t("Required UAE citizens") }}</span>
        <strong>{{ snapshot.required_uae_citizens }}</strong>
      </article>
      <article>
        <span>{{ $t("Missing UAE citizens") }}</span>
        <strong>{{ snapshot.missing_uae_citizens }}</strong>
      </article>
      <article>
        <span>{{ $t("Estimated contribution exposure") }}</span>
        <strong>{{ money(snapshot.estimated_contribution_amount) }}</strong>
      </article>
    </section>

    <section>
      <div class="button-row">
        <button type="button" class="secondary" :disabled="loading" @click="loadCompliance">{{ $t("Refresh calculation") }}</button>
        <button
          v-if="auth.hasPermission('settings.update')"
          type="button"
          :disabled="savingSnapshot || !snapshot || Boolean(organizationScope.branchId)"
          @click="saveSnapshot"
        >
          {{ savingSnapshot ? $t("Saving...") : $t("Save snapshot") }}
        </button>
      </div>
      <p v-if="snapshotError" class="error">{{ $t(snapshotError) }}</p>
      <p v-if="snapshotSaved" class="muted">{{ $t("Snapshot saved.") }}</p>
    </section>

    <section v-if="latestSnapshot">
      <h2>{{ $t("Latest Saved Snapshot") }}</h2>
      <dl class="detail-list">
        <dt>{{ $t("Date") }}</dt>
        <dd>{{ latestSnapshot.snapshot_date }}</dd>
        <dt>{{ $t("Status") }}</dt>
        <dd>{{ $t(label(latestSnapshot.compliance_status)) }}</dd>
        <dt>{{ $t("Required") }}</dt>
        <dd>{{ latestSnapshot.required_uae_citizens }}</dd>
        <dt>{{ $t("Missing") }}</dt>
        <dd>{{ latestSnapshot.missing_uae_citizens }}</dd>
      </dl>
    </section>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface Company {
  name: string
  legal_name: string | null
  trade_license_number: string | null
  tax_registration_number: string | null
  country: string
  emirate: string | null
  default_currency: string
  timezone: string
  status: string
  emiratisation_applicable: boolean
  emiratisation_category: string
  economic_sector_code: string | null
  mohre_establishment_number: string | null
}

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

interface EmiratisationSnapshot {
  snapshot_date?: string
  total_active_workers: number
  total_skilled_workers: number
  total_active_uae_citizens: number
  total_skilled_uae_citizens: number
  required_uae_citizens: number
  missing_uae_citizens: number
  estimated_contribution_amount: string | number
  compliance_status: string
}

const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const auth = useAuthStore()
const organizationScope = useOrganizationScopeStore()
const loading = ref(true)
const savingSettings = ref(false)
const savingSnapshot = ref(false)
const settingsSaved = ref(false)
const snapshotSaved = ref(false)
const settingsError = ref('')
const snapshotError = ref('')
const company = ref<Company | null>(null)
const settings = ref<ComplianceSettings | null>(null)
const snapshot = ref<EmiratisationSnapshot | null>(null)
const latestSnapshot = ref<EmiratisationSnapshot | null>(null)
const companyForm = reactive<Company>({
  name: '',
  legal_name: null,
  trade_license_number: null,
  tax_registration_number: null,
  country: 'AE',
  emirate: null,
  default_currency: 'AED',
  timezone: 'Asia/Dubai',
  status: 'active',
  emiratisation_applicable: false,
  emiratisation_category: 'not_applicable',
  economic_sector_code: null,
  mohre_establishment_number: null,
})
const settingsForm = reactive({
  emiratisation_monitoring_enabled: false,
})

onMounted(loadAll)

async function loadAll() {
  loading.value = true
  settingsError.value = ''
  snapshotError.value = ''

  try {
    const [companyResponse, settingsResponse] = await Promise.all([
      api.get<{ company: Company }>('/company'),
      api.get<{ compliance_settings: ComplianceSettings }>('/compliance/settings'),
    ])
    setCompany(companyResponse.data.company)
    setSettings(settingsResponse.data.compliance_settings)
    await loadCompliance()
  } catch (err) {
    settingsError.value = apiErrorMessage(err, 'Unable to load Emiratisation setup.')
  } finally {
    loading.value = false
  }
}

async function loadCompliance() {
  snapshotError.value = ''

  try {
    const response = await api.get<{ snapshot: EmiratisationSnapshot, latest_snapshot: EmiratisationSnapshot | null }>('/compliance/emiratisation')
    snapshot.value = response.data.snapshot
    latestSnapshot.value = response.data.latest_snapshot
  } catch (err) {
    snapshotError.value = apiErrorMessage(err, 'Unable to calculate Emiratisation status.')
  }
}

async function saveSettings() {
  if (!settings.value) return

  savingSettings.value = true
  settingsSaved.value = false
  settingsError.value = ''

  try {
    const [companyResponse, settingsResponse] = await Promise.all([
      api.put<{ company: Company }>('/company', companyPayload()),
      api.put<{ compliance_settings: ComplianceSettings }>('/compliance/settings', {
        ...settings.value,
        annual_leave_max_carry_forward_days: settings.value.annual_leave_max_carry_forward_days
          ? Number(settings.value.annual_leave_max_carry_forward_days)
          : null,
        emiratisation_monitoring_enabled: settingsForm.emiratisation_monitoring_enabled,
      }),
    ])
    setCompany(companyResponse.data.company)
    setSettings(settingsResponse.data.compliance_settings)
    settingsSaved.value = true
    await loadCompliance()
    forms.emiratisation = false
  } catch (err) {
    settingsError.value = apiErrorMessage(err, 'Unable to save Emiratisation settings.')
  } finally {
    savingSettings.value = false
  }
}

async function saveSnapshot() {
  savingSnapshot.value = true
  snapshotSaved.value = false
  snapshotError.value = ''

  try {
    const response = await api.post<{ snapshot: EmiratisationSnapshot }>('/compliance/emiratisation/snapshot', {})
    latestSnapshot.value = response.data.snapshot
    snapshotSaved.value = true
  } catch (err) {
    snapshotError.value = apiErrorMessage(err, 'Unable to save Emiratisation snapshot.')
  } finally {
    savingSnapshot.value = false
  }
}

function setCompany(nextCompany: Company) {
  company.value = nextCompany
  Object.assign(companyForm, nextCompany)
}

function setSettings(nextSettings: ComplianceSettings) {
  settings.value = nextSettings
  settingsForm.emiratisation_monitoring_enabled = nextSettings.emiratisation_monitoring_enabled
}

function resetSettings() {
  if (company.value) setCompany(company.value)
  if (settings.value) setSettings(settings.value)
  settingsError.value = ''
  settingsSaved.value = false
}

function companyPayload() {
  return {
    ...companyForm,
    country: companyForm.country.toUpperCase(),
    default_currency: companyForm.default_currency.toUpperCase(),
    legal_name: companyForm.legal_name || null,
    trade_license_number: companyForm.trade_license_number || null,
    tax_registration_number: companyForm.tax_registration_number || null,
    emirate: companyForm.emirate || null,
    economic_sector_code: companyForm.economic_sector_code || null,
    mohre_establishment_number: companyForm.mohre_establishment_number || null,
  }
}

function label(value: string) {
  return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function money(value: string | number) {
  return `AED ${Number(value).toFixed(2)}`
}
</script>

<style scoped>
.muted {
  margin: 6px 0 0;
  color: var(--color-muted);
}

.metrics-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 12px;
}

.metrics-grid article {
  display: grid;
  gap: 6px;
  border: 1px solid var(--color-border);
  border-radius: 8px;
  padding: 16px;
}

.metrics-grid span {
  color: var(--color-muted);
  font-size: 13px;
}

.metrics-grid strong {
  color: var(--color-text);
  font-size: 24px;
}
</style>
