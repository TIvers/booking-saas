<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { api, getApiProblem } from '@/api/client'
import type {
  ApiResponse,
  ManagedOrganizationPage,
  OrganizationPageBlock,
  OrganizationPageButtonDestination,
  OrganizationPageBlockType,
  OrganizationPageDraft,
  OrganizationPageDraftResponse,
} from '@/api/types'
import { SITE_THEMES } from '@/composables/useSiteTheme'
import { useTenantStore } from '@/stores/tenant'

const tenant = useTenantStore()
const page = ref<Pick<OrganizationPageDraft, 'theme' | 'blocks'>>({ theme: 'standard', blocks: [] })
const drafts = ref<OrganizationPageDraft[]>([])
const selectedDraftId = ref('')
const draftName = ref('')
const loading = ref(true)
const saving = ref(false)
const publishing = ref(false)
const creatingDraft = ref(false)
const deletingDraft = ref(false)
const error = ref('')
const notice = ref('')
const publishedAt = ref<string | null>(null)
const hasPublishedPage = ref(false)
const selectedBlockId = ref('')
const draggedBlockIndex = ref<number | null>(null)
const draggedBlockType = ref<OrganizationPageBlockType | null>(null)
const dragOverIndex = ref<number | null>(null)
const previewMode = ref<'desktop' | 'mobile' | 'telegram'>('desktop')
const MAX_BLOCKS = 30
const buttonDestinations: Array<{
  value: OrganizationPageButtonDestination
  label: string
}> = [
  { value: 'booking', label: 'Страница записи' },
  { value: 'home', label: 'Главная организации' },
  { value: 'reviews', label: 'Отзывы' },
]

const palette: Array<{
  type: OrganizationPageBlockType
  icon: string
  title: string
  description: string
}> = [
  { type: 'heading', icon: 'T', title: 'Первый экран', description: 'Заголовок и описание' },
  { type: 'text', icon: '¶', title: 'Текст', description: 'Текстовый блок' },
  { type: 'image', icon: '▧', title: 'Изображение', description: 'Фото по ссылке' },
  { type: 'button', icon: '▱', title: 'Кнопка', description: 'Переход к записи или ссылке' },
  { type: 'services', icon: '▦', title: 'Услуги', description: 'Переход к списку услуг' },
  { type: 'divider', icon: '—', title: 'Разделитель', description: 'Визуальный отступ' },
]

type PageTemplateBlock = Omit<OrganizationPageBlock, 'id'>

const pageTemplates = computed(() => {
  const organizationName = tenant.tenant?.name ?? 'Наша организация'

  return [
    {
      id: 'business-card',
      title: 'Визитка',
      description: 'Коротко об организации и кнопка записи.',
      blocks: [
        {
          type: 'heading',
          title: organizationName,
          body: 'Расскажите, чем занимается ваша организация и что отличает ваш подход.',
          url: null,
          label: null,
          align: 'left',
        },
        {
          type: 'text',
          title: 'О нас',
          body: 'Добавьте краткую историю, расскажите о команде и преимуществах.',
          url: null,
          label: null,
          align: 'left',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'booking',
          label: 'Записаться',
          align: 'left',
        },
      ] satisfies PageTemplateBlock[],
    },
    {
      id: 'services',
      title: 'Услуги и запись',
      description: 'Сразу рассказывает об услугах и ведёт к записи.',
      blocks: [
        {
          type: 'heading',
          title: 'Выберите услугу и удобное время',
          body: 'Познакомьтесь с направлениями работы и запишитесь онлайн.',
          url: null,
          label: null,
          align: 'center',
        },
        {
          type: 'services',
          title: 'Наши услуги',
          body: 'Добавьте короткое описание услуг вашей организации.',
          url: null,
          label: null,
          align: 'left',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'booking',
          label: 'Посмотреть услуги',
          align: 'left',
        },
      ] satisfies PageTemplateBlock[],
    },
    {
      id: 'photo-story',
      title: 'Фото и история',
      description: 'Большое фото, описание и призыв записаться.',
      blocks: [
        {
          type: 'heading',
          title: organizationName,
          body: 'Добавьте фотографию и расскажите о месте, куда хочется вернуться.',
          url: null,
          label: null,
          align: 'left',
        },
        {
          type: 'image',
          title: 'Главное фото',
          body: null,
          url: null,
          label: null,
          align: null,
        },
        {
          type: 'text',
          title: 'Наша история',
          body: 'Расскажите о своей команде, ценностях и внимании к клиентам.',
          url: null,
          label: null,
          align: 'left',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'booking',
          label: 'Записаться',
          align: 'left',
        },
      ] satisfies PageTemplateBlock[],
    },
  ]
})

const selectedBlock = computed(() =>
  page.value.blocks.find((block) => block.id === selectedBlockId.value),
)
const selectedBlockIndex = computed(() =>
  page.value.blocks.findIndex((block) => block.id === selectedBlockId.value),
)
const selectedDraft = computed(() =>
  drafts.value.find((draft) => draft.id === selectedDraftId.value),
)
const hasUnsavedChanges = computed(() => {
  const saved = selectedDraft.value
  if (!saved) return false

  return draftName.value.trim() !== saved.name
    || JSON.stringify(normalizedPage(page.value)) !== JSON.stringify({
      theme: saved.theme,
      blocks: saved.blocks.map(normalizeBlock),
    })
})

function normalizeBlock(block: OrganizationPageBlock): OrganizationPageBlock {
  if (block.type !== 'button') return { ...block }

  return {
    ...block,
    url: null,
    destination: block.destination ?? 'booking',
  }
}

function normalizedPage(
  value: Pick<OrganizationPageDraft, 'theme' | 'blocks'>,
): Pick<OrganizationPageDraft, 'theme' | 'blocks'> {
  return {
    theme: value.theme,
    blocks: value.blocks.map(normalizeBlock),
  }
}

function loadDraft(draft: OrganizationPageDraft, selectFirstBlock = false): void {
  selectedDraftId.value = draft.id
  draftName.value = draft.name
  page.value = normalizedPage(draft)
  if (selectFirstBlock) selectedBlockId.value = page.value.blocks[0]?.id ?? ''
  applyPreviewTheme()
}

function selectDraftFromEvent(event: Event): void {
  const select = event.target as HTMLSelectElement
  const draftId = select.value
  if (draftId === selectedDraftId.value) return

  if (
    hasUnsavedChanges.value
    && !window.confirm('Есть несохранённые изменения. Переключиться и отбросить их?')
  ) {
    select.value = selectedDraftId.value
    return
  }

  const nextDraft = drafts.value.find((draft) => draft.id === draftId)
  if (nextDraft) {
    loadDraft(nextDraft, true)
    error.value = ''
    notice.value = ''
  } else {
    select.value = selectedDraftId.value
  }
}

function createBlock(type: OrganizationPageBlockType): OrganizationPageBlock {
  const content: Record<OrganizationPageBlockType, Omit<OrganizationPageBlock, 'id'>> = {
    heading: {
      type,
      title: 'Заголовок страницы',
      body: 'Добавьте краткое описание вашей организации.',
      url: null,
      label: null,
      align: 'left',
    },
    text: {
      type,
      title: 'О нашей организации',
      body: 'Расскажите о своей команде, подходе и преимуществах.',
      url: null,
      label: null,
      align: 'left',
    },
    image: {
      type,
      title: 'Изображение',
      body: null,
      url: null,
      label: null,
      align: null,
    },
    button: {
      type,
      title: null,
      body: null,
      url: null,
      destination: 'booking',
      label: 'Записаться',
      align: 'left',
    },
    services: {
      type,
      title: 'Наши услуги',
      body: 'Посмотрите услуги и выберите удобное время для записи.',
      url: null,
      label: null,
      align: 'left',
    },
    divider: {
      type,
      title: null,
      body: null,
      url: null,
      label: null,
      align: null,
    },
  }

  return { id: crypto.randomUUID(), ...content[type] }
}

function chooseBlock(block: OrganizationPageBlock): void {
  selectedBlockId.value = block.id
}

function applyTemplate(template: (typeof pageTemplates.value)[number]): void {
  const confirmed = window.confirm(
    `Шаблон «${template.title}» заменит все блоки текущего черновика. Продолжить?`,
  )
  if (!confirmed) return

  page.value.blocks = template.blocks.map((block) => ({
    ...block,
    id: crypto.randomUUID(),
  }))
  selectedBlockId.value = page.value.blocks[0]?.id ?? ''
  error.value = ''
  notice.value = `Шаблон «${template.title}» применён. Сохраните черновик, чтобы не потерять изменения.`
}

function addBlock(type: OrganizationPageBlockType, index = page.value.blocks.length): void {
  if (page.value.blocks.length >= MAX_BLOCKS) {
    error.value = `На страницу можно добавить не более ${MAX_BLOCKS} блоков.`
    return
  }

  const block = createBlock(type)
  page.value.blocks.splice(index, 0, block)
  selectedBlockId.value = block.id
  error.value = ''
  notice.value = ''
}

function addFromPalette(type: OrganizationPageBlockType): void {
  if (draggedBlockType.value) return
  addBlock(type)
}

function startPaletteDrag(event: DragEvent, type: OrganizationPageBlockType): void {
  draggedBlockType.value = type
  dragOverIndex.value = null
  event.dataTransfer?.setData('text/plain', type)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'copy'
}

function startBlockDrag(event: DragEvent, index: number): void {
  draggedBlockIndex.value = index
  dragOverIndex.value = null
  event.dataTransfer?.setData('text/plain', String(index))
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}

function updateDropPosition(event: DragEvent): void {
  event.preventDefault()
  if (!draggedBlockType.value && draggedBlockIndex.value === null) return

  const preview = event.currentTarget as HTMLElement
  const blockElements = Array.from(preview.querySelectorAll<HTMLElement>('.preview-block'))
  const insertionIndex = blockElements.findIndex((block) => {
    const bounds = block.getBoundingClientRect()
    return event.clientY < bounds.top + bounds.height / 2
  })

  dragOverIndex.value = insertionIndex < 0 ? page.value.blocks.length : insertionIndex
}

function dropAtCurrentPosition(event: DragEvent): void {
  dropAt(dragOverIndex.value ?? page.value.blocks.length, event)
}

function dropAt(index: number, event: DragEvent): void {
  event.preventDefault()
  if (draggedBlockType.value) {
    addBlock(draggedBlockType.value, index)
  } else if (draggedBlockIndex.value !== null) {
    const [block] = page.value.blocks.splice(draggedBlockIndex.value, 1)
    if (block) {
      const target = draggedBlockIndex.value < index ? index - 1 : index
      page.value.blocks.splice(Math.max(0, target), 0, block)
      selectedBlockId.value = block.id
    }
  }

  draggedBlockIndex.value = null
  draggedBlockType.value = null
  dragOverIndex.value = null
}

function endDrag(): void {
  draggedBlockIndex.value = null
  draggedBlockType.value = null
  dragOverIndex.value = null
}

function moveSelectedBlock(offset: number): void {
  const from = selectedBlockIndex.value
  const to = from + offset
  if (from < 0 || to < 0 || to >= page.value.blocks.length) return

  const [block] = page.value.blocks.splice(from, 1)
  if (block) page.value.blocks.splice(to, 0, block)
}

function removeSelectedBlock(): void {
  const index = selectedBlockIndex.value
  if (index < 0) return

  page.value.blocks.splice(index, 1)
  selectedBlockId.value = page.value.blocks[Math.min(index, page.value.blocks.length - 1)]?.id ?? ''
}

function applyPreviewTheme(): void {
  document.documentElement.dataset.siteTheme = page.value.theme
}

async function loadPage(): Promise<void> {
  if (!tenant.slug) return
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<ApiResponse<ManagedOrganizationPage>>('/manage/organization-page')
    drafts.value = response.data.data.drafts
    publishedAt.value = response.data.data.published_at
    hasPublishedPage.value = response.data.data.is_published
    const selected = drafts.value[0]
    if (selected) {
      loadDraft(selected, true)
    }
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить страницу организации.').message
  } finally {
    loading.value = false
  }
}

async function saveDraft(): Promise<boolean> {
  if (!selectedDraftId.value) {
    error.value = 'Не выбран черновик для сохранения.'
    return false
  }
  if (!draftName.value.trim()) {
    error.value = 'Укажите название черновика.'
    return false
  }

  saving.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.put<ApiResponse<OrganizationPageDraftResponse>>(
      `/manage/organization-page/drafts/${selectedDraftId.value}`,
      { ...page.value, name: draftName.value.trim() },
    )
    drafts.value = response.data.data.drafts
    loadDraft(response.data.data.draft)
    publishedAt.value = response.data.data.published_at
    hasPublishedPage.value = response.data.data.is_published
    notice.value = 'Черновик сохранён. Опубликованная страница не изменилась.'
    return true
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить черновик.').message
    return false
  } finally {
    saving.value = false
  }
}

async function createDraft(): Promise<void> {
  if (drafts.value.length >= 3 || !selectedDraftId.value) return
  if (hasUnsavedChanges.value && !(await saveDraft())) return

  creatingDraft.value = true
  error.value = ''
  notice.value = ''
  try {
    const response = await api.post<ApiResponse<OrganizationPageDraftResponse>>(
      '/manage/organization-page/drafts',
      { source_draft_id: selectedDraftId.value },
    )
    drafts.value = response.data.data.drafts
    loadDraft(response.data.data.draft, true)
    notice.value = `Создан «${draftName.value}». Измените его и сохраните отдельно.`
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось создать черновик.').message
  } finally {
    creatingDraft.value = false
  }
}

async function deleteCurrentDraft(): Promise<void> {
  if (drafts.value.length <= 1 || !selectedDraftId.value) return
  if (!window.confirm(`Удалить черновик «${draftName.value}»? Несохранённые изменения будут потеряны.`)) return

  deletingDraft.value = true
  error.value = ''
  notice.value = ''
  try {
    const response = await api.delete<ApiResponse<ManagedOrganizationPage>>(
      `/manage/organization-page/drafts/${selectedDraftId.value}`,
    )
    drafts.value = response.data.data.drafts
    publishedAt.value = response.data.data.published_at
    hasPublishedPage.value = response.data.data.is_published
    const nextDraft = drafts.value[0]
    if (nextDraft) {
      loadDraft(nextDraft, true)
    }
    notice.value = 'Черновик удалён.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось удалить черновик.').message
  } finally {
    deletingDraft.value = false
  }
}

async function publishPage(): Promise<void> {
  if (!selectedDraftId.value) return
  publishing.value = true
  error.value = ''
  notice.value = ''

  try {
    if (!(await saveDraft())) return
    const response = await api.post<ApiResponse<OrganizationPageDraftResponse>>(
      `/manage/organization-page/drafts/${selectedDraftId.value}/publish`,
    )
    drafts.value = response.data.data.drafts
    loadDraft(response.data.data.draft)
    publishedAt.value = response.data.data.published_at
    hasPublishedPage.value = response.data.data.is_published
    notice.value = 'Страница опубликована и доступна посетителям.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось опубликовать страницу.').message
  } finally {
    publishing.value = false
  }
}

watch(() => tenant.slug, loadPage, { immediate: true })

onBeforeUnmount(() => {
  if (tenant.slug) document.documentElement.dataset.siteTheme = 'standard'
})
</script>

<template>
  <section class="organization-editor">
    <header class="organization-editor__header">
      <div>
        <p class="eyebrow">СТРАНИЦА ОРГАНИЗАЦИИ</p>
        <h2>Редактор страницы</h2>
        <p class="organization-editor__description">
          Соберите страницу из блоков, настройте стиль и опубликуйте её для клиентов.
        </p>
      </div>
      <div class="organization-editor__actions">
        <span class="organization-editor__publication">
          {{ hasPublishedPage ? 'Есть опубликованная версия' : 'Пока не опубликована' }}
        </span>
        <RouterLink
          class="editor-button editor-button--quiet"
          :to="{ name: 'organization-home', params: { tenantSlug: tenant.slug ?? '' } }"
        >
          Открыть страницу
        </RouterLink>
        <button
          class="editor-button"
          type="button"
          :disabled="loading || saving || publishing || creatingDraft || deletingDraft || !selectedDraft"
          @click="saveDraft"
        >
          {{ saving ? 'Сохраняем…' : 'Сохранить черновик' }}
        </button>
        <button
          class="editor-button editor-button--primary"
          type="button"
          :disabled="loading || saving || publishing || creatingDraft || deletingDraft || !selectedDraft"
          @click="publishPage"
        >
          {{ publishing ? 'Публикуем…' : 'Опубликовать' }}
        </button>
      </div>
    </header>

    <p v-if="error" class="editor-message editor-message--error" role="alert">{{ error }}</p>
    <p v-if="notice" class="editor-message" role="status">{{ notice }}</p>

    <div v-if="loading" class="editor-loading" role="status">Загружаем редактор…</div>
    <template v-else>
      <section v-if="drafts.length" class="draft-manager">
        <label class="draft-manager__field">
          <span>Выбранный черновик</span>
          <select
            :value="selectedDraftId"
            :disabled="saving || publishing || creatingDraft || deletingDraft"
            @change="selectDraftFromEvent"
          >
            <option v-for="draft in drafts" :key="draft.id" :value="draft.id">
              {{ draft.name }}
            </option>
          </select>
        </label>
        <label class="draft-manager__field">
          <span>Название</span>
          <input
            v-model="draftName"
            type="text"
            maxlength="80"
            placeholder="Например, Летняя версия"
            :disabled="saving || publishing || creatingDraft || deletingDraft"
          />
        </label>
        <div class="draft-manager__actions">
          <button
            type="button"
            :disabled="drafts.length >= 3 || !selectedDraft || creatingDraft || deletingDraft || saving || publishing"
            @click="createDraft"
          >
            {{ creatingDraft ? 'Создаём…' : `Создать черновик (${drafts.length}/3)` }}
          </button>
          <button
            type="button"
            :disabled="drafts.length <= 1 || creatingDraft || deletingDraft || saving || publishing"
            @click="deleteCurrentDraft"
          >
            {{ deletingDraft ? 'Удаляем…' : 'Удалить выбранный' }}
          </button>
        </div>
        <p v-if="hasUnsavedChanges" class="draft-manager__unsaved">
          Есть несохранённые изменения
        </p>
      </section>

      <div class="editor-workspace">
      <aside class="editor-panel editor-panel--blocks">
        <div class="template-picker">
          <h3>Быстрый старт</h3>
          <p class="panel-hint">Выберите готовую структуру страницы.</p>
          <article v-for="template in pageTemplates" :key="template.id" class="page-template">
            <strong>{{ template.title }}</strong>
            <p>{{ template.description }}</p>
            <button type="button" @click="applyTemplate(template)">Использовать</button>
          </article>
        </div>

        <div class="block-picker">
          <h3>Добавить блок</h3>
          <p class="panel-hint">Перетащите блок в предпросмотр или нажмите на него. До 30 блоков.</p>
          <button
            v-for="item in palette"
            :key="item.type"
            type="button"
            class="palette-block"
            draggable="true"
            @click="addFromPalette(item.type)"
            @dragstart="startPaletteDrag($event, item.type)"
            @dragend="endDrag"
          >
            <span class="palette-block__icon" aria-hidden="true">{{ item.icon }}</span>
            <span>
              <strong>{{ item.title }}</strong>
              <small>{{ item.description }}</small>
            </span>
          </button>
        </div>

        <div class="theme-picker">
          <h3>Стиль страницы</h3>
          <button
            v-for="theme in SITE_THEMES"
            :key="theme.id"
            class="theme-choice"
            :class="[`theme-choice--${theme.id}`, { 'theme-choice--active': page.theme === theme.id }]"
            type="button"
            :aria-pressed="page.theme === theme.id"
            @click="page.theme = theme.id; applyPreviewTheme()"
          >
            <span class="theme-choice__swatch" aria-hidden="true"><i></i><i></i><i></i></span>
            <span><strong>{{ theme.name }}</strong><small>{{ theme.description }}</small></span>
          </button>
        </div>
      </aside>

      <section class="editor-canvas">
        <div class="editor-canvas__toolbar">
          <span>Предпросмотр страницы</span>
          <div class="editor-canvas__mode-switch" role="group" aria-label="Режим предпросмотра">
            <button
              type="button"
              :aria-pressed="previewMode === 'desktop'"
              @click="previewMode = 'desktop'"
            >
              Десктоп
            </button>
            <button
              type="button"
              :aria-pressed="previewMode === 'mobile'"
              @click="previewMode = 'mobile'"
            >
              Мобильный
            </button>
            <button
              type="button"
              :aria-pressed="previewMode === 'telegram'"
              @click="previewMode = 'telegram'"
            >
              Telegram WebApp
            </button>
          </div>
        </div>
        <div class="preview-device" :class="`preview-device--${previewMode}`">
          <div v-if="previewMode === 'telegram'" class="telegram-preview__chrome" aria-hidden="true">
            <div class="telegram-preview__status">
              <span>9:41</span>
              <span>●●●  Wi-Fi  100%</span>
            </div>
            <div class="telegram-preview__appbar">
              <span class="telegram-preview__back">‹</span>
              <strong>{{ tenant.tenant?.name ?? 'Онлайн-запись' }}</strong>
              <span class="telegram-preview__menu">···</span>
            </div>
          </div>
          <div
            class="page-preview"
            :class="`page-preview--${previewMode}`"
            @dragenter="updateDropPosition"
            @dragover="updateDropPosition"
            @drop="dropAtCurrentPosition"
          >
            <header class="page-preview__nav">
              <strong>{{ tenant.tenant?.name ?? 'Страница организации' }}</strong>
              <RouterLink :to="{ name: 'booking', params: { tenantSlug: tenant.slug ?? '' } }">
                Записаться <span aria-hidden="true">→</span>
              </RouterLink>
            </header>

            <template v-for="(block, index) in page.blocks" :key="block.id">
              <button
                class="drop-target"
                :class="{ 'drop-target--active': dragOverIndex === index }"
                type="button"
                :aria-label="draggedBlockType ? 'Вставить блок сюда' : 'Переместить блок сюда'"
              >
                <span>{{ draggedBlockType ? 'Отпустите, чтобы вставить сюда' : 'Отпустите, чтобы переместить сюда' }}</span>
              </button>
              <article
                class="preview-block"
                :class="[
                  `preview-block--${block.type}`,
                  `preview-block--align-${block.align ?? 'left'}`,
                  { 'preview-block--selected': selectedBlockId === block.id },
                ]"
                draggable="true"
                @click="chooseBlock(block)"
                @dragstart="startBlockDrag($event, index)"
                @dragend="endDrag"
              >
                <span class="preview-block__handle" aria-hidden="true">⠿</span>
                <template v-if="block.type === 'heading'">
                  <p class="preview-block__eyebrow">{{ tenant.tenant?.name }}</p>
                  <h1>{{ block.title || 'Заголовок страницы' }}</h1>
                  <p v-if="block.body">{{ block.body }}</p>
                </template>
                <template v-else-if="block.type === 'text'">
                  <h2 v-if="block.title">{{ block.title }}</h2>
                  <p>{{ block.body || 'Добавьте текст в настройках блока.' }}</p>
                </template>
                <template v-else-if="block.type === 'image'">
                  <img v-if="block.url" :src="block.url" :alt="block.title || 'Изображение организации'" />
                  <div v-else class="preview-block__image-placeholder">Добавьте ссылку на изображение в настройках</div>
                  <p v-if="block.title" class="preview-block__image-caption">{{ block.title }}</p>
                </template>
                <template v-else-if="block.type === 'button'">
                  <a class="preview-cta" href="#" @click.prevent>{{ block.label || 'Записаться' }}</a>
                </template>
                <template v-else-if="block.type === 'services'">
                  <h2>{{ block.title || 'Услуги' }}</h2>
                  <p>{{ block.body || 'Посмотрите услуги и выберите удобное время для записи.' }}</p>
                  <RouterLink
                    class="preview-cta"
                    :to="{ name: 'booking', params: { tenantSlug: tenant.slug ?? '' } }"
                  >
                    Посмотреть услуги
                  </RouterLink>
                </template>
                <div v-else class="preview-block__divider"></div>
              </article>
            </template>
            <button
              class="drop-target drop-target--end"
              :class="{ 'drop-target--active': dragOverIndex === page.blocks.length }"
              type="button"
              :aria-label="draggedBlockType ? 'Вставить блок в конец страницы' : 'Переместить блок в конец страницы'"
            >
              <span>{{ draggedBlockType ? 'Отпустите, чтобы вставить в конец' : 'Отпустите, чтобы переместить в конец' }}</span>
            </button>
            <p v-if="!page.blocks.length" class="page-preview__empty">
              Добавьте блоки из панели слева, чтобы начать собирать страницу.
            </p>
          </div>
          <div v-if="previewMode === 'telegram'" class="telegram-preview__home-indicator" aria-hidden="true"></div>
        </div>
        <p v-if="previewMode === 'telegram'" class="telegram-preview__note">
          Визуальная симуляция Telegram WebApp; оформление Telegram на устройстве может отличаться.
        </p>
      </section>

      <aside class="editor-panel editor-panel--settings">
        <template v-if="selectedBlock">
          <div class="settings-heading">
            <div>
              <h3>Настройки блока</h3>
              <p class="panel-hint">{{ palette.find((item) => item.type === selectedBlock?.type)?.title }}</p>
            </div>
            <span class="settings-heading__index">{{ selectedBlockIndex + 1 }}</span>
          </div>

          <label v-if="selectedBlock.type !== 'button' && selectedBlock.type !== 'divider'" class="editor-field">
            <span>{{ selectedBlock.type === 'heading' ? 'Заголовок' : 'Название блока' }}</span>
            <input v-model="selectedBlock.title" type="text" maxlength="120" placeholder="Введите заголовок" />
          </label>
          <label v-if="selectedBlock.type === 'heading' || selectedBlock.type === 'text' || selectedBlock.type === 'services'" class="editor-field">
            <span>Текст</span>
            <textarea v-model="selectedBlock.body" rows="5" maxlength="5000" placeholder="Добавьте описание" />
          </label>
          <label v-if="selectedBlock.type === 'image'" class="editor-field">
            <span>Ссылка на изображение</span>
            <input v-model="selectedBlock.url" type="url" maxlength="2048" placeholder="https://example.com/photo.jpg" />
          </label>
          <template v-if="selectedBlock.type === 'button'">
            <label class="editor-field">
              <span>Текст кнопки</span>
              <input v-model="selectedBlock.label" type="text" maxlength="80" placeholder="Записаться" />
            </label>
            <label class="editor-field">
              <span>Страница организации</span>
              <select v-model="selectedBlock.destination">
                <option v-for="destination in buttonDestinations" :key="destination.value" :value="destination.value">
                  {{ destination.label }}
                </option>
              </select>
            </label>
            <p class="panel-hint">Кнопка ведёт только на выбранную страницу этой организации.</p>
          </template>
          <label v-if="selectedBlock.type === 'heading' || selectedBlock.type === 'text'" class="editor-field">
            <span>Выравнивание</span>
            <select v-model="selectedBlock.align">
              <option value="left">По левому краю</option>
              <option value="center">По центру</option>
            </select>
          </label>

          <div class="block-actions">
            <button type="button" :disabled="selectedBlockIndex <= 0" @click="moveSelectedBlock(-1)">↑ Выше</button>
            <button type="button" :disabled="selectedBlockIndex >= page.blocks.length - 1" @click="moveSelectedBlock(1)">↓ Ниже</button>
          </div>
          <button class="remove-block" type="button" @click="removeSelectedBlock">Удалить блок</button>
        </template>
        <div v-else class="settings-empty">
          <h3>Настройки страницы</h3>
          <p class="panel-hint">Выберите блок в предпросмотре, чтобы изменить его содержимое.</p>
        </div>

        <p v-if="publishedAt" class="published-note">
          Опубликовано {{ new Date(publishedAt).toLocaleDateString('ru-RU') }}
        </p>
      </aside>
      </div>
    </template>
  </section>
</template>

<style scoped>
.organization-editor { display: grid; gap: 1rem; min-width: 0; }
.organization-editor__header { align-items: flex-end; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.eyebrow { color: var(--theme-muted); font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .4rem; }
.organization-editor__header h2 { color: var(--theme-text); font-family: var(--theme-heading-font); font-size: clamp(1.45rem, 3vw, 2rem); margin: 0; }
.organization-editor__description { color: var(--theme-muted); margin: .4rem 0 0; max-width: 42rem; }
.organization-editor__actions { align-items: center; display: flex; flex-wrap: wrap; gap: .55rem; }
.organization-editor__publication { color: var(--theme-muted); font-size: .78rem; margin-inline-end: .3rem; }
.editor-button { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .65); color: var(--theme-text); cursor: pointer; font: 650 .8rem var(--theme-body-font); padding: .65rem .8rem; text-decoration: none; }
.editor-button--quiet { color: var(--theme-primary); }
.editor-button--primary { background: var(--theme-primary); border-color: var(--theme-primary); color: var(--theme-page); }
.editor-button:disabled { cursor: wait; opacity: .6; }
.editor-message { background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); color: var(--theme-text); margin: 0; padding: .75rem 1rem; }
.editor-message--error { background: #fff1ef; border-color: #efc3bd; color: #8b3024; }
.editor-loading { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); color: var(--theme-muted); padding: 1rem; }
.draft-manager { align-items: end; background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); box-shadow: var(--theme-shadow); display: grid; gap: .75rem; grid-template-columns: minmax(11rem, 1fr) minmax(11rem, 1fr) auto; padding: .85rem; }
.draft-manager__field { display: grid; gap: .3rem; min-width: 0; }
.draft-manager__field > span { color: var(--theme-muted); font-size: .68rem; font-weight: 700; }
.draft-manager__field select,.draft-manager__field input { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .45); color: var(--theme-text); font: .78rem var(--theme-body-font); min-width: 0; padding: .6rem; width: 100%; }
.draft-manager__actions { display: flex; flex-wrap: wrap; gap: .4rem; }
.draft-manager__actions button { background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .45); color: var(--theme-primary); cursor: pointer; font: 700 .7rem var(--theme-body-font); padding: .6rem .7rem; }
.draft-manager__actions button:disabled { cursor: not-allowed; opacity: .5; }
.draft-manager__unsaved { color: #91621b; font-size: .68rem; grid-column: 1 / -1; margin: -.35rem 0 0; }
.editor-workspace { align-items: start; display: grid; gap: .8rem; grid-template-columns: minmax(12rem, 15rem) minmax(18rem, 1fr) minmax(13rem, 16rem); }
.editor-panel { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); box-shadow: var(--theme-shadow); min-width: 0; padding: .9rem; }
.editor-panel h3 { color: var(--theme-text); font-family: var(--theme-heading-font); font-size: .95rem; margin: 0; }
.template-picker,.block-picker { display: grid; gap: .4rem; }
.template-picker { border-bottom: 1px solid var(--theme-border); margin-bottom: .85rem; padding-bottom: .85rem; }
.page-template { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .55); padding: .6rem; }
.page-template strong { color: var(--theme-text); display: block; font-size: .73rem; }
.page-template p { color: var(--theme-muted); font-size: .64rem; line-height: 1.4; margin: .25rem 0 .45rem; }
.page-template button { background: var(--theme-surface-strong); border: 0; border-radius: calc(var(--theme-radius) * .4); color: var(--theme-primary); cursor: pointer; font: 700 .66rem var(--theme-body-font); padding: .4rem .5rem; }
.page-template button:hover { filter: brightness(.96); }
.panel-hint { color: var(--theme-muted); font-size: .74rem; line-height: 1.45; margin: .35rem 0 .75rem; }
.palette-block { align-items: center; background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .65); color: var(--theme-text); cursor: grab; display: flex; gap: .65rem; margin-top: .45rem; padding: .6rem; text-align: left; width: 100%; }
.palette-block:hover { background: var(--theme-surface-strong); }
.palette-block:active { cursor: grabbing; }
.palette-block__icon { align-items: center; background: var(--theme-surface-strong); border-radius: calc(var(--theme-radius) * .5); color: var(--theme-primary); display: inline-flex; flex: 0 0 2rem; font-weight: 800; height: 2rem; justify-content: center; }
.palette-block strong,.palette-block small,.theme-choice strong,.theme-choice small { display: block; }
.palette-block strong { font-size: .75rem; }
.palette-block small { color: var(--theme-muted); font-size: .64rem; margin-top: .1rem; }
.theme-picker { border-top: 1px solid var(--theme-border); display: grid; gap: .4rem; margin-top: 1rem; padding-top: .9rem; }
.theme-choice { align-items: center; background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .55); color: var(--theme-text); cursor: pointer; display: flex; gap: .55rem; padding: .45rem; text-align: left; }
.theme-choice--active { border: 2px solid var(--theme-primary); }
.theme-choice strong { font-size: .69rem; }
.theme-choice small { color: var(--theme-muted); font-size: .59rem; margin-top: .08rem; }
.theme-choice__swatch { background: var(--theme-page); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .3); display: flex; flex: 0 0 2.5rem; gap: 2px; height: 1.65rem; overflow: hidden; padding: 3px; }
.theme-choice__swatch i { background: var(--theme-primary); border-radius: 2px; display: block; flex: 1; opacity: .85; }
.theme-choice__swatch i:last-child { background: var(--theme-accent); }
.theme-choice--standard { background: #fff; }
.theme-choice--editorial { background: #fffef9; font-family: Georgia, serif; }
.theme-choice--editorial .theme-choice__swatch { background: #f1eee5; border-radius: 0; }
.theme-choice--dark-bento { background: #101b31; color: #edf4ff; }
.theme-choice--dark-bento small { color: #9aa8bc; }
.theme-choice--dark-bento .theme-choice__swatch { background: #071226; }
.theme-choice--friendly { background: #fffdf8; color: #1f3f49; }
.theme-choice--friendly .theme-choice__swatch { background: #edf8f6; border-radius: 10px; }
.theme-choice--brutal { background: #fffdf2; border-radius: 0; box-shadow: 2px 2px 0 #171717; color: #171717; font-family: "Courier New", monospace; }
.theme-choice--brutal .theme-choice__swatch { background: #f4cf2f; border-radius: 0; }
.editor-canvas { min-width: 0; }
.editor-canvas__toolbar { align-items: center; color: var(--theme-muted); display: flex; flex-wrap: wrap; font-size: .75rem; gap: .5rem; justify-content: space-between; margin: 0 0 .5rem; }
.editor-canvas__mode-switch { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: 999px; display: flex; flex-wrap: wrap; gap: .2rem; padding: .2rem; }
.editor-canvas__mode-switch button { background: transparent; border: 0; border-radius: 999px; color: var(--theme-muted); cursor: pointer; font: 650 .67rem var(--theme-body-font); padding: .38rem .55rem; }
.editor-canvas__mode-switch button[aria-pressed="true"] { background: var(--theme-primary); color: var(--theme-page); }
.preview-device { min-width: 0; }
.preview-device--mobile,.preview-device--telegram { background: #17191c; border: 6px solid #17191c; border-radius: 2rem; box-shadow: 0 12px 32px rgb(0 0 0 / .2); margin: 0 auto; max-width: 24rem; overflow: hidden; padding: .55rem .35rem; width: 100%; }
.preview-device--telegram { padding: .25rem .25rem .5rem; }
.page-preview { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); box-shadow: var(--theme-shadow); min-height: 36rem; overflow: hidden; padding: 0 1.2rem 1.2rem; }
.page-preview--mobile,.page-preview--telegram { border-radius: 1.35rem; height: min(72vh, 48rem); min-height: 34rem; overflow-x: hidden; overflow-y: auto; overscroll-behavior: contain; padding: 0 .7rem .8rem; }
.page-preview--mobile .page-preview__nav,.page-preview--telegram .page-preview__nav { margin-inline: -.7rem; padding-inline: .7rem; }
.telegram-preview__chrome { background: #f5f5f5; color: #141414; font-family: Arial, sans-serif; }
.telegram-preview__status { align-items: center; display: flex; font-size: .65rem; font-weight: 700; justify-content: space-between; min-height: 1.35rem; padding: 0 .8rem; }
.telegram-preview__appbar { align-items: center; border-bottom: 1px solid #dedede; display: grid; font-size: .8rem; grid-template-columns: 2rem minmax(0, 1fr) 2rem; min-height: 2.7rem; padding: 0 .55rem; text-align: center; }
.telegram-preview__appbar strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.telegram-preview__back { color: #168acd; font-size: 1.7rem; line-height: 1; text-align: left; }
.telegram-preview__menu { font-size: 1.2rem; letter-spacing: .05em; }
.telegram-preview__home-indicator { background: #f5f5f5; height: .65rem; position: relative; }
.telegram-preview__home-indicator::after { background: #161616; border-radius: 999px; content: ""; height: .22rem; left: 50%; position: absolute; top: .2rem; transform: translateX(-50%); width: 5rem; }
.telegram-preview__note { color: var(--theme-muted); font-size: .65rem; line-height: 1.4; margin: .55rem auto 0; max-width: 24rem; text-align: center; }
.page-preview__nav { align-items: center; border-bottom: 1px solid var(--theme-border); color: var(--theme-text); display: flex; font-size: .8rem; justify-content: space-between; margin: 0 -1.2rem 1rem; padding: .85rem 1.2rem; }
.page-preview__nav a { color: var(--theme-primary); font-size: .75rem; font-weight: 750; text-decoration: none; }
.preview-block { border: 1px solid transparent; border-radius: calc(var(--theme-radius) * .65); color: var(--theme-text); cursor: grab; margin: .25rem 0; padding: 1.2rem; position: relative; text-align: left; }
.preview-block:hover { border-color: var(--theme-border); }
.preview-block--selected { border: 2px solid var(--theme-primary); }
.preview-block--align-center { text-align: center; }
.preview-block--align-center h1,.preview-block--align-center p { margin-left: auto; margin-right: auto; }
.preview-block__handle { color: var(--theme-muted); font-size: .9rem; left: .3rem; opacity: 0; position: absolute; top: .25rem; }
.preview-block:hover .preview-block__handle,.preview-block--selected .preview-block__handle { opacity: .65; }
.preview-block--heading { background: var(--theme-surface-strong); min-height: 12rem; padding: 2rem 1.4rem; }
.preview-block--heading h1 { color: var(--theme-text); font-family: var(--theme-heading-font); font-size: clamp(1.7rem, 4vw, 2.7rem); line-height: 1.05; margin: .35rem 0 .65rem; }
.preview-block--heading p:not(.preview-block__eyebrow),.preview-block--text p,.preview-block--services p { color: var(--theme-muted); line-height: 1.55; margin: 0; max-width: 40rem; }
.preview-block__eyebrow { color: var(--theme-primary); font-size: .65rem; font-weight: 800; letter-spacing: .12em; margin: 0; text-transform: uppercase; }
.preview-block--text h2,.preview-block--services h2 { color: var(--theme-text); font-family: var(--theme-heading-font); font-size: 1.25rem; margin: 0 0 .45rem; }
.preview-block--image { padding: .5rem; }
.preview-block--image img { border-radius: calc(var(--theme-radius) * .55); display: block; max-height: 20rem; object-fit: cover; width: 100%; }
.preview-block__image-placeholder { align-items: center; background: var(--theme-surface-strong); border: 1px dashed var(--theme-border); border-radius: calc(var(--theme-radius) * .55); color: var(--theme-muted); display: flex; justify-content: center; min-height: 11rem; padding: 1rem; text-align: center; }
.preview-block__image-caption { color: var(--theme-muted); font-size: .75rem; margin: .5rem 0 0; }
.preview-block--button,.preview-block--services { text-align: center; }
.preview-cta { background: var(--theme-primary); border-radius: calc(var(--theme-radius) * .55); color: var(--theme-page); display: inline-flex; font-size: .8rem; font-weight: 750; margin-top: .8rem; padding: .7rem 1rem; text-decoration: none; }
.preview-block__divider { border-top: 1px solid var(--theme-border); }
.drop-target { background: transparent; border: 0; color: var(--theme-muted); cursor: copy; display: block; font-size: .6rem; height: .65rem; margin: 0; opacity: .25; overflow: hidden; padding: 0; text-align: center; transition: all .15s ease; width: 100%; }
.drop-target span { opacity: 0; }
.drop-target:hover,.drop-target:focus-visible { background: var(--theme-surface-strong); height: 1.6rem; opacity: 1; }
.drop-target:hover span,.drop-target:focus-visible span { opacity: 1; }
.drop-target--active,.drop-target:hover.drop-target--active { background: transparent; height: .8rem; opacity: 1; overflow: visible; position: relative; z-index: 1; }
.drop-target--active::before { border-top: 3px dashed var(--theme-primary); content: ""; inset-inline: 0; position: absolute; top: 50%; }
.drop-target--active span { background: var(--theme-surface); color: var(--theme-primary); display: inline-block; font-weight: 800; opacity: 1; padding-inline: .45rem; position: relative; }
.page-preview__empty { color: var(--theme-muted); padding: 3rem 1rem; text-align: center; }
.settings-heading { align-items: start; display: flex; justify-content: space-between; }
.settings-heading__index { background: var(--theme-surface-strong); border-radius: 50%; color: var(--theme-primary); font-size: .7rem; padding: .3rem .55rem; }
.editor-field { display: grid; gap: .3rem; margin: .9rem 0; }
.editor-field span { color: var(--theme-muted); font-size: .7rem; font-weight: 700; }
.editor-field input,.editor-field textarea,.editor-field select { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .45); color: var(--theme-text); font: .77rem/1.45 var(--theme-body-font); min-width: 0; padding: .55rem; width: 100%; }
.editor-field textarea { resize: vertical; }
.editor-field input:focus,.editor-field textarea:focus,.editor-field select:focus { border-color: var(--theme-primary); outline: 2px solid color-mix(in srgb, var(--theme-primary) 20%, transparent); }
.block-actions { border-top: 1px solid var(--theme-border); display: flex; gap: .4rem; margin-top: 1rem; padding-top: .8rem; }
.block-actions button,.remove-block { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .45); color: var(--theme-primary); cursor: pointer; font: 650 .7rem var(--theme-body-font); padding: .5rem; }
.block-actions button:disabled { cursor: not-allowed; opacity: .45; }
.remove-block { color: #a23a2d; margin-top: .5rem; width: 100%; }
.published-note { border-top: 1px solid var(--theme-border); color: var(--theme-muted); font-size: .7rem; margin: 1rem 0 0; padding-top: .75rem; }
.settings-empty { padding: .5rem 0; }

:global(:root[data-site-theme="brutal"]) .editor-panel,
:global(:root[data-site-theme="brutal"]) .page-preview {
  border: 3px solid var(--theme-border);
  border-radius: 0;
  box-shadow: 7px 7px 0 var(--theme-border);
}
:global(:root[data-site-theme="brutal"]) .draft-manager,
:global(:root[data-site-theme="brutal"]) .draft-manager__field select,
:global(:root[data-site-theme="brutal"]) .draft-manager__field input,
:global(:root[data-site-theme="brutal"]) .draft-manager__actions button {
  border-radius: 0;
}
:global(:root[data-site-theme="brutal"]) .preview-block,
:global(:root[data-site-theme="brutal"]) .palette-block,
:global(:root[data-site-theme="brutal"]) .page-template,
:global(:root[data-site-theme="brutal"]) .page-template button,
:global(:root[data-site-theme="brutal"]) .theme-choice,
:global(:root[data-site-theme="brutal"]) .editor-button,
:global(:root[data-site-theme="brutal"]) .editor-field input,
:global(:root[data-site-theme="brutal"]) .editor-field textarea,
:global(:root[data-site-theme="brutal"]) .editor-field select {
  border-radius: 0;
}
:global(:root[data-site-theme="brutal"]) .preview-block--heading {
  background: var(--theme-accent);
  border: 3px solid var(--theme-border);
}
:global(:root[data-site-theme="dark-bento"]) .preview-block--heading,
:global(:root[data-site-theme="dark-bento"]) .preview-block--text,
:global(:root[data-site-theme="dark-bento"]) .preview-block--services {
  background: var(--theme-surface-strong);
}
:global(:root[data-site-theme="friendly"]) .preview-block--heading {
  border-radius: 2rem;
}
:global(:root[data-site-theme="editorial"]) .preview-block--heading h1 {
  font-style: italic;
  font-weight: 500;
}

@media (max-width: 1100px) {
  .editor-workspace { grid-template-columns: minmax(11rem, 14rem) minmax(0, 1fr); }
  .editor-panel--settings { grid-column: 1 / -1; }
  .editor-panel--settings:has(.settings-heading) { display: grid; gap: .5rem 1rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .editor-panel--settings:has(.settings-heading) .settings-heading,
  .editor-panel--settings:has(.settings-heading) .block-actions,
  .editor-panel--settings:has(.settings-heading) .remove-block,
  .editor-panel--settings:has(.settings-heading) .published-note { grid-column: 1 / -1; }
}
@media (max-width: 700px) {
  .organization-editor__actions { align-items: stretch; width: 100%; }
  .organization-editor__publication { flex-basis: 100%; }
  .draft-manager { grid-template-columns: 1fr; }
  .draft-manager__actions button { flex: 1; }
  .editor-workspace { display: flex; flex-direction: column; }
  .editor-panel,.editor-canvas { width: 100%; }
  .editor-panel--blocks { display: grid; gap: .4rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .editor-panel--blocks > .template-picker,.editor-panel--blocks > .block-picker,.editor-panel--blocks > .theme-picker { grid-column: 1 / -1; }
  .block-picker { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .block-picker > h3,.block-picker > .panel-hint { grid-column: 1 / -1; }
  .palette-block { margin: 0; }
  .theme-picker { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .theme-picker h3 { grid-column: 1 / -1; }
  .editor-panel--settings:has(.settings-heading) { display: block; }
  .page-preview { padding-inline: .7rem; }
  .page-preview__nav { margin-inline: -.7rem; padding-inline: .7rem; }
  .preview-block--heading { padding: 1.5rem 1rem; }
}
</style>
