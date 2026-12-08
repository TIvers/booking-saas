<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import ImageUploadDialog from '@/components/ui/ImageUploadDialog.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, SupportTicket } from '@/api/types'
import { useSupportUnreadStore } from '@/stores/supportUnread'
import { appendClipboardImages } from '@/utils/clipboardImages'

const tickets = ref<SupportTicket[]>([])
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const form = reactive({ topic: 'other', subject: '', message: '', booking_id: '' })
const attachments = ref<File[]>([])
const router = useRouter()
const supportUnread = useSupportUnreadStore()

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<SupportTicket[]>>('/support/tickets')
    tickets.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить обращения.').message
  } finally {
    loading.value = false
  }
}

async function open(id: number): Promise<void> {
  await router.push({ name: 'support-conversation', params: { ticketId: id } })
}

async function create(): Promise<void> {
  saving.value = true
  error.value = ''
  try {
    const data = new FormData()
    data.append('topic', form.topic)
    data.append('subject', form.subject)
    data.append('message', form.message)
    if (form.booking_id) data.append('booking_id', form.booking_id)
    attachments.value.forEach((file) => data.append('attachments[]', file))
    const response = await api.post<ApiResponse<SupportTicket>>('/support/tickets', data)
    form.subject = ''
    form.message = ''
    form.booking_id = ''
    attachments.value = []
    await load()
    await open(response.data.data.id)
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось отправить обращение.').message
  } finally {
    saving.value = false
  }
}

function pasteAttachments(event: ClipboardEvent): void {
  appendClipboardImages(event, {
    currentCount: attachments.value.length,
    maxCount: 5,
    onFiles: (files) => { attachments.value = [...attachments.value, ...files] },
    onError: (message) => { error.value = message ? formatClientError(message) : '' },
  })
}

onMounted(load)
watch(() => supportUnread.activityVersion, () => void load())
</script>

<template>
  <section class="support-page">
    <header class="page-heading">
      <div>
        <p class="eyebrow">СВЯЗЬ С ПЛАТФОРМОЙ</p>
        <h1>Обращения</h1>
        <p>Создайте тему, опишите вопрос и при необходимости укажите номер записи.</p>
      </div>
      <BaseButton variant="secondary" :loading="loading" @click="load">Обновить</BaseButton>
    </header>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="supportUnread.realtimeError" class="message message--error" role="status">{{ supportUnread.realtimeError }}</p>
    <p v-if="supportUnread.unreadError" class="message message--error" role="status">{{ supportUnread.unreadError }}</p>
    <div class="support-layout">
      <section class="support-compose">
        <h2>Новое обращение</h2>
        <form @submit.prevent="create" @paste="pasteAttachments">
          <label><span>Тема</span>
            <select v-model="form.topic">
              <option value="booking">Запись</option>
              <option value="payment">Оплата</option>
              <option value="organization">Организация</option>
              <option value="other">Другое</option>
            </select>
          </label>
          <label><span>Заголовок</span><input v-model.trim="form.subject" required minlength="3" maxlength="180" /></label>
          <label><span>Номер записи (необязательно)</span><input v-model="form.booking_id" type="number" min="1" /></label>
          <label><span>Сообщение</span><textarea v-model.trim="form.message" required minlength="3" maxlength="5000" rows="5" /></label>
          <div class="support-file-picker">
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
          <BaseButton type="submit" :loading="saving">Отправить</BaseButton>
        </form>
      </section>
      <section class="support-history">
        <h2>История обращений</h2>
        <div class="ticket-list">
          <button v-for="ticket in tickets" :key="ticket.id" type="button" class="ticket-row" @click="open(ticket.id)">
            <strong>
              {{ ticket.subject }}
              <span
                v-if="ticket.unread_messages_count"
                class="new-activity"
                :aria-label="`${ticket.unread_messages_count} новых сообщений`"
              >
                {{ ticket.unread_messages_count > 9 ? '9+' : ticket.unread_messages_count }}
              </span>
            </strong>
            <span>{{ ticket.booking ? `Запись №${ticket.booking.id}` : 'Без привязки к записи' }}</span>
            <small>{{ ticket.status === 'resolved' ? 'Решено' : ticket.status === 'closed' ? 'Закрыто' : 'Открыто' }}</small>
          </button>
          <p v-if="!loading && !tickets.length" class="empty-note">Обращений пока нет.</p>
        </div>
      </section>
    </div>
  </section>
</template>

<style scoped>
.support-page { display: grid; gap: 1rem; margin: 0 auto; max-width: 76rem; }
.page-heading { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.page-heading h1 { margin: 0; }
.page-heading p:not(.eyebrow) { color: #66776c; margin: .35rem 0 0; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .45rem; }
.support-layout { align-items: start; display: grid; gap: 1rem; grid-template-columns: minmax(17rem,.8fr) minmax(0,1.2fr); }
.support-compose,.support-history { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; display: grid; gap: .8rem; padding: 1rem; }
.support-compose h2,.support-history h2 { font-size: 1.1rem; margin: 0; }
.support-compose form,.reply-form { display: grid; gap: .7rem; }
.support-compose label,.reply-form label,.support-file-picker { display: grid; gap: .35rem; }
.support-compose input,.support-compose select,.support-compose textarea,.reply-form textarea { border: 1px solid #d5dfd7; border-radius: .6rem; min-height: 2.6rem; padding: .6rem; }
.selected-files { color: #66776c; font-size: .85rem; margin: 0; padding-left: 1.2rem; }
.support-compose textarea,.reply-form textarea { resize: vertical; }
.ticket-list { display: grid; gap: .45rem; }
.ticket-row { background: #fff; border: 1px solid #e6ece7; border-radius: .7rem; cursor: pointer; display: grid; gap: .25rem; padding: .7rem; text-align: left; }
.ticket-row span,.ticket-row small,.empty-note { color: #66776c; }
.ticket-row strong { align-items: center; display: flex; flex-wrap: wrap; gap: .5rem; }
.new-activity { align-items: center; background: #c94b40; border-radius: 999px; color: #fff !important; display: inline-flex; font-size: .68rem; font-weight: 800; justify-content: center; line-height: 1; min-height: 1.15rem; min-width: 1.15rem; padding: 0 .3rem; }
.message--error { color: #9c3d32; }
@media (max-width: 760px) { .support-layout { grid-template-columns: 1fr; } }
</style>
