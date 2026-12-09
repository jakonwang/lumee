<script setup lang="ts">
/**
 * Social › Posts (发布计划): every video sent to a social account, by day. The owner's computer (Klipmill) hands each
 * post to a GeeLark cloud phone, which posts it at its time; this page follows them until they're out.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { NButton, NCard, NEmpty, NPagination, NSelect, NSpin, NTag, useDialog, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'

type Status = 'queued' | 'submitted' | 'published' | 'failed'
interface Post {
  id: number; status: Status; error: string | null; link: string | null; waiting: boolean; clicks: number; tracked_url: string | null
  direct: boolean; views: number | null; likes: number | null; comments: number | null
  account: { uid: string; name: string; platform: string }; caption: string
  scheduled_at: string | null; submitted_at: string | null; published_at: string | null; created_at: string
  video: { id: number; product: string | null; image_url: string | null; video_url: string | null; aspect_ratio: string } | null
}

const message = useMessage()
const dialog = useDialog()
const router = useRouter()
const loading = ref(true)
const rows = ref<Post[]>([])
const meta = ref({ total: 0, page: 1, last_page: 1 })
const counts = ref<Partial<Record<Status, number>>>({})
const connected = ref(true)
const filter = reactive({ status: null as Status | null, page: 1 })

const STATUS: Record<Status, { label: string; type: 'default' | 'info' | 'success' | 'error' }> = {
  queued: { label: t('等待交给电脑'), type: 'default' },
  submitted: { label: t('已排期'), type: 'info' },
  published: { label: t('已发布'), type: 'success' },
  failed: { label: t('失败'), type: 'error' },
}
const PLATFORM: Record<string, string> = { tiktok: 'TikTok', instagram: 'Instagram', youtube: 'YouTube', facebook: 'Facebook' }
const statusOptions = computed(() => (Object.keys(STATUS) as Status[]).map((s) => ({ label: `${STATUS[s].label} ${counts.value[s] ?? 0}`, value: s })))

async function load() {
  try {
    const d = (await http.get('/social-posts', { params: { status: filter.status || undefined, page: filter.page } })).data
    rows.value = d.data
    meta.value = d.meta
    counts.value = d.counts
    connected.value = d.klipmill.connected
  } finally {
    loading.value = false
  }
}
watch(() => filter.status, () => { filter.page = 1; load() })
watch(() => filter.page, load)

let timer: ReturnType<typeof setInterval> | undefined
const busy = computed(() => rows.value.some((p) => p.status === 'queued' || p.status === 'submitted'))
onMounted(async () => {
  await load()
  timer = setInterval(() => { if (busy.value && !document.hidden) load() }, 30000)
})
onBeforeUnmount(() => clearInterval(timer))

// By day (the post's time, or when it was made for "right away")
const when = (p: Post) => new Date(p.scheduled_at ?? p.published_at ?? p.created_at)
const days = computed(() => {
  const groups: { key: string; label: string; posts: Post[] }[] = []
  for (const p of rows.value) {
    const d = when(p)
    const key = d.toDateString()
    let g = groups.find((x) => x.key === key)
    if (!g) groups.push((g = { key, label: dayLabel(d), posts: [] }))
    g.posts.push(p)
  }
  return groups
})
function dayLabel(d: Date) {
  const today = new Date()
  const diff = Math.round((new Date(d.toDateString()).getTime() - new Date(today.toDateString()).getTime()) / 86400000)
  const date = d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', weekday: 'short' })
  return diff === 0 ? `${t('今天')} · ${date}` : diff === 1 ? `${t('明天')} · ${date}` : diff === -1 ? `${t('昨天')} · ${date}` : date
}
const time = (p: Post) => (p.scheduled_at ? when(p).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }) : t('马上'))

async function retry(p: Post) {
  try {
    await http.post(`/social-posts/${p.id}/retry`, null, { timeout: 400000 })
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  }
}
async function copyLink(p: Post) {
  try {
    await navigator.clipboard.writeText(p.tracked_url ?? '')
    message.success(t('已复制商品链接，可以放到这个账号的主页简介里'))
  } catch {
    message.error(t('复制失败'))
  }
}
function remove(p: Post) {
  dialog.warning({
    title: t('删除这条发布？'), content: t('只删除这里的记录，不会发出。'), positiveText: t('删除'), negativeText: t('取消'),
    onPositiveClick: async () => {
      try {
        await http.delete(`/social-posts/${p.id}`)
        await load()
      } catch (e) {
        message.error(errorMessage(e))
      }
    },
  })
}
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <div class="eyebrow">Social</div>
        <h1 class="page-title">{{ t('发布计划') }}</h1>
        <p class="page-sub">{{ t('在「视频素材」里点「发布」，视频交给电脑上的 Klipmill，再由 GeeLark 云手机发到 TikTok、Instagram、YouTube 或 Facebook。这里按天列出每条发布和结果。') }}</p>
      </div>
      <NButton type="primary" @click="router.push({ name: 'social-videos' })">{{ t('选视频发布') }}</NButton>
    </div>

    <NCard size="small" content-style="padding: 0">
      <div class="filters">
        <NSelect v-model:value="filter.status" size="small" clearable :placeholder="t('全部状态')" :options="statusOptions" style="width: 170px" />
        <span class="muted">{{ t('共 {0} 条', [meta.total]) }}</span>
        <NButton size="small" quaternary @click="load">{{ t('刷新') }}</NButton>
      </div>
      <div v-if="loading" class="center"><NSpin /></div>
      <template v-else>
        <div v-if="days.length" class="days">
          <section v-for="d in days" :key="d.key" class="day">
            <h3>{{ d.label }}</h3>
            <div v-for="p in d.posts" :key="p.id" class="post">
              <div class="time">{{ time(p) }}</div>
              <div class="thumb"><img v-if="p.video?.image_url" :src="p.video.image_url" alt="" loading="lazy" /></div>
              <div class="main">
                <div class="line1">
                  <NTag size="small" :bordered="false">{{ PLATFORM[p.account.platform] ?? p.account.platform }}</NTag>
                  <span class="acct">{{ p.account.name }}</span>
                  <span class="muted">· {{ p.video?.product ?? t('商品已删除') }}</span>
                </div>
                <div class="caption">{{ p.caption }}</div>
                <div v-if="p.error" :class="p.status === 'failed' ? 'error' : 'muted'">{{ p.waiting && p.status === 'queued' ? (p.direct ? t('稍后自动重试：') : t('等电脑上线后自动交出：')) : '' }}{{ p.error }}</div>
              </div>
              <div class="side">
                <NTag size="small" :type="STATUS[p.status].type" :bordered="false">{{ STATUS[p.status].label }}</NTag>
                <span v-if="p.views !== null" class="muted">{{ t('{0} 次播放 · {1} 赞 · {2} 评论', [p.views.toLocaleString(), p.likes ?? 0, p.comments ?? 0]) }}</span>
                <span v-if="p.clicks" class="muted">{{ t('{0} 次点击', [p.clicks]) }}</span>
                <div class="btns">
                  <NButton v-if="p.link" size="tiny" secondary tag="a" :href="p.link" target="_blank" rel="noopener">{{ t('查看作品') }}</NButton>
                  <NButton v-if="p.tracked_url" size="tiny" quaternary :title="p.tracked_url" @click="copyLink(p)">{{ t('复制商品链接') }}</NButton>
                  <NButton v-if="p.status === 'failed'" size="tiny" secondary @click="retry(p)">{{ t('重试') }}</NButton>
                  <NButton v-if="p.status === 'queued' || p.status === 'failed'" size="tiny" quaternary type="error" @click="remove(p)">{{ t('删除') }}</NButton>
                </div>
              </div>
            </div>
          </section>
        </div>
        <NEmpty v-else :description="connected ? t('还没有发布，在「视频素材」里给做好的视频点「发布」') : t('先在「视频素材」页连接 Klipmill 账号')" style="padding: 32px 0" />
        <div v-if="meta.last_page > 1" class="pager"><NPagination v-model:page="filter.page" :page-count="meta.last_page" /></div>
      </template>
    </NCard>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 760px; }
.center { display: flex; justify-content: center; padding: 32px; }
.muted { color: var(--ink-muted); font-size: 12px; }
.filters { display: flex; gap: 8px; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--border); flex-wrap: wrap; }
.days { display: grid; gap: 4px; padding: 8px 16px 16px; }
.day h3 { margin: 12px 0 8px; font-size: 13px; font-weight: 600; color: var(--ink-muted); }
.post { display: grid; grid-template-columns: 56px 48px minmax(0, 1fr) auto; gap: 12px; align-items: start; padding: 10px 0; border-top: 1px solid var(--border); }
.time { font-size: 13px; font-weight: 600; padding-top: 2px; font-variant-numeric: tabular-nums; }
.thumb { width: 48px; height: 48px; border-radius: 6px; overflow: hidden; background: var(--surface-muted); }
.thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.main { display: grid; gap: 4px; min-width: 0; }
.line1 { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; font-size: 13px; }
.acct { font-weight: 600; }
.caption { font-size: 12px; line-height: 1.5; color: var(--ink); display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.error { font-size: 12px; color: var(--danger, #d03050); }
.side { display: grid; gap: 6px; justify-items: end; }
.btns { display: flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end; }
.pager { display: flex; justify-content: center; padding: 12px; }
@media (max-width: 640px) {
  .post { grid-template-columns: 48px minmax(0, 1fr); }
  .time { grid-column: 1 / -1; }
  .side { grid-column: 1 / -1; justify-items: start; }
}
</style>
