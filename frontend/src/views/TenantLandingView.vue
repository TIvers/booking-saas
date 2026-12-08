<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import ImageUploadDialog from '@/components/ui/ImageUploadDialog.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import OrganizationDirectoryMap from '@/features/marketplace/OrganizationDirectoryMap.vue'
import type {
  ApiResponse,
  MarketplaceOrganization,
  PublicNewsArticle,
  PublicReview,
  ReviewListing,
} from '@/api/types'
import {
  applySiteTheme,
  getSavedSiteTheme,
  SITE_THEMES,
  type SiteTheme,
} from '@/composables/useSiteTheme'
import { appendClipboardImages } from '@/utils/clipboardImages'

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
const editingPlatformReview = ref(false)
const successMessage = ref('')
const auth = useAuthStore()
const activeMainTheme = ref(getSavedSiteTheme())
const featuredOrganizations = computed(() => organizations.value.slice(0, 3))
const latestNews = computed(() => news.value.slice(0, 2))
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
    editingPlatformReview.value = false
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

function pasteReviewImages(event: ClipboardEvent): void {
  appendClipboardImages(event, {
    currentCount: reviewImages.value.length,
    maxCount: 2,
    onFiles: (files) => { reviewImages.value = [...reviewImages.value, ...files] },
    onError: (message) => { reviewError.value = message ? formatClientError(message) : '' },
  })
}

function startEditingPlatformReview(): void {
  const review = platformReviews.value?.user_review
  if (!review) return

  reviewRating.value = review.rating
  reviewBody.value = review.body
  reviewImages.value = []
  reviewError.value = ''
  successMessage.value = ''
  editingPlatformReview.value = true
}

function cancelEditingPlatformReview(): void {
  const review = platformReviews.value?.user_review
  reviewRating.value = review?.rating ?? 0
  reviewBody.value = review?.body ?? ''
  reviewImages.value = []
  reviewError.value = ''
  editingPlatformReview.value = false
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
    editingPlatformReview.value = false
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

async function selectMainTheme(theme: SiteTheme, event: MouseEvent): Promise<void> {
  const rect = (event.currentTarget as HTMLElement).getBoundingClientRect()
  await applySiteTheme(theme, rect.left + rect.width / 2, rect.top + rect.height / 2)
  activeMainTheme.value = theme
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

    <section id="themes" class="theme-customizer" aria-labelledby="theme-customizer-title">
      <div class="theme-customizer__copy">
        <p class="eyebrow">КАСТОМИЗАЦИЯ</p>
        <h2 id="theme-customizer-title">Выберите стиль главной страницы</h2>
        <p>Стиль сохраняется на этой странице и применяется ко всем общим разделам сервиса.</p>
      </div>
      <div class="theme-options" role="group" aria-label="Стили главной страницы">
        <button
          v-for="theme in SITE_THEMES"
          :key="theme.id"
          type="button"
          class="theme-option"
          :class="`theme-option--${theme.id}`"
          :aria-pressed="activeMainTheme === theme.id"
          @click="selectMainTheme(theme.id, $event)"
        >
          <span class="theme-option__preview" aria-hidden="true">
            <span></span>
            <span></span>
            <span></span>
          </span>
          <span class="theme-option__copy">
            <strong>{{ theme.name }}</strong>
            <small>{{ theme.description }}</small>
          </span>
        </button>
      </div>
    </section>

    <p v-if="error" class="page-error" role="alert">{{ error }}</p>
    <OrganizationDirectoryMap />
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
      <template v-else>
        <div class="organization-grid">
        <article v-for="organization in featuredOrganizations" :key="organization.id" class="organization-card">
          <RouterLink
            class="organization-card__main"
            :to="{ name: 'organization-home', params: { tenantSlug: organization.slug } }"
          >
            <span class="organization-icon" aria-hidden="true">
              <img v-if="organization.icon_url" :src="organization.icon_url" alt="">
              <svg v-else viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.8">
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
            Записаться
            <span aria-hidden="true">→</span>
          </RouterLink>
        </article>
        </div>
        <RouterLink class="section-more" :to="{ name: 'directory' }">
          Смотреть все организации <span aria-hidden="true">→</span>
        </RouterLink>
      </template>
    </section>

    <section id="news" class="marketplace-section">
      <div class="section-heading">
        <div>
          <p class="eyebrow">ОБНОВЛЕНИЯ</p>
          <h2>Новости платформы</h2>
        </div>
        <RouterLink class="section-more" :to="{ name: 'news' }">Все новости <span aria-hidden="true">→</span></RouterLink>
      </div>
      <p v-if="newsError" class="page-error" role="alert">{{ newsError }}</p>
      <p v-if="!news.length && !newsError" class="state-card">Новости появятся здесь.</p>
      <div v-if="latestNews.length" class="news-list">
        <article v-for="article in latestNews" :key="article.id" class="news-card">
          <time>{{ formatDate(article.published_at) }}</time>
          <h3>
            <RouterLink :to="{ name: 'news-article', params: { articleId: article.id } }">
              {{ article.title }}
            </RouterLink>
          </h3>
          <p>{{ article.body.length > 260 ? `${article.body.slice(0, 260).trimEnd()}…` : article.body }}</p>
          <RouterLink class="news-card__more" :to="{ name: 'news-article', params: { articleId: article.id } }">
            Читать полностью
          </RouterLink>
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
      <template v-if="platformReviews?.authenticated">
        <BaseButton
          v-if="platformReviews.user_review && !editingPlatformReview"
          variant="secondary"
          @click="startEditingPlatformReview"
        >
          Изменить свой отзыв
        </BaseButton>
        <form
          v-if="!platformReviews.user_review || editingPlatformReview"
          class="platform-review-form"
          @submit.prevent="submitPlatformReview"
          @paste="pasteReviewImages"
        >
          <h3>{{ platformReviews.user_review ? 'Редактирование отзыва' : 'Оставить отзыв о платформе' }}</h3>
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
          <div class="review-field">
            <span>Изображения (необязательно, до 2)</span>
            <ImageUploadDialog
              :current-count="reviewImages.length"
              :max-count="2"
              :disabled="savingReview"
              @files="reviewImages = [...reviewImages, ...$event]"
            />
          </div>
          <p v-if="reviewImages.length" class="file-note">{{ reviewImages.map((file) => file.name).join(', ') }}</p>
          <div class="platform-review-form__actions">
            <BaseButton type="submit" :loading="savingReview">
              {{ platformReviews.user_review ? 'Сохранить изменения' : 'Опубликовать отзыв' }}
            </BaseButton>
            <BaseButton
              v-if="platformReviews.user_review"
              type="button"
              variant="secondary"
              :disabled="savingReview"
              @click="cancelEditingPlatformReview"
            >
              Отмена
            </BaseButton>
          </div>
        </form>
      </template>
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
.section-more { color: var(--theme-primary); font-size: .86rem; font-weight: 750; text-decoration: none; }
.section-more:hover,.news-card__more:hover { text-decoration: underline; }
.organization-grid { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit,minmax(min(100%,21rem),1fr)); }
.organization-card { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; display: grid; gap: .9rem; padding: 1rem; }
.organization-card__main { align-items: center; color: inherit; display: flex; gap: .85rem; text-decoration: none; }
.organization-icon { align-items: center; background: #f1f5f1; border: 1px solid #e2eae2; border-radius: .8rem; color: #31574e; display: inline-flex; flex: 0 0 4.25rem; height: 4.25rem; justify-content: center; }
.organization-icon svg { height: 2.2rem; width: 2.2rem; }
.organization-icon img { height: 100%; object-fit: cover; width: 100%; }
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
.news-card h3 a { color: inherit; text-decoration: none; }
.news-card__more { color: var(--theme-primary); display: inline-block; font-size: .82rem; font-weight: 700; margin-top: .6rem; text-decoration: none; }
.news-card p,.review-card p { color: #53645a; line-height: 1.55; margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.platform-reviews { background: #fff; border: 1px solid #e4ebe5; border-radius: 1.1rem; display: grid; gap: 1rem; padding: clamp(1rem,3vw,1.5rem); }
.platform-reviews__intro { display: grid; gap: .4rem; }
.platform-reviews__intro > p:not(.eyebrow) { color: #66776c; margin: 0; }
.platform-summary { margin-top: .25rem; }
.platform-review-form { border-top: 1px solid #e6ece7; display: grid; gap: .65rem; padding-top: 1rem; }
.platform-review-form__actions { display: flex; flex-wrap: wrap; gap: .5rem; }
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
.review-card { border-top: 1px solid #e6ece7; display: grid; gap: .5rem; padding: 1rem 1.2rem; }
.review-card p { max-width: 42ch; }
.review-card__heading { align-items: center; display: flex; flex-wrap: wrap; gap: .5rem; justify-content: space-between; }
.review-images { display: flex; flex-wrap: wrap; gap: .5rem; }
.review-images a { border: 1px solid #dfe7df; border-radius: .55rem; height: 5rem; overflow: hidden; width: 5rem; }
.review-images img { height: 100%; object-fit: cover; width: 100%; }
.marketplace-footer { border-top: 1px solid #dfe7df; color: #66776c; display: flex; flex-wrap: wrap; gap: 1.5rem; justify-content: space-between; padding: 1.2rem 0; }
.marketplace-footer > div { display: grid; gap: .35rem; }
.marketplace-footer strong { color: #263d31; }
.marketplace-footer p { font-size: .85rem; margin: 0; }
.marketplace-footer a { color: #31574e; font-size: .88rem; }
.theme-customizer {
  align-items: center;
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
  display: grid;
  gap: 1.25rem;
  grid-template-columns: minmax(0, 1fr) minmax(24rem, 1.45fr);
  padding: clamp(1rem, 3vw, 1.5rem);
}
.theme-customizer__copy h2 { color: var(--theme-text); font-family: var(--theme-heading-font); margin: 0; }
.theme-customizer__copy { align-self: center; }
.theme-customizer__copy > p:last-child { color: var(--theme-muted); line-height: 1.55; margin: .45rem 0 0; }
.theme-options { display: grid; gap: .65rem; grid-template-columns: repeat(5, minmax(0, 1fr)); }
.theme-option {
  align-items: stretch;
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: calc(var(--theme-radius) * .75);
  color: var(--theme-text);
  cursor: pointer;
  display: grid;
  gap: .65rem;
  min-width: 0;
  padding: .55rem;
  text-align: left;
  min-height: 7.8rem;
  overflow: hidden;
  box-sizing: border-box;
  transition: transform 180ms ease, border-color 180ms ease, box-shadow 180ms ease;
}
.theme-option:hover { transform: translateY(-3px); }
.theme-option[aria-pressed="true"] { border-width: 2px; box-shadow: 0 0 0 3px color-mix(in srgb, var(--theme-primary) 16%, transparent); }
.theme-option__preview { aspect-ratio: 1.65; border: 1px solid rgba(0,0,0,.12); border-radius: calc(var(--theme-radius) * .55); display: grid; gap: 5%; grid-template-columns: 1.3fr .7fr; overflow: hidden; padding: 8%; }
.theme-option__preview span { background: currentColor; border-radius: 3px; display: block; opacity: .75; }
.theme-option__preview span:last-child { grid-column: 1 / -1; opacity: .35; }
.theme-option--editorial { background: #fffef9; color: #31574e; }
.theme-option--standard { background: #fff; color: #204c43; border-radius: .75rem; }
.theme-option--standard .theme-option__preview { background: #f5f7f3; border-radius: .4rem; }
.theme-option--editorial .theme-option__preview { background: #f1eee5; }
.theme-option--editorial .theme-option__preview span { border-radius: 0; }
.theme-option--dark-bento { background: #101b31; color: #d8ff5f; }
.theme-option--dark-bento .theme-option__preview { background: #071226; }
.theme-option--friendly { background: #fffdf8; color: #315b63; }
.theme-option--friendly .theme-option__preview { background: #edf8f6; }
.theme-option--friendly .theme-option__preview span:nth-child(1) { background: #d9eeea; }
.theme-option--friendly .theme-option__preview span:nth-child(2) { background: #f6cfd0; }
.theme-option--brutal { background: #fffdf2; border: 2px solid #171717; border-radius: 0; box-shadow: 3px 3px 0 #171717; color: #171717; font-family: "Courier New", monospace; }
.theme-option--brutal .theme-option__preview { background: #f4cf2f; border: 2px solid #171717; border-radius: 0; }
.theme-option__copy { display: grid; gap: .12rem; min-width: 0; overflow: hidden; }
.theme-option__copy strong { font-size: .82rem; overflow-wrap: anywhere; }
.theme-option__copy small { color: currentColor; font-size: .68rem; opacity: .68; overflow-wrap: anywhere; }
.marketplace { color: var(--theme-text); }
.marketplace-hero,
.organization-card,
.state-card,
.news-card,
.platform-reviews,
.review-form,
.review-card {
  background: var(--theme-surface);
  border-color: var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
}
.marketplace-hero { background: linear-gradient(125deg, var(--theme-surface-strong), var(--theme-surface) 70%); }
.marketplace h1,
.marketplace h2,
.marketplace h3,
.marketplace strong { color: var(--theme-text); }
.marketplace h1,
.marketplace h2,
.marketplace h3 { font-family: var(--theme-heading-font); }
.marketplace-hero__description,
.organization-card__copy span,
.section-count,
.section-note,
.news-card p,
.review-card p,
.file-note,
.login-hint,
.marketplace-footer { color: var(--theme-muted); }
.connect-link,
.organization-card__action,
.review-count,
.marketplace-footer a { color: var(--theme-primary); }
.connect-link { background: var(--theme-primary); color: var(--theme-page); border-radius: var(--theme-radius); }
.organization-icon { background: var(--theme-surface-strong); border-color: var(--theme-border); color: var(--theme-primary); border-radius: var(--theme-radius); }
.news-card { border-inline-start-color: var(--theme-primary); }
.platform-review-form,
.review-form,
.review-card,
.news-card { border-color: var(--theme-border); }
.success-message { background: var(--theme-surface-strong); color: var(--theme-primary); }
@media (max-width: 900px) {
  .theme-options { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 600px) {
  .marketplace { gap: 1.5rem; }
  .connect-link { width: 100%; justify-content: center; }
  .theme-customizer { grid-template-columns: 1fr; }
  .theme-options { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>
