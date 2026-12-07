import { useQuery } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'
import { api } from '@/api/client'
import type { ApiResponse, Slot } from '@/api/types'

export function useSlots(
  serviceId: Ref<number | null>,
  staffId: Ref<number | null>,
  date: Ref<string>,
  anyStaff: Readonly<Ref<boolean>>,
  locationId: Ref<number | null>,
) {
  return useQuery({
    queryKey: computed(() => [
      'slots',
      serviceId.value,
      anyStaff.value ? 'any-staff' : staffId.value,
      locationId.value,
      date.value,
    ]),
    queryFn: async (): Promise<Slot[]> => {
      const response = await api.get<ApiResponse<Slot[]>>('/slots', {
        params: {
          service_id: serviceId.value,
          any_staff: anyStaff.value ? 1 : undefined,
          staff_id: anyStaff.value ? undefined : staffId.value,
          location_id: anyStaff.value ? locationId.value : undefined,
          date: date.value,
        },
      })

      return response.data.data
    },
    enabled: computed(() => Boolean(
      serviceId.value
      && date.value
      && (anyStaff.value ? locationId.value : staffId.value),
    )),
    staleTime: 15_000,
    retry: false,
  })
}
