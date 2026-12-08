<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import ImageUploadDialog from '@/components/ui/ImageUploadDialog.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, ReviewListing } from '@/api/types'
import { useAuthStore } from '@/stores/auth'
import { useTenantStore } from '@/stores/tenant'
import { appendClipboardImages } from '@/utils/clipboardImages'

const route = useRoute()
const auth = useAuthStore()
const tenant = useTenantStore()
const listing = ref<ReviewListing | null>(null)
const loading = ref(true)
const loadingMore = ref(false)
const saving = ref(false)
const editingReview = ref(false)
const error = ref('')
const success = ref('')
const rating = ref(0)
const body = ref('')
const images = ref<File[]>([])
const currentPage = ref(1)
const hasMore = ref(false)

async function load(more = false): Promise<void> {
  if (more) loadingMore.value = true
  else loading.value = true
  error.value = ''
  try {
    const page = more ? currentPage.value + 1 : 1
    const response = await api.get<ApiResponse<ReviewListing>>('/reviews', { params: { page } })
    if (more && listing.value) {
      listing.value.reviews.push(...response.data.data.reviews)
      listing.value.pagination = response.data.data.pagination
    } else {
      listing.value = response.data.data
      rating.value = listing.value.user_review?.rating ?? 0
      body.value = listing.value.user_review?.body ?? ''
      editingReview.value = false
    }
    currentPage.value = response.data.data.pagination?.current_page ?? page
    hasMore.value = response.data.data.pagination?.has_more ?? false
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить отзывы.').message
  } finally {
    loading.value = false
    loadingMore.value = false
  }
}

function pasteImages(event: ClipboardEvent): void {
  appendClipboardImages(event, {
    currentCount: images.value.length,
    maxCount: 2,
    onFiles: (files) => { images.value = [...images.value, ...files] },
    onError: (message) => { error.value = message ? formatClientError(message) : '' },
  })
}

function startEditing(): void {
  const review = listing.value?.user_review
  if (!review) return

  rating.value = review.rating
  body.value = review.body
  images.value = []
  error.value = ''
  success.value = ''
  editingReview.value = true
}

function cancelEditing(): void {
  const review = listing.value?.user_review
  rating.value = review?.rating ?? 0
  body.value = review?.body ?? ''
  images.value = []
  error.value = ''
  editingReview.value = false
}

async function submit(): Promise<void> {
  if (!rating.value) {
    error.value = formatClientError('Выберите оценку от 1 до 5 звёзд.')
    return
  }
  if (images.value.length > 2) return

  saving.value = true
  error.value = ''
  success.value = ''
  try {
    const data = new FormData()
    data.append('rating', String(rating.value))
    data.append('body', body.value.trim())
    images.value.forEach((file) => data.append('images[]', file))
    await api.post('/reviews', data)
    images.value = []
    editingReview.value = false
    success.value = 'Ваш отзыв сохранён.'
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить отзыв.').message
  } finally {
    saving.value = false
  }
}

function stars(value: number): string {
  return `${'★'.repeat(value)}${'☆'.repeat(5 - value)}`
}

function formatDate(value: string | null): string {
  return value ? new Date(value).toLocaleDateString('ru-RU') : ''
}

onMounted(load)
</script>

<template>
  <section class="reviews-page">
    <header class="reviews-heading">
      <div>
        <RouterLink :to="{ name: 'booking', params: { tenantSlug: route.params.tenantSlug } }">← К организации</RouterLink>
        <p class="eyebrow">МНЕНИЯ КЛИЕНТОВ</p>
        <h1>Отзывы — {{ tenant.tenant?.name ?? 'организация' }}</h1>
      </div>
      <div v-if="listing" class="reviews-summary">
        <span class="stars" :aria-label="`Рейтинг ${listing.rating ?? 'пока не оценён'} из 5`">
          {{ listing.rating ? stars(Math.round(listing.rating)) : stars(0) }}
        </span>
        <strong>{{ listing.rating ?? '—' }}</strong>
        <span>{{ listing.reviews_count }} отзывов</span>
      </div>
    </header>

    <p v-if="error" class="error-message" role="alert">{{ error }}</p>
    <p v-if="success" class="success-message" role="status">{{ success }}</p>

    <section v-if="loading && !listing" class="review-panel" role="status">Загружаем отзывы…</section>
    <section v-else class="review-panel">
      <BaseButton
        v-if="auth.isAuthenticated && listing?.user_review && !editingReview"
        variant="secondary"
        @click="startEditing"
      >
        Изменить свой отзыв
      </BaseButton>
      <form
        v-if="auth.isAuthenticated && (!listing?.user_review || editingReview)"
        class="review-form"
        @submit.prevent="submit"
        @paste="pasteImages"
      >
        <h2>{{ listing?.user_review ? 'Редактирование отзыва' : 'Оставить отзыв' }}</h2>
        <div class="rating-picker" role="group" aria-label="Оценка организации">
          <button
            v-for="star in 5"
            :key="star"
            type="button"
            :aria-label="`Оценка ${star} из 5`"
            :aria-pressed="rating === star"
            @click="rating = star"
          >
            {{ star <= rating ? '★' : '☆' }}
          </button>
        </div>
        <label>
          <span>Текст отзыва</span>
          <textarea v-model.trim="body" required minlength="3" maxlength="5000" rows="4" />
        </label>
        <div class="review-field">
          <span>Изображения (необязательно, до 2)</span>
          <ImageUploadDialog
            :current-count="images.length"
            :max-count="2"
            :disabled="saving"
            @files="images = [...images, ...$event]"
          />
        </div>
        <p v-if="images.length" class="file-note">{{ images.map((file) => file.name).join(', ') }}</p>
        <div class="review-form__actions">
          <BaseButton type="submit" :loading="saving">
            {{ listing?.user_review ? 'Сохранить изменения' : 'Опубликовать отзыв' }}
          </BaseButton>
          <BaseButton
            v-if="listing?.user_review"
            type="button"
            variant="secondary"
            :disabled="saving"
            @click="cancelEditing"
          >
            Отмена
          </BaseButton>
        </div>
      </form>
      <p v-else-if="!auth.isAuthenticated" class="login-hint">
        Войдите в аккаунт клиента, чтобы поставить оценку и оставить отзыв.
        <RouterLink
          :to="{ name: 'login', query: { tenant: route.params.tenantSlug, account: 'customer' } }"
        >
          Войти
        </RouterLink>
      </p>

      <div v-if="listing?.reviews.length" class="review-list">
        <article v-for="review in listing.reviews" :key="review.id" class="review">
          <header>
            <strong>{{ review.author_name }}</strong>
            <span class="stars" :aria-label="`Оценка ${review.rating} из 5`">{{ stars(review.rating) }}</span>
          </header>
          <p>{{ review.body }}</p>
          <div v-if="review.images.length" class="review-images">
            <a v-for="(image, index) in review.images" :key="image" :href="image" target="_blank" rel="noopener noreferrer">
              <img :src="image" :alt="`Фото ${index + 1} к отзыву ${review.author_name}`" loading="lazy" />
            </a>
          </div>
          <time>{{ formatDate(review.created_at) }}</time>
        </article>
      </div>
      <p v-else-if="!loading" class="empty-note">Отзывов пока нет — будьте первым.</p>
      <BaseButton v-if="hasMore" variant="secondary" :loading="loadingMore" @click="load(true)">
        Показать ещё отзывы
      </BaseButton>
    </section>
  </section>
</template>

<style scoped>
.reviews-page { display: grid; gap: 1rem; margin: 0 auto; max-width: 60rem; }
.reviews-heading { align-items: end; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.reviews-heading a { color: #31574e; font-weight: 700; text-decoration: none; }
.reviews-heading h1 { color: #1b3026; margin: .25rem 0 0; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: .8rem 0 0; }
.reviews-summary { align-items: center; color: #66776c; display: flex; gap: .5rem; }
.stars,.rating-picker { color: #c88716; }
.review-panel { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; display: grid; gap: 1rem; padding: 1rem; }
.review-form { border-bottom: 1px solid #e6ece7; display: grid; gap: .65rem; padding-bottom: 1rem; }
.review-form__actions { display: flex; flex-wrap: wrap; gap: .5rem; }
.review-form h2 { color: #263d31; font-size: 1.1rem; margin: 0; }
.review-form label,.review-form .review-field { display: grid; gap: .35rem; max-width: 44rem; }
.review-form label span,.review-form .review-field span { color: #354a40; font-size: .85rem; font-weight: 650; }
.review-form textarea,.review-form input { border: 1px solid #d5dfd7; border-radius: .6rem; font: inherit; padding: .65rem; }
.review-form textarea { resize: vertical; }
.rating-picker { display: flex; gap: .2rem; }
.rating-picker button { background: transparent; border: 0; color: inherit; cursor: pointer; font-size: 1.7rem; padding: .1rem; }
.file-note,.login-hint,.empty-note { color: #66776c; margin: 0; }
.review-list { display: grid; }
.review { border-bottom: 1px solid #e6ece7; display: grid; gap: .6rem; padding: .9rem 0; }
.review:last-child { border-bottom: 0; }
.review header { align-items: center; display: flex; flex-wrap: wrap; gap: .5rem; justify-content: space-between; }
.review p { color: #53645a; line-height: 1.55; margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.review time { color: #829087; font-size: .78rem; }
.review-images { display: flex; flex-wrap: wrap; gap: .5rem; }
.review-images a { border: 1px solid #dfe7df; border-radius: .55rem; height: 5rem; overflow: hidden; width: 5rem; }
.review-images img { height: 100%; object-fit: cover; width: 100%; }
.error-message { color: #9c3d32; margin: 0; }
.success-message { background: #eaf3ec; border-radius: .65rem; color: #31574e; margin: 0; padding: .7rem; }
</style>
