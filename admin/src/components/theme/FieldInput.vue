<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { listCollections } from '@/api/collections'
import { listProductLines, lineOptions as toLineOptions } from '@/api/productLines'
import { NInput, NSelect, NSlider, NInputNumber, NSwitch, NColorPicker, NButton, NSpin, NDatePicker, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import { updateMedia, type Field, type MediaItem, type SchemeColors } from '@/api/theme'
import LinkPicker from './LinkPicker.vue'
import RichTextInput from './RichTextInput.vue'
import CssInput from './CssInput.vue'
import MediaLibraryModal from './MediaLibraryModal.vue'
import FocalPointEditor from './FocalPointEditor.vue'
import { t } from '@/i18n'

const props = defineProps<{
  field: Field
  mediaUrls: Record<number, string>
  schemes?: Record<string, SchemeColors>
  /** Theme editor: pictures come from the media library and have alt text and a focal point */
  library?: boolean
  mediaItems?: Record<number, MediaItem>
}>()
/** header / paragraph fields have no value */
const value = defineModel<unknown>()
const emit = defineEmits<{ uploaded: [id: number, url: string]; media: [item: MediaItem] }>()
const message = useMessage()
const display = computed(() => props.field.type === 'header' || props.field.type === 'paragraph')

// "collection" fields pick one of the store's collections
const collectionOptions = ref<{ value: number; label: string }[]>([])
const collectionId = computed({
  get: () => (typeof value.value === 'number' ? value.value : null),
  set: (v: number | null) => { value.value = v },
})
onMounted(async () => {
  if (props.field.type === 'collection') {
    collectionOptions.value = (await listCollections()).map((c) => ({ value: c.id, label: c.title }))
  }
})

// "line" fields pick one of the store's product lines / brands
const lineOptions = ref<{ value: number; label: string }[]>([])
const lineId = computed({
  get: () => (typeof value.value === 'number' ? value.value : null),
  set: (v: number | null) => { value.value = v },
})
onMounted(async () => {
  if (props.field.type === 'line') lineOptions.value = toLineOptions(await listProductLines())
})

// "product" fields: search the store's products by title
const productOptions = ref<{ value: number; label: string }[]>([])
const productLoading = ref(false)
const productId = computed({
  get: () => (typeof value.value === 'number' ? value.value : null),
  set: (v: number | null) => { value.value = v },
})
async function searchProducts(q: string) {
  productLoading.value = true
  try {
    const rows = (await http.get('/products', { params: { q: q || undefined, per_page: 20 } })).data.data as { id: number; title: string }[]
    const keep = productOptions.value.filter((o) => o.value === productId.value)
    productOptions.value = [...keep, ...rows.filter((r) => r.id !== productId.value).map((r) => ({ value: r.id, label: r.title }))]
  } finally {
    productLoading.value = false
  }
}
onMounted(async () => {
  if (props.field.type !== 'product') return
  if (productId.value) {
    try {
      const p = (await http.get(`/products/${productId.value}`)).data.data as { id: number; title: string }
      productOptions.value = [{ value: p.id, label: p.title }]
    } catch { /* deleted product: shown as empty */ }
  }
  await searchProducts('')
})
// "datetime" fields: "2026-11-28T23:59" (store time zone) ⇄ the date picker's timestamp
const dateTs = computed({
  get: () => (typeof value.value === 'string' && value.value ? new Date(value.value).getTime() : null),
  set: (ts: number | null) => {
    if (!ts) { value.value = null; return }
    const d = new Date(ts)
    const pad = (n: number) => String(n).padStart(2, '0')
    value.value = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
  },
})

const selectOptions = computed(() =>
  Object.entries(props.field.options ?? {}).map(([value, label]) => ({ value, label })),
)
// ui: 'scheme' — one swatch per option, showing its background, text and button colors
const schemeOptions = computed(() => selectOptions.value.map((o) => ({ ...o, colors: props.schemes?.[o.value] })))

const str = computed({ get: () => (value.value as string) ?? '', set: (v: string) => { value.value = v } })
const num = computed({ get: () => Number(value.value ?? props.field.min ?? 0), set: (v: number | null) => { value.value = v ?? props.field.min } })
const bool = computed({ get: () => Boolean(value.value), set: (v: boolean) => { value.value = v } })
const imageUrl = computed(() => (typeof value.value === 'number' ? props.mediaItems?.[value.value]?.url ?? props.mediaUrls[value.value] : undefined))
const imageItem = computed<MediaItem | null>(() => {
  if (typeof value.value !== 'number') return null
  return props.mediaItems?.[value.value] ?? (imageUrl.value ? { id: value.value, url: imageUrl.value } : null)
})

// Media library, alt text (saved on the picture, debounced) and focal point
const libraryOpen = ref(false)
const focalOpen = ref(false)
function picked(item: MediaItem) {
  emit('media', item)
  emit('uploaded', item.id, item.url)
  value.value = item.id
}
const alt = ref('')
watch(imageItem, (m) => { alt.value = m?.alt ?? '' }, { immediate: true })
let altTimer: ReturnType<typeof setTimeout> | undefined
function onAlt(v: string) {
  alt.value = v
  clearTimeout(altTimer)
  const item = imageItem.value
  if (!item) return
  altTimer = setTimeout(async () => {
    try {
      const saved = await updateMedia(item.id, { alt: v.slice(0, 255) })
      emit('media', { ...item, ...saved })
    } catch (e) {
      message.error(errorMessage(e))
    }
  }, 600)
}
onBeforeUnmount(() => clearTimeout(altTimer))
const focalLabel = computed(() => {
  const m = imageItem.value
  if (!m) return ''
  const x = m.focal_x ?? 50
  const y = m.focal_y ?? 50
  return x === 50 && y === 50 && m.focal_mobile_x == null ? t('居中') : `${x}% ${y}%`
})

const input = ref<HTMLInputElement>()
const uploading = ref(false)
async function onFile(e: Event) {
  const file = (e.target as HTMLInputElement).files?.[0]
  ;(e.target as HTMLInputElement).value = ''
  if (!file) return
  uploading.value = true
  try {
    const body = new FormData()
    body.append('file', file)
    const { data } = await http.post('/uploads/media', body)
    emit('uploaded', data.data.id, data.data.url)
    emit('media', data.data as MediaItem)
    value.value = data.data.id
  } catch (err) {
    message.error(errorMessage(err))
  } finally {
    uploading.value = false
  }
}
</script>

<template>
  <div v-if="display" class="field display">
    <h4 v-if="field.type === 'header'" class="f-header">{{ field.label }}</h4>
    <p v-else class="f-paragraph">{{ field.label }}</p>
  </div>
  <div v-else class="field">
    <label class="label">{{ field.label }}</label>

    <NInput v-if="field.type === 'text'" v-model:value="str" :maxlength="field.max" />

    <NInput v-else-if="field.type === 'textarea'" v-model:value="str" type="textarea" :autosize="{ minRows: 2, maxRows: 8 }" :maxlength="field.max" show-count />

    <LinkPicker v-else-if="field.type === 'url'" v-model="str" />

    <RichTextInput v-else-if="field.type === 'richtext'" v-model="str" :max="field.max" :label="field.label" />

    <div v-else-if="field.type === 'html'" class="html">
      <NInput v-model:value="str" type="textarea" class="mono" :autosize="{ minRows: 5, maxRows: 16 }" :maxlength="field.max" show-count
        :input-props="{ spellcheck: false, autocapitalize: 'off' }" />
      <p class="hint-empty">{{ t('保存时会自动去掉不安全的代码') }}</p>
    </div>

    <CssInput v-else-if="field.type === 'css'" v-model="str" :max="field.max" :label="field.label" :scope="field.group === 'advanced' ? 'section' : 'theme'" />

    <NColorPicker v-else-if="field.type === 'color'" v-model:value="str" :modes="['hex']" :show-alpha="false"
      :swatches="['#0E8A5F', '#14A06E', '#B08A78', '#8A6655', '#C9B4E8', '#F2B5BC', '#9FD8E0', '#F2E19B', '#FDFBF9', '#3E3330', '#1F2933', '#FFFFFF']" />

    <div v-else-if="field.type === 'select' && field.ui === 'scheme'" class="schemes" role="radiogroup" :aria-label="field.label">
      <button v-for="o in schemeOptions" :key="o.value" type="button" role="radio" class="scheme" :class="{ on: str === o.value }"
        :aria-checked="str === o.value" :title="o.label" @click="str = o.value">
        <span class="chip" :style="o.colors ? { background: o.colors.background, color: o.colors.text } : undefined">
          <span class="aa">Aa</span>
          <span v-if="o.colors?.button" class="btn-dot" :style="{ background: o.colors.button }" />
        </span>
        <span class="scheme-name">{{ o.label }}</span>
      </button>
    </div>

    <NSelect v-else-if="field.type === 'select'" v-model:value="str" :options="selectOptions" />

    <NSelect v-else-if="field.type === 'collection'" v-model:value="collectionId" :options="collectionOptions"
      clearable filterable :placeholder="t('不选')" />
    <p v-if="field.type === 'collection' && !collectionOptions.length" class="hint-empty">{{ t('还没有分类，先在「商品 → 商品分类」中创建') }}</p>

    <NSelect v-else-if="field.type === 'line'" v-model:value="lineId" :options="lineOptions"
      clearable filterable :placeholder="t('不选')" />
    <p v-if="field.type === 'line' && !lineOptions.length" class="hint-empty">{{ t('还没有产品线，先在「商品 → 产品线 / 品牌」中创建') }}</p>

    <NSelect v-else-if="field.type === 'product'" v-model:value="productId" :options="productOptions" :loading="productLoading"
      clearable filterable remote :placeholder="t('搜索商品')" @search="searchProducts" />

    <NDatePicker v-else-if="field.type === 'datetime'" v-model:value="dateTs" type="datetime" clearable format="yyyy-MM-dd HH:mm" style="width: 100%" />

    <div v-else-if="field.type === 'range'" class="range">
      <NSlider v-model:value="num" :min="field.min" :max="field.max" :step="field.step ?? 1" style="flex: 1" />
      <NInputNumber v-model:value="num" :min="field.min" :max="field.max" :step="field.step ?? 1" size="small" style="width: 92px">
        <template v-if="field.unit" #suffix>{{ field.unit }}</template>
      </NInputNumber>
    </div>

    <NSwitch v-else-if="field.type === 'checkbox'" v-model:value="bool" />

    <div v-else-if="field.type === 'image' && library" class="image">
      <div v-if="imageUrl" class="preview"><img :src="imageUrl" :alt="alt" /></div>
      <div class="image-actions">
        <NButton size="small" @click="libraryOpen = true">{{ t('选择图片') }}</NButton>
        <NButton size="small" :disabled="uploading" @click="input?.click()">
          <template v-if="uploading" #icon><NSpin :size="14" /></template>
          {{ t('上传') }}
        </NButton>
        <NButton v-if="imageUrl" size="small" quaternary type="error" @click="value = null">{{ t('移除') }}</NButton>
      </div>
      <template v-if="imageItem">
        <NInput :value="alt" size="small" class="alt" :maxlength="255" :placeholder="t('图片描述（alt，帮助搜索引擎和读屏软件）')" :aria-label="t('图片描述')" @update:value="onAlt" />
        <button type="button" class="focal" @click="focalOpen = true">{{ t('设置焦点') }}<span>{{ focalLabel }}</span></button>
      </template>
      <input ref="input" type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden @change="onFile" />
      <MediaLibraryModal v-model:show="libraryOpen" :selected="typeof value === 'number' ? value : null" @pick="picked" />
      <FocalPointEditor v-model:show="focalOpen" :item="imageItem" @saved="(m) => emit('media', m)" />
    </div>

    <div v-else-if="field.type === 'image'" class="image">
      <div v-if="imageUrl" class="preview"><img :src="imageUrl" alt="" /></div>
      <div class="image-actions">
        <NButton size="small" :disabled="uploading" @click="input?.click()">
          <template v-if="uploading" #icon><NSpin :size="14" /></template>
          {{ imageUrl ? t('更换图片') : t('上传图片') }}
        </NButton>
        <NButton v-if="imageUrl" size="small" quaternary type="error" @click="value = null">{{ t('移除') }}</NButton>
      </div>
      <input ref="input" type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden @change="onFile" />
    </div>
  </div>
</template>

<style scoped>
.field { margin-bottom: 18px; }
.label { display: block; font-size: 13px; color: var(--ink); margin-bottom: 6px; }
.range { display: flex; gap: 12px; align-items: center; }
.hint-empty { font-size: 12px; color: var(--ink-muted); margin: 6px 0 0; }
.image .preview {
  border-radius: 10px; overflow: hidden; border: 1px solid var(--border); margin-bottom: 8px;
  background: repeating-conic-gradient(#f3eeea 0% 25%, #fff 0% 50%) 50% / 16px 16px;
}
.image .preview img { display: block; width: 100%; max-height: 160px; object-fit: contain; }
.image-actions { display: flex; gap: 6px; flex-wrap: wrap; }
.alt { margin-top: 8px; }
.focal { display: flex; justify-content: space-between; width: 100%; margin-top: 6px; padding: 5px 8px; border: 1px dashed var(--border); border-radius: 6px; background: none; cursor: pointer; font: inherit; font-size: 12.5px; color: var(--ink); }
.focal:hover { border-color: var(--brand-500, #12A06B); color: var(--brand-700); }
.focal span { color: var(--ink-muted); }
.mono :deep(textarea) { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
.field.display { margin-bottom: 12px; }
.f-header { margin: 6px 0 0; padding-top: 10px; border-top: 1px solid var(--border); font-size: 12px; font-weight: 600; letter-spacing: .02em; color: var(--ink); }
.f-paragraph { margin: 0; font-size: 12px; line-height: 1.55; color: var(--ink-muted); }
.schemes { display: grid; grid-template-columns: repeat(auto-fill, minmax(52px, 1fr)); gap: 6px; }
.scheme { display: grid; gap: 4px; justify-items: center; padding: 4px; border: 1px solid transparent; border-radius: 8px; background: none; cursor: pointer; font: inherit; color: var(--ink); }
.scheme:hover { background: var(--brand-50); }
.scheme.on { border-color: var(--brand-500, #12A06B); background: var(--brand-50); }
.scheme:focus-visible { outline: 2px solid var(--brand-500, #12A06B); outline-offset: 1px; }
.chip {
  position: relative; width: 100%; height: 34px; border-radius: 6px; border: 1px solid var(--border);
  display: flex; align-items: center; justify-content: center; background: var(--surface); color: var(--ink);
}
.aa { font-size: 13px; font-weight: 600; }
.btn-dot { position: absolute; right: 4px; bottom: 4px; width: 10px; height: 6px; border-radius: 3px; }
.scheme-name { font-size: 11px; color: var(--ink-muted); max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
