<script setup lang="ts">
import { RouterLink, RouterView, useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import { getApiProblem } from '@/api/client'
import { usePlatformAuthStore } from '@/stores/platformAuth'

const auth = usePlatformAuthStore()
const router = useRouter()

async function logout(): Promise<void> {
  try {
    await auth.logout()
    await router.replace({ name: 'platform-login' })
  } catch (error) {
    auth.error = getApiProblem(error, 'Не удалось завершить сеанс.').message
  }
}
</script>

<template>
  <section class="platform-shell">
    <header class="platform-heading">
      <div>
        <p class="eyebrow">УПРАВЛЕНИЕ СЕРВИСОМ</p>
        <h1>Платформа</h1>
      </div>
      <div class="platform-heading__user">
        <span>{{ auth.user?.name }} · {{ auth.user?.role === 'superuser' ? 'Суперпользователь' : 'Оператор' }}</span>
        <BaseButton variant="ghost" @click="logout">Выйти</BaseButton>
      </div>
    </header>
    <nav class="platform-nav" aria-label="Разделы платформы">
      <RouterLink :to="{ name: 'platform-organizations' }">Организации</RouterLink>
      <RouterLink :to="{ name: 'platform-payments' }">Платежи</RouterLink>
      <RouterLink :to="{ name: 'platform-support' }">Обращения</RouterLink>
      <RouterLink v-if="auth.user?.role === 'superuser'" :to="{ name: 'platform-operators' }">Операторы</RouterLink>
    </nav>
    <p v-if="auth.error" class="message message--error" role="alert">{{ auth.error }}</p>
    <RouterView />
  </section>
</template>

<style scoped>
.platform-shell { display: grid; gap: 1.2rem; margin: 0 auto; max-width: 76rem; }
.platform-heading { align-items: flex-end; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.platform-heading__user { align-items: center; display: flex; flex-wrap: wrap; gap: .5rem; }
.platform-nav { border-bottom: 1px solid #dfe7df; display: flex; gap: .3rem; overflow-x: auto; }
.platform-nav a { border-radius: .65rem .65rem 0 0; color: #52665b; padding: .75rem 1rem; text-decoration: none; white-space: nowrap; }
.platform-nav a.router-link-active { background: #e8eee9; color: #204c43; font-weight: 700; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; margin: 0 0 .45rem; }
h1 { color: #1b3026; font-size: clamp(1.7rem, 4vw, 2.25rem); letter-spacing: -.04em; margin: 0; }
.message--error { color: #9c3d32; }
</style>
