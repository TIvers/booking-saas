<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, getApiProblem } from '@/api/client'
import type { ApiResponse, PlatformUser } from '@/api/types'

interface Operator extends PlatformUser {
  disabled_at: string | null
  created_at: string
}

const operators = ref<Operator[]>([])
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const form = reactive({ name: '', email: '', password: '', password_confirmation: '' })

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
  try {
    await api.post('/platform/operators', form)
    form.name = ''
    form.email = ''
    form.password = ''
    form.password_confirmation = ''
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось создать оператора.').message
  } finally {
    saving.value = false
  }
}

async function disable(operator: Operator): Promise<void> {
  if (!window.confirm(`Отключить аккаунт ${operator.email}?`)) return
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
      <label><span>Email</span><input v-model.trim="form.email" type="email" required maxlength="255" /></label>
      <label><span>Пароль</span><input v-model="form.password" type="password" minlength="12" required autocomplete="new-password" /></label>
      <label><span>Повтор пароля</span><input v-model="form.password_confirmation" type="password" minlength="12" required autocomplete="new-password" /></label>
      <BaseButton type="submit" :loading="saving">Создать оператора</BaseButton>
    </form>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <div v-if="loading" class="state-card" role="status">Загружаем операторов…</div>
    <div v-else class="operator-list">
      <article v-for="operator in operators" :key="operator.id" class="operator-card">
        <div><strong>{{ operator.name }}</strong><span>{{ operator.email }}</span></div>
        <span>{{ operator.disabled_at ? 'Отключён' : 'Активен' }}</span>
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
.operator-list { display: grid; gap: .6rem; }
.operator-card { align-items: center; background: #fff; border: 1px solid #e4ebe5; border-radius: .8rem; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; padding: .85rem 1rem; }
.operator-card div { display: grid; gap: .15rem; }
.operator-card span { color: #66776c; }
.message--error { color: #9c3d32; }
</style>
