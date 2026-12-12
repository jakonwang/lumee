<script setup lang="ts">
/** AI 店长 › 工作日志: every run (hourly check, daily plan, weekly review, chat) with its plan, report, cost and each action, which can be undone. */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { NCard, NEmpty, NRadioButton, NRadioGroup, NSpin, NTag, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'
import ManagerHead from './ManagerHead.vue'
import ActionItem from './ActionItem.vue'
import { kindLabel, logRows, statusLabel, usd, when, type Action, type Kind, type Run } from './labels'
import { useOperator } from './useOperator'

const message = useMessage()
const { data, loading, load } = useOperator()
const kind = ref<Kind | ''>('')
const open = ref<Record<number, Action[] | 'loading'>>({})
let timer: ReturnType<typeof setInterval> | undefined

const runs = computed<Run[]>(() => data.value?.runs ?? [])
const rows = computed(() => logRows(runs.value))
const working = computed(() => runs.value.some((r) => r.status === 'queued' || r.status === 'running'))
const reload = () => load(kind.value ? { kind: kind.value } : {})
onMounted(async () => {
  await reload()
  timer = setInterval(async () => {
    if (!working.value) return
    await reload()
    for (const r of runs.value) if (Array.isArray(open.value[r.id])) loadActions(r.id)
  }, 5000)
})
onBeforeUnmount(() => clearInterval(timer))

function filter(k: Kind | '') {
  kind.value = k
  open.value = {}
  reload()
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
function replace(runId: number, d: Action) {
  const list = open.value[runId]
  if (Array.isArray(list)) {
    const i = list.findIndex((x) => x.id === d.id)
    if (i >= 0) list[i] = d
  }
}
const triggerLabel = (r: Run) => (r.trigger === 'manual' ? t('手动') : r.trigger === 'chat' ? t('对话') : t('定时'))
</script>

<template>
  <div class="page">
    <ManagerHead :title="t('工作日志')" :sub="t('AI 店长每一轮做了什么、为什么做、花了多少钱。{0} 天内的操作可以撤销。', [data?.undo_days ?? 7])" />

    <NRadioGroup :value="kind" size="small" @update:value="filter">
      <NRadioButton value="">{{ t('全部') }}</NRadioButton>
      <NRadioButton value="hourly">{{ t('每小时巡检') }}</NRadioButton>
      <NRadioButton value="daily">{{ t('每日计划') }}</NRadioButton>
      <NRadioButton value="weekly">{{ t('每周复盘') }}</NRadioButton>
      <NRadioButton value="chat">{{ t('对话') }}</NRadioButton>
    </NRadioGroup>

    <div v-if="loading" class="center"><NSpin /></div>
    <NEmpty v-else-if="!runs.length" :description="t('还没有运行记录')" class="empty" />
    <div v-else class="runs">
      <NCard v-for="{ run: r, runs: same } in rows" :key="r.id" size="small" class="run">
        <div class="run-head">
          <div>
            <strong>{{ same.length > 1 ? `${when(same[same.length - 1]!.created_at)} – ${when(r.created_at)}` : when(r.created_at) }}</strong>
            <span class="muted"> · {{ kindLabel(r.kind) }} · {{ same.length > 1 ? t('连续 {0} 次，结果相同', [same.length]) : triggerLabel(r) }}</span>
            <div v-if="r.kind === 'chat' && r.title" class="chat-title">
              <RouterLink :to="{ name: 'ai-manager-chat', query: { c: String(r.id) } }" class="go">“{{ r.title }}”</RouterLink>
            </div>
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
        <button v-if="same.length === 1 && (r.actions_count || r.status !== 'queued')" class="link toggle" @click="toggleActions(r.id)">
          {{ open[r.id] ? t('收起操作记录') : t('查看操作记录') }}
        </button>
        <div v-if="open[r.id] === 'loading'" class="center small"><NSpin size="small" /></div>
        <ul v-else-if="open[r.id]" class="actions">
          <li v-if="!(open[r.id] as Action[]).length" class="muted none">{{ t('没有操作') }}</li>
          <ActionItem v-for="a in (open[r.id] as Action[])" :key="a.id" :action="a" @update="(d) => replace(r.id, d)" />
        </ul>
      </NCard>
    </div>
  </div>
</template>

<style scoped src="./manager.css"></style>
<style scoped>
.empty { padding: 48px 0; }
.runs { display: grid; gap: 12px; }
.run-head { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; align-items: flex-start; }
.run-meta { display: flex; gap: 8px; align-items: center; }
.chat-title { margin-top: 2px; }
.tag-spin { margin-right: 4px; }
.plan { margin: 10px 0 0; padding-left: 20px; font-size: 13px; display: grid; gap: 2px; }
.summary { white-space: pre-wrap; margin: 10px 0 0; padding: 10px 12px; background: var(--brand-50); border-radius: 8px; font-size: 13px; line-height: 1.6; }
.toggle { margin-top: 10px; }
.actions { list-style: none; margin: 8px 0 0; padding: 0; display: grid; }
.none { padding: 8px 0; }
</style>
