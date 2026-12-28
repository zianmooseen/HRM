<template>
  <section class="page">
    <h1>{{ $t("Platform settings") }}</h1>
    <p>{{ $t("Platform-wide settings will be implemented after tenant company setup is complete.") }}</p>
  </section>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth'] })
</script>
