<script setup lang="ts">
/**
 * Local pickup now lives on the locations themselves (商品 › 门店与仓库): each shop has its own address, opening hours,
 * pickup switch and stock. This card shows which shops offer pickup and links there.
 */
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { NButton, NCard } from 'naive-ui'
import { listLocations, type StoreLocation } from '@/api/locations'
import { t } from '@/i18n'

const shops = ref<StoreLocation[]>([])
const loaded = ref(false)

onMounted(async () => {
  try {
    shops.value = (await listLocations()).data.filter((l) => l.pickup_enabled && l.active)
  } catch { /* no products permission: the link is enough */ }
  loaded.value = true
})
</script>

<template>
  <NCard :title="t('到店自提')" size="small">
    <p class="muted">{{ t('开启了「到店自提」的门店会出现在结账页，买家可以选择到店取货，订单从这家门店出库。') }}</p>
    <ul v-if="shops.length" class="list">
      <li v-for="s in shops" :key="s.id"><strong>{{ s.name }}</strong><span class="muted"> · {{ s.address_line || s.code }}</span></li>
    </ul>
    <p v-else-if="loaded" class="muted">{{ t('还没有开放自提的门店') }}</p>
    <div class="foot">
      <RouterLink :to="{ name: 'locations' }"><NButton size="small" type="primary">{{ t('管理门店与仓库') }}</NButton></RouterLink>
    </div>
  </NCard>
</template>

<style scoped>
.muted { color: var(--ink-muted); font-size: 12px; margin: 0 0 10px; }
.list { margin: 0 0 10px; padding-left: 18px; font-size: 13px; display: grid; gap: 4px; }
.list .muted { margin: 0; }
.foot { display: flex; justify-content: flex-end; }
</style>
