<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import { api, formatClientError, getApiProblem } from '@/api/client'
import type { ApiResponse, PlatformPaymentAccount } from '@/api/types'

const accounts = ref<PlatformPaymentAccount[]>([])
const reasons = reactive<Record<number, string>>({})
const loading = ref(false)
const busyId = ref<number | null>(null)
const error = ref('')
const notice = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const response = await api.get<ApiResponse<PlatformPaymentAccount[]>>('/platform/payment-accounts')
    accounts.value = response.data.data
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось загрузить платёжные аккаунты.').message
  } finally {
    loading.value = false
  }
}

async function changeStatus(account: PlatformPaymentAccount, status: 'active' | 'rejected'): Promise<void> {
  const reason = reasons[account.id]?.trim() ?? ''
  if (status === 'rejected' && reason.length < 3) {
    error.value = formatClientError('Укажите причину отклонения.')
    return
  }
  busyId.value = account.id
  error.value = ''
  notice.value = ''
  try {
    await api.patch(`/platform/payment-accounts/${account.id}/status`, {
      status,
      ...(status === 'rejected' ? { rejection_reason: reason } : {}),
    })
    notice.value = status === 'active' ? 'Платёжный аккаунт активирован.' : 'Платёжный аккаунт отклонён.'
    await load()
  } catch (requestError) {
    error.value = getApiProblem(requestError, 'Не удалось обновить платёжный аккаунт.').message
  } finally {
    busyId.value = null
  }
}

onMounted(load)
</script>

<template>
  <section class="payment-accounts">
    <header class="page-heading">
      <div>
        <h2>Платёжные аккаунты организаций</h2>
        <p>Перед активацией проверьте данные в кабинете YooKassa. Секретные реквизиты здесь не отображаются.</p>
      </div>
      <BaseButton variant="secondary" :loading="loading" @click="load">Обновить</BaseButton>
    </header>
    <p v-if="error" class="message message--error" role="alert">{{ error }}</p>
    <p v-if="notice" class="message message--success" role="status">{{ notice }}</p>
    <div v-if="loading && !accounts.length" class="state-card" role="status">Загружаем платёжные аккаунты…</div>
    <div v-else-if="!accounts.length" class="state-card">Организации пока не добавили платёжные реквизиты.</div>
    <div v-else class="account-list">
      <article v-for="account in accounts" :key="account.id" class="account-card">
        <header>
          <div>
            <h3>{{ account.tenant.name }}</h3>
            <small>/t/{{ account.tenant.slug }}</small>
          </div>
          <span :class="['status', `status--${account.status}`]">
            {{ account.status === 'active' ? 'Активен' : account.status === 'rejected' ? 'Отклонён' : 'На проверке' }}
          </span>
        </header>
        <dl>
          <div><dt>Тип получателя</dt><dd>{{ account.legal_entity_type }}</dd></div>
          <div><dt>ID получателя</dt><dd>{{ account.recipient_id_masked ?? 'Не указан' }}</dd></div>
          <div><dt>Payout token</dt><dd>{{ account.has_payout_token ? 'Добавлен' : 'Не добавлен' }}</dd></div>
        </dl>
        <p v-if="account.rejection_reason" class="rejection-reason">{{ account.rejection_reason }}</p>
        <label v-if="account.status !== 'active'" class="reason-field">
          <span>Причина отклонения (для действия «Отклонить»)</span>
          <textarea v-model="reasons[account.id]" rows="2" maxlength="1000" />
        </label>
        <div class="account-actions">
          <BaseButton
            :disabled="!account.has_payout_token || account.status === 'active'"
            :loading="busyId === account.id"
            @click="changeStatus(account, 'active')"
          >
            Активировать
          </BaseButton>
          <BaseButton
            v-if="account.status !== 'rejected'"
            variant="secondary"
            :loading="busyId === account.id"
            @click="changeStatus(account, 'rejected')"
          >
            Отклонить
          </BaseButton>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped>
.payment-accounts { display: grid; gap: 1rem; }
.page-heading,.account-card header { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; }
.page-heading h2,.account-card h3 { margin: 0; }
.page-heading p,.account-card small,.rejection-reason { color: #66776c; }
.account-list { display: grid; gap: .8rem; }
.account-card { background: #fff; border: 1px solid #e4ebe5; border-radius: .9rem; display: grid; gap: .8rem; padding: 1rem; }
.account-card dl { display: flex; flex-wrap: wrap; gap: 1rem 2rem; margin: 0; }
.account-card dl div { display: grid; gap: .2rem; }
.account-card dt { color: #66776c; font-size: .78rem; }
.account-card dd { margin: 0; }
.status { border-radius: 99px; font-size: .8rem; font-weight: 700; padding: .35rem .7rem; }
.status--active { background: #e4f2e7; color: #27623b; }
.status--pending { background: #fff3dc; color: #8b6527; }
.status--rejected { background: #f9e9e6; color: #963f35; }
.reason-field { display: grid; gap: .35rem; max-width: 40rem; }
.reason-field textarea { border: 1px solid #d5dfd7; border-radius: .65rem; padding: .6rem; resize: vertical; }
.account-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
.message--error { color: #9c3d32; }
.message--success { color: #27623b; }
</style>
