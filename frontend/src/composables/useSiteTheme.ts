export type SiteTheme = 'standard' | 'editorial' | 'dark-bento' | 'friendly' | 'brutal'

export const SITE_THEMES: Array<{
  id: SiteTheme
  name: string
  description: string
}> = [
  { id: 'standard', name: 'Стандартный', description: 'Исходный стиль сервиса' },
  { id: 'editorial', name: 'Редакция', description: 'Светлая типографика' },
  { id: 'dark-bento', name: 'Тёмный bento', description: 'Глубокий и технологичный' },
  { id: 'friendly', name: 'Дружелюбный', description: 'Мягкие формы и пастель' },
  { id: 'brutal', name: 'Брутализм', description: 'Контраст и жёсткие рамки' },
]

const STORAGE_KEY = 'booking-saas-main-theme'

const THEME_COLORS: Record<SiteTheme, string> = {
  standard: '#f5f7f3',
  editorial: '#f1eee5',
  'dark-bento': '#071226',
  friendly: '#edf8f6',
  brutal: '#f4cf2f',
}

export function getSavedSiteTheme(): SiteTheme {
  const saved = window.localStorage.getItem(STORAGE_KEY)
  return saved === 'standard'
    || saved === 'editorial'
    || saved === 'dark-bento'
    || saved === 'friendly'
    || saved === 'brutal'
    ? saved
    : 'standard'
}

export function applySavedSiteTheme(): void {
  document.documentElement.dataset.siteTheme = getSavedSiteTheme()
}

export function applySiteTheme(theme: SiteTheme, originX: number, originY: number): Promise<void> {
  return new Promise((resolve) => {
    const overlay = document.createElement('div')
    overlay.className = 'site-theme-transition'
    overlay.style.backgroundColor = THEME_COLORS[theme]
    overlay.style.setProperty('--theme-origin-x', `${originX}px`)
    overlay.style.setProperty('--theme-origin-y', `${originY}px`)
    document.body.appendChild(overlay)

    overlay.animate(
      [
        { clipPath: `circle(0 at ${originX}px ${originY}px)`, background: THEME_COLORS[theme] },
        { clipPath: `circle(150vmax at ${originX}px ${originY}px)`, background: THEME_COLORS[theme] },
      ],
      { duration: 360, easing: 'cubic-bezier(.45,.05,.35,1)', fill: 'forwards' },
    ).finished.then(() => {
      window.localStorage.setItem(STORAGE_KEY, theme)
      document.documentElement.dataset.siteTheme = theme

      overlay.animate(
        [
          {
            clipPath: `circle(150vmax at ${originX}px ${originY}px)`,
            background: THEME_COLORS[theme],
          },
          {
            clipPath: `circle(0 at ${originX}px ${originY}px)`,
            background: THEME_COLORS[theme],
          },
        ],
        { duration: 420, easing: 'cubic-bezier(.45,.05,.35,1)', fill: 'forwards' },
      ).finished.then(() => {
        overlay.remove()
        resolve()
      })
    }).catch(() => {
      overlay.remove()
      resolve()
    })
  })
}
