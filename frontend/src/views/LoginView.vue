<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter, type LocationQueryRaw } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import PasswordVisibilityButton from '@/components/ui/PasswordVisibilityButton.vue'
import { api, ensureCsrfCookie, getApiProblem } from '@/api/client'
import { usePasswordVisibility } from '@/composables/usePasswordVisibility'
import type { ApiResponse } from '@/api/types'
import AuthForm from '@/features/auth/AuthForm.vue'
import { preferredEmailVerificationChannel } from '@/features/auth/emailVerification'
import { useAuthStore, type OrganizationLoginChoice } from '@/stores/auth'
import CustomerPortalLoginForm from '@/features/auth/CustomerPortalLoginForm.vue'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const passwordVisibility = usePasswordVisibility()
const isTelegramLinkFlow = computed(() => route.query.link === 'telegram')
const tenantSlug = computed(() =>
  typeof route.query.tenant === 'string' ? route.query.tenant : '',
)
const canLinkTelegram = computed(
  () => auth.user?.account_type === 'customer' && auth.role === 'customer',
)
const organizationLogin = ref('')
const organizationPassword = ref('')
const organizationChoices = ref<OrganizationLoginChoice[]>([])
const organizationResetEmail = ref('')
const organizationBusy = ref(false)
const organizationError = ref('')
const organizationResetMode = ref(false)
const organizationResetSent = ref(false)
const organizationResetBusy = ref(false)
const organizationResetError = ref('')
const resetPassword = ref('')
const resetPasswordConfirmation = ref('')
const resetBusy = ref(false)
const resetError = ref('')
const resetSuccess = ref('')
const telegramLinkSettings = ref<{ clientId: string; nonce: string } | null>(null)
const telegramLinkLoading = ref(false)
const telegramLinkBusy = ref(false)
const telegramLinkError = ref('')
const telegramLinkMessage = ref('')
const isManagementRedirect = computed(() => {
  const redirect = route.query.redirect
  return typeof redirect === 'string'
    && tenantSlug.value !== ''
    && (
      redirect === `/t/${tenantSlug.value}/manage`
      || redirect.startsWith(`/t/${tenantSlug.value}/manage/`)
    )
})
const isOrganizationLogin = computed(
  () => route.query.account === 'organization'
    || (route.query.account !== 'customer' && isManagementRedirect.value),
)
const isPasswordReset = computed(() => route.query.reset === '1')
const isAccountChoiceMade = computed(
  () => route.query.account === 'customer'
    || route.query.account === 'organization'
    || isManagementRedirect.value,
)
const resetAccountType = computed(
  () => route.query.account === 'organization' ? 'organization' : 'customer',
)

function afterAuthentication(): void {
  if (!tenantSlug.value) {
    void router.replace({ name: 'customer-bookings' })
    return
  }

  const redirect = route.query.redirect
  const slug = tenantSlug.value
  const safeRedirect = typeof redirect === 'string' ? tenantRedirect(redirect, slug) : null
  const destination = safeRedirect
    ? safeRedirect
    : auth.role === 'staff'
      ? { name: 'specialist-calendar', params: { tenantSlug: slug } }
      : auth.canManageTenant
        ? { name: 'manage-dashboard', params: { tenantSlug: slug } }
        : { name: 'booking', params: { tenantSlug: slug } }

  void router.replace(destination)
}

function selectAccountType(accountType: 'customer' | 'organization'): void {
  const query: LocationQueryRaw = { ...route.query }
  if (tenantSlug.value) {
    query.tenant = tenantSlug.value
  } else {
    delete query.tenant
  }

  if (accountType === 'organization') {
    query.account = 'organization'
  } else {
    query.account = 'customer'
  }

  void router.replace({ name: 'login', query })
}

function enterOrganization(organization: OrganizationLoginChoice): void {
  const routeName = organization.role === 'staff' ? 'specialist-calendar' : 'manage-dashboard'
  void router.replace({
    name: routeName,
    params: { tenantSlug: organization.slug },
  })
}

function backToAccountChoice(): void {
  const query: LocationQueryRaw = { ...route.query }
  delete query.account
  delete query.redirect

  void router.replace({ name: 'login', query })
}

async function submitOrganizationLogin(): Promise<void> {
  organizationBusy.value = true
  organizationError.value = ''
  organizationChoices.value = []

  try {
    if (!tenantSlug.value) {
      const result = await auth.loginOrganizationFromPlatform({
        login: organizationLogin.value,
        password: organizationPassword.value,
        verification_channel: preferredEmailVerificationChannel(),
      })

      if ('status' in result) {
        await router.push({
          name: 'account-email-verification',
          params: { tenantSlug: result.tenant_slug },
          query: {
            challenge: result.verification.challenge_id,
            email: result.verification.email,
            channel: result.verification.channel,
          },
        })
        return
      }

      organizationChoices.value = result.organizations
      if (result.organizations.length === 1) {
        enterOrganization(result.organizations[0])
      }
      return
    }

    const verification = await auth.loginOrganization({
      login: organizationLogin.value,
      password: organizationPassword.value,
      verification_channel: preferredEmailVerificationChannel(),
    })

    if (verification) {
      await router.push({
        name: 'account-email-verification',
        params: { tenantSlug: tenantSlug.value },
        query: {
          challenge: verification.challenge_id,
          email: verification.email,
          channel: verification.channel,
        },
      })
      return
    }

    afterAuthentication()
  } catch (error) {
    organizationError.value = getApiProblem(
      error,
      'Не удалось войти в организацию. Проверьте данные и повторите попытку.',
    ).message
  } finally {
    organizationBusy.value = false
  }
}

async function requestOrganizationPasswordReset(): Promise<void> {
  organizationResetBusy.value = true
  organizationResetError.value = ''

  try {
    await ensureCsrfCookie()
    await api.post('/auth/password/forgot', {
      email: organizationResetEmail.value.trim(),
      account_type: 'organization',
    })
    organizationResetSent.value = true
  } catch (error) {
    organizationResetError.value = getApiProblem(
      error,
      'Не удалось отправить ссылку. Попробуйте позже.',
    ).message
  } finally {
    organizationResetBusy.value = false
  }
}

async function submitPasswordReset(): Promise<void> {
  resetBusy.value = true
  resetError.value = ''
  resetSuccess.value = ''

  try {
    await ensureCsrfCookie()
    await api.post('/auth/password/reset', {
      challenge_id: typeof route.query.challenge === 'string' ? route.query.challenge : '',
      token: typeof route.query.token === 'string' ? route.query.token : '',
      account_type: resetAccountType.value,
      password: resetPassword.value,
      password_confirmation: resetPasswordConfirmation.value,
    })
    resetSuccess.value = 'Пароль изменён. Теперь можно войти с новым паролем.'
    resetPassword.value = ''
    resetPasswordConfirmation.value = ''
  } catch (error) {
    resetError.value = getApiProblem(error, 'Не удалось изменить пароль.').message
  } finally {
    resetBusy.value = false
  }
}

function returnToLogin(): void {
  resetSuccess.value = ''
  resetPassword.value = ''
  resetPasswordConfirmation.value = ''

  void router.replace({
    name: 'login',
    query: {
      tenant: tenantSlug.value,
      account: resetAccountType.value,
    },
  })
}

function tenantRedirect(path: string, slug: string): string | null {
  if (!slug || !path.startsWith('/') || path.startsWith('//') || path.includes('\\')) return null

  const resolved = router.resolve(path)
  const belongsToTenant = resolved.params.tenantSlug === slug
    && (resolved.path === `/t/${slug}` || resolved.path.startsWith(`/t/${slug}/`))

  return belongsToTenant ? resolved.fullPath : null
}

async function loadTelegramLink(): Promise<void> {
  telegramLinkLoading.value = true

  try {
    await ensureCsrfCookie()
    const response = await api.post<ApiResponse<{
      enabled: boolean
      client_id: string | null
      nonce: string | null
    }>>('/auth/telegram/oidc/config')

    if (!response.data.data.enabled || !response.data.data.client_id || !response.data.data.nonce) {
      telegramLinkError.value = 'Привязка Telegram пока не настроена.'
      return
    }

    if (!window.Telegram?.Login) {
      await new Promise<void>((resolve, reject) => {
        const script = document.createElement('script')
        script.src = 'https://oauth.telegram.org/js/telegram-login.js'
        script.async = true
        script.onload = () => resolve()
        script.onerror = () => reject(new Error('Не удалось загрузить Telegram Login.'))
        document.head.appendChild(script)
      })
    }

    if (!window.Telegram?.Login) {
      throw new Error('Вход через Telegram сейчас недоступен.')
    }

    telegramLinkSettings.value = {
      clientId: response.data.data.client_id,
      nonce: response.data.data.nonce,
    }
    telegramLinkError.value = ''
  } catch (error) {
    telegramLinkError.value = getApiProblem(error, 'Не удалось подготовить привязку Telegram.').message
  } finally {
    telegramLinkLoading.value = false
  }
}

function startTelegramLink(): void {
  const settings = telegramLinkSettings.value
  if (!settings || !window.Telegram?.Login || telegramLinkBusy.value) return

  telegramLinkBusy.value = true
  telegramLinkMessage.value = ''
  telegramLinkError.value = ''

  window.Telegram.Login.auth(
    {
      client_id: settings.clientId,
      nonce: settings.nonce,
      scope: ['profile'],
      lang: 'ru',
    },
    (result) => {
      void finishTelegramLink(result)
    },
  )
}

async function finishTelegramLink(result: TelegramLoginResult): Promise<void> {
  try {
    if (!result.id_token) {
      if (result.error !== 'popup_closed') {
        telegramLinkError.value = 'Не удалось получить подтверждение Telegram. Попробуйте ещё раз.'
      }
      return
    }

    const outcome = await auth.linkTelegramOidcWithToken(result.id_token)
    telegramLinkMessage.value = outcome.merged
      ? 'Аккаунты объединены. Telegram и остальные способы входа ведут в один профиль.'
      : outcome.alreadyLinked
        ? 'Telegram уже привязан. Отдельный аккаунт не найден.'
        : 'Telegram привязан к аккаунту.'
    telegramLinkSettings.value = null
    afterAuthentication()
  } catch (error) {
    telegramLinkError.value = getApiProblem(error, 'Не удалось привязать Telegram.').message
    telegramLinkSettings.value = null
    await loadTelegramLink()
  } finally {
    telegramLinkBusy.value = false
  }
}

onMounted(() => {
  if (isTelegramLinkFlow.value && auth.isAuthenticated && canLinkTelegram.value) {
    void loadTelegramLink()
  }
})
</script>

<template>
  <section class="login-view">
    <div class="login-view__intro">
      <div class="login-view__heading-row">
        <button
          v-if="typeof route.query.account === 'string' && !isPasswordReset"
          type="button"
          class="login-view__back"
          @click="backToAccountChoice"
          aria-label="Назад к выбору типа аккаунта"
        >
          ←
        </button>
        <span v-else class="login-view__heading-spacer" aria-hidden="true"></span>
        <h1>
          {{
            isTelegramLinkFlow
              ? 'Привязка Telegram'
              : isPasswordReset
                ? 'Сброс пароля'
                : isManagementRedirect
                  ? 'Вход в кабинет бизнеса'
                  : !tenantSlug && route.query.account === 'customer'
                    ? 'Вход в аккаунт клиента'
                  : isOrganizationLogin
                    ? 'Вход в организацию'
                    : 'Войдите или зарегистрируйтесь'
          }}
        </h1>
        <span class="login-view__heading-spacer" aria-hidden="true"></span>
      </div>
      <p v-if="isTelegramLinkFlow">
        Подтвердите Telegram, чтобы привязать его к текущему аккаунту.
      </p>
    </div>
    <div v-if="resetSuccess" class="password-reset-success">
      <p class="telegram-link__success" role="status">{{ resetSuccess }}</p>
      <BaseButton variant="secondary" @click="returnToLogin">
        Перейти ко входу
      </BaseButton>
    </div>
    <form
      v-else-if="isPasswordReset"
      class="organization-login"
      @submit.prevent="submitPasswordReset"
    >
      <label class="field">
        <span>Новый пароль</span>
        <div class="password-input-wrap">
          <input
            v-model="resetPassword"
            :type="passwordVisibility.inputType('reset-password')"
            minlength="12"
            required
            autocomplete="new-password"
            style="padding-right: 3rem"
          />
          <PasswordVisibilityButton
            :visible="passwordVisibility.isVisible('reset-password')"
            @toggle="passwordVisibility.toggle('reset-password')"
          />
        </div>
      </label>
      <label class="field">
        <span>Повторите пароль</span>
        <div class="password-input-wrap">
          <input
            v-model="resetPasswordConfirmation"
            :type="passwordVisibility.inputType('reset-confirmation')"
            minlength="12"
            required
            autocomplete="new-password"
            style="padding-right: 3rem"
          />
          <PasswordVisibilityButton
            :visible="passwordVisibility.isVisible('reset-confirmation')"
            @toggle="passwordVisibility.toggle('reset-confirmation')"
          />
        </div>
      </label>
      <p v-if="resetError" class="telegram-link__error" role="alert">{{ resetError }}</p>
      <BaseButton type="submit" :loading="resetBusy" class="organization-login__submit">
        Сохранить новый пароль
      </BaseButton>
    </form>
    <div
      v-else-if="!isTelegramLinkFlow && !isPasswordReset && !isAccountChoiceMade"
      class="account-type-chooser"
      aria-label="Тип аккаунта"
    >
      <button type="button" @click="selectAccountType('customer')">
        <span class="account-type-chooser__icon" aria-hidden="true">К</span>
        <span>
          <strong>Клиент</strong>
          <small>Записи и личный кабинет</small>
        </span>
      </button>
      <button type="button" @click="selectAccountType('organization')">
        <span class="account-type-chooser__icon" aria-hidden="true">О</span>
        <span>
          <strong>Организация</strong>
          <small>Вход в кабинет компании</small>
        </span>
      </button>
    </div>
    <div v-if="isTelegramLinkFlow" class="telegram-link">
      <p v-if="telegramLinkLoading" class="telegram-link__info">
        Подготавливаем безопасное подключение Telegram…
      </p>
      <p v-if="telegramLinkError" class="telegram-link__error" role="alert">
        {{ telegramLinkError }}
      </p>
      <p v-if="telegramLinkMessage" class="telegram-link__success" role="status">
        {{ telegramLinkMessage }}
      </p>
      <p v-if="!auth.isAuthenticated" class="telegram-link__error" role="alert">
        Для привязки сначала войдите в аккаунт.
      </p>
      <p v-else-if="!canLinkTelegram" class="telegram-link__error" role="alert">
        Привязка Telegram доступна только клиентским аккаунтам.
      </p>
      <BaseButton
        v-if="telegramLinkSettings && auth.isAuthenticated && canLinkTelegram"
        :loading="telegramLinkBusy"
        @click="startTelegramLink"
      >
        Подтвердить в Telegram
      </BaseButton>
    </div>
    <form
      v-if="!isPasswordReset && !resetSuccess && isOrganizationLogin && organizationResetMode"
      class="organization-login"
      @submit.prevent="requestOrganizationPasswordReset"
    >
      <p v-if="organizationResetSent" class="telegram-link__success" role="status">
        Если для этого адреса доступен сброс пароля, ссылка отправлена на почту.
      </p>
      <template v-else>
        <label class="field">
          <span>Email владельца организации</span>
          <input
            v-model.trim="organizationResetEmail"
            type="email"
            required
            maxlength="255"
            autocomplete="email"
          />
        </label>
        <p v-if="organizationResetError" class="telegram-link__error" role="alert">
          {{ organizationResetError }}
        </p>
        <BaseButton type="submit" :loading="organizationResetBusy" class="organization-login__submit">
          Отправить ссылку
        </BaseButton>
      </template>
      <button
        type="button"
        class="login-view__text-button"
        @click="organizationResetMode = false; organizationResetSent = false"
      >
        Вернуться ко входу
      </button>
    </form>
    <div
      v-else-if="!isPasswordReset && !resetSuccess && !isTelegramLinkFlow && isOrganizationLogin && organizationChoices.length"
      class="organization-login organization-login__choices"
    >
      <p>Выберите организацию для входа:</p>
      <button
        v-for="organization in organizationChoices"
        :key="organization.slug"
        type="button"
        class="organization-choice"
        @click="enterOrganization(organization)"
      >
        <strong>{{ organization.name }}</strong>
        <span>{{ organization.role === 'staff' ? 'Специалист' : organization.role === 'manager' ? 'Менеджер' : 'Владелец' }}</span>
      </button>
    </div>
    <form
      v-else-if="!isPasswordReset && !resetSuccess && !isTelegramLinkFlow && isOrganizationLogin && !organizationResetMode"
      class="organization-login"
      @submit.prevent="submitOrganizationLogin"
    >
      <label class="field">
        <span>Email или логин</span>
        <input
          v-model.trim="organizationLogin"
          required
          maxlength="255"
          autocapitalize="off"
          autocomplete="username"
        />
      </label>
      <label class="field">
        <span>Пароль</span>
        <div class="password-input-wrap">
          <input
            v-model="organizationPassword"
            :type="passwordVisibility.inputType('organization-password')"
            required
            autocomplete="current-password"
            style="padding-right: 3rem"
          />
          <PasswordVisibilityButton
            :visible="passwordVisibility.isVisible('organization-password')"
            @toggle="passwordVisibility.toggle('organization-password')"
          />
        </div>
      </label>
      <p v-if="organizationError" class="telegram-link__error" role="alert">
        {{ organizationError }}
      </p>
      <BaseButton type="submit" :loading="organizationBusy" class="organization-login__submit">
        Войти
      </BaseButton>
      <button
        v-if="tenantSlug"
        type="button"
        class="login-view__text-button"
        @click="organizationResetMode = true; organizationResetEmail = organizationLogin.includes('@') ? organizationLogin : ''"
      >
        Забыли пароль?
      </button>
      <RouterLink
        v-else
        class="organization-login__register"
        :to="{ name: 'home', hash: '#services' }"
      >
        Для сброса пароля сначала выберите организацию
      </RouterLink>
      <RouterLink class="organization-login__register" :to="{ name: 'home', query: { audience: 'organization' } }">
        Создать новую организацию
      </RouterLink>
    </form>
    <CustomerPortalLoginForm
      v-if="!isPasswordReset && !resetSuccess && !isTelegramLinkFlow && !tenantSlug && isAccountChoiceMade && !isOrganizationLogin"
      @authenticated="afterAuthentication"
    />
    <AuthForm
      v-else-if="!isPasswordReset && !resetSuccess && !isTelegramLinkFlow && isAccountChoiceMade && !isOrganizationLogin"
      initial-mode="login"
      @authenticated="afterAuthentication"
    />
  </section>
</template>

<style scoped>
.telegram-link {
  display: grid;
  gap: 0.8rem;
}

.telegram-link__info,
.telegram-link__error,
.telegram-link__success {
  font-size: 0.85rem;
  line-height: 1.5;
  margin: 0;
}

.telegram-link__info {
  color: #68776e;
}

.telegram-link__error {
  color: #8d322c;
}

.telegram-link__success {
  color: #386348;
}

.login-view {
  background: #fff;
  border: 1px solid #e8ede8;
  border-radius: 1.25rem;
  box-shadow: 0 18px 55px #20372a0d;
  margin: 2rem auto;
  max-width: 34rem;
  padding: clamp(1.25rem, 5vw, 2.5rem);
}

.login-view__intro {
  margin-bottom: 1.6rem;
}

.login-view__heading-row {
  align-items: start;
  display: grid;
  grid-template-columns: 2.25rem minmax(0, 1fr) 2.25rem;
}

.login-view__heading-spacer {
  height: 2.25rem;
}

.login-view__back {
  align-items: center;
  background: #f0f3ef;
  border: 1px solid #dfe7e1;
  border-radius: 50%;
  color: #23352b;
  cursor: pointer;
  display: inline-flex;
  font-size: 1.35rem;
  height: 2.25rem;
  justify-content: center;
  margin-top: -0.15rem;
  width: 2.25rem;
}

.login-view__back:hover {
  background: #e6ede8;
}

.account-type-chooser {
  display: grid;
  gap: 0.75rem;
}

.account-type-chooser button {
  align-items: center;
  background: #fff;
  border: 1px solid #dfe7e1;
  border-radius: 0.85rem;
  color: #23352b;
  cursor: pointer;
  display: flex;
  font: inherit;
  gap: 0.85rem;
  min-height: 4.5rem;
  padding: 0.75rem;
  text-align: left;
  width: 100%;
}

.account-type-chooser button:hover,
.account-type-chooser button:focus-visible {
  border-color: #568073;
  background: #f8faf8;
}

.account-type-chooser button > span:last-child {
  display: grid;
  gap: 0.2rem;
}

.account-type-chooser strong {
  font-size: 1rem;
}

.account-type-chooser small {
  color: #718078;
  font-size: 0.82rem;
}

.account-type-chooser__icon {
  align-items: center;
  background: #edf3ef;
  border-radius: 0.65rem;
  display: inline-flex;
  flex: 0 0 2.75rem;
  height: 2.75rem;
  justify-content: center;
  color: #31574e;
  font-weight: 800;
}

.account-type-tabs {
  background: #f0f3ef;
  border-radius: 0.8rem;
  display: flex;
  gap: 0.25rem;
  margin-bottom: 1.25rem;
  padding: 0.25rem;
}

.account-type-tabs button {
  background: transparent;
  border: 0;
  border-radius: 0.65rem;
  color: #66746d;
  cursor: pointer;
  flex: 1;
  font: inherit;
  font-size: 0.9rem;
  font-weight: 650;
  min-height: 2.5rem;
}

.account-type-tabs button.is-active {
  background: #fff;
  box-shadow: 0 1px 5px #142b2214;
  color: #204c43;
}

.organization-login {
  display: grid;
  gap: 1rem;
}

.organization-login__choices > p {
  color: #68776e;
  margin: 0;
}

.organization-choice {
  align-items: center;
  background: #fff;
  border: 1px solid #dfe7e1;
  border-radius: 0.75rem;
  color: #23352b;
  cursor: pointer;
  display: flex;
  font: inherit;
  justify-content: space-between;
  min-height: 3.25rem;
  padding: 0.7rem 0.85rem;
  text-align: left;
}

.organization-choice:hover,
.organization-choice:focus-visible {
  background: #f8faf8;
  border-color: #568073;
}

.organization-choice span {
  color: #718078;
  font-size: 0.82rem;
}

.password-reset-success {
  display: grid;
  gap: 0.8rem;
  justify-items: start;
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

.organization-login__submit {
  width: 100%;
}

.organization-login__register {
  color: #31574e;
  font-size: 0.9rem;
  text-align: center;
}

.login-view__text-button {
  background: none;
  border: 0;
  color: #31574e;
  cursor: pointer;
  font: inherit;
  justify-self: center;
  text-decoration: underline;
}

.login-view h1 {
  color: #1b3026;
  font-size: clamp(1.55rem, 4vw, 2rem);
  grid-column: 2;
  letter-spacing: -0.035em;
  line-height: 1.15;
  margin: 0;
  text-align: center;
}

.login-view__intro > p:last-child {
  color: #68776e;
  line-height: 1.6;
  margin: 0;
}

.eyebrow {
  color: #678076;
  font-size: 0.72rem;
  font-weight: 800;
  letter-spacing: 0.15em;
  margin: 0;
}
</style>
