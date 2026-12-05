<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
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
  OrganizationPageImageAsset,
  OrganizationPageLayouts,
  OrganizationLocation,
  OrganizationPagePosition,
  OrganizationPageVariant,
} from '@/api/types'
import { SITE_THEMES } from '@/composables/useSiteTheme'
import { useTenantStore } from '@/stores/tenant'
import { useAuthStore } from '@/stores/auth'
import OrganizationBranchMap from '@/features/organization/OrganizationBranchMap.vue'
import { organizationHoursLines } from '@/features/organization/organizationHours'
import { appendClipboardImages } from '@/utils/clipboardImages'

const tenant = useTenantStore()
const auth = useAuthStore()
const page = ref<Pick<OrganizationPageDraft, 'theme' | 'blocks'> & { same_layout: boolean }>({
  theme: 'standard',
  same_layout: true,
  blocks: [],
})
const layouts = ref<OrganizationPageLayouts>({ desktop: [], mobile: [], telegram: [] })
const drafts = ref<OrganizationPageDraft[]>([])
const imageAssets = ref<OrganizationPageImageAsset[]>([])
const locations = ref<OrganizationLocation[]>([])
const selectedDraftId = ref('')
const draftName = ref('')
const loading = ref(true)
const saving = ref(false)
const publishing = ref(false)
const creatingDraft = ref(false)
const deletingDraft = ref(false)
const uploadingImage = ref(false)
const replacingImageId = ref<string | null>(null)
const deletingImageId = ref<string | null>(null)
const imageRevision = ref(0)
const error = ref('')
const notice = ref('')
const publishedAt = ref<string | null>(null)
const hasPublishedPage = ref(false)
const selectedBlockId = ref('')
const previewElement = ref<HTMLElement | null>(null)
const draggedBlockIndex = ref<number | null>(null)
const draggedBlockType = ref<OrganizationPageBlockType | null>(null)
const dragOverIndex = ref<number | null>(null)
const dragOverPosition = ref<OrganizationPagePosition>('full')
const dragOverRowId = ref<string | null>(null)
const dragOverPartnerIndex = ref<number | null>(null)
const dragPreviewStyle = ref<Record<string, string>>({})
const schematicBlockStyles = ref<Record<string, Record<string, string>>>({})
const dragOriginalBlockBounds = ref<Record<string, Omit<DragBlockBounds, 'right' | 'bottom'>>>({})
const previewMode = ref<'desktop' | 'mobile' | 'telegram'>('desktop')
const activePanelTab = ref<'blocks' | 'media' | 'style' | 'templates'>('blocks')
const activeEditorDrawer = ref<'blocks' | 'settings' | null>(null)
const isDragInProgress = computed(() => draggedBlockIndex.value !== null || draggedBlockType.value !== null)
const isLayoutReadOnly = computed(() =>
  page.value.same_layout && previewMode.value !== 'desktop',
)
const shakingTarget = ref<string | null>(null)
const DRAG_SCROLL_EDGE_SIZE = 88
const DRAG_SCROLL_MAX_STEP = 18
let dragPointerPosition: { x: number; y: number } | null = null
let dragScrollFrame: number | null = null
const MAX_BLOCKS = 30
const MAX_IMAGES = 5
const variantNames: Record<OrganizationPageVariant, string> = {
  desktop: 'Десктоп',
  mobile: 'Мобильный',
  telegram: 'Telegram WebApp',
}
const positionNames: Record<OrganizationPagePosition, string> = {
  left: 'слева',
  right: 'справа',
  full: 'на всю ширину',
}
const dragPreviewLabel = computed(() => {
  const rowPlacement = dragOverPartnerIndex.value === null
    ? 'отдельный уровень'
    : 'на уровне соседнего блока'
  const label = `Расположение: ${positionNames[dragOverPosition.value]} · ${rowPlacement}`
  return previewMode.value === 'desktop' || dragOverPosition.value === 'full'
    ? label
    : `${label}; в этом предпросмотре он займёт всю ширину`
})

function toggleEditorDrawer(panel: 'blocks' | 'settings'): void {
  activeEditorDrawer.value = activeEditorDrawer.value === panel ? null : panel
}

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
  { type: 'image', icon: '▧', title: 'Изображение', description: 'Загрузить фото' },
  { type: 'button', icon: '▱', title: 'Кнопка', description: 'Переход на страницу организации' },
  { type: 'services', icon: '▦', title: 'Услуги', description: 'Переход к списку услуг' },
  { type: 'divider', icon: '—', title: 'Разделитель', description: 'Визуальный отступ' },
  { type: 'contacts', icon: '☎', title: 'Контакты', description: 'Телефон, email, адрес' },
  { type: 'hours', icon: '◷', title: 'Часы работы', description: 'График организации' },
  { type: 'map', icon: '⌖', title: 'Филиалы на карте', description: 'Адреса действующих филиалов' },
  { type: 'gallery', icon: '▧', title: 'Галерея', description: 'Подборка загруженных фото' },
]

function blockTypeLabel(type: OrganizationPageBlockType): string {
  return palette.find((item) => item.type === type)?.title ?? 'Блок'
}

type PageTemplateBlock = Omit<OrganizationPageBlock, 'id'>
type DragBlockBounds = {
  top: number
  right: number
  bottom: number
  left: number
  width: number
  height: number
}

const pageTemplates = computed(() => {
  const organizationName = tenant.tenant?.name ?? 'Наша организация'

  return [
    {
      id: 'business-card',
      title: 'Визитка',
      description: 'Информация, услуги, график, контакты и запись.',
      blocks: [
        {
          type: 'heading',
          title: organizationName,
          body: 'Расскажите о вашем подходе и о том, чем вы можете помочь клиентам.',
          url: null,
          label: null,
          align: 'left',
          position: 'full',
        },
        {
          type: 'image',
          title: 'Главное фото',
          body: null,
          url: null,
          label: null,
          align: null,
          position: 'full',
        },
        {
          type: 'services',
          title: 'Наши услуги',
          body: 'Добавьте краткую информацию о направлениях и предложениях.',
          url: null,
          label: null,
          align: 'left',
          position: 'left',
        },
        {
          type: 'contacts',
          title: 'Свяжитесь с нами',
          body: null,
          url: null,
          label: null,
          align: 'left',
          phone: null,
          email: null,
          address: null,
          position: 'right',
        },
        {
          type: 'hours',
          title: 'Часы работы',
          body: 'Пн–Пт: 09:00–18:00\nСб–Вс: выходной',
          url: null,
          label: null,
          align: 'left',
          position: 'left',
        },
        {
          type: 'map',
          title: 'Как нас найти',
          body: null,
          url: null,
          label: null,
          align: 'left',
          location_ids: null,
          position: 'right',
        },
        {
          type: 'divider',
          title: null,
          body: null,
          url: null,
          label: null,
          align: null,
          position: 'full',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'reviews',
          label: 'Отзывы клиентов',
          align: 'left',
          position: 'left',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'booking',
          label: 'Записаться',
          align: 'left',
          position: 'right',
        },
      ] satisfies PageTemplateBlock[],
    },
    {
      id: 'services',
      title: 'Услуги и запись',
      description: 'Структура с направлениями, графиком и понятным следующим шагом.',
      blocks: [
        {
          type: 'heading',
          title: 'Выберите услугу и удобное время',
          body: 'Познакомьтесь с направлениями работы и запишитесь онлайн.',
          url: null,
          label: null,
          align: 'center',
          position: 'full',
        },
        {
          type: 'services',
          title: 'Наши услуги',
          body: 'Опишите основные услуги и помогите клиентам выбрать подходящую.',
          url: null,
          label: null,
          align: 'left',
          position: 'left',
        },
        {
          type: 'hours',
          title: 'Когда мы работаем',
          body: 'Пн–Пт: 09:00–18:00\nСб: 10:00–15:00\nВс: выходной',
          url: null,
          label: null,
          align: 'left',
          position: 'right',
        },
        {
          type: 'text',
          title: 'Как проходит запись',
          body: 'Выберите услугу, специалиста и подходящее время. Подтверждение придёт после оформления записи.',
          url: null,
          label: null,
          align: 'left',
          position: 'left',
        },
        {
          type: 'contacts',
          title: 'Остались вопросы?',
          body: null,
          url: null,
          label: null,
          align: 'left',
          phone: null,
          email: null,
          address: null,
          position: 'right',
        },
        {
          type: 'map',
          title: 'Мы на карте',
          body: null,
          url: null,
          label: null,
          align: 'left',
          location_ids: null,
          position: 'full',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'booking',
          label: 'Перейти к записи',
          align: 'left',
          position: 'left',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'reviews',
          label: 'Читать отзывы',
          align: 'left',
          position: 'right',
        },
      ] satisfies PageTemplateBlock[],
    },
    {
      id: 'photo-story',
      title: 'Фото и история',
      description: 'Визуальная история организации, галерея и контактная информация.',
      blocks: [
        {
          type: 'heading',
          title: organizationName,
          body: 'Расскажите о месте, куда хочется вернуться.',
          url: null,
          label: null,
          align: 'left',
          position: 'full',
        },
        {
          type: 'gallery',
          title: 'Наше пространство',
          body: null,
          url: null,
          image_ids: [],
          label: null,
          align: null,
          position: 'full',
        },
        {
          type: 'text',
          title: 'Наша история',
          body: 'Расскажите о своей команде, ценностях и внимании к клиентам.',
          url: null,
          label: null,
          align: 'left',
          position: 'left',
        },
        {
          type: 'contacts',
          title: 'Будем на связи',
          body: null,
          url: null,
          label: null,
          align: 'left',
          phone: null,
          email: null,
          address: null,
          position: 'right',
        },
        {
          type: 'hours',
          title: 'Часы работы',
          body: 'Пн–Пт: 09:00–18:00\nСб–Вс: по записи',
          url: null,
          label: null,
          align: 'left',
          position: 'left',
        },
        {
          type: 'map',
          title: 'Как добраться',
          body: null,
          url: null,
          label: null,
          align: 'left',
          location_ids: null,
          position: 'right',
        },
        {
          type: 'divider',
          title: null,
          body: null,
          url: null,
          label: null,
          align: null,
          position: 'full',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'booking',
          label: 'Записаться',
          align: 'left',
          position: 'left',
        },
        {
          type: 'button',
          title: null,
          body: null,
          url: null,
          destination: 'reviews',
          label: 'Отзывы',
          align: 'left',
          position: 'right',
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
    || page.value.theme !== saved.theme
    || page.value.same_layout !== (saved.same_layout ?? true)
    || JSON.stringify(currentLayouts()) !== JSON.stringify(normalizedLayouts(saved.layouts, saved.blocks))
})

function normalizeBlock(block: OrganizationPageBlock): OrganizationPageBlock {
  const normalized: OrganizationPageBlock = {
    ...block,
    position: block.position ?? 'full',
    row_id: block.row_id ?? null,
    hours_mode: block.type === 'hours' ? block.hours_mode ?? 'manual' : block.hours_mode,
    image_ids: block.type === 'gallery' ? [...(block.image_ids ?? [])] : block.image_ids,
  }
  if (block.type === 'button') {
    normalized.url = null
    normalized.destination = block.destination ?? 'booking'
  }
  return normalized
}

function cloneBlocks(blocks: OrganizationPageBlock[]): OrganizationPageBlock[] {
  return blocks.map((block) => {
    const normalized = normalizeBlock(block)
    normalized.row_id = normalized.row_id || normalized.id
    return normalized
  })
}

function normalizedLayouts(
  value: Partial<OrganizationPageLayouts> | undefined,
  legacyBlocks: OrganizationPageBlock[] = [],
): OrganizationPageLayouts {
  const desktop = value?.desktop ?? legacyBlocks

  return {
    desktop: cloneBlocks(desktop),
    mobile: cloneBlocks(value?.mobile ?? desktop),
    telegram: cloneBlocks(value?.telegram ?? desktop),
  }
}

function applyLayoutSharing(
  value: OrganizationPageLayouts,
  sourceVariant: OrganizationPageVariant,
  sameLayout: boolean,
): OrganizationPageLayouts {
  if (sameLayout) {
    value.mobile = cloneBlocks(value.desktop)
    value.telegram = cloneBlocks(value.desktop)
  } else if (sourceVariant === 'mobile' || sourceVariant === 'telegram') {
    const source = value[sourceVariant]
    const otherMobileVariant = sourceVariant === 'mobile' ? 'telegram' : 'mobile'
    value[otherMobileVariant] = cloneBlocks(source)
  }

  return value
}

function currentLayouts(): OrganizationPageLayouts {
  const value = {
    ...normalizedLayouts(layouts.value),
    [previewMode.value]: cloneBlocks(page.value.blocks),
  }
  return applyLayoutSharing(value, previewMode.value, page.value.same_layout)
}

function loadDraft(draft: OrganizationPageDraft, selectFirstBlock = false): void {
  selectedDraftId.value = draft.id
  draftName.value = draft.name
  const sameLayout = draft.same_layout ?? true
  layouts.value = applyLayoutSharing(
    normalizedLayouts(draft.layouts, draft.blocks),
    'desktop',
    sameLayout,
  )
  page.value = {
    theme: draft.theme,
    same_layout: sameLayout,
    blocks: cloneBlocks(layouts.value[previewMode.value]),
  }
  if (selectFirstBlock && !sameLayout) selectedBlockId.value = page.value.blocks[0]?.id ?? ''
  else selectedBlockId.value = ''
}

function setPreviewMode(mode: OrganizationPageVariant): void {
  if (mode === previewMode.value) return

  layouts.value = currentLayouts()
  previewMode.value = mode
  page.value = {
    theme: page.value.theme,
    same_layout: page.value.same_layout,
    blocks: cloneBlocks(layouts.value[mode]),
  }
  selectedBlockId.value = ''
}

function updateLayoutSharing(): void {
  layouts.value = currentLayouts()
  page.value.blocks = cloneBlocks(layouts.value[previewMode.value])
  selectedBlockId.value = ''
}

function shakeLockedTarget(target: string): void {
  if (!isLayoutReadOnly.value) return

  shakingTarget.value = null
  window.requestAnimationFrame(() => {
    shakingTarget.value = target
  })
}

function handlePreviewBlockClick(block: OrganizationPageBlock): void {
  if (isLayoutReadOnly.value) {
    shakeLockedTarget(`block:${block.id}`)
    return
  }

  chooseBlock(block)
}

function imageSource(imageId: string): string {
  const slug = encodeURIComponent(tenant.slug ?? '')
  return `/api/v1/organization-page/images/${encodeURIComponent(imageId)}?tenant=${slug}&v=${imageRevision.value}`
}

function isImageUsedLocally(imageId: string): boolean {
  const blockUsesImage = (block: OrganizationPageBlock): boolean =>
    block.image_id === imageId || (block.image_ids ?? []).includes(imageId)
  const draftUsesImage = drafts.value.some((draft) => {
    const draftLayouts = normalizedLayouts(draft.layouts, draft.blocks)
    return Object.values(draftLayouts).some((blocks) => blocks.some(blockUsesImage))
  })

  return draftUsesImage
    || Object.values(currentLayouts()).some((blocks) => blocks.some(blockUsesImage))
}

function selectImageForBlock(imageId: string): void {
  if (!selectedBlock.value) return
  error.value = ''
  if (selectedBlock.value.type === 'image') {
    selectedBlock.value.image_id = imageId
    selectedBlock.value.url = null
    notice.value = 'Изображение выбрано. Сохраните черновик, чтобы применить изменение.'
    return
  }
  if (selectedBlock.value.type !== 'gallery') return

  const imageIds = selectedBlock.value.image_ids ?? []
  if (imageIds.includes(imageId)) {
    selectedBlock.value.image_ids = imageIds.filter((id) => id !== imageId)
  } else if (imageIds.length < MAX_IMAGES) {
    selectedBlock.value.image_ids = [...imageIds, imageId]
  } else {
    error.value = `В одной галерее можно выбрать не более ${MAX_IMAGES} изображений.`
    return
  }
  notice.value = 'Состав галереи изменён. Сохраните черновик, чтобы применить изменение.'
}

async function uploadImageFile(file: File): Promise<void> {
  if (!file || imageAssets.value.length >= MAX_IMAGES) return

  const form = new FormData()
  form.append('image', file)
  uploadingImage.value = true
  error.value = ''
  try {
    const response = await api.post<ApiResponse<{ image: string; images: OrganizationPageImageAsset[] }>>(
      '/manage/organization-page/images',
      form,
    )
    imageAssets.value = response.data.data.images
    imageRevision.value += 1
    if (selectedBlock.value?.type === 'image' || selectedBlock.value?.type === 'gallery') {
      selectImageForBlock(response.data.data.image)
    }
    notice.value = `Изображение «${file.name}» загружено в общую библиотеку организации.`
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить изображение.').message
  } finally {
    uploadingImage.value = false
  }
}

async function uploadImage(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file) await uploadImageFile(file)
}

async function uploadPastedImages(files: File[]): Promise<void> {
  for (const file of files) {
    await uploadImageFile(file)
    if (error.value) return
  }
}

function pasteLibraryImages(event: ClipboardEvent): void {
  if (uploadingImage.value) {
    event.preventDefault()
    error.value = 'Дождитесь завершения загрузки изображения.'
    return
  }

  appendClipboardImages(event, {
    currentCount: imageAssets.value.length,
    maxCount: MAX_IMAGES,
    onFiles: (files) => { void uploadPastedImages(files) },
    onError: (message) => { error.value = message },
  })
}

async function replaceImageFile(asset: OrganizationPageImageAsset, file: File): Promise<void> {
  if (!file) return

  const form = new FormData()
  form.append('image', file)
  replacingImageId.value = asset.id
  error.value = ''
  try {
    const response = await api.put<ApiResponse<{ images: OrganizationPageImageAsset[] }>>(
      `/manage/organization-page/images/${asset.id}`,
      form,
    )
    imageAssets.value = response.data.data.images
    imageRevision.value += 1
    notice.value = `Файл «${file.name}» заменил выбранное изображение во всех вариантах.`
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось заменить изображение.').message
  } finally {
    replacingImageId.value = null
  }
}

async function replaceImage(asset: OrganizationPageImageAsset, event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file) await replaceImageFile(asset, file)
}

function pasteReplacementImage(event: ClipboardEvent, asset: OrganizationPageImageAsset): void {
  if (replacingImageId.value === asset.id) {
    event.preventDefault()
    error.value = 'Дождитесь завершения замены изображения.'
    return
  }

  appendClipboardImages(event, {
    currentCount: 0,
    maxCount: 1,
    onFiles: (files) => { void replaceImageFile(asset, files[0]) },
    onError: (message) => { error.value = message },
  })
}

async function deleteImage(asset: OrganizationPageImageAsset): Promise<void> {
  if (asset.in_use || isImageUsedLocally(asset.id)) return
  if (!window.confirm('Удалить изображение из общей библиотеки организации?')) return

  deletingImageId.value = asset.id
  error.value = ''
  try {
    const response = await api.delete<ApiResponse<{ images: OrganizationPageImageAsset[] }>>(
      `/manage/organization-page/images/${asset.id}`,
    )
    imageAssets.value = response.data.data.images
    imageRevision.value += 1
    notice.value = 'Изображение удалено.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось удалить изображение.').message
  } finally {
    deletingImageId.value = null
  }
}

function activeLocations(): OrganizationLocation[] {
  return locations.value.filter((location) => location.is_active)
}

function hoursLocations(block: OrganizationPageBlock): OrganizationLocation[] {
  const active = activeLocations()
  if (block.location_ids == null) return active

  return active.filter((location) => block.location_ids?.includes(location.id))
}

function locationsForMap(locationIds: number[] | null | undefined): OrganizationLocation[] {
  const active = activeLocations()
  if (locationIds == null) return active

  return active.filter((location) => locationIds.includes(location.id))
}

function toggleAllLocations(block: OrganizationPageBlock, event: Event): void {
  if (block.type !== 'map' && block.type !== 'hours') return
  block.location_ids = (event.target as HTMLInputElement).checked ? null : []
}

function toggleBlockLocation(
  block: OrganizationPageBlock,
  locationId: number,
  event: Event,
): void {
  if (block.type !== 'map' && block.type !== 'hours') return

  const selectedIds = new Set(block.location_ids ?? activeLocations().map((location) => location.id))
  if ((event.target as HTMLInputElement).checked) selectedIds.add(locationId)
  else selectedIds.delete(locationId)
  block.location_ids = [...selectedIds]
}

function mapNeedsCoordinates(block: OrganizationPageBlock): boolean {
  return block.type === 'map' && locationsForMap(block.location_ids).some(
    (location) => location.latitude === null || location.longitude === null,
  )
}

async function refreshImages(): Promise<void> {
  try {
    const response = await api.get<ApiResponse<{ images: OrganizationPageImageAsset[] }>>(
      '/manage/organization-page/images',
    )
    imageAssets.value = response.data.data.images
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось обновить библиотеку изображений.').message
  }
}

function blockPosition(position: OrganizationPagePosition | null | undefined): string {
  return `preview-block--position-${position ?? 'full'}`
}

function needsColumnStartClear(index: number): boolean {
  const block = page.value.blocks[index]
  if (!block || block.position === 'full') return false

  const rowBlocks = page.value.blocks.filter((candidate) => candidate.row_id === block.row_id)
  const firstRowIndex = page.value.blocks.findIndex((candidate) => candidate.row_id === block.row_id)
  const isPairedRow = rowBlocks.length === 2
    && page.value.blocks[firstRowIndex + 1]?.row_id === block.row_id
    && rowBlocks.some((candidate) => candidate.position !== block.position && candidate.position !== 'full')
  if (isPairedRow) return false

  const previousFullBlock = page.value.blocks
    .slice(0, index)
    .map((candidate, candidateIndex) => ({ candidate, candidateIndex }))
    .filter(({ candidate }) => candidate.position === 'full')
    .pop()?.candidateIndex ?? -1

  return !page.value.blocks
    .slice(previousFullBlock + 1, index)
    .some((candidate) => candidate.position === block.position)
}

function needsDropTargetRowStart(): boolean {
  if (dragOverPosition.value === 'full' || dragOverPartnerIndex.value !== null) return false

  const sourceIndex = draggedBlockIndex.value
  const insertionIndex = dragOverIndex.value ?? page.value.blocks.length
  const blocks = sourceIndex === null
    ? page.value.blocks
    : page.value.blocks.filter((_, index) => index !== sourceIndex)
  const adjustedInsertionIndex = sourceIndex !== null && sourceIndex < insertionIndex
    ? insertionIndex - 1
    : insertionIndex
  const previousFullBlock = blocks
    .slice(0, adjustedInsertionIndex)
    .map((block, index) => ({ block, index }))
    .filter(({ block }) => block.position === 'full')
    .pop()?.index ?? -1

  return !blocks
    .slice(previousFullBlock + 1, adjustedInsertionIndex)
    .some((block) => block.position === dragOverPosition.value)
}

function cloneTemplate(template: (typeof pageTemplates.value)[number]): void {
  const templateBlocks: OrganizationPageBlock[] = template.blocks.map((block) => ({
    ...block,
    id: crypto.randomUUID(),
  }))
  for (let index = 0; index < templateBlocks.length - 1; index++) {
    const block = templateBlocks[index]
    const next = templateBlocks[index + 1]
    if ((block.position === 'left' && next.position === 'right')
      || (block.position === 'right' && next.position === 'left')) {
      block.row_id = block.id
      next.row_id = block.id
      index++
    }
  }
  page.value.blocks = cloneBlocks(templateBlocks)
  selectedBlockId.value = page.value.blocks[0]?.id ?? ''
  error.value = ''
  notice.value = `Шаблон «${template.title}» применён к варианту «${variantNames[previewMode.value]}». Сохраните черновик, чтобы не потерять изменения.`
}

function applyTemplate(template: (typeof pageTemplates.value)[number]): void {
  const confirmed = window.confirm(
    `Шаблон «${template.title}» заменит все блоки варианта «${variantNames[previewMode.value]}». Продолжить?`,
  )
  if (!confirmed) return

  cloneTemplate(template)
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
      image_id: null,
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
    contacts: {
      type,
      title: 'Контакты',
      body: null,
      url: null,
      phone: null,
      email: null,
      address: null,
      label: null,
      align: 'left',
    },
    hours: {
      type,
      title: 'Часы работы',
      body: 'Пн–Пт: 09:00–18:00\nСб–Вс: выходной',
      hours_mode: 'weekdays_weekends',
      url: null,
      label: null,
      align: 'left',
    },
    map: {
      type,
      title: 'Как нас найти',
      body: null,
      url: null,
      location_ids: null,
      label: null,
      align: 'left',
    },
    gallery: {
      type,
      title: 'Галерея',
      body: null,
      url: null,
      image_ids: [],
      label: null,
      align: null,
    },
  }

  const id = crypto.randomUUID()
  return normalizeBlock({ id, row_id: id, ...content[type] })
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
function chooseBlock(block: OrganizationPageBlock): void {
  selectedBlockId.value = block.id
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

function captureSchematicBlockStyles(): void {
  const preview = previewElement.value
  if (!preview) return

  const styles: Record<string, Record<string, string>> = {}
  const originalBounds: Record<string, Omit<DragBlockBounds, 'right' | 'bottom'>> = {}
  const blockElements = Array.from(preview.querySelectorAll<HTMLElement>('.preview-block'))
  const previewBounds = preview.getBoundingClientRect()

  for (const element of blockElements) {
    const block = page.value.blocks[Number(element.dataset.blockIndex)]
    if (!block) continue

    const bounds = element.getBoundingClientRect()
    const top = bounds.top - previewBounds.top - preview.clientTop + preview.scrollTop
    const left = bounds.left - previewBounds.left - preview.clientLeft + preview.scrollLeft
    styles[block.id] = {
      boxSizing: 'border-box',
      height: `${bounds.height}px`,
      left: `${left}px`,
      margin: '0',
      position: 'absolute',
      top: `${top}px`,
      width: `${bounds.width}px`,
      zIndex: '1',
    }
    originalBounds[block.id] = {
      top,
      left,
      width: bounds.width,
      height: bounds.height,
    }
  }

  dragOriginalBlockBounds.value = originalBounds
  schematicBlockStyles.value = styles
}

function getDragBaselineBounds(
  element: HTMLElement,
  preview: HTMLElement,
  previewBounds: DOMRect,
): DragBlockBounds {
  const index = Number(element.dataset.blockIndex)
  const block = page.value.blocks[index]
  const originalBounds = block ? dragOriginalBlockBounds.value[block.id] : undefined
  if (!originalBounds) {
    const bounds = element.getBoundingClientRect()
    return {
      top: bounds.top,
      right: bounds.right,
      bottom: bounds.bottom,
      left: bounds.left,
      width: bounds.width,
      height: bounds.height,
    }
  }

  const top = previewBounds.top + preview.clientTop + originalBounds.top - preview.scrollTop
  const left = previewBounds.left + preview.clientLeft + originalBounds.left - preview.scrollLeft
  return {
    top,
    right: left + originalBounds.width,
    bottom: top + originalBounds.height,
    left,
    width: originalBounds.width,
    height: originalBounds.height,
  }
}

function updateDragLayout(contentWidth: number, paddingLeft: number): void {
  const isMobile = previewMode.value !== 'desktop'
  const sourceIndex = draggedBlockIndex.value
  const items = page.value.blocks.flatMap((block, index) => {
    if (sourceIndex === index) return []

    const bounds = dragOriginalBlockBounds.value[block.id]
    if (!bounds) return []

    const position = isMobile ? 'full' : block.position ?? 'full'
    const width = position === 'full'
      ? contentWidth
      : Math.min(bounds.width, contentWidth / 2 - 6.4)

    return [{
      id: block.id,
      rowId: block.row_id ?? block.id,
      position,
      width,
      height: bounds.height,
      placeholder: false,
    }]
  })

  const insertionIndex = Math.max(0, Math.min(
    items.length,
    (dragOverIndex.value ?? page.value.blocks.length)
      - (sourceIndex !== null && sourceIndex < (dragOverIndex.value ?? page.value.blocks.length) ? 1 : 0),
  ))
  const markerPosition = isMobile ? 'full' : dragOverPosition.value
  const markerWidth = Number.parseFloat(dragPreviewStyle.value.width ?? '') || contentWidth
  const markerHeight = Number.parseFloat(dragPreviewStyle.value.height ?? '') || 120
  const markerRowId = dragOverPartnerIndex.value === null
    ? '__drag-placeholder__'
    : dragOverRowId.value ?? '__drag-placeholder__'
  items.splice(insertionIndex, 0, {
    id: '__drag-placeholder__',
    rowId: markerRowId,
    position: markerPosition,
    width: markerWidth,
    height: markerHeight,
    placeholder: true,
  })

  const rowCounts = new Map<string, number>()
  for (const item of items) {
    rowCounts.set(item.rowId, (rowCounts.get(item.rowId) ?? 0) + 1)
  }

  const originalTops = Object.values(dragOriginalBlockBounds.value).map((bounds) => bounds.top)
  const startTop = originalTops.length ? Math.min(...originalTops) : 0
  const gap = 8
  const columnBottoms = { left: startTop, right: startTop }
  const styles: Record<string, Record<string, string>> = {}

  const placeItem = (item: typeof items[number], top: number): void => {
    const left = item.position === 'right'
      ? paddingLeft + contentWidth - item.width
      : paddingLeft
    const style = {
      boxSizing: 'border-box',
      height: `${item.height}px`,
      left: `${left}px`,
      margin: '0',
      position: 'absolute',
      top: `${top}px`,
      width: `${item.width}px`,
      zIndex: item.placeholder ? '2' : '1',
    }

    if (item.placeholder) dragPreviewStyle.value = style
    else styles[item.id] = style
  }

  let index = 0
  while (index < items.length) {
    const item = items[index]
    if (!item) break

    if (item.position === 'full') {
      const top = Math.max(columnBottoms.left, columnBottoms.right)
      placeItem(item, top)
      const bottom = top + item.height + gap
      columnBottoms.left = bottom
      columnBottoms.right = bottom
      index++
      continue
    }

    const side = item.position
    const next = items[index + 1]
    const isPaired = Boolean(
      next
      && next.rowId === item.rowId
      && rowCounts.get(item.rowId) === 2
      && next.position !== 'full'
      && next.position !== side,
    )

    if (isPaired && next) {
      const top = Math.max(columnBottoms.left, columnBottoms.right)
      placeItem(item, top)
      placeItem(next, top)
      columnBottoms.left = top + (item.position === 'left' ? item.height : next.height) + gap
      columnBottoms.right = top + (item.position === 'right' ? item.height : next.height) + gap
      index += 2
      continue
    }

    const top = item.placeholder && needsDropTargetRowStart()
      ? Math.max(columnBottoms.left, columnBottoms.right)
      : columnBottoms[side]
    placeItem(item, top)
    columnBottoms[side] = top + item.height + gap
    index++
  }

  schematicBlockStyles.value = styles
}

function getEdgeScrollStep(position: number, start: number, end: number): number {
  const edgeSize = Math.min(DRAG_SCROLL_EDGE_SIZE, (end - start) / 3)
  if (edgeSize <= 0) return 0

  if (position < start + edgeSize) {
    return -Math.max(1, Math.ceil(((start + edgeSize - position) / edgeSize) * DRAG_SCROLL_MAX_STEP))
  }

  if (position > end - edgeSize) {
    return Math.max(1, Math.ceil(((position - (end - edgeSize)) / edgeSize) * DRAG_SCROLL_MAX_STEP))
  }

  return 0
}

function trackDragPointer(event: DragEvent): void {
  if (!isDragInProgress.value) return

  dragPointerPosition = { x: event.clientX, y: event.clientY }
  if (dragScrollFrame === null) {
    dragScrollFrame = window.requestAnimationFrame(scrollAtDragEdge)
  }
}

function scrollAtDragEdge(): void {
  dragScrollFrame = null
  const pointer = dragPointerPosition
  const preview = previewElement.value
  if (!pointer || !preview || !isDragInProgress.value) return

  const bounds = preview.getBoundingClientRect()
  const insidePreview = pointer.x >= bounds.left
    && pointer.x <= bounds.right
    && pointer.y >= bounds.top
    && pointer.y <= bounds.bottom
  if (!insidePreview || preview.scrollHeight <= preview.clientHeight) return

  const step = getEdgeScrollStep(pointer.y, bounds.top, bounds.bottom)
  const previousScrollTop = preview.scrollTop
  if (step !== 0) preview.scrollTop += step
  if (preview.scrollTop !== previousScrollTop) {
    dragScrollFrame = window.requestAnimationFrame(scrollAtDragEdge)
  }
}

function stopDragAutoScroll(): void {
  dragPointerPosition = null
  if (dragScrollFrame !== null) {
    window.cancelAnimationFrame(dragScrollFrame)
    dragScrollFrame = null
  }
}

function startPaletteDrag(event: DragEvent, type: OrganizationPageBlockType): void {
  if (isLayoutReadOnly.value) {
    event.preventDefault()
    return
  }

  captureSchematicBlockStyles()
  draggedBlockType.value = type
  dragOverIndex.value = null
  dragOverPosition.value = 'full'
  dragOverRowId.value = null
  dragOverPartnerIndex.value = null
  dragPreviewStyle.value = {}
  event.dataTransfer?.setData('text/plain', type)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'copy'
}

function startBlockDrag(event: DragEvent, index: number): void {
  if (isLayoutReadOnly.value) {
    event.preventDefault()
    return
  }

  captureSchematicBlockStyles()
  draggedBlockIndex.value = index
  dragOverIndex.value = null
  dragOverPosition.value = page.value.blocks[index]?.position ?? 'full'
  dragOverRowId.value = null
  dragOverPartnerIndex.value = null
  dragPreviewStyle.value = {}
  event.dataTransfer?.setData('text/plain', String(index))
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}

function updateDropPosition(event: DragEvent): void {
  if (isLayoutReadOnly.value) return
  event.preventDefault()
  if (!draggedBlockType.value && draggedBlockIndex.value === null) return

  const preview = event.currentTarget as HTMLElement
  const blockElements = Array.from(preview.querySelectorAll<HTMLElement>('.preview-block'))
  const visibleBlocks = blockElements.filter((block) => !block.classList.contains('preview-block--dragging'))
  const previewBounds = preview.getBoundingClientRect()
  const previewStyles = window.getComputedStyle(preview)
  const paddingLeft = Number.parseFloat(previewStyles.paddingLeft) || 0
  const paddingRight = Number.parseFloat(previewStyles.paddingRight) || 0
  const contentWidth = Math.max(1, preview.clientWidth - paddingLeft - paddingRight)
  const relativeX = (event.clientX - previewBounds.left - paddingLeft) / contentWidth

  if (relativeX <= 0.32) dragOverPosition.value = 'left'
  else if (relativeX >= 0.68) dragOverPosition.value = 'right'
  else dragOverPosition.value = 'full'

  const partnerPosition = dragOverPosition.value === 'left'
    ? 'right'
    : dragOverPosition.value === 'right'
      ? 'left'
      : null
  const potentialPartner = partnerPosition
    ? visibleBlocks.find((block) => {
        if (!block.classList.contains(`preview-block--position-${partnerPosition}`)) return false
        const bounds = getDragBaselineBounds(block, preview, previewBounds)
        const snapDistance = Math.max(14, Math.min(28, bounds.height * 0.18))
        return Math.abs(event.clientY - (bounds.top + bounds.height / 2)) <= snapDistance
      })
    : undefined
  const partnerRowId = potentialPartner?.dataset.rowId
  const rowAlreadyHasPosition = partnerRowId
    ? visibleBlocks.some((block) =>
        block.dataset.rowId === partnerRowId
        && block.classList.contains(`preview-block--position-${dragOverPosition.value}`))
    : false
  const partnerBounds = potentialPartner
    ? getDragBaselineBounds(potentialPartner, preview, previewBounds)
    : undefined
  const targetSideOccupied = partnerBounds
    ? visibleBlocks.some((block) => {
        if (!block.classList.contains(`preview-block--position-${dragOverPosition.value}`)) return false
        const bounds = getDragBaselineBounds(block, preview, previewBounds)
        return bounds.top < partnerBounds.bottom && bounds.bottom > partnerBounds.top
      })
    : false
  const partnerBlock = rowAlreadyHasPosition || targetSideOccupied ? undefined : potentialPartner
  dragOverPartnerIndex.value = partnerBlock ? Number(partnerBlock.dataset.blockIndex) : null
  dragOverRowId.value = partnerBlock?.dataset.rowId ?? null

  const preferredBlocks = dragOverPosition.value === 'full'
    ? visibleBlocks
    : visibleBlocks.filter((block) =>
        block.classList.contains(`preview-block--position-${dragOverPosition.value}`)
        || block.classList.contains('preview-block--position-full'))
  const isBelowPointer = (block: HTMLElement): boolean => {
    const bounds = getDragBaselineBounds(block, preview, previewBounds)
    return event.clientY < bounds.top + bounds.height / 2
  }
  const insertionBlock = partnerBlock ?? preferredBlocks.find(isBelowPointer) ?? visibleBlocks.find(isBelowPointer)

  dragOverIndex.value = insertionBlock
    ? Number(insertionBlock.dataset.blockIndex)
    : page.value.blocks.length

  const sourceHeight = draggedBlockIndex.value === null
    ? 120
    : dragOriginalBlockBounds.value[page.value.blocks[draggedBlockIndex.value]?.id ?? '']?.height
      ?? blockElements[draggedBlockIndex.value]?.offsetHeight
      ?? 120
  const height = Math.max(72, sourceHeight)
  const isSidePosition = previewMode.value === 'desktop' && dragOverPosition.value !== 'full'
  const width = isSidePosition
    ? contentWidth / 2 - (Number.parseFloat(window.getComputedStyle(document.documentElement).fontSize) || 16) * 0.4
    : contentWidth

  dragPreviewStyle.value = {
    boxSizing: 'border-box',
    height: `${height}px`,
    width: `${width}px`,
  }
  updateDragLayout(contentWidth, paddingLeft)
}

function dropAtCurrentPosition(event: DragEvent): void {
  dropAt(dragOverIndex.value ?? page.value.blocks.length, event)
}

function dropAt(index: number, event: DragEvent): void {
  event.preventDefault()
  if (isLayoutReadOnly.value) return
  if (draggedBlockType.value) {
    const blockCount = page.value.blocks.length
    const partnerIndex = dragOverPartnerIndex.value
    const partner = partnerIndex === null ? undefined : page.value.blocks[partnerIndex]
    const insertionIndex = partner && partnerIndex !== null
      ? pairedInsertionIndex(partnerIndex, dragOverPosition.value, partner.position ?? 'full')
      : index
    addBlock(draggedBlockType.value, insertionIndex)
    if (page.value.blocks.length > blockCount) {
      const newBlock = page.value.blocks.find((block) => block.id === selectedBlockId.value)
      if (newBlock) {
        newBlock.position = dragOverPosition.value
        newBlock.row_id = dragOverRowId.value ?? newBlock.id
      }
    }
  } else if (draggedBlockIndex.value !== null) {
    const sourceIndex = draggedBlockIndex.value
    const partnerIndex = dragOverPartnerIndex.value
    const partner = partnerIndex === null ? undefined : page.value.blocks[partnerIndex]
    const [block] = page.value.blocks.splice(sourceIndex, 1)
    if (block) {
      block.position = dragOverPosition.value
      const target = partner && partnerIndex !== null
        ? pairedInsertionIndex(partnerIndex, dragOverPosition.value, partner.position ?? 'full', sourceIndex)
        : sourceIndex < index ? index - 1 : index
      block.row_id = dragOverRowId.value ?? (dragOverPosition.value === 'full' ? block.id : crypto.randomUUID())
      page.value.blocks.splice(Math.max(0, target), 0, block)
      selectedBlockId.value = block.id
    }
  }

  clearDragState()
}

function pairedInsertionIndex(
  partnerIndex: number,
  position: OrganizationPagePosition,
  partnerPosition: OrganizationPagePosition,
  sourceIndex: number | null = null,
): number {
  const adjustedPartnerIndex = sourceIndex !== null && sourceIndex < partnerIndex
    ? partnerIndex - 1
    : partnerIndex
  const insertBeforePartner = position === 'left' && partnerPosition === 'right'

  return adjustedPartnerIndex + (insertBeforePartner ? 0 : 1)
}

function clearDragState(): void {
  stopDragAutoScroll()
  draggedBlockIndex.value = null
  draggedBlockType.value = null
  dragOverIndex.value = null
  dragOverPosition.value = 'full'
  dragOverRowId.value = null
  dragOverPartnerIndex.value = null
  dragPreviewStyle.value = {}
  schematicBlockStyles.value = {}
  dragOriginalBlockBounds.value = {}
}

function endDrag(): void {
  clearDragState()
}

function moveSelectedBlock(offset: number): void {
  const from = selectedBlockIndex.value
  const to = from + offset
  if (from < 0 || to < 0 || to >= page.value.blocks.length) return

  const [block] = page.value.blocks.splice(from, 1)
  if (block) {
    if (page.value.blocks.some((candidate) => candidate.row_id === block.row_id)) {
      block.row_id = crypto.randomUUID()
    }
    page.value.blocks.splice(to, 0, block)
  }
}

function removeSelectedBlock(): void {
  const index = selectedBlockIndex.value
  if (index < 0) return

  page.value.blocks.splice(index, 1)
  selectedBlockId.value = page.value.blocks[Math.min(index, page.value.blocks.length - 1)]?.id ?? ''
}

async function loadPage(): Promise<void> {
  if (!tenant.slug) return
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<ApiResponse<ManagedOrganizationPage>>('/manage/organization-page')
    drafts.value = response.data.data.drafts
    imageAssets.value = response.data.data.images
    publishedAt.value = response.data.data.published_at
    hasPublishedPage.value = response.data.data.is_published
    const selected = drafts.value[0]
    if (selected) {
      loadDraft(selected, true)
    }
    try {
      const locationResponse = await api.get<ApiResponse<OrganizationLocation[]>>('/locations')
      locations.value = locationResponse.data.data
    } catch (requestError) {
      error.value = getApiProblem(requestError, 'Не удалось загрузить список филиалов.').message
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
      {
        theme: page.value.theme,
        same_layout: page.value.same_layout,
        layouts: currentLayouts(),
        name: draftName.value.trim(),
      },
    )
    drafts.value = response.data.data.drafts
    loadDraft(response.data.data.draft)
    await refreshImages()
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
    await refreshImages()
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
    await refreshImages()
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
    await refreshImages()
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
watch(
  () => [page.value.theme, auth.user?.adapt_interface_to_organization] as const,
  ([theme, adaptInterface]) => {
    if (adaptInterface) document.documentElement.dataset.siteTheme = theme
  },
  { immediate: true },
)

onMounted(() => {
  window.addEventListener('dragover', trackDragPointer)
})

onBeforeUnmount(() => {
  window.removeEventListener('dragover', trackDragPointer)
  stopDragAutoScroll()
})
</script>

<template>
  <section class="organization-editor">
    <header class="organization-editor__topbar">
      <div class="organization-editor__drafts">
        <div class="organization-editor__identity">
          <h2>Редактор страницы</h2>
        </div>
        <section v-if="drafts.length" class="draft-manager">
          <label class="draft-manager__field draft-manager__field--select">
            <span class="sr-only">Выбранный черновик</span>
            <select
              :value="selectedDraftId"
              aria-label="Выбранный черновик"
              :disabled="saving || publishing || creatingDraft || deletingDraft"
              @change="selectDraftFromEvent"
            >
              <option v-for="draft in drafts" :key="draft.id" :value="draft.id">
                {{ draft.name }}
              </option>
            </select>
          </label>
          <label class="draft-manager__field draft-manager__field--name">
            <span class="sr-only">Название черновика</span>
            <input
              v-model="draftName"
              aria-label="Название черновика"
              type="text"
              maxlength="80"
              placeholder="Название…"
              :disabled="saving || publishing || creatingDraft || deletingDraft"
            />
          </label>
          <div class="draft-manager__actions">
            <button
              type="button"
              :title="`Создать черновик (${drafts.length}/3)`"
              aria-label="Создать черновик"
              :disabled="drafts.length >= 3 || !selectedDraft || creatingDraft || deletingDraft || saving || publishing"
              @click="createDraft"
            >
              {{ creatingDraft ? 'Создаём…' : '＋' }}
            </button>
            <button
              type="button"
              title="Удалить выбранный черновик"
              aria-label="Удалить выбранный черновик"
              :disabled="drafts.length <= 1 || creatingDraft || deletingDraft || saving || publishing"
              @click="deleteCurrentDraft"
            >
              {{ deletingDraft ? 'Удаляем…' : '🗑' }}
            </button>
          </div>
          <p v-if="hasUnsavedChanges" class="draft-manager__unsaved">
            Есть несохранённые изменения
          </p>
        </section>
      </div>
      <label
        class="organization-editor__layout-sharing"
        :class="{ 'editor-lock-shake': isLayoutReadOnly && shakingTarget !== null }"
      >
        <input
          v-model="page.same_layout"
          type="checkbox"
          aria-label="Одинаковое расположение блоков на всех версиях"
          :disabled="loading || saving || publishing || creatingDraft || deletingDraft || !selectedDraft"
          @change="updateLayoutSharing"
        />
        <span>Одинаковое расположение блоков</span>
        <small v-if="!page.same_layout">Десктоп отдельно, мобильная и Telegram вместе</small>
        <small v-else>
          <svg v-if="isLayoutReadOnly" class="editor-lock-icon" viewBox="0 0 24 24" aria-hidden="true">
            <circle cx="12" cy="12" r="9" />
            <path d="m5.6 5.6 12.8 12.8" />
          </svg>
          Редактирование — на десктопе; мобильная и Telegram — просмотр
        </small>
      </label>
      <div class="organization-editor__actions">
        <span class="organization-editor__publication">
          {{ hasPublishedPage ? 'Есть опубликованная версия' : 'Пока не опубликована' }}
        </span>
        <span v-if="publishedAt" class="organization-editor__published-date">
          Опубликовано {{ new Date(publishedAt).toLocaleDateString('ru-RU') }}
        </span>
        <RouterLink
          class="editor-button editor-button--quiet"
          title="Открыть страницу организации"
          :to="{ name: 'organization-home', params: { tenantSlug: tenant.slug ?? '' } }"
        >
          Открыть
        </RouterLink>
        <button
          class="editor-button"
          type="button"
          title="Сохранить черновик"
          aria-label="Сохранить черновик"
          :disabled="loading || saving || publishing || creatingDraft || deletingDraft || !selectedDraft"
          @click="saveDraft"
        >
          {{ saving ? 'Сохраняем…' : 'Сохранить' }}
        </button>
        <button
          class="editor-button editor-button--primary"
          type="button"
          title="Опубликовать страницу"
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
      <div class="editor-workspace">
      <aside
        id="editor-blocks-panel"
        class="editor-panel editor-panel--blocks"
        :class="{
          'editor-panel--drawer-open': activeEditorDrawer === 'blocks',
          'editor-lock-shake': shakingTarget === 'panel:blocks',
        }"
        aria-label="Блоки, медиа, стиль и шаблоны"
        :aria-disabled="isLayoutReadOnly"
      >
        <div class="editor-panel__content" :inert="isLayoutReadOnly">
        <div class="editor-panel__tabs" role="tablist" aria-label="Панели редактора">
          <button
            type="button"
            role="tab"
            id="editor-tab-blocks"
            aria-controls="editor-blocks-content"
            :aria-selected="activePanelTab === 'blocks'"
            @click="activePanelTab = 'blocks'"
          >Блоки</button>
          <button
            type="button"
            role="tab"
            id="editor-tab-media"
            aria-controls="editor-media-content"
            :aria-selected="activePanelTab === 'media'"
            @click="activePanelTab = 'media'"
          >Медиа</button>
          <button
            type="button"
            role="tab"
            id="editor-tab-style"
            aria-controls="editor-style-content"
            :aria-selected="activePanelTab === 'style'"
            @click="activePanelTab = 'style'"
          >Стиль</button>
          <button
            type="button"
            role="tab"
            id="editor-tab-templates"
            aria-controls="editor-templates-content"
            :aria-selected="activePanelTab === 'templates'"
            @click="activePanelTab = 'templates'"
          >Шаблоны</button>
        </div>

        <section
          v-show="activePanelTab === 'blocks'"
          id="editor-blocks-content"
          class="editor-panel__section"
          aria-labelledby="editor-tab-blocks"
          role="tabpanel"
        >
          <div class="block-picker">
            <h3>Добавить блок</h3>
            <p class="panel-hint">Перетащите блок в предпросмотр или нажмите на него. До 30 блоков.</p>
            <button
              v-for="item in palette"
              :key="item.type"
              type="button"
              class="palette-block"
              :title="item.description"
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
        </section>

        <section
          v-show="activePanelTab === 'media'"
          id="editor-media-content"
          class="editor-panel__section"
          aria-labelledby="editor-tab-media"
          role="tabpanel"
        >
        <section class="media-library" @paste="pasteLibraryImages">
          <div class="media-library__heading">
            <div>
              <h3>Изображения</h3>
              <p class="panel-hint">Общая библиотека организации · {{ imageAssets.length }}/{{ MAX_IMAGES }}</p>
              <p class="panel-hint">Скопируйте изображение и вставьте его сюда сочетанием Ctrl+V.</p>
            </div>
            <label class="media-library__upload" :class="{ 'media-library__upload--disabled': uploadingImage || imageAssets.length >= MAX_IMAGES }">
              <input
                type="file"
                accept="image/jpeg,image/png,image/webp"
                aria-label="Загрузить изображение"
                :disabled="uploadingImage || imageAssets.length >= MAX_IMAGES"
                @change="uploadImage"
              />
              {{ uploadingImage ? 'Загрузка…' : 'Загрузить' }}
            </label>
          </div>
          <p v-if="selectedBlock?.type !== 'image' && selectedBlock?.type !== 'gallery'" class="panel-hint">
            Выберите блок изображения или галереи, чтобы добавить фото на страницу.
          </p>
          <div v-if="imageAssets.length" class="media-library__items">
            <article v-for="asset in imageAssets" :key="asset.id" class="media-item">
              <button
                type="button"
                class="media-item__select"
                :class="{ 'media-item__select--active': selectedBlock?.image_id === asset.id || selectedBlock?.image_ids?.includes(asset.id) }"
                :aria-label="selectedBlock?.type === 'gallery' ? (selectedBlock.image_ids?.includes(asset.id) ? 'Убрать изображение из галереи' : 'Добавить изображение в галерею') : 'Выбрать изображение'"
                :title="selectedBlock?.type === 'gallery' ? (selectedBlock.image_ids?.includes(asset.id) ? 'Убрать из галереи' : 'Добавить в галерею') : 'Выбрать изображение'"
                :disabled="selectedBlock?.type !== 'image' && selectedBlock?.type !== 'gallery'"
                @click="selectImageForBlock(asset.id)"
              >
                <img :src="imageSource(asset.id)" alt="Загруженное изображение" />
                <span class="sr-only">{{ selectedBlock?.type === 'gallery' ? (selectedBlock.image_ids?.includes(asset.id) ? 'Убрать из галереи' : 'Добавить в галерею') : 'Выбрать' }}</span>
              </button>
              <div class="media-item__actions">
              <label
                class="media-item__replace"
                title="Заменить файл"
                aria-label="Заменить файл"
                @paste.stop="pasteReplacementImage($event, asset)"
              >
                <input type="file" accept="image/jpeg,image/png,image/webp" :disabled="replacingImageId === asset.id" @change="replaceImage(asset, $event)" />
                <span aria-hidden="true">{{ replacingImageId === asset.id ? '…' : '↻' }}</span>
              </label>
              <button
                class="media-item__delete"
                type="button"
                :disabled="asset.in_use || isImageUsedLocally(asset.id) || deletingImageId === asset.id"
                :title="asset.in_use || isImageUsedLocally(asset.id) ? 'Сначала уберите изображение из всех черновиков и опубликованной страницы' : 'Удалить изображение'"
                :aria-label="asset.in_use || isImageUsedLocally(asset.id) ? 'Нельзя удалить: изображение используется' : 'Удалить изображение'"
                @click="deleteImage(asset)"
              >
                {{ deletingImageId === asset.id ? '…' : '×' }}
              </button>
              </div>
            </article>
          </div>
          <p v-else class="media-library__empty">Пока нет загруженных изображений.</p>
        </section>
        </section>

        <section
          v-show="activePanelTab === 'style'"
          id="editor-style-content"
          class="editor-panel__section"
          aria-labelledby="editor-tab-style"
          role="tabpanel"
        >
        <div class="theme-picker">
          <h3>Стиль страницы</h3>
          <button
            v-for="theme in SITE_THEMES"
            :key="theme.id"
            class="theme-choice"
            :class="[`theme-choice--${theme.id}`, { 'theme-choice--active': page.theme === theme.id }]"
            type="button"
            :aria-pressed="page.theme === theme.id"
            :aria-label="theme.name"
            :title="theme.name"
            @click="page.theme = theme.id"
          >
            <span class="theme-choice__swatch" aria-hidden="true"><i></i><i></i><i></i></span>
            <span><strong>{{ theme.name }}</strong><small>{{ theme.description }}</small></span>
          </button>
        </div>
        </section>

        <section
          v-show="activePanelTab === 'templates'"
          id="editor-templates-content"
          class="editor-panel__section"
          aria-labelledby="editor-tab-templates"
          role="tabpanel"
        >
          <div class="template-picker">
            <h3>Быстрый старт</h3>
            <p class="panel-hint">Выберите готовую структуру страницы.</p>
            <article
              v-for="template in pageTemplates"
              :key="template.id"
              class="page-template"
              :title="template.description"
            >
              <strong>{{ template.title }}</strong>
              <button type="button" title="Применить шаблон" @click="applyTemplate(template)">Применить</button>
            </article>
          </div>
        </section>
        </div>
        <button
          v-if="isLayoutReadOnly"
          class="editor-panel__lock-overlay"
          type="button"
          aria-label="Редактирование панели блоков заблокировано"
          @click.stop="shakeLockedTarget('panel:blocks')"
        >
          <span class="editor-lock-badge">
            <svg class="editor-lock-icon" viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="12" cy="12" r="9" />
              <path d="m5.6 5.6 12.8 12.8" />
            </svg>
            Редактирование заблокировано
          </span>
        </button>
      </aside>

      <section class="editor-canvas">
        <div class="editor-canvas__toolbar">
          <span>Предпросмотр страницы</span>
          <div class="editor-canvas__panel-controls">
            <button
              type="button"
              :aria-expanded="activeEditorDrawer === 'blocks'"
              aria-controls="editor-blocks-panel"
              @click="toggleEditorDrawer('blocks')"
            >Блоки</button>
            <button
              type="button"
              :aria-expanded="activeEditorDrawer === 'settings'"
              aria-controls="editor-settings-panel"
              @click="toggleEditorDrawer('settings')"
            >Настройки</button>
          </div>
          <div class="editor-canvas__mode-switch" role="group" aria-label="Режим предпросмотра">
            <button
              type="button"
              :aria-pressed="previewMode === 'desktop'"
              @click="setPreviewMode('desktop')"
            >
              Десктоп
            </button>
            <button
              type="button"
              :aria-pressed="previewMode === 'mobile'"
              @click="setPreviewMode('mobile')"
            >
              Мобильный
            </button>
            <button
              type="button"
              :aria-pressed="previewMode === 'telegram'"
              @click="setPreviewMode('telegram')"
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
            ref="previewElement"
            class="page-preview"
            :class="`page-preview--${previewMode}`"
            :data-site-theme="page.theme"
            @dragenter="updateDropPosition"
            @dragover="updateDropPosition"
            @drop="dropAtCurrentPosition"
          >
            <header class="page-preview__nav">
              <RouterLink
                class="page-preview__brand"
                :to="{ name: 'organization-home', params: { tenantSlug: tenant.slug ?? '' } }"
              >
                {{ tenant.tenant?.name ?? 'Страница организации' }}
              </RouterLink>
              <RouterLink class="page-preview__nav-action" :to="{ name: 'booking', params: { tenantSlug: tenant.slug ?? '' } }">
                Записаться <span aria-hidden="true">→</span>
              </RouterLink>
            </header>

            <template v-for="(block, index) in page.blocks" :key="block.id">
              <button
                v-if="dragOverIndex === index"
                class="drop-target"
                :class="{
                  'drop-target--active': dragOverIndex === index,
                  'drop-target--position-left': dragOverIndex === index && dragOverPosition === 'left',
                  'drop-target--position-right': dragOverIndex === index && dragOverPosition === 'right',
                  'drop-target--position-full': dragOverIndex === index && dragOverPosition === 'full',
                  'drop-target--row-start': dragOverIndex === index && needsDropTargetRowStart(),
                }"
                :style="dragOverIndex === index ? dragPreviewStyle : undefined"
                type="button"
                :aria-label="dragPreviewLabel"
              >
                <span>{{ dragPreviewLabel }}</span>
              </button>
              <article
                class="preview-block"
                :data-block-index="index"
                :class="[
                  `preview-block--${block.type}`,
                  `preview-block--align-${block.align ?? 'left'}`,
                  blockPosition(block.position),
                  { 'preview-block--selected': selectedBlockId === block.id },
                  { 'editor-lock-shake': shakingTarget === `block:${block.id}` },
                  { 'preview-block--dragging': draggedBlockIndex === index },
                  { 'preview-block--dragging-schematic': isDragInProgress && draggedBlockIndex !== index },
                  { 'preview-block--row-start': !isDragInProgress && needsColumnStartClear(index) },
                ]"
                :data-row-id="block.row_id ?? block.id"
                :style="isDragInProgress && draggedBlockIndex !== index ? schematicBlockStyles[block.id] : undefined"
                :draggable="!isLayoutReadOnly"
                @click="handlePreviewBlockClick(block)"
                @dragstart="startBlockDrag($event, index)"
                @dragend="endDrag"
              >
                <template v-if="isDragInProgress && draggedBlockIndex !== index">
                  <span class="preview-block__drag-label">{{ blockTypeLabel(block.type) }}</span>
                </template>
                <template v-else>
                  <span v-if="!isLayoutReadOnly" class="preview-block__handle" aria-hidden="true">⠿</span>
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
                    <img
                      v-if="block.image_id || block.url"
                      :src="block.image_id ? imageSource(block.image_id) : (block.url ?? '')"
                      :alt="block.title || 'Изображение организации'"
                    />
                    <div v-else class="preview-block__image-placeholder">Выберите фото из библиотеки организации</div>
                    <p v-if="block.title" class="preview-block__image-caption">{{ block.title }}</p>
                  </template>
                  <template v-else-if="block.type === 'button'">
                    <a class="preview-cta" href="#" @click.prevent>{{ block.label || 'Записаться' }}</a>
                  </template>
                  <template v-else-if="block.type === 'services'">
                    <h2>{{ block.title || 'Наши услуги' }}</h2>
                    <p>{{ block.body || 'Посмотрите услуги и выберите удобное время для записи.' }}</p>
                    <RouterLink
                      class="preview-cta"
                      :to="{ name: 'booking', params: { tenantSlug: tenant.slug ?? '' } }"
                    >
                      Посмотреть услуги
                    </RouterLink>
                  </template>
                  <template v-else-if="block.type === 'contacts'">
                    <h2>{{ block.title || 'Контакты' }}</h2>
                    <a v-if="block.phone" :href="`tel:${block.phone}`">{{ block.phone }}</a>
                    <a v-if="block.email" :href="`mailto:${block.email}`">{{ block.email }}</a>
                    <p v-if="block.address">{{ block.address }}</p>
                    <p v-if="!block.phone && !block.email && !block.address">Добавьте телефон, email или адрес.</p>
                  </template>
                  <template v-else-if="block.type === 'hours'">
                    <h2>{{ block.title || 'Часы работы' }}</h2>
                    <p v-if="(block.hours_mode ?? 'manual') === 'manual'">
                      {{ block.body || 'Укажите график работы.' }}
                    </p>
                    <template v-else>
                      <div v-for="location in hoursLocations(block)" :key="location.id" class="preview-hours-location">
                        <strong>{{ location.name }}</strong>
                        <p
                          v-for="line in organizationHoursLines(location, block.hours_mode === 'today_tomorrow' ? 'today_tomorrow' : 'weekdays_weekends')"
                          :key="line"
                        >
                          {{ line }}
                        </p>
                      </div>
                      <p v-if="!hoursLocations(block).length">Выберите действующие филиалы, чтобы показать их расписание.</p>
                    </template>
                  </template>
                  <template v-else-if="block.type === 'map'">
                    <h2>{{ block.title || 'Как нас найти' }}</h2>
                    <OrganizationBranchMap :locations="locationsForMap(block.location_ids)" />
                  </template>
                  <template v-else-if="block.type === 'gallery'">
                    <h2>{{ block.title || 'Галерея' }}</h2>
                    <div v-if="block.image_ids?.length" class="preview-gallery">
                      <img v-for="imageId in block.image_ids" :key="imageId" :src="imageSource(imageId)" alt="Фото организации" />
                    </div>
                    <div v-else class="preview-block__image-placeholder">Выберите фотографии из библиотеки организации</div>
                  </template>
                  <div v-else-if="block.type === 'divider'" class="preview-block__divider"></div>
                </template>
                <button
                  v-if="isLayoutReadOnly"
                  class="preview-block__lock-overlay"
                  type="button"
                  :aria-label="`Редактирование блока «${blockTypeLabel(block.type)}» заблокировано`"
                  @click.stop="shakeLockedTarget(`block:${block.id}`)"
                >
                  <span class="preview-block__lock-badge">
                    <svg class="editor-lock-icon" viewBox="0 0 24 24" aria-hidden="true">
                      <circle cx="12" cy="12" r="9" />
                      <path d="m5.6 5.6 12.8 12.8" />
                    </svg>
                  </span>
                </button>
              </article>
            </template>
            <button
              v-if="dragOverIndex === page.blocks.length"
              class="drop-target drop-target--end"
              :class="{
                'drop-target--active': dragOverIndex === page.blocks.length,
                'drop-target--position-left': dragOverIndex === page.blocks.length && dragOverPosition === 'left',
                'drop-target--position-right': dragOverIndex === page.blocks.length && dragOverPosition === 'right',
                'drop-target--position-full': dragOverIndex === page.blocks.length && dragOverPosition === 'full',
                'drop-target--row-start': dragOverIndex === page.blocks.length && needsDropTargetRowStart(),
              }"
              :style="dragOverIndex === page.blocks.length ? dragPreviewStyle : undefined"
              type="button"
              :aria-label="dragPreviewLabel"
            >
              <span>{{ dragPreviewLabel }}</span>
            </button>
            <p v-if="!page.blocks.length" class="page-preview__empty">
              Добавьте блоки из панели слева, чтобы начать собирать страницу.
            </p>
            <footer class="page-preview__footer">
              <span>{{ tenant.tenant?.name ?? 'Организация' }}</span>
              <RouterLink
                :to="{ name: 'organization-reviews', params: { tenantSlug: tenant.slug ?? '' } }"
              >
                Отзывы об организации
              </RouterLink>
            </footer>
          </div>
          <div v-if="previewMode === 'telegram'" class="telegram-preview__home-indicator" aria-hidden="true"></div>
        </div>
        <p v-if="previewMode === 'telegram'" class="telegram-preview__note">
          Визуальная симуляция Telegram WebApp; оформление Telegram на устройстве может отличаться.
        </p>
      </section>

      <aside
        id="editor-settings-panel"
        class="editor-panel editor-panel--settings"
        :class="{
          'editor-panel--drawer-open': activeEditorDrawer === 'settings',
          'editor-lock-shake': shakingTarget === 'panel:settings',
        }"
        aria-label="Настройки блока"
        :aria-disabled="isLayoutReadOnly"
      >
        <div class="editor-panel__content" :inert="isLayoutReadOnly">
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
            <textarea v-model="selectedBlock.body" rows="3" maxlength="5000" placeholder="Добавьте описание" />
          </label>
          <template v-if="selectedBlock.type === 'hours'">
            <label class="editor-field">
              <span>Источник и формат графика</span>
              <select v-model="selectedBlock.hours_mode">
                <option value="weekdays_weekends">Расписание филиалов: дни недели</option>
                <option value="today_tomorrow">Расписание филиалов: сегодня и завтра</option>
                <option value="manual">Ввести вручную</option>
              </select>
            </label>
            <label v-if="selectedBlock.hours_mode === 'manual'" class="editor-field">
              <span>График работы</span>
              <textarea v-model="selectedBlock.body" rows="3" maxlength="5000" placeholder="Пн–Пт: 09:00–18:00" />
            </label>
            <div v-else class="editor-field">
              <span>Филиалы для отображения</span>
              <label class="location-option">
                <input
                  type="checkbox"
                  :checked="selectedBlock.location_ids == null"
                  @change="toggleAllLocations(selectedBlock, $event)"
                />
                <span>Все действующие филиалы</span>
              </label>
              <div v-if="selectedBlock.location_ids != null" class="location-options">
                <label v-for="location in activeLocations()" :key="location.id" class="location-option">
                  <input
                    type="checkbox"
                    :checked="selectedBlock.location_ids.includes(location.id)"
                    @change="toggleBlockLocation(selectedBlock, location.id, $event)"
                  />
                  <span>{{ location.name }}</span>
                </label>
                <p v-if="!activeLocations().length" class="panel-hint">Нет действующих филиалов.</p>
              </div>
            </div>
          </template>
          <template v-if="selectedBlock.type === 'contacts'">
            <label class="editor-field">
              <span>Телефон</span>
              <input v-model="selectedBlock.phone" type="tel" maxlength="40" placeholder="+7 900 000-00-00" />
            </label>
            <label class="editor-field">
              <span>Email</span>
              <input v-model="selectedBlock.email" type="email" maxlength="254" placeholder="hello@example.com" />
            </label>
            <label class="editor-field">
              <span>Адрес</span>
              <input v-model="selectedBlock.address" type="text" maxlength="500" placeholder="Улица, дом, город" />
            </label>
          </template>
          <div v-if="selectedBlock.type === 'map'" class="editor-field">
            <span>Филиалы на карте</span>
            <label class="location-option">
              <input
                type="checkbox"
                :checked="selectedBlock.location_ids == null"
                @change="toggleAllLocations(selectedBlock, $event)"
              />
              <span>Все действующие филиалы</span>
            </label>
            <div v-if="selectedBlock.location_ids != null" class="location-options">
              <label v-for="location in activeLocations()" :key="location.id" class="location-option">
                <input
                  type="checkbox"
                  :checked="selectedBlock.location_ids.includes(location.id)"
                  @change="toggleBlockLocation(selectedBlock, location.id, $event)"
                />
                <span>{{ location.name }}{{ location.address ? ` — ${location.address}` : '' }}</span>
              </label>
              <p v-if="!activeLocations().length" class="panel-hint">Нет действующих филиалов.</p>
            </div>
            <p v-if="mapNeedsCoordinates(selectedBlock)" class="panel-hint">
              У некоторых филиалов ещё не задана точка на карте.
              <RouterLink :to="{ name: 'manage-locations', params: { tenantSlug: tenant.slug ?? '' } }">
                Настроить филиалы
              </RouterLink>
            </p>
          </div>
          <div v-if="selectedBlock.type === 'gallery'" class="editor-field">
            <span>Фотографии галереи · {{ selectedBlock.image_ids?.length ?? 0 }}/{{ MAX_IMAGES }}</span>
            <p class="panel-hint">Выберите фотографии из общей библиотеки слева.</p>
          </div>
          <div v-if="selectedBlock.type === 'image'" class="editor-field">
            <span>Фото</span>
            <p class="panel-hint">{{ selectedBlock.image_id ? 'Выберите другое фото в библиотеке слева.' : 'Выберите фото в библиотеке слева.' }}</p>
          </div>
          <div class="editor-field-grid">
            <label v-if="selectedBlock.type !== 'divider'" class="editor-field">
              <span>Расположение</span>
              <select v-model="selectedBlock.position">
                <option value="full">На всю ширину</option>
                <option value="left">Левая колонка</option>
                <option value="right">Правая колонка</option>
              </select>
            </label>
            <label v-if="selectedBlock.type === 'heading' || selectedBlock.type === 'text'" class="editor-field">
              <span>Выравнивание</span>
              <select v-model="selectedBlock.align">
                <option value="left">По левому краю</option>
                <option value="center">По центру</option>
              </select>
            </label>
          </div>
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
          <div class="block-actions">
            <button type="button" :disabled="selectedBlockIndex <= 0" @click="moveSelectedBlock(-1)">↑ Выше</button>
            <button type="button" :disabled="selectedBlockIndex >= page.blocks.length - 1" @click="moveSelectedBlock(1)">↓ Ниже</button>
          </div>
          <button
            class="remove-block"
            type="button"
            title="Удалить блок"
            aria-label="Удалить блок"
            @click="removeSelectedBlock"
          >Удалить блок</button>
        </template>
        <div v-else class="settings-empty">
          <h3>Настройки страницы</h3>
          <p class="panel-hint">Выберите блок в предпросмотре, чтобы изменить его содержимое.</p>
        </div>
        </div>
        <button
          v-if="isLayoutReadOnly"
          class="editor-panel__lock-overlay"
          type="button"
          aria-label="Редактирование панели настроек заблокировано"
          @click.stop="shakeLockedTarget('panel:settings')"
        >
          <span class="editor-lock-badge">
            <svg class="editor-lock-icon" viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="12" cy="12" r="9" />
              <path d="m5.6 5.6 12.8 12.8" />
            </svg>
            Редактирование заблокировано
          </span>
        </button>
      </aside>
      </div>
      <div class="editor-mobile-toolbar" role="group" aria-label="Действия редактора">
        <button type="button" @click="toggleEditorDrawer('blocks')">＋ Блок</button>
        <button type="button" @click="toggleEditorDrawer('settings')">Настройки</button>
        <button
          type="button"
          :disabled="loading || saving || publishing || creatingDraft || deletingDraft || !selectedDraft"
          @click="saveDraft"
        >{{ saving ? 'Сохраняем…' : 'Сохранить' }}</button>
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
.media-library { border-top: 1px solid var(--theme-border); display: grid; gap: .5rem; margin-top: .9rem; padding-top: .8rem; }
.media-library__heading { align-items: start; display: flex; gap: .4rem; justify-content: space-between; }
.media-library__upload,.media-item__replace { background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .4); color: var(--theme-primary); cursor: pointer; flex: 0 0 auto; font-size: .65rem; font-weight: 750; padding: .45rem .55rem; }
.media-library__upload input,.media-item__replace input { height: 1px; opacity: 0; overflow: hidden; position: absolute; width: 1px; }
.media-library__upload--disabled { cursor: not-allowed; opacity: .55; }
.media-library__items { display: grid; gap: .5rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
.media-item { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .45); display: grid; gap: .3rem; min-width: 0; padding: .35rem; }
.media-item__select { background: transparent; border: 0; color: var(--theme-muted); cursor: pointer; font: 650 .62rem var(--theme-body-font); min-width: 0; padding: 0; }
.media-item__select:disabled { cursor: not-allowed; opacity: .65; }
.media-item__select--active { color: var(--theme-primary); }
.media-item__select img { aspect-ratio: 4 / 3; border-radius: calc(var(--theme-radius) * .3); display: block; object-fit: cover; width: 100%; }
.media-item__replace { text-align: center; }
.media-item__delete { background: none; border: 0; color: #a23a2d; cursor: pointer; font: 650 .62rem var(--theme-body-font); padding: .2rem; }
.media-item__delete:disabled { cursor: not-allowed; opacity: .5; }
.media-library__empty { color: var(--theme-muted); font-size: .7rem; margin: 0; }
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
.page-preview { background: var(--theme-page); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); box-shadow: var(--theme-shadow); height: min(72vh, 48rem); min-height: min(34rem, 55vh); overflow-x: hidden; overflow-y: auto; overscroll-behavior: contain; padding: 0 1.2rem 1.2rem; position: relative; }
.page-preview--mobile,.page-preview--telegram { border-radius: 1.35rem; padding: 0 .7rem .8rem; }
.page-preview--mobile .preview-block--position-left,.page-preview--mobile .preview-block--position-right,.page-preview--telegram .preview-block--position-left,.page-preview--telegram .preview-block--position-right { clear: none; float: none; width: 100%; }
.page-preview--mobile .drop-target--position-left,.page-preview--mobile .drop-target--position-right,.page-preview--telegram .drop-target--position-left,.page-preview--telegram .drop-target--position-right { clear: none; float: none; width: 100%; }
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
.page-preview__nav { align-items: center; background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); box-shadow: var(--theme-shadow); color: var(--theme-text); display: flex; font-size: .8rem; justify-content: space-between; margin: 0 0 1rem; padding: .85rem 1.2rem; }
.page-preview__nav a { color: var(--theme-primary); font-size: .75rem; font-weight: 750; text-decoration: none; }
.page-preview__nav .page-preview__brand { color: var(--theme-text); font-family: var(--theme-heading-font); font-size: 1rem; font-weight: 800; }
.page-preview__footer { align-items: center; clear: both; color: var(--theme-muted); display: flex; flex-wrap: wrap; gap: .7rem 1rem; justify-content: space-between; margin-top: 1.5rem; padding: 1rem .25rem; }
.page-preview__footer a { color: var(--theme-primary); }
.preview-block { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .65); box-shadow: var(--theme-shadow); color: var(--theme-text); cursor: grab; margin: .25rem 0; padding: 1.2rem; position: relative; text-align: left; }
.preview-block--position-left { clear: left; float: left; margin-right: auto; width: calc(50% - .4rem); }
.preview-block--position-right { clear: right; float: right; margin-left: auto; width: calc(50% - .4rem); }
.preview-block--position-full { clear: both; width: 100%; }
.preview-block--row-start { clear: both; }
.preview-block:hover { border-color: var(--theme-border); }
.preview-block--selected { border: 2px solid var(--theme-primary); }
.preview-block--align-center { text-align: center; }
.preview-block--align-center h1,.preview-block--align-center p { margin-left: auto; margin-right: auto; }
.preview-block__handle { color: var(--theme-muted); font-size: .9rem; left: .3rem; opacity: 0; position: absolute; top: .25rem; }
.preview-block:hover .preview-block__handle,.preview-block--selected .preview-block__handle { opacity: .65; }
.preview-block--heading { background: linear-gradient(130deg, var(--theme-surface), var(--theme-surface-strong)); min-height: 12rem; padding: 2rem 1.4rem; }
.preview-block--heading h1 { color: var(--theme-text); font-family: var(--theme-heading-font); font-size: clamp(1.7rem, 4vw, 2.7rem); line-height: 1.05; margin: .35rem 0 .65rem; }
.preview-block--heading p:not(.preview-block__eyebrow),.preview-block--text p,.preview-block--services p { color: var(--theme-muted); line-height: 1.55; margin: 0; max-width: 40rem; }
.preview-block__eyebrow { color: var(--theme-primary); font-size: .65rem; font-weight: 800; letter-spacing: .12em; margin: 0; text-transform: uppercase; }
.preview-block--text h2,.preview-block--services h2 { color: var(--theme-text); font-family: var(--theme-heading-font); font-size: 1.25rem; margin: 0 0 .45rem; }
.preview-block--image { padding: .5rem; }
.preview-block--image img { border-radius: calc(var(--theme-radius) * .55); display: block; max-height: 20rem; object-fit: cover; width: 100%; }
.preview-block__image-placeholder { align-items: center; background: var(--theme-surface-strong); border: 1px dashed var(--theme-border); border-radius: calc(var(--theme-radius) * .55); color: var(--theme-muted); display: flex; justify-content: center; min-height: 11rem; padding: 1rem; text-align: center; }
.preview-block__image-caption { color: var(--theme-muted); font-size: .75rem; margin: .5rem 0 0; }
.preview-block--button { background: transparent; border: 0; box-shadow: none; padding: 0; text-align: center; }
.preview-block--services { text-align: left; }
.preview-block--contacts,.preview-block--hours,.preview-block--map { background: var(--theme-surface-strong); }
.preview-block--contacts h2,.preview-block--hours h2,.preview-block--map h2,.preview-block--gallery h2 { color: var(--theme-text); font-family: var(--theme-heading-font); font-size: 1.1rem; margin: 0 0 .45rem; }
.preview-block--contacts p,.preview-block--hours p,.preview-block--map p { color: var(--theme-muted); line-height: 1.5; margin: .25rem 0; overflow-wrap: anywhere; white-space: pre-wrap; }
.preview-block--contacts a { color: var(--theme-primary); display: block; line-height: 1.5; overflow-wrap: anywhere; text-decoration: underline; }
.preview-hours-location { display: grid; gap: .25rem; margin-top: .5rem; }
.preview-hours-location strong { color: var(--theme-text); font-size: .75rem; }
.preview-block--map .preview-cta { text-decoration: none; }
.preview-gallery { display: grid; gap: .4rem; grid-template-columns: repeat(auto-fit, minmax(5rem, 1fr)); }
.preview-gallery img { aspect-ratio: 4 / 3; border-radius: calc(var(--theme-radius) * .4); display: block; object-fit: cover; width: 100%; }
.preview-cta { background: var(--theme-primary); border-radius: calc(var(--theme-radius) * .55); color: var(--theme-page); display: inline-flex; font-size: .8rem; font-weight: 750; margin-top: .8rem; padding: .7rem 1rem; text-decoration: none; }
.preview-block__divider { border-top: 1px solid var(--theme-border); }
.drop-target { background: transparent; border: 0; color: var(--theme-muted); cursor: copy; display: block; font-size: .6rem; height: 0; margin: .25rem 0; opacity: 0; overflow: hidden; padding: 0; pointer-events: none; position: relative; text-align: center; transition: none; width: 100%; }
.drop-target span { opacity: 0; }
.drop-target:focus-visible:not(.drop-target--active) { height: 1.2rem; opacity: 1; outline: 2px solid var(--theme-primary); }
.drop-target:focus-visible:not(.drop-target--active) span { opacity: 1; }
.drop-target--active,.drop-target:hover.drop-target--active { align-items: center; background: var(--theme-surface); border: 2px dashed var(--theme-primary); border-radius: calc(var(--theme-radius) * .55); box-shadow: 0 0 0 4px color-mix(in srgb, var(--theme-primary) 10%, transparent); box-sizing: border-box; color: var(--theme-primary); display: flex; font-weight: 800; justify-content: center; margin: .25rem 0; opacity: 1; overflow: hidden; pointer-events: none; position: relative; transition: none; }
.drop-target--active span { color: var(--theme-primary); font-size: .72rem; line-height: 1.4; opacity: 1; padding: .5rem; position: static; }
.drop-target--position-left { clear: left; float: left; margin-right: auto; }
.drop-target--position-right { clear: right; float: right; margin-left: auto; }
.drop-target--position-full,.drop-target--row-start { clear: both; }
.page-preview__empty { color: var(--theme-muted); padding: 3rem 1rem; text-align: center; }
.settings-heading { align-items: start; display: flex; justify-content: space-between; }
.settings-heading__index { background: var(--theme-surface-strong); border-radius: 50%; color: var(--theme-primary); font-size: .7rem; padding: .3rem .55rem; }
.editor-field { display: grid; gap: .3rem; margin: .9rem 0; }
.editor-field span { color: var(--theme-muted); font-size: .7rem; font-weight: 700; }
.editor-field input,.editor-field textarea,.editor-field select { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .45); color: var(--theme-text); font: .77rem/1.45 var(--theme-body-font); min-width: 0; padding: .55rem; width: 100%; }
.location-options { display: grid; gap: .4rem; }
.editor-field .location-option { align-items: center; display: flex; gap: .45rem; }
.editor-field .location-option input { accent-color: var(--theme-primary); flex: 0 0 auto; padding: 0; width: auto; }
.editor-field .location-option span { overflow-wrap: anywhere; }
.editor-field textarea { resize: vertical; }
.editor-field input:focus,.editor-field textarea:focus,.editor-field select:focus { border-color: var(--theme-primary); outline: 2px solid color-mix(in srgb, var(--theme-primary) 20%, transparent); }
.block-actions { border-top: 1px solid var(--theme-border); display: flex; gap: .4rem; margin-top: 1rem; padding-top: .8rem; }
.block-actions button,.remove-block { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .45); color: var(--theme-primary); cursor: pointer; font: 650 .7rem var(--theme-body-font); padding: .5rem; }
.block-actions button:disabled { cursor: not-allowed; opacity: .45; }
.remove-block { color: #a23a2d; margin-top: .5rem; width: 100%; }
.published-note { border-top: 1px solid var(--theme-border); color: var(--theme-muted); font-size: .7rem; margin: 1rem 0 0; padding-top: .75rem; }
.settings-empty { padding: .5rem 0; }
.preview-block--dragging-schematic { align-items: center; background: #fff; border: 2px solid #26312d; border-radius: calc(var(--theme-radius) * .65); box-sizing: border-box; color: #26312d; cursor: default; display: flex; justify-content: center; padding: .75rem; pointer-events: none; text-align: center; }
.preview-block__drag-label { font-size: .75rem; font-weight: 800; line-height: 1.35; overflow-wrap: anywhere; }
.preview-block--dragging { opacity: 0; pointer-events: none; position: absolute; }

:global(:root[data-site-theme="brutal"]) .editor-panel {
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
:global(.page-preview[data-site-theme="brutal"]) {
  border: 3px solid var(--theme-border);
  border-radius: 0;
  box-shadow: 7px 7px 0 var(--theme-border);
}
:global(:root[data-site-theme="brutal"]) .palette-block,
:global(:root[data-site-theme="brutal"]) .page-template,
:global(:root[data-site-theme="brutal"]) .media-library,
:global(:root[data-site-theme="brutal"]) .page-template button,
:global(:root[data-site-theme="brutal"]) .theme-choice,
:global(:root[data-site-theme="brutal"]) .editor-button,
:global(:root[data-site-theme="brutal"]) .editor-field input,
:global(:root[data-site-theme="brutal"]) .editor-field textarea,
:global(:root[data-site-theme="brutal"]) .editor-field select {
  border-radius: 0;
}
:global(.page-preview[data-site-theme="brutal"]) .preview-block {
  border-radius: 0;
}
:global(.page-preview[data-site-theme="brutal"]) .page-preview__nav,
:global(.page-preview[data-site-theme="brutal"]) .preview-block--heading,
:global(.page-preview[data-site-theme="brutal"]) .preview-block--text,
:global(.page-preview[data-site-theme="brutal"]) .preview-block--services,
:global(.page-preview[data-site-theme="brutal"]) .preview-block--image,
:global(.page-preview[data-site-theme="brutal"]) .preview-block--contacts,
:global(.page-preview[data-site-theme="brutal"]) .preview-block--hours,
:global(.page-preview[data-site-theme="brutal"]) .preview-block--map,
:global(.page-preview[data-site-theme="brutal"]) .preview-gallery img {
  border: 3px solid var(--theme-border);
  border-radius: 0;
  box-shadow: 8px 8px 0 var(--theme-border);
}
:global(.page-preview[data-site-theme="brutal"]) .preview-block--heading {
  background: var(--theme-accent);
}
:global(.page-preview[data-site-theme="brutal"]) .preview-cta {
  background: var(--theme-accent);
  border: 2px solid var(--theme-border);
  border-radius: 0;
  box-shadow: 4px 4px 0 var(--theme-border);
  color: var(--theme-text);
  font-family: var(--theme-body-font);
  text-transform: uppercase;
}
:global(.page-preview[data-site-theme="brutal"]) .preview-block--heading {
  background: var(--theme-accent);
  border: 3px solid var(--theme-border);
}
:global(.page-preview[data-site-theme="dark-bento"]) .preview-block--heading,
:global(.page-preview[data-site-theme="dark-bento"]) .preview-block--text,
:global(.page-preview[data-site-theme="dark-bento"]) .preview-block--services {
  background: var(--theme-surface-strong);
}
:global(.page-preview[data-site-theme="friendly"]) .preview-block--heading {
  border-radius: 2rem;
}
:global(.page-preview[data-site-theme="editorial"]) .preview-block--heading h1 {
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
  .organization-editor__layout-sharing { flex-basis: 100%; }
  .organization-editor__publication { flex-basis: 100%; }
  .draft-manager { grid-template-columns: 1fr; }
  .draft-manager__actions button { flex: 1; }
  .editor-workspace { display: flex; flex-direction: column; }
  .editor-panel,.editor-canvas { width: 100%; }
  .editor-panel--blocks { display: grid; gap: .4rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .editor-panel--blocks > .template-picker,.editor-panel--blocks > .block-picker,.editor-panel--blocks > .media-library,.editor-panel--blocks > .theme-picker { grid-column: 1 / -1; }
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

.sr-only {
  clip: rect(0, 0, 0, 0);
  clip-path: inset(50%);
  height: 1px;
  overflow: hidden;
  position: absolute;
  white-space: nowrap;
  width: 1px;
}

.organization-editor {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
  height: auto;
  min-height: 100%;
  overflow: visible;
  font-size: 13px;
}

.organization-editor__topbar {
  align-items: center;
  background: var(--theme-page);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
  display: flex;
  flex: 0 0 auto;
  flex-wrap: wrap;
  gap: 0.35rem 0.8rem;
  justify-content: space-between;
  padding: 0.35rem 0.5rem;
  position: sticky;
  top: 0;
  z-index: 20;
}

.organization-editor__layout-sharing {
  align-items: center;
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: calc(var(--theme-radius) * 0.45);
  color: var(--theme-text);
  column-gap: 0.4rem;
  display: grid;
  flex: 0 1 auto;
  font-size: 0.68rem;
  grid-template-columns: auto minmax(0, 1fr);
  padding: 0.35rem 0.5rem;
}

.organization-editor__layout-sharing input {
  accent-color: var(--theme-primary);
  margin: 0;
}

.organization-editor__layout-sharing small {
  color: var(--theme-muted);
  font-size: 0.58rem;
  grid-column: 2;
}

.organization-editor__layout-sharing small:has(.editor-lock-icon) {
  align-items: center;
  display: flex;
  gap: 0.2rem;
}

.editor-lock-icon {
  fill: none;
  flex: 0 0 auto;
  height: 0.85rem;
  stroke: #c62828;
  stroke-linecap: round;
  stroke-linejoin: round;
  stroke-width: 2.5;
  width: 0.85rem;
}

.editor-lock-badge {
  align-items: center;
  background: var(--theme-surface);
  border: 1px solid #e7b5b1;
  border-radius: 999px;
  box-shadow: 0 2px 8px rgb(0 0 0 / 12%);
  color: #a51d16;
  display: inline-flex;
  font-size: 0.62rem;
  font-weight: 750;
  gap: 0.25rem;
  padding: 0.3rem 0.45rem;
  white-space: nowrap;
}

.editor-panel__content {
  display: contents;
}

.editor-panel {
  position: relative;
}

.editor-panel__lock-overlay {
  align-items: flex-start;
  background: transparent;
  border: 0;
  cursor: not-allowed;
  display: flex;
  inset: 0;
  justify-content: center;
  overscroll-behavior: contain;
  padding: 0.35rem;
  position: absolute;
  touch-action: pan-y;
  width: 100%;
  z-index: 10;
}

.preview-block__lock-overlay {
  align-items: flex-start;
  background: transparent;
  border: 0;
  cursor: not-allowed;
  display: flex;
  inset: 0;
  justify-content: flex-start;
  padding: 0.25rem 0.3rem;
  position: absolute;
  width: 100%;
  z-index: 4;
}

.preview-block__lock-badge {
  align-items: center;
  background: var(--theme-surface);
  border: 1px solid #e7b5b1;
  border-radius: 999px;
  box-shadow: 0 1px 5px rgb(0 0 0 / 12%);
  display: inline-flex;
  justify-content: center;
  opacity: 0;
  padding: 0.18rem;
  pointer-events: none;
  transition: opacity 120ms ease-out;
}

.preview-block:hover .preview-block__lock-badge,
.preview-block:focus-within .preview-block__lock-badge,
.preview-block__lock-overlay:focus-visible .preview-block__lock-badge {
  opacity: 1;
}

.editor-lock-shake {
  animation: editor-lock-shake 0.36s ease-in-out;
}

@keyframes editor-lock-shake {
  0%, 100% { transform: translateX(0); }
  20%, 60% { transform: translateX(-4px); }
  40%, 80% { transform: translateX(4px); }
}

@media (prefers-reduced-motion: reduce) {
  .editor-lock-shake {
    animation-duration: 0.01ms;
  }
}

.organization-editor__drafts {
  align-items: center;
  display: flex;
  flex: 1 1 28rem;
  flex-wrap: wrap;
  gap: 0.35rem 0.65rem;
  min-width: 0;
}

.organization-editor__identity h2 {
  color: var(--theme-text);
  font-family: var(--theme-heading-font);
  font-size: 0.9rem;
  margin: 0;
  white-space: nowrap;
}

.organization-editor__description,
.organization-editor__header > div > .eyebrow {
  display: none;
}

.organization-editor__actions {
  align-items: center;
  flex: 0 1 auto;
  gap: 0.3rem;
  justify-content: flex-end;
}

.organization-editor__publication,
.organization-editor__published-date {
  color: var(--theme-muted);
  font-size: 0.68rem;
  margin: 0 0.2rem 0 0;
  white-space: nowrap;
}

.editor-button {
  border-radius: calc(var(--theme-radius) * 0.45);
  font-size: 0.7rem;
  min-height: 28px;
  padding: 0.3rem 0.55rem;
  white-space: nowrap;
}

.draft-manager {
  align-items: center;
  background: transparent;
  border: 0;
  box-shadow: none;
  display: flex;
  flex: 1 1 auto;
  flex-wrap: wrap;
  gap: 0.3rem;
  min-width: 0;
  padding: 0;
}

.draft-manager__field {
  display: flex;
  flex: 0 1 auto;
  min-width: 0;
}

.draft-manager__field--select select {
  max-width: 180px;
  min-width: 105px;
}

.draft-manager__field--name input {
  max-width: 160px;
  min-width: 100px;
}

.draft-manager__field select,
.draft-manager__field input {
  border-radius: calc(var(--theme-radius) * 0.4);
  font-size: 0.72rem;
  height: 28px;
  padding: 0.25rem 0.4rem;
}

.draft-manager__actions {
  flex-wrap: nowrap;
  gap: 0.25rem;
}

.draft-manager__actions button {
  align-items: center;
  display: inline-flex;
  font-size: 0.85rem;
  height: 28px;
  justify-content: center;
  min-width: 28px;
  padding: 0.2rem;
}

.draft-manager__unsaved {
  flex-basis: 100%;
  font-size: 0.65rem;
  margin: 0;
}

.editor-workspace {
  align-items: stretch;
  display: grid;
  flex: 0 0 auto;
  gap: 0.5rem;
  grid-template-columns: 240px minmax(0, 1fr) 280px;
  height: auto;
  min-height: 0;
  overflow: visible;
  position: relative;
}

.editor-panel,
.editor-canvas {
  min-height: 0;
  overflow: auto;
  padding: 0.5rem;
}

.editor-panel {
  border-radius: calc(var(--theme-radius) * 0.7);
}

.editor-panel--blocks {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
}

.editor-panel__tabs {
  background: var(--theme-surface);
  border-bottom: 1px solid var(--theme-border);
  display: grid;
  flex: 0 0 auto;
  gap: 0.15rem;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  padding-bottom: 0.35rem;
  position: sticky;
  top: -0.5rem;
  z-index: 2;
}

.editor-panel__tabs button {
  background: transparent;
  border: 0;
  border-radius: calc(var(--theme-radius) * 0.35);
  color: var(--theme-muted);
  cursor: pointer;
  font: 650 0.65rem var(--theme-body-font);
  min-height: 28px;
  padding: 0.25rem 0.15rem;
}

.editor-panel__tabs button[aria-selected="true"] {
  background: var(--theme-surface-strong);
  color: var(--theme-primary);
}

.editor-panel__section,
.template-picker,
.block-picker,
.theme-picker,
.media-library {
  min-width: 0;
}

.block-picker {
  display: grid;
  gap: 0.35rem;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.block-picker > h3,
.block-picker > .panel-hint {
  grid-column: 1 / -1;
}

.block-picker > h3,
.template-picker > h3,
.theme-picker > h3,
.media-library h3 {
  font-family: var(--theme-body-font);
  font-size: 0.75rem;
}

.block-picker .panel-hint,
.template-picker .panel-hint,
.media-library .panel-hint {
  font-size: 0.66rem;
  line-height: 1.3;
  margin: 0;
}

.palette-block {
  gap: 0.35rem;
  margin: 0;
  min-height: 34px;
  overflow: hidden;
  padding: 0.3rem 0.35rem;
}

.palette-block > span:last-child {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.palette-block strong {
  font-size: 0.68rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.palette-block small {
  display: none;
}

.palette-block__icon {
  flex-basis: 20px;
  height: 20px;
  width: 20px;
}

.template-picker {
  border: 0;
  display: grid;
  gap: 0.35rem;
  margin: 0;
  padding: 0;
}

.page-template {
  align-items: center;
  display: flex;
  gap: 0.4rem;
  justify-content: space-between;
  padding: 0.4rem;
}

.page-template strong {
  font-size: 0.7rem;
  min-width: 0;
}

.page-template p {
  display: none;
}

.page-template button {
  flex: 0 0 auto;
  font-size: 0.65rem;
  min-height: 26px;
  padding: 0.25rem 0.4rem;
}

.media-library {
  border: 0;
  gap: 0.45rem;
  margin: 0;
  padding: 0;
}

.media-library__heading {
  align-items: center;
}

.media-library__upload {
  font-size: 0.65rem;
  min-height: 28px;
  padding: 0.3rem 0.45rem;
}

.media-library__items {
  gap: 0.35rem;
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.media-item {
  display: block;
  overflow: hidden;
  padding: 0;
  position: relative;
}

.media-item__select {
  display: block;
  width: 100%;
}

.media-item__select img {
  aspect-ratio: 1;
  border-radius: calc(var(--theme-radius) * 0.3);
}

.media-item__select--active img {
  outline: 2px solid var(--theme-primary);
  outline-offset: -2px;
}

.media-item__actions {
  align-items: center;
  background: color-mix(in srgb, var(--theme-page) 88%, transparent);
  bottom: 0.15rem;
  display: flex;
  gap: 0.15rem;
  justify-content: center;
  left: 0.15rem;
  opacity: 0;
  pointer-events: none;
  position: absolute;
  right: 0.15rem;
  transition: opacity 120ms ease;
}

.media-item:hover .media-item__actions,
.media-item:focus-within .media-item__actions {
  opacity: 1;
  pointer-events: auto;
}

.media-item__replace,
.media-item__delete {
  align-items: center;
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: calc(var(--theme-radius) * 0.35);
  display: inline-flex;
  font-size: 0.85rem;
  height: 26px;
  justify-content: center;
  margin: 0;
  min-width: 26px;
  padding: 0.1rem;
  position: relative;
}

.media-item__delete {
  color: #a23a2d;
}

.media-item__replace input {
  cursor: pointer;
  height: 100%;
  inset: 0;
  opacity: 0;
  position: absolute;
  width: 100%;
}

.theme-picker {
  align-items: center;
  border: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  margin: 0;
  padding: 0;
}

.theme-picker > h3 {
  flex-basis: 100%;
}

.theme-choice {
  border-radius: 50%;
  height: 28px;
  justify-content: center;
  padding: 2px;
  width: 28px;
}

.theme-choice--active {
  border-width: 2px;
}

.theme-choice__swatch {
  border-radius: 50%;
  flex-basis: auto;
  height: 20px;
  padding: 2px;
  width: 20px;
}

.theme-choice > span:not(.theme-choice__swatch) {
  display: none;
}

.editor-canvas {
  display: flex;
  flex-direction: column;
  overflow: visible;
  padding: 0;
}

.editor-canvas__toolbar {
  flex: 0 0 auto;
  gap: 0.35rem;
  margin: 0 0 0.35rem;
}

.editor-canvas__toolbar > span {
  font-size: 0.7rem;
  font-weight: 700;
}

.editor-canvas__panel-controls {
  display: none;
}

.editor-canvas__mode-switch {
  gap: 0.1rem;
  padding: 0.15rem;
}

.editor-canvas__mode-switch button {
  font-size: 0.64rem;
  min-height: 26px;
  padding: 0.25rem 0.45rem;
}

.preview-device {
  display: flex;
  flex: 0 0 auto;
  flex-direction: column;
  min-height: 0;
}

.preview-device--mobile,
.preview-device--telegram {
  max-height: 100%;
  min-height: 0;
}

.page-preview {
  flex: 0 0 auto;
  height: min(80vh, 60rem);
  min-height: 320px;
  padding: 0 0.75rem 0.75rem;
}

.page-preview--mobile,
.page-preview--telegram {
  padding: 0 0.55rem 0.6rem;
}

.page-preview__nav {
  margin: 0 -0.75rem 0.5rem;
  padding: 0.55rem 0.75rem;
}

.page-preview--mobile .page-preview__nav,
.page-preview--telegram .page-preview__nav {
  margin-inline: -0.55rem;
  padding-inline: 0.55rem;
}

.preview-block {
  margin: 0.2rem 0;
  padding: 0.6rem 0.85rem;
}

.preview-block--heading {
  min-height: 8rem;
  padding: 0.9rem 1rem;
}

.preview-block--heading h1 {
  font-size: clamp(1.35rem, 3vw, 2rem);
}

.page-preview :deep(.organization-branch-map__canvas) {
  height: 150px;
}

.page-preview :deep(.organization-branch-map) {
  gap: 0.4rem;
}

.page-preview :deep(.organization-branch-map__list) {
  gap: 0.25rem;
}

.page-preview :deep(.organization-branch-map__list li) {
  gap: 0.1rem;
  padding: 0.4rem 0.55rem;
}

.page-preview :deep(.organization-branch-map__list p) {
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.editor-panel--settings {
  display: block;
}

.settings-heading {
  align-items: center;
  margin-bottom: 0.4rem;
}

.settings-heading h3 {
  font-size: 0.82rem;
}

.settings-heading .panel-hint {
  font-size: 0.65rem;
  margin: 0.1rem 0 0;
}

.editor-field-grid {
  display: grid;
  gap: 0.4rem;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.editor-field-grid > .editor-field:only-child {
  grid-column: 1 / -1;
}

.editor-panel--settings .editor-field {
  gap: 2px;
  margin: 0 0 0.4rem;
}

.editor-panel--settings .editor-field > span {
  font-size: 0.68rem;
}

.editor-panel--settings input,
.editor-panel--settings select {
  height: 30px;
  padding: 0.2rem 0.4rem;
}

.editor-panel--settings textarea {
  min-height: 70px;
  padding: 0.35rem 0.45rem;
}

.editor-panel--settings .panel-hint {
  font-size: 0.66rem;
  line-height: 1.35;
  margin: 0.2rem 0;
}

.location-options {
  gap: 0.2rem;
}

.editor-panel--settings .location-option {
  gap: 0.3rem;
}

.block-actions {
  gap: 0.3rem;
  margin-top: 0.55rem;
  padding-top: 0.45rem;
}

.block-actions button,
.remove-block {
  min-height: 28px;
  padding: 0.25rem 0.4rem;
}

.remove-block {
  background: #b42318;
  border: 1px solid #b42318;
  border-radius: calc(var(--theme-radius) * 0.45);
  color: #fff;
  cursor: pointer;
  display: block;
  font: 700 0.72rem var(--theme-body-font);
  margin: 0.35rem 0 0 auto;
  min-height: 32px;
  padding: 0.35rem 0.65rem;
  width: auto;
}

.remove-block:hover {
  background: #8f1d14;
  border-color: #8f1d14;
}

.remove-block:focus-visible {
  outline: 2px solid #b42318;
  outline-offset: 2px;
}

.editor-mobile-toolbar {
  display: none;
}

.editor-message {
  flex: 0 0 auto;
  font-size: 0.75rem;
  padding: 0.4rem 0.6rem;
}

.editor-loading {
  flex: 1 1 auto;
  min-height: 0;
}

.editor-panel button:focus-visible,
.editor-panel a:focus-visible,
.editor-canvas button:focus-visible,
.editor-mobile-toolbar button:focus-visible {
  outline: 2px solid var(--theme-primary);
  outline-offset: 2px;
}

@media (max-width: 1100px) {
  .editor-workspace {
    grid-template-columns: minmax(0, 1fr);
  }

  .editor-canvas {
    grid-column: 1;
    grid-row: 1;
  }

  .editor-panel {
    bottom: 0;
    display: none;
    max-height: 100%;
    position: absolute;
    top: 0;
    width: min(340px, calc(100% - 1rem));
    z-index: 5;
  }

  .editor-panel--blocks {
    left: 0;
  }

  .editor-panel--settings {
    right: 0;
  }

  .editor-panel--blocks.editor-panel--drawer-open {
    display: flex;
  }

  .editor-panel--settings:has(.settings-heading) {
    display: none;
  }

  #editor-settings-panel.editor-panel--drawer-open {
    display: block;
  }

  .editor-canvas__panel-controls {
    display: flex;
    gap: 0.25rem;
  }

  .editor-canvas__panel-controls button {
    background: var(--theme-surface);
    border: 1px solid var(--theme-border);
    border-radius: calc(var(--theme-radius) * 0.4);
    color: var(--theme-primary);
    cursor: pointer;
    font: 650 0.65rem var(--theme-body-font);
    min-height: 28px;
    padding: 0.25rem 0.45rem;
  }
}

@media (max-width: 700px) {
  .organization-editor__topbar {
    align-items: flex-start;
    gap: 0.3rem;
    padding: 0.35rem;
  }

  .organization-editor__drafts {
    flex-basis: 100%;
    gap: 0.25rem;
  }

  .organization-editor__identity h2 {
    font-size: 0.8rem;
  }

  .organization-editor__actions {
    align-items: center;
    flex: 1 1 100%;
    width: 100%;
  }

  .organization-editor__publication,
  .organization-editor__published-date {
    flex: 1 1 auto;
    font-size: 0.63rem;
  }

  .organization-editor__actions .editor-button {
    flex: 0 0 auto;
  }

  .draft-manager {
    flex: 1 1 100%;
  }

  .draft-manager__field--select {
    flex: 1 1 9rem;
  }

  .draft-manager__field--name {
    flex: 1 1 7rem;
  }

  .draft-manager__field--select select,
  .draft-manager__field--name input {
    max-width: none;
    width: 100%;
  }

  .editor-workspace {
    flex: 1 1 0;
  }

  .editor-canvas__toolbar {
    align-items: center;
    display: grid;
    grid-template-columns: auto 1fr;
  }

  .editor-canvas__mode-switch {
    grid-column: 1 / -1;
    justify-content: space-between;
    width: 100%;
  }

  .editor-canvas__mode-switch button {
    flex: 1 1 auto;
  }

  .preview-device--mobile,
  .preview-device--telegram {
    border-width: 4px;
    border-radius: 1.4rem;
    padding: 0.3rem 0.2rem;
  }

  .editor-mobile-toolbar {
    background: var(--theme-page);
    border-top: 1px solid var(--theme-border);
    display: grid;
    flex: 0 0 auto;
    gap: 0.35rem;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    padding: 0.4rem 0 max(0.4rem, env(safe-area-inset-bottom));
  }

  .editor-mobile-toolbar button {
    background: var(--theme-surface);
    border: 1px solid var(--theme-border);
    border-radius: calc(var(--theme-radius) * 0.45);
    color: var(--theme-primary);
    cursor: pointer;
    font: 650 0.72rem var(--theme-body-font);
    min-height: 40px;
    padding: 0.35rem 0.25rem;
  }

  .editor-mobile-toolbar button:last-child {
    background: var(--theme-primary);
    border-color: var(--theme-primary);
    color: var(--theme-page);
  }

  .media-item__actions {
    opacity: 1;
    pointer-events: auto;
  }

  .media-item__replace,
  .media-item__delete {
    height: 30px;
    min-width: 30px;
  }
}
</style>
