import arabic from '../locales/ar.json'

export type InterfaceLanguage = 'en' | 'ar'
const messages: Readonly<Record<string, string>> = arabic
const normalizedMessages = new Map(
  Object.entries(messages).map(([message, translation]) => [message.toLowerCase(), translation]),
)

export function useInterfaceLanguage() {
  const preference = useCookie<InterfaceLanguage>('hrm_language', {
    default: () => 'en',
    maxAge: 60 * 60 * 24 * 365,
    path: '/',
    sameSite: 'lax',
  })
  const language = useState<InterfaceLanguage>('interface-language', () => preference.value === 'ar' ? 'ar' : 'en')
  const direction = computed(() => language.value === 'ar' ? 'rtl' : 'ltr')

  function setLanguage(value: InterfaceLanguage) {
    language.value = value
    preference.value = value
  }

  function t(message: string | null | undefined, values: readonly unknown[] = []): string {
    if (!message) return ''

    const translation = language.value === 'ar'
      ? (Object.hasOwn(messages, message) ? messages[message] : normalizedMessages.get(message.toLowerCase().replaceAll('_', ' '))) ?? message
      : message
    return values.length
      ? translation.replace(/\{(\d+)\}/g, (placeholder, index: string) => String(values[Number(index)] ?? placeholder))
      : translation
  }

  return { language: readonly(language), direction, setLanguage, t }
}
