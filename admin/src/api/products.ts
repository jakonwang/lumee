export interface ProductImage {
  id: number
  url: string
  alt: string | null
  width?: number | null
  height?: number | null
  /** image, or a YouTube / Vimeo video (url = its poster) */
  media_type?: 'image' | 'video'
  video_url?: string | null
}

export interface ProductOption {
  name: string
  values: string[]
}

export interface Variant {
  id?: number
  title?: string
  options: Record<string, string>
  price: string | number
  compare_at_price: string | number | null
  /** What one costs the store (purchase price); used for profit and margin checks */
  cost?: string | number | null
  sku: string | null
  /** EAN / UPC scanned at the POS till */
  barcode?: string | null
  inventory: number
  weight: number
  image_id: number | null
}

export interface ProductFile {
  id: number
  filename: string
  size: number
  /** true: a spec sheet / manual anyone can download from the product page; false: paid digital delivery */
  public?: boolean
  label?: string | null
  created_at: string
}

export type AttributeType = 'text' | 'number' | 'bool' | 'select'

/** One spec of the attribute library (规格参数库) */
export interface ProductAttribute {
  id: number
  product_line_id: number | null
  name: string
  group: string | null
  unit: string | null
  type: AttributeType
  options: string[]
  filterable: boolean
  comparable: boolean
  position: number
  products_count?: number
}

export interface ProductDetail {
  id: number
  title: string
  handle: string
  description: string | null
  status: 'active' | 'draft' | 'archived'
  product_type: string | null
  vendor: string | null
  tags: string[]
  taxable: boolean
  is_gift_card?: boolean
  b2b_only?: boolean
  size_chart?: string | null
  supplier_id?: number | null
  product_line_id?: number | null
  subscription?: { enabled: boolean; discount: number; intervals: string[]; only: boolean }
  preorder?: { enabled: boolean; ships_at: string | null; note: string | null; limit: number | null }
  digital?: boolean
  files?: ProductFile[]
  /** Structured data (规格参数 · 认证): the line's spec template with this product's values */
  specs?: (ProductAttribute & { value: string | null })[]
  highlights?: string[]
  materials?: string | null
  care?: string | null
  certifications?: string[]
  seo: { title: string | null; description: string | null }
  featured_image: string | null
  images: ProductImage[]
  collection_ids: number[]
  options: ProductOption[]
  variants: Variant[]
  stock_alerts?: number
  /** The theme's alternate product template ("gift" = templates["product.gift"]); null = the default template */
  template_suffix?: string | null
}

/** Stable key for a combination of option values, used to keep edits when options change. */
export function comboKey(options: ProductOption[], values: Record<string, string>): string {
  return options.map((o) => values[o.name] ?? '').join('\u001f').toLowerCase()
}

/** Cartesian product of all option values, in option order. */
export function combinations(options: ProductOption[]): Record<string, string>[] {
  return options.reduce<Record<string, string>[]>(
    (acc, opt) => acc.flatMap((combo) => opt.values.map((v) => ({ ...combo, [opt.name]: v }))),
    [{}],
  )
}
