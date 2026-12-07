<script setup lang="ts">
import { onMounted, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, UserNotification } from '@/api/types'
import { useAuthStore } from '@/stores/auth'
import { useUserNotificationsStore } from '@/stores/userNotifications'

const auth = useAuthStore()
const notificationStore = useUserNotificationsStore()
const notifications = ref<UserNotification[]>([])
const loading = ref(false)
const error = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<UserNotification[]>>('/notifications')
    notifications.value = response.data.data
    await api.post('/notifications/read-all')
    const readAt = new Date().toISOString()
    notifications.value = notifications.value.map((notification) => ({
      ...notification,
      read_at: notification.read_at ?? readAt,
    }))
    await notificationStore.refresh()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить уведомления.').message
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="notifications-page">
    <header class="page-heading">
      <div>
        <p class="eyebrow">ВАША ЛЕНТА</p>
        <h1>Уведомления</h1>
        <p>
          {{
            auth.role === 'customer'
              ? 'Здесь отображаются изменения ваших записей.'
              : 'Здесь отображаются новые записи, отмены, переносы и изменения сайта организации.'
          }}
        </p>
      </div>
      <BaseButton variant="secondary" :loading="loading" @click="load">Обновить</BaseButton>
    </header>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <div v-if="loading && !notifications.length" class="state-card" role="status">Загружаем уведомления…</div>
    <div v-else-if="!notifications.length" class="state-card">Уведомлений пока нет.</div>
    <ol v-else class="notification-list">
      <li
        v-for="notification in notifications"
        :key="notification.id"
        class="notification-card"
        :class="{ 'notification-card--unread': !notification.read_at }"
      >
        <p>{{ notification.message }}</p>
        <small v-if="notification.booking_id">Запись №{{ notification.booking_id }}</small>
        <time>{{ new Date(notification.created_at).toLocaleString() }}</time>
      </li>
    </ol>
  </section>
</template>

<style scoped>
.notifications-page { display: grid; gap: 1rem; margin: 0 auto; max-width: 54rem; }
.page-heading { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.page-heading h1 { margin: 0; }
.page-heading p:not(.eyebrow) { color: #66776c; margin: .35rem 0 0; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .45rem; }
.notification-list { display: grid; gap: .65rem; list-style: none; margin: 0; padding: 0; }
.notification-card { background: #fff; border: 1px solid #e4ebe5; border-radius: .85rem; display: grid; gap: .4rem; padding: .9rem 1rem; }
.notification-card--unread { border-color: #9ab6a7; box-shadow: inset .2rem 0 #31574e; }
.notification-card p { margin: 0; }
.notification-card small,.notification-card time { color: #66776c; font-size: .8rem; }
.message--error { color: #9c3d32; }
</style>
