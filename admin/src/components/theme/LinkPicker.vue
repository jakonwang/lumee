<script setup lang="ts">
/**
 * A link field: type any address, or search the store's pages, products, collections, lines, blog and
 * landing pages (grouped by kind; ↑ ↓ Enter to pick, Esc to close).
 */
import { computed, onBeforeUnmount, ref } from 'vue'
import { NInput, NSpin } from 'naive-ui'
import { searchLinks, type LinkItem, type LinkKind } from '@/api/theme'
import { t } from '@/i18n'

const value = defineModel<string>({ default: '' })
defineProps<{ placeholder?: string }>()

const open = ref(false)
const loading = ref(false)
const items = ref<LinkItem[]>([])
const active = ref(-1)
const query = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
let seq = 0
let closeTimer: ReturnType<typeof setTimeout> | undefined

const KIND_LABEL: Record<LinkKind, string> = {
  static: t('常用页面'), product: t('商品'), collection: t('分类'), line: t('产品线'), page: t('页面'), blog: t('博客'), landing: t('活动页'),
}
const kindLabel = (k: string) => KIND_LABEL[k as LinkKind] ?? k

/** Results grouped by kind, keeping the server's order; each keeps its index in the flat list for keyboard moves */
const groups = computed(() => {
  const out: { kind: string; label: string; rows: { item: LinkItem; i: number }[] }[] = []
  items.value.forEach((item, i) => {
    let g = out.find((x) => x.kind === item.kind)
    if (!g) out.push((g = { kind: item.kind, label: kindLabel(item.kind), rows: [] }))
    g.rows.push({ item, i })
  })
  return out
})

async function run(q: string) {
  const mine = ++seq
  loading.value = true
  try {
    const rows = await searchLinks(q)
    if (mine !== seq) return
    items.value = rows.slice(0, 20)
    active.value = items.value.length ? 0 : -1
  } catch {
    if (mine === seq) items.value = []
  } finally {
    if (mine === seq) loading.value = false
  }
}
function search(q: string) {
  query.value = q
  clearTimeout(timer)
  timer = setTimeout(() => run(looksLikeUrl(q) ? '' : q), 250)
}
const looksLikeUrl = (q: string) => /^(\/|#|https?:|mailto:|tel:)/i.test(q.trim())

function onFocus() {
  clearTimeout(closeTimer)
  open.value = true
  if (!items.value.length) search(looksLikeUrl(value.value ?? '') ? '' : value.value ?? '')
}
function onBlur() {
  closeTimer = setTimeout(() => { open.value = false }, 150)
}
function onInput(v: string) {
  value.value = v
  open.value = true
  search(v)
}
function pick(item: LinkItem) {
  value.value = item.url
  open.value = false
}
function onKeydown(e: KeyboardEvent) {
  if (!open.value && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) { open.value = true; return }
  if (e.key === 'ArrowDown') { e.preventDefault(); if (items.value.length) active.value = (active.value + 1) % items.value.length }
  else if (e.key === 'ArrowUp') { e.preventDefault(); if (items.value.length) active.value = (active.value - 1 + items.value.length) % items.value.length }
  else if (e.key === 'Enter' && open.value && active.value >= 0 && items.value[active.value]) { e.preventDefault(); pick(items.value[active.value]!) }
  else if (e.key === 'Escape') open.value = false
}
onBeforeUnmount(() => { clearTimeout(timer); clearTimeout(closeTimer) })
const listId = `lp-${Math.random().toString(36).slice(2, 8)}`
</script>

<template>
  <div class="link-picker">
    <NInput
      :value="value ?? ''" clearable :placeholder="placeholder ?? t('/products/xxx、#shop 或 https://…')"
      :input-props="{ role: 'combobox', 'aria-expanded': open ? 'true' : 'false', 'aria-controls': listId, 'aria-autocomplete': 'list', autocomplete: 'off' }"
      @update:value="onInput" @focus="onFocus" @blur="onBlur" @keydown="onKeydown"
    />
    <div v-if="open" :id="listId" class="pop" role="listbox" :aria-label="t('搜索链接')" @mousedown.prevent>
      <div v-if="loading && !items.length" class="state"><NSpin :size="14" /></div>
      <div v-else-if="!items.length" class="state">{{ query ? t('没有匹配的页面，可以直接输入链接') : t('输入名称搜索商品、分类或页面') }}</div>
      <template v-for="g in groups" :key="g.kind">
        <div class="group">{{ g.label }}</div>
        <button v-for="r in g.rows" :key="r.i" type="button" role="option" class="opt" :class="{ on: r.i === active }" :aria-selected="r.i === active"
          @mouseenter="active = r.i" @click="pick(r.item)">
          <span class="o-title">{{ r.item.title }}</span>
          <span class="o-url">{{ r.item.url }}</span>
        </button>
      </template>
    </div>
  </div>
</template>

<style scoped>
.link-picker { position: relative; }
.pop {
  position: absolute; z-index: 20; top: calc(100% + 4px); left: 0; right: 0; max-height: 280px; overflow-y: auto;
  background: var(--surface, #fff); border: 1px solid var(--border); border-radius: 8px; box-shadow: 0 8px 24px rgba(28, 38, 33, .12); padding: 4px;
}
.state { padding: 10px; font-size: 12px; color: var(--ink-muted); display: flex; justify-content: center; }
.group { padding: 6px 8px 2px; font-size: 11px; color: var(--ink-muted); }
.opt { display: grid; width: 100%; text-align: start; gap: 1px; padding: 6px 8px; border: none; border-radius: 6px; background: none; cursor: pointer; font: inherit; color: var(--ink); }
.opt.on { background: var(--brand-50); }
.o-title { font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.o-url { font-size: 11px; color: var(--ink-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
