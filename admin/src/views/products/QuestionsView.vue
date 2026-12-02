<script setup lang="ts">
/**
 * Products › 商品问答: shoppers' public questions from product pages. Answer them (or start from an AI draft built
 * from the product's own facts), publish or hide, bulk actions. Published answers show on the product page and are
 * emailed to the asker once. The AI store manager can answer too (AI 店长 › answer_questions).
 */
import { computed, h, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import {
  NAlert, NButton, NCard, NDataTable, NInput, NModal, NSpace, NTab, NTabs, NTag, useDialog, useMessage,
  type DataTableColumns, type DataTableRowKey,
} from 'naive-ui'
import EmptyState from '@/components/EmptyState.vue'
import { http, errorMessage } from '@/api/http'
import { formatDate } from '@/api/orders'
import { t } from '@/i18n'

interface Question {
  id: number
  product: { id: number; title: string; handle: string } | null
  name: string
  email: string | null
  locale: string | null
  question: string
  answer: string | null
  answered_by: 'user' | 'ai' | null
  status: 'pending' | 'published' | 'hidden'
  helpful: number
  answered_at: string | null
  notified: boolean
  created_at: string
}
type Tab = 'unanswered' | Question['status'] | 'all'

const message = useMessage()
const dialog = useDialog()
const loading = ref(true)
const rows = ref<Question[]>([])
const counts = ref<Record<string, number>>({})
const tab = ref<Tab>('unanswered')
const q = ref('')
const checked = ref<DataTableRowKey[]>([])
const pagination = reactive({ page: 1, pageSize: 20, itemCount: 0 })

const statusMeta = computed(() => ({
  pending: { label: t('待发布'), type: 'warning' as const },
  published: { label: t('已发布'), type: 'success' as const },
  hidden: { label: t('已隐藏'), type: 'default' as const },
}))

async function load(page = 1) {
  loading.value = true
  try {
    const { data } = await http.get('/product-questions', {
      params: { page, status: tab.value === 'all' ? undefined : tab.value, q: q.value || undefined },
    })
    rows.value = data.data
    counts.value = data.counts
    pagination.page = data.meta.current_page
    pagination.itemCount = data.meta.total
    checked.value = []
  } finally {
    loading.value = false
  }
}

let timer: number | undefined
watch(tab, () => load())
watch(q, () => { clearTimeout(timer); timer = window.setTimeout(() => load(), 300) })

async function setStatus(r: Question, status: Question['status']) {
  try {
    await http.patch(`/product-questions/${r.id}`, { status })
    message.success(status === 'published' ? t('已发布') : t('已隐藏'))
    load(pagination.page)
  } catch (e) {
    message.error(errorMessage(e))
  }
}

function remove(r: Question) {
  dialog.warning({
    title: t('删除这个问题？'), content: t('删除后无法恢复。'),
    positiveText: t('删除'), negativeText: t('取消'),
    onPositiveClick: async () => {
      await http.delete(`/product-questions/${r.id}`)
      message.success(t('已删除'))
      load(pagination.page)
    },
  })
}

async function bulk(action: 'publish' | 'hide' | 'delete') {
  const run = async () => {
    const { data } = await http.post('/product-questions/bulk', { ids: checked.value, action })
    message.success(t('已处理 {0} 个问题', [data.affected]))
    load(pagination.page)
  }
  if (action === 'delete') {
    dialog.warning({ title: t('删除选中的 {0} 个问题？', [checked.value.length]), positiveText: t('删除'), negativeText: t('取消'), onPositiveClick: run })
  } else {
    await run()
  }
}

// Answer editor
const editing = ref<Question | null>(null)
const answerText = ref('')
const questionText = ref('')
const saving = ref(false)
const drafting = ref(false)
const draftNotes = ref<string[]>([])
const draftUnsure = ref(false)
function openAnswer(r: Question) {
  editing.value = r
  answerText.value = r.answer ?? ''
  questionText.value = r.question
  draftNotes.value = []
  draftUnsure.value = false
}
async function aiDraft() {
  if (!editing.value) return
  drafting.value = true
  try {
    const { data } = await http.post(`/product-questions/${editing.value.id}/draft`)
    answerText.value = data.data.answer
    draftNotes.value = data.data.notes
    draftUnsure.value = !data.data.confident
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    drafting.value = false
  }
}
async function saveAnswer(publish: boolean) {
  if (!editing.value) return
  if (publish && !answerText.value.trim()) return message.warning(t('先填写回答再发布'))
  saving.value = true
  try {
    await http.patch(`/product-questions/${editing.value.id}`, {
      question: questionText.value.trim() || undefined,
      answer: answerText.value,
      status: publish ? 'published' : 'pending',
    })
    message.success(publish ? t('回答已发布，提问人会收到邮件') : t('已保存为草稿'))
    editing.value = null
    load(pagination.page)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}

const columns = computed<DataTableColumns<Question>>(() => [
  { type: 'selection' },
  {
    title: t('问题与回答'), key: 'question', minWidth: 360,
    render: (r) => h('div', { class: 'qa' }, [
      h('div', { class: 'qa-top' }, [
        h('strong', r.name),
        r.locale ? h(NTag, { size: 'tiny', bordered: false }, () => r.locale!.toUpperCase()) : null,
        r.email ? h('span', { class: 'muted' }, r.email) : null,
      ]),
      h('div', { class: 'qa-q' }, r.question),
      r.answer
        ? h('div', { class: 'qa-a' }, [
          h('strong', r.answered_by === 'ai' ? t('AI 店长回答：') : t('你的回答：')),
          r.answer,
        ])
        : h('div', { class: 'muted' }, t('还没有回答')),
    ]),
  },
  {
    title: t('商品'), key: 'product', width: 180,
    render: (r) => r.product ? h(RouterLink, { to: { name: 'product-edit', params: { id: r.product.id } }, class: 'plink' }, () => r.product!.title) : '—',
  },
  {
    title: t('状态'), key: 'status', width: 110,
    render: (r) => h('div', { class: 'st' }, [
      h(NTag, { size: 'small', bordered: false, type: statusMeta.value[r.status].type }, () => statusMeta.value[r.status].label),
      r.helpful ? h('span', { class: 'muted' }, t('{0} 人觉得有用', [r.helpful])) : null,
    ]),
  },
  { title: t('提问时间'), key: 'created_at', width: 150, render: (r) => formatDate(r.created_at) },
  {
    title: '', key: 'actions', width: 220,
    render: (r) => h(NSpace, { size: 4 }, () => [
      h(NButton, { size: 'tiny', type: r.answer ? 'default' : 'primary', secondary: !!r.answer, onClick: () => openAnswer(r) }, () => (r.answer ? t('改回答') : t('回答'))),
      r.answer && r.status !== 'published' ? h(NButton, { size: 'tiny', onClick: () => setStatus(r, 'published') }, () => t('发布')) : null,
      r.status !== 'hidden' ? h(NButton, { size: 'tiny', quaternary: true, onClick: () => setStatus(r, 'hidden') }, () => t('隐藏')) : null,
      h(NButton, { size: 'tiny', quaternary: true, type: 'error', onClick: () => remove(r) }, () => t('删除')),
    ]),
  },
])

onMounted(() => load())
</script>

<template>
  <div class="page">
    <div class="head">
      <div>
        <div class="eyebrow">Products</div>
        <h1 class="page-title">{{ t('商品问答') }}</h1>
        <p class="page-sub">{{ t('买家在商品页提的问题。回答并发布后会显示在商品页（带 FAQ 结构化数据，有助于搜索排名），并发邮件告诉提问人。') }}</p>
      </div>
      <RouterLink :to="{ name: 'ai-manager' }"><NButton quaternary>{{ t('让 AI 店长回答') }}</NButton></RouterLink>
    </div>

    <NCard content-style="padding: 0">
      <div class="toolbar">
        <NTabs v-model:value="tab" type="line" size="small" style="flex: 1">
          <NTab name="unanswered">{{ t('待回答') }} <span class="count">{{ counts.unanswered ?? 0 }}</span></NTab>
          <NTab name="pending">{{ t('待发布') }} <span class="count">{{ counts.pending ?? 0 }}</span></NTab>
          <NTab name="published">{{ t('已发布') }} <span class="count">{{ counts.published ?? 0 }}</span></NTab>
          <NTab name="hidden">{{ t('已隐藏') }}</NTab>
          <NTab name="all">{{ t('全部') }}</NTab>
        </NTabs>
        <NInput v-model:value="q" :placeholder="t('搜索问题、回答、提问人')" clearable size="small" style="width: 240px" />
      </div>
      <div v-if="checked.length" class="bulk">
        <span>{{ t('已选 {0} 个', [checked.length]) }}</span>
        <NButton size="small" type="primary" @click="bulk('publish')">{{ t('发布') }}</NButton>
        <NButton size="small" @click="bulk('hide')">{{ t('隐藏') }}</NButton>
        <NButton size="small" quaternary type="error" @click="bulk('delete')">{{ t('删除') }}</NButton>
      </div>
      <NDataTable
        v-model:checked-row-keys="checked"
        remote
        :columns="columns"
        :data="rows"
        :row-key="(r: Question) => r.id"
        :loading="loading"
        :bordered="false"
        :pagination="pagination"
        :scroll-x="1000"
        @update:page="load"
      >
        <template #empty>
          <EmptyState v-if="!q && tab === 'unanswered'" :title="t('没有待回答的问题')" :text="t('买家的新问题会出现在这里。')" />
          <EmptyState v-else :title="t('没有符合条件的问题')" :text="t('换个关键词，或切换到「全部」看看。')" />
        </template>
      </NDataTable>
    </NCard>

    <NModal :show="!!editing" preset="card" :title="t('回答问题')" style="max-width: 620px" @update:show="(v: boolean) => { if (!v) editing = null }">
      <template v-if="editing">
        <div class="label">{{ t('问题') }} · {{ editing.product?.title }}</div>
        <NInput v-model:value="questionText" type="textarea" :autosize="{ minRows: 2, maxRows: 6 }" maxlength="1000" />
        <div class="label-row">
          <span class="label">{{ t('回答') }}</span>
          <NButton size="tiny" secondary type="primary" :loading="drafting" @click="aiDraft">{{ t('AI 起草回答') }}</NButton>
        </div>
        <NInput v-model:value="answerText" type="textarea" :autosize="{ minRows: 4, maxRows: 12 }" maxlength="3000" show-count :placeholder="t('回答会公开显示在商品页')" />
        <NAlert v-if="draftUnsure || draftNotes.length" type="warning" :bordered="false" style="margin-top: 10px">
          <div v-if="draftUnsure">{{ t('商品资料里找不到确切答案，AI 写的是“我们会确认”的回复。建议补充商品资料后再回答。') }}</div>
          <ul v-if="draftNotes.length" class="notes"><li v-for="(n, i) in draftNotes" :key="i">{{ n }}</li></ul>
        </NAlert>
        <p class="muted">{{ t('AI 只根据商品描述、规格参数、材质保养和认证起草，请检查后再发布。') }}</p>
      </template>
      <template #footer>
        <NSpace justify="end">
          <NButton @click="editing = null">{{ t('取消') }}</NButton>
          <NButton :loading="saving" @click="saveAnswer(false)">{{ t('存为草稿') }}</NButton>
          <NButton type="primary" :loading="saving" @click="saveAnswer(true)">{{ t('发布回答') }}</NButton>
        </NSpace>
      </template>
    </NModal>
  </div>
</template>

<style scoped>
.page { display: grid; gap: 16px; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.page-title { margin: 0; }
.page-sub { margin: 4px 0 0; }
.toolbar { display: flex; align-items: center; gap: 12px; padding: 8px 16px 0; flex-wrap: wrap; }
.count { color: var(--ink-muted); font-size: 12px; margin-left: 2px; }
.bulk { display: flex; align-items: center; gap: 8px; padding: 10px 16px; background: var(--surface-muted); font-size: 13px; }
:deep(.qa) { display: grid; gap: 4px; font-size: 13px; line-height: 1.6; }
:deep(.qa-top) { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
:deep(.qa-q) { font-weight: 600; white-space: pre-line; color: var(--ink); }
:deep(.qa-a) { margin-top: 2px; padding: 6px 10px; background: var(--surface-muted); border-radius: 8px; white-space: pre-line; }
:deep(.st) { display: grid; gap: 4px; justify-items: start; }
:deep(.muted) { color: var(--ink-muted); font-size: 12px; }
:deep(.plink) { color: inherit; }
.label { font-size: 13px; margin: 0 0 6px; color: var(--ink-muted); }
.label-row { display: flex; justify-content: space-between; align-items: center; margin: 14px 0 6px; }
.label-row .label { margin: 0; }
.muted { color: var(--ink-muted); font-size: 12px; margin: 10px 0 0; }
.notes { margin: 6px 0 0; padding-left: 18px; }
</style>
