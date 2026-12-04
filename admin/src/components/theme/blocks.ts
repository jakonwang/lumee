/**
 * Section / region blocks in the theme editor (contract C1): creating, limits, moving, titles, and which
 * sections of the preview need rendering again after a save. Pure functions, unit-tested.
 */
import { fieldDefaults, stripHtml, LIVE_SETTING_GROUPS, type Block, type BlockDef, type Field, type SavedSection, type Section, type StyleKit, type ThemeConfig, type ThemeSchema } from '@/api/theme'
import { t } from '@/i18n'

/** What can hold blocks: a section type or a header / footer region */
export interface BlockHost {
  blocks?: Record<string, BlockDef>
  min_blocks?: number
  max_blocks?: number
  default_blocks?: { type: string; settings?: Record<string, unknown> }[]
}

export const DEFAULT_MAX_BLOCKS = 12
const ID_RE = /^[a-z0-9_-]{1,40}$/

/**
 * The value a new section / block starts with: `new_default` when the field has one (contract K2: only for
 * sections created from now on), otherwise `default`; a deep copy, null when neither is set
 */
export function fieldDefault(field: Pick<Field, 'default' | 'new_default'>): unknown {
  const v = field.new_default !== undefined ? field.new_default : field.default
  return v === undefined ? null : JSON.parse(JSON.stringify(v))
}

/** A new section id `{type}-{6 random}` */
export function sectionId(type: string): string {
  return `${type.replace(/[^a-z0-9_-]/g, '').slice(0, 33) || 'section'}-${randomSuffix()}`
}

/** A section from the store library (K4), ready to insert: deep copy, new section and block ids, enabled */
export function sectionFromSaved(saved: Pick<SavedSection, 'section'>): Section {
  const src = JSON.parse(JSON.stringify(saved.section ?? {})) as SavedSection['section']
  const type = String(src.type ?? '')
  const blocks = cloneBlocks(Array.isArray(src.blocks) ? src.blocks : []).map((b) => ({ ...b, enabled: b.enabled !== false, settings: b.settings ?? {} }))
  return { id: sectionId(type), type, enabled: true, settings: src.settings && typeof src.settings === 'object' ? src.settings : {}, blocks: ensureBlockIds(blocks) }
}

export function hasBlocks(host: BlockHost | null | undefined): boolean {
  return !!host?.blocks && Object.keys(host.blocks).length > 0
}

function randomSuffix(): string {
  const chars = 'abcdefghijklmnopqrstuvwxyz0123456789'
  let s = ''
  for (let i = 0; i < 6; i++) s += chars[Math.floor(Math.random() * chars.length)]
  return s
}

/** A new block id `{type}-{6 random}`, unique among `taken` */
export function blockId(type: string, taken: Iterable<string> = []): string {
  const used = new Set(taken)
  const base = type.replace(/[^a-z0-9_-]/g, '').slice(0, 33) || 'block'
  let id = `${base}-${randomSuffix()}`
  while (used.has(id)) id = `${base}-${randomSuffix()}`
  return id
}

/** A block of this type with its field defaults */
export function newBlock(def: BlockDef, type: string, existing: Block[] = []): Block {
  return { id: blockId(type, existing.map((b) => b.id)), type, enabled: true, settings: fieldDefaults(def.fields ?? {}) }
}

/** The blocks a new section starts with: ids `{type}-{n}` (n counts per type, from 1) */
export function defaultBlocks(host: BlockHost | null | undefined): Block[] {
  if (!host?.blocks) return []
  const count: Record<string, number> = {}
  const out: Block[] = []
  for (const d of host.default_blocks ?? []) {
    const def = host.blocks[d.type]
    if (!def) continue
    count[d.type] = (count[d.type] ?? 0) + 1
    const settings = { ...fieldDefaults(def.fields ?? {}) }
    for (const [k, v] of Object.entries(d.settings ?? {})) if (k in (def.fields ?? {})) settings[k] = JSON.parse(JSON.stringify(v))
    out.push({ id: `${d.type}-${count[d.type]}`, type: d.type, enabled: true, settings })
  }
  return out
}

export interface Check { ok: boolean; reason: string }
const yes: Check = { ok: true, reason: '' }

export function maxBlocks(host: BlockHost | null | undefined): number {
  return host?.max_blocks ?? DEFAULT_MAX_BLOCKS
}

/** Can another block of this type be added? (type limit and the section's max_blocks) */
export function canAddBlock(host: BlockHost | null | undefined, blocks: Block[], type: string): Check {
  const def = host?.blocks?.[type]
  if (!def) return { ok: false, reason: t('这个模块不能添加这种内容') }
  const max = maxBlocks(host)
  if (blocks.length >= max) return { ok: false, reason: t('最多 {0} 个子内容', [max]) }
  if (def.limit !== undefined && blocks.filter((b) => b.type === type).length >= def.limit) {
    return { ok: false, reason: t('「{0}」最多 {1} 个', [def.label, def.limit]) }
  }
  return yes
}

/** Can this block be deleted? Required ones never; none below min_blocks */
export function canRemoveBlock(host: BlockHost | null | undefined, blocks: Block[], block: Block): Check {
  if (host?.blocks?.[block.type]?.required) return { ok: false, reason: t('必需的内容，不能删除') }
  const min = host?.min_blocks ?? 0
  if (blocks.length <= min) return { ok: false, reason: t('至少保留 {0} 个子内容', [min]) }
  return yes
}

/** Can this block be hidden? Required ones stay visible */
export function canHideBlock(host: BlockHost | null | undefined, block: Block): Check {
  if (host?.blocks?.[block.type]?.required) return { ok: false, reason: t('必需的内容，不能隐藏') }
  return yes
}

/** Copy a block (new id) right after it; returns the copy, or the reason it can't be copied */
export function duplicateBlock(host: BlockHost | null | undefined, blocks: Block[], index: number): Block | Check {
  const src = blocks[index]
  if (!src) return { ok: false, reason: '' }
  const check = canAddBlock(host, blocks, src.type)
  if (!check.ok) return check
  const copy: Block = { ...JSON.parse(JSON.stringify(src)) as Block, id: blockId(src.type, blocks.map((b) => b.id)) }
  blocks.splice(index + 1, 0, copy)
  return copy
}

/** Move an item inside the list (in place); out-of-range moves do nothing */
export function moveBlock<T>(list: T[], from: number, to: number): T[] {
  if (from === to || from < 0 || from >= list.length || to < 0 || to >= list.length) return list
  const [moved] = list.splice(from, 1)
  list.splice(to, 0, moved!)
  return list
}

/** Copies of a section's blocks with new ids (duplicating a section) */
export function cloneBlocks(blocks: Block[] | undefined): Block[] {
  const out: Block[] = []
  for (const b of blocks ?? []) out.push({ ...JSON.parse(JSON.stringify(b)) as Block, id: blockId(b.type, out.map((x) => x.id)) })
  return out
}

/** Give a block list valid, unique ids (in place) */
export function ensureBlockIds(blocks: Block[]): Block[] {
  const seen = new Set<string>()
  for (const b of blocks) {
    if (!ID_RE.test(b.id ?? '') || seen.has(b.id)) b.id = blockId(b.type, seen)
    seen.add(b.id)
  }
  return blocks
}

/**
 * The name of a block in the editor tree: its title field (rich text stripped), the lookup's name for
 * ids (products / pictures), or "{label} {n}" (n = position among the blocks of that type)
 */
export function blockTitle(def: BlockDef | undefined, block: Block, n = 1, lookup?: (field: string, value: unknown) => string | undefined): string {
  const key = def?.title_field
  if (key) {
    const v = block.settings?.[key]
    const looked = lookup?.(key, v)
    if (looked) return looked
    if (typeof v === 'string') {
      const text = stripHtml(v)
      if (text) return text.length > 60 ? text.slice(0, 59) + '…' : text
    }
  }
  return `${def?.label ?? block.type} ${n}`
}

/** The sections of one place: home, a page template ("product") or a landing page ("page:12") */
export function placeSections(c: ThemeConfig | null | undefined, place: string): Section[] {
  if (!c) return []
  if (place === 'home') return c.sections ?? []
  if (place.startsWith('page:')) return c.pages?.[place.slice(5)] ?? []
  return c.templates?.[place] ?? []
}

const json = (v: unknown) => JSON.stringify(v ?? null)

/**
 * What a saved change means for the preview of `place`: the ids of the sections to render again
 * ("header" / "footer" for their settings or regions), [] when nothing shown changed, or "structure"
 * when the page needs a full reload (sections added / removed / moved / shown / hidden, a non-live settings
 * group, or more than 3 sections changed).
 */
export function changedSectionIds(prev: ThemeConfig | null | undefined, next: ThemeConfig | null | undefined, place: string, live: string[] = LIVE_SETTING_GROUPS): string[] | 'structure' {
  if (!prev || !next) return 'structure'
  const ids = new Set<string>()
  const groups = new Set([...Object.keys(prev.settings ?? {}), ...Object.keys(next.settings ?? {})])
  for (const g of groups) {
    if (live.includes(g) || json(prev.settings?.[g]) === json(next.settings?.[g])) continue
    if (g === 'header' || g === 'footer') ids.add(g)
    else return 'structure'
  }
  for (const r of ['header', 'footer'] as const) {
    if (json(prev.regions?.[r]) !== json(next.regions?.[r])) ids.add(r)
  }
  const a = placeSections(prev, place)
  const b = placeSections(next, place)
  const shape = (l: Section[]) => json(l.map((s) => [s.id, s.type, s.enabled !== false]))
  if (shape(a) !== shape(b)) return 'structure'
  b.forEach((s, i) => {
    const old = a[i]!
    if (s.enabled === false) return   // not on the page
    if (json(old.settings) !== json(s.settings) || json(old.blocks ?? []) !== json(s.blocks ?? [])) ids.add(s.id)
  })
  if (ids.size > 3) return 'structure'
  return [...ids]
}


// ── Theme styles and style kits (K6): "group.field" => value, or a list of candidates (the first the theme offers) ──

/** The value a style would set on this field, or undefined when the field doesn't take any of its candidates */
function styleValue(field: Field, want: string | string[]): unknown {
  const candidates = Array.isArray(want) ? want : [want]
  if (field.type === 'select') return candidates.find((v) => !!field.options && v in field.options)
  return candidates[0]
}

/** Apply a style's settings that exist in the schema (selects only to one of their options); returns how many were set */
export function applyStyleSettings(schema: ThemeSchema, config: ThemeConfig, settings: StyleKit['settings']): number {
  let n = 0
  for (const [path, want] of Object.entries(settings ?? {})) {
    const [g, k] = path.split('.')
    const field = g && k ? schema.settings?.[g]?.fields?.[k] : undefined
    if (!field) continue
    const value = styleValue(field, want)
    if (value === undefined) continue
    config.settings[g!] ??= {}
    config.settings[g!]![k!] = value
    n++
  }
  return n
}

/** Is this style the current look: every setting it can apply equals the current value (and it applies at least one) */
export function styleIsActive(schema: ThemeSchema | null | undefined, config: ThemeConfig | null | undefined, settings: StyleKit['settings']): boolean {
  if (!schema || !config) return false
  let n = 0
  for (const [path, want] of Object.entries(settings ?? {})) {
    const [g, k] = path.split('.')
    const field = g && k ? schema.settings?.[g]?.fields?.[k] : undefined
    if (!field) continue
    const value = styleValue(field, want)
    if (value === undefined) continue
    n++
    const current = config.settings?.[g!]?.[k!]
    if (String(current ?? '').toLowerCase() !== String(value ?? '').toLowerCase()) return false
  }
  return n > 0
}

/** Up to four colours of a style, for its swatch dots ("colors.*" settings) */
export function styleDots(settings: StyleKit['settings']): string[] {
  return Object.entries(settings ?? {})
    .filter(([k, v]) => k.startsWith('colors.') && typeof v === 'string' && /^#[0-9a-f]{3,8}$/i.test(v))
    .map(([, v]) => v as string)
    .slice(0, 4)
}
