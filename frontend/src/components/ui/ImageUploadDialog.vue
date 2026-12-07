<script setup lang="ts">
import { nextTick, ref } from 'vue'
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
  paste: [event: ClipboardEvent]
}>()

const dialog = ref<HTMLDialogElement | null>(null)
const dropZone = ref<HTMLDivElement | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const error = ref('')
const dragging = ref(false)

function open(): void {
  error.value = ''
  dialog.value?.showModal()
  void nextTick(() => dropZone.value?.focus())
}

function close(): void {
  dialog.value?.close()
  dragging.value = false
}

function acceptFiles(files: File[]): void {
  appendImageFiles(files, {
    currentCount: props.currentCount,
    maxCount: props.maxCount,
    onFiles: (acceptedFiles) => {
      emit('files', acceptedFiles)
      close()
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
    currentCount: props.currentCount,
    maxCount: props.maxCount,
    onFiles: (files) => {
      emit('files', files)
      close()
    },
    onError: (message) => { error.value = message },
  })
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
    @paste="emit('paste', $event)"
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

      <input
        ref="fileInput"
        class="image-upload-dialog__file-input"
        type="file"
        accept="image/jpeg,image/png,image/webp"
        multiple
        @change="handleFileSelection"
      >

      <p v-if="error" class="image-upload-dialog__error" role="alert">{{ error }}</p>
      <div class="image-upload-dialog__actions">
        <button type="button" class="image-upload-dialog__secondary" @click="pasteFromClipboard">
          Вставить из буфера
        </button>
        <button type="button" class="image-upload-dialog__primary" @click="fileInput?.click()">
          Выбрать файл
        </button>
      </div>
    </dialog>
  </Teleport>
</template>

<style scoped>
.image-upload-dialog { background: var(--theme-surface, #fff); border: 1px solid var(--theme-border, #d5dfd8); border-radius: var(--theme-radius, .9rem); box-shadow: var(--theme-shadow, 0 1rem 3rem rgb(0 0 0 / .2)); color: var(--theme-text, #23392d); margin: auto; max-width: min(34rem, calc(100vw - 2rem)); padding: 1.25rem; width: 100%; }
.image-upload-dialog::backdrop { background: rgb(0 0 0 / .55); }
.image-upload-dialog__heading { align-items: center; display: flex; justify-content: space-between; margin-bottom: 1rem; }
.image-upload-dialog__heading h2 { font-size: 1.1rem; margin: 0; }
.image-upload-dialog__close { background: transparent; border: 0; color: var(--theme-muted, #68776e); cursor: pointer; font-size: 1.6rem; line-height: 1; padding: .2rem .4rem; }
.image-upload-dialog__dropzone { align-items: center; background: var(--theme-surface-strong, #f3f6f3); border: 2px dashed var(--theme-border, #cbd6ce); border-radius: var(--theme-radius, .75rem); color: var(--theme-muted, #68776e); cursor: copy; display: grid; gap: .45rem; min-height: 9rem; outline: none; padding: 1rem; text-align: center; }
.image-upload-dialog__dropzone:focus-visible { border-color: var(--theme-primary, #31574e); box-shadow: 0 0 0 3px color-mix(in srgb, var(--theme-primary, #31574e) 18%, transparent); }
.image-upload-dialog__dropzone--active { background: color-mix(in srgb, var(--theme-primary, #31574e) 10%, var(--theme-surface, #fff)); border-color: var(--theme-primary, #31574e); }
.image-upload-dialog__dropzone strong { color: var(--theme-text, #23392d); }
.image-upload-dialog__dropzone span { font-size: .82rem; }
.image-upload-dialog__file-input { display: none; }
.image-upload-dialog__error { color: #a53d35; font-size: .85rem; margin: .75rem 0 0; }
.image-upload-dialog__actions { display: flex; flex-wrap: wrap; gap: .65rem; justify-content: flex-end; margin-top: 1rem; }
.image-upload-dialog__actions button { border: 0; border-radius: var(--theme-radius, .65rem); cursor: pointer; font: inherit; font-size: .88rem; font-weight: 700; min-height: 2.65rem; padding: .65rem .9rem; }
.image-upload-dialog__primary { background: var(--theme-primary, #31574e); color: var(--theme-page, #fff); }
.image-upload-dialog__secondary { background: var(--theme-surface-strong, #e8eee9); color: var(--theme-primary, #31574e); }
.image-upload-trigger { background: var(--theme-primary, #31574e); border: 0; border-radius: var(--theme-radius, .65rem); color: var(--theme-page, #fff); cursor: pointer; font: inherit; font-size: .88rem; font-weight: 700; min-height: 2.65rem; padding: .65rem .9rem; }
.image-upload-trigger:disabled { cursor: not-allowed; opacity: .6; }
.image-upload-trigger:focus-visible { outline: 2px solid var(--theme-primary, #31574e); outline-offset: 3px; }
</style>
