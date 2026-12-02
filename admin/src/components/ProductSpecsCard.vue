<script setup lang="ts">
/**
 * Product editor › 规格参数: the spec template of the product's line (plus store-wide specs) as a grouped form,
 * highlights (≤ 6), materials and care, and "AI 提取" that reads them from the description / supplier page.
 * Values are saved with the product (specs[], highlights, materials, care).
 */
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { NButton, NCard, NIcon, NInput, NSelect, useMessage } from 'naive-ui'
import { AddOutline, CloseOutline, SparklesOutline } from '@vicons/ionicons5'
import { errorMessage } from '@/api/http'
import { extractSpecs, listAttributes } from '@/api/productAttributes'
import type { ProductAttribute } from '@/api/products'
import { t } from '@/i18n'

const props = defineProps<{ productId: number | null; lineIds: number[] }>()
const values = defineModel<Record<number, string | null>>('values', { required: true })
const highlights = defineModel<string[]>('highlights', { required: true })
const materials = defineModel<string>('materials', { required: true })
const care = defineModel<string>('care', { required: true })
const emit = defineEmits<{ certifications: [codes: string[]] }>()

const MAX_HIGHLIGHTS = 6
const message = useMessage()
const library = ref<ProductAttribute[]>([])
const loaded = ref(false)
const extracting = ref(false)

onMounted(async () => {
  try {
    library.value = (await listAttributes()).data
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loaded.value = true
  }
})

// Store-wide specs, the line's and its brand's, and anything this product already has a value for
const attrs = computed(() => library.value.filter((a) => !a.product_line_id || props.lineIds.includes(a.product_line_id)
  || (values.value[a.id] ?? '') !== ''))
const groups = computed(() => {
  const out = new Map<string, ProductAttribute[]>()
  for (const a of attrs.value) {
    const g = a.group || t('其他')
    out.set(g, [...(out.get(g) ?? []), a])
  }
  return [...out.entries()]
})
const filled = computed(() => attrs.value.filter((a) => (values.value[a.id] ?? '') !== '').length)
const boolOptions = [{ value: '1', label: t('是') }, { value: '0', label: t('否') }]

function set(id: number, v: string | null) {
  values.value = { ...values.value, [id]: v }
}

async function aiFill() {
  if (!props.productId) return
  extracting.value = true
  try {
    const x = await extractSpecs(props.productId)
    let n = 0
    const next = { ...values.value }
    for (const s of x.specs) {
      if ((next[s.attribute_id] ?? '') === '') { next[s.attribute_id] = s.value; n++ }
    }
    values.value = next
    if (!highlights.value.filter((h) => h.trim()).length && x.highlights.length) { highlights.value = x.highlights; n++ }
    if (!materials.value.trim() && x.materials) { materials.value = x.materials; n++ }
    if (!care.value.trim() && x.care) { care.value = x.care; n++ }
    if (x.certifications.length) emit('certifications', x.certifications)
    n ? message.success(t('AI 填入了 {0} 项，请检查后保存', [n])) : message.info(t('描述里没有找到新的规格信息'))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    extracting.value = false
  }
}
</script>

<template>
  <NCard size="small">
    <template #header>{{ t('规格参数') }} <span v-if="attrs.length" class="count">{{ t('已填 {0} / {1}', [filled, attrs.length]) }}</span></template>
    <template #header-extra>
      <NButton v-if="productId" size="small" secondary :loading="extracting" @click="aiFill">
        <template #icon><NIcon><SparklesOutline /></NIcon></template>{{ t('AI 提取') }}
      </NButton>
    </template>

    <p v-if="loaded && !attrs.length" class="hint">
      {{ t('还没有规格参数。') }}<RouterLink :to="{ name: 'product-attributes' }">{{ t('去建立规格参数库') }}</RouterLink>{{ t('，商品页会显示专业的参数表，也能做成筛选和对比。') }}
    </p>

    <div v-for="[g, list] in groups" :key="g" class="group">
      <div class="gname">{{ g }}</div>
      <div class="fields">
        <label v-for="a in list" :key="a.id" class="field">
          <span class="fname">{{ a.name }}<em v-if="a.filterable">{{ t('筛选') }}</em></span>
          <NSelect v-if="a.type === 'bool'" :value="values[a.id] ?? null" :options="boolOptions" clearable size="small" :placeholder="t('未填')" @update:value="(v: string | null) => set(a.id, v)" />
          <NSelect v-else-if="a.type === 'select'" :value="values[a.id] ?? null" :options="a.options.map((o) => ({ value: o, label: o }))" clearable filterable size="small" :placeholder="t('未填')" @update:value="(v: string | null) => set(a.id, v)" />
          <NInput v-else :value="values[a.id] ?? ''" size="small" :placeholder="a.type === 'number' ? t('数字') : t('未填')" :maxlength="250" @update:value="(v: string) => set(a.id, v)">
            <template v-if="a.unit" #suffix><span class="unit">{{ a.unit }}</span></template>
          </NInput>
        </label>
      </div>
    </div>

    <div class="group">
      <div class="gname sec">
        <span>{{ t('卖点（最多 {0} 条，显示在参数表旁）', [MAX_HIGHLIGHTS]) }}</span>
        <NButton size="tiny" quaternary :disabled="highlights.length >= MAX_HIGHLIGHTS" @click="highlights = [...highlights, '']">
          <template #icon><NIcon><AddOutline /></NIcon></template>{{ t('添加') }}
        </NButton>
      </div>
      <div v-for="(_, i) in highlights" :key="i" class="hl">
        <span class="hl-n">{{ String(i + 1).padStart(2, '0') }}</span>
        <NInput v-model:value="highlights[i]" size="small" maxlength="160" :placeholder="t('例如：防氧化镀层，日常佩戴不褪色')" />
        <button type="button" class="x" :aria-label="t('删除')" @click="highlights = highlights.filter((_, j) => j !== i)"><NIcon><CloseOutline /></NIcon></button>
      </div>
    </div>

    <div class="row2">
      <div>
        <div class="gname">{{ t('材质') }}</div>
        <NInput v-model:value="materials" type="textarea" :autosize="{ minRows: 2, maxRows: 6 }" maxlength="2000" :placeholder="t('例如：925 纯银，镀 18K 金 2 微米')" />
      </div>
      <div>
        <div class="gname">{{ t('保养说明') }}</div>
        <NInput v-model:value="care" type="textarea" :autosize="{ minRows: 2, maxRows: 6 }" maxlength="2000" :placeholder="t('例如：避免接触香水，用软布擦拭')" />
      </div>
    </div>
  </NCard>
</template>

<style scoped>
.count { font-weight: 400; color: var(--ink-muted); font-size: 13px; margin-left: 6px; }
.hint { color: var(--ink-muted); font-size: 13px; margin: 0 0 8px; }
.group { margin-bottom: 16px; }
.gname { font-size: 12px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-muted); margin-bottom: 8px; font-weight: 500; }
.gname.sec { display: flex; justify-content: space-between; align-items: center; text-transform: none; letter-spacing: 0; font-size: 13px; }
.fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px 14px; }
.field { display: grid; gap: 4px; }
.fname { font-size: 13px; display: flex; align-items: center; gap: 6px; }
.fname em { font-style: normal; font-size: 11px; color: var(--brand-600, #0e8a5f); background: var(--brand-50); border-radius: 999px; padding: 0 6px; }
.unit { color: var(--ink-muted); font-size: 12px; }
.hl { display: flex; gap: 10px; align-items: center; padding: 4px 0; }
.hl-n { font-size: 12px; color: var(--brand-500); font-variant-numeric: tabular-nums; }
.x { border: 0; background: none; cursor: pointer; color: var(--ink-muted); padding: 4px; display: inline-flex; }
.x:hover { color: var(--ink); }
.row2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
@container (max-width: 560px) { .row2 { grid-template-columns: 1fr; } }
</style>
