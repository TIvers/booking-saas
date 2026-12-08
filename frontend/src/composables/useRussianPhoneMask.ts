import { nextTick, type Ref } from 'vue'

export function formatRussianPhone(value: string): string {
  const digits = value.replace(/\D/g, '')
  if (!digits) return ''

  const normalized = digits.startsWith('8')
    ? `7${digits.slice(1)}`
    : digits.startsWith('7')
      ? digits
      : `7${digits}`
  const national = normalized.slice(1, 11)
  let formatted = '+7'

  if (national.length > 0) formatted += ` (${national.slice(0, 3)}`
  if (national.length >= 3) formatted += ')'
  if (national.length > 3) formatted += ` ${national.slice(3, 6)}`
  if (national.length > 6) formatted += `-${national.slice(6, 8)}`
  if (national.length > 8) formatted += `-${national.slice(8, 10)}`

  return formatted
}

export function useRussianPhoneMask(phone: Ref<string>) {
  function onInput(event: Event): void {
    const input = event.target as HTMLInputElement
    const rawValue = input.value
    const cursor = input.selectionStart ?? rawValue.length
    const digitsBeforeCursor = (rawValue.slice(0, cursor).match(/\d/g) ?? []).length
    const digits = rawValue.replace(/\D/g, '')
    const trimmedValue = rawValue.trimStart()
    const hasCountryPrefix = trimmedValue.startsWith('+7')
      || (!trimmedValue.startsWith('+') && (digits.startsWith('7') || digits.startsWith('8')))
    const nationalDigitsBeforeCursor = Math.max(
      0,
      digitsBeforeCursor - (hasCountryPrefix ? 1 : 0),
    )

    phone.value = formatRussianPhone(rawValue)
    const targetDigitCount = 1 + nationalDigitsBeforeCursor
    let nextCursor = phone.value.length
    let digitCount = 0

    for (let index = 0; index < phone.value.length; index += 1) {
      if (/\d/.test(phone.value[index])) digitCount += 1
      if (digitCount >= targetDigitCount) {
        nextCursor = index + 1
        break
      }
    }

    void nextTick(() => input.setSelectionRange(nextCursor, nextCursor))
  }

  return { onInput }
}
