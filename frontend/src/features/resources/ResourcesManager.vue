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
  capacity: string
}

const tenant = useTenantStore()
const isRestaurant = computed(() => tenant.tenant?.booking_template === 'restaurant')
const resources = ref<BookableResource[]>([])
const locations = ref<OrganizationLocation[]>([])
const editingId = ref<number | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const draft = reactive<ResourceDraft>(emptyDraft())

function emptyDraft(): ResourceDraft {
  return {
    locationId: '',
    name: '',
    description: '',
    hourlyRate: '',
    deposit: '0',
    capacity: '',
  }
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
    capacity: resource.capacity === null ? '' : String(resource.capacity),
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
  const editingResource = resources.value.find((resource) => resource.id === editingId.value)
  const hourlyRate = isRestaurant.value
    ? editingResource?.hourly_rate_cents ?? 0
    : toCents(draft.hourlyRate)
  const deposit = isRestaurant.value
    ? editingResource?.deposit_cents ?? 0
    : toCents(draft.deposit)
  const capacity = Number(draft.capacity)

  if (!draft.locationId || hourlyRate === null || deposit === null) {
    error.value = 'Выберите филиал и укажите корректные тариф и предоплату.'
    return
  }
  if (isRestaurant.value && (!Number.isSafeInteger(capacity) || capacity < 1 || capacity > 100)) {
    error.value = 'Укажите вместимость столика от 1 до 100 гостей.'
    return
  }
  if (deposit > Math.ceil(hourlyRate / 2)) {
    error.value = 'Предоплата не может превышать стоимость минимального слота в 30 минут.'
    return
  }

  saving.value = true
  error.value = ''
  notice.value = ''
  const wasEditing = editingId.value !== null
  const payload = {
    location_id: Number(draft.locationId),
    name: draft.name.trim(),
    description: draft.description.trim() || null,
    hourly_rate_cents: hourlyRate,
    deposit_cents: deposit,
    ...(isRestaurant.value ? { capacity } : {}),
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

onMounted(load)
</script>

<template>
  <section class="resources-page">
    <header class="page-heading">
      <div>
        <h2>{{ isRestaurant ? 'Столики' : 'Ресурсы' }}</h2>
        <p v-if="isRestaurant">Добавляйте столики и указывайте количество мест для автоматического подбора.</p>
        <p v-else>Добавляйте залы, кабинеты и другие объекты для бронирования.</p>
      </div>
    </header>

    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="notice" class="message message--success" role="status">{{ notice }}</p>

    <section class="resource-form">
      <header class="section-heading">
        <h3>{{ editingId ? (isRestaurant ? 'Изменить столик' : 'Изменить ресурс') : (isRestaurant ? 'Добавить столик' : 'Добавить ресурс') }}</h3>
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
        <label v-if="isRestaurant" class="field">
          <span>Количество мест</span>
          <input v-model.trim="draft.capacity" type="number" min="1" max="100" step="1" required />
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
        <p v-if="!isRestaurant" class="field-help field--wide">
          Длительность выбирается шагом 30 минут. Расписание и перерывы берутся из графика филиала.
          Предоплата 0 означает бронирование без оплаты.
        </p>
        <p v-else class="field-help field--wide">
          Для бронирования столиков цена не взимается. Длительность посадки задаётся в настройках записи.
        </p>
        <div class="form-actions field--wide">
          <BaseButton type="submit" :loading="saving">
            {{ editingId ? 'Сохранить изменения' : (isRestaurant ? 'Добавить столик' : 'Добавить ресурс') }}
          </BaseButton>
        </div>
      </form>
    </section>

    <div v-if="loading && !resources.length" class="state-card" role="status">Загружаем ресурсы…</div>
    <div v-else-if="!resources.length" class="state-card">
      {{ isRestaurant ? 'Столиков пока нет. Добавьте первый столик выше.' : 'Ресурсов пока нет. Добавьте первый ресурс выше.' }}
    </div>
    <div v-else class="resource-list">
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
}
</style>
