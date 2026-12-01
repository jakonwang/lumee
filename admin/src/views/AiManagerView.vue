<script setup lang="ts">
/**
 * AI 店长: once a day Claude looks at the store's numbers and runs the store's own tools (publishing,
 * SEO pages, lead searches, outreach, emails, campaign designs) within the limits set here.
 * Left: what it did each day. Right: what it may do.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { NButton, NCard, NDynamicTags, NEmpty, NInput, NInputNumber, NSelect, NSpin, NSwitch, NTag, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'

type Area = 'products' | 'seo' | 'leads' | 'email' | 'design'
interface Settings {
  enabled: boolean; run_hour: number; goals: string; areas: Record<Area, boolean>; limits: Record<string, number>
  supplier_sites: string[]; web_research: boolean; max_usd_per_run: number
}
interface Run {
  id: number; trigger: 'schedule' | 'manual'; status: 'queued' | 'running' | 'done' | 'failed'; summary: string | null
  plan: { area: string; title: string }[]; actions_count: number; turns: number; web_searches: number; cost_usd: number
  error: string | null; created_at: string; finished_at: string | null
}
interface Action {
  id: number; tool: string; area: string | null; reason: string | null; status: 'ok' | 'error' | 'blocked'
  result: Record<string, unknown> | null; subject_type: string | null; subject_id: number | null; created_at: string
}

const message = useMessage()
const loading = ref(true)
const saving = ref(false)
const starting = ref(false)
const settings = ref<Settings | null>(null)
const usage = ref<Record<string, number>>({})
const runs = ref<Run[]>([])
const aiReady = ref(false)
const timezone = ref('UTC')
const monthCost = ref(0)
const open = ref<Record<number, Action[] | 'loading'>>({})
let timer: ReturnType<typeof setInterval> | undefined

async function load() {
  try {
    const d = (await http.get('/operator')).data
    if (!settings.value) settings.value = d.settings
    usage.value = d.usage
    runs.value = d.runs
    aiReady.value = d.ai_ready
    timezone.value = d.timezone
    monthCost.value = d.month_cost_usd
    for (const r of d.runs as Run[]) if (Array.isArray(open.value[r.id]) && (r.status === 'running')) loadActions(r.id)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
const working = computed(() => runs.value.some((r) => r.status === 'queued' || r.status === 'running'))
onMounted(async () => {
  await load()
  timer = setInterval(() => { if (working.value) load() }, 5000)
})
onBeforeUnmount(() => clearInterval(timer))

async function save(): Promise<boolean> {
  if (!settings.value) return false
  saving.value = true
  try {
    settings.value = (await http.put('/operator', settings.value)).data.settings
    message.success(t('已保存'))
    return true
  } catch (e) {
    message.error(errorMessage(e))
    return false
  } finally {
    saving.value = false
  }
}
async function toggle(on: boolean) {
  if (!settings.value) return
  settings.value.enabled = on
  if (!(await save())) settings.value.enabled = !on
}
async function runNow() {
  starting.value = true
  try {
    await http.post('/operator/run')
    message.success(t('AI 店长开始工作了，几分钟后在这里看结果'))
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    starting.value = false
  }
}
async function loadActions(id: number) {
  if (!open.value[id]) open.value[id] = 'loading'
  try {
    open.value[id] = (await http.get(`/operator/runs/${id}`)).data.data.actions
  } catch (e) {
    delete open.value[id]
    message.error(errorMessage(e))
  }
}
function toggleActions(id: number) {
  if (open.value[id]) delete open.value[id]
  else loadActions(id)
}

const areas: { key: Area; label: string; desc: string }[] = [
  { key: 'products', label: t('选品上架'), desc: t('从审核池和供应商网站挑款，AI 改写后上架；测款失败的商品转为草稿') },
  { key: 'seo', label: t('SEO 引流'), desc: t('为各市场的热门关键词写落地页并发布') },
  { key: 'leads', label: t('获客开发'), desc: t('搜索各国的饰品店、精品店、批发商，并加入开发信序列') },
  { key: 'email', label: t('邮件营销'), desc: t('给订阅者安排营销邮件（至少提前 3 小时排期，你可以取消）') },
  { key: 'design', label: t('店铺装修'), desc: t('为节日和大促准备活动装修，到期自动上线和下线') },
]
const limits: { key: string; label: string; area: Area; max: number; week?: boolean }[] = [
  { key: 'publish_per_day', label: t('每天上架新品'), area: 'products', max: 50 },
  { key: 'retire_per_day', label: t('每天下架滞销品'), area: 'products', max: 50 },
  { key: 'collect_per_day', label: t('每天采集供应商商品'), area: 'products', max: 100 },
  { key: 'seo_pages_per_day', label: t('每天 SEO 页面'), area: 'seo', max: 20 },
  { key: 'lead_searches_per_day', label: t('每天获客搜索'), area: 'leads', max: 5 },
  { key: 'enroll_per_day', label: t('每天加入开发信的人数'), area: 'leads', max: 200 },
  { key: 'campaigns_per_week', label: t('每周营销邮件'), area: 'email', max: 7, week: true },
  { key: 'designs_per_week', label: t('每周活动装修'), area: 'design', max: 7, week: true },
]
const hours = Array.from({ length: 24 }, (_, h) => ({ label: `${String(h).padStart(2, '0')}:00`, value: h }))

const toolLabels: Record<string, string> = {
  set_plan: t('制定计划'), refresh_product_ideas: t('更新选品机会'), collect_supplier_product: t('采集供应商商品'),
  publish_product: t('上架商品'), retire_product: t('下架滞销品'), create_seo_page: t('发布 SEO 页面'),
  start_lead_search: t('开始获客搜索'), enroll_leads: t('加入开发信'), schedule_email_campaign: t('安排营销邮件'),
  schedule_campaign_design: t('安排活动装修'),
}
const statusLabel = (s: Run['status']) => ({ queued: t('排队中'), running: t('工作中'), done: t('已完成'), failed: t('未完成') }[s])
const actionLabel = (s: Action['status']) => ({ ok: t('已完成'), error: t('没做成'), blocked: t('已达上限') }[s])
const when = (iso: string) => new Date(iso).toLocaleString(undefined, { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' })
const usd = (n: number) => `$${n.toFixed(2)}`

/** Where an action's result lives in the admin */
function linkOf(a: Action): { name: string; params?: Record<string, string | number>; label: string } | null {
  if (a.status !== 'ok' || !a.subject_id) return null
  return ({
    product: { name: 'product-edit', params: { id: a.subject_id }, label: t('查看商品') },
    seo_page: { name: 'seo-pages', label: t('查看页面') },
    lead_search: { name: 'leads', label: t('查看线索') },
    outreach_sequence: { name: 'outreach', label: t('查看开发信') },
    email_campaign: { name: 'campaign-edit', params: { id: a.subject_id }, label: t('查看邮件') },
    theme_schedule: { name: 'online-store', label: t('查看装修') },
    collected_item: { name: 'collect', label: t('查看审核池') },
  } as Record<string, { name: string; params?: Record<string, string | number>; label: string }>)[a.subject_type ?? ''] ?? null
}
function detailOf(a: Action): string {
  const r = a.result ?? {}
  const pick = (k: string) => (typeof r[k] === 'string' || typeof r[k] === 'number' ? String(r[k]) : '')
  return pick('error') || pick('title') || pick('name') || pick('note') || (r.enrolled ? t('加入 {0} 人', [r.enrolled]) : '') || (r.recipients ? t('{0} 位收件人', [r.recipients]) : '')
}
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <div class="eyebrow">Autopilot</div>
        <h1 class="page-title">{{ t('AI 店长') }}</h1>
        <p class="page-sub">{{ t('每天自动看店铺数据、定计划，然后用店里现有的功能干活：选品上架、写 SEO 页、找批发客户、发开发信和营销邮件、准备节日装修。只在你设定的范围和上限内行动，每一步都记录原因。') }}</p>
      </div>
      <div v-if="settings" class="head-actions">
        <div class="power" :class="{ on: settings.enabled }">
          <NSwitch :value="settings.enabled" :disabled="saving || !aiReady" @update:value="toggle" />
          <span>{{ settings.enabled ? t('每天 {0} 自动运行', [hours[settings.run_hour].label]) : t('已暂停') }}</span>
        </div>
        <NButton type="primary" :loading="starting" :disabled="working || !aiReady" @click="runNow">{{ working ? t('工作中…') : t('立即运行一次') }}</NButton>
      </div>
    </div>

    <div v-if="loading" class="center"><NSpin /></div>
    <template v-else-if="settings">
      <div v-if="!aiReady" class="notice">
        {{ t('AI 店长需要 Claude API Key。') }}<RouterLink :to="{ name: 'leads' }">{{ t('去「获客雷达 › 设置」填写') }}</RouterLink>
      </div>

      <div class="stats">
        <div class="stat"><div class="k">{{ t('今天已上架') }}</div><div class="v">{{ usage.publish_per_day ?? 0 }}<small> / {{ settings.limits.publish_per_day }}</small></div></div>
        <div class="stat"><div class="k">{{ t('今天 SEO 页面') }}</div><div class="v">{{ usage.seo_pages_per_day ?? 0 }}<small> / {{ settings.limits.seo_pages_per_day }}</small></div></div>
        <div class="stat"><div class="k">{{ t('今天加入开发信') }}</div><div class="v">{{ usage.enroll_per_day ?? 0 }}<small> / {{ settings.limits.enroll_per_day }}</small></div></div>
        <div class="stat"><div class="k">{{ t('本月 AI 花费') }}</div><div class="v">{{ usd(monthCost) }}</div></div>
      </div>

      <div class="grid">
        <section class="runs">
          <h2 class="section-title">{{ t('工作日报') }}</h2>
          <NEmpty v-if="!runs.length" :description="t('还没有运行过。打开开关，或点「立即运行一次」。')" class="empty" />
          <NCard v-for="r in runs" :key="r.id" size="small" class="run">
            <div class="run-head">
              <div>
                <strong>{{ when(r.created_at) }}</strong>
                <span class="muted"> · {{ r.trigger === 'manual' ? t('手动') : t('定时') }}</span>
              </div>
              <div class="run-meta">
                <NTag size="small" :type="r.status === 'done' ? 'success' : 'default'" :bordered="false">
                  <NSpin v-if="r.status === 'running' || r.status === 'queued'" :size="10" class="tag-spin" />{{ statusLabel(r.status) }}
                </NTag>
                <span class="muted">{{ t('{0} 项操作', [r.actions_count]) }} · {{ usd(r.cost_usd) }}</span>
              </div>
            </div>
            <ol v-if="r.plan.length" class="plan">
              <li v-for="(p, i) in r.plan" :key="i">{{ p.title }}</li>
            </ol>
            <p v-if="r.summary" class="summary">{{ r.summary }}</p>
            <p v-if="r.error" class="err">{{ r.error }}</p>
            <button v-if="r.actions_count || r.status !== 'queued'" class="link" @click="toggleActions(r.id)">
              {{ open[r.id] ? t('收起操作记录') : t('查看操作记录') }}
            </button>
            <div v-if="open[r.id] === 'loading'" class="center small"><NSpin size="small" /></div>
            <ul v-else-if="open[r.id]" class="actions">
              <li v-if="!(open[r.id] as Action[]).length" class="muted">{{ t('没有操作') }}</li>
              <li v-for="a in (open[r.id] as Action[])" :key="a.id" :class="['act', a.status]">
                <span class="dot" />
                <div class="act-main">
                  <div><strong>{{ toolLabels[a.tool] ?? a.tool }}</strong> <span class="state">{{ actionLabel(a.status) }}</span></div>
                  <div v-if="a.reason" class="reason">{{ a.reason }}</div>
                  <div v-if="detailOf(a)" class="muted">{{ detailOf(a) }}</div>
                </div>
                <RouterLink v-if="linkOf(a)" :to="{ name: linkOf(a)!.name, params: linkOf(a)!.params }" class="go">{{ linkOf(a)!.label }}</RouterLink>
              </li>
            </ul>
          </NCard>
        </section>

        <aside class="setup">
          <NCard size="small" :title="t('目标')">
            <NInput v-model:value="settings.goals" type="textarea" :autosize="{ minRows: 3, maxRows: 8 }" maxlength="2000"
              :placeholder="t('用一句话告诉它方向，例如：这个月主推美国市场的珍珠耳环，客单价 30–60 美元，风格简约轻奢')" />
          </NCard>

          <NCard size="small" :title="t('它可以做的事')">
            <div class="areas">
              <div v-for="a in areas" :key="a.key" class="area">
                <NSwitch v-model:value="settings.areas[a.key]" size="small" />
                <div><div class="area-name">{{ a.label }}</div><div class="muted">{{ a.desc }}</div></div>
              </div>
            </div>
          </NCard>

          <NCard size="small" :title="t('上限')">
            <p class="muted top">{{ t('这些上限由系统强制执行，AI 无法超过。设为 0 等于不做这件事。') }}</p>
            <div class="limits">
              <label v-for="l in limits" :key="l.key" :class="{ off: !settings.areas[l.area] }">
                <span>{{ l.label }}</span>
                <NInputNumber v-model:value="settings.limits[l.key]" :min="0" :max="l.max" size="small" :show-button="false" class="num" />
              </label>
              <label>
                <span>{{ t('每天 AI 预算（美元）') }}</span>
                <NInputNumber v-model:value="settings.max_usd_per_run" :min="0.2" :max="50" :step="0.5" :precision="2" size="small" :show-button="false" class="num" />
              </label>
              <label>
                <span>{{ t('每天运行时间（{0}）', [timezone]) }}</span>
                <NSelect v-model:value="settings.run_hour" :options="hours" size="small" class="num" />
              </label>
            </div>
          </NCard>

          <NCard size="small" :title="t('供应商网站')">
            <p class="muted top">{{ t('只允许从这些网站采集商品（填你合作的批发商、1688 店铺等的域名）。不填就只从审核池里挑。') }}</p>
            <NDynamicTags v-model:value="settings.supplier_sites" />
            <div class="area web">
              <NSwitch v-model:value="settings.web_research" size="small" />
              <div><div class="area-name">{{ t('上网查趋势') }}</div><div class="muted">{{ t('每天最多 5 次网页搜索，用来研究流行款和关键词') }}</div></div>
            </div>
          </NCard>

          <NButton type="primary" block :loading="saving" @click="save">{{ t('保存设置') }}</NButton>
          <p class="muted fine">{{ t('AI 店长会尽力提升流量和销量，但不能保证盈利。改价、品牌和高风险商品仍由你来决定。') }}</p>
        </aside>
      </div>
    </template>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.head-actions { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 720px; }
.center { display: flex; justify-content: center; padding: 48px; }
.center.small { padding: 12px; }
.muted { color: var(--ink-muted); font-size: 12px; }
.top { margin: 0 0 10px; }
.fine { margin: 0; text-align: center; }
.power { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--ink-muted); }
.power.on { color: var(--brand-700); font-weight: 600; }
.notice { border: 1px solid var(--brand-500); background: var(--brand-50); border-radius: 8px; padding: 10px 14px; font-size: 13px; }
.stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.stat { border: 1px solid var(--border); border-radius: 8px; padding: 12px 14px; background: #fff; }
.stat .k { font-size: 12px; color: var(--ink-muted); }
.stat .v { font-size: 22px; font-weight: 600; margin-top: 4px; }
.stat small { font-size: 13px; color: var(--ink-muted); font-weight: 400; }
.grid { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 16px; align-items: start; }
.section-title { font-size: 15px; margin: 0 0 8px; }
.runs { display: grid; gap: 12px; }
.run-head { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; align-items: center; }
.run-meta { display: flex; gap: 8px; align-items: center; }
.tag-spin { margin-right: 4px; }
.plan { margin: 10px 0 0; padding-left: 20px; font-size: 13px; display: grid; gap: 2px; }
.summary { white-space: pre-wrap; margin: 10px 0 0; padding: 10px 12px; background: var(--brand-50); border-radius: 6px; font-size: 13px; line-height: 1.6; }
.err { margin: 8px 0 0; font-size: 13px; color: var(--ink-muted); }
.link { background: none; border: 0; padding: 0; margin-top: 10px; cursor: pointer; color: var(--brand-700); font-size: 13px; }
.actions { list-style: none; margin: 8px 0 0; padding: 0; display: grid; }
.act { display: flex; gap: 10px; align-items: flex-start; padding: 8px 0; border-top: 1px solid var(--border); font-size: 13px; }
.dot { width: 8px; height: 8px; border-radius: 50%; margin-top: 6px; flex: none; background: var(--border); }
.act.ok .dot { background: var(--brand-500); }
.act-main { flex: 1; min-width: 0; display: grid; gap: 2px; }
.state { font-size: 12px; color: var(--ink-muted); }
.act.ok .state { color: var(--brand-700); }
.reason { color: var(--ink); }
.go { font-size: 12px; color: var(--brand-700); white-space: nowrap; }
.setup { display: grid; gap: 12px; position: sticky; top: 16px; }
.areas { display: grid; gap: 12px; }
.area { display: flex; gap: 10px; align-items: flex-start; }
.area.web { margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--border); }
.area-name { font-size: 13px; font-weight: 600; }
.limits { display: grid; gap: 8px; }
.limits label { display: flex; justify-content: space-between; align-items: center; gap: 8px; font-size: 13px; }
.limits label.off { opacity: .45; }
.num { width: 96px; flex: none; }
@media (max-width: 960px) {
  .grid { grid-template-columns: 1fr; }
  .setup { position: static; }
  .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>
