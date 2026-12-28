<template>
  <section class="page">
    <h1>Company settings</h1>
    <p v-if="loading">Loading company...</p>
    <ActionFormPanel v-else v-model:open="forms.company" action-label="Edit company" :busy="saving" @create="resetCompany" @cancel="resetCompany">
      <form class="form-grid" @submit.prevent="submit">
        <label>
          Name
          <input v-model="form.name" required>
        </label>
        <label>
          Legal name
          <input v-model="form.legal_name">
        </label>
        <label>
          Trade license number
          <input v-model="form.trade_license_number">
        </label>
        <label>
          Tax registration number
          <input v-model="form.tax_registration_number">
        </label>
        <label>
          MoHRE establishment number
          <input v-model="form.mohre_establishment_number">
        </label>
        <label>
          WPS bank name
          <input v-model="form.wps_bank_name">
        </label>
        <label>
          WPS provider profile
          <select v-model="form.wps_provider">
            <option value="generic">Generic SIF</option>
            <option value="fab">FAB</option>
            <option value="emirates_nbd">Emirates NBD</option>
          </select>
        </label>
        <label>
          WPS agent code
          <input v-model="form.wps_agent_code">
        </label>
        <label>
          WPS sender ID
          <input v-model="form.wps_file_sender_id">
        </label>
        <label>
          Country
          <input v-model="form.country" maxlength="2" required>
        </label>
        <label>
          UAE location
          <input v-model="form.emirate">
        </label>
        <label>
          Currency
          <input v-model="form.default_currency" maxlength="3" required>
        </label>
        <label>
          Timezone
          <input v-model="form.timezone" required>
        </label>
        <label>
          Status
          <select v-model="form.status">
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
            <option value="suspended">Suspended</option>
          </select>
        </label>
        <label v-if="!scope.branchId" class="checkbox-label">
          <input v-model="form.self_service_punch_enabled" type="checkbox">
          Allow employees to punch in and out
        </label>
        <p v-if="error" class="error">{{ error }}</p>
        <p v-if="saved">Company saved.</p>
        <button type="submit" :disabled="saving">{{ saving ? 'Saving...' : 'Save company' }}</button>
      </form>
    </ActionFormPanel>
    <p v-if="saved" role="status">Company saved.</p>
    <dl v-if="!loading && !forms.company" class="detail-list">
      <dt>Name</dt><dd>{{ savedCompany.name || '-' }}</dd>
      <dt>Legal name</dt><dd>{{ savedCompany.legal_name || '-' }}</dd>
      <dt>Trade license</dt><dd>{{ savedCompany.trade_license_number || '-' }}</dd>
      <dt>Tax registration</dt><dd>{{ savedCompany.tax_registration_number || '-' }}</dd>
      <dt>Country / UAE location</dt><dd>{{ savedCompany.country }} {{ savedCompany.emirate }}</dd>
      <dt>Currency</dt><dd>{{ savedCompany.default_currency }}</dd>
      <dt>Timezone</dt><dd>{{ savedCompany.timezone }}</dd>
      <dt>Status</dt><dd>{{ savedCompany.status }}</dd>
      <dt>Employee punching</dt><dd>{{ savedCompany.self_service_punch_enabled ? 'Enabled' : 'Disabled' }}</dd>
    </dl>
    <section class="billing-panel">
      <h2>Billing</h2>
      <p v-if="billingLoading">Loading billing status...</p>
      <template v-else-if="billing">
        <template v-if="billing.company_subscription">
          <p><strong>{{ billing.company_subscription.plan?.name || 'Current plan' }}</strong></p>
          <p class="muted">
            {{ label(billing.company_subscription.status) }}
            <span v-if="billing.company_subscription.current_period_ends_on">
              until {{ billing.company_subscription.current_period_ends_on }}
            </span>
          </p>
        </template>
        <p v-else class="muted">No subscription assigned yet.</p>
        <ul v-if="billing.billing_invoices.length" class="invoice-list">
          <li v-for="invoice in billing.billing_invoices" :key="invoice.id">
            <a :href="api.url(`/billing/invoices/${invoice.id}/download`)" download>Download invoice {{ invoice.invoice_number }}</a>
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
