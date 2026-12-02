<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import type { OrganizationLocation } from '@/api/types'

const props = defineProps<{
  locations: OrganizationLocation[]
}>()

const mapElement = ref<HTMLDivElement | null>(null)
const mappedLocations = computed(() => props.locations.filter(
  (location) => location.latitude !== null && location.longitude !== null,
))
let map: L.Map | null = null
let markerLayer: L.LayerGroup | null = null

async function updateMap(): Promise<void> {
  await nextTick()
  if (!mapElement.value || mappedLocations.value.length === 0) return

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
    markerLayer = L.layerGroup().addTo(map)
  }

  markerLayer?.clearLayers()
  const bounds = L.latLngBounds([])
  for (const location of mappedLocations.value) {
    if (location.latitude === null || location.longitude === null) continue

    const point = L.latLng(location.latitude, location.longitude)
    bounds.extend(point)
    const marker = L.marker(point, {
      icon: L.divIcon({
        className: 'organization-branch-map__marker',
        html: '<span></span>',
        iconSize: [28, 36],
        iconAnchor: [14, 34],
      }),
      title: location.name,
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
    marker.bindPopup(popup).addTo(markerLayer!)
  }

  if (bounds.isValid()) {
    if (mappedLocations.value.length === 1) {
      map.setView(bounds.getCenter(), 14)
    } else {
      map.fitBounds(bounds, { padding: [24, 24], maxZoom: 14 })
    }
  }
  map.invalidateSize()
}

watch(() => props.locations, updateMap, { deep: true })
onMounted(updateMap)

onBeforeUnmount(() => {
  map?.remove()
  map = null
  markerLayer = null
})
</script>

<template>
  <section class="organization-branch-map" aria-label="Филиалы организации">
    <div
      v-show="mappedLocations.length"
      ref="mapElement"
      class="organization-branch-map__canvas"
      role="img"
      :aria-label="`Карта с филиалами: ${mappedLocations.map((location) => location.name).join(', ')}`"
    />
    <p v-if="!mappedLocations.length" class="organization-branch-map__empty">
      У выбранных филиалов пока нет координат для отметки на карте.
    </p>
    <ol v-if="locations.length" class="organization-branch-map__list">
      <li v-for="location in locations" :key="location.id">
        <strong>{{ location.name }}</strong>
        <p>{{ location.address || 'Адрес не указан' }}</p>
        <small v-if="location.latitude === null || location.longitude === null">
          Точка на карте не задана
        </small>
        <a
          v-if="location.address"
          :href="`https://maps.google.com/?q=${encodeURIComponent(location.address)}`"
          target="_blank"
          rel="noopener noreferrer"
        >
          Как добраться
        </a>
      </li>
    </ol>
    <p v-else class="organization-branch-map__empty">
      Нет действующих филиалов для отображения.
    </p>
  </section>
</template>

<style scoped>
.organization-branch-map { display: grid; gap: .8rem; }
.organization-branch-map__canvas { background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); height: 20rem; overflow: hidden; width: 100%; }
.organization-branch-map__empty { background: var(--theme-surface-strong); border: 1px dashed var(--theme-border); border-radius: var(--theme-radius); color: var(--theme-muted); margin: 0; padding: 1rem; }
.organization-branch-map__list { display: grid; gap: .65rem; list-style: none; margin: 0; padding: 0; }
.organization-branch-map__list li { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); display: grid; gap: .25rem; padding: .8rem 1rem; }
.organization-branch-map__list strong { color: var(--theme-text); }
.organization-branch-map__list p { color: var(--theme-muted); line-height: 1.5; margin: 0; white-space: pre-wrap; }
.organization-branch-map__list small { color: var(--theme-muted); font-size: .75rem; }
.organization-branch-map__list a { color: var(--theme-primary); justify-self: start; }
:global(.organization-branch-map__marker) { background: transparent; border: 0; }
:global(.organization-branch-map__marker span) { background: var(--theme-primary); border: 3px solid var(--theme-page); border-radius: 50% 50% 50% 0; box-shadow: 0 1px 5px rgb(0 0 0 / .35); display: block; height: 24px; transform: rotate(-45deg); width: 24px; }
:global(.organization-branch-map .leaflet-popup-content p) { margin: .35rem 0 0; }
@media (max-width: 700px) {
  .organization-branch-map__canvas { height: 16rem; }
}
</style>
