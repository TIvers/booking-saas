<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref } from 'vue'
import { formatClientError } from '@/api/client'
import { appendClipboardImages, appendImageFiles } from '@/utils/clipboardImages'

const props = withDefaults(defineProps<{
  currentCount: number
  maxCount: number
  buttonLabel?: string
  ariaLabel?: string
  title?: string
  triggerClass?: string
  disabled?: boolean
  circleCrop?: boolean
}>(), {
  buttonLabel: 'Добавить изображения',
  ariaLabel: 'Добавить изображения',
  title: '',
  triggerClass: 'image-upload-trigger',
  disabled: false,
  circleCrop: false,
})

const emit = defineEmits<{
  files: [files: File[]]
}>()

const dialog = ref<HTMLDialogElement | null>(null)
const dropZone = ref<HTMLDivElement | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const error = ref('')
const dragging = ref(false)
const pendingImages = ref<Array<{ file: File; previewUrl: string }>>([])
const cropViewport = ref<HTMLDivElement | null>(null)
const cropImageElement = ref<HTMLImageElement | null>(null)
const cropBaseScale = ref(0)
const cropZoom = ref(1)
const cropOffsetX = ref(0)
const cropOffsetY = ref(0)
const cropRotation = ref(0)
const cropDragging = ref(false)
const cropLastPointer = ref({ x: 0, y: 0 })
const cropBusy = ref(false)
const remainingSlots = computed(
  () => Math.max(0, props.maxCount - props.currentCount - pendingImages.value.length),
)
const cropImageStyle = computed(() => {
  const image = cropImageElement.value
  if (!image || cropBaseScale.value <= 0) return {}

  return {
    width: `${image.naturalWidth * cropBaseScale.value}px`,
    height: `${image.naturalHeight * cropBaseScale.value}px`,
    transform: `translate(calc(-50% + ${cropOffsetX.value}px), calc(-50% + ${cropOffsetY.value}px)) rotate(${cropRotation.value}deg) scale(${cropZoom.value})`,
  }
})

function clearPendingImages(): void {
  for (const image of pendingImages.value) URL.revokeObjectURL(image.previewUrl)
  pendingImages.value = []
  cropBaseScale.value = 0
  cropZoom.value = 1
  cropOffsetX.value = 0
  cropOffsetY.value = 0
  cropRotation.value = 0
  cropDragging.value = false
}

onBeforeUnmount(clearPendingImages)

function open(): void {
  error.value = ''
  clearPendingImages()
  dialog.value?.showModal()
  void nextTick(() => dropZone.value?.focus())
}

function close(): void {
  if (cropBusy.value) return
  dialog.value?.close()
  dragging.value = false
  clearPendingImages()
}

async function confirmSelection(): Promise<void> {
  if (!pendingImages.value.length || cropBusy.value) return

  let files = pendingImages.value.map(({ file }) => file)
  if (props.circleCrop) {
    cropBusy.value = true
    error.value = ''
    try {
      files = [await createCircularCrop(files[0])]
    } catch (cropError) {
      const message = cropError instanceof Error
        ? cropError.message
        : 'Не удалось обработать изображение. Попробуйте другой файл.'
      error.value = formatClientError(message, 'CLIENT-ERR-001')
      return
    } finally {
      cropBusy.value = false
    }
  }

  emit('files', files)
  close()
}

function removePendingImage(index: number): void {
  const [image] = pendingImages.value.splice(index, 1)
  if (image) URL.revokeObjectURL(image.previewUrl)
  if (props.circleCrop) {
    cropBaseScale.value = 0
    cropZoom.value = 1
    cropOffsetX.value = 0
    cropOffsetY.value = 0
    cropRotation.value = 0
  }
}

function updateCropBaseScale(): void {
  const image = cropImageElement.value
  const size = cropViewport.value?.clientWidth ?? 0
  if (!image || !size || !image.naturalWidth || !image.naturalHeight) return

  const rotated = cropRotation.value % 180 !== 0
  const width = rotated ? image.naturalHeight : image.naturalWidth
  const height = rotated ? image.naturalWidth : image.naturalHeight
  cropBaseScale.value = Math.max(size / width, size / height)
}

function constrainCropPosition(): void {
  const image = cropImageElement.value
  const size = cropViewport.value?.clientWidth ?? 0
  if (!image || !size || cropBaseScale.value <= 0) return

  const rotated = cropRotation.value % 180 !== 0
  const width = (rotated ? image.naturalHeight : image.naturalWidth)
    * cropBaseScale.value
    * cropZoom.value
  const height = (rotated ? image.naturalWidth : image.naturalHeight)
    * cropBaseScale.value
    * cropZoom.value
  const maxOffsetX = Math.max(0, (width - size) / 2)
  const maxOffsetY = Math.max(0, (height - size) / 2)
  cropOffsetX.value = Math.max(-maxOffsetX, Math.min(maxOffsetX, cropOffsetX.value))
  cropOffsetY.value = Math.max(-maxOffsetY, Math.min(maxOffsetY, cropOffsetY.value))
}

function initializeCrop(): void {
  cropZoom.value = 1
  cropOffsetX.value = 0
  cropOffsetY.value = 0
  cropRotation.value = 0
  updateCropBaseScale()
}

function updateCropZoom(event: Event): void {
  cropZoom.value = Number((event.currentTarget as HTMLInputElement).value)
  constrainCropPosition()
}

function resetCrop(): void {
  cropZoom.value = 1
  cropOffsetX.value = 0
  cropOffsetY.value = 0
  cropRotation.value = 0
  updateCropBaseScale()
}

function rotateCrop(): void {
  cropRotation.value = (cropRotation.value + 90) % 360
  updateCropBaseScale()
  constrainCropPosition()
}

function startCropDrag(event: PointerEvent): void {
  if (event.button !== 0) return
  cropDragging.value = true
  cropLastPointer.value = { x: event.clientX, y: event.clientY }
  if (event.currentTarget instanceof HTMLElement) {
    event.currentTarget.setPointerCapture(event.pointerId)
  }
}

function moveCropDrag(event: PointerEvent): void {
  if (!cropDragging.value) return
  cropOffsetX.value += event.clientX - cropLastPointer.value.x
  cropOffsetY.value += event.clientY - cropLastPointer.value.y
  cropLastPointer.value = { x: event.clientX, y: event.clientY }
  constrainCropPosition()
}

function stopCropDrag(): void {
  cropDragging.value = false
}

async function createCircularCrop(file: File): Promise<File> {
  const image = cropImageElement.value
  const viewportSize = cropViewport.value?.clientWidth ?? 0
  const scale = cropBaseScale.value * cropZoom.value
  if (!image || !viewportSize || scale <= 0) {
    throw new Error('Изображение ещё не готово к обработке. Попробуйте ещё раз.')
  }

  const rotatedCanvas = document.createElement('canvas')
  const swapsDimensions = cropRotation.value % 180 !== 0
  rotatedCanvas.width = swapsDimensions ? image.naturalHeight : image.naturalWidth
  rotatedCanvas.height = swapsDimensions ? image.naturalWidth : image.naturalHeight
  const rotatedContext = rotatedCanvas.getContext('2d')
  if (!rotatedContext) throw new Error('Браузер не смог обработать изображение.')

  rotatedContext.translate(rotatedCanvas.width / 2, rotatedCanvas.height / 2)
  rotatedContext.rotate((cropRotation.value * Math.PI) / 180)
  rotatedContext.drawImage(image, -image.naturalWidth / 2, -image.naturalHeight / 2)

  const sourceSize = viewportSize / scale
  const sourceCenterX = rotatedCanvas.width / 2 - cropOffsetX.value / scale
  const sourceCenterY = rotatedCanvas.height / 2 - cropOffsetY.value / scale
  const outputCanvas = document.createElement('canvas')
  outputCanvas.width = 512
  outputCanvas.height = 512
  const outputContext = outputCanvas.getContext('2d')
  if (!outputContext) throw new Error('Браузер не смог обработать изображение.')

  outputContext.beginPath()
  outputContext.arc(256, 256, 256, 0, Math.PI * 2)
  outputContext.clip()
  outputContext.drawImage(
    rotatedCanvas,
    sourceCenterX - sourceSize / 2,
    sourceCenterY - sourceSize / 2,
    sourceSize,
    sourceSize,
    0,
    0,
    outputCanvas.width,
    outputCanvas.height,
  )

  const blob = await new Promise<Blob>((resolve, reject) => {
    outputCanvas.toBlob((result) => {
      if (result) resolve(result)
      else reject(new Error('Не удалось сохранить обработанное изображение.'))
    }, 'image/png')
  })
  const originalName = file.name.replace(/\.[^.]+$/, '') || 'organization-icon'
  return new File([blob], `${originalName}-cropped.png`, {
    type: 'image/png',
    lastModified: Date.now(),
  })
}

function acceptFiles(files: File[]): void {
  appendImageFiles(files, {
    currentCount: props.currentCount + pendingImages.value.length,
    maxCount: props.maxCount,
    limitToRemaining: true,
    onFiles: (acceptedFiles) => {
      pendingImages.value.push(...acceptedFiles.map((file) => ({
        file,
        previewUrl: URL.createObjectURL(file),
      })))
    },
    onError: (message) => { error.value = message ? formatClientError(message) : '' },
  })
}

function handleFileSelection(event: Event): void {
  const input = event.target as HTMLInputElement
  acceptFiles(Array.from(input.files ?? []))
  input.value = ''
}

function handlePaste(event: ClipboardEvent): void {
  appendClipboardImages(event, {
    currentCount: props.currentCount + pendingImages.value.length,
    maxCount: props.maxCount,
    limitToRemaining: true,
    onFiles: (files) => pendingImages.value.push(...files.map((file) => ({
      file,
      previewUrl: URL.createObjectURL(file),
    }))),
    onError: (message) => { error.value = message ? formatClientError(message) : '' },
  })
}

function handleTriggerPaste(event: ClipboardEvent): void {
  open()
  handlePaste(event)
}

function handleDragOver(event: DragEvent): void {
  event.preventDefault()
  dragging.value = true
  if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy'
}

function handleDragLeave(event: DragEvent): void {
  const zone = event.currentTarget
  if (
    zone instanceof HTMLElement
    && event.relatedTarget instanceof Node
    && zone.contains(event.relatedTarget)
  ) {
    return
  }
  dragging.value = false
}

function handleDrop(event: DragEvent): void {
  event.preventDefault()
  dragging.value = false
  acceptFiles(Array.from(event.dataTransfer?.files ?? []))
}

async function pasteFromClipboard(): Promise<void> {
  error.value = ''
  if (!navigator.clipboard || typeof navigator.clipboard.read !== 'function') {
    error.value = formatClientError('Браузер не разрешил чтение буфера обмена. Скопируйте изображение и нажмите Ctrl+V в этой области.', 'CLIENT-ERR-001')
    return
  }

  try {
    const clipboardItems = await navigator.clipboard.read()
    const images: File[] = []
    const timestamp = Date.now()

    for (const [itemIndex, item] of clipboardItems.entries()) {
      for (const type of item.types.filter((itemType) => itemType.startsWith('image/'))) {
        const blob = await item.getType(type)
        const extension = type === 'image/jpeg' ? 'jpg' : type.split('/')[1] || 'img'
        images.push(new File([blob], `clipboard-${timestamp}-${itemIndex + 1}.${extension}`, {
          type,
          lastModified: timestamp,
        }))
      }
    }

    if (!images.length) {
      error.value = formatClientError('В буфере обмена нет изображения.')
      return
    }

    acceptFiles(images)
  } catch {
    error.value = formatClientError('Не удалось прочитать буфер обмена. Скопируйте изображение и нажмите Ctrl+V в этой области.', 'CLIENT-ERR-001')
  }
}
</script>

<template>
  <button
    type="button"
    :class="triggerClass"
    :aria-label="ariaLabel"
    :title="title"
    aria-haspopup="dialog"
    :disabled="disabled || currentCount >= maxCount"
    @paste="handleTriggerPaste"
    @click="open"
  >
    {{ buttonLabel }}
  </button>

  <Teleport to="body">
    <dialog
      ref="dialog"
      class="image-upload-dialog"
      aria-label="Добавить изображение"
      @cancel.prevent="close"
      @paste="handlePaste"
      @click.self="close"
    >
      <header class="image-upload-dialog__heading">
        <h2>{{ circleCrop && pendingImages.length ? 'Редактирование иконки' : 'Добавить изображение' }}</h2>
        <button type="button" class="image-upload-dialog__close" aria-label="Закрыть" @click="close">
          ×
        </button>
      </header>

      <div
        v-if="!circleCrop || !pendingImages.length"
        ref="dropZone"
        class="image-upload-dialog__dropzone"
        :class="{ 'image-upload-dialog__dropzone--active': dragging }"
        tabindex="0"
        @dragenter.prevent="dragging = true"
        @dragover="handleDragOver"
        @dragleave="handleDragLeave"
        @drop="handleDrop"
      >
        <strong>Перетащите изображение сюда</strong>
        <span>JPG, PNG или WebP · до 5 МБ на изображение</span>
        <span>Чтобы вставить скопированное изображение, нажмите Ctrl+V</span>
      </div>

      <section v-if="circleCrop && pendingImages.length" class="image-upload-dialog__crop-editor">
        <p class="image-upload-dialog__selection-hint">
          Перемещайте изображение, чтобы расположить нужную часть внутри круга.
        </p>
        <div
          ref="cropViewport"
          class="image-upload-dialog__crop-viewport"
          :class="{ 'image-upload-dialog__crop-viewport--dragging': cropDragging }"
          @pointerdown="startCropDrag"
          @pointermove="moveCropDrag"
          @pointerup="stopCropDrag"
          @pointercancel="stopCropDrag"
          @lostpointercapture="stopCropDrag"
        >
          <img
            v-if="pendingImages[0]"
            ref="cropImageElement"
            :src="pendingImages[0].previewUrl"
            :style="cropImageStyle"
            alt="Предпросмотр кадрирования иконки"
            draggable="false"
            @load="initializeCrop"
          >
          <div class="image-upload-dialog__crop-circle" aria-hidden="true"></div>
        </div>
        <div class="image-upload-dialog__crop-controls">
          <label for="organization-icon-zoom">
            <span>Масштаб</span>
            <output>{{ Math.round(cropZoom * 100) }}%</output>
          </label>
          <input
            id="organization-icon-zoom"
            type="range"
            min="1"
            max="4"
            step="0.01"
            :value="cropZoom"
            aria-label="Масштаб изображения"
            @input="updateCropZoom"
          >
          <div class="image-upload-dialog__crop-actions">
            <button type="button" class="image-upload-dialog__secondary" @click="resetCrop">
              Сбросить
            </button>
            <button type="button" class="image-upload-dialog__secondary" @click="rotateCrop">
              Повернуть
            </button>
          </div>
        </div>
      </section>

      <p v-if="pendingImages.length && !circleCrop" class="image-upload-dialog__selection-hint">
        Проверьте выбранные изображения. Они будут прикреплены после подтверждения.
      </p>
      <div v-if="pendingImages.length && !circleCrop" class="image-upload-dialog__previews">
        <figure
          v-for="(image, index) in pendingImages"
          :key="`${image.file.name}-${image.file.lastModified}-${index}`"
          class="image-upload-dialog__preview"
        >
          <img :src="image.previewUrl" :alt="image.file.name">
          <figcaption :title="image.file.name">{{ image.file.name }}</figcaption>
          <button
            type="button"
            class="image-upload-dialog__remove"
            :aria-label="`Убрать ${image.file.name}`"
            @click="removePendingImage(index)"
          >
            ×
          </button>
        </figure>
      </div>

      <input
        ref="fileInput"
        class="image-upload-dialog__file-input"
        type="file"
        accept="image/jpeg,image/png,image/webp"
        :multiple="remainingSlots > 1"
        @change="handleFileSelection"
      >

      <p v-if="error" class="image-upload-dialog__error" role="alert">{{ error }}</p>
      <div v-if="!circleCrop || !pendingImages.length" class="image-upload-dialog__actions">
        <button
          type="button"
          class="image-upload-dialog__secondary"
          :disabled="remainingSlots === 0"
          @click="pasteFromClipboard"
        >
          Вставить из буфера
        </button>
        <button
          type="button"
          class="image-upload-dialog__primary"
          :disabled="remainingSlots === 0"
          @click="fileInput?.click()"
        >
          Выбрать файл
        </button>
      </div>
      <div class="image-upload-dialog__confirmation">
        <button type="button" class="image-upload-dialog__secondary" @click="close">
          Отмена
        </button>
        <button
          type="button"
          class="image-upload-dialog__primary"
          :disabled="pendingImages.length === 0 || cropBusy || (circleCrop && cropBaseScale === 0)"
          @click="confirmSelection"
        >
          {{ cropBusy ? 'Обработка…' : circleCrop ? 'Сохранить кадрирование и продолжить' : `Прикрепить изображения (${pendingImages.length})` }}
        </button>
      </div>
    </dialog>
  </Teleport>
</template>

<style scoped>
.image-upload-dialog { background: var(--theme-surface, #fff); border: 1px solid var(--theme-border, #d5dfd8); border-radius: var(--theme-radius, .9rem); box-shadow: var(--theme-shadow, 0 1rem 3rem rgb(0 0 0 / .2)); color: var(--theme-text, #23392d); margin: auto; max-height: min(85vh, 48rem); max-width: min(34rem, calc(100vw - 2rem)); overflow-y: auto; padding: 1.25rem; width: 100%; }
.image-upload-dialog::backdrop { background: rgb(0 0 0 / .55); }
.image-upload-dialog__heading { align-items: center; display: flex; justify-content: space-between; margin-bottom: 1rem; }
.image-upload-dialog__heading h2 { font-size: 1.1rem; margin: 0; }
.image-upload-dialog__close { background: transparent; border: 0; color: var(--theme-muted, #68776e); cursor: pointer; font-size: 1.6rem; line-height: 1; padding: .2rem .4rem; }
.image-upload-dialog__dropzone { align-items: center; background: var(--theme-surface-strong, #f3f6f3); border: 2px dashed var(--theme-border, #cbd6ce); border-radius: var(--theme-radius, .75rem); color: var(--theme-muted, #68776e); cursor: copy; display: grid; gap: .45rem; min-height: 7rem; outline: none; padding: 1rem; text-align: center; }
.image-upload-dialog__dropzone:focus-visible { border-color: var(--theme-primary, #31574e); box-shadow: 0 0 0 3px color-mix(in srgb, var(--theme-primary, #31574e) 18%, transparent); }
.image-upload-dialog__dropzone--active { background: color-mix(in srgb, var(--theme-primary, #31574e) 10%, var(--theme-surface, #fff)); border-color: var(--theme-primary, #31574e); }
.image-upload-dialog__dropzone strong { color: var(--theme-text, #23392d); }
.image-upload-dialog__dropzone span { font-size: .82rem; }
.image-upload-dialog__selection-hint { color: var(--theme-muted, #68776e); font-size: .85rem; margin: 1rem 0 .5rem; }
.image-upload-dialog__previews { display: grid; gap: .65rem; grid-template-columns: repeat(auto-fill, minmax(7rem, 1fr)); max-height: 15rem; overflow-y: auto; padding: .25rem; }
.image-upload-dialog__preview { background: var(--theme-surface-strong, #f3f6f3); border: 1px solid var(--theme-border, #d5dfd8); border-radius: .6rem; margin: 0; min-width: 0; overflow: hidden; position: relative; }
.image-upload-dialog__preview img { display: block; height: 6rem; object-fit: contain; width: 100%; }
.image-upload-dialog__preview figcaption { color: var(--theme-muted, #68776e); font-size: .72rem; overflow: hidden; padding: .3rem .4rem; text-overflow: ellipsis; white-space: nowrap; }
.image-upload-dialog__remove { background: var(--theme-surface, #fff); border: 1px solid var(--theme-border, #d5dfd8); border-radius: 50%; color: var(--theme-text, #23392d); cursor: pointer; font-size: 1.1rem; height: 1.65rem; line-height: 1; position: absolute; right: .3rem; top: .3rem; width: 1.65rem; }
.image-upload-dialog__crop-editor { display: grid; gap: .85rem; justify-items: center; }
.image-upload-dialog__crop-editor .image-upload-dialog__selection-hint { margin: 0; text-align: center; }
.image-upload-dialog__crop-viewport { background: #171b1a; border-radius: .4rem; cursor: grab; height: min(72vw, 22rem); max-height: 22rem; max-width: 22rem; overflow: hidden; position: relative; touch-action: none; width: min(72vw, 22rem); }
.image-upload-dialog__crop-viewport--dragging { cursor: grabbing; }
.image-upload-dialog__crop-viewport img { left: 50%; max-width: none; pointer-events: none; position: absolute; top: 50%; transform-origin: center; user-select: none; }
.image-upload-dialog__crop-circle { border: 2px solid #fff; border-radius: 50%; box-shadow: 0 0 0 999px rgb(0 0 0 / .56); inset: 0; pointer-events: none; position: absolute; }
.image-upload-dialog__crop-controls { display: grid; gap: .55rem; width: min(100%, 22rem); }
.image-upload-dialog__crop-controls label { align-items: center; color: var(--theme-text, #23392d); display: flex; font-size: .85rem; font-weight: 700; justify-content: space-between; }
.image-upload-dialog__crop-controls output { color: var(--theme-muted, #68776e); font-variant-numeric: tabular-nums; }
.image-upload-dialog__crop-controls input { accent-color: var(--theme-primary, #31574e); width: 100%; }
.image-upload-dialog__crop-actions { display: flex; flex-wrap: wrap; gap: .6rem; justify-content: center; margin-top: .25rem; }
.image-upload-dialog__crop-actions button { border: 0; border-radius: var(--theme-radius, .65rem); cursor: pointer; font: inherit; font-size: .85rem; font-weight: 700; min-height: 2.4rem; padding: .55rem .85rem; }
.image-upload-dialog__file-input { display: none; }
.image-upload-dialog__error { color: #a53d35; font-size: .85rem; margin: .75rem 0 0; }
.image-upload-dialog__actions { display: flex; flex-wrap: wrap; gap: .65rem; justify-content: flex-end; margin-top: 1rem; }
.image-upload-dialog__actions button { border: 0; border-radius: var(--theme-radius, .65rem); cursor: pointer; font: inherit; font-size: .88rem; font-weight: 700; min-height: 2.65rem; padding: .65rem .9rem; }
.image-upload-dialog__confirmation { border-top: 1px solid var(--theme-border, #d5dfd8); display: flex; flex-wrap: wrap; gap: .65rem; justify-content: flex-end; margin-top: 1rem; padding-top: 1rem; }
.image-upload-dialog__confirmation button { border: 0; border-radius: var(--theme-radius, .65rem); cursor: pointer; font: inherit; font-size: .88rem; font-weight: 700; min-height: 2.65rem; padding: .65rem .9rem; }
.image-upload-dialog__primary { background: var(--theme-primary, #31574e); color: var(--theme-page, #fff); }
.image-upload-dialog__secondary { background: var(--theme-surface-strong, #e8eee9); color: var(--theme-primary, #31574e); }
.image-upload-dialog__actions button:disabled,.image-upload-dialog__confirmation button:disabled { cursor: not-allowed; opacity: .55; }
.image-upload-trigger { background: var(--theme-primary, #31574e); border: 0; border-radius: var(--theme-radius, .65rem); color: var(--theme-page, #fff); cursor: pointer; font: inherit; font-size: .88rem; font-weight: 700; min-height: 2.65rem; padding: .65rem .9rem; }
.image-upload-trigger:disabled { cursor: not-allowed; opacity: .6; }
.image-upload-trigger:focus-visible { outline: 2px solid var(--theme-primary, #31574e); outline-offset: 3px; }
</style>
