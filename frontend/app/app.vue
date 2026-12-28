<template>
  <NuxtLayout>
    <NuxtPage :key="scope.key" />
  </NuxtLayout>
</template>

<script setup lang="ts">
const scope = useOrganizationScopeStore()
const { language, direction } = useInterfaceLanguage()
useHead(() => ({ htmlAttrs: { lang: language.value, dir: direction.value } }))
</script>
