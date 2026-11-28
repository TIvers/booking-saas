<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, SupportTicket } from '@/api/types'

const tickets = ref<SupportTicket[]>([])
const selected = ref<SupportTicket | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const form = reactive({ topic: 'other', subject: '', message: '', booking_id: '' })
const reply = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<SupportTicket[]>>('/support/tickets')
    tickets.value = response.data.data
    if (selected.value) {
      const current = tickets.value.find((ticket) => ticket.id === selected.value?.id)
      if (current) await open(current.id)
    }
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить обращения.').message
  } finally {
    loading.value = false
  }
}

async function open(id: number): Promise<void> {
  try {
    const response = await api.get<ApiResponse<SupportTicket>>(`/support/tickets/${id}`)
    selected.value = response.data.data
    error.value = ''
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось открыть обращение.').message
  }
}

async function create(): Promise<void> {
  saving.value = true
  error.value = ''
  try {
    const response = await api.post<ApiResponse<SupportTicket>>('/support/tickets', {
      topic: form.topic,
      subject: form.subject,
      message: form.message,
      ...(form.booking_id ? { booking_id: Number(form.booking_id) } : {}),
    })
    form.subject = ''
    form.message = ''
    form.booking_id = ''
    await load()
    await open(response.data.data.id)
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось отправить обращение.').message
  } finally {
    saving.value = false
  }
}

async function sendReply(): Promise<void> {
  if (!selected.value || !reply.value.trim()) return
  saving.value = true
  error.value = ''
  try {
    await api.post(`/support/tickets/${selected.value.id}/messages`, { message: reply.value })
    reply.value = ''
    await open(selected.value.id)
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось отправить сообщение.').message
  } finally {
    saving.value = false
  }
}

onMounted(load)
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
    <div class="support-layout">
      <section class="support-compose">
        <h2>Новое обращение</h2>
        <form @submit.prevent="create">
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
          <BaseButton type="submit" :loading="saving">Отправить</BaseButton>
        </form>
      </section>
      <section class="support-history">
        <h2>История обращений</h2>
        <div class="ticket-list">
          <button v-for="ticket in tickets" :key="ticket.id" type="button" class="ticket-row" @click="open(ticket.id)">
            <strong>{{ ticket.subject }}</strong>
            <span>{{ ticket.booking ? `Запись №${ticket.booking.id}` : 'Без привязки к записи' }}</span>
            <small>{{ ticket.status === 'resolved' ? 'Решено' : ticket.status === 'closed' ? 'Закрыто' : 'Открыто' }}</small>
          </button>
          <p v-if="!loading && !tickets.length" class="empty-note">Обращений пока нет.</p>
        </div>
        <article v-if="selected" class="thread">
          <h3>{{ selected.subject }}</h3>
          <p v-if="selected.resolution" class="resolution-note">{{ selected.resolution }}</p>
          <div v-for="message in selected.messages ?? []" :key="message.id" class="thread-message">
            <strong>{{ message.sender_name }}</strong>
            <p>{{ message.body }}</p>
            <time>{{ new Date(message.created_at).toLocaleString() }}</time>
          </div>
          <form v-if="selected.status !== 'resolved' && selected.status !== 'closed'" class="reply-form" @submit.prevent="sendReply">
            <label><span>Ответить</span><textarea v-model.trim="reply" rows="3" required maxlength="5000" /></label>
            <BaseButton type="submit" :loading="saving">Отправить ответ</BaseButton>
          </form>
          <p v-else class="empty-note">Обращение закрыто. Отправьте новое, если вопрос остался.</p>
        </article>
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
.support-compose label,.reply-form label { display: grid; gap: .35rem; }
.support-compose input,.support-compose select,.support-compose textarea,.reply-form textarea { border: 1px solid #d5dfd7; border-radius: .6rem; min-height: 2.6rem; padding: .6rem; }
.support-compose textarea,.reply-form textarea { resize: vertical; }
.ticket-list { display: grid; gap: .45rem; }
.ticket-row { background: #fff; border: 1px solid #e6ece7; border-radius: .7rem; cursor: pointer; display: grid; gap: .25rem; padding: .7rem; text-align: left; }
.ticket-row span,.ticket-row small,.empty-note { color: #66776c; }
.thread { border-top: 1px solid #e6ece7; display: grid; gap: .6rem; padding-top: .8rem; }
.thread h3 { margin: 0; }
.resolution-note { background: #eaf3ec; border-radius: .6rem; color: #31574e; margin: 0; padding: .7rem; }
.thread-message { background: #f5f7f3; border-radius: .7rem; padding: .7rem; }
.thread-message p { margin: .35rem 0; white-space: pre-wrap; }
.thread-message time { color: #829087; font-size: .75rem; }
.message--error { color: #9c3d32; }
@media (max-width: 760px) { .support-layout { grid-template-columns: 1fr; } }
</style>
