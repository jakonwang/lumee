<script setup lang="ts">
/**
 * Product lines / brands / series (产品线 / 品牌): a tree table (brand > series) and a drawer editor —
 * hero picture, logo, tagline, story, highlights, accent colour, SEO and the products in the line.
 * Each line gets its own branded catalog page on the storefront (/lines/{handle}).
 */
import { computed, h, onMounted, reactive, ref } from 'vue'
import {
  NButton, NCard, NDataTable, NTag, NDrawer, NDrawerContent, NInput, NInputNumber, NSelect, NSwitch, NRadioGroup, NRadioButton,
  NColorPicker, NSpin, NIcon, NPopconfirm, useMessage, type DataTableColumns,
} from 'naive-ui'
import { AddOutline, CloseOutline, OpenOutline } from '@vicons/ionicons5'
import { http, errorMessage } from '@/api/http'
import { useAuth } from '@/stores/auth'
import EmptyState from '@/components/EmptyState.vue'
import FieldInput from '@/components/theme/FieldInput.vue'
import ProductPicker from '@/components/ProductPicker.vue'
import SeoCard from '@/components/SeoCard.vue'
import type { CollectionProduct } from '@/api/collections'
import {
  invalidateProductLines, type LineHighlight, type LineKind, type ProductLineDetail, type ProductLineSummary,
} from '@/api/productLines'
import { t } from '@/i18n'

interface Row extends ProductLineSummary { children?: Row[] }

const message = useMessage()
const auth = useAuth()
const loading = ref(true)
const lines = ref<ProductLineSummary[]>([])
const kindLabels: Record<LineKind, string> = { brand: t('品牌'), line: t('产品线'), series: t('系列') }

// Flat list → tree (series under their brand / line)
const tree = computed<Row[]>(() => {
  const ids = new Set(lines.value.map((l) => l.id))
  return lines.value
    .filter((l) => !l.parent_id || !ids.has(l.parent_id))
    .map((l) => {
      const kids = lines.value.filter((c) => c.parent_id === l.id)
      return kids.length ? { ...l, children: kids.map((c) => ({ ...c })) } : { ...l }
    })
})

const columns: DataTableColumns<Row> = [
  {
    title: t('产品线 / 品牌'), key: 'title', minWidth: 280, tree: true,
    render: (r) => h('div', { class: 'lcell' }, [
      h('div', { class: 'lthumb' }, r.logo_url || r.hero_url
        ? h('img', { src: (r.logo_url || r.hero_url) as string, alt: '', class: r.logo_url ? 'logo' : '' })
        : h('span', { class: 'initial' }, r.title.slice(0, 1).toUpperCase())),
      h('div', [
        h('div', { class: 'ltitle' }, [r.title, h('span', { class: 'kind' }, kindLabels[r.kind])]),
        h('div', { class: 'lsub' }, r.tagline || r.url),
      ]),
    ]),
  },
  {
    title: t('商品'), key: 'products_count', width: 140,
    render: (r) => h('span', { class: 'count' }, [h('strong', r.active_count), ' ', t('在售'), h('span', { class: 'muted' }, ` / ${r.products_count}`)]),
  },
  {
    title: t('状态'), key: 'published', width: 100,
    render: (r) => h(NTag, { size: 'small', bordered: false, type: r.published ? 'success' : 'default' }, { default: () => (r.published ? t('已发布') : t('隐藏')) }),
  },
  { title: t('排序'), key: 'position', width: 80 },
]

async function load() {
  loading.value = true
  try {
    lines.value = (await http.get('/product-lines')).data.data
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(load)

// ── Drawer editor ──
const open = ref(false)
const editing = ref<number | null>(null)
const busy = ref(false)
const saving = ref(false)
const blank = () => ({
  title: '', handle: '', kind: 'brand' as LineKind, parent_id: null as number | null, tagline: '', story: '',
  hero_image_id: null as number | null, logo_id: null as number | null, accent: null as string | null,
  position: 0, published: true,
})
const form = reactive(blank())
const highlights = ref<LineHighlight[]>([])
const seo = ref<{ title: string | null; description: string | null }>({ title: null, description: null })
const products = ref<CollectionProduct[]>([])
const mediaUrls = ref<Record<number, string>>({})
const pickerOpen = ref(false)

const parentOptions = computed(() => [
  { value: null as unknown as number, label: t('无（顶级）') },
  ...lines.value.filter((l) => !l.parent_id && l.id !== editing.value).map((l) => ({ value: l.id, label: l.title })),
])
const hasChildren = computed(() => !!editing.value && lines.value.some((l) => l.parent_id === editing.value))

function create(parentId: number | null = null) {
  editing.value = null
  Object.assign(form, blank(), { parent_id: parentId, kind: parentId ? 'series' : 'brand', position: lines.value.length })
  highlights.value = []
  seo.value = { title: null, description: null }
  products.value = []
  open.value = true
}

async function edit(row: ProductLineSummary) {
  editing.value = row.id
  open.value = true
  busy.value = true
  try {
    const d = (await http.get<{ data: ProductLineDetail }>(`/product-lines/${row.id}`)).data.data
    Object.assign(form, {
      title: d.title, handle: d.handle, kind: d.kind, parent_id: d.parent_id, tagline: d.tagline ?? '', story: d.story ?? '',
      hero_image_id: d.hero_image_id, logo_id: d.logo_id, accent: d.accent, position: d.position, published: d.published,
    })
    if (d.hero_image_id && d.hero_url) mediaUrls.value[d.hero_image_id] = d.hero_url
    if (d.logo_id && d.logo_url) mediaUrls.value[d.logo_id] = d.logo_url
    highlights.value = (d.highlights ?? []).map((x) => ({ ...x }))
    seo.value = { title: d.seo?.title ?? null, description: d.seo?.description ?? null }
    products.value = d.products as CollectionProduct[]
  } catch (e) {
    message.error(errorMessage(e))
    open.value = false
  } finally {
    busy.value = false
  }
}

function addHighlight() {
  if (highlights.value.length < 4) highlights.value.push({ title: '', text: '' })
}

async function save() {
  if (!form.title.trim()) {
    message.error(t('请填写名称'))
    return
  }
  saving.value = true
  try {
    const body = {
      ...form, handle: form.handle || undefined, tagline: form.tagline || null, story: form.story || null,
      highlights: highlights.value.filter((x) => x.title.trim()), seo: seo.value, product_ids: products.value.map((p) => p.id),
    }
    const { data } = editing.value
      ? await http.put(`/product-lines/${editing.value}`, body)
      : await http.post('/product-lines', body)
    editing.value = data.data.id
    form.handle = data.data.handle
    products.value = data.data.products
    invalidateProductLines()
    message.success(t('已保存'))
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
    await http.delete(`/product-lines/${editing.value}`)
    invalidateProductLines()
    message.success(t('已删除，商品仍保留'))
    open.value = false
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  }
}

function addProducts(picked: CollectionProduct[]) {
  const have = new Set(products.value.map((p) => p.id))
  products.value = [...products.value, ...picked.filter((p) => !have.has(p.id))]
}

const storeUrl = computed(() => auth.currentStore?.storefront_url ?? '')
</script>

<template>
  <div>
    <div class="head">
      <div>
        <div class="eyebrow">Catalog</div>
        <h1 class="page-title">{{ t('产品线 / 品牌') }}</h1>
        <p class="page-sub">{{ t('把商品按品牌、产品线和系列组织起来，每个产品线都有自己的品牌页、导航入口和筛选') }}</p>
      </div>
      <NButton type="primary" @click="create()">{{ t('新建产品线') }}</NButton>
    </div>

    <NCard content-style="padding: 0">
      <NDataTable
        :columns="columns"
        :data="tree"
        :loading="loading"
        :bordered="false"
        :row-key="(r: Row) => r.id"
        default-expand-all
        :scroll-x="620"
        :row-props="(r: Row) => ({ style: 'cursor:pointer', onClick: (e: MouseEvent) => { if (!(e.target as HTMLElement).closest('.n-data-table-expand-trigger')) edit(r) } })"
      >
        <template #empty>
          <EmptyState :title="t('建立第一个产品线')" :text="t('例如一个品牌「Aurora」，下面再分「经典系列」「婚礼系列」。买家可以在 /lines 浏览每个产品线的专属页面。')">
            <NButton type="primary" @click="create()">{{ t('新建产品线') }}</NButton>
          </EmptyState>
        </template>
      </NDataTable>
    </NCard>

    <NDrawer v-model:show="open" :width="580" placement="right">
      <NDrawerContent :title="editing ? t('编辑产品线') : t('新建产品线')" closable :native-scrollbar="false">
        <NSpin :show="busy">
          <div class="form">
            <section>
              <label class="lbl">{{ t('类型') }}</label>
              <NRadioGroup v-model:value="form.kind" size="small">
                <NRadioButton value="brand">{{ t('品牌') }}</NRadioButton>
                <NRadioButton value="line">{{ t('产品线') }}</NRadioButton>
                <NRadioButton value="series">{{ t('系列') }}</NRadioButton>
              </NRadioGroup>
            </section>
            <section>
              <label class="lbl">{{ t('名称') }}</label>
              <NInput v-model:value="form.title" maxlength="255" :placeholder="t('例如 Aurora、经典系列')" />
            </section>
            <section class="row2">
              <div>
                <label class="lbl">{{ t('上级') }}</label>
                <NSelect v-model:value="form.parent_id" :options="parentOptions" :disabled="hasChildren" />
                <p v-if="hasChildren" class="hint">{{ t('它下面已有系列，只能作为顶级') }}</p>
              </div>
              <div>
                <label class="lbl">{{ t('网址') }}</label>
                <NInput v-model:value="form.handle" :placeholder="t('留空自动生成')">
                  <template #prefix><span class="muted">/lines/</span></template>
                </NInput>
              </div>
            </section>
            <section>
              <label class="lbl">{{ t('一句话介绍') }}</label>
              <NInput v-model:value="form.tagline" maxlength="255" show-count :placeholder="t('显示在品牌页横幅和产品线卡片上')" />
            </section>
            <section>
              <label class="lbl">{{ t('品牌故事') }}</label>
              <NInput v-model:value="form.story" type="textarea" :autosize="{ minRows: 3, maxRows: 10 }" maxlength="5000" show-count />
            </section>
            <section class="row2">
              <FieldInput v-model="form.hero_image_id" :field="{ type: 'image', label: t('横幅图片（不上传则用第一个商品的图片）') }" :media-urls="mediaUrls"
                @uploaded="(mid: number, url: string) => (mediaUrls[mid] = url)" />
              <FieldInput v-model="form.logo_id" :field="{ type: 'image', label: t('Logo（透明背景 PNG / SVG 最好）') }" :media-urls="mediaUrls"
                @uploaded="(mid: number, url: string) => (mediaUrls[mid] = url)" />
            </section>

            <section>
              <div class="sec-head">
                <label class="lbl">{{ t('卖点（最多 4 条）') }}</label>
                <NButton size="tiny" quaternary :disabled="highlights.length >= 4" @click="addHighlight">
                  <template #icon><NIcon><AddOutline /></NIcon></template>{{ t('添加') }}
                </NButton>
              </div>
              <div v-for="(hl, i) in highlights" :key="i" class="hl">
                <span class="hl-n">{{ String(i + 1).padStart(2, '0') }}</span>
                <div class="hl-f">
                  <NInput v-model:value="hl.title" size="small" maxlength="80" :placeholder="t('标题，例如 18K 镀金')" />
                  <NInput v-model:value="hl.text" size="small" maxlength="300" :placeholder="t('一句说明（可选）')" />
                </div>
                <button type="button" class="x" :aria-label="t('删除')" @click="highlights.splice(i, 1)"><NIcon><CloseOutline /></NIcon></button>
              </div>
              <p v-if="!highlights.length" class="hint">{{ t('例如材质、工艺、保修，显示在品牌故事旁边') }}</p>
            </section>

            <section class="row2">
              <div>
                <label class="lbl">{{ t('强调色（可选）') }}</label>
                <NColorPicker v-model:value="form.accent" :modes="['hex']" :show-alpha="false" clearable
                  :swatches="['#0E8A5F', '#14A06E', '#B08A78', '#8A6655', '#3E3330', '#1F2933']" />
              </div>
              <div>
                <label class="lbl">{{ t('排序') }}</label>
                <NInputNumber v-model:value="form.position" :min="0" :max="100000" />
              </div>
            </section>
            <section class="switch">
              <NSwitch v-model:value="form.published" />
              <span>{{ t('在店铺中显示') }}</span>
              <a v-if="editing && form.published && storeUrl" :href="`${storeUrl}/lines/${form.handle}`" target="_blank" class="view">
                {{ t('查看页面') }} <NIcon><OpenOutline /></NIcon>
              </a>
            </section>

            <section>
              <div class="sec-head">
                <label class="lbl">{{ t('商品（{0}）', [products.length]) }}</label>
                <NButton size="tiny" quaternary @click="pickerOpen = true">
                  <template #icon><NIcon><AddOutline /></NIcon></template>{{ t('添加商品') }}
                </NButton>
              </div>
              <p class="hint">{{ t('一个商品只属于一个产品线，加到这里会从原来的产品线移出') }}</p>
              <div v-for="p in products" :key="p.id" class="prod">
                <img :src="p.featured_image || '/placeholder.svg'" alt="" :class="{ ph: !p.featured_image }" />
                <span class="pt">{{ p.title }}</span>
                <NTag v-if="p.status !== 'active'" size="tiny" :bordered="false">{{ p.status === 'draft' ? t('草稿') : t('已归档') }}</NTag>
                <button type="button" class="x" :aria-label="t('移出')" @click="products = products.filter((x) => x.id !== p.id)"><NIcon><CloseOutline /></NIcon></button>
              </div>
            </section>

            <SeoCard v-model="seo" :path="`/lines/${form.handle || '…'}`" :fallback-title="form.title" :fallback-description="form.tagline || form.story" />
          </div>
        </NSpin>

        <template #footer>
          <div class="foot">
            <NPopconfirm v-if="editing" @positive-click="remove">
              <template #trigger><NButton quaternary>{{ t('删除') }}</NButton></template>
              {{ t('删除这个产品线？里面的商品会保留，子系列会上移一级。') }}
            </NPopconfirm>
            <span v-else />
            <div class="foot-r">
              <NButton v-if="editing && !form.parent_id" @click="create(editing)">{{ t('添加子系列') }}</NButton>
              <NButton type="primary" :loading="saving" @click="save">{{ t('保存') }}</NButton>
            </div>
          </div>
        </template>
      </NDrawerContent>
    </NDrawer>

    <ProductPicker v-model:show="pickerOpen" :exclude="products.map((p) => p.id)" @pick="addProducts" />
  </div>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
:deep(.lcell) { display: flex; align-items: center; gap: 12px; }
:deep(.lthumb) { width: 44px; height: 44px; border-radius: 8px; overflow: hidden; background: var(--surface-muted); border: 1px solid var(--border); display: flex; align-items: center; justify-content: center; flex: none; }
:deep(.lthumb img) { width: 100%; height: 100%; object-fit: cover; }
:deep(.lthumb img.logo) { object-fit: contain; padding: 4px; background: #fff; }
:deep(.lthumb .initial) { font-weight: 600; color: var(--ink-muted); }
:deep(.ltitle) { font-weight: 500; display: flex; align-items: center; gap: 8px; }
:deep(.ltitle .kind) { font-size: 11px; font-weight: 400; color: var(--ink-muted); border: 1px solid var(--border); border-radius: 999px; padding: 0 8px; line-height: 18px; }
:deep(.lsub) { font-size: 12px; color: var(--ink-muted); max-width: 360px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
:deep(.count .muted) { color: var(--ink-muted); }
.form { display: grid; gap: 18px; }
.lbl { display: block; font-size: 13px; font-weight: 500; margin-bottom: 6px; }
.row2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.hint { margin: 4px 0 0; font-size: 12px; color: var(--ink-muted); }
.muted { color: var(--ink-muted); }
.sec-head { display: flex; justify-content: space-between; align-items: center; }
.hl { display: flex; gap: 10px; align-items: flex-start; padding: 10px 0; border-top: 1px solid var(--border); }
.hl-n { font-size: 12px; color: var(--brand-500); padding-top: 5px; font-variant-numeric: tabular-nums; }
.hl-f { flex: 1; display: grid; gap: 6px; }
.x { border: 0; background: none; cursor: pointer; color: var(--ink-muted); padding: 4px; display: inline-flex; }
.x:hover { color: var(--ink); }
.switch { display: flex; align-items: center; gap: 10px; font-size: 14px; }
.view { margin-left: auto; display: inline-flex; align-items: center; gap: 4px; font-size: 13px; color: var(--brand-500); }
.prod { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid var(--border); font-size: 13px; }
.prod img { width: 32px; height: 32px; border-radius: 6px; object-fit: cover; border: 1px solid var(--border); }
.prod img.ph { object-fit: contain; padding: 6px; opacity: .5; }
.prod .pt { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.foot { display: flex; justify-content: space-between; align-items: center; width: 100%; }
.foot-r { display: flex; gap: 8px; }
@media (max-width: 640px) { .row2 { grid-template-columns: 1fr; } }
</style>
