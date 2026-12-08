<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import ImageUploadDialog from '@/components/ui/ImageUploadDialog.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, BookableResource, OrganizationLocation } from '@/api/types'
import { formatMoney } from '@/composables/useTimezone'
import { useTenantStore } from '@/stores/tenant'

interface ResourceDraft {
  locationId: string
  name: string
  description: string
  hourlyRate: string | number
  deposit: string | number
}

interface TableTemplate {
  id: string
  name: string
  description: string
  shape: 'round' | 'rectangle'
  capacity: number
}

interface PositionedTable {
  resource: BookableResource
  column: number
  row: number
  shape: 'round' | 'rectangle'
}

interface LayoutCell {
  column: number
  row: number
}

interface ChairPosition {
  left: string
  top: string
}

type TemplateFilter = 'all' | 'round' | 'rectangle'

const LAYOUT_COLUMNS = 8
const TEMPLATE_FILTERS: { id: TemplateFilter; label: string }[] = [
  { id: 'all', label: 'Все' },
  { id: 'round', label: 'Круглые' },
  { id: 'rectangle', label: 'Прямоуг.' },
]
const TABLE_TEMPLATES: TableTemplate[] = [
  { id: 'round-2', name: 'Круглый на 2', description: 'Для пары гостей', shape: 'round', capacity: 2 },
  { id: 'round-4', name: 'Круглый на 4', description: 'Компактная посадка', shape: 'round', capacity: 4 },
  { id: 'round-6', name: 'Круглый на 6', description: 'Для большой компании', shape: 'round', capacity: 6 },
  { id: 'rectangle-2', name: 'Прямоугольный на 2', description: 'У стены или окна', shape: 'rectangle', capacity: 2 },
  { id: 'rectangle-4', name: 'Прямоугольный на 4', description: 'Универсальный вариант', shape: 'rectangle', capacity: 4 },
  { id: 'rectangle-6', name: 'Прямоугольный на 6', description: 'Для компании', shape: 'rectangle', capacity: 6 },
]
const tenant = useTenantStore()
const isRestaurant = computed(() => tenant.tenant?.booking_template === 'restaurant')
const resources = ref<BookableResource[]>([])
const locations = ref<OrganizationLocation[]>([])
const layoutLocationId = ref<number | null>(null)
const selectedLayoutResourceId = ref<number | null>(null)
const selectedTemplateId = ref<string | null>(null)
const draggedResourceId = ref<number | null>(null)
const draggedTemplateId = ref<string | null>(null)
const templateFilter = ref<TemplateFilter>('all')
const editingId = ref<number | null>(null)
const loading = ref(false)
const saving = ref(false)
const savingLayout = ref(false)
const savingTablePhoto = ref(false)
const error = ref('')
const notice = ref('')
const draft = reactive<ResourceDraft>(emptyDraft())
const tableDraft = reactive({
  name: '',
  capacity: '',
  tableShape: 'round' as 'round' | 'rectangle',
})
const layoutTables = computed(() =>
  positionedTablesFor(layoutLocationId.value).filter((table) => table.resource.is_active),
)
const inactiveTables = computed(() =>
  resources.value.filter(
    (resource) => resource.location_id === layoutLocationId.value && !resource.is_active,
  ),
)
const selectedLayoutTable = computed(() =>
  layoutTables.value.find((table) => table.resource.id === selectedLayoutResourceId.value) ?? null,
)
const selectedTemplate = computed(() =>
  TABLE_TEMPLATES.find((template) => template.id === selectedTemplateId.value) ?? null,
)
const visibleTemplates = computed(() =>
  TABLE_TEMPLATES.filter((template) =>
    templateFilter.value === 'all' || template.shape === templateFilter.value,
  ),
)
const layoutSeatCount = computed(() =>
  layoutTables.value.reduce((sum, table) => sum + (table.resource.capacity ?? 0), 0),
)
const layoutRowCount = computed(() =>
  Math.max(4, ...layoutTables.value.map((table) => table.row + 1)),
)
const layoutCells = computed<LayoutCell[]>(() =>
  Array.from({ length: LAYOUT_COLUMNS * layoutRowCount.value }, (_, index) => ({
    column: index % LAYOUT_COLUMNS,
    row: Math.floor(index / LAYOUT_COLUMNS),
  })),
)

function emptyDraft(): ResourceDraft {
  return {
    locationId: '',
    name: '',
    description: '',
    hourlyRate: '',
    deposit: '0',
  }
}

function positionedTablesFor(locationId: number | null): PositionedTable[] {
  if (locationId === null) return []

  const tables = resources.value
    .filter((resource) => resource.location_id === locationId)
    .slice()
    .sort((left, right) => left.id - right.id)
  const occupied = new Set<string>()
  const positioned: PositionedTable[] = []
  let nextCellIndex = 0

  for (const resource of tables) {
    let column = resource.layout_column
    let row = resource.layout_row

    if (column === null || row === null || occupied.has(`${column}:${row}`)) {
      while (occupied.has(`${nextCellIndex % LAYOUT_COLUMNS}:${Math.floor(nextCellIndex / LAYOUT_COLUMNS)}`)) {
        nextCellIndex += 1
      }
      column = nextCellIndex % LAYOUT_COLUMNS
      row = Math.floor(nextCellIndex / LAYOUT_COLUMNS)
      nextCellIndex += 1
    }

    occupied.add(`${column}:${row}`)
    positioned.push({
      resource,
      column,
      row,
      shape: resource.table_shape ?? 'round',
    })
  }

  return positioned
}

function isLayoutCellOccupied(column: number, row: number): boolean {
  return layoutTables.value.some((table) => table.column === column && table.row === row)
}

function nextAvailablePosition(
  locationId: number,
  excludingResourceId: number | null = null,
): { layout_column: number; layout_row: number } | null {
  const occupied = new Set(
    positionedTablesFor(locationId)
      .filter((table) => table.resource.id !== excludingResourceId)
      .map((table) => `${table.column}:${table.row}`),
  )

  for (let row = 0; row <= 100; row += 1) {
    for (let column = 0; column < LAYOUT_COLUMNS; column += 1) {
      if (!occupied.has(`${column}:${row}`)) {
        return { layout_column: column, layout_row: row }
      }
    }
  }

  return null
}

function chairPositions(shape: 'round' | 'rectangle', capacity: number): ChairPosition[] {
  if (shape === 'round') {
    return Array.from({ length: capacity }, (_, index) => {
      const angle = -Math.PI / 2 + (index * 2 * Math.PI) / capacity
      return {
        left: `${50 + 62 * Math.cos(angle)}%`,
        top: `${50 + 62 * Math.sin(angle)}%`,
      }
    })
  }

  const topCount = Math.ceil(capacity / 2)
  const bottomCount = capacity - topCount
  return [
    ...Array.from({ length: topCount }, (_, index) => ({
      left: `${((index + 1) / (topCount + 1)) * 100}%`,
      top: '-9%',
    })),
    ...Array.from({ length: bottomCount }, (_, index) => ({
      left: `${((index + 1) / (bottomCount + 1)) * 100}%`,
      top: '109%',
    })),
  ]
}

function changeTableCapacity(delta: number): void {
  if (!selectedLayoutTable.value) return

  const capacity = Number(tableDraft.capacity) || selectedLayoutTable.value.resource.capacity || 1
  tableDraft.capacity = String(Math.min(12, Math.max(1, capacity + delta)))
}

function setTableShape(shape: 'round' | 'rectangle'): void {
  if (selectedLayoutTable.value) tableDraft.tableShape = shape
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const [resourceResponse, locationResponse] = await Promise.all([
      api.get<ApiResponse<BookableResource[]>>('/manage/resources'),
      api.get<ApiResponse<OrganizationLocation[]>>('/locations'),
    ])
    resources.value = resourceResponse.data.data
    locations.value = locationResponse.data.data.filter((location) => location.is_active)
    if (!locations.value.some((location) => location.id === layoutLocationId.value)) {
      layoutLocationId.value = locations.value[0]?.id ?? null
    }
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить ресурсы.').message
  } finally {
    loading.value = false
  }
}

function resetForm(): void {
  editingId.value = null
  Object.assign(draft, emptyDraft())
  error.value = ''
  notice.value = ''
}

function edit(resource: BookableResource): void {
  editingId.value = resource.id
  Object.assign(draft, {
    locationId: String(resource.location_id),
    name: resource.name,
    description: resource.description ?? '',
    hourlyRate: (resource.hourly_rate_cents / 100).toFixed(2),
    deposit: (resource.deposit_cents / 100).toFixed(2),
  })
  error.value = ''
  notice.value = ''
}

function toCents(value: string | number): number | null {
  const normalized = String(value).trim()
  if (!normalized) return null
  const amount = Number(normalized)
  const cents = Math.round(amount * 100)
  return Number.isFinite(amount) && amount >= 0 && Number.isSafeInteger(cents) ? cents : null
}

async function save(): Promise<void> {
  const hourlyRate = toCents(draft.hourlyRate)
  const deposit = toCents(draft.deposit)
  const locationId = Number(draft.locationId)

  if (!locationId || hourlyRate === null || deposit === null) {
    error.value = formatClientError('Выберите филиал и укажите корректные тариф и предоплату.')
    return
  }
  if (deposit > Math.ceil(hourlyRate / 2)) {
    error.value = formatClientError('Предоплата не может превышать стоимость минимального слота в 30 минут.')
    return
  }

  const wasEditing = editingId.value !== null

  saving.value = true
  error.value = ''
  notice.value = ''
  const payload = {
    location_id: locationId,
    name: draft.name.trim(),
    description: draft.description.trim() || null,
    hourly_rate_cents: hourlyRate,
    deposit_cents: deposit,
  }

  try {
    if (wasEditing) {
      await api.patch(`/resources/${editingId.value}`, payload)
    } else {
      await api.post('/resources', payload)
    }
    resetForm()
    notice.value = wasEditing ? 'Ресурс обновлён.' : 'Ресурс добавлен.'
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить ресурс.').message
  } finally {
    saving.value = false
  }
}

async function setActive(resource: BookableResource, active: boolean): Promise<void> {
  error.value = ''
  notice.value = ''

  try {
    if (isRestaurant.value) {
      const position = active
        ? nextAvailablePosition(resource.location_id, resource.id)
        : { layout_column: null, layout_row: null }
      if (!position) {
        error.value = formatClientError('На схеме больше нет свободных мест для столиков.', 'CLIENT-ERR-001')
        return
      }

      await api.patch(`/resources/${resource.id}`, {
        is_active: active,
        ...position,
      })
    } else if (active) {
      await api.patch(`/resources/${resource.id}`, { is_active: true })
    } else {
      await api.delete(`/resources/${resource.id}`)
    }
    if (!active && selectedLayoutResourceId.value === resource.id) {
      clearLayoutSelection()
    }
    notice.value = isRestaurant.value
      ? active ? 'Столик снова добавлен на схему.' : 'Столик убран со схемы.'
      : active ? 'Ресурс снова доступен для бронирования.' : 'Ресурс отключён.'
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось изменить ресурс.').message
  }
}

function startDragging(resourceId: number, event: DragEvent): void {
  if (savingLayout.value) {
    event.preventDefault()
    return
  }

  selectedTemplateId.value = null
  selectedLayoutResourceId.value = resourceId
  draggedResourceId.value = resourceId
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move'
    event.dataTransfer.setData('text/plain', String(resourceId))
  }
}

function selectLayoutTable(resourceId: number): void {
  if (savingLayout.value) return

  const table = resources.value.find((resource) => resource.id === resourceId)
  if (!table) return

  selectedTemplateId.value = null
  selectedLayoutResourceId.value = resourceId
  tableDraft.name = table.name
  tableDraft.capacity = table.capacity === null ? '' : String(table.capacity)
  tableDraft.tableShape = table.table_shape ?? 'round'
}

function selectTemplate(templateId: string): void {
  if (savingLayout.value) return

  selectedLayoutResourceId.value = null
  selectedTemplateId.value = selectedTemplateId.value === templateId ? null : templateId
}

function startDraggingTemplate(templateId: string, event: DragEvent): void {
  if (savingLayout.value) {
    event.preventDefault()
    return
  }

  selectedLayoutResourceId.value = null
  selectedTemplateId.value = templateId
  draggedTemplateId.value = templateId
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'copy'
    event.dataTransfer.setData('text/plain', templateId)
  }
}

function clearLayoutSelection(): void {
  selectedLayoutResourceId.value = null
  selectedTemplateId.value = null
  draggedResourceId.value = null
  draggedTemplateId.value = null
}

function dropOnCell(column: number, row: number): void {
  if (loading.value || savingLayout.value) return

  const templateId = draggedTemplateId.value ?? selectedTemplateId.value
  if (templateId !== null) {
    void installTemplate(templateId, column, row)
    return
  }

  const resourceId = draggedResourceId.value ?? selectedLayoutResourceId.value
  if (resourceId === null) return
  void moveLayoutTable(resourceId, column, row)
}

function nextTableName(locationId: number): string {
  const names = new Set(
    resources.value
      .filter((resource) => resource.location_id === locationId)
      .map((resource) => resource.name.trim().toLocaleLowerCase()),
  )
  let number = 1
  while (names.has(`стол ${number}`)) number += 1
  return `Стол ${number}`
}

async function installTemplate(templateId: string, column: number, row: number): Promise<void> {
  const template = TABLE_TEMPLATES.find((item) => item.id === templateId)
  const locationId = layoutLocationId.value
  if (!template || locationId === null || savingLayout.value) return
  if (isLayoutCellOccupied(column, row)) {
    error.value = formatClientError('Это место уже занято. Выберите свободную клетку.')
    return
  }

  savingLayout.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.post<ApiResponse<BookableResource>>('/resources', {
      location_id: locationId,
      name: nextTableName(locationId),
      hourly_rate_cents: 0,
      deposit_cents: 0,
      capacity: template.capacity,
      table_shape: template.shape,
      layout_column: column,
      layout_row: row,
    })
    resources.value = [...resources.value, response.data.data]
    selectedTemplateId.value = null
    selectedLayoutResourceId.value = response.data.data.id
    tableDraft.name = response.data.data.name
    tableDraft.capacity = String(response.data.data.capacity ?? '')
    tableDraft.tableShape = response.data.data.table_shape ?? template.shape
    notice.value = `${template.name}: столик установлен на плане.`
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось установить столик на плане.').message
  } finally {
    savingLayout.value = false
    draggedTemplateId.value = null
  }
}

async function moveLayoutTable(resourceId: number, column: number, row: number): Promise<void> {
  const table = layoutTables.value.find((item) => item.resource.id === resourceId)
  if (!table || savingLayout.value) return

  const otherTable = layoutTables.value.find((item) =>
    item.resource.id !== resourceId && item.column === column && item.row === row,
  )
  if (otherTable) return
  if (table.column === column && table.row === row) {
    selectedLayoutResourceId.value = null
    return
  }

  savingLayout.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.patch<ApiResponse<BookableResource>>(
      `/resources/${resourceId}`,
      { layout_column: column, layout_row: row },
    )
    resources.value = resources.value.map((resource) =>
      resource.id === resourceId ? response.data.data : resource,
    )
    notice.value = `${table.resource.name}: расположение сохранено.`
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить расположение столика.').message
  } finally {
    savingLayout.value = false
    draggedResourceId.value = null
  }
}

async function saveSelectedTable(): Promise<void> {
  const table = selectedLayoutTable.value?.resource
  const capacity = Number(tableDraft.capacity)
  if (!table || savingLayout.value) return
  if (!tableDraft.name.trim()) {
    error.value = formatClientError('Укажите название столика.')
    return
  }
  if (!Number.isSafeInteger(capacity) || capacity < 1 || capacity > 100) {
    error.value = formatClientError('Вместимость должна быть от 1 до 100 гостей.')
    return
  }

  savingLayout.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.patch<ApiResponse<BookableResource>>(
      `/resources/${table.id}`,
      {
        name: tableDraft.name.trim(),
        capacity,
        table_shape: tableDraft.tableShape,
      },
    )
    resources.value = resources.value.map((resource) =>
      resource.id === table.id ? response.data.data : resource,
    )
    selectLayoutTable(table.id)
    notice.value = 'Изменения столика сохранены.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить столик.').message
  } finally {
    savingLayout.value = false
  }
}

async function uploadTablePhoto(file: File): Promise<void> {
  const table = selectedLayoutTable.value?.resource
  if (!table || !file || savingTablePhoto.value) return
  if (file.size > 5 * 1024 * 1024) {
    error.value = formatClientError('Размер фотографии не должен превышать 5 МБ.')
    return
  }

  const formData = new FormData()
  formData.append('image', file)
  savingTablePhoto.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.post<ApiResponse<{ photo_url: string }>>(
      `/resources/${table.id}/photo`,
      formData,
    )
    resources.value = resources.value.map((resource) =>
      resource.id === table.id
        ? { ...resource, photo_url: response.data.data.photo_url }
        : resource,
    )
    notice.value = `Фото столика «${table.name}» обновлено.`
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить фото столика.').message
  } finally {
    savingTablePhoto.value = false
  }
}

async function removeTablePhoto(): Promise<void> {
  const table = selectedLayoutTable.value?.resource
  if (!table?.photo_url || savingTablePhoto.value) return
  if (!window.confirm(`Удалить фото столика «${table.name}»?`)) return

  savingTablePhoto.value = true
  error.value = ''
  notice.value = ''

  try {
    await api.delete(`/resources/${table.id}/photo`)
    resources.value = resources.value.map((resource) =>
      resource.id === table.id ? { ...resource, photo_url: null } : resource,
    )
    notice.value = `Фото столика «${table.name}» удалено.`
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось удалить фото столика.').message
  } finally {
    savingTablePhoto.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="resources-page">
    <header v-if="!isRestaurant" class="page-heading">
      <div>
        <h2>Ресурсы</h2>
        <p>Добавляйте залы, кабинеты и другие объекты для бронирования.</p>
      </div>
    </header>

    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="notice && !isRestaurant" class="message message--success" role="status">{{ notice }}</p>

    <section v-if="isRestaurant" class="restaurant-editor">
      <header class="editor-head">
        <div>
          <h2>Схема зала</h2>
          <p>Выберите шаблон и нажмите на свободное место или перетащите столик на план.</p>
        </div>
        <div class="editor-stats">
          <div class="editor-stat">
            <strong>{{ layoutTables.length }}</strong>
            <span>столиков</span>
          </div>
          <div class="editor-stat">
            <strong>{{ layoutSeatCount }}</strong>
            <span>посадочных мест</span>
          </div>
          <label v-if="locations.length" class="editor-location">
            <span class="sr-only">Филиал</span>
            <select v-model.number="layoutLocationId" aria-label="Филиал" @change="clearLayoutSelection">
              <option v-for="location in locations" :key="location.id" :value="location.id">
                {{ location.name }}
              </option>
            </select>
          </label>
        </div>
      </header>

      <div v-if="!locations.length" class="editor-panel editor-empty">
        Сначала добавьте и включите филиал, чтобы создать схему зала.
      </div>

      <div v-else class="editor-layout">
        <aside class="editor-panel template-panel" aria-label="Шаблоны столиков">
          <h3>Шаблоны</h3>
          <p class="editor-hint">Нажмите шаблон или перетащите его на схему.</p>
          <div class="template-tabs" role="group" aria-label="Фильтр шаблонов">
            <button
              v-for="filter in TEMPLATE_FILTERS"
              :key="filter.id"
              type="button"
              :class="{ 'is-active': templateFilter === filter.id }"
              :aria-pressed="templateFilter === filter.id"
              @click="templateFilter = filter.id"
            >
              {{ filter.label }}
            </button>
          </div>
          <p v-if="loading" class="editor-hint" role="status">Загружаем схему зала…</p>
          <div class="template-list">
            <button
              v-for="template in visibleTemplates"
              :key="template.id"
              type="button"
              class="template-option"
              :class="{ 'is-selected': selectedTemplateId === template.id }"
              :aria-pressed="selectedTemplateId === template.id"
              :draggable="!loading && !savingLayout"
              :disabled="loading || savingLayout"
              @click="selectTemplate(template.id)"
              @dragstart="startDraggingTemplate(template.id, $event)"
              @dragend="draggedTemplateId = null"
            >
              <span class="template-preview">
                <span class="table-widget" :class="`table-widget--${template.shape}`">
                  <i
                    v-for="(chair, index) in chairPositions(template.shape, template.capacity)"
                    :key="index"
                    class="table-chair"
                    :style="{ left: chair.left, top: chair.top }"
                    aria-hidden="true"
                  />
                  <span class="table-face" />
                </span>
              </span>
              <span class="template-copy">
                <strong>{{ template.name }}</strong>
                <small>{{ template.description }}</small>
              </span>
            </button>
          </div>
        </aside>

        <section class="editor-main" aria-label="Настройка плана зала">
          <div class="board-head">
            <p class="editor-status" role="status">
              <template v-if="selectedTemplate">
                Выбран шаблон <strong>{{ selectedTemplate.name }}</strong>. Нажмите на свободное место.
              </template>
              <template v-else-if="selectedLayoutTable">
                Выбран <strong>{{ selectedLayoutTable.resource.name }}</strong>. Перетащите столик или нажмите на свободное место, чтобы переставить.
              </template>
              <template v-else>Выберите шаблон или нажмите на столик на схеме.</template>
            </p>
            <button
              v-if="selectedTemplate || selectedLayoutTable"
              type="button"
              class="editor-link"
              @click="clearLayoutSelection"
            >
              Снять выбор
            </button>
          </div>

          <div class="room-frame">
            <div class="room-windows" aria-hidden="true"><i /><i /><i /></div>
            <div class="floor-scroll">
              <div
                class="floor-board"
                :class="{ 'is-placing': selectedTemplateId !== null || draggedTemplateId !== null }"
                aria-label="План зала"
              >
                <button
                  v-for="cell in layoutCells"
                  :key="`${cell.column}:${cell.row}`"
                  type="button"
                  class="floor-cell"
                  :class="{
                    'is-ready': selectedTemplateId !== null || selectedLayoutResourceId !== null,
                    'is-occupied': isLayoutCellOccupied(cell.column, cell.row),
                  }"
                  :style="{ gridColumn: cell.column + 1, gridRow: cell.row + 1 }"
                  :aria-label="`Свободное место, ряд ${cell.row + 1}, позиция ${cell.column + 1}`"
                  :disabled="loading || savingLayout || isLayoutCellOccupied(cell.column, cell.row)"
                  @click="dropOnCell(cell.column, cell.row)"
                  @dragover.prevent
                  @drop.prevent="dropOnCell(cell.column, cell.row)"
                />
                <button
                  v-for="table in layoutTables"
                  :key="table.resource.id"
                  type="button"
                  class="floor-table"
                  :class="{
                    'is-selected': selectedLayoutResourceId === table.resource.id,
                    'is-dragging': draggedResourceId === table.resource.id,
                  }"
                  :style="{ gridColumn: table.column + 1, gridRow: table.row + 1 }"
                  :draggable="!loading && !savingLayout"
                  :disabled="loading || savingLayout"
                  :aria-pressed="selectedLayoutResourceId === table.resource.id"
                  :aria-label="`${
                    selectedLayoutResourceId === table.resource.id ? tableDraft.name : table.resource.name
                  }, ${
                    selectedLayoutResourceId === table.resource.id
                      ? Number(tableDraft.capacity) || table.resource.capacity || 'вместимость не задана'
                      : table.resource.capacity ?? 'вместимость не задана'
                  } мест`"
                  @click.stop="selectLayoutTable(table.resource.id)"
                  @dragstart="startDragging(table.resource.id, $event)"
                  @dragend="draggedResourceId = null"
                >
                  <span
                    class="table-widget"
                    :class="`table-widget--${selectedLayoutResourceId === table.resource.id ? tableDraft.tableShape : table.shape}`"
                  >
                    <i
                      v-for="(chair, index) in chairPositions(
                        selectedLayoutResourceId === table.resource.id ? tableDraft.tableShape : table.shape,
                        selectedLayoutResourceId === table.resource.id
                          ? Number(tableDraft.capacity) || table.resource.capacity || 1
                          : table.resource.capacity ?? 1,
                      )"
                      :key="index"
                      class="table-chair"
                      :style="{ left: chair.left, top: chair.top }"
                      aria-hidden="true"
                    />
                    <span class="table-face" />
                  </span>
                  <span class="floor-table-label">
                    <strong>
                      {{
                        selectedLayoutResourceId === table.resource.id
                          ? tableDraft.name
                          : table.resource.name
                      }}
                    </strong>
                    <small>
                      {{
                        selectedLayoutResourceId === table.resource.id
                          ? tableDraft.capacity
                          : table.resource.capacity ?? '—'
                      }} мест
                    </small>
                  </span>
                </button>
              </div>
            </div>
            <div class="room-door"><span>Вход</span></div>
          </div>

          <form class="editor-panel table-inspector" @submit.prevent="saveSelectedTable">
            <h3>Настройки столика</h3>
            <label class="inspector-field">
              <span>Название</span>
              <input
                v-model.trim="tableDraft.name"
                maxlength="255"
                required
                :disabled="!selectedLayoutTable || savingLayout"
              />
            </label>
            <div class="inspector-field">
              <span>Вместимость</span>
              <div class="capacity-stepper">
                <button
                  type="button"
                  aria-label="Уменьшить вместимость"
                  :disabled="!selectedLayoutTable || savingLayout || Number(tableDraft.capacity) <= 1"
                  @click="changeTableCapacity(-1)"
                >−</button>
                <output aria-live="polite">{{ selectedLayoutTable ? tableDraft.capacity : '–' }}</output>
                <button
                  type="button"
                  aria-label="Увеличить вместимость"
                  :disabled="!selectedLayoutTable || savingLayout || Number(tableDraft.capacity) >= 12"
                  @click="changeTableCapacity(1)"
                >+</button>
              </div>
            </div>
            <div class="inspector-field">
              <span>Форма</span>
              <div class="shape-switch" role="group" aria-label="Форма столика">
                <button
                  type="button"
                  :class="{ 'is-active': tableDraft.tableShape === 'round' }"
                  :aria-pressed="tableDraft.tableShape === 'round'"
                  :disabled="!selectedLayoutTable || savingLayout"
                  @click="setTableShape('round')"
                >Круглый</button>
                <button
                  type="button"
                  :class="{ 'is-active': tableDraft.tableShape === 'rectangle' }"
                  :aria-pressed="tableDraft.tableShape === 'rectangle'"
                  :disabled="!selectedLayoutTable || savingLayout"
                  @click="setTableShape('rectangle')"
                >Прямоуг.</button>
              </div>
            </div>
            <div class="inspector-field table-photo-field">
              <span>Фото столика</span>
              <img
                v-if="selectedLayoutTable?.resource.photo_url"
                class="table-photo-preview"
                :src="selectedLayoutTable.resource.photo_url"
                :alt="`Фото: ${selectedLayoutTable.resource.name}`"
              />
              <p class="editor-hint">
                Фото поможет клиенту узнать столик в зале. JPG, PNG или WebP, до 5 МБ.
              </p>
              <div class="inspector-photo-actions">
                <ImageUploadDialog
                  :current-count="0"
                  :max-count="1"
                  :disabled="!selectedLayoutTable || savingTablePhoto"
                  :button-label="savingTablePhoto
                    ? 'Загружаем…'
                    : selectedLayoutTable?.resource.photo_url
                      ? 'Заменить фото'
                      : 'Добавить фото'"
                  aria-label="Добавить или заменить фото столика"
                  trigger-class="editor-link"
                  @files="uploadTablePhoto($event[0])"
                />
                <button
                  v-if="selectedLayoutTable?.resource.photo_url"
                  type="button"
                  class="editor-link editor-link--danger"
                  :disabled="savingTablePhoto"
                  @click="removeTablePhoto"
                >
                  Удалить фото
                </button>
              </div>
            </div>
            <div class="inspector-actions">
              <BaseButton type="submit" :loading="savingLayout" :disabled="!selectedLayoutTable">
                Сохранить
              </BaseButton>
              <BaseButton
                type="button"
                variant="ghost"
                :disabled="!selectedLayoutTable || savingLayout"
                @click="selectedLayoutTable && setActive(selectedLayoutTable.resource, false)"
              >
                Убрать со схемы
              </BaseButton>
              <span v-if="notice" class="editor-toast" role="status">{{ notice }}</span>
            </div>
          </form>

          <details v-if="inactiveTables.length" class="editor-panel inactive-panel">
            <summary>Отключённые столики ({{ inactiveTables.length }})</summary>
            <div v-for="table in inactiveTables" :key="table.id" class="inactive-table">
              <span>{{ table.name }} · {{ table.capacity ?? '—' }} мест</span>
              <button type="button" class="editor-link" @click="setActive(table, true)">Вернуть на схему</button>
            </div>
          </details>
        </section>
      </div>
    </section>

    <section v-if="!isRestaurant" class="resource-form">
      <header class="section-heading">
        <h3>{{ editingId ? 'Изменить ресурс' : 'Добавить ресурс' }}</h3>
        <button v-if="editingId" type="button" class="text-button" @click="resetForm">Отмена</button>
      </header>
      <p v-if="!locations.length" class="field-help">
        Сначала добавьте и включите филиал, чтобы привязать к нему ресурс.
      </p>
      <form v-else class="form-grid" @submit.prevent="save">
        <label class="field">
          <span>Филиал</span>
          <select v-model="draft.locationId" required>
            <option value="" disabled>Выберите филиал</option>
            <option v-for="location in locations" :key="location.id" :value="String(location.id)">
              {{ location.name }}
            </option>
          </select>
        </label>
        <label class="field">
          <span>Название</span>
          <input v-model.trim="draft.name" maxlength="255" required />
        </label>
        <label class="field field--wide">
          <span>Описание</span>
          <textarea v-model.trim="draft.description" rows="2" maxlength="10000"></textarea>
        </label>
        <label v-if="!isRestaurant" class="field">
          <span>Тариф за час, {{ tenant.tenant?.currency ?? 'USD' }}</span>
          <input v-model="draft.hourlyRate" type="number" min="0" step="0.01" required />
        </label>
        <label v-if="!isRestaurant" class="field">
          <span>Предоплата, {{ tenant.tenant?.currency ?? 'USD' }}</span>
          <input v-model="draft.deposit" type="number" min="0" step="0.01" required />
        </label>
        <p class="field-help field--wide">
          Длительность выбирается шагом 30 минут. Расписание и перерывы берутся из графика филиала.
          Предоплата 0 означает бронирование без оплаты.
        </p>
        <div class="form-actions field--wide">
          <BaseButton type="submit" :loading="saving">
            {{ editingId ? 'Сохранить изменения' : 'Добавить ресурс' }}
          </BaseButton>
        </div>
      </form>
    </section>

    <div v-if="!isRestaurant && loading && !resources.length" class="state-card" role="status">Загружаем ресурсы…</div>
    <div v-else-if="!isRestaurant && !resources.length" class="state-card">
      Ресурсов пока нет. Добавьте первый ресурс выше.
    </div>
    <div v-else-if="!isRestaurant && resources.length" class="resource-list">
      <article
        v-for="resource in resources"
        :key="resource.id"
        class="resource-card"
        :class="{ 'resource-card--inactive': !resource.is_active }"
      >
        <div class="resource-card__main">
          <div>
            <h3>{{ resource.name }}</h3>
            <p>{{ resource.location.name }}</p>
            <p v-if="resource.description" class="resource-card__description">{{ resource.description }}</p>
          </div>
          <div v-if="isRestaurant" class="resource-card__prices">
            <strong>{{ resource.capacity ?? 'Вместимость не задана' }}<template v-if="resource.capacity"> мест</template></strong>
          </div>
          <div v-else class="resource-card__prices">
            <strong>{{ formatMoney(resource.hourly_rate_cents, tenant.tenant?.currency ?? 'USD') }} / час</strong>
            <span>Предоплата: {{ formatMoney(resource.deposit_cents, tenant.tenant?.currency ?? 'USD') }}</span>
          </div>
        </div>
        <span class="resource-status" :class="{ 'resource-status--inactive': !resource.is_active }">
          {{ resource.is_active ? 'Активен' : 'Отключён' }}
        </span>
        <div class="resource-card__actions">
          <BaseButton variant="secondary" @click="edit(resource)">Изменить</BaseButton>
          <BaseButton
            :variant="resource.is_active ? 'ghost' : 'secondary'"
            @click="setActive(resource, !resource.is_active)"
          >
            {{ resource.is_active ? 'Отключить' : 'Включить' }}
          </BaseButton>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped>
.resources-page {
  display: grid;
  gap: 1rem;
}

.page-heading h2 {
  color: #23392d;
  font-size: 1.35rem;
  margin: 0;
}

.page-heading p,
.resource-card p,
.field-help {
  color: #758078;
}

.page-heading p {
  font-size: 0.88rem;
  margin: 0.35rem 0 0;
}

.resource-form,
.floor-plan,
.resource-card,
.state-card {
  background: #fff;
  border: 1px solid #e6ece6;
  border-radius: 1rem;
  box-shadow: 0 10px 32px #20372a08;
}

.resource-form {
  padding: 1.2rem;
}

.floor-plan {
  display: grid;
  gap: 1rem;
  min-width: 0;
  padding: 1.2rem;
}

.floor-plan__location {
  display: grid;
  gap: 0.35rem;
  min-width: min(100%, 14rem);
}

.floor-plan__location span {
  color: #53645a;
  font-size: 0.82rem;
  font-weight: 700;
}

.floor-plan__location select {
  background: #fff;
  border: 1px solid #dfe7df;
  border-radius: 0.65rem;
  color: #24372d;
  font: inherit;
  min-height: 2.75rem;
  padding: 0.55rem 0.7rem;
}

.floor-plan__count {
  color: #758078;
  display: inline-block;
  font-size: 0.78rem;
  margin-top: 0.45rem;
}

.floor-plan__workspace {
  align-items: start;
  display: grid;
  gap: 1rem;
  grid-template-columns: minmax(13rem, 0.75fr) minmax(0, 2fr);
  min-width: 0;
}

.floor-plan__templates {
  display: grid;
  gap: 0.55rem;
}

.floor-plan__templates h4,
.floor-plan__inspector h4 {
  color: #23392d;
  margin: 0;
}

.floor-plan__template {
  align-items: center;
  background: #fff;
  border: 1px solid #dfe7df;
  border-radius: 0.75rem;
  color: #23392d;
  cursor: grab;
  display: flex;
  gap: 0.7rem;
  min-width: 0;
  padding: 0.65rem;
  text-align: left;
}

.floor-plan__template:hover:not(:disabled),
.floor-plan__template:focus-visible {
  border-color: #7d9d88;
  outline: 2px solid #56807333;
}

.floor-plan__template--selected {
  background: #e8f3e9;
  border-color: #315f49;
  box-shadow: 0 0 0 2px #4e8a5a25;
}

.floor-plan__template:disabled {
  cursor: default;
  opacity: 0.65;
}

.floor-plan__template-shape {
  background: #e8f3e9;
  border: 2px solid #7d9d88;
  flex: 0 0 auto;
  height: 2.4rem;
  width: 2.4rem;
}

.floor-plan__template-shape--round {
  border-radius: 50%;
}

.floor-plan__template-shape--rectangle {
  border-radius: 0.45rem;
  height: 1.8rem;
  width: 2.7rem;
}

.floor-plan__template-copy {
  display: grid;
  gap: 0.2rem;
  min-width: 0;
}

.floor-plan__template-copy strong,
.floor-plan__template-copy small {
  overflow: hidden;
  text-overflow: ellipsis;
}

.floor-plan__template-copy strong {
  font-size: 0.82rem;
}

.floor-plan__template-copy small {
  color: #758078;
  font-size: 0.72rem;
}

.floor-plan__main {
  display: grid;
  gap: 0.8rem;
  min-width: 0;
}

.floor-plan__selection {
  align-items: center;
  color: #356a49;
  display: flex;
  flex-wrap: wrap;
  font-size: 0.85rem;
  gap: 0.5rem;
  margin: 0;
}

.floor-plan__board--placing .floor-plan__cell:not(:disabled) {
  background: #eef6ee;
  border-color: #7d9d88;
}

.floor-plan__scroll {
  max-width: 100%;
  overflow: auto;
}

.floor-plan__board {
  background-color: #f5f8f5;
  background-image: radial-gradient(#d8e2d9 1px, transparent 1px);
  background-size: 1rem 1rem;
  border: 1px solid #e1e9e1;
  border-radius: 0.8rem;
  display: grid;
  gap: 0.45rem;
  grid-template-columns: repeat(8, minmax(5.5rem, 1fr));
  min-width: 49rem;
  padding: 0.75rem;
}

.floor-plan__cell {
  background: #ffffff80;
  border: 1px dashed #cbd8cc;
  border-radius: 0.7rem;
  cursor: pointer;
  min-width: 0;
}

.floor-plan__cell:hover:not(:disabled),
.floor-plan__cell:focus-visible {
  background: #e8f1e9;
  border-color: #568073;
  outline: 2px solid #56807355;
}

.floor-plan__cell:disabled {
  background: transparent;
  border-color: transparent;
  cursor: default;
}

.floor-plan__table {
  align-items: center;
  align-self: center;
  background: #fff;
  border: 2px solid #7d9d88;
  box-shadow: 0 3px 8px #20372a18;
  color: #23392d;
  cursor: grab;
  display: grid;
  gap: 0.15rem;
  justify-self: center;
  max-width: 100%;
  min-width: 0;
  overflow: hidden;
  padding: 0.45rem;
  text-align: center;
  touch-action: manipulation;
  z-index: 1;
}

.floor-plan__table--round {
  aspect-ratio: 1;
  border-radius: 50%;
  height: auto;
  width: min(88%, 6.3rem);
}

.floor-plan__table--rectangle {
  border-radius: 0.75rem;
  height: 4rem;
  width: 92%;
}

.floor-plan__table--selected {
  background: #e8f3e9;
  border-color: #315f49;
  box-shadow: 0 0 0 3px #4e8a5a35, 0 4px 12px #20372a20;
}

.floor-plan__table--dragging {
  cursor: grabbing;
  opacity: 0.5;
}

.floor-plan__table--inactive {
  background: #f0f1ef;
  border-style: dashed;
  opacity: 0.6;
}

.floor-plan__table strong,
.floor-plan__table span {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.floor-plan__table strong {
  font-size: 0.76rem;
}

.floor-plan__table span {
  color: #68776e;
  font-size: 0.7rem;
}

.floor-plan__inspector {
  border: 1px solid #e1e9e1;
  border-radius: 0.8rem;
  display: grid;
  gap: 0.8rem;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  padding: 1rem;
}

.floor-plan__inspector h4,
.floor-plan__inspector-actions {
  grid-column: 1 / -1;
}

.floor-plan__inspector-actions {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
}

.section-heading,
.resource-card__main,
.resource-card__actions,
.form-actions {
  align-items: center;
  display: flex;
  gap: 0.8rem;
  justify-content: space-between;
}

.section-heading h3,
.resource-card h3 {
  color: #23392d;
  margin: 0;
}

.form-grid {
  display: grid;
  gap: 0.9rem;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  margin-top: 1rem;
}

.field {
  display: grid;
  gap: 0.4rem;
}

.field span {
  color: #53645a;
  font-size: 0.82rem;
  font-weight: 700;
}

.field input,
.field select,
.field textarea {
  background: #fff;
  border: 1px solid #dfe7df;
  border-radius: 0.65rem;
  color: #24372d;
  font: inherit;
  min-width: 0;
  padding: 0.72rem 0.8rem;
  width: 100%;
}

.field--wide {
  grid-column: 1 / -1;
}

.field-help {
  font-size: 0.82rem;
  line-height: 1.5;
  margin: 0;
}

.text-button {
  background: none;
  border: 0;
  color: #356a49;
  cursor: pointer;
  font: inherit;
}

.resource-list {
  display: grid;
  gap: 0.8rem;
}

.resource-card {
  display: grid;
  gap: 0.7rem;
  padding: 1rem 1.2rem;
}

.resource-card--inactive {
  opacity: 0.7;
}

.resource-card__main {
  align-items: flex-start;
}

.resource-card p {
  margin: 0.25rem 0 0;
}

.resource-card__description {
  max-width: 45rem;
}

@media (max-width: 900px) {
  .floor-plan__workspace {
    grid-template-columns: minmax(0, 1fr);
  }

  .floor-plan__templates {
    grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr));
  }

  .floor-plan__templates h4,
  .floor-plan__templates > .field-help {
    grid-column: 1 / -1;
  }
}

@media (max-width: 600px) {
  .section-heading {
    align-items: flex-start;
    flex-direction: column;
  }

  .floor-plan__inspector {
    grid-template-columns: minmax(0, 1fr);
  }

  .floor-plan__inspector h4,
  .floor-plan__inspector-actions {
    grid-column: auto;
  }
}

.resource-card__prices {
  display: grid;
  gap: 0.25rem;
  text-align: right;
}

.resource-card__prices strong {
  color: #23392d;
}

.resource-card__prices span,
.resource-status {
  color: #758078;
  font-size: 0.82rem;
}

.resource-status--inactive {
  color: #a35645;
}

.state-card {
  color: #758078;
  padding: 1.5rem;
  text-align: center;
}

@media (max-width: 640px) {
  .form-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .field--wide {
    grid-column: auto;
  }

  .resource-card__main {
    display: grid;
  }

  .resource-card__prices {
    text-align: left;
  }

  .resource-card__actions {
    flex-wrap: wrap;
    justify-content: flex-start;
  }

  .floor-plan {
    padding: 1rem;
  }

  .floor-plan > .section-heading {
    align-items: stretch;
    flex-direction: column;
  }

  .floor-plan__location {
    min-width: 0;
  }
}

.restaurant-editor {
  --editor-bg: #eef1ec;
  --editor-card: #fff;
  --editor-ink: #16302a;
  --editor-muted: #6b7d76;
  --editor-line: #dbe3dd;
  --editor-brand: #204c43;
  --editor-brand-2: #2f6b5d;
  --editor-soft: #e4efe8;
  --editor-floor: #e9e4d8;
  --editor-floor-line: #ddd6c5;
  --editor-wall: #204c43;
  --editor-table: #fffdf8;
  --editor-table-edge: #b9a98a;
  --editor-chair: #8aa89b;
  --editor-shadow: 0 1px 2px #16302a0f, 0 8px 24px #16302a0f;
  background: var(--editor-bg);
  border-radius: 1.25rem;
  box-sizing: border-box;
  color: var(--editor-ink);
  display: grid;
  font-family: Montserrat, system-ui, sans-serif;
  font-size: 0.94rem;
  gap: 1rem;
  line-height: 1.45;
  margin: 0 auto;
  max-width: 1180px;
  min-width: 0;
  padding: 1.25rem 1rem 2.5rem;
  width: 100%;
}

.restaurant-editor *,
.restaurant-editor *::before,
.restaurant-editor *::after {
  box-sizing: border-box;
}

.editor-head {
  align-items: flex-end;
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
  justify-content: space-between;
}

.editor-head h2 {
  color: var(--editor-ink);
  font-size: 1.6rem;
  font-weight: 700;
  letter-spacing: -0.01em;
  margin: 0 0 0.25rem;
}

.editor-head p {
  color: var(--editor-muted);
  margin: 0;
  max-width: 52ch;
}

.editor-stats {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
}

.editor-stat {
  background: var(--editor-card);
  border: 1px solid var(--editor-line);
  border-radius: 0.875rem;
  min-width: 6rem;
  padding: 0.5rem 1rem;
}

.editor-stat strong,
.editor-stat span {
  display: block;
}

.editor-stat strong {
  color: var(--editor-brand);
  font-size: 1.35rem;
}

.editor-stat span {
  color: var(--editor-muted);
  font-size: 0.78rem;
}

.editor-location select {
  background: var(--editor-card);
  border: 1px solid var(--editor-line);
  border-radius: 0.75rem;
  color: var(--editor-ink);
  font: inherit;
  min-width: 10.6rem;
  padding: 0.65rem 0.75rem;
}

.editor-panel {
  background: var(--editor-card);
  border: 1px solid var(--editor-line);
  border-radius: 1.25rem;
  box-shadow: var(--editor-shadow);
  padding: 1rem;
}

.editor-empty {
  color: var(--editor-muted);
  text-align: center;
}

.editor-layout {
  align-items: start;
  display: grid;
  gap: 1rem;
  grid-template-columns: 260px minmax(0, 1fr);
  min-width: 0;
}

.template-panel h3,
.table-inspector h3 {
  color: var(--editor-ink);
  font-size: 1rem;
  font-weight: 700;
  margin: 0 0 0.25rem;
}

.editor-hint {
  color: var(--editor-muted);
  font-size: 0.82rem;
  margin: 0 0 0.75rem;
}

.template-tabs,
.shape-switch {
  background: var(--editor-soft);
  border-radius: 0.75rem;
  display: flex;
  gap: 0.2rem;
  padding: 0.2rem;
}

.template-tabs {
  margin-bottom: 0.65rem;
}

.template-tabs button,
.shape-switch button {
  background: transparent;
  border: 0;
  border-radius: 0.6rem;
  color: var(--editor-muted);
  cursor: pointer;
  flex: 1;
  font: inherit;
  font-size: 0.8rem;
  font-weight: 600;
  min-width: 0;
  padding: 0.5rem 0.35rem;
}

.template-tabs button.is-active,
.shape-switch button.is-active {
  background: var(--editor-card);
  box-shadow: 0 1px 3px #0000001a;
  color: var(--editor-brand);
}

.template-tabs button:focus-visible,
.shape-switch button:focus-visible,
.editor-link:focus-visible,
.template-option:focus-visible,
.floor-cell:focus-visible,
.floor-table:focus-visible,
.capacity-stepper button:focus-visible {
  outline: 2px solid var(--editor-brand-2);
  outline-offset: 2px;
}

.template-list {
  display: grid;
  gap: 0.5rem;
}

.template-option {
  align-items: center;
  background: var(--editor-card);
  border: 1px solid var(--editor-line);
  border-radius: 0.875rem;
  color: var(--editor-ink);
  cursor: grab;
  display: flex;
  font: inherit;
  gap: 0.75rem;
  min-width: 0;
  padding: 0.5rem 0.625rem;
  text-align: left;
  transition: border-color 0.15s, background 0.15s;
}

.template-option:hover:not(:disabled) {
  border-color: var(--editor-brand-2);
}

.template-option.is-selected {
  background: var(--editor-soft);
  border-color: var(--editor-brand);
  box-shadow: inset 0 0 0 1px var(--editor-brand);
}

.template-option:disabled {
  cursor: default;
  opacity: 0.65;
}

.template-preview {
  align-items: center;
  display: flex;
  flex: 0 0 54px;
  height: 46px;
  justify-content: center;
  position: relative;
}

.table-widget {
  display: block;
  position: relative;
}

.table-widget--round .table-face {
  border-radius: 50%;
}

.table-widget--rectangle .table-face {
  border-radius: 10px;
}

.table-face {
  background: var(--editor-table);
  border: 2px solid var(--editor-table-edge);
  box-shadow: 0 2px 4px #0000001f;
  inset: 0;
  position: absolute;
  z-index: 1;
}

.table-chair {
  background: var(--editor-chair);
  border-radius: 40%;
  height: 15%;
  min-height: 7px;
  min-width: 7px;
  position: absolute;
  transform: translate(-50%, -50%);
  width: 15%;
  z-index: 0;
}

.template-preview .table-widget--round {
  height: 30px;
  width: 30px;
}

.template-preview .table-widget--rectangle {
  height: 22px;
  width: 36px;
}

.template-preview .table-chair {
  height: 7px;
  min-height: 0;
  min-width: 0;
  width: 7px;
}

.template-copy {
  display: block;
  min-width: 0;
}

.template-copy strong,
.template-copy small {
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
}

.template-copy strong {
  font-size: 0.87rem;
}

.template-copy small {
  color: var(--editor-muted);
  font-size: 0.74rem;
}

.editor-main {
  display: grid;
  gap: 0.75rem;
  min-width: 0;
}

.board-head {
  align-items: center;
  display: flex;
  gap: 0.5rem;
  justify-content: space-between;
  min-height: 2.4rem;
}

.editor-status {
  color: var(--editor-muted);
  font-size: 0.85rem;
  margin: 0;
}

.editor-status strong {
  color: var(--editor-ink);
}

.editor-link {
  background: none;
  border: 0;
  color: var(--editor-brand);
  cursor: pointer;
  flex: 0 0 auto;
  font: inherit;
  font-size: 0.84rem;
  font-weight: 600;
  padding: 0.25rem 0.5rem;
}

.room-frame {
  background: var(--editor-wall);
  border-radius: 1.375rem;
  box-shadow: var(--editor-shadow);
  padding: 0.625rem;
}

.room-windows {
  display: flex;
  gap: 1rem;
  justify-content: space-around;
  margin: 0 0 0.5rem;
  padding: 0 12%;
}

.room-windows i {
  background: #ffffff8c;
  border-radius: 3px;
  height: 6px;
  width: 16%;
}

.floor-scroll {
  max-width: 100%;
  overflow-x: auto;
}

.floor-board {
  background:
    repeating-linear-gradient(
      90deg,
      transparent 0 calc(12.5% - 1px),
      var(--editor-floor-line) calc(12.5% - 1px) 12.5%
    ),
    var(--editor-floor);
  border-radius: 0.875rem;
  display: grid;
  gap: 6px;
  grid-auto-rows: 5.25rem;
  grid-template-columns: repeat(8, minmax(78px, 1fr));
  min-width: 680px;
  padding: 10px;
}

.floor-cell {
  align-items: center;
  aspect-ratio: 1 / 0.92;
  background: transparent;
  border: 1.5px dashed transparent;
  border-radius: 0.75rem;
  color: var(--editor-brand-2);
  cursor: pointer;
  display: grid;
  font: inherit;
  justify-items: center;
  min-width: 0;
  padding: 0;
  position: relative;
  transition: background 0.12s, border-color 0.12s;
}

.floor-cell.is-ready:hover:not(:disabled),
.floor-cell.is-ready:focus-visible {
  background: #204c431f;
  border-color: var(--editor-brand-2);
}

.floor-cell.is-ready:hover:not(:disabled)::after,
.floor-cell.is-ready:focus-visible::after {
  content: '+';
  font-size: 1.5rem;
  font-weight: 600;
}

.floor-cell.is-occupied {
  cursor: default;
}

.floor-cell:disabled {
  background: transparent;
  border-color: transparent;
}

.floor-table {
  align-items: center;
  background: transparent;
  border: 0;
  color: var(--editor-ink);
  cursor: grab;
  display: grid;
  height: 100%;
  justify-items: center;
  min-width: 0;
  overflow: visible;
  padding: 0;
  position: relative;
  touch-action: manipulation;
  width: 100%;
  z-index: 2;
}

.floor-table:active {
  cursor: grabbing;
}

.floor-table.is-dragging {
  opacity: 0.5;
}

.floor-table.is-selected .table-face {
  background: #e6f2ec;
  border-color: var(--editor-brand);
  box-shadow: 0 0 0 4px #2f6b5d47, 0 4px 10px #0000002e;
}

.floor-table.is-selected .table-chair {
  background: var(--editor-brand);
}

.floor-table.is-selected .floor-table-label strong {
  color: #16302a;
}

.floor-table .table-widget--round {
  aspect-ratio: 1;
  width: 64%;
}

.floor-table .table-widget--rectangle {
  height: 52%;
  width: 72%;
}

.floor-table-label {
  display: grid;
  inset: 0;
  line-height: 1.15;
  place-content: center;
  pointer-events: none;
  position: absolute;
  text-align: center;
  z-index: 2;
}

.floor-table-label strong {
  font-size: 0.76rem;
  max-width: 7ch;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.floor-table-label small {
  color: var(--editor-muted);
  font-size: 0.66rem;
}

.room-door {
  display: flex;
  justify-content: center;
  margin-top: 0.5rem;
}

.room-door span {
  background: #ffffff2e;
  border-radius: 0 0 0.75rem 0.75rem;
  color: #fff;
  font-size: 0.74rem;
  font-weight: 600;
  padding: 0.25rem 1.375rem;
}

.table-inspector {
  align-items: end;
  display: grid;
  gap: 0.75rem;
  grid-template-columns: 1.2fr 0.9fr 1.2fr;
}

.table-inspector h3,
.inspector-actions {
  grid-column: 1 / -1;
}

.inspector-field {
  display: grid;
  gap: 0.35rem;
  min-width: 0;
}

.inspector-field > span {
  color: var(--editor-muted);
  font-size: 0.78rem;
  font-weight: 600;
}

.inspector-field input {
  background: var(--editor-card);
  border: 1px solid var(--editor-line);
  border-radius: 0.75rem;
  color: var(--editor-ink);
  font: inherit;
  min-width: 0;
  padding: 0.65rem 0.75rem;
  width: 100%;
}

.inspector-field input:focus-visible,
.editor-location select:focus-visible {
  outline: 2px solid var(--editor-brand-2);
  outline-offset: 2px;
}

.inspector-field input:disabled {
  opacity: 0.55;
}

.table-photo-field {
  align-items: start;
  grid-column: 1 / -1;
}

.table-photo-preview {
  aspect-ratio: 16 / 9;
  background: var(--editor-soft);
  border: 1px solid var(--editor-line);
  border-radius: 0.75rem;
  max-height: 15rem;
  object-fit: cover;
  width: min(100%, 24rem);
}

.inspector-photo-actions {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.editor-link--danger {
  color: #a64b40;
}

.inspector-photo-actions button:disabled {
  cursor: default;
  opacity: 0.5;
}

.capacity-stepper {
  align-items: center;
  background: var(--editor-card);
  border: 1px solid var(--editor-line);
  border-radius: 0.75rem;
  display: flex;
  min-height: 2.7rem;
  overflow: hidden;
}

.capacity-stepper button {
  align-self: stretch;
  background: var(--editor-soft);
  border: 0;
  color: var(--editor-brand);
  cursor: pointer;
  font-size: 1.2rem;
  font-weight: 700;
  width: 2.5rem;
}

.capacity-stepper button:disabled {
  cursor: default;
  opacity: 0.45;
}

.capacity-stepper output {
  flex: 1;
  font-weight: 700;
  text-align: center;
}

.shape-switch button:disabled {
  cursor: default;
  opacity: 0.5;
}

.inspector-actions {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
}

.editor-toast {
  color: var(--editor-brand);
  font-size: 0.84rem;
  font-weight: 600;
  margin-left: auto;
}

.inactive-panel {
  color: var(--editor-ink);
}

.inactive-panel summary {
  cursor: pointer;
  font-weight: 600;
}

.inactive-table {
  align-items: center;
  border-top: 1px solid var(--editor-line);
  color: var(--editor-muted);
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  justify-content: space-between;
  margin-top: 0.75rem;
  padding-top: 0.6rem;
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

@media (prefers-color-scheme: dark) {
  .restaurant-editor {
    --editor-bg: #0f1a17;
    --editor-card: #172622;
    --editor-ink: #e6efea;
    --editor-muted: #92a69d;
    --editor-line: #27403a;
    --editor-soft: #1f3a33;
    --editor-wall: #3f7b6c;
    --editor-brand: #3f8a76;
    --editor-brand-2: #4c9d87;
    --editor-floor: #26302b;
    --editor-floor-line: #2f3b35;
    --editor-table: #f1ede2;
    --editor-table-edge: #a39475;
    --editor-chair: #5f8a7b;
  }

  .floor-table.is-selected .table-face {
    background: #d8e9df;
  }

  .floor-table.is-selected .floor-table-label strong {
    color: #16302a;
  }
}

@media (max-width: 860px) {
  .editor-layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .template-list {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .template-panel > h3,
  .template-panel > .editor-hint,
  .template-tabs {
    grid-column: 1 / -1;
  }

  .template-panel {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 560px) {
  .restaurant-editor {
    padding: 1rem 0.65rem 1.5rem;
  }

  .editor-stats {
    width: 100%;
  }

  .editor-location {
    flex: 1;
    min-width: 0;
  }

  .editor-location select {
    min-width: 0;
    width: 100%;
  }

  .template-list {
    grid-template-columns: minmax(0, 1fr);
  }

  .table-inspector {
    grid-template-columns: minmax(0, 1fr);
  }

  .table-inspector h3,
  .inspector-actions,
  .table-photo-field {
    grid-column: auto;
  }
}

@media (prefers-reduced-motion: reduce) {
  .template-option,
  .floor-cell {
    transition: none;
  }
}
</style>
