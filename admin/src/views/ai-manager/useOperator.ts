/** AI 店长 console: loading the manager's state and deciding on its actions (approve / reject / undo), shared by the tabs. */
import { ref } from 'vue'
import { useDialog, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'
import type { Action, Overview } from './labels'

export function useOperator() {
  const message = useMessage()
  const data = ref<Overview | null>(null)
  const loading = ref(true)

  async function load(params: Record<string, string> = {}) {
    try {
      data.value = (await http.get('/operator', { params })).data
    } catch (e) {
      message.error(errorMessage(e))
    } finally {
      loading.value = false
    }
  }

  return { data, loading, load }
}

/** Approve, reject (with an optional note for the AI) or undo one action; resolves with the updated action, or null. */
export function useDecide() {
  const message = useMessage()
  const dialog = useDialog()
  const busy = ref<number | null>(null)

  async function send(a: Action, verb: 'approve' | 'reject' | 'undo', note?: string | null): Promise<Action | null> {
    busy.value = a.id
    try {
      const d: Action = (await http.post(`/operator/actions/${a.id}/${verb}`, verb === 'reject' ? { note: note || null } : {})).data.data
      if (verb === 'approve') message[d.status === 'ok' ? 'success' : 'error'](d.status === 'ok' ? t('已批准并执行') : t('已批准，但没做成：{0}', [String(d.result?.error ?? '')]))
      else message.success(verb === 'reject' ? t('已拒绝，AI 店长下次会看到你的理由') : t('已撤销'))
      return d
    } catch (e) {
      message.error(errorMessage(e))
      return null
    } finally {
      busy.value = null
    }
  }

  /** Undo asks first: it reverses a change in the live store */
  function undo(a: Action, label: string): Promise<Action | null> {
    return new Promise((resolve) => {
      dialog.create({
        showIcon: false,
        title: t('撤销这项操作？'),
        content: t('「{0}」会被恢复到 AI 店长操作之前的状态。', [label]),
        positiveText: t('撤销'),
        negativeText: t('取消'),
        onPositiveClick: async () => resolve(await send(a, 'undo')),
        onNegativeClick: () => resolve(null),
        onClose: () => resolve(null),
      })
    })
  }

  return { busy, send, undo }
}
