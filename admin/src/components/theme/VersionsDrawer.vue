<script setup lang="ts">
/**
 * Version history: "草稿" (automatic snapshots while editing and manual checkpoints with a note) and
 * "已发布" (one per publish). Any version can be put back into the draft.
 */
import { ref, watch } from 'vue'
import { NButton, NDrawer, NDrawerContent, NEmpty, NInput, NSpin, NTab, NTabs, NTag, useDialog, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { formatDate } from '@/api/orders'
import { createCheckpoint, listVersions, type ThemeResponse, type ThemeVersion, type VersionKind } from '@/api/theme'
import { t } from '@/i18n'

const show = defineModel<boolean>('show', { required: true })
const props = defineProps<{
  themeId: number
  marketId: number | null
  marketName: string | null
  /** Save pending edits first (checkpoint and restore use the saved draft) */
  beforeAction?: () => Promise<void>
}>()
const emit = defineEmits<{ restored: [data: ThemeResponse] }>()
const dialog = useDialog()
const message = useMessage()

const kind = ref<VersionKind>('draft')
const rows = ref<ThemeVersion[]>([])
const loading = ref(false)
const note = ref('')
const saving = ref(false)

async function load() {
  loading.value = true
  try {
    rows.value = await listVersions(props.themeId, props.marketId, kind.value)
  } catch (e) {
    rows.value = []
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}
watch(show, (v) => { if (v) { note.value = ''; load() } })
watch(kind, load)

function sourceLabel(v: ThemeVersion): string {
  if (v.source === 'autosave') return t('自动保存')
  if (v.source === 'checkpoint') return t('存档')
  return t('发布')
}

async function checkpoint() {
  saving.value = true
  try {
    await props.beforeAction?.()
    await createCheckpoint(props.themeId, props.marketId, note.value.slice(0, 120))
    note.value = ''
    message.success(t('已存档当前草稿'))
    if (kind.value === 'draft') await load()
    else kind.value = 'draft'
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}

function restore(v: ThemeVersion) {
  dialog.info({
    title: t('恢复到 {0} 的版本？', [formatDate(v.created_at)]),
    content: kind.value === 'draft'
      ? t('当前草稿会被这个存档替换（需要的话先存档当前草稿），确认无误后再点「发布」。')
      : t('这个版本会放进草稿，确认无误后再点「发布」。'),
    positiveText: t('恢复到草稿'),
    negativeText: t('取消'),
    onPositiveClick: async () => {
      try {
        await props.beforeAction?.()
        const { data } = await http.post<ThemeResponse>(`/theme/versions/${v.id}/restore`)
        emit('restored', data)
        message.success(t('已恢复到草稿，发布后生效'))
        await load()
      } catch (e) {
        message.error(errorMessage(e))
      }
    },
  })
}
</script>

<template>
  <NDrawer v-model:show="show" :width="400" placement="right">
    <NDrawerContent :title="marketName ? t('历史版本 · {0}', [marketName]) : t('历史版本 · 主站点')" closable>
      <NTabs v-model:value="kind" type="line" size="small">
        <NTab name="draft">{{ t('草稿') }}</NTab>
        <NTab name="published">{{ t('已发布') }}</NTab>
      </NTabs>

      <div v-if="kind === 'draft'" class="cp">
        <NInput v-model:value="note" size="small" :maxlength="120" clearable :placeholder="t('备注（可选），例如：黑五首页定稿')" :aria-label="t('存档备注')" />
        <NButton size="small" type="primary" secondary :loading="saving" @click="checkpoint">{{ t('存档当前草稿') }}</NButton>
      </div>
      <p class="hint">{{ kind === 'draft'
        ? t('编辑时每 10 分钟自动保存一份（最近 20 份），也可以手动存档（最近 20 份）。恢复不会影响线上店铺。')
        : t('每次发布都会保存一个版本（最近 30 个）。恢复的版本先放进草稿，发布后才会生效。') }}</p>

      <div v-if="loading" class="center"><NSpin size="small" /></div>
      <NEmpty v-else-if="!rows.length" :description="kind === 'draft' ? t('还没有草稿存档') : t('还没有发布过')" style="padding: 30px 0" />
      <div v-for="(v, i) in loading ? [] : rows" :key="v.id" class="version">
        <div class="v-info">
          <div class="v-title">
            {{ formatDate(v.created_at) }}
            <NTag size="tiny" :bordered="false" :type="v.source === 'checkpoint' ? 'success' : 'default'">{{ sourceLabel(v) }}</NTag>
            <NTag v-if="kind === 'published' && i === 0" size="tiny" :bordered="false" type="success">{{ t('当前线上') }}</NTag>
          </div>
          <div class="v-sub">{{ v.by ?? '—' }}<template v-if="v.note"> · {{ v.note }}</template></div>
        </div>
        <NButton v-if="kind === 'draft' || i > 0" size="tiny" secondary @click="restore(v)">{{ t('恢复') }}</NButton>
      </div>
    </NDrawerContent>
  </NDrawer>
</template>

<style scoped>
.cp { display: flex; gap: 8px; margin: 12px 0 0; }
.hint { font-size: 12px; color: var(--ink-muted); margin: 10px 0 6px; line-height: 1.55; }
.center { display: flex; justify-content: center; padding: 24px 0; }
.version { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 0; border-bottom: 1px solid var(--border); }
.v-info { min-width: 0; }
.v-title { display: flex; align-items: center; gap: 6px; font-size: 14px; font-weight: 500; flex-wrap: wrap; }
.v-sub { font-size: 12px; color: var(--ink-muted); margin-top: 2px; overflow: hidden; text-overflow: ellipsis; }
</style>
