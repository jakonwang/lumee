<script setup lang="ts">
/** One stock transfer: what moves where, ship it, receive all or part of it, or cancel. */
import { computed, onMounted, ref } from 'vue'
import { useRoute, RouterLink } from 'vue-router'
import { NButton, NCard, NIcon, NInputNumber, NPopconfirm, NSpin, NTag, useMessage } from 'naive-ui'
import { ArrowBackOutline } from '@vicons/ionicons5'
import { errorMessage } from '@/api/http'
import { getTransfer, receiveTransfer, transferAction, type StockTransfer, type TransferStatus } from '@/api/transfers'
import { dateLocale, t } from '@/i18n'

const route = useRoute()
const message = useMessage()
const tr = ref<StockTransfer | null>(null)
const busy = ref(false)
const arriving = ref<Record<number, number>>({})

const statusLabels: Record<TransferStatus, string> = { draft: t('草稿'), in_transit: t('运输中'), received: t('已收货'), cancelled: t('已取消') }
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString(dateLocale) : '—')
const open = (i: { quantity: number; received: number }) => Math.max(0, i.quantity - i.received)

function fill(t0: StockTransfer) {
  tr.value = t0
  arriving.value = Object.fromEntries((t0.items ?? []).map((i) => [i.variant_id, open(i)]))
}

async function load() {
  busy.value = true
  try {
    fill(await getTransfer(Number(route.params.id)))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

async function run(fn: () => Promise<StockTransfer>, done: string) {
  busy.value = true
  try {
    fill(await fn())
    message.success(done)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

const id = computed(() => tr.value?.id ?? 0)
const ship = () => run(() => transferAction(id.value, 'ship'), t('已发出，库存已从调出地点扣减'))
const cancel = () => run(() => transferAction(id.value, 'cancel'), t('调拨单已取消'))
const receiveAll = () => run(() => receiveTransfer(id.value), t('已全部收货'))
const receivePart = () => run(() => receiveTransfer(id.value, Object.entries(arriving.value).map(([v, q]) => ({ variant_id: Number(v), quantity: q || 0 }))), t('已收货，库存已加到调入地点'))

const steps = computed(() => {
  const s = tr.value
  if (!s) return []
  return [
    { label: t('创建'), at: s.created_at, done: true },
    { label: t('发出'), at: s.shipped_at, done: s.status === 'in_transit' || s.status === 'received' },
    { label: t('收货'), at: s.received_at, done: s.status === 'received' },
  ]
})

onMounted(load)
</script>

<template>
  <div>
    <RouterLink :to="{ name: 'transfers' }" class="back"><NIcon><ArrowBackOutline /></NIcon> {{ t('库存调拨') }}</RouterLink>
    <NSpin :show="busy">
      <template v-if="tr">
        <div class="head">
          <div>
            <h1 class="page-title">
              {{ tr.name }}
              <NTag size="small" :bordered="false" :type="tr.status === 'received' ? 'success' : 'default'">{{ statusLabels[tr.status] }}</NTag>
              <NTag v-if="tr.created_by === 'AI 店长'" size="small" :bordered="false" type="success">{{ t('AI 店长起草') }}</NTag>
            </h1>
            <p class="page-sub route">{{ tr.from?.name }} <span class="arrow">→</span> {{ tr.to?.name }} · {{ t('共 {0} 件', [tr.units]) }}</p>
          </div>
          <div class="actions">
            <NPopconfirm v-if="tr.status === 'draft' || tr.status === 'in_transit'" @positive-click="cancel">
              <template #trigger><NButton quaternary>{{ t('取消调拨') }}</NButton></template>
              {{ tr.status === 'in_transit' ? t('取消后，还没收到的货会退回调出地点的库存。') : t('取消这张调拨单？') }}
            </NPopconfirm>
            <NPopconfirm v-if="tr.status === 'draft'" @positive-click="ship">
              <template #trigger><NButton type="primary">{{ t('发出') }}</NButton></template>
              {{ t('发出后，这些商品会从「{0}」的库存中扣除。', [tr.from?.name ?? '']) }}
            </NPopconfirm>
            <template v-if="tr.status === 'in_transit'">
              <NButton @click="receivePart">{{ t('按填写数量收货') }}</NButton>
              <NButton type="primary" @click="receiveAll">{{ t('全部收货') }}</NButton>
            </template>
          </div>
        </div>

        <div class="steps">
          <div v-for="s in steps" :key="s.label" class="step" :class="{ done: s.done }">
            <span class="dot" /><div><div class="sl">{{ s.label }}</div><div class="muted">{{ s.done ? when(s.at) : '—' }}</div></div>
          </div>
        </div>

        <NCard :title="t('调拨清单')" size="small">
          <table class="tbl">
            <thead>
              <tr>
                <th>{{ t('商品') }}</th><th class="num">{{ t('数量') }}</th><th class="num">{{ t('已收') }}</th>
                <th class="num">{{ t('调出地点现有') }}</th><th class="num">{{ t('调入地点现有') }}</th>
                <th v-if="tr.status === 'in_transit'" class="num">{{ t('本次收到') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="i in tr.items" :key="i.variant_id">
                <td>{{ i.title }}<div v-if="i.sku" class="muted">{{ i.sku }}</div></td>
                <td class="num">{{ i.quantity }}</td>
                <td class="num" :class="{ ok: i.received >= i.quantity }">{{ i.received }}</td>
                <td class="num">{{ i.from_available }}</td>
                <td class="num">{{ i.to_available }}</td>
                <td v-if="tr.status === 'in_transit'" class="num">
                  <NInputNumber v-model:value="arriving[i.variant_id]" :min="0" :max="open(i)" size="small" style="width: 100px" :disabled="!open(i)" />
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="tr.note" class="note">{{ tr.note }}</p>
        </NCard>
      </template>
    </NSpin>
  </div>
</template>

<style scoped>
.back { display: inline-flex; align-items: center; gap: 4px; font-size: 13px; color: var(--ink-muted); margin-bottom: 8px; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { display: flex; align-items: center; gap: 8px; }
.route .arrow { color: var(--brand-500); }
.actions { display: flex; gap: 8px; flex-wrap: wrap; }
.steps { display: flex; gap: 28px; margin: 8px 0 16px; flex-wrap: wrap; }
.step { display: flex; gap: 8px; align-items: flex-start; font-size: 13px; color: var(--ink-muted); }
.step .dot { width: 10px; height: 10px; border-radius: 50%; border: 2px solid var(--border); margin-top: 4px; }
.step.done { color: var(--ink); }
.step.done .dot { border-color: var(--brand-500); background: var(--brand-500); }
.sl { font-weight: 500; }
.muted { color: var(--ink-muted); font-size: 12px; }
.tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
.tbl th { text-align: left; font-weight: 500; color: var(--ink-muted); padding: 8px; border-bottom: 1px solid var(--border); }
.tbl td { padding: 10px 8px; border-bottom: 1px solid var(--border); }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.tbl th.num { text-align: right; }
.ok { color: var(--brand-500); font-weight: 600; }
.note { margin: 12px 0 0; font-size: 13px; color: var(--ink-muted); white-space: pre-wrap; }
</style>
