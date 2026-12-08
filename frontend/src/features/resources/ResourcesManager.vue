<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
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

const LAYOUT_COLUMNS = 8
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
const editingId = ref<number | null>(null)
const loading = ref(false)
const saving = ref(false)
const savingLayout = ref(false)
const error = ref('')
const notice = ref('')
const draft = reactive<ResourceDraft>(emptyDraft())
const tableDraft = reactive({
  name: '',
  capacity: '',
  tableShape: 'round' as 'round' | 'rectangle',
})
const layoutTables = computed(() => positionedTablesFor(layoutLocationId.value))
const selectedLayoutTable = computed(() =>
  layoutTables.value.find((table) => table.resource.id === selectedLayoutResourceId.value) ?? null,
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
    error.value = 'Выберите филиал и укажите корректные тариф и предоплату.'
    return
  }
  if (deposit > Math.ceil(hourlyRate / 2)) {
    error.value = 'Предоплата не может превышать стоимость минимального слота в 30 минут.'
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
    if (active) {
      await api.patch(`/resources/${resource.id}`, { is_active: true })
    } else {
      await api.delete(`/resources/${resource.id}`)
    }
    notice.value = active ? 'Ресурс снова доступен для бронирования.' : 'Ресурс отключён.'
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
    error.value = 'Это место уже занято. Выберите свободную клетку.'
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
    selectedLayoutResourceId.value = null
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
    error.value = 'Укажите название столика.'
    return
  }
  if (!Number.isSafeInteger(capacity) || capacity < 1 || capacity > 100) {
    error.value = 'Вместимость должна быть от 1 до 100 гостей.'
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

onMounted(load)
</script>

<template>
  <section class="resources-page">
    <header class="page-heading">
      <div>
        <h2>{{ isRestaurant ? 'Столики' : 'Ресурсы' }}</h2>
        <p v-if="isRestaurant">Соберите схему зала: выберите шаблон столика и установите его на план.</p>
        <p v-else>Добавляйте залы, кабинеты и другие объекты для бронирования.</p>
      </div>
    </header>

    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="notice" class="message message--success" role="status">{{ notice }}</p>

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

    <section v-if="isRestaurant" class="floor-plan">
      <header class="section-heading">
        <div>
          <h3>Графический редактор зала</h3>
          <p>Выберите шаблон, затем нажмите на свободную клетку или перетащите его на план.</p>
          <span v-if="layoutLocationId !== null" class="floor-plan__count">
            Столиков на схеме: {{ layoutTables.length }}
          </span>
        </div>
        <label v-if="locations.length" class="floor-plan__location">
          <span>Филиал</span>
          <select v-model.number="layoutLocationId" @change="clearLayoutSelection">
            <option v-for="location in locations" :key="location.id" :value="location.id">
              {{ location.name }}
            </option>
          </select>
        </label>
      </header>

      <p v-if="!locations.length" class="field-help">
        Сначала добавьте и включите филиал, чтобы создать схему зала.
      </p>

      <div v-else class="floor-plan__workspace">
        <aside class="floor-plan__templates" aria-label="Шаблоны столиков">
          <h4>Шаблоны столиков</h4>
          <p class="field-help">Нажмите шаблон, чтобы выбрать его, или перетащите на схему.</p>
          <p v-if="loading" class="field-help" role="status">Загружаем схему зала…</p>
          <button
            v-for="template in TABLE_TEMPLATES"
            :key="template.id"
            type="button"
            class="floor-plan__template"
            :class="{ 'floor-plan__template--selected': selectedTemplateId === template.id }"
            :aria-pressed="selectedTemplateId === template.id"
            :draggable="!loading && !savingLayout"
            :disabled="loading || savingLayout"
            @click="selectTemplate(template.id)"
            @dragstart="startDraggingTemplate(template.id, $event)"
            @dragend="draggedTemplateId = null"
          >
            <span
              class="floor-plan__template-shape"
              :class="`floor-plan__template-shape--${template.shape}`"
              aria-hidden="true"
            />
            <span class="floor-plan__template-copy">
              <strong>{{ template.name }}</strong>
              <small>{{ template.description }}</small>
            </span>
          </button>
        </aside>

        <div class="floor-plan__main">
          <p v-if="selectedTemplateId" class="floor-plan__selection" role="status">
            Выберите свободное место на схеме для установки шаблона.
            <button type="button" class="text-button" @click="clearLayoutSelection">Отмена</button>
          </p>
          <p v-else-if="selectedLayoutTable" class="floor-plan__selection" role="status">
            Выбран {{ selectedLayoutTable.resource.name }}. Перетащите столик, чтобы изменить его положение.
            <button type="button" class="text-button" @click="clearLayoutSelection">Снять выбор</button>
          </p>

          <div class="floor-plan__scroll">
            <div
              class="floor-plan__board"
              :class="{ 'floor-plan__board--placing': selectedTemplateId !== null || draggedTemplateId !== null }"
              :style="{ gridTemplateRows: `repeat(${layoutRowCount}, 6.5rem)` }"
              aria-label="Схема размещения столиков"
            >
              <button
                v-for="cell in layoutCells"
                :key="`${cell.column}:${cell.row}`"
                type="button"
                class="floor-plan__cell"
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
                class="floor-plan__table"
                :class="[
                  `floor-plan__table--${table.shape}`,
                  {
                    'floor-plan__table--selected': selectedLayoutResourceId === table.resource.id,
                    'floor-plan__table--dragging': draggedResourceId === table.resource.id,
                    'floor-plan__table--inactive': !table.resource.is_active,
                  },
                ]"
                :style="{ gridColumn: table.column + 1, gridRow: table.row + 1 }"
                :draggable="!loading && !savingLayout"
                :disabled="loading || savingLayout"
                :aria-pressed="selectedLayoutResourceId === table.resource.id"
                :aria-label="`${table.resource.name}, ${table.resource.capacity ?? 'вместимость не задана'} мест${table.resource.is_active ? '' : ', отключён'}`"
                @click="selectLayoutTable(table.resource.id)"
                @dragstart="startDragging(table.resource.id, $event)"
                @dragend="draggedResourceId = null"
              >
                <strong>{{ table.resource.name }}</strong>
                <span>{{ table.resource.capacity ?? '—' }} мест</span>
              </button>
            </div>
          </div>

          <form
            v-if="selectedLayoutTable"
            class="floor-plan__inspector"
            @submit.prevent="saveSelectedTable"
          >
            <h4>Настройки столика</h4>
            <label class="field">
              <span>Название</span>
              <input v-model.trim="tableDraft.name" maxlength="255" required />
            </label>
            <label class="field">
              <span>Вместимость</span>
              <input v-model.number="tableDraft.capacity" type="number" min="1" max="100" step="1" required />
            </label>
            <label class="field">
              <span>Форма</span>
              <select v-model="tableDraft.tableShape">
                <option value="round">Круглый</option>
                <option value="rectangle">Прямоугольный</option>
              </select>
            </label>
            <div class="floor-plan__inspector-actions">
              <BaseButton type="submit" :loading="savingLayout">Сохранить</BaseButton>
              <BaseButton
                type="button"
                :disabled="savingLayout"
                :variant="selectedLayoutTable.resource.is_active ? 'ghost' : 'secondary'"
                @click="setActive(selectedLayoutTable.resource, !selectedLayoutTable.resource.is_active)"
              >
                {{ selectedLayoutTable.resource.is_active ? 'Отключить столик' : 'Включить столик' }}
              </BaseButton>
            </div>
          </form>
        </div>
      </div>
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
</style>
