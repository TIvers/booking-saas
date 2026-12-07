<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import type { DirectoryTagCategory, MarketplaceOrganization } from '@/api/types'

const props = defineProps<{
  organization: MarketplaceOrganization
  tagOptions: Record<string, DirectoryTagCategory>
}>()

const tags = computed(() => Object.entries(props.organization.directory_tags ?? {})
  .flatMap(([categoryKey, values]) => values.map((value) => {
    const label = props.tagOptions[categoryKey]?.options[value]
    return label ? { key: `${categoryKey}-${value}`, label } : null
  }))
  .filter((tag): tag is { key: string; label: string } => tag !== null))

function stars(rating: number | null): string {
  const filled = Math.round(rating ?? 0)
  return `${'★'.repeat(filled)}${'☆'.repeat(5 - filled)}`
}

function reviewCountLabel(count: number): string {
  const remainder = count % 100
  if (remainder >= 11 && remainder <= 14) return `${count} отзывов`
  if (count % 10 === 1) return `${count} отзыв`
  if (count % 10 >= 2 && count % 10 <= 4) return `${count} отзыва`
  return `${count} отзывов`
}
</script>

<template>
  <article class="organization-card">
    <RouterLink
      class="organization-card__main"
      :to="{ name: 'organization-home', params: { tenantSlug: organization.slug } }"
    >
      <span class="organization-card__icon" aria-hidden="true">
        <img v-if="organization.icon_url" :src="organization.icon_url" alt="">
        <span v-else>{{ organization.name.charAt(0).toLocaleUpperCase('ru-RU') }}</span>
      </span>
      <span class="organization-card__copy">
        <strong>{{ organization.name }}</strong>
        <span>{{ organization.description || 'Услуги и онлайн-запись' }}</span>
      </span>
    </RouterLink>

    <div v-if="tags.length" class="organization-card__tags" aria-label="Категории услуг">
      <span v-for="tag in tags" :key="tag.key">{{ tag.label }}</span>
    </div>

    <div class="organization-card__rating">
      <span class="organization-card__stars" :aria-label="`Рейтинг ${organization.rating ?? 'пока не оценён'} из 5`">
        {{ stars(organization.rating) }}
      </span>
      <strong>{{ organization.rating ?? '—' }}</strong>
      <RouterLink
        class="organization-card__reviews"
        :to="{ name: 'organization-reviews', params: { tenantSlug: organization.slug } }"
      >
        {{ reviewCountLabel(organization.reviews_count) }}
      </RouterLink>
    </div>

    <RouterLink
      class="organization-card__action"
      :to="{ name: 'booking', params: { tenantSlug: organization.slug } }"
    >
      Записаться <span aria-hidden="true">→</span>
    </RouterLink>
  </article>
</template>

<style scoped>
.organization-card { background: var(--theme-surface); border: 1px solid var(--theme-border); border-radius: var(--theme-radius); box-shadow: var(--theme-shadow); display: grid; gap: .9rem; padding: 1rem; }
.organization-card__main { align-items: center; color: inherit; display: flex; gap: .85rem; min-width: 0; text-decoration: none; }
.organization-card__icon { align-items: center; background: var(--theme-surface-strong); border: 1px solid var(--theme-border); border-radius: .8rem; color: var(--theme-primary); display: inline-flex; flex: 0 0 4.25rem; font-size: 1.5rem; font-weight: 800; height: 4.25rem; justify-content: center; overflow: hidden; }
.organization-card__icon img { height: 100%; object-fit: cover; width: 100%; }
.organization-card__copy { display: grid; gap: .25rem; min-width: 0; }
.organization-card__copy strong { color: var(--theme-text); font-size: 1.1rem; }
.organization-card__copy > span { color: var(--theme-muted); font-size: .88rem; line-height: 1.4; }
.organization-card__tags,.organization-card__rating { align-items: center; display: flex; flex-wrap: wrap; gap: .4rem; }
.organization-card__tags span { background: var(--theme-surface-strong); border-radius: 999px; color: var(--theme-muted); font-size: .72rem; padding: .25rem .55rem; }
.organization-card__rating { gap: .45rem; }
.organization-card__stars { color: #c88716; letter-spacing: .07em; white-space: nowrap; }
.organization-card__rating strong { color: var(--theme-text); }
.organization-card__reviews { color: var(--theme-primary); font-size: .85rem; text-decoration: underline; text-underline-offset: .15em; }
.organization-card__action { border-top: 1px solid var(--theme-border); color: var(--theme-primary); display: flex; font-size: .88rem; font-weight: 750; justify-content: space-between; padding-top: .75rem; text-decoration: none; }
</style>
