function createCubeOverlay(direction: 'exit' | 'enter'): HTMLDivElement {
  const overlay = document.createElement('div')
  overlay.className = `page-cube-transition page-cube-transition--${direction}`
  overlay.setAttribute('aria-hidden', 'true')

  const columns = 12
  const rows = 8
  overlay.style.background = '#101512'
  for (let row = 0; row < rows; row += 1) {
    for (let column = 0; column < columns; column += 1) {
      const cube = document.createElement('span')
      cube.className = 'page-cube-transition__cube'
      const topRightDistance = (columns - 1 - column) + row
      cube.style.animationDelay = `${topRightDistance * 34}ms`
      cube.style.left = `${(column / columns) * 100}%`
      cube.style.top = `${(row / rows) * 100}%`
      cube.style.width = `${100 / columns}%`
      cube.style.height = `${100 / rows}%`
      overlay.appendChild(cube)
    }
  }

  document.body.appendChild(overlay)
  return overlay
}

export async function runPageExitTransition(): Promise<void> {
  const overlay = createCubeOverlay('exit')
  await new Promise((resolve) => window.setTimeout(resolve, 900))
  overlay.remove()
}

export function runPageEnterTransition(): void {
  const overlay = createCubeOverlay('enter')
  window.setTimeout(() => overlay.remove(), 1050)
}
