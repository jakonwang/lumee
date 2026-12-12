import { http } from './http'
import { t } from '@/i18n'
import { fieldDefault } from '@/components/theme/blocks'

export type FieldType = 'text' | 'textarea' | 'url' | 'color' | 'select' | 'range' | 'checkbox' | 'image' | 'collection' | 'line' | 'product' | 'datetime'
  /** Sanitized HTML (rich text toolbar / raw HTML), sanitized CSS; header / paragraph = display only (no value) */
  | 'richtext' | 'html' | 'css' | 'header' | 'paragraph'

/** Field types that only show text in the editor and never hold a value */
export const DISPLAY_FIELD_TYPES: FieldType[] = ['header', 'paragraph']

export interface Field {
  type: FieldType
  label: string
  default?: unknown
  /** The value for sections / blocks created from now on (saved configs keep `default` for missing values) — K2 */
  new_default?: unknown
  options?: Record<string, string>
  min?: number
  max?: number
  step?: number
  unit?: string
  /** "style": shown in the block's "模块样式" group (color scheme, spacing, width); "advanced": the collapsed "高级" group (custom CSS) */
  group?: string
  /** "scheme": a color scheme picker (swatches from settings.schemes) */
  ui?: string
  /** Shown only when other fields of the same block / settings group have one of these values */
  visible_if?: Record<string, unknown[]>
}

/** A kind of block (repeatable item) inside a section or a header / footer region (contract C1) */
export interface BlockDef {
  label: string
  /** At most this many of this type in one section */
  limit?: number
  /** Always present (can't be deleted or hidden) */
  required?: boolean
  /** The field whose value names the block in the editor tree */
  title_field?: string
  fields: Record<string, Field>
}

export interface SectionDef {
  label: string
  max_per_page?: number
  /** Where the block may go: home, page (campaign pages), product, collection, cart */
  on: string[]
  fields: Record<string, Field>
  /** Block types this section holds (none = no blocks) */
  blocks?: Record<string, BlockDef>
  min_blocks?: number
  /** Default 12 */
  max_blocks?: number
  /** The blocks a new section starts with (settings partial; the rest are field defaults) */
  default_blocks?: { type: string; settings?: Record<string, unknown> }[]
}

/** Header / footer: a settings group plus their own blocks (mega menus, extra footer columns) — contract C3 */
export type RegionName = 'header' | 'footer'
export interface RegionDef {
  label: string
  /** The settings group edited with the region (settings.header / settings.footer) */
  settings_group: string
  max_blocks: number
  blocks: Record<string, BlockDef>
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
  /** The theme's own looks (Maison: champagne, noir, sterling), shown before the kits */
  styles?: Record<string, StyleKit>
  regions?: Partial<Record<RegionName, RegionDef>>
}

export interface Block {
  id: string
  type: string
  enabled: boolean
  settings: Record<string, unknown>
}

export interface Section {
  id: string
  type: string
  enabled: boolean
  settings: Record<string, unknown>
  /** Always present after the server sanitizes (empty for section types without blocks) */
  blocks: Block[]
}

export interface ThemeConfig {
  settings: Record<string, Record<string, unknown>>
  /** Home page */
  sections: Section[]
  /** Product / collection / cart page blocks */
  templates: Record<string, Section[]>
  /** Campaign landing pages, by page id */
  pages: Record<string, Section[]>
  /** Header / footer blocks */
  regions: Record<RegionName, { blocks: Block[] }>
  /** Names of the alternate templates ("product.gift" => "Gift box"); their sections are in templates — K3 */
  template_names?: Record<string, string>
}

/** Something that can be designed: the home page, a page template or a landing page ("page:12") */
export interface ThemePlace {
  key: string
  place: string
  label: string
  preview_url: string
  /** An alternate product / collection template ("product.gift"); null for the other places */
  variant?: { base: 'product' | 'collection'; suffix: string; name: string } | null
}

/** A miniature of a theme's home page, drawn as SVG in the library (contract K6) */
export interface WireframeScheme { background: string; text: string; button: string }
export interface Wireframe {
  page_width: '1200' | '1440' | 'full'
  radius: number
  colors: { background: string; text: string; primary: string; accent: string }
  schemes: { s1: WireframeScheme; s2: WireframeScheme; s3: WireframeScheme; s4: WireframeScheme }
  heading_font: string
  heading_case: 'none' | 'uppercase'
  header: { layout: string; announcement: boolean }
  sections: { type: string; scheme: 'default' | 's1' | 's2' | 's3' | 's4'; variant: string | null; blocks: number; width: 'contained' | 'full' }[]
}

/** A section kept in the store's library, to insert on any page (contract K4) */
export interface SavedSection {
  id: number
  name: string
  type: string
  theme: string
  section: { type: string; settings: Record<string, unknown>; blocks: Block[] }
  created_at: string
}

export interface TemplateVariantInfo { suffix: string; name: string; published: boolean; count: number }
/** The live theme's alternate templates, and how many products / collections use each (contract K3) */
export interface TemplateVariantsResponse { data: { product: TemplateVariantInfo[]; collection: TemplateVariantInfo[] } }

export async function fetchTemplateVariants(): Promise<TemplateVariantsResponse['data']> {
  return (await http.get<TemplateVariantsResponse>('/theme/template-variants')).data.data
}
export async function listSavedSections(): Promise<SavedSection[]> {
  return (await http.get<{ data: SavedSection[] }>('/theme/saved-sections')).data.data
}
export async function saveSection(name: string, theme: string, section: SavedSection['section']): Promise<SavedSection> {
  return (await http.post<{ data: SavedSection }>('/theme/saved-sections', { name, theme, section })).data.data
}
export async function renameSavedSection(id: number, name: string): Promise<SavedSection> {
  return (await http.patch<{ data: SavedSection }>(`/theme/saved-sections/${id}`, { name })).data.data
}
export async function deleteSavedSection(id: number): Promise<void> {
  await http.delete(`/theme/saved-sections/${id}`)
}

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
  media: MediaItem[]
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

/** A saved version: published ones (one per publish) and draft checkpoints (source checkpoint = manual, autosave = automatic) */
export interface ThemeVersion { id: number; source: string; kind?: 'published' | 'draft'; note: string | null; by: string | null; created_at: string }
export type VersionKind = 'published' | 'draft'

/** An uploaded theme picture: alt text and focal point (0–100 %; mobile null = same as desktop) */
export interface MediaItem {
  id: number
  url: string
  width?: number | null
  height?: number | null
  alt?: string | null
  focal_x?: number
  focal_y?: number
  focal_mobile_x?: number | null
  focal_mobile_y?: number | null
  created_at?: string
}
/** A product photo that can be copied into the theme's pictures */
export interface ProductImageItem { product_image_id: number; url: string; width: number | null; height: number | null; alt: string | null; product_title: string }
export type MediaSource = 'uploads' | 'products'
export interface MediaPage<T> { data: T[]; meta: { current_page: number; last_page: number } }
export type MediaPatch = Partial<Pick<MediaItem, 'alt' | 'focal_x' | 'focal_y' | 'focal_mobile_x' | 'focal_mobile_y'>>

export async function listMedia(source: 'uploads', q: string, page: number): Promise<MediaPage<MediaItem>>
export async function listMedia(source: 'products', q: string, page: number): Promise<MediaPage<ProductImageItem>>
export async function listMedia(source: MediaSource, q: string, page: number): Promise<MediaPage<MediaItem | ProductImageItem>> {
  return (await http.get('/theme/media', { params: { source, q: q || undefined, page } })).data
}
export async function importProductImage(productImageId: number): Promise<MediaItem> {
  return (await http.post<{ data: MediaItem }>('/theme/media/import', { product_image_id: productImageId })).data.data
}
export async function updateMedia(id: number, patch: MediaPatch): Promise<MediaItem> {
  return (await http.patch<{ data: MediaItem }>(`/theme/media/${id}`, patch)).data.data
}
export async function uploadMedia(file: File): Promise<MediaItem> {
  const body = new FormData()
  body.append('file', file)
  return (await http.post<{ data: MediaItem }>('/uploads/media', body)).data.data
}

/** Link search for url fields */
export type LinkKind = 'static' | 'product' | 'collection' | 'line' | 'page' | 'blog' | 'landing'
export interface LinkItem { kind: LinkKind; title: string; url: string }
export async function searchLinks(q: string): Promise<LinkItem[]> {
  return (await http.get<{ data: LinkItem[] }>('/theme/links', { params: { q: q || undefined } })).data.data
}

export async function listVersions(themeId: number, marketId: number | null, kind: VersionKind = 'published'): Promise<ThemeVersion[]> {
  return (await http.get<{ data: ThemeVersion[] }>('/theme/versions', { params: { id: themeId, market: marketId ?? undefined, kind } })).data.data
}
export async function createCheckpoint(themeId: number, marketId: number | null, note: string): Promise<ThemeVersion> {
  return (await http.post<{ data: ThemeVersion }>('/theme/checkpoints', { id: themeId, market: marketId ?? undefined, note: note.trim() || undefined })).data.data
}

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
  /** A miniature of the home page (null when the server can't draw one) */
  wireframe?: Wireframe | null
}

export interface ImportReport {
  sections: { from: string; to: string | null }[]
  settings: string[]
  images?: number
  notes: string[]
}

/** Default values of the fields that hold one (header / paragraph are display only) */
export function fieldDefaults(fields: Record<string, Field>): Record<string, unknown> {
  const settings: Record<string, unknown> = {}
  for (const [k, f] of Object.entries(fields)) {
    if (DISPLAY_FIELD_TYPES.includes(f.type)) continue
    settings[k] = fieldDefault(f)
  }
  return settings
}

export function newSection(schema: ThemeSchema, type: string): Section {
  const def = schema.sections[type]!
  return { id: `${type}-${Math.random().toString(36).slice(2, 8)}`, type, enabled: true, settings: fieldDefaults(def.fields), blocks: [] }
}

/** Fields of a section / block in the editor's three groups (content, "模块样式", "高级"), visible_if applied */
export function groupFields(fields: Record<string, Field>, values: Record<string, unknown> | undefined) {
  const out = { content: [] as [string, Field][], style: [] as [string, Field][], advanced: [] as [string, Field][] }
  for (const [k, f] of Object.entries(fields ?? {})) {
    if (!fieldVisible(f, values)) continue
    if (f.group === 'style') out.style.push([k, f])
    else if (f.group === 'advanced') out.advanced.push([k, f])
    else out.content.push([k, f])
  }
  return out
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
export interface PreviewCss { css: string; variables: string; style: string; fonts_url: string; custom_css?: string }
export async function previewCss(id: number, settings: ThemeConfig['settings'], market?: number | null): Promise<PreviewCss> {
  return (await http.post<PreviewCss>('/theme/preview-css', { id, settings, market: market ?? undefined })).data
}
/** Settings groups whose changes only restyle the page (applied live in the preview without reloading it) */
export const LIVE_SETTING_GROUPS = ['colors', 'typography', 'style', 'schemes', 'custom']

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
  featured_products: 'products', featured_product: 'products', product_tabs: 'products', market_bestsellers: 'products', recently_viewed: 'products',
  related_products: 'products', frequently_bought: 'products', line_showcase: 'products',
  collection_list: 'collections', category_circles: 'collections', collection_banner: 'collections', gift_guide: 'collections',
  image_text: 'story', rich_text: 'story', brand_story: 'story', materials: 'story', timeline: 'story', team: 'story', blog_posts: 'story',
  features: 'trust', testimonials: 'trust', trust_bar: 'trust', stats_band: 'trust', certifications_bar: 'trust', press_logos: 'trust', product_reviews: 'trust', comparison_table: 'trust',
  flash_sale: 'promo', coupon_bar: 'promo', marquee: 'promo', newsletter: 'promo', cart_upsell: 'promo',
  video: 'media', hotspots: 'media', ugc_wall: 'media', before_after: 'media',
  faq: 'page', custom_html: 'page', store_locator: 'page', product_specs: 'page', product_qa: 'page', shipping_eta: 'page',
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

// ── Rich text: the client-side clean-up of the C2 allowlist (the server sanitizes again and is the authority) ──
const RICH_TAGS = new Set(['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'a', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote'])
const DROP_WITH_CONTENT = new Set(['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'select', 'textarea', 'template', 'noscript', 'link', 'meta', 'title', 'head'])

/** Is this href allowed in rich text: relative "/…", "#…", http(s), mailto:, tel: */
export function safeHref(href: string): boolean {
  const v = href.trim()
  if (/^\/(?!\/)/.test(v) || v.startsWith('#')) return true
  return /^(https?:\/\/|mailto:|tel:)/i.test(v)
}

/** Keep only the rich text allowlist: unknown tags are unwrapped, dangerous ones dropped with their content, attributes removed */
export function cleanRichText(html: string): string {
  if (!html) return ''
  const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html')
  const walk = (parent: Node) => {
    for (const node of Array.from(parent.childNodes)) {
      if (node.nodeType === 8) { node.parentNode?.removeChild(node); continue }   // comments
      if (node.nodeType !== 1) continue
      const el = node as Element
      const tag = el.tagName.toLowerCase()
      if (DROP_WITH_CONTENT.has(tag)) { el.remove(); continue }
      walk(el)
      if (!RICH_TAGS.has(tag)) {
        // div / span / font…: keep the text, drop the wrapper (a div becomes a paragraph break)
        const frag = doc.createDocumentFragment()
        while (el.firstChild) frag.appendChild(el.firstChild)
        if (tag === 'div' && frag.childNodes.length) {
          const p = doc.createElement('p')
          p.appendChild(frag)
          el.replaceWith(p)
        } else el.replaceWith(frag)
        continue
      }
      const href = el.getAttribute('href')
      const target = el.getAttribute('target')
      for (const a of Array.from(el.attributes)) el.removeAttribute(a.name)
      if (tag === 'a') {
        if (href && safeHref(href)) el.setAttribute('href', href.trim())
        if (target === '_blank') { el.setAttribute('target', '_blank'); el.setAttribute('rel', 'noopener noreferrer') }
      }
    }
  }
  walk(doc.body)
  // Nested <p> from unwrapped divs: flatten
  doc.body.querySelectorAll('p p').forEach((p) => p.replaceWith(...Array.from(p.childNodes)))
  return doc.body.innerHTML.replace(/<p><\/p>/g, '').trim()
}

/** Plain text of rich text (block titles, summaries) */
export function stripHtml(html: string): string {
  return String(html ?? '').replace(/<br\s*\/?>/gi, ' ').replace(/<\/(p|li|h[1-6]|blockquote|div)>/gi, ' ').replace(/<[^>]*>/g, '')
    .replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'")
    .replace(/\s+/g, ' ').trim()
}
