/**
 * Alternate product / collection templates (contract K3): "product.gift" holds its own section list in
 * config.templates and its name in config.template_names. Pure functions on the draft config, unit-tested.
 */
import type { Section, TemplateVariantInfo, ThemeConfig } from '@/api/theme'
import { cloneBlocks, sectionId } from './blocks'
import { t } from '@/i18n'

export type VariantBase = 'product' | 'collection'
export const VARIANT_BASES: VariantBase[] = ['product', 'collection']
export const MAX_VARIANTS = 20
export const SUFFIX_RE = /^[a-z0-9][a-z0-9_-]{0,29}$/
const NAME_MAX = 60

export function isVariantBase(kind: string | null | undefined): kind is VariantBase {
  return kind === 'product' || kind === 'collection'
}

/** "product.gift" → { base: 'product', suffix: 'gift' }; null for anything else */
export function parseVariantKey(key: string): { base: VariantBase; suffix: string } | null {
  const dot = key.indexOf('.')
  if (dot < 0) return null
  const base = key.slice(0, dot)
  const suffix = key.slice(dot + 1)
  if (!isVariantBase(base) || !SUFFIX_RE.test(suffix) || suffix === 'default') return null
  return { base, suffix }
}

/** The variant keys of one base in the config, in config order */
export function variantKeys(config: ThemeConfig | null | undefined, base: VariantBase): string[] {
  return Object.keys(config?.templates ?? {}).filter((k) => parseVariantKey(k)?.base === base)
}

export function variantCount(config: ThemeConfig | null | undefined, base: VariantBase): number {
  return variantKeys(config, base).length
}

/** A plain-text template name: tags stripped, trimmed, at most 60 characters */
export function cleanName(name: string): string {
  return Array.from(String(name ?? '').replace(/<[^>]*>/g, '').replace(/\s+/g, ' ').trim()).slice(0, NAME_MAX).join('').trim()
}

/**
 * The suffix for a new template from its name: an ASCII slug (lowercase, other characters → "-", at most 30);
 * t1, t2, … when the slug is empty, reserved ("default") or already taken
 */
export function suffixFromName(name: string, taken: Iterable<string> = []): string {
  const used = new Set(taken)
  const slug = String(name ?? '').normalize('NFKD').replace(/[̀-ͯ]/g, '').toLowerCase()
    .replace(/[^a-z0-9]+/g, '-').replace(/^-+/, '').slice(0, 30).replace(/-+$/, '')
  if (slug && slug !== 'default' && SUFFIX_RE.test(slug) && !used.has(slug)) return slug
  for (let n = 1; ; n++) if (!used.has(`t${n}`)) return `t${n}`
}

/** Copies of a section list with fresh section and block ids */
export function cloneSections(list: Section[] | undefined): Section[] {
  return (list ?? []).map((s) => ({ ...JSON.parse(JSON.stringify(s)) as Section, id: sectionId(s.type), blocks: cloneBlocks(s.blocks) }))
}

export type VariantResult = { ok: true; key: string; suffix: string } | { ok: false; reason: string }

/**
 * A new template of `base`, copied from the base template ("default") or from another template key
 * ("product.gift"), named `name`
 */
export function createVariant(config: ThemeConfig, base: VariantBase, name: string, from: 'default' | string = 'default'): VariantResult {
  if (variantCount(config, base) >= MAX_VARIANTS) return { ok: false, reason: t('每种页面最多 {0} 个模板', [MAX_VARIANTS]) }
  const fromKey = from === 'default' || from === base ? base : from
  if (fromKey !== base && parseVariantKey(fromKey)?.base !== base) return { ok: false, reason: t('找不到要复制的模板') }
  const taken = variantKeys(config, base).map((k) => k.slice(base.length + 1))
  const suffix = suffixFromName(cleanName(name), taken)
  const key = `${base}.${suffix}`
  config.templates ??= {}
  config.templates[key] = cloneSections(config.templates[fromKey])
  config.template_names = { ...(config.template_names ?? {}), [key]: cleanName(name) || suffix }
  return { ok: true, key, suffix }
}

/** Rename a template (the key stays); false when it isn't a template in the config */
export function renameVariant(config: ThemeConfig, key: string, name: string): boolean {
  const v = parseVariantKey(key)
  if (!v || !config.templates?.[key]) return false
  config.template_names = { ...(config.template_names ?? {}), [key]: cleanName(name) || v.suffix }
  return true
}

/** Delete a template: its sections and its name. Products / collections using it fall back to the default template */
export function deleteVariant(config: ThemeConfig, key: string): boolean {
  if (!parseVariantKey(key) || !config.templates || !(key in config.templates)) return false
  delete config.templates[key]
  if (config.template_names) {
    const names = { ...config.template_names }
    delete names[key]
    config.template_names = names
  }
  return true
}

/** The name of a template ("Gift box"), its suffix when unnamed */
export function variantName(config: ThemeConfig | null | undefined, key: string): string {
  return config?.template_names?.[key] || parseVariantKey(key)?.suffix || key
}

/**
 * Options of the 「主题模板」 picker on a product / collection: the default template ('' = null), the
 * templates of the live theme (unpublished ones tagged), and the assigned one when it no longer exists
 */
export function templatePickerOptions(variants: TemplateVariantInfo[], current: string | null | undefined): { label: string; value: string }[] {
  const out = [{ label: t('默认模板'), value: '' }]
  for (const v of variants) out.push({ label: v.published ? v.name || v.suffix : `${v.name || v.suffix}${t('（未发布）')}`, value: v.suffix })
  if (current && !variants.some((v) => v.suffix === current)) out.push({ label: t('{0}（已删除，使用默认模板）', [current]), value: current })
  return out
}
