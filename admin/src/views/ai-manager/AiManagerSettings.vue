<script setup lang="ts">
/**
 * AI 店长 › 目标与权限: the merchant's goals and KPIs (its memory), the notes it wrote itself, what it may do (areas and a
 * per-tool permission matrix: auto / approve / off), when it runs, how much it may spend, and the hard limits.
 */
import { computed, onMounted, ref } from 'vue'
import { NButton, NDynamicTags, NEmpty, NInput, NInputNumber, NRadioButton, NRadioGroup, NSelect, NSpin, NSwitch, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'
import ManagerHead from './ManagerHead.vue'
import { areaLabel, areas, hours, limits, metricLabel, metrics, num, periods, toolLabel, usd, weekdays, type Memory, type Mode, type Settings, type Tool } from './labels'
import { useOperator } from './useOperator'

const message = useMessage()
const { data, loading, load } = useOperator()
const settings = ref<Settings | null>(null)
const memories = ref<Memory[]>([])
const saving = ref(false)
const saved = ref('')   // the settings as last loaded or saved, to tell when there are unsaved changes
const dirty = computed(() => !!settings.value && JSON.stringify(settings.value) !== saved.value)
function reset() {
  if (saved.value) settings.value = JSON.parse(saved.value) as Settings
}

onMounted(async () => {
  await load()
  if (data.value) { settings.value = JSON.parse(JSON.stringify(data.value.settings)) as Settings; saved.value = JSON.stringify(settings.value) }
  try {
    memories.value = (await http.get('/operator/memories')).data.data
  } catch (e) {
    message.error(errorMessage(e))
  }
})

async function save() {
  if (!settings.value) return
  saving.value = true
  try {
    settings.value = (await http.put('/operator', settings.value)).data.settings
    saved.value = JSON.stringify(settings.value)
    message.success(t('已保存'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}

// ---- goals, KPIs and the AI's own notes ----
const marketOptions = computed(() => (data.value?.markets ?? []).map((m) => ({ label: m.name, value: m.id })))
const draft = ref<{ kind: 'goal' | 'kpi'; title: string; metric: string; market_id: number | null; target: number | null; period: 'week' | 'month' }>(
  { kind: 'kpi', title: '', metric: 'revenue', market_id: null, target: null, period: 'month' })
const savingMemory = ref(false)
const goalsAndKpis = computed(() => memories.value.filter((m) => m.kind === 'goal' || m.kind === 'kpi'))
const lessons = computed(() => memories.value.filter((m) => m.kind !== 'goal' && m.kind !== 'kpi'))
const marketName = (id: number | null) => (id ? data.value?.markets.find((m) => m.id === id)?.name ?? `#${id}` : t('全部市场'))
async function addMemory() {
  const d = draft.value
  if (!d.title.trim()) return
  savingMemory.value = true
  try {
    const body = d.kind === 'kpi'
      ? { kind: 'kpi', title: d.title, data: { metric: d.metric, market_id: d.market_id, target: d.target ?? 0, period: d.period } }
      : { kind: 'goal', title: d.title, pinned: true }
    memories.value.unshift((await http.post('/operator/memories', body)).data.data)
    draft.value = { ...d, title: '', target: null }
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    savingMemory.value = false
  }
}
async function removeMemory(m: Memory) {
  try {
    await http.delete(`/operator/memories/${m.id}`)
    memories.value = memories.value.filter((x) => x.id !== m.id)
  } catch (e) {
    message.error(errorMessage(e))
  }
}
const kindName = (k: Memory['kind']) => ({ lesson: t('经验'), decision: t('决定'), note: t('备忘'), goal: t('目标'), kpi: 'KPI' }[k])

// ---- the permission matrix ----
function modeOf(tool: Tool): Mode {
  const mode = settings.value?.permissions[tool.name] ?? tool.default
  return tool.locked && mode === 'auto' ? 'approve' : mode   // e.g. messages to customers always wait for you
}
function setMode(tool: Tool, mode: Mode) {
  if (!settings.value) return
  settings.value.permissions = { ...settings.value.permissions, [tool.name]: mode }
}
function setArea(area: string, mode: Mode) {
  for (const tool of (data.value?.registry ?? []).filter((x) => x.area === area)) setMode(tool, tool.locked && mode === 'auto' ? 'approve' : mode)
}
const toolsByArea = computed(() => {
  const out: { area: string; label: string; tools: Tool[] }[] = []
  for (const tool of (data.value?.registry ?? []).filter((x) => x.risk !== 'read')) {
    let g = out.find((x) => x.area === tool.area)
    if (!g) out.push(g = { area: tool.area, label: areaLabel(tool.area), tools: [] })
    g.tools.push(tool)
  }
  return out
})
// ---- the section menu: direction, then one page per area (its switch, tool permissions and limits together) ----
const section = ref<string>('goals')
const generalSections = computed(() => [
  { key: 'goals', label: t('目标与 KPI'), badge: goalsAndKpis.value.length ? String(goalsAndKpis.value.length) : '' },
  { key: 'schedule', label: t('运行时间与预算'), badge: '' },
  { key: 'sources', label: t('采集来源'), badge: '' },
  { key: 'notes', label: t('AI 店长的笔记'), badge: lessons.value.length ? String(lessons.value.length) : '' },
])
const currentArea = computed(() => areas.find((a) => a.key === section.value))
const areaTools = computed(() => toolsByArea.value.find((g) => g.area === section.value)?.tools ?? [])
const areaLimits = computed(() => limits.filter((l) => l.area === section.value))
const approveCount = (area: string) => (data.value?.registry ?? []).filter((x) => x.area === area && x.risk !== 'read' && modeOf(x) === 'approve').length
const usedOf = (tool: Tool) => (tool.limit ? data.value?.usage[tool.limit] : undefined)
</script>

<template>
  <div class="page fill">
    <ManagerHead :title="t('目标与权限')" :sub="t('告诉 AI 店长你要什么（目标和 KPI），再决定它能做什么、什么要先问你、什么时候运行、最多花多少钱。所有上限都由系统强制执行，AI 无法越过。')">
      <span v-if="dirty" class="unsaved">{{ t('有未保存的更改') }}</span>
      <NButton v-if="dirty" :disabled="saving" @click="reset">{{ t('放弃') }}</NButton>
      <NButton type="primary" :loading="saving" :disabled="!settings || !dirty" @click="save">{{ t('保存设置') }}</NButton>
    </ManagerHead>

    <div v-if="loading || !settings" class="center"><NSpin /></div>
    <div v-else class="fill-body shell">
      <!-- section menu -->
      <nav class="menu" :aria-label="t('设置分类')">
        <div class="menu-group">{{ t('方向') }}</div>
        <button v-for="s in generalSections" :key="s.key" class="menu-item" :class="{ on: section === s.key }" @click="section = s.key">
          <span>{{ s.label }}</span><span v-if="s.badge" class="menu-meta">{{ s.badge }}</span>
        </button>
        <div class="menu-group">{{ t('能力与权限') }}</div>
        <button v-for="a in areas" :key="a.key" class="menu-item" :class="{ on: section === a.key }" @click="section = a.key">
          <span class="menu-label"><span class="state-dot" :class="{ on: settings.areas[a.key] !== false }" />{{ a.label }}</span>
          <span class="menu-meta">{{ approveCount(a.key) ? t('{0} 项需审批', [approveCount(a.key)]) : '' }}</span>
        </button>
      </nav>

      <!-- one section at a time -->
      <section class="panel detail">
        <!-- goals & KPIs -->
        <template v-if="section === 'goals'">
          <div class="panel-head"><span>{{ t('目标与 KPI') }}</span><span class="muted">{{ t('AI 店长每次运行都会看到这些目标和 KPI 的实际进度，每周复盘时对照检查。') }}</span></div>
          <div class="panel-body">
            <div class="block">
              <div class="label">{{ t('一句话方向') }}</div>
              <NInput v-model:value="settings.goals" type="textarea" :autosize="{ minRows: 2, maxRows: 5 }" maxlength="2000"
                :placeholder="t('用一句话告诉它方向，例如：这个月主推美国市场的珍珠耳环，客单价 30–60 美元，风格简约轻奢')" />
            </div>
            <div class="block">
              <div class="label">{{ t('添加目标或 KPI') }}</div>
              <div class="mem-form">
                <NRadioGroup v-model:value="draft.kind" size="small">
                  <NRadioButton value="kpi">KPI</NRadioButton>
                  <NRadioButton value="goal">{{ t('目标') }}</NRadioButton>
                </NRadioGroup>
                <NInput v-model:value="draft.title" size="small" maxlength="200" class="grow" :placeholder="draft.kind === 'kpi' ? t('例如：美国站月销售额') : t('例如：圣诞前把珍珠系列做成爆款')" />
                <template v-if="draft.kind === 'kpi'">
                  <NSelect v-model:value="draft.metric" :options="metrics" size="small" class="w140" />
                  <NSelect v-model:value="draft.market_id" :options="marketOptions" size="small" clearable class="w140" :placeholder="t('全部市场')" />
                  <NInputNumber v-model:value="draft.target" :min="0" size="small" :show-button="false" class="w100" :placeholder="t('目标值')" />
                  <NSelect v-model:value="draft.period" :options="periods" size="small" class="w90" />
                </template>
                <NButton size="small" type="primary" :loading="savingMemory" :disabled="!draft.title.trim() || (draft.kind === 'kpi' && draft.target === null)" @click="addMemory">{{ t('添加') }}</NButton>
              </div>
            </div>
            <table v-if="goalsAndKpis.length" class="table">
              <thead><tr><th>{{ t('目标') }}</th><th>{{ t('指标') }}</th><th class="r">{{ t('实际 / 目标') }}</th><th class="wbar">{{ t('进度') }}</th><th /></tr></thead>
              <tbody>
                <tr v-for="m in goalsAndKpis" :key="m.id">
                  <td><span class="tag" :class="{ kpi: m.kind === 'kpi' }">{{ kindName(m.kind) }}</span>{{ m.title }}</td>
                  <td class="muted">
                    <template v-if="m.progress">{{ metricLabel(m.progress.metric) }} · {{ marketName(m.progress.market_id) }} · {{ m.progress.period === 'week' ? t('本周') : t('本月') }}</template>
                    <template v-else>—</template>
                  </td>
                  <td class="r nowrap">
                    <template v-if="m.progress">{{ num(m.progress.actual) }} / {{ num(m.progress.target) }}</template>
                  </td>
                  <td>
                    <template v-if="m.progress">
                      <div class="bar"><span :style="{ width: (m.progress.actual === null || m.progress.target <= 0 ? 0 : Math.min(100, m.progress.actual / m.progress.target * 100)) + '%' }" /></div>
                      <span v-if="m.progress.on_track !== null" :class="['pace', { ok: m.progress.on_track }]">{{ m.progress.on_track ? t('进度正常') : t('落后') }} · {{ t('已过 {0}%', [m.progress.period_elapsed_pct]) }}</span>
                    </template>
                  </td>
                  <td class="r"><button class="link small" @click="removeMemory(m)">{{ t('删除') }}</button></td>
                </tr>
              </tbody>
            </table>
            <NEmpty v-else class="empty" :description="t('还没有设定目标或 KPI')" size="small" />
          </div>
        </template>

        <!-- the AI's own notes -->
        <template v-else-if="section === 'notes'">
          <div class="panel-head"><span>{{ t('AI 店长的笔记') }}</span><span class="muted">{{ t('它在复盘时写下的经验和决定，下次运行会参考。不对的可以删掉。') }}</span></div>
          <div class="panel-body flush">
            <ul v-if="lessons.length" class="notes">
              <li v-for="m in lessons" :key="m.id">
                <div class="note-main">
                  <div><span class="tag">{{ kindName(m.kind) }}</span><strong>{{ m.title }}</strong> <span class="muted">· {{ new Date(m.created_at).toLocaleDateString() }}</span></div>
                  <div v-if="m.body" class="muted body">{{ m.body }}</div>
                </div>
                <button class="link small" @click="removeMemory(m)">{{ t('删除') }}</button>
              </li>
            </ul>
            <NEmpty v-else class="empty" :description="t('还没有笔记')" size="small" />
          </div>
        </template>

        <!-- schedule & budget -->
        <template v-else-if="section === 'schedule'">
          <div class="panel-head"><span>{{ t('运行时间与预算') }}</span><span class="muted">{{ t('时区：{0}', [data?.timezone ?? 'UTC']) }}</span></div>
          <div class="panel-body">
            <div class="cols">
              <div class="rows-form">
                <div class="label">{{ t('运行时间（{0}）', [data?.timezone ?? 'UTC']) }}</div>
                <label class="row-field">
                  <span>{{ t('每小时巡检') }}<span class="muted block-sub">{{ t('只查异常，花费约为每轮预算的 1/4') }}</span></span>
                  <NSwitch v-model:value="settings.schedule.hourly" size="small" />
                </label>
                <label class="row-field">
                  <span>{{ t('每日计划') }}</span>
                  <NSelect v-model:value="settings.schedule.daily_hour" :options="hours" size="small" class="num" />
                </label>
                <label class="row-field">
                  <span>{{ t('每周复盘') }}</span>
                  <span class="pair">
                    <NSelect v-model:value="settings.schedule.weekly_day" :options="weekdays" size="small" class="num" />
                    <NSelect v-model:value="settings.schedule.weekly_hour" :options="hours" size="small" class="num" />
                  </span>
                </label>
              </div>
              <div class="rows-form">
                <div class="label">{{ t('预算') }}</div>
                <label class="row-field">
                  <span>{{ t('每轮 AI 预算（美元）') }}</span>
                  <NInputNumber v-model:value="settings.max_usd_per_run" :min="0.2" :max="50" :step="0.5" :precision="2" size="small" :show-button="false" class="num" />
                </label>
                <label class="row-field">
                  <span>{{ t('每月 AI 预算（美元）') }}</span>
                  <NInputNumber v-model:value="settings.max_usd_per_month" :min="1" :max="2000" :step="5" :precision="2" size="small" :show-button="false" class="num" />
                </label>
                <label class="row-field">
                  <span>{{ t('AI 档位') }}</span>
                  <NRadioGroup v-model:value="settings.ai_model" size="small">
                    <NRadioButton value="quality">{{ t('品质优先') }}</NRadioButton>
                    <NRadioButton value="economy">{{ t('省钱') }}</NRadioButton>
                  </NRadioGroup>
                </label>
                <div class="muted level-note">{{ settings.ai_model === 'economy'
                  ? t('每小时巡检、对话、线索打分和前台导购用更便宜的模型（约省一半）；每日计划、每周复盘和对外文案仍用最强模型。')
                  : t('所有 AI 工作都用最强模型。') }} {{ t('没有异常的小时不会调用 AI。') }}</div>
                <label class="row-field">
                  <span>{{ t('审批有效期（小时）') }}</span>
                  <NInputNumber v-model:value="settings.approval_expires_hours" :min="1" :max="336" size="small" :show-button="false" class="num" />
                </label>
                <div v-if="data" class="spend">
                  <div class="muted">{{ t('本月已花 {0} / {1}', [usd(data.month_cost_usd), usd(settings.max_usd_per_month)]) }}</div>
                  <div class="bar"><span :style="{ width: Math.min(100, data.month_cost_usd / Math.max(0.01, settings.max_usd_per_month) * 100) + '%' }" /></div>
                </div>
              </div>
            </div>
            <p class="muted fine">{{ t('AI 店长会尽力提升流量和销量，但不能保证盈利。改价、品牌和高风险商品仍由你来决定。') }}</p>
          </div>
        </template>

        <!-- sources -->
        <template v-else-if="section === 'sources'">
          <div class="panel-head"><span>{{ t('采集来源') }}</span></div>
          <div class="panel-body">
            <div class="block">
              <div class="label">{{ t('供应商网站') }}</div>
              <p class="muted top">{{ t('只允许从这些网站采集商品（填你合作的批发商、1688 店铺等的域名）。不填就只从审核池里挑。') }}</p>
              <NDynamicTags v-model:value="settings.supplier_sites" />
            </div>
            <label class="row-field bordered">
              <span><span class="strong">{{ t('上网查趋势') }}</span><span class="muted block-sub">{{ t('每天最多 5 次网页搜索，用来研究流行款和关键词') }}</span></span>
              <NSwitch v-model:value="settings.web_research" size="small" />
            </label>
          </div>
        </template>

        <!-- one area: on/off, its tools' permissions and its limits -->
        <template v-else-if="currentArea">
          <div class="panel-head area-head">
            <div class="area-title">
              <span>{{ currentArea.label }}</span>
              <span class="muted area-desc">{{ currentArea.desc }}</span>
            </div>
            <label class="area-switch">
              <span class="muted">{{ settings.areas[currentArea.key] !== false ? t('已开启') : t('已关闭') }}</span>
              <NSwitch :value="settings.areas[currentArea.key] !== false" @update:value="(v: boolean) => (settings!.areas[currentArea!.key] = v)" />
            </label>
          </div>
          <div class="panel-body" :class="{ off: settings.areas[currentArea.key] === false }">
            <div v-if="areaTools.length" class="block">
              <div class="label-row">
                <span class="label">{{ t('工具权限') }}</span>
                <span class="area-set">
                  <button class="link small" @click="setArea(currentArea.key, 'auto')">{{ t('全部自动') }}</button>
                  <button class="link small" @click="setArea(currentArea.key, 'approve')">{{ t('全部审批') }}</button>
                </span>
              </div>
              <table class="table perms">
                <tbody>
                  <tr v-for="tool in areaTools" :key="tool.name">
                    <td>
                      <div class="perm-name">
                        {{ toolLabel(tool.name, tool.label) }}
                        <span v-if="tool.risk === 'high'" class="tag">{{ t('高风险') }}</span>
                        <span v-if="tool.undo" class="tag soft">{{ t('可撤销') }}</span>
                      </div>
                      <div v-if="usedOf(tool) !== undefined && tool.limit" class="muted">{{ t(tool.period === 'week' ? '本周已用 {0} / {1}' : '今天已用 {0} / {1}', [usedOf(tool), settings.limits[tool.limit] ?? 0]) }}</div>
                    </td>
                    <td class="r">
                      <NRadioGroup :value="modeOf(tool)" size="small" @update:value="(v: Mode) => setMode(tool, v)">
                        <NRadioButton value="auto" :disabled="tool.locked">{{ t('自动') }}</NRadioButton>
                        <NRadioButton value="approve">{{ t('需审批') }}</NRadioButton>
                        <NRadioButton value="off">{{ t('关闭') }}</NRadioButton>
                      </NRadioGroup>
                    </td>
                  </tr>
                </tbody>
              </table>
              <p class="muted fine-left">{{ t('自动：直接执行；需审批：先放进审批队列，你批准后才执行；关闭：AI 不能用。标为高风险的工具建议保留审批。') }}</p>
            </div>
            <div v-if="areaLimits.length" class="block">
              <div class="label">{{ t('上限') }}<span class="muted"> · {{ t('这些上限由系统强制执行，AI 无法超过。设为 0 等于不做这件事。') }}</span></div>
              <div class="limit-grid">
                <label v-for="l in areaLimits" :key="l.key" class="row-field bordered">
                  <span>{{ l.label }}</span>
                  <NInputNumber v-model:value="settings.limits[l.key]" :min="0" :max="l.max" size="small" :show-button="false" class="num" />
                </label>
              </div>
            </div>
          </div>
        </template>
      </section>
    </div>
  </div>
</template>

<style scoped src="./manager.css"></style>
<style scoped>
.unsaved { font-size: 13px; color: var(--brand-700); }
.shell { display: grid; grid-template-columns: 232px minmax(0, 1fr); gap: 16px; }
/* menu */
.menu { display: flex; flex-direction: column; gap: 1px; overflow-y: auto; min-height: 0; padding-right: 4px; }
.menu-group { font-size: 11px; font-weight: 600; letter-spacing: .04em; color: var(--ink-muted); text-transform: uppercase; padding: 12px 10px 6px; }
.menu-group:first-child { padding-top: 0; }
.menu-item { display: flex; justify-content: space-between; align-items: center; gap: 8px; width: 100%; text-align: left; background: none; border: 0; border-radius: 8px; padding: 5px 10px; line-height: 20px; font: inherit; font-size: 13px; color: var(--ink); cursor: pointer; }
.menu-item:hover { background: #f5f5f5; }
.menu-item.on { background: var(--brand-50); color: var(--brand-700); font-weight: 600; }
.menu-label { display: inline-flex; align-items: center; gap: 8px; min-width: 0; }
.menu-meta { font-size: 11px; color: var(--ink-muted); font-weight: 400; white-space: nowrap; }
.state-dot { width: 7px; height: 7px; border-radius: 50%; background: var(--border); flex: none; }
.state-dot.on { background: var(--brand-600, #0E8A5F); }
/* detail panel */
.detail .panel-head { justify-content: flex-start; gap: 12px; flex-wrap: wrap; }
.detail .panel-head > .muted { font-size: 12px; }
.panel-body { padding: 18px 20px; }
.panel-body.flush { padding: 0; }
.panel-body.off { opacity: .45; }
.block { display: grid; gap: 8px; margin-bottom: 22px; }
.block:last-child { margin-bottom: 0; }
.label { font-size: 13px; font-weight: 600; }
.label .muted { font-weight: 400; }
.label-row { display: flex; justify-content: space-between; align-items: center; }
.area-set { display: flex; gap: 14px; }
.link.small { margin: 0; font-size: 12px; white-space: nowrap; }
.mem-form { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.grow { flex: 1; min-width: 200px; }
.w140 { width: 140px; } .w100 { width: 100px; } .w90 { width: 90px; }
.table { width: 100%; border-collapse: collapse; font-size: 13px; }
.table th { text-align: left; font-size: 12px; font-weight: 500; color: var(--ink-muted); padding: 8px 10px; border-bottom: 1px solid var(--border); background: #fafafa; }
.table td { padding: 10px; border-bottom: 1px solid var(--border); vertical-align: middle; }
.table tr:last-child td { border-bottom: 0; }
.table.perms { border: 1px solid var(--border); border-radius: 10px; border-collapse: separate; border-spacing: 0; }
.r { text-align: right; }
.nowrap { white-space: nowrap; }
.wbar { width: 200px; }
.table .bar { margin-bottom: 4px; }
.pace { font-size: 12px; color: var(--ink-muted); }
.pace.ok { color: var(--brand-700); }
.tag { display: inline-block; font-size: 11px; line-height: 18px; padding: 0 6px; margin-right: 6px; border-radius: 4px; border: 1px solid var(--border); color: var(--ink-muted); font-weight: 500; }
.tag.kpi { border-color: var(--brand-500); color: var(--brand-700); background: var(--brand-50); }
.tag.soft { border-color: transparent; background: #f5f5f5; }
.perm-name { display: flex; align-items: center; gap: 4px; flex-wrap: wrap; font-weight: 500; }
.perm-name .tag { margin: 0 0 0 4px; }
.fine-left { margin: 8px 0 0; }
.notes { list-style: none; margin: 0; padding: 0; }
.notes li { display: flex; justify-content: space-between; gap: 12px; align-items: flex-start; padding: 12px 20px; border-bottom: 1px solid var(--border); font-size: 13px; }
.note-main { min-width: 0; display: grid; gap: 4px; }
.body { white-space: pre-wrap; }
.cols { display: grid; grid-template-columns: 1fr 1fr; gap: 28px; }
.rows-form { display: grid; gap: 10px; align-content: start; }
.row-field { display: flex; justify-content: space-between; align-items: center; gap: 12px; font-size: 13px; }
.row-field.bordered { border: 1px solid var(--border); border-radius: 10px; padding: 10px 12px; }
.block-sub { display: block; font-size: 12px; }
.strong { font-weight: 600; }
.limit-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 8px; }
.num { width: 96px; flex: none; }
.pair { display: flex; gap: 6px; }
.spend { display: grid; gap: 6px; margin-top: 4px; padding-top: 12px; border-top: 1px solid var(--border); }
.fine { margin: 24px 0 0; }
.level-note { font-size: 12px; line-height: 1.5; }
.empty { margin: 40px 0; }
.area-head { justify-content: space-between !important; flex-wrap: nowrap !important; padding: 14px 20px; }
.area-title { display: grid; gap: 2px; min-width: 0; }
.area-title > span:first-child { font-size: 15px; }
.area-desc { font-size: 12px; font-weight: 400; line-height: 1.5; }
.area-switch { display: flex; align-items: center; gap: 8px; flex: none; font-weight: 400; }
@media (max-width: 1100px) {
  .shell { grid-template-columns: 1fr; }
  .menu { flex-direction: row; flex-wrap: wrap; gap: 4px; }
  .menu-group { width: 100%; padding: 8px 4px 2px; }
  .menu-item { width: auto; }
  .menu-meta { display: none; }
  .cols { grid-template-columns: 1fr; }
}
</style>
