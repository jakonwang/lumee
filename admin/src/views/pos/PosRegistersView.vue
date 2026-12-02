<script setup lang="ts">
/**
 * 收银机: the tills of each shop. A register belongs to one location; sales rung up on it take stock from there.
 * Receipt header / footer text (address line, return policy, Wi-Fi…) prints on every receipt from that till.
 */
import { computed, h, onMounted, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import {
  NButton, NCard, NDataTable, NDrawer, NDrawerContent, NForm, NFormItem, NInput, NSelect, NSwitch, NTag, NPopconfirm, useMessage, type DataTableColumns,
} from 'naive-ui'
import { errorMessage } from '@/api/http'
import EmptyState from '@/components/EmptyState.vue'
import { listRegisters, saveRegister, deleteRegister, posBootstrap, type PosRegister } from '@/api/pos'
import { t } from '@/i18n'

const message = useMessage()
const rows = ref<PosRegister[]>([])
const locations = ref<{ id: number; name: string; code: string; type: string }[]>([])
const loading = ref(true)
const typeLabel: Record<string, string> = { store: t('门店'), warehouse: t('仓库'), popup: t('快闪店') }

async function load() {
  loading.value = true
  try {
    const [regs, boot] = await Promise.all([listRegisters(), posBootstrap({})])
    rows.value = regs
    locations.value = boot.locations
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}

const columns: DataTableColumns<PosRegister> = [
  { title: t('收银机'), key: 'name', minWidth: 160, render: (r) => h('span', { style: 'font-weight:600' }, r.name) },
  { title: t('门店'), key: 'location', minWidth: 180, render: (r) => (r.location ? `${r.location.name} · ${r.location.code}` : '—') },
  {
    title: t('班次'), key: 'shift', width: 140,
    render: (r) => (r.open_shift_id
      ? h(NTag, { size: 'small', bordered: false, type: 'success' }, { default: () => t('营业中') })
      : h('span', { style: 'color:var(--ink-muted)' }, t('未开班'))),
  },
  {
    title: t('状态'), key: 'active', width: 100,
    render: (r) => h(NTag, { size: 'small', bordered: false, type: r.active ? 'success' : 'default' }, { default: () => (r.active ? t('启用') : t('停用')) }),
  },
]

const editor = reactive({ show: false, saving: false, id: 0, name: '', location_id: null as number | null, receipt_header: '', receipt_footer: '', active: true })
const locationOptions = computed(() => locations.value.map((l) => ({ label: `${l.name} · ${l.code}（${typeLabel[l.type] ?? l.type}）`, value: l.id })))
function edit(r?: PosRegister) {
  Object.assign(editor, r
    ? { show: true, id: r.id, name: r.name, location_id: r.location_id, receipt_header: r.receipt_header ?? '', receipt_footer: r.receipt_footer ?? '', active: r.active }
    : { show: true, id: 0, name: t('收银台 {0}', [rows.value.length + 1]), location_id: locations.value.find((l) => l.type === 'store')?.id ?? locations.value[0]?.id ?? null, receipt_header: '', receipt_footer: '', active: true })
}
async function save() {
  if (!editor.name.trim() || !editor.location_id) {
    message.warning(t('请填写名称并选择门店'))
    return
  }
  editor.saving = true
  try {
    await saveRegister({ name: editor.name.trim(), location_id: editor.location_id, receipt_header: editor.receipt_header || null, receipt_footer: editor.receipt_footer || null, active: editor.active }, editor.id || undefined)
    editor.show = false
    message.success(t('已保存'))
    load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    editor.saving = false
  }
}
async function remove() {
  try {
    await deleteRegister(editor.id)
    editor.show = false
    load()
  } catch (e) {
    message.error(errorMessage(e))
  }
}
onMounted(load)
</script>

<template>
  <div>
    <div class="page-head">
      <div>
        <div class="eyebrow">POS</div>
        <h1 class="page-title">{{ t('收银机') }}</h1>
        <p class="page-sub">{{ t('每台收银机属于一个门店，收银时从该门店扣减库存，小票上打印门店地址和自定义文字。') }}</p>
      </div>
      <div class="head-actions">
        <RouterLink :to="{ name: 'locations' }"><NButton secondary>{{ t('门店与仓库') }}</NButton></RouterLink>
        <NButton type="primary" :disabled="!locations.length" @click="edit()">{{ t('添加收银机') }}</NButton>
      </div>
    </div>
    <NCard content-style="padding: 0">
      <NDataTable :columns="columns" :data="rows" :loading="loading" :bordered="false" :row-props="(r: PosRegister) => ({ style: 'cursor:pointer', onClick: () => edit(r) })">
        <template #empty>
          <EmptyState :title="t('还没有收银机')" :text="locations.length ? t('添加一台收银机，就可以在门店扫码收银了。') : t('先在「门店与仓库」里添加门店。')">
            <NButton v-if="locations.length" @click="edit()">{{ t('添加收银机') }}</NButton>
          </EmptyState>
        </template>
      </NDataTable>
    </NCard>

    <NDrawer v-model:show="editor.show" :width="440" placement="right">
      <NDrawerContent :title="editor.id ? t('编辑收银机') : t('添加收银机')" closable>
        <NForm label-placement="top">
          <NFormItem :label="t('名称')"><NInput v-model:value="editor.name" maxlength="60" /></NFormItem>
          <NFormItem :label="t('门店')"><NSelect v-model:value="editor.location_id" :options="locationOptions" /></NFormItem>
          <NFormItem :label="t('小票抬头')"><NInput v-model:value="editor.receipt_header" type="textarea" :autosize="{ minRows: 2 }" :placeholder="t('如：营业时间、税号、Wi-Fi')" maxlength="1000" /></NFormItem>
          <NFormItem :label="t('小票页脚')"><NInput v-model:value="editor.receipt_footer" type="textarea" :autosize="{ minRows: 2 }" :placeholder="t('如：退换货政策、感谢语')" maxlength="1000" /></NFormItem>
          <NFormItem :label="t('启用')"><NSwitch v-model:value="editor.active" /></NFormItem>
        </NForm>
        <template #footer>
          <NPopconfirm v-if="editor.id" @positive-click="remove">
            <template #trigger><NButton quaternary type="error">{{ t('删除') }}</NButton></template>
            {{ t('确定删除这台收银机？有班次记录的收银机只能停用。') }}
          </NPopconfirm>
          <div style="flex: 1" />
          <NButton @click="editor.show = false">{{ t('取消') }}</NButton>
          <NButton type="primary" :loading="editor.saving" style="margin-left: 8px" @click="save">{{ t('保存') }}</NButton>
        </template>
      </NDrawerContent>
    </NDrawer>
  </div>
</template>

<style scoped>
.page-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
.head-actions { display: flex; gap: 8px; }
</style>
