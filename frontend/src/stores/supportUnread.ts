import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

export const useSupportUnreadStore = defineStore('supportUnread', () => {
  const unreadTicketIds = ref(new Set<number>())
  const unreadCount = computed(() => unreadTicketIds.value.size)
  const activityVersion = ref(0)
  const realtimeError = ref('')

  function markUnread(ticketId: number): void {
    unreadTicketIds.value = new Set(unreadTicketIds.value).add(ticketId)
  }

  function markRead(ticketId: number): void {
    const updated = new Set(unreadTicketIds.value)
    updated.delete(ticketId)
    unreadTicketIds.value = updated
  }

  function reset(): void {
    unreadTicketIds.value = new Set()
    activityVersion.value = 0
    realtimeError.value = ''
  }

  function notifyActivity(): void {
    activityVersion.value += 1
  }

  function setRealtimeError(message: string): void {
    realtimeError.value = message
  }

  return {
    unreadTicketIds,
    unreadCount,
    activityVersion,
    realtimeError,
    markUnread,
    markRead,
    notifyActivity,
    setRealtimeError,
    reset,
  }
})
