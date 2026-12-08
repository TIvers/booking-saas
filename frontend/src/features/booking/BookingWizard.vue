<script lang="ts">
let hasShownSaveLocationPrompt = false
</script>

<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type {
  ApiResponse,
  BookableResource,
  Booking,
  BookingTemplate,
  DemoPayment,
  GeoCoordinates,
  OrganizationLocation,
  RestaurantTableOption,
  Service,
  Slot,
  StaffMember,
} from '@/api/types'
import ServicePicker from '@/features/booking/ServicePicker.vue'
import LocationPicker from '@/features/booking/LocationPicker.vue'
import SlotPicker from '@/features/booking/SlotPicker.vue'
import StaffPicker from '@/features/booking/StaffPicker.vue'
import { useSlots } from '@/composables/useSlots'
import { useResourceAvailability } from '@/composables/useResourceAvailability'
import { useRestaurantAvailability } from '@/composables/useRestaurantAvailability'
import { dateInTimezone, formatSlotDateTime, formatMoney } from '@/composables/useTimezone'
import { useAuthStore } from '@/stores/auth'
import { useTenantStore } from '@/stores/tenant'

type BookingStep = 'resource' | 'service' | 'location' | 'party_size' | 'staff' | 'time' | 'confirm'
type RestaurantTableShape = 'round' | 'rectangle'

interface PositionedRestaurantTable {
  table: RestaurantTableOption
  column: number
  row: number
}

interface TableChairPosition {
  left: string
  top: string
}

const stepLabels: Record<BookingStep, string> = {
  resource: 'Ресурс',
  service: 'Услуга',
  location: 'Заведение',
  party_size: 'Гости',
  staff: 'Специалист',
  time: 'Время',
  confirm: 'Подтверждение',
}
const queryClient = useQueryClient()
const tenantStore = useTenantStore()
const authStore = useAuthStore()
const route = useRoute()
const router = useRouter()
const services = ref<Service[]>([])
const resources = ref<BookableResource[]>([])
const staff = ref<StaffMember[]>([])
const locations = ref<OrganizationLocation[]>([])
const catalogLoading = ref(true)
const catalogError = ref('')
const step = ref(1)
const serviceId = ref<number | null>(null)
const resourceId = ref<number | null>(null)
const selectedRestaurantTableId = ref<number | null>(null)
const previewedRestaurantTableId = ref<number | null>(null)
const durationMinutes = ref<number | null>(null)
const guestCount = ref(2)
const locationId = ref<number | null>(null)
const staffId = ref<number | null>(null)
const userLocation = ref<GeoCoordinates | null>(null)
const locationError = ref('')
const savingProfileLocation = ref(false)
const dontShowSaveLocationPrompt = ref(false)
const locationConsentDialog = ref<HTMLDialogElement | null>(null)
const saveLocationDialog = ref<HTMLDialogElement | null>(null)
const selectedDate = ref('')
const selectedSlot = ref<Slot | null>(null)
const pendingSlotStart = ref<string | null>(null)
const bookingResult = ref<Booking | null>(null)
const demoPayment = ref<DemoPayment | null>(null)
const bookingBusy = ref(false)
const paymentBusy = ref(false)
const bookingError = ref('')
const paymentError = ref('')

const saveLocationPromptPreferenceKey = 'booking-location-profile-save-prompt-disabled'
const timezone = computed(() => selectedLocation.value?.timezone ?? tenantStore.tenant?.timezone ?? 'UTC')
const currency = computed(() => tenantStore.tenant?.currency ?? 'USD')
const demoPaymentsEnabled = computed(() => tenantStore.tenant?.demo_payments_enabled ?? false)
const bookingForbidden = computed(
  () => authStore.isAuthenticated && authStore.role !== 'customer',
)
const bookingTemplate = computed<BookingTemplate>(
  () => tenantStore.tenant?.booking_template ?? 'service_first',
)
const specialistFirstMode = computed(() => bookingTemplate.value === 'specialist_first')
const anyStaffMode = computed(() => bookingTemplate.value === 'any_available')
const resourceMode = computed(() => bookingTemplate.value === 'resource_first')
const restaurantMode = computed(() => bookingTemplate.value === 'restaurant')
const customerTableSelectionEnabled = computed(
  () => restaurantMode.value && tenantStore.tenant?.allow_customer_table_selection === true,
)
const flowSteps = computed<BookingStep[]>(() => {
  if (restaurantMode.value) return ['location', 'party_size', 'time', 'confirm']
  if (resourceMode.value) return ['resource', 'time', 'confirm']
  if (specialistFirstMode.value) return ['staff', 'service', 'time', 'confirm']
  if (anyStaffMode.value) return ['service', 'location', 'time', 'confirm']

  return ['service', 'location', 'staff', 'time', 'confirm']
})
const currentStep = computed(() => flowSteps.value[step.value - 1] ?? 'service')
const stepProgressLabel = computed(() => `ШАГ ${step.value} ИЗ ${flowSteps.value.length}`)
const formattedStepNumber = computed(() => String(step.value).padStart(2, '0'))
const formattedStepCount = computed(() => String(flowSteps.value.length).padStart(2, '0'))
const forwardButtonLabel = computed(() => {
  if (currentStep.value === 'resource') return 'Выбрать дату и длительность'
  if (currentStep.value === 'party_size') return 'Выбрать дату и время'
  if (currentStep.value === 'time') return 'Проверить запись'
  if (currentStep.value === 'staff' && specialistFirstMode.value) return 'Выбрать услугу'
  if (currentStep.value === 'location') {
    if (restaurantMode.value) return 'Указать количество гостей'
    return anyStaffMode.value ? 'Выбрать время' : 'Выбрать специалиста'
  }
  if (currentStep.value === 'staff') return 'Выбрать время'

  return 'Продолжить'
})
const minimumDate = computed(() => dateInTimezone(timezone.value))
const selectedResource = computed(
  () => resources.value.find((resource) => resource.id === resourceId.value) ?? null,
)
const selectedService = computed(
  () => services.value.find((service) => service.id === serviceId.value) ?? null,
)
const availableServices = computed(() => {
  if (!specialistFirstMode.value || staffId.value === null) return services.value

  const serviceIds = new Set(
    staff.value.find((member) => member.id === staffId.value)?.services.map((service) => service.id) ?? [],
  )

  return services.value.filter((service) => serviceIds.has(service.id))
})
const serviceStaff = computed(() => {
  if (serviceId.value === null) return []

  return staff.value.filter((member) => member.services.some((service) => service.id === serviceId.value))
})
const availableStaff = computed(() => {
  if (specialistFirstMode.value && serviceId.value === null) {
    return staff.value.filter((member) =>
      member.is_active
      && locations.value.some((location) => location.id === member.location.id && location.is_active),
    )
  }

  return serviceStaff.value.filter((member) => member.location.id === locationId.value)
})
const selectedStaff = computed(
  () => availableStaff.value.find((member) => member.id === staffId.value) ?? null,
)
const availableLocations = computed(() => {
  if (restaurantMode.value) return locations.value.filter((location) => location.is_active)
  if (specialistFirstMode.value && selectedStaff.value) {
    return locations.value.filter(
      (location) => location.id === selectedStaff.value?.location.id && location.is_active,
    )
  }

  const serviceLocationIds = new Set(serviceStaff.value.map((member) => member.location.id))
  return locations.value.filter((location) => location.is_active && serviceLocationIds.has(location.id))
})
const selectedLocation = computed(
  () => restaurantMode.value
    ? locations.value.find((location) => location.id === locationId.value) ?? null
    : resourceMode.value
    ? selectedResource.value?.location ?? null
    : availableLocations.value.find((location) => location.id === locationId.value) ?? null,
)
const selectedStaffLabel = computed(() =>
  resourceMode.value || restaurantMode.value
    ? ''
    : anyStaffMode.value && !selectedStaff.value
    ? 'Любой свободный специалист'
    : selectedStaff.value?.display_name ?? '',
)
const slotsQuery = useSlots(serviceId, staffId, selectedDate, anyStaffMode, locationId)
const resourceAvailabilityQuery = useResourceAvailability(resourceId, selectedDate, durationMinutes)
const restaurantAvailabilityQuery = useRestaurantAvailability(
  locationId,
  selectedDate,
  guestCount,
  selectedRestaurantTableId,
  restaurantMode,
)
const selectedRestaurantTable = computed(
  () => restaurantAvailabilityQuery.data.value?.tables.find(
    (table) => table.id === selectedRestaurantTableId.value,
  ) ?? null,
)
const previewedRestaurantTable = computed(
  () => restaurantAvailabilityQuery.data.value?.tables.find(
    (table) => table.id === (previewedRestaurantTableId.value ?? selectedRestaurantTableId.value),
  ) ?? null,
)
const customerFloorTables = computed<PositionedRestaurantTable[]>(() => {
  const tables = [...(restaurantAvailabilityQuery.data.value?.tables ?? [])]
    .sort((left, right) => left.id - right.id)
  const occupied = new Set<string>()
  let nextCellIndex = 0

  return tables.map((table) => {
    let column = table.layout_column
    let row = table.layout_row
    if (column === null || row === null || occupied.has(`${column}:${row}`)) {
      while (occupied.has(`${nextCellIndex % 8}:${Math.floor(nextCellIndex / 8)}`)) {
        nextCellIndex += 1
      }
      column = nextCellIndex % 8
      row = Math.floor(nextCellIndex / 8)
      nextCellIndex += 1
    }

    occupied.add(`${column}:${row}`)
    return { table, column, row }
  })
})
const customerFloorRowCount = computed(() =>
  Math.max(4, ...customerFloorTables.value.map((table) => table.row + 1)),
)
const slots = computed(() => resourceMode.value
  ? resourceAvailabilityQuery.data.value?.slots ?? []
  : restaurantMode.value
    ? restaurantAvailabilityQuery.data.value?.slots ?? []
  : slotsQuery.data.value ?? [])
const durationOptions = computed(() => resourceAvailabilityQuery.data.value?.duration_options ?? [])
const restaurantDurationMinutes = computed(
  () => restaurantAvailabilityQuery.data.value?.duration_min ?? 120,
)
const slotsLoading = computed(() => resourceMode.value
  ? resourceAvailabilityQuery.isFetching.value
  : restaurantMode.value
    ? restaurantAvailabilityQuery.isFetching.value
  : slotsQuery.isFetching.value)
const bookingPriceCents = computed(() => restaurantMode.value
  ? 0
  : resourceMode.value
  ? selectedResource.value && durationMinutes.value !== null
    ? Math.floor(selectedResource.value.hourly_rate_cents / 60) * durationMinutes.value
      + Math.floor(
        (selectedResource.value.hourly_rate_cents % 60) * durationMinutes.value / 60 + 0.5,
      )
    : 0
  : selectedService.value?.price_cents ?? 0)
const bookingDepositCents = computed(() => restaurantMode.value
  ? 0
  : resourceMode.value
  ? selectedResource.value?.deposit_cents ?? 0
  : selectedService.value?.deposit_cents ?? 0)
const bookingItemName = computed(() => restaurantMode.value
  ? bookingResult.value?.resource?.name
    ?? selectedRestaurantTable.value?.name
    ?? 'Столик будет подобран автоматически'
  : resourceMode.value
  ? selectedResource.value?.name ?? ''
  : selectedService.value?.name ?? '')
const bookingRequiresDeposit = computed(() => bookingDepositCents.value > 0)
const slotError = computed(() =>
  (resourceMode.value
    ? resourceAvailabilityQuery.error.value
    : restaurantMode.value
      ? restaurantAvailabilityQuery.error.value
      : slotsQuery.error.value)
    ? getApiProblem(
      resourceMode.value
        ? resourceAvailabilityQuery.error.value
        : restaurantMode.value
          ? restaurantAvailabilityQuery.error.value
          : slotsQuery.error.value,
      'Не удалось загрузить свободное время.',
    ).message
    : '',
)

watch(
  timezone,
  (value) => {
    if (!selectedDate.value) selectedDate.value = dateInTimezone(value)
  },
  { immediate: true },
)

watch([
  serviceId,
  locationId,
  staffId,
  resourceId,
  selectedRestaurantTableId,
  durationMinutes,
  guestCount,
  selectedDate,
], () => {
  selectedSlot.value = null
})

watch([locationId, guestCount], () => {
  if (restaurantMode.value) {
    selectedRestaurantTableId.value = null
    previewedRestaurantTableId.value = null
  }
})

watch([slots, slotsLoading], ([availableSlots, isFetching]) => {
  const startsAt = pendingSlotStart.value
  if (!startsAt || !availableSlots || isFetching) return

  pendingSlotStart.value = null
  const restoredSlot = availableSlots.find((slot) => slot.starts_at === startsAt)

  if (restoredSlot) {
    selectedSlot.value = restoredSlot
    goToStep('confirm')
  } else {
    goToStep('time')
    bookingError.value = formatClientError('Выбранное время уже недоступно. Выберите другой свободный слот.', 'API-CONFLICT-409')
  }
})

watch(
  () => resourceAvailabilityQuery.data.value,
  (availability) => {
    if (!availability || availability.resource.id !== resourceId.value) return
    if (durationMinutes.value !== null && !availability.duration_options.includes(durationMinutes.value)) {
      durationMinutes.value = null
    }
  },
)

async function loadCatalog(): Promise<void> {
  catalogLoading.value = true
  catalogError.value = ''

  try {
    const slug = tenantStore.slug
    const catalogKey = ['tenant-catalog', slug ?? '', 'with-resources']
    const catalog = await queryClient.fetchQuery({
      queryKey: catalogKey,
      queryFn: async () => {
        const [serviceResponse, staffResponse, locationResponse, resourceResponse] = await Promise.all([
          api.get<ApiResponse<Service[]>>('/services'),
          api.get<ApiResponse<StaffMember[]>>('/staff'),
          api.get<ApiResponse<OrganizationLocation[]>>('/locations'),
          api.get<ApiResponse<BookableResource[]>>('/resources'),
        ])
        return {
          services: serviceResponse.data.data,
          staff: staffResponse.data.data,
          locations: locationResponse.data.data,
          resources: resourceResponse.data.data,
        }
      },
      staleTime: 5 * 60 * 1000,
    })
    services.value = catalog.services
    staff.value = catalog.staff
    locations.value = catalog.locations
    resources.value = catalog.resources
    if (restaurantMode.value) {
      const requestedLocationId = Number(route.query.location)
      const requestedLocation = locations.value.find((location) =>
        location.id === requestedLocationId && location.is_active,
      )
      const queryDate = typeof route.query.date === 'string' ? route.query.date : ''
      const queryGuestCount = Number(route.query.guests)

      if (requestedLocation) {
        locationId.value = requestedLocation.id
        if (isValidDate(queryDate)) selectedDate.value = queryDate
        if (Number.isSafeInteger(queryGuestCount) && queryGuestCount >= 1 && queryGuestCount <= 100) {
          guestCount.value = queryGuestCount
        }
        const querySlot = typeof route.query.slot === 'string' ? route.query.slot : ''
        if (isValidDate(queryDate) && querySlot) {
          pendingSlotStart.value = querySlot
          goToStep('time')
        } else {
          goToStep('party_size')
        }
      }

      return
    }

    if (resourceMode.value) {
      const requestedResourceId = Number(route.query.resource)
      const requestedResource = resources.value.find((resource) =>
        resource.id === requestedResourceId && resource.is_active,
      )
      const queryDate = typeof route.query.date === 'string' ? route.query.date : ''
      const queryDuration = typeof route.query.duration === 'string'
        ? Number(route.query.duration)
        : NaN

      if (requestedResource) {
        resourceId.value = requestedResource.id
        locationId.value = requestedResource.location.id
        if (isValidDate(queryDate)) selectedDate.value = queryDate
        if (Number.isSafeInteger(queryDuration) && queryDuration > 0 && queryDuration % 30 === 0) {
          durationMinutes.value = queryDuration
        }
        const querySlot = typeof route.query.slot === 'string' ? route.query.slot : ''
        pendingSlotStart.value = querySlot && durationMinutes.value !== null ? querySlot : null
        goToStep('time')
      }

      return
    }
    const startParam = window.Telegram?.WebApp?.initDataUnsafe.start_param
    const telegramServiceId = startParam?.match(/^service-([1-9][0-9]*)$/)?.[1]
    const queryServiceId = typeof route.query.service === 'string' ? route.query.service : null
    const requestedServiceId = Number(telegramServiceId ?? queryServiceId)
    if (!Number.isSafeInteger(requestedServiceId) || !services.value.some((service) => service.id === requestedServiceId)) {
      return
    }

    const queryStaffId = typeof route.query.staff === 'string' ? Number(route.query.staff) : NaN
    const queryDate = typeof route.query.date === 'string' ? route.query.date : ''
    const querySlot = typeof route.query.slot === 'string' ? route.query.slot : ''
    const queryLocationId = typeof route.query.location === 'string'
      ? Number(route.query.location)
      : NaN
    const requestedStaff = staff.value.find((member) =>
      member.id === queryStaffId
      && member.services.some((service) => service.id === requestedServiceId),
    )

    if (
      requestedStaff
      && isValidDate(queryDate)
    ) {
      serviceId.value = requestedServiceId
      locationId.value = requestedStaff.location.id
      staffId.value = requestedStaff.id
      selectedDate.value = queryDate
      pendingSlotStart.value = querySlot || null
      goToStep('time')
      return
    }

    if (
      anyStaffMode.value
      && locations.value.some((location) => location.id === queryLocationId && location.is_active)
      && isValidDate(queryDate)
    ) {
      serviceId.value = requestedServiceId
      locationId.value = queryLocationId
      staffId.value = null
      selectedDate.value = queryDate
      pendingSlotStart.value = querySlot || null
      goToStep('time')
      return
    }

    if (specialistFirstMode.value) {
      serviceId.value = requestedServiceId
      return
    }

    chooseService(requestedServiceId)
  } catch (error) {
    catalogError.value = getApiProblem(error, 'Не удалось загрузить каталог.').message
  } finally {
    catalogLoading.value = false
  }
}

function isValidDate(value: string): boolean {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false

  const date = new Date(`${value}T00:00:00.000Z`)
  return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value
}

function chooseService(id: number): void {
  const selectedMember = specialistFirstMode.value
    ? staff.value.find((member) => member.id === staffId.value)
    : null
  serviceId.value = id
  locationId.value = selectedMember?.services.some((service) => service.id === id)
    ? selectedMember.location.id
    : null
  if (!specialistFirstMode.value) staffId.value = null
  selectedSlot.value = null
  bookingError.value = ''
}

function chooseResource(id: number): void {
  const resource = resources.value.find((candidate) => candidate.id === id)
  if (!resource) return

  resourceId.value = id
  locationId.value = resource.location.id
  durationMinutes.value = null
  selectedSlot.value = null
  bookingError.value = ''
}

function chooseRestaurantTable(id: number | null): void {
  if (!customerTableSelectionEnabled.value) return

  selectedRestaurantTableId.value = id
  previewedRestaurantTableId.value = id
  selectedSlot.value = null
  bookingError.value = ''
}

function previewRestaurantTable(table: RestaurantTableOption): void {
  previewedRestaurantTableId.value = table.id
  if (table.is_available) {
    chooseRestaurantTable(table.id)
    return
  }

  selectedRestaurantTableId.value = null
  selectedSlot.value = null
  bookingError.value = ''
}

function restaurantTableChairPositions(
  shape: RestaurantTableShape | null,
  capacity: number,
): TableChairPosition[] {
  const visibleSeats = Math.min(12, capacity)
  if ((shape ?? 'round') === 'round') {
    return Array.from({ length: visibleSeats }, (_, index) => {
      const angle = -Math.PI / 2 + (index * 2 * Math.PI) / visibleSeats
      return {
        left: `${50 + 62 * Math.cos(angle)}%`,
        top: `${50 + 62 * Math.sin(angle)}%`,
      }
    })
  }

  const topCount = Math.ceil(visibleSeats / 2)
  const bottomCount = visibleSeats - topCount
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

function chooseDuration(event: Event): void {
  const value = Number((event.target as HTMLSelectElement).value)
  durationMinutes.value = Number.isSafeInteger(value) && value > 0 ? value : null
}

function chooseStaff(id: number): void {
  const member = staff.value.find((candidate) => candidate.id === id)
  staffId.value = id
  if (specialistFirstMode.value) {
    const serviceStillAvailable = member?.services.some((service) => service.id === serviceId.value)
    if (!serviceStillAvailable) serviceId.value = null
    locationId.value = serviceStillAvailable ? member?.location.id ?? null : null
  }
  selectedSlot.value = null
  bookingError.value = ''
}

function goToStep(target: BookingStep): void {
  const index = flowSteps.value.indexOf(target)
  if (index >= 0) step.value = index + 1
}

function moveForward(): void {
  const canAdvance = currentStep.value === 'resource'
    ? Boolean(selectedResource.value)
    : currentStep.value === 'service'
    ? Boolean(selectedService.value)
    : currentStep.value === 'location'
      ? Boolean(selectedLocation.value)
      : currentStep.value === 'party_size'
        ? Number.isSafeInteger(guestCount.value) && guestCount.value >= 1 && guestCount.value <= 100
      : currentStep.value === 'staff'
        ? Boolean(selectedStaff.value)
        : currentStep.value === 'time'
          ? Boolean(selectedSlot.value)
          : false

  if (canAdvance && step.value < flowSteps.value.length) step.value += 1
}

function moveBack(): void {
  if (step.value > 1) step.value -= 1
  bookingError.value = ''
}

function userHasSavedLocation(): boolean {
  return authStore.user?.account_type === 'customer'
    && authStore.user.home_latitude !== null
    && authStore.user.home_longitude !== null
}

function isDifferentFromSavedLocation(location: GeoCoordinates): boolean {
  if (!userHasSavedLocation()) return true
  const savedUser = authStore.user!
  return Math.abs(savedUser.home_latitude! - location.latitude) > 0.00001
    || Math.abs(savedUser.home_longitude! - location.longitude) > 0.00001
}

async function openLocationConsent(): Promise<void> {
  await nextTick()
  if (locationConsentDialog.value && !locationConsentDialog.value.open) {
    locationConsentDialog.value.showModal()
  }
}

async function openSaveLocationPrompt(): Promise<void> {
  if (hasShownSaveLocationPrompt) return

  try {
    if (window.localStorage.getItem(saveLocationPromptPreferenceKey) === 'true') return
  } catch {
    // Keep the prompt available when browser storage is unavailable.
  }

  hasShownSaveLocationPrompt = true
  await nextTick()
  if (saveLocationDialog.value && !saveLocationDialog.value.open) {
    saveLocationDialog.value.showModal()
  }
}

function persistSaveLocationPromptPreference(): string | null {
  if (!dontShowSaveLocationPrompt.value) return null

  try {
    window.localStorage.setItem(saveLocationPromptPreferenceKey, 'true')
    return null
  } catch {
    return formatClientError('Не удалось сохранить настройку «Больше не показывать» в браузере.', 'CLIENT-ERR-001')
  }
}

function acceptLocationUse(): void {
  try {
    window.localStorage.setItem('booking-location-use-consent', 'accepted')
  } catch {
    // Continue with the user's explicit consent even if browser storage is unavailable.
  }
  locationConsentDialog.value?.close()
  detectCurrentLocation()
}

function requestCurrentLocation(): void {
  locationError.value = ''
  let hasConsent = false
  try {
    hasConsent = window.localStorage.getItem('booking-location-use-consent') === 'accepted'
  } catch {
    hasConsent = false
  }
  if (hasConsent) {
    detectCurrentLocation()
    return
  }
  void openLocationConsent()
}

function detectCurrentLocation(): void {
  if (!navigator.geolocation) {
    locationError.value = formatClientError('Этот браузер не поддерживает определение местоположения.', 'CLIENT-ERR-001')
    return
  }

  locationError.value = ''
  navigator.geolocation.getCurrentPosition(
    (position) => {
      void setUserLocation({
        latitude: position.coords.latitude,
        longitude: position.coords.longitude,
      })
    },
    (error) => {
      locationError.value = formatClientError(error.code === error.PERMISSION_DENIED
        ? 'Доступ к местоположению запрещён в настройках браузера.'
        : 'Не удалось определить местоположение. Попробуйте ещё раз или отметьте точку на карте.', 'CLIENT-ERR-001')
    },
    { enableHighAccuracy: true, maximumAge: 60_000, timeout: 15_000 },
  )
}

async function setUserLocation(location: GeoCoordinates): Promise<void> {
  userLocation.value = location
  locationError.value = ''
  if (
    authStore.user?.account_type === 'customer'
    && isDifferentFromSavedLocation(location)
  ) {
    await openSaveLocationPrompt()
  }
}

function useSavedProfileLocation(): void {
  if (!userHasSavedLocation()) return
  userLocation.value = {
    latitude: authStore.user!.home_latitude!,
    longitude: authStore.user!.home_longitude!,
  }
  locationError.value = ''
}

async function saveDetectedLocationToProfile(): Promise<void> {
  if (!userLocation.value || authStore.user?.account_type !== 'customer') return

  savingProfileLocation.value = true
  const preferenceError = persistSaveLocationPromptPreference()
  locationError.value = preferenceError ?? ''
  try {
    await authStore.updateProfile(
      authStore.user.name,
      authStore.user.phone,
      userLocation.value,
    )
    saveLocationDialog.value?.close()
  } catch (error) {
    const saveError = getApiProblem(error, 'Не удалось сохранить местоположение в профиле.').message
    locationError.value = preferenceError
      ? `${saveError} ${preferenceError}`
      : saveError
  } finally {
    savingProfileLocation.value = false
  }
}

function closeSaveLocationPrompt(): void {
  locationError.value = persistSaveLocationPromptPreference() ?? ''
  saveLocationDialog.value?.close()
}

async function confirmBooking(): Promise<void> {
  if (bookingForbidden.value) {
    bookingError.value = formatClientError('Владельцы и сотрудники организации не могут оформлять записи.', 'API-AUTH-002')
    return
  }

  if (restaurantMode.value) {
    if (
      !selectedLocation.value
      || !selectedSlot.value
      || !Number.isSafeInteger(guestCount.value)
      || guestCount.value < 1
      || guestCount.value > 100
    ) return
    if (
      customerTableSelectionEnabled.value
      && selectedRestaurantTableId.value !== null
      && !selectedRestaurantTable.value
    ) return
  } else if (resourceMode.value) {
    if (!selectedResource.value || !selectedLocation.value || !selectedSlot.value || !durationMinutes.value) return
  } else if (
    !selectedService.value
    || !selectedLocation.value
    || !selectedSlot.value
    || (!anyStaffMode.value && !selectedStaff.value)
  ) {
    return
  }

  if (bookingRequiresDeposit.value && !demoPaymentsEnabled.value) {
    bookingError.value = formatClientError('Демо-оплата недоступна для этой организации.', 'API-CONFLICT-409')
    return
  }

  if (!authStore.isAuthenticated) {
    navigateToLogin()
    bookingError.value = ''
    return
  }

  bookingBusy.value = true
  bookingError.value = ''
  paymentError.value = ''
  demoPayment.value = null

  try {
    const payload = restaurantMode.value
      ? {
          location_id: selectedLocation.value!.id,
          guest_count: guestCount.value,
          ...(customerTableSelectionEnabled.value && selectedRestaurantTableId.value !== null
            ? { resource_id: selectedRestaurantTableId.value }
            : {}),
          starts_at: selectedSlot.value!.starts_at,
        }
      : resourceMode.value
        ? {
          resource_id: selectedResource.value!.id,
          duration_min: durationMinutes.value!,
          starts_at: selectedSlot.value!.starts_at,
        }
        : {
          service_id: selectedService.value!.id,
          ...(anyStaffMode.value
            ? { any_staff: true, location_id: selectedLocation.value!.id }
            : { staff_id: selectedStaff.value!.id }),
          starts_at: selectedSlot.value!.starts_at,
        }
    const response = await api.post<ApiResponse<Booking>>('/bookings', payload)
    bookingResult.value = response.data.data
    if (anyStaffMode.value) staffId.value = response.data.data.staff_id
    if (bookingRequiresDeposit.value) {
      await startDemoPayment()
    }
    if (restaurantMode.value) {
      await queryClient.invalidateQueries({ queryKey: ['restaurant-availability', locationId.value] })
    } else if (resourceMode.value) {
      await queryClient.invalidateQueries({ queryKey: ['resource-availability', resourceId.value] })
    } else {
      await queryClient.invalidateQueries({ queryKey: ['slots', serviceId.value] })
    }
  } catch (error) {
    const problem = getApiProblem(error, 'Не удалось создать запись.')

    if (problem.status === 401) {
      authStore.clear()
      navigateToLogin()
    } else if (problem.status === 409 && problem.code === 'slot_already_taken') {
      selectedSlot.value = null
      goToStep('time')
      bookingError.value = formatClientError('Это время только что заняли. Выберите другой свободный слот.', 'API-CONFLICT-409')
      if (restaurantMode.value) await restaurantAvailabilityQuery.refetch()
      else if (resourceMode.value) await resourceAvailabilityQuery.refetch()
      else await slotsQuery.refetch()
    } else {
      bookingError.value = problem.message
    }
  } finally {
    bookingBusy.value = false
  }
}

async function startDemoPayment(): Promise<void> {
  if (!bookingResult.value) return

  paymentBusy.value = true
  paymentError.value = ''

  try {
    const response = await api.post<ApiResponse<DemoPayment>>(
      `/bookings/${bookingResult.value.id}/demo-payment`,
    )
    demoPayment.value = response.data.data
  } catch (error) {
    paymentError.value = getApiProblem(error, 'Не удалось подготовить демо-оплату.').message
  } finally {
    paymentBusy.value = false
  }
}

async function completeDemoPayment(outcome: 'succeeded' | 'failed'): Promise<void> {
  if (!bookingResult.value) return

  paymentBusy.value = true
  paymentError.value = ''

  try {
    const response = await api.post<
      ApiResponse<{ payment: DemoPayment; booking: Booking }>
    >(`/bookings/${bookingResult.value.id}/demo-payment/result`, { outcome })
    demoPayment.value = response.data.data.payment
    bookingResult.value = response.data.data.booking
    await queryClient.invalidateQueries({
      queryKey: ['slots', serviceId.value],
    })
  } catch (error) {
    paymentError.value = getApiProblem(error, 'Не удалось обработать демо-оплату.').message
  } finally {
    paymentBusy.value = false
  }
}

function navigateToLogin(): void {
  const tenantSlug = tenantStore.slug
  if (!tenantSlug) return

  const returnQuery: Record<string, string> = {}
  if (serviceId.value !== null) returnQuery.service = String(serviceId.value)
  if (restaurantMode.value) {
    returnQuery.restaurant = '1'
    if (locationId.value !== null) returnQuery.location = String(locationId.value)
    if (guestCount.value) returnQuery.guests = String(guestCount.value)
  } else if (resourceMode.value && resourceId.value !== null) {
    returnQuery.resource = String(resourceId.value)
    if (durationMinutes.value !== null) returnQuery.duration = String(durationMinutes.value)
  } else if (anyStaffMode.value) {
    returnQuery.any_staff = '1'
    if (locationId.value !== null) returnQuery.location = String(locationId.value)
  } else if (staffId.value !== null) {
    returnQuery.staff = String(staffId.value)
  }
  if (selectedDate.value) returnQuery.date = selectedDate.value
  if (selectedSlot.value) returnQuery.slot = selectedSlot.value.starts_at

  const redirect = router.resolve({
    name: 'booking',
    params: { tenantSlug },
    query: returnQuery,
  }).fullPath

  void router.push({
    name: 'login',
    query: { tenant: tenantSlug, redirect },
  })
}

function startAnotherBooking(): void {
  bookingResult.value = null
  demoPayment.value = null
  bookingError.value = ''
  paymentError.value = ''
  serviceId.value = null
  resourceId.value = null
  durationMinutes.value = null
  guestCount.value = 2
  locationId.value = null
  staffId.value = null
  selectedSlot.value = null
  pendingSlotStart.value = null
  step.value = 1
}

onMounted(loadCatalog)
</script>

<template>
  <section class="booking-page">
    <div class="booking-hero">
      <div>
        <p class="eyebrow">ОНЛАЙН-ЗАПИСЬ</p>
        <h1>Время для себя</h1>
        <p class="booking-hero__description">
          {{
            restaurantMode
              ? 'Укажите количество гостей — мы подберём свободный столик.'
              : resourceMode
                ? 'Выберите ресурс, дату и длительность бронирования.'
                : anyStaffMode
                ? 'Выберите услугу, заведение и время — специалиста назначим автоматически.'
                : 'Выберите услугу, специалиста и удобное время — запись займёт всего пару минут.'
          }}
        </p>
      </div>
      <div class="booking-hero__badge" aria-hidden="true">
        <span>{{ formattedStepNumber }}</span>
        <span class="booking-hero__badge-line"></span>
        <span>{{ formattedStepCount }}</span>
      </div>
    </div>

    <div v-if="catalogLoading" class="booking-card booking-card--message" role="status">
      Загружаем услуги и расписание…
    </div>

    <div v-else-if="catalogError" class="booking-card booking-card--message booking-card--error">
      <p>{{ catalogError }}</p>
      <button type="button" class="link-button" @click="loadCatalog">Повторить загрузку</button>
    </div>

    <div v-else-if="tenantStore.tenant?.is_frozen || tenantStore.tenant?.archived" class="booking-card booking-card--message">
      <p class="eyebrow">ЗАПИСЬ НЕДОСТУПНА</p>
      <h2>Организация временно не принимает новые записи</h2>
      <p>Если у вас уже есть запись, её актуальный статус будет доступен в разделе «Мои записи» и в уведомлениях.</p>
    </div>

    <section v-else-if="bookingResult && bookingRequiresDeposit" class="booking-card booking-success">
      <template v-if="!demoPayment">
        <div class="booking-success__icon" aria-hidden="true">…</div>
        <p class="eyebrow">ДЕМО-ОПЛАТА</p>
        <h2>Предоплата</h2>
        <p class="booking-success__lead">
          {{ bookingItemName }}
          <template v-if="restaurantMode && bookingResult.guest_count"> · {{ bookingResult.guest_count }} гостей</template>
          <template v-else-if="!resourceMode && !restaurantMode"> · {{ selectedStaffLabel }}</template>
        </p>
        <p class="booking-success__time">
          {{ formatMoney(bookingDepositCents, currency) }}
        </p>
        <p class="booking-success__note">
          Это демонстрационный режим: реальные деньги не списываются. Запись удерживается до
          {{ bookingResult.expires_at ? formatSlotDateTime(bookingResult.expires_at, timezone) : 'истечения резерва' }}.
        </p>
        <p v-if="paymentError" class="inline-error" role="alert">{{ paymentError }}</p>
        <button
          v-if="!paymentBusy && !bookingBusy"
          type="button"
          class="primary-button"
          @click="startDemoPayment"
        >
          Подготовить демо-оплату
        </button>
        <p v-else role="status">
          {{ bookingBusy ? 'Создаём резерв…' : 'Подготавливаем демо-оплату…' }}
        </p>
      </template>

      <template v-else-if="demoPayment.status === 'pending'">
        <div class="booking-success__icon" aria-hidden="true">₽</div>
        <p class="eyebrow">ДЕМО-РЕЖИМ</p>
        <h2>Проверьте оплату</h2>
        <p class="booking-success__lead">
          {{ bookingItemName }}
          <template v-if="restaurantMode && bookingResult.guest_count"> · {{ bookingResult.guest_count }} гостей</template>
          <template v-else-if="!resourceMode && !restaurantMode"> · {{ selectedStaffLabel }}</template>
        </p>
        <p class="booking-success__time">
          {{ formatMoney(demoPayment.amount_cents, demoPayment.currency) }}
        </p>
        <p class="booking-success__note">
          Нажмите один из вариантов для теста. Это не настоящая платёжная операция.
        </p>
        <p v-if="paymentError" class="inline-error" role="alert">{{ paymentError }}</p>
        <div class="wizard-actions wizard-actions--right">
          <button
            type="button"
            class="secondary-button"
            :disabled="paymentBusy"
            @click="completeDemoPayment('failed')"
          >
            Смоделировать отказ
          </button>
          <button
            type="button"
            class="primary-button"
            :disabled="paymentBusy"
            @click="completeDemoPayment('succeeded')"
          >
            {{ paymentBusy ? 'Обрабатываем…' : 'Симулировать оплату' }}
          </button>
        </div>
      </template>

      <template v-else-if="demoPayment.status === 'succeeded'">
        <div class="booking-success__icon" aria-hidden="true">✓</div>
        <p class="eyebrow">ДЕМО-ОПЛАТА УСПЕШНА</p>
        <h2>Вы записаны</h2>
        <p class="booking-success__lead">
          {{ bookingItemName }}
          <template v-if="restaurantMode && bookingResult.guest_count"> · {{ bookingResult.guest_count }} гостей</template>
          <template v-else-if="!resourceMode && !restaurantMode"> · {{ selectedStaffLabel }}</template>
        </p>
        <p class="booking-success__time">
          {{ formatSlotDateTime(bookingResult.starts_at, timezone) }}
        </p>
        <p class="booking-success__note">
          Предоплата {{ formatMoney(demoPayment.amount_cents, demoPayment.currency) }} отмечена как тестовая.
          Реальные деньги не списывались. Запись сохранена для аккаунта {{ authStore.user?.email }}.
        </p>
        <button type="button" class="primary-button" @click="startAnotherBooking">
          Записаться ещё
        </button>
      </template>

      <template v-else>
        <div class="booking-success__icon" aria-hidden="true">!</div>
        <p class="eyebrow">ДЕМО-ОПЛАТА</p>
        <h2>Оплата не прошла</h2>
        <p class="booking-success__note">
          Запись отменена, деньги не списывались. Вы можете выбрать другое время и попробовать снова.
        </p>
        <button type="button" class="primary-button" @click="startAnotherBooking">
          Выбрать другое время
        </button>
      </template>
    </section>

    <section v-else-if="bookingResult" class="booking-card booking-success">
      <div class="booking-success__icon" aria-hidden="true">✓</div>
      <p class="eyebrow">ГОТОВО</p>
      <h2>Вы записаны</h2>
      <p class="booking-success__lead">
        {{ bookingItemName }}
        <template v-if="restaurantMode && bookingResult.guest_count"> · {{ bookingResult.guest_count }} гостей</template>
        <template v-else-if="!resourceMode && !restaurantMode"> · {{ selectedStaffLabel }}</template>
      </p>
      <p class="booking-success__time">
        {{ formatSlotDateTime(bookingResult.starts_at, timezone) }}
      </p>
      <p class="booking-success__note">
        Подтверждение записи сохранено для аккаунта {{ authStore.user?.email }}.
      </p>
      <button type="button" class="primary-button" @click="startAnotherBooking">
        Записаться ещё
      </button>
    </section>

    <section v-else class="booking-card">
      <div class="stepper" aria-label="Шаги записи">
        <div
          v-for="(stepId, index) in flowSteps"
          :key="stepId"
          class="stepper__item"
          :class="{
            'stepper__item--active': step === index + 1,
            'stepper__item--done': step > index + 1,
          }"
        >
          <span class="stepper__number">{{ step > index + 1 ? '✓' : `0${index + 1}` }}</span>
          <span class="stepper__label">{{ stepLabels[stepId] }}</span>
        </div>
      </div>

      <div class="booking-content">
        <template v-if="currentStep === 'resource'">
          <div class="section-heading">
            <div>
              <p class="eyebrow">{{ stepProgressLabel }}</p>
              <h2>Выберите ресурс</h2>
              <p class="section-heading__subtitle">Стоимость и филиал указаны в карточке.</p>
            </div>
          </div>
          <div v-if="!resources.length" class="empty-note">
            Организация пока не добавила ресурсы для бронирования.
          </div>
          <div v-else class="resource-grid">
            <button
              v-for="resource in resources"
              :key="resource.id"
              type="button"
              class="resource-option"
              :class="{ 'resource-option--selected': resourceId === resource.id }"
              :aria-pressed="resourceId === resource.id"
              @click="chooseResource(resource.id)"
            >
              <strong>{{ resource.name }}</strong>
              <span>{{ resource.location.name }}</span>
              <span>{{ formatMoney(resource.hourly_rate_cents, currency) }} / час</span>
              <small>{{ resource.description || 'Доступно для бронирования по графику филиала.' }}</small>
            </button>
          </div>
          <div class="wizard-actions wizard-actions--right">
            <button
              type="button"
              class="primary-button"
              :disabled="!selectedResource"
              @click="moveForward"
            >
              {{ forwardButtonLabel }}
            </button>
          </div>
        </template>

        <template v-else-if="currentStep === 'service'">
          <div class="section-heading">
            <div>
              <p class="eyebrow">{{ stepProgressLabel }}</p>
              <h2>Выберите услугу</h2>
            </div>
            <span class="section-heading__meta">{{ availableServices.length }} услуг</span>
            <button
              v-if="specialistFirstMode"
              type="button"
              class="text-link"
              @click="goToStep('staff')"
            >
              Изменить специалиста
            </button>
          </div>
          <ServicePicker
            :model-value="serviceId"
            :services="availableServices"
            :currency="currency"
            :demo-payments-enabled="demoPaymentsEnabled"
            @update:model-value="chooseService"
          />
          <div class="wizard-actions wizard-actions--right">
            <button type="button" class="primary-button" :disabled="!selectedService" @click="moveForward">
              {{ forwardButtonLabel }}
            </button>
          </div>
        </template>

        <template v-else-if="currentStep === 'location'">
          <div class="section-heading">
            <div>
              <p class="eyebrow">{{ stepProgressLabel }}</p>
              <h2>Выберите заведение</h2>
              <p class="section-heading__subtitle">
                {{ restaurantMode ? 'Выберите филиал для бронирования столика.' : selectedService?.name }}
              </p>
            </div>
            <button v-if="!restaurantMode" type="button" class="text-link" @click="goToStep('service')">
              Изменить услугу
            </button>
          </div>
          <div class="location-tools">
            <button type="button" class="secondary-button" @click="requestCurrentLocation">
              Определить моё местоположение
            </button>
            <button
              v-if="userHasSavedLocation()"
              type="button"
              class="text-link"
              @click="useSavedProfileLocation"
            >
              Использовать местоположение из профиля
            </button>
          </div>
          <p v-if="locationError" class="inline-error" role="alert">{{ locationError }}</p>
          <LocationPicker
            v-model="locationId"
            :locations="availableLocations"
            :user-location="userLocation"
            @update:user-location="setUserLocation"
          />
          <div class="wizard-actions">
            <button type="button" class="secondary-button" @click="moveBack">Назад</button>
            <button type="button" class="primary-button" :disabled="!selectedLocation" @click="moveForward">
              {{ forwardButtonLabel }}
            </button>
          </div>
        </template>

        <template v-else-if="currentStep === 'party_size'">
          <div class="section-heading">
            <div>
              <p class="eyebrow">{{ stepProgressLabel }}</p>
              <h2>Сколько будет гостей?</h2>
              <p class="section-heading__subtitle">
                Подберём свободный столик подходящей вместимости в заведении «{{ selectedLocation?.name }}».
              </p>
            </div>
          </div>
          <label class="duration-field">
            <span>Количество гостей</span>
            <input v-model.number="guestCount" type="number" min="1" max="100" step="1" />
          </label>
          <div class="wizard-actions">
            <button type="button" class="secondary-button" @click="moveBack">Назад</button>
            <button
              type="button"
              class="primary-button"
              :disabled="!Number.isSafeInteger(guestCount) || guestCount < 1 || guestCount > 100"
              @click="moveForward"
            >
              {{ forwardButtonLabel }}
            </button>
          </div>
        </template>

        <template v-else-if="currentStep === 'staff'">
          <div class="section-heading">
            <div>
              <p class="eyebrow">{{ stepProgressLabel }}</p>
              <h2>Выберите специалиста</h2>
              <p v-if="selectedService || selectedLocation" class="section-heading__subtitle">
                {{ selectedService?.name }}<template v-if="selectedLocation"> · {{ selectedLocation.name }}</template>
              </p>
            </div>
            <button
              v-if="!specialistFirstMode"
              type="button"
              class="text-link"
              @click="goToStep('location')"
            >
              Изменить заведение
            </button>
          </div>
          <StaffPicker
            :model-value="staffId"
            :staff="availableStaff"
            @update:model-value="chooseStaff"
          />
          <div class="wizard-actions">
            <button type="button" class="secondary-button" @click="moveBack">Назад</button>
            <button type="button" class="primary-button" :disabled="!selectedStaff" @click="moveForward">
              {{ forwardButtonLabel }}
            </button>
          </div>
        </template>

        <template v-else-if="currentStep === 'time'">
          <div class="section-heading">
            <div>
              <p class="eyebrow">{{ stepProgressLabel }}</p>
              <h2>{{ resourceMode ? 'Выберите дату и длительность' : 'Выберите дату и время' }}</h2>
              <p class="section-heading__subtitle">
                {{
                  restaurantMode
                    ? `${guestCount} гостей · ${selectedLocation?.name}`
                    : resourceMode
                      ? `${selectedResource?.name} · ${selectedLocation?.name}`
                      : `${selectedService?.name} · ${selectedStaffLabel} · ${selectedLocation?.name}`
                }}
              </p>
            </div>
          </div>
          <p v-if="restaurantMode" class="section-heading__subtitle">
            Длительность посадки: {{ restaurantDurationMinutes }} минут.
          </p>
          <section
            v-if="customerTableSelectionEnabled"
            class="restaurant-table-picker"
            aria-labelledby="restaurant-table-picker-heading"
          >
            <div>
              <h3 id="restaurant-table-picker-heading">Столик</h3>
              <p>Выберите конкретный столик или оставьте автоматический подбор.</p>
            </div>
            <button
              type="button"
              class="restaurant-table-option restaurant-table-option--auto"
              :class="{ 'restaurant-table-option--selected': selectedRestaurantTableId === null }"
              :aria-pressed="selectedRestaurantTableId === null"
              @click="chooseRestaurantTable(null)"
            >
              <strong>Автоподбор</strong>
              <span>Подберём свободный столик по количеству гостей</span>
            </button>
            <div class="restaurant-floor-plan">
              <div class="restaurant-floor-plan__heading">
                <strong>План зала</strong>
                <span>Нажмите на столик, чтобы выбрать или посмотреть его фото</span>
              </div>
              <p
                v-if="restaurantAvailabilityQuery.isFetching.value && !customerFloorTables.length"
                class="restaurant-floor-plan__loading"
                role="status"
              >
                Загружаем схему зала…
              </p>
              <div v-else-if="customerFloorTables.length" class="restaurant-room-frame">
                <div class="restaurant-room-windows" aria-hidden="true"><i /><i /><i /></div>
                <div class="restaurant-floor-plan__scroll">
                  <div
                    class="restaurant-floor-plan__board"
                    :style="{ gridTemplateRows: `repeat(${customerFloorRowCount}, minmax(5.25rem, auto))` }"
                    role="group"
                    aria-label="Схема столиков ресторана"
                  >
                    <button
                      v-for="{ table, column, row } in customerFloorTables"
                      :key="table.id"
                      type="button"
                      class="restaurant-floor-table"
                      :class="{
                        'restaurant-floor-table--round': table.table_shape !== 'rectangle',
                        'restaurant-floor-table--rectangle': table.table_shape === 'rectangle',
                        'restaurant-floor-table--selected': selectedRestaurantTableId === table.id,
                        'restaurant-floor-table--previewed': previewedRestaurantTableId === table.id,
                        'restaurant-floor-table--unavailable': !table.is_available,
                      }"
                      :style="{ gridColumn: column + 1, gridRow: row + 1 }"
                      :aria-pressed="selectedRestaurantTableId === table.id"
                      :aria-label="`${table.name}, ${table.capacity} мест${
                        !table.is_suitable_for_party
                          ? ', не подходит для выбранного количества гостей'
                          : table.is_available ? ', свободен' : ', сейчас недоступен'
                      }`"
                      :title="`${table.name} · ${table.capacity} мест${
                        !table.is_suitable_for_party
                          ? ' · не подходит для количества гостей'
                          : table.is_available ? ' · свободен' : ' · нет свободного времени'
                      }`"
                      @click="previewRestaurantTable(table)"
                    >
                      <span class="restaurant-floor-table__shape" aria-hidden="true">
                        <i
                          v-for="(chair, index) in restaurantTableChairPositions(table.table_shape, table.capacity)"
                          :key="index"
                          class="restaurant-floor-table__chair"
                          :style="{ left: chair.left, top: chair.top }"
                        />
                        <span class="restaurant-floor-table__face" />
                      </span>
                      <span class="restaurant-floor-table__label">
                        <strong>{{ table.name }}</strong>
                        <small>{{ table.capacity }} мест</small>
                      </span>
                    </button>
                  </div>
                </div>
                <div class="restaurant-room-door" aria-hidden="true"><span>Вход</span></div>
              </div>
              <p v-else class="restaurant-floor-plan__loading">
                Для этого филиала пока не добавлены столики.
              </p>
              <p class="restaurant-floor-plan__disclaimer">
                Схема носит ориентировочный характер и не отображает реальное положение столиков в зале.
              </p>
            </div>
            <article
              v-if="previewedRestaurantTable"
              class="restaurant-table-preview"
              :aria-label="`Информация о столике ${previewedRestaurantTable.name}`"
            >
              <img
                v-if="previewedRestaurantTable.photo_url"
                :src="previewedRestaurantTable.photo_url"
                :alt="`Фото столика ${previewedRestaurantTable.name}`"
                loading="lazy"
              />
              <div>
                <strong>{{ previewedRestaurantTable.name }}</strong>
                <span>
                  {{ previewedRestaurantTable.capacity }} мест ·
                  {{ previewedRestaurantTable.table_shape === 'rectangle' ? 'прямоугольный' : 'круглый' }}
                </span>
                <small v-if="!previewedRestaurantTable.is_suitable_for_party">
                  Столик не подходит для выбранного количества гостей.
                </small>
                <small v-else-if="!previewedRestaurantTable.is_available">
                  На выбранную дату нет свободного времени.
                </small>
                <small v-else-if="!previewedRestaurantTable.photo_url">
                  Фотография для этого столика пока не добавлена.
                </small>
              </div>
            </article>
          </section>
          <label v-if="resourceMode" class="duration-field">
            <span>Длительность</span>
            <select
              :value="durationMinutes ?? ''"
              :disabled="resourceAvailabilityQuery.isFetching.value && !durationOptions.length"
              @change="chooseDuration"
            >
              <option value="" disabled>Выберите длительность</option>
              <option v-for="duration in durationOptions" :key="duration" :value="duration">
                {{ duration >= 60
                  ? `${Math.floor(duration / 60)} ч${duration % 60 ? ` ${duration % 60} мин` : ''}`
                  : `${duration} мин` }}
              </option>
            </select>
            <small v-if="selectedResource && durationMinutes">
              Стоимость: {{ formatMoney(bookingPriceCents, currency) }}
            </small>
          </label>
          <SlotPicker
            v-model="selectedSlot"
            :date="selectedDate"
            :minimum-date="minimumDate"
            :timezone="timezone"
            :slots="slots"
            :loading="slotsLoading"
            :error="slotError"
            @update:date="selectedDate = $event"
            @refresh="
              restaurantMode
                ? restaurantAvailabilityQuery.refetch()
                : resourceMode
                  ? resourceAvailabilityQuery.refetch()
                  : slotsQuery.refetch()
            "
          />
          <p v-if="bookingError" class="inline-error" role="alert">{{ bookingError }}</p>
          <div class="wizard-actions">
            <button type="button" class="secondary-button" @click="moveBack">Назад</button>
            <button type="button" class="primary-button" :disabled="!selectedSlot" @click="moveForward">
              Проверить запись
            </button>
          </div>
        </template>

        <template v-else>
          <div class="section-heading">
            <div>
              <p class="eyebrow">{{ stepProgressLabel }}</p>
              <h2>Проверьте детали</h2>
            </div>
          </div>

          <dl class="booking-summary">
            <div>
              <dt>{{ restaurantMode ? 'Бронирование' : resourceMode ? 'Ресурс' : 'Услуга' }}</dt>
              <dd>{{ bookingItemName }}</dd>
            </div>
            <div v-if="!resourceMode && !restaurantMode">
              <dt>Специалист</dt>
              <dd>{{ selectedStaffLabel }}</dd>
            </div>
            <div v-if="restaurantMode">
              <dt>Гости</dt>
              <dd>{{ guestCount }}</dd>
            </div>
            <div>
              <dt>Заведение</dt>
              <dd>{{ selectedLocation?.name }} · {{ selectedLocation?.address || 'Адрес не указан' }}</dd>
            </div>
            <div>
              <dt>Дата и время</dt>
              <dd v-if="selectedSlot">{{ formatSlotDateTime(selectedSlot.starts_at, timezone) }}</dd>
            </div>
            <div v-if="resourceMode || restaurantMode">
              <dt>{{ restaurantMode ? 'Длительность посадки' : 'Длительность' }}</dt>
              <dd>{{ restaurantMode ? restaurantDurationMinutes : durationMinutes }} мин</dd>
            </div>
            <div v-if="!restaurantMode">
              <dt>Стоимость</dt>
              <dd>
                {{ formatMoney(bookingPriceCents, currency) }}
                <template v-if="resourceMode"> · {{ formatMoney(selectedResource?.hourly_rate_cents ?? 0, currency) }} / час</template>
              </dd>
            </div>
            <div v-if="bookingRequiresDeposit">
              <dt>Демо-предоплата</dt>
              <dd>{{ formatMoney(bookingDepositCents, currency) }}</dd>
            </div>
          </dl>

          <p v-if="bookingError" class="inline-error" role="alert">{{ bookingError }}</p>

          <div v-if="authStore.isAuthenticated && !bookingForbidden" class="customer-note">
            Запись будет создана для <strong>{{ authStore.user?.name }}</strong>
            <span>{{ authStore.user?.email }}</span>
          </div>

          <p v-else class="auth-hint" :class="{ 'auth-hint--forbidden': bookingForbidden }">
            <template v-if="bookingForbidden">
              Владельцы и сотрудники организации не могут оформлять записи.
            </template>
            <template v-else>
              Чтобы подтвердить запись, войдите или создайте аккаунт. Выбранные услуга и время сохранятся.
            </template>
          </p>

          <div class="wizard-actions">
            <button type="button" class="secondary-button" @click="moveBack">Назад</button>
            <button
              v-if="authStore.isAuthenticated"
              type="button"
              class="primary-button"
              :disabled="bookingBusy || paymentBusy || bookingForbidden"
              @click="confirmBooking"
            >
              {{
                bookingForbidden
                  ? 'Запись недоступна'
                  : bookingBusy
                  ? 'Создаём запись…'
                  : bookingRequiresDeposit ? 'Создать резерв и перейти к демо-оплате' : 'Подтвердить запись'
              }}
            </button>
            <button
              v-else
              type="button"
              class="primary-button"
              @click="navigateToLogin"
            >
              Войти или зарегистрироваться
            </button>
          </div>
        </template>
      </div>
    </section>

    <Teleport to="body">
      <dialog ref="locationConsentDialog" class="location-dialog">
        <h2>Использовать местоположение?</h2>
        <p>
          Разрешите определить ваше местоположение, чтобы показать расстояние до ближайших филиалов.
          Координаты будут использоваться только для выбора заведения.
        </p>
        <div class="location-dialog__actions">
          <button type="button" class="secondary-button" @click="locationConsentDialog?.close()">
            Не сейчас
          </button>
          <button type="button" class="primary-button" @click="acceptLocationUse">
            Разрешить использовать
          </button>
        </div>
      </dialog>

      <dialog
        ref="saveLocationDialog"
        class="location-dialog"
        @cancel.prevent="closeSaveLocationPrompt"
      >
        <h2>Сохранить местоположение в профиле?</h2>
        <p>
          Сохранённое место можно будет использовать при следующих записях. Вы сможете изменить или удалить его
          в профиле, в разделе «Личные данные».
        </p>
        <label class="location-dialog__preference">
          <input v-model="dontShowSaveLocationPrompt" type="checkbox">
          <span>Больше не показывать</span>
        </label>
        <p v-if="locationError" class="inline-error" role="alert">{{ locationError }}</p>
        <div class="location-dialog__actions">
          <button
            type="button"
            class="secondary-button"
            :disabled="savingProfileLocation"
            @click="closeSaveLocationPrompt"
          >
            Не сохранять
          </button>
          <button
            type="button"
            class="primary-button"
            :disabled="savingProfileLocation"
            @click="saveDetectedLocationToProfile"
          >
            {{ savingProfileLocation ? 'Сохраняем…' : 'Сохранить в профиле' }}
          </button>
        </div>
      </dialog>
    </Teleport>
  </section>
</template>

<style scoped>
.booking-page {
  margin: 0 auto;
  max-width: 67rem;
}

.booking-hero {
  align-items: flex-end;
  color: var(--theme-page);
  display: flex;
  justify-content: space-between;
  margin: 1.5rem 0 1.35rem;
  min-height: 9.5rem;
  overflow: hidden;
  padding: 1.7rem clamp(1.25rem, 4vw, 2.5rem);
  position: relative;
}

.booking-hero::before {
  background: var(--theme-primary);
  border-radius: var(--theme-radius);
  content: '';
  inset: 0;
  position: absolute;
}

.booking-hero > * {
  position: relative;
}

.booking-hero h1 {
  font-family: var(--theme-heading-font);
  font-size: clamp(2rem, 5vw, 3rem);
  letter-spacing: -0.05em;
  line-height: 1.05;
  margin: 0.55rem 0 0.6rem;
}

.booking-hero__description {
  color: inherit;
  line-height: 1.5;
  margin: 0;
  max-width: 34rem;
}

.booking-hero .eyebrow {
  color: inherit;
}

.booking-hero__badge {
  align-items: center;
  color: inherit;
  display: flex;
  font-size: 0.78rem;
  font-weight: 750;
  gap: 0.55rem;
  letter-spacing: 0.1em;
  padding-bottom: 0.25rem;
}

.booking-hero__badge-line {
  background: currentColor;
  height: 1px;
  opacity: 0.6;
  width: 2.4rem;
}

.booking-card {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
  overflow: hidden;
}

.booking-card--message {
  color: var(--theme-muted);
  line-height: 1.55;
  padding: 1.3rem 1.5rem;
}

.booking-card--error {
  color: #883b35;
}

.booking-card--error p {
  margin: 0 0 0.65rem;
}

.stepper {
  align-items: center;
  background: var(--theme-surface-strong);
  border-bottom: 1px solid var(--theme-border);
  display: flex;
  gap: clamp(0.35rem, 2vw, 1.6rem);
  justify-content: space-between;
  padding: 1rem clamp(1rem, 4vw, 2rem);
}

.stepper__item {
  align-items: center;
  color: var(--theme-muted);
  display: flex;
  gap: 0.55rem;
  min-width: 0;
}

.stepper__item--active,
.stepper__item--done {
  color: var(--theme-primary);
}

.stepper__number {
  align-items: center;
  border: 1px solid var(--theme-border);
  border-radius: 50%;
  display: inline-flex;
  flex: 0 0 1.85rem;
  font-size: 0.7rem;
  font-weight: 800;
  height: 1.85rem;
  justify-content: center;
}

.stepper__item--active .stepper__number,
.stepper__item--done .stepper__number {
  background: var(--theme-primary);
  border-color: var(--theme-primary);
  color: var(--theme-page);
}

.stepper__label {
  font-size: 0.83rem;
  font-weight: 650;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.booking-content {
  padding: clamp(1.2rem, 4vw, 2.25rem);
}

.section-heading {
  align-items: center;
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  margin-bottom: 1.35rem;
}

.section-heading h2 {
  color: var(--theme-text);
  font-family: var(--theme-heading-font);
  font-size: clamp(1.4rem, 3.5vw, 1.85rem);
  letter-spacing: -0.035em;
  margin: 0.35rem 0 0;
}

.section-heading__subtitle {
  color: var(--theme-muted);
  margin: 0.45rem 0 0;
}

.section-heading__meta {
  color: var(--theme-muted);
  font-size: 0.82rem;
}

.location-tools {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: .75rem;
  margin-bottom: 1rem;
}

.location-dialog {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
  color: var(--theme-text);
  max-width: min(32rem, calc(100vw - 2rem));
  padding: 1.5rem;
}

.location-dialog::backdrop {
  background: rgb(0 0 0 / .55);
}

.location-dialog h2 {
  font-family: var(--theme-heading-font);
  margin: 0 0 .75rem;
}

.location-dialog p {
  color: var(--theme-muted);
  line-height: 1.5;
}

.location-dialog__preference {
  align-items: center;
  color: var(--theme-text);
  cursor: pointer;
  display: flex;
  gap: .55rem;
  margin-top: 1rem;
}

.location-dialog__preference input {
  accent-color: var(--theme-primary);
  height: 1rem;
  margin: 0;
  width: 1rem;
}

.location-dialog__actions {
  display: flex;
  flex-wrap: wrap;
  gap: .65rem;
  justify-content: flex-end;
  margin-top: 1.25rem;
}

.eyebrow {
  color: var(--theme-primary);
  font-size: 0.69rem;
  font-weight: 800;
  letter-spacing: 0.15em;
  margin: 0;
}

.resource-grid {
  display: grid;
  gap: 0.8rem;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr));
}

.resource-option {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  color: var(--theme-text);
  cursor: pointer;
  display: grid;
  gap: 0.45rem;
  padding: 1rem;
  text-align: left;
}

.resource-option--selected {
  border-color: var(--theme-primary);
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--theme-primary) 20%, transparent);
}

.resource-option strong {
  font-size: 1.05rem;
}

.resource-option span,
.resource-option small {
  color: var(--theme-muted);
}

.resource-option small {
  line-height: 1.4;
}

.restaurant-table-picker {
  display: grid;
  gap: 0.75rem;
  margin: 0 0 1.25rem;
}

.restaurant-table-picker h3 {
  color: var(--theme-text);
  font-family: var(--theme-heading-font);
  font-size: 1rem;
  margin: 0;
}

.restaurant-table-picker p {
  color: var(--theme-muted);
  font-size: 0.88rem;
  margin: 0.25rem 0 0;
}

.restaurant-table-option {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  color: var(--theme-text);
  cursor: pointer;
  display: grid;
  gap: 0.3rem;
  min-width: 0;
  padding: 0.85rem 1rem;
  text-align: left;
}

.restaurant-table-option--selected {
  border-color: var(--theme-primary);
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--theme-primary) 20%, transparent);
}

.restaurant-table-option:disabled {
  cursor: not-allowed;
  opacity: 0.55;
}

.restaurant-table-option strong {
  font-size: 0.95rem;
}

.restaurant-table-option span,
.restaurant-table-option small {
  color: var(--theme-muted);
  font-size: 0.82rem;
  line-height: 1.4;
}

.restaurant-table-option small {
  color: #a64b40;
}

.restaurant-table-option--auto {
  justify-self: start;
  max-width: 24rem;
  width: 100%;
}

.restaurant-floor-plan {
  --room-ink: #16302a;
  --room-muted: #6b7d76;
  --room-wall: #204c43;
  --room-floor: #e9e4d8;
  --room-floor-line: #ddd6c5;
  --room-table: #fffdf8;
  --room-table-edge: #b9a98a;
  --room-chair: #8aa89b;
  display: grid;
  gap: 0.75rem;
  min-width: 0;
}

.restaurant-floor-plan__heading {
  align-items: baseline;
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem 0.8rem;
}

.restaurant-floor-plan__heading strong {
  color: var(--room-ink);
}

.restaurant-floor-plan__heading span,
.restaurant-floor-plan__loading,
.restaurant-floor-plan__disclaimer {
  color: var(--room-muted);
  font-size: 0.82rem;
  line-height: 1.5;
  margin: 0;
}

.restaurant-room-frame {
  background: var(--room-wall);
  border-radius: 1.375rem;
  box-shadow: 0 1px 2px #16302a0f, 0 8px 24px #16302a0f;
  padding: 0.625rem;
}

.restaurant-room-windows {
  display: flex;
  gap: 1rem;
  justify-content: space-around;
  margin: 0 0 0.5rem;
  padding: 0 12%;
}

.restaurant-room-windows i {
  background: #ffffff8c;
  border-radius: 3px;
  height: 6px;
  width: 16%;
}

.restaurant-floor-plan__scroll {
  max-width: 100%;
  overflow-x: auto;
}

.restaurant-floor-plan__board {
  background:
    repeating-linear-gradient(
      90deg,
      transparent 0 calc(12.5% - 1px),
      var(--room-floor-line) calc(12.5% - 1px) 12.5%
    ),
    var(--room-floor);
  border-radius: 0.875rem;
  display: grid;
  gap: 6px;
  grid-auto-rows: 5.25rem;
  grid-template-columns: repeat(8, minmax(78px, 1fr));
  min-width: 680px;
  padding: 10px;
}

.restaurant-floor-table {
  align-items: center;
  background: transparent;
  border: 0;
  color: var(--room-ink);
  cursor: pointer;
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

.restaurant-floor-table--unavailable {
  opacity: 0.62;
}

.restaurant-floor-table:hover .restaurant-floor-table__face,
.restaurant-floor-table--previewed .restaurant-floor-table__face {
  border-color: #2f6b5d;
}

.restaurant-floor-table:focus-visible {
  outline: 2px solid #2f6b5d;
  outline-offset: 2px;
}

.restaurant-floor-table__shape {
  display: block;
  position: relative;
}

.restaurant-floor-table--round .restaurant-floor-table__shape {
  aspect-ratio: 1;
  width: 64%;
}

.restaurant-floor-table--rectangle .restaurant-floor-table__shape {
  height: 52%;
  width: 72%;
}

.restaurant-floor-table__chair {
  background: var(--room-chair);
  border-radius: 40%;
  height: 15%;
  min-height: 7px;
  min-width: 7px;
  position: absolute;
  transform: translate(-50%, -50%);
  width: 15%;
  z-index: 0;
}

.restaurant-floor-table__face {
  background: var(--room-table);
  border: 2px solid var(--room-table-edge);
  box-shadow: 0 2px 4px #0000001f;
  inset: 0;
  position: absolute;
  z-index: 1;
}

.restaurant-floor-table--round .restaurant-floor-table__face {
  border-radius: 50%;
}

.restaurant-floor-table--rectangle .restaurant-floor-table__face {
  border-radius: 10px;
}

.restaurant-floor-table__label {
  display: grid;
  inset: 0;
  line-height: 1.15;
  place-content: center;
  pointer-events: none;
  position: absolute;
  text-align: center;
  z-index: 2;
}

.restaurant-floor-table__label strong {
  font-size: 0.76rem;
  max-width: 7ch;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.restaurant-floor-table__label small {
  color: var(--room-muted);
  font-size: 0.66rem;
}

.restaurant-floor-table--selected .restaurant-floor-table__face {
  background: #e6f2ec;
  border-color: var(--room-wall);
  box-shadow: 0 0 0 4px #2f6b5d47, 0 4px 10px #0000002e;
}

.restaurant-floor-table--selected .restaurant-floor-table__chair {
  background: #204c43;
}

.restaurant-floor-table--selected .restaurant-floor-table__label strong {
  color: var(--room-ink);
}

.restaurant-room-door {
  display: flex;
  justify-content: center;
  margin-top: 0.5rem;
}

.restaurant-room-door span {
  background: #ffffff2e;
  border-radius: 0 0 0.75rem 0.75rem;
  color: #fff;
  font-size: 0.74rem;
  font-weight: 600;
  padding: 0.25rem 1.375rem;
}

.restaurant-table-preview {
  align-items: center;
  background: #fff;
  border: 1px solid #dbe3dd;
  border-radius: 0.875rem;
  display: grid;
  gap: 0.85rem;
  grid-template-columns: minmax(7rem, 11rem) minmax(0, 1fr);
  overflow: hidden;
  padding: 0.65rem;
}

.restaurant-table-preview img {
  aspect-ratio: 4 / 3;
  background: #e9e4d8;
  border-radius: 0.5rem;
  object-fit: cover;
  width: 100%;
}

.restaurant-table-preview > div {
  display: grid;
  gap: 0.3rem;
}

.restaurant-table-preview strong {
  color: #16302a;
}

.restaurant-table-preview span,
.restaurant-table-preview small {
  color: var(--theme-muted);
  font-size: 0.82rem;
  line-height: 1.4;
}

.restaurant-table-preview small {
  color: #a64b40;
}

.duration-field {
  display: grid;
  gap: 0.4rem;
  margin-bottom: 1rem;
  max-width: 24rem;
}

.duration-field span {
  color: var(--theme-text);
  font-weight: 700;
}

.duration-field select {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  color: var(--theme-text);
  font: inherit;
  min-height: 2.8rem;
  padding: 0.6rem 0.75rem;
}

.duration-field small {
  color: var(--theme-muted);
}

.wizard-actions {
  align-items: center;
  border-top: 1px solid var(--theme-border);
  display: flex;
  gap: 0.75rem;
  justify-content: space-between;
  margin-top: 1.6rem;
  padding-top: 1.25rem;
}

.wizard-actions--right {
  justify-content: flex-end;
}

.primary-button,
.secondary-button {
  border: 0;
  border-radius: var(--theme-radius);
  cursor: pointer;
  font: inherit;
  font-weight: 750;
  min-height: 2.85rem;
  padding: 0.7rem 1.15rem;
  transition: background-color 140ms ease, transform 140ms ease;
}

.primary-button {
  background: var(--theme-primary);
  color: var(--theme-page);
}

.primary-button:not(:disabled):hover {
  filter: brightness(0.92);
}

.primary-button:disabled,
.secondary-button:disabled {
  cursor: not-allowed;
  opacity: 0.5;
}

.secondary-button {
  background: var(--theme-surface-strong);
  color: var(--theme-text);
}

.secondary-button:hover {
  filter: brightness(0.96);
}

.text-link,
.link-button {
  background: transparent;
  border: 0;
  color: var(--theme-primary);
  cursor: pointer;
  font: inherit;
  font-size: 0.86rem;
  font-weight: 700;
  text-decoration: underline;
}

.booking-summary {
  background: var(--theme-surface-strong);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  margin: 0;
  padding: 0.25rem 1rem;
}

.booking-summary > div {
  align-items: center;
  border-bottom: 1px solid var(--theme-border);
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  padding: 0.85rem 0;
}

.booking-summary > div:last-child {
  border-bottom: 0;
}

.booking-summary dt {
  color: var(--theme-muted);
  font-size: 0.9rem;
}

.booking-summary dd {
  color: var(--theme-text);
  font-size: 0.92rem;
  font-weight: 700;
  margin: 0;
  text-align: right;
}

.customer-note,
.auth-hint {
  background: var(--theme-surface-strong);
  border-radius: var(--theme-radius);
  color: var(--theme-muted);
  line-height: 1.55;
  margin-top: 1rem;
  padding: 0.85rem 1rem;
}

.customer-note span {
  display: block;
  font-size: 0.86rem;
  margin-top: 0.15rem;
}

.auth-hint {
  margin-bottom: 0;
}

.auth-hint--forbidden {
  color: #8d322c;
}

.auth-panel {
  background: var(--theme-surface-strong);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  margin-top: 1rem;
  padding: clamp(1rem, 3vw, 1.5rem);
}

.auth-panel h3 {
  color: var(--theme-text);
  margin: 0;
}

.auth-panel > p {
  color: var(--theme-muted);
  font-size: 0.9rem;
  line-height: 1.5;
  margin: 0.4rem 0 1rem;
}

.inline-error {
  background: #fff1ef;
  border-radius: 0.7rem;
  color: #8d322c;
  line-height: 1.45;
  margin: 1rem 0 0;
  padding: 0.75rem 0.9rem;
}

.booking-success {
  margin: 2rem auto;
  max-width: 42rem;
  padding: clamp(1.5rem, 6vw, 3rem);
  text-align: center;
}

.booking-success__icon {
  align-items: center;
  background: var(--theme-surface-strong);
  border-radius: 50%;
  color: var(--theme-primary);
  display: flex;
  font-size: 1.65rem;
  font-weight: 800;
  height: 3.7rem;
  justify-content: center;
  margin: 0 auto 1.25rem;
  width: 3.7rem;
}

.booking-success h2 {
  color: var(--theme-text);
  font-family: var(--theme-heading-font);
  font-size: 2rem;
  letter-spacing: -0.04em;
  margin: 0.45rem 0 1rem;
}

.booking-success__lead {
  color: var(--theme-text);
  font-weight: 700;
  margin: 0;
}

.booking-success__time {
  color: var(--theme-primary);
  font-size: 1.15rem;
  font-weight: 750;
  margin: 0.55rem 0;
}

.booking-success__note {
  color: var(--theme-muted);
  line-height: 1.55;
  margin: 1rem auto 1.4rem;
  max-width: 25rem;
}

@media (max-width: 640px) {
  .booking-hero {
    min-height: 8.5rem;
  }

  .booking-hero__badge {
    display: none;
  }

  .stepper {
    align-items: flex-start;
    gap: 0.2rem;
    padding: 0.75rem 0.6rem;
  }

  .stepper__item {
    flex-direction: column;
    flex: 1;
    gap: 0.35rem;
    min-width: 0;
    text-align: center;
  }

  .stepper__label {
    font-size: 0.62rem;
    overflow-wrap: anywhere;
    white-space: normal;
  }

  .stepper__number {
    flex-basis: 1.7rem;
    height: 1.7rem;
    width: 1.7rem;
  }

  .section-heading {
    align-items: flex-start;
  }

  .booking-summary > div {
    align-items: flex-start;
    flex-direction: column;
    gap: 0.3rem;
  }

  .booking-summary dd {
    text-align: left;
  }

  .restaurant-table-preview {
    grid-template-columns: minmax(0, 1fr);
  }

  .restaurant-table-preview img {
    max-height: 14rem;
  }

  .wizard-actions {
    align-items: stretch;
    flex-direction: column-reverse;
  }

  .wizard-actions > button {
    width: 100%;
  }
}
</style>
