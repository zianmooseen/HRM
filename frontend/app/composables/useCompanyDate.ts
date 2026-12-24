import { businessDate } from '~/utils/business-date'

export function useCompanyDate() {
  const auth = useAuthStore()
  const scope = useOrganizationScopeStore()
  const timezone = computed(() => scope.enabled
    ? scope.company?.timezone
    : auth.user?.companies?.[0]?.timezone)

  // Compute only when a new/reset form asks for today; never overwrite a user's draft.
  return { today: () => businessDate(new Date(), timezone.value) }
}
