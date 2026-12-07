<script setup lang="ts">
import { onMounted, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, OrganizationIconSettings } from '@/api/types'
import { useTenantStore } from '@/stores/tenant'

const iconUrl = ref<string | null>(null)
const tenant = useTenantStore()
const loading = ref(true)
const saving = ref(false)
const removing = ref(false)
const error = ref('')
const notice = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<ApiResponse<OrganizationIconSettings>>('/manage/organization-icon')
    iconUrl.value = response.data.data.icon_url
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить иконку организации.').message
  } finally {
    loading.value = false
  }
}

async function upload(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const image = input.files?.[0]
  if (!image) return

  if (image.size > 5 * 1024 * 1024) {
    error.value = 'Размер файла не должен превышать 5 МБ.'
    input.value = ''
    return
  }

  saving.value = true
  error.value = ''
  notice.value = ''
  const formData = new FormData()
  formData.append('image', image)

  try {
    const response = await api.post<ApiResponse<OrganizationIconSettings>>(
      '/manage/organization-icon',
      formData,
    )
    iconUrl.value = response.data.data.icon_url
    notice.value = 'Иконка организации обновлена.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить иконку организации.').message
  } finally {
    saving.value = false
    input.value = ''
  }
}

async function remove(): Promise<void> {
  removing.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.delete<ApiResponse<OrganizationIconSettings>>('/manage/organization-icon')
    iconUrl.value = response.data.data.icon_url
    notice.value = 'Иконка организации удалена.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось удалить иконку организации.').message
  } finally {
    removing.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="organization-icon-settings">
    <header class="page-heading">
      <div>
        <h2>Иконка организации</h2>
        <p>Она будет показана на общей карте и в каталоге организаций.</p>
      </div>
    </header>

    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="notice" class="message message--success" role="status">{{ notice }}</p>
    <div v-if="loading" class="state-card" role="status">Загружаем настройки…</div>

    <div v-else class="settings-card">
      <div class="icon-preview" :class="{ 'icon-preview--empty': !iconUrl }">
        <img v-if="iconUrl" :src="iconUrl" alt="Текущая иконка организации">
        <span v-else aria-hidden="true">{{ tenant.tenant?.name.charAt(0).toLocaleUpperCase('ru-RU') }}</span>
      </div>
      <p class="settings-help">
        Выберите изображение JPG, PNG или WebP размером не более 5 МБ. На карте оно кадрируется по центру.
      </p>
      <div class="settings-actions">
        <label class="upload-button" :class="{ 'upload-button--disabled': saving }">
          {{ saving ? 'Загружаем…' : iconUrl ? 'Заменить иконку' : 'Загрузить иконку' }}
          <input
            type="file"
            accept="image/jpeg,image/png,image/webp"
            :disabled="saving"
            @change="upload"
          >
        </label>
        <BaseButton
          v-if="iconUrl"
          type="button"
          variant="secondary"
          :loading="removing"
          @click="remove"
        >
          Удалить иконку
        </BaseButton>
      </div>
    </div>
  </section>
</template>

<style scoped>
.organization-icon-settings { display: grid; gap: 1rem; }
.page-heading h2 { color: #23392d; font-size: 1.35rem; margin: 0; }
.page-heading p,.settings-help { color: #758078; font-size: .85rem; margin: .35rem 0 0; }
.settings-card,.state-card { align-items: start; background: #fff; border: 1px solid #e6ece6; border-radius: .95rem; display: grid; gap: 1rem; padding: 1.2rem; }
.icon-preview { align-items: center; background: #f1f5f1; border: 1px solid #e2eae2; border-radius: 1rem; color: #31574e; display: flex; font-size: 2rem; font-weight: 800; height: 8rem; justify-content: center; overflow: hidden; width: 8rem; }
.icon-preview img { height: 100%; object-fit: cover; width: 100%; }
.icon-preview--empty { background: #e8eee9; }
.settings-actions { align-items: center; display: flex; flex-wrap: wrap; gap: .75rem; }
.upload-button { align-items: center; background: #31574e; border-radius: .65rem; color: #fff; cursor: pointer; display: inline-flex; font-size: .9rem; font-weight: 700; justify-content: center; min-height: 2.7rem; padding: .6rem 1rem; }
.upload-button input { height: 1px; opacity: 0; overflow: hidden; position: absolute; width: 1px; }
.upload-button:focus-within { outline: 2px solid #31574e; outline-offset: 3px; }
.upload-button--disabled { cursor: wait; opacity: .7; }
.message { border-radius: .65rem; font-size: .83rem; margin: 0; padding: .7rem .85rem; }
.message--error { background: #fff1ef; color: #8d322c; }
.message--success { background: #edf5ee; color: #3c674b; }
</style>
