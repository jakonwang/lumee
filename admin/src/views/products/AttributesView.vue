<script setup lang="ts">
/**
 * Spec attribute library (规格参数库): the specs products can have (name, group, unit, type), store-wide or as the
 * spec template of a product line. Filterable ones become storefront filters, comparable ones rows on /compare.
 */
import { computed, h, onMounted, reactive, ref } from 'vue'
import {
  NButton, NCard, NDataTable, NDrawer, NDrawerContent, NInput, NSelect, NSwitch, NDynamicTags, NPopconfirm, NTag, NIcon,
  useMessage, type DataTableColumns,
} from 'naive-ui'
import { ArrowUpOutline, ArrowDownOutline } from '@vicons/ionicons5'
import { errorMessage } from '@/api/http'
import EmptyState from '@/components/EmptyState.vue'
import {
  deleteAttribute, listAttributes, reorderAttributes, saveAttribute, type AttributeInput,
} from '@/api/productAttributes'
import type { AttributeType, ProductAttribute } from '@/api/products'
import { listProductLines, lineOptions, type ProductLineSummary } from '@/api/productLines'
import { t } from '@/i18n'

const message = useMessage()
const loading = ref(true)
const rows = ref<ProductAttribute[]>([])
const lines = ref<ProductLineSummary[]>([])
const lineFilter = ref<number | 'all' | 'none'>('all')

const typeLabels: Record<AttributeType, string> = { text: t('文字'), number: t('数字'), bool: t('是 / 否'), select: t('选项') }
const typeOptions = (Object.keys(typeLabels) as AttributeType[]).map((k) => ({ value: k, label: typeLabels[k] }))
const lineTitle = (id: number | null) => (id ? lines.value.find((l) => l.id === id)?.title ?? '—' : t('全部商品'))

const shown = computed(() => rows.value.filter((r) => lineFilter.value === 'all' || (lineFilter.value === 'none' ? !r.product_line_id : r.product_line_id === lineFilter.value)))
const filterOptions = computed(() => [
  { value: 'all', label: t('全部参数') }, { value: 'none', label: t('通用（所有商品）') },
  ...lineOptions(lines.value).map((o) => ({ value: o.value, label: o.label })),
])

const columns = computed<DataTableColumns<ProductAttribute>>(() => [
  {
    title: t('参数'), key: 'name', minWidth: 220,
    render: (r) => h('div', [
      h('div', { class: 'aname' }, [r.name, r.unit ? h('span', { class: 'unit' }, r.unit) : null]),
      h('div', { class: 'asub' }, r.group || t('未分组')),
    ]),
  },
  {
    title: t('类型'), key: 'type', width: 160,
    render: (r) => h('div', [typeLabels[r.type], r.type === 'select' && r.options.length ? h('div', { class: 'asub' }, r.options.slice(0, 4).join(' / ') + (r.options.length > 4 ? ' …' : '')) : null]),
  },
  { title: t('适用'), key: 'product_line_id', width: 150, render: (r) => lineTitle(r.product_line_id) },
  {
    title: t('用于'), key: 'flags', width: 170,
    render: (r) => h('div', { class: 'flags' }, [
      r.filterable ? h(NTag, { size: 'small', bordered: false, type: 'success' }, { default: () => t('筛选') }) : null,
      r.comparable ? h(NTag, { size: 'small', bordered: false }, { default: () => t('对比') }) : null,
    ]),
  },
  { title: t('已填商品'), key: 'products_count', width: 100 },
  {
    title: '', key: 'move', width: 90,
    render: (r) => h('div', { class: 'move', onClick: (e: MouseEvent) => e.stopPropagation() }, [
      h(NButton, { size: 'tiny', quaternary: true, disabled: r === shown.value[0], 'aria-label': t('上移'), onClick: () => move(r, -1) }, { icon: () => h(NIcon, null, { default: () => h(ArrowUpOutline) }) }),
      h(NButton, { size: 'tiny', quaternary: true, disabled: r === shown.value[shown.value.length - 1], 'aria-label': t('下移'), onClick: () => move(r, 1) }, { icon: () => h(NIcon, null, { default: () => h(ArrowDownOutline) }) }),
    ]),
  },
])

async function load() {
  loading.value = true
  try {
    rows.value = (await listAttributes()).data
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(() => {
  load()
  listProductLines(true).then((l) => { lines.value = l }).catch(() => {})
})

async function move(r: ProductAttribute, dir: -1 | 1) {
  const list = [...rows.value]
  const visible = shown.value
  const other = visible[visible.indexOf(r) + dir]
  if (!other) return
  const a = list.indexOf(r)
  const b = list.indexOf(other)
  list[a] = other
  list[b] = r
  rows.value = list
  try {
    await reorderAttributes(list.map((x) => x.id))
  } catch (e) {
    message.error(errorMessage(e))
    load()
  }
}

// ── Drawer editor ──
const open = ref(false)
const editing = ref<number | null>(null)
const saving = ref(false)
const blank = (): Required<Pick<AttributeInput, 'name' | 'group' | 'unit' | 'type' | 'options' | 'filterable' | 'comparable' | 'product_line_id'>> => ({
  name: '', group: '', unit: '', type: 'text', options: [], filterable: false, comparable: true, product_line_id: null,
})
const form = reactive(blank())
const groupSuggestions = computed(() => [...new Set(rows.value.map((r) => r.group).filter(Boolean) as string[])].map((g) => ({ value: g, label: g })))

function create() {
  editing.value = null
  Object.assign(form, blank(), { product_line_id: typeof lineFilter.value === 'number' ? lineFilter.value : null })
  open.value = true
}
function edit(r: ProductAttribute) {
  editing.value = r.id
  Object.assign(form, { name: r.name, group: r.group ?? '', unit: r.unit ?? '', type: r.type, options: [...r.options],
    filterable: r.filterable, comparable: r.comparable, product_line_id: r.product_line_id })
  open.value = true
}
async function save() {
  if (!form.name?.trim()) {
    message.error(t('请填写参数名称'))
    return
  }
  saving.value = true
  try {
    await saveAttribute(editing.value, { ...form, options: form.type === 'select' ? form.options : [], unit: form.type === 'bool' ? null : form.unit })
    message.success(t('已保存'))
    open.value = false
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}
async function remove() {
  if (!editing.value) return
  try {
    await deleteAttribute(editing.value)
    message.success(t('已删除'))
    open.value = false
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  }
}

// One click: common spec templates to start from
const presets: { label: string; items: AttributeInput[] }[] = [
  { label: t('珠宝饰品'), items: [
    { name: 'Metal', group: 'Material', type: 'select', options: ['925 Sterling Silver', '18K Gold Plated', 'Stainless Steel', 'Brass'], filterable: true },
    { name: 'Stone', group: 'Material', type: 'text', filterable: true },
    { name: 'Chain length', group: 'Dimensions', type: 'number', unit: 'cm', filterable: true },
    { name: 'Weight', group: 'Dimensions', type: 'number', unit: 'g' },
    { name: 'Hypoallergenic', group: 'Features', type: 'bool', filterable: true },
  ] },
  { label: t('电子产品'), items: [
    { name: 'Battery capacity', group: 'Power', type: 'number', unit: 'mAh', filterable: true },
    { name: 'Input', group: 'Power', type: 'text' },
    { name: 'Connectivity', group: 'Connectivity', type: 'select', options: ['Bluetooth 5.3', 'Wi-Fi', 'USB-C', 'Lightning'], filterable: true },
    { name: 'Water resistance', group: 'Features', type: 'select', options: ['None', 'IPX4', 'IPX5', 'IPX7', 'IP68'], filterable: true },
    { name: 'Dimensions', group: 'Dimensions', type: 'text', unit: 'mm' },
    { name: 'Weight', group: 'Dimensions', type: 'number', unit: 'g' },
  ] },
  { label: t('服装纺织'), items: [
    { name: 'Fabric', group: 'Material', type: 'text', filterable: true },
    { name: 'Fit', group: 'Fit', type: 'select', options: ['Slim', 'Regular', 'Relaxed', 'Oversized'], filterable: true },
    { name: 'Fabric weight', group: 'Material', type: 'number', unit: 'g/m²' },
    { name: 'Machine washable', group: 'Care', type: 'bool' },
  ] },
]
const presetBusy = ref(false)
async function applyPreset(p: { items: AttributeInput[] }) {
  presetBusy.value = true
  const lineId = typeof lineFilter.value === 'number' ? lineFilter.value : null
  try {
    const have = new Set(rows.value.filter((r) => r.product_line_id === lineId).map((r) => r.name.toLowerCase()))
    for (const item of p.items.filter((i) => !have.has(String(i.name).toLowerCase()))) {
      await saveAttribute(null, { comparable: true, filterable: false, ...item, product_line_id: lineId })
    }
    message.success(t('已添加参数模板'))
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    presetBusy.value = false
  }
}
</script>

<template>
  <div>
    <div class="head">
      <div>
        <div class="eyebrow">Catalog</div>
        <h1 class="page-title">{{ t('规格参数库') }}</h1>
        <p class="page-sub">{{ t('统一定义商品的规格参数：商品页显示成参数表，可以做成店铺筛选，也会出现在商品对比和 Google 结构化数据里') }}</p>
      </div>
      <NButton type="primary" @click="create">{{ t('新建参数') }}</NButton>
    </div>

    <div class="bar">
      <NSelect v-model:value="lineFilter" :options="filterOptions" style="width: 260px" />
      <span class="muted">{{ t('按产品线建模板：这个产品线的商品编辑页会自动列出这些参数') }}</span>
    </div>

    <NCard content-style="padding: 0">
      <NDataTable
        :columns="columns" :data="shown" :loading="loading" :bordered="false" :row-key="(r: ProductAttribute) => r.id" :scroll-x="820"
        :row-props="(r: ProductAttribute) => ({ style: 'cursor:pointer', onClick: () => edit(r) })"
      >
        <template #empty>
          <EmptyState :title="t('建立第一组规格参数')" :text="t('先选一个常用模板，之后可以随时修改。专业的参数表能让跨境买家和批发客户更快下单。')">
            <div class="presets">
              <NButton v-for="p in presets" :key="p.label" :loading="presetBusy" @click="applyPreset(p)">{{ p.label }}</NButton>
            </div>
          </EmptyState>
        </template>
      </NDataTable>
    </NCard>
    <div v-if="rows.length" class="presets below">
      <span class="muted">{{ t('添加常用模板：') }}</span>
      <NButton v-for="p in presets" :key="p.label" size="small" quaternary :loading="presetBusy" @click="applyPreset(p)">{{ p.label }}</NButton>
    </div>

    <NDrawer v-model:show="open" :width="480" placement="right">
      <NDrawerContent :title="editing ? t('编辑参数') : t('新建参数')" closable>
        <div class="form">
          <section>
            <label class="lbl">{{ t('名称') }}</label>
            <NInput v-model:value="form.name" maxlength="80" :placeholder="t('例如 Material、Chain length（用店铺默认语言）')" />
          </section>
          <section class="row2">
            <div>
              <label class="lbl">{{ t('分组') }}</label>
              <NSelect v-model:value="form.group" :options="groupSuggestions" filterable tag clearable :placeholder="t('例如 Dimensions')" />
            </div>
            <div>
              <label class="lbl">{{ t('类型') }}</label>
              <NSelect v-model:value="form.type" :options="typeOptions" />
            </div>
          </section>
          <section v-if="form.type !== 'bool'">
            <label class="lbl">{{ t('单位（可选）') }}</label>
            <NInput v-model:value="form.unit" maxlength="20" :placeholder="t('例如 cm、g、mAh')" style="max-width: 200px" />
          </section>
          <section v-if="form.type === 'select'">
            <label class="lbl">{{ t('选项') }}</label>
            <NDynamicTags v-model:value="form.options" :max="50" />
            <p class="hint">{{ t('输入后按回车。商品只能从这些选项里选，筛选也按这些选项显示。') }}</p>
          </section>
          <section>
            <label class="lbl">{{ t('适用的产品线') }}</label>
            <NSelect v-model:value="form.product_line_id" :options="lineOptions(lines)" clearable :placeholder="t('全部商品')" />
            <p class="hint">{{ t('选了产品线，它就是这个产品线（和下面系列）的规格模板') }}</p>
          </section>
          <section class="switch">
            <NSwitch v-model:value="form.filterable" />
            <div><strong>{{ t('作为店铺筛选') }}</strong><p class="hint">{{ t('分类页和产品线页的筛选里出现这个参数；数字参数显示为范围') }}</p></div>
          </section>
          <section class="switch">
            <NSwitch v-model:value="form.comparable" />
            <div><strong>{{ t('用于商品对比') }}</strong><p class="hint">{{ t('买家对比商品时显示这一行，不同的值会突出显示') }}</p></div>
          </section>
        </div>
        <template #footer>
          <div class="foot">
            <NPopconfirm v-if="editing" @positive-click="remove">
              <template #trigger><NButton quaternary>{{ t('删除') }}</NButton></template>
              {{ t('删除这个参数？所有商品里填的值也会一起删除。') }}
            </NPopconfirm>
            <span v-else />
            <NButton type="primary" :loading="saving" @click="save">{{ t('保存') }}</NButton>
          </div>
        </template>
      </NDrawerContent>
    </NDrawer>
  </div>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
.bar { display: flex; align-items: center; gap: 14px; margin: 4px 0 14px; flex-wrap: wrap; }
.muted { color: var(--ink-muted); font-size: 13px; }
:deep(.aname) { font-weight: 500; display: flex; align-items: center; gap: 8px; }
:deep(.aname .unit) { font-size: 11px; font-weight: 400; color: var(--ink-muted); border: 1px solid var(--border); border-radius: 999px; padding: 0 8px; line-height: 18px; }
:deep(.asub) { font-size: 12px; color: var(--ink-muted); }
:deep(.flags) { display: flex; gap: 6px; }
:deep(.move) { display: flex; gap: 2px; }
.presets { display: flex; gap: 8px; flex-wrap: wrap; justify-content: center; }
.presets.below { justify-content: flex-start; align-items: center; margin-top: 12px; }
.form { display: grid; gap: 18px; }
.lbl { display: block; font-size: 13px; font-weight: 500; margin-bottom: 6px; }
.row2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.hint { margin: 4px 0 0; font-size: 12px; color: var(--ink-muted); }
.switch { display: flex; gap: 12px; align-items: flex-start; font-size: 14px; }
.switch strong { font-weight: 500; }
.foot { display: flex; justify-content: space-between; align-items: center; width: 100%; }
@media (max-width: 640px) { .row2 { grid-template-columns: 1fr; } }
</style>
