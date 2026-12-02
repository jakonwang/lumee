<script setup lang="ts">
/** The AI 店长 console's compact page head: title (with an optional count) and one line of explanation; actions on the right. */
defineProps<{ title: string; sub?: string; count?: number }>()
</script>

<template>
  <div class="head">
    <div class="head-text">
      <h1 class="page-title">{{ title }}<span v-if="count" class="pill count">{{ count }}</span></h1>
      <p v-if="sub" class="page-sub" :title="sub">{{ sub }}</p>
    </div>
    <div v-if="$slots.default" class="head-actions"><slot /></div>
  </div>
</template>

<style scoped src="./manager.css"></style>
<style scoped>
.head { align-items: center; }
.head-text { min-width: 0; flex: 1; }
.page-title { font-size: 20px; line-height: 28px; display: flex; align-items: center; }
.page-sub { margin: 2px 0 0; font-size: 13px; color: var(--ink-muted); max-width: 860px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.count { margin-left: 10px; }
</style>
