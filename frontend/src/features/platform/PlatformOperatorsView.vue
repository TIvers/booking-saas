<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import PasswordVisibilityButton from '@/components/ui/PasswordVisibilityButton.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import { usePasswordVisibility } from '@/composables/usePasswordVisibility'
import type { ApiResponse, PlatformUser } from '@/api/types'

interface Operator extends PlatformUser {
  disabled_at: string | null
  created_at: string
}

interface OperatorCredentials {
  user: PlatformUser
  password: string
}

const operators = ref<Operator[]>([])
const loading = ref(false)
const saving = ref(false)
const changingPasswordId = ref<number | null>(null)
const error = ref('')
const notice = ref('')
const credentials = ref<OperatorCredentials | null>(null)
const passwordVisibility = usePasswordVisibility()
const form = reactive({ name: '' })

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<Operator[]>>('/platform/operators')
    operators.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить список операторов.').message
  } finally {
    loading.value = false
  }
}

async function create(): Promise<void> {
  saving.value = true
  error.value = ''
  notice.value = ''
  credentials.value = null
  passwordVisibility.reset()

  try {
    const response = await api.post<ApiResponse<OperatorCredentials>>('/platform/operators', {
      name: form.name,
    })
    credentials.value = response.data.data
    form.name = ''
    notice.value = 'Оператор создан. Сохраните пароль сейчас — позже он не будет показан.'
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось создать оператора.').message
  } finally {
    saving.value = false
  }
}

async function regeneratePassword(operator: Operator): Promise<void> {
  if (!window.confirm(`Текущий пароль для ${operator.username} перестанет работать. Создать новый?`)) {
    return
  }

  changingPasswordId.value = operator.id
  error.value = ''
  notice.value = ''
  try {
    const response = await api.post<ApiResponse<OperatorCredentials>>(
      `/platform/operators/${operator.id}/password`,
    )
    credentials.value = response.data.data
    passwordVisibility.reset()
    notice.value = 'Пароль заменён. Сохраните его сейчас — позже он не будет показан.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось изменить пароль оператора.').message
  } finally {
    changingPasswordId.value = null
  }
}

function hideCredentials(): void {
  credentials.value = null
  passwordVisibility.reset()
}

async function copyCredential(value: string, label: string): Promise<void> {
  error.value = ''
  notice.value = ''
  try {
    if (!navigator.clipboard?.writeText) {
      throw new Error('Clipboard access is unavailable.')
    }

    await navigator.clipboard.writeText(value)
    notice.value = `${label} скопирован.`
  } catch {
    error.value = formatClientError(`Не удалось скопировать ${label.toLowerCase()}. Разрешите доступ к буферу обмена и повторите.`, 'CLIENT-ERR-001')
  }
}

async function disable(operator: Operator): Promise<void> {
  if (!window.confirm(`Отключить аккаунт ${operator.username}?`)) return
  error.value = ''
  try {
    await api.delete(`/platform/operators/${operator.id}`)
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось отключить оператора.').message
  }
}

onMounted(load)
</script>

<template>
  <section class="operator-page">
    <h2>Операторы платформы</h2>
    <p>Операторы получают доступ к очереди обращений и организациям, но не могут архивировать организации или управлять аккаунтами операторов.</p>
    <form class="operator-form" @submit.prevent="create">
      <label><span>Имя</span><input v-model.trim="form.name" required maxlength="255" /></label>
      <BaseButton class="operator-form__submit" type="submit" :loading="saving">
        Создать оператора
      </BaseButton>
    </form>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="notice" class="message message--success" role="status">{{ notice }}</p>
    <section v-if="credentials" class="credentials-panel" aria-live="polite">
      <header>
        <h3>Данные для входа: {{ credentials.user.name }}</h3>
        <button type="button" class="text-button" @click="hideCredentials">Скрыть</button>
      </header>
      <p>Логин и пароль показываются только сейчас. Сохраните их для передачи оператору.</p>
      <div class="credential-row">
        <div>
          <span>Логин</span>
          <strong>{{ credentials.user.username }}</strong>
        </div>
        <BaseButton variant="secondary" @click="copyCredential(credentials.user.username, 'Логин')">
          Скопировать логин
        </BaseButton>
      </div>
      <div class="credential-row">
        <label class="credential-password">
          <span>Пароль</span>
          <div class="password-input-wrap">
            <input
              :value="credentials.password"
              :type="passwordVisibility.inputType('platform-operator-password')"
              readonly
              autocomplete="off"
              aria-label="Сгенерированный пароль оператора"
            />
            <PasswordVisibilityButton
              :visible="passwordVisibility.isVisible('platform-operator-password')"
              @toggle="passwordVisibility.toggle('platform-operator-password')"
            />
          </div>
        </label>
        <BaseButton variant="secondary" @click="copyCredential(credentials.password, 'Пароль')">
          Скопировать пароль
        </BaseButton>
      </div>
    </section>
    <div v-if="loading" class="state-card" role="status">Загружаем операторов…</div>
    <div v-else class="operator-list">
      <article v-for="operator in operators" :key="operator.id" class="operator-card">
        <div><strong>{{ operator.name }}</strong><span>{{ operator.username }}</span></div>
        <span>{{ operator.disabled_at ? 'Отключён' : 'Активен' }}</span>
        <BaseButton
          v-if="!operator.disabled_at"
          variant="secondary"
          :loading="changingPasswordId === operator.id"
          :disabled="changingPasswordId !== null"
          @click="regeneratePassword(operator)"
        >
          Перегенерировать пароль
        </BaseButton>
        <BaseButton v-if="!operator.disabled_at" variant="ghost" @click="disable(operator)">Отключить</BaseButton>
      </article>
    </div>
  </section>
</template>

<style scoped>
.operator-page { display: grid; gap: 1rem; }
.operator-page h2 { margin: 0; }
.operator-page > p { color: #66776c; margin: 0; }
.operator-form { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; display: grid; gap: .8rem; grid-template-columns: repeat(auto-fit,minmax(13rem,1fr)); padding: 1rem; }
.operator-form label { display: grid; gap: .35rem; }
.operator-form input { border: 1px solid #d5dfd7; border-radius: .6rem; min-height: 2.7rem; padding: .6rem; }
.operator-form > .operator-form__submit { align-self: end; }
.credentials-panel { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; display: grid; gap: .75rem; padding: 1rem; }
.credentials-panel header, .credential-row { align-items: center; display: flex; flex-wrap: wrap; gap: .75rem; justify-content: space-between; }
.credentials-panel h3 { margin: 0; }
.credentials-panel > p { color: #66776c; margin: 0; }
.credential-row > div:first-child { display: grid; gap: .3rem; }
.credential-row > div:first-child span, .credential-password > span { color: #66776c; font-size: .75rem; font-weight: 700; }
.credential-row strong { overflow-wrap: anywhere; }
.credential-password { display: grid; flex: 1 1 16rem; gap: .35rem; max-width: 32rem; }
.credential-password input { border: 1px solid #d5dfd7; border-radius: .6rem; min-height: 2.7rem; padding: .6rem 3rem .6rem .7rem; width: 100%; }
.operator-list { display: grid; gap: .6rem; }
.operator-card { align-items: center; background: #fff; border: 1px solid #e4ebe5; border-radius: .8rem; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; padding: .85rem 1rem; }
.operator-card div { display: grid; gap: .15rem; }
.operator-card span { color: #66776c; }
.message--error { color: #9c3d32; }
.message--success { color: #3c674b; }
.text-button { background: transparent; border: 0; color: #31574e; cursor: pointer; font: inherit; font-weight: 700; }
</style>
