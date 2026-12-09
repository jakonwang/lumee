<script setup lang="ts">
/**
 * Social › Results (视频效果): what the videos brought — clicks on each post's tracked link, the visits it started,
 * add-to-carts, paid orders and revenue — per video and per platform. Views and likes come only from accounts connected
 * with the platform's sign-in; TikTok / Instagram visits that came from the profile, without a post's link, show per platform.
 */
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { NButton, NCard, NEmpty, NRadioButton, NRadioGroup, NSpin, NTag } from 'naive-ui'
import { http } from '@/api/http'
import { t } from '@/i18n'

interface Numbers { views: number | null; likes: number | null; clicks: number; visits: number; carts: number; orders: number; revenue: string }
interface VideoRow extends Numbers { video_id: number; product: string | null; product_id: number | null; image_url: string | null; posts: number; published: number; platforms: string[] }
interface PlatformRow extends Numbers { platform: string; posts: number; other_visits: number }
interface Report { days: number; currency: string; totals: Numbers & { posts: number; published: number }; videos: VideoRow[]; platforms: PlatformRow[] }

const router = useRouter()
const days = ref(30)
const loading = ref(true)
const data = ref<Report | null>(null)
const PLATFORM: Record<string, string> = { tiktok: 'TikTok', instagram: 'Instagram', youtube: 'YouTube', facebook: 'Facebook' }

async function load() {
  loading.value = true
  try {
    data.value = (await http.get('/social-posts/report', { params: { days: days.value } })).data
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(days, load)

const money = (v: string) => `${data.value?.currency ?? ''} ${v}`
const num = (n: number | null) => (n === null ? '—' : n.toLocaleString())
const rate = (a: number, b: number) => (b ? `${((a / b) * 100).toFixed(1)}%` : '—')
const cards = computed(() => {
  const tt = data.value?.totals
  if (!tt) return []
  return [
    { label: t('发布'), value: String(tt.posts), foot: t('{0} 条已发出', [tt.published]) },
    ...(tt.views !== null ? [{ label: t('播放'), value: num(tt.views), foot: t('{0} 个赞', [num(tt.likes)]) }] : []),
    { label: t('链接点击'), value: String(tt.clicks) },
    { label: t('带来访问'), value: String(tt.visits), foot: t('{0} 次加购', [tt.carts]) },
    { label: t('订单'), value: String(tt.orders), foot: t('转化率 {0}', [rate(tt.orders, tt.visits)]) },
    { label: t('销售额'), value: money(tt.revenue) },
  ]
})
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <div class="eyebrow">Social</div>
        <h1 class="page-title">{{ t('视频效果') }}</h1>
        <p class="page-sub">{{ t('每条发布都有自己的追踪链接：点了几次、带来多少访问、加购、订单和销售额（已扣退款）。播放和点赞只有「社媒账号」里连接的账号才拿得到，云手机发的显示为「—」。') }}</p>
      </div>
      <NRadioGroup v-model:value="days" size="small">
        <NRadioButton :value="7">{{ t('7 天') }}</NRadioButton>
        <NRadioButton :value="30">{{ t('30 天') }}</NRadioButton>
        <NRadioButton :value="90">{{ t('90 天') }}</NRadioButton>
      </NRadioGroup>
    </div>

    <div v-if="loading && !data" class="center"><NSpin /></div>
    <template v-else-if="data">
      <div class="cards">
        <NCard v-for="c in cards" :key="c.label" size="small">
          <div class="muted">{{ c.label }}</div>
          <div class="big">{{ c.value }}</div>
          <div v-if="c.foot" class="muted">{{ c.foot }}</div>
        </NCard>
      </div>

      <NCard size="small" :title="t('按视频')" content-style="padding: 0">
        <table v-if="data.videos.length" class="table">
          <thead>
            <tr><th>{{ t('视频') }}</th><th class="r">{{ t('发布') }}</th><th class="r">{{ t('播放') }}</th><th class="r">{{ t('点赞') }}</th><th class="r">{{ t('点击') }}</th><th class="r">{{ t('访问') }}</th><th class="r">{{ t('加购') }}</th><th class="r">{{ t('订单') }}</th><th class="r">{{ t('销售额') }}</th></tr>
          </thead>
          <tbody>
            <tr v-for="v in data.videos" :key="v.video_id">
              <td>
                <div class="video">
                  <img v-if="v.image_url" :src="v.image_url" alt="" loading="lazy" />
                  <div>
                    <div class="title">{{ v.product ?? t('商品已删除') }}</div>
                    <div class="tags"><NTag v-for="p in v.platforms" :key="p" size="tiny" :bordered="false">{{ PLATFORM[p] ?? p }}</NTag></div>
                  </div>
                </div>
              </td>
              <td class="r">{{ v.published }}/{{ v.posts }}</td>
              <td class="r">{{ num(v.views) }}</td>
              <td class="r">{{ num(v.likes) }}</td>
              <td class="r">{{ v.clicks }}</td>
              <td class="r">{{ v.visits }}</td>
              <td class="r">{{ v.carts }}</td>
              <td class="r">{{ v.orders }}</td>
              <td class="r strong">{{ money(v.revenue) }}</td>
            </tr>
          </tbody>
        </table>
        <NEmpty v-else :description="t('这段时间没有发布视频')" style="padding: 32px 0">
          <template #extra><NButton size="small" @click="router.push({ name: 'social-videos' })">{{ t('去发布视频') }}</NButton></template>
        </NEmpty>
      </NCard>

      <NCard v-if="data.platforms.length" size="small" :title="t('按平台')" content-style="padding: 0">
        <table class="table">
          <thead>
            <tr><th>{{ t('平台') }}</th><th class="r">{{ t('发布') }}</th><th class="r">{{ t('播放') }}</th><th class="r">{{ t('点击') }}</th><th class="r">{{ t('访问') }}</th><th class="r">{{ t('订单') }}</th><th class="r">{{ t('销售额') }}</th><th class="r">{{ t('其他访问') }}</th></tr>
          </thead>
          <tbody>
            <tr v-for="p in data.platforms" :key="p.platform">
              <td>{{ PLATFORM[p.platform] ?? p.platform }}</td>
              <td class="r">{{ p.posts }}</td>
              <td class="r">{{ num(p.views) }}</td>
              <td class="r">{{ p.clicks }}</td>
              <td class="r">{{ p.visits }}</td>
              <td class="r">{{ p.orders }}</td>
              <td class="r strong">{{ money(p.revenue) }}</td>
              <td class="r">{{ p.other_visits }}</td>
            </tr>
          </tbody>
        </table>
        <p class="muted note">{{ t('「其他访问」是从这个平台来、但没有经过任何一条发布链接的访问，比如主页上的店铺网址。TikTok 和 Instagram 的文案里链接点不了：在「发布计划」里复制这条发布的商品链接，放到账号主页简介，访问和订单就会记到这条视频上。') }}</p>
      </NCard>
    </template>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 760px; }
.center { display: flex; justify-content: center; padding: 32px; }
.muted { color: var(--ink-muted); font-size: 12px; }
.cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
.big { font-size: 22px; font-weight: 600; margin: 4px 0 2px; font-variant-numeric: tabular-nums; }
.table { width: 100%; border-collapse: collapse; font-size: 13px; }
.table th { text-align: left; font-weight: 500; color: var(--ink-muted); font-size: 12px; padding: 10px 16px; border-bottom: 1px solid var(--border); }
.table td { padding: 10px 16px; border-bottom: 1px solid var(--border); vertical-align: middle; }
.table tr:last-child td { border-bottom: none; }
.r { text-align: right !important; font-variant-numeric: tabular-nums; }
.strong { font-weight: 600; }
.video { display: flex; gap: 10px; align-items: center; }
.video img { width: 40px; height: 40px; border-radius: 6px; object-fit: cover; }
.title { font-weight: 600; }
.tags { display: flex; gap: 4px; margin-top: 2px; }
.note { margin: 0; padding: 10px 16px 14px; }
@media (max-width: 720px) {
  .table { display: block; overflow-x: auto; white-space: nowrap; }
}
</style>
