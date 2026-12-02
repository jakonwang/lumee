<script setup lang="ts">
/**
 * Orders › Dropship purchasing (代发采购): paid orders whose goods still have to be bought from the supplier.
 * Each order shows its lines with the supplier page, options, quantity and cost, and the ship-to address to copy into
 * the supplier's checkout. "已下单" records the supplier's order number; shipping the order (order page) takes it off.
 */
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { NButton, NCard, NEmpty, NInput, NInputNumber, NModal, NRadioButton, NRadioGroup, NSkeleton, NTag, useMessage } from 'naive-ui'
import { useRouter } from 'vue-router'
import { http, errorMessage } from '@/api/http'
import { formatDate } from '@/api/orders'
import { t } from '@/i18n'

interface Line { title: string; variant: string | null; sku: string | null; image: string | null; quantity: number; unit_cost: string | null; supplier: { url: string; platform: string | null } | null }
interface Row {
  id: number; name: string; placed_at: string; paid_at: string | null; hours_waiting: number; late: boolean; cod: boolean
  shipping_method: string | null; address: string; country: string | null; lines: Line[]
  supplier_order: { ref: string | null; cost: string | null; note: string | null; ordered_at: string } | null
}
interface Counts { to_buy: number; ordered: number; late: number }

const message = useMessage()
const router = useRouter()
const status = ref<'to_buy' | 'ordered'>('to_buy')
const loading = ref(true)
const rows = ref<Row[]>([])
const counts = ref<Counts>({ to_buy: 0, ordered: 0, late: 0 })
const hours = ref(24)

async function load() {
  loading.value = true
  try {
    const r = (await http.get('/dropship', { params: { status: status.value } })).data
    rows.value = r.data
    counts.value = r.counts
    hours.value = r.buy_within_hours
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(status, load)

const platformLabel: Record<string, string> = { '1688': '1688', aliexpress: 'AliExpress', temu: 'Temu', shein: 'SHEIN', shopify: 'Shopify', taobao: '淘宝' }
const lineCost = (l: Line) => (l.unit_cost === null ? null : (Number(l.unit_cost) * l.quantity).toFixed(2))
const waiting = (r: Row) => (r.hours_waiting < 48 ? t('已等 {0} 小时', [r.hours_waiting]) : t('已等 {0} 天', [Math.floor(r.hours_waiting / 24)]))

async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    message.success(t('已复制'))
  } catch {
    message.error(t('复制失败，请手动选择文字'))
  }
}

// Mark bought from the supplier
const form = reactive({ open: false, saving: false, row: null as Row | null, supplier_ref: '', cost: null as number | null, note: '' })
const expectedCost = computed(() => form.row?.lines.reduce((s, l) => s + Number(lineCost(l) ?? 0), 0) ?? 0)
function openOrdered(r: Row) {
  Object.assign(form, { open: true, row: r, supplier_ref: r.supplier_order?.ref ?? '', cost: r.supplier_order?.cost ? Number(r.supplier_order.cost) : null, note: r.supplier_order?.note ?? '' })
}
async function saveOrdered() {
  if (!form.row) return
  form.saving = true
  try {
    counts.value = (await http.post(`/dropship/${form.row.id}/ordered`, { supplier_ref: form.supplier_ref || null, cost: form.cost, note: form.note || null })).data.counts
    form.open = false
    message.success(t('已标记为已向供应商下单'))
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    form.saving = false
  }
}
async function undo(r: Row) {
  try {
    counts.value = (await http.delete(`/dropship/${r.id}/ordered`)).data.counts
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <h1 class="page-title">{{ t('代发采购') }}</h1>
        <p class="page-sub">{{ t('买家已付款、需要你向供应商下单的订单。打开供应商链接，按规格和数量下单，收货地址填买家的地址；下单后点“已向供应商下单”，拿到物流单号后到订单里发货。请在付款后 {0} 小时内下单。', [hours]) }}</p>
      </div>
      <NRadioGroup v-model:value="status" size="small">
        <NRadioButton value="to_buy">{{ t('待采购') }} · {{ counts.to_buy }}</NRadioButton>
        <NRadioButton value="ordered">{{ t('已下单待发货') }} · {{ counts.ordered }}</NRadioButton>
      </NRadioGroup>
    </div>

    <div v-if="counts.late && status === 'to_buy'" class="late-bar">
      {{ t('{0} 个订单已超过 {1} 小时没有下单，买家在等发货，请优先处理。', [counts.late, hours]) }}
    </div>

    <template v-if="loading && !rows.length"><NCard v-for="n in 2" :key="n" size="small"><NSkeleton text :repeat="4" /></NCard></template>
    <NEmpty v-else-if="!rows.length" :description="status === 'to_buy' ? t('没有需要采购的订单') : t('没有已下单待发货的订单')" style="padding: 48px 0" />

    <NCard v-for="r in rows" :key="r.id" size="small" class="order" :class="{ late: r.late }">
      <template #header>
        <a class="order-name" @click="router.push({ name: 'order', params: { id: r.id } })">{{ r.name }}</a>
        <span class="meta">{{ formatDate(r.paid_at ?? r.placed_at) }}</span>
        <NTag v-if="r.late" size="small" type="primary" :bordered="false">{{ t('超时') }}</NTag>
        <NTag v-if="r.cod" size="small" :bordered="false">{{ t('货到付款') }}</NTag>
      </template>
      <template #header-extra><span class="meta" :class="{ urgent: r.late }">{{ waiting(r) }}</span></template>

      <div class="body">
        <div class="lines">
          <div v-for="(l, i) in r.lines" :key="i" class="line">
            <img v-if="l.image" :src="l.image" alt="" class="thumb" loading="lazy" />
            <div v-else class="thumb" />
            <div class="line-main">
              <div class="line-title">{{ l.title }}</div>
              <div class="line-sub">
                <span v-if="l.variant">{{ l.variant }}</span>
                <span v-if="l.sku" class="sku">SKU {{ l.sku }}</span>
              </div>
              <a v-if="l.supplier" class="supplier" :href="l.supplier.url" target="_blank" rel="noopener noreferrer">
                {{ t('打开供应商页面') }}{{ l.supplier.platform ? ` · ${platformLabel[l.supplier.platform] ?? l.supplier.platform}` : '' }} ↗
              </a>
              <span v-else class="line-sub">{{ t('不是采集的商品，请自行备货') }}</span>
            </div>
            <div class="qty">× {{ l.quantity }}</div>
            <div class="cost">{{ lineCost(l) === null ? t('无成本价') : t('成本 {0}', [lineCost(l)]) }}</div>
          </div>
        </div>

        <div class="ship">
          <div class="ship-head">
            <span>{{ t('收货地址') }}</span>
            <NButton size="tiny" quaternary type="primary" @click="copy(r.address)">{{ t('复制') }}</NButton>
          </div>
          <pre class="addr">{{ r.address }}</pre>
          <div v-if="r.shipping_method" class="meta">{{ t('买家选择：{0}', [r.shipping_method]) }}</div>
          <div v-if="r.supplier_order" class="bought">
            <div>{{ t('已下单 {0}', [formatDate(r.supplier_order.ordered_at)]) }}</div>
            <div v-if="r.supplier_order.ref">{{ t('供应商订单号：{0}', [r.supplier_order.ref]) }}</div>
            <div v-if="r.supplier_order.cost">{{ t('实际采购成本：{0}', [r.supplier_order.cost]) }}</div>
            <div v-if="r.supplier_order.note" class="meta">{{ r.supplier_order.note }}</div>
          </div>
        </div>
      </div>

      <template #action>
        <div class="actions">
          <template v-if="!r.supplier_order">
            <NButton size="small" type="primary" @click="openOrdered(r)">{{ t('已向供应商下单') }}</NButton>
          </template>
          <template v-else>
            <NButton size="small" type="primary" @click="router.push({ name: 'order', params: { id: r.id } })">{{ t('填物流单号并发货') }}</NButton>
            <NButton size="small" quaternary @click="openOrdered(r)">{{ t('修改') }}</NButton>
            <NButton size="small" quaternary @click="undo(r)">{{ t('撤销') }}</NButton>
          </template>
        </div>
      </template>
    </NCard>

    <NModal v-model:show="form.open" preset="card" :title="t('已向供应商下单')" style="max-width: 460px">
      <div class="form">
        <label>{{ t('供应商订单号（可选）') }}<NInput v-model:value="form.supplier_ref" maxlength="120" /></label>
        <label>{{ t('实际采购成本（可选，含运费）') }}<NInputNumber v-model:value="form.cost" :min="0" :precision="2" :placeholder="expectedCost ? t('预计 {0}', [expectedCost.toFixed(2)]) : ''" /></label>
        <label>{{ t('备注（可选）') }}<NInput v-model:value="form.note" type="textarea" maxlength="500" :autosize="{ minRows: 2, maxRows: 4 }" /></label>
      </div>
      <template #footer><div class="foot"><NButton @click="form.open = false">{{ t('取消') }}</NButton><NButton type="primary" :loading="form.saving" @click="saveOrdered">{{ t('保存') }}</NButton></div></template>
    </NModal>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.page > * { min-width: 0; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 760px; line-height: 1.6; }
.late-bar { padding: 10px 14px; border-radius: 8px; background: var(--brand-50, #ecfdf3); color: var(--brand-800, #065f46); font-size: 13px; font-weight: 500; }
.order.late { border-color: var(--brand-400, var(--border)); }
.order-name { font-weight: 600; cursor: pointer; margin-right: 10px; }
.order-name:hover { color: var(--brand-700); }
.meta { font-size: 12px; color: var(--ink-muted); font-weight: 400; margin-right: 8px; }
.meta.urgent { color: var(--brand-700); font-weight: 600; }
.body { display: grid; grid-template-columns: minmax(0, 1fr) 260px; gap: 20px; }
.lines { display: grid; gap: 10px; }
.line { display: grid; grid-template-columns: 52px minmax(0, 1fr) auto auto; gap: 12px; align-items: center; }
.thumb { width: 52px; height: 52px; border-radius: 6px; object-fit: cover; background: var(--surface-muted); }
.line-title { font-weight: 500; font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.line-sub { font-size: 12px; color: var(--ink-muted); display: flex; gap: 10px; flex-wrap: wrap; }
.sku { font-variant-numeric: tabular-nums; }
.supplier { font-size: 12px; color: var(--brand-700); text-decoration: none; }
.supplier:hover { text-decoration: underline; }
.qty { font-weight: 600; font-variant-numeric: tabular-nums; }
.cost { font-size: 12px; color: var(--ink-muted); white-space: nowrap; font-variant-numeric: tabular-nums; min-width: 72px; text-align: right; }
.ship { border-left: 1px solid var(--border); padding-left: 20px; display: grid; gap: 6px; align-content: start; }
.ship-head { display: flex; justify-content: space-between; align-items: center; font-size: 12px; color: var(--ink-muted); }
.addr { margin: 0; font-family: inherit; font-size: 13px; line-height: 1.6; white-space: pre-wrap; word-break: break-word; }
.bought { margin-top: 6px; padding-top: 8px; border-top: 1px solid var(--border); font-size: 12px; line-height: 1.7; }
.actions { display: flex; gap: 8px; flex-wrap: wrap; }
.form { display: grid; gap: 12px; }
.form label { display: grid; gap: 4px; font-size: 13px; }
.foot { display: flex; justify-content: flex-end; gap: 8px; }
@media (max-width: 760px) {
  .body { grid-template-columns: 1fr; }
  .ship { border-left: 0; padding-left: 0; border-top: 1px solid var(--border); padding-top: 12px; }
  .line { grid-template-columns: 44px minmax(0, 1fr) auto; }
  .cost { grid-column: 2 / -1; text-align: left; }
}
</style>
