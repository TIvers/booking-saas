import { useQuery } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'
import { api } from '@/api/client'
import type { ApiResponse, RestaurantAvailability } from '@/api/types'

export function useRestaurantAvailability(
  locationId: Ref<number | null>,
  date: Ref<string>,
  guestCount: Ref<number>,
  resourceId: Ref<number | null>,
  isRestaurantMode: Ref<boolean>,
) {
  return useQuery({
    queryKey: computed(() => [
      'restaurant-availability',
      locationId.value,
      date.value,
      guestCount.value,
      resourceId.value,
    ]),
    queryFn: async (): Promise<RestaurantAvailability> => {
      const response = await api.get<ApiResponse<RestaurantAvailability>>(
        '/restaurant/availability',
        {
          params: {
            location_id: locationId.value,
            date: date.value,
            guest_count: guestCount.value,
            ...(resourceId.value !== null ? { resource_id: resourceId.value } : {}),
          },
        },
      )

      return response.data.data
    },
    enabled: computed(() =>
      isRestaurantMode.value
      && Boolean(locationId.value && date.value && guestCount.value > 0),
    ),
    staleTime: 15_000,
    retry: false,
  })
}
