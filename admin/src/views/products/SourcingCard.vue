<script setup lang="ts">
/**
 * Products › Collect › 自动选品: searches on 1688 / Temu / SHEIN / AliExpress that the AI manager (or the merchant)
 * queued; the browser extension's autopilot runs them in the merchant's logged-in browser and fills the review pool.
 */
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { NButton, NCard, NInput, NInputNumber, NSelect, NTag, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'

interface Task {
  id: number; site: string; keyword: string; max_items: number; note: string | null; status: string
  found: number; collected: number; error: string | null; created_at: string; by_ai: boolean; url: string | null
}
const emit = defineEmits<{ collected: [] }>()
const message = useMessage()
const online = ref(false)
const sites = ref<{ value: string; label: string }[]>([])
const tasks = ref<Task[]>([])
const site = ref('1688')
const keyword = ref('')
const maxItems = ref(10)
const adding = ref(false)

const statusLabel: Record<string, [string, 'default' | 'success' | 'warning' | 'error' | 'info']> = {
  queued: [t('排队中'), 'default'], running: [t('采集中'), 'info'], done: [t('已完成'), 'success'], failed: [t('失败'), 'error'], cancelled: [t('已取消'), 'default'],
}
let lastCollected = -1

async function load() {
  const d = (await http.get('/collect/sourcing')).data
  online.value = d.online
  sites.value = d.sites
  tasks.value = d.tasks
  const n = d.tasks.reduce((s: number, x: Task) => s + x.collected, 0)
  if (lastCollected >= 0 && n !== lastCollected) emit('collected')
  lastCollected = n
}

async function add() {
  adding.value = true
  try {
    await http.post('/collect/sourcing', { site: site.value, keyword: keyword.value, max_items: maxItems.value })
    keyword.value = ''
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    adding.value = false
  }
}

async function cancel(task: Task) {
  await http.delete(`/collect/sourcing/${task.id}`)
  await load()
}

let timer: number | undefined
onMounted(() => { load(); timer = window.setInterval(load, 30000) })
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <NCard size="small">
    <div class="top">
      <div>
        <strong>{{ t('自动选品') }}</strong>
        <NTag size="small" :bordered="false" :type="online ? 'success' : 'default'" class="state">{{ online ? t('插件在线') : t('插件未在线') }}</NTag>
        <p class="muted small">{{ t('AI 店长会自己安排 1688 / Temu / SHEIN / 速卖通搜索，浏览器插件在你已登录的浏览器里自动搜索、采集到审核池，AI 店长再挑选上架。需要在插件「设置」里开启「自动选品」。') }}</p>
      </div>
    </div>
    <div class="add">
      <NSelect v-model:value="site" :options="sites" size="small" style="width: 120px" />
      <NInput class="kw-input" v-model:value="keyword" size="small" :placeholder="t('搜索词，例如 316L钛钢 耳环 金色')" @keyup.enter="keyword.trim() && add()" />
      <NInputNumber v-model:value="maxItems" size="small" :min="1" :max="30" style="width: 110px" :aria-label="t('采集数量')" />
      <NButton size="small" type="primary" :loading="adding" :disabled="!keyword.trim()" @click="add">{{ t('加入搜索') }}</NButton>
    </div>
    <div v-if="tasks.length" class="list">
      <div v-for="x in tasks.slice(0, 8)" :key="x.id" class="task">
        <NTag size="small" :bordered="false" :type="statusLabel[x.status]?.[1] ?? 'default'">{{ statusLabel[x.status]?.[0] ?? x.status }}</NTag>
        <span class="site">{{ sites.find((s) => s.value === x.site)?.label ?? x.site }}</span>
        <a v-if="x.url" :href="x.url" target="_blank" rel="noopener" class="kw">{{ x.keyword }}</a>
        <span v-else class="kw">{{ x.keyword }}</span>
        <span class="muted small">{{ x.by_ai ? t('AI 店长') : t('手动') }}</span>
        <span class="muted small grow">{{ x.error || t('找到 {0} · 采集 {1} / {2}', [x.found, x.collected, x.max_items]) }}</span>
        <NButton v-if="x.status === 'queued' || x.status === 'running'" size="tiny" quaternary @click="cancel(x)">{{ t('取消') }}</NButton>
      </div>
    </div>
  </NCard>
</template>

<style scoped>
.top { display: flex; justify-content: space-between; gap: 12px; }
.state { margin-left: 8px; }
.small { font-size: 12px; margin: 4px 0 0; }
.add { display: flex; align-items: center; gap: 8px; margin-top: 10px; flex-wrap: wrap; }
.kw-input { flex: 1; min-width: 180px; }   /* the search box only: the quantity box holds an .n-input too */
.list { margin-top: 10px; display: flex; flex-direction: column; gap: 6px; }
.task { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 13px; }
.site { font-weight: 500; }
.kw { color: inherit; }
.grow { flex: 1; min-width: 0; }
</style>
