<script setup lang="ts">
/**
 * 「已收藏」 in the add-section panel: sections saved to the store library (contract K4). Those that can go on
 * the page being designed can be inserted; the others are greyed out with the reason. Rename and delete here.
 */
import { computed, h, onMounted, ref } from 'vue'
import { NButton, NEmpty, NIcon, NInput, NSpin, NTooltip, useDialog, useMessage } from 'naive-ui'
import { CreateOutline, TrashOutline } from '@vicons/ionicons5'
import { errorMessage } from '@/api/http'
import { deleteSavedSection, listSavedSections, renameSavedSection, type SavedSection, type ThemeSchema } from '@/api/theme'
import { t } from '@/i18n'

const props = defineProps<{
  schema: ThemeSchema | null
  /** home | product | collection | cart | page */
  placeKind: string
  /** Why a section of this type can't be added right now ('' = it can): page full, over its limit */
  addReason?: (type: string) => string
}>()
const emit = defineEmits<{ pick: [saved: SavedSection] }>()
const message = useMessage()
const dialog = useDialog()

const items = ref<SavedSection[]>([])
const loading = ref(true)
async function load() {
  loading.value = true
  try {
    items.value = await listSavedSections()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(load)
defineExpose({ reload: load })

/** Why a saved section can't be inserted here ('' = it can) */
function reason(s: SavedSection): string {
  const def = props.schema?.sections?.[s.type]
  if (!def) return t('当前主题没有这个模块')
  if (!def.on?.includes(props.placeKind)) return t('当前页面不能使用这个模块')
  return props.addReason?.(s.type) ?? ''
}
const shown = computed(() => {
  const list = items.value.map((s) => ({ s, reason: reason(s), label: props.schema?.sections?.[s.type]?.label ?? s.type }))
  return [...list.filter((x) => !x.reason), ...list.filter((x) => x.reason)]
})

function rename(s: SavedSection) {
  const name = ref(s.name)
  dialog.create({
    title: t('重命名收藏的模块'),
    content: () => h(NInput, { value: name.value, maxlength: 80, autofocus: true, 'onUpdate:value': (v: string) => { name.value = v } }),
    positiveText: t('保存'),
    negativeText: t('取消'),
    onPositiveClick: async () => {
      const v = name.value.trim()
      if (!v) return false
      try {
        const updated = await renameSavedSection(s.id, v)
        items.value = items.value.map((x) => (x.id === s.id ? { ...x, ...updated } : x))
      } catch (e) {
        message.error(errorMessage(e))
        return false
      }
    },
  })
}

function remove(s: SavedSection) {
  dialog.warning({
    title: t('删除收藏的模块「{0}」？', [s.name]),
    content: t('只会从收藏里删除，已经放在页面上的模块不受影响。'),
    positiveText: t('删除'),
    negativeText: t('取消'),
    onPositiveClick: async () => {
      try {
        await deleteSavedSection(s.id)
        items.value = items.value.filter((x) => x.id !== s.id)
      } catch (e) {
        message.error(errorMessage(e))
      }
    },
  })
}
</script>

<template>
  <div class="saved">
    <div v-if="loading" class="center"><NSpin size="small" /></div>
    <NEmpty v-else-if="!items.length" :description="t('还没有收藏的模块。在模块设置里点「收藏模块」，就可以在其他页面重复使用。')" style="padding: 48px 20px" />
    <ul v-else class="list">
      <li v-for="x in shown" :key="x.s.id" class="item" :class="{ off: !!x.reason }">
        <NTooltip :disabled="!x.reason">
          <template #trigger>
            <div class="trig"><button type="button" class="main" :disabled="!!x.reason" :aria-disabled="!!x.reason" @click="emit('pick', x.s)">
              <span class="name">{{ x.s.name }}</span>
              <span class="sub">{{ x.label }}<template v-if="x.s.section.blocks?.length"> · {{ t('{0} 个子内容', [x.s.section.blocks.length]) }}</template></span>
              <span v-if="x.reason" class="reason">{{ x.reason }}</span>
            </button></div>
          </template>
          {{ x.reason }}
        </NTooltip>
        <NButton text size="small" :aria-label="t('重命名')" :title="t('重命名')" @click="rename(x.s)">
          <template #icon><NIcon><CreateOutline /></NIcon></template>
        </NButton>
        <NButton text size="small" :aria-label="t('删除')" :title="t('删除')" @click="remove(x.s)">
          <template #icon><NIcon><TrashOutline /></NIcon></template>
        </NButton>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.saved { padding: 12px 20px 24px; }
.center { display: flex; justify-content: center; padding: 48px 0; }
.list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
.item { display: flex; align-items: center; gap: 8px; padding: 8px 10px; border-radius: 10px; border: 1px solid var(--border); background: var(--surface); }
.item:hover:not(.off) { border-color: var(--brand-500, #12A06B); }
.item.off { opacity: .6; }
.trig { flex: 1; min-width: 0; display: flex; }
.main { flex: 1; min-width: 0; display: grid; gap: 2px; text-align: start; border: none; background: none; padding: 0; font: inherit; color: var(--ink); cursor: pointer; }
.main:disabled { cursor: not-allowed; }
.name { font-size: 13.5px; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sub { font-size: 12px; color: var(--ink-muted); }
.reason { font-size: 12px; color: var(--ink-muted); font-style: italic; }
</style>
