<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'

interface TurnstileOptions {
  sitekey: string
  callback: (token: string) => void
  'expired-callback': () => void
  'error-callback': () => void
}

interface TurnstileApi {
  render: (container: HTMLElement, options: TurnstileOptions) => string
  reset: (widgetId?: string) => void
  remove: (widgetId: string) => void
}

declare global {
  interface Window {
    turnstile?: TurnstileApi
  }
}

const props = defineProps<{
  siteKey: string
  modelValue: string
}>()

const emit = defineEmits<{
  'update:modelValue': [token: string]
}>()

let scriptPromise: Promise<void> | null = null
let widgetId: string | null = null
let isMounted = false
const container = ref<HTMLDivElement | null>(null)
const widgetError = ref('')

function loadTurnstile(): Promise<void> {
  if (window.turnstile) return Promise.resolve()
  if (scriptPromise) return scriptPromise

  scriptPromise = new Promise<void>((resolve, reject) => {
    const script = document.createElement('script')
    script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'
    script.async = true
    script.defer = true
    script.onload = () => window.turnstile
      ? resolve()
      : reject(new Error('Turnstile did not initialize.'))
    script.onerror = () => reject(new Error('Turnstile could not be loaded.'))
    document.head.appendChild(script)
  })

  return scriptPromise
}

async function renderWidget(): Promise<void> {
  widgetError.value = ''

  try {
    await loadTurnstile()
    if (!isMounted || !container.value || !window.turnstile) return

    widgetId = window.turnstile.render(container.value, {
      sitekey: props.siteKey,
      callback: (token) => emit('update:modelValue', token),
      'expired-callback': () => emit('update:modelValue', ''),
      'error-callback': () => {
        widgetError.value = 'Не удалось загрузить проверку. Обновите страницу и попробуйте снова.'
        emit('update:modelValue', '')
      },
    })
  } catch {
    scriptPromise = null
    widgetError.value = 'Не удалось загрузить проверку. Обновите страницу и попробуйте снова.'
  }
}

onMounted(() => {
  isMounted = true
  void renderWidget()
})

watch(
  () => props.modelValue,
  (token, previousToken) => {
    if (previousToken && !token && widgetId) {
      window.turnstile?.reset(widgetId)
    }
  },
)

watch(
  () => props.siteKey,
  () => {
    if (!isMounted) return
    if (widgetId) window.turnstile?.remove(widgetId)
    widgetId = null
    void renderWidget()
  },
)

onBeforeUnmount(() => {
  isMounted = false
  if (widgetId) window.turnstile?.remove(widgetId)
})
</script>

<template>
  <div class="turnstile-captcha">
    <div ref="container" />
    <p v-if="widgetError" class="turnstile-captcha__error" role="alert">
      {{ widgetError }}
    </p>
  </div>
</template>

<style scoped>
.turnstile-captcha {
  display: grid;
  justify-items: start;
  gap: 0.4rem;
  min-width: 0;
  overflow: hidden;
}

.turnstile-captcha__error {
  color: #8d322c;
  font-size: 0.85rem;
  margin: 0;
}
</style>
