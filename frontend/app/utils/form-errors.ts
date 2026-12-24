export type FormFieldErrors = Record<string, string[]>

/** Keep the backend's field mapping rather than flattening it into one message. */
export function validationFieldErrors(cause: unknown): FormFieldErrors {
  if (!cause || typeof cause !== 'object' || !('errors' in cause)) return {}
  const errors = cause.errors
  if (!errors || typeof errors !== 'object' || Array.isArray(errors)) return {}

  return Object.fromEntries(Object.entries(errors).flatMap(([field, value]) => {
    if (!Array.isArray(value)) return []
    const messages = value.filter((message): message is string => typeof message === 'string' && !!message.trim())
    return messages.length ? [[field, messages]] : []
  }))
}

export function formFieldErrorId(prefix: string, field: string) {
  return `${prefix}-${field}-error`
}

export function formFieldAttributes(prefix: string, field: string, messages?: string[], hint?: string) {
  const invalid = !!messages?.length
  const describedBy = [...new Set([
    ...(hint?.split(/\s+/).filter(Boolean) || []),
    ...(invalid ? [formFieldErrorId(prefix, field)] : []),
  ])].join(' ')

  return {
    id: `${prefix}-${field}`,
    'aria-invalid': invalid ? 'true' as const : undefined,
    'aria-describedby': describedBy || undefined,
  }
}
