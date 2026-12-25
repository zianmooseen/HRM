import type { ApiSuccess } from '../../../shared/types/api'
import { apiRequestHeaders, readApiResponse, readXsrfCookie } from './api-transport'
import { requiresCompanyScope, scopedApiUrl } from './organization-scope'

export function useApiClient() {
  const config = useRuntimeConfig()
  const baseURL = config.public.apiBaseUrl
  const scope = useOrganizationScopeStore()
  const incomingHeaders = import.meta.server
    ? useRequestHeaders(['cookie', 'host', 'x-forwarded-host', 'x-forwarded-proto'])
    : {}

  function serverHeaders() {
    if (!import.meta.server) {
      return {}
    }

    const host = incomingHeaders['x-forwarded-host'] || incomingHeaders.host
    const protocol = incomingHeaders['x-forwarded-proto'] || 'http'
    const origin = host ? `${protocol}://${host}` : null

    return {
      ...(incomingHeaders.cookie ? { Cookie: incomingHeaders.cookie } : {}),
      ...(origin ? { Origin: origin, Referer: `${origin}/` } : {}),
    }
  }

  async function request<T>(path: string, options: RequestInit = {}): Promise<ApiSuccess<T>> {
    if (scope.enabled && (!scope.ready || !scope.companyId) && requiresCompanyScope(path)) {
      throw { success: false, message: 'Select an available company before loading this page.' }
    }
    const token = import.meta.server ? null : readXsrfCookie(document.cookie)
    const isFormData = options.body instanceof FormData
    const { headers: optionHeaders, ...restOptions } = options
    let response: Response
    try {
      response = await fetch(url(path), {
        credentials: 'include',
        ...restOptions,
        headers: apiRequestHeaders({
          Accept: 'application/json',
          ...serverHeaders(),
          ...(!isFormData ? { 'Content-Type': 'application/json' } : {}),
          ...(token ? { 'X-XSRF-TOKEN': token } : {}),
        }, optionHeaders),
      })
    } catch (error) {
      if (error instanceof DOMException && error.name === 'AbortError') throw error
      throw { success: false, message: 'Could not reach the server. Check your connection and try again.' }
    }
    const payload = await readApiResponse<T>(response)

    if (!response.ok || !payload.success) {
      throw payload
    }

    if (scope.enabled && options.method && /^\/branches(?:\/\d+)?$/.test(path)) {
      try {
        const refresh = await request<import('../../../shared/types/organization-scope').OrganizationScopePayload>('/organization-scope')
        scope.refreshOptions(refresh.data.companies)
      } catch {
        scope.ready = false
        scope.error = 'Branch saved, but company filters could not be refreshed. Please retry.'
      }
    }

    return payload
  }

  function url(path: string) {
    return scopedApiUrl(baseURL, path, scope.enabled && scope.ready ? scope : null)
  }

  return {
    url,
    csrf: () => fetch(`${baseURL.replace(/\/api$/, '')}/sanctum/csrf-cookie`, { credentials: 'include' }),
    get: <T>(path: string) => request<T>(path),
    post: <T>(path: string, body: unknown) =>
      request<T>(path, {
        method: 'POST',
        body: body instanceof FormData ? body : JSON.stringify(body),
      }),
    put: <T>(path: string, body: unknown) =>
      request<T>(path, {
        method: 'PUT',
        body: JSON.stringify(body),
      }),
    delete: <T>(path: string) =>
      request<T>(path, {
        method: 'DELETE',
      }),
  }
}

export function apiErrorMessage(error: unknown, fallback = 'Something went wrong.') {
  if (error && typeof error === 'object' && 'errors' in error) {
    const errors = (error as { errors?: Record<string, string[]> }).errors
    const first = errors ? Object.values(errors).flat()[0] : null

    if (first) {
      return first
    }
  }

  if (error && typeof error === 'object' && 'message' in error) {
    const message = (error as { message?: string }).message

    if (message) {
      return message
    }
  }

  return fallback
}
