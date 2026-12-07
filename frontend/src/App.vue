<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, OrganizationPageContent, UserNotification } from '@/api/types'
import BaseButton from '@/components/ui/BaseButton.vue'
import { connectSupportRealtime, type SupportRealtimeConnection } from '@/composables/useSupportRealtime'
import { useAuthStore } from '@/stores/auth'
import { useTenantStore } from '@/stores/tenant'
import { usePlatformAuthStore } from '@/stores/platformAuth'
import { useSupportUnreadStore } from '@/stores/supportUnread'
import { useOrganizationChatUnreadStore } from '@/stores/organizationChatUnread'
import { useUserNotificationsStore } from '@/stores/userNotifications'
import { isTenantTelegramWebApp } from '@/composables/useTenantTelegramApp'
import { getSavedSiteTheme, type SiteTheme } from '@/composables/useSiteTheme'

const auth = useAuthStore()
const tenant = useTenantStore()
const platformAuth = usePlatformAuthStore()
const supportUnread = useSupportUnreadStore()
const organizationChatUnread = useOrganizationChatUnreadStore()
const userNotifications = useUserNotificationsStore()
const router = useRouter()
const isOrganizationEditorRoute = computed(
  () => router.currentRoute.value.name === 'manage-organization-page',
)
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
let organizationChatRealtime: SupportRealtimeConnection | null = null
let tenantThemeRequest = 0
const organizationTheme = ref<SiteTheme>('standard')
const notificationToasts = ref<Array<{ id: number; message: string }>>([])
let notificationToastSequence = 0
const combinedUnreadCount = computed(
  () => userNotifications.unreadCount + organizationChatUnread.unreadCount,
)

function showNotificationToast(message: string): void {
  const id = ++notificationToastSequence
  notificationToasts.value.push({ id, message })
  window.setTimeout(() => {
    notificationToasts.value = notificationToasts.value.filter((toast) => toast.id !== id)
  }, 6500)
}

function dismissNotificationToast(id: number): void {
  notificationToasts.value = notificationToasts.value.filter((toast) => toast.id !== id)
}

watch(
  () => tenant.slug,
  async (slug) => {
    const requestId = ++tenantThemeRequest
    if (!slug) {
      organizationTheme.value = 'standard'
      return
    }

    organizationTheme.value = 'standard'
    try {
      const response = await api.get<ApiResponse<OrganizationPageContent>>('/organization-page')
      if (requestId !== tenantThemeRequest || tenant.slug !== slug) return

      organizationTheme.value = response.data.data.theme
    } catch (requestError) {
      if (requestId !== tenantThemeRequest || tenant.slug !== slug) return
      console.error('Unable to load organization page theme:', requestError)
    }
  },
  { immediate: true },
)
watch(
  () => [
    tenant.slug,
    router.currentRoute.value.name,
    auth.role,
    auth.user?.account_type,
    auth.user?.use_organization_theme,
    auth.user?.adapt_interface_to_organization,
    organizationTheme.value,
  ] as const,
  ([
    slug,
    routeName,
    role,
    accountType,
    useOrganizationTheme,
    adaptInterfaceToOrganization,
    currentOrganizationTheme,
  ]) => {
    if (!slug) {
      document.documentElement.dataset.siteTheme = accountType === 'organization'
        ? 'standard'
        : getSavedSiteTheme()
      return
    }

    const alwaysOrganizationThemed = routeName === 'organization-home' || routeName === 'booking'
    if (alwaysOrganizationThemed) {
      document.documentElement.dataset.siteTheme = currentOrganizationTheme
    } else if (role === 'customer') {
      document.documentElement.dataset.siteTheme = useOrganizationTheme
        ? currentOrganizationTheme
        : getSavedSiteTheme()
    } else if (accountType === 'organization') {
      if (!adaptInterfaceToOrganization) {
        document.documentElement.dataset.siteTheme = 'standard'
      } else if (routeName !== 'manage-organization-page') {
        document.documentElement.dataset.siteTheme = currentOrganizationTheme
      }
    } else {
      document.documentElement.dataset.siteTheme = currentOrganizationTheme
    }
  },
  { immediate: true },
)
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
  tenant.slug
    ? { name: 'organization-home', params: { tenantSlug: tenant.slug } }
    : { name: 'home' },
)
const brandName = computed(() =>
  !isGlobalCustomer.value && tenant.tenant?.name
    ? tenant.tenant.name
    : 'Онлайн-запись',
)
const brandIconUrl = computed(() => tenant.tenant?.icon_url ?? null)
const brandIconFailed = ref(false)
const brandSlogan = computed(() =>
  tenant.tenant?.slogan?.trim() || 'Забота начинается со времени',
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

watch(brandIconUrl, () => {
  brandIconFailed.value = false
})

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

watch(
  () => [tenant.slug, tenant.tenant?.id, auth.user?.id, auth.role] as const,
  async ([tenantSlug, tenantId, userId, role], _previous, onCleanup) => {
    organizationChatRealtime?.close()
    organizationChatRealtime = null
    organizationChatUnread.reset()

    let active = true
    onCleanup(() => {
      active = false
    })

    if (!tenantSlug || !tenantId || !userId || !['customer', 'owner', 'manager'].includes(role ?? '')) return

    void organizationChatUnread.refresh().catch((requestError: unknown) => {
      if (active) console.error('Unable to load organization chat unread count:', requestError)
    })

    const channelNames = role === 'customer'
      ? [`organization-chat.user.${userId}`]
      : [`organization-chat.tenant.${tenantId}`, `organization-chat.user.${userId}`]
    try {
      const connection = await connectSupportRealtime(false, channelNames.map((name) => ({
        name,
        onActivity: (activity) => {
          organizationChatUnread.notifyActivity()
          if (
            activity.activity === 'message'
            && activity.sender_id !== userId
            && userNotifications.browserToastsEnabled
          ) {
            showNotificationToast('Новое сообщение в чате организации.')
          }
          void organizationChatUnread.refresh().catch((requestError: unknown) => {
            console.error('Unable to refresh organization chat unread count:', requestError)
          })
        },
        onError: () => console.error('Unable to subscribe to organization chat activity.'),
      })))
      if (!active) {
        connection?.close()
        return
      }
      organizationChatRealtime = connection
    } catch (requestError) {
      if (active) console.error('Unable to connect to organization chat notifications:', requestError)
    }
  },
  { immediate: true },
)

watch(
  () => [tenant.slug, auth.user?.id, auth.role] as const,
  ([tenantSlug, userId, role], _previous, onCleanup) => {
    userNotifications.reset()
    notificationToasts.value = []
    let active = true
    let initialized = false
    let pollTimer: number | undefined
    const seenIds = new Set<number>()

    onCleanup(() => {
      active = false
      if (pollTimer !== undefined) window.clearInterval(pollTimer)
    })

    if (!tenantSlug || !userId || !['customer', 'owner', 'manager', 'staff'].includes(role ?? '')) {
      return
    }

    void userNotifications.loadPreferences().catch((requestError: unknown) => {
      if (active) console.error('Unable to load notification preferences:', requestError)
    })

    const pollNotifications = async (): Promise<void> => {
      try {
        const response = await api.get<ApiResponse<UserNotification[]>>('/notifications')
        if (!active) return

        const rows = response.data.data
        if (!initialized) {
          rows.forEach((notification) => seenIds.add(notification.id))
          initialized = true
        } else {
          const newNotifications = rows
            .filter((notification) => !seenIds.has(notification.id))
            .reverse()
          for (const notification of newNotifications) {
            seenIds.add(notification.id)
            if (!notification.read_at && userNotifications.browserToastsEnabled) {
              showNotificationToast(notification.message)
            }
          }
        }

        await userNotifications.refresh()
      } catch (requestError) {
        if (active) console.error('Unable to refresh user notifications:', requestError)
      }
    }

    void pollNotifications()
    pollTimer = window.setInterval(() => {
      void pollNotifications()
    }, 30000)
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  supportRealtime?.close()
  organizationChatRealtime?.close()
})
onMounted(() => {
  loadMainTelegramBot()
})
</script>

<template>
  <div class="app-shell" :class="{ 'app-shell--telegram': isTelegramWebApp }">
    <header class="site-header">
      <RouterLink class="brand" :to="brandLocation" aria-label="На главную">
        <span
          v-if="brandIconUrl && !brandIconFailed"
          class="brand__mark brand__mark--image"
          aria-hidden="true"
        >
          <img :src="brandIconUrl" alt="" @error="brandIconFailed = true">
        </span>
        <span v-else class="brand__mark" aria-hidden="true">b</span>
        <span class="brand__text">
          <strong>{{ brandName }}</strong>
          <small>{{ brandSlogan }}</small>
        </span>
      </RouterLink>

      <nav class="site-nav" aria-label="Главная навигация">
        <span v-if="!navigationReady" class="site-nav__status" role="status">
          Проверяем сессию…
        </span>
        <template v-else-if="isTenantTelegramApp && tenant.tenant">
          <RouterLink :to="{ name: 'organization-home', params: { tenantSlug: tenant.slug ?? '' } }">
            Главная
          </RouterLink>
          <RouterLink :to="bookingLocation">Записаться</RouterLink>
          <RouterLink :to="reviewsLocation">Отзывы</RouterLink>
          <RouterLink v-if="auth.role === 'customer'" :to="bookingsLocation">
            Мои записи
          </RouterLink>
          <RouterLink
            v-if="auth.role === 'customer'"
            class="site-nav__chat"
            :to="{ name: 'organization-chat', params: { tenantSlug: tenant.slug ?? '' } }"
          >
            Чат
            <span
              v-if="organizationChatUnread.unreadCount"
              class="support-unread-badge"
              :aria-label="`${organizationChatUnread.unreadCount} непрочитанных сообщений`"
            >
              {{ organizationChatUnread.unreadCount > 9 ? '9+' : organizationChatUnread.unreadCount }}
            </span>
          </RouterLink>
          <RouterLink v-if="auth.isAuthenticated" class="site-nav__notifications" :to="{ name: 'notifications', params: { tenantSlug: tenant.slug ?? '' } }">
            Уведомления
            <span v-if="combinedUnreadCount" class="support-unread-badge">
              {{ combinedUnreadCount > 9 ? '9+' : combinedUnreadCount }}
            </span>
          </RouterLink>
          <RouterLink v-if="auth.role === 'staff'" :to="specialistLocation">
            Кабинет специалиста
          </RouterLink>
          <RouterLink class="site-nav__management" v-if="auth.canManageTenant" :to="managementLocation">
            Управление
            <span
              v-if="combinedUnreadCount"
              class="support-unread-badge"
              :aria-label="`${combinedUnreadCount} непрочитанных уведомлений и сообщений`"
            >
              {{ combinedUnreadCount > 9 ? '9+' : combinedUnreadCount }}
            </span>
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
          <RouterLink :to="{ name: 'organization-home', params: { tenantSlug: tenant.slug ?? '' } }">
            Главная
          </RouterLink>
          <RouterLink :to="bookingLocation">Записаться</RouterLink>
          <RouterLink :to="reviewsLocation">Отзывы</RouterLink>
          <RouterLink v-if="auth.role === 'customer'" :to="bookingsLocation">
            Мои записи
          </RouterLink>
          <RouterLink
            v-if="auth.role === 'customer'"
            class="site-nav__chat"
            :to="{ name: 'organization-chat', params: { tenantSlug: tenant.slug ?? '' } }"
          >
            Чат
            <span v-if="organizationChatUnread.unreadCount" class="support-unread-badge">
              {{ organizationChatUnread.unreadCount > 9 ? '9+' : organizationChatUnread.unreadCount }}
            </span>
          </RouterLink>
          <RouterLink v-if="auth.isAuthenticated" class="site-nav__notifications" :to="{ name: 'notifications', params: { tenantSlug: tenant.slug ?? '' } }">
            Уведомления
            <span v-if="combinedUnreadCount" class="support-unread-badge">
              {{ combinedUnreadCount > 9 ? '9+' : combinedUnreadCount }}
            </span>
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
          <RouterLink
            v-if="auth.canManageTenant || !auth.isAuthenticated"
            :class="{ 'site-nav__management': auth.canManageTenant }"
            :to="managementLocation"
          >
            Управление
            <span
              v-if="auth.canManageTenant && combinedUnreadCount"
              class="support-unread-badge"
              :aria-label="`${combinedUnreadCount} непрочитанных уведомлений и сообщений`"
            >
              {{ combinedUnreadCount > 9 ? '9+' : combinedUnreadCount }}
            </span>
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
          <RouterLink :to="{ name: 'directory' }">Организации</RouterLink>
          <RouterLink :to="{ name: 'news' }">Новости</RouterLink>
          <RouterLink :to="{ name: 'customer-profile-orders' }">Записи</RouterLink>
          <RouterLink :to="{ name: 'customer-profile-personal' }">Профиль</RouterLink>
          <span class="site-nav__user">{{ auth.user?.name }}</span>
          <BaseButton class="site-nav__logout" variant="ghost" @click="logout">Выйти</BaseButton>
        </template>
        <template v-else>
          <RouterLink :to="{ name: 'directory' }">Организации</RouterLink>
          <RouterLink :to="{ name: 'news' }">Новости</RouterLink>
          <RouterLink :to="{ name: 'home', hash: '#platform-reviews' }">О платформе</RouterLink>
          <RouterLink :to="loginLocation">Войти</RouterLink>
          <RouterLink :to="{ name: 'organization-onboarding' }">Подключить организацию</RouterLink>
        </template>
      </nav>
    </header>

    <main class="site-main" :class="{ 'site-main--organization-editor': isOrganizationEditorRoute }">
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
      <div class="site-footer__brand">
        <strong>Booking SaaS</strong>
        <p>Сервис онлайн-записи для организаций и их клиентов.</p>
        <small>Сервис создан в 2026 году</small>
      </div>
      <div class="site-footer__author">
        <strong>Автор сервиса</strong>
        <a href="https://t.me/The_Ivers" target="_blank" rel="noopener noreferrer">@The_Ivers в Telegram</a>
        <a href="mailto:wlad2000vita@gmail.com">wlad2000vita@gmail.com</a>
        <a href="https://github.com/TIvers" target="_blank" rel="noopener noreferrer">github.com/TIvers</a>
      </div>
    </footer>

    <aside v-if="notificationToasts.length" class="notification-toasts" aria-live="polite" aria-label="Новые уведомления">
      <article v-for="toast in notificationToasts" :key="toast.id" class="notification-toast">
        <p>{{ toast.message }}</p>
        <button type="button" aria-label="Закрыть уведомление" @click="dismissNotificationToast(toast.id)">
          ×
        </button>
      </article>
    </aside>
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

:root,
:root[data-site-theme="standard"],
[data-site-theme="standard"] {
  --theme-page: #f5f7f3;
  --theme-surface: #ffffff;
  --theme-surface-strong: #f1f5f1;
  --theme-text: #23352b;
  --theme-muted: #66776c;
  --theme-primary: #204c43;
  --theme-accent: #c88716;
  --theme-border: #e2e8e2;
  --theme-header: #ffffff;
  --theme-radius: .8rem;
  --theme-shadow: none;
  --theme-heading-font: Inter, ui-sans-serif, system-ui, sans-serif;
  --theme-body-font: Inter, ui-sans-serif, system-ui, -apple-system, sans-serif;
}

:root[data-site-theme="editorial"],
[data-site-theme="editorial"] {
  --theme-page: #f1eee5;
  --theme-surface: #fffef9;
  --theme-surface-strong: #e7ece6;
  --theme-text: #23352b;
  --theme-muted: #66776c;
  --theme-primary: #31574e;
  --theme-accent: #c88716;
  --theme-border: #dfe5dc;
  --theme-header: rgba(255, 254, 249, 0.96);
  --theme-radius: 1.1rem;
  --theme-shadow: 0 18px 50px rgba(51, 70, 58, 0.08);
  --theme-heading-font: Georgia, "Times New Roman", serif;
  --theme-body-font: Inter, ui-sans-serif, system-ui, sans-serif;
}

:root[data-site-theme="dark-bento"],
[data-site-theme="dark-bento"] {
  --theme-page: #071226;
  --theme-surface: #101b31;
  --theme-surface-strong: #17263f;
  --theme-text: #edf4ff;
  --theme-muted: #9aa8bc;
  --theme-primary: #d8ff5f;
  --theme-accent: #d8ff5f;
  --theme-border: #263957;
  --theme-header: rgba(7, 18, 38, 0.96);
  --theme-radius: 1.35rem;
  --theme-shadow: 0 18px 42px rgba(0, 0, 0, 0.28);
  --theme-heading-font: Inter, ui-sans-serif, system-ui, sans-serif;
  --theme-body-font: Inter, ui-sans-serif, system-ui, sans-serif;
}

:root[data-site-theme="friendly"],
[data-site-theme="friendly"] {
  --theme-page: #edf8f6;
  --theme-surface: #fffdf8;
  --theme-surface-strong: #d9eeea;
  --theme-text: #1f3f49;
  --theme-muted: #667d82;
  --theme-primary: #315b63;
  --theme-accent: #f3a7a8;
  --theme-border: #cfe2df;
  --theme-header: rgba(255, 253, 248, 0.96);
  --theme-radius: 1.65rem;
  --theme-shadow: 0 14px 38px rgba(76, 126, 124, 0.12);
  --theme-heading-font: "Trebuchet MS", Inter, ui-sans-serif, system-ui, sans-serif;
  --theme-body-font: "Trebuchet MS", Inter, ui-sans-serif, system-ui, sans-serif;
}

:root[data-site-theme="brutal"],
[data-site-theme="brutal"] {
  --theme-page: #f5f1df;
  --theme-surface: #fffdf2;
  --theme-surface-strong: #f4cf2f;
  --theme-text: #171717;
  --theme-muted: #515151;
  --theme-primary: #171717;
  --theme-accent: #f4cf2f;
  --theme-border: #171717;
  --theme-header: #fffdf2;
  --theme-radius: 0;
  --theme-shadow: 6px 6px 0 #171717;
  --theme-heading-font: Impact, "Arial Black", Inter, sans-serif;
  --theme-body-font: Inter, "Segoe UI", Arial, sans-serif;
}

:root[data-site-theme="dark-bento"] .marketplace {
  gap: 1.5rem;
}
:root[data-site-theme="dark-bento"] .marketplace-hero {
  align-items: stretch;
  background:
    linear-gradient(90deg, transparent 68%, var(--theme-surface-strong) 68%);
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(13rem, .72fr);
  min-height: 18rem;
}
:root[data-site-theme="dark-bento"] .marketplace-hero::after {
  align-content: center;
  background: var(--theme-surface-strong);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  content: "24 ч  ·  2 ч";
  display: grid;
  font-size: 1.35rem;
  font-weight: 850;
  margin: 0;
  place-content: center;
  white-space: nowrap;
}
:root[data-site-theme="dark-bento"] .marketplace-hero h1 {
  max-width: 48rem;
}
:root[data-site-theme="dark-bento"] .marketplace-hero h1::after {
  content: " доверяете";
  color: var(--theme-primary);
}
:root[data-site-theme="dark-bento"] .organization-grid {
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: .75rem;
}
:root[data-site-theme="dark-bento"] .organization-card {
  background: var(--theme-surface-strong);
  min-height: 12rem;
}
:root[data-site-theme="dark-bento"] .organization-card__main {
  align-items: flex-start;
  flex-direction: column;
  justify-content: space-between;
}
:root[data-site-theme="dark-bento"] .organization-card__action {
  color: var(--theme-primary);
}
:root[data-site-theme="dark-bento"] .news-list {
  grid-template-columns: minmax(1.35fr, 1fr) 1fr;
}
:root[data-site-theme="dark-bento"] .news-card {
  border: 1px solid var(--theme-border);
  border-inline-start: 0;
  min-height: 13rem;
}
:root[data-site-theme="dark-bento"] .news-card:first-child {
  background: var(--theme-surface-strong);
}
:root[data-site-theme="dark-bento"] .platform-reviews {
  grid-template-columns: minmax(0, 1.2fr) minmax(18rem, .8fr);
  align-items: start;
}
:root[data-site-theme="dark-bento"] .platform-review-list {
  grid-column: 1 / -1;
}

:root[data-site-theme="friendly"] .marketplace {
  gap: 2.5rem;
}
:root[data-site-theme="friendly"] .marketplace-hero {
  background: transparent;
  border: 0;
  box-shadow: none;
  display: grid;
  justify-items: center;
  text-align: center;
  min-height: 19rem;
  place-content: center;
}
:root[data-site-theme="friendly"] .marketplace-hero h1 {
  font-size: clamp(2.3rem, 5vw, 4rem);
  max-width: 52rem;
}
:root[data-site-theme="friendly"] .marketplace-hero .eyebrow {
  background: #fff;
  border: 1px solid #f2c4c5;
  border-radius: 999px;
  padding: .35rem .7rem;
}
:root[data-site-theme="friendly"] .connect-link {
  background: #315b63;
  border: 1px solid #315b63;
  color: #fff;
  border-radius: 999px;
}
:root[data-site-theme="friendly"] .organization-grid {
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1.25rem;
}
:root[data-site-theme="friendly"] .organization-card {
  border: 0;
  border-radius: 2rem;
  min-height: 14rem;
}
:root[data-site-theme="friendly"] .organization-card:nth-child(3n + 1),
:root[data-site-theme="friendly"] .organization-card:nth-child(odd) {
  background: #d9eeea;
}
:root[data-site-theme="friendly"] .organization-card:nth-child(even) {
  background: #f6cfd0;
}
:root[data-site-theme="friendly"] .booking-page .staff-card {
  display: grid;
  grid-template-columns: 2.65rem minmax(0, 1fr) 2.65rem;
}
:root[data-site-theme="friendly"] .booking-page .staff-card__content {
  text-align: center;
}
:root[data-site-theme="friendly"] .booking-page .staff-card__check {
  justify-self: end;
  margin-left: 0;
}
:root[data-site-theme="friendly"] .organization-card__main {
  flex-direction: column;
  align-items: flex-start;
}
:root[data-site-theme="friendly"] .organization-icon {
  background: #fff;
  border: 0;
  border-radius: 50%;
}
:root[data-site-theme="friendly"] .news-list {
  grid-template-columns: 1fr;
}
:root[data-site-theme="friendly"] .news-card {
  border: 1px solid #d6e5e1;
  border-inline-start: 0;
  border-radius: 2rem;
  background: #fffdf8;
}
:root[data-site-theme="friendly"] .platform-reviews {
  border: 0;
  border-radius: 2rem;
  background: linear-gradient(90deg, #d9eeea 48%, #fffdf8 48%);
}

:root[data-site-theme="editorial"] .marketplace-hero {
  background: transparent;
  border: 0;
  border-bottom: 1px solid var(--theme-border);
  border-radius: 0;
  box-shadow: none;
  display: grid;
  grid-template-columns: minmax(0, 1.25fr) minmax(16rem, .75fr);
  align-items: end;
  min-height: 17rem;
  padding: 2.25rem 0 1.5rem;
}
:root[data-site-theme="editorial"] .marketplace-hero h1 {
  font-family: var(--theme-heading-font);
  font-size: clamp(3rem, 6vw, 5.5rem);
  line-height: .88;
  letter-spacing: -.055em;
  font-weight: 700;
  max-width: 44rem;
}
:root[data-site-theme="editorial"] .marketplace-hero h1 span,
:root[data-site-theme="editorial"] .marketplace-hero h1 em {
  font-style: italic;
  color: var(--theme-primary);
}
:root[data-site-theme="editorial"] .marketplace-hero__description {
  border-top: 0;
  font-size: .96rem;
  max-width: 24rem;
}
:root[data-site-theme="editorial"] .theme-customizer {
  border: 0;
  border-bottom: 1px solid var(--theme-border);
  border-radius: 0;
  box-shadow: none;
  background: transparent;
}
:root[data-site-theme="editorial"] .organization-grid {
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1.25rem;
}
:root[data-site-theme="editorial"] .organization-card {
  border-radius: var(--theme-radius);
  min-height: 12.5rem;
}
:root[data-site-theme="editorial"] .organization-card strong,
:root[data-site-theme="editorial"] .section-heading h2,
:root[data-site-theme="editorial"] .platform-reviews h2,
:root[data-site-theme="editorial"] .news-card h3 {
  font-family: var(--theme-heading-font);
}
:root[data-site-theme="editorial"] .news-list {
  grid-template-columns: 1fr;
}
:root[data-site-theme="editorial"] .news-card {
  border: 0;
  border-radius: 1.1rem;
  background: var(--theme-primary);
  color: var(--theme-page);
  display: grid;
  grid-template-columns: minmax(12rem, .75fr) 1.25fr;
  gap: 1.5rem;
  min-height: 15rem;
  border-inline-start: 0;
}
:root[data-site-theme="editorial"] .news-card h3,
:root[data-site-theme="editorial"] .news-card p,
:root[data-site-theme="editorial"] .news-card time {
  color: var(--theme-page);
}
:root[data-site-theme="editorial"] .platform-reviews {
  grid-template-columns: minmax(0, 1fr) minmax(20rem, .75fr);
  align-items: center;
}

:root[data-site-theme="brutal"] .marketplace {
  gap: 2.75rem;
}
:root[data-site-theme="brutal"] .marketplace-hero {
  background: transparent;
  border: 0;
  box-shadow: none;
  display: grid;
  grid-template-columns: minmax(0, 1.75fr) minmax(16rem, .7fr);
  align-items: end;
  padding: 2.5rem 0 1.25rem;
  border-bottom: 3px solid var(--theme-border);
}
:root[data-site-theme="brutal"] .marketplace-hero h1 {
  font-family: Impact, "Arial Black", sans-serif;
  font-size: clamp(3rem, 7vw, 5.8rem);
  line-height: .88;
  text-transform: uppercase;
  max-width: 48rem;
  text-decoration: underline 12px var(--theme-accent);
  text-decoration-skip-ink: none;
  text-underline-offset: -3px;
}
:root[data-site-theme="brutal"] .section-heading h2,
:root[data-site-theme="brutal"] .platform-reviews h2 {
  font-family: Impact, "Arial Black", sans-serif;
  text-transform: uppercase;
  font-size: clamp(2rem, 4vw, 3.25rem);
}
:root[data-site-theme="brutal"] .organization-grid {
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1.25rem;
}
:root[data-site-theme="brutal"] .organization-card {
  border: 3px solid var(--theme-border);
  box-shadow: 8px 8px 0 var(--theme-border);
  border-radius: 0;
}
:root[data-site-theme="brutal"] .organization-card__action {
  border-top: 2px solid var(--theme-border);
  font-family: "Courier New", monospace;
  text-transform: uppercase;
}
:root[data-site-theme="brutal"] .news-card,
:root[data-site-theme="brutal"] .platform-reviews,
:root[data-site-theme="brutal"] .review-card {
  border: 3px solid var(--theme-border);
  border-radius: 0;
  box-shadow: 8px 8px 0 var(--theme-border);
}
:root[data-site-theme="brutal"] .news-card {
  border-inline-start: 3px solid var(--theme-border);
  background: var(--theme-accent);
}
:root[data-site-theme="brutal"] .platform-reviews {
  grid-template-columns: 1fr 1fr;
  background: var(--theme-surface);
}
:root[data-site-theme="brutal"] .profile-layout__menu,
:root[data-site-theme="brutal"] .account-card,
:root[data-site-theme="brutal"] .booking-card,
:root[data-site-theme="brutal"] .customer-bookings .state-card {
  border: 3px solid var(--theme-border);
  border-radius: 0;
  box-shadow: 8px 8px 0 var(--theme-border);
}
:root[data-site-theme="brutal"] .booking-page *,
:root[data-site-theme="brutal"] .booking-page *::before,
:root[data-site-theme="brutal"] .booking-page *::after {
  border-radius: 0;
}
:root[data-site-theme="brutal"] .booking-hero::before {
  background: var(--theme-accent);
}
:root[data-site-theme="brutal"] .booking-hero {
  color: var(--theme-text);
}
:root[data-site-theme="brutal"] .booking-page .primary-button,
:root[data-site-theme="brutal"] .booking-page .service-card__select {
  background: var(--theme-accent);
  border: 2px solid var(--theme-border);
  box-shadow: 4px 4px 0 var(--theme-border);
  color: var(--theme-text);
  font-family: var(--theme-body-font);
  text-transform: uppercase;
}
:root[data-site-theme="brutal"] .booking-page h1,
:root[data-site-theme="brutal"] .booking-page h2 {
  font-family: var(--theme-heading-font);
}
:root[data-site-theme="brutal"] .booking-page .stepper__item,
:root[data-site-theme="brutal"] .booking-page .section-heading__subtitle,
:root[data-site-theme="brutal"] .booking-page .section-heading__meta,
:root[data-site-theme="brutal"] .booking-page .service-card__description,
:root[data-site-theme="brutal"] .booking-page .service-card__duration,
:root[data-site-theme="brutal"] .booking-page .service-card__deposit,
:root[data-site-theme="brutal"] .booking-page .date-field span,
:root[data-site-theme="brutal"] .booking-page .slot-message,
:root[data-site-theme="brutal"] .booking-page .timezone-note,
:root[data-site-theme="brutal"] .booking-page .staff-card__content small {
  color: #404a43;
}
:root[data-site-theme="brutal"] .booking-page .stepper__item--active,
:root[data-site-theme="brutal"] .booking-page .stepper__item--done {
  color: var(--theme-primary);
}
:root[data-site-theme="brutal"] .booking-page .slot-message--error {
  color: #8d322c;
}
:root[data-site-theme="brutal"] .booking-page .stepper__label {
  font-weight: 750;
}
:root[data-site-theme="brutal"] .profile-layout__menu a.router-link-active,
:root[data-site-theme="brutal"] .booking-card__status {
  background: var(--theme-accent);
  border: 2px solid var(--theme-border);
  border-radius: 0;
  color: var(--theme-text);
}
:root[data-site-theme="brutal"] .field input {
  border: 2px solid var(--theme-border);
  border-radius: 0;
}
:root[data-site-theme="brutal"] .base-button.base-button {
  border: 2px solid var(--theme-border);
  border-radius: 0;
  box-shadow: 4px 4px 0 var(--theme-border);
  font-family: var(--theme-body-font);
  text-transform: uppercase;
}
:root[data-site-theme="brutal"] .base-button.base-button--primary {
  background: var(--theme-accent);
  color: var(--theme-text);
}
:root[data-site-theme="brutal"] .base-button.base-button--secondary {
  background: var(--theme-surface);
  color: var(--theme-text);
}
:root[data-site-theme="brutal"] .connect-link {
  border: 2px solid var(--theme-border);
  border-radius: 0;
  box-shadow: 5px 5px 0 var(--theme-border);
  background: var(--theme-accent);
  color: var(--theme-text);
  text-transform: uppercase;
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
  background: var(--theme-page);
  color: var(--theme-text);
  font-family: var(--theme-body-font);
  transition: background-color 420ms ease, color 420ms ease;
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

.site-theme-transition,
.page-cube-transition {
  inset: 0;
  pointer-events: none;
  position: fixed;
  z-index: 99999;
}

.page-cube-transition {
  display: grid;
  overflow: hidden;
}

.page-cube-transition__cube {
  background: #101512;
  border: 0;
  box-shadow: 0 0 0 1px #101512;
  min-width: 0;
  min-height: 0;
  will-change: transform, opacity;
}

.page-cube-transition--exit .page-cube-transition__cube {
  animation: cube-cover 280ms cubic-bezier(.55,.05,.35,1) both;
}

.page-cube-transition--enter .page-cube-transition__cube {
  animation: cube-reveal 280ms cubic-bezier(.55,.05,.35,1) both;
}

@keyframes cube-cover {
  0% { opacity: 0; transform: scale(.02); }
  100% { opacity: 1; transform: scale(1); }
}

@keyframes cube-reveal {
  0% { opacity: 1; transform: scale(1); }
  100% { opacity: 0; transform: scale(.02); }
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
  background: var(--theme-header);
  border-bottom: 1px solid var(--theme-border);
  display: flex;
  gap: 1rem;
  justify-content: space-between;
  padding: 0.8rem max(1.2rem, calc((100vw - 72rem) / 2));
  transition: background-color 420ms ease, border-color 420ms ease;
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
  background: var(--theme-primary);
  border-radius: var(--theme-radius);
  color: var(--theme-page);
  display: inline-flex;
  flex: 0 0 2.45rem;
  font-family: Georgia, serif;
  font-size: 1.65rem;
  font-style: italic;
  height: 2.45rem;
  justify-content: center;
}

.brand__mark--image {
  background: transparent;
  border-radius: 50%;
  overflow: hidden;
}

.brand__mark--image img {
  height: 100%;
  object-fit: cover;
  width: 100%;
}

.brand__text {
  display: grid;
  gap: 0.1rem;
  min-width: 0;
}

.brand__text strong {
  color: var(--theme-text);
  font-size: 0.95rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.brand__text small {
  color: var(--theme-muted);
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
  border-radius: var(--theme-radius);
  color: var(--theme-muted);
  font-size: 0.9rem;
  font-weight: 650;
  padding: 0.65rem 0.8rem;
  text-decoration: none;
}

.site-nav > a:hover,
.site-nav > a.router-link-active {
  background: var(--theme-surface-strong);
  color: var(--theme-primary);
}

.site-nav > .site-nav__support,
.site-nav > .site-nav__chat,
.site-nav > .site-nav__notifications,
.site-nav > .site-nav__management {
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

.notification-toasts {
  bottom: 1rem;
  display: grid;
  gap: .55rem;
  left: 1rem;
  max-width: min(27rem, calc(100vw - 2rem));
  position: fixed;
  z-index: 1000;
}

.notification-toast {
  align-items: start;
  background: var(--theme-surface, #fff);
  border: 1px solid var(--theme-border, #dfe7df);
  border-radius: .85rem;
  box-shadow: 0 8px 28px rgb(23 45 34 / 18%);
  color: var(--theme-text, #23352b);
  display: flex;
  gap: .75rem;
  justify-content: space-between;
  padding: .8rem 1rem;
}

.notification-toast p {
  line-height: 1.4;
  margin: 0;
  overflow-wrap: anywhere;
}

.notification-toast button {
  background: transparent;
  border: 0;
  color: var(--theme-muted, #66776c);
  cursor: pointer;
  font: inherit;
  font-size: 1.2rem;
  line-height: 1;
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
  align-items: start;
  border-top: 1px solid #e7ece7;
  color: #66776c;
  display: grid;
  font-size: 0.75rem;
  gap: 0.75rem 1.5rem;
  grid-template-columns: minmax(0, 1.4fr) minmax(12rem, 1fr);
  justify-content: space-between;
  padding: 0.8rem max(1.2rem, calc((100vw - 72rem) / 2));
}

.site-footer__brand,
.site-footer__author {
  align-content: start;
  display: grid;
  gap: 0.3rem;
}

.site-footer__brand strong,
.site-footer__author strong {
  color: #263d31;
}

.site-footer__brand p {
  font-size: 0.72rem;
  margin: 0;
}

.site-footer__brand small {
  color: #829087;
  font-size: 0.68rem;
}

.site-footer__author a {
  color: #31574e;
  font-size: 0.72rem;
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
    grid-template-columns: minmax(0, 1fr);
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

.site-main--organization-editor {
  display: flex;
  flex-direction: column;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
  padding-bottom: 0.5rem;
  padding-top: 1rem;
}

.site-main--organization-editor > .management {
  flex: 0 0 auto;
  min-height: 100%;
  width: 100%;
}

@media (max-width: 540px) {
  .site-main--organization-editor {
    padding-bottom: max(0.5rem, env(safe-area-inset-bottom));
    padding-left: max(0.8rem, env(safe-area-inset-left));
    padding-right: max(0.8rem, env(safe-area-inset-right));
    padding-top: 0.7rem;
  }
}
</style>
