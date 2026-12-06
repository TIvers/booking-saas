<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import type { GeoCoordinates, OrganizationLocation } from '@/api/types'

const props = defineProps<{
  locations: OrganizationLocation[]
  modelValue: number | null
  userLocation: GeoCoordinates | null
}>()

const emit = defineEmits<{
  'update:modelValue': [locationId: number]
  'update:userLocation': [location: GeoCoordinates]
}>()

const mapElement = ref<HTMLDivElement | null>(null)
const mappedLocations = computed(() => props.locations.filter(
  (location) => location.latitude !== null && location.longitude !== null,
))
const nearestLocations = computed(() => {
  if (!props.userLocation) return []

  return mappedLocations.value
    .map((location) => ({
      location,
      distance: distanceInKm(props.userLocation!, {
        latitude: location.latitude!,
        longitude: location.longitude!,
      }),
    }))
    .sort((left, right) => left.distance - right.distance)
    .slice(0, 3)
})
const nearestRanks = computed(() => new Map(
  nearestLocations.value.map(({ location }, index) => [location.id, index + 1]),
))

let map: L.Map | null = null
let markerLayer: L.LayerGroup | null = null

function distanceInKm(from: GeoCoordinates, to: GeoCoordinates): number {
  const radians = (degrees: number) => degrees * Math.PI / 180
  const latitudeDelta = radians(to.latitude - from.latitude)
  const longitudeDelta = radians(to.longitude - from.longitude)
  const value = Math.sin(latitudeDelta / 2) ** 2
    + Math.cos(radians(from.latitude))
    * Math.cos(radians(to.latitude))
    * Math.sin(longitudeDelta / 2) ** 2

  return 6371 * 2 * Math.atan2(Math.sqrt(value), Math.sqrt(1 - value))
}

function formatDistance(distance: number): string {
  return distance < 10
    ? `${distance.toFixed(1).replace('.', ',')} км`
    : `${Math.round(distance)} км`
}

function selectLocation(locationId: number): void {
  emit('update:modelValue', locationId)
}

function formatCoordinate(value: number): string {
  return value.toFixed(5)
}

async function updateMap(): Promise<void> {
  await nextTick()
  if (!mapElement.value) return

  if (!map) {
    map = L.map(mapElement.value, {
      attributionControl: false,
      scrollWheelZoom: false,
    })
    L.control.attribution({ prefix: false }).addTo(map)
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap',
      maxZoom: 19,
    }).addTo(map)
    map.setView([0, 0], 2)
    markerLayer = L.layerGroup().addTo(map)
    map.on('click', (event: L.LeafletMouseEvent) => {
      emit('update:userLocation', {
        latitude: event.latlng.lat,
        longitude: event.latlng.lng,
      })
    })
  }

  markerLayer?.clearLayers()
  const bounds = L.latLngBounds([])
  for (const location of mappedLocations.value) {
    if (location.latitude === null || location.longitude === null) continue

    const point = L.latLng(location.latitude, location.longitude)
    bounds.extend(point)
    const rank = nearestRanks.value.get(location.id)
    const marker = L.circleMarker(point, {
      color: props.modelValue === location.id ? '#124f46' : '#ffffff',
      fillColor: rank === 1 ? '#d88b11' : props.modelValue === location.id ? '#286b5d' : '#3f8d7b',
      fillOpacity: 1,
      bubblingMouseEvents: false,
      radius: props.modelValue === location.id ? 11 : 8,
      weight: 3,
    })
    const popup = document.createElement('div')
    const name = document.createElement('strong')
    name.textContent = location.name
    popup.append(name)
    if (location.address) {
      const address = document.createElement('p')
      address.textContent = location.address
      popup.append(address)
    }
    if (rank) {
      const distance = document.createElement('p')
      distance.textContent = `${rank === 1 ? 'Ближайший филиал' : `Ближайший №${rank}`} · ${formatDistance(nearestLocations.value[rank - 1].distance)}`
      popup.append(distance)
    }
    marker.bindPopup(popup)
    marker.on('click', () => selectLocation(location.id))
    marker.addTo(markerLayer!)
  }

  if (props.userLocation) {
    const point = L.latLng(props.userLocation.latitude, props.userLocation.longitude)
    bounds.extend(point)
    L.circleMarker(point, {
      color: '#ffffff',
      fillColor: '#315bdb',
      fillOpacity: 1,
      radius: 8,
      weight: 3,
    })
      .bindPopup('Ваше местоположение')
      .addTo(markerLayer!)
  }

  if (bounds.isValid()) {
    if (bounds.getNorthEast().equals(bounds.getSouthWest())) {
      map.setView(bounds.getCenter(), 14)
    } else {
      map.fitBounds(bounds, { padding: [24, 24], maxZoom: 14 })
    }
  }
  map.invalidateSize()
}

watch(
  () => [props.locations, props.userLocation, props.modelValue],
  updateMap,
  { deep: true },
)
onMounted(updateMap)

onBeforeUnmount(() => {
  map?.remove()
  map = null
  markerLayer = null
})
</script>

<template>
  <div class="location-picker">
    <div
      ref="mapElement"
      class="location-picker__map"
      role="application"
      aria-label="Карта филиалов. Нажмите на филиал, чтобы выбрать его, или на свободное место карты, чтобы указать своё местоположение."
    />
    <p class="location-picker__legend">
      <span><i class="location-picker__legend-dot location-picker__legend-dot--branch" /> Филиал</span>
      <span><i class="location-picker__legend-dot location-picker__legend-dot--nearest" /> Ближайший филиал</span>
      <span><i class="location-picker__legend-dot location-picker__legend-dot--user" /> Вы</span>
    </p>

    <div v-if="nearestLocations.length" class="location-picker__nearest" aria-live="polite">
      <h3>Ближайшие филиалы</h3>
      <p class="location-picker__recommendation">
        Ближайшее заведение для этой услуги: <strong>{{ nearestLocations[0].location.name }}</strong>
      </p>
      <ol>
        <li v-for="({ location, distance }, index) in nearestLocations" :key="location.id">
          <button
            type="button"
            :class="{ 'location-picker__branch--selected': modelValue === location.id }"
            @click="selectLocation(location.id)"
          >
            <span class="location-picker__rank">{{ index + 1 }}</span>
            <span class="location-picker__branch-name">
              <strong>{{ location.name }}</strong>
              <small>{{ location.address || 'Адрес не указан' }}</small>
            </span>
            <strong class="location-picker__distance">{{ formatDistance(distance) }}</strong>
          </button>
        </li>
      </ol>
    </div>

    <div class="location-picker__branches">
      <h3>Заведения, где доступна услуга</h3>
      <div class="location-picker__branch-grid">
        <button
          v-for="location in locations"
          :key="location.id"
          type="button"
          :class="{ 'location-picker__branch--selected': modelValue === location.id }"
          :aria-pressed="modelValue === location.id"
          @click="selectLocation(location.id)"
        >
          <strong>{{ location.name }}</strong>
          <small>{{ location.address || 'Адрес не указан' }}</small>
          <small v-if="location.latitude === null || location.longitude === null">
            Филиал не отмечен на карте
          </small>
        </button>
      </div>
      <p v-if="!locations.length" class="location-picker__hint">
        Для этой услуги пока нет заведений с доступными специалистами.
      </p>
    </div>

    <p v-if="userLocation" class="location-picker__coordinates">
      Моё местоположение отмечено на карте: {{ formatCoordinate(userLocation.latitude) }},
      {{ formatCoordinate(userLocation.longitude) }}.
    </p>
    <p class="location-picker__hint">
      Нажмите на карту, чтобы указать своё местоположение вручную. Расстояния прямые, без учёта дорог.
    </p>
  </div>
</template>

<style scoped>
.location-picker { display: grid; gap: 1rem; }
.location-picker__map { background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); cursor: crosshair; height: 23rem; overflow: hidden; width: 100%; }
.location-picker__legend { color: var(--theme-muted); display: flex; flex-wrap: wrap; gap: .75rem 1.25rem; margin: -.5rem 0 0; }
.location-picker__legend span { align-items: center; display: inline-flex; gap: .4rem; }
.location-picker__legend-dot { border: 2px solid #fff; border-radius: 50%; display: inline-block; height: .8rem; width: .8rem; }
.location-picker__legend-dot--branch { background: #3f8d7b; }
.location-picker__legend-dot--nearest { background: #d88b11; }
.location-picker__legend-dot--user { background: #315bdb; }
.location-picker__nearest,.location-picker__branches { display: grid; gap: .65rem; }
.location-picker h3 { color: var(--theme-text); font-size: 1rem; margin: 0; }
.location-picker__nearest ol { display: grid; gap: .5rem; list-style: none; margin: 0; padding: 0; }
.location-picker__nearest li button,.location-picker__branch-grid button { align-items: center; background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); color: var(--theme-text); cursor: pointer; display: flex; gap: .7rem; min-width: 0; padding: .8rem 1rem; text-align: left; width: 100%; }
.location-picker__branch-grid { display: grid; gap: .65rem; grid-template-columns: repeat(auto-fit,minmax(min(100%,17rem),1fr)); }
.location-picker__branch-grid button { align-items: flex-start; flex-direction: column; gap: .25rem; }
.location-picker__nearest li button:hover,.location-picker__branch-grid button:hover,.location-picker__branch--selected { background: var(--theme-surface-strong) !important; border-color: var(--theme-primary) !important; }
.location-picker__rank { align-items: center; background: var(--theme-primary); border-radius: 50%; color: var(--theme-page); display: inline-flex; flex: 0 0 1.8rem; height: 1.8rem; justify-content: center; }
.location-picker__branch-name { display: grid; flex: 1; gap: .2rem; min-width: 0; }
.location-picker__branch-name small,.location-picker__branch-grid small,.location-picker__hint,.location-picker__coordinates { color: var(--theme-muted); font-size: .82rem; margin: 0; }
.location-picker__distance { color: var(--theme-primary); white-space: nowrap; }
.location-picker__recommendation { color: var(--theme-text); margin: -.25rem 0 0; }
.location-picker__hint { line-height: 1.45; }
.location-picker__coordinates { color: var(--theme-text); }
@media (max-width: 600px) {
  .location-picker__map { height: 18rem; }
  .location-picker__nearest li button { align-items: flex-start; flex-wrap: wrap; }
  .location-picker__distance { margin-left: 2.5rem; }
}
</style>
