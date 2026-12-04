import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { NMessageProvider } from 'naive-ui'
import FieldInput from '../src/components/theme/FieldInput.vue'
import BlockTree from '../src/components/theme/BlockTree.vue'
import RichTextInput from '../src/components/theme/RichTextInput.vue'
import type { Block } from '../src/api/theme'
import { cleanRichText, fieldVisible, filterSections, LIVE_SETTING_GROUPS, safeHref, schemeColors, sectionCategory, stripHtml, SECTION_CATEGORIES, type PickerItem } from '../src/api/theme'

const items: PickerItem[] = [
  { key: 'hero', label: 'Hero image', hint: 'Big picture with a button', disabled: false, reason: '' },
  { key: 'featured_products', label: 'Featured products', hint: 'Newest products', disabled: false, reason: '' },
  { key: 'gift_guide', label: 'Gift guide', hint: 'Gifts under $50', disabled: false, reason: '' },
  { key: 'materials', label: 'Materials & care', hint: '925 sterling silver', disabled: true, reason: 'Full' },
  { key: 'testimonials', label: 'Testimonials', hint: 'Three reviews', disabled: false, reason: '' },
  { key: 'something_new', label: 'Custom', hint: '', disabled: false, reason: '' },
]

describe('section picker filtering', () => {
  it('filters by category, with unknown types under "page"', () => {
    expect(filterSections(items, '', 'all')).toHaveLength(items.length)
    expect(filterSections(items, '', 'hero').map((i) => i.key)).toEqual(['hero'])
    expect(filterSections(items, '', 'story').map((i) => i.key)).toEqual(['materials'])
    expect(filterSections(items, '', 'page').map((i) => i.key)).toEqual(['something_new'])
    expect(sectionCategory('promo_grid')).toBe('hero')
    expect(SECTION_CATEGORIES.map((c) => c.key)).toEqual(['hero', 'products', 'collections', 'story', 'trust', 'promo', 'media', 'page'])
  })

  it('searches name, hint and type key, case-insensitively; every word must match', () => {
    expect(filterSections(items, 'GIFT', 'all').map((i) => i.key)).toEqual(['gift_guide'])
    expect(filterSections(items, 'silver', 'all').map((i) => i.key)).toEqual(['materials'])
    expect(filterSections(items, 'featured_products', 'all').map((i) => i.key)).toEqual(['featured_products'])
    expect(filterSections(items, '  products newest ', 'all').map((i) => i.key)).toEqual(['featured_products'])
    expect(filterSections(items, 'products zebra', 'all')).toEqual([])
    expect(filterSections(items, 'gift', 'trust')).toEqual([])
  })
})

describe('visible_if', () => {
  it('shows a field only when every condition holds', () => {
    const field = { visible_if: { layout: ['split_left', 'split_right'] } }
    expect(fieldVisible({}, { layout: 'full' })).toBe(true)
    expect(fieldVisible(field, { layout: 'split_left' })).toBe(true)
    expect(fieldVisible(field, { layout: 'full' })).toBe(false)
    expect(fieldVisible(field, {})).toBe(false)
    expect(fieldVisible(field, undefined)).toBe(false)
    expect(fieldVisible({ visible_if: { layout: ['split_left'], media: ['video'] } }, { layout: 'split_left', media: 'image' })).toBe(false)
  })

  it('compares checkbox and number values loosely', () => {
    expect(fieldVisible({ visible_if: { transparent_on_home: [true] } }, { transparent_on_home: true })).toBe(true)
    expect(fieldVisible({ visible_if: { transparent_on_home: [true] } }, { transparent_on_home: false })).toBe(false)
    expect(fieldVisible({ visible_if: { columns: ['3'] } }, { columns: 3 })).toBe(true)
  })
})

describe('color schemes', () => {
  it('"default" is the page colors; sN come from settings.schemes', () => {
    const out = schemeColors({
      colors: { background: '#FDFBF9', text: '#3E3330', primary: '#B08A78' },
      schemes: { s1_background: '#F7F1E8', s1_text: '#222222', s1_button: '#111111', s3_background: '#111111', s3_text: '#FFFFFF' },
    })
    expect(out.default).toEqual({ background: '#FDFBF9', text: '#3E3330', button: '#B08A78' })
    expect(out.s1).toMatchObject({ background: '#F7F1E8', text: '#222222', button: '#111111' })
    expect(out.s3).toMatchObject({ background: '#111111', text: '#FFFFFF' })
    expect(out.s2).toBeUndefined()
  })

  it('renders a ui: scheme field as swatches and picks one', async () => {
    const value = ref<unknown>('default')
    const field = { type: 'select', label: 'Color scheme', ui: 'scheme', options: { default: 'Default', s1: 'Ivory', s3: 'Ink' } }
    const wrapper = mount(defineComponent({
      setup: () => () => h(NMessageProvider, null, {
        default: () => h(FieldInput, {
          field: field as never, mediaUrls: {}, modelValue: value.value, 'onUpdate:modelValue': (v: unknown) => { value.value = v },
          schemes: { default: { background: '#FFFFFF', text: '#000000' }, s3: { background: '#111111', text: '#FFFFFF' } },
        }),
      }),
    }))
    const radios = wrapper.findAll('[role="radio"]')
    expect(radios).toHaveLength(3)
    expect(radios[0]!.attributes('aria-checked')).toBe('true')
    await radios[2]!.trigger('click')
    expect(value.value).toBe('s3')
  })
})

describe('phase 2 sections in the picker', () => {
  it('featured_product is a product section; custom_html sits under page', () => {
    expect(sectionCategory('featured_product')).toBe('products')
    expect(sectionCategory('custom_html')).toBe('page')
    const list: PickerItem[] = [
      { key: 'featured_product', label: 'Featured product', hint: 'One product, large', disabled: false, reason: '' },
      { key: 'custom_html', label: 'Custom HTML', hint: 'Your own HTML', disabled: false, reason: '' },
    ]
    expect(filterSections(list, '', 'products').map((i) => i.key)).toEqual(['featured_product'])
    expect(filterSections(list, 'html', 'page').map((i) => i.key)).toEqual(['custom_html'])
  })

  it('theme custom CSS is a live settings group', () => {
    expect(LIVE_SETTING_GROUPS).toContain('custom')
  })
})

describe('rich text clean-up', () => {
  it('removes scripts, styles, event handlers and javascript: links', () => {
    const out = cleanRichText('<p onclick="alert(1)">Hi <script>alert(2)</script><b style="color:red">bold</b></p><style>p{}</style>'
      + '<a href="javascript:alert(3)">x</a><a href=" JAVASCRIPT:alert(4)">y</a><img src=x onerror="alert(5)"><iframe src="https://evil"></iframe>')
    expect(out).not.toMatch(/script|onclick|onerror|style|javascript|iframe|img/i)
    expect(out).toContain('<p>Hi <b>bold</b></p>')
    expect(out).toContain('<a>x</a>')
  })

  it('keeps the allowlist; safe links keep href, new-window links get rel', () => {
    const out = cleanRichText('<h2 class="x">T</h2><ul><li><em>a</em></li></ul><a href="/products/ring" target="_blank" data-x="1">ring</a> <a href="mailto:hi@example.com" target="_self">mail</a>')
    expect(out).toBe('<h2>T</h2><ul><li><em>a</em></li></ul><a href="/products/ring" target="_blank" rel="noopener noreferrer">ring</a> <a href="mailto:hi@example.com">mail</a>')
  })

  it('unwraps unknown tags and turns divs into paragraphs', () => {
    expect(cleanRichText('<div>One</div><div><span style="x">Two</span></div>')).toBe('<p>One</p><p>Two</p>')
    expect(cleanRichText('<font color="red">red</font>')).toBe('red')
  })

  it('safeHref and stripHtml', () => {
    expect(safeHref('/a')).toBe(true)
    expect(safeHref('#shop')).toBe(true)
    expect(safeHref('https://x.com')).toBe(true)
    expect(safeHref('tel:+123')).toBe(true)
    expect(safeHref('//evil.com')).toBe(false)
    expect(safeHref('data:text/html,x')).toBe(false)
    expect(safeHref('javascript:x')).toBe(false)
    expect(stripHtml('<p>A&nbsp;<b>b</b></p><p>c</p>')).toBe('A b c')
  })
})

describe('RichTextInput', () => {
  it('shows the cleaned HTML and the character count', () => {
    const wrapper = mount(defineComponent({
      setup: () => () => h(RichTextInput, { modelValue: '<p onclick="x()">Hello <b>there</b></p><script>bad()</script>', max: 100 }),
    }))
    expect(wrapper.find('[contenteditable="true"]').element.innerHTML).toBe('<p>Hello <b>there</b></p>')
    expect(wrapper.findAll('.toolbar .tb').length).toBeGreaterThanOrEqual(7)
    expect(wrapper.find('.count').text()).toContain('/ 100')
  })
})

describe('BlockTree', () => {
  const host = {
    min_blocks: 1, max_blocks: 3,
    blocks: {
      question: { label: 'Question', title_field: 'question', fields: { question: { type: 'text' as const, label: 'Q', default: '' } } },
      intro: { label: 'Intro', required: true, limit: 1, fields: {} },
    },
  }
  function mountTree(blocks: Block[], locked = false) {
    const opened: string[] = []
    const wrapper = mount(defineComponent({
      setup: () => () => h(NMessageProvider, null, { default: () => h(BlockTree, { host, blocks, locked, onOpen: (id: string) => opened.push(id) }) }),
    }))
    return { wrapper, opened }
  }

  it('lists blocks by title; required blocks cannot be hidden or deleted', async () => {
    const blocks: Block[] = [
      { id: 'intro-1', type: 'intro', enabled: true, settings: {} },
      { id: 'question-1', type: 'question', enabled: true, settings: { question: 'Do you ship?' } },
    ]
    const { wrapper, opened } = mountTree(blocks)
    const rows = wrapper.findAll('li.blk')
    expect(rows.map((r) => r.find('.b-main').text())).toEqual(['Intro 1', 'Do you ship?'])
    expect(rows[0]!.find('.del').attributes('disabled')).toBeDefined()
    expect(rows[1]!.find('.del').attributes('disabled')).toBeUndefined()
    await rows[1]!.find('.b-main').trigger('click')
    expect(opened).toEqual(['question-1'])
    await rows[1]!.trigger('keydown', { key: 'ArrowUp', altKey: true })
    expect(blocks.map((b) => b.id)).toEqual(['question-1', 'intro-1'])
    await rows[0]!.find('.del').trigger('click')
    expect(blocks).toHaveLength(2)
  })

  it('locked lists (market follows the main site) only allow opening and hiding', () => {
    const blocks: Block[] = [{ id: 'question-1', type: 'question', enabled: true, settings: {} }]
    const { wrapper } = mountTree(blocks, true)
    expect(wrapper.find('.del').exists()).toBe(false)
    expect(wrapper.find('.add').exists()).toBe(false)
    expect(wrapper.find('li.blk').attributes('draggable')).toBe('false')
  })
})

