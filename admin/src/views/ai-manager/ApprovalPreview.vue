<script setup lang="ts">
/** What an approval request will change, written out per tool (old → new price, discount, PO lines, the draft text…); raw JSON as a fallback. */
import { computed, ref } from 'vue'
import { t } from '@/i18n'
import type { Action } from './labels'

const props = defineProps<{ action: Action }>()
const showJson = ref(false)
const i = computed(() => (props.action.input ?? {}) as Record<string, any>)   // eslint-disable-line @typescript-eslint/no-explicit-any
const date = (s: unknown) => (typeof s === 'string' && s ? new Date(s).toLocaleString(undefined, { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '')
const count = (v: unknown) => (Array.isArray(v) ? v.length : 0)

/** Short facts shown as "label: value" */
const facts = computed<{ k: string; v: string }[]>(() => {
  const x = i.value
  const f = (k: string, v: unknown) => (v === undefined || v === null || v === '' ? null : { k, v: String(v) })
  const rows = (() => {
    switch (props.action.tool) {
      case 'set_market_price': return [
        f(t('价格'), x.current_price !== undefined ? `${x.current_price} → ${x.price} ${x.currency ?? ''}` : `${x.price} ${x.currency ?? ''}`),
        f(t('调价后毛利'), x.new_margin_pct !== undefined ? `${x.new_margin_pct}%` : null),
        f(t('变动'), x.change_pct !== undefined ? `${x.change_pct > 0 ? '+' : ''}${x.change_pct}%` : null),
        f(t('变体 / 市场'), `#${x.variant_id} / #${x.market_id}`),
      ]
      case 'create_sale': return [
        f(t('折扣'), x.percent !== undefined ? `${x.percent}% off` : null), f(t('名称'), x.title),
        f(t('商品'), count(x.product_ids) ? t('{0} 个商品', [count(x.product_ids)]) : null),
        f(t('分类'), count(x.collection_ids) ? t('{0} 个分类', [count(x.collection_ids)]) : null),
        f(t('时间'), `${date(x.starts_at) || t('现在')} – ${date(x.ends_at)}`),
      ]
      case 'create_discount_code': return [
        f(t('折扣码'), x.code), f(t('优惠'), x.type === 'percentage' ? `${x.value}%` : x.value),
        f(t('最低消费'), x.min_subtotal), f(t('可用次数'), x.usage_limit), f(t('截止'), date(x.ends_at)),
      ]
      case 'draft_purchase_order': return [f(t('供应商'), x.supplier_id ? `#${x.supplier_id}` : null), f(t('合计'), x.total)]
      case 'send_purchase_order': return [
        f(t('采购单'), x.po?.name ?? (x.purchase_order_id ? `#${x.purchase_order_id}` : null)), f(t('供应商'), x.po?.supplier),
        f(t('合计'), x.po?.total), f(t('行数'), x.po?.lines),
      ]
      case 'draft_customer_message': return [f(t('收件人'), x.to), f(t('主题'), x.subject), f(t('订单'), x.order_id ? `#${x.order_id}` : null)]
      case 'make_social_video': return [
        f(t('商品'), x.preview?.product ?? (x.product_id ? `#${x.product_id}` : null)), f(t('镜头'), x.preview?.shots), f(t('时长'), x.preview?.seconds ? t('{0} 秒', [x.preview.seconds]) : null),
        f(t('花费'), x.preview?.shots ? t('{0} 次 Klipmill 图生视频', [x.preview.shots]) : null),
      ]
      case 'post_social_video': return [
        f(t('视频'), x.preview?.video ?? (x.video_id ? `#${x.video_id}` : null)), f(t('账号'), Array.isArray(x.preview?.accounts) ? x.preview.accounts.join('、') : null),
        f(t('时间'), x.scheduled_at ? date(x.scheduled_at) : t('马上')),
      ]
      case 'moderate_review': return [f(t('评论'), `#${x.review_id}`), f(t('改为'), x.status === 'hidden' ? t('隐藏') : t('发布'))]
      case 'retire_product': case 'hold_order': case 'release_order_hold': case 'send_payment_reminder': case 'publish_product':
        return [f(t('商品'), x.product_id ? `#${x.product_id}` : null), f(t('订单'), x.order_id ? `#${x.order_id}` : null), f(t('审核池'), x.item_id ? `#${x.item_id}` : null)]
      default: return Object.entries(x).filter(([, v]) => v !== null && typeof v !== 'object' && String(v).length <= 120).slice(0, 6).map(([k, v]) => f(k, v))
    }
  })()
  return rows.filter((r): r is { k: string; v: string } => r !== null)
})
/** Longer text the merchant should read before approving */
const quote = computed<string | null>(() => {
  const x = i.value
  if (props.action.tool.startsWith('reply_review')) return x.reply ?? null
  if (props.action.tool === 'draft_customer_message') return x.body ?? null
  if (props.action.tool === 'draft_purchase_order') return x.note ?? null
  if (props.action.tool === 'post_social_video') return x.caption ?? null
  return null
})
const lines = computed(() => (props.action.tool === 'draft_purchase_order' && Array.isArray(i.value.lines) ? i.value.lines as { variant_id: number; quantity: number }[] : []))
const answers = computed(() => (props.action.tool === 'answer_questions' && Array.isArray(i.value.answers) ? i.value.answers as { question_id: number; question?: string; answer: string }[] : []))
</script>

<template>
  <div class="preview">
    <dl v-if="facts.length" class="facts">
      <template v-for="r in facts" :key="r.k"><dt>{{ r.k }}</dt><dd>{{ r.v }}</dd></template>
    </dl>
    <blockquote v-if="quote" class="quote">{{ quote }}</blockquote>
    <table v-if="lines.length" class="lines">
      <thead><tr><th>{{ t('变体') }}</th><th>{{ t('数量') }}</th></tr></thead>
      <tbody><tr v-for="l in lines" :key="l.variant_id"><td>#{{ l.variant_id }}</td><td>{{ l.quantity }}</td></tr></tbody>
    </table>
    <ol v-if="answers.length" class="answers">
      <li v-for="a in answers" :key="a.question_id"><span v-if="a.question" class="muted">{{ a.question }}</span><div>{{ a.answer }}</div></li>
    </ol>
    <button class="json-toggle" @click="showJson = !showJson">{{ showJson ? t('收起原始数据') : t('原始数据') }}</button>
    <pre v-if="showJson" class="json">{{ JSON.stringify(action.input, null, 2) }}</pre>
  </div>
</template>

<style scoped>
.preview { display: grid; gap: 8px; font-size: 13px; min-width: 0; }
.facts { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 4px 12px; margin: 0; }
.facts dt { color: var(--ink-muted); }
.facts dd { margin: 0; word-break: break-word; }
.quote { margin: 0; padding: 8px 12px; border-left: 3px solid var(--brand-500); background: var(--brand-50); border-radius: 0 6px 6px 0; white-space: pre-wrap; line-height: 1.6; }
.lines { border-collapse: collapse; width: auto; }
.lines th, .lines td { border-bottom: 1px solid var(--border); padding: 4px 16px 4px 0; text-align: left; font-weight: 400; }
.lines th { color: var(--ink-muted); font-size: 12px; }
.answers { margin: 0; padding-left: 18px; display: grid; gap: 6px; }
.muted { color: var(--ink-muted); font-size: 12px; }
.json-toggle { justify-self: start; background: none; border: 0; padding: 0; color: var(--brand-700); font-size: 12px; cursor: pointer; }
.json { margin: 0; padding: 8px 10px; background: #fafafa; border: 1px solid var(--border); border-radius: 6px; font-size: 12px; max-height: 260px; overflow: auto; white-space: pre-wrap; word-break: break-word; }
</style>
