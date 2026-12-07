<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import TurnstileCaptcha from '@/components/ui/TurnstileCaptcha.vue'
import { getApiProblem } from '@/api/client'
import { useAdaptiveCaptcha } from '@/composables/useAdaptiveCaptcha'
import { usePlatformAuthStore } from '@/stores/platformAuth'

const auth = usePlatformAuthStore()
const router = useRouter()
const {
  siteKey: captchaSiteKey,
  token: captchaToken,
  handleError: handleCaptchaError,
  reset: resetCaptcha,
  clearToken: clearCaptchaToken,
} = useAdaptiveCaptcha()
const username = ref('')
const password = ref('')
const busy = ref(false)
const error = ref('')

async function submit(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    await auth.login(username.value, password.value, captchaToken.value || undefined)
    resetCaptcha()
    await router.replace({ name: 'platform-organizations' })
  } catch (requestError) {
    const submittedToken = captchaToken.value !== ''
    if (!handleCaptchaError(requestError) && submittedToken) clearCaptchaToken()
    error.value = getApiProblem(requestError, 'Не удалось войти в панель платформы.').message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="platform-login">
    <p class="eyebrow">СЛУЖЕБНЫЙ ДОСТУП</p>
    <h1>Панель платформы</h1>
    <p>Войдите под аккаунтом суперпользователя или оператора платформы.</p>
    <form class="platform-form" @submit.prevent="submit">
      <label class="field">
        <span>Логин</span>
        <input v-model.trim="username" type="text" autocomplete="username" required />
      </label>
      <label class="field">
        <span>Пароль</span>
        <input v-model="password" type="password" autocomplete="current-password" required />
      </label>
      <TurnstileCaptcha
        v-if="captchaSiteKey"
        v-model="captchaToken"
        :site-key="captchaSiteKey"
      />
      <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
      <BaseButton type="submit" :loading="busy">Войти</BaseButton>
    </form>
  </section>
</template>

<style scoped>
.platform-login {
  background: #fff;
  border: 1px solid #e4ebe5;
  border-radius: 1.1rem;
  box-shadow: 0 18px 55px #20372a0d;
  margin: 4rem auto;
  max-width: 31rem;
  padding: clamp(1.3rem, 5vw, 2.2rem);
}
.platform-form { display: grid; gap: 1rem; margin-top: 1.5rem; }
h1 { color: #1b3026; margin: 0; }
.eyebrow { color: #678076; font-size: .7rem; font-weight: 800; letter-spacing: .15em; }
.field { display: grid; gap: .4rem; }
.field input { border: 1px solid #d5dfd7; border-radius: .65rem; min-height: 2.8rem; padding: .65rem .8rem; }
.message--error { color: #9c3d32; }
</style>
