<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import ImageUploadDialog from '@/components/ui/ImageUploadDialog.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, OrganizationChat } from '@/api/types'
import { connectSupportRealtime, type SupportRealtimeConnection } from '@/composables/useSupportRealtime'
import { useAuthStore } from '@/stores/auth'
import { useOrganizationChatUnreadStore } from '@/stores/organizationChatUnread'
import { appendClipboardImages, appendImageFiles } from '@/utils/clipboardImages'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const unread = useOrganizationChatUnreadStore()
const chats = ref<OrganizationChat[]>([])
const chat = ref<OrganizationChat | null>(null)
const message = ref('')
const attachments = ref<File[]>([])
const imagePreviewDialog = ref<HTMLDialogElement | null>(null)
const previewAttachment = ref<{ name: string; url: string } | null>(null)
const isDraggingFiles = ref(false)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const realtimeNotice = ref('')
const visibleNewMessageIds = new Set<number>()
const dismissedNewMessageIds = new Set<number>()
const newMessageIndicatorsVisible = ref(false)
const managerMode = computed(() => auth.canManageTenant)
const firstNewMessageId = computed(() => newMessageIndicatorsVisible.value
  ? chat.value?.messages?.find((item) => visibleNewMessageIds.has(item.id))?.id ?? null
  : null)
const selectedChatId = computed(() => {
  const value = Number(route.params.chatId)
  return Number.isSafeInteger(value) && value > 0 ? value : null
})
const canReply = computed(() =>
  !managerMode.value || chat.value?.assigned_tenant_user_id === auth.user?.id,
)
const canDropImages = computed(() => !managerMode.value || Boolean(chat.value && canReply.value))
const dropHint = computed(() => {
  if (!managerMode.value) return 'Отпустите, чтобы прикрепить изображения'
  if (!chat.value) return 'Сначала выберите чат клиента'
  if (!canReply.value) {
    return chat.value.assigned_tenant_user_id
      ? 'Этот чат ведёт другой сотрудник'
      : 'Сначала возьмите чат в работу'
  }
  return 'Отпустите, чтобы прикрепить изображения'
})
let realtime: SupportRealtimeConnection | null = null
let newMessageTimer: number | null = null

function clearNewMessageTimer(): void {
  if (newMessageTimer !== null) window.clearTimeout(newMessageTimer)
  newMessageTimer = null
}

function clearMessageFlags(): void {
  if (!chat.value?.messages) return
  chat.value = {
    ...chat.value,
    messages: chat.value.messages.map((item) => ({ ...item, is_new: false })),
  }
}

function dismissNewMessageIndicators(): void {
  clearNewMessageTimer()
  for (const id of visibleNewMessageIds) dismissedNewMessageIds.add(id)
  for (const item of chat.value?.messages ?? []) {
    if (item.is_new) dismissedNewMessageIds.add(item.id)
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

function preserveNewMessages(loadedChat: OrganizationChat | null): OrganizationChat | null {
  if (!loadedChat?.messages) return loadedChat

  const freshMessageIds = loadedChat.messages
    .filter((item) => item.is_new && !visibleNewMessageIds.has(item.id) && !dismissedNewMessageIds.has(item.id))
    .map((item) => item.id)
  if (freshMessageIds.length > 0) {
    for (const id of freshMessageIds) visibleNewMessageIds.add(id)
    newMessageIndicatorsVisible.value = true
    restartNewMessageTimer()
  }

  return {
    ...loadedChat,
    messages: loadedChat.messages.map((item) => ({
      ...item,
      is_new: newMessageIndicatorsVisible.value && visibleNewMessageIds.has(item.id),
    })),
  }
}

async function loadList(): Promise<void> {
  if (!managerMode.value) {
    const response = await api.get<ApiResponse<OrganizationChat | null>>('/organization-chat')
    chat.value = preserveNewMessages(response.data.data)
    return
  }

  const response = await api.get<ApiResponse<OrganizationChat[]>>('/manage/client-chats')
  chats.value = response.data.data
  if (selectedChatId.value) await loadChat(selectedChatId.value)
  else chat.value = null
}

async function loadChat(id: number): Promise<void> {
  const response = await api.get<ApiResponse<OrganizationChat>>(`/manage/client-chats/${id}`)
  chat.value = preserveNewMessages(response.data.data)
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    await loadList()
    await unread.refresh()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить чат.').message
  } finally {
    loading.value = false
  }
}

async function selectChat(id: number): Promise<void> {
  await router.push({ name: 'manage-client-chats', params: { ...route.params, chatId: id } })
}

async function claimChat(): Promise<void> {
  if (!chat.value) return
  saving.value = true
  error.value = ''
  try {
    await api.post(`/manage/client-chats/${chat.value.id}/claim`)
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось взять чат.').message
  } finally {
    saving.value = false
  }
}

async function openImagePreview(attachment: { name: string; url: string }): Promise<void> {
  previewAttachment.value = attachment
  await nextTick()
  if (imagePreviewDialog.value && !imagePreviewDialog.value.open) {
    imagePreviewDialog.value.showModal()
  }
}

function closeImagePreview(): void {
  imagePreviewDialog.value?.close()
}

function closeImagePreviewOnBackdrop(event: MouseEvent): void {
  if (event.target === imagePreviewDialog.value) closeImagePreview()
}

function pasteAttachments(event: ClipboardEvent): void {
  appendClipboardImages(event, {
    currentCount: attachments.value.length,
    maxCount: 5,
    onFiles: (files) => { attachments.value = [...attachments.value, ...files] },
    onError: (message) => { error.value = message ? formatClientError(message) : '' },
  })
}

async function sendMessage(): Promise<void> {
  if (!message.value.trim() || saving.value || (managerMode.value && !canReply.value)) return
  saving.value = true
  error.value = ''
  try {
    const data = new FormData()
    data.append('message', message.value)
    attachments.value.forEach((file) => data.append('attachments[]', file))
    if (managerMode.value && chat.value) {
      await api.post(`/manage/client-chats/${chat.value.id}/messages`, data)
    } else {
      await api.post('/organization-chat/messages', data)
    }
    dismissNewMessageIndicators()
    message.value = ''
    attachments.value = []
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось отправить сообщение.').message
  } finally {
    saving.value = false
  }
}

function hasDraggedFiles(event: DragEvent): boolean {
  return Array.from(event.dataTransfer?.types ?? []).includes('Files')
}

function handlePageDragEnter(event: DragEvent): void {
  if (!hasDraggedFiles(event)) return
  event.preventDefault()
  isDraggingFiles.value = true
}

function handlePageDragOver(event: DragEvent): void {
  if (!hasDraggedFiles(event)) return
  event.preventDefault()
  if (event.dataTransfer) event.dataTransfer.dropEffect = canDropImages.value ? 'copy' : 'none'
}

function handlePageDragLeave(event: DragEvent): void {
  if (!hasDraggedFiles(event)) return
  const root = event.currentTarget
  if (root instanceof HTMLElement && event.relatedTarget instanceof Node && root.contains(event.relatedTarget)) {
    return
  }
  isDraggingFiles.value = false
}

function handlePageDrop(event: DragEvent): void {
  if (!hasDraggedFiles(event)) return
  event.preventDefault()
  isDraggingFiles.value = false

  if (!canDropImages.value) {
    error.value = dropHint.value
    return
  }

  const files = Array.from(event.dataTransfer?.files ?? [])
  appendImageFiles(files, {
    currentCount: attachments.value.length,
    maxCount: 5,
    onFiles: (newFiles) => { attachments.value = [...attachments.value, ...newFiles] },
    onError: (message) => { error.value = message ? formatClientError(message) : '' },
  })
}

function handleMessageKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return
  event.preventDefault()
  void sendMessage()
}

async function connectToChat(): Promise<void> {
  realtime?.close()
  realtime = null
  const currentChat = chat.value
  if (!currentChat) return
  try {
    realtime = await connectSupportRealtime(false, [{
      name: `organization-chat.thread.${currentChat.id}`,
      onActivity: () => void load(),
      onError: () => {
        realtimeNotice.value = formatClientError('Не удалось подключиться к онлайн-переписке.', 'CLIENT-NET-001')
      },
    }])
    if (!realtime) realtimeNotice.value = formatClientError('Онлайн-переписка сейчас недоступна.', 'CLIENT-NET-001')
    else realtimeNotice.value = ''
  } catch (requestError) {
    realtimeNotice.value = getApiProblem(requestError, 'Не удалось подключить онлайн-переписку.').message
  }
}

onMounted(async () => {
  await load()
})
watch(() => route.params.chatId, async () => {
  resetNewMessageIndicators()
  await load()
  await connectToChat()
})
watch(() => unread.activityVersion, async () => {
  await load()
  await connectToChat()
})
watch(() => chat.value?.id, () => void connectToChat())
onBeforeUnmount(() => {
  clearNewMessageTimer()
  realtime?.close()
})
</script>

<template>
  <section
    class="organization-chat"
    @dragenter="handlePageDragEnter"
    @dragover="handlePageDragOver"
    @dragleave="handlePageDragLeave"
    @drop="handlePageDrop"
  >
    <div v-if="isDraggingFiles" class="chat-drop-overlay" role="status" aria-live="polite">
      <div class="chat-drop-overlay__panel">
        <strong>{{ dropHint }}</strong>
        <span>Форматы JPEG, PNG или WebP · до 5 МБ на изображение</span>
      </div>
    </div>
    <header class="chat-heading">
      <div>
        <p class="eyebrow">{{ managerMode ? 'ОБЩЕНИЕ С КЛИЕНТАМИ' : 'СВЯЗЬ С ОРГАНИЗАЦИЕЙ' }}</p>
        <h1>{{ managerMode ? 'Чат с клиентом' : 'Чат' }}</h1>
      </div>
      <BaseButton variant="secondary" :loading="loading" @click="load">Обновить</BaseButton>
    </header>

    <p v-if="error" class="message--error" role="alert">{{ error }}</p>
    <p v-if="realtimeNotice" class="chat-notice" role="status">{{ realtimeNotice }}</p>

    <div :class="['chat-layout', { 'chat-layout--manager': managerMode }]">
      <aside v-if="managerMode" class="chat-list" aria-label="Чаты клиентов">
        <h2>Чаты клиентов</h2>
        <button
          v-for="item in chats"
          :key="item.id"
          type="button"
          :class="['chat-list__item', { 'chat-list__item--active': item.id === chat?.id }]"
          @click="selectChat(item.id)"
        >
          <strong>{{ item.customer_name || 'Клиент' }}</strong>
          <span>{{ item.assigned_to ? `Взял: ${item.assigned_to}` : 'Ожидает ответа' }}</span>
          <small v-if="item.unread_messages_count" class="chat-badge">
            {{ item.unread_messages_count > 9 ? '9+' : item.unread_messages_count }}
          </small>
        </button>
        <p v-if="!loading && chats.length === 0" class="empty-note">Чатов пока нет.</p>
      </aside>

      <section v-if="chat" class="chat-panel chat-panel--conversation">
        <header class="chat-panel__heading">
          <div>
            <h2>{{ managerMode ? chat.customer_name || 'Клиент' : 'Переписка с организацией' }}</h2>
            <p v-if="managerMode && chat.assigned_to">
              Чат ведёт {{ chat.assigned_to }}
            </p>
          </div>
          <BaseButton
            v-if="managerMode && !chat.assigned_tenant_user_id"
            variant="secondary"
            :loading="saving"
            @click="claimChat"
          >
            Взять чат
          </BaseButton>
        </header>

        <div class="chat-messages" aria-label="История переписки">
          <template v-for="item in chat.messages ?? []" :key="item.id">
            <p v-if="item.id === firstNewMessageId" class="new-messages-divider">Новые сообщения</p>
            <article
              :class="['chat-message', {
                'chat-message--own': item.sender_id === auth.user?.id,
                'chat-message--new': item.is_new,
              }]"
            >
              <div class="chat-message__heading">
                <strong>{{ item.sender_name }}</strong>
                <span v-if="item.is_new" class="chat-message__new-label">Новое</span>
              </div>
              <p>{{ item.body }}</p>
              <div v-if="item.attachments?.length" class="chat-attachments">
                <div
                  v-for="attachment in item.attachments"
                  :key="attachment.id"
                  class="chat-attachment"
                >
                  <button
                    class="chat-attachment__preview"
                    type="button"
                    :aria-label="`Увеличить изображение ${attachment.name}`"
                    @click="openImagePreview(attachment)"
                  >
                    <img :src="attachment.url" :alt="attachment.name" loading="lazy" />
                  </button>
                  <a :href="attachment.url" target="_blank" rel="noopener noreferrer">
                    {{ attachment.name }}
                  </a>
                </div>
              </div>
              <time>{{ new Date(item.created_at).toLocaleString() }}</time>
            </article>
          </template>
          <p v-if="chat.messages?.length === 0" class="empty-note">Напишите первое сообщение.</p>
        </div>

        <form v-if="canReply" class="chat-compose" @submit.prevent="sendMessage" @paste="pasteAttachments">
          <textarea
            v-model.trim="message"
            rows="3"
            maxlength="5000"
            required
            placeholder="Ваше сообщение…"
            @keydown="handleMessageKeydown"
            @focus="dismissNewMessageIndicators"
          />
          <div class="chat-image-picker">
            <span>Изображения (до 5, JPEG/PNG/WebP)</span>
            <ImageUploadDialog
              :current-count="attachments.length"
              :max-count="5"
              :disabled="saving || !canDropImages"
              @files="attachments = [...attachments, ...$event]"
            />
          </div>
          <ul v-if="attachments.length" class="selected-files">
            <li v-for="file in attachments" :key="`${file.name}-${file.lastModified}`">{{ file.name }}</li>
          </ul>
          <BaseButton type="submit" :loading="saving">Отправить</BaseButton>
        </form>
        <p v-else class="chat-assigned-note">
          {{ chat.assigned_tenant_user_id ? 'Этот чат ведёт другой сотрудник.' : 'Этот чат никто не взял.' }}
        </p>
      </section>
      <section v-else-if="!managerMode" class="chat-panel">
        <p class="empty-note">Задайте вопрос организации — переписка сохранится здесь.</p>
        <form class="chat-compose" @submit.prevent="sendMessage" @paste="pasteAttachments">
          <textarea
            v-model.trim="message"
            rows="3"
            maxlength="5000"
            required
            placeholder="Ваше сообщение…"
            @keydown="handleMessageKeydown"
            @focus="dismissNewMessageIndicators"
          />
          <div class="chat-image-picker">
            <span>Изображения (до 5, JPEG/PNG/WebP)</span>
            <ImageUploadDialog
              :current-count="attachments.length"
              :max-count="5"
              :disabled="saving || !canDropImages"
              @files="attachments = [...attachments, ...$event]"
            />
          </div>
          <ul v-if="attachments.length" class="selected-files">
            <li v-for="file in attachments" :key="`${file.name}-${file.lastModified}`">{{ file.name }}</li>
          </ul>
          <BaseButton type="submit" :loading="saving">Начать чат</BaseButton>
        </form>
      </section>
      <section v-else class="chat-panel chat-panel--empty">
        <p class="empty-note">Выберите чат клиента из списка.</p>
      </section>
    </div>

    <Teleport to="body">
      <dialog
        v-if="previewAttachment"
        ref="imagePreviewDialog"
        class="image-preview"
        aria-label="Просмотр изображения"
        @click="closeImagePreviewOnBackdrop"
        @close="previewAttachment = null"
      >
        <button class="image-preview__close" type="button" aria-label="Закрыть" @click="closeImagePreview">
          ×
        </button>
        <img :src="previewAttachment.url" :alt="previewAttachment.name" />
        <p>{{ previewAttachment.name }}</p>
      </dialog>
    </Teleport>
  </section>
</template>

<style scoped>
.organization-chat { display: grid; gap: 1rem; margin: 0 auto; max-width: 76rem; min-width: 0; position: relative; width: 100%; }
.chat-drop-overlay { align-items: center; background: rgb(20 46 37 / .76); display: grid; inset: 0; justify-items: center; padding: 1rem; pointer-events: none; position: fixed; z-index: 1000; }
.chat-drop-overlay__panel { border: 2px dashed #fff; border-radius: 1rem; color: #fff; display: grid; gap: .55rem; max-width: 34rem; padding: 2rem; text-align: center; }
.chat-drop-overlay__panel strong { font-size: clamp(1.15rem, 3vw, 1.8rem); }
.chat-drop-overlay__panel span { font-size: .9rem; }
.chat-heading,.chat-panel__heading { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.chat-heading h1,.chat-panel__heading h2 { margin: 0; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .45rem; }
.chat-layout { display: grid; gap: 1rem; }
.chat-layout--manager { grid-template-columns: minmax(15rem,.45fr) minmax(0,1.55fr); }
.chat-list,.chat-panel { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; box-sizing: border-box; display: grid; gap: .8rem; min-width: 0; padding: 1rem; }
.chat-list { align-content: start; height: min(70vh,56rem); min-height: 0; overflow-y: auto; }
.chat-panel { grid-template-rows: auto minmax(0,1fr) auto; min-height: 62vh; }
.chat-panel--conversation { height: min(70vh,56rem); min-height: 0; }
.chat-list h2 { font-size: 1rem; margin: 0; }
.chat-list__item { background: #fff; border: 1px solid #e6ece7; border-radius: .7rem; cursor: pointer; display: grid; gap: .25rem; padding: .7rem; position: relative; text-align: left; }
.chat-list__item--active { border-color: #638578; }
.chat-list__item span,.chat-list__item small,.empty-note,.chat-panel__heading p { color: #66776c; margin: 0; }
.new-messages-divider { align-items: center; color: #9c4a3e; display: flex; font-size: .78rem; font-weight: 750; gap: .7rem; margin: 0; width: 100%; }
.new-messages-divider::before,.new-messages-divider::after { border-top: 1px solid #d8a43b; content: ''; flex: 1; }
.chat-badge { align-items: center; background: #c94b40; border-radius: 999px; color: #fff !important; display: inline-flex; font-size: .68rem; font-weight: 800; justify-content: center; min-height: 1.15rem; min-width: 1.15rem; padding: 0 .25rem; position: absolute; right: .6rem; top: .6rem; }
.chat-messages { align-content: start; display: grid; gap: .65rem; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
.chat-message { background: #f0f4f1; border-radius: .8rem; justify-self: start; max-width: min(90%,40rem); padding: .75rem; }
.chat-message--own { background: #e6f1e9; justify-self: end; }
.chat-message--new { border: 1px solid #d8a43b; }
.chat-message__heading { align-items: center; display: flex; gap: .5rem; justify-content: space-between; }
.chat-message__new-label { background: #fff0c2; border-radius: 999px; color: #75530d; font-size: .68rem; font-weight: 750; padding: .15rem .45rem; }
.chat-message p { margin: .35rem 0; overflow-wrap: anywhere; white-space: pre-wrap; }
.chat-message time { color: #718176; font-size: .72rem; }
.chat-compose { border-top: 1px solid #e6ece7; display: grid; gap: .65rem; padding-top: .8rem; }
.chat-compose textarea { border: 1px solid #d5dfd7; border-radius: .6rem; padding: .65rem; resize: vertical; }
.chat-compose label,.chat-image-picker { display: grid; font-size: .85rem; gap: .35rem; }
.selected-files { color: #66776c; font-size: .85rem; margin: 0; padding-left: 1.2rem; }
.chat-attachments { display: flex; flex-wrap: wrap; gap: .5rem; }
.chat-attachment { display: grid; gap: .25rem; max-width: 10rem; }
.chat-attachments a { color: #285d4f; font-size: .8rem; max-width: 10rem; overflow-wrap: anywhere; }
.chat-attachment__preview { background: transparent; border: 0; cursor: zoom-in; justify-self: start; max-width: 10rem; padding: 0; }
.chat-attachment__preview img { border-radius: .4rem; max-height: 8rem; max-width: 10rem; object-fit: cover; }
.image-preview { background: #111; border: 0; border-radius: .75rem; color: #fff; max-height: 96vh; max-width: 96vw; overflow: visible; padding: 2rem 1rem 1rem; }
.image-preview::backdrop { background: rgb(0 0 0 / .8); }
.image-preview > img { display: block; max-height: 86vh; max-width: 92vw; object-fit: contain; }
.image-preview > p { font-size: .85rem; margin: .5rem 0 0; overflow-wrap: anywhere; }
.image-preview__close { background: #fff; border: 0; border-radius: 50%; color: #222; cursor: pointer; font-size: 1.5rem; height: 2rem; line-height: 1; position: absolute; right: .5rem; top: .25rem; width: 2rem; }
.chat-assigned-note,.chat-notice { color: #66776c; margin: 0; }
.message--error { color: #9c3d32; margin: 0; }
.chat-panel--empty { align-content: center; min-height: 15rem; }
@media (max-width: 760px) {
  .chat-layout--manager { grid-template-columns: 1fr; }
  .chat-list { height: auto; max-height: 24vh; min-height: 0; overflow: auto; }
  .chat-panel--conversation { height: min(70vh,56rem); }
  .chat-panel:not(.chat-panel--conversation) { min-height: 60vh; }
}
</style>
