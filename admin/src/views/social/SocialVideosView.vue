<script setup lang="ts">
/**
 * Social › Videos (社媒素材): write a short script for a product (AI or template), edit it, and Klipmill makes each shot
 * from a product photo, stitches them and burns the on-screen lines in. Finished videos are kept here with their post
 * caption and hashtags. Every shot is one image-to-video generation billed in Klipmill points.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import {
  NButton, NCard, NDynamicTags, NEmpty, NInput, NModal, NPagination, NRadioButton, NRadioGroup, NSelect, NSpin, NSwitch, NTag, useDialog, useMessage,
} from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'
import { useRouter } from 'vue-router'
import PublishDialog, { type PublishVideo } from './PublishDialog.vue'

type Status = 'queued' | 'generating' | 'ready' | 'failed'
interface ShotRow { image_id: number; line: string; duration: number; done: boolean; error: string | null }
interface Video {
  id: number; status: Status; stage: 'shots' | 'compose' | 'captions' | null; error: string | null; aspect_ratio: string; duration_sec: number
  product: { id: number; title: string } | null; image_url: string | null; video_url: string | null; size: number | null; created_at: string
  caption: string | null; hashtags: string[]; captions_on: boolean; shots: ShotRow[]
}
interface PickProduct { id: number; title: string; images: { id: number; url: string }[] }
interface Klipmill { connected: boolean; own_key: boolean; platform: boolean; key_hint: string | null }
interface Shot { image_id: number; prompt: string; line: string; duration: number }

const message = useMessage()
const dialog = useDialog()
const loading = ref(true)
const rows = ref<Video[]>([])
const meta = ref({ total: 0, page: 1, last_page: 1 })
const counts = ref<Partial<Record<Status, number>>>({})
const klipmill = ref<Klipmill>({ connected: false, own_key: false, platform: false, key_hint: null })
const ratios = ref<string[]>(['9:16', '1:1', '16:9'])
const durations = ref<number[]>([5, 8, 10])
const maxShots = ref(5)
const aiReady = ref(false)
const filter = reactive({ status: null as Status | null, page: 1 })

const STATUS: Record<Status, { label: string; type: 'default' | 'info' | 'success' | 'error' }> = {
  queued: { label: t('排队中'), type: 'default' },
  generating: { label: t('生成中'), type: 'info' },
  ready: { label: t('已完成'), type: 'success' },
  failed: { label: t('失败'), type: 'error' },
}
const statusOptions = computed(() => (Object.keys(STATUS) as Status[]).map((s) => ({ label: `${STATUS[s].label} ${counts.value[s] ?? 0}`, value: s })))
function progress(v: Video) {
  if (v.status !== 'generating') return STATUS[v.status].label
  if (v.stage === 'compose') return t('拼接中')
  if (v.stage === 'captions') return t('加字幕中')
  return t('生成镜头 {0}/{1}', [v.shots.filter((s) => s.done).length, v.shots.length])
}

async function load() {
  try {
    const d = (await http.get('/social-videos', { params: { status: filter.status || undefined, page: filter.page } })).data
    rows.value = d.data
    meta.value = d.meta
    counts.value = d.counts
    klipmill.value = d.klipmill
    ratios.value = d.ratios
    durations.value = d.durations
    maxShots.value = d.max_shots
    aiReady.value = d.ai
  } finally {
    loading.value = false
  }
}
watch(() => filter.status, () => { filter.page = 1; load() })
watch(() => filter.page, load)

// While something is being made, check again every 15 seconds
let timer: ReturnType<typeof setInterval> | undefined
const busy = computed(() => rows.value.some((v) => v.status === 'queued' || v.status === 'generating'))
onMounted(async () => {
  await load()
  timer = setInterval(() => { if (busy.value && !document.hidden) load() }, 15000)
})
onBeforeUnmount(() => clearInterval(timer))

// Klipmill connection
const editingKey = ref(false)
const keyInput = ref('')
const savingKey = ref(false)
async function saveKey(clear = false) {
  if (savingKey.value) return   // Enter and a click, or two clicks, would check the key twice
  savingKey.value = true
  try {
    const d = (await http.put('/social-videos/settings', { api_key: clear ? '' : keyInput.value.trim() })).data
    klipmill.value = d.klipmill
    keyInput.value = ''
    editingKey.value = false
    message.success(clear ? t('已移除 Klipmill API Key') : t('已连接 Klipmill 账号 {0}', [d.account ?? '']))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    savingKey.value = false
  }
}
function clearKey() {
  dialog.warning({ title: t('移除 Klipmill API Key？'), content: t('移除后不能再生成新视频，已生成的视频不受影响。'), positiveText: t('移除'), negativeText: t('取消'), onPositiveClick: () => saveKey(true) })
}

// Script
const products = ref<PickProduct[]>([])
const searchingProducts = ref(false)
const form = reactive({ productId: null as number | null, shotCount: 3, ratio: '9:16', captionsOn: true, caption: '', hashtags: [] as string[], shots: [] as Shot[] })
const product = computed(() => products.value.find((p) => p.id === form.productId) ?? null)
async function findProducts(q = '') {
  searchingProducts.value = true
  try {
    products.value = (await http.get('/social-videos/products', { params: { q: q || undefined } })).data.data
  } finally {
    searchingProducts.value = false
  }
}
onMounted(() => findProducts())
watch(() => form.productId, () => {
  form.shots = []
  form.caption = ''
  form.hashtags = []
  if (product.value?.images.length) planScript()
})
const planning = ref(false)
const planAi = ref<boolean | null>(null)
async function planScript() {
  if (!form.productId) return
  planning.value = true
  try {
    const d = (await http.post('/social-videos/plan', { product_id: form.productId, shots: form.shotCount }, { timeout: 120000 })).data.data
    form.shots = d.shots
    form.caption = d.caption
    form.hashtags = d.hashtags
    planAi.value = d.ai
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    planning.value = false
  }
}
function addShot() {
  const last = form.shots[form.shots.length - 1]
  const images = product.value?.images ?? []
  const next = images[form.shots.length % Math.max(1, images.length)]
  if (next) form.shots.push({ image_id: next.id, prompt: last?.prompt ?? '', line: '', duration: 5 })
}
const totalSec = computed(() => form.shots.reduce((sum, s) => sum + s.duration, 0))
const making = ref(false)
async function make() {
  if (!form.productId || !form.shots.length) return message.warning(t('请选择商品并写好脚本'))
  making.value = true
  try {
    await http.post('/social-videos', {
      product_id: form.productId, aspect_ratio: form.ratio, captions_on: form.captionsOn, caption: form.caption.trim() || null, hashtags: form.hashtags,
      shots: form.shots.map((s) => ({ image_id: s.image_id, prompt: s.prompt.trim() || null, line: s.line.trim() || null, duration: s.duration })),
    })
    message.success(t('已提交，生成一般需要几分钟，完成后会出现在下面'))
    filter.status = null
    filter.page = 1
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    making.value = false
  }
}

// Library
async function retry(v: Video) {
  try {
    await http.post(`/social-videos/${v.id}/retry`)
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  }
}
function remove(v: Video) {
  dialog.warning({
    title: t('删除这个视频？'), content: t('删除后无法恢复。'), positiveText: t('删除'), negativeText: t('取消'),
    onPositiveClick: async () => {
      try {
        await http.delete(`/social-videos/${v.id}`)
        await load()
      } catch (e) {
        message.error(errorMessage(e))
      }
    },
  })
}
const postText = (v: Video) => [v.caption ?? '', v.hashtags.map((h) => `#${h}`).join(' ')].filter(Boolean).join('\n\n')
async function copyPost(v: Video) {
  try {
    await navigator.clipboard.writeText(postText(v))
    message.success(t('已复制文案和话题标签'))
  } catch {
    message.error(t('复制失败'))
  }
}
const editing = reactive({ video: null as Video | null, caption: '', hashtags: [] as string[], saving: false })
function editPost(v: Video) {
  Object.assign(editing, { video: v, caption: v.caption ?? '', hashtags: [...v.hashtags] })
}
async function savePost() {
  if (!editing.video) return
  editing.saving = true
  try {
    await http.patch(`/social-videos/${editing.video.id}`, { caption: editing.caption, hashtags: editing.hashtags })
    editing.video = null
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    editing.saving = false
  }
}
// Publish
const router = useRouter()
const publishing = ref<PublishVideo | null>(null)
function published(count: number) {
  publishing.value = null
  message.success(t('已加入发布计划（{0} 个账号）', [count]))
  router.push({ name: 'social-posts' })
}
const mb = (bytes: number | null) => (bytes ? `${(bytes / 1048576).toFixed(1)} MB` : '')
const ratioClass = (r: string) => ({ '9:16': 'tall', '1:1': 'square', '16:9': 'wide' })[r] ?? 'tall'
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <div class="eyebrow">Social</div>
        <h1 class="page-title">{{ t('视频素材') }}</h1>
        <p class="page-sub">{{ t('为商品写一段短视频脚本，Klipmill 用商品图逐个镜头生成视频，再拼成一条并烧上字幕。成片连同发帖文案和话题标签保存在这里。每个镜头按一次图生视频扣 Klipmill 账号的点数。') }}</p>
      </div>
    </div>

    <NCard size="small" :title="t('Klipmill 账号')">
      <div v-if="klipmill.connected && !editingKey" class="conn">
        <NTag type="success" :bordered="false">{{ t('已连接') }}</NTag>
        <span v-if="klipmill.platform" class="muted">{{ t('使用平台的 Klipmill 账号') }}</span>
        <span v-else class="muted">API Key {{ klipmill.key_hint }}</span>
        <NButton size="small" quaternary @click="editingKey = true">{{ klipmill.platform ? t('改用自己的 Key') : t('更换') }}</NButton>
        <NButton v-if="klipmill.own_key" size="small" quaternary type="error" @click="clearKey">{{ t('移除') }}</NButton>
      </div>
      <div v-else class="keyrow">
        <NInput v-model:value="keyInput" type="password" show-password-on="click" placeholder="kmk_…" style="max-width: 420px" @keyup.enter="saveKey()" />
        <NButton type="primary" :loading="savingKey" :disabled="!keyInput.trim()" @click="saveKey()">{{ t('保存并验证') }}</NButton>
        <NButton v-if="klipmill.connected" quaternary @click="editingKey = false">{{ t('取消') }}</NButton>
      </div>
      <p v-if="!klipmill.connected || editingKey" class="muted hint">{{ t('在 Klipmill 网页「账号中心 › API Key」新建一个 Key 粘贴到这里。Key 只能用来生成和下载视频，不能登录你的 Klipmill 账号。') }}</p>
    </NCard>

    <NCard size="small" :title="t('生成视频')">
      <div class="grid2">
        <div class="field">
          <label>{{ t('商品') }}</label>
          <NSelect v-model:value="form.productId" filterable remote clearable :loading="searchingProducts" :placeholder="t('搜索商品名称')"
            :options="products.map((p) => ({ label: p.title, value: p.id }))" @search="findProducts" />
        </div>
        <div class="field">
          <label>{{ t('镜头数') }}</label>
          <div class="inline">
            <NRadioGroup v-model:value="form.shotCount" size="small">
              <NRadioButton v-for="n in maxShots" :key="n" :value="n">{{ n }}</NRadioButton>
            </NRadioGroup>
            <NButton size="small" secondary :loading="planning" :disabled="!product?.images.length" @click="planScript">{{ aiReady ? t('AI 写脚本') : t('按模板写脚本') }}</NButton>
          </div>
        </div>
      </div>
      <p v-if="product && !product.images.length" class="muted">{{ t('这个商品还没有图片') }}</p>
      <p v-else-if="!aiReady" class="muted hint">{{ t('在「获客雷达 › 设置」填写 Claude API Key 后，AI 会看商品图和描述写脚本；现在用的是模板。') }}</p>

      <div v-if="planning && !form.shots.length" class="center"><NSpin size="small" /></div>
      <template v-if="form.shots.length">
        <div class="shots">
          <div v-for="(s, i) in form.shots" :key="i" class="shot">
            <div class="shot-head">
              <strong>{{ t('镜头 {0}', [i + 1]) }}</strong>
              <NTag v-if="i === 0 && planAi" size="small" :bordered="false" type="success">AI</NTag>
              <NRadioGroup v-model:value="s.duration" size="small">
                <NRadioButton v-for="d in durations" :key="d" :value="d">{{ t('{0} 秒', [d]) }}</NRadioButton>
              </NRadioGroup>
              <NButton v-if="form.shots.length > 1" size="tiny" quaternary type="error" @click="form.shots.splice(i, 1)">{{ t('删除') }}</NButton>
            </div>
            <div class="shot-body">
              <div class="thumbs">
                <button v-for="img in product?.images ?? []" :key="img.id" type="button" class="thumb" :class="{ on: s.image_id === img.id }" :aria-pressed="s.image_id === img.id" @click="s.image_id = img.id">
                  <img :src="img.url" alt="" loading="lazy" />
                </button>
              </div>
              <label class="sub">{{ t('画面字幕（英文，显示在这个镜头上）') }}<NInput v-model:value="s.line" maxlength="120" show-count :placeholder="t('留空就不显示字幕')" /></label>
              <label class="sub">{{ t('运镜描述（英文，给视频模型）') }}<NInput v-model:value="s.prompt" type="textarea" :autosize="{ minRows: 2, maxRows: 5 }" maxlength="2000" /></label>
            </div>
          </div>
          <NButton v-if="form.shots.length < maxShots" dashed block @click="addShot">{{ t('添加镜头') }}</NButton>
        </div>

        <div class="grid2">
          <label class="field">{{ t('发帖文案（英文）') }}<NInput v-model:value="form.caption" type="textarea" :autosize="{ minRows: 2, maxRows: 5 }" maxlength="2200" /></label>
          <div class="field"><label>{{ t('话题标签') }}</label><NDynamicTags v-model:value="form.hashtags" :max="10" /></div>
        </div>
        <div class="make">
          <div class="field">
            <label>{{ t('比例') }}</label>
            <NRadioGroup v-model:value="form.ratio" size="small">
              <NRadioButton v-for="r in ratios" :key="r" :value="r">{{ r }}</NRadioButton>
            </NRadioGroup>
          </div>
          <label class="switch"><NSwitch v-model:value="form.captionsOn" size="small" />{{ t('把字幕烧进视频') }}</label>
          <span class="muted">{{ t('{0} 个镜头 · 约 {1} 秒 · 扣 {0} 次图生视频点数', [form.shots.length, totalSec]) }}</span>
          <NButton type="primary" :loading="making" :disabled="!klipmill.connected" @click="make">{{ t('生成视频') }}</NButton>
        </div>
      </template>
    </NCard>

    <NCard size="small" content-style="padding: 0">
      <div class="filters">
        <NSelect v-model:value="filter.status" size="small" clearable :placeholder="t('全部状态')" :options="statusOptions" style="width: 150px" />
        <span class="muted">{{ t('共 {0} 个', [meta.total]) }}</span>
      </div>
      <div v-if="loading" class="center"><NSpin /></div>
      <template v-else>
        <div v-if="rows.length" class="library">
          <div v-for="v in rows" :key="v.id" class="item">
            <div class="media" :class="ratioClass(v.aspect_ratio)">
              <video v-if="v.status === 'ready' && v.video_url" :src="v.video_url" :poster="v.image_url ?? undefined" controls preload="none" playsinline />
              <template v-else>
                <img v-if="v.image_url" :src="v.image_url" alt="" loading="lazy" />
                <div class="overlay"><NSpin v-if="v.status === 'queued' || v.status === 'generating'" size="small" /><span>{{ progress(v) }}</span></div>
              </template>
            </div>
            <div class="info">
              <div class="title">{{ v.product?.title ?? t('商品已删除') }}</div>
              <div class="muted">{{ v.aspect_ratio }} · {{ t('{0} 秒', [v.duration_sec]) }} · {{ t('{0} 个镜头', [v.shots.length]) }}<template v-if="v.size"> · {{ mb(v.size) }}</template></div>
              <NTag size="small" :type="STATUS[v.status].type" :bordered="false">{{ progress(v) }}</NTag>
              <div v-if="v.error" class="error">{{ v.error }}</div>
              <div v-if="v.caption || v.hashtags.length" class="post">{{ postText(v) }}</div>
              <div class="btns">
                <NButton v-if="v.status === 'ready' && v.video_url" size="tiny" secondary tag="a" :href="v.video_url" download target="_blank">{{ t('下载') }}</NButton>
                <NButton v-if="v.status === 'ready'" size="tiny" type="primary" @click="publishing = v">{{ t('发布') }}</NButton>
                <NButton v-if="v.caption || v.hashtags.length" size="tiny" secondary @click="copyPost(v)">{{ t('复制文案') }}</NButton>
                <NButton size="tiny" quaternary @click="editPost(v)">{{ t('编辑文案') }}</NButton>
                <NButton v-if="v.status === 'failed'" size="tiny" secondary @click="retry(v)">{{ t('重试') }}</NButton>
                <NButton size="tiny" quaternary type="error" @click="remove(v)">{{ t('删除') }}</NButton>
              </div>
            </div>
          </div>
        </div>
        <NEmpty v-else :description="t('还没有视频，在上面选一个商品生成')" style="padding: 32px 0" />
        <div v-if="meta.last_page > 1" class="pager"><NPagination v-model:page="filter.page" :page-count="meta.last_page" /></div>
      </template>
    </NCard>

    <PublishDialog :video="publishing" @close="publishing = null" @done="published" />

    <NModal :show="!!editing.video" preset="card" :title="t('编辑发帖文案')" style="max-width: 560px" @update:show="(v: boolean) => { if (!v) editing.video = null }">
      <div class="msg">
        <label>{{ t('发帖文案（英文）') }}<NInput v-model:value="editing.caption" type="textarea" :autosize="{ minRows: 3, maxRows: 8 }" maxlength="2200" /></label>
        <label>{{ t('话题标签') }}<NDynamicTags v-model:value="editing.hashtags" :max="10" /></label>
      </div>
      <template #footer><div class="foot"><NButton @click="editing.video = null">{{ t('取消') }}</NButton><NButton type="primary" :loading="editing.saving" @click="savePost">{{ t('保存') }}</NButton></div></template>
    </NModal>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 760px; }
.center { display: flex; justify-content: center; padding: 32px; }
.muted { color: var(--ink-muted); font-size: 12px; }
.hint { margin: 10px 0 0; }
.conn, .keyrow, .inline { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.grid2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px; margin-bottom: 12px; }
.field { display: grid; gap: 6px; font-size: 13px; align-content: start; }
.shots { display: grid; gap: 10px; margin: 12px 0 16px; }
.shot { border: 1px solid var(--border); border-radius: 10px; padding: 10px 12px; display: grid; gap: 8px; background: var(--surface); }
.shot-head { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; font-size: 13px; }
.shot-head strong { margin-right: auto; }
.shot-body { display: grid; gap: 8px; }
.sub { display: grid; gap: 4px; font-size: 12px; color: var(--ink-muted); }
.thumbs { display: flex; gap: 6px; flex-wrap: wrap; }
.thumb { width: 56px; height: 56px; padding: 0; border: 2px solid var(--border); border-radius: 8px; overflow: hidden; background: var(--surface); cursor: pointer; }
.thumb.on { border-color: var(--brand-500); }
.thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.make { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
.switch { display: flex; gap: 6px; align-items: center; font-size: 13px; padding-bottom: 4px; }
.filters { display: flex; gap: 8px; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--border); flex-wrap: wrap; }
.library { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 16px; padding: 16px; }
.item { border: 1px solid var(--border); border-radius: 10px; overflow: hidden; background: var(--surface); display: flex; flex-direction: column; }
.media { position: relative; background: var(--surface-muted); }
.media.tall { aspect-ratio: 9 / 16; }
.media.square { aspect-ratio: 1; }
.media.wide { aspect-ratio: 16 / 9; }
.media video, .media img { width: 100%; height: 100%; object-fit: cover; display: block; }
.overlay { position: absolute; inset: 0; display: flex; gap: 8px; align-items: center; justify-content: center; background: rgba(255, 255, 255, 0.6); font-size: 13px; color: var(--ink); }
.info { padding: 10px 12px; display: grid; gap: 6px; justify-items: start; }
.title { font-weight: 600; font-size: 13px; line-height: 1.4; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.error { font-size: 12px; color: var(--danger, #d03050); line-height: 1.4; }
.post { font-size: 12px; line-height: 1.5; color: var(--ink); white-space: pre-wrap; display: -webkit-box; -webkit-line-clamp: 4; line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden; }
.btns { display: flex; gap: 4px; flex-wrap: wrap; }
.pager { display: flex; justify-content: center; padding: 12px; }
.msg { display: grid; gap: 12px; }
.msg label { display: grid; gap: 4px; font-size: 13px; }
.foot { display: flex; justify-content: flex-end; gap: 8px; }
</style>
