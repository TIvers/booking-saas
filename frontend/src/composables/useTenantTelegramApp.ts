const MODE_KEY = 'tenant-telegram-mode'
const SLUG_KEY = 'tenant-telegram-slug'

export function isTenantTelegramWebApp(): boolean {
  if (!window.Telegram?.WebApp) return false

  const botSource = new URLSearchParams(window.location.search).get('tg_bot')
  if (botSource === 'tenant') {
    window.sessionStorage.setItem(MODE_KEY, 'tenant')
  }

  return (
    botSource === 'tenant'
    || window.sessionStorage.getItem(MODE_KEY) === 'tenant'
  )
}

export function rememberTenantTelegramSlug(slug: string): void {
  if (!isTenantTelegramWebApp()) return
  window.sessionStorage.setItem(SLUG_KEY, slug)
}

export function getTenantTelegramSlug(): string | null {
  if (!isTenantTelegramWebApp()) return null
  return window.sessionStorage.getItem(SLUG_KEY)
}

export function clearTenantTelegramContext(): void {
  window.sessionStorage.removeItem(MODE_KEY)
  window.sessionStorage.removeItem(SLUG_KEY)
}
