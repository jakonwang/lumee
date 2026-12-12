<script setup lang="ts">
import { computed, h, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import {
  NAlert, NButton, NIcon, NModal, NTabs, NTabPane, NCollapse, NCollapseItem, NTooltip, NSelect, NSpin, NTag, NInput,
  useMessage, useDialog,
} from 'naive-ui'
import {
  AddOutline, ArrowBackOutline, EyeOutline, EyeOffOutline, TrashOutline, ReorderTwoOutline, TimeOutline, SparklesOutline, CheckmarkDoneOutline, CalendarOutline,
  DesktopOutline, PhonePortraitOutline, OpenOutline, ChevronForwardOutline, CopyOutline, ArrowUndoOutline, ArrowRedoOutline, FlaskOutline,
  ArrowUpOutline, ArrowDownOutline, TabletPortraitOutline, ExpandOutline, ContractOutline, RefreshOutline, AlertCircleOutline, ChevronDownOutline,
  BookmarkOutline,
} from '@vicons/ionicons5'
import { http, errorMessage } from '@/api/http'
import FieldInput from '@/components/theme/FieldInput.vue'
import BlockTree from '@/components/theme/BlockTree.vue'
import VersionsDrawer from '@/components/theme/VersionsDrawer.vue'
import ThemeSchedulesDrawer from '@/components/theme/ThemeSchedulesDrawer.vue'
import AiDesignPanel from '@/components/theme/AiDesignPanel.vue'
import SectionPicker from '@/components/theme/SectionPicker.vue'
import StyleSwitcher from '@/components/theme/StyleSwitcher.vue'
import TemplateVariantsMenu from '@/components/theme/TemplateVariantsMenu.vue'
import {
  type Block, type MediaItem, type PickerItem, type PreviewCss, type RegionName, type SavedSection, type StyleKit, type ThemeConfig, type ThemePlace, type ThemeResponse, type ThemeSchema, type Section,
  newSection, fieldVisible, groupFields, schemeColors, previewCss, saveSection, LIVE_SETTING_GROUPS,
} from '@/api/theme'
import {
  applyStyleSettings, blockTitle, canRemoveBlock, changedSectionIds, cloneBlocks, defaultBlocks, hasBlocks, sectionFromSaved, sectionId, type BlockHost,
} from '@/components/theme/blocks'
import { createVariant, deleteVariant, isVariantBase, renameVariant, variantCount, type VariantBase } from '@/components/theme/templateVariants'
import { addInlinePending, applyInlineEdit, settleInlinePending, skipInlineEdited, type InlinePending } from '@/components/theme/inlineEdit'
import { t } from '@/i18n'

const message = useMessage()
const route = useRoute()
const router = useRouter()
const dialog = useDialog()

const loading = ref(true)
const schema = ref<ThemeSchema | null>(null)
const config = ref<ThemeConfig | null>(null)
/** Theme pictures by id (url, alt, focal point) */
const mediaById = ref<Record<number, MediaItem>>({})
const mediaUrls = computed<Record<number, string>>(() => Object.fromEntries(Object.values(mediaById.value).map((m) => [m.id, m.url])))
function onMedia(item: MediaItem) {
  mediaById.value[item.id] = { ...mediaById.value[item.id], ...item }
}
const previewUrl = ref('')
const storefrontUrl = ref('')
const hasUnpublished = ref(false)
// Library theme being edited (may not be the live one until it's published)
const themeId = computed(() => Number(route.params.id))
const themeName = ref('')
/** The theme template key (aurora, maison…): saved sections are kept per theme */
const themeKey = ref('')
const isActive = ref(false)
// ?ai=… (a weekly suggestion from 装修效果) opens the AI assistant with that request filled in
const aiRequest = typeof route.query.ai === 'string' ? route.query.ai : ''
const tab = ref<'sections' | 'settings' | 'ai'>(aiRequest ? 'ai' : 'sections')
// AI design: status, and the proposal shown in the preview while comparing (null = the draft)
const aiStatus = ref<ThemeResponse['ai']>({ ready: false, used: 0, quota: 0, images: false })
const proposalUrl = ref<string | null>(null)
function showProposal(url: string | null) {
  proposalUrl.value = url
  reloadPreview()
}
function aiApplied(data: ThemeResponse) {
  skipNext = true
  apply(data)
  resetHistory()
  selectedId.value = null
  reloadPreview()
}
function aiSelect(id: string) {
  tab.value = 'sections'
  select(id)
}

// ── Which page is being designed: home, product / collection / cart template, or a campaign page ──
const places = ref<ThemePlace[]>([])
const place = ref(typeof route.query.place === 'string' ? route.query.place : 'home')
const placeInfo = computed(() => places.value.find((p) => p.key === place.value) ?? places.value[0])
/** home | product | collection | cart | page */
const placeKind = computed(() => placeInfo.value?.place ?? 'home')
/** The blocks of the page being designed (the same array as in config, so edits go straight in) */
const list = computed<Section[]>(() => {
  const c = config.value
  if (!c) return []
  if (place.value === 'home') return c.sections
  if (place.value.startsWith('page:')) {
    const id = place.value.slice(5)
    c.pages ??= {}
    return (c.pages[id] ??= [])
  }
  c.templates ??= {}
  return (c.templates[place.value] ??= [])
})
/** The block that is always on this page (product info, product grid, the bag): can't be removed, copied or hidden */
const fixedType = computed(() => schema.value?.templates?.[placeKind.value]?.fixed ?? null)
/** The place selector: alternate templates are grouped under their page (product, collection) */
const placeOptions = computed(() => {
  const out: ({ label: string; value: string } | { type: 'group'; label: string; key: string; children: { label: string; value: string }[] })[] = []
  for (const p of places.value) {
    if (p.variant) continue
    const variants = places.value.filter((v) => v.variant?.base === p.key)
    if (variants.length) out.push({ type: 'group', label: p.label, key: `g-${p.key}`, children: [{ label: p.label, value: p.key }, ...variants.map((v) => ({ label: v.label, value: v.key }))] })
    else out.push({ label: p.label, value: p.key })
  }
  // Templates whose base isn't listed (shouldn't happen) still show
  for (const v of places.value) if (v.variant && !places.value.some((p) => !p.variant && p.key === v.variant!.base)) out.push({ label: v.label, value: v.key })
  return out
})

// ── Alternate product / collection templates (contract K3): only on the main site ──
const variantBase = computed<VariantBase | null>(() => (isVariantBase(placeKind.value) ? placeKind.value : null))
const showVariantsMenu = computed(() => !!variantBase.value && !market.value && !!config.value)
const variantBusy = ref(false)
/** After creating / copying / deleting a template: save the draft now, then go to `next` once the server lists it */
async function saveAndGo(next: string) {
  variantBusy.value = true
  try {
    await saveDraft()
    if (saveState.value === 'saved' && next !== place.value && places.value.some((p) => p.key === next)) switchPlace(next)
  } finally {
    variantBusy.value = false
  }
}
function newVariant(name: string, copyCurrent: boolean) {
  const base = variantBase.value
  if (!base || !config.value || market.value) return
  const r = createVariant(config.value, base, name, copyCurrent ? place.value : 'default')
  if (!r.ok) { message.warning(r.reason); return }
  saveAndGo(r.key)
}
function renameCurrentVariant(name: string) {
  if (!config.value || market.value || !placeInfo.value?.variant) return
  if (renameVariant(config.value, place.value, name)) saveAndGo(place.value)
}
function deleteCurrentVariant() {
  const v = placeInfo.value?.variant
  if (!config.value || market.value || !v) return
  const key = place.value
  switchPlace(v.base)   // leave the template first, so its list isn't created again
  deleteVariant(config.value, key)
  saveAndGo(v.base)
}
function switchPlace(key: string) {
  proposalUrl.value = null
  place.value = key
  selectedId.value = null
  addOpen.value = false
  previewUrl.value = placeInfo.value?.preview_url ?? previewUrl.value
  router.replace({ query: { ...route.query, place: key === 'home' ? undefined : key } })
  reloadPreview()
}
function allBlocks(c: ThemeConfig | null): Section[] {
  if (!c) return []
  return [...c.sections, ...Object.values(c.templates ?? {}).flat(), ...Object.values(c.pages ?? {}).flat()]
}

// ── Theme styles (schema.styles) and style kits (a regional starting look): StyleSwitcher ──
function applyKit(kit: StyleKit) {
  if (!config.value || !schema.value) return
  applyStyleSettings(schema.value, config.value, kit.settings)
  message.success(t('已套用「{0}」，可以继续微调；不满意可以撤销', [kit.name]))
}

// ── Markets: each can change the main site's design (only what differs is kept) or have its own home page ──
const markets = ref<ThemeResponse['markets']>([])
const market = ref<ThemeResponse['market']>(null)
const base = ref<ThemeConfig | null>(null)
const ownSections = ref(false)
const marketId = computed(() => (route.query.market ? Number(route.query.market) : null))
/**
 * In a market, the structure of the page follows the main site (only the home page can be the market's
 * own): blocks can be edited and hidden, not added, removed or moved.
 */
const followsMain = computed(() => !!market.value && (place.value !== 'home' || !ownSections.value))
const marketOptions = computed(() => [
  { label: t('主站点（所有市场的默认样式）'), value: 0 },
  ...markets.value.map((m) => ({
    label: `${m.name} · ${m.currency}${m.customized ? ' · ' + t('已单独装修') : ''}${m.has_unpublished_changes ? ' · ' + t('未发布') : ''}`,
    value: m.id,
  })),
])
async function switchMarket(id: number) {
  proposalUrl.value = null
  if (saveState.value === 'pending') await saveDraft()
  selectedId.value = null
  await router.replace({ query: id ? { market: String(id) } : {} })
  await load()
  reloadPreview()
}
const same = (a: unknown, b: unknown) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null)
/** Has this market changed the setting / section field? */
function settingOver(g: string | number, k: string | number) {
  return !!market.value && !!base.value && !same(config.value?.settings[g]?.[k], base.value.settings[g]?.[k])
}
// Main site: country sites that set this field themselves (a change here won't reach them)
const marketOverrides = ref<Record<string, string[]>>({})
const overriddenBy = (key: string) => (market.value ? [] : marketOverrides.value[key] ?? [])
function sectionOver(s: Section, k: string) {
  if (!followsMain.value || !base.value) return false
  const b = allBlocks(base.value).find((x) => x.id === s.id)
  return !!b && !same(s.settings[k], b.settings[k])
}
function restoreSetting(g: string | number, k: string | number) {
  if (config.value && base.value) config.value.settings[g]![k] = JSON.parse(JSON.stringify(base.value.settings[g]?.[k] ?? null))
}
function restoreSectionField(s: Section, k: string) {
  const b = allBlocks(base.value).find((x) => x.id === s.id)
  if (b) s.settings[k] = JSON.parse(JSON.stringify(b.settings[k] ?? null))
}
function makeOwnHome() {
  ownSections.value = true
  saveDraft()
  message.success(t('这个市场现在有自己的首页，可以随意添加、删除和排序模块'))
}
function followMainHome() {
  dialog.warning({
    title: t('恢复跟随主站点的首页？'),
    content: t('这个市场自己的首页模块会被主站点的首页替换（发布前可以通过「放弃修改」恢复）。'),
    positiveText: t('恢复跟随'),
    negativeText: t('取消'),
    onPositiveClick: () => {
      if (!config.value || !base.value) return
      ownSections.value = false
      selectedId.value = null
      config.value.sections = JSON.parse(JSON.stringify(base.value.sections))   // home only
    },
  })
}

// ── Version history: draft checkpoints / autosaves and published versions (VersionsDrawer) ──
const showVersions = ref(false)
async function saveIfNeeded() {
  if (saveState.value !== 'saved') await saveDraft()
}
function onVersionRestored(data: ThemeResponse) {
  skipNext = true
  apply(data)
  resetHistory()
  selectedId.value = null
  reloadPreview()
}
/** The selected section, or "header" / "footer" for the pinned regions */
const selectedId = ref<string | null>(null)
/** The block being edited inside the selected section / region */
const selectedBlockId = ref<string | null>(null)
// A different section (or none) closes the block being edited; set the block after the section
watch(selectedId, () => { selectedBlockId.value = null }, { flush: 'sync' })
const device = ref<'desktop' | 'tablet' | 'mobile'>('desktop')
// Full screen: the preview only (side panel hidden); Esc leaves it
const fullscreen = ref(false)

// Save status: idle → pending (typing) → saving → saved
const saveState = ref<'saved' | 'pending' | 'saving' | 'error'>('saved')
const publishing = ref(false)

const selected = computed(() => list.value.find((s) => s.id === selectedId.value) ?? null)
const selectedDef = computed(() => (selected.value && schema.value ? schema.value.sections[selected.value.type] : null))

// ── Header / footer: pinned at the top / bottom of every page's list; their settings group + their blocks ──
const REGIONS: RegionName[] = ['header', 'footer']
const regionShown = (r: RegionName) => !!schema.value && (!!schema.value.regions?.[r] || !!schema.value.settings[r])
const regionLabel = (r: RegionName) => schema.value?.regions?.[r]?.label ?? schema.value?.settings[r]?.label ?? (r === 'header' ? t('页头') : t('页脚'))
const regionGroup = (r: RegionName) => schema.value?.regions?.[r]?.settings_group ?? r
const regionBlocks = (r: RegionName): Block[] => config.value?.regions?.[r]?.blocks ?? []
/** Settings groups edited with the header / footer instead of in 主题设置 */
const regionGroups = computed(() => new Set(REGIONS.filter(regionShown).map(regionGroup)))
const settingsGroups = computed(() => Object.entries(schema.value?.settings ?? {}).filter(([g]) => !regionGroups.value.has(g)))
const selectedRegion = computed<RegionName | null>(() => {
  const id = selectedId.value
  return (id === 'header' || id === 'footer') && regionShown(id) ? id : null
})
const regionFields = computed(() => {
  const r = selectedRegion.value
  const g = r ? regionGroup(r) : ''
  return r && config.value ? groupFields(schema.value?.settings[g]?.fields ?? {}, config.value.settings[g]) : null
})

// ── Blocks of the selected section / region ──
/** Which sections / regions show their blocks in the list */
const expanded = ref<Record<string, boolean>>({})
const blockHost = computed<BlockHost | null>(() => (selectedRegion.value ? schema.value?.regions?.[selectedRegion.value] ?? null : selectedDef.value))
const blockList = computed<Block[] | null>(() => (selectedRegion.value ? regionBlocks(selectedRegion.value) : selected.value?.blocks ?? null))
const selectedBlock = computed(() => blockList.value?.find((b) => b.id === selectedBlockId.value) ?? null)
const selectedBlockDef = computed(() => (selectedBlock.value ? blockHost.value?.blocks?.[selectedBlock.value.type] ?? null : null))
const selectedBlockTitle = computed(() => {
  const b = selectedBlock.value
  if (!b || !blockList.value) return ''
  const n = blockList.value.filter((x) => x.type === b.type).indexOf(b) + 1
  return blockTitle(selectedBlockDef.value ?? undefined, b, n)
})
const blockFields = computed(() => (selectedBlock.value && selectedBlockDef.value ? groupFields(selectedBlockDef.value.fields, selectedBlock.value.settings) : null))
const parentLabel = computed(() => (selectedRegion.value ? regionLabel(selectedRegion.value) : selectedDef.value?.label ?? ''))
function openBlock(sectionId: string, blockId: string) {
  tab.value = 'sections'
  if (selectedId.value !== sectionId) selectedId.value = sectionId
  selectedBlockId.value = blockId
  expanded.value[sectionId] = true
  post({ type: 'lumee:select-section', id: sectionId })
  post({ type: 'lumee:select-block', sectionId, blockId })
}
function closeBlock() {
  selectedBlockId.value = null
  if (selectedId.value) post({ type: 'lumee:select-section', id: selectedId.value })
}
function removeSelectedBlock() {
  const list = blockList.value
  const b = selectedBlock.value
  if (!list || !b || followsMain.value || !canRemoveBlock(blockHost.value, list, b).ok) return
  list.splice(list.indexOf(b), 1)
  closeBlock()
}
const canRemoveSelectedBlock = computed(() => !!blockList.value && !!selectedBlock.value && canRemoveBlock(blockHost.value, blockList.value, selectedBlock.value).ok)
/** In a market: the main site's version of the selected block (to mark and restore what the market changed) */
const baseBlock = computed<Block | null>(() => {
  if (!market.value || !base.value || !selectedBlock.value) return null
  const list = selectedRegion.value ? base.value.regions?.[selectedRegion.value]?.blocks : allBlocks(base.value).find((x) => x.id === selectedId.value)?.blocks
  return list?.find((b) => b.id === selectedBlockId.value) ?? null
})
function blockOver(k: string) {
  return !!baseBlock.value && !!selectedBlock.value && !same(selectedBlock.value.settings[k], baseBlock.value.settings[k])
}
function restoreBlockField(k: string) {
  if (selectedBlock.value && baseBlock.value) selectedBlock.value.settings[k] = JSON.parse(JSON.stringify(baseBlock.value.settings[k] ?? null))
}
/** In a market: has this section's / region's block list changed from the main site's? */
function sectionBlocksOver(s: Section) {
  if (!followsMain.value || !base.value) return false
  const b = allBlocks(base.value).find((x) => x.id === s.id)
  return !!b && !same(s.blocks, b.blocks)
}
function restoreSectionBlocks(s: Section) {
  const b = allBlocks(base.value).find((x) => x.id === s.id)
  if (b) s.blocks = JSON.parse(JSON.stringify(b.blocks ?? []))
}
function regionOver(r: RegionName) {
  return !!market.value && !!base.value && !same(config.value?.regions?.[r]?.blocks, base.value.regions?.[r]?.blocks)
}
function restoreRegion(r: RegionName) {
  if (config.value?.regions && base.value) config.value.regions[r] = { blocks: JSON.parse(JSON.stringify(base.value.regions?.[r]?.blocks ?? [])) }
}
function selectRegion(r: RegionName) {
  selectedId.value = r
  post({ type: 'lumee:select-section', id: r })
}
/** Old drafts / a backend without blocks yet: every list gets its blocks array, the config its regions */
function normalize(c: ThemeConfig | null) {
  if (!c) return
  c.regions ??= { header: { blocks: [] }, footer: { blocks: [] } }
  if (!c.template_names || Array.isArray(c.template_names)) c.template_names = {}
  for (const r of REGIONS) {
    c.regions[r] ??= { blocks: [] }
    c.regions[r].blocks ??= []
  }
  for (const s of allBlocks(c)) s.blocks ??= []
}
const previewOrigin = computed(() => { try { return new URL(previewUrl.value).origin } catch { return '' } })

const sectionHints: Record<string, string> = {
  featured_product: t('大图展示一件商品：价格、规格和加入购物袋'),
  custom_html: t('放一段自己的 HTML，如嵌入表单或第三方小部件（会自动去掉不安全的代码）'),
  gift_guide: t('按价位或送礼对象分组的礼物入口卡片'),
  promo_grid: t('一大两小或等分的图片促销格，适合活动和新品'),
  materials: t('材质与保养说明，如 925 银、18K 镀金、防过敏'),
  before_after: t('两张同构图的图片，拖动滑块对比使用前后'),
  comparison_table: t('逐项对比你和其他品牌：免邮、退货、质保等'),
  timeline: t('按年份讲品牌的发展历程'),
  team: t('介绍品牌背后的人：照片、姓名和职位'),
  blog_posts: t('展示最新几篇博客文章（没有已发布的文章时不显示）'),
  recently_viewed: t('顾客最近看过的商品'),
  line_showcase: t('展示几个产品线或品牌'),
  hero: t('大图 + 标题 + 按钮，适合放在首页顶部'),
  featured_products: t('展示某个分类或最新的商品'),
  collection_list: t('用图片卡片展示几个分类'),
  image_text: t('一张图片配一段文字，讲品牌或卖点'),
  rich_text: t('一段居中或左对齐的文字'),
  newsletter: t('收集顾客邮箱，用于邮件营销'),
  features: t('三栏图标文字：包邮、退换、安全支付等'),
  faq: t('可折叠的常见问题，减少售前咨询'),
  video: t('嵌入 YouTube 或 Vimeo 视频'),
  testimonials: t('顾客好评：手动填写或自动展示高分评价'),
  slideshow: t('多张横幅轮播，每张可以单独设置手机图'),
  category_circles: t('一排圆形分类入口，手机上可以左右滑动'),
  flash_sale: t('倒计时 + 打折商品，时间到了自动隐藏'),
  coupon_bar: t('展示可用的折扣码，点一下就复制'),
  product_tabs: t('「新品 / 热卖 / 特价」切换的商品列表'),
  market_bestsellers: t('按这个市场最近的销量自动排列'),
  marquee: t('一行滚动的文字：包邮、退货、分期等'),
  trust_bar: t('按市场自动显示支付方式、免邮门槛、关税'),
  ugc_wall: t('顾客评价里的带图晒单'),
  hotspots: t('一张场景图，标出可以购买的商品'),
  shipping_eta: t('按买家所在国家显示送达日期、截单倒计时和免邮门槛'),
  related_products: t('同分类、本市场热卖或最新商品'),
  product_specs: t('卖点、参数表、材质保养、认证标志和资料下载'),
  product_reviews: t('商品评价和评分'),
  product_qa: t('买家提问和你的回答，可搜索，带 FAQ 结构化数据'),
  brand_story: t('大图 + 品牌 / 创始人故事 + 签名，让店铺更有质感'),
  stats_band: t('销往国家数、客户数、评分等数字背书，可用店铺真实数据'),
  certifications_bar: t('在售商品上的认证（CE、ISO 等）汇总成一条认证标志'),
  press_logos: t('「媒体报道」Logo 墙和一句报道引用'),
  store_locator: t('门店列表：营业状态、地址、导航和地图（按市场国家筛选）'),
  frequently_bought: t('经常一起购买的商品，一键加入购物袋'),
  collection_banner: t('分类标题、介绍，可以用分类图片做横幅'),
  cart_upsell: t('购物袋下方的凑单推荐'),
}
const canAdd = (type: string) => {
  if (!schema.value || !config.value) return false
  const def = schema.value.sections[type]
  if (!def?.on?.includes(placeKind.value) || type === fixedType.value) return false
  const count = list.value.filter((s) => s.type === type).length
  return list.value.length < schema.value.max_sections && (def.max_per_page === undefined || count < def.max_per_page)
}
/** Why a block can't be added to this page ('' = it can) */
function addReason(type: string): string {
  const def = schema.value?.sections[type]
  if (!def || !schema.value) return t('这个页面不能使用')
  if (!def.on?.includes(placeKind.value)) return t('这个页面不能使用')
  if (list.value.length >= schema.value.max_sections) return t('页面模块已满（最多 {0} 个）', [schema.value.max_sections])
  if (def.max_per_page !== undefined && list.value.filter((s) => s.type === type).length >= def.max_per_page) return t('已达到数量上限')
  return ''
}
// Every block, greyed out with the reason when it can't go here; the fixed block of each page template is never offered
const fixedTypes = computed(() => new Set(Object.values(schema.value?.templates ?? {}).map((x) => x.fixed).filter(Boolean)))
const addOptions = computed<PickerItem[]>(() => Object.entries(schema.value?.sections ?? {})
  .filter(([key]) => !fixedTypes.value.has(key))
  .map(([key, def]) => {
    const reason = canAdd(key) ? '' : addReason(key) || t('已达到数量上限')
    return { key, label: def.label, hint: sectionHints[key] ?? '', disabled: !!reason, reason }
  }))
const addOpen = ref(false)

function apply(data: ThemeResponse) {
  themeName.value = data.name
  themeKey.value = data.theme
  isActive.value = data.live
  normalize(data.config)
  normalize(data.base)
  schema.value = data.schema
  config.value = data.config
  previewUrl.value = data.preview_url
  storefrontUrl.value = data.storefront_url
  hasUnpublished.value = data.has_unpublished_changes
  experiment.value = data.experiment
  marketOverrides.value = data.market_overrides ?? {}
  places.value = data.places
  if (!data.places.some((p) => p.key === place.value)) place.value = 'home'
  previewUrl.value = placeInfo.value?.preview_url ?? data.preview_url
  markets.value = data.markets
  market.value = data.market
  base.value = data.base
  aiStatus.value = data.ai
  ownSections.value = !!data.market?.own_sections
  data.media.forEach(onMedia)
}

async function load() {
  loading.value = true
  frames.value = []   // the stage is rebuilt; the caller loads the preview again
  try {
    const { data } = await http.get<ThemeResponse>('/theme', { params: { id: themeId.value, market: marketId.value ?? undefined } })
    apply(data)
    resetHistory()
    await nextTick()
    saveState.value = 'saved'
  } catch (e) {
    message.error(errorMessage(e))
    router.replace({ name: 'online-store' })
  } finally {
    loading.value = false
  }
}

// ── Autosave draft (debounced) and refresh the preview ──
let timer: ReturnType<typeof setTimeout> | undefined
let skipNext = false
watch(config, () => {
  if (skipNext) { skipNext = false; return }
  if (loading.value) return
  record()
  // Colors, fonts and style restyle the preview right away (no reload); the draft still saves as usual
  const live = liveKey(config.value)
  if (live !== lastLive) { lastLive = live; scheduleLiveCss() }
  saveState.value = 'pending'
  clearTimeout(timer)
  timer = setTimeout(saveDraft, 600)
}, { deep: true })

async function saveDraft() {
  if (!config.value) return
  clearTimeout(timer)
  saveState.value = 'saving'
  const snap = JSON.parse(JSON.stringify(config.value)) as ThemeConfig
  const sent = structKey(snap)
  try {
    const { data } = await http.put<ThemeResponse>('/theme', { ...config.value, id: themeId.value, market: marketId.value, own_sections: ownSections.value })
    hasUnpublished.value = data.has_unpublished_changes
    markets.value = data.markets
    if (data.market) market.value = data.market
    places.value = data.places
    previewUrl.value = placeInfo.value?.preview_url ?? data.preview_url
    saveState.value = 'saved'
    // Only sections / content / other settings need rendering again; live styling is already in the preview
    const shown = refreshing ? refreshing.sent : previewedStruct
    if (sent !== shown || liveFailed) updatePreview(sent, snap)
  } catch (e) {
    saveState.value = 'error'
    message.error(t('草稿保存失败：') + errorMessage(e))
  }
}

// ── Preview frames, double-buffered: a new frame loads under the one on screen and replaces it once it says it's ready ──
interface Frame { key: number; src: string; ready: boolean }
const frames = ref<Frame[]>([])
const frameEls = new Map<number, HTMLIFrameElement>()
let frameSeq = 0
let frameTimer: ReturnType<typeof setTimeout> | undefined
/** No "ready" from the preview within 10 s: blocked (opened from another admin address), offline or a server error */
const frameError = ref(false)
const frameLoading = computed(() => frames.value.some((f) => !f.ready))
const FRAME_TIMEOUT = 10000
/** What the preview shows (the part of the config that needs a reload), to skip reloads after live-only changes */
let previewedStruct = ''
/** The config the preview shows, to work out which sections changed */
let previewedSnap: ThemeConfig | null = null
function setFrameEl(key: number, el: unknown) {
  if (el instanceof HTMLIFrameElement) frameEls.set(key, el)
  else frameEls.delete(key)
}
function frameWindows(readyOnly = true): Window[] {
  return frames.value.filter((f) => !readyOnly || f.ready).map((f) => frameEls.get(f.key)?.contentWindow).filter((w): w is Window => !!w)
}
function post(msg: Record<string, unknown>) {
  for (const w of frameWindows()) w.postMessage(msg, previewOrigin.value || '*')
}

function reloadPreview(struct?: string, snap?: ThemeConfig) {
  const src = proposalUrl.value ?? previewUrl.value
  if (!src) return
  cancelRefresh()
  inlinePending = []
  previewedStruct = struct ?? structKey(config.value)
  previewedSnap = snap ?? (config.value ? JSON.parse(JSON.stringify(config.value)) as ThemeConfig : null)
  lastLive = liveKey(config.value)
  liveFailed = false
  const shown = [...frames.value].reverse().find((f) => f.ready)
  frames.value = [...(shown ? [shown] : []), { key: ++frameSeq, src, ready: false }]
  frameError.value = false
  clearTimeout(frameTimer)
  frameTimer = setTimeout(() => { if (frames.value.some((f) => !f.ready)) frameError.value = true }, FRAME_TIMEOUT)
}
function onFrameReady(win: MessageEventSource | null) {
  const f = frames.value.find((x) => frameEls.get(x.key)?.contentWindow === win)
  if (!f) return
  f.ready = true
  frames.value = frames.value.filter((x) => x.key >= f.key)   // the new frame replaces the older ones
  if (!frames.value.some((x) => !x.ready)) { clearTimeout(frameTimer); frameError.value = false }
  postSelection()
  postSectionMeta()
  post({ type: 'lumee:inline-edit-enable', enabled: inlineEnabled.value })
  // Styling changed while this frame was loading: bring it up to date
  if (liveCss && liveCss.key === liveKey(config.value) && !proposalUrl.value) post({ type: 'lumee:css', ...liveCss.data })
  else if (liveKey(config.value) !== lastLive) scheduleLiveCss()
}
/** Highlight the selected section / block in the preview */
function postSelection(scroll = true) {
  if (!selectedId.value) return
  post({ type: 'lumee:select-section', id: selectedId.value, scroll })
  if (selectedBlockId.value) post({ type: 'lumee:select-block', sectionId: selectedId.value, blockId: selectedBlockId.value, scroll })
}

// ── Inline text editing in the preview (contract K5) ──
/** Typing in the preview: not while a market follows the main site's sections, nor on an AI proposal */
const inlineEnabled = computed(() => !!schema.value && !!config.value && !followsMain.value && !proposalUrl.value)
watch(inlineEnabled, (enabled) => post({ type: 'lumee:inline-edit-enable', enabled }))
/** Fields typed into in the preview that it already shows (skipped by the next section refresh) */
let inlinePending: InlinePending[] = []
function onInlineEdit(d: unknown) {
  if (!inlineEnabled.value) return
  const r = applyInlineEdit(config.value, place.value, schema.value, d)
  if (!r.ok || !r.sectionId) return
  inlinePending = addInlinePending(inlinePending, r)
  tab.value = 'sections'
  if (selectedId.value !== r.sectionId) selectedId.value = r.sectionId
  selectedBlockId.value = r.blockId ?? null
  if (r.blockId) expanded.value[r.sectionId] = true
}

// ── Single-section refresh: after a save, only the sections that changed are rendered again and swapped in ──
const REFRESH_TIMEOUT = 4000
let refreshSeq = 0
/** Refresh in flight: section ids not confirmed yet, and what the preview will show once they are */
let refreshing: { nonce: number; ids: Set<string>; sent: string; snap: ThemeConfig; timer: ReturnType<typeof setTimeout> } | null = null
function cancelRefresh() {
  if (refreshing) clearTimeout(refreshing.timer)
  refreshing = null
}
function updatePreview(sent: string, snap: ThemeConfig) {
  const ready = frameWindows()
  if (liveFailed || proposalUrl.value || !previewedSnap || ready.length !== 1 || frames.value.some((f) => !f.ready)) return reloadPreview(sent, snap)
  const from = refreshing ? refreshing.snap : previewedSnap
  const diff = changedSectionIds(from, snap, place.value)
  if (diff === 'structure') return reloadPreview(sent, snap)
  // Text typed into the preview is already there: don't render that section again (the caret would jump)
  const changed = skipInlineEdited(diff, from, snap, place.value, inlinePending)
  inlinePending = settleInlinePending(inlinePending, snap, place.value)
  const ids = new Set([...changed, ...(refreshing?.ids ?? [])])
  if (ids.size > 3) return reloadPreview(sent, snap)
  if (!ids.size) {
    cancelRefresh()
    previewedStruct = sent
    previewedSnap = snap
    return
  }
  cancelRefresh()
  const nonce = ++refreshSeq
  refreshing = { nonce, ids, sent, snap, timer: setTimeout(() => { if (refreshing?.nonce === nonce) reloadPreview(sent, snap) }, REFRESH_TIMEOUT) }
  for (const id of ids) post({ type: 'lumee:section-refresh', id, nonce })
}
function onSectionRefreshed(d: { id?: unknown; nonce?: unknown; ok?: unknown }) {
  const r = refreshing
  if (!r || d.nonce !== r.nonce || typeof d.id !== 'string') return
  if (d.ok !== true) { reloadPreview(r.sent, r.snap); return }   // the double-buffered reload instead
  r.ids.delete(d.id)
  if (r.ids.size) return
  cancelRefresh()
  previewedStruct = r.sent
  previewedSnap = r.snap
  postSelection(false)   // the swapped-in section is highlighted again, the scroll position stays
  postSectionMeta()
}

function openPreviewTab() {
  window.open(proposalUrl.value ?? previewUrl.value, '_blank', 'noopener')
}

// ── Live styling: colors / typography / style / color schemes → POST /theme/preview-css → the preview swaps its CSS ──
const liveGroups = LIVE_SETTING_GROUPS
function liveKey(c: ThemeConfig | null): string {
  return JSON.stringify(liveGroups.map((g) => c?.settings?.[g] ?? null))
}
function structKey(c: ThemeConfig | null): string {
  if (!c) return ''
  const settings = { ...c.settings }
  for (const g of liveGroups) delete settings[g]
  return JSON.stringify({ ...c, settings })
}
let lastLive = ''
let liveCss: { key: string; data: PreviewCss } | null = null
let liveFailed = false
let cssTimer: ReturnType<typeof setTimeout> | undefined
let cssBusy = false
let cssAgain = false
function scheduleLiveCss() {
  clearTimeout(cssTimer)
  cssTimer = setTimeout(fetchLiveCss, 150)
}
async function fetchLiveCss() {
  if (!config.value) return
  if (cssBusy) { cssAgain = true; return }   // one request at a time; the newest settings go next
  cssBusy = true
  const key = liveKey(config.value)
  try {
    const data = await previewCss(themeId.value, config.value.settings, marketId.value)
    liveCss = { key, data }
    if (key === liveKey(config.value) && !proposalUrl.value) post({ type: 'lumee:css', ...data })
  } catch {
    liveFailed = true   // the reload after the next save shows it instead
  } finally {
    cssBusy = false
    if (cssAgain) { cssAgain = false; fetchLiveCss() }
  }
}

// Section names and the toolbar buttons each section gets in the preview (in the admin's language)
function sectionActions(s: Section, i: number): string[] {
  if (followsMain.value) return s.type === fixedType.value ? [] : ['hide']
  const move = [...(i > 0 ? ['up'] : []), ...(i < list.value.length - 1 ? ['down'] : [])]
  return s.type === fixedType.value ? move : [...move, 'duplicate', 'hide', 'delete']
}
function postSectionMeta() {
  const labels: Record<string, string> = {}
  const actions: Record<string, string[]> = {}
  list.value.forEach((s, i) => {
    labels[s.id] = schema.value?.sections[s.type]?.label ?? s.type
    actions[s.id] = sectionActions(s, i)
  })
  post({ type: 'lumee:section-meta', labels, actions, titles: { up: t('上移'), down: t('下移'), duplicate: t('复制模块'), hide: t('隐藏'), delete: t('删除模块') } })
}

// ── Automatic design, the design check, campaign schedules ──
interface Issue { level: 'error' | 'warning' | 'info'; code: string; message: string; place: string | null; block: string | null }
const issues = ref<Issue[]>([])
const notes = ref<string[]>([])
const showCheck = ref(false)
const checkMode = ref<'check' | 'publish' | 'generated'>('check')
const checking = ref(false)
const generating = ref(false)
const showSchedules = ref(false)
const levelType: Record<string, 'error' | 'warning' | 'info'> = { error: 'error', warning: 'warning', info: 'info' }
const levelLabel: Record<string, string> = { error: t('错误'), warning: t('提醒'), info: t('建议') }
async function runCheck(mode: 'check' | 'publish') {
  if (saveState.value !== 'saved') await saveDraft()
  checking.value = true
  try {
    issues.value = (await http.get('/theme/check', { params: { id: themeId.value, market: marketId.value ?? undefined } })).data.issues
  } finally {
    checking.value = false
  }
  checkMode.value = mode
  notes.value = []
  if (mode === 'publish' && !issues.value.some((i) => i.level !== 'info')) return confirmPublish()
  showCheck.value = true
}
function generate() {
  dialog.info({
    title: market.value ? t('自动装修「{0}」站点？', [market.value.name]) : t('自动装修主站点？'),
    content: t('根据地区、语言、热卖商品、支付方式和活动日历，生成首页模块、风格和当地语言的文案。结果放进草稿，会替换当前草稿的首页，线上店铺不受影响，可以撤销或放弃修改。'),
    positiveText: t('生成'),
    negativeText: t('取消'),
    onPositiveClick: async () => {
      if (saveState.value === 'pending') await saveDraft()
      generating.value = true
      try {
        const { data } = await http.post('/theme/generate', { id: themeId.value, market: marketId.value })
        skipNext = true
        apply(data)
        resetHistory()
        selectedId.value = null
        if (place.value !== 'home') switchPlace('home')
        else reloadPreview()
        notes.value = data.notes
        issues.value = data.issues
        checkMode.value = 'generated'
        showCheck.value = true
      } catch (e) {
        message.error(errorMessage(e))
      } finally {
        generating.value = false
      }
    },
  })
}
function goTo(i: Issue) {
  if (i.place && i.place !== place.value && places.value.some((p) => p.key === i.place)) switchPlace(i.place)
  if (i.block) {
    tab.value = 'sections'
    select(i.block)
  } else if (i.code.startsWith('contrast') || i.code === 'untranslated') {
    tab.value = 'settings'
  }
  showCheck.value = false
}

// ── Design A/B test: half the visitors see the draft (B), half the live design (A) ──
const experiment = ref<ThemeResponse['experiment']>(null)
const testing = ref(false)
function startTest() {
  const name = ref(market.value ? t('{0} 新设计', [market.value.name]) : t('首页新设计'))
  dialog.create({
    title: t('A/B 测试这个草稿'),
    content: () => h('div', { style: 'display: grid; gap: 10px' }, [
      h('p', { style: 'margin: 0; font-size: 13px; line-height: 1.6' }, t('一半访客看现在的设计（A），一半看这个草稿（B），同一位访客始终看到同一版。草稿会被冻结为 B 版，之后继续修改不影响测试。在「装修效果」页查看结果并决定是否采用。')),
      h(NInput, { value: name.value, maxlength: 120, placeholder: t('测试名称'), 'onUpdate:value': (v: string) => { name.value = v } }),
    ]),
    positiveText: t('开始测试'), negativeText: t('取消'),
    onPositiveClick: async () => {
      if (!name.value.trim()) return false
      if (saveState.value !== 'saved') await saveDraft()
      testing.value = true
      try {
        const { data } = await http.post('/theme/experiments', { id: themeId.value, market: marketId.value, name: name.value.trim() })
        experiment.value = data.data
        message.success(t('测试已开始'))
      } catch (e) { message.error(errorMessage(e)); return false } finally { testing.value = false }
    },
  })
}

async function publish() {
  await runCheck('publish')
}

async function confirmPublish() {
  showCheck.value = false
  if (!isActive.value && !market.value) {
    // Switching the live theme deserves a confirmation
    dialog.info({
      title: t('启用「{0}」主题？', [themeName.value]),
      content: t('发布后，店铺会立即换成这个主题。之前的主题设置会保留，随时可以切换回去。'),
      positiveText: t('发布并启用'),
      negativeText: t('取消'),
      onPositiveClick: () => doPublish(),
    })
    return
  }
  await doPublish()
}

async function doPublish() {
  if (saveState.value !== 'saved') await saveDraft()
  publishing.value = true
  try {
    const { data } = await http.post<ThemeResponse>('/theme/publish', { id: themeId.value, market: marketId.value })
    hasUnpublished.value = data.has_unpublished_changes
    markets.value = data.markets
    const switched = !isActive.value && !data.market
    isActive.value = data.live
    message.success(data.market ? t('已发布到「{0}」站点', [data.market.name])
      : switched ? t('已启用「{0}」主题', [themeName.value]) : t('已发布，买家现在可以看到新的店铺样式'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    publishing.value = false
  }
}

function discard() {
  dialog.warning({
    title: t('放弃未发布的修改？'),
    content: t('店铺装修会恢复到上次发布时的样子，此操作无法撤销。'),
    positiveText: t('放弃修改'),
    negativeText: t('取消'),
    onPositiveClick: async () => {
      const { data } = await http.post<ThemeResponse>('/theme/discard', { id: themeId.value, market: marketId.value })
      skipNext = true
      apply(data)
      resetHistory()
      selectedId.value = null
      reloadPreview()
      message.success(t('已恢复到已发布版本'))
    },
  })
}

// ── Undo / redo (a burst of typing counts as one step) ──
const history = ref<string[]>([])
const future = ref<string[]>([])
let lastSnap = ''
let burst: ReturnType<typeof setTimeout> | undefined
let restoring = false
function resetHistory() {
  history.value = []
  future.value = []
  lastSnap = JSON.stringify(config.value)
}
function record() {
  if (restoring) { restoring = false; lastSnap = JSON.stringify(config.value); return }
  if (!burst) {
    history.value.push(lastSnap)
    if (history.value.length > 60) history.value.shift()
    future.value = []
  }
  clearTimeout(burst)
  burst = setTimeout(() => { burst = undefined; lastSnap = JSON.stringify(config.value) }, 700)
}
function settle() {
  if (burst) { clearTimeout(burst); burst = undefined; lastSnap = JSON.stringify(config.value) }
}
function restore(snap: string) {
  restoring = true
  inlinePending = []   // the preview shows what was typed; the restored text renders again
  lastSnap = snap
  config.value = JSON.parse(snap)
  if (selectedId.value && !selectedRegion.value && !list.value.some((s) => s.id === selectedId.value)) selectedId.value = null
  if (selectedBlockId.value && !blockList.value?.some((b) => b.id === selectedBlockId.value)) selectedBlockId.value = null
}
function undo() {
  settle()
  const prev = history.value.pop()
  if (prev === undefined) return
  future.value.push(lastSnap)
  restore(prev)
}
function redo() {
  settle()
  const next = future.value.pop()
  if (next === undefined) return
  history.value.push(lastSnap)
  restore(next)
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape' && fullscreen.value) { fullscreen.value = false; return }
  const el = e.target as HTMLElement
  if (el.closest('input, textarea, [contenteditable="true"]')) return   // keep the browser's own undo while typing
  if (!(e.ctrlKey || e.metaKey) || e.altKey) return
  const k = e.key.toLowerCase()
  if (k === 'z' && !e.shiftKey) { e.preventDefault(); undo() }
  else if (k === 'y' || (k === 'z' && e.shiftKey)) { e.preventDefault(); redo() }
}

// ── Sections ──
function addSection(type: string) {
  addOpen.value = false
  if (!schema.value || !config.value || !canAdd(type) || followsMain.value) return
  const s = newSection(schema.value, type)
  s.blocks = defaultBlocks(schema.value.sections[type])
  if (s.blocks.length) expanded.value[s.id] = true
  // Insert after the selected section, or at the end
  const at = selected.value ? list.value.indexOf(selected.value) + 1 : list.value.length
  list.value.splice(at, 0, s)
  select(s.id)
}

/** Insert a section from the store library (K4): new ids, after the selected section */
function insertSaved(saved: SavedSection) {
  if (!schema.value || !config.value || followsMain.value) return
  const type = saved.section?.type ?? saved.type
  const def = schema.value.sections[type]
  if (!def || !def.on?.includes(placeKind.value)) { message.warning(t('当前页面不能使用这个模块')); return }
  if (!canAdd(type)) { message.warning(addReason(type) || t('已达到数量上限')); return }
  addOpen.value = false
  const s = sectionFromSaved(saved)
  if (s.blocks.length) expanded.value[s.id] = true
  const at = selected.value ? list.value.indexOf(selected.value) + 1 : list.value.length
  list.value.splice(at, 0, s)
  select(s.id)
  message.success(t('已插入「{0}」', [saved.name]))
}

/** 「收藏模块」: keep a copy of the section (settings and blocks) in the store library */
function saveToLibrary(s: Section) {
  if (s.type === fixedType.value || fixedTypes.value.has(s.type)) return
  const name = ref(schema.value?.sections[s.type]?.label ?? s.type)
  dialog.create({
    title: t('收藏模块'),
    content: () => h('div', { style: 'display: grid; gap: 8px' }, [
      h('p', { style: 'margin: 0; font-size: 13px; color: var(--ink-muted); line-height: 1.6' }, t('收藏后可以在「添加模块 › 已收藏」里插入到其他页面，文字、图片和子内容都会保留。')),
      h(NInput, { value: name.value, maxlength: 80, autofocus: true, placeholder: t('收藏名称'), 'onUpdate:value': (v: string) => { name.value = v } }),
    ]),
    positiveText: t('收藏'),
    negativeText: t('取消'),
    onPositiveClick: async () => {
      const v = name.value.trim()
      if (!v) return false
      try {
        await saveSection(v, themeKey.value, JSON.parse(JSON.stringify({ type: s.type, settings: s.settings, blocks: s.blocks ?? [] })))
        message.success(t('已收藏「{0}」', [v]))
      } catch (e) {
        message.error(errorMessage(e))
        return false
      }
    },
  })
}

function removeSection(id: string) {
  if (!config.value) return
  const i = list.value.findIndex((s) => s.id === id)
  if (list.value[i]?.type === fixedType.value) return
  const def = schema.value?.sections[list.value[i]!.type]
  dialog.warning({
    title: t('删除「{0}」模块？', [def?.label]),
    content: t('删除后可以在发布前通过「放弃修改」恢复。'),
    positiveText: t('删除'),
    negativeText: t('取消'),
    onPositiveClick: () => {
      list.value.splice(i, 1)
      selectedId.value = null
    },
  })
}

function duplicateSection(s: Section) {
  if (followsMain.value || s.type === fixedType.value) return
  if (!config.value || !canAdd(s.type)) {
    message.warning(t('这个模块已达到数量上限'))
    return
  }
  const copy: Section = { ...JSON.parse(JSON.stringify(s)), id: sectionId(s.type), blocks: cloneBlocks(s.blocks) }
  list.value.splice(list.value.indexOf(s) + 1, 0, copy)
  select(copy.id)
}

function select(id: string | null) {
  selectedId.value = id
  if (id) post({ type: 'lumee:select-section', id })
}

function moveSection(id: string, by: -1 | 1) {
  if (followsMain.value) return
  const i = list.value.findIndex((s) => s.id === id)
  const j = i + by
  if (i < 0 || j < 0 || j >= list.value.length) return
  const [moved] = list.value.splice(i, 1)
  list.value.splice(j, 0, moved!)
}

/** The preview's section toolbar: same actions as the list on the left (and undoable the same way) */
function onSectionAction(id: string, action: string) {
  const i = list.value.findIndex((s) => s.id === id)
  const s = list.value[i]
  if (!s || !sectionActions(s, i).includes(action)) return
  if (action === 'up') moveSection(id, -1)
  else if (action === 'down') moveSection(id, 1)
  else if (action === 'duplicate') duplicateSection(s)
  else if (action === 'hide') s.enabled = false
  else if (action === 'delete') removeSection(id)
}

// Fields of the selected section: content, then the "模块样式" and "高级" groups; visible_if hides fields
const sectionFields = computed(() => (selected.value && selectedDef.value ? groupFields(selectedDef.value.fields, selected.value.settings) : null))
const contentFields = computed(() => sectionFields.value?.content ?? [])
const styleFields = computed(() => sectionFields.value?.style ?? [])
const advancedFields = computed(() => sectionFields.value?.advanced ?? [])
const schemes = computed(() => schemeColors(config.value?.settings))

function sectionSummary(s: Section) {
  const h = s.settings.heading || s.settings.eyebrow
  if (typeof h === 'string' && h) return h
  const def = schema.value?.sections[s.type]
  const first = (s.blocks ?? []).find((b) => b.enabled)
  return first && def?.blocks?.[first.type]?.title_field ? blockTitle(def.blocks[first.type], first, 1) : ''
}

// Native drag-to-reorder
const dragIndex = ref<number | null>(null)
function onDragEnter(i: number) {
  const from = dragIndex.value
  if (from === null || from === i || !config.value || followsMain.value) return
  const blocks = list.value
  const [moved] = blocks.splice(from, 1)
  blocks.splice(i, 0, moved!)
  dragIndex.value = i
}

// ── Preview iframe messages ──
function onMessage(e: MessageEvent) {
  if (e.origin !== previewOrigin.value || !e.data || typeof e.data !== 'object') return
  if (!frameWindows(false).some((w) => w === e.source)) return   // only our preview frames
  if (e.data.type === 'lumee:section-clicked' && typeof e.data.id === 'string') {
    tab.value = 'sections'
    const id = e.data.id as string
    if (id === 'header' || id === 'footer') { if (regionShown(id)) selectedId.value = id }
    else if (list.value.some((s) => s.id === id)) selectedId.value = id
  }
  if (e.data.type === 'lumee:block-clicked' && typeof e.data.sectionId === 'string' && typeof e.data.blockId === 'string') {
    const sid = e.data.sectionId as string
    const known = sid === 'header' || sid === 'footer' ? regionShown(sid) : list.value.some((s) => s.id === sid)
    if (known) openBlock(sid, e.data.blockId)
  }
  if (e.data.type === 'lumee:section-refreshed') onSectionRefreshed(e.data)
  if (e.data.type === 'lumee:section-action' && typeof e.data.id === 'string' && typeof e.data.action === 'string') {
    onSectionAction(e.data.id, e.data.action)
  }
  if (e.data.type === 'lumee:inline-edit') onInlineEdit(e.data)
  if (e.data.type === 'lumee:preview-ready') onFrameReady(e.source)
}


onMounted(async () => {
  window.addEventListener('message', onMessage)
  window.addEventListener('keydown', onKey)
  await load()
  reloadPreview()
})
onBeforeUnmount(() => {
  window.removeEventListener('message', onMessage)
  window.removeEventListener('keydown', onKey)
  clearTimeout(frameTimer)
  clearTimeout(cssTimer)
  cancelRefresh()
  if (saveState.value === 'pending') saveDraft()
})
onBeforeRouteLeave(async () => {
  if (saveState.value === 'pending') await saveDraft()
  return true
})
</script>

<template>
  <div class="editor">
    <header class="bar">
      <div class="bar-left">
        <NButton quaternary size="small" :aria-label="t('返回主题库')" @click="router.push({ name: 'online-store' })">
          <template #icon><NIcon><ArrowBackOutline /></NIcon></template>
          {{ t('主题库') }}
        </NButton>
        <span class="divider" aria-hidden="true" />
        <span class="title">{{ themeName }}</span>
        <NTag v-if="isActive" size="tiny" :bordered="false" type="success">{{ t('使用中') }}</NTag>
        <NTag v-else size="tiny" :bordered="false" type="warning">{{ t('未发布') }}</NTag>
        <NSelect v-if="markets.length" :value="marketId ?? 0" :options="marketOptions" size="small" class="market-pick" :aria-label="t('装修哪个站点')" @update:value="switchMarket" />
        <span class="status" :class="saveState">
          <template v-if="saveState === 'saving'">{{ t('保存中…') }}</template>
          <template v-else-if="saveState === 'pending'">{{ t('有修改') }}</template>
          <template v-else-if="saveState === 'error'">{{ t('保存失败') }}</template>
          <template v-else-if="hasUnpublished">{{ t('草稿已保存 · 尚未发布') }}</template>
          <template v-else>{{ t('与线上一致') }}</template>
        </span>
      </div>
      <div class="bar-right">
        <div class="device" role="group" :aria-label="t('撤销和重做')">
          <NTooltip><template #trigger>
            <button type="button" :disabled="!history.length" :aria-label="t('撤销')" @click="undo"><NIcon size="17"><ArrowUndoOutline /></NIcon></button>
          </template>{{ t('撤销（Ctrl+Z）') }}</NTooltip>
          <NTooltip><template #trigger>
            <button type="button" :disabled="!future.length" :aria-label="t('重做')" @click="redo"><NIcon size="17"><ArrowRedoOutline /></NIcon></button>
          </template>{{ t('重做（Ctrl+Y）') }}</NTooltip>
        </div>
        <div class="device" role="group" :aria-label="t('预览尺寸')">
          <NTooltip><template #trigger>
            <button type="button" :class="{ on: device === 'desktop' }" :aria-label="t('电脑')" @click="device = 'desktop'"><NIcon size="18"><DesktopOutline /></NIcon></button>
          </template>{{ t('电脑') }}</NTooltip>
          <NTooltip><template #trigger>
            <button type="button" :class="{ on: device === 'tablet' }" :aria-label="t('平板')" @click="device = 'tablet'"><NIcon size="18"><TabletPortraitOutline /></NIcon></button>
          </template>{{ t('平板') }}</NTooltip>
          <NTooltip><template #trigger>
            <button type="button" :class="{ on: device === 'mobile' }" :aria-label="t('手机')" @click="device = 'mobile'"><NIcon size="18"><PhonePortraitOutline /></NIcon></button>
          </template>{{ t('手机') }}</NTooltip>
          <NTooltip><template #trigger>
            <button type="button" :class="{ on: fullscreen }" :aria-pressed="fullscreen" :aria-label="fullscreen ? t('退出全屏') : t('全屏预览')" @click="fullscreen = !fullscreen">
              <NIcon size="17"><ContractOutline v-if="fullscreen" /><ExpandOutline v-else /></NIcon>
            </button>
          </template>{{ fullscreen ? t('退出全屏（Esc）') : t('全屏预览') }}</NTooltip>
        </div>
        <NTooltip><template #trigger>
          <NButton quaternary size="small" :loading="generating" :aria-label="t('自动装修')" @click="generate"><template #icon><NIcon><SparklesOutline /></NIcon></template></NButton>
        </template>{{ t('自动装修') }}</NTooltip>
        <NTooltip><template #trigger>
          <NButton quaternary size="small" :loading="checking" :aria-label="t('装修检查')" @click="runCheck('check')"><template #icon><NIcon><CheckmarkDoneOutline /></NIcon></template></NButton>
        </template>{{ t('装修检查') }}</NTooltip>
        <NTooltip><template #trigger>
          <NButton quaternary size="small" :aria-label="t('活动排期')" @click="showSchedules = true"><template #icon><NIcon><CalendarOutline /></NIcon></template></NButton>
        </template>{{ t('活动排期') }}</NTooltip>
        <NTooltip><template #trigger>
          <NButton quaternary size="small" :aria-label="t('历史版本')" @click="showVersions = true"><template #icon><NIcon><TimeOutline /></NIcon></template></NButton>
        </template>{{ t('历史版本') }}</NTooltip>
        <NTooltip v-if="isActive && hasUnpublished && !experiment"><template #trigger>
          <NButton quaternary size="small" :loading="testing" :aria-label="t('A/B 测试这个草稿')" @click="startTest"><template #icon><NIcon><FlaskOutline /></NIcon></template></NButton>
        </template>{{ t('A/B 测试这个草稿') }}</NTooltip>
        <NButton v-if="hasUnpublished" quaternary size="small" @click="discard">{{ t('放弃修改') }}</NButton>
        <a :href="storefrontUrl" target="_blank" class="plain">
          <NButton secondary size="small">
            <template #icon><NIcon><OpenOutline /></NIcon></template>
            {{ t('查看店铺') }}
          </NButton>
        </a>
        <NButton type="primary" size="small" :loading="publishing" :disabled="!hasUnpublished && saveState === 'saved'" @click="publish">{{ market ? t('发布到 {0}', [market.name]) : isActive ? t('发布') : t('发布并启用') }}</NButton>
      </div>
    </header>

    <div v-if="loading" class="center"><NSpin /></div>

    <div v-else-if="schema && config" class="body" :class="{ full: fullscreen }">
      <aside v-show="!fullscreen" class="panel">
        <div class="place-pick">
          <span>{{ t('正在装修') }}</span>
          <NSelect :value="place" :options="placeOptions" size="small" :aria-label="t('装修哪个页面')" @update:value="switchPlace" />
          <TemplateVariantsMenu
            v-if="showVariantsMenu && variantBase" :base="variantBase" :variant="placeInfo?.variant ?? null"
            :count="variantCount(config, variantBase)" :current-label="placeInfo?.variant?.name ?? placeInfo?.label ?? ''" :busy="variantBusy"
            @create="(n) => newVariant(n, false)" @duplicate="(n) => newVariant(n, true)" @rename="renameCurrentVariant" @delete="deleteCurrentVariant"
          />
        </div>
        <div v-if="experiment" class="market-note">
          {{ t('「{0}」A/B 测试进行中：一半访客看到的是测试开始时的草稿。', [experiment.name]) }}
          <RouterLink :to="{ name: 'design-performance' }">{{ t('查看结果') }}</RouterLink>
        </div>
        <div v-if="proposalUrl" class="proposal-note">{{ t('预览中是 AI 方案（还没有保存）') }}</div>
        <div v-if="!market && place === 'home' && overriddenBy('sections.*').length" class="mk-note home-note">
          {{ t('{0} 有自己的首页，这里首页的改动不会影响这些站点', [overriddenBy('sections.*').join('、')]) }}
        </div>
        <div v-if="market" class="market-note">
          {{ t('正在装修「{0}」站点（{1}）。没改过的内容跟随主站点，改过的会标出「本市场」。', [market.name, market.locale]) }}
        </div>
        <!-- Editing one block (of a section or of the header / footer) -->
        <template v-if="selectedBlock && selectedBlockDef && blockFields">
          <div class="panel-head">
            <NButton text :aria-label="t('返回')" @click="closeBlock">
              <template #icon><NIcon><ArrowBackOutline /></NIcon></template>
            </NButton>
            <nav class="crumb" :aria-label="t('位置')">
              <button type="button" class="crumb-parent" @click="closeBlock">{{ parentLabel }}</button>
              <span aria-hidden="true">›</span>
              <span class="panel-title">{{ selectedBlockTitle }}</span>
            </nav>
            <NTooltip v-if="!followsMain"><template #trigger>
              <NButton text type="error" :disabled="!canRemoveSelectedBlock" :aria-label="t('删除')" @click="removeSelectedBlock">
                <template #icon><NIcon><TrashOutline /></NIcon></template>
              </NButton>
            </template>{{ canRemoveSelectedBlock ? t('删除') : canRemoveBlock(blockHost, blockList ?? [], selectedBlock).reason }}</NTooltip>
          </div>
          <div class="panel-body">
            <p class="block-type">{{ selectedBlockDef.label }}</p>
            <div v-for="[key, field] in blockFields.content" :key="selectedBlock.id + key" class="fwrap" :class="{ over: blockOver(key) }">
              <FieldInput v-model="selectedBlock.settings[key]" :field="field" :media-urls="mediaUrls" :media-items="mediaById" library :schemes="schemes" @media="onMedia" />
              <div v-if="blockOver(key)" class="over-bar">
                <span>{{ t('本市场') }}</span>
                <button type="button" @click="restoreBlockField(key)">{{ t('恢复主站点') }}</button>
              </div>
            </div>
            <NCollapse v-for="g in [{ name: 'style', title: t('模块样式'), rows: blockFields.style }, { name: 'advanced', title: t('高级'), rows: blockFields.advanced }].filter((x) => x.rows.length)" :key="g.name" class="style-group">
              <NCollapseItem :title="g.title" :name="g.name">
                <div v-for="[key, field] in g.rows" :key="selectedBlock.id + key" class="fwrap">
                  <FieldInput v-model="selectedBlock.settings[key]" :field="field" :media-urls="mediaUrls" :media-items="mediaById" library :schemes="schemes" @media="onMedia" />
                </div>
              </NCollapseItem>
            </NCollapse>
          </div>
        </template>

        <!-- Editing the header / footer: its settings group and its blocks -->
        <template v-else-if="selectedRegion && regionFields && config">
          <div class="panel-head">
            <NButton text :aria-label="t('返回')" @click="selectedId = null">
              <template #icon><NIcon><ArrowBackOutline /></NIcon></template>
            </NButton>
            <span class="panel-title">{{ regionLabel(selectedRegion) }}</span>
          </div>
          <div class="panel-body">
            <div v-for="[key, field] in [...regionFields.content, ...regionFields.style, ...regionFields.advanced]" :key="selectedRegion + key" class="fwrap" :class="{ over: settingOver(regionGroup(selectedRegion), key) }">
              <FieldInput v-model="config.settings[regionGroup(selectedRegion)]![key]" :field="field" :media-urls="mediaUrls" :media-items="mediaById" library :schemes="schemes" @media="onMedia" />
              <div v-if="settingOver(regionGroup(selectedRegion), key)" class="over-bar">
                <span>{{ t('本市场') }}</span>
                <button type="button" @click="restoreSetting(regionGroup(selectedRegion), key)">{{ t('恢复主站点') }}</button>
              </div>
              <div v-else-if="overriddenBy(`settings.${regionGroup(selectedRegion)}.${key}`).length" class="mk-note">
                {{ t('{0} 单独设置了这一项，这里的修改不会影响这些站点', [overriddenBy(`settings.${regionGroup(selectedRegion)}.${key}`).join('、')]) }}
              </div>
            </div>
            <template v-if="hasBlocks(schema.regions?.[selectedRegion])">
              <h4 class="sub-title">{{ selectedRegion === 'header' ? t('大图菜单和其他内容') : t('页脚栏目') }}</h4>
              <div v-if="regionOver(selectedRegion)" class="over-bar">
                <span>{{ t('本市场') }}</span>
                <button type="button" @click="restoreRegion(selectedRegion)">{{ t('恢复主站点') }}</button>
              </div>
              <div v-else-if="overriddenBy(`regions.${selectedRegion}`).length" class="mk-note">
                {{ t('{0} 单独设置了这一项，这里的修改不会影响这些站点', [overriddenBy(`regions.${selectedRegion}`).join('、')]) }}
              </div>
              <BlockTree :host="schema.regions![selectedRegion]!" :blocks="regionBlocks(selectedRegion)" :selected-id="selectedBlockId" @open="(b) => openBlock(selectedRegion!, b)" />
              <p class="hint">{{ selectedRegion === 'header' ? t('大图菜单按标题对应到「导航菜单」里的同名一级菜单。') : t('这些栏目显示在页脚菜单栏之后。') }}</p>
            </template>
          </div>
        </template>

        <!-- Editing one section -->
        <template v-else-if="selected && selectedDef">
          <div class="panel-head">
            <NButton text :aria-label="t('返回')" @click="selectedId = null">
              <template #icon><NIcon><ArrowBackOutline /></NIcon></template>
            </NButton>
            <span class="panel-title">{{ selectedDef.label }}</span>
            <NTooltip v-if="selected.type !== fixedType && !fixedTypes.has(selected.type)"><template #trigger>
              <NButton text :aria-label="t('收藏模块')" @click="saveToLibrary(selected)">
                <template #icon><NIcon><BookmarkOutline /></NIcon></template>
              </NButton>
            </template>{{ t('收藏模块') }}</NTooltip>
            <template v-if="!followsMain && selected.type !== fixedType">
              <NTooltip><template #trigger>
                <NButton text :aria-label="t('复制模块')" @click="duplicateSection(selected)">
                  <template #icon><NIcon><CopyOutline /></NIcon></template>
                </NButton>
              </template>{{ t('复制模块') }}</NTooltip>
              <NButton text type="error" :aria-label="t('删除模块')" @click="removeSection(selected.id)">
                <template #icon><NIcon><TrashOutline /></NIcon></template>
              </NButton>
            </template>
          </div>
          <div class="panel-body">
            <div v-for="[key, field] in contentFields" :key="selected.id + key" class="fwrap" :class="{ over: sectionOver(selected, key) }">
              <FieldInput v-model="selected.settings[key]" :field="field" :media-urls="mediaUrls" :media-items="mediaById" library :schemes="schemes" @media="onMedia" />
              <div v-if="sectionOver(selected, key)" class="over-bar">
                <span>{{ t('本市场') }}</span>
                <button type="button" @click="restoreSectionField(selected, key)">{{ t('恢复主站点') }}</button>
              </div>
              <div v-else-if="overriddenBy(`sections.${selected.id}.${key}`).length" class="mk-note">
                {{ t('{0} 单独设置了这一项，这里的修改不会影响这些站点', [overriddenBy(`sections.${selected.id}.${key}`).join('、')]) }}
              </div>
            </div>
            <template v-if="hasBlocks(selectedDef)">
              <h4 class="sub-title">{{ t('子内容') }}</h4>
              <div v-if="sectionBlocksOver(selected)" class="over-bar">
                <span>{{ t('本市场') }}</span>
                <button type="button" @click="restoreSectionBlocks(selected)">{{ t('恢复主站点') }}</button>
              </div>
              <div v-else-if="overriddenBy(`sections.${selected.id}.blocks`).length" class="mk-note">
                {{ t('{0} 单独设置了这一项，这里的修改不会影响这些站点', [overriddenBy(`sections.${selected.id}.blocks`).join('、')]) }}
              </div>
              <BlockTree :host="selectedDef" :blocks="selected.blocks" :locked="followsMain" :selected-id="selectedBlockId" @open="(b) => openBlock(selected!.id, b)" />
            </template>
            <NCollapse v-if="styleFields.length" class="style-group">
              <NCollapseItem :title="t('模块样式')" name="style">
                <div v-for="[key, field] in styleFields" :key="selected.id + key" class="fwrap" :class="{ over: sectionOver(selected, key) }">
                  <FieldInput v-model="selected.settings[key]" :field="field" :media-urls="mediaUrls" :media-items="mediaById" library :schemes="schemes" @media="onMedia" />
                  <div v-if="sectionOver(selected, key)" class="over-bar">
                    <span>{{ t('本市场') }}</span>
                    <button type="button" @click="restoreSectionField(selected, key)">{{ t('恢复主站点') }}</button>
                  </div>
                </div>
              </NCollapseItem>
            </NCollapse>
            <NCollapse v-if="advancedFields.length" class="style-group">
              <NCollapseItem :title="t('高级')" name="advanced">
                <div v-for="[key, field] in advancedFields" :key="selected.id + key" class="fwrap" :class="{ over: sectionOver(selected, key) }">
                  <FieldInput v-model="selected.settings[key]" :field="field" :media-urls="mediaUrls" :media-items="mediaById" library :schemes="schemes" @media="onMedia" />
                  <div v-if="sectionOver(selected, key)" class="over-bar">
                    <span>{{ t('本市场') }}</span>
                    <button type="button" @click="restoreSectionField(selected, key)">{{ t('恢复主站点') }}</button>
                  </div>
                </div>
              </NCollapseItem>
            </NCollapse>
          </div>
        </template>
        <NTabs v-else v-model:value="tab" type="line" justify-content="space-evenly" class="tabs">
          <NTabPane name="sections" :tab="place === 'home' ? t('首页模块') : t('页面模块')">
            <div class="panel-body">
              <NAlert v-if="followsMain && place === 'home'" type="info" :bordered="false" class="mode">
                {{ t('首页跟随主站点：可以改模块里的文字、图片和隐藏模块；要增删或调整顺序，请改成本市场自己的首页。') }}
                <NButton size="tiny" secondary type="primary" style="margin-top: 8px" @click="makeOwnHome">{{ t('改成本市场自己的首页') }}</NButton>
              </NAlert>
              <NAlert v-else-if="followsMain" type="info" :bordered="false" class="mode">
                {{ t('这个页面的模块跟随主站点：可以改模块里的文字、图片和隐藏模块；增删和排序请在主站点里调整。') }}
              </NAlert>
              <NAlert v-else-if="market && place === 'home'" type="success" :bordered="false" class="mode">
                {{ t('这是本市场自己的首页，主站点首页的改动不会影响这里。') }}
                <NButton size="tiny" quaternary style="margin-top: 8px" @click="followMainHome">{{ t('恢复跟随主站点') }}</NButton>
              </NAlert>
              <ul v-if="regionShown('header')" class="sections pinned">
                <li class="sec-item">
                  <div class="sec fixed" :class="{ on: selectedId === 'header' }">
                    <button type="button" class="sec-main" @click="selectRegion('header')">
                      <span class="sec-name">{{ regionLabel('header') }}<NTag size="tiny" :bordered="false" style="margin-inline-start: 6px">{{ t('固定') }}</NTag></span>
                    </button>
                    <button v-if="hasBlocks(schema.regions?.header)" type="button" class="icon-btn" :aria-expanded="!!expanded.header" :aria-label="expanded.header ? t('收起子内容') : t('展开子内容')" @click="expanded.header = !expanded.header">
                      <NIcon size="14"><ChevronDownOutline v-if="expanded.header" /><ChevronForwardOutline v-else /></NIcon>
                    </button>
                  </div>
                  <div v-if="expanded.header && hasBlocks(schema.regions?.header)" class="sub">
                    <BlockTree :host="schema.regions!.header!" :blocks="regionBlocks('header')" :selected-id="selectedId === 'header' ? selectedBlockId : null" @open="(b) => openBlock('header', b)" />
                  </div>
                </li>
              </ul>
              <ul class="sections">
                <li v-for="(s, i) in list" :key="s.id" class="sec-item" @dragenter.prevent="onDragEnter(i)" @dragover.prevent>
                  <div
                    class="sec"
                    :class="{ off: !s.enabled, dragging: dragIndex === i, fixed: followsMain, on: selectedId === s.id }"
                    :draggable="!followsMain"
                    @dragstart="dragIndex = i"
                    @dragend="dragIndex = null"
                  >
                    <NIcon v-if="!followsMain" class="grip" size="16"><ReorderTwoOutline /></NIcon>
                    <button type="button" class="sec-main" @click="select(s.id)">
                      <span class="sec-name">{{ schema.sections[s.type]?.label ?? s.type }}<NTag v-if="s.type === fixedType" size="tiny" :bordered="false" style="margin-inline-start: 6px">{{ t('固定') }}</NTag><NTag v-if="s.settings.visibility && s.settings.visibility !== 'all'" size="tiny" :bordered="false" type="info" style="margin-inline-start: 6px">{{ s.settings.visibility === 'mobile' ? t('仅手机') : t('仅电脑') }}</NTag></span>
                      <span v-if="sectionSummary(s)" class="sec-sub">{{ sectionSummary(s) }}</span>
                    </button>
                    <span v-if="!followsMain" class="mv">
                      <button type="button" class="icon-btn" :disabled="i === 0" :aria-label="t('上移')" :title="t('上移')" @click="moveSection(s.id, -1)">
                        <NIcon size="14"><ArrowUpOutline /></NIcon>
                      </button>
                      <button type="button" class="icon-btn" :disabled="i === list.length - 1" :aria-label="t('下移')" :title="t('下移')" @click="moveSection(s.id, 1)">
                        <NIcon size="14"><ArrowDownOutline /></NIcon>
                      </button>
                    </span>
                    <button v-if="s.type !== fixedType" type="button" class="icon-btn" :aria-label="s.enabled ? t('隐藏') : t('显示')" @click="s.enabled = !s.enabled">
                      <NIcon size="16"><EyeOutline v-if="s.enabled" /><EyeOffOutline v-else /></NIcon>
                    </button>
                    <button v-if="!followsMain && s.type !== fixedType" type="button" class="icon-btn" :aria-label="t('复制模块')" @click="duplicateSection(s)">
                      <NIcon size="15"><CopyOutline /></NIcon>
                    </button>
                    <button v-if="hasBlocks(schema.sections[s.type])" type="button" class="icon-btn" :aria-expanded="!!expanded[s.id]" :aria-label="expanded[s.id] ? t('收起子内容') : t('展开子内容')" @click="expanded[s.id] = !expanded[s.id]">
                      <NIcon size="14"><ChevronDownOutline v-if="expanded[s.id]" /><ChevronForwardOutline v-else /></NIcon>
                    </button>
                    <NIcon v-else class="chev" size="14"><ChevronForwardOutline /></NIcon>
                  </div>
                  <div v-if="expanded[s.id] && hasBlocks(schema.sections[s.type])" class="sub">
                    <div v-if="overriddenBy(`sections.${s.id}.blocks`).length" class="mk-note">
                      {{ t('{0} 单独设置了这一项，这里的修改不会影响这些站点', [overriddenBy(`sections.${s.id}.blocks`).join('、')]) }}
                    </div>
                    <div v-else-if="sectionBlocksOver(s)" class="over-bar">
                      <span>{{ t('本市场') }}</span>
                      <button type="button" @click="restoreSectionBlocks(s)">{{ t('恢复主站点') }}</button>
                    </div>
                    <BlockTree :host="schema.sections[s.type]!" :blocks="s.blocks" :locked="followsMain" :selected-id="selectedId === s.id ? selectedBlockId : null" @open="(b) => openBlock(s.id, b)" />
                  </div>
                </li>
              </ul>
              <ul v-if="regionShown('footer')" class="sections pinned">
                <li class="sec-item">
                  <div class="sec fixed" :class="{ on: selectedId === 'footer' }">
                    <button type="button" class="sec-main" @click="selectRegion('footer')">
                      <span class="sec-name">{{ regionLabel('footer') }}<NTag size="tiny" :bordered="false" style="margin-inline-start: 6px">{{ t('固定') }}</NTag></span>
                    </button>
                    <button v-if="hasBlocks(schema.regions?.footer)" type="button" class="icon-btn" :aria-expanded="!!expanded.footer" :aria-label="expanded.footer ? t('收起子内容') : t('展开子内容')" @click="expanded.footer = !expanded.footer">
                      <NIcon size="14"><ChevronDownOutline v-if="expanded.footer" /><ChevronForwardOutline v-else /></NIcon>
                    </button>
                  </div>
                  <div v-if="expanded.footer && hasBlocks(schema.regions?.footer)" class="sub">
                    <BlockTree :host="schema.regions!.footer!" :blocks="regionBlocks('footer')" :selected-id="selectedId === 'footer' ? selectedBlockId : null" @open="(b) => openBlock('footer', b)" />
                  </div>
                </li>
              </ul>
              <p v-if="!list.length" class="hint">{{ t('这个页面还没有模块，添加一个吧。') }}</p>

              <NButton v-if="!followsMain" dashed block @click="addOpen = true">
                <template #icon><NIcon><AddOutline /></NIcon></template>
                {{ t('添加模块') }}
              </NButton>
              <SectionPicker v-model:show="addOpen" :items="addOptions" :schema="schema" :place-kind="placeKind" :add-reason="addReason" @pick="addSection" @pick-saved="insertSaved" />
              <p class="hint">{{ followsMain ? t('在右侧预览中点击模块也可以直接编辑。') : t('拖动或用箭头调整顺序；在右侧预览中点击模块，或用模块上的工具条直接操作。') }}</p>
            </div>
          </NTabPane>

          <NTabPane name="ai" :tab="t('AI 助手')">
            <div class="panel-body">
              <AiDesignPanel
                :theme-id="themeId" :market-id="marketId" :place="place" :place-label="placeInfo?.label ?? ''"
                :markets="markets" :status="aiStatus" :initial="aiRequest"
                @preview="showProposal" @applied="aiApplied" @select="aiSelect" @switch-market="switchMarket" @status="(s) => (aiStatus = s)"
              />
            </div>
          </NTabPane>

          <NTabPane name="settings" :tab="t('主题设置')">
            <div class="panel-body">
              <StyleSwitcher :schema="schema" :config="config" @apply="applyKit" />
              <NCollapse :default-expanded-names="['colors']" accordion>
                <NCollapseItem v-for="[gkey, group] in settingsGroups" :key="gkey" :title="group.label" :name="gkey">
                  <div v-for="(field, key) in group.fields" v-show="fieldVisible(field, config.settings[gkey])" :key="gkey + key" class="fwrap" :class="{ over: settingOver(gkey, key) }">
                    <FieldInput v-model="config.settings[gkey]![key]" :field="field" :media-urls="mediaUrls" :media-items="mediaById" library :schemes="schemes" @media="onMedia" />
                    <div v-if="settingOver(gkey, key)" class="over-bar">
                      <span>{{ t('本市场') }}</span>
                      <button type="button" @click="restoreSetting(gkey, key)">{{ t('恢复主站点') }}</button>
                    </div>
                    <div v-else-if="overriddenBy(`settings.${gkey}.${key}`).length" class="mk-note">
                      {{ t('{0} 单独设置了这一项，这里的修改不会影响这些站点', [overriddenBy(`settings.${gkey}.${key}`).join('、')]) }}
                    </div>
                  </div>
                </NCollapseItem>
              </NCollapse>
            </div>
          </NTabPane>
        </NTabs>
      </aside>

      <section class="stage">
        <div class="frame-wrap" :class="device">
          <iframe
            v-for="f in frames"
            :key="f.key"
            :ref="(el) => setFrameEl(f.key, el)"
            :src="f.src"
            :title="t('店铺预览')"
            :class="{ pending: !f.ready }"
            :tabindex="f.ready ? undefined : -1"
            :aria-hidden="f.ready ? undefined : 'true'"
          />
          <div v-if="frameLoading && !frameError" class="frame-loading"><NSpin size="small" /></div>
          <div v-if="frameError" class="frame-error" role="alert">
            <div class="fe-card">
              <NIcon size="28" class="fe-icon"><AlertCircleOutline /></NIcon>
              <strong>{{ t('预览加载失败') }}</strong>
              <p>{{ t('预览 10 秒内没有加载出来。可能是网络问题，或者当前后台地址不在店铺允许嵌入的来源中（请让管理员把它加入 LUMEE_ADMIN_ORIGINS）。') }}</p>
              <div class="fe-actions">
                <NButton size="small" secondary @click="openPreviewTab">
                  <template #icon><NIcon><OpenOutline /></NIcon></template>
                  {{ t('在新标签页打开') }}
                </NButton>
                <NButton size="small" type="primary" @click="reloadPreview()">
                  <template #icon><NIcon><RefreshOutline /></NIcon></template>
                  {{ t('重试') }}
                </NButton>
              </div>
            </div>
          </div>
        </div>
      </section>
    </div>

    <NModal v-model:show="showCheck" preset="card" style="max-width: 560px"
      :title="checkMode === 'generated' ? t('已生成草稿') : checkMode === 'publish' ? t('发布前检查') : t('装修检查')">
      <ul v-if="notes.length" class="notes">
        <li v-for="(n, i) in notes" :key="i">{{ n }}</li>
      </ul>
      <p v-if="!issues.length" class="ok">✓ {{ t('没有发现问题') }}</p>
      <div v-for="(i, n) in issues" :key="n" class="issue" :class="i.level">
        <NTag size="tiny" :bordered="false" :type="levelType[i.level]">{{ levelLabel[i.level] }}</NTag>
        <span class="issue-msg">{{ i.message }}</span>
        <NButton v-if="i.block || i.place || i.code.startsWith('contrast') || i.code === 'untranslated'" size="tiny" quaternary @click="goTo(i)">{{ t('去修改') }}</NButton>
      </div>
      <template #footer>
        <div class="check-foot">
          <NButton v-if="checkMode === 'publish'" @click="showCheck = false">{{ t('返回修改') }}</NButton>
          <NButton v-if="checkMode === 'publish'" :type="issues.some((i) => i.level === 'error') ? 'error' : 'primary'" @click="confirmPublish">{{ t('仍然发布') }}</NButton>
          <NButton v-else type="primary" @click="showCheck = false">{{ t('知道了') }}</NButton>
        </div>
      </template>
    </NModal>

    <ThemeSchedulesDrawer v-model:show="showSchedules" :theme-id="themeId" :market-id="marketId" :market-name="market?.name ?? null" />

    <VersionsDrawer v-model:show="showVersions" :theme-id="themeId" :market-id="marketId" :market-name="market?.name ?? null"
      :before-action="saveIfNeeded" @restored="onVersionRestored" />
  </div>
</template>

<style scoped>
.editor { display: flex; flex-direction: column; height: calc(100vh - 60px); }
.bar {
  display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
  padding: 10px 20px; border-bottom: 1px solid var(--border); background: var(--surface);
}
.bar-left, .bar-right { display: flex; align-items: center; gap: 10px; }
.title { font-size: 15px; font-weight: 600; max-width: 240px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.divider { width: 1px; height: 20px; background: var(--border); }
.device button:disabled { opacity: .4; cursor: not-allowed; }
.status { font-size: 12px; color: var(--ink-muted); }
.status.saving, .status.pending { color: var(--warning); }
.status.error { color: var(--danger); }
.plain { text-decoration: none; }
.device { display: flex; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; }
.device button { border: none; background: var(--surface); padding: 5px 10px; cursor: pointer; color: var(--ink-muted); display: flex; }
.device button.on { background: var(--brand-100); color: var(--brand-700); }
.center { flex: 1; display: flex; align-items: center; justify-content: center; }
.body { flex: 1; display: grid; grid-template-columns: 320px 1fr; min-height: 0; }
.panel { border-right: 1px solid var(--border); background: var(--surface); display: flex; flex-direction: column; min-height: 0; }
.tabs { display: flex; flex-direction: column; height: 100%; }
.tabs :deep(.n-tabs-pane-wrapper) { flex: 1; overflow-y: auto; }
.panel-head { display: flex; align-items: center; gap: 10px; padding: 14px 16px; border-bottom: 1px solid var(--border); }
.panel-title { flex: 1; font-weight: 600; }
.panel-body { padding: 16px; overflow-y: auto; }
.sections { list-style: none; margin: 0 0 12px; padding: 0; display: grid; gap: 6px; }
.sec-item { display: grid; gap: 4px; }
.sec {
  display: flex; align-items: center; gap: 6px; padding: 8px 8px 8px 6px; border-radius: 10px;
  border: 1px solid var(--border); background: var(--surface); cursor: grab;
}
.sec:hover { border-color: var(--brand-300); background: var(--brand-50); }
.sec.on { border-color: var(--brand-500, #12A06B); }
.sections.pinned { margin-bottom: 6px; }
.sections.pinned + .sections { margin-bottom: 6px; }
.sections.pinned .sec { background: #F7FAF8; }
.sub { margin: 0 0 4px 18px; padding-inline-start: 8px; border-inline-start: 1px solid var(--border); }
.sub-title { margin: 6px 0 8px; padding-top: 12px; border-top: 1px solid var(--border); font-size: 13px; font-weight: 600; }
.crumb { flex: 1; min-width: 0; display: flex; align-items: center; gap: 6px; font-size: 13px; color: var(--ink-muted); }
.crumb .panel-title { flex: 0 1 auto; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--ink); }
.crumb-parent { border: none; background: none; padding: 0; cursor: pointer; font: inherit; color: var(--ink-muted); white-space: nowrap; }
.crumb-parent:hover { color: var(--brand-700); text-decoration: underline; }
.block-type { margin: 0 0 12px; font-size: 12px; color: var(--ink-muted); }
.sec.dragging { opacity: .4; }
.sec.off .sec-name, .sec.off .sec-sub { color: var(--ink-muted); text-decoration: line-through; }
.grip { color: var(--ink-muted); flex: none; }
.sec-main { flex: 1; min-width: 0; text-align: left; background: none; border: none; padding: 2px 4px; cursor: pointer; font: inherit; color: inherit; }
.sec-name { display: block; font-size: 14px; font-weight: 500; }
.sec-sub { display: block; font-size: 12px; color: var(--ink-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.icon-btn { border: none; background: none; padding: 4px; cursor: pointer; color: var(--ink-muted); display: flex; border-radius: 6px; }
.icon-btn:hover:not(:disabled) { background: var(--brand-100); color: var(--brand-700); }
.icon-btn:disabled { opacity: .35; cursor: default; }
.mv { display: none; }
.sec:hover .mv, .sec:focus-within .mv { display: flex; }
.style-group { margin-top: 4px; border-top: 1px solid var(--border); padding-top: 4px; }
.chev { color: var(--ink-muted); }
.hint { font-size: 12px; color: var(--ink-muted); margin: 10px 0 0; }
.market-pick { width: 190px; }
.proposal-note { padding: 8px 16px; font-size: 12.5px; background: #FFF7E6; color: #8A5A00; border-bottom: 1px solid var(--border); }
.notes { margin: 0 0 14px; padding-inline-start: 18px; font-size: 13px; color: var(--ink-muted); line-height: 1.7; }
.ok { color: var(--brand-700); font-size: 14px; margin: 0; }
.issue { display: flex; gap: 8px; align-items: flex-start; padding: 8px 0; border-bottom: 1px solid var(--border); font-size: 13px; line-height: 1.5; }
.issue-msg { flex: 1; }
.check-foot { display: flex; justify-content: flex-end; gap: 8px; }
.place-pick { display: flex; align-items: center; gap: 8px; padding: 10px 16px; border-bottom: 1px solid var(--border); font-size: 12.5px; color: var(--ink-muted); white-space: nowrap; }
.mk-note.home-note { margin: 0; border-radius: 0; padding: 8px 16px; }
.mk-note { margin: -4px 0 10px; padding: 6px 10px; border-radius: 6px; background: #fffbeb; color: #92400e; font-size: 12px; line-height: 1.5; }
.market-note { padding: 10px 16px; font-size: 12.5px; line-height: 1.5; background: var(--brand-50); color: var(--brand-700); border-bottom: 1px solid var(--border); }
.mode { margin-bottom: 12px; font-size: 12.5px; }
.mode :deep(.n-alert-body__content) { display: grid; justify-items: start; }
.sec.fixed { cursor: default; }
.fwrap { position: relative; }
.fwrap.over { border-left: 2px solid var(--brand-500, #12A06B); padding-left: 10px; margin-left: -12px; }
.over-bar { display: flex; align-items: center; gap: 8px; margin: -6px 0 12px; font-size: 12px; color: var(--brand-700); }
.over-bar button { border: none; background: none; padding: 0; color: var(--ink-muted); text-decoration: underline; cursor: pointer; font: inherit; }
.stage { background: #E9EFEC; padding: 20px; overflow: auto; display: flex; justify-content: center; min-height: 0; }
.frame-wrap { position: relative; width: 100%; height: 100%; background: #fff; border-radius: 10px; overflow: hidden; box-shadow: 0 8px 30px rgba(28, 38, 33, .12); transition: width .25s ease; }
.frame-wrap.mobile { width: 390px; max-width: 100%; }
.frame-wrap.tablet { width: 820px; max-width: 100%; }
/* Frames stack: the one loading sits under the one on screen until it's ready */
.frame-wrap iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; display: block; background: #fff; z-index: 1; }
.frame-wrap iframe.pending { z-index: 0; pointer-events: none; }
.frame-error { position: absolute; inset: 0; z-index: 3; display: flex; align-items: center; justify-content: center; padding: 24px; background: rgba(255, 255, 255, .92); }
.fe-card { max-width: 380px; display: grid; justify-items: center; gap: 8px; text-align: center; padding: 24px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); box-shadow: 0 8px 30px rgba(28, 38, 33, .08); }
.fe-card strong { font-size: 15px; }
.fe-card p { margin: 0; font-size: 12.5px; line-height: 1.6; color: var(--ink-muted); }
.fe-icon { color: var(--ink-muted); }
.fe-actions { display: flex; gap: 8px; margin-top: 6px; }
.body.full { grid-template-columns: 1fr; }
.frame-loading { position: absolute; z-index: 2; top: 12px; right: 12px; background: rgba(255,255,255,.9); border-radius: 999px; padding: 6px; display: flex; }
@media (max-width: 900px) {
  .body { grid-template-columns: 1fr; grid-template-rows: auto 1fr; }
  .panel { max-height: 45vh; border-right: none; border-bottom: 1px solid var(--border); }
}
</style>
