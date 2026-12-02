<script setup lang="ts">
/**
 * AI 店长 › 对话: talk to the store manager. It answers from the store's real numbers and makes changes with the same
 * tools, limits and permissions as its scheduled runs; changes show as chips under its answer (open, undo, or approve
 * the ones waiting for approval). The reply is written on the server: the page polls while the manager is thinking.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { NButton, NIcon, NInput, NSpin, useMessage } from 'naive-ui'
import { AddOutline, ChatbubblesOutline } from '@vicons/ionicons5'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'
import ManagerHead from './ManagerHead.vue'
import { actionLabel, detailOf, linkOf, toolLabel, usd, when, type Action } from './labels'
import { useDecide } from './useOperator'

interface Block { type: 'text' | 'tool_use' | 'tool_result'; text?: string; error?: boolean; name?: string; action_id?: number | null; status?: string; summary?: string }
interface Message { id: number; role: 'user' | 'assistant' | 'tool'; content: Block[]; created_at: string }
interface Chat { id: number; title: string | null; created_at: string; cost_usd: number; actions_count: number; status: 'thinking' | 'idle' | 'failed'; error: string | null }
interface Thread extends Chat { messages: Message[]; actions: Action[] }

const route = useRoute()
const router = useRouter()
const message = useMessage()
const { busy, send: decide, undo } = useDecide()
const chats = ref<Chat[]>([])
const thread = ref<Thread | null>(null)
const loadingList = ref(true)
const loadingThread = ref(false)
const draft = ref('')
const sending = ref(false)
const scroller = ref<HTMLElement | null>(null)
let poll: ReturnType<typeof setTimeout> | undefined

const currentId = computed(() => Number(route.query.c) || null)
const thinking = computed(() => thread.value?.status === 'thinking')
const suggestions = [t('这周哪些商品该补货？'), t('把美国站价格调到 50% 毛利以上'), t('回复本周的差评草稿'), t('下周黑五怎么准备？')]

async function loadList() {
  try {
    chats.value = (await http.get('/operator/chats')).data.data
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loadingList.value = false
  }
}
async function loadThread(id: number, quiet = false) {
  clearTimeout(poll)
  if (!quiet) loadingThread.value = true
  try {
    const d: Thread = (await http.get(`/operator/chats/${id}`)).data.data
    if (currentId.value !== id) return
    const grew = d.messages.length !== (thread.value?.id === id ? thread.value.messages.length : -1)
    thread.value = d
    const i = chats.value.findIndex((c) => c.id === id)
    if (i >= 0) chats.value[i] = { ...chats.value[i], status: d.status, cost_usd: d.cost_usd, actions_count: d.actions_count }
    if (grew) scrollDown()
    if (d.status === 'thinking') poll = setTimeout(() => loadThread(id, true), 2000)
  } catch (e) {
    if (!quiet) message.error(errorMessage(e))
  } finally {
    loadingThread.value = false
  }
}
watch(currentId, (id) => {
  if (id) loadThread(id)
  else { clearTimeout(poll); thread.value = null }
})
onMounted(async () => {
  await loadList()
  if (currentId.value) loadThread(currentId.value)
})
onBeforeUnmount(() => clearTimeout(poll))

function open(id: number | null) {
  router.replace({ name: 'ai-manager-chat', query: id ? { c: String(id) } : {} })
}
async function scrollDown() {
  await nextTick()
  scroller.value?.scrollTo({ top: scroller.value.scrollHeight, behavior: 'smooth' })
}

async function submit(text = draft.value) {
  const body = text.trim()
  if (!body || sending.value || thinking.value) return
  sending.value = true
  try {
    if (!currentId.value) {
      const chat: Chat = (await http.post('/operator/chats', { message: body })).data.data
      chats.value.unshift(chat)
      draft.value = ''
      open(chat.id)
    } else {
      const id = currentId.value
      await http.post(`/operator/chats/${id}/messages`, { message: body })
      draft.value = ''
      if (thread.value) {   // show the message right away; the poll brings the reply
        thread.value.messages.push({ id: -Date.now(), role: 'user', content: [{ type: 'text', text: body }], created_at: new Date().toISOString() })
        thread.value.status = 'thinking'
        scrollDown()
      }
      loadThread(id, true)
    }
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    sending.value = false
  }
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
    e.preventDefault()
    submit()
  }
}

// ---- rendering ----

/** Paragraphs and "- " / "1. " lists only; text is rendered as text (never as HTML) */
type Piece = { kind: 'p'; text: string } | { kind: 'ul' | 'ol'; items: string[] }
function pieces(text: string): Piece[] {
  const out: Piece[] = []
  for (const chunk of text.replace(/\r/g, '').split(/\n{2,}/)) {
    const lines = chunk.split('\n').filter((l) => l.trim() !== '')
    let para: string[] = []
    const flush = () => { if (para.length) out.push({ kind: 'p', text: para.join('\n') }); para = [] }
    for (const line of lines) {
      const ul = line.match(/^\s*[-*•]\s+(.*)$/)
      const ol = line.match(/^\s*\d+[.)、]\s*(.*)$/)
      const kind = ul ? 'ul' : ol ? 'ol' : null
      if (!kind) { para.push(line); continue }
      flush()
      const last = out[out.length - 1]
      const item = (ul ?? ol)![1].replace(/\*\*(.+?)\*\*/g, '$1')
      if (last && last.kind === kind) last.items.push(item)
      else out.push({ kind, items: [item] })
    }
    flush()
  }
  return out.map((p) => (p.kind === 'p' ? { ...p, text: p.text.replace(/\*\*(.+?)\*\*/g, '$1') } : p))
}
const textOf = (m: Message) => m.content.filter((b) => b.type === 'text').map((b) => b.text ?? '').join('\n\n')
const failed = (m: Message) => m.content.some((b) => b.type === 'text' && b.error)
const actionById = computed(() => new Map((thread.value?.actions ?? []).map((a) => [a.id, a])))
/** The changes made in this answer: one chip each (read tools are not shown here) */
function chipsOf(m: Message): Action[] {
  return m.content.filter((b) => b.type === 'tool_use' && b.action_id).map((b) => actionById.value.get(b.action_id!)).filter((a): a is Action => !!a)
}
/** "Looked at: products, stock by location" */
function lookedAt(m: Message): string {
  const names = [...new Set(m.content.filter((b) => b.type === 'tool_result' && !b.summary?.startsWith('blocked')).map((b) => b.name ?? ''))]
  const reads = names.filter((n) => !(thread.value?.actions ?? []).some((a) => a.tool === n))
  return reads.map((n) => toolLabel(n)).join('、')
}
function replace(d: Action) {
  if (!thread.value) return
  const i = thread.value.actions.findIndex((a) => a.id === d.id)
  if (i >= 0) thread.value.actions[i] = d
}
async function chip(a: Action, verb: 'approve' | 'reject' | 'undo') {
  const d = verb === 'undo' ? await undo(a, toolLabel(a.tool, a.label)) : await decide(a, verb)
  if (d) replace(d)
}
</script>

<template>
  <div class="page fill">
    <ManagerHead :title="t('和 AI 店长对话')" :sub="t('像和店长聊天一样问数据、布置任务。它用和每天运行时一样的工具、上限和权限做事：需要审批的操作会进入审批队列，做过的事都记在工作日志里，可以撤销。')" />

    <div class="chat fill-body">
      <aside class="list">
        <NButton block @click="open(null)"><template #icon><NIcon><AddOutline /></NIcon></template>{{ t('新对话') }}</NButton>
        <div v-if="loadingList" class="center small"><NSpin size="small" /></div>
        <ul v-else class="convs">
          <li v-for="c in chats" :key="c.id">
            <button :class="['conv', { on: c.id === currentId }]" @click="open(c.id)">
              <span class="conv-title">{{ c.title || t('对话') }}</span>
              <span class="muted">{{ when(c.created_at) }}<template v-if="c.actions_count"> · {{ t('{0} 项操作', [c.actions_count]) }}</template><template v-if="c.status === 'thinking'"> · {{ t('回复中') }}</template></span>
            </button>
          </li>
          <li v-if="!chats.length" class="muted empty-list">{{ t('还没有对话') }}</li>
        </ul>
      </aside>

      <section class="thread">
        <div ref="scroller" class="scroll">
          <div v-if="loadingThread" class="center"><NSpin /></div>
          <div v-else-if="!thread" class="welcome">
            <NIcon :size="36" class="welcome-icon"><ChatbubblesOutline /></NIcon>
            <h2>{{ t('今天想让店长做什么？') }}</h2>
            <p class="muted">{{ t('它能看到店铺的销量、库存、评论、订单和广告数据，也能直接动手：改价、补货、促销、回复评论、改文案……') }}</p>
            <div class="suggest">
              <button v-for="s in suggestions" :key="s" class="chip-btn" :disabled="sending" @click="submit(s)">{{ s }}</button>
            </div>
          </div>
          <template v-else>
            <template v-for="m in thread.messages" :key="m.id">
              <div v-if="m.role === 'user'" class="msg user">
                <div class="bubble">{{ textOf(m) }}</div>
              </div>
              <div v-else-if="m.role === 'tool' && lookedAt(m)" class="looked muted">{{ t('查看了：{0}', [lookedAt(m)]) }}</div>
              <div v-else-if="m.role === 'assistant'" class="msg bot">
                <div class="avatar">AI</div>
                <div class="bot-body">
                  <div :class="['bubble', { failed: failed(m) }]">
                    <template v-for="(p, i) in pieces(textOf(m))" :key="i">
                      <p v-if="p.kind === 'p'">{{ p.text }}</p>
                      <ul v-else-if="p.kind === 'ul'"><li v-for="(it, j) in p.items" :key="j">{{ it }}</li></ul>
                      <ol v-else><li v-for="(it, j) in p.items" :key="j">{{ it }}</li></ol>
                    </template>
                  </div>
                  <div v-if="chipsOf(m).length" class="chips">
                    <div v-for="a in chipsOf(m)" :key="a.id" :class="['chip', a.status]">
                      <span class="chip-text"><strong>{{ toolLabel(a.tool, a.label) }}</strong><template v-if="detailOf(a)"> · {{ detailOf(a) }}</template> <span class="chip-state">{{ actionLabel(a) }}</span></span>
                      <RouterLink v-if="linkOf(a)" :to="{ name: linkOf(a)!.name, params: linkOf(a)!.params }" class="go">{{ linkOf(a)!.label }}</RouterLink>
                      <template v-if="a.status === 'pending'">
                        <NButton size="tiny" :loading="busy === a.id" @click="chip(a, 'reject')">{{ t('不批准') }}</NButton>
                        <NButton size="tiny" type="primary" :loading="busy === a.id" @click="chip(a, 'approve')">{{ t('批准') }}</NButton>
                      </template>
                      <NButton v-if="a.can_undo" size="tiny" quaternary :loading="busy === a.id" @click="chip(a, 'undo')">{{ t('撤销') }}</NButton>
                    </div>
                  </div>
                </div>
              </div>
            </template>
            <div v-if="thinking" class="msg bot">
              <div class="avatar">AI</div>
              <div class="bubble typing" :aria-label="t('AI 店长正在思考')"><span /><span /><span /></div>
            </div>
          </template>
        </div>

        <div class="composer">
          <div v-if="thread && !thinking && !thread.messages.length" class="suggest small">
            <button v-for="s in suggestions" :key="s" class="chip-btn" @click="submit(s)">{{ s }}</button>
          </div>
          <NInput v-model:value="draft" type="textarea" :autosize="{ minRows: 2, maxRows: 8 }" maxlength="4000"
            :placeholder="t('问数据或布置任务，Ctrl + Enter 发送')" :disabled="thinking" @keydown="onKey" />
          <div class="composer-foot">
            <span class="muted">{{ thread ? t('这段对话已花费 {0}', [usd(thread.cost_usd)]) : t('每条消息最多花费 $0.50，计入每月 AI 预算') }}</span>
            <NButton type="primary" :loading="sending" :disabled="!draft.trim() || thinking" @click="submit()">{{ thinking ? t('回复中…') : t('发送') }}</NButton>
          </div>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped src="./manager.css"></style>
<style scoped>
.chat { display: grid; grid-template-columns: 260px minmax(0, 1fr); gap: 16px; }
.list { display: flex; flex-direction: column; gap: 10px; min-height: 0; }
.convs { list-style: none; margin: 0; padding: 0; overflow-y: auto; display: grid; gap: 2px; align-content: start; }
.conv { width: 100%; text-align: left; background: none; border: 1px solid transparent; border-radius: 8px; padding: 9px 10px; cursor: pointer; display: grid; gap: 2px; font: inherit; color: inherit; }
.conv:hover { background: var(--brand-50); }
.conv.on { background: var(--brand-50); border-color: var(--brand-500); }
.conv-title { font-size: 13px; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.empty-list { padding: 8px 10px; }
.thread { display: flex; flex-direction: column; border: 1px solid var(--border); border-radius: 12px; background: #fff; min-height: 0; overflow: hidden; }
.scroll { flex: 1; overflow-y: auto; padding: 24px; display: flex; flex-direction: column; gap: 14px; }
.welcome { margin: auto; text-align: center; max-width: 520px; display: grid; gap: 8px; justify-items: center; }
.welcome h2 { margin: 4px 0 0; font-size: 18px; }
.welcome p { margin: 0; font-size: 13px; line-height: 1.6; }
.welcome-icon { color: var(--brand-600, #0E8A5F); }
.suggest { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; margin-top: 12px; }
.suggest.small { justify-content: flex-start; margin: 0 0 8px; }
.chip-btn { border: 1px solid var(--border); background: #fff; border-radius: 999px; padding: 6px 14px; font: inherit; font-size: 13px; cursor: pointer; color: var(--ink); }
.chip-btn:hover:not(:disabled) { border-color: var(--brand-500); color: var(--brand-700); background: var(--brand-50); }
.msg { display: flex; gap: 10px; max-width: 86%; }
.msg.user { align-self: flex-end; }
.msg.user .bubble { background: var(--brand-50); border: 1px solid var(--brand-500); white-space: pre-wrap; }
.msg.bot { align-self: flex-start; }
.avatar { width: 28px; height: 28px; border-radius: 50%; flex: none; display: grid; place-items: center; font-size: 11px; font-weight: 700; color: #fff; background: var(--brand-600, #0E8A5F); }
.bot-body { display: grid; gap: 8px; min-width: 0; }
.bubble { border: 1px solid var(--border); border-radius: 12px; padding: 10px 14px; font-size: 14px; line-height: 1.65; word-break: break-word; }
.bubble p { margin: 0 0 8px; white-space: pre-wrap; }
.bubble p:last-child, .bubble ul:last-child, .bubble ol:last-child { margin-bottom: 0; }
.bubble ul, .bubble ol { margin: 0 0 8px; padding-left: 20px; }
.bubble.failed { color: var(--ink-muted); background: #fafafa; }
.looked { align-self: flex-start; margin-left: 38px; }
.chips { display: grid; gap: 6px; }
.chip { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; border: 1px solid var(--border); border-radius: 8px; padding: 6px 10px; font-size: 13px; background: #fff; }
.chip.ok { border-color: var(--brand-500); }
.chip.pending { border-color: var(--brand-500); background: var(--brand-50); }
.chip.undone .chip-text { text-decoration: line-through; color: var(--ink-muted); }
.chip-text { flex: 1; min-width: 0; }
.chip-state { font-size: 12px; color: var(--ink-muted); }
.chip.ok .chip-state, .chip.pending .chip-state { color: var(--brand-700); }
.typing { display: flex; gap: 4px; align-items: center; padding: 14px 16px; }
.typing span { width: 6px; height: 6px; border-radius: 50%; background: var(--brand-500); animation: blink 1.2s infinite ease-in-out; }
.typing span:nth-child(2) { animation-delay: .2s; }
.typing span:nth-child(3) { animation-delay: .4s; }
@keyframes blink { 0%, 80%, 100% { opacity: .25; } 40% { opacity: 1; } }
.composer { border-top: 1px solid var(--border); padding: 14px 16px; display: grid; gap: 8px; }
.composer-foot { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
@media (max-width: 900px) {
  .chat { grid-template-columns: 1fr; height: auto; }
  .list { max-height: 220px; }
  .thread { height: 70vh; }
  .msg { max-width: 100%; }
}
</style>
