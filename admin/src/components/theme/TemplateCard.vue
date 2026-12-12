<script setup lang="ts">
/**
 * One design in the template library: its picture (a real screenshot when there is one, else the drawn
 * wireframe, else a miniature in its own colours and fonts), name, industry and layout, and the actions —
 * preview, use, favourite and "compare".
 */
import { computed } from 'vue'
import { NButton, NCheckbox, NIcon, NTag, NTooltip } from 'naive-ui'
import { EyeOutline, Heart, HeartOutline } from '@vicons/ionicons5'
import type { Wireframe } from '@/api/theme'
import ThemeWireframe from '@/components/theme/ThemeWireframe.vue'
import { t } from '@/i18n'

export interface CardPreset {
  key: string
  name: string
  industry: string
  description: string
  theme: string
  layout: string
  colors: { primary: string; background: string; text: string; accent: string }
  heading_font: string | null
  body_font: string | null
  style: { radius?: string; buttons?: string; cards?: string; image_ratio?: string; density?: string }
  headline: string
  eyebrow: string
  button: string
  announcement: string
  wireframe?: Wireframe | null
  screenshot?: string | null
  is_new?: boolean
}

const props = defineProps<{
  preset: CardPreset
  industryLabel: string
  recommended?: boolean
  favorite?: boolean
  comparing?: boolean
  /** The compare list is full and this one is not in it */
  compareDisabled?: boolean
  adding?: boolean
  /** The short card of the "适合你店铺" row: no description, colours or compare */
  compact?: boolean
}>()
const emit = defineEmits<{ preview: []; use: []; favorite: []; compare: [] }>()

const upper = computed(() => props.preset.theme === 'bold')
function radius(kind: 'card' | 'btn') {
  const p = props.preset
  const r = p.style.radius && p.style.radius !== 'theme' ? Number(p.style.radius) : (p.theme === 'aurora' ? 12 : p.theme === 'fresh' ? 10 : 0)
  if (kind === 'btn') {
    if (p.style.buttons === 'pill') return '999px'
    if (p.style.buttons === 'square') return '0'
    if (p.style.buttons === 'rounded') return '4px'
    return p.theme === 'luxe' || p.theme === 'bold' ? '0' : '999px'
  }
  return `${Math.round(r / 3)}px`
}
const miniStyle = computed(() => {
  const p = props.preset
  return {
    '--p': p.colors.primary, '--bg': p.colors.background, '--tx': p.colors.text, '--ac': p.colors.accent,
    '--hf': `'${p.heading_font}', serif`, '--bf': `'${p.body_font}', sans-serif`,
    '--rc': radius('card'), '--rb': radius('btn'),
    '--ratio': (p.style.image_ratio ?? '4/5').replace('/', ' / '),
  }
})
</script>

<template>
  <article class="card" :class="{ comparing }">
    <div class="pic">
      <button v-if="preset.screenshot" type="button" class="mini shot" :aria-label="t('预览 {0}', [preset.name])" @click="emit('preview')">
        <img :src="preset.screenshot" :alt="preset.name" loading="lazy">
        <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
      </button>
      <button v-else-if="preset.wireframe" type="button" class="mini wf" :aria-label="t('预览 {0}', [preset.name])" @click="emit('preview')">
        <ThemeWireframe :wireframe="preset.wireframe" :label="preset.name" />
        <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
      </button>
      <button v-else type="button" class="mini" :class="{ upper }" :style="miniStyle" :aria-label="t('预览 {0}', [preset.name])" @click="emit('preview')">
        <span class="m-ann">{{ preset.announcement }}</span>
        <span class="m-head"><span class="m-logo">LOGO</span><span class="m-nav"><i /><i /><i /></span></span>
        <span class="m-hero">
          <span v-if="preset.eyebrow" class="m-eye">{{ preset.eyebrow }}</span>
          <span class="m-h1">{{ preset.headline }}</span>
          <span v-if="preset.button" class="m-btn">{{ preset.button }}</span>
        </span>
        <span class="m-grid"><i /><i /><i /><i /></span>
        <span class="m-hover"><NIcon><EyeOutline /></NIcon> {{ t('预览') }}</span>
      </button>
      <button type="button" class="fav" :class="{ on: favorite }" :aria-pressed="!!favorite" :aria-label="favorite ? t('取消收藏 {0}', [preset.name]) : t('收藏 {0}', [preset.name])" @click="emit('favorite')">
        <NIcon><component :is="favorite ? Heart : HeartOutline" /></NIcon>
      </button>
    </div>
    <div class="info">
      <div class="name-row">
        <span class="name">{{ preset.name }}</span>
        <NTag v-if="recommended" size="small" :bordered="false" type="success">{{ t('推荐') }}</NTag>
        <NTag v-if="preset.is_new" size="small" :bordered="false" type="success">{{ t('新') }}</NTag>
      </div>
      <div class="meta">{{ industryLabel }} · {{ t('基于 {0} 版式', [preset.layout]) }}</div>
      <template v-if="!compact">
        <p class="desc">{{ preset.description }}</p>
        <div class="swatches">
          <NTooltip v-for="(c, k) in preset.colors" :key="k" :show-arrow="false"><template #trigger><span :style="{ background: c }" /></template>{{ c }}</NTooltip>
          <span class="fonts">{{ preset.heading_font }} / {{ preset.body_font }}</span>
        </div>
      </template>
    </div>
    <div class="acts">
      <NCheckbox v-if="!compact" :checked="!!comparing" :disabled="compareDisabled" size="small" class="cmp" @update:checked="emit('compare')">{{ t('加入对比') }}</NCheckbox>
      <NButton size="small" secondary @click="emit('preview')">{{ t('预览') }}</NButton>
      <NButton size="small" type="primary" :loading="adding" @click="emit('use')">{{ t('使用') }}</NButton>
    </div>
  </article>
</template>

<style scoped>
.meta { color: var(--ink-muted); font-size: 12px; }
.card { border: 1px solid var(--border); border-radius: 14px; background: var(--surface, #fff); overflow: hidden; display: flex; flex-direction: column; transition: box-shadow .2s, border-color .2s; }
.card:hover, .card.comparing { border-color: var(--brand-300, #8FD3B4); }
.card:hover { box-shadow: 0 8px 24px rgba(16, 24, 20, .06); }
.pic { position: relative; }
.fav { position: absolute; top: 8px; right: 8px; z-index: 2; width: 30px; height: 30px; border-radius: 50%; border: 1px solid var(--border); background: rgba(255, 255, 255, .92); color: var(--ink-muted); display: grid; place-items: center; font-size: 16px; cursor: pointer; opacity: 0; transition: opacity .15s, color .15s; }
.card:hover .fav, .fav.on, .fav:focus-visible { opacity: 1; }
.fav.on { color: var(--brand-600, #0E8A5F); border-color: var(--brand-300, #8FD3B4); }
@media (hover: none) { .fav { opacity: 1; } }
.info { padding: 12px 14px 0; display: grid; gap: 4px; flex: 1; align-content: start; }
.name-row { display: flex; align-items: center; gap: 6px; }
.name { font-weight: 600; font-size: 14px; }
.desc { margin: 4px 0 0; font-size: 12.5px; line-height: 1.6; color: var(--ink-muted); display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
.swatches { display: flex; align-items: center; gap: 4px; margin-top: 6px; }
.swatches > span:not(.fonts) { width: 14px; height: 14px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, .12); }
.fonts { margin-left: 6px; font-size: 11px; color: var(--ink-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.acts { display: flex; align-items: center; justify-content: flex-end; gap: 6px; padding: 12px 14px 14px; }
.cmp { margin-right: auto; font-size: 12.5px; }

/* Miniature storefront in the template's own colours and fonts */
.mini { position: relative; display: flex; flex-direction: column; width: 100%; aspect-ratio: 4 / 3.3; padding: 0; border: 0; border-bottom: 1px solid var(--border); background: var(--bg); color: var(--tx); font-family: var(--bf); cursor: pointer; overflow: hidden; text-align: center; }
.mini.wf, .mini.shot { display: block; background: #F3F4F3; }
.mini.wf :deep(svg) { width: 100%; }
.mini.shot img { width: 100%; height: 100%; object-fit: cover; object-position: top; display: block; }
.m-ann { display: block; background: var(--p); color: var(--bg); font-size: 7px; letter-spacing: .12em; text-transform: uppercase; padding: 3px 8px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.m-head { display: flex; align-items: center; justify-content: space-between; padding: 7px 12px; border-bottom: 1px solid color-mix(in srgb, var(--tx) 10%, transparent); }
.m-logo { font-family: var(--hf); font-size: 10px; letter-spacing: .2em; }
.m-nav { display: flex; gap: 5px; }
.m-nav i { width: 16px; height: 3px; border-radius: 2px; background: color-mix(in srgb, var(--tx) 30%, transparent); }
.m-hero { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px; padding: 10px 14px; background: color-mix(in srgb, var(--ac) 35%, var(--bg)); }
.m-eye { font-size: 7px; letter-spacing: .22em; text-transform: uppercase; opacity: .7; }
.m-h1 { font-family: var(--hf); font-size: 19px; line-height: 1.1; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.upper .m-h1 { text-transform: uppercase; font-weight: 700; }
.m-btn { margin-top: 2px; background: var(--p); color: var(--bg); font-size: 7px; letter-spacing: .14em; text-transform: uppercase; padding: 5px 12px; border-radius: var(--rb); }
.m-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; padding: 8px 12px 10px; }
.m-grid i { aspect-ratio: var(--ratio); border-radius: var(--rc); background: color-mix(in srgb, var(--tx) 9%, var(--bg)); }
.m-hover { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 6px; background: rgba(0, 0, 0, .35); color: #fff; font-size: 13px; font-family: system-ui, sans-serif; opacity: 0; transition: opacity .2s; }
.mini:hover .m-hover, .mini:focus-visible .m-hover { opacity: 1; }
</style>
