import { http } from './http'

export type LineKind = 'brand' | 'line' | 'series'

export interface ProductLineSummary {
  id: number
  parent_id: number | null
  kind: LineKind
  title: string
  handle: string
  tagline: string | null
  published: boolean
  position: number
  accent: string | null
  products_count: number
  active_count: number
  hero_url: string | null
  logo_url: string | null
  url: string
}

export interface LineHighlight { title: string; text: string }

export interface ProductLineDetail extends ProductLineSummary {
  story: string | null
  hero_image_id: number | null
  logo_id: number | null
  highlights: LineHighlight[]
  seo: { title: string | null; description: string | null }
  products: { id: number; title: string; status: string; featured_image: string | null; price: string; inventory: number }[]
}

// Small shared cache: the product editor, product list, menus and theme editor need the list
let cache: Promise<ProductLineSummary[]> | null = null

export function listProductLines(force = false): Promise<ProductLineSummary[]> {
  if (!cache || force) {
    cache = http.get('/product-lines-list').then((r) => r.data.data).catch((e) => { cache = null; throw e })
  }
  return cache
}

export function invalidateProductLines() {
  cache = null
}

/** Select options as a tree: series indented under their brand / line. */
export function lineOptions(lines: ProductLineSummary[]): { value: number; label: string }[] {
  const top = lines.filter((l) => !l.parent_id || !lines.some((p) => p.id === l.parent_id))
  return top.flatMap((l) => [
    { value: l.id, label: l.title },
    ...lines.filter((c) => c.parent_id === l.id).map((c) => ({ value: c.id, label: `${l.title} › ${c.title}` })),
  ])
}

export async function assignProductLine(lineId: number, productIds: number[], remove = false): Promise<{ changed: number }> {
  const { data } = await http.post(`/product-lines/${lineId}/products`, { product_ids: productIds, remove })
  invalidateProductLines()
  return data.data
}
