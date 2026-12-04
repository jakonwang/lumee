<script setup lang="ts">
/** Custom CSS: monospace editor with line numbers; Tab inserts two spaces. The server sanitizes (and scopes section CSS). */
import { computed, ref } from 'vue'
import { t } from '@/i18n'

const value = defineModel<string>({ default: '' })
const props = defineProps<{ max?: number; scope?: 'section' | 'theme'; label?: string }>()

const area = ref<HTMLTextAreaElement>()
const gutter = ref<HTMLDivElement>()
const lines = computed(() => Math.max(1, (value.value ?? '').split('\n').length))

function onInput(e: Event) {
  value.value = (e.target as HTMLTextAreaElement).value
}
function onKeydown(e: KeyboardEvent) {
  if (e.key !== 'Tab' || e.shiftKey || e.ctrlKey || e.altKey || e.metaKey) return
  e.preventDefault()
  const el = e.target as HTMLTextAreaElement
  const { selectionStart: a, selectionEnd: b } = el
  const v = el.value
  el.value = v.slice(0, a) + '  ' + v.slice(b)
  el.selectionStart = el.selectionEnd = a + 2
  value.value = el.value
}
function syncScroll() {
  if (gutter.value && area.value) gutter.value.scrollTop = area.value.scrollTop
}
</script>

<template>
  <div class="css-input">
    <div class="ed">
      <div ref="gutter" class="gutter" aria-hidden="true"><div v-for="n in lines" :key="n">{{ n }}</div></div>
      <textarea
        ref="area" class="code" :value="value ?? ''" :maxlength="props.max" spellcheck="false" autocapitalize="off" autocomplete="off"
        wrap="off" :aria-label="label" rows="8" @input="onInput" @keydown="onKeydown" @scroll="syncScroll"
      />
    </div>
    <div class="foot">
      <span>{{ scope === 'section' ? t('只作用于这个模块：选择器会自动加上模块前缀，不会影响页面其他部分。') : t('作用于整个店铺。不安全的写法（如外部 @import、javascript:）保存时会被去掉。') }}</span>
      <span v-if="max" class="count">{{ (value ?? '').length }} / {{ max }}</span>
    </div>
  </div>
</template>

<style scoped>
.ed { display: flex; border: 1px solid var(--border); border-radius: 6px; overflow: hidden; background: var(--surface, #fff); }
.ed:focus-within { border-color: var(--brand-500, #12A06B); }
.gutter {
  flex: none; width: 34px; padding: 8px 6px 8px 0; text-align: right; overflow: hidden; background: #F6F8F7; color: var(--ink-muted);
  font: 12px/18px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; user-select: none; max-height: 260px;
}
.code {
  flex: 1; min-width: 0; min-height: 150px; max-height: 260px; resize: vertical; border: 0; outline: none; padding: 8px; tab-size: 2;
  font: 12px/18px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: var(--ink); background: transparent; white-space: pre; overflow: auto;
}
.foot { display: flex; justify-content: space-between; gap: 8px; margin-top: 4px; font-size: 11.5px; color: var(--ink-muted); line-height: 1.5; }
.count { flex: none; }
</style>
