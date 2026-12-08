<script setup lang="ts">
import { onMounted, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import ImageUploadDialog from '@/components/ui/ImageUploadDialog.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, DirectoryTagCategory, OrganizationIconSettings } from '@/api/types'
import { useTenantStore } from '@/stores/tenant'

const iconUrl = ref<string | null>(null)
const description = ref('')
const slogan = ref('')
const directoryTags = ref<Record<string, string[]>>({})
const directoryTagOptions = ref<Record<string, DirectoryTagCategory>>({})
const tenant = useTenantStore()
const loading = ref(true)
const saving = ref(false)
const savingDescription = ref(false)
const savingSlogan = ref(false)
const removing = ref(false)
const error = ref('')
const notice = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const response = await api.get<ApiResponse<OrganizationIconSettings>>('/manage/organization-icon')
    iconUrl.value = response.data.data.icon_url
    description.value = response.data.data.description ?? ''
    slogan.value = response.data.data.slogan ?? ''
    directoryTags.value = response.data.data.directory_tags ?? {}
    directoryTagOptions.value = response.data.data.directory_tag_options ?? {}
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить иконку организации.').message
  } finally {
    loading.value = false
  }
}

async function upload(image: File): Promise<void> {
  if (!image) return

  if (image.size > 5 * 1024 * 1024) {
    error.value = formatClientError('Размер файла не должен превышать 5 МБ.')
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
    description.value = response.data.data.description ?? ''
    slogan.value = response.data.data.slogan ?? ''
    notice.value = 'Иконка организации обновлена.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить иконку организации.').message
  } finally {
    saving.value = false
  }
}

async function saveDescription(): Promise<void> {
  savingDescription.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.put<ApiResponse<OrganizationIconSettings>>(
      '/manage/organization-icon',
      {
        description: description.value,
        directory_tags: directoryTags.value,
      },
    )
    description.value = response.data.data.description ?? ''
    directoryTags.value = response.data.data.directory_tags ?? directoryTags.value
    notice.value = 'Описание организации обновлено.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить описание организации.').message
  } finally {
    savingDescription.value = false
  }
}

async function saveSlogan(): Promise<void> {
  savingSlogan.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.put<ApiResponse<OrganizationIconSettings>>(
      '/manage/organization-icon',
      { slogan: slogan.value },
    )
    slogan.value = response.data.data.slogan ?? ''
    if (tenant.tenant) tenant.tenant.slogan = response.data.data.slogan
    notice.value = 'Слоган в шапке обновлён.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить слоган.').message
  } finally {
    savingSlogan.value = false
  }
}

async function remove(): Promise<void> {
  removing.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api.delete<ApiResponse<OrganizationIconSettings>>('/manage/organization-icon')
    iconUrl.value = response.data.data.icon_url
    slogan.value = response.data.data.slogan ?? ''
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
        <h2>Брендинг и описание организации</h2>
        <p>Настройте иконку, описание в каталоге и короткий слоган в шапке сайта.</p>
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
        Выберите изображение JPG, PNG или WebP размером не более 5 МБ. В редакторе можно настроить круглое кадрирование, масштаб и положение.
      </p>
      <div class="settings-actions">
        <ImageUploadDialog
          :current-count="0"
          :max-count="1"
          circle-crop
          :disabled="saving"
          :button-label="saving ? 'Загружаем…' : iconUrl ? 'Заменить иконку' : 'Загрузить иконку'"
          :aria-label="iconUrl ? 'Заменить иконку организации' : 'Загрузить иконку организации'"
          trigger-class="upload-button"
          @files="upload($event[0])"
        />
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
      <form class="description-form" @submit.prevent="saveDescription">
        <label for="organization-directory-description">Краткое описание</label>
        <textarea
          id="organization-directory-description"
          v-model="description"
          maxlength="500"
          rows="4"
          placeholder="Расскажите, чем занимается организация"
          :disabled="savingDescription"
        />
        <p class="settings-help">До 500 символов. Текст появится под названием организации в каталоге и в карточке филиала на карте.</p>
        <BaseButton type="submit" :loading="savingDescription" :disabled="savingDescription">
          Сохранить описание
        </BaseButton>
      </form>

      <form class="slogan-form" @submit.prevent="saveSlogan">
        <label for="organization-header-slogan">Слоган в шапке сайта</label>
        <input
          id="organization-header-slogan"
          v-model="slogan"
          type="text"
          maxlength="35"
          placeholder="Забота начинается со времени"
          :disabled="savingSlogan"
        >
        <p class="settings-help">
          До 35 символов. Слоган отображается под названием организации в шапке сайта.
          Оставьте поле пустым, чтобы вернуть стандартный текст. {{ slogan.length }}/35
        </p>
        <BaseButton type="submit" :loading="savingSlogan" :disabled="savingSlogan">
          Сохранить слоган
        </BaseButton>
      </form>

      <form class="directory-tags-form" @submit.prevent="saveDescription">
        <div>
          <h3>Как клиенты могут найти организацию</h3>
          <p class="settings-help">
            Выберите до 3 вариантов в каждой категории. Они появятся в фильтрах каталога организаций.
          </p>
        </div>
        <fieldset v-for="(category, categoryKey) in directoryTagOptions" :key="categoryKey" class="tag-category">
          <legend>{{ category.label }} <small>до 3</small></legend>
          <label v-for="(label, value) in category.options" :key="value" class="tag-option">
            <input
              v-model="directoryTags[categoryKey]"
              type="checkbox"
              :value="value"
              :disabled="(directoryTags[categoryKey]?.length ?? 0) >= 3 && !directoryTags[categoryKey]?.includes(value)"
            >
            <span>{{ label }}</span>
          </label>
        </fieldset>
        <BaseButton type="submit" :loading="savingDescription" :disabled="savingDescription">
          Сохранить описание и категории
        </BaseButton>
      </form>
    </div>
  </section>
</template>

<style scoped>
.organization-icon-settings { display: grid; gap: 1rem; }
.page-heading h2 { color: #23392d; font-size: 1.35rem; margin: 0; }
.page-heading p,.settings-help { color: #758078; font-size: .85rem; margin: .35rem 0 0; }
.settings-card,.state-card { align-items: start; background: #fff; border: 1px solid #e6ece6; border-radius: .95rem; display: grid; gap: 1rem; padding: 1.2rem; }
.icon-preview { align-items: center; background: #f1f5f1; border: 1px solid #e2eae2; border-radius: 50%; color: #31574e; display: flex; font-size: 2rem; font-weight: 800; height: 8rem; justify-content: center; overflow: hidden; width: 8rem; }
.icon-preview img { height: 100%; object-fit: cover; width: 100%; }
.icon-preview--empty { background: #e8eee9; }
.settings-actions { align-items: center; display: flex; flex-wrap: wrap; gap: .75rem; }
.upload-button { align-items: center; background: #31574e; border: 0; border-radius: .65rem; color: #fff; cursor: pointer; display: inline-flex; font-family: inherit; font-size: .9rem; font-weight: 700; justify-content: center; min-height: 2.7rem; padding: .6rem 1rem; }
.upload-button:focus-visible { outline: 2px solid #31574e; outline-offset: 3px; }
.upload-button:disabled { cursor: wait; opacity: .7; }
.description-form,.slogan-form { border-top: 1px solid #e6ece6; display: grid; gap: .55rem; padding-top: 1rem; }
.directory-tags-form { border-top: 1px solid #e6ece6; display: grid; gap: .9rem; padding-top: 1rem; }
.directory-tags-form h3 { color: #23392d; font-size: 1rem; margin: 0; }
.tag-category { border: 0; display: flex; flex-wrap: wrap; gap: .5rem; margin: 0; padding: 0; }
.tag-category legend { color: #23392d; font-size: .9rem; font-weight: 750; margin-bottom: .5rem; width: 100%; }
.tag-category legend small { color: #758078; font-size: .75rem; font-weight: 500; }
.tag-option { align-items: center; background: #f1f5f1; border: 1px solid #e2eae2; border-radius: 999px; color: #53645a; cursor: pointer; display: inline-flex; font-size: .82rem; gap: .4rem; padding: .4rem .65rem; }
.tag-option input { accent-color: #31574e; margin: 0; }
.tag-option:has(input:disabled) { cursor: not-allowed; opacity: .6; }
.description-form label,.slogan-form label { color: #23392d; font-size: .9rem; font-weight: 700; }
.slogan-form input { border: 1px solid #d5dfd7; border-radius: .65rem; color: #23392d; font: inherit; padding: .7rem; }
.description-form textarea { border: 1px solid #d5dfd7; border-radius: .65rem; color: #23392d; font: inherit; min-height: 6rem; padding: .7rem; resize: vertical; }
.message { border-radius: .65rem; font-size: .83rem; margin: 0; padding: .7rem .85rem; }
.message--error { background: #fff1ef; color: #8d322c; }
.message--success { background: #edf5ee; color: #3c674b; }
</style>
