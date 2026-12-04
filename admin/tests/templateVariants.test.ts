import { describe, expect, it } from 'vitest'
import type { Section, ThemeConfig } from '../src/api/theme'
import {
  MAX_VARIANTS, cleanName, createVariant, deleteVariant, parseVariantKey, renameVariant, suffixFromName, templatePickerOptions, variantCount, variantKeys,
} from '../src/components/theme/templateVariants'

const sec = (id: string, type: string, blocks: Section['blocks'] = []): Section => ({ id, type, enabled: true, settings: { heading: id }, blocks })
function config(): ThemeConfig {
  return {
    settings: {},
    sections: [sec('hero-1', 'hero')],
    templates: {
      product: [sec('main', 'main_product', [{ id: 'title-1', type: 'title', enabled: true, settings: {} }]), sec('faq-1', 'faq')],
      collection: [sec('grid', 'collection_grid')],
    },
    pages: {},
    regions: { header: { blocks: [] }, footer: { blocks: [] } },
    template_names: {},
  }
}

describe('suffixFromName', () => {
  it('makes an ASCII slug of at most 30 characters', () => {
    expect(suffixFromName('Gift Box')).toBe('gift-box')
    expect(suffixFromName('  Été  Special!! ')).toBe('ete-special')
    expect(suffixFromName('A'.repeat(50))).toBe('a'.repeat(30))
    expect(suffixFromName('x'.repeat(29) + ' yz')).toBe('x'.repeat(29))
    expect(suffixFromName('--Hello--World--')).toBe('hello-world')
  })

  it('falls back to t1, t2… when empty, taken or reserved; never "default"', () => {
    expect(suffixFromName('礼盒款')).toBe('t1')
    expect(suffixFromName('礼盒款', ['t1'])).toBe('t2')
    expect(suffixFromName('Gift', ['gift'])).toBe('t1')
    expect(suffixFromName('Default')).toBe('t1')
    expect(suffixFromName('default', ['t1', 't2'])).toBe('t3')
    for (const name of ['', '!!!', 'Default', 'gift']) expect(suffixFromName(name, ['gift'])).toMatch(/^[a-z0-9][a-z0-9_-]{0,29}$/)
  })

  it('parses variant keys', () => {
    expect(parseVariantKey('product.gift')).toEqual({ base: 'product', suffix: 'gift' })
    expect(parseVariantKey('collection.t1')).toEqual({ base: 'collection', suffix: 't1' })
    expect(parseVariantKey('product.default')).toBeNull()
    expect(parseVariantKey('cart.gift')).toBeNull()
    expect(parseVariantKey('product')).toBeNull()
    expect(parseVariantKey('product.Bad')).toBeNull()
  })
})

describe('createVariant', () => {
  it('copies the base template with fresh section and block ids and names it', () => {
    const c = config()
    const r = createVariant(c, 'product', 'Gift box')
    expect(r).toEqual({ ok: true, key: 'product.gift-box', suffix: 'gift-box' })
    const copy = c.templates['product.gift-box']!
    expect(copy.map((s) => s.type)).toEqual(['main_product', 'faq'])
    expect(copy.map((s) => s.settings.heading)).toEqual(['main', 'faq-1'])
    expect(copy.map((s) => s.id)).not.toContain('main')
    expect(copy.map((s) => s.id)).not.toContain('faq-1')
    expect(copy[0]!.blocks[0]!.id).not.toBe('title-1')
    expect(copy[0]!.blocks[0]!.type).toBe('title')
    expect(c.template_names).toEqual({ 'product.gift-box': 'Gift box' })
    // a deep copy
    copy[1]!.settings.heading = 'changed'
    expect(c.templates.product![1]!.settings.heading).toBe('faq-1')
  })

  it('copies another template, keeps names unique per base, and names unnamed ones by suffix', () => {
    const c = config()
    createVariant(c, 'product', 'Gift')
    c.templates['product.gift']![1]!.settings.heading = 'gift faq'
    const r = createVariant(c, 'product', 'Gift', 'product.gift')
    expect(r.ok && r.key).toBe('product.t1')
    expect(c.templates['product.t1']![1]!.settings.heading).toBe('gift faq')
    expect(c.template_names!['product.t1']).toBe('Gift')
    const other = createVariant(c, 'collection', 'Gift')
    expect(other.ok && other.key).toBe('collection.gift')
    const blank = createVariant(c, 'product', '<b></b>')
    expect(blank.ok && c.template_names![blank.key]).toBe(blank.ok && blank.suffix)
    expect(createVariant(c, 'product', 'x', 'collection.gift').ok).toBe(false)
    expect(variantKeys(c, 'product')).toEqual(['product.gift', 'product.t1', 'product.t2'])
  })

  it('refuses the 21st template of a page', () => {
    const c = config()
    for (let i = 0; i < MAX_VARIANTS; i++) expect(createVariant(c, 'product', `Look ${i}`).ok).toBe(true)
    expect(variantCount(c, 'product')).toBe(20)
    const r = createVariant(c, 'product', 'One more')
    expect(r.ok).toBe(false)
    expect(!r.ok && r.reason).toContain('20')
    expect(createVariant(c, 'collection', 'Still fine').ok).toBe(true)
  })
})

describe('rename and delete', () => {
  it('renames only the name; the key stays', () => {
    const c = config()
    createVariant(c, 'product', 'Gift')
    expect(renameVariant(c, 'product.gift', '  <i>Holiday</i> box ')).toBe(true)
    expect(c.template_names).toEqual({ 'product.gift': 'Holiday box' })
    expect(c.templates['product.gift']).toBeDefined()
    expect(renameVariant(c, 'product.nope', 'x')).toBe(false)
    expect(renameVariant(c, 'product', 'x')).toBe(false)
    expect(cleanName('x'.repeat(80))).toHaveLength(60)
  })

  it('deletes the sections and the name', () => {
    const c = config()
    createVariant(c, 'product', 'Gift')
    expect(deleteVariant(c, 'product.gift')).toBe(true)
    expect(c.templates['product.gift']).toBeUndefined()
    expect(c.template_names).toEqual({})
    expect(c.templates.product).toHaveLength(2)
    expect(deleteVariant(c, 'product')).toBe(false)
    expect(deleteVariant(c, 'product.gift')).toBe(false)
  })
})

describe('templatePickerOptions', () => {
  it('lists the default, the templates (unpublished tagged) and a deleted assignment', () => {
    const list = [{ suffix: 'gift', name: 'Gift box', published: true, count: 2 }, { suffix: 'new', name: 'New', published: false, count: 0 }]
    const opts = templatePickerOptions(list, 'gone')
    expect(opts.map((o) => o.value)).toEqual(['', 'gift', 'new', 'gone'])
    expect(opts[1]!.label).toBe('Gift box')
    expect(opts[2]!.label).toContain('New')
    expect(opts[2]!.label).not.toBe('New')
    expect(opts[3]!.label).toContain('gone')
    expect(templatePickerOptions(list, 'gift').map((o) => o.value)).toEqual(['', 'gift', 'new'])
    expect(templatePickerOptions([], null).map((o) => o.value)).toEqual([''])
  })
})
