import { formFieldAttributes, formFieldErrorId, validationFieldErrors, type FormFieldErrors } from '~/utils/form-errors'

export function useFormErrors(prefix: string) {
  const fieldErrors = ref<FormFieldErrors>({})

  function clearFieldErrors() {
    fieldErrors.value = {}
  }

  async function showFieldErrors(cause: unknown, form: HTMLFormElement | null) {
    fieldErrors.value = validationFieldErrors(cause)
    // Render the referenced messages before moving keyboard/screen-reader focus.
    await nextTick()
    form?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }

  return {
    fieldErrors,
    clearFieldErrors,
    showFieldErrors,
    fieldErrorId: (field: string) => formFieldErrorId(prefix, field),
    fieldAttributes: (field: string, hint?: string) => formFieldAttributes(prefix, field, fieldErrors.value[field], hint),
  }
}
