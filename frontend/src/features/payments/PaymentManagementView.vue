<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, getApiProblem } from '@/api/client'
import type {
  ApiResponse,
  ManagePaymentsData,
  PaymentAccount,
} from '@/api/types'
import { formatMoney } from '@/composables/useTimezone'

const account = ref<PaymentAccount | null>(null)
const payments = ref<ManagePaymentsData | null>(null)
const loading = ref(true)
const saving = ref(false)
const error = ref('')
const success = ref('')
const legalEntityType = ref<'individual' | 'self_employed' | 'legal_entity'>('individual')
const recipientId = ref('')
const payoutToken = ref('')

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    const [accountResponse, paymentsResponse] = await Promise.all([
      api.get<ApiResponse<{ account: PaymentAccount | null }>>('/manage/payments/account'),
      api.get<ApiResponse<ManagePaymentsData>>('/manage/payments'),
    ])
    account.value = accountResponse.data.data.account
    payments.value = paymentsResponse.data.data

    if (account.value) {
      legalEntityType.value = account.value.legal_entity_type
      recipientId.value = ''
    }
  } catch (loadError) {
    error.value = getApiProblem(loadError, 'Не удалось загрузить платежи.').message
  } finally {
    loading.value = false
  }
}

async function saveAccount(): Promise<void> {
  saving.value = true
  error.value = ''
  success.value = ''

  try {
    const response = await api.put<ApiResponse<{ account: PaymentAccount }>>(
      '/manage/payments/account',
      {
        legal_entity_type: legalEntityType.value,
        recipient_id: recipientId.value || null,
        payout_token: payoutToken.value,
      },
    )
    account.value = response.data.data.account
    payoutToken.value = ''
    success.value = 'Данные получателя отправлены на проверку.'
  } catch (saveError) {
    error.value = getApiProblem(saveError, 'Не удалось сохранить данные получателя.').message
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="payments" aria-labelledby="payments-title">
    <h2 id="payments-title">Платежи</h2>

    <p v-if="loading">Загрузка…</p>
    <p v-else-if="error" class="error" role="alert">{{ error }}</p>
    <p v-else-if="success" class="success" role="status">{{ success }}</p>

    <form v-if="!loading" class="account-card" @submit.prevent="saveAccount">
      <h3>Получатель платежей</h3>
      <label>
        Тип лица
        <select v-model="legalEntityType">
          <option value="individual">Физическое лицо</option>
          <option value="self_employed">Самозанятый</option>
          <option value="legal_entity">Организация</option>
        </select>
      </label>
      <label>
        Идентификатор получателя ЮKassa
        <input v-model="recipientId" autocomplete="off" placeholder="Нажмите для обновления">
      </label>
      <label>
        Payout token
        <input
          v-model="payoutToken"
          autocomplete="off"
          type="password"
          placeholder="Безопасно полученный синоним карты"
          required
        >
      </label>
      <p v-if="account" class="status">
        Статус проверки: <strong>{{ account.status }}</strong>
        <span v-if="account.rejection_reason"> — {{ account.rejection_reason }}</span>
      </p>
      <button type="submit" :disabled="saving">
        {{ saving ? 'Сохранение…' : 'Отправить на проверку' }}
      </button>
    </form>

    <section v-if="payments" class="history">
      <h3>История платежей</h3>
      <article v-for="payment in payments.payments" :key="payment.id" class="payment-row">
        <div>
          <strong>{{ payment.booking.service_name }}</strong>
          <span>{{ payment.status }}</span>
        </div>
        <strong>{{ formatMoney(payment.amount_cents, payment.currency) }}</strong>
      </article>
      <p v-if="payments.payments.length === 0">Платежей пока нет.</p>
    </section>
  </section>
</template>

<style scoped>
.payments { display: grid; gap: 1rem; }
.account-card, .history { display: grid; gap: 0.8rem; border: 1px solid #dfe7df; border-radius: 0.8rem; padding: 1rem; }
label { display: grid; gap: 0.35rem; font-weight: 700; }
input, select { border: 1px solid #cad8ce; border-radius: 0.55rem; padding: 0.7rem; }
button { justify-self: start; border: 0; border-radius: 0.55rem; background: #204c43; color: white; padding: 0.7rem 1rem; }
.payment-row { display: flex; justify-content: space-between; gap: 1rem; border-top: 1px solid #edf1ee; padding-top: 0.8rem; }
.payment-row div { display: grid; }
.error { color: #9e2f2f; }
.success { color: #24633f; }
</style>
