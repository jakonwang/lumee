/**
 * AI 店长 console: the shared types, labels and small helpers of its tabs (overview, chat, approvals, log, settings).
 * Tool labels live here only; the backend's registry label is the fallback for tools added later.
 */
import { t } from '@/i18n'

export type Area = 'products' | 'seo' | 'leads' | 'email' | 'design' | 'inventory' | 'pricing' | 'promotions' | 'content' | 'service' | 'orders' | 'ads' | 'testing' | 'tasks' | 'social'
export type Mode = 'auto' | 'approve' | 'off'
export type Kind = 'hourly' | 'daily' | 'weekly' | 'chat'
export interface Settings {
  enabled: boolean; run_hour: number; goals: string; areas: Record<string, boolean>; limits: Record<string, number>
  supplier_sites: string[]; web_research: boolean; max_usd_per_run: number; max_usd_per_month: number; ai_model: 'quality' | 'economy'
  permissions: Record<string, Mode>; approval_expires_hours: number
  schedule: { hourly: boolean; daily_hour: number; weekly_day: number; weekly_hour: number }
}
export interface Tool { name: string; label: string; area: string; risk: string; default: Mode; undo: boolean; mode: Mode; locked?: boolean; limit: string | null; period: string }
export interface Task {
  id: number; area: string; title: string; body: string | null; priority: 'low' | 'normal' | 'high'; due_on: string | null
  status: 'open' | 'done' | 'dismissed'; subject_type: string | null; subject_id: number | null; created_at: string
}
export interface Progress { metric: string; market_id: number | null; period: 'week' | 'month'; target: number; actual: number | null; period_elapsed_pct: number; on_track: boolean | null }
export interface Kpi extends Progress { id: number; title: string }
export interface Memory {
  id: number; kind: 'goal' | 'kpi' | 'note' | 'lesson' | 'decision'; title: string; body: string | null; source: 'merchant' | 'ai'
  pinned: boolean; data: { metric: string; target: number; period: 'week' | 'month'; market_id: number | null } | null; progress: Progress | null; created_at: string
}
export interface Run {
  id: number; trigger: 'schedule' | 'manual' | 'chat'; kind: Kind; title: string | null; status: 'queued' | 'running' | 'done' | 'failed'; summary: string | null
  plan: { area: string; title: string }[]; actions_count: number; turns: number; web_searches: number; cost_usd: number
  error: string | null; created_at: string; finished_at: string | null
}
export interface Action {
  id: number; run_id: number; tool: string; label: string | null; area: string | null; reason: string | null; status: 'ok' | 'error' | 'blocked' | 'pending' | 'undone'
  approval: 'pending' | 'approved' | 'rejected' | 'expired' | null; input: Record<string, unknown> | null; preview: Record<string, unknown> | null; can_undo: boolean
  result: Record<string, unknown> | null; subject_type: string | null; subject_id: number | null; created_at: string; decided_at: string | null; undone_at: string | null
}
/** GET /operator */
export interface Overview {
  settings: Settings; usage: Record<string, number>; ai_ready: boolean; timezone: string; month_cost_usd: number; registry: Tool[]
  pending_count: number; kpis: Kpi[]; undo_days: number; runs: Run[]; next_runs: Record<'hourly' | 'daily' | 'weekly', string | null>
  markets: { id: number; name: string }[]
}

export const toolLabels: Record<string, string> = {
  set_plan: t('制定计划'), refresh_product_ideas: t('更新选品机会'), collect_supplier_product: t('采集供应商商品'),
  publish_product: t('上架商品'), retire_product: t('下架滞销品'), create_seo_page: t('发布 SEO 页面'),
  start_lead_search: t('开始获客搜索'), enroll_leads: t('加入开发信'), schedule_email_campaign: t('安排营销邮件'),
  schedule_campaign_design: t('安排活动装修'), assign_product_line: t('整理产品线'),
  create_stock_transfer: t('起草库存调拨'), fill_specs: t('补全规格参数'),
  set_market_price: t('调整市场价格'), draft_purchase_order: t('起草采购单'), send_purchase_order: t('发出采购单'),
  create_sale: t('创建限时折扣'), create_discount_code: t('创建折扣码'), suggest_bundles: t('查看组合套装建议'), create_bundle: t('创建组合套装'), rewrite_product_content: t('改写商品文案'),
  translate_products: t('翻译商品到市场语言'), reply_review_positive: t('回复好评'), reply_review_negative: t('回复差评'),
  moderate_review: t('审核评论'), answer_questions: t('回答商品问答'), draft_customer_message: t('给客户发消息'), hold_order: t('暂停订单发货'),
  release_order_hold: t('解除发货暂停'), send_payment_reminder: t('发送付款提醒'), flag_for_merchant: t('订单交给商家处理'),
  recommend_ad_budget: t('广告预算建议'), start_title_test: t('开始标题测试'), finish_experiment: t('结束 A/B 测试'),
  create_merchant_task: t('给商家建待办'), queue_sourcing_search: t('安排选品搜索'), tidy_product_images: t('整理商品图片'),
  make_social_video: t('制作社媒视频'), post_social_video: t('发布社媒视频'), social_video_report: t('社媒视频效果'),
  // read tools (shown in the chat as "looked at …")
  list_products: t('商品数据'), list_product_ideas: t('选品机会'), list_review_pool: t('审核池'), list_sourcing_searches: t('选品搜索'), list_upcoming_events: t('节日活动'),
  list_leads: t('获客线索'), list_product_lines: t('产品线'), list_stock_by_location: t('各地库存'), channel_report: t('渠道报表'),
  list_spec_gaps: t('规格缺失'), list_seo_pages: t('SEO 页面'), list_pickup_queue: t('自提队列'), get_memory: t('目标与记忆'),
  remember: t('记下笔记'), list_pending_approvals: t('审批队列'), list_recent_actions: t('最近操作'), list_market_prices: t('市场价格'),
  list_reorder_suggestions: t('补货建议'), list_promotions: t('促销活动'), list_weak_content: t('待改进文案'), list_reviews_to_answer: t('待回复评论'),
  list_open_questions: t('待回答问答'), list_order_exceptions: t('订单异常'), ad_report: t('广告报表'), list_experiments: t('A/B 测试'),
  list_merchant_tasks: t('商家待办'), product_line_report: t('产品线报表'), web_search: t('网页搜索'),
}
export const toolLabel = (name: string, fallback?: string | null) => toolLabels[name] ?? (fallback ? t(fallback) : name)

export const areas: { key: Area; label: string; desc: string }[] = [
  { key: 'products', label: t('选品上架'), desc: t('从审核池和供应商网站挑款，AI 改写后上架；测款失败的商品转为草稿') },
  { key: 'seo', label: t('SEO 引流'), desc: t('为各市场的热门关键词写落地页并发布') },
  { key: 'leads', label: t('获客开发'), desc: t('搜索各国的饰品店、精品店、批发商，并加入开发信序列') },
  { key: 'email', label: t('邮件营销'), desc: t('给订阅者安排营销邮件（至少提前 3 小时排期，你可以取消）') },
  { key: 'design', label: t('店铺装修'), desc: t('为节日和大促准备活动装修，到期自动上线和下线') },
  { key: 'inventory', label: t('库存调配'), desc: t('按各门店和仓库的销量找出快断货的商品，起草库存调拨单和采购单（只建草稿，发给供应商要你批准）') },
  { key: 'pricing', label: t('分市场定价'), desc: t('按各国站点的销量和毛利小步调价；低于毛利底线或单次变动过大的改价会被系统拒绝') },
  { key: 'promotions', label: t('促销与折扣码'), desc: t('限时折扣和折扣码：必须有结束时间，不超过最大折扣和毛利底线，不做假倒计时') },
  { key: 'content', label: t('商品文案与翻译'), desc: t('改写得分最低的商品文案（保留旧版本可撤销），把商品翻译成各市场语言') },
  { key: 'service', label: t('评论与客服'), desc: t('用评论的语言回复评论（差评回复要你批准），给客户的邮件只起草、你批准后才发') },
  { key: 'orders', label: t('订单异常'), desc: t('盯未付款、高风险和超时未发货的订单：暂停可疑订单发货、提醒付款一次、交给你处理。从不退款、取消或改订单') },
  { key: 'ads', label: t('广告建议'), desc: t('看各平台、市场、广告系列的 ROAS，只给预算建议（作为待办交给你执行）') },
  { key: 'testing', label: t('A/B 测试'), desc: t('开始标题测试；数据显著后才能定胜负（系统计算，不由 AI 说了算）') },
  { key: 'tasks', label: t('商家待办'), desc: t('它做不了的事（门店陈列、产品线拍图、联系供应商等）写成待办交给你') },
  { key: 'social', label: t('社媒视频'), desc: t('挑浏览多、图片好的商品做短视频（每个镜头扣 Klipmill 点数），把做好的视频发到电脑上的云手机账号；做视频和发视频默认都要你批准') },
]
export const areaLabel = (a: string | null) => areas.find((x) => x.key === a)?.label ?? a ?? ''

export const limits: { key: string; label: string; area: Area; max: number; week?: boolean }[] = [
  { key: 'publish_per_day', label: t('每天上架新品'), area: 'products', max: 50 },
  { key: 'retire_per_day', label: t('每天下架滞销品'), area: 'products', max: 50 },
  { key: 'collect_per_day', label: t('每天采集供应商商品'), area: 'products', max: 100 },
  { key: 'image_tidies_per_day', label: t('每天整理商品图片'), area: 'content', max: 50 },
  { key: 'sourcing_searches_per_day', label: t('每天自动选品搜索（1688 / Temu / SHEIN）'), area: 'products', max: 20 },
  { key: 'seo_pages_per_day', label: t('每天 SEO 页面'), area: 'seo', max: 20 },
  { key: 'lead_searches_per_day', label: t('每天获客搜索'), area: 'leads', max: 5 },
  { key: 'enroll_per_day', label: t('每天加入开发信的人数'), area: 'leads', max: 200 },
  { key: 'campaigns_per_week', label: t('每周营销邮件'), area: 'email', max: 7, week: true },
  { key: 'designs_per_week', label: t('每周活动装修'), area: 'design', max: 7, week: true },
  { key: 'lines_per_day', label: t('每天整理产品线'), area: 'products', max: 50 },
  { key: 'specs_per_day', label: t('每天补全规格参数'), area: 'products', max: 100 },
  { key: 'transfers_per_week', label: t('每周起草调拨单'), area: 'inventory', max: 20, week: true },
  { key: 'purchase_orders_per_day', label: t('每天起草采购单'), area: 'inventory', max: 20 },
  { key: 'po_max_amount', label: t('单张采购单上限（店铺币种）'), area: 'inventory', max: 1000000 },
  { key: 'price_changes_per_day', label: t('每天改价次数'), area: 'pricing', max: 100 },
  { key: 'min_margin_pct', label: t('毛利底线（%）'), area: 'pricing', max: 95 },
  { key: 'max_price_change_pct', label: t('单次改价幅度上限（%）'), area: 'pricing', max: 50 },
  { key: 'promotions_per_week', label: t('每周促销 / 折扣码'), area: 'promotions', max: 14, week: true },
  { key: 'max_discount_pct', label: t('最大折扣（%）'), area: 'promotions', max: 80 },
  { key: 'rewrites_per_day', label: t('每天改写文案'), area: 'content', max: 100 },
  { key: 'translation_batches_per_day', label: t('每天翻译批次'), area: 'content', max: 20 },
  { key: 'review_replies_per_day', label: t('每天回复评论'), area: 'service', max: 200 },
  { key: 'customer_messages_per_day', label: t('每天起草客户邮件'), area: 'service', max: 50 },
  { key: 'answers_per_day', label: t('每天回答商品问答'), area: 'service', max: 200 },
  { key: 'order_actions_per_day', label: t('每天订单操作'), area: 'orders', max: 200 },
  { key: 'ship_sla_days', label: t('超过几天未发货算延迟'), area: 'orders', max: 60 },
  { key: 'ad_recommendations_per_day', label: t('每天广告建议'), area: 'ads', max: 20 },
  { key: 'experiments_per_week', label: t('每周 A/B 测试操作'), area: 'testing', max: 20, week: true },
  { key: 'tasks_per_day', label: t('每天新建待办'), area: 'tasks', max: 50 },
  { key: 'social_videos_per_day', label: t('每天制作社媒视频'), area: 'social', max: 10 },
  { key: 'social_posts_per_day', label: t('每天发布社媒视频（按账号计）'), area: 'social', max: 30 },
]

export const hours = Array.from({ length: 24 }, (_, h) => ({ label: `${String(h).padStart(2, '0')}:00`, value: h }))
export const weekdays = [t('周一'), t('周二'), t('周三'), t('周四'), t('周五'), t('周六'), t('周日')].map((label, i) => ({ label, value: i + 1 }))
export const metrics = [
  { label: t('销售额'), value: 'revenue' }, { label: t('订单数'), value: 'orders' }, { label: t('转化率（%）'), value: 'conversion' },
  { label: t('客单价'), value: 'aov' }, { label: t('广告 ROAS'), value: 'roas' }, { label: t('毛利率（%）'), value: 'margin' }, { label: t('净利润'), value: 'profit' },
]
export const metricLabel = (k: string) => metrics.find((m) => m.value === k)?.label ?? k
export const periods = [{ label: t('每周'), value: 'week' }, { label: t('每月'), value: 'month' }]

export const kindLabel = (k: Kind | undefined) => ({ hourly: t('每小时巡检'), daily: t('每日计划'), weekly: t('每周复盘'), chat: t('对话') }[k ?? 'daily'])
export const statusLabel = (s: Run['status']) => ({ queued: t('排队中'), running: t('工作中'), done: t('已完成'), failed: t('未完成') }[s])
export const actionLabel = (a: Action) => a.approval === 'rejected' ? t('你没有批准') : a.approval === 'expired' ? t('审批已过期')
  : ({ ok: a.approval === 'approved' ? t('已批准并完成') : t('已完成'), error: t('没做成'), blocked: t('被拦下'), pending: t('等你审批'), undone: t('已撤销') }[a.status])

export const taskAreas: Record<string, string> = {
  offline: t('门店'), line: t('产品线'), products: t('商品'), inventory: t('库存'), pricing: t('定价'), promotions: t('促销'), content: t('内容'),
  service: t('客服'), orders: t('订单'), ads: t('广告'), suppliers: t('供应商'), other: t('其他'),
}
export const priorityLabel = (p: Task['priority']) => ({ high: t('紧急'), normal: t('普通'), low: t('不急') }[p])

/** An hourly check that found nothing new: it did not ask the AI and changed nothing */
export const isQuiet = (r: Run) => r.kind === 'hourly' && r.status === 'done' && !r.turns && !r.actions_count && !r.error
/**
 * The log's rows (newest first): quiet hourly checks in a row that say the same thing become one row,
 * so a calm day reads as one line instead of twenty-four. `runs` holds a row's checks, newest first.
 */
export function logRows(runs: Run[]): { run: Run; runs: Run[] }[] {
  const rows: { run: Run; runs: Run[] }[] = []
  for (const r of runs) {
    const last = rows[rows.length - 1]
    if (last && isQuiet(r) && isQuiet(last.run) && last.run.summary === r.summary) last.runs.push(r)
    else rows.push({ run: r, runs: [r] })
  }
  return rows
}

export const when = (iso: string) => new Date(iso).toLocaleString(undefined, { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' })
export const usd = (n: number) => `$${n.toFixed(2)}`
export const num = (n: number | null) => (n === null ? '—' : n.toLocaleString(undefined, { maximumFractionDigits: 2 }))
/** A coming run, in the viewer's own time like every other time in the console (the store's zone is named beside it) */
export const whenNext = (iso: string) => new Date(iso).toLocaleString(undefined, { weekday: 'short', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' })

/** Does the viewer's clock differ from the store's right now? */
export function otherZone(timeZone: string): boolean {
  try {
    const f = (tz?: string) => new Date().toLocaleString('en-GB', { timeZone: tz, hour12: false })
    return f(timeZone) !== f()
  } catch {
    return false
  }
}

export type Link = { name: string; params?: Record<string, string | number>; label: string }
/** Where an action's result lives in the admin */
export function linkOf(a: Action): Link | null {
  if (a.status !== 'ok' || !a.subject_id) return null
  return ({
    product: { name: 'product-edit', params: { id: a.subject_id }, label: t('查看商品') },
    seo_page: { name: 'seo-pages', label: t('查看页面') },
    lead_search: { name: 'leads', label: t('查看线索') },
    outreach_sequence: { name: 'outreach', label: t('查看开发信') },
    email_campaign: { name: 'campaign-edit', params: { id: a.subject_id }, label: t('查看邮件') },
    theme_schedule: { name: 'online-store', label: t('查看装修') },
    stock_transfer: { name: 'transfer-detail', params: { id: a.subject_id }, label: t('查看调拨单') },
    collected_item: { name: 'collect', label: t('查看审核池') },
    order: { name: 'order', params: { id: a.subject_id }, label: t('查看订单') },
    purchase_order: { name: 'purchasing', label: t('查看采购单') },
    promotion: { name: 'promotion-edit', params: { id: a.subject_id }, label: t('查看活动') },
    discount: { name: 'marketing', label: t('查看折扣码') },
  } as Record<string, Link>)[a.subject_type ?? ''] ?? null
}
export function detailOf(a: Action): string {
  const r = a.result ?? {}
  const pick = (k: string) => (typeof r[k] === 'string' || typeof r[k] === 'number' ? String(r[k]) : '')
  return pick('reject_note') || pick('error') || pick('title') || pick('name') || pick('note') || (r.enrolled ? t('加入 {0} 人', [r.enrolled]) : '') || (r.recipients ? t('{0} 位收件人', [r.recipients]) : '')
}
/** One line: "key: value · key: value" (the JSON fallback of a request's preview) */
export function previewOf(input: Record<string, unknown> | null): string {
  return Object.entries(input ?? {})
    .filter(([, v]) => v !== null && v !== '' && !(Array.isArray(v) && !v.length))
    .map(([k, v]) => `${k}: ${Array.isArray(v) || typeof v === 'object' ? JSON.stringify(v) : String(v)}`)
    .join(' · ')
}
