import { describe, expect, it } from 'vitest'
import {
  FEATURES, MAX_COMPARE, featureLabel, featuresOf, filterPresets, layoutOptions, loadFavorites, saveFavorites, sortPresets, toggleKey,
  type LibraryPreset,
} from '../src/components/theme/templateLibrary'

const p = (key: string, over: Partial<LibraryPreset> = {}): LibraryPreset => ({
  key, name: key, industry: 'jewelry', description: '', theme: 'luxe', layout: 'Luxe', blocks: ['hero', 'featured_products', 'newsletter'], ...over,
})
const presets = [
  p('gold', { name: '金饰 · Aurum', blocks: ['hero', 'testimonials', 'faq'] }),
  p('rush', { name: '快时尚 · Rush', industry: 'fashion', theme: 'bold', layout: 'Bold', blocks: ['hero', 'flash_sale', 'product_tabs'] }),
  p('hero1', { name: '单品 · Hero', industry: 'scenes', theme: 'fresh', layout: 'Fresh', blocks: ['hero', 'featured_product', 'comparison_table', 'faq'], is_new: true }),
  p('noel', { name: '圣诞 · Noel', industry: 'scenes', blocks: ['hero', 'gift_guide', 'promo_grid', 'testimonials'], is_new: true }),
]
const ctx = { recommended: ['rush'], favorites: ['noel'], industries: { jewelry: '珠宝饰品', fashion: '服装鞋包', scenes: '场景专题' } }
const none = { industry: 'all', theme: '', features: [] as string[], query: '' }
const keys = (list: LibraryPreset[]) => list.map((x) => x.key)

describe('template library', () => {
  it('reads a design\'s features from its home blocks, in a fixed order', () => {
    expect(featuresOf(p('x', { blocks: ['faq', 'editorial_slideshow', 'slideshow', 'hero', 'unknown_block'] }))).toEqual(['slideshow', 'faq'])
    expect(featuresOf(p('x', { blocks: ['hero'] }))).toEqual([])
    for (const f of FEATURES) expect(featureLabel(f)).not.toBe(f)   // every feature has a name
    expect(new Set(FEATURES).size).toBe(FEATURES.length)
  })

  it('filters by industry, recommended, favourites, layout, features and words', () => {
    expect(keys(filterPresets(presets, none, ctx))).toEqual(['gold', 'rush', 'hero1', 'noel'])
    expect(keys(filterPresets(presets, { ...none, industry: 'scenes' }, ctx))).toEqual(['hero1', 'noel'])
    expect(keys(filterPresets(presets, { ...none, industry: 'recommended' }, ctx))).toEqual(['rush'])
    expect(keys(filterPresets(presets, { ...none, industry: 'favorites' }, ctx))).toEqual(['noel'])
    expect(keys(filterPresets(presets, { ...none, theme: 'luxe' }, ctx))).toEqual(['gold', 'noel'])
    expect(keys(filterPresets(presets, { ...none, features: ['faq'] }, ctx))).toEqual(['gold', 'hero1'])
    expect(keys(filterPresets(presets, { ...none, features: ['faq', 'comparison'] }, ctx))).toEqual(['hero1'])   // all of them
    expect(keys(filterPresets(presets, { ...none, industry: 'scenes', theme: 'luxe', features: ['gift_guide'] }, ctx))).toEqual(['noel'])
    expect(keys(filterPresets(presets, { ...none, query: ' RUSH ' }, ctx))).toEqual(['rush'])
    expect(keys(filterPresets(presets, { ...none, query: '场景专题' }, ctx))).toEqual(['hero1', 'noel'])   // the industry's name
    expect(keys(filterPresets(presets, { ...none, query: featureLabel('countdown') }, ctx))).toEqual(['rush'])   // a feature's name
    expect(filterPresets(presets, { ...none, query: 'nothing like this' }, ctx)).toEqual([])
  })

  it('sorts without losing the library order', () => {
    const order = { recommended: ['rush'], newest: ['noel', 'hero1'] }
    expect(keys(sortPresets(presets, 'recommended', order))).toEqual(['rush', 'gold', 'hero1', 'noel'])
    expect(keys(sortPresets(presets, 'newest', order))).toEqual(['noel', 'hero1', 'gold', 'rush'])
    expect(keys(sortPresets(presets, 'name', order))).toHaveLength(4)
    expect(keys(presets)).toEqual(['gold', 'rush', 'hero1', 'noel'])   // the input is not reordered
  })

  it('lists the layouts in use with their counts', () => {
    expect(layoutOptions(presets)).toEqual([{ key: 'luxe', label: 'Luxe', count: 2 }, { key: 'bold', label: 'Bold', count: 1 }, { key: 'fresh', label: 'Fresh', count: 1 }])
  })

  it('keeps favourites per store and survives broken storage', () => {
    const data: Record<string, string> = {}
    const storage = { getItem: (k: string) => data[k] ?? null, setItem: (k: string, v: string) => { data[k] = v } }
    expect(loadFavorites(7, storage)).toEqual([])
    saveFavorites(7, ['gold', 'noel'], storage)
    expect(loadFavorites(7, storage)).toEqual(['gold', 'noel'])
    expect(loadFavorites(8, storage)).toEqual([])   // another store
    data.lumee_template_favs_7 = '{not json'
    expect(loadFavorites(7, storage)).toEqual([])
    data.lumee_template_favs_7 = '["a", 3, null, "b"]'
    expect(loadFavorites(7, storage)).toEqual(['a', 'b'])
    expect(() => saveFavorites(7, ['x'], { setItem: () => { throw new Error('full') } })).not.toThrow()
  })

  it('toggles keys and caps the compare list', () => {
    expect(toggleKey(['a'], 'b')).toEqual(['a', 'b'])
    expect(toggleKey(['a', 'b'], 'a')).toEqual(['b'])
    const full = ['a', 'b', 'c']
    expect(full).toHaveLength(MAX_COMPARE)
    expect(toggleKey(full, 'd', MAX_COMPARE)).toEqual(full)       // over the limit: not added
    expect(toggleKey(full, 'b', MAX_COMPARE)).toEqual(['a', 'c'])  // removing still works
  })
})
