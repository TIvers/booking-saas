import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, getApiProblem, setActiveTenantSlug } from '@/api/client'
import type { ApiResponse, BookingTemplate } from '@/api/types'

export interface Tenant {
  id: number
  name: string
  slug: string
  icon_url: string | null
  slogan: string | null
  booking_template: BookingTemplate
  timezone: string
  currency: string
  demo_payments_enabled: boolean
  is_frozen: boolean
  archived: boolean
  allow_customer_rescheduling: boolean
  allow_customer_table_selection: boolean
  max_customer_reschedules: number | null
}

export const useTenantStore = defineStore('tenant', () => {
  const tenant = ref<Tenant | null>(null)
  const loading = ref(true)
  const error = ref('')
  const slug = ref<string | null>(null)
  const tenantCache = new Map<string, Tenant>()
  const tenantRequests = new Map<string, Promise<Tenant>>()

  function setSlug(value: string | null): boolean {
    const nextSlug = value || null
    const changed = slug.value !== nextSlug

    if (changed) {
      tenant.value = nextSlug ? tenantCache.get(nextSlug) ?? null : null
      error.value = ''
      loading.value = Boolean(nextSlug) && tenant.value === null
    }

    slug.value = nextSlug
    setActiveTenantSlug(nextSlug)

    if (!nextSlug) loading.value = false

    return changed
  }

  async function load(force = false): Promise<void> {
    if (!slug.value) {
      tenant.value = null
      error.value = ''
      loading.value = false
      return
    }

    if (!force) {
      const cached = tenantCache.get(slug.value)
      if (cached) {
        tenant.value = cached
        error.value = ''
        loading.value = false
        return
      }
    }

    loading.value = true
    error.value = ''

    try {
      let request = tenantRequests.get(slug.value)
      if (!request) {
        request = api
          .get<ApiResponse<Tenant>>('/tenant')
          .then((response) => response.data.data)
        tenantRequests.set(slug.value, request)
      }

      const loadedTenant = await request
      tenantCache.set(slug.value, loadedTenant)
      tenant.value = loadedTenant
      tenantRequests.delete(slug.value)
    } catch (requestError) {
      error.value = getApiProblem(requestError, 'Не удалось загрузить организацию.').message
    } finally {
      if (slug.value) tenantRequests.delete(slug.value)
      loading.value = false
    }
  }

  return { tenant, loading, error, slug, setSlug, load }
})
