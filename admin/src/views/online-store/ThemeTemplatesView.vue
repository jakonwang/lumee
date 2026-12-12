<script setup lang="ts">
/**
 * Template library: ready-made store designs by industry (backend config/theme_presets.php).
 * Filter by industry, layout and features, sort, keep favourites (in this browser) and compare up to three side by side
 * (components/theme/templateLibrary.ts); the preview has a panel saying what the design is and what comes with it.
 * Each card (TemplateCard) is an SVG wireframe of the design's home page (ThemeWireframe; the older coloured miniature when
 * the server sends none); "预览" opens the real
 * storefront with this design on the store's own products (signed preview link — nothing is saved),
 * and "使用" adds it to the theme library as an editable theme. Publishing stays on the 主题 page.
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { NButton, NCheckbox, NColorPicker, NIcon, NInput, NModal, NSelect, NSkeleton, NTag, useDialog, useMessage } from 'naive-ui'
import {
  CheckmarkOutline, ChevronBackOutline, ChevronForwardOutline, CloseOutline, DesktopOutline, Heart, HeartOutline, InformationCircleOutline,
  OpenOutline, PhonePortraitOutline, SearchOutline, SparklesOutline,
} from '@vicons/ionicons5'
import { http, errorMessage } from '@/api/http'
import type { Wireframe } from '@/api/theme'
import TemplateCard from '@/components/theme/TemplateCard.vue'
import ThemeWireframe from '@/components/theme/ThemeWireframe.vue'
import {
  FEATURES, MAX_COMPARE, featureLabel, featuresOf, filterPresets, includedPages, layoutOptions, loadFavorites, saveFavorites, sortPresets, toggleKey,
  type SortKey,
} from '@/components/theme/templateLibrary'
import { t } from '@/i18n'
import { useAuth } from '@/stores/auth'

interface Preset {
  key: string
  name: string
  industry: string
  /** Whose sample products come with it (a scene preset borrows an industry's) */
  sample_industry?: string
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
  is_new?: boolean
}
/** Sample catalogue: offered with a template while the store has no products; count = samples still in the store */
interface Samples { available: boolean; count: number; industries: string[] }

const router = useRouter()
const message = useMessage()
const dialog = useDialog()

const presets = ref<Preset[]>([])
const industries = ref<Record<string, string>>({})
const recommended = ref<string[]>([])
const newest = ref<string[]>([])
const full = ref(false)
const samples = ref<Samples>({ available: false, count: 0, industries: [] })
const loading = ref(true)

async function load() {
  try {
    const { data } = await http.get('/themes/presets')
    presets.value = data.data
    industries.value = data.industries
    recommended.value = data.recommended
    newest.value = data.newest ?? []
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

// ── Filters and order ──
const industry = ref<string>('all')
const layout = ref<string>('')
const features = ref<string[]>([])
const sort = ref<SortKey>('recommended')
const query = ref('')
const counts = computed(() => {
  const c: Record<string, number> = {}
  for (const p of presets.value) c[p.industry] = (c[p.industry] ?? 0) + 1
  return c
})
const filtered = computed(() => sortPresets(
  filterPresets(presets.value, { industry: industry.value, theme: layout.value, features: features.value, query: query.value },
    { recommended: recommended.value, favorites: favorites.value, industries: industries.value }),
  sort.value, { recommended: recommended.value, newest: newest.value },
))
const recommendedPresets = computed(() => recommended.value.map((k) => presets.value.find((p) => p.key === k)).filter(Boolean) as Preset[])
const narrowed = computed(() => !!layout.value || features.value.length > 0 || !!query.value.trim())
const layoutChoices = computed(() => [
  { label: t('全部版式'), value: '' },
  ...layoutOptions(presets.value).map((o) => ({ label: `${o.label} (${o.count})`, value: o.key })),
])
// Only the features some design has
const featureChoices = computed(() => {
  const used = new Set(presets.value.flatMap((p) => featuresOf(p)))
  return FEATURES.filter((f) => used.has(f)).map((f) => ({ label: featureLabel(f), value: f }))
})
const sortChoices = computed(() => [
  { label: t('推荐优先'), value: 'recommended' },
  { label: t('最新上架'), value: 'newest' },
  { label: t('按名称'), value: 'name' },
])
function resetFilters() {
  industry.value = 'all'
  layout.value = ''
  features.value = []
  query.value = ''
}

// ── Favourites (kept in this browser, per store) ──
const auth = useAuth()
const favorites = ref<string[]>(loadFavorites(auth.currentStoreId))
const favoriteCount = computed(() => presets.value.filter((p) => favorites.value.includes(p.key)).length)
function toggleFavorite(p: Preset) {
  favorites.value = toggleKey(favorites.value, p.key)
  saveFavorites(auth.currentStoreId, favorites.value)
  if (industry.value === 'favorites' && !favoriteCount.value) industry.value = 'all'
}

// ── Compare (up to MAX_COMPARE designs side by side) ──
const compare = ref<string[]>([])
const comparing = ref(false)
const comparePresets = computed(() => compare.value.map((k) => presets.value.find((p) => p.key === k)).filter(Boolean) as Preset[])
// The features at least one of the compared designs has: a row each
const compareFeatures = computed(() => {
  const own = comparePresets.value.map((p) => featuresOf(p))
  return FEATURES.filter((f) => own.some((o) => o.includes(f))).map((f) => ({ key: f, label: featureLabel(f), has: own.map((o) => o.includes(f)) }))
})
function toggleCompare(p: Preset) {
  compare.value = toggleKey(compare.value, p.key, MAX_COMPARE)
  if (compare.value.length < 2) comparing.value = false
}

// ── Preview ──
const previewing = ref<Preset | null>(null)
const details = ref(true)   // the panel beside the preview: what the design is and what comes with it
const previewFeatures = computed(() => (previewing.value ? featuresOf(previewing.value).map(featureLabel) : []))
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
  comparing.value = false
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
// "使用" opens a short set-up: what to make besides the design (pages and menus, sample products, the brand colour)
const setup = ref<Preset | null>(null)
const opts = ref({ site: true, samples: true, brand: false, primary: '#0E8A5F' })
const canSample = computed(() => !!setup.value && samples.value.available && samples.value.industries.includes(setup.value.sample_industry ?? setup.value.industry))
function use(p: Preset) {
  if (full.value) {
    message.warning(t('主题库已满，请先在「主题」页删除不用的主题。'))
    return
  }
  comparing.value = false
  opts.value = { site: true, samples: true, brand: false, primary: p.colors.primary || '#0E8A5F' }
  setup.value = p
}
async function confirmSetup() {
  const p = setup.value
  if (!p) return
  await add(p, canSample.value && opts.value.samples)
}
async function add(p: Preset, withSamples: boolean) {
  adding.value = p.key
  try {
    const { data } = await http.post('/themes', {
      preset: p.key, samples: withSamples, site: opts.value.site,
      primary: opts.value.brand ? opts.value.primary.slice(0, 7) : null,
    })
    if (withSamples) void load()
    setup.value = null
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
    <section v-if="recommendedPresets.length && industry === 'all' && !narrowed" class="rec">
      <div class="rec-head">
        <NIcon class="rec-ico"><SparklesOutline /></NIcon>
        <div>
          <div class="rec-title">{{ t('适合你店铺的模板') }}</div>
          <div class="meta">{{ t('根据你的商品和分类推荐') }}</div>
        </div>
      </div>
      <div class="grid">
        <TemplateCard
          v-for="p in recommendedPresets" :key="'r' + p.key" :preset="p" :industry-label="industries[p.industry] ?? ''" recommended compact
          :favorite="favorites.includes(p.key)" :adding="adding === p.key"
          @preview="openPreview(p)" @use="use(p)" @favorite="toggleFavorite(p)"
        />
      </div>
    </section>

    <!-- Industries -->
    <div class="chips" role="tablist">
      <button type="button" class="chip" :class="{ on: industry === 'all' }" @click="industry = 'all'">{{ t('全部') }} <span>{{ presets.length }}</span></button>
      <button v-if="recommended.length" type="button" class="chip" :class="{ on: industry === 'recommended' }" @click="industry = 'recommended'">{{ t('推荐') }} <span>{{ recommended.length }}</span></button>
      <button v-if="favoriteCount" type="button" class="chip" :class="{ on: industry === 'favorites' }" @click="industry = 'favorites'"><NIcon class="chip-ico"><Heart /></NIcon>{{ t('我的收藏') }} <span>{{ favoriteCount }}</span></button>
      <button v-for="(label, key) in industries" :key="key" type="button" class="chip" :class="{ on: industry === key }" @click="industry = String(key)">
        {{ label }} <span>{{ counts[key] ?? 0 }}</span>
      </button>
    </div>

    <!-- Layout, features, order -->
    <div class="tools">
      <NSelect v-model:value="layout" :options="layoutChoices" size="small" class="tool" :aria-label="t('版式')" />
      <NSelect v-model:value="features" :options="featureChoices" multiple clearable max-tag-count="responsive" size="small" class="tool wide" :placeholder="t('包含的功能，如：倒计时、对比表格')" />
      <span class="meta count">{{ t('{0} 个模板', [filtered.length]) }}</span>
      <NButton v-if="narrowed || industry !== 'all'" size="small" quaternary @click="resetFilters">{{ t('清除筛选') }}</NButton>
      <NSelect v-model:value="sort" :options="sortChoices" size="small" class="tool sort" :aria-label="t('排序方式')" />
    </div>

    <div v-if="loading" class="grid">
      <NSkeleton v-for="i in 8" :key="i" height="320px" :sharp="false" />
    </div>
    <div v-else-if="!filtered.length" class="empty">
      <div>{{ t('没有找到匹配的模板') }}</div>
      <NButton size="small" secondary @click="resetFilters">{{ t('清除筛选') }}</NButton>
    </div>
    <div v-else class="grid">
      <TemplateCard
        v-for="p in filtered" :key="p.key" :preset="p" :industry-label="industries[p.industry] ?? ''"
        :recommended="recommended.includes(p.key)" :favorite="favorites.includes(p.key)"
        :comparing="compare.includes(p.key)" :compare-disabled="compare.length >= MAX_COMPARE && !compare.includes(p.key)" :adding="adding === p.key"
        @preview="openPreview(p)" @use="use(p)" @favorite="toggleFavorite(p)" @compare="toggleCompare(p)"
      />
    </div>

    <!-- Compare tray -->
    <div v-if="compare.length" class="tray" role="region" :aria-label="t('模板对比')">
      <div class="tray-items">
        <span v-for="p in comparePresets" :key="p.key" class="tray-item">
          {{ p.name }}
          <button type="button" :aria-label="t('移出对比 {0}', [p.name])" @click="toggleCompare(p)"><NIcon><CloseOutline /></NIcon></button>
        </span>
        <span v-if="compare.length < 2" class="meta">{{ t('再选一个模板就能对比（最多 {0} 个）', [MAX_COMPARE]) }}</span>
      </div>
      <div class="tray-acts">
        <NButton size="small" quaternary @click="compare = []">{{ t('清空') }}</NButton>
        <NButton size="small" type="primary" :disabled="compare.length < 2" @click="comparing = true">{{ t('对比 {0} 个模板', [compare.length]) }}</NButton>
      </div>
    </div>

    <!-- Compare: side by side -->
    <NModal :show="comparing" preset="card" class="cmp-modal" :title="t('模板对比')" @update:show="(v: boolean) => (comparing = v)">
      <div class="cmp-scroll">
        <table class="cmp">
          <thead>
            <tr>
              <td />
              <th v-for="p in comparePresets" :key="p.key" scope="col">
                <button type="button" class="cmp-pic" :aria-label="t('预览 {0}', [p.name])" @click="openPreview(p)">
                  <img v-if="p.screenshot" :src="p.screenshot" :alt="p.name">
                  <ThemeWireframe v-else-if="p.wireframe" :wireframe="p.wireframe" :label="p.name" />
                  <span v-else class="cmp-blank" :style="{ background: p.colors.background, color: p.colors.text }">{{ p.headline }}</span>
                </button>
                <div class="cmp-name">{{ p.name }}</div>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr><th scope="row">{{ t('行业') }}</th><td v-for="p in comparePresets" :key="p.key">{{ industries[p.industry] }}</td></tr>
            <tr><th scope="row">{{ t('版式') }}</th><td v-for="p in comparePresets" :key="p.key">{{ p.layout }}</td></tr>
            <tr>
              <th scope="row">{{ t('配色') }}</th>
              <td v-for="p in comparePresets" :key="p.key"><span class="dots"><i v-for="(c, k) in p.colors" :key="k" :style="{ background: c }" :title="c" /></span></td>
            </tr>
            <tr><th scope="row">{{ t('字体') }}</th><td v-for="p in comparePresets" :key="p.key">{{ p.heading_font }} / {{ p.body_font }}</td></tr>
            <tr><th scope="row">{{ t('首页模块数') }}</th><td v-for="p in comparePresets" :key="p.key">{{ p.blocks.length }}</td></tr>
            <tr v-for="f in compareFeatures" :key="f.key">
              <th scope="row">{{ f.label }}</th>
              <td v-for="(has, i) in f.has" :key="i">
                <NIcon v-if="has" class="yes" :aria-label="t('有')"><CheckmarkOutline /></NIcon>
                <span v-else class="no" :aria-label="t('没有')">—</span>
              </td>
            </tr>
            <tr class="cmp-acts">
              <td />
              <td v-for="p in comparePresets" :key="p.key">
                <NButton size="small" secondary @click="openPreview(p)">{{ t('预览') }}</NButton>
                <NButton size="small" type="primary" :loading="adding === p.key" @click="use(p)">{{ t('使用') }}</NButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </NModal>

    <!-- Use a template: what to set up with it -->
    <NModal :show="!!setup" preset="card" class="setup-modal" :title="setup ? t('使用「{0}」', [setup.name]) : ''" :mask-closable="!adding" @update:show="(v: boolean) => !v && !adding && (setup = null)">
      <div v-if="setup" class="setup">
        <p class="meta">{{ t('模板会加入主题库，买家暂时看不到。下面的内容可以一起准备好，之后都能改。') }}</p>
        <div class="setup-row on">
          <NCheckbox :checked="true" disabled />
          <div>
            <strong>{{ t('店铺设计') }}</strong>
            <span class="meta">{{ t('首页、商品页、分类页、购物车的版式，配色、字体和配图') }}</span>
          </div>
        </div>
        <label class="setup-row" :class="{ on: opts.site }">
          <NCheckbox v-model:checked="opts.site" />
          <div>
            <strong>{{ t('常用页面和导航菜单') }}</strong>
            <span class="meta">{{ t('关于我们、联系我们、常见问题和四个政策页，并接入主菜单和页脚。已有的页面和你改过的菜单不会被覆盖。政策是通用范本，上线前请核对。') }}</span>
          </div>
        </label>
        <label v-if="canSample" class="setup-row" :class="{ on: opts.samples }">
          <NCheckbox v-model:checked="opts.samples" />
          <div>
            <strong>{{ t('示例商品') }}</strong>
            <span class="meta">{{ t('你的店铺还没有商品：导入 8 个「{0}」示例商品和分类，模板打开就是完整的样子。买家可以看到，上线前在本页一键清除。', [industries[setup.sample_industry ?? setup.industry] ?? '']) }}</span>
          </div>
        </label>
        <label class="setup-row" :class="{ on: opts.brand }">
          <NCheckbox v-model:checked="opts.brand" />
          <div>
            <strong>{{ t('换成我的品牌主色') }}</strong>
            <span class="meta">{{ t('按钮和重点文字用这个颜色，其余配色保持模板原样。') }}</span>
            <NColorPicker v-if="opts.brand" v-model:value="opts.primary" :show-alpha="false" :modes="['hex']" size="small" class="setup-color" />
          </div>
        </label>
      </div>
      <template #footer>
        <div class="setup-acts">
          <NButton :disabled="!!adding" @click="setup = null">{{ t('取消') }}</NButton>
          <NButton type="primary" :loading="!!adding" @click="confirmSetup">{{ t('使用这个模板') }}</NButton>
        </div>
      </template>
    </NModal>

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
            <NButton quaternary circle :aria-pressed="favorites.includes(previewing.key)" :aria-label="favorites.includes(previewing.key) ? t('取消收藏 {0}', [previewing.name]) : t('收藏 {0}', [previewing.name])" @click="toggleFavorite(previewing)">
              <template #icon><NIcon :class="{ faved: favorites.includes(previewing.key) }"><component :is="favorites.includes(previewing.key) ? Heart : HeartOutline" /></NIcon></template>
            </NButton>
            <NButton :secondary="details" :quaternary="!details" :aria-pressed="details" @click="details = !details"><template #icon><NIcon><InformationCircleOutline /></NIcon></template>{{ t('详情') }}</NButton>
            <NButton type="primary" :loading="adding === previewing.key" @click="use(previewing)">{{ t('使用这个模板') }}</NButton>
            <NButton quaternary @click="previewing = null">{{ t('关闭') }}</NButton>
          </div>
        </header>
        <div class="pv-body">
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
        <!-- What the design is and what comes with it -->
        <aside v-if="details" class="pv-side" :aria-label="t('详情')">
          <div class="side-tags">
            <NTag v-if="recommended.includes(previewing.key)" size="small" :bordered="false" type="success">{{ t('推荐') }}</NTag>
            <NTag v-if="previewing.is_new" size="small" :bordered="false" type="success">{{ t('新') }}</NTag>
            <span class="meta">{{ industries[previewing.industry] }} · {{ t('基于 {0} 版式', [previewing.layout]) }}</span>
          </div>
          <p class="side-desc">{{ previewing.description }}</p>
          <section>
            <h3>{{ t('配色和字体') }}</h3>
            <div class="side-colors">
              <span v-for="(c, k) in previewing.colors" :key="k"><i :style="{ background: c }" />{{ c }}</span>
            </div>
            <div class="meta">{{ previewing.heading_font }} / {{ previewing.body_font }}</div>
          </section>
          <section v-if="previewFeatures.length">
            <h3>{{ t('首页亮点（共 {0} 个模块）', [previewing.blocks.length]) }}</h3>
            <div class="side-feats"><span v-for="f in previewFeatures" :key="f">{{ f }}</span></div>
          </section>
          <section>
            <h3>{{ t('包含的页面') }}</h3>
            <ul class="side-list"><li v-for="x in includedPages()" :key="x"><NIcon><CheckmarkOutline /></NIcon>{{ x }}</li></ul>
          </section>
          <section>
            <h3>{{ t('使用前要知道') }}</h3>
            <p class="meta side-note">{{ t('模板里的文案、数字（销量、评分、年限）、承诺和节日日期都是示例，使用后请换成你店铺的真实信息。') }}</p>
          </section>
        </aside>
        </div>
      </div>
    </NModal>
  </div>
</template>

<style>
.setup-modal { width: min(520px, 94vw); }
.cmp-modal { width: min(980px, 96vw); }
</style>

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
.empty { display: grid; justify-items: center; gap: 12px; color: var(--ink-muted); padding: 48px 0; }

.samples { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; border: 1px solid var(--border); border-left: 3px solid var(--brand-600, #0E8A5F); background: var(--surface, #fff); border-radius: 10px; padding: 10px 14px; }
.samples > div { display: grid; gap: 2px; }
.samples strong { font-size: 13.5px; }
.setup { display: grid; gap: 10px; }
.setup > p { margin: 0 0 2px; }
.setup-row { display: flex; align-items: flex-start; gap: 10px; border: 1px solid var(--border); border-radius: 10px; padding: 10px 12px; cursor: pointer; transition: border-color .15s, background .15s; }
.setup-row.on { border-color: var(--brand-300, #8FD3B4); background: var(--brand-50, #F0FAF5); }
.setup-row > div { display: grid; gap: 2px; min-width: 0; }
.setup-row strong { font-size: 13.5px; }
.setup-row .meta { line-height: 1.6; }
.setup-color { margin-top: 6px; width: 160px; }
.setup-acts { display: flex; justify-content: flex-end; gap: 8px; }

.chip-ico { vertical-align: -2px; margin-right: 4px; }
.tools { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.tool { width: 150px; }
.tool.wide { width: 300px; max-width: 100%; }
.tool.sort { width: 130px; margin-left: auto; }
.count { margin-left: 4px; }

/* Compare */
.tray { position: sticky; bottom: 12px; z-index: 5; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; border: 1px solid var(--brand-300, #8FD3B4); background: var(--surface, #fff); border-radius: 12px; padding: 8px 12px; box-shadow: 0 8px 30px rgba(16, 24, 20, .12); }
.tray-items { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; min-width: 0; }
.tray-item { display: inline-flex; align-items: center; gap: 4px; border: 1px solid var(--border); border-radius: 999px; padding: 3px 4px 3px 12px; font-size: 12.5px; }
.tray-item button { border: 0; background: none; padding: 2px; display: grid; place-items: center; color: var(--ink-muted); cursor: pointer; border-radius: 50%; }
.tray-item button:hover { color: var(--ink); }
.tray-acts { display: flex; gap: 6px; margin-left: auto; }
.cmp-scroll { overflow-x: auto; }
.cmp { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 13px; }
.cmp th, .cmp td { padding: 9px 10px; border-bottom: 1px solid var(--border); text-align: center; vertical-align: middle; }
.cmp tbody th { width: 130px; text-align: left; font-weight: 500; color: var(--ink-muted); }
.cmp thead td { width: 130px; border-bottom: 0; }
.cmp thead th { border-bottom: 0; vertical-align: top; min-width: 180px; }
.cmp-pic { display: block; width: 100%; aspect-ratio: 4 / 3; padding: 0; border: 1px solid var(--border); border-radius: 10px; overflow: hidden; background: #F3F4F3; cursor: pointer; }
.cmp-pic:hover { border-color: var(--brand-300, #8FD3B4); }
.cmp-pic img { width: 100%; height: 100%; object-fit: cover; object-position: top; display: block; }
.cmp-pic :deep(svg) { width: 100%; display: block; }
.cmp-blank { display: grid; place-items: center; width: 100%; height: 100%; padding: 12px; font-size: 14px; }
.cmp-name { margin-top: 8px; font-weight: 600; font-size: 13.5px; }
.dots { display: inline-flex; gap: 4px; }
.dots i { width: 16px; height: 16px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, .12); }
.yes { color: var(--brand-600, #0E8A5F); font-size: 17px; }
.no { color: var(--ink-muted); }
.cmp-acts td { border-bottom: 0; padding-top: 14px; }
.cmp-acts .n-button + .n-button { margin-left: 6px; }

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
.pv-body { flex: 1; display: flex; min-height: 0; }
.pv-stage { position: relative; flex: 1; min-width: 0; overflow: hidden; background: #F3F4F3; }
.faved { color: var(--brand-600, #0E8A5F); }
.pv-side { width: 300px; flex: none; overflow-y: auto; border-left: 1px solid var(--border); padding: 16px; display: grid; gap: 16px; align-content: start; }
.pv-side section { display: grid; gap: 8px; }
.pv-side h3 { margin: 0; font-size: 12.5px; font-weight: 600; }
.side-tags { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.side-desc { margin: 0; font-size: 13px; line-height: 1.7; }
.side-colors { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; font-size: 12px; color: var(--ink-muted); }
.side-colors span { display: inline-flex; align-items: center; gap: 6px; }
.side-colors i { width: 16px; height: 16px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, .12); }
.side-feats { display: flex; flex-wrap: wrap; gap: 6px; }
.side-feats span { border: 1px solid var(--brand-200, #BFE6D3); background: var(--brand-50, #F0FAF5); border-radius: 999px; padding: 2px 10px; font-size: 12px; }
.side-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; font-size: 12.5px; }
.side-list li { display: flex; align-items: flex-start; gap: 6px; line-height: 1.5; }
.side-list .n-icon { color: var(--brand-600, #0E8A5F); margin-top: 2px; flex: none; }
.side-note { margin: 0; line-height: 1.7; }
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
  .pv-acts { width: 100%; justify-content: flex-end; flex-wrap: wrap; }
  .pv-side { display: none; }
  .tool.sort { margin-left: 0; }
  .search { width: 100%; }
}
</style>
