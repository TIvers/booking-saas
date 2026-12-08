<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import BaseButton from '@/components/ui/BaseButton.vue'
import PasswordVisibilityButton from '@/components/ui/PasswordVisibilityButton.vue'
import { api, ensureCsrfCookie, getApiProblem } from '@/api/client'
import type { ApiResponse, BookingTemplate } from '@/api/types'
import { useRussianPhoneMask } from '@/composables/useRussianPhoneMask'
import { usePasswordVisibility } from '@/composables/usePasswordVisibility'
import { preferredEmailVerificationChannel } from '@/features/auth/emailVerification'
import { bookingTemplateOptions } from '@/features/booking/bookingTemplates'

interface OnboardingResponse {
  data: {
    tenant: {
      slug: string
    }
    verification: {
      challenge_id: string
      email: string
      channel: 'code' | 'link'
      expires_at: string
    }
  }
}

interface SlugSuggestionResponse {
  slug: string
  available: boolean
  suggestions: string[]
}

const router = useRouter()
const passwordVisibility = usePasswordVisibility()
const organizationName = ref('')
const slug = ref('')
const timezone = ref('Europe/Moscow')
const currency = ref('RUB')
const bookingTemplate = ref<BookingTemplate>('service_first')
const ownerName = ref('')
const phone = ref('')
const { onInput: onPhoneInput } = useRussianPhoneMask(phone)
const username = ref('')
const email = ref('')
const password = ref('')
const passwordConfirmation = ref('')
const busy = ref(false)
const message = ref('')
const fieldErrors = ref<Record<string, string[]>>({})
const slugAvailable = ref<boolean | null>(null)
const slugChecking = ref(false)
const slugSuggestions = ref<string[]>([])
const slugCheckError = ref('')
let slugCheckTimer: ReturnType<typeof setTimeout> | null = null
let slugCheckRequest = 0

function scheduleSlugCheck(value: string): void {
  const requestId = ++slugCheckRequest
  if (slugCheckTimer !== null) clearTimeout(slugCheckTimer)
  slugAvailable.value = null
  slugSuggestions.value = []
  slugCheckError.value = ''
  slugChecking.value = false
  delete fieldErrors.value.slug

  const name = value.trim()
  if (!name) {
    slug.value = ''
    return
  }

  slugCheckTimer = setTimeout(() => {
    slugChecking.value = true
    void api.get<ApiResponse<SlugSuggestionResponse>>('/onboarding/slug-suggestions', {
      params: { name },
    })
      .then((response) => {
        if (requestId !== slugCheckRequest) return

        const result = response.data.data
        slug.value = result.slug
        slugAvailable.value = result.available
        slugSuggestions.value = result.suggestions
      })
      .catch((error: unknown) => {
        if (requestId === slugCheckRequest) {
          slugCheckError.value = getApiProblem(error, 'Не удалось проверить короткий адрес.').message
        }
      })
      .finally(() => {
        if (requestId === slugCheckRequest) slugChecking.value = false
      })
  }, 350)
}

function selectSlugSuggestion(value: string): void {
  slugCheckRequest += 1
  if (slugCheckTimer !== null) clearTimeout(slugCheckTimer)
  slug.value = value
  slugAvailable.value = true
  slugSuggestions.value = []
  slugCheckError.value = ''
  slugChecking.value = false
  delete fieldErrors.value.slug
}

watch(organizationName, (value) => {
  scheduleSlugCheck(value)
})

onBeforeUnmount(() => {
  if (slugCheckTimer !== null) clearTimeout(slugCheckTimer)
  slugCheckRequest += 1
})

async function createOrganization(): Promise<void> {
  busy.value = true
  message.value = ''
  fieldErrors.value = {}

  try {
    await ensureCsrfCookie()
    const response = await api.post<OnboardingResponse>('/onboarding', {
      organization_name: organizationName.value,
      slug: slug.value,
      timezone: timezone.value,
      currency: currency.value,
      booking_template: bookingTemplate.value,
      owner_name: ownerName.value,
      phone: phone.value,
      username: username.value,
      email: email.value,
      password: password.value,
      password_confirmation: passwordConfirmation.value,
      verification_channel: preferredEmailVerificationChannel(),
    })

    await router.push({
      name: 'account-email-verification',
      params: { tenantSlug: response.data.data.tenant.slug },
      query: {
        challenge: response.data.data.verification.challenge_id,
        email: response.data.data.verification.email,
        channel: response.data.data.verification.channel,
      },
    })
  } catch (error) {
    const problem = getApiProblem(error, 'Не удалось создать организацию. Проверьте данные.')
    message.value = problem.message
    fieldErrors.value = problem.errors
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="tenant-home">
    <header class="tenant-home__intro">
      <p class="eyebrow">BOOKING SAAS</p>
      <h1>Подключить организацию</h1>
      <p>Создайте страницу организации и начните принимать онлайн-записи.</p>
      <RouterLink class="back-link" :to="{ name: 'home' }">← На главную</RouterLink>
    </header>

    <div class="tenant-home__columns">
      <section class="tenant-card tenant-card--signup">
        <p class="eyebrow">НОВАЯ ОРГАНИЗАЦИЯ</p>
        <h2>Подключить компанию</h2>
        <form class="tenant-form" @submit.prevent="createOrganization">
          <label class="field">
            <span>Название организации</span>
            <input v-model.trim="organizationName" required maxlength="255" autocomplete="organization" />
            <small v-if="fieldErrors.organization_name">{{ fieldErrors.organization_name[0] }}</small>
          </label>

          <div class="field">
            <label for="organization-slug">Короткий адрес страницы</label>
            <div class="slug-input">
              <span>/t/</span>
              <input
                id="organization-slug"
                :value="slug"
                readonly
                maxlength="63"
                aria-readonly="true"
                placeholder="Создаётся из названия"
              />
            </div>
            <small>Адрес формируется автоматически по названию организации.</small>
            <small v-if="fieldErrors.slug">{{ fieldErrors.slug[0] }}</small>
            <small v-if="slugChecking" role="status">Проверяем доступность адреса…</small>
            <small v-else-if="slugAvailable === true" class="slug-available">Адрес свободен</small>
            <small v-else-if="slugAvailable === false" class="slug-check-error">
              Адрес занят. Выберите один из вариантов:
            </small>
            <div v-if="slugSuggestions.length" class="slug-suggestions" aria-label="Свободные варианты адреса">
              <button
                v-for="suggestion in slugSuggestions"
                :key="suggestion"
                type="button"
                @click="selectSlugSuggestion(suggestion)"
              >
                /t/{{ suggestion }}
              </button>
            </div>
            <small v-if="slugCheckError" class="slug-check-error">
              {{ slugCheckError }}
              <button type="button" class="slug-retry" @click="scheduleSlugCheck(organizationName)">
                Повторить проверку
              </button>
            </small>
          </div>

          <div class="field-row">
            <label class="field">
              <span>Часовой пояс</span>
              <select v-model="timezone">
                <option value="Europe/Kaliningrad">Калининград</option>
                <option value="Europe/Moscow">Москва</option>
                <option value="Asia/Yekaterinburg">Екатеринбург</option>
                <option value="Asia/Novosibirsk">Новосибирск</option>
                <option value="Asia/Vladivostok">Владивосток</option>
                <option value="UTC">UTC</option>
              </select>
              <small v-if="fieldErrors.timezone">{{ fieldErrors.timezone[0] }}</small>
            </label>
            <label class="field">
              <span>Валюта</span>
              <select v-model="currency">
                <option value="RUB">RUB</option>
                <option value="USD">USD</option>
                <option value="EUR">EUR</option>
              </select>
              <small v-if="fieldErrors.currency">{{ fieldErrors.currency[0] }}</small>
            </label>
          </div>

          <fieldset class="booking-template-options">
            <legend>Сценарий онлайн-записи</legend>
            <small class="booking-template-note">Позже этот сценарий можно будет изменить в настройках организации.</small>
            <label
              v-for="template in bookingTemplateOptions"
              :key="template.value"
              class="booking-template-option"
              :class="{ 'booking-template-option--selected': bookingTemplate === template.value }"
            >
              <input v-model="bookingTemplate" type="radio" :value="template.value" />
              <span>
                <strong>{{ template.label }}</strong>
                <small>{{ template.flow }}</small>
                <small>{{ template.description }}</small>
              </span>
            </label>
            <small v-if="fieldErrors.booking_template" class="field-error">
              {{ fieldErrors.booking_template[0] }}
            </small>
          </fieldset>

          <div class="form-divider"><span>Владелец организации</span></div>

          <label class="field">
            <span>Ваше имя</span>
            <input v-model.trim="ownerName" required maxlength="255" autocomplete="name" />
            <small v-if="fieldErrors.owner_name">{{ fieldErrors.owner_name[0] }}</small>
          </label>

          <label class="field">
            <span>Телефон</span>
            <input
              :value="phone"
              type="tel"
              required
              maxlength="18"
              pattern="\+7 \(\d{3}\) \d{3}-\d{2}-\d{2}"
              autocomplete="tel"
              inputmode="tel"
              placeholder="+7 (900) 000-00-00"
              @input="onPhoneInput"
            />
            <small v-if="fieldErrors.phone">{{ fieldErrors.phone[0] }}</small>
          </label>

          <label class="field">
            <span>Логин</span>
            <input
              v-model.trim="username"
              required
              minlength="3"
              maxlength="32"
              pattern="[a-z0-9][a-z0-9_.-]{2,31}"
              autocapitalize="off"
              autocomplete="username"
            />
            <small v-if="fieldErrors.username">{{ fieldErrors.username[0] }}</small>
          </label>

          <label class="field">
            <span>Электронная почта</span>
            <input
              v-model.trim="email"
              type="email"
              required
              maxlength="255"
              autocomplete="email"
              autocapitalize="off"
              spellcheck="false"
            />
            <small v-if="fieldErrors.email">{{ fieldErrors.email[0] }}</small>
          </label>

          <label class="field">
            <span>Пароль (не менее 12 символов)</span>
            <div class="password-input-wrap">
              <input
                v-model="password"
                :type="passwordVisibility.inputType('owner-password')"
                required
                minlength="12"
                maxlength="4096"
                autocomplete="new-password"
                style="padding-right: 3rem"
              />
              <PasswordVisibilityButton
                :visible="passwordVisibility.isVisible('owner-password')"
                @toggle="passwordVisibility.toggle('owner-password')"
              />
            </div>
            <small v-if="fieldErrors.password">{{ fieldErrors.password[0] }}</small>
          </label>

          <label class="field">
            <span>Повторите пароль</span>
            <div class="password-input-wrap">
              <input
                v-model="passwordConfirmation"
                :type="passwordVisibility.inputType('owner-confirmation')"
                required
                minlength="12"
                maxlength="4096"
                autocomplete="new-password"
                style="padding-right: 3rem"
              />
              <PasswordVisibilityButton
                :visible="passwordVisibility.isVisible('owner-confirmation')"
                @toggle="passwordVisibility.toggle('owner-confirmation')"
              />
            </div>
          </label>

          <p v-if="message" class="form-message" role="alert">{{ message }}</p>
          <BaseButton
            type="submit"
            :loading="busy"
            :disabled="!slug || slugAvailable !== true || slugChecking"
            class="tenant-form__submit"
          >
            Создать организацию
          </BaseButton>
        </form>
      </section>
    </div>
  </section>
</template>

<style scoped>
.tenant-home {
  display: grid;
  gap: 1.4rem;
  margin: 1.5rem auto;
  width: 100%;
}

.tenant-home__intro {
  margin: 0 auto;
  max-width: 42rem;
  text-align: center;
}

.eyebrow {
  color: #678076;
  font-size: 0.7rem;
  font-weight: 800;
  letter-spacing: 0.15em;
  margin: 0 0 0.45rem;
}

.tenant-home__intro h1 {
  color: #1b3026;
  font-size: clamp(1.8rem, 5vw, 2.7rem);
  letter-spacing: -0.045em;
  line-height: 1.1;
  margin: 0;
}

.tenant-home__intro > p:last-of-type {
  color: #68776e;
  line-height: 1.6;
  margin: 0.8rem 0 0;
}

.tenant-home__columns {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
}

.tenant-card {
  background: #fff;
  border: 1px solid #e6ece6;
  border-radius: 1rem;
  box-shadow: 0 18px 55px #20372a0d;
  padding: clamp(1rem, 3vw, 1.5rem);
  width: 100%;
}

.tenant-card h2 {
  color: #23392d;
  font-size: 1.25rem;
  margin: 0 0 1rem;
}

.tenant-form {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.9rem;
}

.booking-template-options {
  border: 0;
  display: grid;
  gap: 0.6rem;
  grid-column: 1 / -1;
  margin: 0;
  padding: 0;
}

.booking-template-options legend {
  color: #354a40;
  font-size: 0.84rem;
  font-weight: 700;
  margin-bottom: 0.45rem;
}

.booking-template-option {
  align-items: flex-start;
  border: 1px solid #d5dfd8;
  border-radius: 0.65rem;
  cursor: pointer;
  display: flex;
  gap: 0.65rem;
  padding: 0.75rem;
}

.booking-template-option--selected {
  background: #f2f7f3;
  border-color: #568073;
}

.booking-template-option input {
  accent-color: #31574e;
  margin-top: 0.25rem;
}

.booking-template-option > span {
  display: grid;
  gap: 0.2rem;
}

.booking-template-option strong {
  color: #23392d;
  font-size: 0.85rem;
}

.booking-template-option small,
.booking-template-note,
.field-error {
  color: #68776e;
  font-size: 0.78rem;
  line-height: 1.4;
}

.field {
  align-content: start;
  display: grid;
  gap: 0.4rem;
  min-width: 0;
}

.field > span,
.field > label {
  color: #354a40;
  font-size: 0.84rem;
  font-weight: 650;
}

.field input,
.field select {
  background: #fff;
  border: 1px solid #d5dfd8;
  border-radius: 0.65rem;
  color: #1b2c24;
  font: inherit;
  height: 2.75rem;
  min-height: 2.75rem;
  padding: 0.6rem 0.7rem;
  width: 100%;
  box-sizing: border-box;
}

.field input:focus,
.field select:focus {
  border-color: #568073;
  outline: 3px solid #5680732b;
}

.field small {
  color: #9c3d36;
  font-size: 0.78rem;
}

.slug-input {
  align-items: center;
  background: #f7f9f6;
  border: 1px solid #d5dfd8;
  border-radius: 0.65rem;
  box-sizing: border-box;
  color: #76847b;
  display: flex;
  gap: 0.15rem;
  height: 2.75rem;
  min-width: 0;
  padding-left: 0.7rem;
}

.slug-input input {
  background: transparent;
  border: 0;
  cursor: default;
  height: auto;
  min-height: 0;
  min-width: 0;
  outline: 0;
  padding: 0;
}

.slug-input > span {
  flex: 0 0 auto;
}

.slug-retry {
  background: none;
  border: 0;
  color: #31574e;
  cursor: pointer;
  font: inherit;
  font-weight: 700;
  padding: 0;
  text-decoration: underline;
}

.slug-input:focus-within {
  border-color: #568073;
  outline: 3px solid #5680732b;
}

.slug-available {
  color: #397050 !important;
}

.slug-check-error {
  color: #9c3d36 !important;
}

.slug-suggestions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.slug-suggestions button {
  background: #f2f7f3;
  border: 1px solid #cbd9ce;
  border-radius: 999px;
  color: #31574e;
  cursor: pointer;
  font: inherit;
  font-size: 0.78rem;
  padding: 0.35rem 0.65rem;
}

.slug-suggestions button:hover,
.slug-suggestions button:focus-visible {
  background: #e4efe7;
  border-color: #568073;
}

.field-row {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: 1fr 0.7fr;
}

.tenant-form > .field-row,
.tenant-form > .booking-template-options,
.form-divider,
.form-message,
.tenant-form__submit {
  grid-column: 1 / -1;
}

.form-divider {
  align-items: center;
  color: #718078;
  display: flex;
  font-size: 0.75rem;
  font-weight: 700;
  gap: 0.7rem;
  margin: 0.25rem 0;
}

.form-divider::before,
.form-divider::after {
  background: #e6ece6;
  content: "";
  height: 1px;
  width: 100%;
}

.tenant-form__submit {
  width: 100%;
}

.tenant-card__hint {
  color: #7a867d;
  font-size: 0.8rem;
  line-height: 1.5;
  margin: 1rem 0 0;
}

.tenant-card__hint code {
  color: #31574e;
}

.back-link {
  color: #31574e;
  display: inline-block;
  font-weight: 700;
  margin-top: 0.75rem;
  text-decoration: none;
}

.form-message {
  background: #fff1ef;
  border-radius: 0.65rem;
  color: #8d322c;
  margin: 0;
  padding: 0.75rem 0.85rem;
}

@media (max-width: 420px) {
  .tenant-form {
    grid-template-columns: 1fr;
  }

  .tenant-form > .field-row,
  .tenant-form > .booking-template-options,
  .form-divider,
  .form-message,
  .tenant-form__submit {
    grid-column: auto;
  }

  .field-row {
    grid-template-columns: 1fr;
  }
}
</style>
