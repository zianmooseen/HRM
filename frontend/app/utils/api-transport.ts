import type { ApiResponse } from '../../../shared/types/api'

export function readXsrfCookie(cookie: string): string | null {
  const value = cookie.split(';').map(part => part.trim()).find(part => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length)
  try {
    return value ? decodeURIComponent(value) : null
  } catch {
    return null
  }
}

export function apiRequestHeaders(defaults: HeadersInit, overrides?: HeadersInit): Headers {
  const headers = new Headers(defaults)
  if (overrides) new Headers(overrides).forEach((value, key) => headers.set(key, value))
  return headers
}

export async function readApiResponse<T>(response: Response): Promise<ApiResponse<T>> {
  if (response.status === 204) {
    return { success: true, message: '', data: undefined as T }
  }

  const contentType = response.headers.get('content-type')?.toLowerCase() ?? ''
  if (/[/+]json(?:\s*;|$)/.test(contentType)) {
    try {
      const value: unknown = await response.json()
      if (value && typeof value === 'object' && 'success' in value && typeof value.success === 'boolean'
        && 'message' in value && typeof value.message === 'string') {
        return value as ApiResponse<T>
      }
    } catch {
      // The gateway can return a truncated JSON response.
    }
  }

  const messages: Record<number, string> = {
    401: 'Sign in to continue.',
    403: 'You are not authorized to perform this action.',
    419: 'Your session expired. Refresh the page and try again.',
    429: 'Too many requests. Try again shortly.',
    503: 'The service is temporarily unavailable.',
  }
  return { success: false, message: messages[response.status] ?? `Unexpected response (${response.status}).` }
}
