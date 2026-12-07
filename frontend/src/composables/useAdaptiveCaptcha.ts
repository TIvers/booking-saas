import { ref } from 'vue'
import { getCaptchaChallenge } from '@/api/client'

export function useAdaptiveCaptcha() {
  const siteKey = ref<string | null>(null)
  const token = ref('')

  function requestData(): { captcha_token?: string } {
    return token.value ? { captcha_token: token.value } : {}
  }

  function handleError(error: unknown): boolean {
    const challenge = getCaptchaChallenge(error)
    if (!challenge) return false

    siteKey.value = challenge.siteKey
    token.value = ''
    return true
  }

  function reset(): void {
    siteKey.value = null
    token.value = ''
  }

  function clearToken(): void {
    token.value = ''
  }

  return { siteKey, token, requestData, handleError, reset, clearToken }
}
