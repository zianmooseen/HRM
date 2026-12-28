<template>
  <section class="page">
    <header>
      <h1>{{ $t("Employees") }}</h1>
      <NuxtLink to="/employees/create">{{ $t("Create employee") }}</NuxtLink>
    </header>
    <div class="filters-bar">
      <label class="filter-control">
        {{ $t("Search") }}
        <input v-model="search" type="search" :placeholder="$t('Code, name, or email')" @input="onSearchInput">
      </label>
      <label class="filter-control">
        {{ $t("WPS readiness") }}
        <select v-model="wpsStatus" @change="resetAndLoad">
          <option value="">{{ $t("All employees") }}</option>
          <option value="ready">{{ $t("Ready for WPS") }}</option>
          <option value="missing_details">{{ $t("Missing WPS details") }}</option>
          <option value="invalid_iban">{{ $t("Invalid UAE IBAN") }}</option>
          <option value="missing_work_permit">{{ $t("Missing work permit") }}</option>
        </select>
      </label>
    </div>
    <p v-if="loading">{{ $t("Loading employees...") }}</p>
    <p v-else-if="error" class="error">{{ $t(error) }}</p>
    <PagedTable v-else v-slot="{ pageRows }" :rows="filteredEmployees" :label="$t('Employees')" :paginate="!meta">
      <table>
      <thead>
        <tr>
          <th>{{ $t("Code") }}</th>
          <th>{{ $t("Name") }}</th>
          <th>{{ $t("Status") }}</th>
          <th>{{ $t("Contract") }}</th>
          <th>{{ $t("Branch") }}</th>
          <th>{{ $t("Department") }}</th>
          <th></th>
        </tr>
        <tr class="column-filter-row">
          <th><TableColumnFilter v-model="columnFilters.code" :label="$t('Filter employee code')" /></th>
          <th><TableColumnFilter v-model="columnFilters.name" :label="$t('Filter employee name')" /></th>
          <th>
            <TableColumnFilter
              v-model="columnFilters.status"
              :label="$t('Filter employee status')"
              :options="statusOptions"
            />
          </th>
          <th><TableColumnFilter v-model="columnFilters.contract" :label="$t('Filter contract')" /></th>
          <th><TableColumnFilter v-model="columnFilters.branch" :label="$t('Filter branch')" /></th>
          <th><TableColumnFilter v-model="columnFilters.department" :label="$t('Filter department')" /></th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="employee in pageRows" :key="employee.id">
          <td>{{ employee.employee_code }}</td>
          <td>{{ employee.display_name }}</td>
          <td>{{ $t(employee.status) }}</td>
          <td>
            <span :class="['status-pill', employee.contract_expiry_status]">
              {{ contractLabel(employee) }}
            </span>
          </td>
          <td>{{ employee.branch?.name || '-' }}</td>
          <td>{{ employee.department?.name || '-' }}</td>
          <td><NuxtLink :to="`/employees/${employee.id}`">{{ $t("Open") }}</NuxtLink></td>
        </tr>
        <tr v-if="filteredEmployees.length === 0">
          <td colspan="7">{{ $t("No employees match the selected filters.") }}</td>
        </tr>
      </tbody>
    </table>
    </PagedTable>
    <nav v-if="!loading && !error && meta && meta.last_page > 1" class="pagination" :aria-label="$t('Employees pagination')">
      <button type="button" :disabled="page <= 1" @click="goToPage(page - 1)">{{ $t("Previous") }}</button>
      <span>{{ $t("Page") }} {{ meta.current_page }} {{ $t("of") }} {{ meta.last_page }} ({{ meta.total }} {{ $t("employees)") }}</span>
      <button type="button" :disabled="page >= meta.last_page" @click="goToPage(page + 1)">{{ $t("Next") }}</button>
    </nav>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface PaginationMeta {
  current_page: number
  per_page: number
  total: number
  last_page: number
}

interface EmployeeRow {
  id: number
  employee_code: string
  display_name: string
  status: string
  contract_end_date: string | null
  contract_days_remaining: number | null
  contract_expiry_status: string
  branch?: { name: string } | null
  department?: { name: string } | null
}

const api = useApiClient()
const employees = ref<EmployeeRow[]>([])
const meta = ref<PaginationMeta | null>(null)
const page = ref(1)
const perPage = 20
const search = ref('')
const loading = ref(true)
const error = ref('')
const wpsStatus = ref('')
let searchTimer: ReturnType<typeof setTimeout> | null = null
const statusOptions = [
  { label: 'Draft', value: 'draft' },
  { label: 'Onboarding', value: 'onboarding' },
  { label: 'Active', value: 'active' },
  { label: 'On leave', value: 'on_leave' },
  { label: 'Suspended', value: 'suspended' },
  { label: 'Terminated', value: 'terminated' },
  { label: 'Archived', value: 'archived' },
]
const { filters: columnFilters, filteredRows: filteredEmployees } = useTableColumnFilters(
  employees,
  [
    { key: 'code', value: employee => employee.employee_code },
    { key: 'name', value: employee => employee.display_name },
    { key: 'status', value: employee => employee.status },
    { key: 'contract', value: employee => contractLabel(employee) },
    { key: 'branch', value: employee => employee.branch?.name },
    { key: 'department', value: employee => employee.department?.name },
  ],
)

onMounted(loadEmployees)
onBeforeUnmount(() => {
  if (searchTimer) clearTimeout(searchTimer)
})

function onSearchInput() {
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(resetAndLoad, 250)
}

function resetAndLoad() {
  page.value = 1
  return loadEmployees()
}

function goToPage(nextPage: number) {
  page.value = nextPage
  return loadEmployees()
}

async function loadEmployees() {
  loading.value = true
  error.value = ''

  try {
    const params = new URLSearchParams()
    if (wpsStatus.value) {
      params.set('wps_status', wpsStatus.value)
    } else {
      params.set('page', String(page.value))
      params.set('per_page', String(perPage))
    }
    if (search.value.trim()) params.set('search', search.value.trim())
    const response = await api.get<{ employees: EmployeeRow[], meta?: PaginationMeta }>(`/employees?${params.toString()}`)
    employees.value = response.data.employees
    meta.value = response.data.meta ?? null
  } catch {
    error.value = 'Unable to load employees.'
  } finally {
    loading.value = false
  }
}

function contractLabel(employee: EmployeeRow) {
  if (employee.contract_expiry_status === 'not_tracked') {
    return 'No end date'
  }

  if (employee.contract_expiry_status === 'expired') {
    return 'Expired'
  }

  if (employee.contract_days_remaining === 0) {
    return 'Ends today'
  }

  return `${employee.contract_end_date} · ${employee.contract_days_remaining} days`
}
</script>

<style scoped>
.filters-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: end;
}

.filter-control {
  display: grid;
  max-width: 320px;
  gap: 6px;
}

.pagination {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-top: 12px;
}

.status-pill {
  display: inline-flex;
  border-radius: 999px;
  padding: 4px 8px;
  background: #e8eef1;
  color: #172026;
  font-size: 0.85rem;
  font-weight: 700;
  white-space: nowrap;
}

.status-pill.critical,
.status-pill.expired {
  background: #f8d9df;
  color: #8b1830;
}

.status-pill.warning {
  background: #fff1c7;
  color: #6b4c00;
}

.status-pill.valid {
  background: #dcefe8;
  color: #155b49;
}
</style>
