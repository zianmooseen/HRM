interface ManagerOption {
  id: number
  display_name: string
}

export function useManagerOptions(selectedId: () => number | null | undefined, employeeId?: number) {
  const api = useApiClient()
  const search = ref('')
  const results = ref<ManagerOption[]>([])
  const selected = ref<ManagerOption | null>(null)
  const loading = ref(false)
  const error = ref('')
  let sequence = 0
  let debounce: ReturnType<typeof setTimeout> | undefined

  const options = computed(() => {
    const current = selected.value
    if (!current || current.id !== selectedId() || results.value.some(option => option.id === current.id)) return results.value
    return [current, ...results.value]
  })

  function remember(option?: ManagerOption | null) {
    if (option) selected.value = option
  }

  async function load() {
    const request = ++sequence
    loading.value = true
    error.value = ''
    try {
      const query = new URLSearchParams({ search: search.value.trim() })
      if (employeeId) query.set('manager_for', String(employeeId))
      const response = await api.get<{ employees: ManagerOption[] }>(`/employees/lookup?${query}`)
      if (request === sequence) results.value = response.data.employees
    } catch (failure) {
      if (request === sequence) error.value = apiErrorMessage(failure, 'Unable to load managers.')
    } finally {
      if (request === sequence) loading.value = false
    }
  }

  watch(selectedId, id => remember(results.value.find(option => option.id === id)))
  watch(search, () => {
    clearTimeout(debounce)
    sequence++
    debounce = setTimeout(() => void load(), 250)
  })
  onMounted(load)
  onUnmounted(() => {
    clearTimeout(debounce)
    sequence++
  })

  return { search, options, loading, error, remember }
}
