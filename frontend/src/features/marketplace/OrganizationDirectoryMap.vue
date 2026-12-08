<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, OrganizationMapData, OrganizationMapMarker } from '@/api/types'
import { useAuthStore } from '@/stores/auth'

const data = ref<OrganizationMapData | null>(null)
const loading = ref(true)
const error = ref('')
const mapElement = ref<HTMLDivElement | null>(null)
const router = useRouter()
const auth = useAuthStore()
const profileLocation = computed(() => {
  const latitude = auth.user?.home_latitude
  const longitude = auth.user?.home_longitude

  if (
    typeof latitude !== 'number'
    || typeof longitude !== 'number'
    || !Number.isFinite(latitude)
    || !Number.isFinite(longitude)
    || latitude < -90
    || latitude > 90
    || longitude < -180
    || longitude > 180
  ) {
    return null
  }

  return { latitude, longitude }
})
let map: L.Map | null = null
let markerLayer: L.LayerGroup | null = null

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

function renderMap(mapData: OrganizationMapData): void {
  if (!mapElement.value) return

  const isInitialRender = map === null
  if (isInitialRender) {
    map = L.map(mapElement.value, {
      attributionControl: false,
      scrollWheelZoom: true,
    }).setView([55.7558, 37.6173], 9)
    L.control.attribution({ prefix: false }).addTo(map)
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap',
      maxZoom: 19,
    }).addTo(map)
    markerLayer = L.layerGroup().addTo(map)
  }

  if (!map || !markerLayer) return

  markerLayer.clearLayers()
  const bounds = L.latLngBounds([])

  for (const marker of mapData.markers) {
    const point = L.latLng(marker.latitude, marker.longitude)
    bounds.extend(point)
    const branchMarker = L.marker(point, {
      icon: markerIcon(marker),
      title: `${marker.organization_name} — ${marker.location_name}`,
    })
      .addTo(markerLayer)
    const popup = document.createElement('div')
    const organizationName = document.createElement('strong')
    organizationName.textContent = marker.organization_name
    popup.append(organizationName)

    const branchName = document.createElement('div')
    branchName.textContent = marker.location_name
    popup.append(branchName)

    const description = document.createElement('p')
    description.textContent = marker.description || 'Услуги и онлайн-запись'
    popup.append(description)

    const organizationRoute = {
      name: 'organization-home',
      params: { tenantSlug: marker.slug },
    }
    const organizationLink = document.createElement('a')
    organizationLink.href = router.resolve(organizationRoute).href
    organizationLink.textContent = 'Перейти в организацию'
    organizationLink.addEventListener('click', (event) => {
      if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
      event.preventDefault()
      void router.push(organizationRoute)
    })
    popup.append(organizationLink)

    branchMarker.bindPopup(popup)
  }

  if (profileLocation.value) {
    const userPoint = L.latLng(profileLocation.value.latitude, profileLocation.value.longitude)
    L.circleMarker(userPoint, {
      color: '#ffffff',
      fillColor: '#315bdb',
      fillOpacity: 1,
      radius: 8,
      weight: 3,
    })
      .bindPopup('Ваше местоположение из профиля')
      .addTo(markerLayer)

    if (isInitialRender) {
      if (bounds.isValid()) {
        map.fitBounds(bounds, { padding: [24, 24], maxZoom: 9 })
      } else {
        map.setView([55.7558, 37.6173], 9)
      }
    }

    map.setView(userPoint, map.getZoom())
  } else if (bounds.isValid()) {
    map.fitBounds(bounds, { padding: [24, 24], maxZoom: 9 })
  } else {
    map.setView([55.7558, 37.6173], 9)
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

watch(profileLocation, () => {
  if (data.value) renderMap(data.value)
})

onMounted(load)

onBeforeUnmount(() => {
  map?.remove()
  map = null
  markerLayer = null
})
</script>

<template>
  <section id="organizations-map" class="organization-directory-map" aria-labelledby="organization-directory-map-title">
    <header class="organization-directory-map__heading">
      <div>
        <p class="eyebrow">НА КАРТЕ</p>
        <h2 id="organization-directory-map-title">Организации и филиалы</h2>
        <p>У филиалов одной организации одинаковый цвет; в кружке показана её иконка.</p>
        <p v-if="profileLocation" class="organization-directory-map__user-location">
          Синяя точка показывает местоположение из вашего профиля.
        </p>
      </div>
      <span v-if="data" class="organization-directory-map__count">
        {{ data.markers.length }} из {{ data.marker_limit }} точек
      </span>
    </header>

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

    <p class="organization-directory-map__coverage">
      Организации, доступные на сайте на карте. Можете выбрать нужную вам организацию, которая близко к вам.
    </p>
  </section>
</template>

<style scoped>
.organization-directory-map { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); display: grid; gap: .75rem; padding: clamp(1rem, 3vw, 1.5rem); }
.organization-directory-map__heading { align-items: end; display: flex; flex-wrap: wrap; gap: .6rem 1rem; justify-content: space-between; }
.organization-directory-map__heading h2 { color: var(--theme-text); font-size: clamp(1.25rem, 3vw, 1.7rem); margin: 0; }
.organization-directory-map__heading p:not(.eyebrow) { color: var(--theme-muted); line-height: 1.5; margin: .35rem 0 0; }
.organization-directory-map__user-location { color: #315bdb !important; }
.eyebrow { color: var(--theme-primary); font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .35rem; }
.organization-directory-map__count { color: var(--theme-muted); font-size: .85rem; white-space: nowrap; }
.organization-directory-map__canvas { background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * .75); height: clamp(22rem, 52vw, 36rem); overflow: hidden; width: 100%; }
.organization-directory-map__coverage,.organization-directory-map__status,.organization-directory-map__error { color: var(--theme-muted); font-size: .84rem; line-height: 1.5; margin: 0; }
.organization-directory-map__error { color: #a53d35; }
:global(.organization-directory-map__leaflet-icon) { background: transparent; border: 0; }
:global(.organization-directory-map__pin) { align-items: center; background: var(--organization-pin-color); border: 2px solid #fff; border-radius: 50% 50% 50% 0; box-shadow: 0 2px 6px rgb(0 0 0 / .32); display: flex; height: 38px; justify-content: center; transform: rotate(-45deg); width: 38px; }
:global(.organization-directory-map__pin-face) { align-items: center; background: #fff; border: 1px solid rgb(0 0 0 / .08); border-radius: 50%; color: var(--organization-pin-color); display: flex; font-size: 1rem; font-weight: 800; height: 28px; justify-content: center; overflow: hidden; transform: rotate(45deg); width: 28px; }
:global(.organization-directory-map__pin-face img) { height: 100%; object-fit: cover; width: 100%; }
:global(.organization-directory-map__leaflet-icon.leaflet-div-icon) { background: transparent; border: 0; }
@media (max-width: 600px) {
  .organization-directory-map__canvas { height: 24rem; }
}
</style>
