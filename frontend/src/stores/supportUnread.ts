import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, formatClientError } from '@/api/client'
import type { ApiResponse } from '@/api/types'

export const useSupportUnreadStore = defineStore('supportUnread', () => {
  const unreadCount = ref(0)
  const activityVersion = ref(0)
  const realtimeError = ref('')
  const unreadError = ref('')
  let generation = 0

  async function refresh(): Promise<void> {
    const requestGeneration = generation
    try {
      const response = await api.get<ApiResponse<{ count: number }>>('/support/unread-count')
      if (requestGeneration === generation) {
        unreadCount.value = response.data.data.count
        unreadError.value = ''
      }
    } catch (error) {
      if (requestGeneration === generation) {
        unreadError.value = formatClientError(
          'Не удалось загрузить количество непрочитанных сообщений.',
          'CLIENT-ERR-001',
        )
      }
      throw error
    }
  }

  function reset(): void {
    generation += 1
    unreadCount.value = 0
    activityVersion.value = 0
    realtimeError.value = ''
    unreadError.value = ''
  }

  function notifyActivity(): void {
    activityVersion.value += 1
  }

  function setRealtimeError(message: string): void {
    realtimeError.value = message ? formatClientError(message, 'CLIENT-NET-001') : ''
  }

  return {
    unreadCount,
    activityVersion,
    realtimeError,
    unreadError,
    refresh,
    notifyActivity,
    setRealtimeError,
    reset,
  }
})
