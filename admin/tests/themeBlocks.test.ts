import { describe, expect, it } from 'vitest'
import { newSection, type Block, type BlockDef, type Section, type ThemeConfig, type ThemeSchema } from '../src/api/theme'
import {
  applyStyleSettings, blockTitle, canAddBlock, canHideBlock, canRemoveBlock, changedSectionIds, cloneBlocks, defaultBlocks, duplicateBlock, ensureBlockIds,
  fieldDefault, moveBlock, newBlock, placeSections, sectionFromSaved, styleDots, styleIsActive, type BlockHost,
} from '../src/components/theme/blocks'
import { skipInlineEdited, type InlinePending } from '../src/components/theme/inlineEdit'

const slide: BlockDef = {
  label: 'Slide', title_field: 'heading',
  fields: {
    image: { type: 'image', label: 'Image' },
    heading: { type: 'text', label: 'Heading', default: 'New season' },
    note: { type: 'paragraph', label: 'Help text' },
  },
}
const slideshow: BlockHost = { blocks: { slide }, max_blocks: 3, default_blocks: [{ type: 'slide' }, { type: 'slide', settings: { heading: 'Second', bogus: 1 } }] }

const mainProduct: BlockHost = {
  min_blocks: 2, max_blocks: 16,
  blocks: {
    title: { label: 'Title', limit: 1, fields: { show_rating: { type: 'checkbox', label: 'Rating', default: true } } },
    buy_buttons: { label: 'Buy buttons', limit: 1, required: true, fields: {} },
    custom_text: { label: 'Text', title_field: 'text', fields: { text: { type: 'richtext', label: 'Text', default: '<p>Hi</p>' } } },
  },
  default_blocks: [{ type: 'title' }, { type: 'buy_buttons' }],
}

const block = (id: string, type: string, settings: Record<string, unknown> = {}, enabled = true): Block => ({ id, type, enabled, settings })

describe('creating blocks', () => {
  it('newBlock: field defaults (no display-only fields) and a {type}-{6 chars} id', () => {
    const b = newBlock(slide, 'slide')
    expect(b.id).toMatch(/^slide-[a-z0-9]{6}$/)
    expect(b.enabled).toBe(true)
    expect(b.settings).toEqual({ image: null, heading: 'New season' })
  })

  it('newBlock ids are unique among the existing blocks', () => {
    const list: Block[] = []
    for (let i = 0; i < 50; i++) list.push(newBlock(slide, 'slide', list))
    expect(new Set(list.map((b) => b.id)).size).toBe(50)
  })

  it('defaultBlocks: ids {type}-{n} per type, partial settings over the defaults, unknown keys dropped', () => {
    const list = defaultBlocks(slideshow)
    expect(list.map((b) => b.id)).toEqual(['slide-1', 'slide-2'])
    expect(list[0]!.settings).toEqual({ image: null, heading: 'New season' })
    expect(list[1]!.settings).toEqual({ image: null, heading: 'Second' })
    expect(defaultBlocks(mainProduct).map((b) => b.id)).toEqual(['title-1', 'buy_buttons-1'])
    expect(defaultBlocks({})).toEqual([])
    expect(defaultBlocks(null)).toEqual([])
  })
})

describe('limits', () => {
  it('canAddBlock respects max_blocks and the per-type limit, with a reason', () => {
    const three = [block('a', 'slide'), block('b', 'slide'), block('c', 'slide')]
    expect(canAddBlock(slideshow, three.slice(0, 2), 'slide').ok).toBe(true)
    const full = canAddBlock(slideshow, three, 'slide')
    expect(full.ok).toBe(false)
    expect(full.reason).toContain('3')
    const once = canAddBlock(mainProduct, [block('t', 'title'), block('b', 'buy_buttons')], 'title')
    expect(once.ok).toBe(false)
    expect(once.reason).toContain('Title')
    expect(canAddBlock(mainProduct, [block('t', 'title')], 'custom_text').ok).toBe(true)
    expect(canAddBlock(mainProduct, [], 'nope').ok).toBe(false)
  })

  it('max_blocks defaults to 12', () => {
    const host: BlockHost = { blocks: { slide } }
    const list = Array.from({ length: 12 }, (_, i) => block(`s${i}`, 'slide'))
    expect(canAddBlock(host, list.slice(0, 11), 'slide').ok).toBe(true)
    expect(canAddBlock(host, list, 'slide').ok).toBe(false)
  })

  it('canRemoveBlock: required blocks and min_blocks keep blocks, with a reason', () => {
    const list = [block('t', 'title'), block('b', 'buy_buttons'), block('x', 'custom_text')]
    expect(canRemoveBlock(mainProduct, list, list[2]!).ok).toBe(true)
    const req = canRemoveBlock(mainProduct, list, list[1]!)
    expect(req.ok).toBe(false)
    expect(req.reason).not.toBe('')
    const atMin = canRemoveBlock(mainProduct, list.slice(0, 2), list[0]!)
    expect(atMin.ok).toBe(false)
    expect(atMin.reason).toContain('2')
    expect(canHideBlock(mainProduct, list[1]!).ok).toBe(false)
    expect(canHideBlock(mainProduct, list[0]!).ok).toBe(true)
  })
})

describe('editing the list', () => {
  it('duplicateBlock inserts a deep copy with a new id right after the original', () => {
    const list = [block('slide-1', 'slide', { heading: 'A' }), block('slide-2', 'slide', { heading: 'B' })]
    const copy = duplicateBlock(slideshow, list, 0)
    expect('id' in copy && copy.id).toMatch(/^slide-[a-z0-9]{6}$/)
    expect(list.map((b) => b.settings.heading)).toEqual(['A', 'A', 'B'])
    list[1]!.settings.heading = 'changed'
    expect(list[0]!.settings.heading).toBe('A')
    const refused = duplicateBlock(slideshow, list, 0)
    expect('ok' in refused && refused.ok).toBe(false)
    expect(list).toHaveLength(3)
  })

  it('moveBlock moves in place and ignores out-of-range moves', () => {
    const list = ['a', 'b', 'c', 'd']
    expect(moveBlock(list, 0, 2)).toEqual(['b', 'c', 'a', 'd'])
    expect(moveBlock(list, 3, 0)).toEqual(['d', 'b', 'c', 'a'])
    expect(moveBlock(list, 0, 9)).toEqual(['d', 'b', 'c', 'a'])
    expect(moveBlock(list, -1, 0)).toEqual(['d', 'b', 'c', 'a'])
  })

  it('cloneBlocks gives every copy a fresh unique id; ensureBlockIds fixes invalid / duplicate ids', () => {
    const src = [block('slide-1', 'slide'), block('slide-2', 'slide')]
    const copies = cloneBlocks(src)
    expect(copies.map((b) => b.id)).not.toContain('slide-1')
    expect(new Set(copies.map((b) => b.id)).size).toBe(2)
    const fixed = ensureBlockIds([block('ok-1', 'slide'), block('ok-1', 'slide'), block('Bad Id!', 'slide')])
    expect(fixed[0]!.id).toBe('ok-1')
    expect(new Set(fixed.map((b) => b.id)).size).toBe(3)
    fixed.forEach((b) => expect(b.id).toMatch(/^[a-z0-9_-]{1,40}$/))
  })
})

describe('blockTitle', () => {
  it('uses the title field, strips rich text, and falls back to "{label} {n}"', () => {
    const text = mainProduct.blocks!.custom_text
    expect(blockTitle(slide, block('s', 'slide', { heading: 'Summer drop' }))).toBe('Summer drop')
    expect(blockTitle(text, block('t', 'custom_text', { text: '<p><strong>925</strong> silver &amp; gold</p><script>x</script>' }))).toBe('925 silver & gold x')
    expect(blockTitle(slide, block('s', 'slide', { heading: '' }), 2)).toBe('Slide 2')
    expect(blockTitle(mainProduct.blocks!.title, block('t', 'title'), 1)).toBe('Title 1')
    expect(blockTitle(undefined, block('t', 'mystery'), 3)).toBe('mystery 3')
    expect(blockTitle(slide, block('s', 'slide', { heading: 'x' }), 1, () => 'Looked up')).toBe('Looked up')
  })
})

const sec = (id: string, type: string, settings: Record<string, unknown> = {}, blocks: Block[] = [], enabled = true): Section => ({ id, type, enabled, settings, blocks })
function config(): ThemeConfig {
  return {
    settings: { colors: { primary: '#000000' }, header: { logo_height: 40 }, footer: { layout: 'columns' }, product: { perks: 'x' }, custom: { css: '' } },
    sections: [
      sec('hero-1', 'hero', { heading: 'Hi' }),
      sec('slideshow-1', 'slideshow', {}, [block('slide-1', 'slide', { heading: 'A' }), block('slide-2', 'slide', { heading: 'B' })]),
      sec('faq-1', 'faq', {}, [block('question-1', 'question', { question: 'Q' })]),
      sec('news-1', 'newsletter', { heading: 'Join' }),
      sec('off-1', 'rich_text', { heading: 'Hidden' }, [], false),
    ],
    templates: { product: [sec('main', 'main_product', {}, [block('title-1', 'title')])] },
    pages: { 12: [sec('p-1', 'hero')] },
    regions: { header: { blocks: [] }, footer: { blocks: [] } },
  }
}
const clone = (c: ThemeConfig) => JSON.parse(JSON.stringify(c)) as ThemeConfig

describe('changedSectionIds', () => {
  it('one block edit → that section only', () => {
    const a = config()
    const b = clone(a)
    b.sections[1]!.blocks[0]!.settings.heading = 'New'
    expect(changedSectionIds(a, b, 'home')).toEqual(['slideshow-1'])
  })

  it('a section field edit, and a block added / hidden / reordered inside a section → that section', () => {
    const a = config()
    const b = clone(a)
    b.sections[0]!.settings.heading = 'Hello'
    b.sections[1]!.blocks.reverse()
    b.sections[2]!.blocks.push(block('question-2', 'question'))
    expect(changedSectionIds(a, b, 'home')).toEqual(['hero-1', 'slideshow-1', 'faq-1'])
  })

  it('section reorder, add, remove or show / hide → structure', () => {
    const a = config()
    const moved = clone(a)
    moved.sections.reverse()
    expect(changedSectionIds(a, moved, 'home')).toBe('structure')
    const added = clone(a)
    added.sections.push(sec('new-1', 'hero'))
    expect(changedSectionIds(a, added, 'home')).toBe('structure')
    const hidden = clone(a)
    hidden.sections[0]!.enabled = false
    expect(changedSectionIds(a, hidden, 'home')).toBe('structure')
  })

  it('header / footer settings or regions → "header" / "footer"', () => {
    const a = config()
    const b = clone(a)
    b.settings.header!.logo_height = 56
    expect(changedSectionIds(a, b, 'home')).toEqual(['header'])
    const c = clone(a)
    c.regions.footer.blocks.push(block('text-1', 'text', { heading: 'About' }))
    expect(changedSectionIds(a, c, 'home')).toEqual(['footer'])
  })

  it('live groups (colors, custom CSS) only → nothing to refresh', () => {
    const a = config()
    const b = clone(a)
    b.settings.colors!.primary = '#FF0000'
    b.settings.custom!.css = '.x{color:red}'
    expect(changedSectionIds(a, b, 'home')).toEqual([])
  })

  it('a section whose only change was typed into the preview is skipped; variant templates diff like any place', () => {
    const a = config()
    a.templates['product.gift'] = [sec('main-g', 'main_product', { note: 'x' })]
    const b = clone(a)
    b.sections[0]!.settings.heading = 'Typed'
    b.sections[3]!.settings.heading = 'Sidebar'
    const pending: InlinePending[] = [{ sectionId: 'hero-1', blockId: null, field: 'heading', values: ['Typed'] }]
    const ids = changedSectionIds(a, b, 'home')
    expect(ids).toEqual(['hero-1', 'news-1'])
    expect(skipInlineEdited(ids as string[], a, b, 'home', pending)).toEqual(['news-1'])
    b.templates['product.gift']![0]!.settings.note = 'y'
    expect(changedSectionIds(a, b, 'product.gift')).toEqual(['main-g'])
    expect(changedSectionIds(a, b, 'product')).toEqual([])
  })

  it('other settings groups → structure', () => {
    const a = config()
    const b = clone(a)
    b.settings.product!.perks = 'y'
    expect(changedSectionIds(a, b, 'home')).toBe('structure')
  })

  it('more than three sections → structure; hidden sections and other pages are ignored', () => {
    const a = config()
    const b = clone(a)
    b.sections.forEach((s) => { s.settings.x = 1 })
    expect(changedSectionIds(a, b, 'home')).toBe('structure')
    const c = clone(a)
    c.sections[4]!.settings.heading = 'Still hidden'
    c.templates.product![0]!.blocks[0]!.settings.show_rating = false
    expect(changedSectionIds(a, c, 'home')).toEqual([])
    expect(changedSectionIds(a, c, 'product')).toEqual(['main'])
    expect(placeSections(c, 'page:12').map((s) => s.id)).toEqual(['p-1'])
  })
})

describe('new_default (K2)', () => {
  it('fieldDefault prefers new_default, deep-copies, and is null without either', () => {
    const list = ['a']
    expect(fieldDefault({ default: 'standard', new_default: 'editorial' })).toBe('editorial')
    expect(fieldDefault({ default: 'standard' })).toBe('standard')
    expect(fieldDefault({ default: false, new_default: undefined })).toBe(false)
    expect(fieldDefault({})).toBeNull()
    const copy = fieldDefault({ default: list }) as string[]
    copy.push('b')
    expect(list).toEqual(['a'])
  })

  it('new sections and blocks start from new_default', () => {
    const schema = {
      sections: { main_product: { label: 'Product', on: ['product'], fields: {
        page_layout: { type: 'select', label: 'Layout', options: { standard: 'S', editorial: 'E' }, default: 'standard', new_default: 'editorial' },
        gap: { type: 'select', label: 'Gap', options: { s: 'S', m: 'M' }, default: 'm' },
      } } },
    } as unknown as ThemeSchema
    expect(newSection(schema, 'main_product').settings).toEqual({ page_layout: 'editorial', gap: 'm' })
    const def: BlockDef = { label: 'Tile', fields: { size: { type: 'select', label: 'Size', default: 'square', new_default: 'tall' } } }
    expect(newBlock(def, 'tile').settings).toEqual({ size: 'tall' })
    expect(defaultBlocks({ blocks: { tile: def }, default_blocks: [{ type: 'tile' }, { type: 'tile', settings: { size: 'wide' } }] }).map((b) => b.settings.size)).toEqual(['tall', 'wide'])
  })
})

describe('saved sections (K4)', () => {
  it('sectionFromSaved deep-copies with a new section id and new block ids', () => {
    const saved = { section: { type: 'slideshow', settings: { heading: 'Hi' }, blocks: [block('slide-1', 'slide', { heading: 'A' }), block('slide-2', 'slide', {}, false)] } }
    const a = sectionFromSaved(saved)
    const b = sectionFromSaved(saved)
    expect(a.type).toBe('slideshow')
    expect(a.enabled).toBe(true)
    expect(a.id).toMatch(/^slideshow-[a-z0-9]{6}$/)
    expect(a.id).not.toBe(b.id)
    expect(a.settings).toEqual({ heading: 'Hi' })
    expect(a.blocks.map((x) => x.id)).not.toContain('slide-1')
    expect(a.blocks.map((x) => x.enabled)).toEqual([true, false])
    a.settings.heading = 'changed'
    a.blocks[0]!.settings.heading = 'changed'
    expect(saved.section.settings.heading).toBe('Hi')
    expect(saved.section.blocks[0]!.settings.heading).toBe('A')
  })
})

describe('theme styles and kits (K6)', () => {
  const schema = {
    settings: {
      colors: { label: 'Colors', fields: { background: { type: 'color', label: 'Bg' }, primary: { type: 'color', label: 'Primary' } } },
      typography: { label: 'Type', fields: {
        heading_font: { type: 'select', label: 'Font', options: { 'Cormorant Garamond': 'C', Inter: 'I' } },
        heading_case: { type: 'select', label: 'Case', options: { none: 'None', uppercase: 'Upper' } },
      } },
      schemes: { label: 'Schemes', fields: { s1_background: { type: 'color', label: 'S1' } } },
    },
  } as unknown as ThemeSchema
  const noir = { 'colors.background': '#111111', 'colors.primary': '#C9A86A', 'typography.heading_font': ['Playfair', 'Cormorant Garamond'], 'typography.heading_case': 'uppercase', 'schemes.s1_background': '#000000', 'missing.field': 'x', 'colors.text': '#FFFFFF' }

  it('applies the settings the schema has; selects only to valid options; string or list values', () => {
    const c = { settings: { colors: { background: '#FFFFFF', primary: '#000000' }, typography: { heading_font: 'Inter', heading_case: 'none' } } } as unknown as ThemeConfig
    expect(applyStyleSettings(schema, c, noir)).toBe(5)
    expect(c.settings.colors).toEqual({ background: '#111111', primary: '#C9A86A' })
    expect(c.settings.typography).toEqual({ heading_font: 'Cormorant Garamond', heading_case: 'uppercase' })
    expect(c.settings.schemes).toEqual({ s1_background: '#000000' })
    expect(styleIsActive(schema, c, noir)).toBe(true)
    c.settings.colors!.primary = '#c9a86a'
    expect(styleIsActive(schema, c, noir)).toBe(true)   // hex case doesn't matter
    c.settings.typography!.heading_case = 'none'
    expect(styleIsActive(schema, c, noir)).toBe(false)
    expect(applyStyleSettings(schema, c, { 'typography.heading_case': 'shouting' })).toBe(0)
    expect(styleIsActive(schema, c, { 'nothing.here': 'x' })).toBe(false)
    expect(styleDots(noir)).toEqual(['#111111', '#C9A86A', '#FFFFFF'])
  })
})
