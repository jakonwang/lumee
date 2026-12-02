<script setup lang="ts">
/**
 * AI 店长 › 审批: what the manager asked to do and waits for you (tools set to "approve"). Each request shows what it will
 * change; approve runs it at once, reject can carry a note the manager reads next time. Unanswered requests expire.
 */
import { computed, onMounted, ref } from 'vue'
import { NButton, NCheckbox, NEmpty, NInput, NSelect, NSpin, NSwitch, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'
import ManagerHead from './ManagerHead.vue'
import ApprovalPreview from './ApprovalPreview.vue'
import { areaLabel, toolLabel, when, type Action } from './labels'
import { useDecide } from './useOperator'

const message = useMessage()
const { busy, send } = useDecide()
const rows = ref<Action[]>([])
const loading = ref(true)
const area = ref('')
const showExpired = ref(false)
const selected = ref<number[]>([])
const notes = ref<Record<number, string>>({})
const rejectOpen = ref<number | null>(null)
const bulkBusy = ref(false)

async function load() {
  loading.value = true
  try {
    rows.value = (await http.get('/operator/approvals', { params: showExpired.value ? { expired: 1 } : {} })).data.data
    selected.value = selected.value.filter((id) => rows.value.some((r) => r.id === id && r.status === 'pending'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(load)

const pending = computed(() => rows.value.filter((r) => r.status === 'pending'))
const areaOptions = computed(() => [{ label: t('全部范围'), value: '' },
  ...[...new Set(rows.value.map((r) => r.area ?? ''))].filter(Boolean).map((a) => ({ label: areaLabel(a), value: a }))])
const shown = computed(() => rows.value.filter((r) => !area.value || r.area === area.value))
const shownPending = computed(() => shown.value.filter((r) => r.status === 'pending'))
const allChecked = computed(() => shownPending.value.length > 0 && shownPending.value.every((r) => selected.value.includes(r.id)))
function toggleAll(on: boolean) {
  selected.value = on ? shownPending.value.map((r) => r.id) : []
}
function toggle(id: number, on: boolean) {
  selected.value = on ? [...selected.value, id] : selected.value.filter((x) => x !== id)
}

function settle(d: Action) {
  rows.value = rows.value.filter((x) => x.id !== d.id)
  selected.value = selected.value.filter((x) => x !== d.id)
}
async function approve(a: Action) {
  const d = await send(a, 'approve')
  if (d) settle(d)
}
async function reject(a: Action) {
  const d = await send(a, 'reject', notes.value[a.id])
  if (d) {
    settle(d)
    rejectOpen.value = null
  }
}
async function approveSelected() {
  bulkBusy.value = true
  let ok = 0
  let failed = 0
  for (const id of [...selected.value]) {
    try {
      const d: Action = (await http.post(`/operator/actions/${id}/approve`)).data.data
      settle(d)
      if (d.status === 'ok') ok++
      else failed++
    } catch {
      failed++
    }
  }
  bulkBusy.value = false
  message[failed ? 'warning' : 'success'](failed ? t('已批准 {0} 项，{1} 项没做成', [ok, failed]) : t('已批准 {0} 项', [ok]))
  if (failed) load()
}
</script>

<template>
  <div class="page">
    <ManagerHead :title="t('审批')" :count="pending.length"
      :sub="t('需要审批的工具不会自己动手，而是把要做的事放在这里。批准后立即执行；不批准时写下理由，AI 店长下次会参考。')" />

    <div class="toolbar">
      <NSelect v-model:value="area" :options="areaOptions" size="small" class="filter" />
      <label class="switch"><NSwitch v-model:value="showExpired" size="small" @update:value="load" /> <span>{{ t('显示已过期') }}</span></label>
      <div class="spacer" />
      <NButton type="primary" size="small" :disabled="!selected.length" :loading="bulkBusy" @click="approveSelected">{{ t('批准所选（{0}）', [selected.length]) }}</NButton>
    </div>

    <div v-if="loading" class="center"><NSpin /></div>
    <NEmpty v-else-if="!shown.length" :description="t('没有等你审批的操作')" class="empty" />
    <div v-else class="table" role="table">
      <div class="tr th" role="row">
        <div class="c-check"><NCheckbox :checked="allChecked" :disabled="!shownPending.length" @update:checked="toggleAll" /></div>
        <div>{{ t('操作') }}</div>
        <div>{{ t('会做什么') }}</div>
        <div class="c-act" />
      </div>
      <div v-for="a in shown" :key="a.id" :class="['tr', { expired: a.status !== 'pending' }]" role="row">
        <div class="c-check"><NCheckbox v-if="a.status === 'pending'" :checked="selected.includes(a.id)" @update:checked="(v: boolean) => toggle(a.id, v)" /></div>
        <div class="c-what">
          <strong>{{ toolLabel(a.tool, a.label) }}</strong>
          <span class="muted">{{ areaLabel(a.area) }} · {{ when(a.created_at) }}<template v-if="a.status !== 'pending'"> · {{ t('审批已过期') }}</template></span>
          <p v-if="a.reason" class="reason">{{ a.reason }}</p>
        </div>
        <ApprovalPreview :action="a" />
        <div class="c-act">
          <template v-if="a.status === 'pending'">
            <NButton size="small" type="primary" :loading="busy === a.id" @click="approve(a)">{{ t('批准') }}</NButton>
            <NButton v-if="rejectOpen !== a.id" size="small" @click="rejectOpen = a.id">{{ t('不批准') }}</NButton>
            <div v-else class="reject">
              <NInput v-model:value="notes[a.id]" size="small" type="textarea" :autosize="{ minRows: 2, maxRows: 4 }" maxlength="500" :placeholder="t('理由（可选，AI 店长下次会参考）')" />
              <div class="reject-row">
                <NButton size="tiny" quaternary @click="rejectOpen = null">{{ t('取消') }}</NButton>
                <NButton size="tiny" :loading="busy === a.id" @click="reject(a)">{{ t('确认不批准') }}</NButton>
              </div>
            </div>
          </template>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped src="./manager.css"></style>
<style scoped>
.toolbar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.filter { width: 180px; }
.switch { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: var(--ink-muted); }
.spacer { flex: 1; }
.empty { padding: 48px 0; }
.table { border: 1px solid var(--border); border-radius: 12px; background: #fff; overflow: hidden; }
.tr { display: grid; grid-template-columns: 44px minmax(180px, 1fr) minmax(0, 1.6fr) 170px; gap: 16px; padding: 16px; border-top: 1px solid var(--border); align-items: start; }
.tr:first-child { border-top: 0; }
.th { padding: 10px 16px; font-size: 12px; color: var(--ink-muted); background: #fafafa; align-items: center; }
.tr.expired { opacity: .5; }
.c-what { display: grid; gap: 4px; min-width: 0; font-size: 13px; }
.reason { margin: 4px 0 0; color: var(--ink); line-height: 1.5; }
.c-act { display: flex; flex-direction: column; gap: 6px; align-items: stretch; }
.reject { display: grid; gap: 6px; }
.reject-row { display: flex; justify-content: flex-end; gap: 4px; }
@media (max-width: 900px) {
  .tr { grid-template-columns: 32px minmax(0, 1fr); }
  .tr > :nth-child(3), .tr > :nth-child(4) { grid-column: 2; }
  .th > :nth-child(3), .th > :nth-child(4) { display: none; }
}
</style>
