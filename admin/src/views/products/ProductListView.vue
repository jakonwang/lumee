<script setup lang="ts">
import { computed, h, onMounted, ref, watch } from 'vue'
import EmptyState from '@/components/EmptyState.vue'
import { useRouter } from 'vue-router'
import { NButton, NDataTable, NTag, NCard, NInput, NSelect, NSpace, NPopselect, useMessage, type DataTableColumns } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import ProductImportModal from '@/components/ProductImportModal.vue'
import CopyProductsModal from '@/components/CopyProductsModal.vue'
import { useAuth } from '@/stores/auth'
import { listProductLines, lineOptions, assignProductLine } from '@/api/productLines'
import { t } from '@/i18n'

interface Product {
  id: number
  title: string
  handle: string
  status: 'active' | 'draft' | 'archived'
  product_type: string | null
  product_line?: string | null
  featured_image: string | null
  price: string
  price_max: string
  inventory: number
  variants_count: number
}

const auth = useAuth()
const router = useRouter()
const rows = ref<Product[]>([])
const loading = ref(false)
const q = ref('')
const line = ref<string | null>(null)   // product line filter: an id, "none", or null for all
const lineOpts = ref<{ value: number; label: string }[]>([])
const lineFilterOptions = computed(() => [{ value: 'none', label: t('未归入产品线') }, ...lineOpts.value.map((o) => ({ value: String(o.value), label: o.label }))])
const pagination = ref({ page: 1, pageSize: 20, itemCount: 0 })

const statusMap = {
  active: { label: t('在售'), type: 'success' },
  draft: { label: t('草稿'), type: 'default' },
  archived: { label: t('已归档'), type: 'warning' },
} as const

const money = (v: string) => `${auth.currentStore?.currency ?? ''} ${v}`

const columns: DataTableColumns<Product> = [
  { type: 'selection' },
  {
    title: t('商品'), key: 'title', minWidth: 260,
    render: (r) => h('div', { class: 'pcell' }, [
      h('div', { class: 'pthumb' }, r.featured_image
        ? h('img', { src: r.featured_image, alt: '' })
        : h('img', { src: '/placeholder.svg', alt: '', class: 'ph' })),
      h('div', [
        h('div', { style: 'font-weight:500' }, r.title),
        h('div', { style: 'font-size:12px;color:var(--ink-muted)' }, [r.product_line, r.product_type].filter(Boolean).join(' · ') || '/' + r.handle),
      ]),
    ]),
  },
  {
    title: t('状态'), key: 'status', width: 100,
    render: (r) => h(NTag, { type: statusMap[r.status].type, size: 'small', bordered: false }, { default: () => statusMap[r.status].label }),
  },
  {
    title: t('库存'), key: 'inventory', width: 150,
    render: (r) => h('span', { style: r.inventory <= 0 ? 'color:var(--danger)' : '' },
      r.variants_count > 1 ? t('{0} 件 · {1} 个 SKU', [r.inventory, r.variants_count]) : t('{0} 件', [r.inventory])),
  },
  {
    title: t('价格'), key: 'price', width: 180, align: 'right',
    render: (r) => r.price === r.price_max ? money(r.price) : `${money(r.price)} – ${r.price_max}`,
  },
]

async function load() {
  loading.value = true
  try {
    const { data } = await http.get('/products', { params: { q: q.value || undefined, line: line.value || undefined, page: pagination.value.page } })
    rows.value = data.data
    pagination.value.itemCount = data.meta.total
  } finally {
    loading.value = false
  }
}

let timer: ReturnType<typeof setTimeout> | undefined
watch(q, () => {
  clearTimeout(timer)
  timer = setTimeout(() => { pagination.value.page = 1; load() }, 300)
})

watch(line, () => { pagination.value.page = 1; load() })

// Bulk import / export
const message = useMessage()
const importOpen = ref(false)
const exporting = ref(false)
async function exportCsv() {
  exporting.value = true
  try {
    const res = await http.get('/products/export', { responseType: 'blob' })
    const name = /filename="?([^";]+)"?/.exec(res.headers['content-disposition'] ?? '')?.[1] ?? 'products.csv'
    const url = URL.createObjectURL(res.data)
    Object.assign(document.createElement('a'), { href: url, download: name }).click()
    URL.revokeObjectURL(url)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    exporting.value = false
  }
}

// Selection → copy to another store
const checked = ref<number[]>([])
const copyOpen = ref(false)

// Selection → which markets they suit (AI: at most 10 at a time)
const fitting = ref(false)
async function judgeMarkets() {
  if (checked.value.length > 10) {
    message.warning(t('AI 判断市场一次最多 10 个商品'))
    return
  }
  fitting.value = true
  try {
    const r = (await http.post('/products-market-fit', { ids: checked.value, ai: true })).data
    if (r.errors?.length) message.warning(t('{0} 个完成，{1} 个失败：{2}', [r.done, r.errors.length, r.errors[0].message]))
    else message.success(t('已判断 {0} 个商品适合的市场，在商品页「市场与价格」里查看', [r.done]))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    fitting.value = false
  }
}

// Selection → put into a product line
const assigning = ref(false)
async function assignLine(id: number) {
  assigning.value = true
  try {
    const r = await assignProductLine(id, checked.value)
    message.success(t('已把 {0} 个商品放进「{1}」', [r.changed, lineOpts.value.find((o) => o.value === id)?.label ?? '']))
    checked.value = []
    load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    assigning.value = false
  }
}

// Selection → standardize images to the brand kit (ratio, background, margin), a few products per request
const imaging = ref(false)
const imagingDone = ref(0)
const imageScopes = [
  { label: t('只统一主图'), value: 'main' },
  { label: t('统一全部图片'), value: 'all' },
]
async function standardizeImages(scope: 'main' | 'all') {
  const ids = [...checked.value]
  imaging.value = true
  imagingDone.value = 0
  let images = 0
  const errors: { product_id: number; message: string }[] = []
  try {
    for (let i = 0; i < ids.length; i += 5) {
      const r = (await http.post('/content/images/standardize', { product_ids: ids.slice(i, i + 5), scope })).data
      images += r.done
      errors.push(...r.errors)
      imagingDone.value = Math.min(ids.length, i + 5)
    }
    if (errors.length) message.warning(t('处理了 {0} 张图片，{1} 个商品失败：{2}', [images, errors.length, errors[0].message]))
    else if (!images) message.warning(t('选中的商品还没有上传的图片，先在商品页添加图片'))
    else message.success(t('已按品牌规范统一 {0} 张图片，原图已保留，可在商品页还原', [images]))
    checked.value = []
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    imaging.value = false
    load()
  }
}

onMounted(() => {
  load()
  listProductLines(true).then((list) => { lineOpts.value = lineOptions(list) }).catch(() => {})
})
</script>

<template>
  <div>
    <div class="head">
      <div>
        <div class="eyebrow">Catalog</div>
        <h1 class="page-title">{{ t('商品') }}</h1>
        <p class="page-sub">{{ t('管理店铺中的所有商品') }}</p>
      </div>
      <NSpace>
        <NButton @click="importOpen = true">{{ t('导入') }}</NButton>
        <NButton :loading="exporting" @click="exportCsv">{{ t('导出') }}</NButton>
        <NButton type="primary" @click="router.push({ name: 'product-new' })">{{ t('添加商品') }}</NButton>
      </NSpace>
    </div>

    <NCard content-style="padding: 0">
      <div class="toolbar">
        <div v-if="checked.length" class="bulk">
          <span>{{ t('已选 {0} 件', [checked.length]) }}</span>
          <NButton size="small" @click="copyOpen = true">{{ t('复制到其他店铺') }}</NButton>
          <NButton size="small" :loading="fitting" @click="judgeMarkets">{{ t('AI 判断市场') }}</NButton>
          <NPopselect :options="imageScopes" trigger="click" :disabled="imaging" @update:value="standardizeImages">
            <NButton size="small" :loading="imaging">
              {{ imaging ? t('统一图片中 {0}/{1}', [imagingDone, checked.length]) : t('统一图片') }}
            </NButton>
          </NPopselect>
          <NPopselect v-if="lineOpts.length" :options="lineOpts" trigger="click" scrollable @update:value="assignLine">
            <NButton size="small" :loading="assigning">{{ t('放进产品线') }}</NButton>
          </NPopselect>
          <NButton size="small" quaternary @click="checked = []">{{ t('取消选择') }}</NButton>
        </div>
        <div v-else class="filters">
          <NInput v-model:value="q" :placeholder="t('搜索商品名称')" clearable size="small" style="max-width: 260px" />
          <NSelect v-if="lineOpts.length" v-model:value="line" :options="lineFilterOptions" clearable filterable size="small"
            :placeholder="t('全部产品线')" style="width: 200px" />
        </div>
      </div>
      <NDataTable
        v-model:checked-row-keys="checked"
        remote
        :row-key="(r: Product) => r.id"
        :columns="columns"
        :data="rows"
        :loading="loading"
        :bordered="false"
        :pagination="pagination"
        :scroll-x="700"
        :row-props="(r: Product) => ({ style: 'cursor:pointer', onClick: (e: MouseEvent) => { if (!(e.target as HTMLElement).closest('.n-data-table-td--selection')) router.push({ name: 'product-edit', params: { id: r.id } }) } })"
        @update:page="(p: number) => { pagination.page = p; load() }"
      >
        <template #empty>
          <EmptyState v-if="q" :title="t('没有符合条件的商品')" :text="t('换个关键词，或清空搜索看看全部商品。')" />
          <EmptyState v-else :title="t('添加第一个商品')" :text="t('手动添加、从 CSV 导入，或用「选品与采购 › 采集」从其他平台一键导入。')">
            <NButton type="primary" @click="router.push({ name: 'product-new' })">{{ t('添加商品') }}</NButton>
            <NButton @click="importOpen = true">{{ t('导入') }}</NButton>
          </EmptyState>
        </template>
      </NDataTable>
    </NCard>

    <ProductImportModal v-model:show="importOpen" @done="load" />
    <CopyProductsModal v-model:show="copyOpen" :product-ids="checked" @done="checked = []" />
  </div>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: flex-start; }
.toolbar { padding: 12px 16px; min-height: 52px; display: flex; align-items: center; }
.filters { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; width: 100%; }
.bulk { display: flex; align-items: center; gap: 8px; font-size: 13px; }
.bulk span { margin-right: 4px; color: var(--ink); font-weight: 500; }
:deep(.pcell) { display: flex; align-items: center; gap: 12px; }
:deep(.pthumb) {
  width: 44px; height: 44px; border-radius: 8px; overflow: hidden; flex: none;
  background: var(--surface-muted); border: 1px solid var(--border);
  display: flex; align-items: center; justify-content: center;
}
:deep(.pthumb img) { width: 100%; height: 100%; object-fit: cover; }
:deep(.pthumb img.ph) { width: 60%; height: auto; opacity: .5; }
</style>
