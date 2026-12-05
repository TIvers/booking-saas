import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api } from '@/api/client'
import type { ApiResponse } from '@/api/types'

export const useOrganizationChatUnreadStore = defineStore('organizationChatUnread', () => {
  const unreadCount = ref(0)
  const activityVersion = ref(0)
  let generation = 0

  async function refresh(): Promise<void> {
    const requestGeneration = generation
    const response = await api.get<ApiResponse<{ count: number }>>('/organization-chat/unread-count')
    if (requestGeneration === generation) unreadCount.value = response.data.data.count
  }

  function reset(): void {
    generation += 1
    unreadCount.value = 0
    activityVersion.value = 0
  }

  function notifyActivity(): void {
    activityVersion.value += 1
  }

  return { unreadCount, activityVersion, refresh, reset, notifyActivity }
})
