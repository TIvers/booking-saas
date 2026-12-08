<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiErrorCode, ApiResponse } from '@/api/types'

const codes = ref<ApiErrorCode[]>([])
const query = ref('')
const loading = ref(false)
const error = ref('')

const filteredCodes = computed(() => {
  const search = query.value.trim().toLocaleLowerCase('ru')
  if (!search) return codes.value

  return codes.value.filter((entry) =>
    `${entry.code} ${entry.title} ${entry.description} ${(entry.source_codes ?? []).join(' ')}`
      .toLocaleLowerCase('ru')
      .includes(search),
  )
})

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<ApiResponse<ApiErrorCode[]>>('/platform/error-codes')
    codes.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить справочник кодов ошибок.').message
  } finally {
    loading.value = false
  }
}

function statusLabel(entry: ApiErrorCode): string {
  if (entry.http_statuses.length) {
    return entry.http_statuses.map((status) => `HTTP ${status}`).join(', ')
  }
  if (entry.code === 'API-HTTP-4XX') return 'Остальные HTTP 4xx'
  if (entry.code === 'API-HTTP-5XX') return 'Остальные HTTP 5xx'
  return 'Клиентское приложение'
}

onMounted(load)
</script>

<template>
  <section class="error-catalog">
    <header class="page-heading">
      <div>
        <h2>Справочник кодов ошибок</h2>
        <p>Передайте код из сообщения пользователю в поддержку, чтобы быстрее найти причину.</p>
      </div>
      <button type="button" class="refresh-button" :disabled="loading" @click="load">
        {{ loading ? 'Загрузка…' : 'Обновить' }}
      </button>
    </header>

    <p v-if="error" class="error-message" role="alert">{{ error }}</p>
    <label class="search-field">
      <span>Поиск по коду или описанию</span>
      <input v-model="query" type="search" placeholder="Например, API-VAL-001" />
    </label>

    <div v-if="loading && !codes.length" class="empty-state" role="status">Загружаем справочник…</div>
    <div v-else-if="!filteredCodes.length" class="empty-state">
      {{ codes.length ? 'По запросу ничего не найдено.' : 'Список кодов пока пуст.' }}
    </div>
    <div v-else class="code-list">
      <article v-for="entry in filteredCodes" :key="entry.code" class="code-card">
        <div class="code-card__heading">
          <code>{{ entry.code }}</code>
          <span>{{ statusLabel(entry) }}</span>
        </div>
        <h3>{{ entry.title }}</h3>
        <p>{{ entry.description }}</p>
        <p v-if="entry.source_codes?.length" class="source-codes">
          Внутренние коды: {{ entry.source_codes.join(', ') }}
        </p>
      </article>
    </div>
  </section>
</template>

<style scoped>
.error-catalog { display: grid; gap: 1rem; }
.page-heading { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.page-heading h2 { color: #1b3026; margin: 0; }
.page-heading p { color: #66776c; margin: .35rem 0 0; }
.refresh-button { background: #fff; border: 1px solid #d5dfd7; border-radius: .6rem; color: #204c43; cursor: pointer; font: inherit; font-weight: 650; padding: .6rem .8rem; }
.refresh-button:disabled { cursor: wait; opacity: .6; }
.search-field { display: grid; gap: .35rem; max-width: 32rem; }
.search-field span { color: #52665b; font-size: .85rem; font-weight: 650; }
.search-field input { border: 1px solid #d5dfd7; border-radius: .6rem; font: inherit; padding: .7rem .8rem; }
.code-list { display: grid; gap: .7rem; }
.code-card,.empty-state { background: #fff; border: 1px solid #e4ebe5; border-radius: .8rem; padding: 1rem; }
.code-card__heading { align-items: center; display: flex; flex-wrap: wrap; gap: .6rem; justify-content: space-between; }
.code-card code { background: #e8eee9; border-radius: .35rem; color: #204c43; font-size: .9rem; font-weight: 800; padding: .25rem .45rem; }
.code-card__heading span { color: #66776c; font-size: .8rem; }
.code-card h3 { color: #263d31; font-size: 1rem; margin: .65rem 0 .25rem; }
.code-card p,.empty-state { color: #66776c; line-height: 1.5; margin: 0; }
.code-card .source-codes { font-size: .78rem; margin-top: .5rem; }
.error-message { color: #9c3d32; margin: 0; }
</style>
