<script setup lang="ts">
/**
 * Social › Comment opportunities (评论机会): keywords the store watches, the new videos found for them (best first),
 * and a draft comment for each. A person posts the comment from the brand's own account ("copy and open the video")
 * and marks it done — lumee never posts on other people's videos.
 */
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { NButton, NCard, NCheckbox, NEmpty, NInput, NPagination, NPopconfirm, NSelect, NSpin, NSwitch, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { compactNumber, flag } from '@/api/leads'
import ScoreRing from '@/components/leads/ScoreRing.vue'
import { t } from '@/i18n'

type Status = 'new' | 'commented' | 'skipped'
type Platform = 'youtube' | 'tiktok' | 'instagram'
interface Opportunity {
  id: number; platform: Platform; url: string; title: string; channel: string | null; channel_url: string | null; snippet: string | null
  published_at: string | null; views: number | null; keyword: string; country: string; score: number; score_reasons: string[]
  draft: string | null; draft_zh: string | null; status: Status; commented_at: string | null; can_add_creator: boolean
}
interface Watch { id: number; keyword: string; country: string; platforms: Platform[]; daily: boolean; last_run_at: string | null; error: string | null }

const message = useMessage()
const loading = ref(true)
const rows = ref<Opportunity[]>([])
const meta = ref({ total: 0, page: 1, last_page: 1 })
const counts = ref<Record<string, number>>({})
const watches = ref<Watch[]>([])
const countries = ref<{ code: string; name: string }[]>([])
const ready = ref({ serp: false, ai: false })
const today = ref(0)
const dailyGuide = ref(30)
const filter = reactive({ status: 'new' as Status, platform: null as Platform | null, page: 1 })

const STATUS: Record<Status, string> = { new: t('待评论'), commented: t('已评论'), skipped: t('已跳过') }
const PLATFORM: Record<Platform, string> = { youtube: 'YouTube', tiktok: 'TikTok', instagram: 'Instagram' }

async function load() {
  try {
    const d = (await http.get('/comment-opportunities', { params: { status: filter.status, platform: filter.platform || undefined, page: filter.page } })).data
    rows.value = d.data
    meta.value = d.meta
    counts.value = d.counts
    watches.value = d.watches
    countries.value = d.countries
    ready.value = d.ready
    today.value = d.today
    dailyGuide.value = d.daily_guide
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(() => [filter.status, filter.platform], () => { filter.page = 1; load() })
watch(() => filter.page, load)

// Watch a keyword
const search = reactive({ keyword: '', country: 'US', platforms: ['youtube', 'tiktok'] as Platform[], daily: true })
const searching = ref(false)
const running = ref<number | null>(null)
const countryOptions = computed(() => countries.value.map((c) => ({ label: `${flag(c.code)} ${c.name}`, value: c.code })))
function togglePlatform(p: Platform) {
  search.platforms = search.platforms.includes(p) ? search.platforms.filter((x) => x !== p) : [...search.platforms, p]
}
function found(r: { found: number; new: number; drafted: number }) {
  message.success(r.drafted ? t('找到 {0} 个视频，其中 {1} 个是新的，已为 {2} 个写好评论', [r.found, r.new, r.drafted]) : t('找到 {0} 个视频，其中 {1} 个是新的', [r.found, r.new]))
}
async function runSearch() {
  if (search.keyword.trim().length < 2) return message.warning(t('请填写关键词'))
  if (!search.platforms.length) return message.warning(t('请至少选择一个平台'))
  searching.value = true
  try {
    found((await http.post('/comment-opportunities/search', search, { timeout: 180000 })).data)
    search.keyword = ''
    filter.status = 'new'
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    searching.value = false
  }
}
async function runWatch(w: Watch) {
  running.value = w.id
  try {
    found((await http.post(`/comment-watches/${w.id}/run`, {}, { timeout: 180000 })).data)
    await load()
  } catch (e) {
    message.error(errorMessage(e))
    await load()
  } finally {
    running.value = null
  }
}
async function setDaily(w: Watch, daily: boolean) {
  try {
    Object.assign(w, (await http.patch(`/comment-watches/${w.id}`, { daily })).data.data)
  } catch (e) {
    message.error(errorMessage(e))
  }
}
async function removeWatch(w: Watch) {
  try {
    await http.delete(`/comment-watches/${w.id}`)
    watches.value = watches.value.filter((x) => x.id !== w.id)
  } catch (e) {
    message.error(errorMessage(e))
  }
}

// One video
const busy = ref<number | null>(null)
async function patch(o: Opportunity, data: Partial<Pick<Opportunity, 'status' | 'draft'>>) {
  const d = (await http.patch(`/comment-opportunities/${o.id}`, data)).data.data
  Object.assign(o, d)
}
async function saveDraft(o: Opportunity, text: string) {
  if (text === (o.draft ?? '')) return
  try { await patch(o, { draft: text || null }) } catch (e) { message.error(errorMessage(e)) }
}
async function setStatus(o: Opportunity, status: Status) {
  try {
    await patch(o, { status })
    await load()   // it leaves this list, and the counts move
  } catch (e) {
    message.error(errorMessage(e))
  }
}
async function write(o: Opportunity) {
  busy.value = o.id
  try {
    Object.assign(o, (await http.post(`/comment-opportunities/${o.id}/draft`, {}, { timeout: 90000 })).data.data)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    busy.value = null
  }
}
/** The comment goes to the clipboard and the video opens: the person pastes it under their own account. */
async function copyAndOpen(o: Opportunity) {
  if (o.draft) {
    try { await navigator.clipboard.writeText(o.draft); message.success(t('评论已复制，在视频下粘贴发布')) } catch { message.error(t('复制失败，请手动选择复制')) }
  }
  window.open(o.url, '_blank', 'noopener')
}
async function addCreator(o: Opportunity) {
  try {
    const d = (await http.post(`/comment-opportunities/${o.id}/creator`)).data.data
    message.success(d.new ? t('已把「{0}」加入达人合作', [d.name]) : t('「{0}」已经在达人合作里', [d.name]))
  } catch (e) {
    message.error(errorMessage(e))
  }
}

function age(iso: string | null): string {
  if (!iso) return ''
  const days = Math.floor((Date.now() - new Date(iso).getTime()) / 86400000)
  return days <= 0 ? t('今天') : days === 1 ? t('昨天') : t('{0} 天前', [days])
}
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <div class="eyebrow">Social</div>
        <h1 class="page-title">{{ t('评论机会') }}</h1>
        <p class="page-sub">{{ t('监控和你的商品相关的新视频，按新鲜度、相关度和曝光打分，AI 先写好一条有内容的评论；由你用品牌自己的账号发出去。评论里不放链接和联系方式——那样会被平台折叠，账号也容易被限流。') }}</p>
      </div>
      <div class="today" :class="{ over: today >= dailyGuide }">
        <div class="today-n">{{ today }}<span> / {{ dailyGuide }}</span></div>
        <div class="muted">{{ today >= dailyGuide ? t('今天评论够多了，再多容易被当成刷评') : t('今天已评论（建议每个账号每天不超过 {0} 条）', [dailyGuide]) }}</div>
      </div>
    </div>

    <NCard size="small" :title="t('监控关键词')">
      <div class="search">
        <div class="field grow">
          <label>{{ t('关键词（用目标市场的语言，比如 phone case review）') }}</label>
          <NInput v-model:value="search.keyword" maxlength="120" :placeholder="t('买家会搜的视频主题')" @keyup.enter="runSearch" />
        </div>
        <div class="field">
          <label>{{ t('国家') }}</label>
          <NSelect v-model:value="search.country" :options="countryOptions" filterable style="width: 200px" />
        </div>
        <div class="field">
          <label>{{ t('平台') }}</label>
          <div class="plats">
            <button v-for="(label, p) in PLATFORM" :key="p" type="button" class="pchip" :class="{ on: search.platforms.includes(p) }" :aria-pressed="search.platforms.includes(p)" @click="togglePlatform(p)">{{ label }}</button>
          </div>
        </div>
        <NCheckbox v-model:checked="search.daily" class="daily">{{ t('每天自动找新视频') }}</NCheckbox>
        <NButton type="primary" :loading="searching" :disabled="!ready.serp" @click="runSearch">{{ t('找视频') }}</NButton>
      </div>
      <p class="muted hint">
        <template v-if="!ready.serp">{{ t('需要先在「获客雷达 › 设置」里填写 SerpApi Key。') }}<RouterLink :to="{ name: 'leads' }">{{ t('去设置') }}</RouterLink></template>
        <template v-else>{{ t('只找最近一个月发布的视频；每个关键词每个平台搜索一次。') }}{{ ready.ai ? t('分数高的新视频会自动写好评论。') : t('还没有配置 AI，评论需要自己写。') }}</template>
      </p>
      <div v-if="watches.length" class="watches">
        <div v-for="w in watches" :key="w.id" class="watch">
          <div class="watch-main">
            <strong>{{ w.keyword }}</strong>
            <span class="muted">{{ flag(w.country) }} {{ w.platforms.map((p) => PLATFORM[p]).join(' · ') }}</span>
            <span v-if="w.error" class="err">{{ w.error }}</span>
            <span v-else-if="w.last_run_at" class="muted">{{ t('上次查找：{0}', [age(w.last_run_at)]) }}</span>
          </div>
          <label class="sw"><NSwitch size="small" :value="w.daily" @update:value="(v: boolean) => setDaily(w, v)" />{{ t('每天') }}</label>
          <NButton size="tiny" secondary :loading="running === w.id" :disabled="!ready.serp" @click="runWatch(w)">{{ t('现在找') }}</NButton>
          <NPopconfirm :positive-text="t('删除')" :negative-text="t('取消')" @positive-click="removeWatch(w)">
            <template #trigger><NButton size="tiny" quaternary type="error">{{ t('删除') }}</NButton></template>
            {{ t('不再监控「{0}」？已找到的视频会保留。', [w.keyword]) }}
          </NPopconfirm>
        </div>
      </div>
    </NCard>

    <NCard size="small" content-style="padding: 0">
      <div class="filters">
        <div class="tabs" role="tablist">
          <button v-for="(label, s) in STATUS" :key="s" type="button" role="tab" class="tab" :class="{ on: filter.status === s }" :aria-selected="filter.status === s" @click="filter.status = s">
            {{ label }} <span class="n">{{ counts[s] ?? 0 }}</span>
          </button>
        </div>
        <NSelect v-model:value="filter.platform" size="small" clearable :placeholder="t('全部平台')" :options="Object.entries(PLATFORM).map(([value, label]) => ({ value, label }))" style="width: 140px" />
      </div>
      <div v-if="loading" class="center"><NSpin /></div>
      <template v-else>
        <div v-for="o in rows" :key="o.id" class="row">
          <ScoreRing :score="o.score" />
          <div class="main">
            <div class="name">
              <a :href="o.url" target="_blank" rel="noopener">{{ o.title }}</a>
            </div>
            <div class="muted line">
              <span>{{ PLATFORM[o.platform] }}</span>
              <span v-if="o.channel">{{ o.channel }}</span>
              <span v-if="o.published_at">{{ age(o.published_at) }}</span>
              <span v-if="o.views !== null">{{ t('{0} 次观看', [compactNumber(o.views)]) }}</span>
              <span>{{ flag(o.country) }} {{ o.keyword }}</span>
            </div>
            <div class="muted reasons">{{ o.score_reasons.join(' · ') }}</div>
            <template v-if="o.status === 'new'">
              <NInput :default-value="o.draft ?? ''" :key="`${o.id}:${o.draft ?? ''}`" type="textarea" :autosize="{ minRows: 2, maxRows: 6 }" maxlength="2000"
                :placeholder="ready.ai ? t('还没有评论：点「AI 写评论」，或自己写') : t('在这里写评论')" @blur="(e: FocusEvent) => saveDraft(o, (e.target as HTMLTextAreaElement).value)" />
              <div v-if="o.draft_zh" class="zh"><span class="muted">{{ t('中文翻译') }}</span> {{ o.draft_zh }}</div>
            </template>
            <div v-else-if="o.draft" class="said">{{ o.draft }}</div>
          </div>
          <div class="btns">
            <template v-if="o.status === 'new'">
              <NButton size="small" type="primary" @click="copyAndOpen(o)">{{ o.draft ? t('复制并打开视频') : t('打开视频') }}</NButton>
              <NButton size="small" secondary @click="setStatus(o, 'commented')">{{ t('已评论') }}</NButton>
              <NButton v-if="ready.ai" size="small" quaternary :loading="busy === o.id" @click="write(o)">{{ o.draft ? t('AI 重写') : t('AI 写评论') }}</NButton>
              <NButton size="small" quaternary @click="setStatus(o, 'skipped')">{{ t('跳过') }}</NButton>
            </template>
            <NButton v-else size="small" quaternary @click="setStatus(o, 'new')">{{ t('放回待评论') }}</NButton>
            <NButton v-if="o.can_add_creator" size="small" quaternary @click="addCreator(o)">{{ t('作者加入达人合作') }}</NButton>
          </div>
        </div>
        <NEmpty v-if="!rows.length" :description="filter.status === 'new' ? t('没有待评论的视频，在上面添加关键词找一找') : t('这里还没有视频')" style="padding: 32px 0" />
        <div v-if="meta.last_page > 1" class="pager"><NPagination v-model:page="filter.page" :page-count="meta.last_page" /></div>
      </template>
    </NCard>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 720px; }
.today { text-align: right; }
.today-n { font-size: 24px; font-weight: 600; color: var(--brand-700); line-height: 1.2; }
.today-n span { font-size: 14px; font-weight: 400; color: var(--ink-muted); }
.today.over .today-n { color: var(--ink); }
.center { display: flex; justify-content: center; padding: 48px; }
.muted { color: var(--ink-muted); font-size: 12px; }
.search { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
.field { display: grid; gap: 6px; font-size: 13px; }
.field.grow { flex: 1 1 260px; }
.plats { display: flex; gap: 6px; }
.pchip { border: 1px solid var(--border); background: var(--surface); border-radius: 16px; padding: 4px 12px; font-size: 13px; cursor: pointer; color: var(--ink); }
.pchip.on { border-color: var(--brand-500); background: var(--brand-50); color: var(--brand-700); }
.daily { padding-bottom: 6px; }
.hint { margin: 10px 0 0; }
.watches { margin-top: 12px; border-top: 1px solid var(--border); }
.watch { display: flex; gap: 10px; align-items: center; padding: 8px 0; border-bottom: 1px solid var(--border); flex-wrap: wrap; }
.watch:last-child { border-bottom: 0; padding-bottom: 0; }
.watch-main { flex: 1; min-width: 200px; display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; font-size: 13px; }
.err { color: var(--danger, #c0392b); font-size: 12px; }
.sw { display: flex; gap: 6px; align-items: center; font-size: 12px; color: var(--ink-muted); }
.filters { display: flex; gap: 12px; align-items: center; justify-content: space-between; padding: 10px 16px; border-bottom: 1px solid var(--border); flex-wrap: wrap; }
.tabs { display: flex; gap: 4px; }
.tab { border: 0; background: none; padding: 6px 12px; border-radius: 8px; font-size: 13px; cursor: pointer; color: var(--ink-muted); }
.tab.on { background: var(--brand-50); color: var(--brand-700); font-weight: 500; }
.tab .n { font-size: 12px; margin-left: 2px; }
.row { display: flex; gap: 12px; padding: 14px 16px; border-top: 1px solid var(--border); flex-wrap: wrap; align-items: flex-start; }
.filters + .row { border-top: 0; }
.main { flex: 1; min-width: 260px; display: grid; gap: 6px; }
.name a { font-weight: 600; color: var(--ink); }
.line { display: flex; gap: 10px; flex-wrap: wrap; }
.zh { font-size: 13px; line-height: 1.6; background: var(--surface-muted); border-radius: 8px; padding: 6px 10px; }
.said { font-size: 13px; line-height: 1.6; white-space: pre-wrap; }
.btns { display: flex; gap: 4px; flex-direction: column; align-items: stretch; min-width: 132px; }
.pager { display: flex; justify-content: center; padding: 12px; }
@media (max-width: 720px) { .btns { flex-direction: row; flex-wrap: wrap; } .today { text-align: left; } }
</style>
