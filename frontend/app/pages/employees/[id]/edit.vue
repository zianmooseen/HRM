<template>
  <section class="page">
    <header>
      <h1>Edit employee</h1>
      <button type="button" class="secondary" :disabled="saving" @click="cancel">Cancel</button>
    </header>
    <form v-if="loaded" ref="employeeForm" class="form-grid" @submit.prevent="submit">
      <label>
        Employee code
        <input v-bind="fieldAttributes('employee_code')" v-model="form.employee_code" required>
        <FormFieldError :id="fieldErrorId('employee_code')" :messages="fieldErrors.employee_code" />
      </label>
      <label>
        First name
        <input v-bind="fieldAttributes('first_name')" v-model="form.first_name" required>
        <FormFieldError :id="fieldErrorId('first_name')" :messages="fieldErrors.first_name" />
      </label>
      <label>
        Last name
        <input v-bind="fieldAttributes('last_name')" v-model="form.last_name" required>
        <FormFieldError :id="fieldErrorId('last_name')" :messages="fieldErrors.last_name" />
      </label>
      <label>
        Work email
        <input v-bind="fieldAttributes('work_email')" v-model="form.work_email" type="email">
        <FormFieldError :id="fieldErrorId('work_email')" :messages="fieldErrors.work_email" />
      </label>
      <label>
        Personal email
        <input v-bind="fieldAttributes('personal_email')" v-model="form.personal_email" type="email">
        <FormFieldError :id="fieldErrorId('personal_email')" :messages="fieldErrors.personal_email" />
      </label>
      <label>
        Phone
        <input v-bind="fieldAttributes('phone')" v-model="form.phone">
        <FormFieldError :id="fieldErrorId('phone')" :messages="fieldErrors.phone" />
      </label>
      <label>
        Gender
        <select v-bind="fieldAttributes('gender')" v-model="form.gender">
          <option value="">Not specified</option>
          <option value="female">Female</option>
          <option value="male">Male</option>
          <option value="other">Other</option>
        </select>
        <FormFieldError :id="fieldErrorId('gender')" :messages="fieldErrors.gender" />
      </label>
      <label>
        Date of birth
        <input v-bind="fieldAttributes('date_of_birth')" v-model="form.date_of_birth" type="date">
        <FormFieldError :id="fieldErrorId('date_of_birth')" :messages="fieldErrors.date_of_birth" />
      </label>
      <label>
        Nationality
        <input v-bind="fieldAttributes('nationality')" v-model="form.nationality">
        <FormFieldError :id="fieldErrorId('nationality')" :messages="fieldErrors.nationality" />
      </label>
      <label class="checkbox-label">
        <input v-bind="fieldAttributes('is_uae_citizen')" v-model="form.is_uae_citizen" type="checkbox">
        UAE citizen
        <FormFieldError :id="fieldErrorId('is_uae_citizen')" :messages="fieldErrors.is_uae_citizen" />
      </label>
      <label>
        Skill level
        <input v-bind="fieldAttributes('skill_level')" v-model="form.skill_level">
        <FormFieldError :id="fieldErrorId('skill_level')" :messages="fieldErrors.skill_level" />
      </label>
      <label class="checkbox-label">
        <input v-bind="fieldAttributes('is_skilled_worker')" v-model="form.is_skilled_worker" type="checkbox">
        Skilled worker
        <FormFieldError :id="fieldErrorId('is_skilled_worker')" :messages="fieldErrors.is_skilled_worker" />
      </label>
      <label>
        Work permit type
        <input v-bind="fieldAttributes('work_permit_type')" v-model="form.work_permit_type">
        <FormFieldError :id="fieldErrorId('work_permit_type')" :messages="fieldErrors.work_permit_type" />
      </label>
      <label>
        Work permit number
        <input v-bind="fieldAttributes('work_permit_number')" v-model="form.work_permit_number">
        <FormFieldError :id="fieldErrorId('work_permit_number')" :messages="fieldErrors.work_permit_number" />
      </label>
      <label>
        Labor card number
        <input v-bind="fieldAttributes('labor_card_number')" v-model="form.labor_card_number">
        <FormFieldError :id="fieldErrorId('labor_card_number')" :messages="fieldErrors.labor_card_number" />
      </label>
      <label>
        Hire date
        <input v-bind="fieldAttributes('hire_date')" v-model="form.hire_date" type="date">
        <FormFieldError :id="fieldErrorId('hire_date')" :messages="fieldErrors.hire_date" />
      </label>
      <label>
        Probation end date
        <input v-bind="fieldAttributes('probation_end_date')" v-model="form.probation_end_date" type="date">
        <FormFieldError :id="fieldErrorId('probation_end_date')" :messages="fieldErrors.probation_end_date" />
      </label>
      <label>
        Contract start date
        <input v-bind="fieldAttributes('contract_start_date')" v-model="form.contract_start_date" type="date">
        <FormFieldError :id="fieldErrorId('contract_start_date')" :messages="fieldErrors.contract_start_date" />
      </label>
      <label>
        Contract end date
        <input v-bind="fieldAttributes('contract_end_date')" v-model="form.contract_end_date" type="date">
        <FormFieldError :id="fieldErrorId('contract_end_date')" :messages="fieldErrors.contract_end_date" />
      </label>
      <label>
        Employment type
        <input v-bind="fieldAttributes('employment_type')" v-model="form.employment_type">
        <FormFieldError :id="fieldErrorId('employment_type')" :messages="fieldErrors.employment_type" />
      </label>
      <label>
        Contract type
        <input v-bind="fieldAttributes('contract_type')" v-model="form.contract_type">
        <FormFieldError :id="fieldErrorId('contract_type')" :messages="fieldErrors.contract_type" />
      </label>
      <label>
        Branch
        <select v-bind="fieldAttributes('branch_id')" v-model="form.branch_id">
          <option :value="null">No branch</option>
          <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
        </select>
        <FormFieldError :id="fieldErrorId('branch_id')" :messages="fieldErrors.branch_id" />
      </label>
      <label>
        Department
        <select v-bind="fieldAttributes('department_id')" v-model="form.department_id">
          <option :value="null">No department</option>
          <option v-for="department in departments" :key="department.id" :value="department.id">{{ department.name }}</option>
        </select>
        <FormFieldError :id="fieldErrorId('department_id')" :messages="fieldErrors.department_id" />
      </label>
      <label>
        Job title
        <select v-bind="fieldAttributes('job_title_id')" v-model="form.job_title_id">
          <option :value="null">No job title</option>
          <option v-for="jobTitle in jobTitles" :key="jobTitle.id" :value="jobTitle.id">{{ jobTitle.title }}</option>
        </select>
        <FormFieldError :id="fieldErrorId('job_title_id')" :messages="fieldErrors.job_title_id" />
      </label>
      <label>
        Search managers
        <input v-model="managerSearch" type="search" maxlength="120">
      </label>
      <label>
        Manager
        <select v-bind="fieldAttributes('manager_employee_id')" v-model="form.manager_employee_id">
          <option :value="null">No manager</option>
          <option v-for="employee in managerCandidates" :key="employee.id" :value="employee.id">
            {{ employee.display_name }}
          </option>
        </select>
        <FormFieldError :id="fieldErrorId('manager_employee_id')" :messages="fieldErrors.manager_employee_id" />
      </label>
      <p v-if="managerLoading" role="status">Loading managers…</p>
      <p v-else-if="managerError" class="error" role="status">{{ managerError }}</p>
      <p v-else-if="!managerCandidates.length && managerSearch" role="status">No managers found.</p>
      <label>
        Status
        <select v-bind="fieldAttributes('status')" v-model="form.status">
          <option value="draft">Draft</option>
          <option value="onboarding">Onboarding</option>
          <option value="active">Active</option>
          <option value="on_leave">On leave</option>
          <option value="suspended">Suspended</option>
          <option value="terminated">Terminated</option>
          <option value="archived">Archived</option>
        </select>
        <FormFieldError :id="fieldErrorId('status')" :messages="fieldErrors.status" />
      </label>
      <label v-if="auth.canManageCompensation(form)">
        Basic salary
        <input v-bind="fieldAttributes('basic_salary')" v-model.number="form.basic_salary" type="number" min="0" step="0.01" max="9999999999.99">
        <FormFieldError :id="fieldErrorId('basic_salary')" :messages="fieldErrors.basic_salary" />
      </label>
      <label v-if="auth.canManageCompensation(form)">
        Monthly package estimate
        <input v-bind="fieldAttributes('monthly_salary')" v-model.number="form.monthly_salary" type="number" min="0" step="0.01" max="9999999999.99">
        <FormFieldError :id="fieldErrorId('monthly_salary')" :messages="fieldErrors.monthly_salary" />
      </label>
      <label>
        Bank name
        <input v-bind="fieldAttributes('bank_name')" v-model="form.bank_name">
        <FormFieldError :id="fieldErrorId('bank_name')" :messages="fieldErrors.bank_name" />
      </label>
      <label>
        UAE IBAN
        <input
          v-bind="fieldAttributes('bank_iban', 'bank-iban-help')"
          v-model="form.bank_iban"
          maxlength="34"
          placeholder="AE07 0331 2345 6789 0123 456"
          @blur="normalizeIban"
        >
        <small id="bank-iban-help" class="field-hint">
          23 characters starting with AE. Copy the exact IBAN from the bank statement or banking app.
        </small>
        <FormFieldError :id="fieldErrorId('bank_iban')" :messages="fieldErrors.bank_iban" />
      </label>
      <label>
        Bank routing code
        <input v-bind="fieldAttributes('bank_routing_code')" v-model="form.bank_routing_code">
        <FormFieldError :id="fieldErrorId('bank_routing_code')" :messages="fieldErrors.bank_routing_code" />
      </label>
      <label>
        WPS person ID
        <input v-bind="fieldAttributes('wps_person_id')" v-model="form.wps_person_id">
        <FormFieldError :id="fieldErrorId('wps_person_id')" :messages="fieldErrors.wps_person_id" />
      </label>
      <p v-if="error" class="error" role="alert">{{ error }}</p>
      <button v-if="conflict" type="button" :disabled="saving" @click="reloadLatest">Reload latest information</button>
      <details v-if="conflictDraft">
        <summary>Your unsaved draft</summary>
        <textarea :value="conflictDraft" readonly aria-label="Your unsaved draft" />
      </details>
      <div class="button-row">
        <button type="submit" :disabled="saving || conflict">{{ saving ? 'Saving...' : 'Save employee' }}</button>
        <button type="button" class="secondary" :disabled="saving" @click="cancel">Cancel</button>
      </div>
    </form>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

const route = useRoute()
const router = useRouter()
const api = useApiClient()
const auth = useAuthStore()
const saving = ref(false)
const loaded = ref(false)
const error = ref('')
const employeeForm = ref<HTMLFormElement | null>(null)
const { fieldErrors, fieldAttributes, fieldErrorId, clearFieldErrors, showFieldErrors } = useFormErrors('employee')
const conflict = ref(false)
const conflictDraft = ref('')
const branches = ref<Array<{ id: number, name: string }>>([])
const departments = ref<Array<{ id: number, name: string }>>([])
const jobTitles = ref<Array<{ id: number, title: string }>>([])
const form = reactive<any>({})
const { search: managerSearch, options: managerCandidates, loading: managerLoading, error: managerError, remember: rememberManager } = useManagerOptions(() => form.manager_employee_id, Number(route.params.id))

function cancel() {
  if (!saving.value) return router.push(`/employees/${route.params.id}`)
}

function normalizeIban() {
  form.bank_iban = String(form.bank_iban || '').replace(/\s+/g, '').toUpperCase()
}

onMounted(async () => {
  const [employeeResponse, branchResponse, departmentResponse, jobTitleResponse] = await Promise.all([
    api.get<{ employee: any }>(`/employees/${route.params.id}`),
    api.get<{ branches: Array<{ id: number, name: string }> }>('/branches'),
    api.get<{ departments: Array<{ id: number, name: string }> }>('/departments'),
    api.get<{ job_titles: Array<{ id: number, title: string }> }>('/job-titles'),
  ])
  Object.assign(form, employeeResponse.data.employee)
  rememberManager(form.manager)
  branches.value = branchResponse.data.branches
  departments.value = departmentResponse.data.departments
  jobTitles.value = jobTitleResponse.data.job_titles
  loaded.value = true
})

async function reloadLatest() {
  saving.value = true
  try {
    const response = await api.get<{ employee: any }>(`/employees/${route.params.id}`)
    for (const key of Object.keys(form)) Reflect.deleteProperty(form, key)
    Object.assign(form, response.data.employee)
    rememberManager(form.manager)
    conflict.value = false
    clearFieldErrors()
    error.value = ''
  } catch (err) {
    error.value = apiErrorMessage(err, 'Unable to reload employee.')
  } finally { saving.value = false }
}

async function submit() {
  saving.value = true
  error.value = ''
  clearFieldErrors()
  normalizeIban()

  try {
    const payload = { ...form }
    if (!auth.canManageCompensation(form)) {
      delete payload.basic_salary
      delete payload.monthly_salary
    }
    await api.put(`/employees/${route.params.id}`, payload)
    await router.push(`/employees/${route.params.id}`)
  } catch (err) {
    if (err && typeof err === 'object' && 'code' in err && err.code === 'employee_version_conflict') {
      conflict.value = true
      conflictDraft.value = JSON.stringify(form, null, 2)
    }
    error.value = apiErrorMessage(err, 'Unable to save employee. ')
    await showFieldErrors(err, employeeForm.value)
  } finally {
    saving.value = false
  }
}
</script>
