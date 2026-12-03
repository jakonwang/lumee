<script setup lang="ts">
/**
 * Settings menu (src/navigation.ts), drawn by the layout on every settings page:
 * part "groups" = the groups as tabs in the top bar, part "pages" = the current group's pages as pills above the page.
 */
import { computed } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useAuth } from '@/stores/auth'
import { settingsGroups } from '@/navigation'
import { t } from '@/i18n'

defineProps<{ part: 'groups' | 'pages' }>()

const route = useRoute()
const router = useRouter()
const auth = useAuth()
const routePerm = new Map(router.getRoutes().map((r) => [String(r.name ?? ''), r.meta.perm as string | string[] | undefined]))
const allowed = (name: string) => router.hasRoute(name) && auth.can(routePerm.get(name))

const groups = computed(() => settingsGroups.map((g) => ({ ...g, pages: g.pages.filter((p) => allowed(p.name)) })).filter((g) => g.pages.length))
const current = computed(() => String(route.name ?? ''))
const group = computed(() => groups.value.find((g) => g.pages.some((p) => p.name === current.value)) ?? groups.value[0])
</script>

<template>
  <nav v-if="part === 'groups'" class="section-tabs" :aria-label="t('设置')">
    <RouterLink v-for="g in groups" :key="g.label" :to="{ name: g.pages[0]!.name }" class="tab" :class="{ on: g === group }">{{ g.label }}</RouterLink>
  </nav>
  <nav v-else-if="group && group.pages.length > 1" class="pages" :aria-label="group.label">
    <RouterLink v-for="p in group.pages" :key="p.name" :to="{ name: p.name }" class="pg" :class="{ on: p.name === current }"
      :aria-current="p.name === current ? 'page' : undefined">{{ p.label }}</RouterLink>
  </nav>
</template>

<style scoped>
/* Same look as SectionTabs: fills the 60px top bar, active tab underlined on its bottom edge */
.section-tabs { display: flex; align-self: stretch; gap: 2px; min-width: 0; overflow-x: auto; scrollbar-width: none; }
.tab { display: flex; align-items: center; padding: 0 12px; white-space: nowrap; font-size: 14px; color: var(--ink-muted); text-decoration: none; border-bottom: 2px solid transparent; border-top: 2px solid transparent; }
.tab:hover { color: var(--ink); }
.tab.on { color: var(--ink); font-weight: 600; border-bottom-color: var(--brand-600, #0E8A5F); }
.pages { display: flex; flex-wrap: wrap; gap: 6px; margin: -8px 0 16px; }
.pg { padding: 5px 12px; border-radius: 999px; font-size: 13px; color: #5C6963; text-decoration: none; background: transparent; border: 1px solid transparent; }
.pg:hover { background: #F1F4F2; color: var(--ink); }
.pg.on { background: #EAF1ED; color: var(--ink); font-weight: 500; border-color: #D6E5DC; }
</style>
