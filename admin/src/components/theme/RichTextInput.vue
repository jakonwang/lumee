<script setup lang="ts">
/**
 * Rich text: an editable box with a small toolbar (bold, italic, underline, link, lists, clear formatting).
 * Pasting keeps plain text only. The HTML sent is cleaned to the allowlist here; the server cleans it again.
 */
import { onMounted, ref, watch } from 'vue'
import { NButton, NIcon, NPopover, NTooltip } from 'naive-ui'
import { LinkOutline, ListOutline, ReorderFourOutline, BackspaceOutline } from '@vicons/ionicons5'
import LinkPicker from './LinkPicker.vue'
import { cleanRichText } from '@/api/theme'
import { t } from '@/i18n'

const value = defineModel<string>({ default: '' })
const props = defineProps<{ max?: number; label?: string }>()

const box = ref<HTMLDivElement>()
let lastEmitted = ''

function render(html: string) {
  if (box.value && box.value.innerHTML !== html) box.value.innerHTML = html
}
onMounted(() => { lastEmitted = cleanRichText(value.value ?? ''); render(lastEmitted) })
// Outside changes (undo, another market's value) replace the content; our own edits don't reset the caret
watch(value, (v) => { if ((v ?? '') !== lastEmitted) { lastEmitted = cleanRichText(v ?? ''); render(lastEmitted) } })

function emitNow() {
  if (!box.value) return
  const html = cleanRichText(box.value.innerHTML)
  lastEmitted = html
  value.value = html
}

let saved: Range | null = null
function saveSelection() {
  const sel = window.getSelection()
  saved = sel && sel.rangeCount && box.value?.contains(sel.anchorNode) ? sel.getRangeAt(0).cloneRange() : null
}
function restoreSelection() {
  box.value?.focus()
  if (!saved) return
  const sel = window.getSelection()
  sel?.removeAllRanges()
  sel?.addRange(saved)
}

function exec(cmd: string, arg?: string) {
  restoreSelection()
  document.execCommand(cmd, false, arg)
  saveSelection()
  emitNow()
}

function onPaste(e: ClipboardEvent) {
  e.preventDefault()
  const text = e.clipboardData?.getData('text/plain') ?? ''
  document.execCommand('insertText', false, text)
  emitNow()
}

// Links: the address comes from the link picker (search or type)
const linkOpen = ref(false)
const linkUrl = ref('')
const linkNewTab = ref(false)
function openLink(show: boolean) {
  if (show) {
    saveSelection()
    const a = saved?.startContainer ? (saved.startContainer.nodeType === 1 ? saved.startContainer as Element : saved.startContainer.parentElement)?.closest('a') : null
    linkUrl.value = a?.getAttribute('href') ?? ''
    linkNewTab.value = a?.getAttribute('target') === '_blank'
  }
  linkOpen.value = show
}
function applyLink() {
  const url = linkUrl.value.trim()
  linkOpen.value = false
  if (!url) { exec('unlink'); return }
  restoreSelection()
  const sel = window.getSelection()
  if (sel && sel.isCollapsed) {
    // Nothing selected: insert the address as the link text
    document.execCommand('insertHTML', false, `<a href="${url.replace(/"/g, '&quot;')}">${url.replace(/</g, '&lt;')}</a>`)
  } else {
    document.execCommand('createLink', false, url)
  }
  if (linkNewTab.value && box.value) {
    box.value.querySelectorAll(`a[href="${CSS.escape(url)}"]`).forEach((a) => a.setAttribute('target', '_blank'))
  }
  emitNow()
}

const tools = [
  { cmd: 'bold', label: t('粗体'), text: 'B', cls: 'b' },
  { cmd: 'italic', label: t('斜体'), text: 'I', cls: 'i' },
  { cmd: 'underline', label: t('下划线'), text: 'U', cls: 'u' },
]
</script>

<template>
  <div class="rte">
    <div class="toolbar" role="toolbar" :aria-label="t('文字格式')">
      <NTooltip v-for="tl in tools" :key="tl.cmd"><template #trigger>
        <button type="button" class="tb" :class="tl.cls" :aria-label="tl.label" @mousedown.prevent @click="exec(tl.cmd)">{{ tl.text }}</button>
      </template>{{ tl.label }}</NTooltip>
      <NPopover trigger="manual" :show="linkOpen" placement="bottom-start" :width="280" @clickoutside="linkOpen = false">
        <template #trigger>
          <button type="button" class="tb" :aria-label="t('链接')" :title="t('链接')" @mousedown.prevent @click="openLink(!linkOpen)"><NIcon size="15"><LinkOutline /></NIcon></button>
        </template>
        <div class="link-pop">
          <LinkPicker v-model="linkUrl" />
          <label class="nt"><input v-model="linkNewTab" type="checkbox" /> {{ t('在新窗口打开') }}</label>
          <div class="lp-actions">
            <NButton size="tiny" quaternary @click="linkUrl = ''; applyLink()">{{ t('移除链接') }}</NButton>
            <NButton size="tiny" type="primary" @click="applyLink">{{ t('确定') }}</NButton>
          </div>
        </div>
      </NPopover>
      <NTooltip><template #trigger>
        <button type="button" class="tb" :aria-label="t('项目列表')" @mousedown.prevent @click="exec('insertUnorderedList')"><NIcon size="15"><ListOutline /></NIcon></button>
      </template>{{ t('项目列表') }}</NTooltip>
      <NTooltip><template #trigger>
        <button type="button" class="tb" :aria-label="t('编号列表')" @mousedown.prevent @click="exec('insertOrderedList')"><NIcon size="15"><ReorderFourOutline /></NIcon></button>
      </template>{{ t('编号列表') }}</NTooltip>
      <NTooltip><template #trigger>
        <button type="button" class="tb" :aria-label="t('清除格式')" @mousedown.prevent @click="exec('removeFormat'); exec('unlink')"><NIcon size="15"><BackspaceOutline /></NIcon></button>
      </template>{{ t('清除格式') }}</NTooltip>
    </div>
    <div
      ref="box" class="box" contenteditable="true" role="textbox" aria-multiline="true" :aria-label="label"
      @input="emitNow" @paste="onPaste" @keyup="saveSelection" @mouseup="saveSelection" @blur="saveSelection"
    />
    <div v-if="props.max" class="count" :class="{ over: (value ?? '').length > props.max }">{{ (value ?? '').length }} / {{ props.max }}</div>
  </div>
</template>

<style scoped>
.rte { border: 1px solid var(--border); border-radius: 6px; background: var(--surface, #fff); }
.rte:focus-within { border-color: var(--brand-500, #12A06B); }
.toolbar { display: flex; flex-wrap: wrap; gap: 2px; padding: 4px; border-bottom: 1px solid var(--border); }
.tb { width: 28px; height: 26px; display: inline-flex; align-items: center; justify-content: center; border: none; border-radius: 5px; background: none; cursor: pointer; color: var(--ink); font: 600 13px/1 Georgia, serif; }
.tb:hover, .tb:focus-visible { background: var(--brand-50); color: var(--brand-700); outline: none; }
.tb.i { font-style: italic; }
.tb.u { text-decoration: underline; }
.box { min-height: 90px; max-height: 260px; overflow-y: auto; padding: 8px 10px; font-size: 13px; line-height: 1.6; outline: none; color: var(--ink); }
.box :deep(p) { margin: 0 0 6px; }
.box :deep(ul), .box :deep(ol) { margin: 0 0 6px; padding-inline-start: 20px; }
.box :deep(a) { color: var(--brand-700); text-decoration: underline; }
.count { text-align: right; font-size: 11px; color: var(--ink-muted); padding: 0 8px 4px; }
.count.over { color: var(--danger); }
.link-pop { display: grid; gap: 8px; }
.nt { font-size: 12px; color: var(--ink-muted); display: flex; align-items: center; gap: 6px; }
.lp-actions { display: flex; justify-content: flex-end; gap: 6px; }
</style>
