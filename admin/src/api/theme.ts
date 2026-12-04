import { http } from './http'
import { t } from '@/i18n'

export type FieldType = 'text' | 'textarea' | 'url' | 'color' | 'select' | 'range' | 'checkbox' | 'image' | 'collection' | 'line' | 'product' | 'datetime'

export interface Field {
  type: FieldType
  label: string
  default?: unknown
  options?: Record<string, string>
  min?: number
  max?: number
  step?: number
  unit?: string
  /** "style": shown in the block's "模块样式" group (color scheme, spacing, width) */
  group?: string
  /** "scheme": a color scheme picker (swatches from settings.schemes) */
  ui?: string
  /** Shown only when other fields of the same block / settings group have one of these values */
  visible_if?: Record<string, unknown[]>
}

export interface SectionDef {
  label: string
  max_per_page?: number
  /** Where the block may go: home, page (campaign pages), product, collection, cart */
  on: string[]
  fields: Record<string, Field>
}

export interface StyleKit { name: string; description: string; settings: Record<string, string | string[]> }

export interface ThemeSchema {
  name: string
  description: string
  settings: Record<string, { label: string; fields: Record<string, Field> }>
  sections: Record<string, SectionDef>
  max_sections: number
  /** Page templates; "fixed" = the block that's always on the page (product info, product grid, the bag) */
  templates: Record<string, { label: string; fixed?: string; default: string[] }>
  kits?: Record<string, StyleKit>
}

export interface Section {
  id: string
  type: string
  enabled: boolean
  settings: Record<string, unknown>
}

export interface ThemeConfig {
  settings: Record<string, Record<string, unknown>>
  /** Home page */
  sections: Section[]
  /** Product / collection / cart page blocks */
  templates: Record<string, Section[]>
  /** Campaign landing pages, by page id */
  pages: Record<string, Section[]>
}

/** Something that can be designed: the home page, a page template or a landing page ("page:12") */
export interface ThemePlace { key: string; place: string; label: string; preview_url: string }

export interface ThemeInfo {
  key: string
  name: string
  description: string
  swatches: string[]
}

export interface ThemeResponse {
  id: number
  name: string
  live: boolean
  theme: string
  active_theme: string
  themes: ThemeInfo[]
  schema: ThemeSchema
  config: ThemeConfig
  media: { id: number; url: string }[]
  has_unpublished_changes: boolean
  published_at: string | null
  preview_url: string
  storefront_url: string
  /** Markets and whether each has its own design on this theme */
  markets: { id: number; name: string; currency: string; locale: string; enabled: boolean; customized: boolean; has_unpublished_changes: boolean }[]
  /** The market being edited (null = the main site) */
  market: { id: number; name: string; locale: string; own_sections: boolean } | null
  /** In a market: the main site's config, to show and restore what the market changed */
  base: ThemeConfig | null
  places: ThemePlace[]
  /** AI design: Claude key set up, requests used this month, allowance, image service connected */
  ai: { ready: boolean; used: number; quota: number; images: boolean }
  /** A design A/B test running on this site (B = the draft as it was when the test started) */
  experiment: { id: number; name: string; started_at: string } | null
  /** Main site: field key ("settings.colors.primary", "sections.{id}.{field}", "sections.*") => country sites that set it themselves */
  market_overrides: Record<string, string[]>
}

/** One version's numbers in a design A/B test */
export interface DesignArm { sessions: number; carts: number; orders: number; revenue: number; cart_rate: number; conversion: number; revenue_per_session: number }
export interface DesignStats { a: DesignArm; b: DesignArm; p_value: number | null; p_cart: number | null; uplift: number | null; leader: 'a' | 'b' | null; ready: boolean; min: number
  /** Revenue per visit difference (p), visits per version this difference needs, days running, what to do */
  p_revenue: number | null; needed: number | null; days: number; advice: 'decide' | 'wait' | 'no_difference' }

/** A site's visit numbers for a period (装修效果) */
export interface SiteMetrics {
  sessions: number; mobile_share: number; bounce: number; home_bounce: number | null; product_view: number; cart: number; checkout: number
  conversion: number; revenue_per_session: number; orders: number; revenue: number
  mobile: { sessions: number; bounce: number; conversion: number }; desktop: { sessions: number; bounce: number; conversion: number }
}
export interface DesignPerformance {
  days: number
  currency: string
  /** The live theme (editor links) */
  theme_id: number
  sites: { market: { id: number; name: string; currency: string } | null; now: SiteMetrics; before: SiteMetrics; changes: { id: number; source: string; note: string | null; created_at: string }[] }[]
  experiments: { id: number; name: string; status: 'running' | 'finished' | 'stopped'; winner: 'a' | 'b' | null; note: string | null; started_at: string; ended_at: string | null; market_id: number | null; market: string | null; stats: DesignStats }[]
  insights: { id: number; market_id: number | null; market: string | null; week: string; updated_at: string
    findings: { level: 'info' | 'warning' | 'error'; code: string; message: string }[]; suggestions: { title: string; detail: string }[] }[]
  ai: { ready: boolean; used: number; quota: number; images: boolean }
}

export interface ThemeVersion { id: number; source: string; note: string | null; by: string | null; created_at: string }

/** One theme in the store's theme library */
export interface LibraryTheme {
  id: number
  name: string
  theme: string
  template: string
  source: 'template' | 'copy' | 'import' | 'shopify' | 'market'
  live: boolean
  swatches: string[]
  sections: number
  has_unpublished_changes: boolean
  updated_at: string
  published_at: string | null
  preview_url: string
}

export interface ImportReport {
  sections: { from: string; to: string | null }[]
  settings: string[]
  images?: number
  notes: string[]
}

export function newSection(schema: ThemeSchema, type: string): Section {
  const def = schema.sections[type]!
  const settings: Record<string, unknown> = {}
  for (const [k, f] of Object.entries(def.fields)) settings[k] = f.default ?? null
  return { id: `${type}-${Math.random().toString(36).slice(2, 8)}`, type, enabled: true, settings }
}

/** Does the field's visible_if condition hold for these values (the same block's settings or settings group)? */
export function fieldVisible(field: Pick<Field, 'visible_if'>, values: Record<string, unknown> | undefined): boolean {
  const cond = field.visible_if
  if (!cond || typeof cond !== 'object') return true
  return Object.entries(cond).every(([key, allowed]) => {
    const list = Array.isArray(allowed) ? allowed : [allowed]
    const v = values?.[key]
    return list.some((a) => a === v || String(a ?? '') === String(v ?? ''))
  })
}

/** A color scheme's colors, for the swatches of a ui: 'scheme' field (key = the option value: default, s1…s4) */
export interface SchemeColors { background: string; text: string; button?: string; button_text?: string }
/** Swatches for every scheme option: "default" = the page colors, sN = settings.schemes (contract C5) */
export function schemeColors(settings: ThemeConfig['settings'] | undefined): Record<string, SchemeColors> {
  const c = (settings?.colors ?? {}) as Record<string, string>
  const s = (settings?.schemes ?? {}) as Record<string, string>
  const out: Record<string, SchemeColors> = { default: { background: c.background ?? '#FFFFFF', text: c.text ?? '#1F2933', button: c.primary } }
  for (const n of [1, 2, 3, 4]) {
    if (s[`s${n}_background`]) out[`s${n}`] = { background: s[`s${n}_background`]!, text: s[`s${n}_text`] ?? c.text ?? '#1F2933', button: s[`s${n}_button`], button_text: s[`s${n}_button_text`] }
  }
  return out
}

/** Live preview: the CSS the sent colors / fonts / style settings produce (nothing is saved) */
export interface PreviewCss { css: string; variables: string; style: string; fonts_url: string }
export async function previewCss(id: number, settings: ThemeConfig['settings'], market?: number | null): Promise<PreviewCss> {
  return (await http.post<PreviewCss>('/theme/preview-css', { id, settings, market: market ?? undefined })).data
}
/** Settings groups whose changes only restyle the page (applied live in the preview without reloading it) */
export const LIVE_SETTING_GROUPS = ['colors', 'typography', 'style', 'schemes']

// ── "添加模块" panel: categories, written here by block type (unknown types go to "页面") ──
export const SECTION_CATEGORIES: { key: string; label: string }[] = [
  { key: 'hero', label: t('首屏大图') },
  { key: 'products', label: t('商品') },
  { key: 'collections', label: t('分类') },
  { key: 'story', label: t('品牌故事') },
  { key: 'trust', label: t('信任背书') },
  { key: 'promo', label: t('促销') },
  { key: 'media', label: t('媒体') },
  { key: 'page', label: t('页面') },
]
const CATEGORY_OF: Record<string, string> = {
  hero: 'hero', slideshow: 'hero', line_hero: 'hero', promo_grid: 'hero',
  featured_products: 'products', product_tabs: 'products', market_bestsellers: 'products', recently_viewed: 'products',
  related_products: 'products', frequently_bought: 'products', line_showcase: 'products',
  collection_list: 'collections', category_circles: 'collections', collection_banner: 'collections', gift_guide: 'collections',
  image_text: 'story', rich_text: 'story', brand_story: 'story', materials: 'story',
  features: 'trust', testimonials: 'trust', trust_bar: 'trust', stats_band: 'trust', certifications_bar: 'trust', press_logos: 'trust', product_reviews: 'trust',
  flash_sale: 'promo', coupon_bar: 'promo', marquee: 'promo', newsletter: 'promo', cart_upsell: 'promo',
  video: 'media', hotspots: 'media', ugc_wall: 'media',
  faq: 'page', store_locator: 'page', product_specs: 'page', product_qa: 'page', shipping_eta: 'page',
}
export function sectionCategory(type: string): string {
  return CATEGORY_OF[type] ?? 'page'
}

/** One block in the "添加模块" panel; disabled ones say why (over the limit, not for this page) */
export interface PickerItem { key: string; label: string; hint: string; disabled: boolean; reason: string }

/** Filter by category ("all" = every one) and by a search over name, hint and type key (case-insensitive, every word must match) */
export function filterSections<T extends Pick<PickerItem, 'key' | 'label' | 'hint'>>(items: T[], query: string, category: string): T[] {
  const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean)
  return items.filter((i) => {
    if (category !== 'all' && sectionCategory(i.key) !== category) return false
    const text = `${i.label} ${i.hint} ${i.key}`.toLowerCase()
    return words.every((w) => text.includes(w))
  })
}
