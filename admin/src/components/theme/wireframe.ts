/**
 * Theme wireframes (contract K6): a miniature of a theme's home page from the server's Wireframe summary,
 * laid out as plain shapes for an inline SVG. Pure, unit-tested. The shapes use the theme's own colours —
 * they preview content, not admin chrome.
 */
import type { Wireframe, WireframeScheme } from '@/api/theme'

export interface WireShape { kind: 'rect' | 'text' | 'img' | 'line'; x: number; y: number; w: number; h: number; fill: string; r?: number }
export interface WireLayout { shapes: WireShape[]; height: number; width: number }

const HEX = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i
function rgb(hex: string): [number, number, number] {
  let h = HEX.test(hex) ? hex.slice(1) : '888888'
  if (h.length === 3) h = h.split('').map((c) => c + c).join('')
  return [parseInt(h.slice(0, 2), 16), parseInt(h.slice(2, 4), 16), parseInt(h.slice(4, 6), 16)]
}
/** a mixed with b: amount 0 = a, 1 = b */
export function mix(a: string, b: string, amount: number): string {
  const x = rgb(a)
  const y = rgb(b)
  return '#' + x.map((c, i) => Math.round(c + (y[i]! - c) * amount).toString(16).padStart(2, '0')).join('')
}
const color = (v: unknown, fallback: string) => (typeof v === 'string' && HEX.test(v) ? v : fallback)

interface Paint { bg: string; text: string; muted: string; button: string; img: string; img2: string; soft: string }
interface Ctx { x0: number; cw: number; width: number; r: number; upper: boolean; accent: string; primary: string }
type Section = Wireframe['sections'][number]
type Recipe = (s: Section, p: Paint, c: Ctx, y: number, out: WireShape[]) => number

function paintFor(w: Wireframe, scheme: string): Paint {
  const c = w.colors ?? ({} as Wireframe['colors'])
  const base: WireframeScheme = { background: color(c.background, '#FFFFFF'), text: color(c.text, '#222222'), button: color(c.primary, '#222222') }
  const s = scheme !== 'default' ? (w.schemes as Record<string, WireframeScheme> | undefined)?.[scheme] : undefined
  const bg = color(s?.background, base.background)
  const text = color(s?.text, base.text)
  const accent = color(c.accent, color(c.primary, '#999999'))
  return {
    bg, text, button: color(s?.button, base.button),
    muted: mix(text, bg, 0.6),
    img: mix(accent, bg, 0.45),
    img2: mix(accent, text, 0.25),
    soft: mix(text, bg, 0.9),
  }
}

// ── Building blocks ──
const rect = (out: WireShape[], kind: WireShape['kind'], x: number, y: number, w: number, h: number, fill: string, r = 0) => {
  out.push({ kind, x: round(x), y: round(y), w: round(Math.max(0, w)), h: round(Math.max(0, h)), fill, ...(r ? { r: round(r) } : {}) })
}
const round = (n: number) => Math.round(n * 10) / 10
/** A heading (bar), centred or from x */
function heading(out: WireShape[], p: Paint, c: Ctx, x: number, y: number, w: number, h = 5) {
  const hh = c.upper ? h * 0.8 : h
  rect(out, 'text', x, y, c.upper ? w * 1.12 : w, hh, p.text, 1)
  return hh
}
function lines(out: WireShape[], p: Paint, x: number, y: number, widths: number[], gap = 5) {
  widths.forEach((w, i) => rect(out, 'line', x, y + i * gap, w, 2.2, p.muted, 1))
  return widths.length * gap
}
function button(out: WireShape[], p: Paint, c: Ctx, x: number, y: number, w = 22, h = 7) {
  rect(out, 'rect', x, y, w, h, p.button, Math.min(c.r, h / 2))
}
function centredHeading(out: WireShape[], p: Paint, c: Ctx, y: number, w = 60) {
  return heading(out, p, c, c.x0 + (c.cw - w) / 2, y, w)
}

// ── Recipes by section type ──
const hero: Recipe = (s, p, c, y, out) => {
  const v = s.variant ?? ''
  const h = s.type === 'editorial_hero' ? 112 : 92
  const split = /split|image_left|image_right/.test(v) || (s.type === 'editorial_hero' && v !== 'overlap')
  if (s.type === 'editorial_hero' && v === 'overlap') {
    rect(out, 'img', c.x0 + c.cw * 0.32, y + 8, c.cw * 0.68, h - 16, p.img, c.r)
    rect(out, 'line', c.x0, y + 16, 16, 1.6, p.muted)
    heading(out, p, c, c.x0, y + 26, c.cw * 0.6, 9)
    heading(out, p, c, c.x0, y + 38, c.cw * 0.45, 9)
    lines(out, p, c.x0, y + 54, [56, 44])
    button(out, p, c, c.x0, y + 70)
    return h
  }
  if (split) {
    const imageLeft = /left/.test(v)
    const iw = c.cw * (s.type === 'editorial_hero' ? 0.56 : 0.5)
    const ix = imageLeft ? c.x0 : c.x0 + c.cw - iw
    const tx = imageLeft ? c.x0 + iw + 10 : c.x0
    const tw = c.cw - iw - 10
    rect(out, 'img', ix, y + 6, iw, h - 12, p.img, c.r)
    if (s.type === 'editorial_hero') rect(out, 'img', imageLeft ? ix + iw - 26 : ix - 8, y + h - 44, 34, 40, p.img2, c.r)
    rect(out, 'line', tx, y + h * 0.28, 18, 1.6, p.muted)
    heading(out, p, c, tx, y + h * 0.28 + 6, tw * 0.9, s.type === 'editorial_hero' ? 8 : 6)
    heading(out, p, c, tx, y + h * 0.28 + 17, tw * 0.6, s.type === 'editorial_hero' ? 8 : 6)
    lines(out, p, tx, y + h * 0.28 + 30, [tw * 0.8, tw * 0.6])
    button(out, p, c, tx, y + h * 0.28 + 44)
    return h
  }
  rect(out, 'img', 0, y, c.width, h, p.img)
  const mid = c.width / 2
  heading(out, p, c, mid - 40, y + h / 2 - 12, 80, 7)
  lines(out, p, mid - 28, y + h / 2, [56])
  button(out, p, c, mid - 12, y + h / 2 + 8, 24)
  return h
}

const slideshow: Recipe = (s, p, c, y, out) => {
  const h = s.type === 'editorial_slideshow' ? (s.variant === 'full' ? 128 : 112) : 96
  rect(out, 'img', 0, y, c.width, h, p.img)
  heading(out, p, c, c.x0 + 6, y + h - 34, 70, 7)
  lines(out, p, c.x0 + 6, y + h - 22, [48])
  if (s.type === 'editorial_slideshow') {
    const n = Math.max(1, Math.min(8, s.blocks || 3))
    const bw = (c.cw - 12 - (n - 1) * 3) / n
    for (let i = 0; i < n; i++) rect(out, 'line', c.x0 + 6 + i * (bw + 3), y + h - 8, bw, 1.6, i === 0 ? p.bg : mix(p.bg, p.img, 0.6))
  } else {
    for (let i = 0; i < Math.max(1, Math.min(6, s.blocks || 3)); i++) rect(out, 'rect', c.width / 2 - 10 + i * 7, y + h - 8, 4, 4, i === 0 ? p.bg : p.muted, 2)
  }
  return h
}

const products: Recipe = (s, p, c, y, out) => {
  centredHeading(out, p, c, y + 8)
  const carousel = s.variant === 'carousel' || s.variant === 'slider'
  const n = 4
  const gap = 6
  const cw = carousel ? (c.cw - gap * 3.5) / 4.4 : (c.cw - gap * (n - 1)) / n
  const count = carousel ? 5 : n
  for (let i = 0; i < count; i++) {
    const x = c.x0 + i * (cw + gap)
    rect(out, 'img', x, y + 20, cw, cw * 1.25, p.img, c.r)
    rect(out, 'line', x, y + 24 + cw * 1.25, cw * 0.8, 2.2, p.muted, 1)
    rect(out, 'line', x, y + 29 + cw * 1.25, cw * 0.4, 2.2, p.text, 1)
  }
  return 38 + cw * 1.25
}

const collections: Recipe = (s, p, c, y, out) => {
  centredHeading(out, p, c, y + 8, 50)
  const v = s.variant ?? 'below'
  const top = y + 20
  if (v === 'mosaic') {
    const half = (c.cw - 6) / 2
    rect(out, 'img', c.x0, top, half, 70, p.img, c.r)
    rect(out, 'img', c.x0 + half + 6, top, half, 32, p.img2, c.r)
    rect(out, 'img', c.x0 + half + 6, top + 38, half, 32, p.img, c.r)
    heading(out, p, c, c.x0 + 6, top + 58, 30, 4)
    return 98
  }
  if (v === 'rail') {
    for (let i = 0; i < 6; i++) {
      const x = c.x0 + i * 40
      rect(out, 'img', x, top, 32, 32, p.img, 16)
      rect(out, 'line', x + 4, top + 36, 24, 2.2, p.muted, 1)
    }
    return 64
  }
  const n = Math.max(2, Math.min(4, s.blocks || 3))
  const gap = 6
  const tw = (c.cw - gap * (n - 1)) / n
  const th = tw * 1.2
  for (let i = 0; i < n; i++) {
    const x = c.x0 + i * (tw + gap)
    rect(out, 'img', x, top, tw, th, i % 2 ? p.img2 : p.img, c.r)
    if (v === 'overlay') rect(out, 'text', x + tw * 0.2, top + th - 12, tw * 0.6, 4, p.bg, 1)
    else rect(out, 'text', x + tw * 0.2, top + th + 4, tw * 0.6, 3.5, p.text, 1)
  }
  return th + (v === 'overlay' ? 28 : 34)
}

const imageBand: Recipe = (s, p, c, y, out) => {
  heading(out, p, c, c.x0, y + 8, 56)
  const h = s.variant === 'xl' ? 70 : s.variant === 'm' ? 44 : 56
  const tw = h * 0.72
  for (let i = 0; i < 7; i++) {
    const x = c.x0 + i * (tw + 5)
    if (x > c.width) break
    rect(out, 'img', x, y + 20, tw, h, i % 2 ? p.img2 : p.img, c.r)
  }
  return 28 + h
}

const collage: Recipe = (s, p, c, y, out) => {
  rect(out, 'line', c.x0, y + 10, 16, 1.6, p.muted)
  heading(out, p, c, c.x0, y + 16, 60, 6)
  const top = y + 30
  const v = s.variant ?? 'staggered'
  const tiles: [number, number, number, number][] = v === 'offset_left'
    ? [[0, 0, 0.55, 90], [0.6, 10, 0.4, 44], [0.6, 60, 0.32, 36]]
    : v === 'offset_right'
      ? [[0.45, 0, 0.55, 90], [0, 10, 0.4, 44], [0.08, 60, 0.32, 36]]
      : [[0, 14, 0.3, 64], [0.35, 0, 0.3, 46], [0.7, 26, 0.3, 64], [0.35, 52, 0.3, 40]]
  const n = Math.max(2, Math.min(tiles.length, s.blocks || tiles.length))
  tiles.slice(0, n).forEach(([fx, dy, fw, h], i) => rect(out, 'img', c.x0 + fx * c.cw, top + dy, fw * c.cw, h, i % 2 ? p.img2 : p.img, c.r))
  return 30 + 98
}

const promo: Recipe = (_s, p, c, y, out) => {
  const big = c.cw * 0.6
  rect(out, 'img', c.x0, y + 8, big, 76, p.img, c.r)
  rect(out, 'img', c.x0 + big + 6, y + 8, c.cw - big - 6, 35, p.img2, c.r)
  rect(out, 'img', c.x0 + big + 6, y + 49, c.cw - big - 6, 35, p.img, c.r)
  heading(out, p, c, c.x0 + 8, y + 66, 40, 5)
  return 92
}

const tiles: Recipe = (s, p, c, y, out) => {
  centredHeading(out, p, c, y + 8, 48)
  const n = Math.max(2, Math.min(4, s.blocks || 4))
  const gap = 6
  const tw = (c.cw - gap * (n - 1)) / n
  for (let i = 0; i < n; i++) {
    const x = c.x0 + i * (tw + gap)
    rect(out, 'img', x, y + 20, tw, tw, p.img, c.r)
    rect(out, 'text', x + tw * 0.15, y + 24 + tw, tw * 0.7, 3.5, p.text, 1)
  }
  return 34 + tw
}

const icons: Recipe = (s, p, c, y, out) => {
  const n = Math.max(2, Math.min(4, s.blocks || 3))
  const cw = c.cw / n
  for (let i = 0; i < n; i++) {
    const cx = c.x0 + cw * i + cw / 2
    rect(out, 'rect', cx - 5, y + 10, 10, 10, p.button, 5)
    rect(out, 'text', cx - 16, y + 25, 32, 3.5, p.text, 1)
    lines(out, p, cx - 20, y + 32, [40, 32])
  }
  return 48
}

const materials: Recipe = (_s, p, c, y, out) => {
  heading(out, p, c, c.x0, y + 10, 54, 6)
  lines(out, p, c.x0, y + 22, [c.cw * 0.4, c.cw * 0.34])
  for (let i = 0; i < 3; i++) {
    const x = c.x0 + c.cw * 0.5 + i * (c.cw * 0.17)
    rect(out, 'rect', x, y + 10, 10, 10, p.button, 5)
    rect(out, 'line', x - 4, y + 24, 18, 2.2, p.muted, 1)
  }
  return 42
}

const testimonials: Recipe = (_s, p, c, y, out) => {
  const mid = c.x0 + c.cw / 2
  for (let i = 0; i < 5; i++) rect(out, 'rect', mid - 14 + i * 6, y + 10, 4, 4, p.button, 2)
  heading(out, p, c, mid - 50, y + 20, 100, 4.5)
  heading(out, p, c, mid - 36, y + 28, 72, 4.5)
  rect(out, 'line', mid - 12, y + 40, 24, 2.2, p.muted, 1)
  return 52
}

const newsletter: Recipe = (_s, p, c, y, out) => {
  const mid = c.x0 + c.cw / 2
  centredHeading(out, p, c, y + 10, 64)
  lines(out, p, mid - 40, y + 20, [80])
  rect(out, 'rect', mid - 46, y + 28, 64, 10, p.soft, Math.min(c.r, 5))
  button(out, p, c, mid + 20, y + 28, 26, 10)
  return 48
}

const richText: Recipe = (_s, p, c, y, out) => {
  const mid = c.x0 + c.cw / 2
  centredHeading(out, p, c, y + 10, 70)
  lines(out, p, mid - 50, y + 22, [100, 88, 60].map((w) => w), 5)
  return 44
}

const imageText: Recipe = (s, p, c, y, out) => {
  const left = !/right/.test(s.variant ?? '')
  const iw = c.cw * 0.48
  const ix = left ? c.x0 : c.x0 + c.cw - iw
  const tx = left ? c.x0 + iw + 10 : c.x0
  rect(out, 'img', ix, y + 8, iw, 64, p.img, c.r)
  heading(out, p, c, tx, y + 24, (c.cw - iw) * 0.7, 5)
  lines(out, p, tx, y + 34, [(c.cw - iw) * 0.8, (c.cw - iw) * 0.7, (c.cw - iw) * 0.5])
  button(out, p, c, tx, y + 52)
  return 80
}

const faq: Recipe = (s, p, c, y, out) => {
  centredHeading(out, p, c, y + 8, 50)
  const n = Math.max(2, Math.min(5, s.blocks || 4))
  for (let i = 0; i < n; i++) {
    rect(out, 'line', c.x0 + c.cw * 0.12, y + 22 + i * 10, c.cw * 0.76, 0.8, p.soft)
    rect(out, 'line', c.x0 + c.cw * 0.12, y + 25 + i * 10, c.cw * 0.4, 2.2, p.text, 1)
  }
  return 28 + n * 10
}

const generic: Recipe = (_s, p, c, y, out) => {
  heading(out, p, c, c.x0, y + 10, 60, 5)
  lines(out, p, c.x0, y + 21, [c.cw * 0.7, c.cw * 0.6, c.cw * 0.45])
  return 42
}

const RECIPES: Record<string, Recipe> = {
  hero, line_hero: hero, editorial_hero: hero, collection_banner: hero,
  slideshow, editorial_slideshow: slideshow,
  featured_products: products, product_tabs: products, market_bestsellers: products, recently_viewed: products, flash_sale: products,
  collection_list: collections, category_circles: (s, p, c, y, out) => collections({ ...s, variant: 'rail' }, p, c, y, out),
  image_band: imageBand, ugc_wall: imageBand,
  offset_collage: collage,
  promo_grid: promo,
  gift_guide: tiles, line_showcase: tiles,
  materials,
  features: icons, trust_bar: icons, stats_band: icons,
  testimonials, product_reviews: testimonials, press_logos: testimonials,
  newsletter,
  rich_text: richText,
  image_text: imageText, brand_story: imageText, before_after: imageText,
  faq, comparison_table: faq, timeline: faq,
  team: tiles, blog_posts: products,
}

export function hasRecipe(type: string): boolean {
  return type in RECIPES
}

/** Lay out the wireframe at `width` units wide (the SVG viewBox is 0 0 width height) */
export function layoutWireframe(w: Wireframe, width = 240): WireLayout {
  const out: WireShape[] = []
  const page = paintFor(w, 'default')
  const pad = w.page_width === 'full' ? width * 0.035 : w.page_width === '1440' ? width * 0.06 : width * 0.1
  const r = Math.max(0, Math.min(20, Number(w.radius) || 0)) / 3
  const base = { width, r, upper: w.heading_case === 'uppercase', accent: color(w.colors?.accent, page.img), primary: color(w.colors?.primary, page.button) }
  let y = 0

  // Announcement strip and header
  if (w.header?.announcement) {
    rect(out, 'rect', 0, y, width, 7, page.button)
    rect(out, 'line', width / 2 - 22, y + 2.6, 44, 1.8, page.bg, 1)
    y += 7
  }
  const hh = 18
  rect(out, 'rect', 0, y, width, hh, page.bg)
  const centre = /^logo_center/.test(w.header?.layout ?? '')
  const logoW = 30
  rect(out, 'text', centre ? width / 2 - logoW / 2 : pad, y + 7, logoW, 4.5, page.text, 1)
  if (centre) {
    for (let i = 0; i < 3; i++) rect(out, 'line', pad + i * 14, y + 8, 10, 2, page.muted, 1)
  } else {
    for (let i = 0; i < 4; i++) rect(out, 'line', width / 2 - 26 + i * 14, y + 8, 10, 2, page.muted, 1)
  }
  for (let i = 0; i < 2; i++) rect(out, 'rect', width - pad - 6 - i * 9, y + 7, 5, 5, page.muted, 2.5)
  rect(out, 'line', 0, y + hh - 0.6, width, 0.6, page.soft)
  y += hh

  for (const s of (w.sections ?? []).slice(0, 14)) {
    const p = paintFor(w, s.scheme ?? 'default')
    const full = s.width === 'full'
    const ctx: Ctx = { ...base, x0: full ? width * 0.035 : pad, cw: full ? width * 0.93 : width - pad * 2 }
    const start = out.length
    rect(out, 'rect', 0, y, width, 0, p.bg)   // background, height set below
    const h = (RECIPES[s.type] ?? generic)(s, p, ctx, y, out)
    const bgShape = out[start]!
    bgShape.h = round(h + 6)
    y += h + 6
  }
  // Footer
  rect(out, 'rect', 0, y, width, 26, page.soft)
  for (let i = 0; i < 4; i++) {
    rect(out, 'text', pad + i * ((width - pad * 2) / 4), y + 7, 22, 2.6, page.text, 1)
    rect(out, 'line', pad + i * ((width - pad * 2) / 4), y + 13, 30, 2, page.muted, 1)
  }
  y += 26
  return { shapes: out, height: Math.ceil(y), width }
}
