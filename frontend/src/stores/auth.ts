import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { api, ensureCsrfCookie, getApiProblem } from '@/api/client'
import { useTenantStore } from '@/stores/tenant'
import type { TenantRole } from '@/api/types'
import type { SiteTheme } from '@/composables/useSiteTheme'

export interface AuthUser {
  id: number
  account_type: 'customer' | 'organization'
  name: string
  email: string | null
  email_verified: boolean
  phone: string | null
  home_latitude: number | null
  home_longitude: number | null
  home_address: string | null
  username: string | null
  interface_theme: SiteTheme
  use_organization_theme: boolean
  adapt_interface_to_organization: boolean
  has_password: boolean
  telegram_linked: boolean
  google_linked: boolean
}

interface AuthPayload {
  user: AuthUser
  role: TenantRole
}

interface ApiResponse<T> {
  data: T
}

interface AccountLinkResponse extends AuthPayload {
  linked: boolean
  merged?: boolean
  already_linked?: boolean
}

interface AccountLinkOutcome {
  merged: boolean
  alreadyLinked: boolean
}

export interface EmailVerificationChallenge {
  challenge_id: string
  email: string
  channel: 'code' | 'link'
  expires_at: string
}

export interface OrganizationLoginChoice {
  name: string
  slug: string
  role: TenantRole
}

type OrganizationPortalLoginResponse =
  | { organizations: OrganizationLoginChoice[] }
  | {
    status: 'verification_required'
    verification: EmailVerificationChallenge
    tenant_slug: string
  }

export const useAuthStore = defineStore('auth', () => {
  const user = ref<AuthUser | null>(null)
  const role = ref<TenantRole | null>(null)
  const initialized = ref(false)
  let initializedTenantSlug: string | null = null
  const isAuthenticated = computed(() => user.value !== null)
  const canManageTenant = computed(() => role.value === 'owner' || role.value === 'manager')
  const requiresUsername = computed(
    () => (role.value === 'customer' || role.value === 'staff')
      && user.value !== null
      && user.value.username === null
      && user.value.email === null
      && !user.value.telegram_linked
      && !user.value.google_linked,
  )

  function setAuth(payload: AuthPayload): void {
    user.value = payload.user
    role.value = payload.role
  }

  function clear(): void {
    user.value = null
    role.value = null
  }

  function reset(): void {
    clear()
    initialized.value = false
    initializedTenantSlug = null
  }

  async function loadCurrentUser(): Promise<void> {
    const slug = useTenantStore().slug

    if (initialized.value && initializedTenantSlug === slug) return

    const previousUser = user.value
    const previousRole = role.value
    const shouldPreserveAuth = previousUser !== null

    initialized.value = false
    initializedTenantSlug = slug
    if (!shouldPreserveAuth) clear()

    if (!slug) {
      try {
        const response = await api.get<ApiResponse<AuthPayload>>('/customer/auth/me')
        setAuth(response.data.data)
      } catch (error) {
        const problem = getApiProblem(error)
        if (problem.status === 401 || problem.status === 403) {
          clear()
        } else if (previousUser) {
          setAuth({ user: previousUser, role: previousRole ?? 'customer' })
        }

        if (problem.status !== 401 && problem.status !== 403) {
          console.error('Unable to restore the customer portal session:', problem.message)
        }
      } finally {
        initialized.value = true
      }

      return
    }

    try {
      await api.post('/customer/auth/ensure-tenant', { tenant_slug: slug })
      const response = await api.get<ApiResponse<AuthPayload>>('/auth/me')
      setAuth(response.data.data)
    } catch (error) {
      const problem = getApiProblem(error)
      if (problem.status === 401 || problem.status === 403) {
        clear()
      } else {
        if (previousUser) setAuth({ user: previousUser, role: previousRole ?? 'customer' })
        console.error('Unable to restore the current session:', problem.message)
      }
    } finally {
      initialized.value = true
    }
  }

  async function login(credentials: {
    login: string
    password: string
    remember: boolean
    verification_channel: 'code' | 'link'
    captcha_token?: string
  }): Promise<EmailVerificationChallenge | null> {
    await ensureCsrfCookie()
    const endpoint = useTenantStore().slug ? '/auth/login' : '/customer/auth/login'
    const response = await api.post<ApiResponse<
      AuthPayload | {
        status: 'verification_required'
        verification: EmailVerificationChallenge
      }
    >>(endpoint, credentials)
    if ('status' in response.data.data) {
      return response.data.data.verification
    }

    setAuth(response.data.data)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
    return null
  }

  async function loginOrganization(credentials: {
    login: string
    password: string
    verification_channel: 'code' | 'link'
    captcha_token?: string
  }): Promise<EmailVerificationChallenge | null> {
    await ensureCsrfCookie()
    const response = await api.post<ApiResponse<
      AuthPayload | {
        status: 'verification_required'
        verification: EmailVerificationChallenge
      }
    >>('/auth/organization/login', credentials)
    if ('status' in response.data.data) {
      return response.data.data.verification
    }

    setAuth(response.data.data)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
    return null
  }

  async function loginOrganizationFromPlatform(credentials: {
    login: string
    password: string
    verification_channel: 'code' | 'link'
    captcha_token?: string
  }): Promise<OrganizationPortalLoginResponse> {
    await ensureCsrfCookie()
    const response = await api.post<ApiResponse<OrganizationPortalLoginResponse>>(
      '/organization/auth/login',
      credentials,
    )
    const data = response.data.data
    if (!('status' in data)) {
      reset()
    }

    return data
  }

  async function register(credentials: {
    name: string
    username: string
    email: string
    password: string
    password_confirmation: string
    verification_channel: 'code' | 'link'
  }): Promise<EmailVerificationChallenge> {
    await ensureCsrfCookie()
    const endpoint = useTenantStore().slug ? '/auth/register' : '/customer/auth/register'
    const response = await api.post<
      ApiResponse<{ status: 'verification_required'; verification: EmailVerificationChallenge }>
    >(endpoint, credentials)
    return response.data.data.verification
  }

  async function loginWithTelegram(initData: string, bot: 'main' | 'tenant'): Promise<boolean> {
    await ensureCsrfCookie()
    const endpoint = useTenantStore().slug ? '/auth/telegram' : '/customer/auth/telegram'
    const response = await api.post<ApiResponse<AuthPayload | { status: 'unlinked'; name: string }>>(
      endpoint,
      { init_data: initData, bot },
    )
    const payload = response.data.data

    if (!('user' in payload)) return false

    setAuth(payload)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
    return true
  }

  async function loginWithTelegramOidc(idToken: string): Promise<boolean> {
    await ensureCsrfCookie()
    const endpoint = useTenantStore().slug
      ? '/auth/telegram/oidc'
      : '/customer/auth/telegram/oidc'
    const response = await api.post<
      ApiResponse<AuthPayload | { status: 'unlinked'; name: string }>
    >(endpoint, { id_token: idToken })
    const payload = response.data.data

    if (!('user' in payload)) return false

    setAuth(payload)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
    return true
  }

  async function loginWithGoogle(credential: string): Promise<void> {
    await ensureCsrfCookie()
    const endpoint = useTenantStore().slug ? '/auth/google' : '/customer/auth/google'
    const response = await api.post<ApiResponse<AuthPayload>>(endpoint, { credential })
    setAuth(response.data.data)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
  }

  async function registerWithTelegram(initData: string, bot: 'main' | 'tenant'): Promise<void> {
    await ensureCsrfCookie()
    const endpoint = useTenantStore().slug
      ? '/auth/telegram/register'
      : '/customer/auth/telegram/register'
    const response = await api.post<ApiResponse<AuthPayload>>(endpoint, {
      init_data: initData,
      bot,
    })
    setAuth(response.data.data)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
  }

  async function registerWithTelegramOidc(): Promise<void> {
    await ensureCsrfCookie()
    const endpoint = useTenantStore().slug
      ? '/auth/telegram/oidc/register'
      : '/customer/auth/telegram/oidc/register'
    const response = await api.post<ApiResponse<AuthPayload>>(endpoint)
    setAuth(response.data.data)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
  }

  async function linkTelegram(
    initData: string,
    bot: 'main' | 'tenant',
  ): Promise<AccountLinkOutcome> {
    const response = await api.post<ApiResponse<AccountLinkResponse>>('/auth/telegram/link', {
      init_data: initData,
      bot,
    })
    setAuth(response.data.data)
    return {
      merged: response.data.data.merged === true,
      alreadyLinked: response.data.data.already_linked === true,
    }
  }

  async function linkTelegramOidc(): Promise<AccountLinkOutcome> {
    const response = await api.post<ApiResponse<AccountLinkResponse>>('/auth/telegram/oidc/link')
    setAuth(response.data.data)
    return {
      merged: response.data.data.merged === true,
      alreadyLinked: response.data.data.already_linked === true,
    }
  }

  async function linkTelegramOidcWithToken(idToken: string): Promise<AccountLinkOutcome> {
    const response = await api.post<ApiResponse<AccountLinkResponse>>(
      '/auth/telegram/oidc/link',
      { id_token: idToken },
    )
    setAuth(response.data.data)
    return {
      merged: response.data.data.merged === true,
      alreadyLinked: response.data.data.already_linked === true,
    }
  }

  async function linkGoogle(credential: string): Promise<AccountLinkOutcome> {
    const response = await api.post<ApiResponse<AccountLinkResponse>>('/auth/google/link', {
      credential,
    })
    setAuth(response.data.data)
    return {
      merged: response.data.data.merged === true,
      alreadyLinked: response.data.data.already_linked === true,
    }
  }

  async function updateEmail(
    email: string,
    verificationChannel: 'code' | 'link',
  ): Promise<EmailVerificationChallenge | null> {
    const endpoint = user.value?.account_type === 'customer'
      ? '/customer/auth/email'
      : useTenantStore().slug
        ? '/auth/email'
        : '/customer/auth/email'
    const response = await api.put<ApiResponse<{
      email: string
      email_verified: boolean
      verification_required: boolean
      verification?: EmailVerificationChallenge
    }>>(endpoint, {
      email,
      verification_channel: verificationChannel,
    })
    if (user.value && !response.data.data.verification_required) {
      user.value.email = response.data.data.email
      user.value.email_verified = response.data.data.email_verified
    }

    return response.data.data.verification ?? null
  }

  async function setPassword(password: string, passwordConfirmation: string): Promise<void> {
    await ensureCsrfCookie()
    const endpoint = user.value?.account_type === 'customer'
      ? '/customer/auth/password'
      : useTenantStore().slug
        ? '/auth/password'
        : '/customer/auth/password'
    await api.put(endpoint, {
      password,
      password_confirmation: passwordConfirmation,
    })
    if (user.value) user.value.has_password = true
  }

  async function verifyEmailCode(challengeId: string, code: string): Promise<void> {
    await ensureCsrfCookie()
    const endpoint = user.value?.account_type === 'customer'
      ? '/customer/auth/email/verification/code'
      : useTenantStore().slug
        ? '/auth/email/verification/code'
        : '/customer/auth/email/verification/code'
    const response = await api.post<ApiResponse<AuthPayload>>(endpoint, {
      challenge_id: challengeId,
      code,
    })
    setAuth(response.data.data)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
  }

  async function verifyEmailLink(challengeId: string, token: string): Promise<void> {
    await ensureCsrfCookie()
    const endpoint = user.value?.account_type === 'customer'
      ? '/customer/auth/email/verification/link'
      : useTenantStore().slug
        ? '/auth/email/verification/link'
        : '/customer/auth/email/verification/link'
    const response = await api.post<ApiResponse<AuthPayload>>(endpoint, {
      challenge_id: challengeId,
      token,
    })
    setAuth(response.data.data)
    initializedTenantSlug = useTenantStore().slug
    initialized.value = true
  }

  async function resendEmailVerification(
    challengeId: string,
    verificationChannel: 'code' | 'link',
  ): Promise<EmailVerificationChallenge> {
    await ensureCsrfCookie()
    const endpoint = user.value?.account_type === 'customer'
      ? '/customer/auth/email/verification/resend'
      : useTenantStore().slug
        ? '/auth/email/verification/resend'
        : '/customer/auth/email/verification/resend'
    const response = await api.post<ApiResponse<EmailVerificationChallenge>>(endpoint, {
      challenge_id: challengeId,
      verification_channel: verificationChannel,
    })
    return response.data.data
  }

  async function updateProfile(
    name: string,
    phone: string | null,
    homeLocation: { latitude: number | null; longitude: number | null },
    homeAddress: string | null = user.value?.home_address ?? null,
  ): Promise<void> {
    const endpoint = user.value?.account_type === 'customer'
      ? '/customer/auth/profile'
      : '/auth/profile'
    const response = await api.put<ApiResponse<{
      name: string
      phone: string | null
      home_latitude: number | null
      home_longitude: number | null
      home_address: string | null
    }>>(
      endpoint,
      {
        name,
        phone,
        home_latitude: homeLocation.latitude,
        home_longitude: homeLocation.longitude,
        home_address: homeAddress,
      },
    )
    if (user.value) {
      user.value.name = response.data.data.name
      user.value.phone = response.data.data.phone
      user.value.home_latitude = response.data.data.home_latitude
      user.value.home_longitude = response.data.data.home_longitude
      user.value.home_address = response.data.data.home_address
    }
  }

  async function updatePreferences(
    preferences: { use_organization_theme: boolean }
      | { adapt_interface_to_organization: boolean },
  ): Promise<void> {
    const endpoint = user.value?.account_type === 'customer' && !useTenantStore().slug
      ? '/customer/auth/preferences'
      : '/auth/preferences'
    const response = await api.put<ApiResponse<Pick<
      AuthUser,
      'interface_theme' | 'use_organization_theme' | 'adapt_interface_to_organization'
    >>>(endpoint, preferences)
    if (user.value) Object.assign(user.value, response.data.data)
  }

  async function updateUsername(username: string): Promise<void> {
    const endpoint = user.value?.account_type === 'customer'
      ? '/customer/auth/username'
      : useTenantStore().slug
        ? '/auth/username'
        : '/customer/auth/username'
    const response = await api.put<ApiResponse<{ username: string }>>(endpoint, {
      username,
    })
    if (user.value) user.value.username = response.data.data.username
  }

  async function logout(): Promise<void> {
    await api.post(useTenantStore().slug ? '/auth/logout' : '/customer/auth/logout')
    clear()
  }

  return {
    user,
    role,
    initialized,
    isAuthenticated,
    canManageTenant,
    requiresUsername,
    clear,
    reset,
    loadCurrentUser,
    login,
    loginOrganization,
    loginOrganizationFromPlatform,
    register,
    loginWithTelegram,
    loginWithTelegramOidc,
    loginWithGoogle,
    registerWithTelegram,
    registerWithTelegramOidc,
    linkTelegram,
    linkTelegramOidc,
    linkTelegramOidcWithToken,
    linkGoogle,
    updateEmail,
    setPassword,
    verifyEmailCode,
    verifyEmailLink,
    resendEmailVerification,
    updateProfile,
    updatePreferences,
    updateUsername,
    logout,
  }
})
