<script setup lang="ts">
/**
 * AI 店长 › 总览: is it on and when does it run next, run it now, the merchant's KPIs against their targets, today's plan,
 * what waits for approval, the to-dos it left for people, and this month's AI spend against the cap.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { NButton, NButtonGroup, NDropdown, NEmpty, NIcon, NInput, NSpin, NSwitch, useMessage } from 'naive-ui'
import { ChevronDown, CheckmarkCircle, EllipseOutline } from '@vicons/ionicons5'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'
import ManagerHead from './ManagerHead.vue'
import { kindLabel, metricLabel, num, previewOf, priorityLabel, statusLabel, taskAreas, toolLabel, usd, when, whenNext, otherZone, type Action, type Run, type Task } from './labels'
import { useDecide, useOperator } from './useOperator'

const message = useMessage()
const { data, loading, load } = useOperator()
const { busy, send } = useDecide()
const approvals = ref<Action[]>([])
const tasks = ref<Task[] | null>(null)   // null: the to-do list isn't available
const busyTask = ref<number | null>(null)
const starting = ref(false)
const saving = ref(false)
const notes = ref<Record<number, string>>({})
let timer: ReturnType<typeof setInterval> | undefined

async function refresh() {
  await load()
  const [a, tk] = await Promise.allSettled([http.get('/operator/approvals'), http.get('/operator/tasks', { params: { status: 'open' } })])
  if (a.status === 'fulfilled') approvals.value = a.value.data.data
  tasks.value = tk.status === 'fulfilled' ? tk.value.data.data : null
}
const working = computed(() => (data.value?.runs ?? []).some((r) => r.kind !== 'chat' && (r.status === 'queued' || r.status === 'running')))
onMounted(async () => {
  await refresh()
  timer = setInterval(() => { if (working.value) load() }, 5000)
})
onBeforeUnmount(() => clearInterval(timer))

const settings = computed(() => data.value?.settings)
const latestDaily = computed<Run | undefined>(() => data.value?.runs.find((r) => r.kind === 'daily'))
const latestRun = computed<Run | undefined>(() => data.value?.runs.find((r) => r.kind !== 'chat'))
const spendPct = computed(() => settings.value ? Math.min(100, (data.value!.month_cost_usd / Math.max(0.01, settings.value.max_usd_per_month)) * 100) : 0)
const nextRuns = computed(() => {
  const n = data.value?.next_runs
  if (!n) return []
  return (['hourly', 'daily', 'weekly'] as const).map((k) => ({ kind: k, label: kindLabel(k), at: n[k] ? whenNext(n[k]!) : null }))
})
const zoneDiffers = computed(() => !!data.value && otherZone(data.value.timezone))
const triggerLabel = (r: Run) => (r.trigger === 'manual' ? t('手动') : t('自动'))

async function toggle(on: boolean) {
  if (!data.value) return
  saving.value = true
  try {
    data.value.settings = (await http.put('/operator', { ...data.value.settings, enabled: on })).data.settings
    message.success(on ? t('AI 店长已开启') : t('AI 店长已暂停'))
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}

const runOptions = [
  { label: t('每小时巡检'), key: 'hourly' }, { label: t('每日计划'), key: 'daily' }, { label: t('每周复盘'), key: 'weekly' },
]
async function runNow(kind: string) {
  starting.value = true
  try {
    await http.post('/operator/run', { kind })
    message.success(t('AI 店长开始工作了，几分钟后在这里看结果'))
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    starting.value = false
  }
}

async function decide(a: Action, verb: 'approve' | 'reject') {
  const d = await send(a, verb, notes.value[a.id])
  if (d) {
    approvals.value = approvals.value.filter((x) => x.id !== a.id)
    if (data.value) data.value.pending_count = Math.max(0, data.value.pending_count - 1)
  }
}

async function closeTask(task: Task, status: 'done' | 'dismissed') {
  busyTask.value = task.id
  try {
    await http.patch(`/operator/tasks/${task.id}`, { status })
    tasks.value = (tasks.value ?? []).filter((x) => x.id !== task.id)
    message.success(status === 'done' ? t('已完成') : t('已忽略，AI 店长不会再提'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    busyTask.value = null
  }
}
const inbox = ref<'approvals' | 'tasks'>('approvals')
const openApproval = ref<number | null>(null)
const pct = (actual: number | null, target: number) => (actual === null || target <= 0 ? 0 : Math.min(100, (actual / target) * 100))
</script>

<template>
  <div class="page fill">
    <ManagerHead :title="t('AI 店长')"
      :sub="t('它每小时巡检异常、每天定计划干活、每周复盘，只在你设定的范围、上限和权限内行动；重要操作先等你批准，做错了 {0} 天内可以撤销。', [data?.undo_days ?? 7])">
      <RouterLink :to="{ name: 'ai-manager-chat' }"><NButton>{{ t('和 AI 店长对话') }}</NButton></RouterLink>
      <NButtonGroup v-if="data && settings">
        <NButton type="primary" :loading="starting" :disabled="working || !data.ai_ready" @click="runNow('daily')">{{ working ? t('工作中…') : t('立即运行一次') }}</NButton>
        <NDropdown :options="runOptions" trigger="click" :disabled="working || !data.ai_ready" @select="runNow">
          <NButton type="primary" :disabled="working || !data.ai_ready" :aria-label="t('选择运行类型')"><NIcon><ChevronDown /></NIcon></NButton>
        </NDropdown>
      </NButtonGroup>
    </ManagerHead>

    <div v-if="loading" class="center"><NSpin /></div>
    <template v-else-if="data && settings">
      <div v-if="!data.ai_ready" class="notice">
        {{ t('AI 店长需要 Claude API Key。') }}<RouterLink :to="{ name: 'leads' }">{{ t('去「获客雷达 › 设置」填写') }}</RouterLink>
      </div>

      <!-- status strip: on/off, what it is doing, when it runs next, and the numbers that matter -->
      <div class="strip" :class="{ on: settings.enabled }">
        <div class="state">
          <NSwitch :value="settings.enabled" :loading="saving" :disabled="!data.ai_ready" @update:value="toggle" />
          <div class="state-text">
            <div class="state-title"><span class="dot" :class="{ live: settings.enabled, busy: working }" />{{ settings.enabled ? t('AI 店长正在值班') : t('AI 店长已暂停') }}</div>
            <div class="muted ellipsis">
              <template v-if="working">{{ t('正在工作：{0}', [kindLabel(latestRun?.kind)]) }}</template>
              <template v-else-if="latestRun">{{ t('上一轮：{0}（{1}）· {2} · {3}', [kindLabel(latestRun.kind), triggerLabel(latestRun), when(latestRun.created_at), statusLabel(latestRun.status)]) }}</template>
              <template v-else>{{ t('还没有运行过') }}</template>
            </div>
          </div>
        </div>
        <div class="cell sched">
          <div v-for="n in nextRuns" :key="n.kind" class="sched-row">
            <span class="muted">{{ n.label }}</span><span class="sched-at" :class="{ off: !n.at }">{{ n.at ?? t('关闭') }}</span>
          </div>
          <RouterLink v-if="zoneDiffers" :to="{ name: 'settings-general' }" class="sched-zone" :title="t('运行时间按店铺时区设定；这里已换算成你电脑的时间。点击修改店铺时区')">{{ t('已换算为本地时间 · 店铺时区 {0}', [data.timezone]) }}</RouterLink>
        </div>
        <RouterLink :to="{ name: 'ai-manager-approvals' }" class="cell link-cell" :class="{ hot: data.pending_count }">
          <div class="muted">{{ t('等你审批') }}</div>
          <div class="cell-v big">{{ data.pending_count }}</div>
        </RouterLink>
        <div class="cell">
          <div class="muted">{{ t('今天已上架') }}</div>
          <div class="cell-v big">{{ data.usage.publish_per_day ?? 0 }}<small> / {{ settings.limits.publish_per_day }}</small></div>
        </div>
        <div class="cell">
          <div class="muted">{{ t('本月 AI 花费') }}</div>
          <div class="cell-v big">{{ usd(data.month_cost_usd) }}<small> / {{ usd(settings.max_usd_per_month) }}</small></div>
          <div class="bar"><span :style="{ width: spendPct + '%' }" /></div>
        </div>
      </div>

      <div class="fill-body board">
        <!-- today's plan -->
        <section class="panel">
          <div class="panel-head">
            <span>{{ t('今天的计划') }}</span>
            <span v-if="latestDaily" class="muted">{{ when(latestDaily.created_at) }} · {{ statusLabel(latestDaily.status) }}</span>
          </div>
          <div class="panel-body">
            <ul v-if="latestDaily?.plan.length" class="plan">
              <li v-for="(p, i) in latestDaily.plan" :key="i" :class="{ done: latestDaily.status === 'done' }">
                <NIcon :size="16" class="check"><CheckmarkCircle v-if="latestDaily.status === 'done'" /><EllipseOutline v-else /></NIcon>
                <span>{{ p.title }}</span>
              </li>
            </ul>
            <NEmpty v-else class="empty" :description="t('每日计划运行后，这里会列出它今天要做的事')" size="small" />
            <p v-if="latestDaily?.summary" class="summary">{{ latestDaily.summary }}</p>
            <p v-if="latestDaily?.error" class="err">{{ latestDaily.error }}</p>
          </div>
          <div class="panel-foot"><RouterLink :to="{ name: 'ai-manager-log' }" class="go">{{ t('查看工作日志') }} →</RouterLink></div>
        </section>

        <!-- goals & KPIs -->
        <section class="panel">
          <div class="panel-head">
            <span>{{ t('目标与 KPI') }}</span>
            <RouterLink :to="{ name: 'ai-manager-settings' }" class="go">{{ t('设定目标') }}</RouterLink>
          </div>
          <div class="panel-body">
            <div v-if="data.kpis.length" class="kpis">
              <div v-for="k in data.kpis" :key="k.id" class="kpi">
                <div class="kpi-top">
                  <span class="kpi-title ellipsis">{{ k.title }}</span>
                  <span v-if="k.on_track !== null" :class="['pace', { ok: k.on_track }]">{{ k.on_track ? t('进度正常') : t('落后') }}</span>
                </div>
                <div class="kpi-v">{{ num(k.actual) }} <small>/ {{ num(k.target) }}</small></div>
                <div class="bar"><span :style="{ width: pct(k.actual, k.target) + '%' }" /></div>
                <div class="muted">{{ metricLabel(k.metric) }} · {{ k.period === 'week' ? t('本周') : t('本月') }} {{ t('已过 {0}%', [k.period_elapsed_pct]) }}</div>
              </div>
            </div>
            <NEmpty v-else class="empty" :description="t('还没有设定 KPI。设定后 AI 店长每次运行都会对照它们。')" size="small" />
          </div>
        </section>

        <!-- inbox: what waits for the merchant -->
        <section class="panel">
          <div class="panel-head inbox-head">
            <div class="seg" role="tablist">
              <button role="tab" :aria-selected="inbox === 'approvals'" :class="{ on: inbox === 'approvals' }" @click="inbox = 'approvals'">
                {{ t('等你审批') }}<span v-if="data.pending_count" class="pill">{{ data.pending_count }}</span>
              </button>
              <button v-if="tasks" role="tab" :aria-selected="inbox === 'tasks'" :class="{ on: inbox === 'tasks' }" @click="inbox = 'tasks'">
                {{ t('给你的待办') }}<span v-if="tasks.length" class="pill">{{ tasks.length }}</span>
              </button>
            </div>
            <RouterLink v-if="inbox === 'approvals'" :to="{ name: 'ai-manager-approvals' }" class="go">{{ t('全部') }}</RouterLink>
          </div>
          <div class="panel-body flush">
            <template v-if="inbox === 'approvals'">
              <div v-if="approvals.length" class="rows">
                <div v-for="a in approvals.slice(0, 8)" :key="a.id" class="item" :class="{ open: openApproval === a.id }">
                  <button class="item-main" :aria-expanded="openApproval === a.id" @click="openApproval = openApproval === a.id ? null : a.id">
                    <span class="item-title ellipsis">{{ toolLabel(a.tool, a.label) }}</span>
                    <span class="muted">{{ when(a.created_at) }}</span>
                  </button>
                  <div v-if="a.reason" class="item-sub" :class="{ clip: openApproval !== a.id }">{{ a.reason }}</div>
                  <template v-if="openApproval === a.id">
                    <div v-if="previewOf(a.preview)" class="muted preview">{{ previewOf(a.preview) }}</div>
                    <NInput v-model:value="notes[a.id]" size="small" :placeholder="t('不批准的理由（可选）')" maxlength="500" />
                  </template>
                  <div class="item-actions">
                    <NButton size="tiny" quaternary :loading="busy === a.id" @click="decide(a, 'reject')">{{ t('不批准') }}</NButton>
                    <NButton size="tiny" type="primary" :loading="busy === a.id" @click="decide(a, 'approve')">{{ t('批准') }}</NButton>
                  </div>
                </div>
              </div>
              <NEmpty v-else class="empty" :description="t('没有等你审批的操作')" size="small" />
            </template>
            <template v-else-if="tasks">
              <div v-if="tasks.length" class="rows">
                <div v-for="task in tasks" :key="task.id" class="item">
                  <div class="item-main static">
                    <span class="item-title ellipsis"><span class="tag" :class="{ high: task.priority === 'high' }">{{ taskAreas[task.area] ?? task.area }}</span>{{ task.title }}</span>
                  </div>
                  <div class="muted">{{ priorityLabel(task.priority) }}<template v-if="task.due_on"> · {{ t('截止 {0}', [task.due_on]) }}</template></div>
                  <div v-if="task.body" class="item-sub clip">{{ task.body }}</div>
                  <div class="item-actions">
                    <RouterLink v-if="task.subject_type === 'order' && task.subject_id" :to="{ name: 'order', params: { id: task.subject_id } }" class="go">{{ t('查看订单') }}</RouterLink>
                    <NButton size="tiny" quaternary :loading="busyTask === task.id" @click="closeTask(task, 'dismissed')">{{ t('忽略') }}</NButton>
                    <NButton size="tiny" type="primary" :loading="busyTask === task.id" @click="closeTask(task, 'done')">{{ t('完成') }}</NButton>
                  </div>
                </div>
              </div>
              <NEmpty v-else class="empty" :description="t('没有待办')" size="small" />
            </template>
          </div>
        </section>
      </div>
    </template>
  </div>
</template>

<style scoped src="./manager.css"></style>
<style scoped>
.ellipsis { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
/* status strip */
.strip { display: grid; grid-template-columns: minmax(230px, 1.4fr) minmax(200px, 1.2fr) repeat(3, minmax(0, 1fr)); border: 1px solid var(--border); border-radius: 12px; background: #fff; flex: none; overflow: hidden; }
.strip.on { border-color: var(--brand-500); }
.strip > * { padding: 14px 16px; min-width: 0; border-left: 1px solid var(--border); }
.strip > :first-child { border-left: 0; }
.state { display: flex; align-items: center; gap: 12px; }
.state-text { min-width: 0; display: grid; gap: 2px; }
.state-title { font-size: 15px; font-weight: 600; display: flex; align-items: center; gap: 8px; }
.strip.on .state-title { color: var(--brand-700); }
.dot { width: 8px; height: 8px; border-radius: 50%; background: var(--border); flex: none; }
.dot.live { background: var(--brand-600, #0E8A5F); box-shadow: 0 0 0 3px var(--brand-50); }
.dot.busy { animation: pulse 1.4s infinite ease-in-out; }
@keyframes pulse { 50% { opacity: .35; } }
.cell { display: grid; gap: 4px; align-content: center; }
.cell-v { font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cell-v.big { font-size: 20px; line-height: 1.2; }
.cell-v small { font-size: 12px; color: var(--ink-muted); font-weight: 400; }
.sched { gap: 2px; font-size: 12px; }
.sched-row { display: flex; justify-content: space-between; gap: 8px; white-space: nowrap; }
.sched-at { font-weight: 600; overflow: hidden; text-overflow: ellipsis; }
.sched-zone { color: var(--ink-muted); font-size: 11px; text-decoration: none; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sched-zone:hover { color: var(--brand-600, #0E8A5F); }
.sched-at.off { font-weight: 400; color: var(--ink-muted); }
.link-cell { color: inherit; text-decoration: none; }
.link-cell:hover, .link-cell.hot { background: var(--brand-50); }
.link-cell.hot .cell-v { color: var(--brand-700); }
/* three equal-height columns */
.board { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
.empty { margin-top: 32px; }
.plan { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; font-size: 13px; line-height: 1.5; }
.plan li { display: flex; gap: 8px; align-items: flex-start; }
.check { color: var(--ink-muted); margin-top: 2px; flex: none; }
.plan li.done .check { color: var(--brand-600, #0E8A5F); }
.summary { white-space: pre-wrap; margin: 14px 0 0; padding: 10px 12px; background: var(--brand-50); border-radius: 8px; font-size: 13px; line-height: 1.6; }
.kpis { display: grid; gap: 10px; }
.kpi { border: 1px solid var(--border); border-radius: 10px; padding: 10px 12px; display: grid; gap: 6px; }
.kpi-top { display: flex; justify-content: space-between; gap: 8px; align-items: center; }
.kpi-title { font-size: 13px; font-weight: 600; }
.kpi-v { font-size: 18px; font-weight: 600; }
.kpi-v small { font-size: 12px; color: var(--ink-muted); font-weight: 400; }
.pace { font-size: 12px; color: var(--ink-muted); white-space: nowrap; }
.pace.ok { color: var(--brand-700); font-weight: 600; }
/* inbox */
.inbox-head { padding-top: 8px; padding-bottom: 8px; }
.seg { display: flex; gap: 4px; }
.seg button { display: inline-flex; align-items: center; gap: 6px; border: 0; background: none; font: inherit; font-size: 13px; font-weight: 500; color: var(--ink-muted); padding: 6px 10px; border-radius: 8px; cursor: pointer; }
.seg button:hover { color: var(--ink); }
.seg button.on { background: var(--brand-50); color: var(--brand-700); font-weight: 600; }
.panel-body.flush { padding: 0; }
.rows { display: grid; }
.item { display: grid; gap: 4px; padding: 12px 16px; border-bottom: 1px solid var(--border); font-size: 13px; }
.item.open { background: #fafafa; }
.item-main { display: flex; justify-content: space-between; align-items: center; gap: 8px; background: none; border: 0; padding: 0; font: inherit; color: inherit; text-align: left; cursor: pointer; }
.item-main.static { cursor: default; }
.item-title { font-weight: 600; min-width: 0; }
.item-sub { line-height: 1.5; white-space: pre-wrap; word-break: break-word; }
.clip { overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; white-space: normal; }
.preview { white-space: pre-wrap; word-break: break-word; }
.item-actions { display: flex; justify-content: flex-end; align-items: center; gap: 6px; margin-top: 2px; }
.tag { display: inline-block; font-size: 11px; font-weight: 500; padding: 0 6px; margin-right: 6px; border-radius: 4px; border: 1px solid var(--border); color: var(--ink-muted); }
.tag.high { border-color: var(--brand-500); color: var(--brand-700); background: var(--brand-50); }
@media (max-width: 1100px) {
  .board { grid-template-columns: 1fr; }
  .strip { grid-template-columns: 1fr 1fr; }
  .strip > :first-child { grid-column: 1 / -1; }
  .strip > :nth-child(n + 2) { border-left: 0; border-top: 1px solid var(--border); }
  .strip > :nth-child(odd):not(:first-child) { border-left: 1px solid var(--border); }
}
</style>
