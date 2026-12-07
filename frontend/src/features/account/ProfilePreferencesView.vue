<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse } from '@/api/types'
import { isTenantTelegramWebApp } from '@/composables/useTenantTelegramApp'
import { useAuthStore } from '@/stores/auth'
import { useTenantStore } from '@/stores/tenant'
import { useUserNotificationsStore } from '@/stores/userNotifications'

const auth = useAuthStore()
const tenant = useTenantStore()
const notificationStore = useUserNotificationsStore()
const useOrganizationTheme = ref(true)
const adaptInterfaceToOrganization = ref(false)
const busy = ref(false)
const message = ref('')
const error = ref('')
const notificationPreferences = ref({
  browser_toasts_enabled: false,
  telegram_notifications_enabled: false,
})
const notificationBusy = ref(false)
const notificationMessage = ref('')
const notificationError = ref('')
const telegramSettings = ref({
  bot_configured: false,
  telegram_linked: false,
  connected: false,
  remind_24h: true,
  remind_2h: true,
})
const telegramBusy = ref(false)
const telegramMessage = ref('')
const telegramError = ref('')
const telegramWebAppAvailable = computed(() => Boolean(window.Telegram?.WebApp?.initData))
const isOrganizationMember = computed(() =>
  ['owner', 'manager', 'staff'].includes(auth.role ?? ''),
)

watch(
  () => [
    auth.user?.use_organization_theme,
    auth.user?.adapt_interface_to_organization,
  ] as const,
  ([useTheme, adaptTheme]) => {
    useOrganizationTheme.value = useTheme ?? true
    adaptInterfaceToOrganization.value = adaptTheme ?? false
  },
  { immediate: true },
)

async function savePreferences(): Promise<void> {
  if (!auth.user) return

  busy.value = true
  message.value = ''
  error.value = ''
  try {
    if (auth.user.account_type === 'customer') {
      await auth.updatePreferences({ use_organization_theme: useOrganizationTheme.value })
    } else {
      await auth.updatePreferences({
        adapt_interface_to_organization: adaptInterfaceToOrganization.value,
      })
    }
    message.value = 'Настройки интерфейса сохранены.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить настройки интерфейса.').message
  } finally {
    busy.value = false
  }
}

async function loadNotificationPreferences(): Promise<void> {
  try {
    const response = await api.get<ApiResponse<typeof notificationPreferences.value>>(
      '/notifications/preferences',
    )
    notificationPreferences.value = response.data.data
    notificationStore.setBrowserToastsEnabled(response.data.data.browser_toasts_enabled)
  } catch (requestError) {
    notificationError.value = getApiProblem(requestError, 'Не удалось загрузить настройки уведомлений.').message
  }
}

async function saveNotificationPreferences(): Promise<void> {
  notificationBusy.value = true
  notificationMessage.value = ''
  notificationError.value = ''
  const payload = {
    browser_toasts_enabled: notificationPreferences.value.browser_toasts_enabled,
    ...(isOrganizationMember.value
      ? { telegram_notifications_enabled: notificationPreferences.value.telegram_notifications_enabled }
      : {}),
  }
  try {
    const response = await api.put<ApiResponse<typeof notificationPreferences.value>>(
      '/notifications/preferences',
      payload,
    )
    notificationPreferences.value = response.data.data
    notificationStore.setBrowserToastsEnabled(response.data.data.browser_toasts_enabled)
    notificationMessage.value = 'Настройки уведомлений сохранены.'
  } catch (requestError) {
    notificationError.value = getApiProblem(requestError, 'Не удалось сохранить настройки уведомлений.').message
  } finally {
    notificationBusy.value = false
  }
}

async function loadTelegramSettings(): Promise<void> {
  try {
    const response = await api.get<ApiResponse<{
      bot_configured: boolean
      telegram_linked: boolean
      connected: boolean
      remind_24h: boolean | null
      remind_2h: boolean | null
    }>>('/telegram/subscription')
    telegramSettings.value = {
      ...response.data.data,
      remind_24h: response.data.data.remind_24h ?? true,
      remind_2h: response.data.data.remind_2h ?? true,
    }
  } catch (requestError) {
    telegramError.value = getApiProblem(requestError, 'Не удалось загрузить настройки Telegram.').message
  }
}

async function connectTelegramNotifications(): Promise<void> {
  telegramBusy.value = true
  telegramError.value = ''
  telegramMessage.value = ''
  try {
    const webApp = window.Telegram?.WebApp
    const bot = isTenantTelegramWebApp() ? 'tenant' : 'main'
    if (!telegramSettings.value.telegram_linked && webApp?.initData) {
      await api.post('/auth/telegram/link', { init_data: webApp.initData, bot })
      telegramSettings.value.telegram_linked = true
    }

    if (!telegramSettings.value.telegram_linked) {
      telegramError.value = 'Сначала войдите через Telegram или откройте кабинет в Telegram WebApp, чтобы связать аккаунты.'
      return
    }

    const response = await api.post<ApiResponse<{ url: string }>>('/telegram/subscription')
    if (webApp) webApp.openTelegramLink(response.data.data.url)
    else window.open(response.data.data.url, '_blank', 'noopener,noreferrer')
    telegramMessage.value = 'Откройте бота и нажмите Start, чтобы подтвердить подключение.'
  } catch (requestError) {
    telegramError.value = getApiProblem(requestError, 'Не удалось подготовить подключение Telegram.').message
  } finally {
    telegramBusy.value = false
  }
}

async function saveTelegramPreferences(): Promise<void> {
  telegramBusy.value = true
  telegramError.value = ''
  telegramMessage.value = ''
  try {
    const response = await api.put<ApiResponse<{
      connected: boolean
      remind_24h: boolean
      remind_2h: boolean
    }>>('/telegram/subscription', {
      remind_24h: telegramSettings.value.remind_24h,
      remind_2h: telegramSettings.value.remind_2h,
    })
    Object.assign(telegramSettings.value, response.data.data)
    telegramMessage.value = 'Настройки напоминаний сохранены.'
  } catch (requestError) {
    telegramError.value = getApiProblem(requestError, 'Не удалось сохранить настройки напоминаний.').message
  } finally {
    telegramBusy.value = false
  }
}

async function disconnectTelegramNotifications(): Promise<void> {
  telegramBusy.value = true
  telegramError.value = ''
  telegramMessage.value = ''
  try {
    await api.delete('/telegram/subscription')
    telegramSettings.value.connected = false
    telegramMessage.value = 'Telegram-уведомления отключены.'
  } catch (requestError) {
    telegramError.value = getApiProblem(requestError, 'Не удалось отключить Telegram-уведомления.').message
  } finally {
    telegramBusy.value = false
  }
}

watch(
  () => tenant.slug,
  (slug) => {
    if (!slug) return
    void loadNotificationPreferences()
    void loadTelegramSettings()
  },
  { immediate: true },
)
</script>

<template>
  <section class="profile-preferences" aria-labelledby="preferences-title">
    <div class="profile-preferences__card">
      <h2 id="preferences-title">Настройки интерфейса</h2>
      <p v-if="auth.user?.account_type === 'customer'" class="profile-preferences__hint">
        Управляйте тем, на каких страницах применять оформление организации.
      </p>
      <p v-else class="profile-preferences__hint">
        Выберите оформление интерфейса владельца.
      </p>

      <label v-if="auth.user?.account_type === 'customer'" class="profile-preferences__toggle">
        <input v-model="useOrganizationTheme" type="checkbox" />
        <span>
          <strong>Выбрать стиль элементов как у организации</strong>
          <small>
            При включённой настройке тема организации применяется ко всем клиентским страницам.
            Если выключить — только к страницам «Главная» и «Записаться».
          </small>
        </span>
      </label>

      <label v-else class="profile-preferences__toggle">
        <input v-model="adaptInterfaceToOrganization" type="checkbox" />
        <span>
          <strong>Подстраивать интерфейс под стиль организации</strong>
          <small>
            Если выключено, интерфейс останется стандартным, а стиль организации будет применяться
            на страницах «Главная» и «Записаться». Если включено — ко всему интерфейсу; в редакторе
            используется тема выбранного черновика.
          </small>
        </span>
      </label>

      <p v-if="error" class="profile-preferences__message profile-preferences__message--error" role="alert">
        {{ error }}
      </p>
      <p v-if="message" class="profile-preferences__message" role="status">{{ message }}</p>
      <BaseButton :loading="busy" @click="savePreferences">Сохранить настройки</BaseButton>
    </div>

    <div v-if="tenant.slug" class="profile-preferences__card">
      <h2>Настройки уведомлений</h2>
      <p class="profile-preferences__hint">
        Всплывающие сообщения показываются внизу страницы, пока она открыта.
      </p>

      <label class="profile-preferences__toggle">
        <input v-model="notificationPreferences.browser_toasts_enabled" type="checkbox" />
        <span>
          <strong>Показывать всплывающие уведомления в браузере</strong>
          <small>Для новых записей, отмен, переносов и новых сообщений.</small>
        </span>
      </label>

      <label v-if="isOrganizationMember" class="profile-preferences__toggle">
        <input v-model="notificationPreferences.telegram_notifications_enabled" type="checkbox" />
        <span>
          <strong>Дублировать уведомления в Telegram-бот организации</strong>
          <small>Новые сообщения клиентов, записи, отмены и переносы.</small>
        </span>
      </label>

      <p v-if="notificationError" class="profile-preferences__message profile-preferences__message--error" role="alert">
        {{ notificationError }}
      </p>
      <p v-if="notificationMessage" class="profile-preferences__message" role="status">
        {{ notificationMessage }}
      </p>
      <BaseButton :loading="notificationBusy" @click="saveNotificationPreferences">
        Сохранить настройки уведомлений
      </BaseButton>

      <div class="profile-preferences__telegram">
        <h3>Уведомления в Telegram</h3>
        <p v-if="!telegramSettings.bot_configured" class="profile-preferences__hint">
          Организация ещё не подключила Telegram-бота.
        </p>
        <template v-else-if="telegramSettings.connected && auth.role === 'customer'">
          <label class="profile-preferences__toggle">
            <input v-model="telegramSettings.remind_24h" type="checkbox" @change="saveTelegramPreferences" />
            <span>Напоминать о записи за 24 часа</span>
          </label>
          <label class="profile-preferences__toggle">
            <input v-model="telegramSettings.remind_2h" type="checkbox" @change="saveTelegramPreferences" />
            <span>Напоминать о записи за 2 часа</span>
          </label>
        </template>
        <p v-else-if="telegramSettings.connected" class="profile-preferences__hint">
          Telegram подключён. Уведомления будут отправляться согласно настройкам выше.
        </p>
        <p
          v-if="telegramSettings.bot_configured && !telegramSettings.telegram_linked && !telegramWebAppAvailable"
          class="profile-preferences__hint"
        >
          Чтобы связать аккаунты, сначала войдите через Telegram или откройте кабинет в Telegram WebApp.
        </p>
        <BaseButton
          v-if="telegramSettings.bot_configured && !telegramSettings.connected"
          variant="secondary"
          :loading="telegramBusy"
          :disabled="!telegramSettings.telegram_linked && !telegramWebAppAvailable"
          @click="connectTelegramNotifications"
        >
          Подключить Telegram
        </BaseButton>
        <BaseButton
          v-if="telegramSettings.connected"
          variant="ghost"
          :disabled="telegramBusy"
          @click="disconnectTelegramNotifications"
        >
          Отключить Telegram
        </BaseButton>
        <p v-if="telegramError" class="profile-preferences__message profile-preferences__message--error" role="alert">
          {{ telegramError }}
        </p>
        <p v-if="telegramMessage" class="profile-preferences__message" role="status">
          {{ telegramMessage }}
        </p>
      </div>
    </div>
    <p v-else class="profile-preferences__hint">
      Настройки уведомлений настраиваются отдельно для каждой организации — откройте профиль на её странице.
    </p>
  </section>
</template>

<style scoped>
.profile-preferences__card {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
  color: var(--theme-text);
  display: grid;
  gap: 1rem;
  padding: 1.25rem;
}

.profile-preferences__card h2 {
  font-family: var(--theme-heading-font);
  font-size: 1.2rem;
  margin: 0;
}

.profile-preferences__hint,
.profile-preferences__toggle small {
  color: var(--theme-muted);
  line-height: 1.5;
  margin: 0;
}

.profile-preferences {
  display: grid;
  gap: 1rem;
}

.profile-preferences__telegram {
  border-top: 1px solid var(--theme-border);
  display: grid;
  gap: .75rem;
  padding-top: 1rem;
}

.profile-preferences__telegram h3 {
  color: var(--theme-text);
  font-size: 1rem;
  margin: 0;
}

.profile-preferences__toggle {
  align-items: start;
  display: flex;
  gap: .75rem;
}

.profile-preferences__toggle input {
  accent-color: var(--theme-primary);
  height: 1.1rem;
  margin-top: .15rem;
  width: 1.1rem;
}

.profile-preferences__toggle span {
  display: grid;
  gap: .35rem;
}

.profile-preferences__toggle small {
  display: block;
}

.profile-preferences__message {
  color: var(--theme-primary);
  margin: 0;
}

.profile-preferences__message--error {
  color: #a23a2d;
}
</style>
