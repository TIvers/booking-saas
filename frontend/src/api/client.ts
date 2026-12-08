import axios from 'axios'

let activeTenantSlug = ''

export function setActiveTenantSlug(slug: string | null): void {
  activeTenantSlug = slug ?? ''
}

export const tenantConfigurationMessage = 'Сначала откройте страницу организации по её адресу.'

export const api = axios.create({
  baseURL: '/api/v1',
  withCredentials: true,
  withXSRFToken: true,
  headers: {
    Accept: 'application/json',
  },
})

api.interceptors.request.use((config) => {
  if (config.url === '/onboarding' || config.url === '/onboarding/slug-suggestions') {
    return config
  }

  if (config.url?.startsWith('/platform/')) {
    return config
  }

  if (
    config.url?.startsWith('/directory')
    || config.url?.startsWith('/news')
    || config.url?.startsWith('/customer/')
    || config.url?.startsWith('/organization/auth/')
    || config.url === '/auth/google/config'
    || config.url === '/auth/telegram/main/config'
    || config.url === '/auth/telegram/oidc/config'
    || config.url?.startsWith('/platform-reviews')
  ) {
    return config
  }

  if (!activeTenantSlug) {
    return Promise.reject(new Error(tenantConfigurationMessage))
  }

  config.headers['X-Tenant-Slug'] = activeTenantSlug
  return config
})

const csrfClient = axios.create({
  withCredentials: true,
  withXSRFToken: true,
})

export async function ensureCsrfCookie(): Promise<void> {
  await csrfClient.get('/sanctum/csrf-cookie')
}

export interface ApiProblem {
  message: string
  status: number | null
  code: string | null
  errorCode: string
  errors: Record<string, string[]>
}

const errorCodeByStatus: Record<number, string> = {
  400: 'API-REQUEST-400',
  413: 'API-REQUEST-400',
  401: 'API-AUTH-001',
  403: 'API-AUTH-002',
  404: 'API-RES-404',
  405: 'API-METHOD-405',
  409: 'API-CONFLICT-409',
  419: 'API-SESSION-419',
  428: 'API-CAPTCHA-001',
  422: 'API-VAL-001',
  429: 'API-RATE-429',
  500: 'API-SERVER-500',
  502: 'API-UPSTREAM-502',
  503: 'API-SERVICE-503',
  504: 'API-SERVICE-503',
}

const errorMessageByCode: Record<string, string> = {
  'API-REQUEST-400': 'Не удалось обработать запрос. Проверьте введённые данные.',
  'API-AUTH-001': 'Для продолжения необходимо войти в аккаунт.',
  'API-AUTH-002': 'У вас недостаточно прав для выполнения этого действия.',
  'API-RES-404': 'Запрошенная страница или запись не найдена.',
  'API-METHOD-405': 'Это действие не поддерживается.',
  'API-CONFLICT-409': 'Действие невозможно из-за текущего состояния данных.',
  'API-SESSION-419': 'Сеанс истёк. Обновите страницу и повторите действие.',
  'API-VAL-001': 'Проверьте правильность заполнения полей.',
  'API-CAPTCHA-001': 'Для продолжения подтвердите, что вы не робот.',
  'API-CAPTCHA-002': 'Проверка не пройдена. Повторите попытку.',
  'API-CAPTCHA-003': 'Проверка временно недоступна. Попробуйте позже.',
  'API-BOOKING-001': 'Выбранное время уже недоступно. Выберите другой свободный слот.',
  'API-RATE-429': 'Слишком много запросов. Подождите и повторите попытку.',
  'API-SERVER-500': 'Произошла внутренняя ошибка сервера.',
  'API-UPSTREAM-502': 'Не удалось получить ответ от внешнего сервиса.',
  'API-SERVICE-503': 'Сервис временно недоступен. Повторите попытку позже.',
  'API-HTTP-4XX': 'Не удалось выполнить запрос. Проверьте данные и повторите попытку.',
  'API-HTTP-5XX': 'Произошла ошибка сервера. Повторите попытку позже.',
  'CLIENT-CTX-001': tenantConfigurationMessage,
  'CLIENT-NET-001': 'Нет связи с сервером. Проверьте подключение к интернету.',
  'CLIENT-VAL-001': 'Проверьте данные формы.',
  'CLIENT-ERR-001': 'Не удалось выполнить действие. Повторите попытку.',
}

export function formatClientError(message: string, code = 'CLIENT-VAL-001'): string {
  return problemMessage(message, code)
}

function problemMessage(message: string, code: string): string {
  const resolved = /[\u0400-\u04FF]/.test(message) ? message : errorMessageByCode[code]
  const localized = resolved ?? errorMessageByCode['CLIENT-ERR-001']
  return localized.includes(code) ? localized : `${localized} Код ошибки: ${code}.`
}

export interface CaptchaChallenge {
  code: 'captcha_required' | 'captcha_invalid'
  siteKey: string
}

export function getCaptchaChallenge(error: unknown): CaptchaChallenge | null {
  if (!axios.isAxiosError(error)) return null

  const payload = error.response?.data as
    | { error?: unknown; captcha?: { site_key?: unknown } }
    | undefined
  const code = payload?.error
  const siteKey = payload?.captcha?.site_key

  if (
    (code !== 'captcha_required' && code !== 'captcha_invalid')
    || typeof siteKey !== 'string'
    || siteKey === ''
  ) {
    return null
  }

  return { code, siteKey }
}

export function getApiProblem(error: unknown, fallback = 'Не удалось выполнить запрос.'): ApiProblem {
  if (!axios.isAxiosError(error)) {
    const rawMessage = error instanceof Error ? error.message : ''
    const code = rawMessage === tenantConfigurationMessage ? 'CLIENT-CTX-001' : 'CLIENT-ERR-001'
    const message = rawMessage === tenantConfigurationMessage
      ? rawMessage
      : /[\u0400-\u04FF]/.test(rawMessage) ? rawMessage : fallback

    return {
      message: problemMessage(message, code),
      status: null,
      code: null,
      errorCode: code,
      errors: {},
    }
  }

  const response = error.response
  const payload = response?.data as
    | { message?: unknown; error?: unknown; error_code?: unknown; errors?: unknown }
    | undefined
  const status = response?.status ?? null
  const errorCodeBySource: Record<string, string> = {
    captcha_required: 'API-CAPTCHA-001',
    captcha_invalid: 'API-CAPTCHA-002',
    captcha_unavailable: 'API-CAPTCHA-003',
    slot_already_taken: 'API-BOOKING-001',
  }
  const errorCode = typeof payload?.error_code === 'string'
    ? payload.error_code
    : typeof payload?.error === 'string' && errorCodeBySource[payload.error]
      ? errorCodeBySource[payload.error]
      : status === null
        ? 'CLIENT-NET-001'
        : errorCodeByStatus[status] ?? (status >= 500 ? 'API-HTTP-5XX' : 'API-HTTP-4XX')
  const errors =
    payload?.errors && typeof payload.errors === 'object'
      ? (payload.errors as Record<string, string[]>)
      : {}

  return {
    message: problemMessage(typeof payload?.message === 'string' ? payload.message : fallback, errorCode),
    status,
    code: typeof payload?.error === 'string' ? payload.error : null,
    errorCode,
    errors,
  }
}
