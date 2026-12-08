import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { api, formatClientError } from '@/api/client'
import type { ApiResponse } from '@/api/types'
import type { SupportActivityPayload } from '@/composables/useSupportRealtime'

interface PlatformSupportUnreadCounts {
  unread_messages_count: number
  new_tickets_count: number
}

export const usePlatformSupportUnreadStore = defineStore('platformSupportUnread', () => {
  const unreadMessagesCount = ref(0)
  const newTicketsCount = ref(0)
  const activityVersion = ref(0)
  const lastActivityTicketId = ref<number | null>(null)
  const error = ref('')
  const realtimeError = ref('')
  const totalCount = computed(() => unreadMessagesCount.value + newTicketsCount.value)
  let generation = 0

  async function refresh(): Promise<void> {
    const requestGeneration = generation
    try {
      const response = await api.get<ApiResponse<PlatformSupportUnreadCounts>>('/platform/support/unread-count')
      if (requestGeneration === generation) {
        unreadMessagesCount.value = response.data.data.unread_messages_count
        newTicketsCount.value = response.data.data.new_tickets_count
        error.value = ''
      }
    } catch (requestError) {
      if (requestGeneration === generation) {
        error.value = formatClientError('Не удалось загрузить количество новых обращений.', 'CLIENT-ERR-001')
      }
      throw requestError
    }
  }

  function notifyActivity(activity: SupportActivityPayload): void {
    lastActivityTicketId.value = activity.ticket_id
    activityVersion.value += 1
  }

  function setRealtimeError(message: string): void {
    realtimeError.value = message ? formatClientError(message, 'CLIENT-NET-001') : ''
  }

  function reset(): void {
    generation += 1
    unreadMessagesCount.value = 0
    newTicketsCount.value = 0
    activityVersion.value = 0
    lastActivityTicketId.value = null
    error.value = ''
    realtimeError.value = ''
  }

  return {
    unreadMessagesCount,
    newTicketsCount,
    totalCount,
    activityVersion,
    lastActivityTicketId,
    error,
    realtimeError,
    refresh,
    notifyActivity,
    setRealtimeError,
    reset,
  }
})
