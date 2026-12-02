<script setup lang="ts">
/**
 * 门店与仓库: every place that holds stock — shops (with local pickup and opening hours), warehouses that ship web
 * orders for chosen markets, and pop-ups. A table and a drawer editor; stock per location is edited on the product
 * page ("按地点") and moved between locations with transfers (库存调拨).
 */
import { computed, h, onMounted, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import {
  NButton, NCard, NDataTable, NDrawer, NDrawerContent, NInput, NInputNumber, NSelect, NSwitch, NRadioGroup, NRadioButton,
  NTimePicker, NSpin, NPopconfirm, NTag, NIcon, useMessage, type DataTableColumns,
} from 'naive-ui'
import { ArrowUpOutline, ArrowDownOutline, OpenOutline } from '@vicons/ionicons5'
import { errorMessage } from '@/api/http'
import EmptyState from '@/components/EmptyState.vue'
import {
  deleteLocation, fullWeek, listLocations, reorderLocations, saveLocation, saveLocatorSettings,
  type CountryOption, type DayHours, type LocationInput, type LocationType, type MarketOption, type StoreLocation,
} from '@/api/locations'
import { t } from '@/i18n'
import { useAuth } from '@/stores/auth'

const message = useMessage()
const auth = useAuth()
const storefrontStores = computed(() => (auth.currentStore?.storefront_url ? `${auth.currentStore.storefront_url}/stores` : ''))
const loading = ref(true)
const rows = ref<StoreLocation[]>([])
const markets = ref<MarketOption[]>([])
const countries = ref<CountryOption[]>([])

const typeLabels: Record<LocationType, string> = { store: t('门店'), warehouse: t('仓库'), popup: t('快闪店') }
const dayNames = [t('周日'), t('周一'), t('周二'), t('周三'), t('周四'), t('周五'), t('周六')]
const countryName = (code: string | null) => (code ? countries.value.find((c) => c.code === code)?.name ?? code : '—')
const marketNames = (ids: number[]) => (ids.length ? ids.map((id) => markets.value.find((m) => m.id === id)?.name ?? `#${id}`).join('、') : t('全部市场'))

async function load() {
  loading.value = true
  try {
    const res = await listLocations()
    rows.value = res.data
    markets.value = res.markets
    countries.value = res.countries
    showCounts.value = !!res.locator?.show_counts
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    loading.value = false
  }
}

// Storefront: exact stock counts in "pick up in store" (off = in stock / low / out only)
const showCounts = ref(false)
async function toggleCounts(v: boolean) {
  showCounts.value = v
  try {
    await saveLocatorSettings({ show_counts: v })
    message.success(t('已保存'))
  } catch (e) {
    showCounts.value = !v
    message.error(errorMessage(e))
  }
}

async function move(r: StoreLocation, dir: -1 | 1) {
  const list = [...rows.value]
  const i = list.findIndex((x) => x.id === r.id)
  const j = i + dir
  if (j < 0 || j >= list.length) return
  ;[list[i], list[j]] = [list[j], list[i]]
  rows.value = list
  try {
    await reorderLocations(list.map((x) => x.id))
  } catch (e) {
    message.error(errorMessage(e))
    load()
  }
}

const columns: DataTableColumns<StoreLocation> = [
  {
    title: t('地点'), key: 'name', minWidth: 240,
    render: (r) => h('div', { class: 'lcell' }, [
      h('div', { class: 'ltitle' }, [
        r.name,
        h('span', { class: 'kind' }, typeLabels[r.type]),
        r.is_default ? h('span', { class: 'kind main' }, t('默认')) : null,
        !r.active ? h('span', { class: 'kind' }, t('已停用')) : null,
      ]),
      h('div', { class: 'lsub' }, [h('span', { class: 'code' }, r.code), ' · ', countryName(r.country), r.address_line ? ` · ${r.address_line}` : '']),
    ]),
  },
  {
    title: t('用途'), key: 'use', width: 220,
    render: (r) => h('div', { class: 'uses' }, [
      r.ships_online ? h(NTag, { size: 'small', type: 'success', bordered: false }, () => t('发线上订单')) : null,
      r.pickup_enabled ? h(NTag, { size: 'small', bordered: false }, () => t('到店自提')) : null,
      !r.ships_online && !r.pickup_enabled ? h('span', { class: 'muted' }, t('仅存放库存')) : null,
    ]),
  },
  {
    title: t('服务市场'), key: 'markets', width: 180,
    render: (r) => h('span', { class: r.ships_online ? '' : 'muted' }, r.ships_online ? marketNames(r.market_ids) : '—'),
  },
  {
    title: t('库存'), key: 'units', width: 130,
    render: (r) => h('span', { class: 'count' }, [h('strong', r.units.toLocaleString()), ' ', t('件'), h('span', { class: 'muted' }, ` / ${r.skus} SKU`)]),
  },
  {
    title: t('营业时间'), key: 'hours', minWidth: 200,
    render: (r) => h('div', { class: 'hours' }, [
      r.open_now !== null ? h('span', { class: ['dot', r.open_now ? 'on' : ''] }) : null,
      h('span', { class: 'lsub' }, r.hours_text || '—'),
    ]),
  },
  {
    title: '', key: 'order', width: 76,
    render: (r) => h('div', { class: 'order', onClick: (e: MouseEvent) => e.stopPropagation() }, [
      h('button', { class: 'x', 'aria-label': t('上移'), onClick: () => move(r, -1) }, h(NIcon, null, () => h(ArrowUpOutline))),
      h('button', { class: 'x', 'aria-label': t('下移'), onClick: () => move(r, 1) }, h(NIcon, null, () => h(ArrowDownOutline))),
    ]),
  },
]

// ---- editor ----
const open = ref(false)
const busy = ref(false)
const editing = ref<StoreLocation | null>(null)
const blank = (): LocationInput => ({
  name: '', code: '', type: 'store', country: null, address: { address1: '', address2: '', city: '', province: '', zip: '', phone: '' },
  lat: null, lng: null, hours: { days: fullWeek([]), note: '' }, timezone: null, pickup_enabled: true, pickup_lead_minutes: 120,
  pickup_instructions: '', pickup_requires_stock: true, show_on_locator: true, ships_online: false, market_ids: [], priority: 10, active: true,
})
const form = reactive<LocationInput>(blank())
const hasHours = ref(true)

function edit(r?: StoreLocation) {
  editing.value = r ?? null
  const b = blank()
  Object.assign(form, r
    ? {
        name: r.name, code: r.code, type: r.type, country: r.country, address: { ...b.address, ...r.address }, lat: r.lat, lng: r.lng,
        hours: { days: fullWeek(r.hours.days), note: r.hours.note }, timezone: r.timezone, pickup_enabled: r.pickup_enabled,
        pickup_lead_minutes: r.pickup_lead_minutes, pickup_instructions: r.pickup_instructions ?? '', ships_online: r.ships_online,
        pickup_requires_stock: r.pickup_requires_stock ?? true, show_on_locator: r.show_on_locator ?? true,
        market_ids: [...r.market_ids], priority: r.priority, active: r.active,
      }
    : b)
  hasHours.value = r ? r.hours.days.length > 0 : true
  open.value = true
}

function setType(type: LocationType) {
  form.type = type
  if (!editing.value) {   // sensible defaults for a new location
    form.pickup_enabled = type !== 'warehouse'
    form.ships_online = type === 'warehouse'
  }
}

function copyMonday() {
  const mon = form.hours.days[0]
  form.hours.days = form.hours.days.map((d, i) => (i === 0 || i === 6 ? d : { ...d, open: mon.open, close: mon.close, closed: mon.closed }))
}

const countryOptions = computed(() => countries.value.map((c) => ({ label: `${c.name} (${c.code})`, value: c.code })))
const marketOptions = computed(() => markets.value.map((m) => ({ label: `${m.name} · ${m.currency}`, value: m.id })))
const mapUrl = computed(() => (form.lat !== null && form.lng !== null ? `https://www.openstreetmap.org/?mlat=${form.lat}&mlon=${form.lng}#map=16/${form.lat}/${form.lng}` : null))

async function save() {
  if (!form.name.trim()) {
    message.error(t('请填写名称'))
    return
  }
  busy.value = true
  try {
    const body: LocationInput = {
      ...form,
      code: form.code.trim().toUpperCase(),
      hours: { days: hasHours.value ? form.hours.days.map((d: DayHours) => ({ ...d, closed: d.closed || !d.open || !d.close })) : [], note: form.hours.note },
    }
    await saveLocation(editing.value?.id ?? null, body)
    message.success(t('已保存'))
    open.value = false
    load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

async function remove() {
  if (!editing.value) return
  busy.value = true
  try {
    await deleteLocation(editing.value.id)
    message.success(t('已删除'))
    open.value = false
    load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}

const totalUnits = computed(() => rows.value.reduce((s, r) => s + r.units, 0))

onMounted(load)
</script>

<template>
  <div>
    <div class="head">
      <div>
        <div class="eyebrow">Inventory</div>
        <h1 class="page-title">{{ t('门店与仓库') }}</h1>
        <p class="page-sub">{{ t('每个门店、仓库和快闪店都有自己的库存；各市场的线上订单从指定的仓库发货，门店可以开放到店自提') }}</p>
      </div>
      <div class="head-r">
        <a :href="storefrontStores" target="_blank" rel="noopener" v-if="storefrontStores"><NButton quaternary>{{ t('查看门店地图') }} ↗</NButton></a>
        <RouterLink :to="{ name: 'transfers' }"><NButton>{{ t('库存调拨') }}</NButton></RouterLink>
        <NButton type="primary" @click="edit()">{{ t('添加地点') }}</NButton>
      </div>
    </div>

    <div class="stats">
      <div class="stat"><div class="k">{{ t('地点') }}</div><div class="v">{{ rows.length }}</div></div>
      <div class="stat"><div class="k">{{ t('发线上订单') }}</div><div class="v">{{ rows.filter((r) => r.ships_online && r.active).length }}</div></div>
      <div class="stat"><div class="k">{{ t('可自提门店') }}</div><div class="v">{{ rows.filter((r) => r.pickup_enabled && r.active).length }}</div></div>
      <div class="stat"><div class="k">{{ t('库存总件数') }}</div><div class="v">{{ totalUnits.toLocaleString() }}</div></div>
    </div>

    <div class="locator-bar">
      <div>
        <div class="sec-title">{{ t('商品页「到店自提」显示库存数量') }}</div>
        <p class="hint">{{ t('关闭时只显示「有货 / 仅剩少量 / 无货」，不透露具体件数') }}</p>
      </div>
      <NSwitch :value="showCounts" @update:value="toggleCounts" />
    </div>

    <NCard content-style="padding: 0">
      <NDataTable
        :columns="columns"
        :data="rows"
        :loading="loading"
        :bordered="false"
        :row-key="(r: StoreLocation) => r.id"
        :scroll-x="980"
        :row-props="(r: StoreLocation) => ({ style: 'cursor:pointer', onClick: () => edit(r) })"
      >
        <template #empty>
          <EmptyState :title="t('添加第一个门店或仓库')" :text="t('例如美国仓发北美订单、德国仓发欧洲订单、上海门店支持到店自提')">
            <NButton type="primary" @click="edit()">{{ t('添加地点') }}</NButton>
          </EmptyState>
        </template>
      </NDataTable>
    </NCard>
    <p class="hint foot-hint">{{ t('线上订单按市场找发货地：先找指定了该市场的仓库，再找服务全部市场的仓库；同一组里按优先级（数字小的先发），能一次发齐的优先。') }}</p>

    <NDrawer v-model:show="open" :width="620" placement="right">
      <NDrawerContent :title="editing ? t('编辑地点') : t('添加地点')" closable :native-scrollbar="false">
        <NSpin :show="busy">
          <div class="form">
            <section>
              <label class="lbl">{{ t('类型') }}</label>
              <NRadioGroup :value="form.type" size="small" @update:value="setType">
                <NRadioButton value="store">{{ t('门店') }}</NRadioButton>
                <NRadioButton value="warehouse">{{ t('仓库') }}</NRadioButton>
                <NRadioButton value="popup">{{ t('快闪店') }}</NRadioButton>
              </NRadioGroup>
            </section>
            <section class="row2">
              <div>
                <label class="lbl">{{ t('名称') }}</label>
                <NInput v-model:value="form.name" maxlength="80" :placeholder="t('例如 上海旗舰店、德国仓')" />
              </div>
              <div>
                <label class="lbl">{{ t('编码') }}</label>
                <NInput v-model:value="form.code" maxlength="16" :placeholder="t('例如 SH01、DE（留空自动生成）')" />
                <p class="hint">{{ t('ERP / 仓储系统按编码同步库存') }}</p>
              </div>
            </section>

            <section>
              <div class="sec-title">{{ t('地址') }}</div>
              <div class="grid">
                <div class="full">
                  <label class="lbl">{{ t('国家 / 地区') }}</label>
                  <NSelect v-model:value="form.country" :options="countryOptions" filterable clearable :placeholder="t('选择国家')" />
                </div>
                <div class="full"><NInput v-model:value="form.address.address1" maxlength="200" :placeholder="t('街道地址')" /></div>
                <div class="full"><NInput v-model:value="form.address.address2" maxlength="200" :placeholder="t('门牌、楼层（选填）')" /></div>
                <NInput v-model:value="form.address.city" maxlength="100" :placeholder="t('城市')" />
                <NInput v-model:value="form.address.province" maxlength="100" :placeholder="t('省 / 州')" />
                <NInput v-model:value="form.address.zip" maxlength="20" :placeholder="t('邮编')" />
                <NInput v-model:value="form.address.phone" maxlength="40" :placeholder="t('电话')" />
              </div>
            </section>

            <section>
              <div class="sec-head">
                <div class="sec-title">{{ t('地图坐标') }}</div>
                <a v-if="mapUrl" :href="mapUrl" target="_blank" rel="noopener" class="view">{{ t('在地图上查看') }} <NIcon><OpenOutline /></NIcon></a>
              </div>
              <div class="row2">
                <NInputNumber v-model:value="form.lat" :min="-90" :max="90" :precision="6" :show-button="false" clearable :placeholder="t('纬度')" />
                <NInputNumber v-model:value="form.lng" :min="-180" :max="180" :precision="6" :show-button="false" clearable :placeholder="t('经度')" />
              </div>
              <p class="hint">{{ t('用于门店地图和「离我最近的门店」，可在地图上右键复制坐标') }}</p>
            </section>

            <section>
              <div class="sec-head">
                <div class="sec-title">{{ t('营业时间') }}</div>
                <div class="switch"><NSwitch v-model:value="hasHours" size="small" />{{ t('设置每周营业时间') }}</div>
              </div>
              <div v-if="hasHours" class="week">
                <div v-for="(d, i) in form.hours.days" :key="d.day" class="day">
                  <span class="dname">{{ dayNames[d.day] }}</span>
                  <NSwitch :value="!d.closed" size="small" @update:value="(v: boolean) => (d.closed = !v)" />
                  <template v-if="!d.closed">
                    <NTimePicker v-model:formatted-value="d.open" value-format="HH:mm" format="HH:mm" size="small" :minutes="15" style="width: 100px" />
                    <span class="muted">–</span>
                    <NTimePicker v-model:formatted-value="d.close" value-format="HH:mm" format="HH:mm" size="small" :minutes="15" style="width: 100px" />
                  </template>
                  <span v-else class="muted">{{ t('休息') }}</span>
                  <button v-if="i === 0" type="button" class="link" @click="copyMonday">{{ t('应用到周二至周六') }}</button>
                </div>
              </div>
              <NInput v-model:value="form.hours.note" maxlength="200" :placeholder="t('补充说明（选填），例如：法定节假日休息')" style="margin-top: 8px" />
              <div class="row2" style="margin-top: 8px">
                <NInput v-model:value="(form.timezone as string)" clearable maxlength="64" :placeholder="t('时区，例如 Europe/Berlin（留空用店铺时区）')" />
              </div>
            </section>

            <section class="box">
              <div class="sec-head">
                <div>
                  <div class="sec-title">{{ t('发线上订单') }}</div>
                  <p class="hint">{{ t('从这里给网店订单发货，库存会计入对应市场的可售数量') }}</p>
                </div>
                <NSwitch v-model:value="form.ships_online" />
              </div>
              <template v-if="form.ships_online">
                <label class="lbl">{{ t('服务市场') }}</label>
                <NSelect v-model:value="form.market_ids" :options="marketOptions" multiple clearable :placeholder="t('全部市场（留空）')" />
                <div class="row2" style="margin-top: 10px">
                  <div>
                    <label class="lbl">{{ t('优先级') }}</label>
                    <NInputNumber v-model:value="form.priority" :min="0" :max="1000" style="width: 100%" />
                    <p class="hint">{{ t('数字越小越先发货') }}</p>
                  </div>
                </div>
              </template>
            </section>

            <section class="box">
              <div class="sec-head">
                <div>
                  <div class="sec-title">{{ t('到店自提') }}</div>
                  <p class="hint">{{ t('结账页显示「到店自提」，订单从这里出库') }}</p>
                </div>
                <NSwitch v-model:value="form.pickup_enabled" />
              </div>
              <template v-if="form.pickup_enabled">
                <div class="row2">
                  <div>
                    <label class="lbl">{{ t('备货时间（分钟）') }}</label>
                    <NInputNumber v-model:value="form.pickup_lead_minutes" :min="0" :max="20160" :step="30" style="width: 100%" />
                  </div>
                </div>
                <NInput v-model:value="(form.pickup_instructions as string)" maxlength="300" :placeholder="t('取货说明（选填，例如：请带上订单号）')" style="margin-top: 10px" />
                <div class="switch" style="margin-top: 12px">
                  <NSwitch v-model:value="form.pickup_requires_stock" size="small" />
                  <span>{{ t('自提需要本店有货') }}<span class="hint" style="display: block; margin: 2px 0 0">{{ t('开启后，只有购物袋里每件商品这家店都有库存时，结账页才显示在这里自提') }}</span></span>
                </div>
              </template>
            </section>

            <section v-if="form.type !== 'warehouse'" class="box">
              <div class="sec-head">
                <div>
                  <div class="sec-title">{{ t('显示在门店地图') }}</div>
                  <p class="hint">{{ t('在网店的 /stores 页面、页脚和「门店地图」板块展示营业时间、地址和导航；按市场国家自动筛选') }}</p>
                </div>
                <NSwitch v-model:value="form.show_on_locator" />
              </div>
            </section>

            <section class="switch">
              <NSwitch v-model:value="form.active" />{{ t('启用这个地点') }}
            </section>
          </div>
        </NSpin>
        <template #footer>
          <div class="foot">
            <NPopconfirm v-if="editing" @positive-click="remove">
              <template #trigger><NButton quaternary>{{ t('删除') }}</NButton></template>
              {{ t('删除这个地点？只有没有库存、没有进行中调拨的地点可以删除。') }}
            </NPopconfirm>
            <span v-else />
            <div class="foot-r">
              <NButton @click="open = false">{{ t('取消') }}</NButton>
              <NButton type="primary" :loading="busy" @click="save">{{ t('保存') }}</NButton>
            </div>
          </div>
        </template>
      </NDrawerContent>
    </NDrawer>
  </div>
</template>

<style scoped>
.locator-bar { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 14px 18px; margin-bottom: 16px; background: #fff; border: 1px solid var(--border, #e8e8e8); border-radius: 12px; }
.locator-bar .hint { margin: 2px 0 0; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
.head-r { display: flex; gap: 8px; }
.stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 16px; }
.stat { background: var(--surface, #fff); border: 1px solid var(--border); border-radius: 10px; padding: 12px 14px; }
.stat .k { font-size: 12px; color: var(--ink-muted); }
.stat .v { font-size: 20px; font-weight: 600; margin-top: 2px; font-variant-numeric: tabular-nums; }
:deep(.lcell) { display: grid; gap: 2px; }
:deep(.ltitle) { font-weight: 500; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
:deep(.kind) { font-size: 11px; font-weight: 400; color: var(--ink-muted); border: 1px solid var(--border); border-radius: 999px; padding: 0 8px; line-height: 18px; }
:deep(.kind.main) { color: var(--brand-500); border-color: var(--brand-500); }
:deep(.lsub) { font-size: 12px; color: var(--ink-muted); }
:deep(.code) { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
:deep(.uses) { display: flex; gap: 6px; flex-wrap: wrap; }
:deep(.muted) { color: var(--ink-muted); }
:deep(.hours) { display: flex; align-items: center; gap: 6px; }
:deep(.dot) { width: 7px; height: 7px; border-radius: 50%; background: var(--border); flex: none; }
:deep(.dot.on) { background: var(--brand-500); }
:deep(.order) { display: flex; gap: 2px; }
:deep(.x) { border: 0; background: none; cursor: pointer; color: var(--ink-muted); padding: 4px; display: inline-flex; }
:deep(.x:hover) { color: var(--brand-500); }
.form { display: grid; gap: 20px; }
.lbl { display: block; font-size: 13px; font-weight: 500; margin-bottom: 6px; }
.sec-title { font-size: 14px; font-weight: 600; margin-bottom: 8px; }
.sec-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.row2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.grid .full { grid-column: 1 / -1; }
.hint { margin: 4px 0 0; font-size: 12px; color: var(--ink-muted); }
.foot-hint { margin-top: 10px; }
.muted { color: var(--ink-muted); }
.switch { display: flex; align-items: center; gap: 10px; font-size: 13px; }
.view { display: inline-flex; align-items: center; gap: 4px; font-size: 13px; color: var(--brand-500); }
.week { display: grid; gap: 6px; }
.day { display: flex; align-items: center; gap: 10px; min-height: 30px; }
.dname { width: 40px; font-size: 13px; }
.link { border: 0; background: none; color: var(--brand-500); font-size: 12px; cursor: pointer; padding: 0; margin-left: auto; }
.box { border: 1px solid var(--border); border-radius: 10px; padding: 14px; display: grid; gap: 4px; }
.foot { display: flex; justify-content: space-between; align-items: center; width: 100%; }
.foot-r { display: flex; gap: 8px; }
@media (max-width: 760px) { .stats { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 640px) { .row2, .grid { grid-template-columns: 1fr; } .head { flex-direction: column; } }
</style>
