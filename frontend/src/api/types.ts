export interface ApiResponse<T> {
  data: T
}

export type TenantRole = 'owner' | 'manager' | 'staff' | 'customer'

export interface Service {
  id: number
  name: string
  description: string | null
  duration_min: number
  buffer_min: number
  price_cents: number
  deposit_cents: number
  is_active: boolean
  booking_lead_time_minutes: number | null
}

export interface StaffMember {
  id: number
  display_name: string
  is_active: boolean
  account_linked?: boolean
  account_username?: string | null
  location: {
    id: number
    name: string
    timezone: string
  }
  services: Pick<Service, 'id' | 'name'>[]
}

export interface Slot {
  starts_at: string
  ends_at: string
}

export interface Booking {
  id: number
  status: 'pending' | 'confirmed' | 'completed' | 'cancelled' | 'no_show'
  starts_at: string
  ends_at: string
  expires_at: string | null
}

export interface DemoPayment {
  id: number
  status: 'pending' | 'succeeded' | 'failed'
  amount_cents: number
  currency: string
}

export interface PaymentAccount {
  id: number
  legal_entity_type: 'individual' | 'self_employed' | 'legal_entity'
  recipient_id_masked: string | null
  has_payout_token: boolean
  status: 'pending' | 'active' | 'rejected'
  rejection_reason: string | null
}

export interface PaymentHistoryItem {
  id: number
  status: 'pending' | 'held' | 'disputed' | 'released' | 'paid_out' | 'refunded' | 'failed'
  amount_cents: number
  currency: string
  created_at: string | null
  booking: {
    id: number
    starts_at: string | null
    service_name: string
  }
  payouts: Array<{
    id: number
    amount_cents: number
    status: 'pending' | 'succeeded' | 'failed'
    created_at: string | null
  }>
  disputes: Array<{
    id: number
    reason: string
    status: 'open' | 'resolved'
    decision: 'refund' | 'payout' | null
    created_at: string | null
  }>
}

export interface ManagePaymentsData {
  payments: PaymentHistoryItem[]
  open_disputes: Array<{
    id: number
    payment_id: number
    reason: string
    created_at: string | null
    service_name: string
  }>
}

export interface BookingRecord extends Booking {
  service: Service
  staff: Pick<StaffMember, 'id' | 'display_name' | 'location'>
  customer: {
    id: number
    name: string
    email: string | null
  }
  changes?: BookingChange[]
  payment?: {
    id: number
    status: 'pending' | 'held' | 'disputed' | 'released' | 'paid_out' | 'refunded' | 'failed'
    amount_cents: number
    refunded_cents: number
    refund_pending_cents: number
    hold_until: string | null
    disputes?: Array<{
      id: number
      status: 'open' | 'resolved'
      reason: string
    }>
  } | null
}

export interface BookingChange {
  id: number
  action: 'cancelled' | 'rescheduled'
  from_starts_at: string
  to_starts_at: string | null
  reason: string | null
  created_at: string
  actor?: {
    id: number
    name: string
  } | null
}

export interface PaginatedMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
}

export interface DashboardData {
  period: {
    from: string
    to: string
    timezone: string
  }
  summary: {
    total: number
    pending: number
    confirmed: number
    cancelled: number
    completed: number
    no_show: number
    booked_value_cents: number
  }
  popular_services: {
    service_id: number
    name: string
    bookings_count: number
  }[]
  staff_activity: {
    staff_id: number
    display_name: string
    bookings_count: number
  }[]
  upcoming: BookingRecord[]
}

export interface BookingSettings {
  allow_customer_rescheduling: boolean
  max_customer_reschedules: number | null
  booking_lead_time_minutes: number
}

export interface WorkScheduleRange {
  id?: number
  weekday: number
  start_time: string
  end_time: string
}

export interface ScheduleException {
  id: number
  date: string
  is_day_off: boolean
  start_time: string | null
  end_time: string | null
}
