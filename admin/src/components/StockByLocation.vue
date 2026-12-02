<script setup lang="ts">
/** "按地点" popover on a variant: its stock at each shop / warehouse, editable (saved right away). */
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { NButton, NInputNumber, NPopover, NSpin, useMessage } from 'naive-ui'
import { errorMessage } from '@/api/http'
import { updateVariantLevels, variantLevels, type VariantLevel } from '@/api/locations'
import { t } from '@/i18n'

const props = defineProps<{ variantId: number }>()
const emit = defineEmits<{ updated: [inventory: number] }>()
const message = useMessage()
const show = ref(false)
const loading = ref(false)
const saving = ref(false)
const levels = ref<VariantLevel[]>([])
const edits = ref<Record<number, number>>({})

async function load() {
  loading.value = true
  try {
    levels.value = await variantLevels(props.variantId)
    edits.value = Object.fromEntries(levels.value.map((l) => [l.location_id, l.available]))
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}

function onShow(v: boolean) {
  show.value = v
  if (v) load()
}

const changed = computed(() => levels.value.filter((l) => (edits.value[l.location_id] ?? 0) !== l.available))
const total = computed(() => levels.value.reduce((s, l) => s + (edits.value[l.location_id] ?? 0), 0))

async function save() {
  saving.value = true
  try {
    const res = await updateVariantLevels(props.variantId, changed.value.map((l) => ({ location_id: l.location_id, available: edits.value[l.location_id] ?? 0 })), t('按地点调整'))
    levels.value = res.data
    emit('updated', res.inventory)
    message.success(t('库存已更新'))
    show.value = false
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <NPopover trigger="click" placement="bottom-end" :show="show" style="width: 320px" @update:show="onShow">
    <template #trigger>
      <button type="button" class="trig">{{ t('按地点') }}</button>
    </template>
    <NSpin :show="loading">
      <div class="pop">
        <div class="title">{{ t('各地点库存') }}</div>
        <div v-for="l in levels" :key="l.location_id" class="row" :class="{ off: !l.active }">
          <div class="name">
            {{ l.name }}
            <span class="tag">{{ l.ships_online ? t('发货') : l.pickup_enabled ? t('自提') : l.code }}</span>
          </div>
          <NInputNumber v-model:value="edits[l.location_id]" size="small" :show-button="false" style="width: 90px" />
        </div>
        <div class="foot">
          <span class="muted">{{ t('合计 {0}', [total]) }}</span>
          <div class="btns">
            <RouterLink :to="{ name: 'locations' }" class="link">{{ t('管理地点') }}</RouterLink>
            <NButton size="small" type="primary" :disabled="!changed.length" :loading="saving" @click="save">{{ t('保存') }}</NButton>
          </div>
        </div>
      </div>
    </NSpin>
  </NPopover>
</template>

<style scoped>
.trig { border: 0; background: none; color: var(--brand-500); font-size: 12px; cursor: pointer; padding: 2px 0; white-space: nowrap; }
.pop { display: grid; gap: 8px; }
.title { font-weight: 600; font-size: 13px; }
.row { display: flex; justify-content: space-between; align-items: center; gap: 8px; font-size: 13px; }
.row.off { opacity: .55; }
.name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tag { font-size: 11px; color: var(--ink-muted); margin-left: 4px; }
.foot { display: flex; justify-content: space-between; align-items: center; border-top: 1px solid var(--border); padding-top: 8px; }
.btns { display: flex; align-items: center; gap: 10px; }
.link { font-size: 12px; color: var(--brand-500); }
.muted { color: var(--ink-muted); font-size: 12px; }
</style>
