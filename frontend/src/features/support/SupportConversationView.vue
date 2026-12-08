<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import ImageUploadDialog from '@/components/ui/ImageUploadDialog.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, SupportTicket } from '@/api/types'
import { useAuthStore } from '@/stores/auth'
import {
  connectSupportRealtime,
  type SupportRealtimeConnection,
  type SupportTypingPayload,
} from '@/composables/useSupportRealtime'
import { useSupportUnreadStore } from '@/stores/supportUnread'
import { appendClipboardImages } from '@/utils/clipboardImages'

const route = useRoute()
const auth = useAuthStore()
const supportUnread = useSupportUnreadStore()
const ticket = ref<SupportTicket | null>(null)
const messageThread = ref<HTMLElement | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const reply = ref('')
const attachments = ref<File[]>([])
const typingNotice = ref('')
const realtimeNotice = ref('')
const visibleNewMessageIds = new Set<number>()
const dismissedNewMessageIds = new Set<number>()
const newMessageIndicatorsVisible = ref(false)
const firstNewMessageId = computed(() => newMessageIndicatorsVisible.value
  ? ticket.value?.messages?.find((message) => visibleNewMessageIds.has(message.id))?.id ?? null
  : null)
let realtime: SupportRealtimeConnection | null = null
let typingStopTimer: number | null = null
let typingHeartbeat: number | null = null
let typingActive = false
let remoteTypingTimer: number | null = null
let newMessageTimer: number | null = null

function clearNewMessageTimer(): void {
  if (newMessageTimer !== null) window.clearTimeout(newMessageTimer)
  newMessageTimer = null
}

function clearMessageFlags(): void {
  if (!ticket.value?.messages) return
  ticket.value = {
    ...ticket.value,
    messages: ticket.value.messages.map((message) => ({ ...message, is_new: false })),
  }
}

function dismissNewMessageIndicators(): void {
  clearNewMessageTimer()
  for (const id of visibleNewMessageIds) dismissedNewMessageIds.add(id)
  for (const message of ticket.value?.messages ?? []) {
    if (message.is_new) dismissedNewMessageIds.add(message.id)
  }
  visibleNewMessageIds.clear()
  newMessageIndicatorsVisible.value = false
  clearMessageFlags()
}

function resetNewMessageIndicators(): void {
  clearNewMessageTimer()
  visibleNewMessageIds.clear()
  dismissedNewMessageIds.clear()
  newMessageIndicatorsVisible.value = false
  clearMessageFlags()
}

function restartNewMessageTimer(): void {
  clearNewMessageTimer()
  newMessageTimer = window.setTimeout(dismissNewMessageIndicators, 30_000)
}

async function load(positionOnUnread = false): Promise<void> {
  const ticketId = Number(route.params.ticketId)
  if (!Number.isSafeInteger(ticketId) || ticketId < 1) {
    error.value = formatClientError('Обращение не найдено.', 'API-RES-404')
    return
  }

  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<SupportTicket>>(`/support/tickets/${ticketId}`)
    const loadedTicket = response.data.data
    const freshMessageIds = (loadedTicket.messages ?? [])
      .filter((message) => message.is_new && !visibleNewMessageIds.has(message.id) && !dismissedNewMessageIds.has(message.id))
      .map((message) => message.id)
    if (freshMessageIds.length > 0) {
      for (const id of freshMessageIds) visibleNewMessageIds.add(id)
      newMessageIndicatorsVisible.value = true
      restartNewMessageTimer()
    }
    loadedTicket.messages = loadedTicket.messages?.map((message) => ({
      ...message,
      is_new: newMessageIndicatorsVisible.value && visibleNewMessageIds.has(message.id),
    }))
    ticket.value = loadedTicket
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось открыть обращение.').message
    ticket.value = null
  } finally {
    loading.value = false
  }

  if (ticket.value) {
    if (positionOnUnread) {
      await nextTick()
      scrollThreadToContext()
    }

    try {
      await supportUnread.refresh()
    } catch (requestError) {
      console.error('Unable to refresh unread support messages:', requestError)
    }
  }
}

function scrollThreadToContext(): void {
  const thread = messageThread.value
  if (!thread) return

  const newMessagesMarker = thread.querySelector<HTMLElement>('[data-new-message-start]')
  const top = newMessagesMarker
    ? newMessagesMarker.getBoundingClientRect().top - thread.getBoundingClientRect().top + thread.scrollTop
    : thread.scrollHeight

  thread.scrollTo({ top, behavior: 'smooth' })
}

function getCurrentTicket(): SupportTicket | null {
  return ticket.value
}

function pasteAttachments(event: ClipboardEvent): void {
  appendClipboardImages(event, {
    currentCount: attachments.value.length,
    maxCount: 5,
    onFiles: (files) => { attachments.value = [...attachments.value, ...files] },
    onError: (message) => { error.value = message ? formatClientError(message) : '' },
  })
}

async function sendReply(): Promise<void> {
  if (!ticket.value || !reply.value.trim()) return

  saving.value = true
  error.value = ''
  try {
    stopTyping()
    const data = new FormData()
    data.append('message', reply.value)
    attachments.value.forEach((file) => data.append('attachments[]', file))
    await api.post(`/support/tickets/${ticket.value.id}/messages`, data)
    dismissNewMessageIndicators()
    reply.value = ''
    attachments.value = []
    await load(true)
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось отправить сообщение.').message
  } finally {
    saving.value = false
  }
}

async function loadAndSubscribe(): Promise<void> {
  stopTyping()
  resetNewMessageIndicators()
  ticket.value = null
  await load(true)
  const currentTicket = getCurrentTicket()
  if (!currentTicket || !auth.user) return

  realtime?.close()
  realtime = null
  typingNotice.value = ''

  try {
    realtime = await connectSupportRealtime(false, [{
      name: `support.ticket.${currentTicket.id}`,
      onActivity: (activity) => {
        if (activity.sender_type !== 'user' || activity.sender_id !== auth.user?.id) {
          realtimeNotice.value = activity.activity === 'message'
            ? 'В переписке появилось новое сообщение.'
            : 'Обращение обновлено.'
        }
        void load()
      },
      onTyping: (typing) => showRemoteTyping(typing),
      onError: () => {
        realtimeNotice.value = formatClientError('Не удалось подключиться к онлайн-переписке.', 'CLIENT-NET-001')
      },
    }])
    if (!realtime) realtimeNotice.value = formatClientError('Онлайн-переписка сейчас недоступна.', 'CLIENT-NET-001')
  } catch (requestError) {
    realtimeNotice.value = getApiProblem(requestError, 'Не удалось подключить онлайн-переписку.').message
  }
}

function showRemoteTyping(typing: SupportTypingPayload): void {
  if (typing.sender_id === auth.user?.id) return

  if (!typing.typing) {
    typingNotice.value = ''
    if (remoteTypingTimer !== null) window.clearTimeout(remoteTypingTimer)
    remoteTypingTimer = null
    return
  }

  typingNotice.value = auth.role === 'owner' || auth.role === 'manager'
    ? 'Специалист поддержки печатает…'
    : 'Владелец организации печатает…'
  if (remoteTypingTimer !== null) window.clearTimeout(remoteTypingTimer)
  remoteTypingTimer = window.setTimeout(() => {
    typingNotice.value = ''
    remoteTypingTimer = null
  }, 4500)
}

function whisperTyping(typing: boolean): void {
  if (!ticket.value || !auth.user || !realtime) return
  realtime.channels.get(`support.ticket.${ticket.value.id}`)?.whisper('typing', {
    typing,
    sender_type: 'user',
    sender_id: auth.user.id,
  })
}

function onReplyInput(): void {
  if (!typingActive) {
    typingActive = true
    whisperTyping(true)
    typingHeartbeat = window.setInterval(() => whisperTyping(true), 2500)
  }

  if (typingStopTimer !== null) window.clearTimeout(typingStopTimer)
  typingStopTimer = window.setTimeout(stopTyping, 1400)
}

function stopTyping(): void {
  if (typingStopTimer !== null) window.clearTimeout(typingStopTimer)
  if (typingHeartbeat !== null) window.clearInterval(typingHeartbeat)
  typingStopTimer = null
  typingHeartbeat = null
  if (typingActive) whisperTyping(false)
  typingActive = false
}

onMounted(loadAndSubscribe)
watch(() => route.params.ticketId, loadAndSubscribe)
onBeforeUnmount(() => {
  stopTyping()
  if (remoteTypingTimer !== null) window.clearTimeout(remoteTypingTimer)
  clearNewMessageTimer()
  realtime?.close()
})
</script>

<template>
  <section class="conversation-page">
    <header class="conversation-heading">
      <RouterLink
        class="conversation-back-link"
        :to="{ name: 'support', params: { tenantSlug: route.params.tenantSlug } }"
      >
        <span aria-hidden="true">←</span>
        Назад к обращениям
      </RouterLink>
      <div class="conversation-title">
        <p class="eyebrow">СВЯЗЬ С ПЛАТФОРМОЙ</p>
        <h1>{{ ticket?.subject ?? 'Переписка' }}</h1>
      </div>
      <BaseButton class="conversation-refresh" variant="secondary" :loading="loading" @click="load">
        Обновить
      </BaseButton>
    </header>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="realtimeNotice" class="live-notice" role="status">{{ realtimeNotice }}</p>
    <p v-if="supportUnread.unreadError" class="message message--error" role="status">{{ supportUnread.unreadError }}</p>
    <section v-if="loading && !ticket" class="conversation-card" role="status">Загружаем переписку…</section>
    <section v-else-if="ticket" class="conversation-card">
      <p v-if="ticket.booking" class="ticket-context">Запись №{{ ticket.booking.id }}</p>
      <p v-if="ticket.resolution" class="resolution-note">{{ ticket.resolution }}</p>
      <div ref="messageThread" class="message-thread" tabindex="0" aria-label="История переписки">
        <template v-for="message in ticket.messages ?? []" :key="message.id">
          <p v-if="message.id === firstNewMessageId" class="new-messages-divider" data-new-message-start>
            Новые сообщения
          </p>
          <article
            :data-new-message="message.is_new ? 'true' : null"
            :class="['thread-message', {
              'thread-message--own': message.sender_type === 'user',
              'thread-message--new': message.is_new,
            }]"
          >
            <div class="thread-message__heading">
              <strong>{{ message.sender_name }}</strong>
              <span v-if="message.is_new" class="thread-message__new-label">Новое</span>
            </div>
            <p>{{ message.body }}</p>
            <div v-if="message.attachments?.length" class="message-attachments">
              <a
                v-for="attachment in message.attachments"
                :key="attachment.id"
                :href="attachment.url"
                target="_blank"
                rel="noopener noreferrer"
              >
                <img :src="attachment.url" :alt="attachment.name" loading="lazy" />
                <span>{{ attachment.name }}</span>
              </a>
            </div>
            <time>{{ new Date(message.created_at).toLocaleString() }}</time>
          </article>
        </template>
        <p v-if="!ticket.messages?.length" class="empty-note">Сообщений пока нет.</p>
      </div>
      <p v-if="typingNotice" class="typing-notice" role="status">{{ typingNotice }}</p>
      <form
        v-if="ticket.status !== 'resolved' && ticket.status !== 'closed'"
        class="reply-form"
        @submit.prevent="sendReply"
        @paste="pasteAttachments"
      >
        <label><span>Ответить</span><textarea v-model.trim="reply" rows="4" required maxlength="5000" @input="onReplyInput" @focus="dismissNewMessageIndicators" @blur="stopTyping" /></label>
        <div class="file-picker">
          <span>Изображения (до 5, JPEG/PNG/WebP, до 5 МБ каждое)</span>
          <ImageUploadDialog
            :current-count="attachments.length"
            :max-count="5"
            :disabled="saving"
            @files="attachments = [...attachments, ...$event]"
          />
        </div>
        <ul v-if="attachments.length" class="selected-files">
          <li v-for="file in attachments" :key="`${file.name}-${file.lastModified}`">{{ file.name }}</li>
        </ul>
        <BaseButton type="submit" :loading="saving">Отправить ответ</BaseButton>
      </form>
      <p v-else class="empty-note">Обращение закрыто. Отправьте новое, если вопрос остался.</p>
    </section>
  </section>
</template>

<style scoped>
.conversation-page { display: grid; gap: .75rem; margin: 0 auto; max-width: 76rem; }
.conversation-heading { align-items: center; display: grid; gap: .75rem; grid-template-columns: minmax(0,1fr) auto minmax(0,1fr); justify-self: center; width: min(100%, 54rem); }
.conversation-title { grid-column: 2; grid-row: 1; text-align: center; }
.conversation-heading h1 { margin: .25rem 0 0; }
.conversation-back-link { align-items: center; color: #31574e; display: inline-flex; font-weight: 700; gap: .4rem; grid-column: 1; grid-row: 1; justify-self: start; text-decoration: none; }
.conversation-back-link span { font-size: 1.15em; line-height: 1; }
.conversation-refresh { grid-column: 3; grid-row: 1; justify-self: end; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0; }
.conversation-card { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; box-sizing: border-box; display: grid; gap: .7rem; justify-self: center; padding: .8rem; width: min(100%, 54rem); }
.ticket-context,.resolution-note { margin: 0; }
.ticket-context { color: #66776c; }
.resolution-note { background: #eaf3ec; border-radius: .6rem; color: #31574e; padding: .7rem; }
.message-thread { display: grid; gap: .45rem; max-height: min(62vh, 42rem); overflow-y: auto; overscroll-behavior: contain; padding: .1rem .25rem .1rem 0; scroll-behavior: smooth; width: 100%; }
.thread-message { background: #f5f7f3; border-radius: .65rem; display: grid; gap: .25rem; justify-self: start; max-width: 90%; padding: .55rem .7rem; }
.thread-message--own { background: #eaf3ec; justify-self: end; }
.thread-message--new { border-inline-start: 3px solid #c94b40; }
.thread-message__heading { align-items: center; display: flex; flex-wrap: wrap; gap: .4rem; }
.thread-message__new-label { background: #c94b40; border-radius: 999px; color: #fff; font-size: .65rem; font-weight: 800; line-height: 1.2; padding: .15rem .4rem; }
.new-messages-divider { align-items: center; color: #a53d35; display: flex; font-size: .72rem; font-weight: 800; gap: .6rem; margin: .25rem 0; }
.new-messages-divider::before,.new-messages-divider::after { background: #e8b7b2; content: ''; flex: 1; height: 1px; }
.thread-message p { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.thread-message time { color: #829087; font-size: .75rem; }
.message-attachments { display: flex; flex-wrap: wrap; gap: .65rem; }
.message-attachments a { color: #31574e; display: grid; font-size: .8rem; gap: .3rem; max-width: min(100%, 22rem); text-decoration: none; }
.message-attachments img { border: 1px solid #dfe7df; border-radius: .6rem; max-height: 16rem; max-width: 100%; object-fit: contain; }
.reply-form { border-top: 1px solid #e6ece7; display: grid; gap: .6rem; padding-top: .75rem; }
.reply-form label,.file-picker { display: grid; gap: .4rem; }
.reply-form textarea,.file-picker input { border: 1px solid #d5dfd7; border-radius: .6rem; padding: .65rem; }
.reply-form textarea { resize: vertical; }
.selected-files { color: #66776c; font-size: .85rem; margin: 0; padding-left: 1.2rem; }
.empty-note { color: #66776c; margin: 0; }
.live-notice { background: #eaf3ec; border-radius: .65rem; color: #31574e; margin: 0; padding: .7rem .85rem; }
.typing-notice { color: #66776c; font-size: .9rem; font-style: italic; margin: 0; }
.message--error { color: #9c3d32; }
@media (max-width: 600px) {
  .conversation-heading { grid-template-columns: 1fr auto; }
  .conversation-title { grid-column: 1 / -1; grid-row: 2; }
  .conversation-refresh { grid-column: 2; grid-row: 1; }
}
</style>
