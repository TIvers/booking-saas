import type { BookingRecord } from '@/api/types'

export function getBookingTimezone(booking: BookingRecord, fallback = 'UTC'): string {
  return booking.resource?.location.timezone
    ?? booking.staff?.location.timezone
    ?? fallback
}

export function getBookingTitle(booking: BookingRecord): string {
  return booking.resource?.name
    ?? booking.service?.name
    ?? 'Бронирование'
}

export function getBookingPlace(booking: BookingRecord): string {
  if (booking.resource) {
    return `${booking.guest_count ? 'Столик' : 'Ресурс'} · ${booking.resource.location.name}`
  }
  if (booking.staff) return `${booking.staff.display_name} · ${booking.staff.location.name}`

  return 'Бронирование'
}

export function getBookingPriceCents(booking: BookingRecord): number {
  return booking.price_cents ?? booking.service?.price_cents ?? 0
}
