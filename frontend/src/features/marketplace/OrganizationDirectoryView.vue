<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, DirectoryTagCategory, MarketplaceOrganization } from '@/api/types'
import OrganizationDirectoryCard from '@/features/marketplace/OrganizationDirectoryCard.vue'

const organizations = ref<MarketplaceOrganization[]>([])
const filterOptions = ref<Record<string, DirectoryTagCategory>>({})
const selectedFilters = reactive<Record<string, string[]>>({})
const loading = ref(true)
const filtering = ref(false)
const error = ref('')
const hasLoaded = ref(false)

async function loadOrganizations(): Promise<void> {
  filtering.value = hasLoaded.value
  loading.value = !hasLoaded.value
  error.value = ''

  const filters = Object.fromEntries(
    Object.entries(selectedFilters).filter(([, values]) => values.length > 0),
  )

  try {
    const response = await api.get<ApiResponse<MarketplaceOrganization[]>>('/directory', {
      params: Object.keys(filters).length ? { filters } : undefined,
    })
    organizations.value = response.data.data
    hasLoaded.value = true
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить организации.').message
  } finally {
    loading.value = false
    filtering.value = false
  }
}

function resetFilters(): void {
  for (const key of Object.keys(selectedFilters)) selectedFilters[key] = []
  void loadOrganizations()
}

async function loadFilterOptions(): Promise<boolean> {
  try {
    const response = await api.get<ApiResponse<Record<string, DirectoryTagCategory>>>(
      '/directory/filter-options',
    )
    filterOptions.value = response.data.data
    for (const key of Object.keys(response.data.data)) selectedFilters[key] = []
    return true
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить фильтры каталога.').message
    return false
  }
}

onMounted(async () => {
  if (await loadFilterOptions()) await loadOrganizations()
})
</script>

<template>
  <main class="directory-page">
    <header class="directory-hero">
      <div>
        <p class="eyebrow">КАТАЛОГ BOOKING SAAS</p>
        <h1>Организации на платформе</h1>
        <p>Подберите организацию по типу и формату услуг или по аудитории.</p>
      </div>
      <RouterLink class="directory-hero__map-link" :to="{ name: 'home', hash: '#organizations-map' }">
        Смотреть на карте
      </RouterLink>
    </header>

    <form class="directory-filters" @submit.prevent="loadOrganizations">
      <div class="directory-filters__heading">
        <div>
          <p class="eyebrow">ПОИСК</p>
          <h2>Фильтры</h2>
        </div>
        <BaseButton type="button" variant="ghost" :disabled="filtering" @click="resetFilters">
          Сбросить
        </BaseButton>
      </div>
      <fieldset v-for="(category, key) in filterOptions" :key="key" class="filter-group">
        <legend>{{ category.label }}</legend>
        <label v-for="(label, value) in category.options" :key="value" class="filter-option">
          <input v-model="selectedFilters[key]" type="checkbox" :value="value">
          <span>{{ label }}</span>
        </label>
      </fieldset>
      <BaseButton type="submit" :loading="filtering">Показать организации</BaseButton>
    </form>

    <section class="directory-results" aria-labelledby="directory-results-title">
      <div class="directory-results__heading">
        <h2 id="directory-results-title">Найдено: {{ organizations.length }}</h2>
        <RouterLink :to="{ name: 'home', hash: '#organizations-map' }">К карте организаций</RouterLink>
      </div>
      <p v-if="error" class="directory-state directory-state--error" role="alert">{{ error }}</p>
      <p v-else-if="loading && !hasLoaded" class="directory-state" role="status">Загружаем организации…</p>
      <p v-else-if="!organizations.length" class="directory-state">По выбранным фильтрам организаций не найдено.</p>
      <div v-else class="directory-grid">
        <OrganizationDirectoryCard
          v-for="organization in organizations"
          :key="organization.id"
          :organization="organization"
          :tag-options="filterOptions"
        />
      </div>
    </section>
  </main>
</template>

<style scoped>
.directory-page { display: grid; gap: 1.4rem; margin: 0 auto; max-width: 76rem; }
.directory-hero { align-items: end; background: linear-gradient(125deg,var(--theme-surface-strong),var(--theme-surface) 70%); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * 1.4); display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; padding: clamp(1.2rem,4vw,2.4rem); }
.eyebrow { color: var(--theme-primary); font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .45rem; }
.directory-hero h1 { color: var(--theme-text); font-size: clamp(1.9rem,5vw,3rem); letter-spacing: -.04em; margin: 0; }
.directory-hero p:not(.eyebrow) { color: var(--theme-muted); line-height: 1.5; margin: .55rem 0 0; }
.directory-hero__map-link { background: var(--theme-primary); border-radius: var(--theme-radius); color: var(--theme-page); font-weight: 750; padding: .75rem 1rem; text-decoration: none; }
.directory-filters { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); display: grid; gap: 1rem; padding: 1rem; }
.directory-filters__heading,.directory-results__heading { align-items: center; display: flex; flex-wrap: wrap; gap: .6rem 1rem; justify-content: space-between; }
.directory-filters__heading h2,.directory-results__heading h2 { color: var(--theme-text); font-size: 1.2rem; margin: 0; }
.directory-filters__heading .eyebrow { margin-bottom: .25rem; }
.filter-group { border: 0; border-top: 1px solid var(--theme-border); display: flex; flex-wrap: wrap; gap: .6rem; margin: 0; padding: .8rem 0 0; }
.filter-group legend { color: var(--theme-text); font-size: .88rem; font-weight: 750; padding: 0 .5rem 0 0; }
.filter-option { align-items: center; background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: 999px; color: var(--theme-muted); cursor: pointer; display: inline-flex; font-size: .82rem; gap: .4rem; padding: .4rem .65rem; }
.filter-option input { accent-color: var(--theme-primary); margin: 0; }
.directory-results { display: grid; gap: 1rem; }
.directory-results__heading a { color: var(--theme-primary); font-size: .86rem; }
.directory-grid { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit,minmax(min(100%,21rem),1fr)); }
.directory-state { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); color: var(--theme-muted); margin: 0; padding: 1rem; }
.directory-state--error { color: #a53d35; }
@media (max-width: 600px) { .directory-hero__map-link { text-align: center; width: 100%; } }
</style>
