<script setup lang="ts">
/**
 * Settings › Markets: one-click global sites (regions → country sites with language, currency, regional design,
 * fitting products, translations and wholesale outreach), how shoppers reach their country's site, and wholesale
 * leads per site. Backend: App\Markets\GlobalSites, GeoRouting, RegionalWholesale.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { NButton, NCard, NCheckbox, NRadio, NRadioGroup, NSpin, NSwitch, NTag, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { t } from '@/i18n'

interface Site { name: string; handle: string; countries: string[]; currency: string; languages: string[]; exists: boolean }
interface Region { key: string; name: string; sites: Site[] }
interface Status { status?: string; step?: string | null; log?: string[]; error?: string | null; made?: number; translating?: boolean; translated?: number; translate_left?: number }
interface Wholesale { market_id: number | null; name: string; currency: string; countries: string[]; leads: number; top_leads: number; in_sequence: number; replied: number; sequence_id: number | null; catalog_url: string }
interface Payload { regions: Region[]; status: Status; auto_switch: 'suggest' | 'redirect'; ai_ready: boolean; translate_left: number | null; wholesale: Wholesale[]; can_send_email: boolean }

const emit = defineEmits<{ (e: 'changed'): void }>()
const message = useMessage()
const p = ref<Payload | null>(null)
const picked = ref<string[]>([])
const opts = reactive({ design: true, publish: true, hide_unfit: true, translate: true, wholesale: true, auto_switch: true })
const starting = ref(false)
const savingMode = ref(false)
const startingWholesale = ref<number | null>(null)
let timer: number | undefined

const running = computed(() => ['queued', 'running'].includes(p.value?.status.status ?? ''))
const steps: Record<string, string> = { sites: t('建立站点'), products: t('按国家筛选商品'), wholesale: t('设置批发获客'), design: t('生成当地风格装修') }
const languageNames: Record<string, string> = { en: 'English', es: 'Español', fr: 'Français', de: 'Deutsch', it: 'Italiano', pt: 'Português', ar: 'العربية', th: 'ไทย', id: 'Bahasa Indonesia', vi: 'Tiếng Việt', ja: '日本語' }

async function load(quiet = false) {
  try {
    const wasRunning = running.value
    p.value = (await http.get('/markets/global')).data
    if (!quiet) {
      picked.value = p.value!.regions.filter((r) => r.sites.some((s) => !s.exists)).map((r) => r.key)
      opts.auto_switch = p.value!.auto_switch === 'redirect' || p.value!.regions.every((r) => r.sites.every((s) => !s.exists))
      opts.translate = p.value!.ai_ready
    }
    if (wasRunning && !running.value) emit('changed')   // the market list below gets the new sites
  } catch (e) {
    if (!quiet) message.error(errorMessage(e))
  }
  schedule()
}
function schedule() {
  window.clearTimeout(timer)
  if (running.value) timer = window.setTimeout(() => load(true), 2500)
}
onMounted(() => load())
onBeforeUnmount(() => window.clearTimeout(timer))

const pendingSites = computed(() => (p.value?.regions ?? []).filter((r) => picked.value.includes(r.key)).flatMap((r) => r.sites.filter((s) => !s.exists)))

async function start() {
  starting.value = true
  try {
    p.value!.status = (await http.post('/markets/global', { regions: picked.value, ...opts })).data.status
    message.success(t('已开始开通，几分钟后完成'))
    schedule()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    starting.value = false
  }
}

async function setMode(mode: 'suggest' | 'redirect') {
  savingMode.value = true
  try {
    p.value!.auto_switch = (await http.put('/markets/auto-switch', { mode })).data.auto_switch
    message.success(t('已保存'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    savingMode.value = false
  }
}

async function startWholesale(row: Wholesale) {
  if (!row.market_id) return
  startingWholesale.value = row.market_id
  try {
    message.success((await http.post(`/markets/${row.market_id}/wholesale`)).data.message)
    await load(true)
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    startingWholesale.value = null
  }
}

async function copy(url: string) {
  try {
    await navigator.clipboard.writeText(url)
    message.success(t('已复制'))
  } catch {
    message.error(t('复制失败，请手动复制'))
  }
}
</script>

<template>
  <div v-if="!p" class="center"><NSpin size="small" /></div>
  <template v-else>
    <NCard size="small" class="gs-card">
      <div class="title">{{ t('全球站点一键开通') }}</div>
      <p class="muted">{{ t('选择要开拓的地区，系统会为每个国家建好站点：当地语言和货币、当地风格的装修、适合当地的商品、商品文案翻译，以及当地批发客户的开发信。已经有站点的国家不会改动。') }}</p>

      <div class="regions">
        <label v-for="r in p.regions" :key="r.key" class="region" :class="{ on: picked.includes(r.key) }">
          <NCheckbox :checked="picked.includes(r.key)" :disabled="running || r.sites.every((s) => s.exists)"
            @update:checked="(v: boolean) => (picked = v ? [...picked, r.key] : picked.filter((k) => k !== r.key))">
            <span class="region-name">{{ r.name }}</span>
          </NCheckbox>
          <div class="sites">
            <div v-for="s in r.sites" :key="s.handle" class="site">
              <span class="site-name">{{ s.name }}</span>
              <span class="muted">{{ s.currency }} · {{ s.languages.map((l) => languageNames[l] ?? l).join(' / ') }}</span>
              <NTag v-if="s.exists" size="tiny" :bordered="false" type="success">{{ t('已开通') }}</NTag>
            </div>
          </div>
        </label>
      </div>

      <div class="opts">
        <div class="opt"><NSwitch v-model:value="opts.design" size="small" /> <span>{{ t('自动生成当地风格的装修') }}</span></div>
        <div v-if="opts.design" class="opt sub"><NSwitch v-model:value="opts.publish" size="small" /> <span>{{ t('装修直接上线（关闭则存为草稿，由你检查后发布）') }}</span></div>
        <div class="opt"><NSwitch v-model:value="opts.hide_unfit" size="small" /> <span>{{ t('不适合当地的商品不在该站点销售') }}</span></div>
        <div class="opt">
          <NSwitch v-model:value="opts.translate" size="small" :disabled="!p.ai_ready" />
          <span>{{ t('AI 把商品标题、描述和 SEO 翻译成当地语言') }}<template v-if="!p.ai_ready"> · <span class="warn">{{ t('需要先在「获客雷达 › 设置」填写 Claude API Key') }}</span></template></span>
        </div>
        <div class="opt"><NSwitch v-model:value="opts.wholesale" size="small" /> <span>{{ t('每个站点自动寻找当地饰品店和批发商，并用当地语言发开发信') }}</span></div>
        <div class="opt"><NSwitch v-model:value="opts.auto_switch" size="small" /> <span>{{ t('访客打开网站时，自动进入所在国家的站点') }}</span></div>
      </div>

      <div class="foot">
        <span class="muted">{{ pendingSites.length ? t('将开通 {0} 个站点', [pendingSites.length]) : t('请选择地区') }}</span>
        <NButton type="primary" :loading="starting" :disabled="running || !pendingSites.length" @click="start">{{ t('一键开通') }}</NButton>
      </div>

      <div v-if="p.status.status && p.status.status !== 'idle'" class="progress">
        <div class="progress-head">
          <NSpin v-if="running" size="small" />
          <span v-if="p.status.status === 'queued'">{{ t('排队中…（需要运行队列 queue:work）') }}</span>
          <span v-else-if="p.status.status === 'running'">{{ t('正在{0}…', [steps[p.status.step ?? ''] ?? t('处理')]) }}</span>
          <span v-else-if="p.status.status === 'done'" class="ok">{{ t('完成：开通了 {0} 个站点', [p.status.made ?? 0]) }}</span>
          <span v-else-if="p.status.status === 'failed'" class="warn">{{ t('失败：{0}', [p.status.error ?? '']) }}</span>
        </div>
        <div v-if="p.status.translating || p.translate_left" class="muted">
          {{ t('商品翻译：已完成 {0} 个，还剩 {1} 个（后台继续进行）', [p.status.translated ?? 0, p.translate_left ?? p.status.translate_left ?? 0]) }}
        </div>
        <ul v-if="p.status.log?.length" class="log">
          <li v-for="(line, i) in p.status.log" :key="i">{{ line }}</li>
        </ul>
      </div>
    </NCard>

    <NCard size="small" class="gs-card">
      <div class="title">{{ t('访客进入网站时') }}</div>
      <NRadioGroup :value="p.auto_switch" :disabled="savingMode" @update:value="setMode">
        <div class="radios">
          <NRadio value="redirect">
            <b>{{ t('自动进入所在国家的站点') }}</b>
            <div class="muted">{{ t('美国访客打开网站直接看到美国站，中东访客看到阿拉伯语的中东站。搜索引擎不会被跳转，访客在「国家/地区」里手动选择的站点会被记住。') }}</div>
          </NRadio>
          <NRadio value="suggest">
            <b>{{ t('只提示，不跳转') }}</b>
            <div class="muted">{{ t('留在主站点，底部弹出「要去你所在国家的站点吗？」') }}</div>
          </NRadio>
        </div>
      </NRadioGroup>
      <p class="muted note">{{ t('按访客 IP 判断国家，需要网站经过 Cloudflare 等 CDN（会带上访客国家）。') }}</p>
    </NCard>

    <NCard size="small" class="gs-card">
      <div class="title">{{ t('各地区批发客户') }}</div>
      <p class="muted">{{ t('获客雷达找到的客户按国家自动归到对应站点：开发信用对方的语言写，邮件里的批发目录链接显示该站点的货币和价格。') }}</p>
      <p v-if="!p.can_send_email" class="muted warn">{{ t('还没有设置发信邮箱，开发信不会发出（在「开发信」里设置）。') }}</p>
      <div class="table-wrap">
        <table class="table">
          <thead>
            <tr><th>{{ t('站点') }}</th><th>{{ t('客户') }}</th><th>{{ t('优质客户') }}</th><th>{{ t('开发中') }}</th><th>{{ t('已回复') }}</th><th></th></tr>
          </thead>
          <tbody>
            <tr v-for="w in p.wholesale" :key="w.market_id ?? 0">
              <td><b>{{ w.name }}</b> <span class="muted">{{ w.currency }}</span></td>
              <td>{{ w.leads }}</td>
              <td>{{ w.top_leads }}</td>
              <td>{{ w.in_sequence }}</td>
              <td>{{ w.replied }}</td>
              <td class="row-actions">
                <NButton size="tiny" quaternary @click="copy(w.catalog_url)">{{ t('复制批发目录') }}</NButton>
                <NButton v-if="w.market_id" size="tiny" secondary type="primary" :loading="startingWholesale === w.market_id" @click="startWholesale(w)">{{ t('寻找当地客户') }}</NButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </NCard>
  </template>
</template>

<style scoped>
.center { display: flex; justify-content: center; padding: 24px; }
.title { font-weight: 600; font-size: 15px; margin-bottom: 4px; }
.muted { color: var(--ink-muted); font-size: 13px; line-height: 1.6; margin: 0; }
.warn { color: var(--ink); font-weight: 500; }
.ok { color: var(--brand-700); font-weight: 600; }
.regions { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 10px; margin: 14px 0; }
.region { border: 1px solid var(--border); border-radius: 10px; padding: 12px; display: block; cursor: pointer; background: var(--surface); }
.region.on { border-color: var(--brand-500); background: var(--brand-50); }
.region-name { font-weight: 600; }
.sites { margin-top: 8px; display: grid; gap: 4px; padding-left: 24px; }
.site { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 13px; }
.site-name { font-weight: 500; }
.opts { display: grid; gap: 8px; margin: 4px 0 14px; }
.opt { display: flex; gap: 8px; align-items: flex-start; font-size: 13px; line-height: 1.5; }
.opt.sub { padding-left: 28px; }
.foot { display: flex; justify-content: space-between; align-items: center; gap: 12px; border-top: 1px solid var(--border); padding-top: 12px; }
.progress { margin-top: 12px; border-top: 1px solid var(--border); padding-top: 12px; display: grid; gap: 6px; }
.progress-head { display: flex; gap: 8px; align-items: center; font-size: 14px; }
.log { margin: 0; padding: 8px 12px; list-style: none; background: var(--surface-muted); border-radius: 8px; font-size: 12px; line-height: 1.7; max-height: 220px; overflow: auto; }
.radios { display: grid; gap: 12px; margin-top: 8px; }
.note { margin-top: 10px; }
.table-wrap { overflow-x: auto; margin-top: 10px; }
.table { width: 100%; border-collapse: collapse; font-size: 13px; }
.table th { text-align: left; font-weight: 500; color: var(--ink-muted); padding: 6px 8px; border-bottom: 1px solid var(--border); white-space: nowrap; }
.table td { padding: 8px; border-bottom: 1px solid var(--border); white-space: nowrap; }
.row-actions { text-align: right; }
.gs-card { min-width: 0; }
/* Long language lists and option texts wrap instead of running past the card on phones */
.region, .site, .opt > span, .radios :deep(.n-radio__label) { min-width: 0; overflow-wrap: anywhere; }
.opt > span { flex: 1; }
.radios :deep(.n-radio) { align-items: flex-start; }
.radios :deep(.n-radio__label) { white-space: normal; }
@media (max-width: 640px) {
  .foot { flex-direction: column; align-items: stretch; }
}
</style>
