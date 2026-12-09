<script setup lang="ts">
/**
 * Social › Accounts (社媒账号): Instagram professional accounts and Facebook Pages (one Meta sign-in) and YouTube
 * channels (Google sign-in) connected by the merchant. lumee posts to them itself through the platforms' official
 * APIs — no computer needed. The sign-in comes back here with a one-time ticket, redeemed below.
 */
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { NAlert, NAvatar, NButton, NCard, NEmpty, NPopconfirm, NSpin, NTag, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'

type Provider = 'meta' | 'google'
interface Account {
  id: number; uid: string; provider: Provider; platform: string; name: string; username: string | null; picture_url: string | null
  status: 'active' | 'broken'; error: string | null; posts: number; connected_at: string
}

const route = useRoute()
const router = useRouter()
const message = useMessage()
const PLATFORM: Record<string, string> = { instagram: 'Instagram', facebook: 'Facebook', youtube: 'YouTube' }
const loading = ref(true)
const accounts = ref<Account[]>([])
const providers = ref<Record<Provider, boolean>>({ meta: false, google: false })
const going = ref<Provider | null>(null)

async function load() {
  loading.value = true
  try {
    const d = (await http.get('/social-accounts')).data
    accounts.value = d.data
    providers.value = d.providers
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}

/** Off to the platform's sign-in page */
async function connect(provider: Provider) {
  going.value = provider
  try {
    window.location.href = (await http.post('/social-accounts/connect', { provider })).data.url
  } catch (e) {
    message.error(errorMessage(e))
    going.value = null
  }
}

/** Back from the sign-in (?ticket=… or ?error=…) */
async function finish() {
  const { ticket, error, message: why } = route.query as Record<string, string | undefined>
  if (!ticket && !error) return
  router.replace({ query: {} })
  if (error) {
    const text: Record<string, string> = { cancelled: t('已取消连接'), expired: t('连接超时了，请重新连接'), invalid: t('连接链接无效，请重新连接') }
    return message.warning(text[error] ?? (why ? t('连接失败：{0}', [why]) : t('连接失败，请重试')), { duration: 8000 })
  }
  try {
    const d = (await http.post('/social-accounts/complete', { ticket })).data
    message.success(t('已连接 {0} 个账号：{1}', [d.connected, d.names.join('、')]))
  } catch (e) {
    message.error(errorMessage(e))
  }
}

async function disconnect(a: Account) {
  try {
    await http.delete(`/social-accounts/${a.id}`)
    accounts.value = accounts.value.filter((x) => x.id !== a.id)
    message.success(t('已断开'))
  } catch (e) {
    message.error(errorMessage(e))
  }
}

onMounted(async () => {
  await finish()
  await load()
})
</script>

<template>
  <div class="page">
    <div>
      <div class="eyebrow">Social</div>
      <h1 class="page-title">{{ t('社媒账号') }}</h1>
      <p class="page-sub">{{ t('用平台官方登录连接你的账号，lumee 直接通过官方接口发布视频，不需要电脑和云手机，还能拿回播放、点赞和评论数。') }}</p>
    </div>

    <div class="connect">
      <NCard size="small">
        <div class="provider">
          <div>
            <div class="title">Instagram · Facebook</div>
            <p class="muted">{{ t('用 Facebook 登录一次，连接你管理的 Facebook 主页，以及关联到主页的 Instagram 专业账号（商家或创作者账号）。视频以 Reels 发布。') }}</p>
          </div>
          <NButton type="primary" :disabled="!providers.meta" :loading="going === 'meta'" @click="connect('meta')">{{ t('用 Facebook 连接') }}</NButton>
        </div>
      </NCard>
      <NCard size="small">
        <div class="provider">
          <div>
            <div class="title">YouTube</div>
            <p class="muted">{{ t('用 Google 登录，连接你的 YouTube 频道。竖屏短视频会作为 Shorts 发布。') }}</p>
          </div>
          <NButton type="primary" :disabled="!providers.google" :loading="going === 'google'" @click="connect('google')">{{ t('用 Google 连接') }}</NButton>
        </div>
      </NCard>
    </div>
    <NAlert v-if="!loading && (!providers.meta || !providers.google)" :show-icon="false">
      {{ t('平台还没有配置{0}的官方应用，暂时不能连接。请联系平台管理员。', [[!providers.meta ? 'Meta' : '', !providers.google ? 'YouTube' : ''].filter(Boolean).join('、')]) }}
    </NAlert>

    <NCard size="small" :title="t('已连接的账号')" content-style="padding: 0">
      <div v-if="loading" class="center"><NSpin size="small" /></div>
      <div v-else-if="accounts.length" class="list">
        <div v-for="a in accounts" :key="a.id" class="row">
          <NAvatar round :size="36" :src="a.picture_url ?? undefined">{{ a.name.slice(0, 1) }}</NAvatar>
          <div class="who">
            <div><NTag size="small" :bordered="false">{{ PLATFORM[a.platform] ?? a.platform }}</NTag> <span class="name">{{ a.name }}</span><span v-if="a.username" class="muted"> @{{ a.username.replace(/^@/, '') }}</span></div>
            <div class="muted">{{ t('已发布 {0} 条 · {1} 连接', [a.posts, new Date(a.connected_at).toLocaleDateString()]) }}</div>
            <div v-if="a.status === 'broken'" class="error">{{ t('登录已失效，请重新连接') }}<span v-if="a.error">：{{ a.error }}</span></div>
          </div>
          <div class="btns">
            <NTag size="small" :type="a.status === 'active' ? 'success' : 'error'" :bordered="false">{{ a.status === 'active' ? t('正常') : t('需要重新连接') }}</NTag>
            <NButton v-if="a.status === 'broken'" size="tiny" secondary :disabled="!providers[a.provider]" @click="connect(a.provider)">{{ t('重新连接') }}</NButton>
            <NPopconfirm @positive-click="disconnect(a)">
              <template #trigger><NButton size="tiny" quaternary type="error">{{ t('断开') }}</NButton></template>
              {{ t('断开后，还在排队的发布会取消；已发布的视频不受影响。') }}
            </NPopconfirm>
          </div>
        </div>
      </div>
      <NEmpty v-else :description="t('还没有连接账号')" style="padding: 32px 0" />
    </NCard>

    <div class="notes muted">
      <p>{{ t('TikTok 的官方发布接口需要平台审核，审核通过前请继续用 Klipmill + GeeLark 云手机发 TikTok。') }}</p>
      <p>{{ t('YouTube：平台的 YouTube 应用通过 YouTube 的审核前，接口上传的视频会被设为「仅自己可见」，可以在 YouTube 工作室里手动改成公开。') }}</p>
      <p>{{ t('同一个账号既连接在这里、又在云手机上登录时，发布时只选一个，避免发两遍。') }}</p>
    </div>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 760px; }
.connect { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 12px; }
.provider { display: flex; justify-content: space-between; align-items: center; gap: 16px; }
.title { font-weight: 600; font-size: 14px; }
.muted { color: var(--ink-muted); font-size: 12px; margin: 2px 0 0; }
.center { display: flex; justify-content: center; padding: 32px; }
.list { display: grid; }
.row { display: flex; gap: 12px; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--border); }
.row:last-child { border-bottom: none; }
.who { flex: 1; min-width: 0; display: grid; gap: 2px; font-size: 13px; }
.name { font-weight: 600; }
.error { color: var(--n-error-color, #d03050); font-size: 12px; }
.btns { display: flex; gap: 6px; align-items: center; }
.notes p { margin: 0 0 4px; }
</style>
