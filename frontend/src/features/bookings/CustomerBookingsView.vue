<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, CustomerPortalBooking } from '@/api/types'

interface CustomerBookingsResponse extends ApiResponse<CustomerPortalBooking[]> {
  meta: { total: number }
}

const bookings = ref<CustomerPortalBooking[]>([])
const loading = ref(true)
const error = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<CustomerBookingsResponse>('/customer/bookings')
    bookings.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить записи.').message
  } finally {
    loading.value = false
  }
}

function formatDate(booking: CustomerPortalBooking): string {
  return new Intl.DateTimeFormat('ru-RU', {
    dateStyle: 'long',
    timeStyle: 'short',
    timeZone: booking.timezone,
  }).format(new Date(booking.starts_at))
}

function statusLabel(status: CustomerPortalBooking['status']): string {
  const labels: Record<CustomerPortalBooking['status'], string> = {
    pending: 'Ожидает оплаты',
    confirmed: 'Подтверждена',
    completed: 'Завершена',
    cancelled: 'Отменена',
    no_show: 'Неявка',
  }

  return labels[status]
}

onMounted(load)
</script>

<template>
  <section class="customer-bookings">
    <header class="customer-bookings__header">
      <div>
        <p class="eyebrow">ЛИЧНЫЙ КАБИНЕТ</p>
        <h1>Мои записи</h1>
      </div>
    </header>

    <p v-if="loading" class="state-card" role="status">Загружаем записи…</p>
    <p v-else-if="error" class="page-error" role="alert">{{ error }}</p>
    <div v-else-if="bookings.length" class="customer-bookings__list">
      <article v-for="booking in bookings" :key="`${booking.organization_slug}-${booking.id}`" class="booking-card">
        <div class="booking-card__heading">
          <div>
            <h2>{{ booking.organization_name }}</h2>
            <p>
              {{ booking.service_name }}<span v-if="booking.staff_name"> · {{ booking.staff_name }}</span>
              <span v-if="booking.guest_count"> · {{ booking.guest_count }} гостей</span>
            </p>
          </div>
          <span class="booking-card__status">{{ statusLabel(booking.status) }}</span>
        </div>
        <p class="booking-card__date">{{ formatDate(booking) }}</p>
        <p v-if="booking.location_name" class="booking-card__location">{{ booking.location_name }}</p>
        <RouterLink
          class="booking-card__link"
          :to="{ name: 'booking', params: { tenantSlug: booking.organization_slug } }"
        >
          Страница организации →
        </RouterLink>
      </article>
    </div>
    <div v-else class="state-card">
      <p>Пока нет записей ни в одной организации.</p>
      <RouterLink :to="{ name: 'home', hash: '#services' }">Выбрать организацию</RouterLink>
    </div>
  </section>
</template>

<style scoped>
.customer-bookings {
  display: grid;
  gap: 1rem;
  margin: 0 auto;
  max-width: 76rem;
}

.customer-bookings__header,
.booking-card__heading {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  justify-content: space-between;
}

.customer-bookings__header > a,
.booking-card__link,
.state-card a {
  color: var(--theme-primary);
  font-weight: 700;
  text-decoration: none;
}

.customer-bookings__header h1,
.booking-card h2 {
  color: var(--theme-text);
  font-family: var(--theme-heading-font);
  margin: 0;
}

.customer-bookings__header h1 {
  font-size: clamp(1.7rem, 4vw, 2.4rem);
}

.eyebrow {
  color: var(--theme-muted);
  font-size: 0.7rem;
  font-weight: 800;
  letter-spacing: 0.15em;
  margin: 0 0 0.35rem;
}

.customer-bookings__list {
  display: grid;
  gap: 0.8rem;
}

.booking-card,
.state-card {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
  padding: clamp(1rem, 3vw, 1.4rem);
}

.booking-card h2 {
  font-size: 1.1rem;
}

.booking-card p {
  color: var(--theme-muted);
  margin: 0.35rem 0 0;
}

.booking-card__status {
  background: var(--theme-surface-strong);
  border-radius: var(--theme-radius);
  color: var(--theme-primary);
  font-size: 0.78rem;
  font-weight: 700;
  padding: 0.35rem 0.65rem;
}

.booking-card__date {
  font-weight: 650;
}

.booking-card__link {
  display: inline-block;
  margin-top: 0.85rem;
}

.state-card {
  color: var(--theme-muted);
  line-height: 1.5;
}

.state-card p {
  margin: 0 0 0.65rem;
}

.page-error {
  background: #fff1ef;
  border-radius: var(--theme-radius);
  color: #8d322c;
  margin: 0;
  padding: 0.8rem 1rem;
}
</style>
