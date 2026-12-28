<template>
  <section class="page">
    <h1>{{ $t("Job titles") }}</h1>
    <ActionFormPanel v-model:open="forms.jobTitle" :action-label="$t('Add job title')" :title="editingId ? $t(&quot;Edit job title&quot;) : $t(&quot;Add job title&quot;)" :busy="saving" @create="resetForm" @cancel="resetForm">
      <form class="form-grid" @submit.prevent="saveJobTitle">
        <label>
          {{ $t("Title") }}
          <input v-model="form.title" required>
        </label>
        <label>
          {{ $t("Code") }}
          <input v-model="form.code" required>
        </label>
        <label>
          {{ $t("Description") }}
          <textarea v-model="form.description" />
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
          <button type="submit" :disabled="saving">{{ saving ? $t("Saving...") : editingId ? $t("Save job title") : $t("Create job title") }}</button>
        </div>
      </form>
    </ActionFormPanel>
    <p v-if="error && !forms.jobTitle" class="error" role="alert">{{ $t(error) }}</p>
    <PagedTable v-slot="{ pageRows }" :rows="filteredJobTitles" :label="$t('Job titles')">
      <table>
        <thead>
          <tr><th>{{ $t("Title") }}</th><th>{{ $t("Code") }}</th><th>{{ $t("Status") }}</th><th></th></tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="columnFilters.title" :label="$t('Filter job title')" /></th>
            <th><TableColumnFilter v-model="columnFilters.code" :label="$t('Filter job title code')" /></th>
            <th><TableColumnFilter v-model="columnFilters.status" :label="$t('Filter job title status')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="jobTitle in pageRows" :key="jobTitle.id">
            <td>{{ jobTitle.title }}</td>
            <td>{{ jobTitle.code }}</td>
            <td>{{ $t(jobTitle.status) }}</td>
            <td class="table-actions">
              <button type="button" class="secondary" @click="editJobTitle(jobTitle)">{{ $t("Edit") }}</button>
              <button type="button" class="danger" @click="deleteJobTitle(jobTitle.id)">{{ $t("Delete") }}</button>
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
const jobTitles = ref<any[]>([])
const { filters: columnFilters, filteredRows: filteredJobTitles } = useTableColumnFilters(
  jobTitles,
  [
    { key: 'title', value: jobTitle => jobTitle.title },
    { key: 'code', value: jobTitle => jobTitle.code },
    { key: 'status', value: jobTitle => jobTitle.status },
  ],
)
const form = reactive({ title: '', code: '', description: '', status: 'active' })
const editingId = ref<number | null>(null)
const saving = ref(false)
const error = ref('')

async function load() {
  const response = await api.get<{ job_titles: any[] }>('/job-titles')
  jobTitles.value = response.data.job_titles
}

function resetForm() {
  forms.jobTitle = false
  Object.assign(form, { title: '', code: '', description: '', status: 'active' })
  editingId.value = null
  error.value = ''
}

function editJobTitle(jobTitle: any) {
  Object.assign(form, {
    title: jobTitle.title,
    code: jobTitle.code,
    description: jobTitle.description || '',
    status: jobTitle.status,
  })
  error.value = ''
  forms.jobTitle = true
  editingId.value = jobTitle.id
}

async function saveJobTitle() {
  saving.value = true
  error.value = ''

  try {
    if (editingId.value) {
      await api.put(`/job-titles/${editingId.value}`, form)
    } else {
      await api.post('/job-titles', form)
    }
    resetForm()
    await load()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to save job title.')
  } finally {
    saving.value = false
  }
}

async function deleteJobTitle(id: number) {
  error.value = ''
  try {
    await api.delete(`/job-titles/${id}`)
    if (editingId.value === id) resetForm()
    await load()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to delete this record.')
  }
}

onMounted(load)
</script>
