<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, PublicNewsArticle } from '@/api/types'

const articles = ref<PublicNewsArticle[]>([])
const loading = ref(true)
const error = ref('')

const groupedArticles = computed(() => {
  const groups = new Map<string, { label: string; articles: PublicNewsArticle[] }>()
  for (const article of articles.value) {
    const date = article.published_at ? new Date(article.published_at) : new Date(article.created_at ?? '')
    const key = Number.isNaN(date.getTime()) ? 'unknown' : `${date.getFullYear()}-${date.getMonth()}`
    const label = Number.isNaN(date.getTime())
      ? 'Без даты'
      : date.toLocaleDateString('ru-RU', { month: 'long', year: 'numeric' })
    const group = groups.get(key) ?? { label, articles: [] }
    group.articles.push(article)
    groups.set(key, group)
  }
  return [...groups.values()]
})

function formatDate(value: string | null): string {
  if (!value) return ''
  return new Date(value).toLocaleDateString('ru-RU', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  })
}

function excerpt(body: string): string {
  const compact = body.trim()
  return compact.length > 280 ? `${compact.slice(0, 280).trimEnd()}…` : compact
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<PublicNewsArticle[]>>('/news')
    articles.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить новости.').message
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <main class="news-page">
    <header class="news-page__hero">
      <p class="eyebrow">BOOKING SAAS</p>
      <h1>Новости платформы</h1>
      <p>Обновления, новые возможности и важные объявления.</p>
    </header>

    <p v-if="error" class="news-state news-state--error" role="alert">{{ error }}</p>
    <p v-else-if="loading" class="news-state" role="status">Загружаем новости…</p>
    <p v-else-if="!articles.length" class="news-state">Пока новостей нет.</p>

    <div v-else class="news-timeline">
      <section v-for="group in groupedArticles" :key="group.label" class="news-month">
        <h2 class="news-month__title"><span>{{ group.label }}</span></h2>
        <article v-for="article in group.articles" :key="article.id" class="news-entry">
          <RouterLink class="news-entry__image" :to="{ name: 'news-article', params: { articleId: article.id } }" aria-label="Читать новость">
            <span>BOOKING<br>SAAS</span>
          </RouterLink>
          <div class="news-entry__content">
            <time>{{ formatDate(article.published_at) }}</time>
            <h3>
              <RouterLink :to="{ name: 'news-article', params: { articleId: article.id } }">
                {{ article.title }}
              </RouterLink>
            </h3>
            <p>{{ excerpt(article.body) }}</p>
            <RouterLink class="news-entry__more" :to="{ name: 'news-article', params: { articleId: article.id } }">
              Читать новость <span aria-hidden="true">→</span>
            </RouterLink>
          </div>
        </article>
      </section>
    </div>
  </main>
</template>

<style scoped>
.news-page { display: grid; gap: 1.5rem; margin: 0 auto; max-width: 76rem; }
.news-page__hero { background: linear-gradient(125deg,var(--theme-surface-strong),var(--theme-surface) 70%); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * 1.4); padding: clamp(1.25rem,4vw,2.5rem); }
.eyebrow { color: var(--theme-primary); font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .45rem; }
.news-page__hero h1 { color: var(--theme-text); font-size: clamp(1.9rem,5vw,3rem); margin: 0; }
.news-page__hero p:not(.eyebrow) { color: var(--theme-muted); margin: .6rem 0 0; }
.news-timeline { display: grid; gap: .8rem; }
.news-month { background: var(--theme-surface); padding: 1.1rem; }
.news-month__title { align-items: center; color: var(--theme-text); display: flex; font-size: 1rem; font-weight: 650; gap: .8rem; margin: 0 0 1rem; text-transform: uppercase; }
.news-month__title::after { background: var(--theme-border); content: ''; flex: 1; height: 1px; }
.news-entry { background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: .35rem; display: grid; gap: 1rem; grid-template-columns: 11rem minmax(0,1fr); margin: 0 0 .8rem; padding: .7rem; }
.news-entry:last-child { margin-bottom: 0; }
.news-entry__image { align-items: center; background: linear-gradient(145deg,var(--theme-primary),var(--theme-accent)); border-radius: .2rem; color: var(--theme-page); display: flex; font-size: .9rem; font-weight: 850; justify-content: center; letter-spacing: .12em; min-height: 7rem; text-align: center; text-decoration: none; }
.news-entry__content { align-content: start; display: grid; gap: .4rem; }
.news-entry time { color: var(--theme-muted); font-size: .72rem; text-transform: uppercase; }
.news-entry h3 { font-size: 1.05rem; margin: 0; }
.news-entry h3 a { color: var(--theme-text); text-decoration: none; }
.news-entry h3 a:hover,.news-entry__more:hover { text-decoration: underline; }
.news-entry p { color: var(--theme-muted); font-size: .87rem; line-height: 1.5; margin: 0; white-space: pre-wrap; }
.news-entry__more { color: var(--theme-primary); font-size: .82rem; font-weight: 700; justify-self: start; text-decoration: none; }
.news-state { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); color: var(--theme-muted); margin: 0; padding: 1rem; }
.news-state--error { color: #a53d35; }
@media (max-width: 560px) { .news-entry { grid-template-columns: 1fr; } .news-entry__image { min-height: 5rem; } }
</style>
