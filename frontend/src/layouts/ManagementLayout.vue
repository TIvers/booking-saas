<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, RouterView, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useTenantStore } from '@/stores/tenant'
import { useOrganizationChatUnreadStore } from '@/stores/organizationChatUnread'
import { useUserNotificationsStore } from '@/stores/userNotifications'

const auth = useAuthStore()
const tenantStore = useTenantStore()
const organizationChatUnread = useOrganizationChatUnreadStore()
const userNotifications = useUserNotificationsStore()
const route = useRoute()
const demoPaymentsEnabled = computed(() => tenantStore.tenant?.demo_payments_enabled ?? false)
const combinedUnreadCount = computed(
  () => userNotifications.unreadCount + organizationChatUnread.unreadCount,
)
const isOrganizationPageEditor = computed(() => route.name === 'manage-organization-page')
</script>

<template>
  <section class="management" :class="{ 'management--organization-page': isOrganizationPageEditor }">
    <header class="management__heading">
      <div>
        <p class="eyebrow">УПРАВЛЕНИЕ ОРГАНИЗАЦИЕЙ</p>
        <h1>Управление заведением</h1>
      </div>
    </header>

    <nav class="management-nav" aria-label="Разделы управления заведением">
      <RouterLink :to="{ name: 'manage-dashboard', params: { tenantSlug: tenantStore.slug ?? '' } }">Обзор</RouterLink>
      <RouterLink :to="{ name: 'manage-calendar', params: { tenantSlug: tenantStore.slug ?? '' } }">Календарь</RouterLink>
      <RouterLink :to="{ name: 'manage-bookings', params: { tenantSlug: tenantStore.slug ?? '' } }">Записи</RouterLink>
      <RouterLink :to="{ name: 'manage-business-schedule', params: { tenantSlug: tenantStore.slug ?? '' } }">График заведения</RouterLink>
      <RouterLink :to="{ name: 'manage-schedule', params: { tenantSlug: tenantStore.slug ?? '' } }">Расписание</RouterLink>
      <RouterLink :to="{ name: 'manage-services', params: { tenantSlug: tenantStore.slug ?? '' } }">Услуги</RouterLink>
      <RouterLink :to="{ name: 'manage-resources', params: { tenantSlug: tenantStore.slug ?? '' } }">Ресурсы</RouterLink>
      <RouterLink :to="{ name: 'manage-staff', params: { tenantSlug: tenantStore.slug ?? '' } }">Команда</RouterLink>
      <RouterLink :to="{ name: 'manage-locations', params: { tenantSlug: tenantStore.slug ?? '' } }">Филиалы</RouterLink>
      <RouterLink :to="{ name: 'manage-client-chats', params: { tenantSlug: tenantStore.slug ?? '' } }">
        Чат с клиентом
        <span
          v-if="organizationChatUnread.unreadCount"
          class="management-nav__badge"
          :aria-label="`${organizationChatUnread.unreadCount} непрочитанных сообщений`"
        >
          {{ organizationChatUnread.unreadCount > 9 ? '9+' : organizationChatUnread.unreadCount }}
        </span>
      </RouterLink>
      <RouterLink :to="{ name: 'manage-notifications', params: { tenantSlug: tenantStore.slug ?? '' } }">
        Уведомления
        <span
          v-if="combinedUnreadCount"
          class="management-nav__badge"
          :aria-label="`${combinedUnreadCount} непрочитанных уведомлений и сообщений`"
        >
          {{ combinedUnreadCount > 9 ? '9+' : combinedUnreadCount }}
        </span>
      </RouterLink>
      <RouterLink
        v-if="auth.role === 'owner'"
        :to="{ name: 'manage-organization-page', params: { tenantSlug: tenantStore.slug ?? '' } }"
      >
        Страница организации
      </RouterLink>
      <RouterLink
        v-if="auth.role === 'owner'"
        :to="{ name: 'manage-booking-settings', params: { tenantSlug: tenantStore.slug ?? '' } }"
      >
        Правила записи
      </RouterLink>
      <RouterLink
        v-if="auth.role === 'owner'"
        :to="{ name: 'manage-organization-icon', params: { tenantSlug: tenantStore.slug ?? '' } }"
      >
        Брендинг и описание
      </RouterLink>
      <RouterLink
        v-if="auth.role === 'owner'"
        :to="{ name: 'manage-telegram', params: { tenantSlug: tenantStore.slug ?? '' } }"
      >
        Telegram
      </RouterLink>
      <RouterLink
        v-if="auth.role === 'owner'"
        :to="{ name: 'manage-payments', params: { tenantSlug: tenantStore.slug ?? '' } }"
      >
        Платежи
      </RouterLink>
    </nav>

    <p v-if="demoPaymentsEnabled" class="demo-payment-notice" role="note">
      Демо-оплата включена: отметка оплаты не означает реальное поступление денег.
    </p>

    <RouterView />
  </section>
</template>

<style scoped>
.management {
  display: grid;
  gap: 1.2rem;
  margin: 0 auto;
  max-width: 76rem;
}

.management__heading {
  align-items: flex-end;
  display: flex;
  justify-content: space-between;
}

.eyebrow {
  color: #678076;
  font-size: 0.7rem;
  font-weight: 800;
  letter-spacing: 0.15em;
  margin: 0 0 0.45rem;
}

h1 {
  color: #1b3026;
  font-size: clamp(1.7rem, 4vw, 2.25rem);
  letter-spacing: -0.04em;
  margin: 0;
}

.management-nav {
  border-bottom: 1px solid #dfe7df;
  display: flex;
  gap: 0.3rem;
  overflow-x: auto;
  padding-bottom: 0.55rem;
}

.management-nav a {
  border-radius: 0.65rem;
  color: #62736a;
  flex: 0 0 auto;
  font-size: 0.88rem;
  font-weight: 650;
  padding: 0.65rem 0.85rem;
  text-decoration: none;
}

.management-nav a:hover,
.management-nav a.router-link-exact-active {
  background: #e8eee9;
  color: #204c43;
}

.management-nav__badge {
  align-items: center;
  background: #c94b40;
  border-radius: 999px;
  color: #fff;
  display: inline-flex;
  font-size: 0.68rem;
  font-weight: 800;
  height: 1.15rem;
  justify-content: center;
  line-height: 1;
  min-width: 1.15rem;
  padding: 0 0.25rem;
}

.demo-payment-notice {
  background: #fff6df;
  border: 1px solid #efd28a;
  border-radius: 0.75rem;
  color: #70551b;
  margin: 0;
  padding: 0.8rem 1rem;
}

.management--organization-page {
  display: flex;
  flex-direction: column;
  gap: 1.2rem;
  height: auto;
  min-height: 100%;
}

.management--organization-page > :deep(.organization-editor) {
  flex: 0 0 auto;
  height: auto;
  min-height: 100%;
}
</style>
