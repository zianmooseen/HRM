<template>
  <section class="page">
    <header>
      <div><h1>{{ $t("Temporary Workers") }}</h1><p class="muted">{{ $t("Daily and hourly work, earnings, and payments.") }}</p></div>
      <button v-if="auth.hasPermission('temporary_workers.manage')" @click="startNew">{{ $t("Add worker") }}</button>
    </header>
    <p v-if="error" class="error" role="alert">{{ $t(error) }}</p>
    <p v-if="notice" role="status">{{ notice }}</p>
    <div class="summary-grid">
      <article><span>{{ $t("Total workers") }}</span><h2>{{ counts.total }}</h2></article>
      <article><span>{{ $t("Active workers") }}</span><h2>{{ counts.active }}</h2></article>
      <article><span>{{ $t("Inactive workers") }}</span><h2>{{ counts.total - counts.active }}</h2></article>
    </div>
    <form v-if="showForm" class="form-grid" @submit.prevent="save">
      <h2 class="wide">{{ editingId ? $t("Edit worker") : $t("Add temporary worker") }}</h2>
      <label>{{ $t("Name") }}<input v-model="form.name" required maxlength="255"></label>
      <label>{{ $t("Branch") }}<select v-model="form.branch_id" required><option value="" disabled>{{ $t("Select branch") }}</option><option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option></select></label>
      <label>{{ $t("Phone (optional)") }}<input v-model="form.phone" maxlength="50"></label>
      <label>{{ $t("Work / role (optional)") }}<input v-model="form.job_description" maxlength="255"></label>
      <label>{{ $t("Wage basis") }}<select v-model="form.wage_basis"><option value="daily">{{ $t("Daily") }}</option><option value="hourly">{{ $t("Hourly") }}</option></select></label>
      <label>{{ $t("Rate (") }}{{ editingCurrency || currency }})<input v-model="form.rate" type="number" required min="0.01" max="9999999.99" step="0.01"></label>
      <label>{{ $t("Status") }}<select v-model="form.status"><option value="active">{{ $t("Active") }}</option><option value="inactive">{{ $t("Inactive") }}</option></select></label>
      <p class="muted wide">{{ $t("Only a basic profile is needed. No onboarding or employee login is created. Rate changes apply to new work entries.") }}</p>
      <div class="button-row wide"><button :disabled="saving || !branches.length">{{ saving ? $t("Saving…") : $t("Save worker") }}</button><button type="button" class="secondary" :disabled="saving" @click="showForm = false">{{ $t("Cancel") }}</button></div>
      <p v-if="!branches.length" class="wide">{{ $t("Create a company branch before adding workers.") }}</p>
    </form>
    <section class="panel">
      <form class="filters" @submit.prevent="page = 1; load()">
        <label>{{ $t("Worker name") }}<input v-model="search" :placeholder="$t('Search workers')"></label>
        <label>{{ $t("Status") }}<select v-model="status"><option value="">{{ $t("All workers") }}</option><option value="active">{{ $t("Active") }}</option><option value="inactive">{{ $t("Inactive") }}</option></select></label>
        <button :disabled="loading">{{ $t("Search") }}</button>
      </form>
      <p v-if="loading" role="status">{{ $t("Loading workers…") }}</p>
      <div class="table-wrap">
        <PagedTable v-slot="{ pageRows }" :rows="workers" :label="$t('Temporary workers')">
          <table>
            <thead><tr><th>{{ $t("Worker / branch") }}</th><th>{{ $t("Rate") }}</th><th>{{ $t("Time worked") }}</th><th>{{ $t("Earned") }}</th><th>{{ $t("Paid") }}</th><th>{{ $t("Balance") }}</th><th>{{ $t("Actions") }}</th></tr></thead>
            <tbody>
              <tr v-for="worker in pageRows" :key="worker.id">
                <td><NuxtLink :to="`/temporary-workers/${worker.id}`">{{ worker.name }}</NuxtLink><small>{{ worker.branch?.name }} · {{ $t(worker.status) }}</small><small v-if="worker.job_description">{{ worker.job_description }}</small></td>
                <td>{{ worker.currency }} {{ worker.rate }} / {{ worker.wage_basis === 'daily' ? $t("day") : $t("hour") }}</td>
                <td>{{ worker.totals.days }} {{ $t("days ·") }} {{ worker.totals.hours }} {{ $t("hours") }}<small>{{ worker.totals.dates_worked }} {{ $t("dates worked") }}</small></td>
                <td>{{ worker.currency }} {{ worker.totals.earned }}</td><td>{{ worker.currency }} {{ worker.totals.paid }}</td><td>{{ worker.currency }} {{ worker.totals.balance }}</td>
                <td><NuxtLink :to="`/temporary-workers/${worker.id}`">{{ $t("Work & payments") }}</NuxtLink><button v-if="auth.hasPermission('temporary_workers.manage')" class="secondary" @click="edit(worker)">{{ $t("Edit") }}</button></td>
              </tr>
              <tr v-if="!loading && !workers.length"><td colspan="7">{{ $t("No temporary workers found.") }}</td></tr>
            </tbody>
          </table>
        </PagedTable>
      </div>
      <div class="button-row"><button class="secondary" :disabled="page <= 1 || loading" @click="page--; load()">{{ $t("Previous") }}</button><span>{{ $t("Page") }} {{ page }} {{ $t("of") }} {{ lastPage }}</span><button class="secondary" :disabled="page >= lastPage || loading" @click="page++; load()">{{ $t("Next") }}</button></div>
    </section>
  </section>
</template>

<script setup lang="ts">
import type { TemporaryWorker } from '../../../../shared/types/temporary-workers'
definePageMeta({ middleware: ['auth'] })
const api = useApiClient()
const auth = useAuthStore()
const workers = ref<TemporaryWorker[]>([])
const branches = ref<{ id: number, name: string }[]>([])
const counts = ref({ total: 0, active: 0 })
const currency = ref('AED')
const editingCurrency = ref('')
const search = ref('')
const status = ref('')
const page = ref(1)
const lastPage = ref(1)
const error = ref('')
const notice = ref('')
const loading = ref(false)
const saving = ref(false)
const showForm = ref(false)
const editingId = ref<number | null>(null)
const blank = () => ({ name: '', branch_id: '' as number | string, phone: '', job_description: '', wage_basis: 'daily', rate: '', status: 'active' })
const form = reactive(blank())
async function load() {
  loading.value = true
  error.value = ''
  try {
    const result = await api.get<{ workers: TemporaryWorker[], branches: typeof branches.value, currency: string, counts: typeof counts.value, meta: { last_page: number } }>(`/temporary-workers?${new URLSearchParams({ search: search.value, status: status.value, page: String(page.value) })}`)
    workers.value = result.data.workers
    branches.value = result.data.branches
    currency.value = result.data.currency || 'AED'
    counts.value = result.data.counts
    lastPage.value = result.data.meta.last_page
  } catch (cause) { error.value = apiErrorMessage(cause, 'Unable to load temporary workers.') }
  finally { loading.value = false }
}
function startNew() {
  Object.assign(form, blank(), { branch_id: branches.value.length === 1 ? branches.value[0]!.id : '' })
  editingId.value = null
  editingCurrency.value = ''
  showForm.value = true
}
function edit(worker: TemporaryWorker) {
  Object.assign(form, { name: worker.name, branch_id: worker.branch_id, phone: worker.phone || '', job_description: worker.job_description || '', wage_basis: worker.wage_basis, rate: worker.rate, status: worker.status })
  editingId.value = worker.id
  editingCurrency.value = worker.currency
  showForm.value = true
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
async function save() {
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    if (editingId.value) await api.put(`/temporary-workers/${editingId.value}`, form)
    else await api.post('/temporary-workers', form)
    showForm.value = false
    notice.value = 'Worker saved.'
    await load()
  } catch (cause) { error.value = apiErrorMessage(cause, 'Unable to save worker.') }
  finally { saving.value = false }
}
await load()
</script>

<style scoped>
.summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 20px; }
.panel { padding: 24px; min-width: 0; }
.filters, .button-row { display: flex; align-items: end; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
.filters label { display: grid; gap: 6px; }
.wide { grid-column: 1 / -1; }
.table-wrap { overflow-x: auto; max-width: 100%; margin-bottom: 20px; }
table { min-width: 980px; width: 100%; }
small { display: block; margin-top: 6px; color: var(--color-muted); }
td:last-child { min-width: 160px; } td button { display: block; margin-top: 8px; }
</style>
