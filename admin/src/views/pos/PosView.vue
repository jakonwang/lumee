<script setup lang="ts">
/**
 * 收银台 (POS register): a full-height two-pane till. Left: scan / search (keyboard-wedge barcode scanners type the
 * code and press Enter) and the products of the register's shop with the stock there. Right: the cart, customer,
 * discount code, gift card, points, then the pay screen with cash quick amounts and change due. After the sale the
 * receipt prints from a hidden iframe and a new sale starts. A shift must be open to take money.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import {
  NButton, NInput, NInputNumber, NModal, NSelect, NSpin, NIcon, NEmpty, NSwitch, NDrawer, NDrawerContent, NTag, NRadioGroup, NRadioButton,
  NPopover, useMessage,
} from 'naive-ui'
import { SearchOutline, BarcodeOutline, PersonAddOutline, CloseOutline, AddOutline, RemoveOutline, PrintOutline, ReturnDownBackOutline, CashOutline } from '@vicons/ionicons5'
import { errorMessage } from '@/api/http'
import type { Order } from '@/api/orders'
import {
  posBootstrap, searchCustomers, sell, quoteSale, receiptHtml, printHtml, openShift, closeShift, recentSales, refundAtTill, emailReceipt,
  type PosBootstrap, type PosProduct, type PosVariant, type PosCustomer, type SaleQuote, type TenderMethod, type ShiftReport, type SaleResult,
} from '@/api/pos'
import { t } from '@/i18n'

const message = useMessage()
const REGISTER_KEY = 'lumee_pos_register'
const AUTOPRINT_KEY = 'lumee_pos_autoprint'
const read = (k: string) => { try { return localStorage.getItem(k) } catch { return null } }
const write = (k: string, v: string) => { try { localStorage.setItem(k, v) } catch { /* private mode */ } }

const boot = ref<PosBootstrap | null>(null)
const loading = ref(true)
const searching = ref(false)
const registerId = ref<number | null>(Number(read(REGISTER_KEY)) || null)
const q = ref('')
const searchInput = ref<InstanceType<typeof NInput> | null>(null)
const currency = computed(() => boot.value?.currency ?? '')
const shift = computed(() => boot.value?.shift ?? null)
const money = (v: string | number) => `${currency.value} ${Number(v).toFixed(2)}`

async function load(query = q.value) {
  const first = !boot.value
  first ? (loading.value = true) : (searching.value = true)
  try {
    boot.value = await posBootstrap({ register_id: registerId.value, q: query || undefined })
    if (boot.value.register) {
      registerId.value = boot.value.register.id
      write(REGISTER_KEY, String(boot.value.register.id))
    }
    return boot.value
  } catch (e) {
    message.error(errorMessage(e))
    return null
  } finally {
    loading.value = false
    searching.value = false
  }
}

function focusSearch() {
  nextTick(() => searchInput.value?.focus())
}

// ---- Search & scan -------------------------------------------------------------------------
let timer: ReturnType<typeof setTimeout> | undefined
watch(q, (v) => {
  clearTimeout(timer)
  timer = setTimeout(() => load(v), 250)
})

/** Enter in the search box: a scanner just typed a barcode / SKU — add it straight to the cart when it matches exactly. */
async function onScan() {
  clearTimeout(timer)
  const code = q.value.trim()
  if (!code) return
  const res = await load(code)
  if (res?.exact) {
    const product = res.products.find((p) => p.id === res.exact!.product_id)
    const variant = product?.variants.find((v) => v.id === res.exact!.variant_id)
    if (product && variant) {
      addToCart(product, variant)
      q.value = ''
      return
    }
  }
  if (res && res.products.length === 1) pick(res.products[0])
  else if (res && !res.products.length) message.warning(t('没有找到「{0}」', [code]))
}

watch(registerId, (id, old) => {
  if (old !== undefined && old !== null && id !== old) {
    cart.value = []
    load()
  }
})

const registerOptions = computed(() => (boot.value?.registers ?? []).filter((r) => r.active)
  .map((r) => ({ label: `${r.name} · ${r.location?.name ?? ''}`, value: r.id })))

// ---- Cart ----------------------------------------------------------------------------------
interface CartLine { key: number; productId: number; variantId: number; title: string; variant: string | null; sku: string | null; price: string; customPrice: number | null; quantity: number; stock: number; image: string | null }
const cart = ref<CartLine[]>([])
const variantPicker = reactive({ show: false, product: null as PosProduct | null })

function pick(p: PosProduct) {
  if (p.variants.length === 1) addToCart(p, p.variants[0])
  else Object.assign(variantPicker, { show: true, product: p })
}

function addToCart(p: PosProduct, v: PosVariant) {
  variantPicker.show = false
  const line = cart.value.find((l) => l.variantId === v.id && l.customPrice === null)
  if (line) line.quantity++
  else cart.value.push({ key: Date.now() + Math.random(), productId: p.id, variantId: v.id, title: p.title, variant: v.title, sku: v.sku, price: v.price, customPrice: null, quantity: 1, stock: v.stock, image: v.image })
  if (v.stock <= (line?.quantity ?? 1) - 1) message.warning(t('「{0}」门店库存不足', [p.title]))
  focusSearch()
}

const unit = (l: CartLine) => (l.customPrice ?? Number(l.price))
const subtotal = computed(() => cart.value.reduce((s, l) => s + unit(l) * l.quantity, 0))
const units = computed(() => cart.value.reduce((s, l) => s + l.quantity, 0))
function bump(l: CartLine, d: number) {
  l.quantity = Math.max(1, l.quantity + d)
}
function remove(l: CartLine) {
  cart.value = cart.value.filter((x) => x !== l)
}

// ---- Customer ------------------------------------------------------------------------------
const customer = ref<PosCustomer | null>(null)
const newCustomer = reactive({ email: '', phone: '', first_name: '', last_name: '' })
const customerQuery = ref('')
const customerResults = ref<PosCustomer[]>([])
const customerOpen = ref(false)
const customerMode = ref<'find' | 'new'>('find')
let ctimer: ReturnType<typeof setTimeout> | undefined
watch(customerQuery, (v) => {
  clearTimeout(ctimer)
  if (v.trim().length < 2) { customerResults.value = []; return }
  ctimer = setTimeout(async () => {
    try { customerResults.value = await searchCustomers(v) } catch { customerResults.value = [] }
  }, 250)
})
function chooseCustomer(c: PosCustomer) {
  customer.value = c
  Object.assign(newCustomer, { email: '', phone: '', first_name: '', last_name: '' })
  customerOpen.value = false
  customerQuery.value = ''
}
function useNewCustomer() {
  if (!newCustomer.email.trim() && !newCustomer.phone.trim()) {
    message.warning(t('请填写客户邮箱或手机号'))
    return
  }
  customer.value = null
  customerOpen.value = false
}
const hasNewCustomer = computed(() => !customer.value && (newCustomer.email.trim() !== '' || newCustomer.phone.trim() !== ''))
function clearCustomer() {
  customer.value = null
  Object.assign(newCustomer, { email: '', phone: '', first_name: '', last_name: '' })
  redeemPoints.value = null
}

// ---- Discounts, gift card, points -------------------------------------------------------------
const discountCode = ref('')
const giftCard = ref('')
const redeemPoints = ref<number | null>(null)
const manualDiscount = reactive({ type: 'percent' as 'percent' | 'amount', value: null as number | null })
const note = ref('')
const loyalty = computed(() => boot.value?.loyalty ?? { enabled: false, redeem_points: 100, min_redeem: 100 })

// ---- Pay -----------------------------------------------------------------------------------
const pay = reactive({ show: false, quoting: false, submitting: false, quote: null as SaleQuote | null, mode: 'cash' as TenderMethod | 'split' })
const cashGiven = ref<number | null>(null)
const cardRef = ref('')
const split = ref<{ method: TenderMethod; amount: number | null; reference: string }[]>([])
const emailIt = ref(false)
const autoprint = ref(read(AUTOPRINT_KEY) !== '0')
watch(autoprint, (v) => write(AUTOPRINT_KEY, v ? '1' : '0'))

const saleBody = () => ({
  register_id: registerId.value!,
  items: cart.value.map((l) => ({ variant_id: l.variantId, quantity: l.quantity, price: l.customPrice !== null ? l.customPrice.toFixed(2) : null })),
  customer_id: customer.value?.id ?? null,
  discount_code: discountCode.value.trim() || null,
  discount_type: manualDiscount.value ? manualDiscount.type : null,
  discount_value: manualDiscount.value || null,
  gift_card_code: giftCard.value.trim() || null,
  redeem_points: redeemPoints.value || null,
})

const due = computed(() => Number(pay.quote?.due ?? 0))
const cents = (v: number) => Math.round(v * 100)
const tenders = computed(() => {
  if (pay.mode === 'cash') return [{ method: 'cash' as const, amount: cashGiven.value ?? due.value }]
  if (pay.mode === 'card' || pay.mode === 'other') return [{ method: pay.mode, amount: due.value, reference: cardRef.value || null }]
  return split.value.filter((s) => (s.amount ?? 0) > 0).map((s) => ({ method: s.method, amount: s.amount ?? 0, reference: s.reference || null }))
})
const paid = computed(() => tenders.value.reduce((s, x) => s + cents(x.amount), 0) / 100)
const cashIn = computed(() => tenders.value.filter((x) => x.method === 'cash').reduce((s, x) => s + cents(x.amount), 0) / 100)
const changeDue = computed(() => Math.max(0, (cents(paid.value) - cents(due.value)) / 100))
const shortBy = computed(() => Math.max(0, (cents(due.value) - cents(paid.value)) / 100))
const canFinish = computed(() => shortBy.value === 0 && cents(changeDue.value) <= cents(cashIn.value))
/** Cash buttons: exact, then the next round amounts and common notes above the total. */
const quickCash = computed(() => {
  const d = due.value
  const set = new Set<number>([d])
  for (const step of [1, 5, 10, 20, 50, 100]) set.add(Math.ceil(d / step) * step)
  for (const note of [20, 50, 100, 200, 500]) if (note > d) set.add(note)
  return [...set].filter((v) => v >= d && v > 0).sort((a, b) => a - b).slice(0, 6)
})

async function startPay() {
  if (!shift.value) { shiftDialog.show = true; return }
  if (!cart.value.length) return
  pay.quoting = true
  try {
    pay.quote = await quoteSale(saleBody())
    cashGiven.value = null
    cardRef.value = ''
    split.value = [{ method: 'card', amount: null, reference: '' }, { method: 'cash', amount: null, reference: '' }]
    pay.mode = 'cash'
    emailIt.value = !!(customer.value?.email || newCustomer.email)
    pay.show = true
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    pay.quoting = false
  }
}

const done = ref<SaleResult | null>(null)
async function finish() {
  if (!canFinish.value || pay.submitting) return
  pay.submitting = true
  try {
    const result = await sell({
      ...saleBody(),
      customer: hasNewCustomer.value ? { ...newCustomer } : null,
      tenders: tenders.value,
      note: note.value || null,
      email_receipt: emailIt.value,
    })
    pay.show = false
    done.value = result
    if (autoprint.value) printReceipt(result.id)
    load('')
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    pay.submitting = false
  }
}

async function printReceipt(orderId: number) {
  try {
    printHtml(await receiptHtml(orderId))
  } catch (e) {
    message.error(errorMessage(e))
  }
}

async function sendReceipt(orderId: number) {
  try {
    await emailReceipt(orderId)
    message.success(t('电子小票已发送'))
  } catch (e) {
    message.error(errorMessage(e))
  }
}

function newSale() {
  done.value = null
  cart.value = []
  clearCustomer()
  discountCode.value = ''
  giftCard.value = ''
  manualDiscount.value = null
  note.value = ''
  q.value = ''
  focusSearch()
}

// ---- Shift ---------------------------------------------------------------------------------
const shiftDialog = reactive({ show: false, cash: null as number | null, note: '', saving: false })
const closeDialog = reactive({ show: false, counted: null as number | null, note: '', saving: false, report: null as ShiftReport | null })
async function doOpenShift() {
  if (!registerId.value) return
  shiftDialog.saving = true
  try {
    await openShift({ register_id: registerId.value, opening_cash: shiftDialog.cash ?? 0, note: shiftDialog.note || null })
    shiftDialog.show = false
    message.success(t('已开班'))
    await load()
    focusSearch()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    shiftDialog.saving = false
  }
}
async function askClose() {
  await load()
  Object.assign(closeDialog, { show: true, counted: null, note: '', report: null })
}
const difference = computed(() => closeDialog.counted === null || !shift.value ? null : (cents(closeDialog.counted) - cents(Number(shift.value.expected_cash))) / 100)
async function doCloseShift() {
  if (!shift.value || closeDialog.counted === null) return
  closeDialog.saving = true
  try {
    closeDialog.report = await closeShift({ shift_id: shift.value.id, counted_cash: closeDialog.counted, note: closeDialog.note || null })
    await load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    closeDialog.saving = false
  }
}

// ---- Returns at the till ---------------------------------------------------------------------
const returns = reactive({ show: false, q: '', loading: false, orders: [] as Order[], order: null as Order | null, qty: {} as Record<number, number>, method: 'cash' as TenderMethod, saving: false })
async function loadReturns() {
  returns.loading = true
  try { returns.orders = await recentSales({ q: returns.q || undefined }) } catch (e) { message.error(errorMessage(e)) } finally { returns.loading = false }
}
function openReturns() {
  Object.assign(returns, { show: true, order: null, q: '', qty: {} })
  loadReturns()
}
function chooseReturn(o: Order) {
  returns.order = o
  returns.qty = Object.fromEntries((o.items ?? []).map((i) => [i.id, 0]))
  returns.method = o.tenders?.some((x) => x.method === 'cash') || !o.tenders?.length ? 'cash' : (o.tenders[0].method)
}
const returnUnits = computed(() => Object.values(returns.qty).reduce((s, n) => s + (n || 0), 0))
async function doReturn() {
  if (!returns.order || !returnUnits.value) return
  returns.saving = true
  try {
    const res = await refundAtTill(returns.order.id, {
      register_id: registerId.value, method: returns.method, restock: true,
      items: Object.entries(returns.qty).filter(([, n]) => n > 0).map(([id, n]) => ({ id: Number(id), quantity: n })),
    })
    message.success(t('已退款 {0}，商品已退回门店库存', [money(res.refund.amount)]))
    returns.order = null
    loadReturns()
    load()
  } catch (e) {
    message.error(errorMessage(e))
  } finally {
    returns.saving = false
  }
}

// ---- Keyboard: F2 search, F8 pay ------------------------------------------------------------
function onKey(e: KeyboardEvent) {
  if (e.key === 'F2') { e.preventDefault(); focusSearch() }
  if (e.key === 'F8' && !pay.show && !done.value) { e.preventDefault(); startPay() }
  if (e.key === 'Enter' && pay.show && canFinish.value && (e.target as HTMLElement)?.tagName !== 'TEXTAREA') { e.preventDefault(); finish() }
}
onMounted(async () => {
  await load('')
  window.addEventListener('keydown', onKey)
  focusSearch()
})
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
const since = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '')
</script>

<template>
  <div class="pos">
    <NSpin v-if="loading" class="center-spin" />
    <template v-else-if="!boot?.registers.length">
      <div class="setup">
        <NIcon :size="40" color="var(--brand-600)"><CashOutline /></NIcon>
        <h2>{{ t('先添加一台收银机') }}</h2>
        <p>{{ t('收银机属于某个门店，门店收银会从该门店扣减库存。先在「门店与仓库」里建好门店，再添加收银机。') }}</p>
        <div class="setup-actions">
          <RouterLink :to="{ name: 'pos-registers' }"><NButton type="primary">{{ t('添加收银机') }}</NButton></RouterLink>
          <RouterLink :to="{ name: 'locations' }"><NButton secondary>{{ t('门店与仓库') }}</NButton></RouterLink>
        </div>
      </div>
    </template>
    <template v-else>
      <!-- Top bar: register, shift, links -->
      <header class="bar">
        <div class="bar-left">
          <span class="bar-title">{{ t('收银台') }}</span>
          <NSelect v-model:value="registerId" :options="registerOptions" size="small" style="width: 240px" :consistent-menu-width="false" />
        </div>
        <div class="bar-shift">
          <template v-if="shift">
            <span class="dot on" />
            <span>{{ t('班次进行中') }} · {{ since(shift.opened_at) }} {{ t('开班') }}</span>
            <span class="muted">· {{ shift.totals.orders }} {{ t('单') }} · {{ t('应有现金') }} {{ money(shift.expected_cash) }}</span>
          </template>
          <template v-else>
            <span class="dot" />
            <span class="muted">{{ t('未开班') }}</span>
          </template>
        </div>
        <div class="bar-right">
          <NButton size="small" quaternary @click="openReturns">
            <template #icon><NIcon><ReturnDownBackOutline /></NIcon></template>{{ t('退货 / 补打') }}
          </NButton>
          <RouterLink :to="{ name: 'pos-shifts' }"><NButton size="small" quaternary>{{ t('班次与对账') }}</NButton></RouterLink>
          <NButton v-if="shift" size="small" secondary @click="askClose">{{ t('交班') }}</NButton>
          <NButton v-else size="small" type="primary" @click="shiftDialog.show = true">{{ t('开班') }}</NButton>
        </div>
      </header>

      <div class="panes">
        <!-- Left: search + products -->
        <section class="left">
          <div class="search">
            <NInput ref="searchInput" v-model:value="q" size="large" clearable :placeholder="t('扫码或搜索商品名称 / SKU / 条码（F2）')" @keydown.enter.prevent="onScan">
              <template #prefix><NIcon :size="20"><BarcodeOutline /></NIcon></template>
              <template #suffix><NSpin v-if="searching" :size="14" /><NIcon v-else><SearchOutline /></NIcon></template>
            </NInput>
          </div>
          <div class="grid-wrap">
            <NEmpty v-if="!boot.products.length" :description="q ? t('没有找到商品') : t('这个门店还没有在售商品')" style="margin-top: 80px" />
            <div v-else class="grid">
              <button v-for="p in boot.products" :key="p.id" type="button" class="card" :class="{ out: p.stock <= 0 }" @click="pick(p)">
                <div class="thumb">
                  <img v-if="p.image" :src="p.image" :alt="p.title" loading="lazy">
                  <span v-else class="ph">{{ p.title.slice(0, 1) }}</span>
                </div>
                <div class="card-body">
                  <div class="card-title">{{ p.title }}</div>
                  <div class="card-meta">
                    <span class="price">{{ money(p.variants[0]?.price ?? 0) }}<span v-if="p.variants.length > 1" class="muted"> +</span></span>
                    <span class="stock" :class="{ low: p.stock <= 3 }">{{ t('库存 {0}', [p.stock]) }}</span>
                  </div>
                  <div v-if="p.variants.length > 1" class="muted small">{{ t('{0} 个规格', [p.variants.length]) }}</div>
                </div>
              </button>
            </div>
          </div>
        </section>

        <!-- Right: cart -->
        <aside class="right">
          <div class="cust">
            <template v-if="customer">
              <div class="cust-chip">
                <div>
                  <div class="strong">{{ customer.name || customer.email || customer.phone }}</div>
                  <div class="muted small">{{ [customer.email, customer.phone].filter(Boolean).join(' · ') }} · {{ t('{0} 积分', [customer.points]) }}</div>
                </div>
                <NButton quaternary circle size="small" @click="clearCustomer"><template #icon><NIcon><CloseOutline /></NIcon></template></NButton>
              </div>
            </template>
            <template v-else-if="hasNewCustomer">
              <div class="cust-chip">
                <div>
                  <div class="strong">{{ [newCustomer.first_name, newCustomer.last_name].filter(Boolean).join(' ') || newCustomer.email || newCustomer.phone }}</div>
                  <div class="muted small">{{ t('新客户，收款后建档') }}</div>
                </div>
                <NButton quaternary circle size="small" @click="clearCustomer"><template #icon><NIcon><CloseOutline /></NIcon></template></NButton>
              </div>
            </template>
            <NPopover v-else v-model:show="customerOpen" trigger="click" placement="bottom-start" :width="340">
              <template #trigger>
                <NButton block dashed><template #icon><NIcon><PersonAddOutline /></NIcon></template>{{ t('添加客户（积分、电子小票）') }}</NButton>
              </template>
              <NRadioGroup v-model:value="customerMode" size="small" style="margin-bottom: 10px">
                <NRadioButton value="find">{{ t('查找') }}</NRadioButton>
                <NRadioButton value="new">{{ t('新建') }}</NRadioButton>
              </NRadioGroup>
              <template v-if="customerMode === 'find'">
                <NInput v-model:value="customerQuery" :placeholder="t('邮箱、手机号或姓名')" clearable />
                <div class="cust-results">
                  <button v-for="c in customerResults" :key="c.id" type="button" class="cust-row" @click="chooseCustomer(c)">
                    <span class="strong">{{ c.name || c.email || c.phone }}</span>
                    <span class="muted small">{{ [c.email, c.phone].filter(Boolean).join(' · ') }} · {{ t('{0} 积分', [c.points]) }}</span>
                  </button>
                  <div v-if="customerQuery.length >= 2 && !customerResults.length" class="muted small pad">{{ t('没有找到，可以新建') }}</div>
                </div>
              </template>
              <div v-else class="new-cust">
                <NInput v-model:value="newCustomer.email" :placeholder="t('邮箱')" />
                <NInput v-model:value="newCustomer.phone" :placeholder="t('手机号')" />
                <div class="two-col">
                  <NInput v-model:value="newCustomer.first_name" :placeholder="t('名')" />
                  <NInput v-model:value="newCustomer.last_name" :placeholder="t('姓')" />
                </div>
                <NButton type="primary" block @click="useNewCustomer">{{ t('使用此客户') }}</NButton>
              </div>
            </NPopover>
          </div>

          <div class="lines">
            <NEmpty v-if="!cart.length" :description="t('扫码或点击商品加入购物车')" style="margin-top: 60px" />
            <div v-for="l in cart" :key="l.key" class="line">
              <div class="line-main">
                <div class="strong ellipsis">{{ l.title }}</div>
                <div class="muted small">
                  <span v-if="l.variant">{{ l.variant }} · </span>
                  <NPopover trigger="click">
                    <template #trigger><a class="link">{{ money(unit(l)) }}</a></template>
                    <div class="small muted" style="margin-bottom: 6px">{{ t('改价（仅本单）') }}</div>
                    <NInputNumber :value="l.customPrice ?? Number(l.price)" :min="0" :precision="2" size="small" style="width: 140px" @update:value="(v) => (l.customPrice = v === Number(l.price) ? null : v)" />
                  </NPopover>
                </div>
              </div>
              <div class="qty">
                <NButton size="tiny" circle quaternary @click="bump(l, -1)"><template #icon><NIcon><RemoveOutline /></NIcon></template></NButton>
                <span class="qty-n">{{ l.quantity }}</span>
                <NButton size="tiny" circle quaternary @click="bump(l, 1)"><template #icon><NIcon><AddOutline /></NIcon></template></NButton>
              </div>
              <div class="line-total">{{ money(unit(l) * l.quantity) }}</div>
              <NButton size="tiny" circle quaternary @click="remove(l)"><template #icon><NIcon><CloseOutline /></NIcon></template></NButton>
            </div>
          </div>

          <div class="extras">
            <div class="two-col">
              <NInput v-model:value="discountCode" size="small" :placeholder="t('折扣码')" clearable />
              <NInput v-model:value="giftCard" size="small" :placeholder="t('礼品卡号')" clearable />
            </div>
            <div class="two-col">
              <NInputNumber v-model:value="manualDiscount.value" size="small" :min="0" :precision="2" :placeholder="t('门店折扣')" clearable>
                <template #suffix>
                  <a class="link" @click="manualDiscount.type = manualDiscount.type === 'percent' ? 'amount' : 'percent'">{{ manualDiscount.type === 'percent' ? '%' : currency }}</a>
                </template>
              </NInputNumber>
              <NInputNumber v-if="loyalty.enabled && customer" v-model:value="redeemPoints" size="small" :min="0" :max="customer.points" :step="loyalty.redeem_points"
                :placeholder="t('使用积分（{0} 可用）', [customer.points])" clearable />
              <NInput v-else v-model:value="note" size="small" :placeholder="t('备注')" />
            </div>
          </div>

          <div class="total">
            <div class="total-row"><span class="muted">{{ t('{0} 件商品', [units]) }}</span><span class="muted small">{{ t('税费和优惠在收款时计算') }}</span></div>
            <div class="total-row big"><span>{{ t('小计') }}</span><span>{{ money(subtotal) }}</span></div>
            <NButton type="primary" size="large" block :disabled="!cart.length" :loading="pay.quoting" class="pay-btn" @click="startPay">
              {{ shift ? t('收款（F8）') : t('开班后收款') }}
            </NButton>
          </div>
        </aside>
      </div>
    </template>

    <!-- Variant picker -->
    <NModal v-model:show="variantPicker.show" preset="card" :title="variantPicker.product?.title" style="width: 520px; max-width: calc(100vw - 32px)">
      <div class="variants">
        <button v-for="v in variantPicker.product?.variants ?? []" :key="v.id" type="button" class="variant" :class="{ out: v.stock <= 0 }" @click="addToCart(variantPicker.product!, v)">
          <span class="strong">{{ v.title ?? t('默认') }}</span>
          <span class="muted small">{{ v.sku }}</span>
          <span class="price">{{ money(v.price) }}</span>
          <span class="stock" :class="{ low: v.stock <= 3 }">{{ t('库存 {0}', [v.stock]) }}</span>
        </button>
      </div>
    </NModal>

    <!-- Pay -->
    <NModal v-model:show="pay.show" preset="card" :title="t('收款')" style="width: 560px; max-width: calc(100vw - 32px)" :mask-closable="!pay.submitting">
      <template v-if="pay.quote">
        <div class="quote">
          <div class="q-row"><span>{{ t('小计') }}</span><span>{{ money(pay.quote.subtotal) }}</span></div>
          <div v-for="d in pay.quote.discount_lines" :key="d.title" class="q-row"><span>{{ d.title || t('折扣') }}</span><span>−{{ money(d.amount) }}</span></div>
          <div class="q-row"><span>{{ pay.quote.taxes_included ? t('税费（已含）') : t('税费') }}</span><span>{{ money(pay.quote.tax) }}</span></div>
          <div v-if="Number(pay.quote.points_credit)" class="q-row"><span>{{ t('积分抵扣') }}</span><span>−{{ money(pay.quote.points_credit) }}</span></div>
          <div v-if="Number(pay.quote.gift_card)" class="q-row"><span>{{ t('礼品卡') }}</span><span>−{{ money(pay.quote.gift_card) }}</span></div>
          <div class="q-row due"><span>{{ t('应收') }}</span><span>{{ money(pay.quote.due) }}</span></div>
        </div>

        <NRadioGroup v-model:value="pay.mode" class="modes">
          <NRadioButton value="cash">{{ t('现金') }}</NRadioButton>
          <NRadioButton value="card">{{ t('刷卡') }}</NRadioButton>
          <NRadioButton value="other">{{ t('其他') }}</NRadioButton>
          <NRadioButton value="split">{{ t('组合支付') }}</NRadioButton>
        </NRadioGroup>

        <div v-if="pay.mode === 'cash'" class="cash">
          <div class="quick">
            <NButton v-for="v in quickCash" :key="v" :type="cashGiven === v ? 'primary' : 'default'" :secondary="cashGiven !== v" @click="cashGiven = v">{{ money(v) }}</NButton>
          </div>
          <NInputNumber v-model:value="cashGiven" :min="0" :precision="2" size="large" :placeholder="t('实收现金')" style="width: 100%" />
        </div>
        <div v-else-if="pay.mode !== 'split'" class="cash">
          <NInput v-model:value="cardRef" :placeholder="pay.mode === 'card' ? t('刷卡终端流水号 / 参考号（可选）') : t('收款说明，如转账、扫码（可选）')" />
          <p class="muted small">{{ t('在外部刷卡机上收取 {0}，完成后点「完成收款」。', [money(due)]) }}</p>
        </div>
        <div v-else class="split">
          <div v-for="(s, i) in split" :key="i" class="split-row">
            <NSelect v-model:value="s.method" size="small" style="width: 100px" :options="[{ label: t('现金'), value: 'cash' }, { label: t('刷卡'), value: 'card' }, { label: t('其他'), value: 'other' }]" />
            <NInputNumber v-model:value="s.amount" size="small" :min="0" :precision="2" :placeholder="t('金额')" style="flex: 1" />
            <NInput v-if="s.method !== 'cash'" v-model:value="s.reference" size="small" :placeholder="t('参考号')" style="width: 130px" />
            <NButton size="small" quaternary circle :disabled="split.length <= 1" @click="split.splice(i, 1)"><template #icon><NIcon><CloseOutline /></NIcon></template></NButton>
          </div>
          <NButton size="small" dashed :disabled="split.length >= 6" @click="split.push({ method: 'cash', amount: shortBy || null, reference: '' })">{{ t('添加收款方式') }}</NButton>
        </div>

        <div class="change" :class="{ short: shortBy > 0 }">
          <span>{{ shortBy > 0 ? t('还差') : t('找零') }}</span>
          <strong>{{ money(shortBy > 0 ? shortBy : changeDue) }}</strong>
        </div>
        <p v-if="!canFinish && shortBy === 0" class="warn small">{{ t('刷卡或其他方式不能超过应收金额，只有现金可以找零') }}</p>

        <div class="pay-opts">
          <label class="opt"><NSwitch v-model:value="autoprint" size="small" /> {{ t('自动打印小票') }}</label>
          <label v-if="customer?.email || newCustomer.email" class="opt"><NSwitch v-model:value="emailIt" size="small" /> {{ t('发送电子小票') }}</label>
        </div>
      </template>
      <template #footer>
        <div class="modal-foot">
          <NButton @click="pay.show = false">{{ t('返回') }}</NButton>
          <NButton type="primary" size="large" :disabled="!canFinish" :loading="pay.submitting" @click="finish">{{ t('完成收款') }}</NButton>
        </div>
      </template>
    </NModal>

    <!-- Sale done -->
    <NModal :show="!!done" preset="card" :title="t('收款成功')" style="width: 420px; max-width: calc(100vw - 32px)" :closable="false" :mask-closable="false">
      <div v-if="done" class="done">
        <div class="done-order">{{ done.name }}</div>
        <div class="done-change">
          <span class="muted">{{ t('找零') }}</span>
          <strong>{{ money(done.change) }}</strong>
        </div>
        <div class="done-actions">
          <NButton secondary @click="printReceipt(done.id)"><template #icon><NIcon><PrintOutline /></NIcon></template>{{ t('打印小票') }}</NButton>
          <NButton v-if="done.email && !done.email.endsWith('.invalid')" secondary @click="sendReceipt(done.id)">{{ t('发送电子小票') }}</NButton>
        </div>
        <NButton type="primary" size="large" block style="margin-top: 16px" @click="newSale">{{ t('下一单') }}</NButton>
      </div>
    </NModal>

    <!-- Open shift -->
    <NModal v-model:show="shiftDialog.show" preset="card" :title="t('开班')" style="width: 420px; max-width: calc(100vw - 32px)">
      <p class="muted small">{{ t('清点钱箱里的备用金，填写后开始收银。') }}</p>
      <NInputNumber v-model:value="shiftDialog.cash" :min="0" :precision="2" :placeholder="t('备用金')" style="width: 100%; margin-bottom: 10px">
        <template #prefix>{{ currency }}</template>
      </NInputNumber>
      <NInput v-model:value="shiftDialog.note" :placeholder="t('备注（可选）')" />
      <template #footer>
        <div class="modal-foot">
          <NButton @click="shiftDialog.show = false">{{ t('取消') }}</NButton>
          <NButton type="primary" :loading="shiftDialog.saving" @click="doOpenShift">{{ t('开班') }}</NButton>
        </div>
      </template>
    </NModal>

    <!-- Close shift (X → Z) -->
    <NModal v-model:show="closeDialog.show" preset="card" :title="closeDialog.report ? t('交班报表（Z）') : t('交班')" style="width: 480px; max-width: calc(100vw - 32px)">
      <template v-if="!closeDialog.report && shift">
        <div class="quote">
          <div class="q-row"><span>{{ t('备用金') }}</span><span>{{ money(shift.opening_cash) }}</span></div>
          <div class="q-row"><span>{{ t('现金收入（已扣找零）') }}</span><span>{{ money(shift.totals.cash) }}</span></div>
          <div class="q-row"><span>{{ t('现金退款') }}</span><span>−{{ money(shift.totals.cash_refunds) }}</span></div>
          <div class="q-row due"><span>{{ t('钱箱应有现金') }}</span><span>{{ money(shift.expected_cash) }}</span></div>
          <div class="q-row muted"><span>{{ t('刷卡') }} / {{ t('其他') }}</span><span>{{ money(shift.totals.card) }} / {{ money(shift.totals.other) }}</span></div>
        </div>
        <NInputNumber v-model:value="closeDialog.counted" :min="0" :precision="2" :placeholder="t('实点现金')" style="width: 100%; margin: 12px 0 8px">
          <template #prefix>{{ currency }}</template>
        </NInputNumber>
        <div v-if="difference !== null" class="change" :class="{ short: difference < 0 }">
          <span>{{ difference === 0 ? t('账实相符') : difference > 0 ? t('长款') : t('短款') }}</span>
          <strong>{{ money(Math.abs(difference)) }}</strong>
        </div>
        <NInput v-model:value="closeDialog.note" type="textarea" :autosize="{ minRows: 2 }" :placeholder="t('交班备注（可选）')" />
      </template>
      <template v-else-if="closeDialog.report">
        <div class="quote">
          <div class="q-row"><span>{{ t('订单数') }}</span><span>{{ closeDialog.report.totals.orders }}</span></div>
          <div class="q-row"><span>{{ t('销售额') }}</span><span>{{ money(closeDialog.report.totals.gross) }}</span></div>
          <div class="q-row"><span>{{ t('钱箱应有现金') }}</span><span>{{ money(closeDialog.report.expected_cash) }}</span></div>
          <div class="q-row"><span>{{ t('实点现金') }}</span><span>{{ money(closeDialog.report.counted_cash ?? 0) }}</span></div>
          <div class="q-row due"><span>{{ t('差额') }}</span><span>{{ money(closeDialog.report.difference ?? 0) }}</span></div>
        </div>
        <p class="muted small">{{ t('完整报表可在「班次与对账」里查看和打印。') }}</p>
      </template>
      <template #footer>
        <div class="modal-foot">
          <template v-if="!closeDialog.report">
            <NButton @click="closeDialog.show = false">{{ t('取消') }}</NButton>
            <NButton type="primary" :disabled="closeDialog.counted === null" :loading="closeDialog.saving" @click="doCloseShift">{{ t('确认交班') }}</NButton>
          </template>
          <template v-else>
            <RouterLink :to="{ name: 'pos-shifts', query: { shift: closeDialog.report.id } }"><NButton secondary>{{ t('查看报表') }}</NButton></RouterLink>
            <NButton type="primary" @click="closeDialog.show = false">{{ t('完成') }}</NButton>
          </template>
        </div>
      </template>
    </NModal>

    <!-- Returns & reprints -->
    <NDrawer v-model:show="returns.show" :width="480" placement="right">
      <NDrawerContent :title="returns.order ? t('退货 · {0}', [returns.order.name]) : t('门店订单')" closable>
        <template v-if="!returns.order">
          <NInput v-model:value="returns.q" :placeholder="t('订单号或邮箱')" clearable @keydown.enter="loadReturns" @clear="loadReturns">
            <template #suffix><NButton text @click="loadReturns"><NIcon><SearchOutline /></NIcon></NButton></template>
          </NInput>
          <NSpin :show="returns.loading">
            <NEmpty v-if="!returns.orders.length" :description="t('没有门店订单')" style="margin-top: 40px" />
            <div v-for="o in returns.orders" :key="o.id" class="ret-row">
              <div>
                <div class="strong">{{ o.name }} <NTag v-if="o.financial_status !== 'paid'" size="small" :bordered="false">{{ o.financial_status === 'refunded' ? t('已退款') : t('部分退款') }}</NTag></div>
                <div class="muted small">{{ new Date(o.created_at).toLocaleString() }} · {{ money(o.total) }}</div>
              </div>
              <div class="ret-actions">
                <NButton size="small" quaternary @click="printReceipt(o.id)"><template #icon><NIcon><PrintOutline /></NIcon></template></NButton>
                <NButton size="small" secondary :disabled="o.financial_status === 'refunded'" @click="chooseReturn(o)">{{ t('退货') }}</NButton>
              </div>
            </div>
          </NSpin>
        </template>
        <template v-else>
          <div v-for="i in returns.order.items ?? []" :key="i.id" class="ret-item">
            <div class="line-main">
              <div class="strong ellipsis">{{ i.title }}</div>
              <div class="muted small">{{ i.variant_title }} · {{ money(i.price) }} · {{ t('可退 {0}', [i.quantity - i.refunded_quantity]) }}</div>
            </div>
            <NInputNumber v-model:value="returns.qty[i.id]" size="small" :min="0" :max="i.quantity - i.refunded_quantity" style="width: 100px" />
          </div>
          <div class="ret-method">
            <span class="muted small">{{ t('退款方式') }}</span>
            <NRadioGroup v-model:value="returns.method" size="small">
              <NRadioButton value="cash">{{ t('现金') }}</NRadioButton>
              <NRadioButton value="card">{{ t('刷卡') }}</NRadioButton>
              <NRadioButton value="other">{{ t('其他') }}</NRadioButton>
            </NRadioGroup>
          </div>
          <p class="muted small">{{ t('退回的商品回到本门店库存；现金退款会从当前班次的钱箱中扣除。') }}</p>
        </template>
        <template v-if="returns.order" #footer>
          <NButton @click="returns.order = null">{{ t('返回') }}</NButton>
          <NButton type="primary" :disabled="!returnUnits" :loading="returns.saving" style="margin-left: 8px" @click="doReturn">{{ t('确认退货（{0} 件）', [returnUnits]) }}</NButton>
        </template>
      </NDrawerContent>
    </NDrawer>
  </div>
</template>

<style scoped>
.pos { height: calc(100vh - 60px); display: flex; flex-direction: column; background: var(--surface-muted); }
.center-spin { margin: 120px auto; }
.setup { margin: 100px auto; max-width: 460px; text-align: center; background: var(--surface); border: 1px solid var(--border); border-radius: 12px; padding: 40px 32px; }
.setup h2 { margin: 12px 0 8px; font-size: 20px; }
.setup p { color: var(--ink-muted); margin: 0 0 20px; line-height: 1.6; }
.setup-actions { display: flex; gap: 8px; justify-content: center; }

.bar { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 10px 20px; background: var(--surface); border-bottom: 1px solid var(--border); flex-wrap: wrap; }
.bar-left, .bar-right { display: flex; align-items: center; gap: 10px; }
.bar-title { font-weight: 700; font-size: 16px; }
.bar-shift { display: flex; align-items: center; gap: 6px; font-size: 13px; }
.dot { width: 8px; height: 8px; border-radius: 50%; background: var(--border); display: inline-block; }
.dot.on { background: var(--brand-600); box-shadow: 0 0 0 3px var(--brand-100); }

.panes { flex: 1; min-height: 0; display: grid; grid-template-columns: 1fr 400px; }
.left { display: flex; flex-direction: column; min-height: 0; }
.search { padding: 16px 20px 12px; }
.grid-wrap { flex: 1; overflow-y: auto; padding: 0 20px 20px; }
.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); gap: 12px; }
.card { text-align: left; background: var(--surface); border: 1px solid var(--border); border-radius: 10px; padding: 0; cursor: pointer; overflow: hidden; transition: border-color .15s, box-shadow .15s; font: inherit; color: inherit; }
.card:hover { border-color: var(--brand-500); box-shadow: 0 2px 10px rgba(0, 0, 0, .05); }
.card:focus-visible { outline: 2px solid var(--brand-600); outline-offset: 2px; }
.card.out { opacity: .55; }
.thumb { aspect-ratio: 1; background: var(--surface-muted); display: grid; place-items: center; }
.thumb img { width: 100%; height: 100%; object-fit: cover; }
.ph { font-size: 28px; color: var(--brand-600); font-weight: 600; }
.card-body { padding: 8px 10px 10px; }
.card-title { font-size: 13px; font-weight: 600; line-height: 1.35; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; min-height: 35px; }
.card-meta { display: flex; justify-content: space-between; align-items: baseline; margin-top: 4px; gap: 6px; }
.price { font-weight: 600; font-variant-numeric: tabular-nums; }
.stock { font-size: 12px; color: var(--brand-700); white-space: nowrap; }
.stock.low { color: var(--danger); }

.right { background: var(--surface); border-left: 1px solid var(--border); display: flex; flex-direction: column; min-height: 0; }
.cust { padding: 14px 16px; border-bottom: 1px solid var(--border); }
.cust-chip { display: flex; justify-content: space-between; align-items: center; gap: 8px; background: var(--brand-50); border: 1px solid var(--brand-100); border-radius: 8px; padding: 8px 10px; }
.cust-results { max-height: 240px; overflow-y: auto; margin-top: 8px; }
.cust-row { display: flex; flex-direction: column; width: 100%; text-align: left; background: none; border: 0; border-radius: 6px; padding: 6px 8px; cursor: pointer; font: inherit; color: inherit; }
.cust-row:hover { background: var(--brand-50); }
.new-cust { display: grid; gap: 8px; }
.pad { padding: 8px; }
.lines { flex: 1; overflow-y: auto; padding: 4px 16px; }
.line { display: flex; align-items: center; gap: 8px; padding: 10px 0; border-bottom: 1px solid var(--border); }
.line-main { flex: 1; min-width: 0; }
.qty { display: flex; align-items: center; gap: 2px; }
.qty-n { min-width: 22px; text-align: center; font-weight: 600; font-variant-numeric: tabular-nums; }
.line-total { width: 86px; text-align: right; font-weight: 600; font-variant-numeric: tabular-nums; }
.extras { padding: 10px 16px; border-top: 1px solid var(--border); display: grid; gap: 8px; }
.two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.total { padding: 12px 16px 16px; border-top: 1px solid var(--border); }
.total-row { display: flex; justify-content: space-between; align-items: baseline; }
.total-row.big { font-size: 20px; font-weight: 700; margin: 4px 0 12px; font-variant-numeric: tabular-nums; }
.pay-btn { height: 52px; font-size: 17px; font-weight: 600; }

.variants { display: grid; gap: 8px; }
.variant { display: grid; grid-template-columns: 1fr auto auto auto; gap: 12px; align-items: center; text-align: left; padding: 12px 14px; border: 1px solid var(--border); border-radius: 8px; background: var(--surface); cursor: pointer; font: inherit; color: inherit; }
.variant:hover { border-color: var(--brand-500); background: var(--brand-50); }
.variant.out { opacity: .55; }

.quote { border: 1px solid var(--border); border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; }
.q-row { display: flex; justify-content: space-between; padding: 3px 0; font-variant-numeric: tabular-nums; }
.q-row.due { font-size: 20px; font-weight: 700; border-top: 1px dashed var(--border); margin-top: 6px; padding-top: 8px; color: var(--brand-800); }
.modes { margin-bottom: 12px; }
.cash { display: grid; gap: 10px; }
.quick { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
.split { display: grid; gap: 8px; }
.split-row { display: flex; gap: 6px; align-items: center; }
.change { display: flex; justify-content: space-between; align-items: baseline; margin: 14px 0 6px; padding: 12px 14px; border-radius: 8px; background: var(--brand-50); color: var(--brand-800); }
.change strong { font-size: 26px; font-variant-numeric: tabular-nums; }
.change.short { background: var(--surface-muted); color: var(--ink); }
.warn { color: var(--danger); margin: 4px 0; }
.pay-opts { display: flex; gap: 18px; margin-top: 10px; }
.opt { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer; }
.modal-foot { display: flex; justify-content: flex-end; gap: 8px; }
.done { text-align: center; }
.done-order { font-size: 15px; color: var(--ink-muted); }
.done-change { display: grid; gap: 2px; margin: 12px 0 16px; }
.done-change strong { font-size: 36px; color: var(--brand-700); font-variant-numeric: tabular-nums; }
.done-actions { display: flex; gap: 8px; justify-content: center; }
.ret-row { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid var(--border); }
.ret-actions { display: flex; gap: 4px; }
.ret-item { display: flex; align-items: center; gap: 10px; padding: 10px 0; border-bottom: 1px solid var(--border); }
.ret-method { display: flex; align-items: center; justify-content: space-between; margin: 14px 0 8px; }

.strong { font-weight: 600; }
.muted { color: var(--ink-muted); }
.small { font-size: 12px; }
.ellipsis { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.link { color: var(--brand-700); cursor: pointer; text-decoration: none; }
@media (max-width: 900px) {
  .pos { height: auto; min-height: calc(100vh - 60px); }
  .panes { grid-template-columns: 1fr; }
  .right { border-left: 0; border-top: 1px solid var(--border); }
  .lines { max-height: 50vh; }
}
</style>
