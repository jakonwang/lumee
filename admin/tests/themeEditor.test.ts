import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { NMessageProvider } from 'naive-ui'
import FieldInput from '../src/components/theme/FieldInput.vue'
import { fieldVisible, filterSections, schemeColors, sectionCategory, SECTION_CATEGORIES, type PickerItem } from '../src/api/theme'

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
