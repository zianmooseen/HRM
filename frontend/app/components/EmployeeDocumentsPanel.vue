<template>
  <section class="page">
    <header>
      <h1>{{ identification ? $t("Identification Documents") : $t("Employee Documents") }}</h1>
    </header>

    <p v-if="error" class="error" role="alert">{{ $t(error) }}</p>
    <ActionFormPanel v-if="employee && auth.hasPermission('documents.upload')" v-model:open="forms.document" :action-label="$t('Upload document')" :busy="uploading" @create="resetUpload" @cancel="resetUpload">
      <form class="form-grid" @submit.prevent="uploadDocument">
        <label>
          {{ $t("Document type") }}
          <select v-model="form.document_type" required>
            <option value="passport">{{ $t("Passport") }}</option>
            <option value="visa">{{ $t("Visa") }}</option>
            <option value="labor_card">{{ $t("Labor card") }}</option>
            <option value="emirates_id">{{ $t("Emirates ID") }}</option>
            <option v-if="!identification" value="medical_certificate">{{ $t("Medical certificate") }}</option>
            <option v-if="!identification" value="contract">{{ $t("Contract") }}</option>
            <option v-if="!identification" value="other">{{ $t("Other") }}</option>
          </select>
        </label>
        <label>
          {{ $t("Title") }}
          <input v-model="form.title" :placeholder="$t('Optional')">
        </label>
        <label class="full">
          {{ $t("File") }}
          <input ref="fileInput" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" required @change="selectFile">
        </label>
        <button type="submit" :disabled="uploading">{{ uploading ? $t("Uploading...") : $t("Upload document") }}</button>
      </form>
    </ActionFormPanel>

    <p v-if="loading">{{ $t("Loading documents...") }}</p>
    <PagedTable v-else v-slot="{ pageRows }" :rows="filteredDocuments" :label="$t('Employee documents')">
      <table>
        <thead>
          <tr>
            <th>{{ $t("Type") }}</th>
            <th>{{ $t("Title") }}</th>
            <th>{{ $t("File") }}</th>
            <th>{{ $t("Expiry") }}</th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="columnFilters.type" :label="$t('Filter my document type')" /></th>
            <th><TableColumnFilter v-model="columnFilters.title" :label="$t('Filter my document title')" /></th>
            <th><TableColumnFilter v-model="columnFilters.file" :label="$t('Filter my document file')" /></th>
            <th><TableColumnFilter v-model="columnFilters.expiry" :label="$t('Filter my document expiry')" /></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="document in pageRows" :key="document.id">
            <td>{{ $t(label(document.document_type)) }}</td>
            <td>{{ document.title }}</td>
            <td><a :href="downloadHref(document)" target="_blank">{{ document.original_file_name }}</a></td>
            <td>{{ document.expiry_date || '-' }}</td>
          </tr>
          <tr v-if="filteredDocuments.length === 0">
            <td colspan="4">{{ $t("No documents uploaded yet.") }}</td>
          </tr>
        </tbody>
      </table>
    </PagedTable>
  </section>
</template>

<script setup lang="ts">
import type { EmployeeSelfProfile } from '../../../shared/types/self-service'
const props = withDefaults(defineProps<{ identification?: boolean }>(), { identification: false })
const auth = useAuthStore()

interface EmployeeDocument {
  id: number
  document_type: string
  title: string
  original_file_name: string
  expiry_date: string | null
  download_url: string
}

const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const employee = ref<EmployeeSelfProfile | null>(null)
const documents = ref<EmployeeDocument[]>([])
const { filters: columnFilters, filteredRows: filteredDocuments } = useTableColumnFilters(
  computed(() => props.identification ? documents.value.filter(document => ['passport', 'visa', 'labor_card', 'emirates_id'].includes(document.document_type)) : documents.value),
  [
    { key: 'type', value: document => label(document.document_type) },
    { key: 'title', value: document => document.title },
    { key: 'file', value: document => document.original_file_name },
    { key: 'expiry', value: document => document.expiry_date },
  ],
)
const loading = ref(true)
const uploading = ref(false)
const error = ref('')
const selectedFile = ref<File | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const form = reactive({
  document_type: 'passport',
  title: '',
})

onMounted(async () => {
  try {
    const profile = await api.get<{ employee: EmployeeSelfProfile }>('/self/profile')
    employee.value = profile.data.employee
    await loadDocuments()
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to load documents.')
  } finally {
    loading.value = false
  }
})

async function loadDocuments() {
  const response = await api.get<{ documents: EmployeeDocument[] }>(`/documents?employee_id=${employee.value!.id}`)
  documents.value = response.data.documents
}

function selectFile(event: Event) {
  selectedFile.value = (event.target as HTMLInputElement).files?.[0] || null
}

function resetUpload() {
  selectedFile.value = null
  Object.assign(form, { document_type: 'passport', title: '' })
  error.value = ''
}

async function uploadDocument() {
  if (!employee.value || !selectedFile.value) {
    error.value = 'Choose a file to upload.'
    return
  }

  uploading.value = true
  error.value = ''
  const payload = new FormData()
  payload.append('employee_id', String(employee.value.id))
  payload.append('document_type', form.document_type)
  if (form.title) payload.append('title', form.title)
  payload.append('file', selectedFile.value)

  try {
    await api.post('/documents', payload)
    form.title = ''
    selectedFile.value = null
    if (fileInput.value) fileInput.value.value = ''
    await loadDocuments()
    forms.document = false
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to upload document.')
  } finally {
    uploading.value = false
  }
}

function downloadHref(document: EmployeeDocument) {
  return api.url(document.download_url.replace(/^\/api/, ''))
}

function label(value: string) {
  return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}
</script>
