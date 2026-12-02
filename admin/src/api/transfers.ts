import { http } from './http'

export type TransferStatus = 'draft' | 'in_transit' | 'received' | 'cancelled'

export interface TransferItem {
  variant_id: number; sku: string | null; title: string; quantity: number; received: number
  from_available?: number; to_available?: number
}

export interface StockTransfer {
  id: number
  number: number
  name: string
  status: TransferStatus
  note: string | null
  created_by: string | null
  shipped_at: string | null
  received_at: string | null
  created_at: string
  from: { id: number; name: string; code: string } | null
  to: { id: number; name: string; code: string } | null
  units: number
  received_units: number
  lines: number
  items?: TransferItem[]
}

export interface TransferPage {
  data: StockTransfer[]
  meta: { total: number; current_page: number; last_page: number }
  counts: Partial<Record<TransferStatus, number>>
}

export async function listTransfers(params: { status?: TransferStatus | null; page?: number; location_id?: number | null }): Promise<TransferPage> {
  return (await http.get('/transfers', { params })).data
}

export async function getTransfer(id: number): Promise<StockTransfer> {
  return (await http.get(`/transfers/${id}`)).data.data
}

export async function createTransfer(body: {
  from_location_id: number; to_location_id: number; items: { variant_id: number; quantity: number }[]; note?: string | null; ship?: boolean
}): Promise<StockTransfer> {
  return (await http.post('/transfers', body)).data.data
}

export async function transferAction(id: number, action: 'ship' | 'cancel'): Promise<StockTransfer> {
  return (await http.post(`/transfers/${id}/${action}`)).data.data
}

export async function receiveTransfer(id: number, items?: { variant_id: number; quantity: number }[]): Promise<StockTransfer> {
  return (await http.post(`/transfers/${id}/receive`, items ? { items } : {})).data.data
}
