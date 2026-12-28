<template>
  <section class="page">
    <header>
      <h1>{{ $t("My attendance") }}</h1>
    </header>

    <section class="panel" aria-labelledby="attendance-punch">
      <h2 id="attendance-punch">{{ $t("Punch in or out") }}</h2>
      <p v-if="punch">{{ punch.date }} {{ $t("· In") }} {{ punch.attendance_record?.check_in || '—' }} {{ $t("· Out") }} {{ punch.attendance_record?.check_out || '—' }}</p>
      <p v-if="punch && !punch.enabled">{{ $t("Punching is unavailable for your account.") }}</p>
      <p v-if="punchError" class="error" role="alert">{{ $t(punchError) }}</p>
      <p v-if="punchSaved" role="status">{{ punchSaved }}</p>
      <div class="button-row">
        <button type="button" :disabled="punchBusy || !punch?.can_punch_in" @click="recordPunch('in')">{{ $t("Punch in") }}</button>
        <button type="button" class="secondary" :disabled="punchBusy || !punch?.can_punch_out" @click="recordPunch('out')">{{ $t("Punch out") }}</button>
      </div>
    </section>

    <section class="panel">
      <header>
        <div>
          <h2>{{ $t("Request Correction") }}</h2>
          <p class="muted">{{ $t("Submit missed punch or attendance status corrections for approval.") }}</p>
        </div>
      </header>
      <ActionFormPanel v-model:open="forms.correction" :action-label="$t('Request attendance correction')" :busy="savingCorrection" @create="resetCorrectionDraft" @cancel="resetCorrectionDraft">
        <form class="form-grid" @submit.prevent="submitCorrection">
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
            {{ $t("Check in") }}
            <input v-model="correctionForm.requested_check_in" type="time">
          </label>
          <label>
            {{ $t("Check out") }}
            <input v-model="correctionForm.requested_check_out" type="time">
          </label>
          <label>
            {{ $t("Status") }}
            <select v-model="correctionForm.requested_status" required>
              <option v-for="status in statuses" :key="status" :value="status">{{ $t(label(status)) }}</option>
            </select>
          </label>
          <label class="full">
            {{ $t("Reason") }}
            <textarea v-model="correctionForm.reason" rows="3" required />
          </label>
          <p v-if="correctionError" class="error">{{ $t(correctionError) }}</p>
          <button type="submit" :disabled="savingCorrection">{{ savingCorrection ? $t("Submitting...") : $t("Submit correction") }}</button>
        </form>
      </ActionFormPanel>
      <p v-if="correctionSaved" class="muted">{{ $t("Correction request submitted.") }}</p>
    </section>

    <p v-if="loading">{{ $t("Loading attendance...") }}</p>
    <p v-else-if="error" class="error">{{ $t(error) }}</p>
    <PagedTable v-else v-slot="{ pageRows }" :rows="filteredRecords" :label="$t('My attendance records')">
      <table>
      <thead>
        <tr>
          <th>{{ $t("Date") }}</th>
          <th>{{ $t("Check in") }}</th>
          <th>{{ $t("Check out") }}</th>
          <th>{{ $t("Status") }}</th>
          <th>{{ $t("Source") }}</th>
        </tr>
        <tr class="column-filter-row">
          <th><TableColumnFilter v-model="recordColumnFilters.date" :label="$t('Filter my attendance date')" type="date" /></th>
          <th><TableColumnFilter v-model="recordColumnFilters.checkIn" :label="$t('Filter my check in')" /></th>
          <th><TableColumnFilter v-model="recordColumnFilters.checkOut" :label="$t('Filter my check out')" /></th>
          <th><TableColumnFilter v-model="recordColumnFilters.status" :label="$t('Filter my attendance status')" /></th>
          <th><TableColumnFilter v-model="recordColumnFilters.source" :label="$t('Filter my attendance source')" /></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="record in pageRows" :key="record.id">
          <td>{{ record.date }}</td>
          <td>{{ record.check_in || '-' }}</td>
          <td>{{ record.check_out || '-' }}</td>
          <td>{{ $t(label(record.status)) }}</td>
          <td>{{ $t(label(record.source)) }}</td>
        </tr>
        <tr v-if="filteredRecords.length === 0">
          <td colspan="5">{{ $t("No attendance records yet.") }}</td>
        </tr>
      </tbody>
    </table>
    </PagedTable>

    <section class="panel">
      <h2>{{ $t("My correction requests") }}</h2>
      <p v-if="loadingCorrections">{{ $t("Loading correction requests...") }}</p>
      <p v-else-if="correctionLoadError" class="error">{{ $t(correctionLoadError) }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredCorrections" :label="$t('My attendance corrections')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Date") }}</th>
            <th>{{ $t("Type") }}</th>
            <th>{{ $t("Requested") }}</th>
            <th>{{ $t("Status") }}</th>
            <th>{{ $t("Rejection reason") }}</th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="correctionColumnFilters.date" :label="$t('Filter my correction date')" type="date" /></th>
            <th><TableColumnFilter v-model="correctionColumnFilters.type" :label="$t('Filter my correction type')" /></th>
            <th><TableColumnFilter v-model="correctionColumnFilters.requested" :label="$t('Filter my correction request')" /></th>
            <th><TableColumnFilter v-model="correctionColumnFilters.status" :label="$t('Filter my correction status')" /></th>
            <th><TableColumnFilter v-model="correctionColumnFilters.reason" :label="$t('Filter my correction rejection reason')" /></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="correction in pageRows" :key="correction.id">
            <td>{{ correction.date }}</td>
            <td>{{ $t(label(correction.correction_type)) }}</td>
            <td>{{ correction.requested_check_in || '-' }} - {{ correction.requested_check_out || '-' }}</td>
            <td>{{ $t(label(correction.status)) }}</td>
            <td>{{ correction.rejection_reason || '-' }}</td>
          </tr>
          <tr v-if="filteredCorrections.length === 0">
            <td colspan="5">{{ $t("No correction requests yet.") }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface AttendanceRecord {
  id: number
  date: string
  check_in: string | null
  check_out: string | null
  status: string
  source: string
}

interface AttendanceCorrectionRequest {
  id: number
  date: string
  correction_type: string
  requested_check_in: string | null
  requested_check_out: string | null
  requested_status: string
  status: string
  rejection_reason: string | null
}

interface PunchState {
  enabled: boolean
  can_punch_in: boolean
  can_punch_out: boolean
  date: string
  attendance_record: AttendanceRecord | null
}

const api = useApiClient()
const punch = ref<PunchState | null>(null)
const punchBusy = ref(false)
const punchError = ref('')
const punchSaved = ref('')
const { today } = useCompanyDate()
const forms = reactive<Record<string, boolean>>({})
const statuses = ['present', 'absent', 'late', 'half_day', 'on_leave', 'holiday', 'remote']
const records = ref<AttendanceRecord[]>([])
const corrections = ref<AttendanceCorrectionRequest[]>([])
const { filters: recordColumnFilters, filteredRows: filteredRecords } = useTableColumnFilters(
  records,
  [
    { key: 'date', value: record => record.date },
    { key: 'checkIn', value: record => record.check_in },
    { key: 'checkOut', value: record => record.check_out },
    { key: 'status', value: record => label(record.status) },
    { key: 'source', value: record => label(record.source) },
  ],
)
const { filters: correctionColumnFilters, filteredRows: filteredCorrections } = useTableColumnFilters(
  corrections,
  [
    { key: 'date', value: correction => correction.date },
    { key: 'type', value: correction => label(correction.correction_type) },
    { key: 'requested', value: correction => `${correction.requested_check_in || '-'} - ${correction.requested_check_out || '-'}` },
    { key: 'status', value: correction => label(correction.status) },
    { key: 'reason', value: correction => correction.rejection_reason },
  ],
)
const loading = ref(true)
const loadingCorrections = ref(true)
const savingCorrection = ref(false)
const error = ref('')
const correctionError = ref('')
const correctionLoadError = ref('')
const correctionSaved = ref(false)
const correctionForm = reactive({
  date: today(),
  correction_type: 'wrong_time',
  requested_check_in: '',
  requested_check_out: '',
  requested_break_minutes: 0,
  requested_status: 'present',
  reason: '',
})

const restoreCorrection = createFormReset(correctionForm)

onMounted(async () => {
  await Promise.all([loadAttendance(), loadCorrections(), loadPunch()])
})

async function loadPunch() {
  try {
    punch.value = (await api.get<PunchState>('/self/attendance/punch')).data
  } catch (err) {
    punch.value = null
    punchError.value = apiErrorMessage(err, 'Unable to load punch status.')
  }
}

async function recordPunch(action: 'in' | 'out') {
  punchBusy.value = true
  punchError.value = ''
  punchSaved.value = ''
  try {
    punch.value = (await api.post<PunchState>('/self/attendance/punch', { action })).data
    punchSaved.value = action === 'in' ? 'Punched in.' : 'Punched out.'
    await loadAttendance()
  } catch (err) {
    await loadPunch()
    punchError.value = apiErrorMessage(err, 'Unable to record your punch.')
  } finally {
    punchBusy.value = false
  }
}

async function loadAttendance() {
  try {
    const response = await api.get<{ attendance_records: AttendanceRecord[] }>('/attendance-records')
    records.value = response.data.attendance_records
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to load attendance.')
  } finally {
    loading.value = false
  }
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
    correctionForm.date = today()
    correctionForm.correction_type = 'wrong_time'
    correctionForm.requested_check_in = ''
    correctionForm.requested_check_out = ''
    correctionForm.requested_status = 'present'
    correctionForm.reason = ''
    correctionSaved.value = true
    await loadCorrections()
    forms.correction = false
  } catch (err) {
    correctionError.value = apiErrorMessage(err, 'Unable to submit correction request.')
  } finally {
    savingCorrection.value = false
  }
}

function label(value: string) {
  return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function resetCorrectionDraft() {
  restoreCorrection()
  correctionForm.date = today()
  correctionError.value = ''
  correctionSaved.value = false
}
</script>

<style scoped>
.muted {
  margin: 6px 0 0;
  color: var(--color-muted);
}

.panel {
  display: grid;
  gap: 14px;
  margin: 20px 0;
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
</style>
