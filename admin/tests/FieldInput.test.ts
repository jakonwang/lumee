import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { NMessageProvider } from 'naive-ui'
import FieldInput from '../src/components/theme/FieldInput.vue'
import LinkPicker from '../src/components/theme/LinkPicker.vue'
import CssInput from '../src/components/theme/CssInput.vue'
import { groupFields, newSection, type Field, type ThemeSchema } from '../src/api/theme'

/** Mount the editor field inside the message provider it needs, bound to a ref like the editor does. */
function mountField(field: Record<string, unknown>, initial: unknown) {
  const value = ref(initial)
  const wrapper = mount(defineComponent({
    setup: () => () => h(NMessageProvider, null, {
      default: () => h(FieldInput, { field: field as never, mediaUrls: {}, modelValue: value.value, 'onUpdate:modelValue': (v: unknown) => { value.value = v } }),
    }),
  }))
  return { wrapper, value }
}

describe('FieldInput', () => {
  it('edits a text field and respects its max length', async () => {
    const { wrapper, value } = mountField({ type: 'text', label: 'Heading', max: 20 }, 'Summer')
    const input = wrapper.find('input')
    expect(input.element.value).toBe('Summer')
    expect(input.attributes('maxlength')).toBe('20')
    await input.setValue('Winter sale')
    expect(value.value).toBe('Winter sale')
  })

  it('turns a checkbox field on and off', async () => {
    const { wrapper, value } = mountField({ type: 'checkbox', label: 'Show' }, false)
    await wrapper.find('[role="switch"]').trigger('click')
    expect(value.value).toBe(true)
  })

  it('header and paragraph fields only show their text and never set a value', () => {
    const h = mountField({ type: 'header', label: 'Promo' }, undefined)
    expect(h.wrapper.find('h4').text()).toBe('Promo')
    expect(h.wrapper.find('input').exists()).toBe(false)
    expect(h.value.value).toBeUndefined()
    const p = mountField({ type: 'paragraph', label: 'Shown under the menu' }, undefined)
    expect(p.wrapper.find('p').text()).toBe('Shown under the menu')
    expect(p.wrapper.find('textarea').exists()).toBe(false)
  })

  it('css fields render a code textarea; Tab inserts two spaces', async () => {
    const { wrapper, value } = mountField({ type: 'css', label: 'Custom CSS', max: 5000, group: 'advanced' }, '.a{}')
    expect(wrapper.findComponent(CssInput).exists()).toBe(true)
    const area = wrapper.find('textarea')
    expect(area.element.value).toBe('.a{}')
    expect(wrapper.text()).toContain('5000')
    area.element.selectionStart = area.element.selectionEnd = 0
    await area.trigger('keydown', { key: 'Tab' })
    expect(value.value).toBe('  .a{}')
  })

  it('html fields render a textarea with the safety note', async () => {
    const { wrapper, value } = mountField({ type: 'html', label: 'HTML', max: 20000 }, '<p>x</p>')
    const area = wrapper.find('textarea')
    expect(area.exists()).toBe(true)
    await area.setValue('<div>y</div>')
    expect(value.value).toBe('<div>y</div>')
    expect(wrapper.find('.hint-empty').exists()).toBe(true)
  })

  it('url fields use the link picker and still allow typing', async () => {
    const { wrapper, value } = mountField({ type: 'url', label: 'Link' }, '/collections/all')
    expect(wrapper.findComponent(LinkPicker).exists()).toBe(true)
    const input = wrapper.find('input')
    expect(input.element.value).toBe('/collections/all')
    await input.setValue('https://example.com/a')
    expect(value.value).toBe('https://example.com/a')
  })
})

describe('field groups', () => {
  const fields: Record<string, Field> = {
    heading: { type: 'text', label: 'Heading' },
    divider: { type: 'header', label: 'Layout' },
    scheme: { type: 'select', label: 'Scheme', group: 'style' },
    custom_css: { type: 'css', label: 'CSS', group: 'advanced' },
    video: { type: 'url', label: 'Video', visible_if: { media: ['video'] } },
  }
  it('splits content, "模块样式" and "高级" fields and applies visible_if', () => {
    const g = groupFields(fields, { media: 'image' })
    expect(g.content.map(([k]) => k)).toEqual(['heading', 'divider'])
    expect(g.style.map(([k]) => k)).toEqual(['scheme'])
    expect(g.advanced.map(([k]) => k)).toEqual(['custom_css'])
    expect(groupFields(fields, { media: 'video' }).content.map(([k]) => k)).toEqual(['heading', 'divider', 'video'])
  })
  it('new sections never store display-only fields and start with an empty block list', () => {
    const schema = { sections: { x: { label: 'X', on: ['home'], fields } } } as unknown as ThemeSchema
    const s = newSection(schema, 'x')
    expect(Object.keys(s.settings)).toEqual(['heading', 'scheme', 'custom_css', 'video'])
    expect(s.blocks).toEqual([])
  })
})
