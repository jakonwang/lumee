<script setup lang="ts">
/**
 * AI manager › Business goals (经营目标): the owner sets a monthly profit target, a margin floor, the ad and AI budgets
 * and a focus; the page shows what that means per month and per day (orders, visitors, paid vs organic), this month's
 * pace, the main bottlenecks and the quotas the AI manager works to today.
 */
import { computed, onMounted, reactive, ref } from 'vue'
import { NButton, NCard, NInput, NInputNumber, NSkeleton, NSwitch, NTag, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'
import { toolLabel } from './labels'

interface Goal { monthly_profit: number; min_margin_pct: number; ad_budget_month: number; focus: string; ai_budget_usd: number }
interface Plan {
  goal: Goal; set: boolean; currency: string; mode: 'push' | 'steady' | 'hold' | 'margin'
  assumptions: { contribution_per_order: number; conversion_pct: number; cost_per_ad_visit: number; ai_budget: number; from_actuals: { orders: boolean; visits: boolean; ads: boolean } }
  month_needs: { contribution: number; orders: number | null; visitors: number | null; paid_visitors: number; organic_visitors: number | null }
  day_needs: { orders: number | null; visitors: number | null }
  last_30_days: { orders: number; visitors: number; contribution_margin: number | null; profit: number }
  month: { profit: number; projected: number; target: number; elapsed_pct: number; on_track: boolean | null; gap: number | null }
  quotas: Record<string, number>
  bottlenecks: { code: string; message: string }[]
  daily_digest: boolean
  brand: Record<'repeat' | 'organic' | 'rating' | 'focus', { value: number | null; target: number; ok: boolean | null; orders?: number; visits?: number; reviews?: number; set?: boolean; outside?: number | null }>
}

interface ToolResult { tool: string; label: string; actions: number; judged: number; working: number; orders: number; revenue: number; gross_profit: number; visits: number }
interface ActionItem { action_id: number; tool: string; title: string; product_id?: number; days: number; views: number; orders: number; gross_profit: number; visits: number; verdict: string }
interface Results { currency: string; tools: ToolResult[]; best: ActionItem[]; not_working: ActionItem[] }

const message = useMessage()
const results = ref<Results | null>(null)
const plan = ref<Plan | null>(null)
const saving = ref(false)
const form = reactive<Goal>({ monthly_profit: 0, min_margin_pct: 30, ad_budget_month: 0, focus: '', ai_budget_usd: 20 })
const digest = ref(true)

function fill(p: Plan) {
  plan.value = p
  Object.assign(form, p.goal)
  digest.value = p.daily_digest
}
onMounted(async () => {
  http.get('/operator/action-results').then((r) => { results.value = r.data }).catch(() => {})
  try {
    fill((await http.get('/operator/goals')).data)
  } catch (e) {
    message.error(errorMessage(e))
  }
})
async function save() {
  saving.value = true
  try {
    fill((await http.put('/operator/goals', { ...form, daily_digest: digest.value })).data)
    message.success(t('已保存，AI 店长下次运行会按新目标工作'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}

const cur = computed(() => plan.value?.currency ?? '')
const money = (v: number | null | undefined) => (v == null ? '—' : `${cur.value} ${Number(v).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 })}`)
const num = (v: number | null | undefined) => (v == null ? '—' : Number(v).toLocaleString())
const modeLabel: Record<Plan['mode'], string> = {
  push: t('加速：离目标很远，加大上新、SEO 和开发力度'),
  steady: t('稳步推进'),
  hold: t('保持：已经能达到目标，重质量不重数量'),
  margin: t('先修利润率：调价、下架亏钱商品，少上新'),
}
const quotaLabel: Record<string, string> = {
  publish_per_day: t('上架新品'), seo_pages_per_day: t('写 SEO 页'), sourcing_searches_per_day: t('选品搜索'), enroll_per_day: t('开发信新联系人'),
}
const progress = computed(() => {
  const m = plan.value?.month
  if (!m || !m.target) return 0
  return Math.max(0, Math.min(100, (m.projected / m.target) * 100))
})
const brandRows = computed(() => {
  const b = plan.value?.brand
  if (!b) return []
  return [
    { key: 'repeat', label: t('复购订单占比'), value: b.repeat.value === null ? null : `${b.repeat.value}%`, target: `≥ ${b.repeat.target}%`, ok: b.repeat.ok,
      hint: b.repeat.value === null ? t('近 90 天订单不足 20 单') : t('近 90 天 {0} 单', [b.repeat.orders ?? 0]) },
    { key: 'organic', label: t('自然流量占比'), value: b.organic.value === null ? null : `${b.organic.value}%`, target: `≥ ${b.organic.target}%`, ok: b.organic.ok,
      hint: b.organic.value === null ? t('近 30 天访问不足 100 次') : t('近 30 天 {0} 次访问', [b.organic.visits ?? 0]) },
    { key: 'rating', label: t('评价评分'), value: b.rating.value === null ? null : String(b.rating.value), target: `≥ ${b.rating.target}`, ok: b.rating.ok,
      hint: t('{0} 条公开评价', [b.rating.reviews ?? 0]) },
    { key: 'focus', label: t('主营品类占比'), value: b.focus.value === null ? null : `${b.focus.value}%`, target: `≥ ${b.focus.target}%`, ok: b.focus.ok,
      hint: b.focus.set ? t('{0} 件不在主营范围', [b.focus.outside ?? 0]) : t('还没设主营品类') },
  ]
})
const verdictLabel: Record<string, string> = {
  earning: t('有订单'), bringing_visits: t('带来访问'), no_sales: t('有浏览没订单'), no_traffic: t('几乎没人看'), no_visits: t('没带来访问'), too_early: t('时间太短'),
}
const assumed = computed(() => {
  const a = plan.value?.assumptions.from_actuals
  if (!a) return []
  return [!a.orders && t('每单利润'), !a.visits && t('转化率'), !a.ads && t('广告每次访问成本')].filter(Boolean) as string[]
})
</script>

<template>
  <div class="page">
    <div>
      <h1 class="page-title">{{ t('经营目标') }}</h1>
      <p class="page-sub">{{ t('填几个数字，系统倒推出每月需要多少订单和访客、今天该做多少事；AI 店长每天按这个节奏工作，并优先解决最大的瓶颈。') }}</p>
    </div>

    <div class="grid">
      <NCard size="small" :title="t('你的目标')">
        <div class="form">
          <label>{{ t('每月净利润目标（{0}）', [cur]) }}<NInputNumber v-model:value="form.monthly_profit" :min="0" :step="100" :precision="0" /></label>
          <label>{{ t('最低贡献利润率（%）') }}<NInputNumber v-model:value="form.min_margin_pct" :min="0" :max="90" :step="5" :precision="0" /></label>
          <label>{{ t('每月广告预算（{0}）', [cur]) }}<NInputNumber v-model:value="form.ad_budget_month" :min="0" :step="50" :precision="0" /></label>
          <label>{{ t('每月 AI 预算（美元）') }}<NInputNumber v-model:value="form.ai_budget_usd" :min="1" :max="2000" :step="5" :precision="0" /></label>
          <label>{{ t('主攻方向（市场、品类）') }}<NInput v-model:value="form.focus" type="textarea" maxlength="500" :autosize="{ minRows: 2, maxRows: 4 }" :placeholder="t('例如：美国，925 银和珍珠饰品，客单价 30–60 美元')" /></label>
          <label class="switch-row">
            <NSwitch v-model:value="digest" />
            <span>{{ t('每天早上发经营日报') }}</span>
          </label>
          <p class="muted">{{ t('每天 8 点发到店主邮箱：昨天的订单和利润、AI 店长做了什么、哪些事等你处理。') }}</p>
          <NButton type="primary" :loading="saving" @click="save">{{ t('保存目标') }}</NButton>
          <p class="muted">{{ t('广告预算只用于计算，系统不会替你充值或投放；AI 预算就是 AI 店长每月的花费上限。') }}</p>
        </div>
      </NCard>

      <div class="right">
        <template v-if="!plan"><NCard v-for="n in 3" :key="n" size="small"><NSkeleton text :repeat="3" /></NCard></template>
        <template v-else>
          <NCard size="small" :title="t('本月进度')">
            <template #header-extra><NTag size="small" :bordered="false" :type="plan.month.on_track ? 'primary' : 'default'">{{ plan.set ? (plan.month.on_track ? t('能达到目标') : t('落后于目标')) : t('还没设目标') }}</NTag></template>
            <div class="pace">
              <div><div class="k">{{ t('本月已赚') }}</div><div class="v">{{ money(plan.month.profit) }}</div></div>
              <div><div class="k">{{ t('按目前速度，月底约') }}</div><div class="v">{{ money(plan.month.projected) }}</div></div>
              <div><div class="k">{{ t('目标') }}</div><div class="v">{{ plan.set ? money(plan.month.target) : '—' }}</div></div>
            </div>
            <div v-if="plan.set" class="bar"><span :style="{ width: progress + '%' }" /></div>
            <div class="muted">{{ t('本月已过 {0}%', [plan.month.elapsed_pct]) }}<template v-if="plan.month.gap">{{ t('，还差约 {0}', [money(plan.month.gap)]) }}</template></div>
          </NCard>

          <NCard size="small" :title="t('倒推：要达到目标需要')">
            <div class="funnel">
              <div class="step"><div class="k">{{ t('每月贡献利润') }}</div><div class="v">{{ money(plan.month_needs.contribution) }}</div><div class="s">{{ t('= 净利润 + 广告 + AI') }}</div></div>
              <div class="arrow">→</div>
              <div class="step"><div class="k">{{ t('每月订单') }}</div><div class="v">{{ num(plan.month_needs.orders) }}</div><div class="s">{{ t('每天 {0} 单', [plan.day_needs.orders ?? '—']) }}</div></div>
              <div class="arrow">→</div>
              <div class="step"><div class="k">{{ t('每月访客') }}</div><div class="v">{{ num(plan.month_needs.visitors) }}</div><div class="s">{{ t('每天 {0} 人', [num(plan.day_needs.visitors)]) }}</div></div>
            </div>
            <div class="split">
              <span>{{ t('广告带来约 {0} 人', [num(plan.month_needs.paid_visitors)]) }}</span>
              <span>{{ t('其余 {0} 人靠 SEO、Google 免费展示、社媒和开发信', [num(plan.month_needs.organic_visitors)]) }}</span>
            </div>
            <p class="muted">
              {{ t('按每单贡献利润 {0}、转化率 {1}%、每次广告访问 {2} 计算。', [money(plan.assumptions.contribution_per_order), plan.assumptions.conversion_pct, money(plan.assumptions.cost_per_ad_visit)]) }}
              <template v-if="assumed.length">{{ t('其中{0}还没有足够数据，先用保守估计，有了订单和访客后会自动改用你店铺的真实数据。', [assumed.join('、')]) }}</template>
            </p>
          </NCard>

          <NCard size="small" :title="t('最大的瓶颈')">
            <ol v-if="plan.bottlenecks.length" class="list"><li v-for="b in plan.bottlenecks" :key="b.code">{{ b.message }}</li></ol>
            <div v-else class="muted">{{ t('目前没有明显的瓶颈。') }}</div>
          </NCard>

          <NCard size="small" :title="t('品牌健康')">
            <template #header-extra><span class="muted">{{ t('从代发店走向品牌店的四个指标') }}</span></template>
            <div class="brand">
              <div v-for="b in brandRows" :key="b.key" class="brand-row">
                <div class="k">{{ b.label }}</div>
                <div class="v" :class="{ good: b.ok === true }">{{ b.value ?? '—' }}</div>
                <div class="s">{{ t('目标 {0}', [b.target]) }} · {{ b.hint }}</div>
              </div>
            </div>
          </NCard>

          <NCard size="small" :title="t('AI 做的事有没有用（近 30 天）')">
            <template v-if="results && results.tools.length">
              <table class="res">
                <thead><tr><th>{{ t('动作') }}</th><th class="r">{{ t('次数') }}</th><th class="r">{{ t('见效') }}</th><th class="r">{{ t('订单') }}</th><th class="r">{{ t('毛利') }}</th><th class="r">{{ t('访问') }}</th></tr></thead>
                <tbody>
                  <tr v-for="r in results.tools" :key="r.tool">
                    <td>{{ toolLabel(r.tool, r.label) }}</td><td class="r">{{ r.actions }}</td>
                    <td class="r">{{ r.judged ? `${r.working}/${r.judged}` : '—' }}</td>
                    <td class="r">{{ r.orders }}</td><td class="r">{{ money(r.gross_profit) }}</td><td class="r">{{ r.visits }}</td>
                  </tr>
                </tbody>
              </table>
              <div v-if="results.not_working.length" class="nw">
                <div class="k">{{ t('有足够时间但没效果的') }}</div>
                <div v-for="i in results.not_working" :key="i.action_id" class="nw-row">
                  <span class="nw-title">{{ i.title }}</span>
                  <span class="muted">{{ verdictLabel[i.verdict] ?? i.verdict }} · {{ t('{0} 天', [i.days]) }}</span>
                </div>
              </div>
              <p class="muted">{{ t('"见效"指已经满 7 天（SEO 页 14 天）的动作里，有订单或带来访问的比例。AI 店长每周复盘时会看这张表，多做见效的事，停掉没用的。') }}</p>
            </template>
            <div v-else class="muted">{{ t('AI 店长还没有可以评估的动作。') }}</div>
          </NCard>

          <NCard size="small" :title="t('AI 店长今天的工作量')">
            <template #header-extra><span class="muted">{{ modeLabel[plan.mode] }}</span></template>
            <div class="quotas">
              <div v-for="(v, k) in plan.quotas" :key="k" class="quota"><div class="v">{{ v }}</div><div class="k">{{ quotaLabel[k] ?? k }}</div></div>
            </div>
            <p class="muted">{{ t('不会超过你在「目标与权限」里设的每日上限；需要审批的操作仍然要你批准。') }}</p>
          </NCard>
        </template>
      </div>
    </div>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; container-type: inline-size; }
.page > * { min-width: 0; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 760px; line-height: 1.6; }
.grid { display: grid; grid-template-columns: 320px minmax(0, 1fr); gap: 16px; align-items: start; }
.right { display: grid; gap: 16px; min-width: 0; }
.form { display: grid; gap: 12px; }
.form label { display: grid; gap: 4px; font-size: 13px; }
.form .switch-row { display: flex; align-items: center; gap: 8px; }
.muted { color: var(--ink-muted); font-size: 12px; line-height: 1.6; margin: 0; }
.pace { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-bottom: 10px; }
.k { font-size: 12px; color: var(--ink-muted); }
.v { font-family: var(--font-display); font-size: 20px; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.s { font-size: 12px; color: var(--ink-muted); }
.bar { height: 8px; background: var(--surface-muted); border-radius: 4px; overflow: hidden; margin-bottom: 6px; }
.bar span { display: block; height: 100%; background: var(--brand-600, var(--brand-700)); }
.funnel { display: grid; grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr) auto minmax(0, 1fr); gap: 8px; align-items: center; }
.arrow { color: var(--ink-muted); }
.split { display: flex; gap: 8px 20px; flex-wrap: wrap; font-size: 13px; margin: 12px 0 8px; padding-top: 10px; border-top: 1px solid var(--border); }
.list { margin: 0; padding-left: 18px; line-height: 1.8; font-size: 13px; }
.quotas { display: grid; grid-template-columns: repeat(auto-fit, minmax(110px, 1fr)); gap: 12px; margin-bottom: 10px; }
.quota { padding: 10px 12px; border-radius: 8px; background: var(--surface-muted); }
.quota .v { font-size: 22px; color: var(--brand-700); }
.res { width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 10px; }
.res th { text-align: left; font-weight: 500; color: var(--ink-muted); padding: 6px 8px; background: var(--surface-muted); white-space: nowrap; }
.res td { padding: 6px 8px; border-top: 1px solid var(--border); font-variant-numeric: tabular-nums; }
.res .r { text-align: right; }
.nw { display: grid; gap: 4px; margin-bottom: 8px; }
.nw-row { display: flex; justify-content: space-between; gap: 12px; font-size: 13px; }
.nw-title { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.brand { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
.brand-row .v.good { color: var(--brand-700); }
@container (max-width: 860px) { .grid { grid-template-columns: 1fr; } }
@media (max-width: 560px) {
  .funnel { grid-template-columns: 1fr; }
  .arrow { display: none; }
  .pace { grid-template-columns: 1fr; }
}
</style>
