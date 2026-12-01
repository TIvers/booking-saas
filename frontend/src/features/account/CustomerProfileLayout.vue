<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { RouterLink, RouterView } from 'vue-router'

const route = useRoute()
const tenantSlug = computed(() =>
  typeof route.params.tenantSlug === 'string' ? route.params.tenantSlug : null,
)

function tenantProfileLocation(section: 'personal' | 'security' | 'orders') {
  if (!tenantSlug.value) {
    return { name: `customer-profile-${section}` }
  }

  return {
    name: `customer-tenant-profile-${section}`,
    params: { tenantSlug: tenantSlug.value },
  }
}
</script>

<template>
  <section class="customer-profile">
    <header class="customer-profile__heading">
      <h1>Профиль</h1>
      <p>Управляйте личными данными и записями.</p>
    </header>

    <div class="customer-profile__layout">
      <nav class="customer-profile__menu" aria-label="Меню профиля">
        <RouterLink :to="tenantProfileLocation('personal')">Личные данные</RouterLink>
        <RouterLink :to="tenantProfileLocation('security')">Логин и пароль</RouterLink>
        <RouterLink :to="tenantProfileLocation('orders')">Записи</RouterLink>
      </nav>

      <div class="customer-profile__content">
        <RouterView />
      </div>
    </div>
  </section>
</template>

<style scoped>
.customer-profile {
  display: grid;
  gap: 1.25rem;
  margin: 0 auto;
  max-width: 76rem;
}

.customer-profile__heading h1 {
  color: var(--theme-text);
  font-size: clamp(1.7rem, 4vw, 2.4rem);
  font-family: var(--theme-heading-font);
  margin: 0;
}

.customer-profile__heading p {
  color: var(--theme-muted);
  margin: 0.35rem 0 0;
}

.customer-profile__layout {
  align-items: start;
  display: grid;
  gap: 1.25rem;
  grid-template-columns: minmax(12rem, 15rem) minmax(0, 1fr);
}

.customer-profile__menu {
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

.customer-profile__menu a {
  border-radius: calc(var(--theme-radius) * 0.7);
  color: var(--theme-muted);
  font-weight: 650;
  padding: 0.75rem 0.85rem;
  text-decoration: none;
}

.customer-profile__menu a.router-link-active {
  background: var(--theme-surface-strong);
  color: var(--theme-primary);
}

.customer-profile__content {
  min-width: 0;
}

@media (max-width: 720px) {
  .customer-profile__layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .customer-profile__menu {
    grid-template-columns: repeat(auto-fit, minmax(8rem, 1fr));
    position: static;
  }

  .customer-profile__menu a {
    text-align: center;
  }
}
</style>
