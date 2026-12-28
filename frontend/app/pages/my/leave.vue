<template>
  <section class="page">
    <header>
      <h1>{{ $t("My leave") }}</h1>
    </header>

    <ActionFormPanel v-if="employee" v-model:open="forms.leave" :action-label="$t('New leave request')" :title="editingId ? $t(&quot;Edit leave request&quot;) : undefined" :busy="saving" @create="resetLeaveDraft" @cancel="resetLeaveDraft">
      <form class="form-grid" @submit.prevent="submit">
        <label>
          {{ $t("Leave type") }}
          <select v-model.number="form.leave_type_id" data-testid="self-leave-type" required>
            <option :value="0">{{ $t("Select leave type") }}</option>
            <option v-for="leaveType in leaveTypes" :key="leaveType.id" :value="leaveType.id">
              {{ leaveType.name }}
            </option>
          </select>
        </label>
        <label>
          {{ $t("Start date") }}
          <input v-model="form.start_date" data-testid="self-leave-start" type="date" required>
        </label>
        <label>
          {{ $t("End date") }}
          <input v-model="form.end_date" data-testid="self-leave-end" type="date" required>
        </label>
        <label v-if="selectedLeaveType?.code === 'sick_leave' || selectedLeaveType?.requires_document">
          {{ $t("Medical certificate") }}
          <select v-model="form.medical_certificate_document_id">
            <option value="">{{ $t("Select uploaded certificate") }}</option>
            <option v-for="document in medicalCertificates" :key="document.id" :value="String(document.id)">
              {{ document.title }} · {{ document.original_file_name }}
            </option>
          </select>
        </label>
        <label class="full">
          {{ $t("Reason") }}
          <textarea v-model="form.reason" data-testid="self-leave-reason" rows="3" />
        </label>
        <p v-if="error" class="error">{{ $t(error) }}</p>
        <button data-testid="self-leave-submit" type="submit" :disabled="saving">{{ saving ? $t("Saving...") : editingId ? $t("Save changes") : $t("Submit request") }}</button>
      </form>
    </ActionFormPanel>

    <p v-if="actionError" class="error" role="alert">{{ $t(actionError) }}</p>
    <PagedTable v-slot="{ pageRows }" :rows="filteredRequests" :label="$t('My leave requests')">
      <table>
      <thead>
        <tr>
          <th>{{ $t("Type") }}</th>
          <th>{{ $t("Dates") }}</th>
          <th>{{ $t("Days") }}</th>
          <th>{{ $t("Status") }}</th>
          <th>{{ $t("Latest note") }}</th>
          <th>{{ $t("Actions") }}</th>
        </tr>
        <tr class="column-filter-row">
          <th><TableColumnFilter v-model="columnFilters.type" :label="$t('Filter my leave type')" /></th>
          <th><TableColumnFilter v-model="columnFilters.dates" :label="$t('Filter my leave dates')" /></th>
          <th><TableColumnFilter v-model="columnFilters.days" :label="$t('Filter my leave days')" /></th>
          <th><TableColumnFilter v-model="columnFilters.status" :label="$t('Filter my leave status')" /></th>
          <th><TableColumnFilter v-model="columnFilters.note" :label="$t('Filter my leave note')" /></th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="request in pageRows" :key="request.id">
          <td>{{ request.leave_type?.name || '-' }}</td>
          <td>{{ request.start_date }} {{ $t("to") }} {{ request.end_date }}</td>
          <td>{{ request.working_days }}</td>
          <td>{{ $t(label(request.status)) }}</td>
          <td>{{ latestNote(request) }}</td>
          <td>
            <div v-if="request.status === 'pending'" class="table-actions">
              <button type="button" class="secondary" :disabled="saving || cancelling" @click="editRequest(request)">{{ $t("Edit") }}</button>
              <button type="button" class="danger" :disabled="saving || cancelling" @click="cancelRequest(request)">{{ $t("Cancel request") }}</button>
            </div>
          </td>
        </tr>
        <tr v-if="filteredRequests.length === 0">
          <td colspan="6">{{ $t("No leave requests yet.") }}</td>
        </tr>
      </tbody>
    </table>
    </PagedTable>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface LeaveType {
  id: number
  name: string
  code: string
  requires_document: boolean
}

interface LeaveRequestRow {
  id: number
  leave_type_id: number
  reason: string | null
  medical_certificate_document_id: number | null
  start_date: string
  end_date: string
  working_days: string
  status: string
  approval_note: string | null
  rejection_reason: string | null
  leave_type?: LeaveType | null
  status_events?: LeaveStatusEvent[]
}

interface LeaveStatusEvent {
  id: number
  status: string
  actor_user_id: number | null
  note: string | null
  created_at: string
}

interface EmployeeDocument {
  id: number
  document_type: string
  title: string
  original_file_name: string
}

const api = useApiClient()
const { t } = useInterfaceLanguage()
const forms = reactive<Record<string, boolean>>({})
const employee = ref<any>(null)
const leaveTypes = ref<LeaveType[]>([])
const requests = ref<LeaveRequestRow[]>([])
const { filters: columnFilters, filteredRows: filteredRequests } = useTableColumnFilters(
  requests,
  [
    { key: 'type', value: request => request.leave_type?.name },
    { key: 'dates', value: request => `${request.start_date} to ${request.end_date}` },
    { key: 'days', value: request => request.working_days },
    { key: 'status', value: request => label(request.status) },
    { key: 'note', value: request => latestNote(request) },
  ],
)
const medicalCertificates = ref<EmployeeDocument[]>([])
const saving = ref(false)
const editingId = ref<number | null>(null)
const cancelling = ref(false)
const actionError = ref('')
const error = ref('')
const form = reactive({
  leave_type_id: 0,
  start_date: new Date().toISOString().slice(0, 10),
  end_date: new Date().toISOString().slice(0, 10),
  medical_certificate_document_id: '',
  reason: '',
})
const selectedLeaveType = computed(() => leaveTypes.value.find((leaveType) => leaveType.id === form.leave_type_id) || null)

const restoreLeave = createFormReset(form)

onMounted(async () => {
  const [profile, types] = await Promise.all([
    api.get<{ employee: any }>('/self/profile'),
    api.get<{ leave_types: LeaveType[] }>('/leave-types'),
  ])
  employee.value = profile.data.employee
  leaveTypes.value = types.data.leave_types
  await loadRequests()
})

watch(
  () => form.leave_type_id,
  async () => {
    form.medical_certificate_document_id = ''
    if (selectedLeaveType.value?.code === 'sick_leave' || selectedLeaveType.value?.requires_document) {
      await loadMedicalCertificates()
    }
  },
)

async function loadRequests() {
  const response = await api.get<{ leave_requests: LeaveRequestRow[] }>('/leave-requests')
  requests.value = response.data.leave_requests
}

async function loadMedicalCertificates() {
  const response = await api.get<{ documents: EmployeeDocument[] }>('/documents?document_type=medical_certificate')
  medicalCertificates.value = response.data.documents
}

async function submit() {
  if (!employee.value) return
  saving.value = true
  error.value = ''

  try {
    const payload = {
      leave_type_id: form.leave_type_id,
      start_date: form.start_date,
      end_date: form.end_date,
      medical_certificate_document_id: form.medical_certificate_document_id
        ? Number(form.medical_certificate_document_id)
        : null,
      reason: form.reason || null,
    }
    if (editingId.value) {
      await api.put(`/leave-requests/${editingId.value}`, payload)
    } else {
      await api.post('/leave-requests', { ...payload, employee_id: employee.value.id })
    }
    editingId.value = null
    form.reason = ''
    form.medical_certificate_document_id = ''
    await loadRequests()
    forms.leave = false
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to submit leave request.')
  } finally {
    saving.value = false
  }
}

async function editRequest(request: LeaveRequestRow) {
  actionError.value = ''
  error.value = ''
  editingId.value = request.id
  Object.assign(form, {
    leave_type_id: request.leave_type_id,
    start_date: request.start_date,
    end_date: request.end_date,
    reason: request.reason || '',
  })
  forms.leave = true
  await nextTick()
  form.medical_certificate_document_id = request.medical_certificate_document_id ? String(request.medical_certificate_document_id) : ''
  document.querySelector('[data-testid="self-leave-start"]')?.scrollIntoView({ block: 'center' })
}

async function cancelRequest(request: LeaveRequestRow) {
  if (!window.confirm(t('Cancel this leave request?'))) return
  actionError.value = ''
  cancelling.value = true
  try {
    await api.post(`/leave-requests/${request.id}/cancel`, {})
    if (editingId.value === request.id) {
      resetLeaveDraft()
      forms.leave = false
    }
    await loadRequests()
  } catch (err) {
    actionError.value = apiErrorMessage(err, 'Unable to cancel leave request.')
  } finally {
    cancelling.value = false
  }
}

function label(value: string) {
  return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function latestNote(request: LeaveRequestRow) {
  const eventNote = request.status_events?.slice().reverse().find((event) => event.note)?.note

  return eventNote || request.approval_note || request.rejection_reason || '-'
}

function resetLeaveDraft() {
  restoreLeave()
  editingId.value = null
  error.value = ''
}
</script>
