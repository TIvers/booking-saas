export interface ApiResponse<T> {
  data: T
}

export interface ApiErrorCode {
  code: string
  title: string
  description: string
  http_statuses: number[]
  source_codes?: string[]
}

export type OrganizationPageBlockType =
  | 'heading'
  | 'text'
  | 'image'
  | 'button'
  | 'services'
  | 'divider'
  | 'contacts'
  | 'hours'
  | 'map'
  | 'gallery'
export type OrganizationPageButtonDestination = 'booking' | 'home' | 'reviews'
export type OrganizationPageVariant = 'desktop' | 'mobile' | 'telegram'
export type OrganizationPagePosition = 'left' | 'right' | 'full'
export type OrganizationHoursMode = 'manual' | 'weekdays_weekends' | 'today_tomorrow'

export interface OrganizationWorkSchedule {
  weekday: number
  is_closed: boolean
  start_time: string | null
  end_time: string | null
  lunch_start_time: string | null
  lunch_end_time: string | null
}

export interface OrganizationLocation {
  id: number
  name: string
  address: string | null
  timezone: string
  latitude: number | null
  longitude: number | null
  is_active: boolean
  work_schedules?: OrganizationWorkSchedule[]
}

export interface GeoCoordinates {
  latitude: number
  longitude: number
}

export interface OrganizationPageBlock {
  id: string
  type: OrganizationPageBlockType
  title: string | null
  body: string | null
  url: string | null
  destination?: OrganizationPageButtonDestination | null
  image_id?: string | null
  image_ids?: string[]
  phone?: string | null
  email?: string | null
  address?: string | null
  location_ids?: number[] | null
  position?: OrganizationPagePosition | null
  row_id?: string | null
  hours_mode?: OrganizationHoursMode | null
  label: string | null
  align: 'left' | 'center' | null
}

export interface OrganizationPageLayouts {
  desktop: OrganizationPageBlock[]
  mobile: OrganizationPageBlock[]
  telegram: OrganizationPageBlock[]
}

export interface OrganizationPageImageAsset {
  id: string
  mime_type: string
  in_use: boolean
}

export interface OrganizationPageContent {
  theme: import('@/composables/useSiteTheme').SiteTheme
  same_layout?: boolean
  layouts: OrganizationPageLayouts
  blocks: OrganizationPageBlock[]
  is_published: boolean
}

export interface OrganizationPageDraft extends Pick<
  OrganizationPageContent,
  'theme' | 'same_layout' | 'layouts' | 'blocks'
> {
  id: string
  name: string
  created_at: string
  updated_at: string
}

export interface ManagedOrganizationPage {
  drafts: OrganizationPageDraft[]
  images: OrganizationPageImageAsset[]
  published_at: string | null
  is_published: boolean
}

export interface OrganizationPageDraftResponse extends ManagedOrganizationPage {
  draft: OrganizationPageDraft
}

export type TenantRole = 'owner' | 'manager' | 'staff' | 'customer'

export type BookingTemplate = 'service_first' | 'specialist_first' | 'any_available' | 'resource_first' | 'restaurant'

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

export interface BookableResource {
  id: number
  location_id: number
  name: string
  description: string | null
  hourly_rate_cents: number
  deposit_cents: number
  capacity: number | null
  layout_column: number | null
  layout_row: number | null
  table_shape: 'round' | 'rectangle' | null
  photo_url?: string | null
  is_active: boolean
  location: OrganizationLocation
}

export interface ResourceAvailability {
  resource: BookableResource
  duration_options: number[]
  slots: Slot[]
}

export interface RestaurantAvailability {
  duration_min: number
  allow_table_selection: boolean
  tables: RestaurantTableOption[]
  slots: Slot[]
}

export interface RestaurantTableOption {
  id: number
  name: string
  capacity: number
  table_shape: 'round' | 'rectangle' | null
  layout_column: number | null
  layout_row: number | null
  photo_url: string | null
  is_suitable_for_party: boolean
  is_available: boolean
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
  staff_id: number | null
  service_id?: number | null
  resource_id?: number | null
  resource?: Pick<BookableResource, 'id' | 'name' | 'location'> | null
  price_cents?: number | null
  deposit_cents?: number | null
  guest_count?: number | null
  status: 'pending' | 'confirmed' | 'completed' | 'cancelled' | 'no_show' | 'frozen'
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
  service: Service | null
  staff: Pick<StaffMember, 'id' | 'display_name' | 'location'> | null
  resource: Pick<BookableResource, 'id' | 'name' | 'location'> | null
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

export interface CustomerPortalBooking {
  id: number
  organization_name: string
  organization_slug: string
  service_name: string | null
  guest_count: number | null
  staff_name: string | null
  location_name: string | null
  timezone: string
  starts_at: string
  ends_at: string
  status: 'pending' | 'confirmed' | 'completed' | 'cancelled' | 'no_show'
}

export interface BookingChange {
  id: number
  action: 'cancelled' | 'rescheduled' | 'frozen'
  from_starts_at: string
  to_starts_at: string | null
  reason: string | null
  created_at: string
  actor?: {
    id: number
    name: string
  } | null
}

export interface UserNotification {
  id: number
  booking_id: number | null
  message: string
  created_at: string
  read_at: string | null
}

export interface SupportTicket {
  id: number
  kind: 'request' | 'owner_chat' | 'payment_dispute'
  requester_type: 'customer' | 'organization'
  topic: string
  subject: string
  status: 'open' | 'assigned' | 'resolved' | 'closed'
  unread_messages_count?: number
  resolution?: string | null
  booking: { id: number; service_name: string | null } | null
  created_at: string
  updated_at: string
  messages?: Array<{
    id: number
    sender_type: 'user' | 'platform_user'
    sender_name: string
    body: string
    created_at: string
    is_new?: boolean
    attachments?: SupportMessageAttachment[]
  }>
}

export interface SupportMessageAttachment {
  id: number
  name: string
  mime_type: string
  url: string
}

export interface OrganizationChat {
  id: number
  assigned_tenant_user_id: number | null
  assigned_to: string | null
  customer_name?: string | null
  unread_messages_count: number
  created_at: string
  updated_at: string
  messages?: Array<{
    id: number
    sender_id: number
    sender_name: string
    body: string
    created_at: string
    is_new?: boolean
    attachments?: SupportMessageAttachment[]
  }>
}

export interface PlatformUser {
  id: number
  name: string
  username: string
  role: 'superuser' | 'operator'
}

export interface PlatformOrganization {
  id: number
  name: string
  slug: string
  is_frozen: boolean
  frozen_at: string | null
  freeze_reason: string | null
  archived_at: string | null
  active_bookings: number
}

export interface PlatformPaymentAccount {
  id: number
  tenant: { id: number; name: string; slug: string }
  legal_entity_type: 'individual' | 'self_employed' | 'legal_entity'
  recipient_id_masked: string | null
  has_payout_token: boolean
  status: 'pending' | 'active' | 'rejected'
  rejection_reason: string | null
  updated_at: string | null
}

export interface PlatformSupportTicket extends SupportTicket {
  tenant: { id: number; name: string; slug: string; is_frozen?: boolean }
  requester_name: string | null
  linked_dispute_id: number | null
  assigned_platform_user_id: number | null
  latest_message?: string | null
  assigned_to?: string | null
  resolution: string | null
  owner_chat_id?: number | null
}

export interface MarketplaceOrganization {
  id: number
  name: string
  slug: string
  description: string | null
  icon_url: string | null
  rating: number | null
  directory_tags: Record<string, string[]>
  reviews_count: number
}

export interface OrganizationMapMarker {
  organization_id: number
  organization_name: string
  slug: string
  description: string | null
  icon_url: string | null
  location_id: number
  location_name: string
  address: string | null
  latitude: number
  longitude: number
}

export interface OrganizationMapData {
  organizations_count: number
  marker_limit: number
  markers: OrganizationMapMarker[]
  coverage: {
    latitude: number
    longitude: number
    radius_meters: number
    organizations_in_zone: number
    total_organizations: number
    percentage: number
  } | null
}

export interface OrganizationIconSettings {
  icon_url: string | null
  description: string | null
  slogan: string | null
  directory_tags?: Record<string, string[]>
  directory_tag_options?: Record<string, DirectoryTagCategory>
}

export interface DirectoryTagCategory {
  label: string
  options: Record<string, string>
}

export interface PublicNewsArticle {
  id: number
  title: string
  body: string
  published_at: string | null
  created_at: string | null
}

export interface PublicReview {
  id: number
  author_name: string
  rating: number
  body: string
  created_at: string | null
  images: string[]
}

export interface ReviewListing {
  rating: number | null
  reviews_count: number
  authenticated?: boolean
  user_review?: PublicReview | null
  reviews: PublicReview[]
  pagination?: {
    current_page: number
    has_more: boolean
  }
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
  popular_resources: {
    resource_id: number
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
  allow_customer_table_selection: boolean
  max_customer_reschedules: number | null
  booking_lead_time_minutes: number
  booking_template: BookingTemplate
  restaurant_seating_duration_minutes: number
  active_upcoming_bookings_count: number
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
