<template>
  <section class="page">
    <header>
      <h1>{{ $t("Branches") }}</h1>
    </header>
    <ActionFormPanel v-model:open="forms.branch" :action-label="$t('Add branch')" :title="editingId ? $t(&quot;Edit branch&quot;) : $t(&quot;Add branch&quot;)" :busy="saving" :disabled="Boolean(organizationScope.branchId)" @create="resetForm" @cancel="resetForm">
      <form class="form-grid" @submit.prevent="saveBranch">
        <label>
          {{ $t("Name") }}
          <input v-model="form.name" required>
        </label>
        <label>
          {{ $t("Code") }}
          <input v-model="form.code" required>
        </label>
        <label>
          {{ $t("UAE location") }}
          <input v-model="form.emirate">
        </label>
        <label>
          {{ $t("City") }}
          <input v-model="form.city">
        </label>
        <label>
          {{ $t("Status") }}
          <select v-model="form.status">
            <option value="active">{{ $t("Active") }}</option>
            <option value="inactive">{{ $t("Inactive") }}</option>
          </select>
        </label>
        <p v-if="error" class="error">{{ $t(error) }}</p>
        <div class="button-row">
          <button type="submit" :disabled="saving || (!editingId && Boolean(organizationScope.branchId))">{{ saving ? $t("Saving...") : editingId ? $t("Save branch") : $t("Create branch") }}</button>
        </div>
      </form>
    </ActionFormPanel>
    <p v-if="error && !forms.branch" class="error" role="alert">{{ $t(error) }}</p>
    <PagedTable v-slot="{ pageRows }" :rows="filteredBranches" :label="$t('Branches')">
      <table>
        <thead>
          <tr><th>{{ $t("Name") }}</th><th>{{ $t("Code") }}</th><th>{{ $t("UAE location") }}</th><th>{{ $t("Status") }}</th><th></th></tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="columnFilters.name" :label="$t('Filter branch name')" /></th>
            <th><TableColumnFilter v-model="columnFilters.code" :label="$t('Filter branch code')" /></th>
            <th><TableColumnFilter v-model="columnFilters.emirate" :label="$t('Filter branch UAE location')" /></th>
            <th><TableColumnFilter v-model="columnFilters.status" :label="$t('Filter branch status')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="branch in pageRows" :key="branch.id">
            <td>{{ branch.name }}</td>
            <td>{{ branch.code }}</td>
            <td>{{ branch.emirate || '-' }}</td>
            <td>{{ $t(branch.status) }}</td>
            <td class="table-actions">
              <button type="button" class="secondary" @click="editBranch(branch)">{{ $t("Edit") }}</button>
              <button type="button" class="danger" @click="deleteBranch(branch.id)">{{ $t("Delete") }}</button>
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
