<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import type {
  ApiResponse,
  MarketplaceOrganization,
  PublicNewsArticle,
  PublicReview,
  ReviewListing,
} from '@/api/types'

const organizations = ref<MarketplaceOrganization[]>([])
const news = ref<PublicNewsArticle[]>([])
const platformReviews = ref<ReviewListing | null>(null)
const loading = ref(true)
const savingReview = ref(false)
const error = ref('')
const newsError = ref('')
const reviewError = ref('')
const reviewRating = ref(0)
const reviewBody = ref('')
const reviewImages = ref<File[]>([])
const successMessage = ref('')
const auth = useAuthStore()
const isGlobalCustomer = computed(
  () => auth.user?.account_type === 'customer' && auth.role === 'customer',
)

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  newsError.value = ''
  reviewError.value = ''

  const results = await Promise.allSettled([
    api.get<ApiResponse<MarketplaceOrganization[]>>('/directory'),
    api.get<ApiResponse<PublicNewsArticle[]>>('/news'),
    api.get<ApiResponse<ReviewListing>>('/platform-reviews'),
  ])

  const loadErrors: string[] = []
  if (results[0].status === 'fulfilled') {
    organizations.value = results[0].value.data.data
  } else {
    loadErrors.push(getApiProblem(results[0].reason, 'Не удалось загрузить каталог организаций.').message)
  }
  if (results[1].status === 'fulfilled') {
    news.value = results[1].value.data.data
    newsError.value = ''
  } else {
    newsError.value = getApiProblem(results[1].reason, 'Не удалось загрузить новости.').message
  }
  if (results[2].status === 'fulfilled') {
    platformReviews.value = results[2].value.data.data
    const ownReview = platformReviews.value.user_review
    if (ownReview) {
      reviewRating.value = ownReview.rating
      reviewBody.value = ownReview.body
    }
  } else {
    reviewError.value = getApiProblem(results[2].reason, 'Не удалось загрузить отзывы о платформе.').message
  }

  error.value = loadErrors.join(' ')
  loading.value = false
}

function updateReviewImages(event: Event): void {
  const input = event.target as HTMLInputElement
  reviewImages.value = Array.from(input.files ?? [])
  reviewError.value = reviewImages.value.length > 2
    ? 'К отзыву можно прикрепить не более двух изображений.'
    : ''
}

async function submitPlatformReview(): Promise<void> {
  if (!reviewRating.value) {
    reviewError.value = 'Выберите оценку от 1 до 5 звёзд.'
    return
  }
  if (reviewImages.value.length > 2) return
  if (!reviewBody.value.trim()) return

  savingReview.value = true
  reviewError.value = ''
  successMessage.value = ''
  try {
    const data = new FormData()
    data.append('rating', String(reviewRating.value))
    data.append('body', reviewBody.value.trim())
    reviewImages.value.forEach((file) => data.append('images[]', file))
    await api.post('/platform-reviews', data)
    reviewImages.value = []
    successMessage.value = 'Ваш отзыв о платформе сохранён.'
    await load()
  } catch (requestError) {
    reviewError.value = getApiProblem(requestError, 'Не удалось сохранить отзыв.').message
  } finally {
    savingReview.value = false
  }
}

function formatDate(value: string | null): string {
  return value ? new Date(value).toLocaleDateString('ru-RU') : ''
}

function stars(rating: number | null): string {
  const filled = Math.round(rating ?? 0)
  return `${'★'.repeat(filled)}${'☆'.repeat(5 - filled)}`
}

function reviewCountLabel(count: number): string {
  const remainder = count % 100
  if (remainder >= 11 && remainder <= 14) return `${count} отзывов`
  if (count % 10 === 1) return `${count} отзыв`
  if (count % 10 >= 2 && count % 10 <= 4) return `${count} отзыва`
  return `${count} отзывов`
}

function reviewImagesDescription(review: PublicReview): string {
  return `${review.images.length} фото в отзыве`
}

onMounted(load)
</script>

<template>
  <div class="marketplace">
    <header class="marketplace-hero">
      <div>
        <p class="eyebrow">BOOKING SAAS</p>
        <h1>Записывайтесь к тем, кому доверяете</h1>
        <p class="marketplace-hero__description">
          Находите организации, изучайте отзывы и записывайтесь на услуги онлайн.
        </p>
      </div>
      <RouterLink v-if="!isGlobalCustomer" class="connect-link" :to="{ name: 'organization-onboarding' }">
        Подключить организацию
        <span aria-hidden="true">→</span>
      </RouterLink>
    </header>

    <p v-if="error" class="page-error" role="alert">{{ error }}</p>
    <section id="services" class="marketplace-section">
      <div class="section-heading">
        <div>
          <p class="eyebrow">КАТАЛОГ</p>
          <h2>Организации на платформе</h2>
        </div>
        <span class="section-count">{{ organizations.length }} сервисов</span>
      </div>

      <p v-if="loading && !organizations.length" class="state-card" role="status">Загружаем организации…</p>
      <p v-else-if="!organizations.length" class="state-card">Организации пока не подключены.</p>
      <div v-else class="organization-grid">
        <article v-for="organization in organizations" :key="organization.id" class="organization-card">
          <RouterLink
            class="organization-card__main"
            :to="{ name: 'booking', params: { tenantSlug: organization.slug } }"
          >
            <span class="organization-icon" aria-hidden="true">
              <svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.8">
                <path d="M5 27h22M8 27V11l8-5 8 5v16M12 14h2m4 0h2m-8 5h2m4 0h2m-5 8v-5h4v5" />
              </svg>
            </span>
            <span class="organization-card__copy">
              <strong>{{ organization.name }}</strong>
              <span>{{ organization.description || 'Услуги и онлайн-запись' }}</span>
            </span>
          </RouterLink>
          <div class="organization-card__rating">
            <span class="stars" :aria-label="`Рейтинг ${organization.rating ?? 'пока не оценён'} из 5`">
              {{ stars(organization.rating) }}
            </span>
            <strong>{{ organization.rating ?? '—' }}</strong>
            <RouterLink
              class="review-count"
              :to="{ name: 'organization-reviews', params: { tenantSlug: organization.slug } }"
            >
              {{ reviewCountLabel(organization.reviews_count) }}
            </RouterLink>
          </div>
          <RouterLink
            class="organization-card__action"
            :to="{ name: 'booking', params: { tenantSlug: organization.slug } }"
          >
            Перейти к услугам
            <span aria-hidden="true">→</span>
          </RouterLink>
        </article>
      </div>
    </section>

    <section id="news" class="marketplace-section">
      <div class="section-heading">
        <div>
          <p class="eyebrow">ОБНОВЛЕНИЯ</p>
          <h2>Новости платформы</h2>
        </div>
        <span class="section-note">Публикации команды сервиса</span>
      </div>
      <p v-if="newsError" class="page-error" role="alert">{{ newsError }}</p>
      <p v-if="!news.length && !newsError" class="state-card">Новости появятся здесь.</p>
      <div v-if="news.length" class="news-list">
        <article v-for="article in news" :key="article.id" class="news-card">
          <time>{{ formatDate(article.published_at) }}</time>
          <h3>{{ article.title }}</h3>
          <p>{{ article.body }}</p>
        </article>
      </div>
    </section>

    <section id="platform-reviews" class="platform-reviews">
      <div class="platform-reviews__intro">
        <p class="eyebrow">ОТЗЫВЫ О BOOKING SAAS</p>
        <h2>Расскажите о платформе</h2>
        <p>Эти отзывы — о работе самого сервиса, а не отдельных организаций.</p>
        <div class="platform-summary">
          <span class="stars" aria-label="Рейтинг платформы из пяти звёзд">
            {{ stars(platformReviews?.rating ?? null) }}
          </span>
          <strong>{{ platformReviews?.rating ?? '—' }}</strong>
          <span class="section-note">{{ reviewCountLabel(platformReviews?.reviews_count ?? 0) }}</span>
        </div>
      </div>

      <p v-if="reviewError" class="page-error" role="alert">{{ reviewError }}</p>
      <p v-if="successMessage" class="success-message" role="status">{{ successMessage }}</p>
      <form
        v-if="platformReviews?.authenticated"
        class="platform-review-form"
        @submit.prevent="submitPlatformReview"
      >
        <h3>{{ platformReviews.user_review ? 'Изменить свой отзыв' : 'Оставить отзыв о платформе' }}</h3>
        <div class="rating-picker" role="group" aria-label="Оценка платформы">
          <button
            v-for="star in 5"
            :key="star"
            type="button"
            :aria-label="`Оценка ${star} из 5`"
            :aria-pressed="reviewRating === star"
            @click="reviewRating = star"
          >
            {{ star <= reviewRating ? '★' : '☆' }}
          </button>
        </div>
        <label class="review-field">
          <span>Ваш отзыв</span>
          <textarea v-model.trim="reviewBody" rows="3" required minlength="3" maxlength="5000" />
        </label>
        <label class="review-field">
          <span>Изображения (необязательно, до 2)</span>
          <input type="file" accept="image/jpeg,image/png,image/webp" multiple @change="updateReviewImages" />
        </label>
        <p v-if="reviewImages.length" class="file-note">{{ reviewImages.map((file) => file.name).join(', ') }}</p>
        <BaseButton type="submit" :loading="savingReview">
          {{ platformReviews.user_review ? 'Сохранить изменения' : 'Опубликовать отзыв' }}
        </BaseButton>
      </form>
      <p v-else class="login-hint">
        Войдите в аккаунт клиента, чтобы оставить отзыв.
        <RouterLink :to="{ name: 'login', query: { account: 'customer' } }">
          Войти
        </RouterLink>
      </p>

      <div v-if="platformReviews?.reviews.length" class="platform-review-list">
        <article v-for="review in platformReviews.reviews" :key="review.id" class="review-card">
          <div class="review-card__heading">
            <strong>{{ review.author_name }}</strong>
            <span class="stars" :aria-label="`Оценка ${review.rating} из 5`">{{ stars(review.rating) }}</span>
          </div>
          <p>{{ review.body }}</p>
          <div v-if="review.images.length" class="review-images" :aria-label="reviewImagesDescription(review)">
            <a v-for="(image, index) in review.images" :key="image" :href="image" target="_blank" rel="noopener noreferrer">
              <img :src="image" :alt="`Фото ${index + 1} к отзыву ${review.author_name}`" loading="lazy" />
            </a>
          </div>
          <time>{{ formatDate(review.created_at) }}</time>
        </article>
      </div>
    </section>

    <footer class="marketplace-footer">
      <div>
        <strong>Booking SaaS</strong>
        <p>Сервис онлайн-записи для организаций и их клиентов.</p>
      </div>
      <div>
        <strong>Автор сервиса</strong>
        <a href="https://t.me/The_Ivers" target="_blank" rel="noopener noreferrer">@The_Ivers в Telegram</a>
        <a href="mailto:wlad2000vita@gmail.com">wlad2000vita@gmail.com</a>
        <a href="https://github.com/TIvers" target="_blank" rel="noopener noreferrer">github.com/TIvers</a>
      </div>
      <RouterLink v-if="!isGlobalCustomer" :to="{ name: 'organization-onboarding' }">
        Подключить организацию →
      </RouterLink>
    </footer>
  </div>
</template>

<style scoped>
.marketplace { display: grid; gap: 2rem; margin: 0 auto; max-width: 76rem; }
.marketplace-hero { align-items: end; background: linear-gradient(125deg,#e9f2eb,#f7f8f4 70%); border: 1px solid #e2ebe3; border-radius: 1.25rem; display: flex; flex-wrap: wrap; gap: 1.5rem; justify-content: space-between; padding: clamp(1.25rem,4vw,2.5rem); }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .45rem; }
.marketplace-hero h1 { color: #1b3026; font-size: clamp(2rem,5vw,3.2rem); letter-spacing: -.05em; line-height: 1.06; margin: 0; max-width: 48rem; }
.marketplace-hero__description { color: #66776c; line-height: 1.6; margin: .8rem 0 0; max-width: 40rem; }
.connect-link { align-items: center; background: #31574e; border-radius: .7rem; color: #fff; display: inline-flex; font-weight: 750; gap: .7rem; padding: .8rem 1rem; text-decoration: none; white-space: nowrap; }
.marketplace-section { display: grid; gap: 1rem; }
.section-heading { align-items: end; display: flex; flex-wrap: wrap; gap: .5rem 1rem; justify-content: space-between; }
.section-heading h2,.platform-reviews h2 { color: #1b3026; font-size: clamp(1.35rem,3vw,1.8rem); margin: 0; }
.section-count,.section-note { color: #66776c; font-size: .85rem; }
.organization-grid { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit,minmax(min(100%,21rem),1fr)); }
.organization-card { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; display: grid; gap: .9rem; padding: 1rem; }
.organization-card__main { align-items: center; color: inherit; display: flex; gap: .85rem; text-decoration: none; }
.organization-icon { align-items: center; background: #f1f5f1; border: 1px solid #e2eae2; border-radius: .8rem; color: #31574e; display: inline-flex; flex: 0 0 4.25rem; height: 4.25rem; justify-content: center; }
.organization-icon svg { height: 2.2rem; width: 2.2rem; }
.organization-card__copy { display: grid; gap: .25rem; min-width: 0; }
.organization-card__copy strong { color: #1b3026; font-size: 1.1rem; }
.organization-card__copy span { color: #66776c; font-size: .88rem; line-height: 1.4; }
.organization-card__rating,.platform-summary { align-items: center; display: flex; flex-wrap: wrap; gap: .45rem; }
.stars { color: #c88716; letter-spacing: .07em; white-space: nowrap; }
.organization-card__rating strong,.platform-summary strong { color: #263d31; }
.review-count { color: #31574e; font-size: .85rem; text-decoration: underline; text-underline-offset: .15em; }
.organization-card__action { border-top: 1px solid #edf1ed; color: #31574e; display: flex; font-size: .88rem; font-weight: 750; justify-content: space-between; padding-top: .75rem; text-decoration: none; }
.state-card { background: #fff; border: 1px solid #e4ebe5; border-radius: .8rem; color: #66776c; margin: 0; padding: 1rem; }
.news-list { display: grid; gap: .8rem; grid-template-columns: repeat(auto-fit,minmax(min(100%,18rem),1fr)); }
.news-card { background: #fff; border: 1px solid #e4ebe5; border-inline-start: 3px solid #66887b; border-radius: .8rem; padding: 1rem; }
.news-card time,.review-card time { color: #829087; font-size: .78rem; }
.news-card h3 { color: #263d31; font-size: 1.05rem; margin: .4rem 0; }
.news-card p,.review-card p { color: #53645a; line-height: 1.55; margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.platform-reviews { background: #fff; border: 1px solid #e4ebe5; border-radius: 1.1rem; display: grid; gap: 1rem; padding: clamp(1rem,3vw,1.5rem); }
.platform-reviews__intro { display: grid; gap: .4rem; }
.platform-reviews__intro > p:not(.eyebrow) { color: #66776c; margin: 0; }
.platform-summary { margin-top: .25rem; }
.platform-review-form { border-top: 1px solid #e6ece7; display: grid; gap: .65rem; padding-top: 1rem; }
.platform-review-form h3 { color: #263d31; margin: 0; }
.rating-picker { display: flex; gap: .2rem; }
.rating-picker button { background: transparent; border: 0; color: #c88716; cursor: pointer; font-size: 1.7rem; line-height: 1; padding: .1rem; }
.review-field { display: grid; gap: .35rem; max-width: 44rem; }
.review-field span { color: #354a40; font-size: .85rem; font-weight: 650; }
.review-field textarea,.review-field input { border: 1px solid #d5dfd7; border-radius: .6rem; font: inherit; padding: .65rem; }
.review-field textarea { resize: vertical; }
.file-note,.login-hint { color: #66776c; font-size: .88rem; margin: 0; }
.success-message { background: #eaf3ec; border-radius: .65rem; color: #31574e; margin: 0; padding: .7rem; }
.page-error { color: #9c3d32; margin: 0; }
.platform-review-list { display: grid; }
.review-card { border-top: 1px solid #e6ece7; display: grid; gap: .5rem; padding: .9rem 0; }
.review-card__heading { align-items: center; display: flex; flex-wrap: wrap; gap: .5rem; justify-content: space-between; }
.review-images { display: flex; flex-wrap: wrap; gap: .5rem; }
.review-images a { border: 1px solid #dfe7df; border-radius: .55rem; height: 5rem; overflow: hidden; width: 5rem; }
.review-images img { height: 100%; object-fit: cover; width: 100%; }
.marketplace-footer { border-top: 1px solid #dfe7df; color: #66776c; display: flex; flex-wrap: wrap; gap: 1.5rem; justify-content: space-between; padding: 1.2rem 0; }
.marketplace-footer > div { display: grid; gap: .35rem; }
.marketplace-footer strong { color: #263d31; }
.marketplace-footer p { font-size: .85rem; margin: 0; }
.marketplace-footer a { color: #31574e; font-size: .88rem; }
@media (max-width: 600px) {
  .marketplace { gap: 1.5rem; }
  .connect-link { width: 100%; justify-content: center; }
}
</style>
