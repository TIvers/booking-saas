<script setup lang="ts">
import { onMounted, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, PlatformOrganization } from '@/api/types'
import { usePlatformAuthStore } from '@/stores/platformAuth'
import { useRouter } from 'vue-router'

const auth = usePlatformAuthStore()
const router = useRouter()
const organizations = ref<PlatformOrganization[]>([])
const loading = ref(false)
const error = ref('')
const busyId = ref<number | null>(null)
const reason = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<PlatformOrganization[]>>('/platform/organizations')
    organizations.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить организации.').message
  } finally {
    loading.value = false
  }
}

async function freeze(organization: PlatformOrganization): Promise<void> {
  const freezeReason = reason.value.trim()
  if (freezeReason.length < 10) {
    error.value = formatClientError('Укажите причину заморозки (не менее 10 символов).')
    return
  }
  busyId.value = organization.id
  error.value = ''
  try {
    await api.post(`/platform/organizations/${organization.id}/freeze`, { reason: freezeReason })
    reason.value = ''
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось заморозить организацию.').message
  } finally {
    busyId.value = null
  }
}

async function unfreeze(organization: PlatformOrganization): Promise<void> {
  const confirmed = window.confirm(
    `Разморозить организацию «${organization.name}»? Новые записи снова станут доступны. Уже замороженные записи и возвраты не изменятся.`,
  )
  if (!confirmed) return

  busyId.value = organization.id
  error.value = ''
  try {
    await api.post(`/platform/organizations/${organization.id}/unfreeze`)
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось разморозить организацию.').message
  } finally {
    busyId.value = null
  }
}

async function archive(organization: PlatformOrganization): Promise<void> {
  if (!window.confirm(`Архивировать организацию «${organization.name}»? История будет сохранена.`)) return
  busyId.value = organization.id
  error.value = ''
  try {
    await api.post(`/platform/organizations/${organization.id}/archive`)
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось архивировать организацию.').message
  } finally {
    busyId.value = null
  }
}

async function impersonate(organization: PlatformOrganization): Promise<void> {
  busyId.value = organization.id
  error.value = ''
  try {
    const result = await auth.startImpersonation(organization.id)
    await router.push(result.management_url)
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось открыть кабинет организации.').message
  } finally {
    busyId.value = null
  }
}

onMounted(load)
</script>

<template>
  <section class="platform-page">
    <div class="page-heading">
      <div>
        <h2>Организации</h2>
        <p>
          При заморозке новые записи блокируются, будущие записи замораживаются, невыплаченные
          предоплаты ставятся на возврат. Разморозка не отменяет возвраты и не восстанавливает
          старые записи.
        </p>
      </div>
      <BaseButton variant="secondary" :loading="loading" @click="load">Обновить</BaseButton>
    </div>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <div v-if="loading && !organizations.length" class="state-card" role="status">Загружаем организации…</div>
    <div v-else-if="!organizations.length" class="state-card">Организаций пока нет.</div>
    <div v-else class="organization-list">
      <article v-for="organization in organizations" :key="organization.id" class="organization-card">
        <div class="organization-card__heading">
          <div>
            <h3>{{ organization.name }}</h3>
            <RouterLink :to="{ name: 'booking', params: { tenantSlug: organization.slug } }">
              /t/{{ organization.slug }}
            </RouterLink>
          </div>
          <span :class="['status', organization.archived_at ? 'status--archived' : organization.is_frozen ? 'status--frozen' : 'status--active']">
            {{ organization.archived_at ? 'Архивирована' : organization.is_frozen ? 'Заморожена' : 'Активна' }}
          </span>
        </div>
        <p class="organization-card__meta">Активных будущих записей: {{ organization.active_bookings }}</p>
        <p v-if="organization.freeze_reason" class="organization-card__reason">{{ organization.freeze_reason }}</p>
        <div class="organization-card__actions">
          <BaseButton
            v-if="!organization.is_frozen && !organization.archived_at"
            :loading="busyId === organization.id"
            @click="freeze(organization)"
          >
            Заморозить
          </BaseButton>
          <BaseButton
            v-if="organization.is_frozen && !organization.archived_at"
            variant="secondary"
            :loading="busyId === organization.id"
            @click="unfreeze(organization)"
          >
            Разморозить
          </BaseButton>
          <BaseButton
            v-if="!organization.archived_at"
            variant="secondary"
            :loading="busyId === organization.id"
            @click="impersonate(organization)"
          >
            Войти как владелец
          </BaseButton>
          <BaseButton
            v-if="auth.user?.role === 'superuser' && organization.is_frozen && !organization.archived_at"
            variant="ghost"
            :loading="busyId === organization.id"
            @click="archive(organization)"
          >
            Архивировать
          </BaseButton>
        </div>
        <label v-if="!organization.is_frozen && !organization.archived_at" class="reason-field">
          <span>Причина заморозки</span>
          <textarea v-model="reason" minlength="10" maxlength="2000" rows="2" />
        </label>
      </article>
    </div>
  </section>
</template>

<style scoped>
.platform-page { display: grid; gap: 1rem; }
.page-heading,.organization-card__heading { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.page-heading h2,.organization-card h3 { color: #1b3026; margin: 0; }
.page-heading p,.organization-card__meta,.organization-card__reason { color: #66776c; }
.organization-list { display: grid; gap: .9rem; }
.organization-card { background: #fff; border: 1px solid #e4ebe5; border-radius: 1rem; display: grid; gap: .8rem; padding: 1.1rem; }
.organization-card__heading a { color: #31574e; }
.organization-card__meta,.organization-card__reason { margin: 0; }
.organization-card__actions { display: flex; flex-wrap: wrap; gap: .5rem; }
.reason-field { display: grid; gap: .35rem; max-width: 38rem; }
.reason-field textarea { border: 1px solid #d5dfd7; border-radius: .65rem; padding: .65rem; resize: vertical; }
.status { border-radius: 99px; font-size: .82rem; font-weight: 700; padding: .35rem .7rem; }
.status--active { background: #e4f2e7; color: #27623b; }
.status--frozen,.status--archived { background: #fff0e4; color: #8d4a19; }
.message--error { color: #9c3d32; }
</style>
