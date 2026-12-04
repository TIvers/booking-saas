<script setup lang="ts">
import { ref, watch } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { getApiProblem } from '@/api/client'
import { SITE_THEMES, type SiteTheme } from '@/composables/useSiteTheme'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const interfaceTheme = ref<SiteTheme>('standard')
const useOrganizationTheme = ref(true)
const busy = ref(false)
const message = ref('')
const error = ref('')

watch(
  () => [auth.user?.interface_theme, auth.user?.use_organization_theme] as const,
  ([theme, useTheme]) => {
    interfaceTheme.value = theme ?? 'standard'
    useOrganizationTheme.value = useTheme ?? true
  },
  { immediate: true },
)

async function savePreferences(): Promise<void> {
  if (!auth.user) return

  busy.value = true
  message.value = ''
  error.value = ''
  try {
    if (auth.user.account_type === 'customer') {
      await auth.updatePreferences({ use_organization_theme: useOrganizationTheme.value })
    } else {
      await auth.updatePreferences({ interface_theme: interfaceTheme.value })
    }
    message.value = 'Настройки интерфейса сохранены.'
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось сохранить настройки интерфейса.').message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="profile-preferences" aria-labelledby="preferences-title">
    <div class="profile-preferences__card">
      <h2 id="preferences-title">Настройки интерфейса</h2>
      <p v-if="auth.user?.account_type === 'customer'" class="profile-preferences__hint">
        Управляйте тем, на каких страницах применять оформление организации.
      </p>
      <p v-else class="profile-preferences__hint">
        Эта тема применяется к вашему интерфейсу и не меняет оформление страниц для клиентов.
      </p>

      <label v-if="auth.user?.account_type === 'customer'" class="profile-preferences__toggle">
        <input v-model="useOrganizationTheme" type="checkbox" />
        <span>
          <strong>Выбрать стиль элементов как у организации</strong>
          <small>
            При включённой настройке тема организации применяется ко всем клиентским страницам.
            Если выключить — только к страницам «Главная» и «Записаться».
          </small>
        </span>
      </label>

      <label v-else class="profile-preferences__field">
        <span>Тема моего интерфейса</span>
        <select v-model="interfaceTheme">
          <option v-for="theme in SITE_THEMES" :key="theme.id" :value="theme.id">
            {{ theme.name }}
          </option>
        </select>
      </label>

      <p v-if="error" class="profile-preferences__message profile-preferences__message--error" role="alert">
        {{ error }}
      </p>
      <p v-if="message" class="profile-preferences__message" role="status">{{ message }}</p>
      <BaseButton :loading="busy" @click="savePreferences">Сохранить настройки</BaseButton>
    </div>
  </section>
</template>

<style scoped>
.profile-preferences__card {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
  color: var(--theme-text);
  display: grid;
  gap: 1rem;
  padding: 1.25rem;
}

.profile-preferences__card h2 {
  font-family: var(--theme-heading-font);
  font-size: 1.2rem;
  margin: 0;
}

.profile-preferences__hint,
.profile-preferences__toggle small {
  color: var(--theme-muted);
  line-height: 1.5;
  margin: 0;
}

.profile-preferences__toggle {
  align-items: start;
  display: flex;
  gap: .75rem;
}

.profile-preferences__toggle input {
  accent-color: var(--theme-primary);
  height: 1.1rem;
  margin-top: .15rem;
  width: 1.1rem;
}

.profile-preferences__toggle span,
.profile-preferences__field {
  display: grid;
  gap: .35rem;
}

.profile-preferences__toggle small {
  display: block;
}

.profile-preferences__field select {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: calc(var(--theme-radius) * .55);
  color: var(--theme-text);
  font: inherit;
  padding: .7rem;
}

.profile-preferences__message {
  color: var(--theme-primary);
  margin: 0;
}

.profile-preferences__message--error {
  color: #a23a2d;
}
</style>
