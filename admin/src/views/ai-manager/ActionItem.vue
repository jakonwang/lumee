<script setup lang="ts">
/** One thing the AI 店长 did (or asked to do): what, why, the outcome, a link to the result, and Undo / Approve. */
import { RouterLink } from 'vue-router'
import { NButton } from 'naive-ui'
import { t } from '@/i18n'
import { actionLabel, detailOf, linkOf, toolLabel, when, type Action } from './labels'
import { useDecide } from './useOperator'

const props = defineProps<{ action: Action; showTime?: boolean }>()
const emit = defineEmits<{ update: [Action] }>()
const { busy, send, undo } = useDecide()

async function approve() {
  const d = await send(props.action, 'approve')
  if (d) emit('update', d)
}
async function reverse() {
  const d = await undo(props.action, toolLabel(props.action.tool, props.action.label))
  if (d) emit('update', d)
}
</script>

<template>
  <li :class="['act', action.status]">
    <span class="dot" />
    <div class="act-main">
      <div>
        <strong>{{ toolLabel(action.tool, action.label) }}</strong>
        <span class="state"> {{ actionLabel(action) }}</span>
        <span v-if="showTime" class="muted"> · {{ when(action.created_at) }}</span>
      </div>
      <div v-if="action.reason" class="reason">{{ action.reason }}</div>
      <div v-if="detailOf(action)" class="muted">{{ detailOf(action) }}</div>
    </div>
    <div class="act-side">
      <RouterLink v-if="linkOf(action)" :to="{ name: linkOf(action)!.name, params: linkOf(action)!.params }" class="go">{{ linkOf(action)!.label }}</RouterLink>
      <NButton v-if="action.can_undo" size="tiny" quaternary :loading="busy === action.id" @click="reverse">{{ t('撤销') }}</NButton>
      <NButton v-if="action.status === 'pending'" size="tiny" type="primary" :loading="busy === action.id" @click="approve">{{ t('批准') }}</NButton>
    </div>
  </li>
</template>

<style scoped src="./manager.css"></style>
<style scoped>
.act { display: flex; gap: 10px; align-items: flex-start; padding: 10px 0; border-top: 1px solid var(--border); font-size: 13px; list-style: none; }
.act:first-child { border-top: 0; }
.dot { width: 8px; height: 8px; border-radius: 50%; margin-top: 6px; flex: none; background: var(--border); }
.act.ok .dot { background: var(--brand-500); }
.act.pending .dot { background: var(--brand-50); border: 1px solid var(--brand-500); }
.act-main { flex: 1; min-width: 0; display: grid; gap: 2px; }
.state { font-size: 12px; color: var(--ink-muted); }
.act.ok .state, .act.pending .state { color: var(--brand-700); }
.act.undone .act-main { text-decoration: line-through; color: var(--ink-muted); }
.reason { color: var(--ink); }
.act-side { display: flex; flex-direction: column; align-items: flex-end; gap: 4px; }
</style>
