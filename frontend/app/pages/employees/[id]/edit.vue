<template>
  <section class="page">
    <header>
      <h1>{{ $t("Edit employee") }}</h1>
      <button type="button" class="secondary" :disabled="saving" @click="cancel">{{ $t("Cancel") }}</button>
    </header>
    <form v-if="loaded" ref="employeeForm" class="form-grid" @submit.prevent="submit">
      <label>
        {{ $t("Employee code") }}
        <input v-bind="fieldAttributes('employee_code')" v-model="form.employee_code" required>
        <FormFieldError :id="fieldErrorId('employee_code')" :messages="fieldErrors.employee_code" />
      </label>
      <label>
        {{ $t("First name") }}
        <input v-bind="fieldAttributes('first_name')" v-model="form.first_name" required>
        <FormFieldError :id="fieldErrorId('first_name')" :messages="fieldErrors.first_name" />
      </label>
      <label>
        {{ $t("Last name") }}
        <input v-bind="fieldAttributes('last_name')" v-model="form.last_name" required>
        <FormFieldError :id="fieldErrorId('last_name')" :messages="fieldErrors.last_name" />
      </label>
      <label>
        {{ $t("Work email") }}
        <input v-bind="fieldAttributes('work_email')" v-model="form.work_email" type="email">
        <FormFieldError :id="fieldErrorId('work_email')" :messages="fieldErrors.work_email" />
      </label>
      <label>
        {{ $t("Personal email") }}
        <input v-bind="fieldAttributes('personal_email')" v-model="form.personal_email" type="email">
        <FormFieldError :id="fieldErrorId('personal_email')" :messages="fieldErrors.personal_email" />
      </label>
      <label>
        {{ $t("Phone") }}
        <input v-bind="fieldAttributes('phone')" v-model="form.phone">
        <FormFieldError :id="fieldErrorId('phone')" :messages="fieldErrors.phone" />
      </label>
      <label>
        {{ $t("Gender") }}
        <select v-bind="fieldAttributes('gender')" v-model="form.gender">
          <option value="">{{ $t("Not specified") }}</option>
          <option value="female">{{ $t("Female") }}</option>
          <option value="male">{{ $t("Male") }}</option>
          <option value="other">{{ $t("Other") }}</option>
        </select>
        <FormFieldError :id="fieldErrorId('gender')" :messages="fieldErrors.gender" />
      </label>
      <label>
        {{ $t("Date of birth") }}
        <input v-bind="fieldAttributes('date_of_birth')" v-model="form.date_of_birth" type="date">
        <FormFieldError :id="fieldErrorId('date_of_birth')" :messages="fieldErrors.date_of_birth" />
      </label>
      <label>
        {{ $t("Nationality") }}
        <input v-bind="fieldAttributes('nationality')" v-model="form.nationality">
        <FormFieldError :id="fieldErrorId('nationality')" :messages="fieldErrors.nationality" />
      </label>
      <label class="checkbox-label">
        <input v-bind="fieldAttributes('is_uae_citizen')" v-model="form.is_uae_citizen" type="checkbox">
        {{ $t("UAE citizen") }}
        <FormFieldError :id="fieldErrorId('is_uae_citizen')" :messages="fieldErrors.is_uae_citizen" />
      </label>
      <label>
        {{ $t("Skill level") }}
        <input v-bind="fieldAttributes('skill_level')" v-model="form.skill_level">
        <FormFieldError :id="fieldErrorId('skill_level')" :messages="fieldErrors.skill_level" />
      </label>
      <label class="checkbox-label">
        <input v-bind="fieldAttributes('is_skilled_worker')" v-model="form.is_skilled_worker" type="checkbox">
        {{ $t("Skilled worker") }}
        <FormFieldError :id="fieldErrorId('is_skilled_worker')" :messages="fieldErrors.is_skilled_worker" />
      </label>
      <label>
        {{ $t("Work permit type") }}
        <input v-bind="fieldAttributes('work_permit_type')" v-model="form.work_permit_type">
        <FormFieldError :id="fieldErrorId('work_permit_type')" :messages="fieldErrors.work_permit_type" />
      </label>
      <label>
        {{ $t("Work permit number") }}
        <input v-bind="fieldAttributes('work_permit_number')" v-model="form.work_permit_number">
        <FormFieldError :id="fieldErrorId('work_permit_number')" :messages="fieldErrors.work_permit_number" />
      </label>
      <label>
        {{ $t("Labor card number") }}
        <input v-bind="fieldAttributes('labor_card_number')" v-model="form.labor_card_number">
        <FormFieldError :id="fieldErrorId('labor_card_number')" :messages="fieldErrors.labor_card_number" />
      </label>
      <label>
        {{ $t("Hire date") }}
        <input v-bind="fieldAttributes('hire_date')" v-model="form.hire_date" type="date">
        <FormFieldError :id="fieldErrorId('hire_date')" :messages="fieldErrors.hire_date" />
      </label>
      <label>
        {{ $t("Probation end date") }}
        <input v-bind="fieldAttributes('probation_end_date')" v-model="form.probation_end_date" type="date">
        <FormFieldError :id="fieldErrorId('probation_end_date')" :messages="fieldErrors.probation_end_date" />
      </label>
      <label>
        {{ $t("Contract start date") }}
        <input v-bind="fieldAttributes('contract_start_date')" v-model="form.contract_start_date" type="date">
        <FormFieldError :id="fieldErrorId('contract_start_date')" :messages="fieldErrors.contract_start_date" />
      </label>
      <label>
        {{ $t("Contract end date") }}
        <input v-bind="fieldAttributes('contract_end_date')" v-model="form.contract_end_date" type="date">
        <FormFieldError :id="fieldErrorId('contract_end_date')" :messages="fieldErrors.contract_end_date" />
      </label>
      <label>
        {{ $t("Employment type") }}
        <input v-bind="fieldAttributes('employment_type')" v-model="form.employment_type">
        <FormFieldError :id="fieldErrorId('employment_type')" :messages="fieldErrors.employment_type" />
      </label>
      <label>
        {{ $t("Contract type") }}
        <input v-bind="fieldAttributes('contract_type')" v-model="form.contract_type">
        <FormFieldError :id="fieldErrorId('contract_type')" :messages="fieldErrors.contract_type" />
      </label>
      <label>
        {{ $t("Branch") }}
        <select v-bind="fieldAttributes('branch_id')" v-model="form.branch_id">
          <option :value="null">{{ $t("No branch") }}</option>
          <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
        </select>
        <FormFieldError :id="fieldErrorId('branch_id')" :messages="fieldErrors.branch_id" />
      </label>
      <label>
        {{ $t("Department") }}
        <select v-bind="fieldAttributes('department_id')" v-model="form.department_id">
          <option :value="null">{{ $t("No department") }}</option>
          <option v-for="department in departments" :key="department.id" :value="department.id">{{ department.name }}</option>
        </select>
        <FormFieldError :id="fieldErrorId('department_id')" :messages="fieldErrors.department_id" />
      </label>
      <label>
        {{ $t("Job title") }}
        <select v-bind="fieldAttributes('job_title_id')" v-model="form.job_title_id">
          <option :value="null">{{ $t("No job title") }}</option>
          <option v-for="jobTitle in jobTitles" :key="jobTitle.id" :value="jobTitle.id">{{ jobTitle.title }}</option>
        </select>
        <FormFieldError :id="fieldErrorId('job_title_id')" :messages="fieldErrors.job_title_id" />
      </label>
      <label>
        {{ $t("Search managers") }}
        <input v-model="managerSearch" type="search" maxlength="120">
      </label>
      <label>
        {{ $t("Manager") }}
        <select v-bind="fieldAttributes('manager_employee_id')" v-model="form.manager_employee_id">
          <option :value="null">{{ $t("No manager") }}</option>
          <option v-for="employee in managerCandidates" :key="employee.id" :value="employee.id">
            {{ employee.display_name }}
          </option>
        </select>
        <FormFieldError :id="fieldErrorId('manager_employee_id')" :messages="fieldErrors.manager_employee_id" />
      </label>
      <p v-if="managerLoading" role="status">{{ $t("Loading managers…") }}</p>
      <p v-else-if="managerError" class="error" role="status">{{ $t(managerError) }}</p>
      <p v-else-if="!managerCandidates.length && managerSearch" role="status">{{ $t("No managers found.") }}</p>
      <label>
        {{ $t("Status") }}
        <select v-bind="fieldAttributes('status')" v-model="form.status">
          <option value="draft">{{ $t("Draft") }}</option>
          <option value="onboarding">{{ $t("Onboarding") }}</option>
          <option value="active">{{ $t("Active") }}</option>
          <option value="on_leave">{{ $t("On leave") }}</option>
          <option value="suspended">{{ $t("Suspended") }}</option>
          <option value="terminated">{{ $t("Terminated") }}</option>
          <option value="archived">{{ $t("Archived") }}</option>
        </select>
        <FormFieldError :id="fieldErrorId('status')" :messages="fieldErrors.status" />
      </label>
      <label v-if="auth.canManageCompensation(form)">
        {{ $t("Basic salary") }}
        <input v-bind="fieldAttributes('basic_salary')" v-model.number="form.basic_salary" type="number" min="0" step="0.01" max="9999999999.99">
        <FormFieldError :id="fieldErrorId('basic_salary')" :messages="fieldErrors.basic_salary" />
      </label>
      <label v-if="auth.canManageCompensation(form)">
        {{ $t("Monthly package estimate") }}
        <input v-bind="fieldAttributes('monthly_salary')" v-model.number="form.monthly_salary" type="number" min="0" step="0.01" max="9999999999.99">
        <FormFieldError :id="fieldErrorId('monthly_salary')" :messages="fieldErrors.monthly_salary" />
      </label>
      <label>
        {{ $t("Bank name") }}
        <input v-bind="fieldAttributes('bank_name')" v-model="form.bank_name">
        <FormFieldError :id="fieldErrorId('bank_name')" :messages="fieldErrors.bank_name" />
      </label>
      <label>
        {{ $t("UAE IBAN") }}
        <input
          v-bind="fieldAttributes('bank_iban', 'bank-iban-help')"
          v-model="form.bank_iban"
          maxlength="34"
          :placeholder="$t('AE07 0331 2345 6789 0123 456')"
          @blur="normalizeIban"
        >
        <small id="bank-iban-help" class="field-hint">
          {{ $t("23 characters starting with AE. Copy the exact IBAN from the bank statement or banking app.") }}
        </small>
        <FormFieldError :id="fieldErrorId('bank_iban')" :messages="fieldErrors.bank_iban" />
      </label>
      <label>
        {{ $t("Bank routing code") }}
        <input v-bind="fieldAttributes('bank_routing_code')" v-model="form.bank_routing_code">
        <FormFieldError :id="fieldErrorId('bank_routing_code')" :messages="fieldErrors.bank_routing_code" />
      </label>
      <label>
        {{ $t("WPS person ID") }}
        <input v-bind="fieldAttributes('wps_person_id')" v-model="form.wps_person_id">
        <FormFieldError :id="fieldErrorId('wps_person_id')" :messages="fieldErrors.wps_person_id" />
      </label>
      <p v-if="error" class="error" role="alert">{{ $t(error) }}</p>
      <button v-if="conflict" type="button" :disabled="saving" @click="reloadLatest">{{ $t("Reload latest information") }}</button>
      <details v-if="conflictDraft">
        <summary>{{ $t("Your unsaved draft") }}</summary>
        <textarea :value="conflictDraft" readonly :aria-label="$t('Your unsaved draft')" />
      </details>
      <div class="button-row">
        <button type="submit" :disabled="saving || conflict">{{ saving ? $t("Saving...") : $t("Save employee") }}</button>
        <button type="button" class="secondary" :disabled="saving" @click="cancel">{{ $t("Cancel") }}</button>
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
