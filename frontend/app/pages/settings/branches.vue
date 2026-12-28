<template>
  <section class="page">
    <header>
      <h1>Branches</h1>
    </header>
    <ActionFormPanel v-model:open="forms.branch" action-label="Add branch" :title="editingId ? 'Edit branch' : 'Add branch'" :busy="saving" :disabled="Boolean(organizationScope.branchId)" @create="resetForm" @cancel="resetForm">
      <form class="form-grid" @submit.prevent="saveBranch">
        <label>
          Name
          <input v-model="form.name" required>
        </label>
        <label>
          Code
          <input v-model="form.code" required>
        </label>
        <label>
          UAE location
          <input v-model="form.emirate">
        </label>
        <label>
          City
          <input v-model="form.city">
        </label>
        <label>
          Status
          <select v-model="form.status">
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
          </select>
        </label>
        <p v-if="error" class="error">{{ error }}</p>
        <div class="button-row">
          <button type="submit" :disabled="saving || (!editingId && Boolean(organizationScope.branchId))">{{ saving ? 'Saving...' : editingId ? 'Save branch' : 'Create branch' }}</button>
        </div>
      </form>
    </ActionFormPanel>
    <p v-if="error && !forms.branch" class="error" role="alert">{{ error }}</p>
    <PagedTable v-slot="{ pageRows }" :rows="filteredBranches" label="Branches">
      <table>
        <thead>
          <tr><th>Name</th><th>Code</th><th>UAE location</th><th>Status</th><th></th></tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="columnFilters.name" label="Filter branch name" /></th>
            <th><TableColumnFilter v-model="columnFilters.code" label="Filter branch code" /></th>
            <th><TableColumnFilter v-model="columnFilters.emirate" label="Filter branch UAE location" /></th>
            <th><TableColumnFilter v-model="columnFilters.status" label="Filter branch status" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="branch in pageRows" :key="branch.id">
            <td>{{ branch.name }}</td>
            <td>{{ branch.code }}</td>
            <td>{{ branch.emirate || '-' }}</td>
            <td>{{ branch.status }}</td>
            <td class="table-actions">
              <button type="button" class="secondary" @click="editBranch(branch)">Edit</button>
              <button type="button" class="danger" @click="deleteBranch(branch.id)">Delete</button>
            </td>
          </tr>
        </tbody>
      </table>
    </PagedTable>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const organizationScope = useOrganizationScopeStore()
const branches = ref<any[]>([])
const { filters: columnFilters, filteredRows: filteredBranches } = useTableColumnFilters(
  branches,
  [
    { key: 'name', value: branch => branch.name },
    { key: 'code', value: branch => branch.code },
    { key: 'emirate', value: branch => branch.emirate },
    { key: 'status', value: branch => branch.status },
  ],
)
const form = reactive({ name: '', code: '', emirate: '', city: '', status: 'active' })
const editingId = ref<number | null>(null)
const saving = ref(false)
const error = ref('')

async function load() {
  const response = await api.get<{ branches: any[] }>('/branches')
  branches.value = response.data.branches
}

function resetForm() {
  forms.branch = false
  Object.assign(form, { name: '', code: '', emirate: '', city: '', status: 'active' })
  editingId.value = null
  error.value = ''
}

function editBranch(branch: any) {
  Object.assign(form, {
    name: branch.name,
    code: branch.code,
    emirate: branch.emirate || '',
    city: branch.city || '',
    status: branch.status,
  })
  error.value = ''
  forms.branch = true
  editingId.value = branch.id
}

async function saveBranch() {
  saving.value = true
  error.value = ''

  try {
    if (editingId.value) {
      await api.put(`/branches/${editingId.value}`, form)
    } else {
      await api.post('/branches', form)
    }
    resetForm()
    await load()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to save branch.')
  } finally {
    saving.value = false
  }
}

async function deleteBranch(id: number) {
  error.value = ''
  try {
    await api.delete(`/branches/${id}`)
    if (editingId.value === id) resetForm()
    await load()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to delete this record.')
  }
}

onMounted(load)
</script>
