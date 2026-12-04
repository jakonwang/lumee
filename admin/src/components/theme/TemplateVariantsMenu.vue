<script setup lang="ts">
/**
 * Alternate templates of the product / collection page (contract K3), next to the place selector:
 * 新建模板, 复制当前模板, and for a template 重命名 / 删除. The editor does the change and saves the draft.
 */
import { computed, h, ref } from 'vue'
import { NButton, NDropdown, NIcon, NInput, useDialog } from 'naive-ui'
import { LayersOutline } from '@vicons/ionicons5'
import { fetchTemplateVariants, type ThemePlace } from '@/api/theme'
import { MAX_VARIANTS, type VariantBase } from './templateVariants'
import { t } from '@/i18n'

const props = defineProps<{
  base: VariantBase
  /** The template being edited (null = the default template) */
  variant: ThemePlace['variant']
  /** How many templates this page already has */
  count: number
  /** The current template's name (for the copy's default name) */
  currentLabel: string
  busy?: boolean
}>()
const emit = defineEmits<{ create: [name: string]; duplicate: [name: string]; rename: [name: string]; delete: [] }>()
const dialog = useDialog()

const full = computed(() => props.count >= MAX_VARIANTS)
const options = computed(() => [
  { key: 'create', label: t('新建模板'), disabled: full.value },
  { key: 'duplicate', label: t('复制当前模板'), disabled: full.value },
  ...(props.variant ? [
    { type: 'divider', key: 'd' },
    { key: 'rename', label: t('重命名') },
    { key: 'delete', label: t('删除') },
  ] : []),
])

/** A name prompt; resolves with the trimmed name (empty names aren't accepted) */
function askName(title: string, initial: string, positive: string, done: (name: string) => void) {
  const name = ref(initial)
  dialog.create({
    title,
    content: () => h('div', { style: 'display: grid; gap: 8px' }, [
      h('p', { style: 'margin: 0; font-size: 13px; color: var(--ink-muted); line-height: 1.6' },
        props.base === 'product' ? t('给模板起个名字，例如「礼盒款」。商品可以在编辑页选择使用哪个模板。') : t('给模板起个名字，例如「节日专题」。分类可以在编辑页选择使用哪个模板。')),
      h(NInput, { value: name.value, maxlength: 60, autofocus: true, placeholder: t('模板名称'), 'onUpdate:value': (v: string) => { name.value = v } }),
    ]),
    positiveText: positive,
    negativeText: t('取消'),
    onPositiveClick: () => {
      const v = name.value.trim()
      if (!v) return false
      done(v)
    },
  })
}

async function confirmDelete() {
  const v = props.variant
  if (!v) return
  let count = 0
  try {
    const list = await fetchTemplateVariants()
    count = list[v.base]?.find((x) => x.suffix === v.suffix)?.count ?? 0
  } catch { /* the count is a courtesy; deleting still works */ }
  const users = count
    ? (v.base === 'product' ? t('有 {0} 个商品正在使用这个模板，删除后它们会改用默认模板。', [count]) : t('有 {0} 个分类正在使用这个模板，删除后它们会改用默认模板。', [count]))
    : (v.base === 'product' ? t('使用这个模板的商品会改用默认模板。') : t('使用这个模板的分类会改用默认模板。'))
  dialog.warning({
    title: t('删除模板「{0}」？', [v.name]),
    content: `${users} ${t('发布前可以通过「放弃修改」恢复。')}`,
    positiveText: t('删除'),
    negativeText: t('取消'),
    onPositiveClick: () => emit('delete'),
  })
}

function onSelect(key: string) {
  if (key === 'create') askName(t('新建模板'), '', t('创建'), (n) => emit('create', n))
  else if (key === 'duplicate') askName(t('复制当前模板'), t('{0} 副本', [props.currentLabel]), t('复制'), (n) => emit('duplicate', n))
  else if (key === 'rename' && props.variant) askName(t('重命名模板'), props.variant.name, t('保存'), (n) => emit('rename', n))
  else if (key === 'delete') confirmDelete()
}
</script>

<template>
  <NDropdown :options="options" trigger="click" @select="onSelect">
    <NButton size="small" quaternary :loading="busy" :aria-label="t('页面模板')" :title="t('页面模板')">
      <template #icon><NIcon><LayersOutline /></NIcon></template>
    </NButton>
  </NDropdown>
</template>
