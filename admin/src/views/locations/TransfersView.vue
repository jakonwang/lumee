<script setup lang="ts">
/**
 * 库存调拨: stock moving between shops and warehouses. Draft → shipped (leaves the source) → received (arrives,
 * partly is fine). The AI manager can draft transfers too; it never ships them.
 */
import { computed, h, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import {
  NButton, NCard, NDataTable, NDrawer, NDrawerContent, NInput, NInputNumber, NSelect, NSpin, NTag, NRadioGroup, NRadioButton,
  NPagination, useMessage, type DataTableColumns,
} from 'naive-ui'
import { errorMessage } from '@/api/http'
import EmptyState from '@/components/EmptyState.vue'
import { listLocations, locationStock, type LocationStockRow, type StoreLocation } from '@/api/locations'
import { createTransfer, listTransfers, type StockTransfer, type TransferStatus } from '@/api/transfers'
import { dateLocale, t } from '@/i18n'

const message = useMessage()
const router = useRouter()
const loading = ref(true)
const rows = ref<StockTransfer[]>([])
const counts = ref<Partial<Record<TransferStatus, number>>>({})
const status = ref<TransferStatus | 'all'>('all')
const page = ref(1)
const lastPage = ref(1)
const locations = ref<StoreLocation[]>([])

const statusLabels: Record<TransferStatus, string> = { draft: t('草稿'), in_transit: t('运输中'), received: t('已收货'), cancelled: t('已取消') }
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString(dateLocale, { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—')

async function load() {
  loading.value = true
  try {
    const res = await listTransfers({ status: status.value === 'all' ? null : status.value, page: page.value })
    rows.value = res.data
    counts.value = res.counts
    lastPage.value = res.meta.last_page
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
watch(status, () => { page.value = 1; load() })
watch(page, load)

const columns: DataTableColumns<StockTransfer> = [
  { title: t('调拨单'), key: 'name', width: 110, render: (r) => h('strong', r.name) },
  {
    title: t('路线'), key: 'route', minWidth: 240,
    render: (r) => h('div', { class: 'route' }, [h('span', r.from?.name ?? '—'), h('span', { class: 'arrow' }, '→'), h('span', r.to?.name ?? '—')]),
  },
  {
    title: t('数量'), key: 'units', width: 140,
    render: (r) => h('span', [h('strong', r.units), ' ', t('件'), h('span', { class: 'muted' }, ` · ${r.lines} SKU`)]),
  },
  {
    title: t('状态'), key: 'status', width: 150,
    render: (r) => h('div', { class: 'st' }, [
      h(NTag, { size: 'small', bordered: false, type: r.status === 'received' ? 'success' : 'default' }, () => statusLabels[r.status]),
      r.status === 'in_transit' && r.received_units > 0 ? h('span', { class: 'muted' }, t('已收 {0}', [r.received_units])) : null,
    ]),
  },
  {
    title: t('创建'), key: 'created_at', width: 170,
    render: (r) => h('div', { class: 'muted' }, [when(r.created_at), r.created_by ? ` · ${r.created_by}` : '']),
  },
]

// ---- new transfer ----
const open = ref(false)
const busy = ref(false)
const fromId = ref<number | null>(null)
const toId = ref<number | null>(null)
const note = ref('')
const lines = ref<(LocationStockRow & { quantity: number })[]>([])
const search = ref('')
const results = ref<LocationStockRow[]>([])
const searching = ref(false)

const locationOptions = computed(() => locations.value.filter((l) => l.active).map((l) => ({ label: `${l.name} · ${l.code}`, value: l.id })))

async function start() {
  if (!locations.value.length) locations.value = (await listLocations()).data
  fromId.value = locations.value.find((l) => l.is_default)?.id ?? null
  toId.value = null
  note.value = ''
  lines.value = []
  search.value = ''
  results.value = []
  open.value = true
  find()
}

let timer: ReturnType<typeof setTimeout> | undefined
function onSearch() {
  clearTimeout(timer)
  timer = setTimeout(find, 250)
}
async function find() {
  if (!fromId.value) return
  searching.value = true
  try {
    results.value = await locationStock(fromId.value, search.value.trim(), true)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    searching.value = false
  }
}
watch(fromId, () => { lines.value = []; find() })

function add(r: LocationStockRow) {
  const existing = lines.value.find((l) => l.id === r.id)
  if (existing) existing.quantity = Math.min(r.available, existing.quantity + 1)
  else lines.value.push({ ...r, quantity: Math.min(1, r.available) || 1 })
}

const units = computed(() => lines.value.reduce((s, l) => s + (l.quantity || 0), 0))

async function submit(ship: boolean) {
  if (!fromId.value || !toId.value) {
    message.error(t('请选择调出和调入地点'))
    return
  }
  busy.value = true
  try {
    const tr = await createTransfer({
      from_location_id: fromId.value, to_location_id: toId.value, note: note.value || null, ship,
      items: lines.value.filter((l) => l.quantity > 0).map((l) => ({ variant_id: l.id, quantity: l.quantity })),
    })
    message.success(ship ? t('调拨单已发出') : t('调拨单已保存为草稿'))
    open.value = false
    router.push({ name: 'transfer-detail', params: { id: tr.id } })
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

onMounted(load)
</script>

<template>
  <div>
    <div class="head">
      <div>
        <div class="eyebrow">Inventory</div>
        <h1 class="page-title">{{ t('库存调拨') }}</h1>
        <p class="page-sub">{{ t('在门店和仓库之间调货：发出时从调出地点扣库存，收到后加到调入地点，可以分批收货') }}</p>
      </div>
      <NButton type="primary" @click="start">{{ t('新建调拨') }}</NButton>
    </div>

    <div class="filters">
      <NRadioGroup v-model:value="status" size="small">
        <NRadioButton value="all">{{ t('全部') }}</NRadioButton>
        <NRadioButton v-for="(label, k) in statusLabels" :key="k" :value="k">{{ label }}<span v-if="counts[k]" class="n">{{ counts[k] }}</span></NRadioButton>
      </NRadioGroup>
    </div>

    <NCard content-style="padding: 0">
      <NDataTable
        :columns="columns"
        :data="rows"
        :loading="loading"
        :bordered="false"
        :row-key="(r: StockTransfer) => r.id"
        :scroll-x="820"
        :row-props="(r: StockTransfer) => ({ style: 'cursor:pointer', onClick: () => router.push({ name: 'transfer-detail', params: { id: r.id } }) })"
      >
        <template #empty>
          <EmptyState :title="t('还没有调拨单')" :text="t('例如把总仓的货调到门店备货，或把滞销的库存调回仓库。AI 店长也会根据各地销量起草调拨单。')">
            <NButton type="primary" @click="start">{{ t('新建调拨') }}</NButton>
          </EmptyState>
        </template>
      </NDataTable>
    </NCard>
    <div v-if="lastPage > 1" class="pager"><NPagination v-model:page="page" :page-count="lastPage" /></div>

    <NDrawer v-model:show="open" :width="640" placement="right">
      <NDrawerContent :title="t('新建调拨')" closable :native-scrollbar="false">
        <NSpin :show="busy">
          <div class="form">
            <section class="row2">
              <div>
                <label class="lbl">{{ t('调出地点') }}</label>
                <NSelect v-model:value="fromId" :options="locationOptions" />
              </div>
              <div>
                <label class="lbl">{{ t('调入地点') }}</label>
                <NSelect v-model:value="toId" :options="locationOptions.filter((o) => o.value !== fromId)" :placeholder="t('选择地点')" />
              </div>
            </section>

            <section>
              <label class="lbl">{{ t('添加商品') }}</label>
              <NInput v-model:value="search" clearable :placeholder="t('搜索商品名称或 SKU（只显示调出地点有库存的）')" @update:value="onSearch" />
              <NSpin :show="searching">
                <div class="results">
                  <button v-for="r in results" :key="r.id" type="button" class="res" @click="add(r)">
                    <img v-if="r.image" :src="r.image" alt="" />
                    <span class="rt">{{ r.title }}<span v-if="r.variant_title" class="muted"> · {{ r.variant_title }}</span></span>
                    <span class="muted">{{ t('可调 {0}', [r.available]) }}</span>
                  </button>
                  <p v-if="!searching && !results.length" class="hint">{{ t('调出地点没有匹配的库存') }}</p>
                </div>
              </NSpin>
            </section>

            <section v-if="lines.length">
              <label class="lbl">{{ t('调拨清单') }} <span class="muted">· {{ t('共 {0} 件', [units]) }}</span></label>
              <div v-for="(l, i) in lines" :key="l.id" class="line">
                <span class="rt">{{ l.title }}<span v-if="l.variant_title" class="muted"> · {{ l.variant_title }}</span><span v-if="l.sku" class="muted"> · {{ l.sku }}</span></span>
                <NInputNumber v-model:value="l.quantity" :min="1" :max="l.available" size="small" style="width: 110px" />
                <span class="muted max">/ {{ l.available }}</span>
                <button type="button" class="x" @click="lines.splice(i, 1)">×</button>
              </div>
            </section>

            <section>
              <label class="lbl">{{ t('备注') }}</label>
              <NInput v-model:value="note" type="textarea" :autosize="{ minRows: 2 }" maxlength="1000" :placeholder="t('给仓库同事的说明（选填）')" />
            </section>
          </div>
        </NSpin>
        <template #footer>
          <div class="foot">
            <NButton @click="open = false">{{ t('取消') }}</NButton>
            <div class="foot-r">
              <NButton :disabled="!lines.length" :loading="busy" @click="submit(false)">{{ t('保存草稿') }}</NButton>
              <NButton type="primary" :disabled="!lines.length" :loading="busy" @click="submit(true)">{{ t('创建并发出') }}</NButton>
            </div>
          </div>
        </template>
      </NDrawerContent>
    </NDrawer>
  </div>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
.filters { margin-bottom: 12px; }
.n { margin-left: 6px; font-size: 11px; color: var(--ink-muted); }
:deep(.route) { display: flex; align-items: center; gap: 8px; }
:deep(.arrow) { color: var(--brand-500); }
:deep(.muted) { color: var(--ink-muted); font-size: 12px; }
:deep(.st) { display: flex; align-items: center; gap: 6px; }
.pager { display: flex; justify-content: flex-end; margin-top: 12px; }
.form { display: grid; gap: 18px; }
.lbl { display: block; font-size: 13px; font-weight: 500; margin-bottom: 6px; }
.row2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.hint { margin: 8px 0 0; font-size: 12px; color: var(--ink-muted); }
.muted { color: var(--ink-muted); }
.results { display: grid; max-height: 240px; overflow: auto; margin-top: 8px; border: 1px solid var(--border); border-radius: 8px; }
.res { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border: 0; border-bottom: 1px solid var(--border); background: none; text-align: left; cursor: pointer; font-size: 13px; }
.res:last-child { border-bottom: 0; }
.res:hover { background: var(--surface-muted); }
.res img { width: 28px; height: 28px; border-radius: 6px; object-fit: cover; border: 1px solid var(--border); }
.rt { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.line { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid var(--border); font-size: 13px; }
.max { width: 48px; }
.x { border: 0; background: none; cursor: pointer; color: var(--ink-muted); font-size: 18px; line-height: 1; }
.x:hover { color: var(--ink); }
.foot { display: flex; justify-content: space-between; align-items: center; width: 100%; }
.foot-r { display: flex; gap: 8px; }
@media (max-width: 640px) { .row2 { grid-template-columns: 1fr; } }
</style>
