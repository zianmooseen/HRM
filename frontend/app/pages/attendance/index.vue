<template>
  <section class="page">
    <header>
      <div>
        <h1>{{ $t("Attendance") }}</h1>
        <p class="muted">{{ $t("Manual daily records for employees in the current company.") }}</p>
      </div>
    </header>

    <ActionFormPanel v-model:open="forms.attendance" :action-label="$t('New attendance record')" :busy="saving" :title="editingId ? $t(&quot;Edit attendance&quot;) : $t(&quot;New attendance record&quot;)" @create="resetForm" @cancel="resetForm">
      <form class="form-grid" @submit.prevent="submit">
        <label>
          {{ $t("Employee") }}
          <select v-model.number="form.employee_id" required>
            <option disabled :value="0">{{ $t("Select employee") }}</option>
            <option v-for="employee in employees" :key="employee.id" :value="employee.id">
              {{ employee.display_name }} ({{ employee.employee_code }})
            </option>
          </select>
        </label>
        <label>
          {{ $t("Date") }}
          <input v-model="form.date" type="date" required>
        </label>
        <label>
          {{ $t("Check in") }}
          <input v-model="form.check_in" type="time">
        </label>
        <label>
          {{ $t("Check out") }}
          <input v-model="form.check_out" type="time">
        </label>
        <label>
          {{ $t("Break minutes") }}
          <input v-model.number="form.break_minutes" type="number" min="0">
        </label>
        <label>
          {{ $t("Status") }}
          <select v-model="form.status" required>
            <option v-for="status in statuses" :key="status" :value="status">{{ $t(label(status)) }}</option>
          </select>
        </label>
        <label>
          {{ $t("Source") }}
          <select v-model="form.source" required>
            <option value="manual">{{ $t("Manual") }}</option>
            <option value="web">{{ $t("Web") }}</option>
            <option value="mobile">{{ $t("Mobile") }}</option>
            <option value="biometric">{{ $t("Biometric") }}</option>
            <option value="import">{{ $t("Import") }}</option>
          </select>
        </label>
        <label class="full">
          {{ $t("Notes") }}
          <textarea v-model="form.notes" rows="3" />
        </label>
        <p v-if="error" class="error">{{ $t(error) }}</p>
        <div class="button-row">
          <button type="submit" :disabled="saving">{{ saving ? $t("Saving...") : submitLabel }}</button>
        </div>
      </form>
    </ActionFormPanel>

    <section class="panel">
      <header>
        <div>
          <h2>{{ $t("Correction Request") }}</h2>
          <p class="muted">{{ $t("Submit a missed punch or time correction for manager/HR approval.") }}</p>
        </div>
      </header>
      <ActionFormPanel v-model:open="forms.correction" :action-label="$t('Request attendance correction')" :busy="savingCorrection" @create="resetCorrectionForm" @cancel="resetCorrectionForm">
        <form class="form-grid" @submit.prevent="submitCorrection">
          <label>
            {{ $t("Employee") }}
            <select v-model.number="correctionForm.employee_id" required>
              <option disabled :value="0">{{ $t("Select employee") }}</option>
              <option v-for="employee in employees" :key="employee.id" :value="employee.id">
                {{ employee.display_name }} ({{ employee.employee_code }})
              </option>
            </select>
          </label>
          <label>
            {{ $t("Date") }}
            <input v-model="correctionForm.date" type="date" required>
          </label>
          <label>
            {{ $t("Type") }}
            <select v-model="correctionForm.correction_type" required>
              <option value="missed_check_in">{{ $t("Missed check in") }}</option>
              <option value="missed_check_out">{{ $t("Missed check out") }}</option>
              <option value="wrong_time">{{ $t("Wrong time") }}</option>
              <option value="absence_status">{{ $t("Absence status") }}</option>
              <option value="other">{{ $t("Other") }}</option>
            </select>
          </label>
          <label>
            {{ $t("Requested check in") }}
            <input v-model="correctionForm.requested_check_in" type="time">
          </label>
          <label>
            {{ $t("Requested check out") }}
            <input v-model="correctionForm.requested_check_out" type="time">
          </label>
          <label>
            {{ $t("Break minutes") }}
            <input v-model.number="correctionForm.requested_break_minutes" type="number" min="0">
          </label>
          <label>
            {{ $t("Requested status") }}
            <select v-model="correctionForm.requested_status" required>
              <option v-for="status in statuses" :key="status" :value="status">{{ $t(label(status)) }}</option>
            </select>
          </label>
          <label class="full">
            {{ $t("Reason") }}
            <textarea v-model="correctionForm.reason" rows="3" required />
          </label>
          <p v-if="correctionError" class="error">{{ $t(correctionError) }}</p>
          <div class="button-row">
            <button type="submit" :disabled="savingCorrection">{{ savingCorrection ? $t("Submitting...") : $t("Submit correction") }}</button>
          </div>
        </form>
      </ActionFormPanel>
      <p v-if="correctionSaved" class="muted">{{ $t("Correction request submitted.") }}</p>
    </section>

    <section class="filters">
      <label>
        {{ $t("Filter employee") }}
        <select v-model.number="filters.employee_id" @change="loadRecords">
          <option :value="0">{{ $t("All employees") }}</option>
          <option v-for="employee in employees" :key="employee.id" :value="employee.id">
            {{ employee.display_name }}
          </option>
        </select>
      </label>
      <label>
        {{ $t("From") }}
        <input v-model="filters.date_from" type="date" @change="loadRecords">
      </label>
      <label>
        {{ $t("To") }}
        <input v-model="filters.date_to" type="date" @change="loadRecords">
      </label>
    </section>

    <p v-if="loading">{{ $t("Loading attendance...") }}</p>
    <p v-else-if="loadError" class="error">{{ $t(loadError) }}</p>
    <PagedTable v-else v-slot="{ pageRows }" :rows="filteredRecords" :label="$t('Attendance records')">
      <table>
        <thead>
          <tr>
            <th>{{ $t("Date") }}</th>
            <th>{{ $t("Employee") }}</th>
            <th>{{ $t("Status") }}</th>
            <th>{{ $t("Time") }}</th>
            <th>{{ $t("Source") }}</th>
            <th></th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="recordColumnFilters.date" :label="$t('Filter attendance date')" type="date" /></th>
            <th><TableColumnFilter v-model="recordColumnFilters.employee" :label="$t('Filter attendance employee')" /></th>
            <th><TableColumnFilter v-model="recordColumnFilters.status" :label="$t('Filter attendance status')" /></th>
            <th><TableColumnFilter v-model="recordColumnFilters.time" :label="$t('Filter attendance time')" /></th>
            <th><TableColumnFilter v-model="recordColumnFilters.source" :label="$t('Filter attendance source')" /></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="record in pageRows" :key="record.id">
            <td>{{ record.date }}</td>
            <td>{{ record.employee?.display_name || '-' }}</td>
            <td>{{ $t(label(record.status)) }}</td>
            <td>{{ timeRange(record) }}</td>
            <td>{{ $t(label(record.source)) }}</td>
            <td class="table-actions">
              <button type="button" class="secondary" @click="edit(record)">{{ $t("Edit") }}</button>
              <button type="button" class="danger" @click="remove(record)">{{ $t("Delete") }}</button>
            </td>
          </tr>
          <tr v-if="filteredRecords.length === 0">
            <td colspan="6">{{ $t("No attendance records found.") }}</td>
          </tr>
        </tbody>
      </table>
    </PagedTable>

    <section class="panel">
      <header>
        <div>
          <h2>{{ $t("Correction Approval Queue") }}</h2>
          <p class="muted">{{ $t("Pending correction requests are applied to attendance only after approval.") }}</p>
        </div>
        <button type="button" class="secondary" @click="loadCorrections">{{ $t("Refresh") }}</button>
      </header>
      <p v-if="loadingCorrections">{{ $t("Loading correction requests...") }}</p>
      <p v-else-if="correctionLoadError" class="error">{{ $t(correctionLoadError) }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredCorrections" :label="$t('Correction approval queue')">
        <table>
          <thead>
            <tr>
              <th>{{ $t("Date") }}</th>
              <th>{{ $t("Employee") }}</th>
              <th>{{ $t("Type") }}</th>
              <th>{{ $t("Requested") }}</th>
              <th>{{ $t("Status") }}</th>
              <th scope="col">{{ $t("Actions") }}</th>
            </tr>
            <tr class="column-filter-row">
              <th><TableColumnFilter v-model="correctionColumnFilters.date" :label="$t('Filter correction date')" type="date" /></th>
              <th><TableColumnFilter v-model="correctionColumnFilters.employee" :label="$t('Filter correction employee')" /></th>
              <th><TableColumnFilter v-model="correctionColumnFilters.type" :label="$t('Filter correction type')" /></th>
              <th><TableColumnFilter v-model="correctionColumnFilters.requested" :label="$t('Filter requested correction')" /></th>
              <th><TableColumnFilter v-model="correctionColumnFilters.status" :label="$t('Filter correction status')" /></th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="correction in pageRows" :key="correction.id">
              <td>{{ correction.date }}</td>
              <td>{{ correction.employee?.display_name || '-' }}</td>
              <td>{{ $t(label(correction.correction_type)) }}</td>
              <td>{{ correctionSummary(correction) }}</td>
              <td>{{ $t(label(correction.status)) }}</td>
              <td class="correction-actions">
                <div v-if="correction.status === 'pending'" class="table-actions">
                  <button type="button" class="secondary" @click="approveCorrection(correction)">{{ $t("Approve") }}</button>
                  <button type="button" class="danger" @click="rejectCorrection(correction)">{{ $t("Reject") }}</button>
                </div>
              </td>
            </tr>
            <tr v-if="filteredCorrections.length === 0">
              <td colspan="6">{{ $t("No correction requests found.") }}</td>
            </tr>
          </tbody>
        </table>
      </PagedTable>
    </section>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface EmployeeOption {
  id: number
  employee_code: string
  display_name: string
}

interface AttendanceRecord {
  id: number
  employee_id: number
  date: string
  check_in: string | null
  check_out: string | null
  break_minutes: number
  status: string
  source: string
  notes: string | null
  employee?: EmployeeOption | null
}

interface AttendanceCorrectionRequest {
  id: number
  employee_id: number
  date: string
  correction_type: string
  requested_check_in: string | null
  requested_check_out: string | null
  requested_break_minutes: number
  requested_status: string
  reason: string | null
  status: string
  employee?: EmployeeOption | null
}

const api = useApiClient()
const { today } = useCompanyDate()
const forms = reactive<Record<string, boolean>>({})
const statuses = ['present', 'absent', 'late', 'half_day', 'on_leave', 'holiday', 'remote']
const employees = ref<EmployeeOption[]>([])
const records = ref<AttendanceRecord[]>([])
const corrections = ref<AttendanceCorrectionRequest[]>([])
const loading = ref(true)
const loadingCorrections = ref(true)
const saving = ref(false)
const savingCorrection = ref(false)
const error = ref('')
const loadError = ref('')
const correctionError = ref('')
const correctionLoadError = ref('')
const correctionSaved = ref(false)
const editingId = ref<number | null>(null)
const { filters: recordColumnFilters, filteredRows: filteredRecords } = useTableColumnFilters(
  records,
  [
    { key: 'date', value: record => record.date },
    { key: 'employee', value: record => record.employee?.display_name },
    { key: 'status', value: record => label(record.status) },
    { key: 'time', value: record => timeRange(record) },
    { key: 'source', value: record => label(record.source) },
  ],
)
const { filters: correctionColumnFilters, filteredRows: filteredCorrections } = useTableColumnFilters(
  corrections,
  [
    { key: 'date', value: correction => correction.date },
    { key: 'employee', value: correction => correction.employee?.display_name },
    { key: 'type', value: correction => label(correction.correction_type) },
    { key: 'requested', value: correction => correctionSummary(correction) },
    { key: 'status', value: correction => label(correction.status) },
  ],
)
const form = reactive({
  employee_id: 0,
  date: today(),
  check_in: '',
  check_out: '',
  break_minutes: 0,
  status: 'present',
  source: 'manual',
  notes: '',
})
const filters = reactive({
  employee_id: 0,
  date_from: '',
  date_to: '',
})
const correctionForm = reactive({
  employee_id: 0,
  date: today(),
  correction_type: 'wrong_time',
  requested_check_in: '',
  requested_check_out: '',
  requested_break_minutes: 0,
  requested_status: 'present',
  reason: '',
})
const submitLabel = computed(() => editingId.value ? 'Update attendance' : 'Create attendance')

onMounted(async () => {
  await Promise.all([loadEmployees(), loadRecords(), loadCorrections()])
})

async function loadEmployees() {
  const response = await api.get<{ employees: EmployeeOption[] }>('/employees')
  employees.value = response.data.employees
}

async function loadCorrections() {
  loadingCorrections.value = true
  correctionLoadError.value = ''

  try {
    const response = await api.get<{ attendance_correction_requests: AttendanceCorrectionRequest[] }>('/attendance-correction-requests')
    corrections.value = response.data.attendance_correction_requests
  } catch (err) {
    correctionLoadError.value = apiErrorMessage(err, 'Unable to load correction requests.')
  } finally {
    loadingCorrections.value = false
  }
}

async function loadRecords() {
  loading.value = true
  loadError.value = ''

  const query = new URLSearchParams()
  if (filters.employee_id) query.set('employee_id', String(filters.employee_id))
  if (filters.date_from) query.set('date_from', filters.date_from)
  if (filters.date_to) query.set('date_to', filters.date_to)

  try {
    const suffix = query.toString() ? `?${query.toString()}` : ''
    const response = await api.get<{ attendance_records: AttendanceRecord[] }>(`/attendance-records${suffix}`)
    records.value = response.data.attendance_records
  } catch {
    loadError.value = 'Unable to load attendance records.'
  } finally {
    loading.value = false
  }
}

async function submitCorrection() {
  savingCorrection.value = true
  correctionError.value = ''
  correctionSaved.value = false

  try {
    await api.post('/attendance-correction-requests', {
      ...correctionForm,
      requested_check_in: correctionForm.requested_check_in || null,
      requested_check_out: correctionForm.requested_check_out || null,
      reason: correctionForm.reason || null,
    })
    resetCorrectionForm()
    correctionSaved.value = true
    await loadCorrections()
    forms.correction = false
  } catch (err) {
    correctionError.value = apiErrorMessage(err, 'Unable to submit correction request.')
  } finally {
    savingCorrection.value = false
  }
}

async function approveCorrection(correction: AttendanceCorrectionRequest) {
  correctionError.value = ''

  try {
    await api.post(`/attendance-correction-requests/${correction.id}/approve`, {})
    await Promise.all([loadRecords(), loadCorrections()])
  } catch (err) {
    correctionError.value = apiErrorMessage(err, 'Unable to approve correction request.')
  }
}

async function rejectCorrection(correction: AttendanceCorrectionRequest) {
  const rejection_reason = window.prompt('Rejection reason')

  if (!rejection_reason) return

  correctionError.value = ''

  try {
    await api.post(`/attendance-correction-requests/${correction.id}/reject`, { rejection_reason })
    await loadCorrections()
  } catch (err) {
    correctionError.value = apiErrorMessage(err, 'Unable to reject correction request.')
  }
}

async function submit() {
  saving.value = true
  error.value = ''

  try {
    const payload = {
      ...form,
      check_in: form.check_in || null,
      check_out: form.check_out || null,
      notes: form.notes || null,
    }

    if (editingId.value) {
      await api.put(`/attendance-records/${editingId.value}`, payload)
    } else {
      await api.post('/attendance-records', payload)
    }

    resetForm()
    await loadRecords()
    forms.attendance = false
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to save attendance record.')
  } finally {
    saving.value = false
  }
}

function resetCorrectionForm() {
  forms.correction = false
  correctionError.value = ''
  correctionSaved.value = false
  correctionForm.employee_id = 0
  correctionForm.date = today()
  correctionForm.correction_type = 'wrong_time'
  correctionForm.requested_check_in = ''
  correctionForm.requested_check_out = ''
  correctionForm.requested_break_minutes = 0
  correctionForm.requested_status = 'present'
  correctionForm.reason = ''
}

function edit(record: AttendanceRecord) {
  forms.attendance = true
  editingId.value = record.id
  form.employee_id = record.employee_id
  form.date = record.date
  form.check_in = record.check_in || ''
  form.check_out = record.check_out || ''
  form.break_minutes = record.break_minutes
  form.status = record.status
  form.source = record.source
  form.notes = record.notes || ''
  error.value = ''
}

async function remove(record: AttendanceRecord) {
  await api.delete(`/attendance-records/${record.id}`)
  if (editingId.value === record.id) {
    resetForm()
  }
  await loadRecords()
}

function resetForm() {
  forms.attendance = false
  editingId.value = null
  form.employee_id = 0
  form.date = today()
  form.check_in = ''
  form.check_out = ''
  form.break_minutes = 0
  form.status = 'present'
  form.source = 'manual'
  form.notes = ''
  error.value = ''
}

function label(value: string) {
  return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function timeRange(record: AttendanceRecord) {
  if (!record.check_in && !record.check_out) {
    return '-'
  }

  return `${record.check_in || '-'} - ${record.check_out || '-'}`
}

function correctionSummary(correction: AttendanceCorrectionRequest) {
  return `${correction.requested_check_in || '-'} - ${correction.requested_check_out || '-'}, ${label(correction.requested_status)}`
}
</script>

<style scoped>
.muted {
  margin: 6px 0 0;
  color: var(--color-muted);
}

.full {
  grid-column: 1 / -1;
}

.filters {
  display: grid;
  grid-template-columns: repeat(3, minmax(160px, 1fr));
  gap: 12px;
  max-width: 760px;
}

.panel {
  display: grid;
  gap: 14px;
  margin-top: 20px;
  border: 1px solid var(--color-border);
  border-radius: 8px;
  background: #ffffff;
  padding: 16px;
}

.correction-actions { vertical-align: middle; }
.correction-actions .table-actions { display: grid; grid-template-columns: repeat(2, minmax(max-content, 1fr)); }

.panel h2 {
  margin: 0;
}

.filters label {
  display: grid;
  gap: 6px;
}

.filters input,
.filters select {
  min-height: 40px;
  border: 1px solid var(--color-input-border);
  border-radius: 6px;
  padding: 8px 10px;
}

@media (max-width: 760px) {
  .filters {
    grid-template-columns: 1fr;
  }
}
</style>
