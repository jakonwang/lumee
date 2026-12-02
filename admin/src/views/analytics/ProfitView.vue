<script setup lang="ts">
/**
 * Analytics › Profit (利润台账): what the store really made. Net sales minus goods (cost at the time of sale), payment
 * fees, shipping, a reserve for returns, ad spend and AI spend; by product and by country site. The cost settings
 * (fees, shipping per order, return reserve) are edited here.
 */
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { NAlert, NButton, NCard, NEmpty, NInputNumber, NModal, NRadioButton, NRadioGroup, NSkeleton, useMessage } from 'naive-ui'
import { useRouter } from 'vue-router'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'

interface Row {
  key: string | number; label: string; product_id?: number | null; orders: number; units: number
  revenue: string; goods: string; fees: string; shipping: string; reserve: string; contribution: string; contribution_margin: number | null
  ads: string; after_ads: string
}
interface Totals extends Row { ai: string; profit: string; profit_margin: number | null }
interface Settings { payment_fee_pct: number; payment_fee_fixed: number; shipping_cost_per_order: number; return_reserve_pct: number }
interface Report { currency: string; range: [string, string]; settings: Settings; totals: Totals; products: Row[]; markets: Row[]; notes: string[] }

const message = useMessage()
const router = useRouter()
const loading = ref(true)
const data = ref<Report | null>(null)
const days = ref<'7' | '30' | '90'>('30')
const tab = ref<'products' | 'markets'>('products')

async function load() {
  loading.value = true
  try {
    data.value = (await http.get('/profit', { params: { days: days.value } })).data
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(days, load)

const money = (v: string | null | undefined) => (v == null ? '—' : `${data.value?.currency ?? ''} ${Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`)
const neg = (v: string) => Number(v) < 0
const pct = (v: number | null) => (v === null ? '—' : `${v}%`)

const tiles = computed(() => {
  const x = data.value?.totals
  if (!x) return []
  return [
    { label: t('净销售额'), value: money(x.revenue), foot: t('{0} 单，扣除税费和退款', [x.orders]) },
    { label: t('贡献利润'), value: money(x.contribution), foot: t('扣除商品成本、手续费、运费和退货预留后，利润率 {0}', [pct(x.contribution_margin)]), bad: neg(x.contribution) },
    { label: t('广告和 AI 花费'), value: money(String(Number(x.ads) + Number(x.ai))), foot: t('广告 {0} · AI {1}', [money(x.ads), money(x.ai)]) },
    { label: t('净利润'), value: money(x.profit), foot: t('利润率 {0}', [pct(x.profit_margin)]), bad: neg(x.profit), main: true },
  ]
})
// The waterfall: from net sales to profit
const steps = computed(() => {
  const x = data.value?.totals
  if (!x) return []
  const base = Math.max(1, Math.abs(Number(x.revenue)))
  return [
    { label: t('净销售额'), value: x.revenue, plus: true },
    { label: t('商品成本'), value: x.goods },
    { label: t('支付手续费'), value: x.fees },
    { label: t('运费成本'), value: x.shipping },
    { label: t('退货预留'), value: x.reserve },
    { label: t('广告花费'), value: x.ads },
    { label: t('AI 花费'), value: x.ai },
    { label: t('净利润'), value: x.profit, plus: true, total: true },
  ].map((s) => ({ ...s, width: Math.min(100, Math.abs(Number(s.value)) / base * 100) }))
})
const rows = computed(() => data.value?.[tab.value] ?? [])

// Cost settings
const edit = reactive({ open: false, saving: false, form: null as Settings | null })
function openSettings() {
  if (!data.value) return
  edit.form = { ...data.value.settings }
  edit.open = true
}
async function saveSettings() {
  if (!edit.form) return
  edit.saving = true
  try {
    await http.put('/profit/settings', edit.form)
    edit.open = false
    message.success(t('已保存'))
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    edit.saving = false
  }
}
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <h1 class="page-title">{{ t('利润') }}</h1>
        <p class="page-sub">{{ t('真正赚到的钱：销售额扣掉商品成本、支付手续费、运费、退货预留、广告和 AI 花费。商品成本按下单当时的成本价计算。') }}</p>
      </div>
      <div class="actions">
        <NRadioGroup v-model:value="days" size="small">
          <NRadioButton value="7">{{ t('近 7 天') }}</NRadioButton>
          <NRadioButton value="30">{{ t('近 30 天') }}</NRadioButton>
          <NRadioButton value="90">{{ t('近 90 天') }}</NRadioButton>
        </NRadioGroup>
        <NButton size="small" secondary type="primary" :disabled="!data" @click="openSettings">{{ t('成本设置') }}</NButton>
      </div>
    </div>

    <template v-if="loading && !data"><NCard v-for="n in 3" :key="n" size="small"><NSkeleton text :repeat="3" /></NCard></template>
    <template v-else-if="data">
      <div class="tiles">
        <NCard v-for="it in tiles" :key="it.label" size="small" :class="{ main: it.main }">
          <div class="tile-label">{{ it.label }}</div>
          <div class="tile-value" :class="{ bad: it.bad }">{{ it.value }}</div>
          <div class="tile-foot">{{ it.foot }}</div>
        </NCard>
      </div>

      <NAlert v-if="data.notes.length" type="warning" :bordered="false" :title="t('注意')">
        <ul class="notes"><li v-for="(n, i) in data.notes" :key="i">{{ n }}</li></ul>
      </NAlert>

      <NCard v-if="data.totals.orders" size="small" :title="t('钱去了哪里')">
        <div v-for="s in steps" :key="s.label" class="step" :class="{ total: s.total }">
          <span class="step-label">{{ s.label }}</span>
          <span class="step-bar"><i :class="{ plus: s.plus, bad: neg(s.value) }" :style="{ width: s.width + '%' }" /></span>
          <span class="step-value" :class="{ bad: neg(s.value) }">{{ s.plus ? '' : '−' }}{{ money(s.value) }}</span>
        </div>
      </NCard>

      <NCard size="small" content-style="padding: 0">
        <div class="tabs">
          <NRadioGroup v-model:value="tab" size="small">
            <NRadioButton value="products">{{ t('按商品') }}</NRadioButton>
            <NRadioButton value="markets">{{ t('按国家站点') }}</NRadioButton>
          </NRadioGroup>
          <span class="muted">{{ tab === 'products' ? t('按贡献利润从高到低；红色表示卖一单亏一单') : t('国家站点的广告花费只包含按国家记录的部分') }}</span>
        </div>
        <div class="table-wrap">
          <table v-if="rows.length" class="tbl">
            <thead>
              <tr>
                <th>{{ tab === 'products' ? t('商品') : t('国家站点') }}</th>
                <th class="r">{{ t('件数') }}</th><th class="r">{{ t('净销售额') }}</th><th class="r">{{ t('商品成本') }}</th>
                <th class="r">{{ t('手续费') }}</th><th class="r">{{ t('运费') }}</th><th class="r">{{ t('退货预留') }}</th>
                <th class="r">{{ t('贡献利润') }}</th><th class="r">{{ t('利润率') }}</th>
                <th v-if="tab === 'markets'" class="r">{{ t('广告') }}</th><th v-if="tab === 'markets'" class="r">{{ t('扣广告后') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in rows" :key="r.key" :class="{ losing: neg(r.contribution) }">
                <td class="name">
                  <a v-if="r.product_id" @click="router.push({ name: 'product-edit', params: { id: r.product_id } })">{{ r.label }}</a>
                  <template v-else>{{ r.label }}</template>
                </td>
                <td class="r">{{ r.units }}</td>
                <td class="r">{{ money(r.revenue) }}</td>
                <td class="r">{{ money(r.goods) }}</td>
                <td class="r">{{ money(r.fees) }}</td>
                <td class="r">{{ money(r.shipping) }}</td>
                <td class="r">{{ money(r.reserve) }}</td>
                <td class="r strong" :class="{ bad: neg(r.contribution) }">{{ money(r.contribution) }}</td>
                <td class="r" :class="{ bad: neg(r.contribution) }">{{ pct(r.contribution_margin) }}</td>
                <td v-if="tab === 'markets'" class="r">{{ money(r.ads) }}</td>
                <td v-if="tab === 'markets'" class="r" :class="{ bad: neg(r.after_ads) }">{{ money(r.after_ads) }}</td>
              </tr>
            </tbody>
          </table>
          <NEmpty v-else :description="t('这段时间还没有已付款订单')" style="padding: 32px 0" />
        </div>
      </NCard>
      <p class="muted">
        {{ t('当前设置：支付手续费 {0}% + {1}，每单运费成本 {2}，退货预留 {3}%。', [data.settings.payment_fee_pct, money(String(data.settings.payment_fee_fixed)), money(String(data.settings.shipping_cost_per_order)), data.settings.return_reserve_pct]) }}
      </p>
    </template>

    <NModal v-model:show="edit.open" preset="card" :title="t('成本设置')" style="max-width: 480px">
      <div v-if="edit.form" class="form">
        <label>{{ t('支付手续费（%）') }}<NInputNumber v-model:value="edit.form.payment_fee_pct" :min="0" :max="20" :precision="2" :step="0.1" /></label>
        <label>{{ t('每笔固定手续费（{0}）', [data?.currency]) }}<NInputNumber v-model:value="edit.form.payment_fee_fixed" :min="0" :max="10" :precision="2" :step="0.05" /></label>
        <label>{{ t('每单运费成本（{0}）', [data?.currency]) }}<NInputNumber v-model:value="edit.form.shipping_cost_per_order" :min="0" :max="1000" :precision="2" :step="0.5" /></label>
        <label>{{ t('退货预留（净销售额的 %）') }}<NInputNumber v-model:value="edit.form.return_reserve_pct" :min="0" :max="50" :precision="1" :step="0.5" /></label>
        <p class="muted">{{ t('运费成本填你实际付给物流或供应商的钱（一件代发通常是供应商的运费），不是向买家收的运费。手续费只算在线支付的订单；到店自提的订单不算运费。') }}</p>
      </div>
      <template #footer><div class="foot"><NButton @click="edit.open = false">{{ t('取消') }}</NButton><NButton type="primary" :loading="edit.saving" @click="saveSettings">{{ t('保存') }}</NButton></div></template>
    </NModal>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.page > * { min-width: 0; }   /* the wide table scrolls inside its card instead of widening the page */
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 720px; }
.actions { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; }
.tiles .main { border-color: var(--brand-300, var(--border)); }
.tile-label { font-size: 13px; color: var(--ink-muted); }
.tile-value { font-family: var(--font-display); font-size: 24px; font-weight: 700; margin: 6px 0; font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tile-foot { font-size: 12px; color: var(--ink-muted); line-height: 1.5; }
.bad { color: var(--danger); }
.notes { margin: 0; padding-left: 18px; line-height: 1.7; }
.step { display: grid; grid-template-columns: 96px 1fr 140px; gap: 12px; align-items: center; padding: 5px 0; font-size: 13px; }
.step.total { border-top: 1px solid var(--border); margin-top: 4px; padding-top: 9px; font-weight: 600; }
.step-label { color: var(--ink-muted); }
.step.total .step-label { color: inherit; }
.step-bar { height: 10px; background: var(--surface-muted); border-radius: 5px; overflow: hidden; }
.step-bar i { display: block; height: 100%; background: var(--ink-muted); opacity: 0.35; border-radius: 5px; }
.step-bar i.plus { background: var(--brand-600, var(--brand-700)); opacity: 1; }
.step-bar i.bad { background: var(--danger); opacity: 1; }
.step-value { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.tabs { padding: 12px 16px; border-bottom: 1px solid var(--border); display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
.table-wrap { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
.tbl th { text-align: left; font-weight: 500; color: var(--ink-muted); padding: 8px 12px; background: var(--surface-muted); white-space: nowrap; }
.tbl td { padding: 8px 12px; border-top: 1px solid var(--border); font-variant-numeric: tabular-nums; white-space: nowrap; }
.tbl .r { text-align: right; }
.tbl .strong { font-weight: 600; }
.tbl .name { font-weight: 500; max-width: 280px; overflow: hidden; text-overflow: ellipsis; }
.tbl .name a { cursor: pointer; color: inherit; }
.tbl .name a:hover { color: var(--brand-700); }
.muted { color: var(--ink-muted); font-size: 12px; line-height: 1.6; }
.form { display: grid; gap: 12px; }
.form label { display: grid; gap: 4px; font-size: 13px; }
.foot { display: flex; justify-content: flex-end; gap: 8px; }
@media (max-width: 640px) { .step { grid-template-columns: 80px 1fr 110px; } }
</style>
