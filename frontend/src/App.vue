<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse } from '@/api/types'
import BaseButton from '@/components/ui/BaseButton.vue'
import { connectSupportRealtime, type SupportRealtimeConnection } from '@/composables/useSupportRealtime'
import { useAuthStore } from '@/stores/auth'
import { useTenantStore } from '@/stores/tenant'
import { usePlatformAuthStore } from '@/stores/platformAuth'
import { useSupportUnreadStore } from '@/stores/supportUnread'
import { isTenantTelegramWebApp } from '@/composables/useTenantTelegramApp'

const auth = useAuthStore()
const tenant = useTenantStore()
const platformAuth = usePlatformAuthStore()
const supportUnread = useSupportUnreadStore()
const router = useRouter()
const isTelegramWebApp = computed(() => Boolean(window.Telegram?.WebApp))
const isTenantTelegramApp = computed(() => isTenantTelegramWebApp())
const mainTelegramUsername = ref('')
const isGlobalCustomer = computed(
  () => auth.user?.account_type === 'customer' && auth.role === 'customer',
)
const isPlatformRoute = computed(() =>
  router.currentRoute.value.name === 'platform-login'
  || router.currentRoute.value.matched.some((record) => record.meta.requiresPlatform),
)
const navigationReady = computed(() => {
  if (isPlatformRoute.value) return platformAuth.checked

  return (!tenant.slug || !tenant.loading) && (auth.initialized || auth.isAuthenticated)
})
const ready = computed(() => !tenant.loading)
const authError = ref('')
let supportRealtime: SupportRealtimeConnection | null = null
const bookingLocation = computed(() =>
  tenant.slug
    ? { name: 'booking', params: { tenantSlug: tenant.slug } }
    : { name: 'home' },
)
const reviewsLocation = computed(() => ({
  name: 'organization-reviews',
  params: { tenantSlug: tenant.slug ?? '' },
}))
const brandLocation = computed(() =>
  isTenantTelegramApp.value
    ? bookingLocation.value
    : isGlobalCustomer.value
      ? { name: 'home' }
      : bookingLocation.value,
)
const brandName = computed(() =>
  !isGlobalCustomer.value && tenant.tenant?.name
    ? tenant.tenant.name
    : 'Онлайн-запись',
)
const loginLocation = computed(() => tenant.slug
  ? { name: 'login', query: { tenant: tenant.slug } }
  : { name: 'login' })
const bookingsLocation = computed(() => ({
  name: 'my-bookings',
  params: { tenantSlug: tenant.slug ?? '' },
}))
const accountLocation = computed(() => (
  auth.role === 'customer'
    ? tenant.slug
      ? {
        name: 'customer-tenant-profile-personal',
        params: { tenantSlug: tenant.slug },
      }
      : { name: 'customer-profile-personal' }
    : {
      name: 'account',
      params: { tenantSlug: tenant.slug ?? '' },
    }
))
const managementLocation = computed(() => ({
  name: 'manage-dashboard',
  params: { tenantSlug: tenant.slug ?? '' },
}))
const specialistLocation = computed(() => ({
  name: 'specialist-calendar',
  params: { tenantSlug: tenant.slug ?? '' },
}))

async function loadMainTelegramBot(): Promise<void> {
  if (!isTenantTelegramApp.value) return

  try {
    const response = await api.get<ApiResponse<{ enabled: boolean; username: string | null }>>(
      '/auth/telegram/main/config',
    )
    mainTelegramUsername.value = response.data.data.enabled
      ? response.data.data.username ?? ''
      : ''
  } catch {
    mainTelegramUsername.value = ''
  }
}

async function openMainTelegramBot(): Promise<void> {
  if (!mainTelegramUsername.value) return

  const message = 'Перейти в главный бот сервиса? Текущее Mini App будет закрыто.'
  const proceed = (confirmed: boolean): void => {
    if (!confirmed) return
    const webApp = window.Telegram?.WebApp
    webApp?.openTelegramLink(`https://t.me/${mainTelegramUsername.value}`)
    webApp?.close()
  }

  if (window.Telegram?.WebApp?.showConfirm) {
    window.Telegram.WebApp.showConfirm(message, proceed)
  } else if (window.confirm(message)) {
    proceed(true)
  }
}

async function logout(): Promise<void> {
  authError.value = ''

  try {
    if (platformAuth.impersonating) {
      await platformAuth.stopImpersonation()
      auth.reset()
      await router.replace({ name: 'platform-organizations' })
      return
    }

    await auth.logout()
    await router.replace({ name: 'home' })
  } catch (error) {
    authError.value = getApiProblem(error, 'Не удалось завершить сеанс.').message
  }
}

async function stopImpersonation(): Promise<void> {
  authError.value = ''
  try {
    await platformAuth.stopImpersonation()
    auth.reset()
    await router.replace({ name: 'platform-organizations' })
  } catch (error) {
    authError.value = getApiProblem(error, 'Не удалось завершить режим входа.').message
  }
}

async function retryTenant(): Promise<void> {
  await tenant.load(true)
  if (tenant.tenant) await auth.loadCurrentUser()
}

watch(
  () => [tenant.slug, auth.user?.id, auth.role] as const,
  async ([tenantSlug, userId, role], _previous, onCleanup) => {
    supportRealtime?.close()
    supportRealtime = null
    supportUnread.reset()

    let active = true
    onCleanup(() => {
      active = false
    })

    if (!tenantSlug || !userId || !['customer', 'owner', 'manager'].includes(role ?? '')) return

    void supportUnread.refresh().catch((requestError: unknown) => {
      if (active) console.error('Unable to load unread support messages:', requestError)
    })

    try {
      const connection = await connectSupportRealtime(false, [{
        name: `support.user.${userId}`,
        onActivity: (activity) => {
          supportUnread.notifyActivity()
          const incomingActivity = activity.sender_type === 'platform_user'
          const readReceipt = activity.sender_type === 'user' && activity.activity === 'read'
          if (!incomingActivity && !readReceipt) return

          if (incomingActivity) {
            const currentRoute = router.currentRoute.value
            if (
              currentRoute.name === 'support-conversation'
              && Number(currentRoute.params.ticketId) === activity.ticket_id
            ) return
          }

          void supportUnread.refresh().catch((requestError: unknown) => {
            console.error('Unable to refresh unread support messages:', requestError)
          })
        },
        onError: () => {
          supportUnread.setRealtimeError('Не удалось подключиться к онлайн-обновлениям.')
        },
      }])
      if (!active) {
        connection?.close()
        return
      }

      if (!connection) {
        supportUnread.setRealtimeError('Онлайн-обновления сейчас недоступны.')
      } else {
        supportUnread.setRealtimeError('')
      }

      supportRealtime = connection
    } catch (requestError) {
      if (!active) return
      supportUnread.setRealtimeError(getApiProblem(requestError, 'Не удалось подключить онлайн-обновления.').message)
      console.error('Unable to connect to support notifications:', requestError)
    }
  },
  { immediate: true },
)

onBeforeUnmount(() => supportRealtime?.close())
onMounted(loadMainTelegramBot)
</script>

<template>
  <div class="app-shell" :class="{ 'app-shell--telegram': isTelegramWebApp }">
    <header class="site-header">
      <RouterLink class="brand" :to="brandLocation" aria-label="На главную">
        <span class="brand__mark" aria-hidden="true">b</span>
        <span class="brand__text">
          <strong>{{ brandName }}</strong>
          <small>Забота начинается со времени</small>
        </span>
      </RouterLink>

      <nav class="site-nav" aria-label="Главная навигация">
        <span v-if="!navigationReady" class="site-nav__status" role="status">
          Проверяем сессию…
        </span>
        <template v-else-if="isTenantTelegramApp && tenant.tenant">
          <RouterLink :to="bookingLocation">Записаться</RouterLink>
          <RouterLink :to="reviewsLocation">Отзывы</RouterLink>
          <RouterLink v-if="auth.role === 'customer'" :to="bookingsLocation">
            Мои записи
          </RouterLink>
          <RouterLink v-if="auth.role === 'staff'" :to="specialistLocation">
            Кабинет специалиста
          </RouterLink>
          <RouterLink v-if="auth.canManageTenant" :to="managementLocation">
            Управление
          </RouterLink>
          <RouterLink v-if="auth.isAuthenticated" :to="accountLocation">
            Профиль
          </RouterLink>
          <RouterLink v-if="!auth.isAuthenticated" :to="loginLocation">
            Войти в аккаунт
          </RouterLink>
          <BaseButton
            v-if="auth.isAuthenticated"
            class="site-nav__logout"
            variant="ghost"
            @click="logout"
          >
            Выйти
          </BaseButton>
          <BaseButton
            v-if="mainTelegramUsername"
            class="site-nav__main-bot"
            variant="secondary"
            @click="openMainTelegramBot"
          >
            Главный бот
          </BaseButton>
        </template>
        <template v-else-if="tenant.tenant">
          <RouterLink :to="bookingLocation">Записаться</RouterLink>
          <RouterLink :to="reviewsLocation">Отзывы</RouterLink>
          <RouterLink v-if="auth.role === 'customer'" :to="bookingsLocation">
            Мои записи
          </RouterLink>
          <RouterLink v-if="auth.role === 'customer'" :to="{ name: 'notifications', params: { tenantSlug: tenant.slug ?? '' } }">
            Уведомления
          </RouterLink>
          <RouterLink v-if="auth.role === 'customer' || auth.canManageTenant" class="site-nav__support" :to="{ name: 'support', params: { tenantSlug: tenant.slug ?? '' } }">
            Поддержка
            <span v-if="supportUnread.unreadCount" class="support-unread-badge" :aria-label="`${supportUnread.unreadCount} непрочитанных сообщений`">
              {{ supportUnread.unreadCount > 9 ? '9+' : supportUnread.unreadCount }}
            </span>
          </RouterLink>
          <RouterLink v-if="auth.role === 'staff'" :to="specialistLocation">
            Кабинет специалиста
          </RouterLink>
          <RouterLink v-if="auth.canManageTenant || !auth.isAuthenticated" :to="managementLocation">
            Управление
          </RouterLink>
          <RouterLink v-if="auth.isAuthenticated" :to="accountLocation">
            Профиль
          </RouterLink>
          <RouterLink v-if="!auth.isAuthenticated" :to="loginLocation">Войти</RouterLink>
          <template v-else>
            <span class="site-nav__user">{{ auth.user?.name }}</span>
            <BaseButton class="site-nav__logout" variant="ghost" @click="logout">Выйти</BaseButton>
          </template>
        </template>
        <template v-else-if="isGlobalCustomer">
          <RouterLink :to="bookingLocation">Записаться</RouterLink>
          <RouterLink :to="{ name: 'home', hash: '#services' }">Организации</RouterLink>
          <RouterLink :to="{ name: 'home', hash: '#news' }">Новости</RouterLink>
          <RouterLink :to="{ name: 'customer-profile-orders' }">Записи</RouterLink>
          <RouterLink :to="{ name: 'customer-profile-personal' }">Профиль</RouterLink>
          <span class="site-nav__user">{{ auth.user?.name }}</span>
          <BaseButton class="site-nav__logout" variant="ghost" @click="logout">Выйти</BaseButton>
        </template>
        <template v-else>
          <RouterLink :to="{ name: 'home', hash: '#services' }">Организации</RouterLink>
          <RouterLink :to="{ name: 'home', hash: '#news' }">Новости</RouterLink>
          <RouterLink :to="{ name: 'home', hash: '#platform-reviews' }">О платформе</RouterLink>
          <RouterLink :to="loginLocation">Войти</RouterLink>
          <RouterLink :to="{ name: 'organization-onboarding' }">Подключить организацию</RouterLink>
        </template>
      </nav>
    </header>

    <main class="site-main">
      <div v-if="platformAuth.impersonating" class="impersonation-banner" role="status">
        <span>Вы вошли в организацию в режиме платформенного доступа.</span>
        <BaseButton variant="secondary" @click="stopImpersonation">
          Завершить вход
        </BaseButton>
      </div>
      <div v-if="!ready" class="startup-card" role="status">Подключаемся к организации…</div>

      <section v-else-if="tenant.error" class="startup-card startup-card--error" role="alert">
        <p class="eyebrow">НАСТРОЙКА САЙТА</p>
        <h1>Пока не удаётся открыть запись</h1>
        <p>{{ tenant.error }}</p>
        <BaseButton variant="secondary" @click="retryTenant">Повторить</BaseButton>
        <RouterLink class="startup-card__home-link" :to="{ name: 'home' }">
          Вернуться к организациям
        </RouterLink>
      </section>

      <RouterView v-else />
      <p v-if="authError" class="site-alert" role="alert">{{ authError }}</p>
    </main>

    <footer v-if="tenant.tenant" class="site-footer">
      <span>{{ tenant.tenant?.name ?? 'Онлайн-запись' }}</span>
      <span>Время отображается в часовом поясе филиала</span>
    </footer>
  </div>
</template>

<style>
:root {
  color: #23352b;
  background: #f5f7f3;
  font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
  font-synthesis: none;
  font-weight: 400;
  text-rendering: optimizeLegibility;
}

* {
  box-sizing: border-box;
}

html {
  scrollbar-gutter: stable;
}

body {
  margin: 0;
  min-height: 100vh;
  min-height: 100dvh;
}

button,
input,
select,
textarea {
  font: inherit;
}

.password-input-wrap {
  position: relative;
  width: 100%;
}

button:focus-visible,
a:focus-visible,
input:focus-visible {
  outline: 3px solid #6a9884;
  outline-offset: 3px;
}

.app-shell {
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  min-height: 100dvh;
  min-height: var(--tg-viewport-stable-height, 100dvh);
}

.impersonation-banner {
  align-items: center;
  background: #fff3df;
  border: 1px solid #efd5a8;
  border-radius: 0.8rem;
  color: #694617;
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  justify-content: space-between;
  margin: 0 auto 1rem;
  max-width: 72rem;
  padding: 0.7rem 0.9rem;
}

.site-header {
  align-items: center;
  background: #fff;
  border-bottom: 1px solid #e8ede8;
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  padding: 0.8rem max(1.2rem, calc((100vw - 72rem) / 2));
}

.brand {
  align-items: center;
  color: inherit;
  display: flex;
  gap: 0.7rem;
  min-width: 0;
  text-decoration: none;
}

.brand__mark {
  align-items: center;
  background: #204c43;
  border-radius: 0.8rem;
  color: #f2f6ef;
  display: inline-flex;
  flex: 0 0 2.45rem;
  font-family: Georgia, serif;
  font-size: 1.65rem;
  font-style: italic;
  height: 2.45rem;
  justify-content: center;
}

.brand__text {
  display: grid;
  gap: 0.1rem;
  min-width: 0;
}

.brand__text strong {
  color: #20372b;
  font-size: 0.95rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.brand__text small {
  color: #829087;
  font-size: 0.72rem;
}

.site-nav {
  align-items: center;
  display: flex;
  gap: 0.4rem;
}

.site-nav__status {
  color: #829087;
  font-size: 0.85rem;
  padding: 0.65rem 0.8rem;
}

.site-nav > a {
  border-radius: 0.65rem;
  color: #597067;
  font-size: 0.9rem;
  font-weight: 650;
  padding: 0.65rem 0.8rem;
  text-decoration: none;
}

.site-nav > a:hover,
.site-nav > a.router-link-active {
  background: #f1f5f1;
  color: #204c43;
}

.site-nav > .site-nav__support {
  align-items: center;
  display: inline-flex;
  gap: 0.4rem;
}

.support-unread-badge {
  align-items: center;
  background: #c94b40;
  border-radius: 999px;
  color: #fff;
  display: inline-flex;
  font-size: 0.68rem;
  font-weight: 800;
  height: 1.15rem;
  justify-content: center;
  line-height: 1;
  min-width: 1.15rem;
  padding: 0 0.25rem;
}

.site-nav__user {
  color: #53665b;
  font-size: 0.88rem;
  max-width: 10rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.site-main {
  flex: 1;
  margin: 0 auto;
  max-width: 76rem;
  padding: 1rem 1.25rem 3rem;
  width: 100%;
}

.startup-card {
  background: #fff;
  border: 1px solid #e5ece5;
  border-radius: 1rem;
  color: #637168;
  line-height: 1.6;
  margin: 8vh auto;
  max-width: 38rem;
  padding: 2rem;
  text-align: center;
}

.startup-card--error {
  border-color: #e8d9d4;
}

.startup-card .eyebrow {
  color: #7a8c80;
  font-size: 0.7rem;
  font-weight: 800;
  letter-spacing: 0.15em;
}

.startup-card h1 {
  color: #243a2e;
  font-size: 1.7rem;
  letter-spacing: -0.035em;
  margin: 0.55rem 0;
}

.startup-card--error > p:not(.eyebrow) {
  margin: 0.55rem 0 1.15rem;
}

.startup-card__home-link {
  color: #285447;
  display: block;
  font-size: 0.88rem;
  font-weight: 700;
  margin-top: 1rem;
}

.site-alert {
  background: #fff1ef;
  border-radius: 0.7rem;
  color: #8d322c;
  margin: 1rem auto 0;
  max-width: 42rem;
  padding: 0.8rem 1rem;
}

.site-footer {
  align-items: center;
  border-top: 1px solid #e7ece7;
  color: #7b877e;
  display: flex;
  flex-wrap: wrap;
  font-size: 0.78rem;
  gap: 0.5rem 1rem;
  justify-content: space-between;
  padding: 1rem max(1.2rem, calc((100vw - 72rem) / 2));
}

@media (max-width: 540px) {
  .site-header {
    align-items: center;
    flex-wrap: wrap;
    padding: max(0.65rem, env(safe-area-inset-top))
      max(1rem, env(safe-area-inset-right))
      0.65rem
      max(1rem, env(safe-area-inset-left));
  }

  .brand__text small {
    display: none;
  }

  .site-nav {
    flex: 1 0 100%;
    gap: 0;
    max-width: 100%;
    overflow-x: auto;
    overscroll-behavior-x: contain;
    scrollbar-width: thin;
    white-space: nowrap;
  }

  .site-nav > a {
    align-items: center;
    display: inline-flex;
    flex: 0 0 auto;
    font-size: 0.8rem;
    font-weight: 650;
    justify-content: center;
    line-height: 1.2;
    padding: 0.6rem;
    min-height: 2.75rem;
  }

  .site-nav > .base-button.site-nav__logout {
    flex: 0 0 auto;
    align-self: center;
    height: 2.75rem;
    min-height: 2.75rem;
    margin-left: 0;
    padding: 0.6rem;
    font-size: 0.8rem;
    font-weight: 650;
    justify-content: center;
    line-height: 1.2;
  }

  .site-nav__user {
    display: none;
  }

  .site-main {
    padding: 0.7rem max(0.8rem, env(safe-area-inset-right)) 2rem
      max(0.8rem, env(safe-area-inset-left));
  }

  .site-footer {
    align-items: flex-start;
    flex-direction: column;
    padding: 0.9rem max(1rem, env(safe-area-inset-right))
      max(0.9rem, env(safe-area-inset-bottom))
      max(1rem, env(safe-area-inset-left));
  }
}

@media (max-width: 760px) {
  .site-header {
    flex-wrap: wrap;
  }

  .site-nav {
    flex: 1 0 100%;
    justify-content: flex-start;
    max-width: 100%;
    overflow-x: auto;
    overscroll-behavior-x: contain;
    scrollbar-width: thin;
    white-space: nowrap;
  }
}

@media (max-width: 540px) {
  button,
  input,
  select,
  textarea,
  .site-nav > a {
    min-height: 2.75rem;
  }

  input,
  select,
  textarea {
    font-size: 16px;
  }

  .app-shell--telegram .site-header {
    padding-left: max(0.75rem, env(safe-area-inset-left));
    padding-right: max(0.75rem, env(safe-area-inset-right));
  }

  .app-shell--telegram .site-main {
    padding-bottom: max(1rem, env(safe-area-inset-bottom));
  }

  .app-shell--telegram .site-header {
    padding-top: max(0.65rem, env(safe-area-inset-top));
  }

  .app-shell--telegram .site-footer {
    display: none;
  }
}
</style>
