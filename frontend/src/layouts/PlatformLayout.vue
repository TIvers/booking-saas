<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import { getApiProblem } from '@/api/client'
import { connectSupportRealtime, type SupportRealtimeConnection } from '@/composables/useSupportRealtime'
import { usePlatformAuthStore } from '@/stores/platformAuth'
import { usePlatformSupportUnreadStore } from '@/stores/platformSupportUnread'

const auth = usePlatformAuthStore()
const supportUnread = usePlatformSupportUnreadStore()
const router = useRouter()
let supportRealtime: SupportRealtimeConnection | null = null
let active = true

async function connectSupportNotifications(): Promise<void> {
  if (!auth.user) return

  try {
    const connection = await connectSupportRealtime(true, [{
      name: 'platform.support.queue',
      onActivity: (activity) => {
        supportUnread.notifyActivity(activity)
        void supportUnread.refresh().catch((requestError: unknown) => {
          console.error('Unable to refresh platform support notifications:', requestError)
        })
      },
      onError: () => supportUnread.setRealtimeError('Не удалось подключиться к онлайн-уведомлениям поддержки.'),
    }])

    if (!active) {
      connection?.close()
      return
    }

    supportRealtime = connection
    supportUnread.setRealtimeError(
      connection ? '' : 'Онлайн-уведомления поддержки сейчас недоступны.',
    )
  } catch (requestError) {
    if (!active) return
    supportUnread.setRealtimeError(
      getApiProblem(requestError, 'Не удалось подключить онлайн-уведомления поддержки.').message,
    )
    console.error('Unable to connect platform support notifications:', requestError)
  }
}

async function logout(): Promise<void> {
  try {
    await auth.logout()
    await router.replace({ name: 'platform-login' })
  } catch (error) {
    auth.error = getApiProblem(error, 'Не удалось завершить сеанс.').message
  }
}

onMounted(() => {
  active = true
  if (!auth.user) return

  void supportUnread.refresh().catch((requestError: unknown) => {
    console.error('Unable to load platform support notifications:', requestError)
  })
  void connectSupportNotifications()
})

onBeforeUnmount(() => {
  active = false
  supportRealtime?.close()
  supportUnread.reset()
})
</script>

<template>
  <section class="platform-shell">
    <header class="platform-heading">
      <div>
        <p class="eyebrow">УПРАВЛЕНИЕ СЕРВИСОМ</p>
        <h1>Платформа</h1>
      </div>
      <div class="platform-heading__user">
        <span>{{ auth.user?.name }} · {{ auth.user?.role === 'superuser' ? 'Суперпользователь' : 'Оператор' }}</span>
        <BaseButton variant="ghost" @click="logout">Выйти</BaseButton>
      </div>
    </header>
    <nav class="platform-nav" aria-label="Разделы платформы">
      <RouterLink :to="{ name: 'platform-organizations' }">Организации</RouterLink>
      <RouterLink :to="{ name: 'platform-payments' }">Платежи</RouterLink>
      <RouterLink :to="{ name: 'platform-news' }">Новости</RouterLink>
      <RouterLink :to="{ name: 'platform-error-codes' }">Коды ошибок</RouterLink>
      <RouterLink :to="{ name: 'platform-support' }" class="platform-nav__support">
        Обращения
        <span
          v-if="supportUnread.totalCount"
          class="platform-support-badge"
          :aria-label="`${supportUnread.unreadMessagesCount} новых сообщений и ${supportUnread.newTicketsCount} новых заявок`"
        >
          {{ supportUnread.totalCount > 9 ? '9+' : supportUnread.totalCount }}
        </span>
      </RouterLink>
      <RouterLink v-if="auth.user?.role === 'superuser'" :to="{ name: 'platform-operators' }">Операторы</RouterLink>
    </nav>
    <p v-if="auth.error" class="message message--error" role="alert">{{ auth.error }}</p>
    <p v-if="supportUnread.error" class="message message--error" role="status">{{ supportUnread.error }}</p>
    <p v-if="supportUnread.realtimeError" class="message message--error" role="status">{{ supportUnread.realtimeError }}</p>
    <RouterView />
  </section>
</template>

<style scoped>
.platform-shell { display: grid; gap: 1.2rem; margin: 0 auto; max-width: 76rem; }
.platform-heading { align-items: flex-end; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.platform-heading__user { align-items: center; display: flex; flex-wrap: wrap; gap: .5rem; }
.platform-nav { border-bottom: 1px solid #dfe7df; display: flex; gap: .3rem; overflow-x: auto; }
.platform-nav a { border-radius: .65rem .65rem 0 0; color: #52665b; padding: .75rem 1rem; text-decoration: none; white-space: nowrap; }
.platform-nav a.router-link-active { background: #e8eee9; color: #204c43; font-weight: 700; }
.platform-nav .platform-nav__support { align-items: center; display: inline-flex; gap: .45rem; }
.platform-support-badge { align-items: center; background: #c94b40; border-radius: 999px; color: #fff; display: inline-flex; font-size: .68rem; font-weight: 800; height: 1.15rem; justify-content: center; line-height: 1; min-width: 1.15rem; padding: 0 .25rem; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .45rem; }
h1 { color: #1b3026; font-size: clamp(1.7rem, 4vw, 2.25rem); letter-spacing: -.04em; margin: 0; }
.message--error { color: #9c3d32; }
</style>
