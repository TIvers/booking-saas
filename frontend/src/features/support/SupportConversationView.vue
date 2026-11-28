<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, SupportTicket } from '@/api/types'

const route = useRoute()
const ticket = ref<SupportTicket | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const reply = ref('')
const attachments = ref<File[]>([])

async function load(): Promise<void> {
  const ticketId = Number(route.params.ticketId)
  if (!Number.isSafeInteger(ticketId) || ticketId < 1) {
    error.value = 'Обращение не найдено.'
    return
  }

  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<SupportTicket>>(`/support/tickets/${ticketId}`)
    ticket.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось открыть обращение.').message
    ticket.value = null
  } finally {
    loading.value = false
  }
}

function updateAttachments(event: Event): void {
  const input = event.target as HTMLInputElement
  attachments.value = Array.from(input.files ?? [])
}

async function sendReply(): Promise<void> {
  if (!ticket.value || !reply.value.trim()) return

  saving.value = true
  error.value = ''
  try {
    const data = new FormData()
    data.append('message', reply.value)
    attachments.value.forEach((file) => data.append('attachments[]', file))
    await api.post(`/support/tickets/${ticket.value.id}/messages`, data)
    reply.value = ''
    attachments.value = []
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось отправить сообщение.').message
  } finally {
    saving.value = false
  }
}

onMounted(load)
watch(() => route.params.ticketId, load)
</script>

<template>
  <section class="conversation-page">
    <header class="conversation-heading">
      <div>
        <RouterLink :to="{ name: 'support', params: { tenantSlug: route.params.tenantSlug } }">
          Назад к обращениям
        </RouterLink>
        <p class="eyebrow">СВЯЗЬ С ПЛАТФОРМОЙ</p>
        <h1>{{ ticket?.subject ?? 'Переписка' }}</h1>
      </div>
      <BaseButton variant="secondary" :loading="loading" @click="load">Обновить</BaseButton>
    </header>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <section v-if="loading && !ticket" class="conversation-card" role="status">Загружаем переписку…</section>
    <section v-else-if="ticket" class="conversation-card">
      <p v-if="ticket.booking" class="ticket-context">Запись №{{ ticket.booking.id }}</p>
      <p v-if="ticket.resolution" class="resolution-note">{{ ticket.resolution }}</p>
      <div class="message-thread">
        <article v-for="message in ticket.messages ?? []" :key="message.id" class="thread-message">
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
        <p v-if="!ticket.messages?.length" class="empty-note">Сообщений пока нет.</p>
      </div>
      <form
        v-if="ticket.status !== 'resolved' && ticket.status !== 'closed'"
        class="reply-form"
        @submit.prevent="sendReply"
      >
        <label><span>Ответить</span><textarea v-model.trim="reply" rows="4" required maxlength="5000" /></label>
        <label class="file-picker">
          <span>Изображения (до 5, JPEG/PNG/WebP, до 5 МБ каждое)</span>
          <input type="file" accept="image/jpeg,image/png,image/webp" multiple @change="updateAttachments" />
        </label>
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
.conversation-page { display: grid; gap: 1rem; margin: 0 auto; max-width: 76rem; }
.conversation-heading { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.conversation-heading h1 { margin: .25rem 0 0; }
.conversation-heading a { color: #31574e; font-weight: 700; text-decoration: none; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: .8rem 0 0; }
.conversation-card { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; display: grid; gap: 1rem; padding: 1rem; }
.ticket-context,.resolution-note { margin: 0; }
.ticket-context { color: #66776c; }
.resolution-note { background: #eaf3ec; border-radius: .6rem; color: #31574e; padding: .7rem; }
.message-thread { display: grid; gap: .75rem; }
.thread-message { background: #f5f7f3; border-radius: .75rem; display: grid; gap: .35rem; padding: .85rem; }
.thread-message p { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.thread-message time { color: #829087; font-size: .75rem; }
.message-attachments { display: flex; flex-wrap: wrap; gap: .65rem; }
.message-attachments a { color: #31574e; display: grid; font-size: .8rem; gap: .3rem; max-width: min(100%, 22rem); text-decoration: none; }
.message-attachments img { border: 1px solid #dfe7df; border-radius: .6rem; max-height: 20rem; max-width: 100%; object-fit: contain; }
.reply-form { border-top: 1px solid #e6ece7; display: grid; gap: .75rem; padding-top: 1rem; }
.reply-form label { display: grid; gap: .4rem; }
.reply-form textarea,.file-picker input { border: 1px solid #d5dfd7; border-radius: .6rem; padding: .65rem; }
.reply-form textarea { resize: vertical; }
.file-picker input { min-height: auto; }
.selected-files { color: #66776c; font-size: .85rem; margin: 0; padding-left: 1.2rem; }
.empty-note { color: #66776c; margin: 0; }
.message--error { color: #9c3d32; }
</style>
