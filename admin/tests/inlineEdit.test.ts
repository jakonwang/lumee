import { describe, expect, it } from 'vitest'
import type { Section, ThemeConfig, ThemeSchema } from '../src/api/theme'
import { changedSectionIds } from '../src/components/theme/blocks'
import { addInlinePending, applyInlineEdit, clampInlineValue, settleInlinePending, skipInlineEdited, type InlinePending } from '../src/components/theme/inlineEdit'

const schema = {
  name: 'Test', description: '', settings: {}, max_sections: 20, templates: {},
  sections: {
    hero: { label: 'Hero', on: ['home'], fields: {
      heading: { type: 'text', label: 'Heading', max: 10 },
      text: { type: 'textarea', label: 'Text' },
      button_link: { type: 'url', label: 'Link' },
      body: { type: 'richtext', label: 'Body' },
    } },
    slideshow: { label: 'Slides', on: ['home'], fields: {}, blocks: {
      slide: { label: 'Slide', fields: { heading: { type: 'text', label: 'Heading' }, image: { type: 'image', label: 'Image' } } },
    } },
  },
} as unknown as ThemeSchema

const sec = (id: string, type: string, settings: Record<string, unknown> = {}, blocks: Section['blocks'] = []): Section => ({ id, type, enabled: true, settings, blocks })
function config(): ThemeConfig {
  return {
    settings: {},
    sections: [
      sec('hero-1', 'hero', { heading: 'Hi', text: 'Old', button_link: '/a', body: '<p>x</p>' }),
      sec('slideshow-1', 'slideshow', {}, [{ id: 'slide-1', type: 'slide', enabled: true, settings: { heading: 'A', image: null } }]),
      sec('ghost-1', 'ghost', { heading: 'Unknown type' }),
    ],
    templates: { product: [sec('hero-p', 'hero', { heading: 'Product' })] },
    pages: {},
    regions: { header: { blocks: [] }, footer: { blocks: [] } },
  }
}
const msg = (sectionId: string, field: string, value: string, blockId: string | null = null) => ({ type: 'lumee:inline-edit', sectionId, blockId, field, value })

describe('applyInlineEdit', () => {
  it('sets a text / textarea field of a section on the page', () => {
    const c = config()
    expect(applyInlineEdit(c, 'home', schema, msg('hero-1', 'heading', 'Hello'))).toMatchObject({ ok: true, sectionId: 'hero-1', blockId: null, changed: true })
    expect(c.sections[0]!.settings.heading).toBe('Hello')
    expect(applyInlineEdit(c, 'home', schema, msg('hero-1', 'text', 'Line 1\nLine 2')).ok).toBe(true)
    expect(c.sections[0]!.settings.text).toBe('Line 1\nLine 2')
    expect(applyInlineEdit(c, 'home', schema, msg('hero-1', 'heading', 'Hello')).changed).toBe(false)
  })

  it('sets a block field inside the section', () => {
    const c = config()
    expect(applyInlineEdit(c, 'home', schema, msg('slideshow-1', 'heading', 'New slide', 'slide-1'))).toMatchObject({ ok: true, sectionId: 'slideshow-1', blockId: 'slide-1' })
    expect(c.sections[1]!.blocks[0]!.settings.heading).toBe('New slide')
  })

  it('rejects other field types, unknown sections / blocks / fields, other pages and bad messages', () => {
    const c = config()
    const before = JSON.stringify(c)
    expect(applyInlineEdit(c, 'home', schema, msg('hero-1', 'button_link', '/evil')).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, msg('hero-1', 'body', '<script>')).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, msg('hero-1', 'nope', 'x')).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, msg('missing', 'heading', 'x')).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, msg('ghost-1', 'heading', 'x')).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, msg('hero-p', 'heading', 'x')).ok).toBe(false)   // on the product page, not home
    expect(applyInlineEdit(c, 'home', schema, msg('slideshow-1', 'heading', 'x', 'slide-9')).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, msg('slideshow-1', 'image', 'x', 'slide-1')).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, msg('slideshow-1', 'heading', 'x')).ok).toBe(false)   // a block field, sent without the block
    expect(applyInlineEdit(c, 'home', schema, { ...msg('hero-1', 'heading', 'x'), type: 'other' }).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, { ...msg('hero-1', 'heading', 'x'), value: 3 }).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, msg('hero-1', '__proto__', 'x')).ok).toBe(false)
    expect(applyInlineEdit(c, 'home', schema, null).ok).toBe(false)
    expect(applyInlineEdit(null, 'home', schema, msg('hero-1', 'heading', 'x')).ok).toBe(false)
    expect(JSON.stringify(c)).toBe(before)
    expect(applyInlineEdit(c, 'product', schema, msg('hero-p', 'heading', 'Shirt')).ok).toBe(true)
  })

  it('clamps to the field max (default 500) and strips newlines from single-line fields', () => {
    const c = config()
    applyInlineEdit(c, 'home', schema, msg('hero-1', 'heading', 'A very long heading'))
    expect(c.sections[0]!.settings.heading).toBe('A very lon')
    applyInlineEdit(c, 'home', schema, msg('hero-1', 'heading', 'Two\nlines'))
    expect(c.sections[0]!.settings.heading).toBe('Two lines')
    applyInlineEdit(c, 'home', schema, msg('hero-1', 'text', 'x'.repeat(600)))
    expect(c.sections[0]!.settings.text).toHaveLength(500)
    expect(clampInlineValue({ type: 'textarea' }, 'a\r\nb')).toBe('a\nb')
    expect(clampInlineValue({ type: 'text', max: 3 }, '😀😀😀😀')).toBe('😀😀😀')
  })
})

describe('section refresh after an inline edit', () => {
  it('drops the section whose only change is the typed field; other changes still refresh', () => {
    const prev = config()
    const next = JSON.parse(JSON.stringify(prev)) as ThemeConfig
    let pending: InlinePending[] = []
    pending = addInlinePending(pending, applyInlineEdit(next, 'home', schema, msg('hero-1', 'heading', 'Hel')))
    pending = addInlinePending(pending, applyInlineEdit(next, 'home', schema, msg('hero-1', 'heading', 'Hello')))
    pending = addInlinePending(pending, applyInlineEdit(next, 'home', schema, msg('slideshow-1', 'heading', 'B', 'slide-1')))
    expect(pending).toHaveLength(2)
    expect(pending[0]!.values).toEqual(['Hel', 'Hello'])
    const changed = changedSectionIds(prev, next, 'home')
    expect(changed).toEqual(['hero-1', 'slideshow-1'])
    expect(skipInlineEdited(changed as string[], prev, next, 'home', pending)).toEqual([])

    // An older typed value (the save went out mid-word) is skipped too
    const mid = JSON.parse(JSON.stringify(prev)) as ThemeConfig
    mid.sections[0]!.settings.heading = 'Hel'
    expect(skipInlineEdited(['hero-1'], prev, mid, 'home', pending)).toEqual([])

    // Another field of the same section changed as well → refresh it
    const both = JSON.parse(JSON.stringify(next)) as ThemeConfig
    both.sections[0]!.settings.button_link = '/b'
    expect(skipInlineEdited(['hero-1', 'slideshow-1'], prev, both, 'home', pending)).toEqual(['hero-1'])

    // Undo / the sidebar set a value that was never typed in the preview → refresh it
    const undone = JSON.parse(JSON.stringify(next)) as ThemeConfig
    undone.sections[0]!.settings.heading = 'Hi again'
    expect(skipInlineEdited(['hero-1'], prev, undone, 'home', pending)).toEqual(['hero-1'])

    // Nothing pending → unchanged
    expect(skipInlineEdited(['hero-1'], prev, next, 'home', [])).toEqual(['hero-1'])
  })

  it('settles the edits the saved snapshot contains', () => {
    const next = config()
    let pending: InlinePending[] = []
    pending = addInlinePending(pending, applyInlineEdit(next, 'home', schema, msg('hero-1', 'heading', 'Hello')))
    const older = config()
    expect(settleInlinePending(pending, older, 'home')).toHaveLength(1)
    expect(settleInlinePending(pending, next, 'home')).toEqual([])
    expect(addInlinePending([], { ok: false })).toEqual([])
  })
})
