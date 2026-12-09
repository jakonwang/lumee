<script setup lang="ts">
/**
 * Social › Videos (社媒素材): pick a product photo, Klipmill turns it into a short video (image-to-video), and the
 * result is kept in this library for publishing. Generation is billed in Klipmill points on the connected account.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { NButton, NCard, NEmpty, NInput, NPagination, NRadioButton, NRadioGroup, NSelect, NSpin, NTag, useDialog, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'

type Status = 'queued' | 'generating' | 'ready' | 'failed'
interface Video {
  id: number; status: Status; error: string | null; prompt: string; aspect_ratio: string; duration_sec: number
  product: { id: number; title: string } | null; image_url: string | null; video_url: string | null; size: number | null; created_at: string
}
interface PickProduct { id: number; title: string; images: { id: number; url: string }[]; prompt: string }
interface Klipmill { connected: boolean; own_key: boolean; platform: boolean; key_hint: string | null }

const message = useMessage()
const dialog = useDialog()
const loading = ref(true)
const rows = ref<Video[]>([])
const meta = ref({ total: 0, page: 1, last_page: 1 })
const counts = ref<Partial<Record<Status, number>>>({})
const klipmill = ref<Klipmill>({ connected: false, own_key: false, platform: false, key_hint: null })
const ratios = ref<string[]>(['9:16', '1:1', '16:9'])
const durations = ref<number[]>([5, 8, 10])
const filter = reactive({ status: null as Status | null, page: 1 })

const STATUS: Record<Status, { label: string; type: 'default' | 'info' | 'success' | 'error' }> = {
  queued: { label: t('排队中'), type: 'default' },
  generating: { label: t('生成中'), type: 'info' },
  ready: { label: t('已完成'), type: 'success' },
  failed: { label: t('失败'), type: 'error' },
}
const statusOptions = computed(() => (Object.keys(STATUS) as Status[]).map((s) => ({ label: `${STATUS[s].label} ${counts.value[s] ?? 0}`, value: s })))

async function load() {
  try {
    const d = (await http.get('/social-videos', { params: { status: filter.status || undefined, page: filter.page } })).data
    rows.value = d.data
    meta.value = d.meta
    counts.value = d.counts
    klipmill.value = d.klipmill
    ratios.value = d.ratios
    durations.value = d.durations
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

// Make a video
const products = ref<PickProduct[]>([])
const searchingProducts = ref(false)
const form = reactive({ productId: null as number | null, imageId: null as number | null, prompt: '', ratio: '9:16', duration: 5 })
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
  form.imageId = product.value?.images[0]?.id ?? null
  form.prompt = product.value?.prompt ?? ''
})
const making = ref(false)
async function make() {
  if (!form.productId || !form.imageId) return message.warning(t('请选择商品和图片'))
  making.value = true
  try {
    await http.post('/social-videos', { product_id: form.productId, image_id: form.imageId, prompt: form.prompt.trim() || null, aspect_ratio: form.ratio, duration_sec: form.duration })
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
const mb = (bytes: number | null) => (bytes ? `${(bytes / 1048576).toFixed(1)} MB` : '')
const ratioClass = (r: string) => ({ '9:16': 'tall', '1:1': 'square', '16:9': 'wide' })[r] ?? 'tall'
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <div class="eyebrow">Social</div>
        <h1 class="page-title">{{ t('视频素材') }}</h1>
        <p class="page-sub">{{ t('选一张商品图，由 Klipmill 图生视频做成短视频，生成好的视频保存在这里，用来发布到 TikTok、Instagram 等社媒。生成按次扣 Klipmill 账号的点数。') }}</p>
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
      <div class="make">
        <div class="field wide">
          <label>{{ t('商品') }}</label>
          <NSelect v-model:value="form.productId" filterable remote clearable :loading="searchingProducts" :placeholder="t('搜索商品名称')"
            :options="products.map((p) => ({ label: p.title, value: p.id }))" @search="findProducts" />
        </div>
        <div v-if="product" class="field wide">
          <label>{{ t('用哪张图（视频的第一帧）') }}</label>
          <div v-if="product.images.length" class="thumbs">
            <button v-for="img in product.images" :key="img.id" type="button" class="thumb" :class="{ on: form.imageId === img.id }" :aria-pressed="form.imageId === img.id" @click="form.imageId = img.id">
              <img :src="img.url" alt="" loading="lazy" />
            </button>
          </div>
          <p v-else class="muted">{{ t('这个商品还没有图片') }}</p>
        </div>
        <div v-if="product" class="field wide">
          <label>{{ t('画面描述（英文效果最好，可以修改）') }}</label>
          <NInput v-model:value="form.prompt" type="textarea" :autosize="{ minRows: 3, maxRows: 8 }" maxlength="2000" />
        </div>
        <div class="field">
          <label>{{ t('比例') }}</label>
          <NRadioGroup v-model:value="form.ratio" size="small">
            <NRadioButton v-for="r in ratios" :key="r" :value="r">{{ r }}</NRadioButton>
          </NRadioGroup>
        </div>
        <div class="field">
          <label>{{ t('时长') }}</label>
          <NRadioGroup v-model:value="form.duration" size="small">
            <NRadioButton v-for="d in durations" :key="d" :value="d">{{ t('{0} 秒', [d]) }}</NRadioButton>
          </NRadioGroup>
        </div>
        <NButton type="primary" :loading="making" :disabled="!klipmill.connected || !form.imageId" @click="make">{{ t('生成视频') }}</NButton>
      </div>
    </NCard>

    <NCard size="small" content-style="padding: 0">
      <div class="filters">
        <NSelect v-model:value="filter.status" size="small" clearable :placeholder="t('全部状态')" :options="statusOptions" style="width: 150px" />
        <span class="muted">{{ t('共 {0} 个', [meta.total]) }}</span>
      </div>
      <div v-if="loading" class="center"><NSpin /></div>
      <template v-else>
        <div v-if="rows.length" class="grid">
          <div v-for="v in rows" :key="v.id" class="item">
            <div class="media" :class="ratioClass(v.aspect_ratio)">
              <video v-if="v.status === 'ready' && v.video_url" :src="v.video_url" :poster="v.image_url ?? undefined" controls preload="none" playsinline />
              <template v-else>
                <img v-if="v.image_url" :src="v.image_url" alt="" loading="lazy" />
                <div class="overlay"><NSpin v-if="v.status === 'queued' || v.status === 'generating'" size="small" /><span>{{ STATUS[v.status].label }}</span></div>
              </template>
            </div>
            <div class="info">
              <div class="title">{{ v.product?.title ?? t('商品已删除') }}</div>
              <div class="muted">{{ v.aspect_ratio }} · {{ t('{0} 秒', [v.duration_sec]) }}<template v-if="v.size"> · {{ mb(v.size) }}</template></div>
              <NTag size="small" :type="STATUS[v.status].type" :bordered="false">{{ STATUS[v.status].label }}</NTag>
              <div v-if="v.error" class="error">{{ v.error }}</div>
              <div class="btns">
                <NButton v-if="v.status === 'ready' && v.video_url" size="tiny" secondary tag="a" :href="v.video_url" download target="_blank">{{ t('下载') }}</NButton>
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
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; max-width: 720px; }
.center { display: flex; justify-content: center; padding: 48px; }
.muted { color: var(--ink-muted); font-size: 12px; }
.hint { margin: 10px 0 0; }
.conn, .keyrow { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.make { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
.field { display: grid; gap: 6px; font-size: 13px; }
.field.wide { flex: 1 1 100%; }
.thumbs { display: flex; gap: 8px; flex-wrap: wrap; }
.thumb { width: 72px; height: 72px; padding: 0; border: 2px solid var(--border); border-radius: 8px; overflow: hidden; background: var(--surface); cursor: pointer; }
.thumb.on { border-color: var(--brand-500); }
.thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.filters { display: flex; gap: 8px; align-items: center; padding: 12px 16px; border-bottom: 1px solid var(--border); flex-wrap: wrap; }
.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 16px; padding: 16px; }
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
.btns { display: flex; gap: 4px; flex-wrap: wrap; }
.pager { display: flex; justify-content: center; padding: 12px; }
</style>
