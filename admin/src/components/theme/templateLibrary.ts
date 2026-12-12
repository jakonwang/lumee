/**
 * Template library (行业模板库): what a card can be filtered and sorted by, the "features" of a design
 * (the notable blocks on its home page), favourites kept in this browser, and the compare list.
 * Pure functions, unit-tested (tests/templateLibrary.test.ts).
 */
import { t } from '@/i18n'

/** What the functions here need of a preset (the template library's Preset has more) */
export interface LibraryPreset {
  key: string
  name: string
  industry: string
  description: string
  theme: string
  layout: string
  /** The block types of the home page, in order */
  blocks: string[]
  is_new?: boolean
}

/** A notable block → the feature it gives a design. Several blocks can mean one feature. */
const FEATURE_OF: Record<string, string> = {
  slideshow: 'slideshow', editorial_slideshow: 'slideshow',
  flash_sale: 'countdown',
  promo_grid: 'promo',
  gift_guide: 'gift_guide',
  featured_product: 'single_product',
  product_tabs: 'tabs',
  comparison_table: 'comparison',
  before_after: 'before_after',
  timeline: 'timeline',
  ugc_wall: 'ugc',
  testimonials: 'reviews',
  stats_band: 'stats',
  certifications_bar: 'certifications',
  faq: 'faq',
  blog_posts: 'blog',
  hotspots: 'hotspots',
  materials: 'materials',
  marquee: 'marquee',
}

/** Features in the order they are listed (filters, detail panel, compare table) */
export const FEATURES: string[] = [
  'slideshow', 'tabs', 'single_product', 'promo', 'countdown', 'gift_guide', 'comparison', 'before_after', 'timeline',
  'reviews', 'ugc', 'stats', 'certifications', 'faq', 'blog', 'hotspots', 'materials', 'marquee',
]

export function featureLabel(key: string): string {
  const labels: Record<string, string> = {
    slideshow: t('轮播大图'), tabs: t('商品分栏'), single_product: t('单品聚焦'), promo: t('促销图格'), countdown: t('限时抢购倒计时'),
    gift_guide: t('礼物指南'), comparison: t('对比表格'), before_after: t('前后对比'), timeline: t('时间线 / 流程'),
    reviews: t('顾客好评'), ugc: t('买家秀'), stats: t('数字背书'), certifications: t('认证标志'), faq: t('常见问题'),
    blog: t('博客文章'), hotspots: t('场景图热点'), materials: t('材质说明'), marquee: t('滚动公告'),
  }
  return labels[key] ?? key
}

/** The features of a design, in FEATURES order */
export function featuresOf(p: Pick<LibraryPreset, 'blocks'>): string[] {
  const has = new Set(p.blocks.map((b) => FEATURE_OF[b]).filter(Boolean))
  return FEATURES.filter((f) => has.has(f))
}

/** What every template sets up besides the home page (the same for all of them) */
export function includedPages(): string[] {
  return [t('首页'), t('商品页'), t('分类页'), t('购物车和侧边购物袋'), t('搜索'), t('博客'), t('顾客账户'), t('关于、联系、常见问题和政策页（使用时可选）')]
}

export type SortKey = 'recommended' | 'newest' | 'name'

export interface LibraryFilter {
  /** 'all', 'recommended', 'favorites' or an industry key */
  industry: string
  /** '' or a layout key (aurora, fresh, …) */
  theme: string
  /** Every one of these features must be present */
  features: string[]
  query: string
}

export function filterPresets<T extends LibraryPreset>(
  presets: T[], f: LibraryFilter, ctx: { recommended: string[]; favorites: string[]; industries: Record<string, string> },
): T[] {
  const q = f.query.trim().toLowerCase()
  return presets.filter((p) => {
    if (f.industry === 'recommended' ? !ctx.recommended.includes(p.key)
      : f.industry === 'favorites' ? !ctx.favorites.includes(p.key)
        : f.industry !== 'all' && p.industry !== f.industry) return false
    if (f.theme && p.theme !== f.theme) return false
    if (f.features.length) {
      const own = featuresOf(p)
      if (!f.features.every((x) => own.includes(x))) return false
    }
    return !q || `${p.name} ${p.description} ${ctx.industries[p.industry] ?? ''} ${p.layout} ${featuresOf(p).map(featureLabel).join(' ')}`.toLowerCase().includes(q)
  })
}

/**
 * recommended: the ones that suit the store first (in their order), then the library's order.
 * newest: the "new" ones first (most recent first), then the library's order. name: by name.
 */
export function sortPresets<T extends LibraryPreset>(presets: T[], sort: SortKey, ctx: { recommended: string[]; newest: string[] }): T[] {
  if (sort === 'name') return [...presets].sort((a, b) => a.name.localeCompare(b.name, 'zh'))
  const first = sort === 'newest' ? ctx.newest : ctx.recommended
  const rank = (p: T) => { const i = first.indexOf(p.key); return i < 0 ? first.length : i }
  return presets.map((p, i) => ({ p, i })).sort((a, b) => rank(a.p) - rank(b.p) || a.i - b.i).map((x) => x.p)
}

/** The layouts the presets use, with how many use each: [{ key, label, count }] in first-seen order */
export function layoutOptions(presets: LibraryPreset[]): { key: string; label: string; count: number }[] {
  const out: { key: string; label: string; count: number }[] = []
  for (const p of presets) {
    const o = out.find((x) => x.key === p.theme)
    if (o) o.count++
    else out.push({ key: p.theme, label: p.layout, count: 1 })
  }
  return out
}

// ── Favourites (kept in this browser, per store) and the compare list ──

export const MAX_COMPARE = 3

const favKey = (storeId: number | string | null | undefined) => `lumee_template_favs_${storeId ?? 0}`

export function loadFavorites(storeId: number | string | null | undefined, storage: Pick<Storage, 'getItem'> = localStorage): string[] {
  try {
    const v = JSON.parse(storage.getItem(favKey(storeId)) ?? '[]')
    return Array.isArray(v) ? v.filter((x): x is string => typeof x === 'string').slice(0, 200) : []
  } catch {
    return []
  }
}

export function saveFavorites(storeId: number | string | null | undefined, keys: string[], storage: Pick<Storage, 'setItem'> = localStorage): void {
  try {
    storage.setItem(favKey(storeId), JSON.stringify(keys))
  } catch { /* private mode / full storage: favourites last for this visit only */ }
}

/** Add or remove a key; for the compare list `max` keeps it short (a key over the limit is not added) */
export function toggleKey(list: string[], key: string, max = Infinity): string[] {
  if (list.includes(key)) return list.filter((k) => k !== key)
  return list.length >= max ? list : [...list, key]
}
