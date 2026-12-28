<template>
  <section class="page">
    <h1>{{ $t("Departments") }}</h1>
    <ActionFormPanel v-model:open="forms.department" :action-label="$t('Add department')" :title="editingId ? $t(&quot;Edit department&quot;) : $t(&quot;Add department&quot;)" :busy="saving" @create="resetForm" @cancel="resetForm">
      <form class="form-grid" @submit.prevent="saveDepartment">
        <label>
          {{ $t("Name") }}
          <input v-model="form.name" required>
        </label>
        <label>
          {{ $t("Code") }}
          <input v-model="form.code" required>
        </label>
        <label>
          {{ $t("Branch") }}
          <select v-model="form.branch_id">
            <option :value="null">{{ $t("No branch") }}</option>
            <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
          </select>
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
          <button type="submit" :disabled="saving">{{ saving ? $t("Saving...") : editingId ? $t("Save department") : $t("Create department") }}</button>
        </div>
      </form>
    </ActionFormPanel>
    <p v-if="error && !forms.department" class="error" role="alert">{{ $t(error) }}</p>
    <PagedTable v-slot="{ pageRows }" :rows="filteredDepartments" :label="$t('Departments')">
      <table>
        <thead>
          <tr><th>{{ $t("Name") }}</th><th>{{ $t("Code") }}</th><th>{{ $t("Status") }}</th><th></th></tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="columnFilters.name" :label="$t('Filter department name')" /></th>
            <th><TableColumnFilter v-model="columnFilters.code" :label="$t('Filter department code')" /></th>
            <th><TableColumnFilter v-model="columnFilters.status" :label="$t('Filter department status')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="department in pageRows" :key="department.id">
            <td>{{ department.name }}</td>
            <td>{{ department.code }}</td>
            <td>{{ $t(department.status) }}</td>
            <td class="table-actions">
              <button type="button" class="secondary" @click="editDepartment(department)">{{ $t("Edit") }}</button>
              <button type="button" class="danger" @click="deleteDepartment(department.id)">{{ $t("Delete") }}</button>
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
const departments = ref<any[]>([])
const { filters: columnFilters, filteredRows: filteredDepartments } = useTableColumnFilters(
  departments,
  [
    { key: 'name', value: department => department.name },
    { key: 'code', value: department => department.code },
    { key: 'status', value: department => department.status },
  ],
)
const branches = ref<any[]>([])
const form = reactive({ name: '', code: '', branch_id: null as number | null, status: 'active' })
const editingId = ref<number | null>(null)
const saving = ref(false)
const error = ref('')

async function load() {
  const [departmentResponse, branchResponse] = await Promise.all([
    api.get<{ departments: any[] }>('/departments'),
    api.get<{ branches: any[] }>('/branches'),
  ])
  departments.value = departmentResponse.data.departments
  branches.value = branchResponse.data.branches
}

function resetForm() {
  forms.department = false
  Object.assign(form, { name: '', code: '', branch_id: null, status: 'active' })
  editingId.value = null
  error.value = ''
}

function editDepartment(department: any) {
  Object.assign(form, {
    name: department.name,
    code: department.code,
    branch_id: department.branch_id,
    status: department.status,
  })
  error.value = ''
  forms.department = true
  editingId.value = department.id
}

async function saveDepartment() {
  saving.value = true
  error.value = ''

  try {
    if (editingId.value) {
      await api.put(`/departments/${editingId.value}`, form)
    } else {
      await api.post('/departments', form)
    }
    resetForm()
    await load()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to save department.')
  } finally {
    saving.value = false
  }
}

async function deleteDepartment(id: number) {
  error.value = ''
  try {
    await api.delete(`/departments/${id}`)
    if (editingId.value === id) resetForm()
    await load()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to delete this record.')
  }
}

onMounted(load)
</script>
