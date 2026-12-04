<script setup lang="ts">
/**
 * 主题设置 › the theme's own styles (schema.styles, e.g. Maison Champagne / Noir / Sterling) and the regional
 * style kits. Clicking one emits `apply`; the editor sets the values with applyStyleSettings (blocks.ts).
 * The active style is the one whose settings all equal the current values.
 */
import { computed } from 'vue'
import { NIcon } from 'naive-ui'
import { CheckmarkCircle } from '@vicons/ionicons5'
import type { StyleKit, ThemeConfig, ThemeSchema } from '@/api/theme'
import { styleDots, styleIsActive } from './blocks'
import { t } from '@/i18n'

const props = defineProps<{ schema: ThemeSchema; config: ThemeConfig }>()
const emit = defineEmits<{ apply: [kit: StyleKit, kind: 'style' | 'kit'] }>()

const styles = computed(() => Object.entries(props.schema.styles ?? {}).map(([key, s]) => ({
  key, ...s, dots: styleDots(s.settings), active: styleIsActive(props.schema, props.config, s.settings),
})))
const kits = computed(() => Object.entries(props.schema.kits ?? {}).map(([key, k]) => ({ key, ...k })))
</script>

<template>
  <div v-if="styles.length || kits.length" class="switcher">
    <div v-if="styles.length" class="group">
      <div class="g-title">{{ t('主题风格') }}<span>{{ t('主题自带的几种配色和字体组合') }}</span></div>
      <div class="styles" role="list">
        <button v-for="s in styles" :key="s.key" type="button" role="listitem" class="style" :class="{ on: s.active }" :aria-pressed="s.active"
          @click="emit('apply', s, 'style')">
          <span class="dots" aria-hidden="true"><i v-for="(c, i) in s.dots" :key="i" :style="{ background: c }" /></span>
          <span class="s-text"><strong>{{ s.name }}</strong><span>{{ s.description }}</span></span>
          <NIcon v-if="s.active" class="tick" size="16" :aria-label="t('当前风格')"><CheckmarkCircle /></NIcon>
        </button>
      </div>
    </div>
    <div v-if="kits.length" class="group">
      <div class="g-title">{{ t('风格包') }}<span>{{ t('按地区一键套用版式、字体和配色（保留品牌主色）') }}</span></div>
      <button v-for="k in kits" :key="k.key" type="button" class="kit" @click="emit('apply', k, 'kit')">
        <strong>{{ k.name }}</strong><span>{{ k.description }}</span>
      </button>
    </div>
  </div>
</template>

<style scoped>
.switcher { display: grid; gap: 16px; margin-bottom: 16px; }
.group { display: grid; gap: 6px; }
.g-title { font-size: 13px; font-weight: 600; display: grid; gap: 2px; margin-bottom: 2px; }
.g-title span { font-size: 12px; font-weight: 400; color: var(--ink-muted); }
.styles { display: grid; gap: 6px; }
.style {
  display: flex; align-items: center; gap: 10px; text-align: start; padding: 8px 10px; border-radius: 8px;
  border: 1px solid var(--border); background: var(--surface); cursor: pointer; font: inherit; color: var(--ink);
}
.style:hover { border-color: var(--brand-300); background: var(--brand-50); }
.style.on { border-color: var(--brand-500, #12A06B); }
.dots { display: flex; flex: none; }
.dots i { width: 14px; height: 14px; border-radius: 50%; border: 1px solid rgba(0, 0, 0, .12); margin-inline-start: -4px; }
.dots i:first-child { margin-inline-start: 0; }
.s-text { flex: 1; min-width: 0; display: grid; gap: 2px; }
.s-text strong { font-size: 13px; font-weight: 600; }
.s-text span { font-size: 12px; color: var(--ink-muted); line-height: 1.4; }
.tick { color: var(--brand-600, #0E8A5F); flex: none; }
.kit { display: grid; gap: 2px; text-align: start; padding: 8px 10px; border-radius: 8px; border: 1px solid var(--border); background: var(--surface); cursor: pointer; font: inherit; color: var(--ink); }
.kit:hover { border-color: var(--brand-300); background: var(--brand-50); }
.kit strong { font-size: 13px; font-weight: 600; }
.kit span { font-size: 12px; color: var(--ink-muted); line-height: 1.4; }
</style>
