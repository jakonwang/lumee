<script setup lang="ts">
/** A theme's home page as an SVG miniature (contract K6); the colours are the theme's own */
import { computed } from 'vue'
import type { Wireframe } from '@/api/theme'
import { layoutWireframe } from './wireframe'

const props = withDefaults(defineProps<{ wireframe: Wireframe; label: string; width?: number }>(), { width: 240 })
const layout = computed(() => layoutWireframe(props.wireframe, props.width))
</script>

<template>
  <svg class="wire" :viewBox="`0 0 ${layout.width} ${layout.height}`" role="img" :aria-label="label" preserveAspectRatio="xMidYMin meet">
    <rect v-for="(s, i) in layout.shapes" :key="i" :x="s.x" :y="s.y" :width="s.w" :height="s.h" :rx="s.r || undefined" :fill="s.fill" :data-kind="s.kind" />
  </svg>
</template>

<style scoped>
.wire { display: block; width: 100%; height: auto; }
</style>
