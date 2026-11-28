<script setup lang="ts">
defineProps<{
  visible: boolean
}>()

const emit = defineEmits<{
  toggle: []
}>()
</script>

<template>
  <button
    type="button"
    class="password-visibility-button"
    :aria-label="visible ? 'Скрыть пароль' : 'Показать пароль'"
    :aria-pressed="visible"
    @click="emit('toggle')"
  >
    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
      <path
        d="M2.5 12s3.4-6.5 9.5-6.5 9.5 6.5 9.5 6.5-3.4 6.5-9.5 6.5S2.5 12 2.5 12Z"
        stroke="currentColor"
        stroke-linecap="round"
        stroke-linejoin="round"
        stroke-width="1.7"
      />
      <circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="1.7" />
      <path
        v-if="!visible"
        d="m4 4 16 16"
        stroke="currentColor"
        stroke-linecap="round"
        stroke-width="1.7"
      />
    </svg>
  </button>
</template>

<style scoped>
.password-visibility-button {
  align-items: center;
  background: transparent;
  border: 0;
  border-radius: 0.45rem;
  color: #66746d;
  cursor: pointer;
  display: inline-flex;
  height: 2.2rem;
  justify-content: center;
  padding: 0;
  position: absolute;
  right: 0.25rem;
  top: 50%;
  transform: translateY(-50%);
  width: 2.2rem;
}

.password-visibility-button:hover {
  background: #f0f3ef;
  color: #204c43;
}

.password-visibility-button svg {
  height: 1.2rem;
  width: 1.2rem;
}
</style>
