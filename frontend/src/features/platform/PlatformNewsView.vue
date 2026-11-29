<script setup lang="ts">
import { onMounted, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, PublicNewsArticle } from '@/api/types'

const articles = ref<PublicNewsArticle[]>([])
const title = ref('')
const body = ref('')
const published = ref(true)
const editingId = ref<number | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<PublicNewsArticle[]>>('/platform/news')
    articles.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить новости.').message
  } finally {
    loading.value = false
  }
}

function edit(article: PublicNewsArticle): void {
  editingId.value = article.id
  title.value = article.title
  body.value = article.body
  published.value = article.published_at !== null
  notice.value = ''
}

function resetForm(): void {
  editingId.value = null
  title.value = ''
  body.value = ''
  published.value = true
}

async function save(): Promise<void> {
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    const payload = { title: title.value.trim(), body: body.value.trim(), published: published.value }
    if (editingId.value === null) {
      await api.post('/platform/news', payload)
      notice.value = 'Новость создана.'
    } else {
      await api.put(`/platform/news/${editingId.value}`, payload)
      notice.value = 'Изменения новости сохранены.'
    }
    resetForm()
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить новость.').message
  } finally {
    saving.value = false
  }
}

async function remove(article: PublicNewsArticle): Promise<void> {
  if (!window.confirm(`Удалить новость «${article.title}»?`)) return

  error.value = ''
  try {
    await api.delete(`/platform/news/${article.id}`)
    if (editingId.value === article.id) resetForm()
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось удалить новость.').message
  }
}

onMounted(load)
</script>

<template>
  <section class="news-admin">
    <header class="page-heading">
      <div>
        <h2>Новости платформы</h2>
        <p>Публикации здесь отображаются на главной странице Booking SaaS.</p>
      </div>
      <BaseButton variant="secondary" :loading="loading" @click="load">Обновить</BaseButton>
    </header>

    <p v-if="error" class="error-message" role="alert">{{ error }}</p>
    <p v-if="notice" class="success-message" role="status">{{ notice }}</p>

    <form class="news-form" @submit.prevent="save">
      <h3>{{ editingId === null ? 'Новая публикация' : 'Редактировать публикацию' }}</h3>
      <label>
        <span>Заголовок</span>
        <input v-model.trim="title" required minlength="3" maxlength="180" />
      </label>
      <label>
        <span>Текст</span>
        <textarea v-model.trim="body" required minlength="3" maxlength="10000" rows="5" />
      </label>
      <label class="publish-toggle">
        <input v-model="published" type="checkbox" />
        <span>Опубликовать на главной</span>
      </label>
      <div class="form-actions">
        <BaseButton type="submit" :loading="saving">{{ editingId === null ? 'Создать новость' : 'Сохранить' }}</BaseButton>
        <BaseButton v-if="editingId !== null" type="button" variant="ghost" @click="resetForm">Отмена</BaseButton>
      </div>
    </form>

    <div v-if="loading && !articles.length" class="empty-state" role="status">Загружаем публикации…</div>
    <div v-else-if="!articles.length" class="empty-state">Публикаций пока нет.</div>
    <div v-else class="article-list">
      <article v-for="article in articles" :key="article.id" class="article-card">
        <div>
          <div class="article-title">
            <h3>{{ article.title }}</h3>
            <span :class="['status', article.published_at ? 'status--published' : 'status--draft']">
              {{ article.published_at ? 'Опубликована' : 'Черновик' }}
            </span>
          </div>
          <p>{{ article.body }}</p>
          <time v-if="article.published_at">{{ new Date(article.published_at).toLocaleString('ru-RU') }}</time>
        </div>
        <div class="article-actions">
          <BaseButton variant="secondary" @click="edit(article)">Изменить</BaseButton>
          <BaseButton variant="ghost" @click="remove(article)">Удалить</BaseButton>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped>
.news-admin { display: grid; gap: 1rem; }
.page-heading,.article-title { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.page-heading h2,.article-card h3 { color: #1b3026; margin: 0; }
.page-heading p,.article-card p,.article-card time { color: #66776c; }
.page-heading p { margin: .35rem 0 0; }
.news-form,.article-card,.empty-state { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; padding: 1rem; }
.news-form { display: grid; gap: .75rem; }
.news-form h3 { color: #263d31; margin: 0; }
.news-form label:not(.publish-toggle) { display: grid; gap: .35rem; max-width: 52rem; }
.news-form input:not([type="checkbox"]),.news-form textarea { border: 1px solid #d5dfd7; border-radius: .6rem; font: inherit; padding: .65rem; }
.news-form textarea { resize: vertical; }
.publish-toggle,.form-actions,.article-actions { align-items: center; display: flex; flex-wrap: wrap; gap: .5rem; }
.article-list { display: grid; gap: .75rem; }
.article-card { display: grid; gap: .75rem; }
.article-card p { margin: .5rem 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.article-card time { font-size: .8rem; }
.status { border-radius: 99px; font-size: .78rem; font-weight: 700; padding: .3rem .6rem; }
.status--published { background: #e4f2e7; color: #27623b; }
.status--draft { background: #f0f3ef; color: #66776c; }
.empty-state { color: #66776c; }
.error-message { color: #9c3d32; margin: 0; }
.success-message { background: #eaf3ec; border-radius: .65rem; color: #31574e; margin: 0; padding: .7rem; }
</style>
