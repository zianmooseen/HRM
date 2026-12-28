<template>
  <div class="paged-table">
    <div ref="viewport" class="paged-table-viewport" role="region" :aria-label="label" tabindex="0">
      <slot :page-rows="pageRows" />
    </div>
    <nav v-if="lastPage > 1" class="paged-table-controls" :aria-label="$t(&quot;{0} pagination&quot;, [label])">
      <button type="button" class="secondary" :disabled="page === 1" @click="page--">{{ $t("Previous") }}</button>
      <span aria-live="polite">{{ $t("Page") }} {{ page }} {{ $t("of") }} {{ lastPage }} · {{ rows.length }} {{ $t("rows") }}</span>
      <button type="button" class="secondary" :disabled="page === lastPage" @click="page++">{{ $t("Next") }}</button>
    </nav>
  </div>
</template>

<script setup lang="ts" generic="Row">
const props = withDefaults(defineProps<{ rows: readonly Row[], label: string, paginate?: boolean, focusIndex?: number }>(), {
  paginate: true,
  focusIndex: -1,
})
const pageSize = 20
const page = ref(1)
const viewport = ref<HTMLElement | null>(null)
const lastPage = computed(() => props.paginate ? Math.max(1, Math.ceil(props.rows.length / pageSize)) : 1)
const initialPage = () => props.focusIndex < 0 ? 1 : Math.min(lastPage.value, Math.floor(props.focusIndex / pageSize) + 1)
const pageRows = computed(() => props.paginate
  ? props.rows.slice((page.value - 1) * pageSize, page.value * pageSize)
  : props.rows)

defineSlots<{ default(props: { pageRows: readonly Row[] }): unknown }>()
watch(() => [props.rows, props.focusIndex], () => { page.value = initialPage() }, { immediate: true })
watch(page, () => { viewport.value?.scrollTo({ top: 0 }) })
</script>

<style scoped>
.paged-table { min-width: 0; grid-column: auto; }
.paged-table-viewport {
  max-block-size: min(65vh, 44rem);
  overflow: auto;
  border: 1px solid var(--color-border);
  border-radius: 12px;
}
.paged-table-viewport :slotted(table) {
  display: table;
  overflow: visible;
  margin: 0;
  border: 0;
  border-radius: 0;
}
.paged-table-viewport :deep(> table > thead) { position: sticky; inset-block-start: 0; z-index: 2; }
.paged-table-controls { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 12px; margin-top: 10px; }
</style>
