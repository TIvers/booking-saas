<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import tzlookup from 'tz-lookup'
import BaseButton from '@/components/ui/BaseButton.vue'
import PasswordVisibilityButton from '@/components/ui/PasswordVisibilityButton.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import { usePasswordVisibility } from '@/composables/usePasswordVisibility'
import type { ApiResponse, Service, StaffMember } from '@/api/types'
import { useAuthStore } from '@/stores/auth'
import { useTenantStore } from '@/stores/tenant'

interface Location {
  id: number
  name: string
  address: string | null
  timezone: string
  latitude: number | null
  longitude: number | null
  is_active: boolean
}

interface StaffDraft {
  display_name: string
  location_id: number | null
  service_ids: number[]
}

interface StaffAccountCredentials {
  staff_id: number
  account_username: string
  password: string
}

interface AddressSuggestion {
  place_id: number
  display_name: string
  lat: string
  lon: string
}

const props = withDefaults(defineProps<{
  initialTab?: 'team' | 'locations'
}>(), {
  initialTab: 'team',
})

const auth = useAuthStore()
const passwordVisibility = usePasswordVisibility()
const tenant = useTenantStore()
const queryClient = useQueryClient()
const staff = ref<StaffMember[]>([])
const locations = ref<Location[]>([])
const services = ref<Service[]>([])
const editingId = ref<number | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const showLocationForm = ref(false)
const activeTab = ref<'team' | 'locations'>(props.initialTab)
const editingLocationId = ref<number | null>(null)
watch(
  () => props.initialTab,
  (tab) => {
    activeTab.value = tab
  },
)
const accountBusyId = ref<number | null>(null)
const generatedCredentials = ref<{
  staffId: number
  username: string
  password: string
} | null>(null)
const locationDraft = reactive({
  name: '',
  address: '',
  timezone: tenant.tenant?.timezone ?? 'UTC',
  latitude: null as number | null,
  longitude: null as number | null,
})
const locationMapElement = ref<HTMLDivElement | null>(null)
let locationMap: L.Map | null = null
let locationMarker: L.Marker | null = null
const reverseGeocoding = ref(false)
const addressSuggestions = ref<AddressSuggestion[]>([])
const addressSearchLoading = ref(false)
const addressSuggestionOpen = ref(false)
let addressSearchTimer: number | null = null
let addressSearchController: AbortController | null = null

const timezoneOptions = [
  { value: 'UTC', label: 'UTC+00:00 — Всемирное время' },
  { value: 'Europe/Kaliningrad', label: 'UTC+02:00 — Калининград' },
  { value: 'Europe/Moscow', label: 'UTC+03:00 — Москва' },
  { value: 'Europe/Samara', label: 'UTC+04:00 — Самара' },
  { value: 'Asia/Yekaterinburg', label: 'UTC+05:00 — Екатеринбург' },
  { value: 'Asia/Omsk', label: 'UTC+06:00 — Омск' },
  { value: 'Asia/Novosibirsk', label: 'UTC+07:00 — Новосибирск' },
  { value: 'Asia/Barnaul', label: 'UTC+07:00 — Барнаул' },
  { value: 'Asia/Tomsk', label: 'UTC+07:00 — Томск' },
  { value: 'Asia/Krasnoyarsk', label: 'UTC+07:00 — Красноярск' },
  { value: 'Asia/Irkutsk', label: 'UTC+08:00 — Иркутск' },
  { value: 'Asia/Chita', label: 'UTC+09:00 — Чита' },
  { value: 'Asia/Yakutsk', label: 'UTC+09:00 — Якутск' },
  { value: 'Asia/Vladivostok', label: 'UTC+10:00 — Владивосток' },
  { value: 'Asia/Magadan', label: 'UTC+11:00 — Магадан' },
  { value: 'Asia/Sakhalin', label: 'UTC+11:00 — Южно-Сахалинск' },
  { value: 'Asia/Kamchatka', label: 'UTC+12:00 — Петропавловск-Камчатский' },
  { value: 'Asia/Almaty', label: 'UTC+05:00 — Алматы' },
  { value: 'Asia/Bishkek', label: 'UTC+06:00 — Бишкек' },
  { value: 'Asia/Tashkent', label: 'UTC+05:00 — Ташкент' },
  { value: 'Asia/Dushanbe', label: 'UTC+05:00 — Душанбе' },
  { value: 'Asia/Baku', label: 'UTC+04:00 — Баку' },
  { value: 'Asia/Tbilisi', label: 'UTC+04:00 — Тбилиси' },
  { value: 'Asia/Yerevan', label: 'UTC+04:00 — Ереван' },
  { value: 'Asia/Ashgabat', label: 'UTC+05:00 — Ашхабад' },
  { value: 'Europe/Minsk', label: 'UTC+03:00 — Минск' },
  { value: 'Europe/Kiev', label: 'UTC+02:00 — Киев' },
  { value: 'Europe/Istanbul', label: 'UTC+03:00 — Стамбул' },
  { value: 'Europe/London', label: 'UTC+00:00 — Лондон' },
  { value: 'Europe/Berlin', label: 'UTC+01:00 — Берлин' },
  { value: 'America/New_York', label: 'UTC-05:00 — Нью-Йорк' },
  { value: 'America/Chicago', label: 'UTC-06:00 — Чикаго' },
  { value: 'America/Denver', label: 'UTC-07:00 — Денвер' },
  { value: 'America/Los_Angeles', label: 'UTC-08:00 — Лос-Анджелес' },
  { value: 'Asia/Dubai', label: 'UTC+04:00 — Дубай' },
  { value: 'Asia/Shanghai', label: 'UTC+08:00 — Шанхай' },
  { value: 'Asia/Tokyo', label: 'UTC+09:00 — Токио' },
  { value: 'Australia/Sydney', label: 'UTC+10:00 — Сидней' },
]

function formatUtcOffset(timezone: string): string {
  try {
    const offsetName = new Intl.DateTimeFormat('en-US', {
      timeZone: timezone,
      timeZoneName: 'shortOffset',
    }).formatToParts(new Date()).find((part) => part.type === 'timeZoneName')?.value

    const match = offsetName?.match(/GMT([+-])(\d{1,2})(:?)(\d{2})?/)
    if (!match) return 'UTC+00:00'

    const sign = match[1]
    const hours = String(Number(match[2])).padStart(2, '0')
    const minutes = match[4] ? match[4].padStart(2, '0') : '00'
    return `UTC${sign}${hours}:${minutes}`
  } catch {
    return 'UTC+00:00'
  }
}

function timezoneCityLabel(timezone: string): string {
  const knownOption = timezoneOptions.find((option) => option.value === timezone)
  if (knownOption) return knownOption.label.replace(/^UTC(?:[+-][^ —]+)\s*[—-]\s*/, '')

  return timezone.split('/').pop()?.replaceAll('_', ' ') ?? timezone
}

function applyTimezoneForCoordinates(latitude: number, longitude: number): void {
  const timezone = tzlookup(latitude, longitude)
  if (!timezoneOptions.some((option) => option.value === timezone)) {
    timezoneOptions.push({
      value: timezone,
      label: `${formatUtcOffset(timezone)} — ${timezoneCityLabel(timezone)}`,
    })
  }
  locationDraft.timezone = timezone
}

const draft = reactive<StaffDraft>({
  display_name: '',
  location_id: null,
  service_ids: [],
})

const activeServices = computed(() => services.value.filter((service) => service.is_active))

function invalidateBookingCatalog(): void {
  void queryClient.invalidateQueries({
    queryKey: ['tenant-catalog', tenant.slug ?? ''],
  })
}
const activeLocations = computed(() => locations.value.filter((location) => location.is_active))

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const [staffResponse, locationsResponse, servicesResponse] = await Promise.all([
      api.get<ApiResponse<StaffMember[]>>('/manage/staff'),
      api.get<ApiResponse<Location[]>>('/locations'),
      api.get<ApiResponse<Service[]>>('/manage/services'),
    ])
    staff.value = staffResponse.data.data
    locations.value = locationsResponse.data.data
    services.value = servicesResponse.data.data
    if (!draft.location_id && locations.value.length) {
      draft.location_id = activeLocations.value[0]?.id ?? null
    }
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить команду.').message
  } finally {
    loading.value = false
  }
}

function resetForm(): void {
  editingId.value = null
  draft.display_name = ''
  draft.location_id = activeLocations.value[0]?.id ?? null
  draft.service_ids = []
}

function edit(member: StaffMember): void {
  editingId.value = member.id
  draft.display_name = member.display_name
  draft.location_id = member.location.id
  draft.service_ids = member.services.map((service) => service.id)
  error.value = ''
  notice.value = ''
}

function toggleService(id: number): void {
  draft.service_ids = draft.service_ids.includes(id)
    ? draft.service_ids.filter((serviceId) => serviceId !== id)
    : [...draft.service_ids, id]
}

async function saveStaff(): Promise<void> {
  if (!draft.location_id) {
    error.value = formatClientError('Сначала добавьте филиал.')
    return
  }

  saving.value = true
  error.value = ''
  notice.value = ''
  const payload = {
    display_name: draft.display_name.trim(),
    location_id: draft.location_id,
    service_ids: draft.service_ids,
  }

  try {
    if (editingId.value) {
      await api.patch(`/staff/${editingId.value}`, payload)
      notice.value = 'Специалист обновлён.'
    } else {
      await api.post('/staff', payload)
      notice.value = 'Специалист добавлен.'
    }
    invalidateBookingCatalog()
    resetForm()
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить специалиста.').message
  } finally {
    saving.value = false
  }
}

async function setActive(member: StaffMember, active: boolean): Promise<void> {
  error.value = ''
  notice.value = ''

  try {
    await api.patch(`/staff/${member.id}`, { is_active: active })
    invalidateBookingCatalog()
    notice.value = active ? 'Специалист снова доступен для записи.' : 'Специалист отключён.'
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось изменить специалиста.').message
  }
}

async function reverseGeocode(latitude: number, longitude: number): Promise<void> {
  reverseGeocoding.value = true
  applyTimezoneForCoordinates(latitude, longitude)
  locationDraft.latitude = latitude
  locationDraft.longitude = longitude
  try {
    const response = await fetch(
      `https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${latitude}&lon=${longitude}&accept-language=ru`,
      { headers: { Accept: 'application/json' } },
    )
    if (!response.ok) return

    const result = await response.json() as { display_name?: string }
    if (typeof result.display_name === 'string' && result.display_name) {
      locationDraft.address = result.display_name
    }
  } catch {
    // Coordinates remain available even if reverse geocoding is temporarily unavailable.
  } finally {
    reverseGeocoding.value = false
  }
}

async function searchAddressSuggestions(): Promise<void> {
  const query = locationDraft.address.trim()
  addressSearchController?.abort()
  addressSearchController = null

  if (query.length < 3) {
    addressSuggestions.value = []
    addressSuggestionOpen.value = false
    addressSearchLoading.value = false
    return
  }

  addressSearchLoading.value = true
  addressSearchController = new AbortController()

  try {
    const response = await fetch(
      `https://nominatim.openstreetmap.org/search?format=jsonv2&addressdetails=1&accept-language=ru&limit=6&q=${encodeURIComponent(query)}`,
      {
        headers: { Accept: 'application/json' },
        signal: addressSearchController.signal,
      },
    )
    if (!response.ok) return

    addressSuggestions.value = await response.json() as AddressSuggestion[]
    addressSuggestionOpen.value = addressSuggestions.value.length > 0
  } catch (requestError) {
    if (!(requestError instanceof DOMException && requestError.name === 'AbortError')) {
      addressSuggestions.value = []
      addressSuggestionOpen.value = false
    }
  } finally {
    addressSearchLoading.value = false
  }
}

function scheduleAddressSearch(): void {
  if (locationDraft.latitude !== null || locationDraft.longitude !== null) {
    clearLocationMarker()
  }
  if (addressSearchTimer !== null) window.clearTimeout(addressSearchTimer)
  addressSuggestionOpen.value = false
  addressSearchTimer = window.setTimeout(() => {
    void searchAddressSuggestions()
  }, 350)
}

function hideAddressSuggestions(): void {
  window.setTimeout(() => {
    addressSuggestionOpen.value = false
  }, 150)
}

function setLocationCoordinates(latitude: number, longitude: number, zoom = 16): void {
  locationDraft.latitude = latitude
  locationDraft.longitude = longitude
  if (!locationMap) return

  const latLng = L.latLng(latitude, longitude)
  if (locationMarker) {
    locationMarker.setLatLng(latLng)
  } else {
    locationMarker = L.marker(latLng, {
      icon: L.divIcon({
        className: 'location-map-marker',
        html: '<span></span>',
        iconSize: [28, 28],
        iconAnchor: [14, 28],
      }),
    }).addTo(locationMap)
  }
  locationMap.setView(latLng, zoom)
}

function clearLocationMarker(): void {
  locationDraft.latitude = null
  locationDraft.longitude = null
  locationMarker?.remove()
  locationMarker = null
}

function selectAddressSuggestion(suggestion: AddressSuggestion): void {
  locationDraft.address = suggestion.display_name
  addressSuggestions.value = []
  addressSuggestionOpen.value = false

  const latitude = Number(suggestion.lat)
  const longitude = Number(suggestion.lon)
  if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return

  applyTimezoneForCoordinates(latitude, longitude)
  setLocationCoordinates(latitude, longitude)
}

async function initLocationMap(): Promise<void> {
  await nextTick()
  if (!locationMapElement.value || locationMap) return

  locationMap = L.map(locationMapElement.value, {
    scrollWheelZoom: true,
    attributionControl: false,
  }).setView([55.7558, 37.6173], 4)

  L.control.attribution({ prefix: false }).addTo(locationMap)

  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap',
    maxZoom: 19,
  }).addTo(locationMap)

  if (locationDraft.latitude !== null && locationDraft.longitude !== null) {
    setLocationCoordinates(locationDraft.latitude, locationDraft.longitude)
  }

  locationMap.on('click', (event: L.LeafletMouseEvent) => {
    applyTimezoneForCoordinates(event.latlng.lat, event.latlng.lng)
    setLocationCoordinates(event.latlng.lat, event.latlng.lng)
    void reverseGeocode(event.latlng.lat, event.latlng.lng)
  })

  locationMap.invalidateSize()
}

watch(showLocationForm, (visible) => {
  if (visible) void initLocationMap()
  else if (locationMap) {
    locationMap.invalidateSize()
  }
})

async function syncLocationMap(): Promise<void> {
  await initLocationMap()
  if (locationDraft.latitude !== null && locationDraft.longitude !== null) {
    setLocationCoordinates(locationDraft.latitude, locationDraft.longitude)
  } else {
    locationMarker?.remove()
    locationMarker = null
  }
}

onBeforeUnmount(() => {
  if (addressSearchTimer !== null) window.clearTimeout(addressSearchTimer)
  addressSearchController?.abort()
  locationMap?.remove()
  locationMap = null
  locationMarker = null
})

async function createLocation(): Promise<void> {
  saving.value = true
  error.value = ''
  notice.value = ''

  try {
    const payload = {
      name: locationDraft.name.trim(),
      address: locationDraft.address.trim() || null,
      timezone: locationDraft.timezone,
      latitude: locationDraft.latitude,
      longitude: locationDraft.longitude,
    }
    if (editingLocationId.value) {
      await api.patch(`/locations/${editingLocationId.value}`, payload)
      notice.value = 'Филиал обновлён.'
    } else {
      await api.post('/locations', payload)
      notice.value = 'Филиал добавлен.'
    }
    invalidateBookingCatalog()
    locationDraft.name = ''
    locationDraft.address = ''
    locationDraft.timezone = tenant.tenant?.timezone ?? 'UTC'
    locationDraft.latitude = null
    locationDraft.longitude = null
    editingLocationId.value = null
    addressSuggestions.value = []
    addressSuggestionOpen.value = false
    locationMarker?.remove()
    locationMarker = null
    showLocationForm.value = false
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить филиал.').message
  } finally {
    saving.value = false
  }
}

function openLocationForm(location?: Location): void {
  editingLocationId.value = location?.id ?? null
  locationDraft.name = location?.name ?? ''
  locationDraft.address = location?.address ?? ''
  locationDraft.timezone = location?.timezone ?? tenant.tenant?.timezone ?? 'UTC'
  locationDraft.latitude = location?.latitude ?? null
  locationDraft.longitude = location?.longitude ?? null
  addressSuggestions.value = []
  addressSuggestionOpen.value = false
  showLocationForm.value = true
  void nextTick(syncLocationMap)
}

function toggleLocationForm(): void {
  if (showLocationForm.value) {
    showLocationForm.value = false
    editingLocationId.value = null
    return
  }
  openLocationForm()
}

async function setLocationActive(location: Location, isActive: boolean): Promise<void> {
  if (
    !isActive
    && !window.confirm('Остановить филиал? Все будущие записи на этой локации будут отменены.')
  ) {
    return
  }

  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    await api.patch(`/locations/${location.id}`, { is_active: isActive })
    invalidateBookingCatalog()
    notice.value = isActive ? 'Работа филиала возобновлена.' : 'Филиал остановлен. Будущие записи отменены.'
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось изменить статус филиала.').message
  } finally {
    saving.value = false
  }
}
function clearGeneratedCredentials(): void {
  generatedCredentials.value = null
  passwordVisibility.reset()
}

function showGeneratedCredentials(credentials: StaffAccountCredentials): void {
  passwordVisibility.reset()
  generatedCredentials.value = {
    staffId: credentials.staff_id,
    username: credentials.account_username,
    password: credentials.password,
  }
}

async function copyCredential(value: string, label: string): Promise<void> {
  error.value = ''
  notice.value = ''

  try {
    if (!navigator.clipboard?.writeText) {
      throw new Error('Clipboard access is unavailable.')
    }

    await navigator.clipboard.writeText(value)
    notice.value = `${label} скопирован.`
  } catch {
    error.value = formatClientError(`Не удалось скопировать ${label.toLowerCase()}. Разрешите доступ к буферу обмена и повторите.`, 'CLIENT-ERR-001')
  }
}

async function createStaffAccount(member: StaffMember): Promise<void> {
  accountBusyId.value = member.id
  error.value = ''
  notice.value = ''
  clearGeneratedCredentials()

  try {
    const response = await api.put<ApiResponse<StaffAccountCredentials>>(
      `/staff/${member.id}/account`,
      {},
    )
    showGeneratedCredentials(response.data.data)
    notice.value = 'Аккаунт создан. Сохраните пароль сейчас — позже он не будет показан.'
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось создать аккаунт специалиста.').message
  } finally {
    accountBusyId.value = null
  }
}

async function regenerateStaffPassword(member: StaffMember): Promise<void> {
  if (!window.confirm('Текущий пароль специалиста перестанет работать. Сгенерировать новый?')) {
    return
  }

  accountBusyId.value = member.id
  error.value = ''
  notice.value = ''

  try {
    const response = await api.post<ApiResponse<StaffAccountCredentials>>(
      `/staff/${member.id}/account/password`,
    )
    showGeneratedCredentials(response.data.data)
    notice.value = 'Пароль заменён. Сохраните его сейчас — позже он не будет показан.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось создать новый пароль.').message
  } finally {
    accountBusyId.value = null
  }
}

onMounted(load)
</script>

<template>
  <section class="staff-page">
    <header class="page-heading">
      <div>
        <h2>{{ activeTab === 'team' ? 'Команда' : 'Филиалы' }}</h2>
        <p>
          {{ activeTab === 'team'
            ? 'Настройте специалистов и услуги, которые они проводят.'
            : 'Создавайте локации и управляйте их работой.' }}
        </p>
      </div>
    </header>

    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="notice" class="message message--success" role="status">{{ notice }}</p>

    <template v-if="activeTab === 'locations'">
      <section class="editor-card location-toolbar">
        <div>
          <h3>Филиалы</h3>
          <p>Создавайте локации и управляйте их работой.</p>
        </div>
        <BaseButton variant="secondary" @click="toggleLocationForm">
          {{ showLocationForm ? 'Скрыть форму' : 'Добавить филиал' }}
        </BaseButton>
      </section>

      <section v-if="showLocationForm" class="editor-card">
      <h3>{{ editingLocationId ? 'Изменить филиал' : 'Новый филиал' }}</h3>
      <form class="location-form" @submit.prevent="createLocation">
        <label class="field">
          <span>Название</span>
          <input v-model.trim="locationDraft.name" maxlength="255" required />
        </label>
        <label class="field">
          <span>Адрес</span>
          <div class="address-field">
            <input
              v-model="locationDraft.address"
              maxlength="2000"
              autocomplete="off"
              @input="scheduleAddressSearch"
              @blur="hideAddressSuggestions"
            />
            <div
              v-if="addressSuggestionOpen"
              class="address-suggestions"
              role="listbox"
              aria-label="Подобранные адреса"
            >
              <button
                v-for="suggestion in addressSuggestions"
                :key="suggestion.place_id"
                type="button"
                role="option"
                @mousedown.prevent
                @click="selectAddressSuggestion(suggestion)"
              >
                {{ suggestion.display_name }}
              </button>
            </div>
            <small v-if="addressSearchLoading" class="address-search-status">Ищем адреса…</small>
          </div>
        </label>
        <div class="location-map-field">
          <div class="location-map-heading">
            <span>Выберите место на карте</span>
            <small v-if="reverseGeocoding">Определяем адрес…</small>
          </div>
          <div ref="locationMapElement" class="location-map" aria-label="Карта выбора адреса филиала" />
        </div>
        <label class="field">
          <span>Часовой пояс</span>
          <select v-model="locationDraft.timezone" required>
            <option
              v-for="timezone in timezoneOptions"
              :key="timezone.value"
              :value="timezone.value"
            >
              {{ timezone.label }}
            </option>
          </select>
        </label>
        <BaseButton type="submit" :loading="saving">Сохранить филиал</BaseButton>
      </form>
    </section>

      <div v-if="locations.length" class="location-list">
        <article
          v-for="location in locations"
          :key="location.id"
          class="location-card"
          :class="{ 'location-card--inactive': !location.is_active }"
        >
          <div>
            <span class="location-card__status">
              {{ location.is_active ? 'Работает' : 'Остановлен' }}
            </span>
            <h3>{{ location.name }}</h3>
            <p>{{ location.address || 'Адрес не указан' }}</p>
            <p>{{ location.timezone }}</p>
          </div>
          <div class="location-card__actions">
            <BaseButton variant="secondary" @click="openLocationForm(location)">
              Изменить
            </BaseButton>
            <BaseButton
              :variant="location.is_active ? 'ghost' : 'secondary'"
              :loading="saving"
              @click="setLocationActive(location, !location.is_active)"
            >
              {{ location.is_active ? 'Остановить работу' : 'Возобновить работу' }}
            </BaseButton>
          </div>
        </article>
      </div>
      <div v-else class="state-card">Филиалов пока нет.</div>
    </template>

    <template v-else>
    <section class="editor-card">
      <header class="section-heading">
        <h3>{{ editingId ? 'Изменить специалиста' : 'Добавить специалиста' }}</h3>
        <button v-if="editingId" type="button" class="text-button" @click="resetForm">Отмена</button>
      </header>
      <form class="staff-form" @submit.prevent="saveStaff">
        <label class="field">
          <span>Имя специалиста</span>
          <input v-model.trim="draft.display_name" maxlength="255" required />
        </label>
        <label class="field">
          <span>Филиал</span>
          <select v-model.number="draft.location_id" required>
            <option v-for="location in activeLocations" :key="location.id" :value="location.id">
              {{ location.name }}
            </option>
          </select>
        </label>
        <fieldset class="service-options">
          <legend>Доступные услуги</legend>
          <label v-for="service in activeServices" :key="service.id">
            <input
              type="checkbox"
              :checked="draft.service_ids.includes(service.id)"
              @change="toggleService(service.id)"
            />
            <span>{{ service.name }}</span>
          </label>
          <p v-if="!activeServices.length" class="empty-note">
            Сначала добавьте активные услуги.
          </p>
        </fieldset>
        <BaseButton type="submit" :loading="saving" :disabled="!activeLocations.length">
          {{ editingId ? 'Сохранить изменения' : 'Добавить специалиста' }}
        </BaseButton>
      </form>
    </section>

    <div v-if="loading" class="state-card" role="status">Загружаем команду…</div>
    <div v-else-if="!staff.length" class="state-card">
      Специалистов пока нет. Добавьте филиал и создайте первую карточку команды.
    </div>
    <div v-else class="staff-list">
      <article
        v-for="member in staff"
        :key="member.id"
        class="staff-card"
        :class="{ 'staff-card--inactive': !member.is_active }"
      >
        <div class="staff-card__identity">
          <span class="staff-card__status">{{ member.is_active ? 'Активен' : 'Отключён' }}</span>
          <h3>{{ member.display_name }}</h3>
          <p>{{ member.location.name }} · {{ member.location.timezone }}</p>
          <p v-if="member.account_linked" class="account-status">
            Логин: <strong>{{ member.account_username }}</strong>
          </p>
        </div>
        <div class="staff-card__services">
          <span v-for="service in member.services" :key="service.id" class="service-chip">
            {{ service.name }}
          </span>
          <span v-if="!member.services.length" class="empty-note">Услуги не назначены</span>
        </div>
        <div class="staff-card__actions">
          <BaseButton variant="secondary" @click="edit(member)">Изменить</BaseButton>
          <BaseButton
            v-if="auth.role === 'owner' && !member.account_linked"
            variant="secondary"
            :loading="accountBusyId === member.id"
            :disabled="accountBusyId !== null"
            @click="createStaffAccount(member)"
          >
            Создать аккаунт
          </BaseButton>
          <BaseButton
            v-else-if="auth.role === 'owner' && member.account_linked"
            variant="secondary"
            :loading="accountBusyId === member.id"
            :disabled="accountBusyId !== null"
            @click="regenerateStaffPassword(member)"
          >
            Перегенерировать пароль
          </BaseButton>
          <BaseButton
            variant="ghost"
            @click="setActive(member, !member.is_active)"
          >
            {{ member.is_active ? 'Отключить' : 'Включить' }}
          </BaseButton>
        </div>
        <section
          v-if="generatedCredentials?.staffId === member.id"
          class="account-credentials"
          aria-live="polite"
        >
          <div class="account-credentials__heading">
            <h4>Данные для входа</h4>
            <button type="button" class="text-button" @click="clearGeneratedCredentials">
              Скрыть
            </button>
          </div>
          <p>
            Для входа специалисту нужны только логин и пароль — почта не требуется.
            Пароль больше не будет показан.
          </p>
          <div class="credential-row">
            <div>
              <span>Логин</span>
              <strong>{{ generatedCredentials.username }}</strong>
            </div>
            <BaseButton
              variant="secondary"
              @click="copyCredential(generatedCredentials.username, 'Логин')"
            >
              Скопировать логин
            </BaseButton>
          </div>
          <div class="credential-row">
            <label class="field">
              <span>Пароль</span>
              <div class="password-input-wrap">
                <input
                  :value="generatedCredentials.password"
                  :type="passwordVisibility.inputType('generated-staff-password')"
                  readonly
                  autocomplete="off"
                  aria-label="Сгенерированный пароль специалиста"
                  style="padding-right: 3rem"
                />
                <PasswordVisibilityButton
                  :visible="passwordVisibility.isVisible('generated-staff-password')"
                  @toggle="passwordVisibility.toggle('generated-staff-password')"
                />
              </div>
            </label>
            <BaseButton
              variant="secondary"
              @click="copyCredential(generatedCredentials.password, 'Пароль')"
            >
              Скопировать пароль
            </BaseButton>
          </div>
        </section>
      </article>
    </div>
    </template>
  </section>
</template>

<style scoped>
.staff-page {
  display: grid;
  gap: 1rem;
}

.page-heading,
.section-heading,
.staff-card,
.staff-card__actions {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  justify-content: space-between;
}

.page-heading h2 {
  color: #23392d;
  font-size: 1.35rem;
  margin: 0;
}

.page-heading p {
  color: #758078;
  font-size: 0.84rem;
  margin: 0.3rem 0 0;
}

.management-tabs {
  background: #edf2ed;
  border-radius: 0.75rem;
  display: inline-flex;
  gap: 0.25rem;
  padding: 0.25rem;
  width: fit-content;
}

.management-tabs button {
  background: transparent;
  border: 0;
  border-radius: 0.55rem;
  color: #68776d;
  cursor: pointer;
  font: inherit;
  font-size: 0.84rem;
  font-weight: 750;
  padding: 0.65rem 0.85rem;
}

.management-tabs button.management-tabs__active {
  background: #fff;
  box-shadow: 0 2px 8px #20372a12;
  color: #234f43;
}

.location-toolbar,
.location-card,
.location-card__actions {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  justify-content: space-between;
}

.location-toolbar h3,
.location-card h3 {
  color: #30493b;
  margin: 0;
}

.location-toolbar p,
.location-card p {
  color: #758078;
  font-size: 0.82rem;
  margin: 0.25rem 0 0;
}

.location-list {
  display: grid;
  gap: 0.7rem;
}

.location-card {
  background: #fff;
  border: 1px solid #e6ece6;
  border-radius: 0.95rem;
  padding: 1rem;
}

.location-card--inactive {
  background: #fafbf9;
  opacity: 0.75;
}

.location-card__status {
  color: #688372;
  font-size: 0.66rem;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.location-card__actions {
  justify-content: flex-end;
}

.editor-card,
.staff-card,
.state-card {
  background: #fff;
  border: 1px solid #e6ece6;
  border-radius: 0.95rem;
  padding: 1rem;
}

.editor-card h3,
.section-heading h3 {
  color: #30493b;
  font-size: 1rem;
  margin: 0;
}

.location-form,
.staff-form {
  align-items: end;
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  margin-top: 0.9rem;
}

.field {
  display: grid;
  flex: 1 1 13rem;
  gap: 0.35rem;
}

.field span,
.service-options legend {
  color: #65756b;
  font-size: 0.73rem;
  font-weight: 700;
}

.field input,
.field select {
  background: #fff;
  border: 1px solid #d5dfd8;
  border-radius: 0.6rem;
  color: #23392d;
  font: inherit;
  min-height: 2.65rem;
  padding: 0.55rem 0.65rem;
  width: 100%;
}

.address-field {
  position: relative;
  width: 100%;
}

.address-suggestions {
  background: #fff;
  border: 1px solid #d5dfd8;
  border-radius: 0.6rem;
  box-shadow: 0 10px 24px #20372a1f;
  left: 0;
  max-height: 16rem;
  overflow-y: auto;
  position: absolute;
  right: 0;
  top: calc(100% + 0.25rem);
  z-index: 1000;
}

.address-suggestions button {
  background: transparent;
  border: 0;
  border-bottom: 1px solid #edf1ed;
  color: #30493b;
  cursor: pointer;
  display: block;
  line-height: 1.35;
  padding: 0.7rem 0.75rem;
  text-align: left;
  width: 100%;
}

.address-suggestions button:last-child {
  border-bottom: 0;
}

.address-suggestions button:hover,
.address-suggestions button:focus-visible {
  background: #edf3ef;
}

.address-search-status {
  color: #758078;
  display: block;
  font-size: 0.72rem;
  margin-top: 0.25rem;
}

.location-map-field {
  display: grid;
  flex: 1 1 100%;
  gap: 0.35rem;
}

.location-map-heading {
  align-items: center;
  color: #65756b;
  display: flex;
  font-size: 0.73rem;
  font-weight: 700;
  justify-content: space-between;
}

.location-map-heading small {
  color: #31574e;
  font-size: 0.72rem;
}

.location-map {
  border: 1px solid #d5dfd8;
  border-radius: 0.7rem;
  height: 260px;
  overflow: hidden;
  width: 100%;
  z-index: 0;
}

.location-map :deep(.location-map-marker) {
  background: transparent;
  border: 0;
}

.location-map :deep(.location-map-marker span) {
  background: #204c43;
  border: 3px solid #fff;
  border-radius: 50% 50% 50% 0;
  box-shadow: 0 3px 8px #20372a55;
  display: block;
  height: 24px;
  transform: rotate(-45deg);
  width: 24px;
}

.staff-form {
  align-items: start;
}

.service-options {
  border: 1px solid #e4ebe4;
  border-radius: 0.7rem;
  display: flex;
  flex: 1 1 100%;
  flex-wrap: wrap;
  gap: 0.65rem 1rem;
  padding: 0.75rem;
}

.service-options legend {
  padding: 0 0.3rem;
}

.service-options label {
  align-items: center;
  color: #4b5e52;
  display: inline-flex;
  font-size: 0.83rem;
  gap: 0.4rem;
}

.service-options input {
  accent-color: #31574e;
}

.staff-list {
  display: grid;
  gap: 0.7rem;
}

.staff-card {
  justify-content: initial;
}

.staff-card--inactive {
  background: #fafbf9;
  opacity: 0.75;
}

.staff-card__identity {
  flex: 1 1 13rem;
}

.staff-card__identity h3 {
  color: #2a4134;
  font-size: 1rem;
  margin: 0.25rem 0;
}

.staff-card__identity p {
  color: #77847c;
  font-size: 0.78rem;
  margin: 0;
}

.staff-card__identity .account-status {
  color: #4a6a55;
  margin-top: 0.35rem;
}

.account-status strong {
  color: #31574e;
}

.account-credentials {
  background: #f7f9f6;
  border: 1px solid #e1e9e2;
  border-radius: 0.8rem;
  display: grid;
  flex: 1 1 100%;
  gap: 0.7rem;
  padding: 0.9rem;
}

.account-credentials h4 {
  color: #30493b;
  margin: 0;
}

.account-credentials > p {
  color: #758078;
  font-size: 0.78rem;
  margin: 0;
}

.account-credentials__heading,
.credential-row {
  align-items: end;
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  justify-content: space-between;
}

.account-credentials__heading {
  align-items: center;
}

.credential-row > div:first-child {
  display: grid;
  gap: 0.35rem;
}

.credential-row > div:first-child span {
  color: #65756b;
  font-size: 0.73rem;
  font-weight: 700;
}

.credential-row > div:first-child strong {
  color: #23392d;
  font-size: 0.95rem;
  overflow-wrap: anywhere;
}

.account-credentials .field {
  flex: 1 1 16rem;
  max-width: 32rem;
}

.account-credentials .field input {
  background: #fff;
}

.staff-card__status {
  color: #688372;
  font-size: 0.66rem;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.staff-card__services {
  display: flex;
  flex: 1 1 12rem;
  flex-wrap: wrap;
  gap: 0.35rem;
}

.service-chip {
  background: #edf4ee;
  border-radius: 99px;
  color: #477153;
  font-size: 0.72rem;
  padding: 0.35rem 0.6rem;
}

.staff-card__actions {
  justify-content: flex-end;
}

.text-button {
  background: transparent;
  border: 0;
  color: #31574e;
  cursor: pointer;
  font: inherit;
  font-size: 0.8rem;
  font-weight: 700;
}

.empty-note {
  color: #879189;
  font-size: 0.78rem;
  margin: 0;
}

.state-card {
  color: #738077;
}

.message {
  border-radius: 0.65rem;
  font-size: 0.83rem;
  margin: 0;
  padding: 0.7rem 0.85rem;
}

.message--error {
  background: #fff1ef;
  color: #8d322c;
}

.message--success {
  background: #edf5ee;
  color: #3c674b;
}
</style>
