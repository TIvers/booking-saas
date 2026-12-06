<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import type { GeoCoordinates } from '@/api/types'

const props = defineProps<{
  modelValue: GeoCoordinates | null
}>()

const emit = defineEmits<{
  'update:modelValue': [location: GeoCoordinates]
}>()

const mapElement = ref<HTMLDivElement | null>(null)
let map: L.Map | null = null
let marker: L.Marker | null = null

function emitMarkerLocation(): void {
  const point = marker?.getLatLng()
  if (!point) return

  emit('update:modelValue', {
    latitude: point.lat,
    longitude: point.lng,
  })
}

function setLocation(location: GeoCoordinates): void {
  if (!map) return

  const point = L.latLng(location.latitude, location.longitude)
  if (!marker) {
    marker = L.marker(point, {
      alt: 'Местоположение профиля',
      draggable: true,
      icon: L.divIcon({
        className: 'profile-location-map__marker',
        html: '<span></span>',
        iconSize: [28, 36],
        iconAnchor: [14, 34],
      }),
      title: 'Местоположение профиля',
    }).addTo(map)
    marker.on('dragend', emitMarkerLocation)
  } else {
    marker.setLatLng(point)
  }
  map.setView(point, Math.max(map.getZoom(), 15))
}

async function syncMap(): Promise<void> {
  await nextTick()
  if (!mapElement.value) return

  if (!map) {
    map = L.map(mapElement.value, {
      attributionControl: false,
      scrollWheelZoom: false,
    }).setView([55.7558, 37.6173], 4)
    L.control.attribution({ prefix: false }).addTo(map)
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap',
      maxZoom: 19,
    }).addTo(map)
    map.on('click', (event: L.LeafletMouseEvent) => {
      emit('update:modelValue', {
        latitude: event.latlng.lat,
        longitude: event.latlng.lng,
      })
    })
  }

  if (props.modelValue) {
    setLocation(props.modelValue)
  } else {
    marker?.remove()
    marker = null
  }
  map.invalidateSize()
}

watch(() => props.modelValue, syncMap, { deep: true })
onMounted(syncMap)

onBeforeUnmount(() => {
  map?.remove()
  map = null
  marker = null
})
</script>

<template>
  <div
    ref="mapElement"
    class="profile-location-map"
    role="application"
    aria-label="Карта местоположения профиля. Нажмите на карту или переместите маркер."
  />
</template>

<style scoped>
.profile-location-map {
  background: var(--theme-surface-strong);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  height: 18rem;
  overflow: hidden;
  width: 100%;
}

:global(.profile-location-map__marker) {
  background: transparent;
  border: 0;
}

:global(.profile-location-map__marker span) {
  background: var(--theme-primary);
  border: 3px solid var(--theme-page);
  border-radius: 50% 50% 50% 0;
  box-shadow: 0 1px 5px rgb(0 0 0 / .35);
  display: block;
  height: 24px;
  transform: rotate(-45deg);
  width: 24px;
}

@media (max-width: 600px) {
  .profile-location-map {
    height: 15rem;
  }
}
</style>
