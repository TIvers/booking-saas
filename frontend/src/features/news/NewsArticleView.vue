<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, PublicNewsArticle } from '@/api/types'

const route = useRoute()
const article = ref<PublicNewsArticle | null>(null)
const loading = ref(true)
const error = ref('')

function formatDate(value: string | null): string {
  if (!value) return ''
  return new Date(value).toLocaleDateString('ru-RU', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  })
}

async function load(): Promise<void> {
  const articleId = Number(route.params.articleId)
  if (!Number.isInteger(articleId) || articleId < 1) {
    error.value = formatClientError('Новость не найдена.', 'API-RES-404')
    loading.value = false
    return
  }

  loading.value = true
  error.value = ''
  article.value = null
  try {
    const response = await api.get<ApiResponse<PublicNewsArticle>>(`/news/${articleId}`)
    article.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить новость.').message
  } finally {
    loading.value = false
  }
}

watch(() => route.params.articleId, load)
onMounted(load)
</script>

<template>
  <main class="news-article-page">
    <RouterLink class="news-article-page__back" :to="{ name: 'news' }">← Все новости</RouterLink>
    <p v-if="loading" class="news-article-page__state" role="status">Загружаем новость…</p>
    <p v-else-if="error" class="news-article-page__state news-article-page__state--error" role="alert">
      {{ error }}
    </p>
    <article v-else-if="article" class="news-article">
      <div class="news-article__cover" aria-hidden="true"><span>BOOKING SAAS</span></div>
      <div class="news-article__body">
        <p class="eyebrow">НОВОСТИ ПЛАТФОРМЫ</p>
        <time>{{ formatDate(article.published_at) }}</time>
        <h1>{{ article.title }}</h1>
        <div class="news-article__text">{{ article.body }}</div>
        <RouterLink class="news-article__more" :to="{ name: 'news' }">Вернуться к новостям</RouterLink>
      </div>
    </article>
  </main>
</template>

<style scoped>
.news-article-page { display: grid; gap: 1rem; margin: 0 auto; max-width: 64rem; }
.news-article-page__back,.news-article__more { color: var(--theme-primary); font-size: .9rem; font-weight: 700; text-decoration: none; }
.news-article-page__back:hover,.news-article__more:hover { text-decoration: underline; }
.news-article { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: calc(var(--theme-radius) * 1.2); box-shadow: var(--theme-shadow); overflow: hidden; }
.news-article__cover { align-items: center; background: linear-gradient(120deg,var(--theme-primary),var(--theme-accent)); color: var(--theme-page); display: flex; font-size: clamp(1rem,3vw,1.8rem); font-weight: 850; justify-content: center; letter-spacing: .18em; min-height: clamp(9rem,28vw,17rem); }
.news-article__body { display: grid; gap: .8rem; padding: clamp(1rem,4vw,2.5rem); }
.eyebrow { color: var(--theme-primary); font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0; }
.news-article time { color: var(--theme-muted); font-size: .82rem; }
.news-article h1 { color: var(--theme-text); font-size: clamp(1.7rem,4vw,2.6rem); line-height: 1.15; margin: 0; }
.news-article__text { color: var(--theme-text); font-size: 1rem; line-height: 1.8; white-space: pre-wrap; overflow-wrap: anywhere; }
.news-article__more { border-top: 1px solid var(--theme-border); justify-self: start; margin-top: .5rem; padding-top: 1rem; }
.news-article-page__state { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); color: var(--theme-muted); margin: 0; padding: 1rem; }
.news-article-page__state--error { color: #a53d35; }
</style>
