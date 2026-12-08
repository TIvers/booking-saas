import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useTenantStore } from '@/stores/tenant'
import { usePlatformAuthStore } from '@/stores/platformAuth'
import BookingWizard from '@/features/booking/BookingWizard.vue'
import BookingSettingsView from '@/features/settings/BookingSettingsView.vue'
import OrganizationIconSettingsView from '@/features/settings/OrganizationIconSettingsView.vue'
import AccountView from '@/features/account/AccountView.vue'
import ProfilePreferencesView from '@/features/account/ProfilePreferencesView.vue'
import ProfileLayout from '@/features/account/ProfileLayout.vue'
import BusinessScheduleView from '@/features/schedule/BusinessScheduleView.vue'
import BookingsCalendar from '@/features/bookings/BookingsCalendar.vue'
import BookingsList from '@/features/bookings/BookingsList.vue'
import MyBookingsView from '@/features/bookings/MyBookingsView.vue'
import CustomerBookingsView from '@/features/bookings/CustomerBookingsView.vue'
import DashboardView from '@/features/dashboard/DashboardView.vue'
import ScheduleEditor from '@/features/schedule/ScheduleEditor.vue'
import MyScheduleView from '@/features/schedule/MyScheduleView.vue'
import ManagementLayout from '@/layouts/ManagementLayout.vue'
import SpecialistLayout from '@/layouts/SpecialistLayout.vue'
import ServicesManager from '@/features/services/ServicesManager.vue'
import ResourcesManager from '@/features/resources/ResourcesManager.vue'
import StaffManager from '@/features/staff/StaffManager.vue'
import TelegramManager from '@/features/telegram/TelegramManager.vue'
import LoginView from '@/views/LoginView.vue'
import EmailVerificationView from '@/views/EmailVerificationView.vue'
import UsernameSetupView from '@/views/UsernameSetupView.vue'
import TenantLandingView from '@/views/TenantLandingView.vue'
import PaymentManagementView from '@/features/payments/PaymentManagementView.vue'
import PlatformLayout from '@/layouts/PlatformLayout.vue'
import PlatformLoginView from '@/features/platform/PlatformLoginView.vue'
import PlatformOrganizationsView from '@/features/platform/PlatformOrganizationsView.vue'
import PlatformSupportView from '@/features/platform/PlatformSupportView.vue'
import PlatformOperatorsView from '@/features/platform/PlatformOperatorsView.vue'
import PlatformPaymentAccountsView from '@/features/platform/PlatformPaymentAccountsView.vue'
import PlatformNewsView from '@/features/platform/PlatformNewsView.vue'
import PlatformErrorCodesView from '@/features/platform/PlatformErrorCodesView.vue'
import UserNotificationsView from '@/features/notifications/UserNotificationsView.vue'
import SupportView from '@/features/support/SupportView.vue'
import SupportConversationView from '@/features/support/SupportConversationView.vue'
import OrganizationReviewsView from '@/features/reviews/OrganizationReviewsView.vue'
import OrganizationHomeView from '@/features/organization/OrganizationHomeView.vue'
import OrganizationPageEditor from '@/features/organization/OrganizationPageEditor.vue'
import OrganizationChatView from '@/features/organization/OrganizationChatView.vue'
import OrganizationDirectoryView from '@/features/marketplace/OrganizationDirectoryView.vue'
import NewsListingView from '@/features/news/NewsListingView.vue'
import NewsArticleView from '@/features/news/NewsArticleView.vue'
import OrganizationOnboardingView from '@/views/OrganizationOnboardingView.vue'
import {
  clearTenantTelegramContext,
  getTenantTelegramSlug,
  isTenantTelegramWebApp,
  rememberTenantTelegramSlug,
} from '@/composables/useTenantTelegramApp'
import {
  cancelPageTransition,
  runPageEnterTransition,
  runPageExitTransition,
} from '@/composables/usePageTransition'

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    {
      path: '/platform/sign-in',
      name: 'platform-login',
      component: PlatformLoginView,
    },
    {
      path: '/platform',
      component: PlatformLayout,
      meta: { requiresPlatform: true },
      children: [
        { path: '', redirect: { name: 'platform-organizations' } },
        {
          path: 'organizations',
          name: 'platform-organizations',
          component: PlatformOrganizationsView,
        },
        {
          path: 'support',
          name: 'platform-support',
          component: PlatformSupportView,
        },
        {
          path: 'payments',
          name: 'platform-payments',
          component: PlatformPaymentAccountsView,
        },
        {
          path: 'operators',
          name: 'platform-operators',
          component: PlatformOperatorsView,
        },
        {
          path: 'news',
          name: 'platform-news',
          component: PlatformNewsView,
        },
        {
          path: 'error-codes',
          name: 'platform-error-codes',
          component: PlatformErrorCodesView,
        },
      ],
    },
    {
      path: '/',
      name: 'home',
      component: TenantLandingView,
    },
    {
      path: '/organizations',
      name: 'directory',
      component: OrganizationDirectoryView,
    },
    {
      path: '/news',
      name: 'news',
      component: NewsListingView,
    },
    {
      path: '/news/:articleId',
      name: 'news-article',
      component: NewsArticleView,
    },
    {
      path: '/profile',
      component: ProfileLayout,
      meta: { requiresCustomer: true },
      children: [
        { path: '', redirect: { name: 'customer-profile-personal' } },
        {
          path: 'personal',
          name: 'customer-profile-personal',
          component: AccountView,
          props: { section: 'personal' },
        },
        {
          path: 'security',
          name: 'customer-profile-security',
          component: AccountView,
          props: { section: 'security' },
        },
        {
          path: 'preferences',
          name: 'customer-profile-preferences',
          component: ProfilePreferencesView,
        },
        {
          path: 'orders',
          name: 'customer-profile-orders',
          component: CustomerBookingsView,
        },
      ],
    },
    {
      path: '/my-bookings',
      name: 'customer-bookings',
      redirect: { name: 'customer-profile-orders' },
      meta: { requiresCustomer: true },
    },
    {
      path: '/organizations/new',
      name: 'organization-onboarding',
      component: OrganizationOnboardingView,
    },
    {
      path: '/t/:tenantSlug',
      name: 'booking',
      component: BookingWizard,
    },
    {
      path: '/t/:tenantSlug/home',
      name: 'organization-home',
      component: OrganizationHomeView,
    },
    {
      path: '/t/:tenantSlug/reviews',
      name: 'organization-reviews',
      component: OrganizationReviewsView,
    },
    {
      path: '/login',
      name: 'login',
      component: LoginView,
    },
    {
      path: '/verify-email',
      name: 'customer-email-verification',
      component: EmailVerificationView,
    },
    {
      path: '/t/:tenantSlug/login',
      redirect: (to) => ({
        name: 'login',
        query: {
          tenant: to.params.tenantSlug,
          ...(typeof to.query.redirect === 'string' ? { redirect: to.query.redirect } : {}),
        },
      }),
    },
    {
      path: '/t/:tenantSlug/account',
      name: 'account',
      component: ProfileLayout,
      meta: { requiresAuthenticated: true },
      children: [
        { path: '', redirect: { name: 'account-profile-personal' } },
        {
          path: 'personal',
          name: 'account-profile-personal',
          component: AccountView,
          props: { section: 'personal' },
        },
        {
          path: 'security',
          name: 'account-profile-security',
          component: AccountView,
          props: { section: 'security' },
        },
        {
          path: 'preferences',
          name: 'account-profile-preferences',
          component: ProfilePreferencesView,
        },
      ],
    },
    {
      path: '/t/:tenantSlug/profile',
      component: ProfileLayout,
      meta: { requiresCustomer: true, requiresAuthenticated: true },
      children: [
        { path: '', redirect: { name: 'customer-tenant-profile-personal' } },
        {
          path: 'personal',
          name: 'customer-tenant-profile-personal',
          component: AccountView,
          props: { section: 'personal' },
        },
        {
          path: 'security',
          name: 'customer-tenant-profile-security',
          component: AccountView,
          props: { section: 'security' },
        },
        {
          path: 'preferences',
          name: 'customer-tenant-profile-preferences',
          component: ProfilePreferencesView,
        },
        {
          path: 'orders',
          name: 'customer-tenant-profile-orders',
          component: CustomerBookingsView,
        },
      ],
    },
    {
      path: '/t/:tenantSlug/account/verify-email',
      name: 'account-email-verification',
      component: EmailVerificationView,
    },
    {
      path: '/t/:tenantSlug/account/username',
      name: 'account-username',
      component: UsernameSetupView,
    },
    {
      path: '/t/:tenantSlug/my-bookings',
      name: 'my-bookings',
      component: MyBookingsView,
      meta: { requiresCustomer: true },
    },
    {
      path: '/t/:tenantSlug/notifications',
      name: 'notifications',
      component: UserNotificationsView,
      meta: { requiresAuthenticated: true },
    },
    {
      path: '/t/:tenantSlug/support',
      name: 'support',
      component: SupportView,
      meta: { requiresAuthenticated: true },
    },
    {
      path: '/t/:tenantSlug/support/:ticketId',
      name: 'support-conversation',
      component: SupportConversationView,
      meta: { requiresAuthenticated: true },
    },
    {
      path: '/t/:tenantSlug/chat',
      name: 'organization-chat',
      component: OrganizationChatView,
      meta: { requiresCustomer: true },
    },
    {
      path: '/t/:tenantSlug/manage',
      component: ManagementLayout,
      meta: { requiresManager: true },
      children: [
        {
          path: '',
          name: 'manage-dashboard',
          component: DashboardView,
        },
        {
          path: 'calendar',
          name: 'manage-calendar',
          component: BookingsCalendar,
        },
        {
          path: 'bookings',
          name: 'manage-bookings',
          component: BookingsList,
        },
        {
          path: 'schedule',
          name: 'manage-schedule',
          component: ScheduleEditor,
        },
        {
          path: 'business-schedule',
          name: 'manage-business-schedule',
          component: BusinessScheduleView,
        },
        {
          path: 'services',
          name: 'manage-services',
          component: ServicesManager,
        },
        {
          path: 'resources',
          name: 'manage-resources',
          component: ResourcesManager,
        },
        {
          path: 'staff',
          name: 'manage-staff',
          component: StaffManager,
          props: { initialTab: 'team' },
        },
        {
          path: 'locations',
          name: 'manage-locations',
          component: StaffManager,
          props: { initialTab: 'locations' },
        },
        {
          path: 'booking-settings',
          name: 'manage-booking-settings',
          component: BookingSettingsView,
          meta: { requiresOwner: true },
        },
        {
          path: 'organization-icon',
          name: 'manage-organization-icon',
          component: OrganizationIconSettingsView,
          meta: { requiresOwner: true },
        },
        {
          path: 'telegram',
          name: 'manage-telegram',
          component: TelegramManager,
          meta: { requiresOwner: true },
        },
        {
          path: 'payments',
          name: 'manage-payments',
          component: PaymentManagementView,
          meta: { requiresOwner: true },
        },
        {
          path: 'organization-page',
          name: 'manage-organization-page',
          component: OrganizationPageEditor,
          meta: { requiresOwner: true },
        },
        {
          path: 'client-chat/:chatId?',
          name: 'manage-client-chats',
          component: OrganizationChatView,
        },
        {
          path: 'notifications',
          name: 'manage-notifications',
          component: UserNotificationsView,
        },
      ],
    },
    {
      path: '/t/:tenantSlug/specialist',
      component: SpecialistLayout,
      meta: { requiresSpecialist: true },
      children: [
        {
          path: '',
          redirect: { name: 'specialist-calendar' },
        },
        {
          path: 'calendar',
          name: 'specialist-calendar',
          component: BookingsCalendar,
        },
        {
          path: 'bookings',
          name: 'specialist-bookings',
          component: BookingsList,
        },
        {
          path: 'schedule',
          name: 'specialist-schedule',
          component: MyScheduleView,
        },
        {
          path: 'notifications',
          name: 'specialist-notifications',
          component: UserNotificationsView,
        },
      ],
    },
    {
      path: '/:pathMatch(.*)*',
      redirect: '/',
    },
  ],
  scrollBehavior: () => ({ top: 0 }),
})

function routeTenantContextSlug(route: { name: unknown; params: Record<string, unknown>; query: Record<string, unknown> }): string | null {
  if (typeof route.params.tenantSlug === 'string') return route.params.tenantSlug
  if (route.name === 'login' && typeof route.query.tenant === 'string') return route.query.tenant
  return null
}

router.beforeEach(async (to, from) => {
  const fromTenantSlug = routeTenantContextSlug(from)
  const toTenantSlug = routeTenantContextSlug(to)
  const crossingOrganizationContext = Boolean(fromTenantSlug) !== Boolean(toTenantSlug)
  if (crossingOrganizationContext) await runPageExitTransition()
  const platformRequired = to.matched.some((record) => record.meta.requiresPlatform)
  const platform = usePlatformAuthStore()
  const tenant = useTenantStore()
  const auth = useAuthStore()

  if (to.name === 'platform-login' || platformRequired) {
    tenant.setSlug(null)
    await platform.loadCurrentUser()
    if (to.name === 'platform-login') {
      return platform.user ? { name: 'platform-organizations' } : true
    }

    return platform.user ? true : { name: 'platform-login' }
  }

  await platform.loadCurrentUser()
  const requiresManager = to.matched.some((record) => record.meta.requiresManager)
  const requiresOwner = to.matched.some((record) => record.meta.requiresOwner)
  const requiresSpecialist = to.matched.some((record) => record.meta.requiresSpecialist)
  const requiresCustomer = to.matched.some((record) => record.meta.requiresCustomer)
  const requiresAuthenticated = to.matched.some((record) => record.meta.requiresAuthenticated)
  const isUsernameSetup = to.name === 'account-username'
  const routeTenantSlug = typeof to.params.tenantSlug === 'string' ? to.params.tenantSlug : null
  const loginTenantSlug = to.name === 'login' && typeof to.query.tenant === 'string'
    && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(to.query.tenant)
    ? to.query.tenant
    : null
  const tenantSlug = routeTenantSlug ?? loginTenantSlug
  const tenantTelegramApp = isTenantTelegramWebApp()

  if (tenantTelegramApp && routeTenantSlug) {
    rememberTenantTelegramSlug(routeTenantSlug)
  } else if (!window.Telegram?.WebApp) {
    clearTenantTelegramContext()
  }

  if (
    to.name === 'login'
    && !tenantSlug
    && to.query.account !== undefined
    && to.query.account !== 'customer'
    && to.query.account !== 'organization'
  ) {
    return { name: 'home' }
  }

  const tenantChanged = tenant.setSlug(tenantSlug)
  let tenantLoading: Promise<void> = Promise.resolve()

  if (tenantSlug && (tenantChanged || !tenant.tenant)) {
    tenantLoading = tenant.load()
  }

  if (!tenantSlug) {
    if (tenantTelegramApp) {
      const telegramTenantSlug = getTenantTelegramSlug()
      if (telegramTenantSlug) {
        return { name: 'booking', params: { tenantSlug: telegramTenantSlug } }
      }
    }

    await auth.loadCurrentUser()

    if (
      to.name === 'organization-onboarding'
      && auth.user?.account_type === 'customer'
      && auth.role === 'customer'
    ) {
      return { name: 'home' }
    }

    if (
      requiresCustomer
      && !(auth.user?.account_type === 'customer' && auth.role === 'customer')
    ) {
      return { name: 'login', query: { account: 'customer', redirect: to.fullPath } }
    }

    if (
      to.name === 'login'
      && auth.user?.account_type === 'customer'
      && auth.role === 'customer'
    ) {
      return { name: 'customer-profile-orders' }
    }

    return true
  }

  await Promise.all([tenantLoading, auth.loadCurrentUser()])

  if (!tenant.tenant) {
    auth.reset()
    return true
  }
  if (
    auth.role === 'customer'
    && to.matched.some((record) => record.name === 'account')
  ) {
    return {
      name: 'customer-tenant-profile-personal',
      params: { tenantSlug },
    }
  }
  if (to.name === 'login' && to.query.link === 'telegram' && !auth.isAuthenticated) {
    return {
      name: 'login',
      query: {
        tenant: tenantSlug,
        ...(typeof to.query.redirect === 'string' ? { redirect: to.query.redirect } : {}),
      },
    }
  }

  if (
    !auth.isAuthenticated
    && (requiresManager || requiresSpecialist || requiresCustomer || requiresAuthenticated || isUsernameSetup)
  ) {
    return {
      name: 'login',
      query: { tenant: tenantSlug, redirect: to.fullPath },
    }
  }

  if (auth.requiresUsername && !isUsernameSetup) {
    return {
      name: 'account-username',
      params: { tenantSlug },
      query: { redirect: to.fullPath },
    }
  }

  if (isUsernameSetup && !auth.requiresUsername) {
    return auth.role === 'staff'
      ? { name: 'specialist-calendar', params: { tenantSlug } }
      : { name: 'booking', params: { tenantSlug } }
  }

  if (!requiresManager && !requiresSpecialist && !requiresCustomer) return true
  if (requiresManager && !auth.canManageTenant) {
    return auth.role === 'staff'
      ? { name: 'specialist-calendar', params: { tenantSlug } }
      : { name: 'booking', params: { tenantSlug } }
  }
  if (requiresOwner && auth.role !== 'owner') {
    return { name: 'manage-dashboard', params: { tenantSlug } }
  }
  if (requiresSpecialist && auth.role !== 'staff') {
    return auth.canManageTenant
      ? { name: 'manage-dashboard', params: { tenantSlug } }
      : { name: 'booking', params: { tenantSlug } }
  }
  if (requiresCustomer && auth.role !== 'customer') {
    if (auth.role === 'staff') {
      return { name: 'specialist-calendar', params: { tenantSlug } }
    }

    return auth.canManageTenant
      ? { name: 'manage-dashboard', params: { tenantSlug } }
      : { name: 'booking', params: { tenantSlug } }
  }

  return true
})

router.afterEach((to, from, failure) => {
  if (failure) {
    cancelPageTransition()
    return
  }

  const fromTenantSlug = routeTenantContextSlug(from)
  const toTenantSlug = routeTenantContextSlug(to)
  if (Boolean(fromTenantSlug) !== Boolean(toTenantSlug)) {
    runPageEnterTransition()
  }
})
