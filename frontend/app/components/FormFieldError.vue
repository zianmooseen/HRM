<template>
  <span v-if="messages?.length" :id="id" class="field-error">
    <span v-for="(message, index) in messages" :key="index">{{ $t(message) }}</span>
  </span>
</template>

<script setup lang="ts">
defineProps<{ id: string, messages?: string[] }>()
</script>

<style scoped>
.field-error {
  color: #9f1d35;
  font-size: 0.85rem;
  font-weight: 400;
  line-height: 1.4;
}

.field-error > span {
  display: block;
}
</style>
