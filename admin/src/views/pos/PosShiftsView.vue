<script setup lang="ts">
/**
 * 班次与对账: every cash shift on every register — when it opened and closed, sales by tender, refunds at the till,
 * and the drawer count (expected vs counted, over / short). A shift opens to its X report (still open) or Z report.
 */
import { computed, h, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { NCard, NDataTable, NTabs, NTab, NSelect, NTag, NDrawer, NDrawerContent, NButton, NIcon, useMessage, type DataTableColumns } from 'naive-ui'
import { PrintOutline } from '@vicons/ionicons5'
import { errorMessage } from '@/api/http'
import EmptyState from '@/components/EmptyState.vue'
import { listShifts, listRegisters, getShift, printHtml, type ShiftReport, type PosRegister } from '@/api/pos'
import { t } from '@/i18n'

const route = useRoute()
const message = useMessage()
const rows = ref<ShiftReport[]>([])
const registers = ref<PosRegister[]>([])
const loading = ref(false)
const status = ref<'all' | 'open' | 'closed'>('all')
const registerId = ref<number | null>(null)
const pagination = ref({ page: 1, pageSize: 20, itemCount: 0 })
const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleString([], { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—')

function diffTag(r: ShiftReport) {
  if (r.difference === null) return h('span', { style: 'color:var(--ink-muted)' }, '—')
  const d = Number(r.difference)
  return h(NTag, { size: 'small', bordered: false, type: d === 0 ? 'success' : d < 0 ? 'error' : 'default' },
    { default: () => (d === 0 ? t('账实相符') : `${d > 0 ? t('长款') : t('短款')} ${Math.abs(d).toFixed(2)}`) })
}

const columns: DataTableColumns<ShiftReport> = [
  { title: t('收银机'), key: 'register', minWidth: 160, render: (r) => h('div', [h('div', { style: 'font-weight:600' }, r.register?.name ?? '—'), h('div', { style: 'color:var(--ink-muted);font-size:12px' }, r.location?.name ?? '')]) },
  { title: t('收银员'), key: 'user', width: 110, render: (r) => r.user ?? '—' },
  { title: t('开班'), key: 'opened_at', width: 120, render: (r) => fmt(r.opened_at) },
  { title: t('交班'), key: 'closed_at', width: 120, render: (r) => (r.closed_at ? fmt(r.closed_at) : h(NTag, { size: 'small', bordered: false, type: 'success' }, { default: () => t('进行中') })) },
  { title: t('订单数'), key: 'orders', width: 80, align: 'right', render: (r) => r.totals.orders },
  { title: t('销售额'), key: 'gross', width: 110, align: 'right', render: (r) => r.totals.gross },
  { title: t('应有现金'), key: 'expected', width: 110, align: 'right', render: (r) => r.expected_cash },
  { title: t('实点现金'), key: 'counted', width: 110, align: 'right', render: (r) => r.counted_cash ?? '—' },
  { title: t('差额'), key: 'difference', width: 130, render: diffTag },
]

async function load() {
  loading.value = true
  try {
    const res = await listShifts({ status: status.value === 'all' ? null : status.value, register_id: registerId.value, page: pagination.value.page })
    rows.value = res.data
    pagination.value.itemCount = res.meta.total
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
watch([status, registerId], () => { pagination.value.page = 1; load() })

const detail = ref<ShiftReport | null>(null)
async function open(id: number) {
  try { detail.value = await getShift(id) } catch (e) { message.error(errorMessage(e)) }
}
const rowsOf = computed(() => detail.value ? [
  [t('备用金'), detail.value.opening_cash],
  [t('现金收入（已扣找零）'), detail.value.totals.cash],
  [t('刷卡'), detail.value.totals.card],
  [t('其他'), detail.value.totals.other],
  [t('退款合计'), detail.value.totals.refunds],
  [t('其中现金退款'), detail.value.totals.cash_refunds],
  [t('折扣'), detail.value.totals.discounts],
  [t('税费'), detail.value.totals.tax],
] : [])

const esc = (s: unknown) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string))
function printReport() {
  const r = detail.value
  if (!r) return
  const line = (a: string, b: string | number) => `<tr><td>${esc(a)}</td><td style="text-align:right">${esc(b)}</td></tr>`
  printHtml(`<!doctype html><html><head><meta charset="utf-8"><title>${esc(r.kind)} · ${esc(r.register?.name)}</title>
    <style>@page{size:80mm auto;margin:0}body{font:12px/1.4 -apple-system,"Segoe UI",Arial,"PingFang SC","Microsoft YaHei",sans-serif;color:#000;margin:0}
    .w{width:72mm;margin:0 auto;padding:4mm 0}h1{font-size:15px;text-align:center;margin:0 0 2mm}table{width:100%;border-collapse:collapse}td{padding:.6mm 0}
    hr{border:0;border-top:1px dashed #000;margin:2mm 0}.b td{font-weight:700;font-size:13px}</style></head><body><div class="w">
    <h1>${r.kind === 'Z' ? esc(t('交班报表（Z）')) : esc(t('班中报表（X）'))}</h1>
    <table>${line(t('收银机'), `${r.register?.name ?? ''} · ${r.location?.name ?? ''}`)}${line(t('收银员'), r.user ?? '—')}${line(t('开班'), fmt(r.opened_at))}${line(t('交班'), fmt(r.closed_at))}</table><hr>
    <table>${line(t('订单数'), r.totals.orders)}${line(t('件数'), r.totals.items)}${line(t('销售额'), r.totals.gross)}${rowsOf.value.map(([a, b]) => line(a, b)).join('')}</table><hr>
    <table class="b">${line(t('应有现金'), r.expected_cash)}${line(t('实点现金'), r.counted_cash ?? '—')}${line(t('差额'), r.difference ?? '—')}</table>
    ${r.note ? `<hr><div>${esc(r.note)}</div>` : ''}</div></body></html>`)
}

onMounted(async () => {
  registers.value = await listRegisters().catch(() => [])
  await load()
  if (route.query.shift) open(Number(route.query.shift))
})
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <div class="eyebrow">POS</div>
        <h1 class="page-title">{{ t('班次与对账') }}</h1>
        <p class="page-sub">{{ t('每个班次的收款、退款和钱箱清点，交班时自动生成 Z 报表。') }}</p>
      </div>
    </div>
    <NCard content-style="padding: 0">
      <div class="toolbar">
        <NTabs v-model:value="status" type="line" size="small" style="flex: 1">
          <NTab name="all">{{ t('全部') }}</NTab>
          <NTab name="open">{{ t('进行中') }}</NTab>
          <NTab name="closed">{{ t('已交班') }}</NTab>
        </NTabs>
        <NSelect v-model:value="registerId" size="small" clearable :placeholder="t('全部收银机')" style="width: 200px"
          :options="registers.map((r) => ({ label: `${r.name} · ${r.location?.name ?? ''}`, value: r.id }))" />
      </div>
      <NDataTable
        remote :columns="columns" :data="rows" :loading="loading" :bordered="false" :pagination="pagination" :scroll-x="1000"
        :row-props="(r: ShiftReport) => ({ style: 'cursor:pointer', onClick: () => open(r.id) })"
        @update:page="(p: number) => { pagination.page = p; load() }"
      >
        <template #empty>
          <EmptyState :title="t('还没有班次')" :text="t('在收银台开班后，班次和对账记录会出现在这里。')" />
        </template>
      </NDataTable>
    </NCard>

    <NDrawer :show="!!detail" :width="440" placement="right" @update:show="(v: boolean) => !v && (detail = null)">
      <NDrawerContent v-if="detail" :title="detail.kind === 'Z' ? t('交班报表（Z）') : t('班中报表（X）')" closable>
        <div class="head">
          <div class="strong">{{ detail.register?.name }} · {{ detail.location?.name }}</div>
          <div class="muted small">{{ detail.user ?? '—' }} · {{ fmt(detail.opened_at) }} → {{ detail.closed_at ? fmt(detail.closed_at) : t('进行中') }}</div>
        </div>
        <div class="kpis">
          <div><div class="muted small">{{ t('订单数') }}</div><div class="kpi">{{ detail.totals.orders }}</div></div>
          <div><div class="muted small">{{ t('件数') }}</div><div class="kpi">{{ detail.totals.items }}</div></div>
          <div><div class="muted small">{{ t('销售额') }}</div><div class="kpi">{{ detail.totals.gross }}</div></div>
        </div>
        <table class="rep">
          <tr v-for="[a, b] in rowsOf" :key="a"><td>{{ a }}</td><td class="num">{{ b }}</td></tr>
          <tr class="strong-row"><td>{{ t('应有现金') }}</td><td class="num">{{ detail.expected_cash }}</td></tr>
          <tr class="strong-row"><td>{{ t('实点现金') }}</td><td class="num">{{ detail.counted_cash ?? '—' }}</td></tr>
          <tr class="strong-row"><td>{{ t('差额') }}</td><td class="num">{{ detail.difference ?? '—' }}</td></tr>
        </table>
        <template v-if="detail.top_products.length">
          <div class="sub">{{ t('畅销商品') }}</div>
          <div v-for="p in detail.top_products" :key="p.title + p.sku" class="top">
            <span class="ellipsis">{{ p.title }}</span><span class="muted">× {{ p.quantity }}</span><span class="num">{{ p.revenue }}</span>
          </div>
        </template>
        <p v-if="detail.note" class="note">{{ detail.note }}</p>
        <template #footer>
          <NButton secondary @click="printReport"><template #icon><NIcon><PrintOutline /></NIcon></template>{{ t('打印报表') }}</NButton>
        </template>
      </NDrawerContent>
    </NDrawer>
  </div>
</template>

<style scoped>
.page-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
.toolbar { display: flex; align-items: center; gap: 16px; padding: 8px 16px; }
.head { margin-bottom: 14px; }
.kpis { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 14px; }
.kpis > div { border: 1px solid var(--border); border-radius: 8px; padding: 10px 12px; }
.kpi { font-size: 18px; font-weight: 700; font-variant-numeric: tabular-nums; }
.rep { width: 100%; border-collapse: collapse; }
.rep td { padding: 6px 0; border-bottom: 1px solid var(--border); }
.rep .num { text-align: right; font-variant-numeric: tabular-nums; }
.strong-row td { font-weight: 600; color: var(--brand-800); }
.sub { font-weight: 600; margin: 18px 0 6px; }
.top { display: grid; grid-template-columns: 1fr auto 90px; gap: 8px; padding: 4px 0; font-size: 13px; }
.top .num { text-align: right; }
.note { background: var(--surface-muted); border-radius: 6px; padding: 8px 10px; margin-top: 14px; font-size: 13px; }
.strong { font-weight: 600; }
.muted { color: var(--ink-muted); }
.small { font-size: 12px; }
.ellipsis { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
</style>
