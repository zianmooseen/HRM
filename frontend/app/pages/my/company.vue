<template>
  <section class="page">
    <h1>{{ $t("My Company") }}</h1>
    <p v-if="loading" role="status">{{ $t("Loading company details…") }}</p>
    <p v-else-if="error" class="error" role="alert">{{ error }}</p>
    <template v-else-if="company">
      <dl class="detail-list">
        <dt>{{ $t("Company") }}</dt><dd>{{ company.name }}</dd>
        <dt>{{ $t("Legal name") }}</dt><dd>{{ company.legal_name || $t("Not recorded") }}</dd>
        <dt>{{ $t("Country") }}</dt><dd>{{ company.country }}</dd>
        <dt>{{ $t("Emirate") }}</dt><dd>{{ company.emirate || $t("Not recorded") }}</dd>
        <dt>{{ $t("Time zone") }}</dt><dd>{{ company.timezone }}</dd>
        <dt>{{ $t("Currency") }}</dt><dd>{{ company.default_currency }}</dd>
      </dl>
      <h2>{{ $t("My branch") }}</h2>
      <dl v-if="company.branch" class="detail-list">
        <dt>{{ $t("Branch") }}</dt><dd>{{ company.branch.name }}</dd>
        <dt>{{ $t("Address") }}</dt><dd>{{ [company.branch.address_line_1, company.branch.address_line_2, company.branch.city].filter(Boolean).join(', ') || $t("Not recorded") }}</dd>
        <dt>{{ $t("Office telephone") }}</dt><dd>{{ company.branch.phone || $t("Not recorded") }}</dd>
        <dt>{{ $t("Office email") }}</dt><dd>{{ company.branch.email || $t("Not recorded") }}</dd>
      </dl>
      <p v-else>{{ $t("No branch has been assigned.") }}</p>
    </template>
  </section>
</template>
<script setup lang="ts">
import type { SelfCompany } from '../../../../shared/types/self-service'
definePageMeta({ middleware: ['auth'] })
const api = useApiClient()
const company = ref<SelfCompany | null>(null)
const loading = ref(true)
const error = ref('')
onMounted(async () => {
  try { company.value = (await api.get<{ company: SelfCompany }>('/self/company')).data.company }
  catch (err) { error.value = apiErrorMessage(err, 'Unable to load your company.') }
  finally { loading.value = false }
})
</script>
