<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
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
const managementNav = ref<HTMLElement | null>(null)
const openMenu = ref<string | null>(null)

interface ManagementLink {
  name: string
  label: string
}

interface ManagementGroup {
  id: string
  label: string
  links: ManagementLink[]
}

const managementGroups = computed<ManagementGroup[]>(() => {
  const groups: ManagementGroup[] = [
    {
      id: 'bookings',
      label: 'Записи',
      links: [
        { name: 'manage-calendar', label: 'Календарь' },
        { name: 'manage-bookings', label: 'Все записи' },
      ],
    },
    {
      id: 'schedule',
      label: 'Расписание',
      links: [
        { name: 'manage-business-schedule', label: 'Часы работы' },
        { name: 'manage-schedule', label: 'Расписание команды' },
      ],
    },
    {
      id: 'catalog',
      label: 'Каталог',
      links: [
        { name: 'manage-services', label: 'Услуги' },
        {
          name: 'manage-resources',
          label: tenantStore.tenant?.booking_template === 'restaurant' ? 'Столики' : 'Ресурсы',
        },
      ],
    },
    {
      id: 'organization',
      label: 'Организация',
      links: [
        { name: 'manage-staff', label: 'Команда' },
        { name: 'manage-locations', label: 'Филиалы' },
      ],
    },
    {
      id: 'communication',
      label: 'Общение',
      links: [
        { name: 'manage-client-chats', label: 'Чат с клиентом' },
        { name: 'manage-notifications', label: 'Уведомления' },
      ],
    },
  ]

  if (auth.role === 'owner') {
    groups.push({
      id: 'settings',
      label: 'Настройки',
      links: [
        { name: 'manage-booking-settings', label: 'Правила записи' },
        { name: 'manage-organization-page', label: 'Страница организации' },
        { name: 'manage-organization-icon', label: 'Брендинг и описание' },
        { name: 'manage-telegram', label: 'Telegram' },
        { name: 'manage-payments', label: 'Платежи' },
      ],
    })
  }

  return groups
})

const activeGroupId = computed(() =>
  managementGroups.value.find((group) => group.links.some((link) => link.name === route.name))?.id,
)

function toggleMenu(groupId: string): void {
  openMenu.value = openMenu.value === groupId ? null : groupId
}

function closeMenu(): void {
  openMenu.value = null
}

function handleDocumentPointerDown(event: PointerEvent): void {
  if (event.target instanceof Node && !managementNav.value?.contains(event.target)) {
    closeMenu()
  }
}

function handleDocumentKeyDown(event: KeyboardEvent): void {
  if (event.key === 'Escape') closeMenu()
}

watch(() => route.fullPath, closeMenu)

onMounted(() => {
  document.addEventListener('pointerdown', handleDocumentPointerDown)
  document.addEventListener('keydown', handleDocumentKeyDown)
})

onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', handleDocumentPointerDown)
  document.removeEventListener('keydown', handleDocumentKeyDown)
})
</script>

<template>
  <section class="management" :class="{ 'management--organization-page': isOrganizationPageEditor }">
    <header class="management__heading">
      <div>
        <p class="eyebrow">УПРАВЛЕНИЕ ОРГАНИЗАЦИЕЙ</p>
        <h1>Управление заведением</h1>
      </div>
    </header>

    <nav ref="managementNav" class="management-nav" aria-label="Разделы управления заведением">
      <RouterLink
        class="management-nav__overview"
        :to="{ name: 'manage-dashboard', params: { tenantSlug: tenantStore.slug ?? '' } }"
      >
        Обзор
      </RouterLink>
      <div v-for="group in managementGroups" :key="group.id" class="management-nav__group">
        <button
          :id="`management-nav-toggle-${group.id}`"
          class="management-nav__toggle"
          :class="{ 'management-nav__toggle--active': activeGroupId === group.id }"
          type="button"
          :aria-expanded="openMenu === group.id"
          :aria-controls="`management-nav-menu-${group.id}`"
          @click="toggleMenu(group.id)"
        >
          {{ group.label }}
          <span
            v-if="group.id === 'communication' && combinedUnreadCount"
            class="management-nav__badge"
            :aria-label="`${combinedUnreadCount} непрочитанных уведомлений и сообщений`"
          >
            {{ combinedUnreadCount > 9 ? '9+' : combinedUnreadCount }}
          </span>
          <span class="management-nav__chevron" aria-hidden="true"></span>
        </button>
        <div
          :id="`management-nav-menu-${group.id}`"
          class="management-nav__menu"
          :aria-labelledby="`management-nav-toggle-${group.id}`"
          v-show="openMenu === group.id"
        >
          <RouterLink
            v-for="link in group.links"
            :key="link.name"
            :to="{ name: link.name, params: { tenantSlug: tenantStore.slug ?? '' } }"
            @click="closeMenu"
          >
            {{ link.label }}
            <span
              v-if="link.name === 'manage-client-chats' && organizationChatUnread.unreadCount"
              class="management-nav__badge"
              :aria-label="`${organizationChatUnread.unreadCount} непрочитанных сообщений`"
            >
              {{ organizationChatUnread.unreadCount > 9 ? '9+' : organizationChatUnread.unreadCount }}
            </span>
            <span
              v-if="link.name === 'manage-notifications' && combinedUnreadCount"
              class="management-nav__badge"
              :aria-label="`${combinedUnreadCount} непрочитанных уведомлений и сообщений`"
            >
              {{ combinedUnreadCount > 9 ? '9+' : combinedUnreadCount }}
            </span>
          </RouterLink>
        </div>
      </div>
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
  align-items: flex-start;
  border-bottom: 1px solid #dfe7df;
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem;
  padding-bottom: 0.65rem;
  position: relative;
  z-index: 30;
}

.management-nav__overview,
.management-nav__toggle {
  align-items: center;
  border-radius: 0.65rem;
  display: inline-flex;
  gap: 0.45rem;
  color: #62736a;
  font-size: 0.88rem;
  font-weight: 650;
  padding: 0.65rem 0.85rem;
  text-decoration: none;
}

.management-nav__toggle {
  background: transparent;
  border: 0;
  cursor: pointer;
  font-family: inherit;
}

.management-nav__overview:hover,
.management-nav__overview.router-link-exact-active,
.management-nav__toggle:hover,
.management-nav__toggle--active,
.management-nav__toggle[aria-expanded='true'] {
  background: #e8eee9;
  color: #204c43;
}

.management-nav__overview:focus-visible,
.management-nav__toggle:focus-visible,
.management-nav__menu a:focus-visible {
  outline: 2px solid #34796c;
  outline-offset: 2px;
}

.management-nav__group {
  position: relative;
}

.management-nav__chevron {
  border-bottom: 1.5px solid currentColor;
  border-right: 1.5px solid currentColor;
  height: 0.38rem;
  transform: rotate(45deg) translateY(-0.1rem);
  transition: transform 120ms ease;
  width: 0.38rem;
}

.management-nav__toggle[aria-expanded='true'] .management-nav__chevron {
  transform: rotate(225deg) translate(-0.1rem, -0.05rem);
}

.management-nav__menu {
  background: #fff;
  border: 1px solid #dfe7df;
  border-radius: 0.75rem;
  box-shadow: 0 0.6rem 1.5rem rgb(27 48 38 / 12%);
  left: 0;
  min-width: 13rem;
  padding: 0.35rem;
  position: absolute;
  top: calc(100% + 0.3rem);
  z-index: 20;
}

.management-nav__group:last-child .management-nav__menu {
  left: auto;
  right: 0;
}

.management-nav__menu a {
  align-items: center;
  border-radius: 0.5rem;
  color: #52635a;
  display: flex;
  font-size: 0.88rem;
  font-weight: 600;
  justify-content: space-between;
  padding: 0.65rem 0.75rem;
  text-decoration: none;
  white-space: nowrap;
}

.management-nav__menu a:hover,
.management-nav__menu a.router-link-exact-active {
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

@media (max-width: 48rem) {
  .management-nav {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .management-nav__overview {
    grid-column: 1 / -1;
  }

  .management-nav__group {
    min-width: 0;
    position: static;
  }

  .management-nav__toggle {
    justify-content: space-between;
    width: 100%;
  }

  .management-nav__menu,
  .management-nav__group:last-child .management-nav__menu {
    box-shadow: none;
    left: auto;
    margin-top: 0.25rem;
    min-width: 0;
    position: static;
    right: auto;
    width: 100%;
  }
}

@media (max-width: 30rem) {
  .management-nav {
    grid-template-columns: minmax(0, 1fr);
  }

  .management-nav__overview {
    grid-column: auto;
  }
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
