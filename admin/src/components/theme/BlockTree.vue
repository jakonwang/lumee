<script setup lang="ts">
/**
 * The blocks of one section or header / footer region, as child rows: drag (or Alt+↑/↓) to reorder,
 * hide, duplicate, delete, and add from the types the section allows. Limits show their reason.
 * Edits go straight into the list (the editor's undo history and autosave see them like any edit).
 */
import { computed, ref } from 'vue'
import { NDropdown, NIcon, NTooltip } from 'naive-ui'
import { AddOutline, CopyOutline, EyeOffOutline, EyeOutline, ReorderTwoOutline, TrashOutline } from '@vicons/ionicons5'
import type { Block } from '@/api/theme'
import { blockTitle, canAddBlock, canHideBlock, canRemoveBlock, duplicateBlock, moveBlock, newBlock, type BlockHost } from './blocks'
import { t } from '@/i18n'

const props = defineProps<{
  host: BlockHost
  blocks: Block[]
  /** The page structure follows the main site: blocks can be edited, not added / removed / moved */
  locked?: boolean
  selectedId?: string | null
  /** Names products / pictures used as block titles */
  lookup?: (field: string, value: unknown) => string | undefined
}>()
const emit = defineEmits<{ open: [blockId: string] }>()

const rows = computed(() => {
  const seen: Record<string, number> = {}
  return props.blocks.map((b) => {
    seen[b.type] = (seen[b.type] ?? 0) + 1
    const def = props.host.blocks?.[b.type]
    return {
      block: b,
      def,
      title: blockTitle(def, b, seen[b.type], props.lookup),
      remove: canRemoveBlock(props.host, props.blocks, b),
      hide: canHideBlock(props.host, b),
    }
  })
})

const addOptions = computed(() => Object.entries(props.host.blocks ?? {}).map(([type, def]) => {
  const c = canAddBlock(props.host, props.blocks, type)
  return { key: type, label: c.ok ? def.label : `${def.label}（${c.reason}）`, disabled: !c.ok }
}))
const anyAddable = computed(() => addOptions.value.some((o) => !o.disabled))
const addReason = computed(() => (anyAddable.value ? '' : addOptions.value.length === 1 ? canAddBlock(props.host, props.blocks, addOptions.value[0]!.key).reason : t('已达到数量上限')))

function add(type: string) {
  const def = props.host.blocks?.[type]
  if (!def || props.locked || !canAddBlock(props.host, props.blocks, type).ok) return
  const b = newBlock(def, type, props.blocks)
  props.blocks.push(b)
  emit('open', b.id)
}
function duplicate(i: number) {
  if (props.locked) return
  const r = duplicateBlock(props.host, props.blocks, i)
  if ('id' in r) emit('open', r.id)
}
function remove(i: number) {
  const b = props.blocks[i]
  if (!b || props.locked || !canRemoveBlock(props.host, props.blocks, b).ok) return
  props.blocks.splice(i, 1)
}
function toggle(b: Block) {
  if (!canHideBlock(props.host, b).ok) return
  b.enabled = !b.enabled
}

// Reorder: native drag (like the section list) and Alt+↑/↓ on a focused row
const dragIndex = ref<number | null>(null)
function onDragEnter(i: number) {
  const from = dragIndex.value
  if (from === null || from === i || props.locked) return
  moveBlock(props.blocks, from, i)
  dragIndex.value = i
}
const rowEls = ref<HTMLElement[]>([])
function onKey(e: KeyboardEvent, i: number) {
  if (e.target !== e.currentTarget) return
  if (e.key === 'Enter') { e.preventDefault(); emit('open', props.blocks[i]!.id); return }
  if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
    e.preventDefault()
    if (props.locked) return
    const j = i + (e.key === 'ArrowUp' ? -1 : 1)
    if (j < 0 || j >= props.blocks.length) return
    moveBlock(props.blocks, i, j)
    requestAnimationFrame(() => rowEls.value[j]?.focus())
  } else if (!e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
    e.preventDefault()
    rowEls.value[i + (e.key === 'ArrowUp' ? -1 : 1)]?.focus()
  }
}
</script>

<template>
  <div class="block-tree">
    <ul class="blocks" role="list">
      <li
        v-for="(r, i) in rows" :key="r.block.id"
        :ref="(el) => { if (el) rowEls[i] = el as HTMLElement }"
        class="blk" :class="{ off: !r.block.enabled, on: r.block.id === selectedId, dragging: dragIndex === i }"
        tabindex="0" :data-block="r.block.id" :aria-label="r.title"
        :draggable="!locked"
        @dragstart.stop="dragIndex = i" @dragenter.prevent.stop="onDragEnter(i)" @dragover.prevent @dragend.stop="dragIndex = null"
        @keydown="onKey($event, i)"
      >
        <NIcon v-if="!locked" class="grip" size="14"><ReorderTwoOutline /></NIcon>
        <button type="button" class="b-main" tabindex="-1" @click="emit('open', r.block.id)">{{ r.title }}</button>
        <NTooltip :disabled="r.hide.ok"><template #trigger>
          <span><button type="button" class="icon-btn" :disabled="!r.hide.ok" :aria-label="r.block.enabled ? t('隐藏') : t('显示')" @click="toggle(r.block)">
            <NIcon size="14"><EyeOutline v-if="r.block.enabled" /><EyeOffOutline v-else /></NIcon>
          </button></span>
        </template>{{ r.hide.reason }}</NTooltip>
        <template v-if="!locked">
          <button type="button" class="icon-btn" :aria-label="t('复制')" :title="t('复制')" @click="duplicate(i)">
            <NIcon size="13"><CopyOutline /></NIcon>
          </button>
          <NTooltip :disabled="r.remove.ok"><template #trigger>
            <span><button type="button" class="icon-btn del" :disabled="!r.remove.ok" :aria-label="t('删除')" @click="remove(i)">
              <NIcon size="13"><TrashOutline /></NIcon>
            </button></span>
          </template>{{ r.remove.reason }}</NTooltip>
        </template>
      </li>
    </ul>
    <template v-if="!locked && addOptions.length">
      <NTooltip :disabled="anyAddable"><template #trigger>
        <span class="add-wrap">
          <NDropdown v-if="addOptions.length > 1" trigger="click" :options="addOptions" :disabled="!anyAddable" @select="add">
            <button type="button" class="add" :disabled="!anyAddable"><NIcon size="13"><AddOutline /></NIcon>{{ t('添加子内容') }}</button>
          </NDropdown>
          <button v-else type="button" class="add" :disabled="!anyAddable" @click="add(addOptions[0]!.key)"><NIcon size="13"><AddOutline /></NIcon>{{ t('添加子内容') }}</button>
        </span>
      </template>{{ addReason }}</NTooltip>
    </template>
  </div>
</template>

<style scoped>
.block-tree { display: grid; gap: 4px; }
.blocks { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; }
.blk { display: flex; align-items: center; gap: 4px; padding: 3px 4px 3px 6px; border-radius: 7px; cursor: grab; }
.blk:hover { background: var(--brand-50); }
.blk:focus-visible { outline: 2px solid var(--brand-500, #12A06B); outline-offset: -2px; }
.blk.on { background: var(--brand-100); }
.blk.dragging { opacity: .4; }
.blk.off .b-main { color: var(--ink-muted); text-decoration: line-through; }
.grip { color: var(--ink-muted); flex: none; }
.b-main { flex: 1; min-width: 0; text-align: start; border: none; background: none; padding: 3px 2px; cursor: pointer; font: inherit; font-size: 13px; color: var(--ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.icon-btn { border: none; background: none; padding: 3px; cursor: pointer; color: var(--ink-muted); display: flex; border-radius: 5px; }
.icon-btn:hover:not(:disabled) { background: var(--brand-100); color: var(--brand-700); }
.icon-btn:disabled { opacity: .35; cursor: not-allowed; }
.blk .icon-btn { visibility: hidden; }
.blk:hover .icon-btn, .blk:focus-within .icon-btn, .blk.on .icon-btn, .blk.off .icon-btn { visibility: visible; }
.add-wrap { display: inline-flex; }
.add { display: inline-flex; align-items: center; gap: 4px; border: none; background: none; padding: 4px 6px; border-radius: 6px; cursor: pointer; font: inherit; font-size: 12.5px; color: var(--brand-700); }
.add:hover:not(:disabled) { background: var(--brand-50); }
.add:disabled { color: var(--ink-muted); cursor: not-allowed; }
</style>
