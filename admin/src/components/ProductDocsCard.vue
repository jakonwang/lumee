<script setup lang="ts">
/**
 * Product editor › 认证 & 资料下载: certification badges (CE, FCC, RoHS… or a custom label; saved with the product)
 * and public downloads — spec sheets, manuals, certificates anyone can download from the product page
 * (uploaded straight away, only for saved products; never the paid digital files).
 */
import { computed, ref } from 'vue'
import { NButton, NCard, NInput, NSelect, useMessage } from 'naive-ui'
import { http, errorMessage } from '@/api/http'
import type { ProductFile } from '@/api/products'
import { t } from '@/i18n'

const props = defineProps<{ productId: number | null }>()
const certifications = defineModel<string[]>('certifications', { required: true })
const files = defineModel<ProductFile[]>('files', { required: true })
const message = useMessage()

// Same list as App\Catalog\ProductSpecs::CERTIFICATIONS
const KNOWN = ['CE', 'FCC', 'RoHS', 'FDA', 'ISO9001', 'OEKO-TEX', 'GOTS', 'FSC', 'UKCA', 'PSE', 'KC']
const certOptions = computed(() => [...new Set([...KNOWN, ...certifications.value])].map((c) => ({ value: c, label: c })))
const publicFiles = computed(() => files.value.filter((f) => f.public))

const label = ref('')
const uploading = ref(false)
async function upload(ev: Event) {
  const input = ev.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file || !props.productId) return
  uploading.value = true
  try {
    const fd = new FormData()
    fd.append('file', file)
    fd.append('public', '1')
    if (label.value.trim()) fd.append('label', label.value.trim())
    const { data } = await http.post(`/products/${props.productId}/files`, fd)
    files.value = [...files.value, data.data]
    label.value = ''
    message.success(t('文件已上传'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    uploading.value = false
  }
}
async function rename(f: ProductFile, value: string) {
  try {
    const { data } = await http.patch(`/products/${props.productId}/files/${f.id}`, { label: value })
    files.value = files.value.map((x) => (x.id === f.id ? data.data : x))
  } catch (e) {
    message.error(errorMessage(e))
  }
}
async function remove(f: ProductFile) {
  try {
    await http.delete(`/products/${props.productId}/files/${f.id}`)
    files.value = files.value.filter((x) => x.id !== f.id)
  } catch (e) {
    message.error(errorMessage(e))
  }
}
const size = (n: number) => (n > 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`)
</script>

<template>
  <NCard :title="t('认证 & 资料下载')" size="small">
    <div class="lbl">{{ t('认证') }}</div>
    <NSelect v-model:value="certifications" :options="certOptions" multiple filterable tag :max-tag-count="12" :placeholder="t('选择或输入认证，例如 CE、FCC、RoHS')" />
    <p class="hint">{{ t('只填真实取得的认证。商品页显示为认证标志，也会写进商品对比。') }}</p>

    <div class="lbl" style="margin-top: 14px">{{ t('资料下载（公开）') }}</div>
    <div v-for="f in publicFiles" :key="f.id" class="file-row">
      <NInput :default-value="f.label ?? ''" size="small" :placeholder="f.filename" maxlength="120" @change="(v: string) => rename(f, v)" />
      <span class="hint nowrap">{{ size(f.size) }}</span>
      <NButton size="tiny" quaternary type="error" @click="remove(f)">{{ t('删除') }}</NButton>
    </div>
    <template v-if="productId">
      <div class="up">
        <NInput v-model:value="label" size="small" maxlength="120" :placeholder="t('显示名称（可选），例如 规格书 PDF')" />
        <label class="file-upload">
          <input type="file" class="sr" @change="upload" />
          <NButton size="small" :loading="uploading" tag="span">{{ t('上传') }}</NButton>
        </label>
      </div>
    </template>
    <p v-else class="hint">{{ t('先保存商品，再上传文件。') }}</p>
    <p class="hint">{{ t('规格书、说明书、检测报告等，买家可以在商品页直接下载。和付费的数字商品文件分开保存。') }}</p>
  </NCard>
</template>

<style scoped>
.lbl { font-size: 13px; font-weight: 500; margin-bottom: 6px; }
.hint { color: var(--ink-muted); font-size: 12px; margin: 6px 0 0; }
.nowrap { white-space: nowrap; margin: 0; }
.file-row { display: flex; align-items: center; gap: 8px; padding: 6px 0; border-bottom: 1px solid var(--border); }
.up { display: flex; gap: 8px; align-items: center; margin-top: 8px; }
.file-upload { display: inline-block; cursor: pointer; flex: none; }
.sr { position: absolute; width: 1px; height: 1px; opacity: 0; }
</style>
