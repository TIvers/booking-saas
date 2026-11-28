import { ref } from 'vue'

export function usePasswordVisibility() {
  const visible = ref<Record<string, boolean>>({})

  function isVisible(field: string): boolean {
    return visible.value[field] ?? false
  }

  function inputType(field: string): 'password' | 'text' {
    return isVisible(field) ? 'text' : 'password'
  }

  function toggle(field: string): void {
    visible.value[field] = !isVisible(field)
  }

  function reset(): void {
    visible.value = {}
  }

  return { isVisible, inputType, reset, toggle }
}
