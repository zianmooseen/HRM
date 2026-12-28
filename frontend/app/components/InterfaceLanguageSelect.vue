<template>
  <label class="interface-language">
    <span>{{ t('Language') }}</span>
    <select :value="language" :aria-label="t('Language')" :disabled="!ready" @change="changeLanguage">
      <option value="en" lang="en" dir="ltr">English</option>
      <option value="ar" lang="ar" dir="rtl">العربية</option>
    </select>
  </label>
</template>

<script setup lang="ts">
const emit = defineEmits<{ selected: [] }>()
const { language, setLanguage, t } = useInterfaceLanguage()
const ready = ref(false)
onMounted(() => { ready.value = true })

function changeLanguage(event: Event) {
  const value = (event.target as HTMLSelectElement).value
  if (value !== 'en' && value !== 'ar') return

  setLanguage(value)
  emit('selected')
}
</script>

<style scoped>
.interface-language { display: grid; gap: 6px; font-weight: 600; }
.interface-language select {
  color: var(--color-text);
  background: white;
  border: 1px solid var(--color-input-border);
  border-radius: 8px;
  padding: 8px 12px;
  min-height: 40px;
  font: inherit;
}
</style>
