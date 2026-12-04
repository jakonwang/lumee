import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import type { Wireframe } from '../src/api/theme'
import { hasRecipe, layoutWireframe, mix } from '../src/components/theme/wireframe'
import ThemeWireframe from '../src/components/theme/ThemeWireframe.vue'

function wf(sections: Wireframe['sections'], over: Partial<Wireframe> = {}): Wireframe {
  return {
    page_width: '1200', radius: 0,
    colors: { background: '#FFFFFF', text: '#111111', primary: '#B08A78', accent: '#E8D5C4' },
    schemes: {
      s1: { background: '#F7F1E8', text: '#222222', button: '#111111' },
      s2: { background: '#EFE7DA', text: '#222222', button: '#111111' },
      s3: { background: '#101010', text: '#FAFAFA', button: '#C9A86A' },
      s4: { background: '#FFFFFF', text: '#111111', button: '#111111' },
    },
    heading_font: 'Cormorant Garamond', heading_case: 'none',
    header: { layout: 'logo_center_menu_below', announcement: true },
    sections,
    ...over,
  }
}
const s = (type: string, extra: Partial<Wireframe['sections'][number]> = {}): Wireframe['sections'][number] =>
  ({ type, scheme: 'default', variant: null, blocks: 3, width: 'contained', ...extra })

const K1 = ['editorial_hero', 'offset_collage', 'image_band', 'editorial_slideshow']
const OTHERS = ['hero', 'slideshow', 'featured_products', 'collection_list', 'promo_grid', 'gift_guide', 'materials', 'testimonials', 'newsletter', 'rich_text', 'image_text', 'faq', 'features']

describe('layoutWireframe', () => {
  it('every phase 3 type, the listed types and an unknown type produce shapes', () => {
    const header = layoutWireframe(wf([])).shapes.length
    for (const type of [...K1, ...OTHERS, 'something_new']) {
      const out = layoutWireframe(wf([s(type)]))
      expect(out.shapes.length, type).toBeGreaterThan(header + 1)
      for (const sh of out.shapes) {
        expect(Number.isFinite(sh.x) && Number.isFinite(sh.y) && sh.w >= 0 && sh.h >= 0, type).toBe(true)
        expect(sh.fill).toMatch(/^#[0-9a-f]{6}$/i)
      }
    }
    for (const type of [...K1, ...OTHERS]) expect(hasRecipe(type), type).toBe(true)
    expect(hasRecipe('something_new')).toBe(false)
  })

  it('variants change the layout', () => {
    const key = (variant: string | null, type = 'editorial_hero') => JSON.stringify(layoutWireframe(wf([s(type, { variant })])).shapes)
    expect(key('image_right')).not.toBe(key('image_left'))
    expect(key('overlap')).not.toBe(key('image_right'))
    expect(key('below', 'collection_list')).not.toBe(key('mosaic', 'collection_list'))
    expect(key('staggered', 'offset_collage')).not.toBe(key('offset_left', 'offset_collage'))
  })

  it('paints sections with their scheme colours', () => {
    const fills = (scheme: Wireframe['sections'][number]['scheme']) => layoutWireframe(wf([s('rich_text', { scheme })])).shapes.map((x) => x.fill.toLowerCase())
    expect(fills('s3')).toContain('#101010')
    expect(fills('s3')).toContain('#fafafa')
    expect(fills('default')).not.toContain('#101010')
    expect(fills('s1')).toContain('#f7f1e8')
    // the announcement strip uses the primary colour
    expect(fills('default')).toContain('#b08a78')
  })

  it('grows with the sections; the header follows the layout and the announcement', () => {
    const one = layoutWireframe(wf([s('hero')]))
    const three = layoutWireframe(wf([s('hero'), s('featured_products'), s('newsletter')]))
    expect(three.height).toBeGreaterThan(one.height)
    const noAnn = layoutWireframe(wf([s('hero')], { header: { layout: 'logo_left', announcement: false } }))
    expect(noAnn.height).toBeLessThan(one.height)
    expect(JSON.stringify(noAnn.shapes)).not.toBe(JSON.stringify(one.shapes))
    const wide = layoutWireframe(wf([s('rich_text')], { page_width: 'full' }))
    expect(JSON.stringify(wide.shapes)).not.toBe(JSON.stringify(layoutWireframe(wf([s('rich_text')])).shapes))
    expect(layoutWireframe(wf(Array.from({ length: 20 }, () => s('rich_text')))).height)
      .toBe(layoutWireframe(wf(Array.from({ length: 14 }, () => s('rich_text')))).height)
    expect(layoutWireframe(wf([s('hero')]), 480).width).toBe(480)
  })

  it('mixes colours', () => {
    expect(mix('#000000', '#ffffff', 0.5)).toBe('#808080')
    expect(mix('#fff', '#000', 0)).toBe('#ffffff')
  })
})

describe('ThemeWireframe', () => {
  it('renders an SVG with role img, the label and the computed height', () => {
    const w = wf([s('editorial_hero'), s('image_band')])
    const wrapper = mount(ThemeWireframe, { props: { wireframe: w, label: 'Maison Champagne' } })
    const svg = wrapper.find('svg')
    expect(svg.attributes('role')).toBe('img')
    expect(svg.attributes('aria-label')).toBe('Maison Champagne')
    expect(svg.attributes('viewBox')).toBe(`0 0 240 ${layoutWireframe(w).height}`)
    expect(wrapper.findAll('rect').length).toBe(layoutWireframe(w).shapes.length)
  })
})
