const SUPPORTED_IMAGE_TYPES = new Set(['image/jpeg', 'image/png', 'image/webp'])
const IMAGE_EXTENSIONS: Record<string, string> = {
  'image/jpeg': 'jpg',
  'image/png': 'png',
  'image/webp': 'webp',
}
const MAX_IMAGE_SIZE_BYTES = 5 * 1024 * 1024

interface ClipboardImagePasteOptions {
  currentCount: number
  maxCount: number
  onFiles: (files: File[]) => void
  onError: (message: string) => void
}

export function appendImageFiles(
  files: File[],
  options: ClipboardImagePasteOptions,
): void {
  if (files.length === 0) return

  if (files.some((file) => !SUPPORTED_IMAGE_TYPES.has(file.type.toLowerCase()))) {
    options.onError('Поддерживаются только изображения JPEG, PNG и WebP.')
    return
  }

  if (options.currentCount + files.length > options.maxCount) {
    options.onError(`Можно добавить не более ${options.maxCount} изображений.`)
    return
  }

  if (files.some((file) => file.size > MAX_IMAGE_SIZE_BYTES)) {
    options.onError('Размер каждого изображения не должен превышать 5 МБ.')
    return
  }

  options.onFiles(files)
  options.onError('')
}

export function appendClipboardImages(
  event: ClipboardEvent,
  options: ClipboardImagePasteOptions,
): void {
  const imageItems = Array.from(event.clipboardData?.items ?? [])
    .filter((item) => item.kind === 'file' && item.type.startsWith('image/'))
  if (imageItems.length === 0) return

  event.preventDefault()

  if (imageItems.some((item) => !SUPPORTED_IMAGE_TYPES.has(item.type.toLowerCase()))) {
    options.onError('Поддерживаются только изображения JPEG, PNG и WebP.')
    return
  }

  const timestamp = Date.now()
  const files = imageItems.map((item, index) => {
    const blob = item.getAsFile()
    if (!blob) return null

    const extension = IMAGE_EXTENSIONS[item.type.toLowerCase()]
    return new File([blob], `clipboard-${timestamp}-${index + 1}.${extension}`, {
      type: item.type.toLowerCase(),
      lastModified: blob.lastModified,
    })
  })

  if (files.some((file) => file === null)) {
    options.onError('Не удалось прочитать изображение из буфера обмена.')
    return
  }

  appendImageFiles(files.filter((file): file is File => file !== null), options)
}
