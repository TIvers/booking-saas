<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, OrganizationMapData, OrganizationMapMarker } from '@/api/types'

const data = ref<OrganizationMapData | null>(null)
const loading = ref(true)
const error = ref('')
const mapElement = ref<HTMLDivElement | null>(null)
let map: L.Map | null = null
let markerLayer: L.LayerGroup | null = null
let coverageLayer: L.LayerGroup | null = null

function colorForOrganization(id: number): string {
  const hue = ((id * 137.508) % 360).toFixed(1)
  return `hsl(${hue} 62% 38%)`
}

function escapeHtml(value: string): string {
  return value.replace(/[&<>"']/g, (character) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
  })[character] ?? character)
}

function markerIcon(marker: OrganizationMapMarker): L.DivIcon {
  const color = colorForOrganization(marker.organization_id)
  const iconContent = marker.icon_url
    ? `<img src="${escapeHtml(marker.icon_url)}" alt="">`
    : `<span>${escapeHtml(marker.organization_name.charAt(0).toLocaleUpperCase('ru-RU'))}</span>`

  return L.divIcon({
    className: 'organization-directory-map__leaflet-icon',
    html: `<span class="organization-directory-map__pin" style="--organization-pin-color:${color}"><span class="organization-directory-map__pin-face">${iconContent}</span></span>`,
    iconSize: [40, 48],
    iconAnchor: [20, 46],
    popupAnchor: [0, -42],
  })
}

function popupContent(marker: OrganizationMapMarker): HTMLElement {
  const content = document.createElement('div')
  const organizationLink = document.createElement('a')
  organizationLink.href = `/t/${encodeURIComponent(marker.slug)}/home`
  organizationLink.textContent = marker.organization_name
  content.append(organizationLink)

  const branchName = document.createElement('strong')
  branchName.textContent = marker.location_name
  content.append(branchName)

  if (marker.address) {
    const address = document.createElement('p')
    address.textContent = marker.address
    content.append(address)
  }

  return content
}

function renderMap(mapData: OrganizationMapData): void {
  if (!mapElement.value) return

  map = L.map(mapElement.value, {
    attributionControl: false,
    scrollWheelZoom: true,
  })
  L.control.attribution({ prefix: false }).addTo(map)
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap',
    maxZoom: 19,
  }).addTo(map)
  coverageLayer = L.layerGroup().addTo(map)
  markerLayer = L.layerGroup().addTo(map)
  const bounds = L.latLngBounds([])

  if (mapData.coverage) {
    const center = L.latLng(mapData.coverage.latitude, mapData.coverage.longitude)
    const coverage = L.circle(center, {
      color: '#315f54',
      fillColor: '#75a69a',
      fillOpacity: 0.13,
      weight: 2,
      radius: mapData.coverage.radius_meters,
    }).addTo(coverageLayer)
    bounds.extend(coverage.getBounds())
  }

  for (const marker of mapData.markers) {
    const point = L.latLng(marker.latitude, marker.longitude)
    bounds.extend(point)
    L.marker(point, {
      icon: markerIcon(marker),
      title: `${marker.organization_name} — ${marker.location_name}`,
    })
      .bindPopup(popupContent(marker))
      .addTo(markerLayer)
  }

  if (bounds.isValid()) {
    map.fitBounds(bounds, { padding: [24, 24], maxZoom: 12 })
  } else {
    map.setView([55.7558, 37.6173], 4)
  }
  map.invalidateSize()
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<ApiResponse<OrganizationMapData>>('/directory/map')
    data.value = response.data.data
    renderMap(response.data.data)
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить карту организаций.').message
  } finally {
    loading.value = false
  }
}

onMounted(load)

onBeforeUnmount(() => {
  map?.remove()
  map = null
  markerLayer = null
  coverageLayer = null
})
</script>

<template>
  <section class="organization-directory-map" aria-labelledby="organization-directory-map-title">
    <header class="organization-directory-map__heading">
      <div>
        <p class="eyebrow">НА КАРТЕ</p>
        <h2 id="organization-directory-map-title">Организации и филиалы</h2>
        <p>У филиалов одной организации одинаковый цвет; в кружке показана её иконка.</p>
      </div>
      <span v-if="data" class="organization-directory-map__count">
        {{ data.markers.length }} из {{ data.marker_limit }} точек
      </span>
    </header>

    <p v-if="data?.coverage" class="organization-directory-map__legend">
      <span aria-hidden="true"></span>
      Зона, где находится большинство организаций
    </p>
    <p v-if="error" class="organization-directory-map__error" role="alert">{{ error }}</p>
    <p v-if="loading && !data" class="organization-directory-map__status" role="status">
      Загружаем карту организаций…
    </p>
    <div
      ref="mapElement"
      class="organization-directory-map__canvas"
      role="application"
      aria-label="Карта организаций и их филиалов"
    />

    <p v-if="data?.coverage" class="organization-directory-map__coverage">
      Выделенная зона охватывает {{ data.coverage.percentage }}% организаций с филиалами на карте
      ({{ data.coverage.organizations_in_zone }} из {{ data.coverage.total_organizations }}).
      Сначала показывается по одному филиалу от каждой организации, затем добавляются дополнительные филиалы — всего не более 100 точек.
    </p>
    <p v-else class="organization-directory-map__coverage">
      Пока нет филиалов с указанными координатами.
    </p>
  </section>
</template>

<style scoped>
.organization-directory-map { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); display: grid; gap: .75rem; padding: clamp(1rem, 3vw, 1.5rem); }
.organization-directory-map__heading { align-items: end; display: flex; flex-wrap: wrap; gap: .6rem 1rem; justify-content: space-between; }
.organization-directory-map__heading h2 { color: var(--theme-text); font-size: clamp(1.25rem, 3vw, 1.7rem); margin: 0; }
.organization-directory-map__heading p:not(.eyebrow) { color: var(--theme-muted); line-height: 1.5; margin: .35rem 0 0; }
.eyebrow { color: var(--theme-primary); font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .35rem; }
.organization-directory-map__count { color: var(--theme-muted); font-size: .85rem; white-space: nowrap; }
.organization-directory-map__legend { align-items: center; color: var(--theme-muted); display: flex; font-size: .8rem; gap: .45rem; margin: 0; }
.organization-directory-map__legend span { background: rgb(117 166 154 / .25); border: 1px solid #315f54; border-radius: 50%; display: inline-block; height: .85rem; width: .85rem; }
.organization-directory-map__canvas { background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .75); height: clamp(22rem, 52vw, 36rem); overflow: hidden; width: 100%; }
.organization-directory-map__coverage,.organization-directory-map__status,.organization-directory-map__error { color: var(--theme-muted); font-size: .84rem; line-height: 1.5; margin: 0; }
.organization-directory-map__error { color: #a53d35; }
:global(.organization-directory-map__leaflet-icon) { background: transparent; border: 0; }
:global(.organization-directory-map__pin) { align-items: center; background: var(--organization-pin-color); border: 2px solid #fff; border-radius: 50% 50% 50% 0; box-shadow: 0 2px 6px rgb(0 0 0 / .32); display: flex; height: 38px; justify-content: center; transform: rotate(-45deg); width: 38px; }
:global(.organization-directory-map__pin-face) { align-items: center; background: #fff; border: 1px solid rgb(0 0 0 / .08); border-radius: 50%; color: var(--organization-pin-color); display: flex; font-size: 1rem; font-weight: 800; height: 28px; justify-content: center; overflow: hidden; transform: rotate(45deg); width: 28px; }
:global(.organization-directory-map__pin-face img) { height: 100%; object-fit: cover; width: 100%; }
:global(.organization-directory-map__leaflet-icon.leaflet-div-icon) { background: transparent; border: 0; }
:global(.organization-directory-map .leaflet-popup-content) { display: grid; gap: .25rem; }
:global(.organization-directory-map .leaflet-popup-content a) { color: var(--theme-primary); font-weight: 750; }
:global(.organization-directory-map .leaflet-popup-content p) { color: var(--theme-muted); margin: 0; }
@media (max-width: 600px) {
  .organization-directory-map__canvas { height: 24rem; }
}
</style>
