import { useQuery } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'
import { api } from '@/api/client'
import type { ApiResponse, ResourceAvailability } from '@/api/types'

export function useResourceAvailability(
  resourceId: Ref<number | null>,
  date: Ref<string>,
  durationMinutes: Ref<number | null>,
) {
  return useQuery({
    queryKey: computed(() => [
      'resource-availability',
      resourceId.value,
      date.value,
      durationMinutes.value,
    ]),
    queryFn: async (): Promise<ResourceAvailability> => {
      const response = await api.get<ApiResponse<ResourceAvailability>>(
        `/resources/${resourceId.value}/availability`,
        {
          params: {
            date: date.value,
            ...(durationMinutes.value !== null
              ? { duration_min: durationMinutes.value }
              : {}),
          },
        },
      )

      return response.data.data
    },
    enabled: computed(() => Boolean(resourceId.value && date.value)),
    staleTime: 15_000,
    retry: false,
  })
}
