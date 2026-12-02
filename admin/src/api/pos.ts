import { http } from './http'
import type { Order } from './orders'

/** 门店 POS: registers (收银机), cash shifts (班次), in-store sales, refunds and receipts. Amounts are decimal strings. */
export type TenderMethod = 'cash' | 'card' | 'other'

export interface PosRegister {
  id: number
  name: string
  active: boolean
  location_id: number
  location: { id: number; name: string; code: string; type: string } | null
  receipt_header: string | null
  receipt_footer: string | null
  open_shift_id: number | null
  open_since: string | null
}

export interface ShiftTotals {
  orders: number; items: number; gross: string; cash: string; card: string; other: string
  refunds: string; cash_refunds: string; discounts: string; tax: string
}

export interface ShiftReport {
  id: number
  kind: 'X' | 'Z'
  register: { id: number; name: string } | null
  location: { id: number; name: string; code: string } | null
  user: string | null
  opened_at: string
  closed_at: string | null
  opening_cash: string
  expected_cash: string
  counted_cash: string | null
  difference: string | null
  note: string | null
  totals: ShiftTotals
  top_products: { title: string; sku: string | null; quantity: number; revenue: string }[]
}

export interface PosVariant { id: number; title: string | null; sku: string | null; barcode: string | null; price: string; stock: number; image: string | null }
export interface PosProduct { id: number; title: string; image: string | null; stock: number; variants: PosVariant[] }

export interface PosBootstrap {
  currency: string
  registers: PosRegister[]
  register: PosRegister | null
  shift: ShiftReport | null
  locations: { id: number; name: string; code: string; type: string }[]
  loyalty: { enabled: boolean; redeem_points: number; min_redeem: number }
  products: PosProduct[]
  exact: { variant_id: number; product_id: number } | null
}

export interface PosCustomer {
  id: number; name: string | null; email: string | null; phone: string | null; points: number; orders_count: number; points_value: string | null
}

export interface SaleInput {
  register_id: number
  items: { variant_id: number; quantity: number; price?: string | null }[]
  customer_id?: number | null
  customer?: { email?: string | null; phone?: string | null; first_name?: string | null; last_name?: string | null } | null
  discount_code?: string | null
  discount_type?: 'amount' | 'percent' | null
  discount_value?: number | null
  gift_card_code?: string | null
  redeem_points?: number | null
  tenders: { method: TenderMethod; amount: number; reference?: string | null }[]
  note?: string | null
  email_receipt?: boolean
}

export type SaleResult = Order & { change: string; receipt_url: string }

export async function posBootstrap(params: { register_id?: number | null; q?: string }): Promise<PosBootstrap> {
  return (await http.get('/pos/bootstrap', { params })).data
}

export async function searchCustomers(q: string): Promise<PosCustomer[]> {
  return (await http.get('/pos/customers', { params: { q } })).data.data
}

export async function sell(body: SaleInput): Promise<SaleResult> {
  return (await http.post('/pos/orders', body)).data.data
}

export async function refundAtTill(orderId: number, body: {
  register_id?: number | null; items: { id: number; quantity: number }[]; amount?: number | null; method?: TenderMethod; reason?: string | null; restock?: boolean
}): Promise<{ refund: { id: number; amount: string; method: TenderMethod; shift_id: number | null }; order: Order }> {
  return (await http.post(`/pos/orders/${orderId}/refund`, body)).data.data
}

/** Receipt HTML (the API needs the auth header, so it is fetched and printed from a hidden iframe). */
export async function receiptHtml(orderId: number, size: '80mm' | 'a4' = '80mm'): Promise<string> {
  return (await http.get(`/pos/orders/${orderId}/receipt`, { params: { size }, responseType: 'text' })).data
}

export async function emailReceipt(orderId: number): Promise<void> {
  await http.post(`/pos/orders/${orderId}/email-receipt`)
}

export async function openShift(body: { register_id: number; opening_cash: number; note?: string | null }): Promise<ShiftReport> {
  return (await http.post('/pos/shifts/open', body)).data.data
}

export async function closeShift(body: { shift_id: number; counted_cash: number; note?: string | null }): Promise<ShiftReport> {
  return (await http.post('/pos/shifts/close', body)).data.data
}

export async function listShifts(params: { register_id?: number | null; status?: 'open' | 'closed' | null; page?: number }): Promise<{
  data: ShiftReport[]; meta: { current_page: number; last_page: number; total: number }
}> {
  return (await http.get('/pos/shifts', { params })).data
}

export async function getShift(id: number): Promise<ShiftReport> {
  return (await http.get(`/pos/shifts/${id}`)).data.data
}

export async function listRegisters(): Promise<PosRegister[]> {
  return (await http.get('/pos/registers')).data.data
}

export async function saveRegister(body: Partial<Pick<PosRegister, 'name' | 'location_id' | 'receipt_header' | 'receipt_footer' | 'active'>>, id?: number): Promise<PosRegister> {
  return (id ? await http.patch(`/pos/registers/${id}`, body) : await http.post('/pos/registers', body)).data.data
}

export async function deleteRegister(id: number): Promise<void> {
  await http.delete(`/pos/registers/${id}`)
}

/** Print an HTML document from a hidden iframe (receipts, Z reports), then remove it. */
export function printHtml(html: string): void {
  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden'
  document.body.appendChild(frame)
  const doc = frame.contentDocument
  if (!doc) return
  doc.open()
  doc.write(html)
  doc.close()
  const go = () => {
    frame.contentWindow?.focus()
    frame.contentWindow?.print()
    setTimeout(() => frame.remove(), 1000)
  }
  // wait for the logo image (if any) before printing
  const imgs = Array.from(doc.images)
  if (!imgs.length) setTimeout(go, 50)
  else Promise.all(imgs.map((i) => (i.complete ? Promise.resolve() : new Promise((r) => { i.onload = i.onerror = () => r(null) })))).then(go)
}

export interface SaleQuote {
  subtotal: string; discount: string; discount_lines: { title: string; amount: string }[]
  tax: string; taxes_included: boolean; total: string; points_credit: string; gift_card: string; due: string
}

export async function quoteSale(body: Omit<SaleInput, 'tenders' | 'customer' | 'note' | 'email_receipt'>): Promise<SaleQuote> {
  return (await http.post('/pos/quote', body)).data.data
}

export async function recentSales(params: { register_id?: number | null; q?: string }): Promise<Order[]> {
  return (await http.get('/pos/orders', { params })).data.data
}
