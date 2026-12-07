<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { appendClipboardImages, appendImageFiles } from '@/utils/clipboardImages'

const props = withDefaults(defineProps<{
  currentCount: number
  maxCount: number
  buttonLabel?: string
  ariaLabel?: string
  title?: string
  triggerClass?: string
  disabled?: boolean
}>(), {
  buttonLabel: 'Добавить изображения',
  ariaLabel: 'Добавить изображения',
  title: '',
  triggerClass: 'image-upload-trigger',
  disabled: false,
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
const remainingSlots = computed(
  () => Math.max(0, props.maxCount - props.currentCount - pendingImages.value.length),
)

function clearPendingImages(): void {
  for (const image of pendingImages.value) URL.revokeObjectURL(image.previewUrl)
  pendingImages.value = []
}

function open(): void {
  error.value = ''
  clearPendingImages()
  dialog.value?.showModal()
  void nextTick(() => dropZone.value?.focus())
}

function close(): void {
  dialog.value?.close()
  dragging.value = false
  clearPendingImages()
}

function confirmSelection(): void {
  if (!pendingImages.value.length) return
  emit('files', pendingImages.value.map(({ file }) => file))
  close()
}

function removePendingImage(index: number): void {
  const [image] = pendingImages.value.splice(index, 1)
  if (image) URL.revokeObjectURL(image.previewUrl)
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
    onError: (message) => { error.value = message },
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
    onError: (message) => { error.value = message },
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
    error.value = 'Браузер не разрешил чтение буфера обмена. Скопируйте изображение и нажмите Ctrl+V в этой области.'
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
      error.value = 'В буфере обмена нет изображения.'
      return
    }

    acceptFiles(images)
  } catch {
    error.value = 'Не удалось прочитать буфер обмена. Скопируйте изображение и нажмите Ctrl+V в этой области.'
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
        <h2>Добавить изображение</h2>
        <button type="button" class="image-upload-dialog__close" aria-label="Закрыть" @click="close">
          ×
        </button>
      </header>

      <div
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

      <p v-if="pendingImages.length" class="image-upload-dialog__selection-hint">
        Проверьте выбранные изображения. Они будут прикреплены после подтверждения.
      </p>
      <div v-if="pendingImages.length" class="image-upload-dialog__previews">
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
      <div class="image-upload-dialog__actions">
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
          :disabled="pendingImages.length === 0"
          @click="confirmSelection"
        >
          Прикрепить изображения ({{ pendingImages.length }})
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
