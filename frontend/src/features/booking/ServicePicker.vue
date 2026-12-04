<script setup lang="ts">
import type { Service } from '@/api/types'
import { formatMoney } from '@/composables/useTimezone'

defineProps<{
  services: Service[]
  modelValue: number | null
  currency: string
  demoPaymentsEnabled: boolean
}>()

const emit = defineEmits<{
  'update:modelValue': [value: number]
}>()
</script>

<template>
  <div v-if="services.length" class="service-grid">
    <article
      v-for="service in services"
      :key="service.id"
      class="service-card"
      :class="{ 'service-card--selected': modelValue === service.id }"
    >
      <div class="service-card__top">
        <div>
          <h3>{{ service.name }}</h3>
          <p v-if="service.description" class="service-card__description">
            {{ service.description }}
          </p>
        </div>
        <span class="service-card__duration">{{ service.duration_min }} мин</span>
      </div>

      <div class="service-card__bottom">
        <div>
          <strong>{{ formatMoney(service.price_cents, currency) }}</strong>
          <span v-if="service.deposit_cents > 0" class="service-card__deposit">
            Предоплата {{ formatMoney(service.deposit_cents, currency) }}
          </span>
        </div>
        <button
          type="button"
          class="service-card__select"
          :disabled="service.deposit_cents > 0 && !demoPaymentsEnabled"
          @click="emit('update:modelValue', service.id)"
        >
          {{
            service.deposit_cents > 0 && !demoPaymentsEnabled
              ? 'Оплата недоступна'
              : modelValue === service.id ? 'Выбрана' : 'Выбрать'
          }}
        </button>
      </div>

      <p v-if="service.deposit_cents > 0" class="service-card__notice">
        {{
          demoPaymentsEnabled
            ? 'Доступна только демо-оплата: реальные деньги не списываются.'
            : 'Для этой услуги нужна предоплата, но оплата сейчас недоступна.'
        }}
      </p>
    </article>
  </div>

  <div v-else class="empty-state">
    <h3>Услуг пока нет</h3>
    <p>Организация ещё не добавила услуги для онлайн-записи.</p>
  </div>
</template>

<style scoped>
.service-grid {
  display: grid;
  gap: 0.9rem;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.service-card {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  min-width: 0;
  padding: 1.15rem;
  transition: border-color 140ms ease, box-shadow 140ms ease;
}

.service-card--selected {
  background: var(--theme-surface-strong);
  border-color: var(--theme-primary);
}

.service-card__top,
.service-card__bottom {
  align-items: flex-start;
  display: flex;
  gap: 0.8rem;
  justify-content: space-between;
}

.service-card h3 {
  color: var(--theme-text);
  font-size: 1.03rem;
  margin: 0;
}

.service-card__description {
  color: var(--theme-muted);
  font-size: 0.88rem;
  line-height: 1.45;
  margin: 0.4rem 0 0;
}

.service-card__duration {
  background: var(--theme-surface-strong);
  border-radius: var(--theme-radius);
  color: var(--theme-muted);
  flex: 0 0 auto;
  font-size: 0.78rem;
  padding: 0.3rem 0.55rem;
}

.service-card__bottom {
  align-items: center;
  border-top: 1px solid var(--theme-border);
  margin-top: 1rem;
  padding-top: 0.9rem;
}

.service-card__bottom > div {
  display: grid;
  gap: 0.25rem;
}

.service-card__bottom strong {
  color: var(--theme-text);
  font-size: 1.02rem;
}

.service-card__deposit {
  color: var(--theme-muted);
  font-size: 0.78rem;
}

.service-card__select {
  background: var(--theme-primary);
  border: 0;
  border-radius: var(--theme-radius);
  color: var(--theme-page);
  cursor: pointer;
  flex: 0 0 auto;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  min-height: 2.45rem;
  padding: 0.55rem 0.75rem;
}

.service-card__select:not(:disabled):hover {
  filter: brightness(0.92);
}

.service-card__select:disabled {
  background: var(--theme-surface-strong);
  color: var(--theme-muted);
  cursor: not-allowed;
}

.service-card__notice {
  color: var(--theme-muted);
  font-size: 0.8rem;
  line-height: 1.45;
  margin: 0.8rem 0 0;
}

.empty-state {
  background: var(--theme-surface);
  border: 1px dashed var(--theme-border);
  border-radius: var(--theme-radius);
  color: var(--theme-muted);
  padding: 2rem;
  text-align: center;
}

.empty-state h3 {
  color: var(--theme-text);
  margin: 0 0 0.4rem;
}

.empty-state p {
  margin: 0;
}

@media (max-width: 640px) {
  .service-grid {
    grid-template-columns: 1fr;
  }
}
</style>
