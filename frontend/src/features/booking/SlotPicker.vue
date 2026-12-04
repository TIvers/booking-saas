<script setup lang="ts">
import type { Slot } from '@/api/types'
import { formatSlotTime } from '@/composables/useTimezone'

defineProps<{
  date: string
  minimumDate: string
  timezone: string
  slots: Slot[]
  modelValue: Slot | null
  loading: boolean
  error: string
}>()

const emit = defineEmits<{
  'update:date': [value: string]
  'update:modelValue': [value: Slot]
  refresh: []
}>()
</script>

<template>
  <div class="slot-picker">
    <label class="date-field">
      <span>Дата визита</span>
      <input
        type="date"
        :value="date"
        :min="minimumDate"
        @change="emit('update:date', ($event.target as HTMLInputElement).value)"
      />
    </label>

    <div v-if="loading" class="slot-message" role="status">
      <span class="loading-dot" aria-hidden="true"></span>
      Ищем свободное время…
    </div>

    <div v-else-if="error" class="slot-message slot-message--error" role="alert">
      <span>{{ error }}</span>
      <button type="button" class="text-button" @click="emit('refresh')">Повторить</button>
    </div>

    <div v-else-if="slots.length" class="slot-grid" aria-label="Свободное время">
      <button
        v-for="slot in slots"
        :key="slot.starts_at"
        type="button"
        class="slot-option"
        :class="{ 'slot-option--selected': modelValue?.starts_at === slot.starts_at }"
        :aria-pressed="modelValue?.starts_at === slot.starts_at"
        @click="emit('update:modelValue', slot)"
      >
        {{ formatSlotTime(slot.starts_at, timezone) }}
      </button>
    </div>

    <div v-else class="slot-message">
      На эту дату свободного времени нет. Выберите другой день.
    </div>

    <p class="timezone-note">Время указано для филиала · {{ timezone }}</p>
  </div>
</template>

<style scoped>
.slot-picker {
  display: grid;
  gap: 1.15rem;
}

.date-field {
  display: grid;
  gap: 0.45rem;
  max-width: 20rem;
}

.date-field span {
  color: var(--theme-text);
  font-size: 0.9rem;
  font-weight: 650;
}

.date-field input {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  color: var(--theme-text);
  font: inherit;
  min-height: 2.85rem;
  padding: 0.6rem 0.75rem;
}

.date-field input:focus {
  border-color: var(--theme-primary);
  outline: 3px solid var(--theme-primary);
  outline-offset: 1px;
}

.slot-grid {
  display: grid;
  gap: 0.65rem;
  grid-template-columns: repeat(auto-fill, minmax(6.6rem, 1fr));
}

.slot-option {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  color: var(--theme-text);
  cursor: pointer;
  font: inherit;
  font-weight: 700;
  min-height: 2.9rem;
}

.slot-option:hover,
.slot-option--selected {
  background: var(--theme-surface-strong);
  border-color: var(--theme-primary);
  color: var(--theme-primary);
}

.slot-message {
  align-items: center;
  background: var(--theme-surface-strong);
  border-radius: var(--theme-radius);
  color: var(--theme-muted);
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
  min-height: 3.5rem;
  padding: 0.8rem 1rem;
}

.slot-message--error {
  background: #fff1ef;
  color: #8d322c;
}

.loading-dot {
  animation: pulse 1s ease-in-out infinite;
  background: var(--theme-primary);
  border-radius: var(--theme-radius);
  height: 0.55rem;
  width: 0.55rem;
}

.text-button {
  background: transparent;
  border: 0;
  color: var(--theme-primary);
  cursor: pointer;
  font: inherit;
  font-weight: 700;
  text-decoration: underline;
}

.timezone-note {
  color: var(--theme-muted);
  font-size: 0.8rem;
  margin: -0.5rem 0 0;
}

@keyframes pulse {
  50% {
    opacity: 0.35;
  }
}
</style>
