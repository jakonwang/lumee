<script setup lang="ts">
/**
 * Publish a finished social video: pick accounts — connected ones (社媒账号, posted by lumee through the platforms'
 * APIs) and the cloud phones the owner's computer offers (Klipmill + GeeLark) — edit the text, post now or at a time.
 * One post per account.
 */
import { computed, reactive, ref, watch } from 'vue'
import { NAlert, NButton, NCheckbox, NCheckboxGroup, NDatePicker, NEmpty, NInput, NModal, NRadioButton, NRadioGroup, NSpin, NTag, useMessage } from 'naive-ui'
import { RouterLink } from 'vue-router'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'

export interface PublishVideo { id: number; caption: string | null; hashtags: string[]; image_url: string | null; product: { title: string } | null }
interface Account { uid: string; name: string; platform: string; group?: string; direct?: boolean }

const props = defineProps<{ video: PublishVideo | null }>()
const emit = defineEmits<{ close: []; done: [count: number] }>()
const message = useMessage()

const PLATFORM: Record<string, string> = { tiktok: 'TikTok', instagram: 'Instagram', youtube: 'YouTube', facebook: 'Facebook' }
const loading = ref(false)
const online = ref(false)
const klipmill = ref(false)
const accounts = ref<Account[]>([])
const loadError = ref<string | null>(null)
const form = reactive({ uids: [] as string[], caption: '', when: 'now' as 'now' | 'later', at: null as number | null })

async function loadAccounts() {
  loading.value = true
  loadError.value = null
  try {
    const d = (await http.get('/social-posts/accounts', { timeout: 160000 })).data
    online.value = d.online
    klipmill.value = d.klipmill
    accounts.value = d.accounts
    loadError.value = d.error
  } catch (e) {
    loadError.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
watch(() => props.video, (v) => {
  if (!v) return
  const tags = v.hashtags.map((h) => `#${h}`).join(' ')
  Object.assign(form, { uids: [], caption: [v.caption ?? '', tags].filter(Boolean).join('\n\n'), when: 'now', at: Date.now() + 3600_000 })
  loadAccounts()
})

const picksPhone = computed(() => form.uids.some((u) => !u.startsWith('direct:')))
const picksDirect = computed(() => form.uids.some((u) => u.startsWith('direct:')))
const tooSoon = computed(() => form.when === 'later' && (!form.at || form.at < Date.now() + 5 * 60_000))
const saving = ref(false)
async function submit() {
  if (!props.video) return
  if (!form.uids.length) return message.warning(t('请选择要发布的账号'))
  if (!form.caption.trim()) return message.warning(t('请填写发布文案'))
  if (tooSoon.value) return message.warning(t('定时发布请选至少 5 分钟后的时间'))
  saving.value = true
  try {
    const picked = accounts.value.filter((a) => form.uids.includes(a.uid)).map((a) => ({ uid: a.uid, name: a.name }))
    const res = await http.post('/social-posts', {
      video_id: props.video.id, accounts: picked, caption: form.caption.trim(),
      scheduled_at: form.when === 'later' && form.at ? new Date(form.at).toISOString() : null,
    }, { timeout: 400000 })
    emit('done', res.data.data.length)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}
const disablePast = (ts: number) => ts < Date.now() - 86400_000 || ts > Date.now() + 90 * 86400_000
</script>

<template>
  <NModal :show="!!video" preset="card" :title="t('发布视频')" style="max-width: 600px" :mask-closable="!saving" @update:show="(v: boolean) => { if (!v) emit('close') }">
    <div v-if="video" class="body">
      <div class="who">
        <img v-if="video.image_url" :src="video.image_url" alt="" />
        <span>{{ video.product?.title ?? t('商品已删除') }}</span>
      </div>

      <div class="field">
        <div class="label-row">
          <label>{{ t('发到哪些账号') }}</label>
          <NButton size="tiny" quaternary :loading="loading" @click="loadAccounts">{{ t('刷新') }}</NButton>
        </div>
        <div v-if="loading" class="center"><NSpin size="small" /></div>
        <template v-else>
          <NCheckboxGroup v-if="accounts.length" v-model:value="form.uids" :max="10">
            <div class="accounts">
              <NCheckbox v-for="a in accounts" :key="a.uid" :value="a.uid">
                <NTag size="small" :bordered="false">{{ PLATFORM[a.platform] ?? a.platform }}</NTag> {{ a.name }}<span class="muted"> · {{ a.direct ? t('已连接账号') : (a.group ?? t('云手机')) }}</span>
              </NCheckbox>
            </div>
          </NCheckboxGroup>
          <NEmpty v-else :description="t('还没有可以发布的账号')">
            <template #extra><RouterLink :to="{ name: 'social-accounts' }" @click="emit('close')">{{ t('去连接 Instagram、Facebook 或 YouTube') }}</RouterLink></template>
          </NEmpty>
          <NAlert v-if="klipmill && loadError" type="warning" :show-icon="false">{{ t('云手机账号暂时拿不到：{0}', [loadError]) }}</NAlert>
          <NAlert v-else-if="klipmill && !online" type="warning" :show-icon="false">{{ t('电脑端不在线，云手机账号暂时不显示：请在电脑上打开 Klipmill 并登录同一个账号，再点「刷新」。') }}</NAlert>
        </template>
      </div>

      <label class="field">{{ t('发布文案（英文）') }}<NInput v-model:value="form.caption" type="textarea" :autosize="{ minRows: 3, maxRows: 8 }" maxlength="2200" show-count /></label>

      <div class="field">
        <label>{{ t('发布时间') }}</label>
        <div class="when">
          <NRadioGroup v-model:value="form.when" size="small">
            <NRadioButton value="now">{{ t('马上发布') }}</NRadioButton>
            <NRadioButton value="later">{{ t('定时发布') }}</NRadioButton>
          </NRadioGroup>
          <NDatePicker v-if="form.when === 'later'" v-model:value="form.at" type="datetime" :is-date-disabled="disablePast" format="yyyy-MM-dd HH:mm" :status="tooSoon ? 'error' : undefined" />
        </div>
        <p v-if="picksDirect || !picksPhone" class="muted">{{ t('已连接账号由 lumee 通过平台官方接口直接发布，定时的到点自动发出，不需要电脑。') }}</p>
        <p v-if="picksPhone" class="muted">{{ t('云手机账号：视频交给电脑上的 Klipmill，再由 GeeLark 云手机到点发出。提交时电脑要开着，到点发布时不需要；电脑不在线会自动等它上线再交。') }}</p>
      </div>
    </div>
    <template #footer>
      <div class="foot">
        <NButton :disabled="saving" @click="emit('close')">{{ t('取消') }}</NButton>
        <NButton type="primary" :loading="saving" :disabled="!form.uids.length" @click="submit">
          {{ form.uids.length > 1 ? t('发布到 {0} 个账号', [form.uids.length]) : t('发布') }}
        </NButton>
      </div>
    </template>
  </NModal>
</template>

<style scoped>
.body { display: grid; gap: 16px; }
.who { display: flex; gap: 10px; align-items: center; font-weight: 600; font-size: 13px; }
.who img { width: 40px; height: 40px; object-fit: cover; border-radius: 6px; }
.field { display: grid; gap: 6px; font-size: 13px; }
.label-row { display: flex; justify-content: space-between; align-items: center; }
.accounts { display: grid; gap: 8px; }
.when { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
.muted { color: var(--ink-muted); font-size: 12px; margin: 0; }
.center { display: flex; justify-content: center; padding: 12px; }
.foot { display: flex; justify-content: flex-end; gap: 8px; }
</style>
