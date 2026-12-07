import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api } from '@/api/client'
import type { ApiResponse } from '@/api/types'

interface NotificationPreferences {
  browser_toasts_enabled: boolean
  telegram_notifications_enabled: boolean
}

export const useUserNotificationsStore = defineStore('userNotifications', () => {
  const unreadCount = ref(0)
  const browserToastsEnabled = ref(false)
  let generation = 0

  async function refresh(): Promise<void> {
    const requestGeneration = generation
    const response = await api.get<ApiResponse<{ count: number }>>('/notifications/unread-count')
    if (requestGeneration === generation) unreadCount.value = response.data.data.count
  }

  async function loadPreferences(): Promise<void> {
    const requestGeneration = generation
    const response = await api.get<ApiResponse<NotificationPreferences>>('/notifications/preferences')
    if (requestGeneration === generation) {
      browserToastsEnabled.value = response.data.data.browser_toasts_enabled
    }
  }

  function setBrowserToastsEnabled(enabled: boolean): void {
    browserToastsEnabled.value = enabled
  }

  function reset(): void {
    generation += 1
    unreadCount.value = 0
    browserToastsEnabled.value = false
  }

  return {
    unreadCount,
    browserToastsEnabled,
    refresh,
    loadPreferences,
    setBrowserToastsEnabled,
    reset,
  }
})
