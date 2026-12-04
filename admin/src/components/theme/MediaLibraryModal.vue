<script setup lang="ts">
/**
 * Pick a picture: the theme's uploads or the store's product photos (copied into the theme when picked).
 * Search, endless scrolling, and an upload button.
 */
import { computed, ref, watch } from 'vue'
import { NButton, NEmpty, NIcon, NInput, NModal, NSpin, NTab, NTabs, useMessage } from 'naive-ui'
import { CloudUploadOutline, SearchOutline } from '@vicons/ionicons5'
import { errorMessage } from '@/api/http'
import { importProductImage, listMedia, uploadMedia, type MediaItem, type MediaSource, type ProductImageItem } from '@/api/theme'
import { t } from '@/i18n'

const show = defineModel<boolean>('show', { required: true })
const props = defineProps<{ selected?: number | null }>()
const emit = defineEmits<{ pick: [item: MediaItem] }>()
const message = useMessage()

const source = ref<MediaSource>('uploads')
const q = ref('')
const page = ref(0)
const lastPage = ref(1)
const loading = ref(false)
const busy = ref<number | null>(null)
const uploads = ref<MediaItem[]>([])
const products = ref<ProductImageItem[]>([])
let seq = 0
let timer: ReturnType<typeof setTimeout> | undefined

const rows = computed(() => (source.value === 'uploads'
  ? uploads.value.map((m) => ({ key: `u${m.id}`, url: m.url, title: m.alt ?? '', sub: m.width && m.height ? `${m.width}×${m.height}` : '', upload: m, product: null as ProductImageItem | null }))
  : products.value.map((p) => ({ key: `p${p.product_image_id}`, url: p.url, title: p.product_title, sub: p.alt ?? '', upload: null as MediaItem | null, product: p }))))

async function load(reset: boolean) {
  if (reset) { page.value = 0; lastPage.value = 1; uploads.value = []; products.value = [] }
  if (page.value >= lastPage.value) return
  const mine = ++seq
  loading.value = true
  try {
    const next = page.value + 1
    if (source.value === 'uploads') {
      const res = await listMedia('uploads', q.value, next)
      if (mine !== seq) return
      uploads.value.push(...res.data)
      page.value = res.meta.current_page; lastPage.value = res.meta.last_page
    } else {
      const res = await listMedia('products', q.value, next)
      if (mine !== seq) return
      products.value.push(...res.data)
      page.value = res.meta.current_page; lastPage.value = res.meta.last_page
    }
  } catch (e) {
    if (mine === seq) { message.error(errorMessage(e)); lastPage.value = page.value }
  } finally {
    if (mine === seq) loading.value = false
  }
}
watch(show, (v) => { if (v) { q.value = ''; load(true) } }, { immediate: true })
watch(source, () => load(true))
watch(q, () => { clearTimeout(timer); timer = setTimeout(() => load(true), 300) })

function onScroll(e: Event) {
  const el = e.target as HTMLElement
  if (!loading.value && el.scrollTop + el.clientHeight >= el.scrollHeight - 120) load(false)
}

async function choose(r: (typeof rows.value)[number]) {
  if (r.upload) { emit('pick', r.upload); show.value = false; return }
  if (!r.product) return
  busy.value = r.product.product_image_id
  try {
    const item = await importProductImage(r.product.product_image_id)
    emit('pick', item)
    show.value = false
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    busy.value = null
  }
}

const file = ref<HTMLInputElement>()
const uploading = ref(false)
async function onFile(e: Event) {
  const f = (e.target as HTMLInputElement).files?.[0]
  ;(e.target as HTMLInputElement).value = ''
  if (!f) return
  uploading.value = true
  try {
    const item = await uploadMedia(f)
    emit('pick', item)
    show.value = false
  } catch (err) {
    message.error(errorMessage(err))
  } finally {
    uploading.value = false
  }
}
</script>

<template>
  <NModal v-model:show="show" preset="card" :title="t('选择图片')" style="max-width: 760px" :content-style="{ padding: '0' }">
    <div class="top">
      <NTabs v-model:value="source" type="line" size="small" class="tabs">
        <NTab name="uploads">{{ t('已上传') }}</NTab>
        <NTab name="products">{{ t('商品图片') }}</NTab>
      </NTabs>
      <div class="tools">
        <NInput v-model:value="q" size="small" clearable :placeholder="source === 'uploads' ? t('搜索图片描述') : t('搜索商品名称')" :aria-label="t('搜索图片')">
          <template #prefix><NIcon><SearchOutline /></NIcon></template>
        </NInput>
        <NButton size="small" :loading="uploading" @click="file?.click()">
          <template #icon><NIcon><CloudUploadOutline /></NIcon></template>
          {{ t('上传') }}
        </NButton>
        <input ref="file" type="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden @change="onFile" />
      </div>
    </div>
    <div class="grid-wrap" @scroll="onScroll">
      <NEmpty v-if="!loading && !rows.length" :description="source === 'uploads' ? t('还没有上传过图片') : t('没有找到商品图片')" style="padding: 48px 0" />
      <div class="grid">
        <button v-for="r in rows" :key="r.key" type="button" class="tile"
          :class="{ on: r.upload && r.upload.id === props.selected }" :disabled="busy !== null" :title="r.title || r.sub" @click="choose(r)">
          <span class="img"><img :src="r.url" :alt="r.title" loading="lazy" /></span>
          <span v-if="r.title" class="name">{{ r.title }}</span>
          <span v-if="r.sub" class="sub">{{ r.sub }}</span>
          <span v-if="r.product && busy === r.product.product_image_id" class="busy"><NSpin :size="18" /></span>
        </button>
      </div>
      <div v-if="loading" class="more"><NSpin :size="18" /></div>
    </div>
    <p v-if="source === 'products'" class="note">{{ t('选择商品图片后会复制一份到主题图片中，之后修改商品不影响这里。') }}</p>
  </NModal>
</template>

<style scoped>
.top { display: grid; gap: 8px; padding: 0 20px 10px; border-bottom: 1px solid var(--border); }
.tools { display: flex; gap: 8px; }
.grid-wrap { max-height: 56vh; overflow-y: auto; padding: 14px 20px; }
.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(130px, 1fr)); gap: 10px; }
.tile { position: relative; display: grid; gap: 3px; align-content: start; text-align: start; padding: 6px; border: 1px solid var(--border); border-radius: 8px; background: var(--surface); cursor: pointer; font: inherit; color: var(--ink); }
.tile:hover:not(:disabled), .tile:focus-visible { border-color: var(--brand-500, #12A06B); outline: none; }
.tile.on { border-color: var(--brand-500, #12A06B); box-shadow: 0 0 0 2px var(--brand-100); }
.tile:disabled { cursor: wait; }
.img { display: block; aspect-ratio: 1; border-radius: 5px; overflow: hidden; background: repeating-conic-gradient(#f1f4f2 0% 25%, #fff 0% 50%) 50% / 14px 14px; }
.img img { width: 100%; height: 100%; object-fit: contain; display: block; }
.name { font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sub { font-size: 11px; color: var(--ink-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.busy { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; background: rgba(255, 255, 255, .7); border-radius: 8px; }
.more { display: flex; justify-content: center; padding: 14px; }
.note { margin: 0; padding: 8px 20px 12px; font-size: 12px; color: var(--ink-muted); border-top: 1px solid var(--border); }
</style>
