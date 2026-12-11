<script setup lang="ts">
/**
 * Template library: ready-made store designs by industry (backend config/theme_presets.php).
 * Each card is an SVG wireframe of the design's home page (ThemeWireframe; the older coloured miniature when
 * the server sends none); "预览" opens the real
 * storefront with this design on the store's own products (signed preview link — nothing is saved),
 * and "使用" adds it to the theme library as an editable theme. Publishing stays on the 主题 page.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { NButton, NIcon, NInput, NModal, NSkeleton, NTag, NTooltip, useDialog, useMessage } from 'naive-ui'
import {
  ChevronBackOutline, ChevronForwardOutline, DesktopOutline, EyeOutline, OpenOutline, PhonePortraitOutline, SearchOutline, SparklesOutline,
} from '@vicons/ionicons5'
import { http, errorMessage } from '@/api/http'
import type { Wireframe } from '@/api/theme'
import ThemeWireframe from '@/components/theme/ThemeWireframe.vue'
import { t } from '@/i18n'

interface Preset {
  key: string
  name: string
  industry: string
  description: string
  theme: string
  layout: string
  colors: { primary: string; background: string; text: string; accent: string }
  heading_font: string | null
  body_font: string | null
  style: { radius?: string; buttons?: string; cards?: string; image_ratio?: string; density?: string }
  headline: string
  eyebrow: string
  button: string
  announcement: string
  blocks: string[]
  preview_url: string
  /** The home page as a wireframe (contract K6) */
  wireframe?: Wireframe | null
  /** Real screenshots of the design, when they have been made (the card shows the wireframe without) */
  screenshot?: string | null
  screenshot_mobile?: string | null
}
/** Sample catalogue: offered with a template while the store has no products; count = samples still in the store */
interface Samples { available: boolean; count: number; industries: string[] }

const router = useRouter()
const message = useMessage()
const dialog = useDialog()

const presets = ref<Preset[]>([])
const industries = ref<Record<string, string>>({})
const recommended = ref<string[]>([])
const full = ref(false)
const samples = ref<Samples>({ available: false, count: 0, industries: [] })
const loading = ref(true)

async function load() {
  try {
    const { data } = await http.get('/themes/presets')
    presets.value = data.data
    industries.value = data.industries
    recommended.value = data.recommended
    full.value = data.full
    samples.value = data.samples ?? samples.value
    loadFonts()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(load)

// The cards show each design's own fonts
function loadFonts() {
  const families = new Set<string>()
  for (const p of presets.value) {
    if (p.heading_font) families.add(p.heading_font)
    if (p.body_font) families.add(p.body_font)
  }
  const single = ['Marcellus', 'Bebas Neue', 'Anton', 'DM Serif Display']
  const q = [...families].map((f) => `family=${f.replace(/ /g, '+')}${single.includes(f) ? '' : ':wght@400;600'}`).join('&')
  if (!q || document.getElementById('preset-fonts')) return
  const link = document.createElement('link')
  link.id = 'preset-fonts'
  link.rel = 'stylesheet'
  link.href = `https://fonts.googleapis.com/css2?${q}&display=swap`
  document.head.appendChild(link)
}

// ── Filters ──
const industry = ref<string>('all')
const query = ref('')
const counts = computed(() => {
  const c: Record<string, number> = {}
  for (const p of presets.value) c[p.industry] = (c[p.industry] ?? 0) + 1
  return c
})
const filtered = computed(() => {
  const q = query.value.trim().toLowerCase()
  return presets.value.filter((p) =>
    (industry.value === 'all' || (industry.value === 'recommended' ? recommended.value.includes(p.key) : p.industry === industry.value))
    && (!q || `${p.name} ${p.description} ${industries.value[p.industry] ?? ''} ${p.layout}`.toLowerCase().includes(q)))
})
const recommendedPresets = computed(() => recommended.value.map((k) => presets.value.find((p) => p.key === k)).filter(Boolean) as Preset[])

// ── Card miniature ──
function radius(p: Preset, kind: 'card' | 'btn') {
  const r = p.style.radius && p.style.radius !== 'theme' ? Number(p.style.radius) : (p.theme === 'aurora' ? 12 : p.theme === 'fresh' ? 10 : 0)
  if (kind === 'btn') {
    if (p.style.buttons === 'pill') return '999px'
    if (p.style.buttons === 'square') return '0'
    if (p.style.buttons === 'rounded') return '4px'
    return p.theme === 'luxe' || p.theme === 'bold' ? '0' : '999px'
  }
  return `${Math.round(r / 3)}px`
}
function miniStyle(p: Preset) {
  return {
    '--p': p.colors.primary, '--bg': p.colors.background, '--tx': p.colors.text, '--ac': p.colors.accent,
    '--hf': `'${p.heading_font}', serif`, '--bf': `'${p.body_font}', sans-serif`,
    '--rc': radius(p, 'card'), '--rb': radius(p, 'btn'),
    '--ratio': (p.style.image_ratio ?? '4/5').replace('/', ' / '),
  }
}
const upper = (p: Preset) => p.theme === 'bold'

// ── Preview ──
const previewing = ref<Preset | null>(null)
const device = ref<'desktop' | 'mobile'>('desktop')
const frameLoading = ref(false)
// The storefront preview says "ready"; 10 s without it (blocked from this admin address, offline, a server
// error) shows an error with "open in a new tab" / "retry" instead of an empty frame
const pvFrame = ref<HTMLIFrameElement>()
const frameError = ref(false)
const frameTry = ref(0)
let frameTimer: ReturnType<typeof setTimeout> | undefined
function startFrame() {
  frameLoading.value = true
  frameError.value = false
  clearTimeout(frameTimer)
  frameTimer = setTimeout(() => { frameLoading.value = false; frameError.value = true }, 10000)
}
function retryFrame() {
  frameTry.value++
  startFrame()
}
function onFrameMessage(e: MessageEvent) {
  if (e.source && e.source === pvFrame.value?.contentWindow && e.data?.type === 'lumee:preview-ready') {
    clearTimeout(frameTimer)
    frameLoading.value = false
    frameError.value = false
  }
}
onMounted(() => window.addEventListener('message', onFrameMessage))
onBeforeUnmount(() => { window.removeEventListener('message', onFrameMessage); clearTimeout(frameTimer) })
const list = computed(() => filtered.value.length ? filtered.value : presets.value)
function openPreview(p: Preset) {
  previewing.value = p
  startFrame()
}
function step(d: number) {
  if (!previewing.value) return
  const i = list.value.findIndex((p) => p.key === previewing.value!.key)
  const next = list.value[(i + d + list.value.length) % list.value.length]
  if (next) openPreview(next)
}
function onKey(e: KeyboardEvent) {
  if (!previewing.value) return
  if (e.key === 'ArrowRight') step(1)
  if (e.key === 'ArrowLeft') step(-1)
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
watch(previewing, (p) => { if (!p) { device.value = 'desktop'; clearTimeout(frameTimer); frameError.value = false } })
watch(device, () => { if (previewing.value) startFrame() })   // the other size is a new frame

// Desktop preview renders the storefront at least 1280px wide and scales it into the modal
const stage = ref<HTMLElement>()
const scale = ref(1)
const frameWidth = ref(1280)
const ro = new ResizeObserver(([e]) => {
  if (!e) return
  frameWidth.value = Math.max(1280, Math.floor(e.contentRect.width))
  scale.value = e.contentRect.width / frameWidth.value
})
watch(stage, (el, old) => { if (old) ro.unobserve(old); if (el) ro.observe(el) })
onBeforeUnmount(() => ro.disconnect())

// ── Use ──
const adding = ref<string | null>(null)
function use(p: Preset) {
  if (full.value) {
    message.warning(t('主题库已满，请先在「主题」页删除不用的主题。'))
    return
  }
  // An empty store: offer the industry's sample products, so the design has something to show
  if (samples.value.available && samples.value.industries.includes(p.industry)) {
    dialog.info({
      title: t('要一起导入示例商品吗？'),
      content: t('你的店铺还没有商品。可以导入 8 个「{0}」示例商品（带图片和分类），模板打开就是完整的样子。示例商品买家可以看到，上线前在本页一键清除即可。', [industries.value[p.industry] ?? '']),
      positiveText: t('导入并使用'), negativeText: t('只用模板'),
      onPositiveClick: () => { void add(p, true) },
      onNegativeClick: () => { void add(p, false) },
    })
    return
  }
  void add(p, false)
}
async function add(p: Preset, withSamples: boolean) {
  adding.value = p.key
  try {
    const { data } = await http.post('/themes', { preset: p.key, samples: withSamples })
    if (withSamples) void load()
    previewing.value = null
    dialog.success({
      title: t('已添加「{0}」', [p.name]),
      content: t('模板已加入主题库，买家暂时看不到。可以先装修（换图片、改文案），满意后再发布。'),
      positiveText: t('去装修'), negativeText: t('稍后'),
      onPositiveClick: () => { router.push({ name: 'theme-editor', params: { id: data.data.id } }) },
    })
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    adding.value = null
  }
}

// ── Sample products ──
const clearing = ref(false)
function clearSamples() {
  dialog.warning({
    title: t('清除示例商品？'),
    content: t('会删除 {0} 个示例商品和它们的分类，你自己添加的商品不受影响。', [samples.value.count]),
    positiveText: t('清除'), negativeText: t('取消'),
    onPositiveClick: async () => {
      clearing.value = true
      try {
        await http.delete('/themes/samples')
        message.success(t('示例商品已清除'))
        await load()
      } catch (e) {
        message.error(errorMessage(e))
      } finally {
        clearing.value = false
      }
    },
  })
}
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <div class="eyebrow">Online Store</div>
        <h1 class="page-title">{{ t('模板库') }}</h1>
        <p class="page-sub">{{ t('按行业挑一套现成的店铺设计：先用你自己的商品预览，满意再加入主题库，装修后发布。') }}</p>
      </div>
      <NInput v-model:value="query" clearable :placeholder="t('搜索模板，如：饰品、咖啡、宠物')" class="search">
        <template #prefix><NIcon><SearchOutline /></NIcon></template>
      </NInput>
    </div>

    <!-- Sample products still in the store -->
    <div v-if="samples.count" class="samples" role="status">
      <div>
        <strong>{{ t('店铺里有 {0} 个示例商品', [samples.count]) }}</strong>
        <span class="meta">{{ t('买家可以看到并下单。换成自己的商品后，上线前请清除。') }}</span>
      </div>
      <NButton size="small" secondary :loading="clearing" @click="clearSamples">{{ t('清除示例商品') }}</NButton>
    </div>

    <!-- Recommended for this store -->
    <section v-if="recommendedPresets.length && industry === 'all' && !query" class="rec">
      <div class="rec-head">
        <NIcon class="rec-ico"><SparklesOutline /></NIcon>
        <div>
          <div class="rec-title">{{ t('适合你店铺的模板') }}</div>
          <div class="meta">{{ t('根据你的商品和分类推荐') }}</div>
        </div>
      </div>
      <div class="grid">
        <article v-for="p in recommendedPresets" :key="'r' + p.key" class="card">
          <button v-if="p.screenshot" type="button" class="mini shot" :aria-label="t('预览 {0}', [p.name])" @click="openPreview(p)">
            <img :src="p.screenshot" :alt="p.name" loading="lazy">
            <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
          </button>
          <button v-else-if="p.wireframe" type="button" class="mini wf" :aria-label="t('预览 {0}', [p.name])" @click="openPreview(p)">
            <ThemeWireframe :wireframe="p.wireframe" :label="p.name" />
            <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
          </button>
          <button v-else type="button" class="mini" :class="{ upper: upper(p) }" :style="miniStyle(p)" :aria-label="t('预览 {0}', [p.name])" @click="openPreview(p)">
            <span class="m-ann">{{ p.announcement }}</span>
            <span class="m-head"><span class="m-logo">LOGO</span><span class="m-nav"><i /><i /><i /></span></span>
            <span class="m-hero">
              <span v-if="p.eyebrow" class="m-eye">{{ p.eyebrow }}</span>
              <span class="m-h1">{{ p.headline }}</span>
              <span v-if="p.button" class="m-btn">{{ p.button }}</span>
            </span>
            <span class="m-grid"><i /><i /><i /><i /></span>
            <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
          </button>
          <div class="info">
            <div class="name-row"><span class="name">{{ p.name }}</span><NTag size="small" :bordered="false" type="success">{{ t('推荐') }}</NTag></div>
            <div class="meta">{{ industries[p.industry] }} · {{ t('基于 {0} 版式', [p.layout]) }}</div>
          </div>
          <div class="acts">
            <NButton size="small" secondary @click="openPreview(p)">{{ t('预览') }}</NButton>
            <NButton size="small" type="primary" :loading="adding === p.key" @click="use(p)">{{ t('使用') }}</NButton>
          </div>
        </article>
      </div>
    </section>

    <!-- Industries -->
    <div class="chips" role="tablist">
      <button type="button" class="chip" :class="{ on: industry === 'all' }" @click="industry = 'all'">{{ t('全部') }} <span>{{ presets.length }}</span></button>
      <button v-if="recommended.length" type="button" class="chip" :class="{ on: industry === 'recommended' }" @click="industry = 'recommended'">{{ t('推荐') }} <span>{{ recommended.length }}</span></button>
      <button v-for="(label, key) in industries" :key="key" type="button" class="chip" :class="{ on: industry === key }" @click="industry = String(key)">
        {{ label }} <span>{{ counts[key] ?? 0 }}</span>
      </button>
    </div>

    <div v-if="loading" class="grid">
      <NSkeleton v-for="i in 8" :key="i" height="320px" :sharp="false" />
    </div>
    <div v-else-if="!filtered.length" class="empty">{{ t('没有找到匹配的模板') }}</div>
    <div v-else class="grid">
      <article v-for="p in filtered" :key="p.key" class="card">
        <button v-if="p.screenshot" type="button" class="mini shot" :aria-label="t('预览 {0}', [p.name])" @click="openPreview(p)">
          <img :src="p.screenshot" :alt="p.name" loading="lazy">
          <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
        </button>
        <button v-else-if="p.wireframe" type="button" class="mini wf" :aria-label="t('预览 {0}', [p.name])" @click="openPreview(p)">
          <ThemeWireframe :wireframe="p.wireframe" :label="p.name" />
          <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
        </button>
        <button v-else type="button" class="mini" :class="{ upper: upper(p) }" :style="miniStyle(p)" :aria-label="t('预览 {0}', [p.name])" @click="openPreview(p)">
          <span class="m-ann">{{ p.announcement }}</span>
          <span class="m-head"><span class="m-logo">LOGO</span><span class="m-nav"><i /><i /><i /></span></span>
          <span class="m-hero">
            <span v-if="p.eyebrow" class="m-eye">{{ p.eyebrow }}</span>
            <span class="m-h1">{{ p.headline }}</span>
            <span v-if="p.button" class="m-btn">{{ p.button }}</span>
          </span>
          <span class="m-grid"><i /><i /><i /><i /></span>
          <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
        </button>
        <div class="info">
          <div class="name-row">
            <span class="name">{{ p.name }}</span>
            <NTag v-if="recommended.includes(p.key)" size="small" :bordered="false" type="success">{{ t('推荐') }}</NTag>
          </div>
          <div class="meta">{{ industries[p.industry] }} · {{ t('基于 {0} 版式', [p.layout]) }}</div>
          <p class="desc">{{ p.description }}</p>
          <div class="swatches">
            <NTooltip v-for="(c, k) in p.colors" :key="k" :show-arrow="false"><template #trigger><span :style="{ background: c }" /></template>{{ c }}</NTooltip>
            <span class="fonts">{{ p.heading_font }} / {{ p.body_font }}</span>
          </div>
        </div>
        <div class="acts">
          <NButton size="small" secondary @click="openPreview(p)">{{ t('预览') }}</NButton>
          <NButton size="small" type="primary" :loading="adding === p.key" @click="use(p)">{{ t('使用') }}</NButton>
        </div>
      </article>
    </div>

    <!-- Preview: the real storefront with this design, on the store's own products -->
    <NModal :show="!!previewing" :mask-closable="true" class="pv-modal" @update:show="(v: boolean) => !v && (previewing = null)">
      <div v-if="previewing" class="pv" role="dialog" :aria-label="t('预览 {0}', [previewing.name])">
        <header class="pv-bar">
          <div class="pv-nav">
            <NButton quaternary circle :aria-label="t('上一个')" @click="step(-1)"><template #icon><NIcon><ChevronBackOutline /></NIcon></template></NButton>
            <div class="pv-title">
              <strong>{{ previewing.name }}</strong>
              <span class="meta">{{ industries[previewing.industry] }} · {{ samples.available ? t('店铺还没有商品，商品位置暂时为空；使用时可以导入示例商品') : t('用你店铺的商品预览，不会保存任何改动') }}</span>
            </div>
            <NButton quaternary circle :aria-label="t('下一个')" @click="step(1)"><template #icon><NIcon><ChevronForwardOutline /></NIcon></template></NButton>
          </div>
          <div class="pv-device">
            <button type="button" :class="{ on: device === 'desktop' }" :aria-pressed="device === 'desktop'" @click="device = 'desktop'"><NIcon><DesktopOutline /></NIcon>{{ t('电脑') }}</button>
            <button type="button" :class="{ on: device === 'mobile' }" :aria-pressed="device === 'mobile'" @click="device = 'mobile'"><NIcon><PhonePortraitOutline /></NIcon>{{ t('手机') }}</button>
          </div>
          <div class="pv-acts">
            <a :href="previewing.preview_url" target="_blank" rel="noopener" class="plain">
              <NButton secondary><template #icon><NIcon><OpenOutline /></NIcon></template>{{ t('新窗口打开') }}</NButton>
            </a>
            <NButton type="primary" :loading="adding === previewing.key" @click="use(previewing)">{{ t('使用这个模板') }}</NButton>
            <NButton quaternary @click="previewing = null">{{ t('关闭') }}</NButton>
          </div>
        </header>
        <div ref="stage" class="pv-stage" :class="device">
          <div v-if="frameLoading" class="pv-loading">{{ t('正在加载预览…') }}</div>
          <div v-if="frameError" class="pv-error" role="alert">
            <strong>{{ t('预览加载失败') }}</strong>
            <p>{{ t('预览 10 秒内没有加载出来。可能是网络问题，或者当前后台地址不在店铺允许嵌入的来源中（请让管理员把它加入 LUMEE_ADMIN_ORIGINS）。') }}</p>
            <div class="pv-error-acts">
              <a :href="previewing.preview_url" target="_blank" rel="noopener" class="plain">
                <NButton size="small" secondary><template #icon><NIcon><OpenOutline /></NIcon></template>{{ t('在新标签页打开') }}</NButton>
              </a>
              <NButton size="small" type="primary" @click="retryFrame">{{ t('重试') }}</NButton>
            </div>
          </div>
          <div v-if="device === 'desktop'" class="pv-desktop" :style="{ width: `${frameWidth}px`, height: `${100 / scale}%`, transform: `scale(${scale})` }">
            <iframe ref="pvFrame" :key="previewing.key + 'd' + frameTry" :src="previewing.preview_url" :title="previewing.name" @load="frameLoading = false" />
          </div>
          <div v-else class="pv-phone">
            <iframe ref="pvFrame" :key="previewing.key + 'm' + frameTry" :src="previewing.preview_url" :title="previewing.name" @load="frameLoading = false" />
          </div>
        </div>
      </div>
    </NModal>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 18px; }
.head { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; }
.head .page-sub { margin-bottom: 0; }
.search { width: 280px; max-width: 100%; }
.meta { color: var(--ink-muted); font-size: 12px; }
.plain { text-decoration: none; }

.rec { border: 1px solid var(--brand-200, #BFE6D3); background: var(--brand-50, #F0FAF5); border-radius: 14px; padding: 16px; display: grid; gap: 14px; }
.rec-head { display: flex; align-items: center; gap: 10px; }
.rec-ico { color: var(--brand-600, #0E8A5F); font-size: 20px; }
.rec-title { font-weight: 600; font-size: 14px; }

.chips { display: flex; flex-wrap: wrap; gap: 8px; }
.chip { border: 1px solid var(--border); background: var(--surface, #fff); color: var(--ink); border-radius: 999px; padding: 6px 14px; font: inherit; font-size: 13px; cursor: pointer; transition: border-color .15s, background .15s; }
.chip span { color: var(--ink-muted); font-size: 12px; margin-left: 2px; }
.chip:hover { border-color: var(--brand-300, #8FD3B4); }
.chip.on { background: var(--brand-600, #0E8A5F); border-color: var(--brand-600, #0E8A5F); color: #fff; }
.chip.on span { color: rgba(255, 255, 255, .8); }

.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 16px; }
.card { border: 1px solid var(--border); border-radius: 14px; background: var(--surface, #fff); overflow: hidden; display: flex; flex-direction: column; transition: box-shadow .2s, border-color .2s; }
.card:hover { border-color: var(--brand-300, #8FD3B4); box-shadow: 0 8px 24px rgba(16, 24, 20, .06); }
.info { padding: 12px 14px 0; display: grid; gap: 4px; flex: 1; align-content: start; }
.name-row { display: flex; align-items: center; gap: 6px; }
.name { font-weight: 600; font-size: 14px; }
.desc { margin: 4px 0 0; font-size: 12.5px; line-height: 1.6; color: var(--ink-muted); display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
.swatches { display: flex; align-items: center; gap: 4px; margin-top: 6px; }
.swatches > span:not(.fonts) { width: 14px; height: 14px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, .12); }
.fonts { margin-left: 6px; font-size: 11px; color: var(--ink-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.acts { display: flex; justify-content: flex-end; gap: 6px; padding: 12px 14px 14px; }
.empty { text-align: center; color: var(--ink-muted); padding: 48px 0; }

/* Miniature storefront in the template's own colours and fonts */
.mini { position: relative; display: flex; flex-direction: column; width: 100%; aspect-ratio: 4 / 3.3; padding: 0; border: 0; border-bottom: 1px solid var(--border); background: var(--bg); color: var(--tx); font-family: var(--bf); cursor: pointer; overflow: hidden; text-align: center; }
.mini.wf { display: block; background: #F3F4F3; }
.mini.wf :deep(svg) { width: 100%; }
.mini.shot { display: block; background: #F3F4F3; }
.mini.shot img { width: 100%; height: 100%; object-fit: cover; object-position: top; display: block; }
.samples { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; border: 1px solid var(--border); border-left: 3px solid var(--brand-600, #0E8A5F); background: var(--surface, #fff); border-radius: 10px; padding: 10px 14px; }
.samples > div { display: grid; gap: 2px; }
.samples strong { font-size: 13.5px; }
.m-ann { display: block; background: var(--p); color: var(--bg); font-size: 7px; letter-spacing: .12em; text-transform: uppercase; padding: 3px 8px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.m-head { display: flex; align-items: center; justify-content: space-between; padding: 7px 12px; border-bottom: 1px solid color-mix(in srgb, var(--tx) 10%, transparent); }
.m-logo { font-family: var(--hf); font-size: 10px; letter-spacing: .2em; }
.m-nav { display: flex; gap: 5px; }
.m-nav i { width: 16px; height: 3px; border-radius: 2px; background: color-mix(in srgb, var(--tx) 30%, transparent); }
.m-hero { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px; padding: 10px 14px; background: color-mix(in srgb, var(--ac) 35%, var(--bg)); }
.m-eye { font-size: 7px; letter-spacing: .22em; text-transform: uppercase; opacity: .7; }
.m-h1 { font-family: var(--hf); font-size: 19px; line-height: 1.1; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.upper .m-h1 { text-transform: uppercase; font-weight: 700; }
.m-btn { margin-top: 2px; background: var(--p); color: var(--bg); font-size: 7px; letter-spacing: .14em; text-transform: uppercase; padding: 5px 12px; border-radius: var(--rb); }
.m-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; padding: 8px 12px 10px; }
.m-grid i { aspect-ratio: var(--ratio); border-radius: var(--rc); background: color-mix(in srgb, var(--tx) 9%, var(--bg)); }
.m-hover { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 6px; background: rgba(0, 0, 0, .35); color: #fff; font-size: 13px; font-family: system-ui, sans-serif; opacity: 0; transition: opacity .2s; }
.mini:hover .m-hover, .mini:focus-visible .m-hover { opacity: 1; }

/* Preview modal */
.pv { width: min(1440px, 96vw); height: 92vh; background: var(--surface, #fff); border-radius: 14px; overflow: hidden; display: flex; flex-direction: column; }
.pv-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 14px; border-bottom: 1px solid var(--border); flex-wrap: wrap; }
.pv-nav { display: flex; align-items: center; gap: 6px; min-width: 0; }
.pv-title { display: grid; min-width: 0; }
.pv-title strong { font-size: 14px; }
.pv-device { display: inline-flex; border: 1px solid var(--border); border-radius: 999px; padding: 2px; }
.pv-device button { display: inline-flex; align-items: center; gap: 5px; border: 0; background: none; padding: 5px 12px; border-radius: 999px; font: inherit; font-size: 13px; color: var(--ink-muted); cursor: pointer; }
.pv-device button.on { background: var(--brand-600, #0E8A5F); color: #fff; }
.pv-acts { display: flex; align-items: center; gap: 8px; }
.pv-stage { position: relative; flex: 1; overflow: hidden; background: #F3F4F3; }
.pv-loading { position: absolute; top: 16px; left: 50%; transform: translateX(-50%); z-index: 2; font-size: 12px; color: var(--ink-muted); background: #fff; border: 1px solid var(--border); padding: 4px 12px; border-radius: 999px; }
.pv-error {
  position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); z-index: 3; width: min(400px, 90%);
  display: grid; justify-items: center; gap: 8px; text-align: center; padding: 24px; border: 1px solid var(--border); border-radius: 12px;
  background: var(--surface, #fff); box-shadow: 0 8px 30px rgba(28, 38, 33, .1);
}
.pv-error strong { font-size: 15px; }
.pv-error p { margin: 0; font-size: 12.5px; line-height: 1.6; color: var(--ink-muted); }
.pv-error-acts { display: flex; gap: 8px; margin-top: 6px; }
.pv-desktop { width: 1280px; transform-origin: 0 0; }
.pv-desktop iframe { width: 100%; height: 100%; border: 0; background: #fff; display: block; }
.pv-stage.mobile { display: flex; justify-content: center; align-items: center; padding: 18px; }
.pv-phone { width: 390px; height: min(800px, 100%); border-radius: 36px; border: 10px solid #1d1d1f; overflow: hidden; background: #fff; box-shadow: 0 20px 60px rgba(0, 0, 0, .18); }
.pv-phone iframe { width: 100%; height: 100%; border: 0; display: block; }
@media (max-width: 760px) {
  .pv-acts { width: 100%; justify-content: flex-end; }
  .search { width: 100%; }
}
</style>
