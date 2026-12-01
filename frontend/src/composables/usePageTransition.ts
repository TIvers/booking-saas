const COLUMNS = 12
const ROWS = 8
const STAGGER_MS = 28
const CUBE_DURATION_MS = 280
const TRANSITION_DURATION_MS = (COLUMNS + ROWS - 2) * STAGGER_MS + CUBE_DURATION_MS

let activeOverlay: HTMLDivElement | null = null
let transitionPromise: Promise<void> | null = null

function createCubeOverlay(): HTMLDivElement {
  document.querySelectorAll('.page-cube-transition').forEach((overlay) => overlay.remove())

  const overlay = document.createElement('div')
  overlay.className = 'page-cube-transition page-cube-transition--exit'
  overlay.setAttribute('aria-hidden', 'true')
  overlay.style.gridTemplateColumns = `repeat(${COLUMNS}, minmax(0, 1fr))`
  overlay.style.gridTemplateRows = `repeat(${ROWS}, minmax(0, 1fr))`

  for (let row = 0; row < ROWS; row += 1) {
    for (let column = 0; column < COLUMNS; column += 1) {
      const cube = document.createElement('span')
      cube.className = 'page-cube-transition__cube'
      const distanceFromTopRight = COLUMNS - 1 - column + row
      cube.style.animationDelay = `${distanceFromTopRight * STAGGER_MS}ms`
      overlay.appendChild(cube)
    }
  }

  document.body.appendChild(overlay)
  return overlay
}

export async function runPageExitTransition(): Promise<void> {
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
  if (transitionPromise) return transitionPromise

  activeOverlay = createCubeOverlay()
  transitionPromise = new Promise((resolve) => {
    window.setTimeout(resolve, TRANSITION_DURATION_MS)
  })
  await transitionPromise
}

export function runPageEnterTransition(): void {
  const overlay = activeOverlay
  if (!overlay) return

  overlay.classList.remove('page-cube-transition--exit')
  void overlay.offsetWidth
  overlay.classList.add('page-cube-transition--enter')
  transitionPromise = null
  activeOverlay = null
  window.setTimeout(() => overlay.remove(), TRANSITION_DURATION_MS)
}

export function cancelPageTransition(): void {
  activeOverlay?.remove()
  activeOverlay = null
  transitionPromise = null
}
