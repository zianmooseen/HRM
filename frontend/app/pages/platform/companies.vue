<template>
  <section class="page">
    <div class="client-heading">
      <h1>{{ $t("Clients and companies") }}</h1>
      <button v-if="auth.hasRole('super_admin')" type="button" :class="{ secondary: showForm }" :disabled="saving" @click="toggleCreateClient">{{ showForm ? $t("Cancel") : $t("Add client") }}</button>
    </div>
    <p v-if="error" role="alert" class="error">{{ $t(error) }}</p>
    <p v-if="notice" role="status">{{ notice }}</p>
    <form v-if="showForm" class="client-form" @submit.prevent="createClient">
      <h2>{{ $t("Add client") }}</h2>
      <p>{{ $t("The client will be ready to sign in after setup completes.") }}</p>
      <div class="client-fields">
        <label>{{ $t("Company name") }}<input v-model="form.company_name" required maxlength="255"></label>
        <label>{{ $t("Admin name") }}<input v-model="form.admin_name" required maxlength="255" autocomplete="name"></label>
        <label>{{ $t("Admin email") }}<input v-model="form.admin_email" type="email" required maxlength="255" autocomplete="email"></label>
        <label>{{ $t("Admin username") }}<input v-model="form.admin_username" required maxlength="100" pattern="[a-zA-Z0-9._-]+" autocomplete="off"></label>
        <label>{{ $t("Initial password") }}<input v-model="form.admin_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"><small>{{ $t("At least 12 characters. Share securely with the client admin.") }}</small></label>
        <label>{{ $t("UAE location") }}<input v-model="form.emirate" maxlength="100"></label>
        <label>{{ $t("Subscription plan") }}<select v-model="form.subscription_plan_id"><option :value="null">{{ $t("Assign later") }}</option><option v-for="plan in plans" :key="plan.id" :value="plan.id">{{ plan.name }}</option></select></label>
      </div>
      <div class="button-row">
        <button type="submit" :disabled="saving">{{ saving ? $t("Setting up client…") : $t("Create client") }}</button>
        <button type="button" class="secondary" :disabled="saving" @click="cancelCreateClient">{{ $t("Cancel") }}</button>
      </div>
    </form>
    <p v-if="loading" role="status">{{ $t("Loading clients…") }}</p>
    <PagedTable v-if="clients.length" v-slot="{ pageRows }" :rows="clients" :label="$t('Clients')">
      <table>
      <caption>{{ $t("Client setup") }}</caption>
      <thead><tr><th>{{ $t("Client") }}</th><th>{{ $t("Client reference") }}</th><th>{{ $t("Setup status") }}</th><th>{{ $t("Action") }}</th></tr></thead>
      <tbody>
        <tr v-for="client in pageRows" :key="client.id">
          <td>{{ client.company_name }}</td>
          <td>{{ client.client_code }}</td>
          <td>{{ client.maintenance ? $t("Paused for maintenance") : $t(label(client.provisioning_status)) }}<p v-if="client.latest_run?.error_message" class="error">{{ client.latest_run.error_message }}</p></td>
          <td><button v-if="client.provisioning_status !== 'ready'" type="button" :disabled="retrying !== null" @click="retryClient(client)">{{ retrying === client.id ? $t("Retrying…") : $t("Retry setup") }}</button><span v-else>{{ client.maintenance ? $t("Sign-in paused") : $t("Ready to sign in") }}</span></td>
        </tr>
      </tbody>
    </table>
    </PagedTable>
    <p v-if="!loading && !companies.length">{{ $t("No companies yet. Add your first client to get started.") }}</p>
    <PagedTable v-else-if="companies.length" v-slot="{ pageRows }" :rows="filteredCompanies" :label="$t('Companies')">
      <table>
      <caption>{{ $t("Companies") }}</caption>
      <thead>
        <tr><th>{{ $t("Name") }}</th><th>{{ $t("UAE location") }}</th><th>{{ $t("Status") }}</th><th>{{ $t("Billing") }}</th></tr>
        <tr class="column-filter-row">
          <th><TableColumnFilter v-model="columnFilters.name" :label="$t('Filter company name')" /></th>
          <th><TableColumnFilter v-model="columnFilters.emirate" :label="$t('Filter company UAE location')" /></th>
          <th><TableColumnFilter v-model="columnFilters.status" :label="$t('Filter company status')" /></th>
          <th><TableColumnFilter v-model="columnFilters.billing" :label="$t('Filter company billing')" /></th>
        </tr>
      </thead>
      <tbody><tr v-for="company in pageRows" :key="company.id"><td>{{ company.name }}</td><td>{{ company.emirate || '-' }}</td><td>{{ $t(company.status) }}</td><td>{{ billingStatus(company.id) }}</td></tr></tbody>
    </table>
    </PagedTable>
  </section>
</template>

<script setup lang="ts">
import type { OrganizationScopePayload } from '../../../../shared/types/organization-scope'

definePageMeta({ middleware: ['auth'] })

interface Client {
  id: number
  company_name: string
  client_code: string
  provisioning_status: 'pending' | 'provisioning' | 'failed' | 'ready'
  maintenance: boolean
  latest_run: { error_message: string | null } | null
}
interface Company { id: number, name: string, emirate: string | null, status: string }
interface Subscription { company_id: number, status: string, plan: { name: string } | null }
interface Plan { id: number, name: string, status: string }

const api = useApiClient()
const auth = useAuthStore()
const scope = useOrganizationScopeStore()
const companies = ref<Company[]>([])
const clients = ref<Client[]>([])
const subscriptions = ref<Subscription[]>([])
const plans = ref<Plan[]>([])
const loading = ref(true)
const saving = ref(false)
const retrying = ref<number | null>(null)
const showForm = ref(false)
const error = ref('')
const notice = ref('')
const initialForm = () => ({ company_name: '', admin_name: '', admin_email: '', admin_username: '', admin_password: '', emirate: '', subscription_plan_id: null as number | null })
const form = reactive(initialForm())

function cancelCreateClient() {
  if (saving.value) return
  showForm.value = false
  Object.assign(form, initialForm())
  error.value = ''
}

function toggleCreateClient() {
  if (saving.value) return
  if (showForm.value) cancelCreateClient()
  else {
    Object.assign(form, initialForm())
    error.value = ''
    showForm.value = true
  }
}
const { filters: columnFilters, filteredRows: filteredCompanies } = useTableColumnFilters(companies, [
  { key: 'name', value: company => company.name },
  { key: 'emirate', value: company => company.emirate },
  { key: 'status', value: company => company.status },
  { key: 'billing', value: company => billingStatus(company.id) },
])

async function load() {
  const [companyResponse, subscriptionResponse, clientResponse, planResponse] = await Promise.all([
    api.get<{ companies: Company[] }>('/companies'),
    api.get<{ company_subscriptions: Subscription[] }>('/platform/billing/subscriptions'),
    api.get<{ clients: Client[] }>('/platform/clients'),
    api.get<{ subscription_plans: Plan[] }>('/platform/billing/plans'),
  ])
  companies.value = companyResponse.data.companies
  subscriptions.value = subscriptionResponse.data.company_subscriptions
  clients.value = clientResponse.data.clients
  plans.value = planResponse.data.subscription_plans.filter(plan => plan.status === 'active')
}

async function refreshScope() {
  const response = await api.get<OrganizationScopePayload>('/organization-scope')
  scope.refreshOptions(response.data.companies)
}

async function createClient() {
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    // 1. Reserve the client and complete setup before allowing sign-in.
    const response = await api.post<{ client: Client }>('/platform/clients', form)
    const client = response.data.client
    notice.value = client.provisioning_status === 'ready'
      ? `${client.company_name} is ready. The admin can sign in with their username or email and password.`
      : 'Client saved, but setup needs attention. Use Retry setup after resolving the reported issue.'
    Object.assign(form, initialForm())
    showForm.value = false
    // 2. Refresh the directory and available company selection.
    await load()
    await refreshScope()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Could not complete client creation. Refresh the list before trying again.')
  } finally {
    saving.value = false
  }
}

async function retryClient(client: Client) {
  retrying.value = client.id
  error.value = ''
  try {
    await api.post(`/platform/clients/${client.id}/retry`, {})
    await load()
    await refreshScope()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Could not retry setup.')
  } finally {
    retrying.value = null
  }
}

onMounted(async () => {
  try { await load() } catch (err) { error.value = apiErrorMessage(err, 'Unable to load clients.') } finally { loading.value = false }
})

function billingStatus(companyId: number) {
  const subscription = subscriptions.value.find(item => item.company_id === companyId)
  return subscription ? `${label(subscription.status)} - ${subscription.plan?.name || 'Plan'}` : 'No subscription'
}
function label(value: string) { return value.replace(/_/g, ' ').replace(/\b\w/g, letter => letter.toUpperCase()) }
</script>

<style scoped>
.client-heading { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.client-form { padding: 20px; border: 1px solid var(--color-border); border-radius: 8px; margin: 16px 0; }
.client-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 16px; margin-bottom: 20px; }
.client-fields label { display: grid; gap: 6px; align-content: start; }
.client-fields input, .client-fields select { width: 100%; min-height: 40px; padding: 8px; border: 1px solid var(--color-input-border); border-radius: 6px; }
small { color: #52616b; }
.error { color: #9f1d35; }
caption { text-align: left; font-weight: 600; padding: 16px 0 8px; }
</style>
