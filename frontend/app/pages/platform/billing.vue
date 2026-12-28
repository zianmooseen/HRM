<template>
  <section class="page">
    <header>
      <div>
        <h1>{{ $t("Platform Billing") }}</h1>
        <p class="muted">{{ $t("Manage SaaS plans, company subscriptions, and client invoices.") }}</p>
      </div>
    </header>

    <p v-if="loadError" class="error">{{ $t(loadError) }}</p>

    <section class="panel">
      <header>
        <div>
          <h2>{{ $t("Subscription Plans") }}</h2>
          <p class="muted">{{ $t("Internal plan catalog used when assigning companies to billing tiers.") }}</p>
        </div>
      </header>
      <ActionFormPanel v-model:open="forms.plan" :action-label="$t('Create plan')" :busy="savingPlan" @create="resetPlanDraft" @cancel="resetPlanDraft">
        <form class="form-grid" @submit.prevent="createPlan">
          <label>
            {{ $t("Name") }}
            <input v-model="planForm.name" required>
          </label>
          <label>
            {{ $t("Code") }}
            <input v-model="planForm.code" required>
          </label>
          <label>
            {{ $t("Cycle") }}
            <select v-model="planForm.billing_cycle">
              <option value="monthly">{{ $t("Monthly") }}</option>
              <option value="yearly">{{ $t("Yearly") }}</option>
            </select>
          </label>
          <label>
            {{ $t("Price") }}
            <input v-model.number="planForm.price" type="number" min="0" step="0.01" required>
          </label>
          <label>
            {{ $t("Currency") }}
            <input v-model="planForm.currency" maxlength="3" required>
          </label>
          <label>
            {{ $t("Max employees") }}
            <input v-model.number="planForm.max_employees" type="number" min="1">
          </label>
          <label>
            {{ $t("Status") }}
            <select v-model="planForm.status">
              <option value="active">{{ $t("Active") }}</option>
              <option value="inactive">{{ $t("Inactive") }}</option>
            </select>
          </label>
          <label class="full">
            {{ $t("Features") }}
            <input v-model="planFeaturesText" :placeholder="$t('Comma separated features')">
          </label>
          <p v-if="planError" class="error">{{ $t(planError) }}</p>
          <button type="submit" :disabled="savingPlan">{{ savingPlan ? $t("Creating...") : $t("Create plan") }}</button>
        </form>
      </ActionFormPanel>

      <PagedTable v-slot="{ pageRows }" :rows="filteredPlans" :label="$t('Billing plans')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Plan") }}</th>
            <th>{{ $t("Cycle") }}</th>
            <th>{{ $t("Price") }}</th>
            <th>{{ $t("Limit") }}</th>
            <th>{{ $t("Status") }}</th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="planColumnFilters.plan" :label="$t('Filter billing plan')" /></th>
            <th><TableColumnFilter v-model="planColumnFilters.cycle" :label="$t('Filter billing cycle')" /></th>
            <th><TableColumnFilter v-model="planColumnFilters.price" :label="$t('Filter plan price')" /></th>
            <th><TableColumnFilter v-model="planColumnFilters.limit" :label="$t('Filter employee limit')" /></th>
            <th><TableColumnFilter v-model="planColumnFilters.status" :label="$t('Filter plan status')" /></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="plan in pageRows" :key="plan.id">
            <td>{{ plan.name }} <small>{{ plan.code }}</small></td>
            <td>{{ $t(label(plan.billing_cycle)) }}</td>
            <td>{{ money(plan.price, plan.currency) }}</td>
            <td>{{ plan.max_employees || $t("Unlimited") }}</td>
            <td>{{ $t(label(plan.status)) }}</td>
          </tr>
          <tr v-if="filteredPlans.length === 0">
            <td colspan="5">{{ $t("No plans configured yet.") }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>

    <section class="panel">
      <header>
        <div>
          <h2>{{ $t("Assign Subscription") }}</h2>
          <p class="muted">{{ $t("Create a subscription record for a company.") }}</p>
        </div>
      </header>
      <ActionFormPanel v-model:open="forms.subscription" :action-label="$t('Assign subscription')" :busy="savingSubscription" @create="resetSubscriptionDraft" @cancel="resetSubscriptionDraft">
        <form class="form-grid" @submit.prevent="assignSubscription">
          <label>
            {{ $t("Company") }}
            <select v-model.number="subscriptionForm.company_id" required>
              <option disabled :value="0">{{ $t("Select company") }}</option>
              <option v-for="company in companies" :key="company.id" :value="company.id">{{ company.name }}</option>
            </select>
          </label>
          <label>
            {{ $t("Plan") }}
            <select v-model.number="subscriptionForm.subscription_plan_id" required>
              <option disabled :value="0">{{ $t("Select plan") }}</option>
              <option v-for="plan in plans" :key="plan.id" :value="plan.id">{{ plan.name }}</option>
            </select>
          </label>
          <label>
            {{ $t("Status") }}
            <select v-model="subscriptionForm.status">
              <option value="trialing">{{ $t("Trialing") }}</option>
              <option value="active">{{ $t("Active") }}</option>
              <option value="past_due">{{ $t("Past due") }}</option>
              <option value="cancelled">{{ $t("Cancelled") }}</option>
            </select>
          </label>
          <label>
            {{ $t("Starts on") }}
            <input v-model="subscriptionForm.starts_on" type="date" required>
          </label>
          <label>
            {{ $t("Trial ends") }}
            <input v-model="subscriptionForm.trial_ends_on" type="date">
          </label>
          <label>
            {{ $t("Period starts") }}
            <input v-model="subscriptionForm.current_period_starts_on" type="date">
          </label>
          <label>
            {{ $t("Period ends") }}
            <input v-model="subscriptionForm.current_period_ends_on" type="date">
          </label>
          <label class="full">
            {{ $t("Notes") }}
            <textarea v-model="subscriptionForm.notes" rows="2" />
          </label>
          <p v-if="subscriptionError" class="error">{{ $t(subscriptionError) }}</p>
          <button type="submit" :disabled="savingSubscription">{{ savingSubscription ? $t("Assigning...") : $t("Assign subscription") }}</button>
        </form>
      </ActionFormPanel>

      <PagedTable v-slot="{ pageRows }" :rows="filteredSubscriptions" :label="$t('Subscriptions')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Company") }}</th>
            <th>{{ $t("Plan") }}</th>
            <th>{{ $t("Status") }}</th>
            <th>{{ $t("Current period") }}</th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="subscriptionColumnFilters.company" :label="$t('Filter subscription company')" /></th>
            <th><TableColumnFilter v-model="subscriptionColumnFilters.plan" :label="$t('Filter subscription plan')" /></th>
            <th><TableColumnFilter v-model="subscriptionColumnFilters.status" :label="$t('Filter subscription status')" /></th>
            <th><TableColumnFilter v-model="subscriptionColumnFilters.period" :label="$t('Filter subscription period')" /></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="subscription in pageRows" :key="subscription.id">
            <td>{{ subscription.company?.name || subscription.company_id }}</td>
            <td>{{ subscription.plan?.name || subscription.subscription_plan_id }}</td>
            <td>{{ $t(label(subscription.status)) }}</td>
            <td>{{ subscription.current_period_starts_on || '-' }} {{ $t("to") }} {{ subscription.current_period_ends_on || '-' }}</td>
          </tr>
          <tr v-if="filteredSubscriptions.length === 0">
            <td colspan="4">{{ $t("No company subscriptions yet.") }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>

    <section class="panel">
      <header>
        <div>
          <h2>{{ $t("Invoices") }}</h2>
          <p class="muted">{{ $t("Create and mark client invoices paid.") }}</p>
        </div>
      </header>
      <ActionFormPanel v-model:open="forms.invoice" :action-label="$t('Create invoice')" :busy="savingInvoice" @create="resetInvoiceDraft" @cancel="resetInvoiceDraft">
        <form class="form-grid" @submit.prevent="createInvoice">
          <label>
            {{ $t("Company") }}
            <select v-model.number="invoiceForm.company_id" required>
              <option disabled :value="0">{{ $t("Select company") }}</option>
              <option v-for="company in companies" :key="company.id" :value="company.id">{{ company.name }}</option>
            </select>
          </label>
          <label>
            {{ $t("Subscription") }}
            <select v-model.number="invoiceForm.company_subscription_id">
              <option :value="null">{{ $t("No subscription link") }}</option>
              <option v-for="subscription in subscriptionsForInvoice" :key="subscription.id" :value="subscription.id">
                {{ subscription.plan?.name || subscription.id }} ({{ $t(label(subscription.status)) }})
              </option>
            </select>
          </label>
          <label>
            {{ $t("Invoice number") }}
            <input v-model="invoiceForm.invoice_number" required>
          </label>
          <label>
            {{ $t("Issue date") }}
            <input v-model="invoiceForm.issue_date" type="date" required>
          </label>
          <label>
            {{ $t("Due date") }}
            <input v-model="invoiceForm.due_date" type="date" required>
          </label>
          <label>
            {{ $t("Subtotal") }}
            <input v-model.number="invoiceForm.subtotal" type="number" min="0" step="0.01" required>
          </label>
          <label>
            {{ $t("Tax") }}
            <input v-model.number="invoiceForm.tax_amount" type="number" min="0" step="0.01">
          </label>
          <label>
            {{ $t("Total") }}
            <input v-model.number="invoiceForm.total_amount" type="number" min="0" step="0.01" required>
          </label>
          <label>
            {{ $t("Currency") }}
            <input v-model="invoiceForm.currency" maxlength="3" required>
          </label>
          <label>
            {{ $t("Status") }}
            <select v-model="invoiceForm.status">
              <option value="draft">{{ $t("Draft") }}</option>
              <option value="open">{{ $t("Open") }}</option>
              <option value="paid">{{ $t("Paid") }}</option>
              <option value="void">{{ $t("Void") }}</option>
              <option value="uncollectible">{{ $t("Uncollectible") }}</option>
            </select>
          </label>
          <label v-if="invoiceForm.status === 'paid'">
            {{ $t("Payment reference") }}
            <input v-model.trim="invoiceForm.payment_reference" maxlength="255">
          </label>
          <p v-if="invoiceError" class="error">{{ $t(invoiceError) }}</p>
          <button type="submit" :disabled="savingInvoice">{{ savingInvoice ? $t("Creating...") : $t("Create invoice") }}</button>
        </form>
      </ActionFormPanel>

      <PagedTable v-slot="{ pageRows }" :rows="filteredInvoices" :label="$t('Invoices')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Invoice") }}</th>
            <th>{{ $t("Company") }}</th>
            <th>{{ $t("Due") }}</th>
            <th>{{ $t("Total") }}</th>
            <th>{{ $t("Status") }}</th>
            <th></th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="invoiceColumnFilters.invoice" :label="$t('Filter invoice number')" /></th>
            <th><TableColumnFilter v-model="invoiceColumnFilters.company" :label="$t('Filter invoice company')" /></th>
            <th><TableColumnFilter v-model="invoiceColumnFilters.due" :label="$t('Filter invoice due date')" type="date" /></th>
            <th><TableColumnFilter v-model="invoiceColumnFilters.total" :label="$t('Filter invoice total')" /></th>
            <th><TableColumnFilter v-model="invoiceColumnFilters.status" :label="$t('Filter invoice status')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="invoice in pageRows" :key="invoice.id">
            <td>{{ invoice.invoice_number }}</td>
            <td>{{ invoice.company?.name || invoice.company_id }}</td>
            <td>{{ invoice.due_date }}</td>
            <td>{{ money(invoice.total_amount, invoice.currency) }}</td>
            <td>{{ $t(label(invoice.status)) }}</td>
            <td>
              <button v-if="invoice.status !== 'paid'" type="button" class="secondary" @click="markPaid(invoice)">{{ $t("Mark paid") }}</button>
            </td>
          </tr>
          <tr v-if="filteredInvoices.length === 0">
            <td colspan="6">{{ $t("No invoices yet.") }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface Company {
  id: number
  name: string
}

interface Plan {
  id: number
  name: string
  code: string
  billing_cycle: string
  price: string | number
  currency: string
  max_employees: number | null
  status: string
}

interface Subscription {
  id: number
  company_id: number
  subscription_plan_id: number
  status: string
  starts_on: string
  current_period_starts_on: string | null
  current_period_ends_on: string | null
  company?: Company
  plan?: Plan
}

interface Invoice {
  id: number
  company_id: number
  invoice_number: string
  due_date: string
  total_amount: string | number
  currency: string
  status: string
  company?: Company
}

const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const companies = ref<Company[]>([])
const plans = ref<Plan[]>([])
const subscriptions = ref<Subscription[]>([])
const invoices = ref<Invoice[]>([])
const { filters: planColumnFilters, filteredRows: filteredPlans } = useTableColumnFilters(
  plans,
  [
    { key: 'plan', value: plan => `${plan.name} ${plan.code}` },
    { key: 'cycle', value: plan => label(plan.billing_cycle) },
    { key: 'price', value: plan => money(plan.price, plan.currency) },
    { key: 'limit', value: plan => plan.max_employees || 'Unlimited' },
    { key: 'status', value: plan => label(plan.status) },
  ],
)
const { filters: subscriptionColumnFilters, filteredRows: filteredSubscriptions } = useTableColumnFilters(
  subscriptions,
  [
    { key: 'company', value: subscription => subscription.company?.name || subscription.company_id },
    { key: 'plan', value: subscription => subscription.plan?.name || subscription.subscription_plan_id },
    { key: 'status', value: subscription => label(subscription.status) },
    { key: 'period', value: subscription => `${subscription.current_period_starts_on || '-'} to ${subscription.current_period_ends_on || '-'}` },
  ],
)
const { filters: invoiceColumnFilters, filteredRows: filteredInvoices } = useTableColumnFilters(
  invoices,
  [
    { key: 'invoice', value: invoice => invoice.invoice_number },
    { key: 'company', value: invoice => invoice.company?.name || invoice.company_id },
    { key: 'due', value: invoice => invoice.due_date },
    { key: 'total', value: invoice => money(invoice.total_amount, invoice.currency) },
    { key: 'status', value: invoice => label(invoice.status) },
  ],
)
const loadError = ref('')
const planError = ref('')
const subscriptionError = ref('')
const invoiceError = ref('')
const savingPlan = ref(false)
const savingSubscription = ref(false)
const savingInvoice = ref(false)
const today = new Date().toISOString().slice(0, 10)
const planFeaturesText = ref('')

const planForm = reactive({
  name: '',
  code: '',
  billing_cycle: 'monthly',
  price: 0,
  currency: 'AED',
  max_employees: null as number | null,
  status: 'active',
})
const subscriptionForm = reactive({
  company_id: 0,
  subscription_plan_id: 0,
  status: 'trialing',
  starts_on: today,
  trial_ends_on: '',
  current_period_starts_on: today,
  current_period_ends_on: '',
  notes: '',
})
const invoiceForm = reactive({
  company_id: 0,
  company_subscription_id: null as number | null,
  invoice_number: '',
  issue_date: today,
  due_date: today,
  subtotal: 0,
  tax_amount: 0,
  total_amount: 0,
  currency: 'AED',
  status: 'open',
  payment_reference: '',
})
const subscriptionsForInvoice = computed(() =>
  subscriptions.value.filter((subscription) => subscription.company_id === invoiceForm.company_id),
)

const restorePlan = createFormReset(planForm)
const restoreSubscription = createFormReset(subscriptionForm)
const restoreInvoice = createFormReset(invoiceForm)

onMounted(loadAll)

async function loadAll() {
  loadError.value = ''

  try {
    const [companyResponse, planResponse, subscriptionResponse, invoiceResponse] = await Promise.all([
      api.get<{ companies: Company[] }>('/companies'),
      api.get<{ subscription_plans: Plan[] }>('/platform/billing/plans'),
      api.get<{ company_subscriptions: Subscription[] }>('/platform/billing/subscriptions'),
      api.get<{ billing_invoices: Invoice[] }>('/platform/billing/invoices'),
    ])
    companies.value = companyResponse.data.companies
    plans.value = planResponse.data.subscription_plans
    subscriptions.value = subscriptionResponse.data.company_subscriptions
    invoices.value = invoiceResponse.data.billing_invoices
  } catch (err) {
    loadError.value = apiErrorMessage(err, 'Unable to load platform billing.')
  }
}

async function createPlan() {
  savingPlan.value = true
  planError.value = ''

  try {
    await api.post('/platform/billing/plans', {
      ...planForm,
      code: planForm.code.trim().toLowerCase(),
      currency: planForm.currency.toUpperCase(),
      features: planFeaturesText.value.split(',').map((item) => item.trim()).filter(Boolean),
    })
    Object.assign(planForm, { name: '', code: '', billing_cycle: 'monthly', price: 0, currency: 'AED', max_employees: null, status: 'active' })
    planFeaturesText.value = ''
    await loadAll()
    forms.plan = false
  } catch (err) {
    planError.value = apiErrorMessage(err, 'Unable to create subscription plan.')
  } finally {
    savingPlan.value = false
  }
}

async function assignSubscription() {
  savingSubscription.value = true
  subscriptionError.value = ''

  try {
    await api.post(`/platform/billing/companies/${subscriptionForm.company_id}/subscription`, {
      ...subscriptionForm,
      trial_ends_on: subscriptionForm.trial_ends_on || null,
      current_period_starts_on: subscriptionForm.current_period_starts_on || null,
      current_period_ends_on: subscriptionForm.current_period_ends_on || null,
      notes: subscriptionForm.notes || null,
    })
    await loadAll()
    forms.subscription = false
  } catch (err) {
    subscriptionError.value = apiErrorMessage(err, 'Unable to assign subscription.')
  } finally {
    savingSubscription.value = false
  }
}

async function createInvoice() {
  savingInvoice.value = true
  invoiceError.value = ''

  try {
    await api.post(`/platform/billing/companies/${invoiceForm.company_id}/invoices`, {
      ...invoiceForm,
      currency: invoiceForm.currency.toUpperCase(),
      company_subscription_id: invoiceForm.company_subscription_id || null,
      payment_reference: invoiceForm.status === 'paid' ? invoiceForm.payment_reference || null : null,
    })
    invoiceForm.invoice_number = ''
    invoiceForm.payment_reference = ''
    await loadAll()
    forms.invoice = false
  } catch (err) {
    invoiceError.value = apiErrorMessage(err, 'Unable to create invoice.')
  } finally {
    savingInvoice.value = false
  }
}

async function markPaid(invoice: Invoice) {
  await api.post(`/platform/billing/invoices/${invoice.id}/mark-paid`, {})
  await loadAll()
}

function money(value: string | number, currency: string) {
  return new Intl.NumberFormat('en-AE', { style: 'currency', currency }).format(Number(value || 0))
}

function label(value: string) {
  return value.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function resetPlanDraft() {
  restorePlan()
  planError.value = ''
  planFeaturesText.value = ''
}

function resetSubscriptionDraft() {
  restoreSubscription()
  subscriptionError.value = ''
}

function resetInvoiceDraft() {
  restoreInvoice()
  invoiceError.value = ''
}
</script>

<style scoped>
.muted {
  margin: 6px 0 0;
  color: var(--color-muted);
}

.panel {
  display: grid;
  gap: 16px;
  margin-top: 20px;
  border: 1px solid var(--color-border);
  border-radius: 8px;
  background: #ffffff;
  padding: 16px;
}

.panel h2 {
  margin: 0;
}

.full {
  grid-column: 1 / -1;
}

small {
  display: block;
  color: var(--color-muted);
}
</style>
