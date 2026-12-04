/**
 * Typing text straight into the preview (contract K5): the preview posts
 * {type:'lumee:inline-edit', sectionId, blockId, field, value}; the editor checks it against the page being
 * designed and the schema, then sets the value. Pure functions, unit-tested.
 */
import type { Field, Section, ThemeConfig, ThemeSchema } from '@/api/theme'
import { placeSections } from './blocks'

export const INLINE_DEFAULT_MAX = 500
const FIELD_RE = /^[a-z0-9_]{1,40}$/

export interface InlineEditMessage { type: 'lumee:inline-edit'; sectionId: string; blockId: string | null; field: string; value: string }

/**
 * A field typed into in the preview, with the values the preview has shown for it since the last save the
 * preview caught up with (the last one is the newest); the section isn't rendered again for these values
 */
export interface InlinePending { sectionId: string; blockId: string | null; field: string; values: string[] }

export interface InlineEditResult { ok: boolean; sectionId?: string; blockId?: string | null; field?: string; value?: string; changed?: boolean }

/** Is this a well-formed inline-edit message? */
export function isInlineEditMessage(msg: unknown): msg is InlineEditMessage {
  if (!msg || typeof msg !== 'object') return false
  const m = msg as Record<string, unknown>
  return m.type === 'lumee:inline-edit'
    && typeof m.sectionId === 'string' && m.sectionId !== ''
    && (m.blockId === null || m.blockId === undefined || typeof m.blockId === 'string')
    && typeof m.field === 'string' && FIELD_RE.test(m.field)
    && typeof m.value === 'string'
}

/** The value as the field may hold it: newlines removed for a single-line field, at most `max` characters */
export function clampInlineValue(field: Pick<Field, 'type' | 'max'>, value: string): string {
  let v = String(value ?? '').replace(/\r\n?/g, '\n')
  if (field.type === 'text') v = v.replace(/\n+/g, ' ')
  const max = typeof field.max === 'number' && field.max > 0 ? field.max : INLINE_DEFAULT_MAX
  const chars = Array.from(v)
  return chars.length > max ? chars.slice(0, max).join('') : v
}

/** Find the section / block and the schema field an inline edit is for (null = not allowed) */
function target(config: ThemeConfig, place: string, schema: ThemeSchema, m: InlineEditMessage) {
  const section: Section | undefined = placeSections(config, place).find((s) => s.id === m.sectionId)
  if (!section) return null
  const def = schema.sections?.[section.type]
  if (!def) return null
  let holder: Record<string, unknown> = section.settings
  let field: Field | undefined
  if (m.blockId) {
    const block = (section.blocks ?? []).find((b) => b.id === m.blockId)
    if (!block) return null
    field = def.blocks?.[block.type]?.fields?.[m.field]
    block.settings ??= {}
    holder = block.settings
  } else {
    field = def.fields?.[m.field]
  }
  if (!field || (field.type !== 'text' && field.type !== 'textarea')) return null
  section.settings ??= {}
  return { section, holder: m.blockId ? holder : section.settings, field }
}

/**
 * Apply an inline edit to the config (in place). Only text / textarea fields of a section on `place` (or of
 * one of its blocks) are accepted; the value is clamped to the field's max (default 500)
 */
export function applyInlineEdit(config: ThemeConfig | null | undefined, place: string, schema: ThemeSchema | null | undefined, msg: unknown): InlineEditResult {
  if (!config || !schema || !isInlineEditMessage(msg)) return { ok: false }
  const found = target(config, place, schema, msg)
  if (!found) return { ok: false }
  const value = clampInlineValue(found.field, msg.value)
  const changed = found.holder[msg.field] !== value
  if (changed) found.holder[msg.field] = value
  return { ok: true, sectionId: found.section.id, blockId: msg.blockId ?? null, field: msg.field, value, changed }
}

const json = (v: unknown) => JSON.stringify(v ?? null)

function fieldHolder(section: Section | undefined, blockId: string | null): Record<string, unknown> | undefined {
  if (!section) return undefined
  if (!blockId) return section.settings
  return section.blocks?.find((b) => b.id === blockId)?.settings
}

/**
 * Of the sections a save changed (changedSectionIds), drop those whose only change is text typed into the
 * preview: the preview shows it already, and rendering the section again would move the caret
 */
export function skipInlineEdited(changed: string[], prev: ThemeConfig | null | undefined, next: ThemeConfig | null | undefined, place: string, pending: InlinePending[]): string[] {
  if (!pending.length || !prev || !next) return changed
  const before = placeSections(prev, place)
  const after = placeSections(next, place)
  return changed.filter((id) => {
    const edits = pending.filter((p) => p.sectionId === id)
    if (!edits.length) return true
    const a = before.find((s) => s.id === id)
    const b = after.find((s) => s.id === id)
    if (!a || !b) return true
    const copy = JSON.parse(JSON.stringify(b)) as Section
    for (const e of edits) {
      const now = fieldHolder(copy, e.blockId)
      if (!now || typeof now[e.field] !== 'string' || !e.values.includes(now[e.field] as string)) return true   // changed elsewhere (undo, the sidebar): render it
      const old = fieldHolder(a, e.blockId)
      if (!old) return true
      if (old[e.field] === undefined) delete now[e.field]
      else now[e.field] = old[e.field]
    }
    return json(copy) !== json(a)
  })
}

/** Record an accepted inline edit (one entry per field; at most 50 remembered values) */
export function addInlinePending(pending: InlinePending[], r: InlineEditResult): InlinePending[] {
  if (!r.ok || !r.sectionId || !r.field || r.value === undefined) return pending
  const blockId = r.blockId ?? null
  const i = pending.findIndex((p) => p.sectionId === r.sectionId && p.blockId === blockId && p.field === r.field)
  if (i < 0) return [...pending, { sectionId: r.sectionId, blockId, field: r.field, values: [r.value] }]
  const values = [...pending[i]!.values.filter((v) => v !== r.value), r.value].slice(-50)
  return pending.map((p, j) => (j === i ? { ...p, values } : p))
}

/** Edits whose newest value the saved snapshot contains are done with (the preview and the config agree) */
export function settleInlinePending(pending: InlinePending[], snap: ThemeConfig | null | undefined, place: string): InlinePending[] {
  if (!snap) return pending
  const list = placeSections(snap, place)
  return pending.filter((p) => fieldHolder(list.find((s) => s.id === p.sectionId), p.blockId)?.[p.field] !== p.values[p.values.length - 1])
}
