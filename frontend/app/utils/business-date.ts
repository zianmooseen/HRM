export function businessDate(instant: Date, timezone?: string | null): string {
  const options: Intl.DateTimeFormatOptions = {
    timeZone: timezone || 'Asia/Dubai',
    calendar: 'gregory',
    numberingSystem: 'latn',
    year: 'numeric', month: '2-digit', day: '2-digit',
  }
  let formatter: Intl.DateTimeFormat
  try {
    formatter = new Intl.DateTimeFormat('en', options)
  } catch (error) {
    if (!(error instanceof RangeError)) throw error
    // Legacy invalid settings use the platform's UAE default, never the browser timezone.
    formatter = new Intl.DateTimeFormat('en', { ...options, timeZone: 'Asia/Dubai' })
  }
  const parts = formatter.formatToParts(instant)
  const value = (type: Intl.DateTimeFormatPartTypes) => parts.find(part => part.type === type)!.value
  return `${value('year')}-${value('month')}-${value('day')}`
}
