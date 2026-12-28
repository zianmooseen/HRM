<template>
  <section class="page">
    <header>
      <div>
        <h1>{{ $t("Onboarding") }}</h1>
        <p class="muted">{{ $t("Create reusable onboarding templates and track employee onboarding progress.") }}</p>
      </div>
    </header>

    <section v-if="auth.hasPermission('employees.update')" class="template-builder">
      <h2>{{ $t("New template") }}</h2>
      <ActionFormPanel v-model:open="forms.template" :action-label="$t('Create onboarding template')" :busy="savingTemplate" @create="resetTemplateDraft" @cancel="resetTemplateDraft">
        <form class="form-grid" @submit.prevent="createTemplate">
          <label>
            {{ $t("Name") }}
            <input v-model="templateForm.name" required>
          </label>
          <label>
            {{ $t("Employment type") }}
            <input v-model="templateForm.employment_type" :placeholder="$t('Optional')">
          </label>
          <label class="full">
            {{ $t("Description") }}
            <textarea v-model="templateForm.description" rows="2" />
          </label>
          <label class="checkbox-label">
            <span>{{ $t("Default template") }}</span>
            <input v-model="templateForm.is_default" type="checkbox">
          </label>

          <section class="full task-editor">
            <header>
              <h3>{{ $t("Tasks") }}</h3>
              <button type="button" class="secondary" @click="addTask">{{ $t("Add task") }}</button>
            </header>
            <div v-for="(task, index) in templateForm.tasks" :key="index" class="task-row">
              <label>
                {{ $t("Title") }}
                <input v-model="task.title" required>
              </label>
              <label>
                {{ $t("Type") }}
                <select v-model="task.task_type" required>
                  <option value="document_upload">{{ $t("Document upload") }}</option>
                  <option value="hr_review">{{ $t("HR review") }}</option>
                  <option value="payroll_setup">{{ $t("Payroll setup") }}</option>
                  <option value="account_creation">{{ $t("Account creation") }}</option>
                  <option value="policy_acknowledgement">{{ $t("Policy acknowledgement") }}</option>
                  <option value="asset_assignment">{{ $t("Asset assignment") }}</option>
                  <option value="training">{{ $t("Training") }}</option>
                  <option value="custom">{{ $t("Custom") }}</option>
                </select>
              </label>
              <label class="task-due-label">
                {{ $t("Due days") }}
                <input v-model.number="task.due_days_after_start" type="number" min="0">
              </label>
              <label class="checkbox-label task-required-label">
                <span>{{ $t("Required") }}</span>
                <input v-model="task.required" type="checkbox">
              </label>
              <button v-if="templateForm.tasks.length > 1" type="button" class="danger" @click="removeTask(index)">
                {{ $t("Remove") }}
              </button>
            </div>
          </section>

          <p v-if="templateError" class="error">{{ $t(templateError) }}</p>
          <button type="submit" :disabled="savingTemplate">{{ savingTemplate ? $t("Creating...") : $t("Create template") }}</button>
        </form>
      </ActionFormPanel>
    </section>

    <section>
      <h2>{{ $t("Templates") }}</h2>
      <p v-if="templatesLoading">{{ $t("Loading templates...") }}</p>
      <p v-else-if="templates.length === 0" class="muted">{{ $t("No onboarding templates yet.") }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredTemplates" :label="$t('Onboarding templates')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Name") }}</th>
            <th>{{ $t("Tasks") }}</th>
            <th>{{ $t("Status") }}</th>
            <th>{{ $t("Default") }}</th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="templateColumnFilters.name" :label="$t('Filter template name')" /></th>
            <th><TableColumnFilter v-model="templateColumnFilters.tasks" :label="$t('Filter template task count')" /></th>
            <th><TableColumnFilter v-model="templateColumnFilters.status" :label="$t('Filter template status')" /></th>
            <th><TableColumnFilter v-model="templateColumnFilters.default" :label="$t('Filter default template')" /></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="template in pageRows" :key="template.id">
            <td>{{ template.name }}</td>
            <td>{{ template.tasks?.length || 0 }}</td>
            <td>{{ $t(label(template.status)) }}</td>
            <td>{{ template.is_default ? $t("Yes") : $t("No") }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>

    <section>
      <h2>{{ $t("Active cases") }}</h2>
      <p v-if="casesLoading">{{ $t("Loading onboarding cases...") }}</p>
      <p v-else-if="cases.length === 0" class="muted">{{ $t("No onboarding cases yet.") }}</p>
      <PagedTable v-else v-slot="{ pageRows }" :rows="filteredCases" :label="$t('Onboarding cases')">
        <table>
        <thead>
          <tr>
            <th>{{ $t("Employee") }}</th>
            <th>{{ $t("Template") }}</th>
            <th>{{ $t("Status") }}</th>
            <th>{{ $t("Progress") }}</th>
          </tr>
          <tr class="column-filter-row">
            <th><TableColumnFilter v-model="caseColumnFilters.employee" :label="$t('Filter onboarding employee')" /></th>
            <th><TableColumnFilter v-model="caseColumnFilters.template" :label="$t('Filter onboarding template')" /></th>
            <th><TableColumnFilter v-model="caseColumnFilters.status" :label="$t('Filter onboarding status')" /></th>
            <th><TableColumnFilter v-model="caseColumnFilters.progress" :label="$t('Filter onboarding progress')" /></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="onboardingCase in pageRows" :key="onboardingCase.id">
            <td>
              <NuxtLink :to="`/employees/${onboardingCase.employee_id}`">
                {{ onboardingCase.employee?.display_name || $t("Employee #{0}", [onboardingCase.employee_id]) }}
              </NuxtLink>
            </td>
            <td>{{ onboardingCase.template?.name || '-' }}</td>
            <td>{{ $t(label(onboardingCase.status)) }}</td>
            <td>{{ onboardingCase.progress?.completed_tasks || 0 }} / {{ onboardingCase.progress?.total_tasks || 0 }}</td>
          </tr>
        </tbody>
      </table>
      </PagedTable>
    </section>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })

interface OnboardingTemplate {
  id: number
  name: string
  status: string
  is_default: boolean
  tasks?: Array<{ id: number }>
}

interface OnboardingCase {
  id: number
  employee_id: number
  status: string
  progress: { total_tasks: number, completed_tasks: number, percent: number } | null
  employee?: { display_name: string } | null
  template?: { name: string } | null
}

interface TemplateTaskForm {
  title: string
  task_type: string
  due_days_after_start: number | null
  required: boolean
}

const auth = useAuthStore()
const api = useApiClient()
const forms = reactive<Record<string, boolean>>({})
const templates = ref<OnboardingTemplate[]>([])
const cases = ref<OnboardingCase[]>([])
const { filters: templateColumnFilters, filteredRows: filteredTemplates } = useTableColumnFilters(
  templates,
  [
    { key: 'name', value: template => template.name },
    { key: 'tasks', value: template => template.tasks?.length || 0 },
    { key: 'status', value: template => label(template.status) },
    { key: 'default', value: template => template.is_default ? 'Yes' : 'No' },
  ],
)
const { filters: caseColumnFilters, filteredRows: filteredCases } = useTableColumnFilters(
  cases,
  [
    { key: 'employee', value: onboardingCase => onboardingCase.employee?.display_name || `Employee #${onboardingCase.employee_id}` },
    { key: 'template', value: onboardingCase => onboardingCase.template?.name },
    { key: 'status', value: onboardingCase => label(onboardingCase.status) },
    { key: 'progress', value: onboardingCase => `${onboardingCase.progress?.completed_tasks || 0} / ${onboardingCase.progress?.total_tasks || 0}` },
  ],
)
const templatesLoading = ref(true)
const casesLoading = ref(true)
const savingTemplate = ref(false)
const templateError = ref('')
const templateForm = reactive({
  name: '',
  description: '',
  employment_type: '',
  is_default: false,
  tasks: [
    { title: 'Upload required documents', task_type: 'document_upload', due_days_after_start: 2, required: true },
    { title: 'HR profile review', task_type: 'hr_review', due_days_after_start: 3, required: true },
    { title: 'Payroll setup', task_type: 'payroll_setup', due_days_after_start: 5, required: true },
  ] as TemplateTaskForm[],
})

const restoreTemplate = createFormReset(templateForm)

onMounted(async () => {
  await Promise.all([loadTemplates(), loadCases()])
})

async function loadTemplates() {
  templatesLoading.value = true
  try {
    const response = await api.get<{ onboarding_templates: OnboardingTemplate[] }>('/onboarding-templates')
    templates.value = response.data.onboarding_templates
  } finally {
    templatesLoading.value = false
  }
}

async function loadCases() {
  casesLoading.value = true
  try {
    const response = await api.get<{ onboarding_cases: OnboardingCase[] }>('/onboarding-cases')
    cases.value = response.data.onboarding_cases
  } finally {
    casesLoading.value = false
  }
}

async function createTemplate() {
  savingTemplate.value = true
  templateError.value = ''

  try {
    await api.post('/onboarding-templates', {
      name: templateForm.name,
      description: templateForm.description || null,
      employment_type: templateForm.employment_type || null,
      is_default: templateForm.is_default,
      tasks: templateForm.tasks.map((task, index) => ({
        ...task,
        sort_order: index,
      })),
    })
    templateForm.name = ''
    templateForm.description = ''
    templateForm.employment_type = ''
    templateForm.is_default = false
    await loadTemplates()
    forms.template = false
  } catch (err) {
    templateError.value = apiErrorMessage(err, 'Unable to create onboarding template.')
  } finally {
    savingTemplate.value = false
  }
}

function addTask() {
  templateForm.tasks.push({ title: '', task_type: 'custom', due_days_after_start: null, required: true })
}

function removeTask(index: number) {
  templateForm.tasks.splice(index, 1)
}

function label(value: string) {
  return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
}

function resetTemplateDraft() {
  restoreTemplate()
  templateError.value = ''
}
</script>

<style scoped>
.template-builder,
.task-editor {
  display: grid;
  gap: 14px;
}

.template-builder h2,
.task-editor h3 {
  margin: 0;
}

.task-row {
  display: grid;
  grid-template-columns: minmax(220px, 1.35fr) minmax(190px, 1fr) 140px 124px auto;
  column-gap: 16px;
  row-gap: 12px;
  align-items: end;
}

.task-row > label {
  min-width: 0;
}

.task-row > label:not(.task-required-label) input,
.task-row > label:not(.task-required-label) select {
  box-sizing: border-box;
  width: 100%;
}

.task-due-label {
  width: 140px;
}

.task-required-label {
  align-self: end;
  box-sizing: border-box;
  width: 124px;
  min-height: 40px;
  justify-content: flex-start;
  white-space: nowrap;
}

.task-required-label input[type="checkbox"] {
  flex: 0 0 auto;
  width: 16px;
  height: 16px;
}

.task-row .danger {
  min-width: 96px;
  justify-self: end;
}

@media (max-width: 900px) {
  .task-row {
    grid-template-columns: 1fr;
  }
}
</style>
