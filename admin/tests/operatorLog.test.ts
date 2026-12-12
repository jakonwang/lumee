import { describe, expect, it } from 'vitest'
import { logRows, type Run } from '../src/views/ai-manager/labels'

const run = (id: number, over: Partial<Run> = {}): Run => ({
  id, trigger: 'schedule', kind: 'hourly', title: null, status: 'done', summary: '没有发现异常。', plan: [], actions_count: 0, turns: 0,
  web_searches: 0, cost_usd: 0, error: null, created_at: `2026-12-12T${String(id).padStart(2, '0')}:05:00Z`, finished_at: null, ...over,
})

describe('AI manager log rows', () => {
  it('folds quiet hourly checks in a row into one row, newest first', () => {
    const rows = logRows([run(12), run(11), run(10), run(9)])
    expect(rows).toHaveLength(1)
    expect(rows[0]!.run.id).toBe(12)
    expect(rows[0]!.runs.map((r) => r.id)).toEqual([12, 11, 10, 9])
  })

  it('keeps apart checks that asked the AI, failed, said something else, or are not hourly', () => {
    const rows = logRows([
      run(12), run(11, { turns: 2, summary: '处理了 1 个订单' }), run(10), run(9, { summary: '异常和之前检查时一样' }),
      run(8, { error: '有 1 项检查出错没有完成' }), run(7, { kind: 'daily', turns: 5 }), run(6), run(5),
    ])
    expect(rows.map((r) => r.runs.map((x) => x.id))).toEqual([[12], [11], [10], [9], [8], [7], [6, 5]])
  })
})
