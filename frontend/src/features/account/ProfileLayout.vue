<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { RouterLink, RouterView } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const route = useRoute()
const auth = useAuthStore()
const tenantSlug = computed(() =>
  typeof route.params.tenantSlug === 'string' ? route.params.tenantSlug : null,
)

function profileLocation(section: 'personal' | 'security' | 'orders' | 'preferences') {
  if (!tenantSlug.value) {
    return { name: `customer-profile-${section}` }
  }

  const routePrefix = auth.role === 'customer'
    ? 'customer-tenant-profile'
    : 'account-profile'

  return {
    name: `${routePrefix}-${section}`,
    params: { tenantSlug: tenantSlug.value },
  }
}
</script>

<template>
  <section class="profile-layout">
    <header class="profile-layout__heading">
      <h1>Профиль</h1>
      <p>
        {{
          auth.role === 'customer'
            ? 'Управляйте личными данными и записями.'
            : 'Управляйте личными данными и настройками входа.'
        }}
      </p>
    </header>

    <div class="profile-layout__content">
      <nav class="profile-layout__menu" aria-label="Меню профиля">
        <RouterLink :to="profileLocation('personal')">Личные данные</RouterLink>
        <RouterLink :to="profileLocation('security')">Логин и пароль</RouterLink>
        <RouterLink
          v-if="auth.role === 'customer'"
          :to="profileLocation('orders')"
        >
          Записи
        </RouterLink>
        <RouterLink :to="profileLocation('preferences')">Настройки интерфейса</RouterLink>
        <RouterLink
          v-if="tenantSlug"
          :to="{ name: 'notifications', params: { tenantSlug } }"
        >
          Уведомления
        </RouterLink>
      </nav>

      <div class="profile-layout__section">
        <RouterView />
      </div>
    </div>
  </section>
</template>

<style scoped>
.profile-layout {
  display: grid;
  gap: 1.25rem;
  margin: 0 auto;
  max-width: 76rem;
}

.profile-layout__heading h1 {
  color: var(--theme-text);
  font-size: clamp(1.7rem, 4vw, 2.4rem);
  font-family: var(--theme-heading-font);
  margin: 0;
}

.profile-layout__heading p {
  color: var(--theme-muted);
  margin: 0.35rem 0 0;
}

.profile-layout__content {
  align-items: start;
  display: grid;
  gap: 1.25rem;
  grid-template-columns: minmax(12rem, 15rem) minmax(0, 1fr);
}

.profile-layout__menu {
  background: var(--theme-surface);
  border: 1px solid var(--theme-border);
  border-radius: var(--theme-radius);
  box-shadow: var(--theme-shadow);
  display: grid;
  gap: 0.25rem;
  padding: 0.55rem;
  position: sticky;
  top: 1rem;
}

.profile-layout__menu a {
  border-radius: calc(var(--theme-radius) * 0.7);
  color: var(--theme-muted);
  font-weight: 650;
  padding: 0.75rem 0.85rem;
  text-decoration: none;
}

.profile-layout__menu a.router-link-active {
  background: var(--theme-surface-strong);
  color: var(--theme-primary);
}

.profile-layout__section {
  min-width: 0;
}

@media (max-width: 720px) {
  .profile-layout__content {
    grid-template-columns: minmax(0, 1fr);
  }

  .profile-layout__menu {
    grid-template-columns: repeat(auto-fit, minmax(8rem, 1fr));
    position: static;
  }

  .profile-layout__menu a {
    text-align: center;
  }
}
</style>
