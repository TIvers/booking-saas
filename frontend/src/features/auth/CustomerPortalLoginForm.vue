<script setup lang="ts">
import { ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import PasswordVisibilityButton from '@/components/ui/PasswordVisibilityButton.vue'
import TurnstileCaptcha from '@/components/ui/TurnstileCaptcha.vue'
import { getApiProblem } from '@/api/client'
import { usePasswordVisibility } from '@/composables/usePasswordVisibility'
import { useAdaptiveCaptcha } from '@/composables/useAdaptiveCaptcha'
import { preferredEmailVerificationChannel } from './emailVerification'
import { useAuthStore } from '@/stores/auth'

const emit = defineEmits<{
  authenticated: []
}>()

const auth = useAuthStore()
const passwordVisibility = usePasswordVisibility()
const {
  siteKey: captchaSiteKey,
  token: captchaToken,
  requestData: captchaRequestData,
  handleError: handleCaptchaError,
  reset: resetCaptcha,
  clearToken: clearCaptchaToken,
} = useAdaptiveCaptcha()
const login = ref('')
const password = ref('')
const remember = ref(true)
const busy = ref(false)
const error = ref('')

async function submit(): Promise<void> {
  busy.value = true
  error.value = ''

  try {
    await auth.login({
      login: login.value.trim(),
      password: password.value,
      remember: remember.value,
      verification_channel: preferredEmailVerificationChannel(),
      ...captchaRequestData(),
    })
    resetCaptcha()
    emit('authenticated')
  } catch (requestError) {
    const submittedToken = captchaToken.value !== ''
    if (!handleCaptchaError(requestError) && submittedToken) clearCaptchaToken()
    error.value = getApiProblem(requestError, 'Не удалось войти. Проверьте данные и повторите попытку.').message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <form class="customer-portal-login" @submit.prevent="submit">
    <label class="field">
      <span>Логин или email</span>
      <input v-model.trim="login" required maxlength="255" autocomplete="username" />
    </label>

    <label class="field">
      <span>Пароль</span>
      <div class="password-input-wrap">
        <input
          v-model="password"
          :type="passwordVisibility.inputType('portal-password')"
          required
          autocomplete="current-password"
          style="padding-right: 3rem"
        />
        <PasswordVisibilityButton
          :visible="passwordVisibility.isVisible('portal-password')"
          @toggle="passwordVisibility.toggle('portal-password')"
        />
      </div>
    </label>

    <label class="remember-field">
      <input v-model="remember" type="checkbox" />
      <span>Запомнить меня</span>
    </label>

    <TurnstileCaptcha
      v-if="captchaSiteKey"
      v-model="captchaToken"
      :site-key="captchaSiteKey"
    />
    <p v-if="error" class="form-error" role="alert">{{ error }}</p>
    <BaseButton type="submit" :loading="busy" class="customer-portal-login__submit">
      Войти
    </BaseButton>
  </form>
</template>

<style scoped>
.customer-portal-login {
  display: grid;
  gap: 1rem;
}

.field {
  display: grid;
  gap: 0.4rem;
}

.field > span {
  color: #354a40;
  font-size: 0.84rem;
  font-weight: 650;
}

.field input {
  background: #fff;
  border: 1px solid #d5dfd8;
  border-radius: 0.65rem;
  color: #1b2c24;
  font: inherit;
  min-height: 2.75rem;
  padding: 0.6rem 0.7rem;
  width: 100%;
}

.field input:focus {
  border-color: #568073;
  outline: 3px solid #5680732b;
}

.remember-field {
  align-items: center;
  color: #68776e;
  display: flex;
  gap: 0.55rem;
}

.remember-field input {
  accent-color: #204c43;
}

.form-error {
  color: #8d322c;
  margin: 0;
}

.customer-portal-login__submit {
  width: 100%;
}

</style>
