import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, ensureCsrfCookie, getApiProblem } from '@/api/client'
import type { ApiResponse, PlatformUser } from '@/api/types'

interface PlatformProfileResponse {
  user: PlatformUser
  impersonating: boolean
}

export const usePlatformAuthStore = defineStore('platform-auth', () => {
  const user = ref<PlatformUser | null>(null)
  const impersonating = ref(false)
  const checked = ref(false)
  const error = ref('')

  async function loadCurrentUser(force = false): Promise<void> {
    if (checked.value && !force) return

    try {
      const response = await api.get<ApiResponse<PlatformProfileResponse>>('/platform/auth/me')
      user.value = response.data.data.user
      impersonating.value = response.data.data.impersonating
      error.value = ''
    } catch (requestError) {
      user.value = null
      impersonating.value = false
      if (getApiProblem(requestError).status !== 401) {
        error.value = getApiProblem(requestError, 'Не удалось проверить доступ платформы.').message
      }
    } finally {
      checked.value = true
    }
  }

  async function login(username: string, password: string, captcha_token?: string): Promise<void> {
    await ensureCsrfCookie()
    const response = await api.post<ApiResponse<{ user: PlatformUser }>>('/platform/auth/login', {
      username,
      password,
      captcha_token,
    })
    user.value = response.data.data.user
    impersonating.value = false
    checked.value = true
    error.value = ''
  }

  async function logout(): Promise<void> {
    await api.post('/platform/auth/logout')
    user.value = null
    impersonating.value = false
    checked.value = true
  }

  async function startImpersonation(tenantId: number): Promise<{ management_url: string }> {
    const response = await api.post<ApiResponse<{ tenant_slug: string; management_url: string }>>(
      `/platform/organizations/${tenantId}/impersonate`,
    )
    impersonating.value = true
    return response.data.data
  }

  async function stopImpersonation(): Promise<void> {
    await api.post('/platform/impersonate/stop')
    impersonating.value = false
  }

  return {
    user,
    impersonating,
    checked,
    error,
    loadCurrentUser,
    login,
    logout,
    startImpersonation,
    stopImpersonation,
  }
})
