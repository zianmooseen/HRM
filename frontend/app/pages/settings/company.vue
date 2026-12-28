<template>
  <section class="page">
    <h1>{{ $t("Company settings") }}</h1>
    <p v-if="loading">{{ $t("Loading company...") }}</p>
    <ActionFormPanel v-else v-model:open="forms.company" :action-label="$t('Edit company')" :busy="saving" @create="resetCompany" @cancel="resetCompany">
      <form class="form-grid" @submit.prevent="submit">
        <label>
          {{ $t("Name") }}
          <input v-model="form.name" required>
        </label>
        <label>
          {{ $t("Legal name") }}
          <input v-model="form.legal_name">
        </label>
        <label>
          {{ $t("Trade license number") }}
          <input v-model="form.trade_license_number">
        </label>
        <label>
          {{ $t("Tax registration number") }}
          <input v-model="form.tax_registration_number">
        </label>
        <label>
          {{ $t("MoHRE establishment number") }}
          <input v-model="form.mohre_establishment_number">
        </label>
        <label>
          {{ $t("WPS bank name") }}
          <input v-model="form.wps_bank_name">
        </label>
        <label>
          {{ $t("WPS provider profile") }}
          <select v-model="form.wps_provider">
            <option value="generic">{{ $t("Generic SIF") }}</option>
            <option value="fab">{{ $t("FAB") }}</option>
            <option value="emirates_nbd">{{ $t("Emirates NBD") }}</option>
          </select>
        </label>
        <label>
          {{ $t("WPS agent code") }}
          <input v-model="form.wps_agent_code">
        </label>
        <label>
          {{ $t("WPS sender ID") }}
          <input v-model="form.wps_file_sender_id">
        </label>
        <label>
          {{ $t("Country") }}
          <input v-model="form.country" maxlength="2" required>
        </label>
        <label>
          {{ $t("UAE location") }}
          <input v-model="form.emirate">
        </label>
        <label>
          {{ $t("Currency") }}
          <input v-model="form.default_currency" maxlength="3" required>
        </label>
        <label>
          {{ $t("Timezone") }}
          <input v-model="form.timezone" required>
        </label>
        <label>
          {{ $t("Status") }}
          <select v-model="form.status">
            <option value="active">{{ $t("Active") }}</option>
            <option value="inactive">{{ $t("Inactive") }}</option>
            <option value="suspended">{{ $t("Suspended") }}</option>
          </select>
        </label>
        <label v-if="!scope.branchId" class="checkbox-label">
          <input v-model="form.self_service_punch_enabled" type="checkbox">
          {{ $t("Allow employees to punch in and out") }}
        </label>
        <p v-if="error" class="error">{{ $t(error) }}</p>
        <p v-if="saved">{{ $t("Company saved.") }}</p>
        <button type="submit" :disabled="saving">{{ saving ? $t("Saving...") : $t("Save company") }}</button>
      </form>
    </ActionFormPanel>
    <p v-if="saved" role="status">{{ $t("Company saved.") }}</p>
    <dl v-if="!loading && !forms.company" class="detail-list">
      <dt>{{ $t("Name") }}</dt><dd>{{ savedCompany.name || '-' }}</dd>
      <dt>{{ $t("Legal name") }}</dt><dd>{{ savedCompany.legal_name || '-' }}</dd>
      <dt>{{ $t("Trade license") }}</dt><dd>{{ savedCompany.trade_license_number || '-' }}</dd>
      <dt>{{ $t("Tax registration") }}</dt><dd>{{ savedCompany.tax_registration_number || '-' }}</dd>
      <dt>{{ $t("Country / UAE location") }}</dt><dd>{{ savedCompany.country }} {{ savedCompany.emirate }}</dd>
      <dt>{{ $t("Currency") }}</dt><dd>{{ savedCompany.default_currency }}</dd>
      <dt>{{ $t("Timezone") }}</dt><dd>{{ savedCompany.timezone }}</dd>
      <dt>{{ $t("Status") }}</dt><dd>{{ $t(savedCompany.status) }}</dd>
      <dt>{{ $t("Employee punching") }}</dt><dd>{{ savedCompany.self_service_punch_enabled ? $t("Enabled") : $t("Disabled") }}</dd>
    </dl>
    <section class="billing-panel">
      <h2>{{ $t("Billing") }}</h2>
      <p v-if="billingLoading">{{ $t("Loading billing status...") }}</p>
      <template v-else-if="billing">
        <template v-if="billing.company_subscription">
          <p><strong>{{ billing.company_subscription.plan?.name || $t("Current plan") }}</strong></p>
          <p class="muted">
            {{ $t(label(billing.company_subscription.status)) }}
            <span v-if="billing.company_subscription.current_period_ends_on">
              {{ $t("until") }} {{ billing.company_subscription.current_period_ends_on }}
            </span>
          </p>
        </template>
        <p v-else class="muted">{{ $t("No subscription assigned yet.") }}</p>
        <ul v-if="billing.billing_invoices.length" class="invoice-list">
          <li v-for="invoice in billing.billing_invoices" :key="invoice.id">
            <a :href="api.url(`/billing/invoices/${invoice.id}/download`)" download>{{ $t("Download invoice") }} {{ invoice.invoice_number }}</a>
          </li>
        </ul>
      </template>
    </section>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface BillingSummary {
  company_subscription: {
    plan?: { name: string } | null
    status: string
    current_period_ends_on: string | null
  } | null
  billing_invoices: { id: number, invoice_number: string }[]
}

const api = useApiClient()
const auth = useAuthStore()
const scope = useOrganizationScopeStore()
const forms = reactive<Record<string, boolean>>({})
const loading = ref(true)
const saving = ref(false)
const saved = ref(false)
const error = ref('')
const form = reactive<any>({})
const savedCompany = ref<Record<string, any>>({})
const billing = ref<BillingSummary | null>(null)
const billingLoading = ref(true)

onMounted(async () => {
  try {
    const [companyResponse, billingResponse] = await Promise.all([
      api.get<{ company: any }>('/company'),
      api.get<BillingSummary>('/billing/current'),
    ])
    Object.assign(form, companyResponse.data.company)
    savedCompany.value = { ...companyResponse.data.company }
    billing.value = billingResponse.data
  } finally {
    loading.value = false
    billingLoading.value = false
  }
})

async function submit() {
  saving.value = true
  saved.value = false
  error.value = ''

  try {
    const payload = { ...form }
    if (scope.branchId) delete payload.self_service_punch_enabled
    const response = await api.put<{ company: any }>('/company', payload)
    Object.assign(form, response.data.company)
    savedCompany.value = { ...response.data.company }
    const company = response.data.company
    scope.refreshOptions(scope.companies.map(item => item.id === company.id ? { ...item, timezone: company.timezone } : item))
    if (auth.user?.companies) {
      auth.user.companies = auth.user.companies.map(item => item.id === company.id ? { ...item, timezone: company.timezone } : item)
    }
    saved.value = true
    forms.company = false
  } catch {
    error.value = 'Unable to save company.'
  } finally {
    saving.value = false
  }
}

function label(value: string) {
  return value.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function resetCompany() {
  Object.assign(form, savedCompany.value)
  error.value = ''
  saved.value = false
}
</script>

<style scoped>
.billing-panel {
  display: grid;
  gap: 6px;
  margin-bottom: 20px;
  border: 1px solid var(--color-border);
  border-radius: 8px;
  background: #ffffff;
  padding: 16px;
}

.billing-panel h2,
.billing-panel p {
  margin: 0;
}

.invoice-list {
  margin: 0;
  padding-inline-start: 1.25rem;
}

.muted {
  color: var(--color-muted);
}
</style>
