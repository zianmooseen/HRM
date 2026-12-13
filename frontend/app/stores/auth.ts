import type { AuthPayload, AuthUser, OrganizationSelectionPayload } from '../../../shared/types/api'

export const useAuthStore = defineStore('auth', () => {
  const user = ref<AuthUser | null>(null)
  const loaded = ref(false)
  const api = useApiClient()

  async function fetchCurrentUser() {
    try {
      const response = await api.get<AuthPayload>('/me')
      user.value = response.data.user
    } catch {
      user.value = null
    } finally {
      loaded.value = true
    }
  }

  async function login(login: string, password: string, organizationId?: string) {
    // Feature flow step 1: request Sanctum CSRF cookie before posting credentials.
    await api.csrf()

    // Feature flow step 2: credentials are exchanged for a secure cookie-backed session.
    const response = await api.post<AuthPayload | OrganizationSelectionPayload>('/login', { login, password, organization_id: organizationId || null })
    if ('organization_options' in response.data) return response.data.organization_options
    useOrganizationScopeStore().reset()
    user.value = response.data.user
    loaded.value = true
    return null
  }

  async function logout() {
    try {
      // Feature flow step 1: ask Laravel to invalidate the cookie-backed session.
      await api.post('/logout', {})
    } finally {
      // Feature flow step 2: clear the client state even if the session already expired server-side.
      user.value = null
      loaded.value = true
      useOrganizationScopeStore().reset()
    }
  }

  function hasPermission(permission: string) {
    return Boolean(user.value?.permissions.includes(permission as never))
  }

  function canManageCompensation(employee: { company_id?: number | null, branch_id?: number | null, department_id?: number | null }) {
    if (!hasPermission('payroll.run')) return false
    const companyId = employee.company_id ?? useOrganizationScopeStore().companyId
    return Boolean(user.value?.compensation_scopes?.some((grant) => {
      if (grant.scope === 'global') return true
      if (companyId && Number(grant.company_id) !== Number(companyId)) return false
      if (grant.scope === 'company') return true
      if (grant.scope === 'branch') return Boolean(grant.branch_id && Number(grant.branch_id) === Number(employee.branch_id))
      if (grant.scope === 'department') return Boolean(grant.department_id && Number(grant.department_id) === Number(employee.department_id))
      return false
    }))
  }

  function hasRole(role: string) {
    return Boolean(user.value?.roles.includes(role as never))
  }

  return { user, loaded, fetchCurrentUser, login, logout, hasPermission, canManageCompensation, hasRole }
})
