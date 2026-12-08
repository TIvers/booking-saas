<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import ImageUploadDialog from '@/components/ui/ImageUploadDialog.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, PlatformSupportTicket } from '@/api/types'
import { usePlatformAuthStore } from '@/stores/platformAuth'
import {
  connectSupportRealtime,
  type SupportLiveChannelSpec,
  type SupportRealtimeConnection,
  type SupportTypingPayload,
} from '@/composables/useSupportRealtime'
import { usePlatformSupportUnreadStore } from '@/stores/platformSupportUnread'
import { appendClipboardImages } from '@/utils/clipboardImages'

const auth = usePlatformAuthStore()
const supportUnread = usePlatformSupportUnreadStore()
const tickets = ref<PlatformSupportTicket[]>([])
const selected = ref<PlatformSupportTicket | null>(null)
const statusFilter = ref('')
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const replyText = ref('')
const replyAttachments = ref<File[]>([])
const ownerText = ref('')
const resolution = ref('')
const decision = ref<'refund' | 'payout' | ''>('')
const typingNotice = ref('')
const realtimeNotice = ref('')
let realtime: SupportRealtimeConnection | null = null
let typingStopTimer: number | null = null
let typingHeartbeat: number | null = null
let typingActive = false
let remoteTypingTimer: number | null = null

const canReply = computed(() => Boolean(selected.value)
  && (selected.value?.assigned_platform_user_id === auth.user?.id || auth.user?.role === 'superuser'))
const isDispute = computed(() => selected.value?.linked_dispute_id !== null
  && selected.value?.linked_dispute_id !== undefined)

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<PlatformSupportTicket[]>>('/platform/support/tickets', {
      params: statusFilter.value ? { status: statusFilter.value } : {},
    })
    tickets.value = response.data.data
    if (selected.value) {
      const current = tickets.value.find((ticket) => ticket.id === selected.value?.id)
      if (current) await openTicket(current.id)
    }
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить обращения.').message
  } finally {
    loading.value = false
  }
}

async function openTicket(id: number): Promise<void> {
  stopTyping()
  try {
    const response = await api.get<ApiResponse<PlatformSupportTicket>>(`/platform/support/tickets/${id}`)
    selected.value = response.data.data
    decision.value = ''
    resolution.value = ''
    error.value = ''
    await setupRealtime(id)
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось открыть обращение.').message
  }
}

async function refreshCurrentTicket(id: number): Promise<void> {
  if (selected.value?.id !== id) return

  try {
    const response = await api.get<ApiResponse<PlatformSupportTicket>>(`/platform/support/tickets/${id}`)
    if (selected.value?.id === id) selected.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось обновить переписку.').message
  }
}

async function setupRealtime(ticketId?: number): Promise<void> {
  realtime?.close()
  realtime = null
  const specs: SupportLiveChannelSpec[] = []
  if (ticketId !== undefined) {
    specs.push({
      name: `support.ticket.${ticketId}`,
      onTyping: (typing: SupportTypingPayload) => showRemoteTyping(typing),
      onError: () => {
        realtimeNotice.value = formatClientError('Не удалось подключиться к онлайн-переписке.', 'CLIENT-NET-001')
      },
    })
  }

  if (!specs.length) return

  try {
    realtime = await connectSupportRealtime(true, specs)
    if (!realtime) realtimeNotice.value = formatClientError('Онлайн-обновления сейчас недоступны.', 'CLIENT-NET-001')
    else realtimeNotice.value = ''
  } catch (requestError) {
    realtimeNotice.value = getApiProblem(requestError, 'Не удалось подключить онлайн-обновления.').message
  }
}

watch(() => supportUnread.activityVersion, () => {
  void loadQueueOnly().catch((requestError: unknown) => {
    error.value = getApiProblem(requestError, 'Не удалось обновить очередь обращений.').message
  })
  if (supportUnread.lastActivityTicketId !== null) {
    void refreshCurrentTicket(supportUnread.lastActivityTicketId)
  }
})

function showRemoteTyping(typing: SupportTypingPayload): void {
  if (typing.sender_id === auth.user?.id) return

  if (!typing.typing) {
    typingNotice.value = ''
    if (remoteTypingTimer !== null) window.clearTimeout(remoteTypingTimer)
    remoteTypingTimer = null
    return
  }

  typingNotice.value = 'Пользователь печатает…'
  if (remoteTypingTimer !== null) window.clearTimeout(remoteTypingTimer)
  remoteTypingTimer = window.setTimeout(() => {
    typingNotice.value = ''
    remoteTypingTimer = null
  }, 4500)
}

function whisperTyping(typing: boolean): void {
  if (!selected.value || !auth.user || !realtime) return
  realtime.channels.get(`support.ticket.${selected.value.id}`)?.whisper('typing', {
    typing,
    sender_type: 'platform_user',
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

async function claim(): Promise<void> {
  if (!selected.value) return
  busy.value = true
  error.value = ''
  try {
    await api.post(`/platform/support/tickets/${selected.value.id}/claim`)
    await openTicket(selected.value.id)
    await loadQueueOnly()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось назначить обращение.').message
  } finally {
    busy.value = false
  }
}

async function loadQueueOnly(): Promise<void> {
  const response = await api.get<ApiResponse<PlatformSupportTicket[]>>('/platform/support/tickets', {
    params: statusFilter.value ? { status: statusFilter.value } : {},
  })
  tickets.value = response.data.data
}

async function sendMessage(): Promise<void> {
  if (!selected.value || !replyText.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    stopTyping()
    const data = new FormData()
    data.append('message', replyText.value)
    replyAttachments.value.forEach((file) => data.append('attachments[]', file))
    await api.post(`/platform/support/tickets/${selected.value.id}/messages`, data)
    replyText.value = ''
    replyAttachments.value = []
    await openTicket(selected.value.id)
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось отправить сообщение.').message
  } finally {
    busy.value = false
  }
}

function pasteReplyAttachments(event: ClipboardEvent): void {
  appendClipboardImages(event, {
    currentCount: replyAttachments.value.length,
    maxCount: 5,
    onFiles: (files) => { replyAttachments.value = [...replyAttachments.value, ...files] },
    onError: (message) => { error.value = message ? formatClientError(message) : '' },
  })
}

async function createOwnerChat(): Promise<void> {
  if (!selected.value || !ownerText.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    await api.post(`/platform/support/tickets/${selected.value.id}/owner-chat`, { message: ownerText.value })
    ownerText.value = ''
    await openTicket(selected.value.id)
    await loadQueueOnly()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось создать чат с владельцем.').message
  } finally {
    busy.value = false
  }
}

async function resolve(): Promise<void> {
  if (!selected.value) return
  busy.value = true
  error.value = ''
  try {
    await api.post(`/platform/support/tickets/${selected.value.id}/resolve`, {
      ...(isDispute.value ? { decision: decision.value } : { resolution: resolution.value }),
    })
    await openTicket(selected.value.id)
    await loadQueueOnly()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось закрыть обращение.').message
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  await load()
  await setupRealtime()
})

onBeforeUnmount(() => {
  stopTyping()
  if (remoteTypingTimer !== null) window.clearTimeout(remoteTypingTimer)
  realtime?.close()
})
</script>

<template>
  <section class="platform-support">
    <header class="support-heading">
      <div>
        <h2>Очередь обращений</h2>
        <p>Клиентские обращения, споры по предоплате и приватные чаты с владельцами.</p>
      </div>
      <div class="support-tools">
        <select v-model="statusFilter" aria-label="Фильтр обращений">
          <option value="">Открытые и назначенные</option>
          <option value="resolved">Решённые</option>
          <option value="closed">Закрытые</option>
        </select>
        <BaseButton variant="secondary" :loading="loading" @click="load">Обновить</BaseButton>
      </div>
    </header>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="realtimeNotice" class="live-notice" role="status">{{ realtimeNotice }}</p>
    <div class="support-grid">
      <aside class="ticket-list">
        <button
          v-for="ticket in tickets"
          :key="ticket.id"
          type="button"
          :class="['ticket-row', { 'ticket-row--selected': selected?.id === ticket.id }]"
          @click="openTicket(ticket.id)"
        >
          <strong class="ticket-row__title">
            {{ ticket.subject }}
            <span
              v-if="ticket.unread_messages_count"
              class="support-alert-badge"
              :aria-label="`${ticket.unread_messages_count} новых сообщений`"
            >
              {{ ticket.unread_messages_count > 9 ? '9+' : ticket.unread_messages_count }}
            </span>
            <span
              v-else-if="ticket.status === 'open' && ticket.assigned_platform_user_id === null"
              class="support-new-ticket-badge"
            >
              Новая заявка
            </span>
          </strong>
          <span>{{ ticket.tenant.name }} · {{ ticket.requester_name ?? 'Пользователь' }}</span>
          <small>{{ ticket.latest_message }}</small>
          <em>{{ ticket.status === 'assigned' ? `Назначено: ${ticket.assigned_to ?? 'оператор'}` : 'Открыто' }}</em>
        </button>
        <p v-if="!loading && !tickets.length" class="empty-note">В этой очереди пока нет обращений.</p>
      </aside>

      <section v-if="selected" class="ticket-detail">
        <header class="ticket-detail__heading">
          <div>
            <p class="eyebrow">{{ selected.tenant.name }} · {{ selected.tenant.slug }}</p>
            <h3>{{ selected.subject }}</h3>
            <p v-if="selected.booking">Запись №{{ selected.booking.id }} · {{ selected.booking.service_name }}</p>
          </div>
          <BaseButton
            v-if="!['resolved', 'closed'].includes(selected.status) && selected.assigned_platform_user_id !== auth.user?.id"
            variant="secondary"
            :disabled="busy || (selected.assigned_platform_user_id !== null && auth.user?.role !== 'superuser')"
            @click="claim"
          >
            {{ selected.assigned_to ? `Назначено: ${selected.assigned_to}` : 'Взять обращение' }}
          </BaseButton>
        </header>

        <div class="message-thread">
          <article v-for="message in selected.messages ?? []" :key="message.id" class="thread-message">
            <strong>{{ message.sender_name }}</strong>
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
          <p v-if="!selected.messages?.length" class="empty-note">Сообщений пока нет.</p>
        </div>
        <p v-if="typingNotice" class="typing-notice" role="status">{{ typingNotice }}</p>

        <form v-if="canReply && !['resolved','closed'].includes(selected.status)" class="reply-form" @submit.prevent="sendMessage" @paste="pasteReplyAttachments">
          <label><span>Сообщение</span><textarea v-model="replyText" rows="3" maxlength="5000" required @input="onReplyInput" @blur="stopTyping" /></label>
          <div class="reply-file-picker">
            <span>Изображения (до 5, JPEG/PNG/WebP, до 5 МБ каждое)</span>
            <ImageUploadDialog
              :current-count="replyAttachments.length"
              :max-count="5"
              :disabled="busy"
              @files="replyAttachments = [...replyAttachments, ...$event]"
            />
          </div>
          <ul v-if="replyAttachments.length" class="selected-files">
            <li v-for="file in replyAttachments" :key="`${file.name}-${file.lastModified}`">{{ file.name }}</li>
          </ul>
          <BaseButton type="submit" :loading="busy">Отправить</BaseButton>
        </form>

        <form
          v-if="selected.requester_type === 'customer' && selected.booking && canReply && !selected.owner_chat_id"
          class="reply-form owner-chat-form"
          @submit.prevent="createOwnerChat"
        >
          <h4>Внутренний чат с владельцем</h4>
          <label><span>Опишите вопрос владельцу</span><textarea v-model="ownerText" rows="3" maxlength="5000" required /></label>
          <BaseButton type="submit" variant="secondary" :loading="busy">Создать чат</BaseButton>
        </form>
        <p v-else-if="selected.owner_chat_id" class="empty-note">Для этого обращения уже создан отдельный чат с владельцем.</p>

        <form v-if="canReply && !['resolved','closed'].includes(selected.status)" class="resolve-form" @submit.prevent="resolve">
          <h4>Завершить обращение</h4>
          <template v-if="isDispute">
            <label><span>Решение по спору</span>
              <select v-model="decision" required>
                <option disabled value="">Выберите решение</option>
                <option value="refund">Вернуть предоплату клиенту</option>
                <option value="payout" :disabled="selected.tenant.is_frozen">Выплатить компании</option>
              </select>
            </label>
            <p v-if="selected.tenant.is_frozen" class="empty-note">
              Организация заморожена или архивирована, поэтому выплатить ей средства нельзя.
            </p>
          </template>
          <label v-else><span>Решение</span><textarea v-model="resolution" rows="2" required maxlength="5000" /></label>
          <BaseButton type="submit" variant="secondary" :loading="busy">Закрыть обращение</BaseButton>
        </form>
      </section>
      <section v-else class="ticket-detail empty-note">Выберите обращение из списка.</section>
    </div>
  </section>
</template>

<style scoped>
.platform-support { display: grid; gap: 1rem; }
.support-heading,.support-tools,.ticket-detail__heading { align-items: center; display: flex; flex-wrap: wrap; gap: .8rem; justify-content: space-between; }
.support-heading h2,.ticket-detail h3 { margin: 0; }
.support-heading p,.ticket-detail__heading p { color: #66776c; margin: .35rem 0 0; }
.support-tools select,.reply-form textarea,.resolve-form textarea,.reply-form input,.resolve-form select { border: 1px solid #d5dfd7; border-radius: .65rem; min-height: 2.7rem; padding: .6rem; }
.support-grid { display: grid; gap: 1rem; grid-template-columns: minmax(17rem, .75fr) minmax(0, 1.5fr); }
.ticket-list,.ticket-detail { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; min-width: 0; padding: .85rem; }
.ticket-list { align-content: start; display: grid; gap: .45rem; max-height: 72vh; overflow-y: auto; }
.ticket-row { background: #fff; border: 1px solid #e6ece7; border-radius: .7rem; color: inherit; cursor: pointer; display: grid; gap: .25rem; padding: .7rem; text-align: left; }
.ticket-row__title { align-items: center; display: flex; flex-wrap: wrap; gap: .45rem; }
.ticket-row .support-alert-badge,.ticket-row .support-new-ticket-badge { border-radius: 999px; display: inline-flex; font-size: .68rem; font-weight: 800; justify-content: center; line-height: 1; padding: .25rem .5rem; }
.ticket-row .support-alert-badge { background: #c94b40; color: #fff; min-height: 1.15rem; min-width: 1.15rem; padding: .25rem .35rem; }
.ticket-row .support-new-ticket-badge { background: #c94b40; color: #fff; }
.ticket-row--selected { border-color: #5b8773; background: #f3f7f3; }
.ticket-row span,.ticket-row small,.ticket-row em { color: #66776c; font-size: .82rem; font-style: normal; overflow-wrap: anywhere; }
.ticket-detail { display: grid; gap: 1rem; align-content: start; }
.message-thread { display: grid; gap: .6rem; max-height: 40vh; overflow-y: auto; }
.thread-message { background: #f5f7f3; border-radius: .75rem; padding: .75rem; }
.thread-message p { margin: .4rem 0; white-space: pre-wrap; }
.thread-message time { color: #829087; font-size: .75rem; }
.message-attachments { display: flex; flex-wrap: wrap; gap: .65rem; }
.message-attachments a { color: #31574e; display: grid; font-size: .8rem; gap: .3rem; max-width: min(100%, 22rem); text-decoration: none; }
.message-attachments img { border: 1px solid #dfe7df; border-radius: .6rem; max-height: 20rem; max-width: 100%; object-fit: contain; }
.reply-form,.resolve-form { border-top: 1px solid #e6ece7; display: grid; gap: .6rem; padding-top: .8rem; }
.reply-form label,.resolve-form label,.reply-file-picker { display: grid; gap: .35rem; }
.reply-form textarea,.resolve-form textarea { resize: vertical; }
.owner-chat-form { background: #f8faf8; border: 1px solid #e4ebe5; border-radius: .8rem; padding: .8rem; }
.owner-chat-form h4,.resolve-form h4 { margin: 0; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .12em; }
.empty-note { color: #66776c; margin: 0; padding: .8rem; }
.live-notice { background: #eaf3ec; border-radius: .65rem; color: #31574e; margin: 0; padding: .7rem .85rem; }
.typing-notice { color: #66776c; font-size: .9rem; font-style: italic; margin: 0; }
.selected-files { color: #66776c; font-size: .85rem; margin: 0; padding-left: 1.2rem; }
.message--error { color: #9c3d32; }
@media (max-width: 760px) { .support-grid { grid-template-columns: 1fr; } .ticket-list { max-height: 35vh; } }
</style>
