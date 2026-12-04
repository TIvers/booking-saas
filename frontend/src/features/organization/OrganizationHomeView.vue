<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { api, getApiProblem } from '@/api/client'
import type {
  ApiResponse,
  OrganizationLocation,
  OrganizationPageButtonDestination,
  OrganizationPageContent,
} from '@/api/types'
import { useTenantStore } from '@/stores/tenant'
import OrganizationBranchMap from '@/features/organization/OrganizationBranchMap.vue'
import { organizationHoursLines } from '@/features/organization/organizationHours'

const tenant = useTenantStore()
const page = ref<OrganizationPageContent | null>(null)
const loading = ref(true)
const error = ref('')
const failedImages = ref<string[]>([])
const locations = ref<OrganizationLocation[]>([])
const activeVariant = ref<'desktop' | 'mobile' | 'telegram'>('desktop')

function updateActiveVariant(): void {
  if (window.Telegram?.WebApp?.initData) {
    activeVariant.value = 'telegram'
  } else {
    activeVariant.value = window.matchMedia('(max-width: 700px)').matches ? 'mobile' : 'desktop'
  }
}

const activeBlocks = computed(() =>
  page.value?.layouts?.[activeVariant.value] ?? page.value?.blocks ?? [],
)

function imageSource(imageId: string): string {
  const slug = encodeURIComponent(tenant.slug ?? '')
  return `/api/v1/organization-page/images/${encodeURIComponent(imageId)}?tenant=${slug}`
}

function organizationPagePosition(position: string | null | undefined, index: number): string[] {
  const classes = [`organization-home__block--${position ?? 'full'}`]
  if (position === 'full') return classes

  const block = activeBlocks.value[index]
  if (!block) return classes

  const rowBlocks = activeBlocks.value.filter((candidate) => candidate.row_id === block.row_id)
  const firstRowIndex = activeBlocks.value.findIndex((candidate) => candidate.row_id === block.row_id)
  const isPairedRow = rowBlocks.length === 2
    && activeBlocks.value[firstRowIndex + 1]?.row_id === block.row_id
    && rowBlocks.some((candidate) => candidate.position !== block.position && candidate.position !== 'full')
  if (isPairedRow) return classes

  const previousFullBlock = activeBlocks.value
    .slice(0, index)
    .map((candidate, candidateIndex) => ({ candidate, candidateIndex }))
    .filter(({ candidate }) => candidate.position === 'full')
    .pop()?.candidateIndex ?? -1
  const hasPreviousSameSideBlock = activeBlocks.value
    .slice(previousFullBlock + 1, index)
    .some((candidate) => candidate.position === position)

  if (!hasPreviousSameSideBlock) classes.push('organization-home__block--row-start')
  return classes
}

function locationsForMap(locationIds: number[] | null | undefined): OrganizationLocation[] {
  const activeLocations = locations.value.filter((location) => location.is_active)
  if (locationIds == null) return activeLocations

  return activeLocations.filter((location) => locationIds.includes(location.id))
}

function locationsForHours(locationIds: number[] | null | undefined): OrganizationLocation[] {
  const activeLocations = locations.value.filter((location) => location.is_active)
  if (locationIds == null) return activeLocations

  return activeLocations.filter((location) => locationIds.includes(location.id))
}

async function loadPage(): Promise<void> {
  if (!tenant.slug) return
  loading.value = true
  error.value = ''
  page.value = null
  failedImages.value = []

  try {
    const [pageResponse, locationsResponse] = await Promise.all([
      api.get<ApiResponse<OrganizationPageContent>>('/organization-page'),
      api.get<ApiResponse<OrganizationLocation[]>>('/locations'),
    ])
    page.value = pageResponse.data.data
    locations.value = locationsResponse.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить страницу организации.').message
  } finally {
    loading.value = false
  }
}

function handleImageError(imageId: string): void {
  failedImages.value = [...failedImages.value, imageId]
}

function buttonLocation(destination: OrganizationPageButtonDestination | null | undefined): RouteLocationRaw {
  const params = { tenantSlug: tenant.slug ?? '' }

  if (destination === 'home') return { name: 'organization-home', params }
  if (destination === 'reviews') return { name: 'organization-reviews', params }

  return { name: 'booking', params }
}

onMounted(() => {
  updateActiveVariant()
  window.addEventListener('resize', updateActiveVariant)
})

watch(
  () => tenant.slug,
  async () => {
    await loadPage()
    if (page.value) document.documentElement.dataset.siteTheme = page.value.theme
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  window.removeEventListener('resize', updateActiveVariant)
  if (tenant.slug) document.documentElement.dataset.siteTheme = 'standard'
})
</script>

<template>
  <section class="organization-home">
    <div v-if="loading" class="organization-home__state" role="status">Загружаем страницу организации…</div>
    <div v-else-if="error" class="organization-home__state organization-home__state--error" role="alert">
      {{ error }}
      <button type="button" @click="loadPage">Повторить</button>
    </div>
    <template v-else-if="page">
      <header class="organization-home__nav">
        <RouterLink
          class="organization-home__brand"
          :to="{ name: 'organization-home', params: { tenantSlug: tenant.slug ?? '' } }"
        >
          {{ tenant.tenant?.name ?? 'Организация' }}
        </RouterLink>
        <RouterLink
          class="organization-home__nav-action"
          :to="{ name: 'booking', params: { tenantSlug: tenant.slug ?? '' } }"
        >
          Записаться <span aria-hidden="true">→</span>
        </RouterLink>
      </header>

      <div class="organization-home__content">
        <template v-for="(block, index) in activeBlocks" :key="block.id">
          <section
            v-if="block.type === 'heading'"
            class="organization-home__hero"
            :class="[`organization-home__align--${block.align ?? 'left'}`, organizationPagePosition(block.position, index)]"
          >
            <p class="organization-home__eyebrow">{{ tenant.tenant?.name }}</p>
            <h1>{{ block.title || 'Заголовок страницы' }}</h1>
            <p v-if="block.body" class="organization-home__lead">{{ block.body }}</p>
          </section>

          <section
            v-else-if="block.type === 'text'"
            class="organization-home__text"
            :class="[`organization-home__align--${block.align ?? 'left'}`, organizationPagePosition(block.position, index)]"
          >
            <h2 v-if="block.title">{{ block.title }}</h2>
            <p>{{ block.body }}</p>
          </section>

          <figure v-else-if="block.type === 'image'" class="organization-home__image" :class="organizationPagePosition(block.position, index)">
            <img
              v-if="(block.image_id || block.url) && !failedImages.includes(block.image_id ?? block.url ?? '')"
              :src="block.image_id ? imageSource(block.image_id) : (block.url ?? '')"
              :alt="block.title || tenant.tenant?.name || 'Изображение организации'"
              loading="lazy"
              @error="handleImageError(block.image_id ?? block.url ?? '')"
            />
            <figcaption v-if="block.title">{{ block.title }}</figcaption>
          </figure>

          <div v-else-if="block.type === 'button'" class="organization-home__button-row" :class="organizationPagePosition(block.position, index)">
            <RouterLink
              class="organization-home__cta"
              :to="buttonLocation(block.destination)"
            >
              {{ block.label || 'Записаться' }}
            </RouterLink>
          </div>

          <section v-else-if="block.type === 'services'" class="organization-home__services" :class="organizationPagePosition(block.position, index)">
            <h2>{{ block.title || 'Наши услуги' }}</h2>
            <p>{{ block.body || 'Посмотрите услуги и выберите удобное время для записи.' }}</p>
            <RouterLink
              class="organization-home__cta"
              :to="{ name: 'booking', params: { tenantSlug: tenant.slug ?? '' } }"
            >
              Посмотреть услуги
            </RouterLink>
          </section>

          <section v-else-if="block.type === 'contacts'" class="organization-home__contacts" :class="organizationPagePosition(block.position, index)">
            <h2>{{ block.title || 'Контакты' }}</h2>
            <a v-if="block.phone" :href="`tel:${block.phone}`">{{ block.phone }}</a>
            <a v-if="block.email" :href="`mailto:${block.email}`">{{ block.email }}</a>
            <p v-if="block.address">{{ block.address }}</p>
          </section>

          <section v-else-if="block.type === 'hours'" class="organization-home__hours" :class="organizationPagePosition(block.position, index)">
            <h2>{{ block.title || 'Часы работы' }}</h2>
            <p v-if="(block.hours_mode ?? 'manual') === 'manual'">{{ block.body }}</p>
            <template v-else>
              <div v-for="location in locationsForHours(block.location_ids)" :key="location.id" class="organization-home__hours-location">
                <h3>{{ location.name }}</h3>
                <p
                  v-for="line in organizationHoursLines(location, block.hours_mode === 'today_tomorrow' ? 'today_tomorrow' : 'weekdays_weekends')"
                  :key="line"
                >
                  {{ line }}
                </p>
              </div>
              <p v-if="!locationsForHours(block.location_ids).length">График филиалов пока не настроен.</p>
            </template>
          </section>

          <section v-else-if="block.type === 'map'" class="organization-home__map" :class="organizationPagePosition(block.position, index)">
            <h2>{{ block.title || 'Как нас найти' }}</h2>
            <OrganizationBranchMap :locations="locationsForMap(block.location_ids)" />
          </section>

          <section v-else-if="block.type === 'gallery'" class="organization-home__gallery" :class="organizationPagePosition(block.position, index)">
            <h2 v-if="block.title">{{ block.title }}</h2>
            <div class="organization-home__gallery-grid">
              <template v-for="imageId in block.image_ids ?? []" :key="imageId">
                <img
                  v-if="!failedImages.includes(imageId)"
                  :src="imageSource(imageId)"
                  alt="Фото организации"
                  loading="lazy"
                  @error="handleImageError(imageId)"
                />
              </template>
            </div>
          </section>

          <hr v-else-if="block.type === 'divider'" class="organization-home__divider" :class="organizationPagePosition(block.position, index)" />
        </template>
        <p v-if="!activeBlocks.length" class="organization-home__state">
          Страница пока не заполнена. Организация скоро добавит сюда информацию.
        </p>
      </div>
      <footer class="organization-home__footer">
        <span>{{ tenant.tenant?.name }}</span>
        <RouterLink
          :to="{ name: 'organization-reviews', params: { tenantSlug: tenant.slug ?? '' } }"
        >
          Отзывы об организации
        </RouterLink>
      </footer>
    </template>
  </section>
</template>

<style scoped>
.organization-home { --org-page: var(--theme-page); --org-surface: var(--theme-surface); --org-text: var(--theme-text); --org-muted: var(--theme-muted); --org-primary: var(--theme-primary); --org-accent: var(--theme-accent); --org-border: var(--theme-border); --org-radius: var(--theme-radius); --org-shadow: var(--theme-shadow); color: var(--org-text); margin: 0 auto; max-width: 76rem; }
.organization-home__state { background: var(--org-surface); border: 1px solid var(--org-border); border-radius: var(--org-radius); color: var(--org-muted); margin: 0; padding: 1rem; }
.organization-home__state--error { color: #8b3024; }
.organization-home__state button { background: transparent; border: 0; color: inherit; cursor: pointer; font: inherit; margin-inline-start: .5rem; text-decoration: underline; }
.organization-home__nav { align-items: center; background: var(--org-surface); border: 1px solid var(--org-border); border-radius: var(--org-radius); box-shadow: var(--org-shadow); display: flex; justify-content: space-between; margin-bottom: 1rem; padding: .85rem 1.2rem; }
.organization-home__brand { color: var(--org-text); font-family: var(--theme-heading-font); font-size: 1rem; font-weight: 800; text-decoration: none; }
.organization-home__nav-action { color: var(--org-primary); font-weight: 750; text-decoration: none; }
.organization-home__content { display: flow-root; }
.organization-home__block--full { clear: both; margin-bottom: 1rem; width: 100%; }
.organization-home__block--left { clear: left; float: left; margin-bottom: 1rem; width: calc(50% - .5rem); }
.organization-home__block--right { clear: right; float: right; margin-bottom: 1rem; width: calc(50% - .5rem); }
.organization-home__block--row-start { clear: both; }
.organization-home__hero,.organization-home__text,.organization-home__services { background: var(--org-surface); border: 1px solid var(--org-border); border-radius: var(--org-radius); box-shadow: var(--org-shadow); padding: clamp(1.3rem, 5vw, 3rem); }
.organization-home__hero { background: linear-gradient(130deg, var(--org-surface), var(--theme-surface-strong)); min-height: 17rem; }
.organization-home__eyebrow { color: var(--org-primary); font-size: .7rem; font-weight: 800; letter-spacing: .14em; margin: 0 0 .6rem; text-transform: uppercase; }
.organization-home__hero h1 { color: var(--org-text); font-family: var(--theme-heading-font); font-size: clamp(2rem, 6vw, 4rem); line-height: 1.02; margin: 0; max-width: 52rem; }
.organization-home__lead,.organization-home__text p,.organization-home__services p { color: var(--org-muted); font-size: 1rem; line-height: 1.65; margin: .8rem 0 0; max-width: 46rem; white-space: pre-wrap; }
.organization-home__cta { background: var(--org-primary); border: 1px solid var(--org-primary); border-radius: calc(var(--org-radius) * .6); color: var(--org-page); display: inline-flex; font-weight: 750; margin-top: 1.1rem; padding: .8rem 1.1rem; text-decoration: none; }
.organization-home__text h2,.organization-home__services h2 { color: var(--org-text); font-family: var(--theme-heading-font); font-size: clamp(1.3rem, 3vw, 2rem); margin: 0; }
.organization-home__image { background: var(--org-surface); border: 1px solid var(--org-border); border-radius: var(--org-radius); box-shadow: var(--org-shadow); margin: 0 0 1rem; overflow: hidden; }
.organization-home__image img { display: block; max-height: 40rem; object-fit: cover; width: 100%; }
.organization-home__image figcaption { color: var(--org-muted); padding: .7rem 1rem; }
.organization-home__button-row { text-align: center; }
.organization-home__divider { border: 0; border-top: 1px solid var(--org-border); margin: .7rem 0; width: 100%; }
.organization-home__contacts,.organization-home__hours,.organization-home__map { align-content: start; background: var(--org-surface); border: 1px solid var(--org-border); border-radius: var(--org-radius); box-shadow: var(--org-shadow); display: grid; gap: .55rem; padding: clamp(1rem, 3vw, 1.7rem); }
.organization-home__contacts h2,.organization-home__hours h2,.organization-home__map h2,.organization-home__gallery h2 { color: var(--org-text); font-family: var(--theme-heading-font); font-size: 1.2rem; margin: 0; }
.organization-home__contacts a,.organization-home__map a { color: var(--org-primary); overflow-wrap: anywhere; }
.organization-home__contacts p,.organization-home__hours p,.organization-home__map p { color: var(--org-muted); line-height: 1.6; margin: 0; white-space: pre-wrap; }
.organization-home__hours-location { display: grid; gap: .35rem; }
.organization-home__hours-location h3 { color: var(--org-text); font-size: .9rem; margin: 0; }
.organization-home__gallery { display: grid; gap: .7rem; }
.organization-home__gallery-grid { display: grid; gap: .7rem; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); }
.organization-home__gallery-grid img { aspect-ratio: 4 / 3; border: 1px solid var(--org-border); border-radius: var(--org-radius); display: block; object-fit: cover; width: 100%; }
.organization-home__align--center { text-align: center; }
.organization-home__align--center h1,.organization-home__align--center p { margin-left: auto; margin-right: auto; }
.organization-home__footer { align-items: center; background: var(--theme-surface-strong); border-top: 1px solid var(--org-border); color: var(--org-muted); display: flex; flex-wrap: wrap; gap: .7rem 1rem; justify-content: space-between; margin-top: 1.5rem; padding: 1rem .25rem; }
.organization-home__footer a { color: var(--org-primary); }

:global(:root[data-site-theme="brutal"]) .organization-home__nav,
:global(:root[data-site-theme="brutal"]) .organization-home__hero,
:global(:root[data-site-theme="brutal"]) .organization-home__text,
:global(:root[data-site-theme="brutal"]) .organization-home__services,
:global(:root[data-site-theme="brutal"]) .organization-home__image,
:global(:root[data-site-theme="brutal"]) .organization-home__contacts,
:global(:root[data-site-theme="brutal"]) .organization-home__hours,
:global(:root[data-site-theme="brutal"]) .organization-home__map,
:global(:root[data-site-theme="brutal"]) .organization-home__gallery-grid img {
  border: 3px solid var(--org-border);
  border-radius: 0;
  box-shadow: 8px 8px 0 var(--org-border);
}
:global(:root[data-site-theme="brutal"]) .organization-home__hero { background: var(--org-accent); }
:global(:root[data-site-theme="brutal"]) .organization-home__cta { border: 2px solid var(--org-border); border-radius: 0; box-shadow: 4px 4px 0 var(--org-border); color: var(--org-text); text-transform: uppercase; }
:global(:root[data-site-theme="editorial"]) .organization-home__hero h1 { font-style: italic; font-weight: 500; }
:global(:root[data-site-theme="dark-bento"]) .organization-home__hero,
:global(:root[data-site-theme="dark-bento"]) .organization-home__text,
:global(:root[data-site-theme="dark-bento"]) .organization-home__services { background: var(--org-surface-strong); }
:global(:root[data-site-theme="friendly"]) .organization-home__hero { border-radius: 2rem; }

@media (max-width: 600px) {
  .organization-home__nav { padding-inline: .8rem; }
}
@media (max-width: 700px) {
  .organization-home__block--left,.organization-home__block--right { clear: none; float: none; width: 100%; }
}
</style>
